<?php
declare(strict_types=1);
// Only the separate CLI interoperability harness supplies a disposable database and app tokens on stdin.
if(PHP_SAPI!=='cli')exit;
ini_set('zend.exception_ignore_args','1');
require_once __DIR__.'/../includes/agent-worker-runtime-v1910.php';
function ensure_worker(bool $ok,string $what):void{if(!$ok)throw new LogicException($what);}
function db(): PDO{return $GLOBALS['pdo'];}
function table_exists(string $table):bool{
    $s=db()->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?");
    $s->execute([$table]);return (bool)$s->fetchColumn();
}
function column_exists(string $table,string $column):bool{
    $s=db()->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?");
    $s->execute([$table,$column]);return (bool)$s->fetchColumn();
}

$capabilities=['agent.next_action','calendar.review_conflict','calendar.prepare_commitment',
    'scheduling.prepare_followup','commerce.review_next_action'];
$worker=['executor'=>'homeserver','worker_grant_r7'=>'disposable',
    'capability_keys'=>['agent.chat','worker.submit','worker.status']];
foreach($capabilities as $key){
    ensure_worker(agent_worker_runtime_homeserver_transport_v1910($key)['operation']==='agent.chat','mapping');
    ensure_worker(agent_worker_runtime_supports_capability_v1910($worker,$key),'saved session mapping');
    foreach($worker['capability_keys'] as $missing){
        $partial=$worker;
        $partial['capability_keys']=array_diff($partial['capability_keys'],[$missing]);
        ensure_worker(!agent_worker_runtime_supports_capability_v1910($partial,$key),'incomplete transport');
    }
}
foreach(['calendar.commit','agent.next_action!',' agent.next_action','Agent.next_action'] as $key){
    ensure_worker(agent_worker_runtime_homeserver_transport_v1910($key)===null,'unknown capability');
    ensure_worker(!agent_worker_runtime_supports_capability_v1910($worker,$key),'no implicit aliases');
}
$source=['capability_key'=>'agent.next_action','label'=>'synthetic','summary'=>'first'];
ensure_worker(homeserver_worker_r7_action_revision($source)!==homeserver_worker_r7_action_revision(
    array_replace($source,['summary'=>'second'])),'changed source revision');
$pick=['provider'=>'ollama','model'=>'second:b'];
$sample=['operation_id'=>str_repeat('a',64),'grant_revision'=>str_repeat('b',64),'source_revision'=>str_repeat('c',64),
    'executor'=>'homeserver','state'=>'completed','reply'=>'NEVER_RETAIN','requested_provider'=>'ollama',
    'requested_model'=>'second:b','compute_source'=>'homeserver_local','fallback'=>false,'cloud_tokens_debited'=>0,
    'usage'=>['prompt_tokens'=>7,'completion_tokens'=>3,'total_tokens'=>10]]+$pick;
ensure_worker(!isset(homeserver_worker_r7_public($sample)['reply']),'private output');
foreach(['provider'=>'hosted','model'=>'stock:a','requested_model'=>'stock:a','fallback'=>true,'compute_source'=>'remote',
    'cloud_tokens_debited'=>1,'usage'=>[]] as $key=>$bad){
    try{homeserver_executor_r7_receipt(array_replace($sample,[$key=>$bad]),$pick);throw new LogicException($key);}
    catch(RuntimeException $expected){}
}
if(($argv[1]??'')!=='--fixture'){
    echo "PASS five mappings, unknown denial, private output and exact local usage checks\n";
    exit;
}

