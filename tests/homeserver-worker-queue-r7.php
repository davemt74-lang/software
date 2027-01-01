<?php
declare(strict_types=1);

// Run with an isolated loopback database. Every action and credential here is synthetic.
if(PHP_SAPI!=='cli')exit;
ini_set('zend.exception_ignore_args','1');
require_once __DIR__.'/../includes/agent-worker-runtime-v1910.php';
function db(): PDO{return $GLOBALS['pdo'];}
function queue_check(bool $ok,string $check):void{if(!$ok)throw new LogicException($check);}
$dsn=(string)getenv('VP3_CONNECTION_MYSQL_DSN');
queue_check((bool)preg_match('/^mysql:host=127\.0\.0\.1(?:;port=\d+)?(?:;dbname=\w+|;charset=utf8mb4)*$/D',$dsn),'Loopback test database required');
$pdo=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER')?:'root',(string)getenv('VP3_CONNECTION_MYSQL_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$name='hs_queue_'.bin2hex(random_bytes(10));
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/'.$name);
mkdir(STONEFELLOW_ROOT,0700);
$pdo->exec("CREATE DATABASE $name");
register_shutdown_function(static function()use($name,$pdo){
    $pdo->exec("DROP DATABASE $name");
    @unlink(STONEFELLOW_ROOT.'/private/homeserver-vp3.key');
    @rmdir(STONEFELLOW_ROOT.'/private');
    @rmdir(STONEFELLOW_ROOT);
});
$pdo->exec("USE $name");
$pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active TINYINT NOT NULL) ENGINE=InnoDB");
$pdo->exec("INSERT INTO users VALUES (1,1)");
homeserver_https_v1300_ensure_schema($pdo);
$pdo->exec("CREATE TABLE agent_workflow_runs(id INT PRIMARY KEY,owner_user_id INT,current_action_id INT,
    capability_key VARCHAR(60),lease_token CHAR(64),lease_owner VARCHAR(80),lease_expires_at DATETIME,cancelled_at DATETIME,
    status VARCHAR(30),requires_approval INT,approval_status VARCHAR(30),execution_target VARCHAR(30),source_key VARCHAR(64),origin VARCHAR(30))");
$pdo->exec("CREATE TABLE agent_workflow_actions(id INT PRIMARY KEY,owner_user_id INT,run_id INT,capability_key VARCHAR(60),
    label VARCHAR(90),summary TEXT,attempt_count INT,status VARCHAR(30),execution_target VARCHAR(30),requires_approval INT)");
$pdo->exec("CREATE TABLE agent_workflow_events(id INT PRIMARY KEY,owner_user_id INT,run_id INT,event_type VARCHAR(20),metadata_json TEXT)");
$pdo->prepare("INSERT INTO homeserver_connections(user_id,device_id,status,homeserver_token_enc) VALUES(1,'test-device','paired',?)")
    ->execute([homeserver_vp3_encrypt('disposable-test-credential')]);
