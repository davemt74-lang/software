<?php
declare(strict_types=1);

// Use an isolated schema with the same disposable MySQL service as connection_lifecycle.php.
if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args','1');
$dsn = getenv('VP3_CONNECTION_MYSQL_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:')) {
    throw new RuntimeException('Run with the disposable VP3_CONNECTION_MYSQL_DSN fixture.');
}
$pdo = new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',getenv('VP3_CONNECTION_MYSQL_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$database = 'hs_grant_test_' . bin2hex(random_bytes(8));
$pdo->exec("CREATE DATABASE $database");
register_shutdown_function(static fn() => $pdo->exec("DROP DATABASE $database"));
$pdo->exec("USE $database");
function db(): PDO { return $GLOBALS['pdo']; }
function table_exists(string $name): bool {
    $query = db()->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $query->execute([$name]);
    return (bool)$query->fetchColumn();
}
function column_exists(string $name,string $column): bool {
    $query = db()->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $query->execute([$name,$column]);
    return (bool)$query->fetchColumn();
}
function check(bool $ok,string $message): void { if (!$ok) throw new LogicException($message); }
function denied(callable $action,string $message): void {
    try { $action(); } catch (RuntimeException|InvalidArgumentException $e) {
        check(str_contains($e->getMessage(),$message),'Unexpected refusal: '.$e->getMessage());
        return;
    }
    throw new LogicException('Expected refusal: '.$message);
}
function url(string $path): string {return $GLOBALS['origin'].$path;}
function homeserver_vp3_ensure_schema(PDO $pdo): void {}
function homeserver_vp3_encrypt(string $value): string {return 'fixture-opaque';}
function homeserver_vp3_decrypt(string $value,bool $readOnly=false): string {return $value;}
function homeserver_vp3_status(int $userId,bool $force): array {
    return ['transport'=>'custom_websocket','connected'=>true,'paired'=>true,'device_id'=>'fixture-a'];
}
function homeserver_vp3_remote_operation(string $relay,string $operation,array $payload,string $home): array {
    global $onDelivery,$sent,$kind,$auth;
    check(!db()->inTransaction(),'Network call retained an open database transaction');
    check($home==='home-a' && $relay==='relay-a','Wrong route');
    check($operation===($kind==='scheduling'?'vp3.connector.configure':'vp3.commerce.connector.configure'),'Wrong operation');
    $sent[]=$payload['token'];
    check($auth($payload['token'])===null,'Credential used before activation');
    $callback=$onDelivery;
    $onDelivery=null;
    if ($callback) $callback();
    return ['payload'=>['configured'=>true,'pairing_bound'=>true,'cloud_version'=>'v6.20','contract_sha256'=>VP3_COMMERCE_AGENT_SHA256]];
}

const VP3_HOMESERVER_RELEASE_VERSION='2.2';
require_once __DIR__.'/../includes/homeserver-scheduling-connector-v620.php';
require_once __DIR__.'/../includes/homeserver-commerce-agent-v1000.php';
require_once __DIR__.'/../includes/agent-scheduling-v430.php';
require_once __DIR__.'/../includes/homeserver-https-relay-v1300.php';