$init=json_decode((string)fgets(STDIN),true,32,JSON_THROW_ON_ERROR);
$dsn=getenv('VP3_CONNECTION_MYSQL_DSN');
$name=$init['database'];
ensure_worker($dsn&&str_starts_with($dsn,'mysql:')&&preg_match('/\Ahs_worker_[0-9a-f]{12}\z/D',$name)===1,'disposable DB');
$pdo=new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER')?:'root',getenv('VP3_CONNECTION_MYSQL_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/'.$name);
$mode=$argv[2]??'';
if($mode==='setup'){
    ensure_worker(mkdir(STONEFELLOW_ROOT,0700),'fixture directory');
    $pdo->exec("CREATE DATABASE $name");
}
$pdo->exec("USE $name");
if($mode==='cleanup'){
    $pdo->exec("DROP DATABASE $name");
    @unlink(STONEFELLOW_ROOT.'/private/homeserver-vp3.key');
    @rmdir(STONEFELLOW_ROOT.'/private');
    @rmdir(STONEFELLOW_ROOT);
    exit;
}
$device=$init['device'];
if($mode==='setup'){
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INT NOT NULL) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO users VALUES (1,1),(2,1)');
    homeserver_https_v1300_ensure_schema($pdo);
    agent_job_engine_ensure_schema_v1900($pdo);
    $pdo->prepare("INSERT INTO homeserver_connections(user_id,device_id,status,homeserver_token_enc)
        VALUES(1,?,'paired',?)")->execute([$device,homeserver_vp3_encrypt($init['app'])]);
    $pdo->prepare("INSERT INTO homeserver_https_sessions(user_id,device_id,status,session_token_hash,last_seen_at)
        VALUES(1,?,'active',?,UTC_TIMESTAMP())")->execute([$device,hash('sha256',$init['session'])]);
    $pdo->exec("INSERT INTO agent_workflow_runs(owner_user_id,dedupe_key,title,status,execution_target,capability_key)
        VALUES(1,'test','test','approved','homeserver','agent.next_action')");
    $pdo->exec("INSERT INTO agent_workflow_actions(run_id,owner_user_id,sequence_no,label,summary,execution_target,capability_key)
        VALUES(1,1,1,'local draft','Synthetic example','homeserver','agent.next_action')");
    exit;
}
if($mode==='poll'){
    while($line=fgets(STDIN)){
        $poll=json_decode($line,true,64,JSON_THROW_ON_ERROR);
        $session=homeserver_https_v1300_authenticate($poll['session'],$device);
        $result=homeserver_https_v1300_poll($session,$poll['body']);
        echo json_encode($result,JSON_THROW_ON_ERROR)."\n";flush();
    }
    exit;
}
if($mode==='run'){
    ensure_worker(agent_worker_runtime_execute_homeserver_once_v1910($pdo,['id'=>2])['reason']==='homeserver_unpaired','other account');
    $result=agent_worker_runtime_execute_homeserver_once_v1910($pdo,['id'=>1],25,$pick);
    ensure_worker($result['reason']==='completed','worker outcome '.$result['reason']);
    $q=$pdo->query("SELECT status,result_json FROM agent_workflow_receipts WHERE owner_user_id=1");
    $rows=$q->fetchAll();
    ensure_worker(count($rows)===1&&$rows[0]['status']==='completed','unique receipt');
    $receipt=json_decode($rows[0]['result_json'],true);
    ensure_worker(($receipt['provider']??'')==='ollama'&&($receipt['executor']??'')==='homeserver'
        &&($receipt['model']??'')==='second:b'&&(int)$receipt['input_units']===7&&(int)$receipt['output_units']===3
        &&$receipt['fallback_used']==='no'&&(int)$receipt['cloud_debit']===0,'actual executor and metering');
    $relay=$pdo->query("SELECT payload_json,response_json FROM homeserver_https_requests WHERE operation LIKE 'worker.%'")->fetchAll();
    ensure_worker(count($relay)>=1&&!str_contains(json_encode([$rows,$relay]),'synthetic-private-result'),'no private result');
    ensure_worker(!$pdo->query("SELECT relay_token_enc FROM homeserver_connections WHERE user_id=1")->fetchColumn(),'no second credential');
    ensure_worker(agent_worker_runtime_execute_homeserver_once_v1910($pdo,['id'=>1])['reason']==='no_work','no replay');
    $key=STONEFELLOW_ROOT.'/private/homeserver-vp3.key';
    rename($key,$key.'.held');
    try{
        $status=agent_worker_runtime_worker_v1910($pdo,['id'=>1],'homeserver');
        ensure_worker($status['reason']==='homeserver_credentials_unavailable'&&!file_exists($key),'missing key locked without provisioning');
    }finally{rename($key.'.held',$key);}
    echo "PASS Chat closed, authenticated HTTPS, live registry, claim, completion, one receipt, no replay, no custom relay\n";
    exit;
}
throw new RuntimeException('Invalid fixture mode.');
