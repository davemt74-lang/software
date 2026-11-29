<?php
declare(strict_types=1);

// CLI-only fixture administration. HTTP requests use the copied, unmodified
// production bootstrap, authentication, permissions, controller and projection.
if(PHP_SAPI!=='cli')throw new RuntimeException('Use the isolated HTTP fixture runner.');
$root=(string)getenv('VP3_USAGE_HTTP_ROOT');
$mysql=getenv('VP3_USAGE_HTTP_MYSQL')==='1';
$database=(string)getenv('VP3_USAGE_HTTP_DATABASE');
$reader=(string)getenv('VP3_USAGE_HTTP_READER');
$readerPassword=(string)getenv('VP3_USAGE_HTTP_READER_PASSWORD');
if($root===''||($mysql&&(!preg_match('/\Avp3_usage_http_[a-f0-9]{12}\z/D',$database)
    ||!preg_match('/\Avp3uh_[a-f0-9]{12}\z/D',$reader))))throw new RuntimeException('Choose an isolated fixture.');
$dsn=$mysql?(string)getenv('VP3_TEST_MYSQL_DSN'):'sqlite:'.$root.'/usage.sqlite';
if($mysql)$dsn=preg_replace('/;?dbname=[^;]*/i','',$dsn)??$dsn;
$adminUser=$mysql?(getenv('VP3_TEST_MYSQL_USER')?:'root'):null;
$adminPassword=$mysql?(getenv('VP3_TEST_MYSQL_PASS')?:''):null;
$pdo=$GLOBALS['usageHttpDb']=new PDO($dsn,$adminUser,$adminPassword,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
function db(): PDO { return $GLOBALS['usageHttpDb']; }
define('STONEFELLOW_ROOT',$root);
require_once $root.'/includes/functions.php';
require_once $root.'/includes/permissions.php';
require_once $root.'/includes/auth.php';
require_once $root.'/includes/subscriptions.php';
require_once $root.'/includes/agent-specialist-management-http-v1.php';
require_once $root.'/includes/ai-usage-accounting-v032.php';

$action=$argv[1]??'';
if($action==='cleanup'){
    if($mysql){
        $pdo->exec('DROP DATABASE IF EXISTS '.$database);
        $pdo->exec('DROP USER IF EXISTS '.$pdo->quote($reader)."@'%'");
    }
    exit;
}
if($mysql){
    if($action==='setup')$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec('USE '.$database);
    $pdo->exec("SET time_zone='+00:00'");
}else{
    $pdo->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));
}

function usage_http_session(int $owner): array
{
    $q=db()->prepare('SELECT id,password_hash FROM users WHERE id=?');$q->execute([$owner]);
    $user=$q->fetch();
    if(!$user)throw new RuntimeException('Fixture account missing.');
    session_save_path(STONEFELLOW_ROOT.'/sessions');
    session_id('usage-'.bin2hex(random_bytes(16)));
    session_start();
    $_SESSION=['user_id'=>$owner,'auth_password_fingerprint'=>auth_password_fingerprint($owner,(string)$user['password_hash']),
        'csrf_token'=>bin2hex(random_bytes(32))];
    $session=session_id();
    $binding=vp3_specialist_management_http_binding_v1(['id'=>$owner],$session,$_SESSION['csrf_token']);
    require_once STONEFELLOW_ROOT.'/includes/agent-catch-up-v1.php';
    $attention=vp3_catch_up_page_binding_v1(['id'=>$owner]);
    session_write_close();
    return ['cookie'=>'PHPSESSID='.$session,'binding'=>$binding,'attention'=>$attention];
}
function usage_http_snapshot(): array
{
    $pdo=db();$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $names=$pdo->query($mysql
        ?'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME'
        :"SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $tables=[];$counts=[];
    foreach($names as $name){
        if(!preg_match('/\A[a-z0-9_]+\z/D',$name))throw new RuntimeException('Unexpected fixture table.');
        $rows=$pdo->query('SELECT * FROM '.$name)->fetchAll(PDO::FETCH_ASSOC);
        $encoded=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$rows);
        sort($encoded,SORT_STRING);$tables[$name]=$encoded;$counts[$name]=count($rows);
    }
    $due=$pdo->query('SELECT current_period_start,current_period_end,period_sequence,package_snapshot_json FROM user_subscriptions WHERE user_id=7')->fetch();
    return ['hash'=>hash('sha256',json_encode($tables,JSON_THROW_ON_ERROR)),'counts'=>$counts,'due'=>$due];
}
if($action==='snapshot'){echo json_encode(usage_http_snapshot(),JSON_THROW_ON_ERROR);exit;}
if($action==='session'){echo json_encode(usage_http_session((int)($argv[2]??0)),JSON_THROW_ON_ERROR);exit;}
if($action==='sql'){
    $sql=$argv[2]??'';$q=$pdo->query($sql);
    echo json_encode($q->columnCount()>0?$q->fetchAll(PDO::FETCH_ASSOC):[],JSON_THROW_ON_ERROR);exit;
}
if($action==='hold-ledger'){
    if(!$mysql)throw new RuntimeException('Native projection fencing requires MySQL.');
    $pdo->exec('LOCK TABLES ai_execution_ledger WRITE');
    try{
        echo "locked\n";fflush(STDOUT);
        if(fread(STDIN,1)==='')throw new RuntimeException('Release the native ledger lock.');
    }finally{$pdo->exec('UNLOCK TABLES');}
    exit;
}
if($action==='blocked'){
    if(!$mysql)throw new RuntimeException('Native projection fencing requires MySQL.');
    $blocked=false;
    foreach($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process){
        if(($process['User']??'')===$reader&&str_contains(strtolower((string)($process['State']??'')),'lock')){
            $blocked=true;break;
        }
    }
    echo json_encode($blocked,JSON_THROW_ON_ERROR);exit;
}
if($action!=='setup')throw new RuntimeException('Unknown fixture action.');