$pdo->exec("INSERT INTO homeserver_https_sessions(user_id,device_id,session_token_hash,last_seen_at)
    VALUES(1,'test-device',REPEAT('a',64),UTC_TIMESTAMP())");
$session=homeserver_https_v1300_session(1);
$lease=hash('sha256','temporary');
$choice=['provider'=>'ollama','model'=>'test:a'];
$action=['id'=>4,'capability_key'=>'agent.next_action','label'=>'LABEL-MARKER','summary'=>'INSTRUCTION-MARKER'];
$claim=['run_id'=>3,'action'=>$action];
$grant=homeserver_worker_r7_session(1,$session);
$identity=homeserver_worker_r7_id(1,$claim);
$instruction=agent_worker_runtime_homeserver_instruction_v1910($claim);
$source=hash('sha256',"agent.next_action\ntest:a\n".$instruction);
$until=time()+100;
$base=['operation_id'=>$identity,'source_revision'=>$source,'grant_revision'=>$grant];
$request=$base+['attempt'=>1,'capability'=>'agent.next_action','expires_at'=>$until,
    'instruction'=>$instruction,'execution_r7'=>$choice,
    '_claim_r7'=>['action_id'=>4,'run_id'=>3,'lease'=>hash('sha256',$lease),
        'execution_revision'=>hash('sha256',json_encode($choice,JSON_THROW_ON_ERROR)),
        'action_revision'=>homeserver_worker_r7_action_revision($action)],
    'proof'=>hash_hmac('sha256',implode('|',['worker.submit',$identity,$source,$grant,1,$until]),$session['session_token_hash'])];
$valid=['executor_r7'=>true];
$poll=static fn(array $args)=>homeserver_https_v1300_poll($session,$args)['requests'];
$read=$pdo->prepare('SELECT status,payload_json,response_json FROM homeserver_https_requests WHERE public_id=?');
foreach(['legacy','cancel','changed','approval','lease','expired','timeout','inactive','late','substitution','disconnected'] as $case){
    $pdo->exec("UPDATE users SET is_active=1");
    $pdo->prepare("REPLACE INTO agent_workflow_runs VALUES(3,1,4,'agent.next_action',?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE),
        NULL,'executing',1,'approved','homeserver','fixture','brain')")
        ->execute([$lease,agent_worker_runtime_homeserver_id_v1910(1,'test-device')]);
    $pdo->exec("REPLACE INTO agent_workflow_actions VALUES(4,1,3,'agent.next_action','LABEL-MARKER','INSTRUCTION-MARKER',1,'executing','homeserver',1)");
    $pdo->prepare("REPLACE INTO agent_workflow_events VALUES(1,1,3,'created',?)")->execute([json_encode(['execution_r7'=>$choice])]);
    $id=homeserver_https_v1300_queue(1,'worker.submit',$request);
    $read->execute([$id]);$queued=$read->fetch()['payload_json'];
    queue_check(!str_contains($queued,'MARKER')&&!str_contains($queued,$lease)&&!str_contains($queued,'instruction'),'queued copy');
    switch($case){
        case 'legacy':queue_check(!$poll([]),'incompatible worker');break;
        case 'cancel':$pdo->exec('UPDATE agent_workflow_runs SET cancelled_at=UTC_TIMESTAMP()');break;
        case 'changed':$pdo->exec("UPDATE agent_workflow_actions SET summary='changed'");break;
        case 'approval':$pdo->exec("UPDATE agent_workflow_runs SET approval_status='pending'");break;
        case 'lease':$pdo->exec('UPDATE agent_workflow_runs SET lease_expires_at=UTC_TIMESTAMP()');break;
        case 'expired':$pdo->exec("UPDATE homeserver_https_requests SET expires_at=UTC_TIMESTAMP()");break;
        case 'timeout':
            try{homeserver_https_v1300_wait($id,1000);throw new LogicException('Expected timeout');}
            catch(RuntimeException $error){queue_check(str_contains($error->getMessage(),'timed out'),'wrong timeout');}
            break;
        case 'inactive':$pdo->exec('UPDATE users SET is_active=0');break;
        case 'disconnected':homeserver_https_v1300_revoke(1);break;
        default:
            $batch=$poll($valid);
            queue_check(count($batch)===1&&$batch[0]['payload']['instruction']===$instruction
                &&!isset($batch[0]['payload']['_claim_r7']),'one delivery');
            if($case==='late')$pdo->exec("UPDATE agent_workflow_runs SET cancelled_at=UTC_TIMESTAMP()");
            $model=$case==='late'?'test:a':'test:b';
            $reply=$base+['state'=>'completed','executor'=>'homeserver','reply'=>'RESULT-MARKER','provider'=>'ollama',
                'model'=>$model,'requested_model'=>$model,'requested_provider'=>'ollama','compute_source'=>'homeserver_local',
                'fallback'=>false,'cloud_tokens_debited'=>0,'usage'=>['prompt_tokens'=>1,'completion_tokens'=>1,'total_tokens'=>2]];
            queue_check(!$poll($valid+['results'=>[['request_id'=>$id,'ok'=>true,'status'=>200,'payload'=>$reply]]]),'duplicate dispatch');
    }
    if($case!=='disconnected')queue_check(!$poll($valid),'unexpected delivery for '.$case);
    $read->execute([$id]);$row=$read->fetch();
    queue_check(in_array($row['status'],['failed','expired'],true)&&$row['payload_json']==='{}'
        &&!str_contains((string)$row['response_json'],'MARKER'),'unsafe queue state for '.$case);
    echo "PASS worker $case, no instruction or output retained and no unintended dispatch\n";
}