$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT DEFAULT 1) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE user_agents(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('INSERT INTO users(id) VALUES(1),(2)');
$pdo->exec('CREATE TABLE homeserver_connections(user_id INT UNSIGNED PRIMARY KEY, device_id VARCHAR(100),status VARCHAR(20),
    relay_token_enc TEXT,homeserver_token_enc TEXT,installed_version VARCHAR(64),last_seen_at DATETIME,last_checked_at DATETIME,
    last_error TEXT,capabilities_json TEXT) ENGINE=InnoDB');
$pdo->exec("INSERT INTO homeserver_connections(user_id,device_id,status,relay_token_enc,homeserver_token_enc)
    VALUES(1,'fixture-a','paired','relay-a','home-a'),(2,'hs-bbbbbbbbbbbbbbbbbbbbbbbb','paired',NULL,'home-b')");
$connections=$pdo->query('SELECT * FROM homeserver_connections ORDER BY user_id')->fetchAll();
homeserver_https_v1300_ensure_schema($pdo);
$sessionSecret=bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO homeserver_https_sessions(user_id,device_id,status,session_token_hash,last_seen_at)
    VALUES(2,'hs-bbbbbbbbbbbbbbbbbbbbbbbb','active',?,UTC_TIMESTAMP())")->execute([hash('sha256',$sessionSecret)]);
for ($i=0;$i<2;$i++) {
    homeserver_scheduling_v620_ensure_schema($pdo);
    homeserver_commerce_agent_v1000_ensure_schema($pdo);
    check(homeserver_scheduling_v620_schema_ready() && homeserver_commerce_agent_v1000_schema_ready(),'Schema missing');
}
$onDelivery=null;
$origin='https://fixture.invalid';
foreach (['scheduling'=>'homeserver_scheduling_v620','commerce'=>'homeserver_commerce_agent_v1000'] as $kind=>$prefix) {
    $sent=[];
    $setup=$prefix.'_provision';
    $auth=$prefix.'_authenticate';
    $revoke=$prefix.'_revoke';
    $status=$prefix.($kind==='scheduling'?'_connector_status':'_status');
    $table=homeserver_grant_r7_table($kind);
    denied(fn()=>$setup(2),'does not support');
    check($status(2)['blocker']==='unsupported_transport' && !$sent,'Unsupported route was used');
    $origin='http://fixture.invalid';
    denied(fn()=>$setup(1),'requires HTTPS');
    check(!(int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(),'Credential was minted without a valid route');
    $origin='https://fixture.invalid';
    $pdo->prepare("INSERT INTO $table(user_id,token_hash,token_enc,status,provisioned_at) VALUES(1,?,'fixture','active',NOW())")
        ->execute([hash('sha256','unbound')]);
    check($auth('unbound')===null,'Legacy unbound grant allowed');
    $history=[];
    $onDelivery=fn()=>$revoke(1);
    denied(fn()=>$setup(1),'did not complete');
    $history[]=$status(1)['grant_revision'];
    check($auth(end($sent))===null && $status(1)['blocker']==='revoked','Late success activated revoked token');
    foreach ([false,true] as $lateFailure) {
        $onDelivery=static function () use ($setup,$lateFailure) {
            $setup(1,true);
            if ($lateFailure) throw new RuntimeException('Delayed setup failure');
        };
        denied(fn()=>$setup(1,true),'did not complete');
        $history[]=$status(1)['grant_revision'];
        $active=end($sent);
        check($auth($active)===1 && $auth(prev($sent))===null,'Late response changed replacement token');
        check($setup(1)['grant_revision']===end($history),'Replayed setup changed current grant');
    }
    $pdo->exec("CREATE TRIGGER block_disable BEFORE UPDATE ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated revoke failure'");
    denied(fn()=>$revoke(1),'simulated revoke failure');
    $history[]=$status(1)['grant_revision'];
    check($auth($active)===null && $status(1)['blocker']==='revocation_unconfirmed','Uncertain revoke did not deny requests');
    denied(fn()=>$setup(1,true),'access changed');
    $pdo->exec('DROP TRIGGER block_disable');
    $revoke(1);
    $history[]=$setup(1)['grant_revision'];
    $formerlyActive=end($sent);
    $pdo->exec("CREATE TRIGGER block_marker BEFORE UPDATE ON homeserver_connector_grants FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated marker failure'");
    denied(fn()=>$revoke(1),'simulated marker failure');
    $pdo->exec('DROP TRIGGER block_marker');
    check($auth($formerlyActive)===null && $status(1)['blocker']==='revocation_unconfirmed','Fallback revocation failed');
    denied(fn()=>$setup(1,true),'access changed');
    $revoke(1);
    $history[]=$setup(1)['grant_revision'];
    $tokens[$kind]=end($sent);
    check($auth($active)===null && $auth($tokens[$kind])===1,'Failed revoke reconciliation');
    check($history===[2,4,6,7,9,11],'Unexpected revision history');
    check(!str_contains(json_encode($status(1)),substr(end($sent),0,12)),'Credential leaked in status');
    echo "PASS $kind unsupported route, late success and failure, failed revoke and reconciliation, revisions ".implode(',',$history)."\n";
}
check($connections===$pdo->query('SELECT * FROM homeserver_connections ORDER BY user_id')->fetchAll(),'Connector modified a saved connection');
check(!(int)$pdo->query('SELECT COUNT(*) FROM homeserver_https_requests')->fetchColumn(),'Reverse credential entered relay queue');
check(homeserver_commerce_agent_v1000_authenticate($tokens['scheduling'])===null,'Scheduling token authorized commerce');

agent_scheduling_ensure_schema_v430($pdo);
$pdo->exec("INSERT INTO agent_scheduling_schedules(id,owner_user_id,slug) VALUES(1,1,'test')");
$pdo->exec("INSERT INTO agent_scheduling_event_types(id,schedule_id,slug,title) VALUES(1,1,'test','Fixture')");
$pdo->exec('INSERT INTO agent_scheduling_availability(schedule_id,weekday,start_minute,end_minute)
    VALUES(1,0,0,1440),(1,1,0,1440),(1,2,0,1440),(1,3,0,1440),(1,4,0,1440),(1,5,0,1440),(1,6,0,1440)');
$args=['event_type_id'=>1,'guest_name'=>'Fixture','guest_email'=>'fixture@example.invalid','start_at_utc'=>gmdate('Y-m-d 10:00:00',time()+172800)];
$book=static fn(array $input,string $key)=>homeserver_scheduling_v620_execute(1,'booking.create',$input,$key,$tokens['scheduling']);
$receipt=$book($args,'first');
check($book(array_reverse($args,true),'first')===$receipt,'Receipt was not replayed');
denied(fn()=>$book(['guest_name'=>'Different']+$args,'first'),'different scheduling request');
check((int)$pdo->query('SELECT COUNT(*) FROM agent_scheduling_bookings')->fetchColumn()===1,'Duplicate booking');
$stored=json_decode($pdo->query("SELECT response_json FROM homeserver_scheduling_idempotency WHERE idempotency_key='first'")->fetchColumn(),true);
check($stored['booking']===$receipt['booking'] && !isset($receipt['request_digest']),'Receipt shape changed or internal metadata exposed');
echo 'PASS replayed booking receipt '.(int)$receipt['booking']['booking_id']." exactly once\n";
$pdo->exec("CREATE TRIGGER lose_receipt BEFORE UPDATE ON homeserver_scheduling_idempotency FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='receipt failure'");
$args['start_at_utc']=gmdate('Y-m-d 11:00:00',time()+172800);
denied(fn()=>$book($args,'second'),'receipt failure');
$pdo->exec('DROP TRIGGER lose_receipt');
denied(fn()=>$book($args,'second'),'original scheduling action');
check((int)$pdo->query('SELECT COUNT(*) FROM agent_scheduling_bookings')->fetchColumn()===2,'Lost receipt dispatched twice');
$pending=json_decode($pdo->query("SELECT response_json FROM homeserver_scheduling_idempotency WHERE idempotency_key='second'")->fetchColumn(),true);
check(($pending['pending']??false)===true,'An older worker could retry an interrupted receipt');
$pdo->exec('ALTER TABLE homeserver_scheduling_idempotency ADD INDEX fallback_owner (user_id), DROP INDEX uq_hs_sched_idempotency');
check(!homeserver_scheduling_v620_schema_ready() && homeserver_commerce_agent_v1000_schema_ready(),'Missing uniqueness did not isolate scheduling');
denied(fn()=>homeserver_scheduling_v620_provision(1,true),'requires an upgrade');
denied(fn()=>$book($args,'unsafe'),'access changed');
$pdo->exec('ALTER TABLE homeserver_scheduling_idempotency ADD UNIQUE KEY uq_hs_sched_idempotency (user_id,operation,idempotency_key)');
check(homeserver_scheduling_v620_authenticate($tokens['scheduling'])===1,'Schema repair unexpectedly modified grant');
$pdo->exec("UPDATE homeserver_connections SET homeserver_token_enc='replacement' WHERE user_id=1");
check(homeserver_scheduling_v620_authenticate($tokens['scheduling'])===null
    && homeserver_commerce_agent_v1000_authenticate($tokens['commerce'])===null,'Old connection retained connector grants');
denied(fn()=>$book($args,'first'),'access changed');
echo "PASS lost receipt blocks duplicate dispatch, changed connection denies stale grants\n";

$session=homeserver_https_v1300_authenticate($sessionSecret,'hs-bbbbbbbbbbbbbbbbbbbbbbbb');
$id=homeserver_https_v1300_queue(2,'agent.chat',['message'=>'fixture']);
$delivery=homeserver_https_v1300_poll($session,[]);
check($delivery['requests'][0]['operation']==='agent.chat' && $delivery['requests'][0]['bearer_token']==='home-b','Saved Chat route unavailable');
homeserver_https_v1300_poll($session,['results'=>[['request_id'=>$id,'ok'=>true,'status'=>200,'payload'=>['reply'=>'fixture']]]]);
check(homeserver_https_v1300_wait($id)['reply']==='fixture','Chat response unavailable');
echo "PASS existing HTTPS session completes a synthetic agent.chat round trip\n";