$auto=$mysql?'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
$userIdType=$mysql?'INT UNSIGNED':'INTEGER';
$pdo->exec('CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT)');
$pdo->exec("CREATE TABLE users(id $userIdType PRIMARY KEY,email VARCHAR(190),display_name VARCHAR(120),role VARCHAR(30),
    is_active INTEGER,password_hash VARCHAR(255),last_login_at DATETIME,avatar_path VARCHAR(255))");
$pdo->exec('CREATE TABLE permissions(permission_key VARCHAR(120) PRIMARY KEY)');
$pdo->exec('CREATE TABLE role_permissions(role VARCHAR(30),permission_key VARCHAR(120),PRIMARY KEY(role,permission_key))');
$pdo->exec("INSERT INTO permissions VALUES('account.access'),('chat.access'),('ai.manage')");
$pdo->exec("INSERT INTO role_permissions VALUES('fan','account.access'),('fan','chat.access'),
    ('manager','chat.access'),('producer','account.access'),('producer','ai.manage')");
$insert=$pdo->prepare('INSERT INTO users VALUES(?,?,?,?,?,?,NULL,?)');
foreach([1=>'fan',2=>'fan',3=>'admin',4=>'fan',5=>'manager',6=>'producer',7=>'fan',8=>'fan'] as $id=>$role){
    $insert->execute([$id,'private-email-'.$id.'@example.test','Usage Owner '.$id,$role,$id===4?0:1,
        'private-password-canary-'.$id,'private-avatar-'.$id]);
}
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(80),name VARCHAR(120),description TEXT,
    ai_tokens_monthly BIGINT,trial_tokens BIGINT,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key VARCHAR(120),is_enabled INTEGER,limit_value BIGINT,
    metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status VARCHAR(30),
    assignment_source VARCHAR(40),starts_at DATETIME,ends_at DATETIME,current_period_start DATETIME,current_period_end DATETIME,
    ai_token_override BIGINT,period_sequence INTEGER,package_snapshot_json TEXT,metadata_json TEXT,updated_at DATETIME)');
$pdo->exec("CREATE TABLE user_entitlement_grants(id $auto,user_id INTEGER,capability_key VARCHAR(120),is_enabled INTEGER,
    limit_value BIGINT,status VARCHAR(30),starts_at DATETIME,ends_at DATETIME)");
$pdo->exec("CREATE TABLE ai_usage_ledger(id $auto,user_id INTEGER,subscription_id INTEGER,scope VARCHAR(60),provider VARCHAR(40),
    model VARCHAR(120),input_tokens BIGINT,output_tokens BIGINT,total_tokens BIGINT,credit_tokens_used BIGINT,
    package_tokens_used BIGINT,trace_id VARCHAR(120),request_key VARCHAR(160) UNIQUE,created_at DATETIME)");
