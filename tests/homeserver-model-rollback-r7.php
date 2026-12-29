<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
ini_set('zend.exception_ignore_args','1');
require_once dirname(__DIR__).'/includes/homeserver-model-rollback-r7.php';
require_once dirname(__DIR__).'/includes/homeserver-https-relay-v1300.php';
require_once dirname(__DIR__).'/includes/homeserver-model-inventory-v1.php';
function db(): PDO{return $GLOBALS['pdo'];}
function insist(bool $ok,string $check): void {if(!$ok)throw new LogicException($check);}
$dsn=getenv('VP3_CONNECTION_MYSQL_DSN')?:'';
insist(str_starts_with($dsn,'mysql:host=127.0.0.1;'),'requires a disposable database');
$pdo=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER'),getenv('VP3_CONNECTION_MYSQL_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$name='hs_guard_'.bin2hex(random_bytes(12));
$pdo->exec("CREATE DATABASE $name");
try{
    $pdo->exec("USE $name");
    $pdo->exec("CREATE TABLE homeserver_https_requests(
        id INT AUTO_INCREMENT PRIMARY KEY, public_id CHAR(36), user_id INT, device_id VARCHAR(100),
        operation VARCHAR(80) NOT NULL, payload_json LONGTEXT NOT NULL,
        status VARCHAR(20) NOT NULL, expires_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE homeserver_https_sessions(
        user_id INT PRIMARY KEY,device_id VARCHAR(100),session_token_hash CHAR(64),status VARCHAR(20),last_seen_at DATETIME)");
    $pdo->exec("INSERT INTO homeserver_https_sessions VALUES(1,'device',REPEAT('b',64),'active',UTC_TIMESTAMP())");
    insist(!HomeServerModelRollbackR7::ready($pdo),'missing guard');
    // Current Cloud must protect pending jobs even without trigger privileges.
    $pick='second:b';
    $proof=vp3_chat_local_proof_v1(homeserver_https_v1300_session(1),$pick);
    $chat=['message'=>'Test','chat_model_v1'=>$pick];
    $infer=['messages'=>[['role'=>'user','content'=>'Test']],'execution_r7'=>['provider'=>'ollama','model'=>$pick]];
    $pdo->beginTransaction();
    homeserver_https_v1300_queue(1,'agent.chat',$chat+['_inventory_proof'=>$proof]);
    homeserver_https_v1300_queue(1,'agent.infer.local',$infer);
    homeserver_https_v1300_queue(1,'agent.chat',['message'=>'Default']);
    foreach([['agent.chat',['_exact_model_r7'=>$chat]],['chat',$chat],['agent.infer.local',['_exact_model_r7'=>$infer]]] as [$op,$body]){
        try{homeserver_https_v1300_queue(1,$op,$body);throw new LogicException('reserved envelope injection');}
        catch(RuntimeException $e){insist($e->getCode()===409,'guarded request');}
    }
    $stored=$pdo->query('SELECT payload_json FROM homeserver_https_requests ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    insist(array_map(fn($s)=>json_decode($s,true),$stored)===[
        ['_exact_model_r7'=>$chat],['_exact_model_r7'=>$infer],['message'=>'Default']
    ],'pending requests and proof removal without trigger');
    $pdo->rollBack();
    $insert=$pdo->prepare("INSERT INTO homeserver_https_requests(operation,payload_json,status,expires_at)
        VALUES(?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 MINUTE))");
    $rows=[
        ['agent.chat','{"message":"ordinary","notes":{"chat_model_v1":"nested"}}','queued',false],
        ['agent.chat','{"message":"one","chat_model_v1":"second:b","cloud_allowed":false}','queued',true],
        ['agent.infer.local','{"messages":[],"execution_r7":{"model":"other"}}','queued',true],
        ['agent.infer.local','{"messages":[]}','queued',false],
        ['agent.chat','{"_exact_model_r7":{"message":"safe","chat_model_v1":"other"}}','queued',false],
        ['chat','{"message":"two","chat_model_v1":null}','queued',true],
        ['worker.submit','{"execution_r7":{"model":"other"}}','queued',false],
        ['agent.chat','{"chat_model_v1":"third"}','completed',false],
        ['agent.chat','{"chat_model_v1":"third"}','delivered',false],
    ];
    foreach([1,2] as $round){
        foreach($rows as $entry)$insert->execute(array_slice($entry,0,3));
        insist(HomeServerModelRollbackR7::install($pdo)===($round===1?3:0),'backfill or legacy writer');
        insist(!HomeServerModelRollbackR7::ready($pdo),'wait for in-flight receipts');
        $q=$pdo->query("SELECT operation,payload_json,status FROM homeserver_https_requests ORDER BY id");
        for($i=0;$i<$round;$i++)foreach($rows as [$op,$payload,$status,$exact]){
            $expected=$exact?'{"_exact_model_r7":'.$payload.'}':$payload;
            insist($q->fetch(PDO::FETCH_NUM)===[$op,$expected,$status],'unexpected payload or delivery change');
        }
    }
    $pdo->exec("UPDATE homeserver_https_requests SET status='completed' WHERE status='delivered'");
    insist(HomeServerModelRollbackR7::ready($pdo),'ready after receipts');
    $pdo->beginTransaction();
    insist(!HomeServerModelRollbackR7::ready($pdo),'no DDL in transaction');
    try{HomeServerModelRollbackR7::install($pdo);throw new LogicException('transaction guard');}
    catch(RuntimeException){}
    insist($pdo->inTransaction(),'no implicit commit');
    $pdo->rollBack();
    $pdo->exec("DROP TRIGGER vp3_hs_exact_model_r7");
    $pdo->exec("CREATE TRIGGER vp3_hs_exact_model_r7 BEFORE INSERT ON homeserver_https_requests
                FOR EACH ROW SET NEW.payload_json=NEW.payload_json");
    insist(!HomeServerModelRollbackR7::ready($pdo),'conflicting guard');
    try{HomeServerModelRollbackR7::install($pdo);throw new LogicException('replaced unknown trigger');}
    catch(RuntimeException){}
    echo "PASS rollback guard, legacy inserts, pending data, receipts, idempotence and conflicts\n";
}finally{
    $pdo->exec("DROP DATABASE $name");
}
