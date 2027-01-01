<?php
declare(strict_types=1);

// Complement the relay's real MySQL lifecycle suite with deterministic
// preflight and receipt interleavings. No external requests or persisted keys.
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/homeserver-https-relay-v1300.php';
require_once __DIR__.'/../includes/homeserver-governed-actions-v233.php';

final class DecisionSQLite extends PDO {
    public function prepare(string $sql,array $options=[]): PDOStatement|false {
        return parent::prepare(str_replace([' FOR UPDATE','DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND)'],
            ['', "datetime('now','+' || ? || ' seconds')"],$sql),$options);
    }
}
function db(): PDO { return $GLOBALS['pdo']; }
function expect_decision(bool $ok,string $label): void {
    if (!$ok) throw new LogicException($label);
    echo "PASS $label\n";
}
function rejected_decision(callable $work,string $message): void {
    try { $work(); } catch (RuntimeException|InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(),$message)) throw $e;
        return;
    }
    throw new LogicException('Expected rejection '.$message);
}
function homeserver_execution_v230_execute(int $actor,string $operation,array $payload): array {
    global $beforeReply,$calls;
    $calls[]=$operation;
    if ($operation==='action.status') {
        $item=['id'=>$payload['request_id'],'status'=>'pending','action_key'=>'tasks.create'];
        return ['result'=>['request'=>$beforeReply($item)]];
    }
    homeserver_https_v1300_queue($actor,$operation,$payload);
    throw new RuntimeException('Reply lost');
}

$pdo=new DecisionSQLite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec(<<<'SQL'
CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER);
CREATE TABLE homeserver_https_sessions(user_id INTEGER PRIMARY KEY,device_id TEXT,session_token_hash TEXT,status TEXT,last_seen_at TEXT);
CREATE TABLE homeserver_connections(user_id INTEGER PRIMARY KEY,device_id TEXT,status TEXT,relay_token_enc TEXT,homeserver_token_enc TEXT);
CREATE TABLE homeserver_https_requests(public_id TEXT UNIQUE,user_id INTEGER,device_id TEXT,operation TEXT,payload_json TEXT,
    status TEXT,response_json TEXT,response_status INTEGER,expires_at TEXT,delivered_at TEXT,completed_at TEXT);
INSERT INTO users VALUES (1,1),(2,1);
INSERT INTO homeserver_https_sessions VALUES (1,'device-a','old','active',CURRENT_TIMESTAMP),(2,'device-b','other','active',CURRENT_TIMESTAMP);
INSERT INTO homeserver_connections VALUES (1,'device-a','paired',NULL,'fixture-a'),(2,'device-b','paired',NULL,'fixture-b');
SQL);
$now=time();
expect_decision(homeserver_decision_r7_recent(gmdate('Y-m-d H:i:s',$now-19),$now)
    && !homeserver_decision_r7_recent(gmdate('Y-m-d H:i:s',$now-20),$now)
    && !homeserver_decision_r7_recent(gmdate('Y-m-d H:i:s',$now+1),$now)
    && !homeserver_decision_r7_recent('now',$now),'Strict UTC heartbeat at the 20-second cutoff');

$key='request-fixture';
$calls=[];
$review=static fn($decision='deny')=>homeserver_governed_v233_review(1,$key,$decision);
$beforeReply=static fn($item)=>['id'=>'wrong-id']+$item;
rejected_decision($review,'no longer pending');
$beforeReply=static fn($item)=>['status'=>'executed']+$item;
rejected_decision($review,'no longer pending');
$beforeReply=static function($item){
    db()->exec("UPDATE homeserver_https_sessions SET session_token_hash='replacement' WHERE user_id=1");
    return $item;
};
rejected_decision($review,'authorization changed');
expect_decision((int)$pdo->query('SELECT COUNT(*) FROM homeserver_https_requests')->fetchColumn()===0,
    'Wrong action, terminal status and session rotation during preflight prevent reservation');

$beforeReply=static fn($item)=>$item;
rejected_decision($review,'Reply lost');
$calls=[];
rejected_decision($review,'existing decision');
rejected_decision(fn()=>$review('approve'),'different decision');
$items=[['id'=>$key,'status'=>'pending']];
expect_decision(!$calls && homeserver_decision_r7_mark_held($pdo,1,$items)[0]['decision_held']
    && homeserver_decision_r7_mark_held($pdo,2,$items)===$items
    && homeserver_decision_r7_receipt(1,$key,null,'approve')['state']==='conflict'
    && homeserver_decision_r7_receipt(2,$key)['state']==='unverified',
    'Lost replies, conflicting choices, page restoration and other owners cannot repeat a dispatch');

$pdo->exec(<<<'SQL'
UPDATE homeserver_https_requests SET status='completed',response_status=200,
    completed_at=CURRENT_TIMESTAMP,delivered_at=CURRENT_TIMESTAMP,
    response_json='{"request":{"id":"request-fixture","status":"denied","private":"PRIVATE"}}';
SQL);
$replay=$review();
expect_decision(!$calls && $replay['request']===['id'=>$key,'status'=>'denied']
    && !str_contains(json_encode($replay),'PRIVATE'),'Exact replay returns only the original verified denial');
$pdo->exec("UPDATE homeserver_connections SET device_id='device-B' WHERE user_id=1");
expect_decision(homeserver_decision_r7_receipt(1,$key)['state']==='unverified','Saved device must match the live session');
$pdo->exec("UPDATE homeserver_connections SET device_id='device-a' WHERE user_id=1;
    UPDATE homeserver_https_requests SET completed_at=expires_at");
expect_decision(homeserver_decision_r7_receipt(1,$key)['state']==='unknown','Late completion never verifies a receipt');
$replace=static function($actor,$request){
    db()->exec("UPDATE homeserver_https_sessions SET session_token_hash='new' WHERE user_id=1");
    return ['ok'=>true,'request'=>['id'=>$request,'status'=>'denied']];
};
expect_decision(homeserver_decision_r7_receipt(1,$key,$replace,'deny')['state']==='unverified',
    'Session replacement during status reconciliation invalidates the response');