$pdo->exec("CREATE TABLE ai_token_credits(id $auto,user_id INTEGER,remaining_amount BIGINT,expires_at DATETIME)");
$pdo->exec("CREATE TABLE ai_token_reservations(id $auto,user_id INTEGER,subscription_id INTEGER,scope VARCHAR(60),
    reserved_tokens BIGINT,expires_at DATETIME)");
$pdo->exec("CREATE TABLE subscription_audit_log(id $auto,user_id INTEGER,action VARCHAR(80))");
$pdo->exec("CREATE TABLE ai_execution_ledger(id $auto,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,
    cloud_ledger_id BIGINT UNIQUE,trace_id VARCHAR(120) DEFAULT '',source VARCHAR(40),provider VARCHAR(80),model VARCHAR(160),
    input_tokens BIGINT DEFAULT 0,output_tokens BIGINT DEFAULT 0,total_tokens BIGINT DEFAULT 0,cloud_tokens_charged BIGINT DEFAULT 0,
    estimated_cost_micros BIGINT,cost_currency VARCHAR(3) DEFAULT 'USD',cost_rate_source VARCHAR(40) DEFAULT 'unconfigured',
    homeserver_state VARCHAR(30) DEFAULT 'not_used',fallback_used INTEGER DEFAULT 0,failure_class VARCHAR(40) DEFAULT 'none',
    latency_ms INTEGER DEFAULT 0,run_id INTEGER,created_at DATETIME)");
vp3_ai_service_usage_ensure_schema_v1($pdo);
vp3_specialist_management_ensure_schema_v1($pdo);
$pdo->exec("INSERT INTO settings VALUES('private_api_key','private-key-canary'),('private_soul_text','private-soul-canary')");
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'usage-fixture','Five specialists','Usage fixture',1000,0,0,0,1,1)");
$pdo->exec("INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),(1,'specialists.extra_slots',1,5,NULL)");
$start=gmdate('Y-m-d H:i:s',time()-86400*2);
$end=gmdate('Y-m-d H:i:s',time()+86400*28);
$at=gmdate('Y-m-d H:i:s',time()-60);
$expired=gmdate('Y-m-d H:i:s',time()-3600);
$query=$pdo->prepare('INSERT INTO user_subscriptions VALUES(?,?,1,?,?,?,NULL,?,?,NULL,7,NULL,?,?)');
foreach([1,2,4,5,6,7] as $id){
    $query->execute([$id,$id,$id===7?'complimentary':'active',$id===7?'complimentary':'stripe',
        $start,$start,$id===7?$expired:$end,'private-subscription-metadata-canary',$at]);
}
$debit=static function(int $id,int $owner,int $package,int $credits,int $input,int $output,string $key)use($pdo,$at):void{
    $pdo->prepare('INSERT INTO ai_usage_ledger VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$owner,$owner,'fixture','openai','fixture-model',$input,$output,$input+$output,$credits,$package,
            'private-trace-canary',$key,$at]);
};
$debit(1,1,100,25,100,25,'fixture:linked-coding');
$debit(2,1,40,0,40,0,'fixture:linked-ob1');
$debit(3,1,60,0,50,10,'fixture:legacy');
$debit(4,2,777,0,700,77,'fixture:other-owner');
$debit(5,4,321,0,300,21,'fixture:inactive-owner');
$debit(6,7,80,0,60,20,'fixture:due-owner');
$execution=static function(int $owner,array $changes=[])use($pdo,$at):void{
    $row=array_replace(['user_id'=>$owner,'agent_id'=>991,'conversation_id'=>992,'cloud_ledger_id'=>null,
        'trace_id'=>'private-trace-canary','source'=>'vp3_cloud','provider'=>'openai','model'=>'fixture-model',
        'input_tokens'=>100,'output_tokens'=>25,'total_tokens'=>125,'cloud_tokens_charged'=>0,'estimated_cost_micros'=>400,
        'cost_currency'=>'USD','cost_rate_source'=>'config:openai:fixture-model','homeserver_state'=>'not_used',
        'fallback_used'=>0,'failure_class'=>'none','latency_ms'=>10,'run_id'=>993,'created_at'=>$at,
        'service_key'=>'initiative','service_stage'=>'private-stage-canary','credential_source'=>'system',
        'service_status'=>'completed','usage_known'=>1,'usage_split_known'=>1,
        'provider_request_id'=>'private-provider-request-canary','is_background'=>0,
        'specialist_key'=>'coding','specialist_soul_revision'=>hash('sha256','private-soul-revision-canary'),'specialist_soul_version'=>7],$changes);
    $pdo->prepare('INSERT INTO ai_execution_ledger('.implode(',',array_keys($row)).') VALUES('
        .implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
};
$execution(1,['cloud_ledger_id'=>1,'cloud_tokens_charged'=>125]);
$execution(1,['specialist_key'=>'gmail','source'=>'user_provider','credential_source'=>'own_key',
    'input_tokens'=>50,'output_tokens'=>10,'total_tokens'=>60,'estimated_cost_micros'=>180]);
$execution(1,['specialist_key'=>'research','source'=>'homeserver_local','credential_source'=>'','provider'=>'local',
    'input_tokens'=>900,'output_tokens'=>100,'total_tokens'=>1000,'estimated_cost_micros'=>0,'cost_rate_source'=>'local_zero']);
$execution(1,['specialist_key'=>'research','service_status'=>'pending','usage_known'=>0,'usage_split_known'=>0,
    'input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'estimated_cost_micros'=>null,'cost_rate_source'=>'unknown_usage']);
$execution(1,['service_status'=>'rejected','usage_known'=>0,'usage_split_known'=>0,
    'input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,'estimated_cost_micros'=>0,'cost_rate_source'=>'provider_rejected']);
$execution(1,['specialist_key'=>'research','model'=>'unpriced','input_tokens'=>10,'output_tokens'=>5,
    'total_tokens'=>15,'estimated_cost_micros'=>null,'cost_rate_source'=>'unconfigured']);
$execution(1,['specialist_key'=>'','cloud_ledger_id'=>2,'cloud_tokens_charged'=>40,'input_tokens'=>40,'output_tokens'=>0,
    'total_tokens'=>40,'estimated_cost_micros'=>80]);
$execution(1,['specialist_key'=>'gmail','source'=>'user_provider','credential_source'=>'own_key','service_status'=>'failed',
    'usage_known'=>0,'usage_split_known'=>0,'input_tokens'=>0,'output_tokens'=>0,'total_tokens'=>0,
    'estimated_cost_micros'=>null,'cost_rate_source'=>'unknown_usage']);
$execution(2,['cloud_ledger_id'=>4,'cloud_tokens_charged'=>777,'model'=>'other-owner-only-model',
    'input_tokens'=>700,'output_tokens'=>77,'total_tokens'=>777,'estimated_cost_micros'=>2016]);
$execution(4,['cloud_ledger_id'=>5,'cloud_tokens_charged'=>321,'input_tokens'=>300,'output_tokens'=>21,
    'total_tokens'=>321,'estimated_cost_micros'=>768]);
$execution(7,['cloud_ledger_id'=>6,'cloud_tokens_charged'=>80,'input_tokens'=>60,'output_tokens'=>20,
    'total_tokens'=>80,'estimated_cost_micros'=>280]);
$execution(8,['source'=>'user_provider','credential_source'=>'own_key','input_tokens'=>10,'output_tokens'=>0,
    'total_tokens'=>10,'estimated_cost_micros'=>20]);
$pdo->prepare("INSERT INTO ai_token_credits(user_id,remaining_amount,expires_at) VALUES(1,150,NULL),(7,30,NULL),(8,900,NULL)")->execute();
$pdo->prepare("INSERT INTO ai_token_reservations(user_id,subscription_id,scope,reserved_tokens,expires_at) VALUES(1,1,'fixture',50,?),(1,1,'fixture',900,?)")
    ->execute([$end,$expired]);
$pdo->exec("INSERT INTO subscription_audit_log(user_id,action) VALUES(7,'fixture')");

if($mysql){
    // These retained admin ledgers have native SQL/FK schemas. Install them in
    // test setup, then let the actual page read them using SELECT-only authority.
    require_once $root.'/includes/user-agent-system-v236.php';
    require_once $root.'/includes/user-data-usage-v236.php';
    require_once $root.'/includes/shared-knowledge-index-v236.php';
    $pdo->exec('CREATE TABLE chat_conversations(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED NOT NULL,
        user_agent_id BIGINT UNSIGNED NULL,updated_at DATETIME)');
    $pdo->exec('CREATE TABLE knowledge_items(id INT UNSIGNED PRIMARY KEY,title VARCHAR(190) NOT NULL)');
    user_agent_system_ensure_schema_v236($pdo);
    user_data_usage_ensure_schema_v236($pdo);
    shared_knowledge_index_ensure_schema_v236($pdo);
    $pdo->exec("INSERT INTO user_agents(id,owner_user_id,agent_key,display_name,instructions)
        VALUES(991,1,'retained-fixture','Retained ledger agent','private-agent-instructions-canary')");
    $pdo->prepare('INSERT INTO chat_conversations VALUES(992,1,991,?)')->execute([$at]);
    $pdo->exec("INSERT INTO knowledge_items VALUES(501,'Retained knowledge item')");
    $pdo->prepare("INSERT INTO shared_knowledge_index(knowledge_id,owner_user_id,source_version_hash,title,topic_tags)
        VALUES(501,1,?,'Retained knowledge item','fixture')")->execute([hash('sha256','retained-index')]);
    user_data_usage_log_v236($pdo,['kind'=>'user_agent','owner_user_id'=>1,'viewer_user_id'=>1,
        'agent_id'=>991,'display_name'=>'Retained retrieval agent'],1,'knowledge','501',
        'Retained knowledge reading','fixture.retained-ledger',992);
    if((int)$pdo->query('SELECT COUNT(*) FROM user_data_retrieval_log')->fetchColumn()!==1){
        throw new RuntimeException('The retained retrieval fixture must be recorded through its canonical writer.');
    }
    $pdo->exec("CREATE TABLE notifications(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id INT UNSIGNED NOT NULL,
        type VARCHAR(50) NOT NULL DEFAULT 'general',title VARCHAR(190) NOT NULL,body VARCHAR(500) NOT NULL DEFAULT '',
        target_url VARCHAR(500) NOT NULL DEFAULT '',source_type VARCHAR(80) NOT NULL DEFAULT '',source_id BIGINT UNSIGNED NULL,
        is_read TINYINT NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL)");
    $pdo->exec("CREATE TABLE agent_tool_history(id BIGINT UNSIGNED PRIMARY KEY,user_id INT UNSIGNED NOT NULL,
        tool_key VARCHAR(120),request_text TEXT,status VARCHAR(30),result_json TEXT,created_at DATETIME)");
    $pdo->prepare("INSERT INTO agent_tool_history VALUES(701,3,'memory.save','Unseen retained tool activity','success','{}',?)")->execute([$at]);
    $pdo->prepare("INSERT INTO notifications(user_id,title,body,source_type,source_id,created_at)
        VALUES(3,'Stored header notice','Already recorded notification','fixture_existing',702,?)")->execute([$at]);
}

$readDsn=$mysql?$dsn.';dbname='.$database:'sqlite:file:'.$root.'/usage.sqlite?mode=ro';
if($mysql){
    $pdo->exec('CREATE USER '.$pdo->quote($reader)."@'%' IDENTIFIED BY ".$pdo->quote($readerPassword));
    $pdo->exec('GRANT SELECT ON '.$database.'.* TO '.$pdo->quote($reader)."@'%'");
}
$config=['db'=>['dsn'=>$readDsn,'user'=>$mysql?$reader:'','pass'=>$mysql?$readerPassword:''],
    'site'=>['name'=>'Isolated usage test','email'=>'fixture@example.test','base_path'=>'','send_contact_email'=>false],
    'ai_cost_rates'=>['openai:fixture-model'=>['input_per_million_usd'=>2,'output_per_million_usd'=>8]],
    'private_provider_key'=>'private-config-canary'];
file_put_contents($root.'/config.php',"<?php\nreturn ".var_export($config,true).";\n");
$readonly=new PDO($readDsn,$mysql?$reader:null,$mysql?$readerPassword:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$rejected=false;
try{$readonly->exec('UPDATE users SET id=id WHERE id=1');}catch(PDOException $error){$rejected=true;}
if(!$rejected)throw new RuntimeException('The HTTP database credential must reject writes.');
if(!is_dir($root.'/sessions'))mkdir($root.'/sessions',0700,true);
$sessions=[];
foreach([1,2,3,4,5,6,7,8] as $owner)$sessions[$owner]=usage_http_session($owner);
echo json_encode(['sessions'=>$sessions,'snapshot'=>usage_http_snapshot(),'window'=>['start'=>$start,'end'=>$end,'due_end'=>$expired],
    'readonly_enforced'=>true],JSON_THROW_ON_ERROR);
