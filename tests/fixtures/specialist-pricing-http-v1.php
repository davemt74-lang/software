<?php
declare(strict_types=1);

// CLI-only setup for the real pricing HTTP/browser suites. Copy production
// includes/API into VP3_PRICING_HTTP_ROOT before calling setup. Set
// VP3_PRICING_HTTP_MYSQL=1 and VP3_PRICING_HTTP_DATABASE=vp3_pricing_http_<12hex>
// for native SQL; the standard VP3_TEST_MYSQL_* variables select a test server.
// The generated config selects reader (default), writer (settings writes only),
// or page (normal package editor) with server env VP3_PRICING_HTTP_ROLE.
// Actions: setup, snapshot, session <id>, sql <statement>, hold-package <id>,
// blocked, cleanup. Sessions expose cookie/binding/csrf for actual PHP auth.
if(PHP_SAPI!=='cli')throw new RuntimeException('Use the isolated pricing fixture runner.');
$root=(string)getenv('VP3_PRICING_HTTP_ROOT');
$mysql=getenv('VP3_PRICING_HTTP_MYSQL')==='1';
$database=(string)getenv('VP3_PRICING_HTTP_DATABASE');
if($root===''||!is_dir($root)||($mysql&&!preg_match('/\Avp3_pricing_http_[a-f0-9]{12}\z/D',$database))){
    throw new RuntimeException('Choose an isolated pricing fixture.');
}
$suffix=$mysql?substr($database,-12):'';
$roles=['reader'=>'vp3pr_'.$suffix,'writer'=>'vp3pw_'.$suffix,'page'=>'vp3pp_'.$suffix];
$dsn=$mysql?(string)getenv('VP3_TEST_MYSQL_DSN'):'sqlite:'.$root.'/pricing.sqlite';
if($mysql)$dsn=preg_replace('/;?dbname=[^;]*/i','',$dsn)??$dsn;
$adminUser=$mysql?(getenv('VP3_TEST_MYSQL_USER')?:'root'):null;
$adminPassword=$mysql?(getenv('VP3_TEST_MYSQL_PASS')?:''):null;
$pdo=$GLOBALS['pricingHttpDb']=new PDO($dsn,$adminUser,$adminPassword,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
function db():PDO{return $GLOBALS['pricingHttpDb'];}
define('STONEFELLOW_ROOT',$root);
require_once $root.'/includes/functions.php';
require_once $root.'/includes/permissions.php';
require_once $root.'/includes/auth.php';
require_once $root.'/includes/subscriptions.php';
require_once $root.'/includes/agent-specialist-management-http-v1.php';

$action=$argv[1]??'';
if($action==='cleanup'){
    if($mysql){
        $pdo->exec('DROP DATABASE IF EXISTS '.$database);
        foreach($roles as $role)$pdo->exec('DROP USER IF EXISTS '.$pdo->quote($role)."@'%'");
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

function pricing_http_session(int $owner):array
{
    $q=db()->prepare('SELECT id,password_hash FROM users WHERE id=?');$q->execute([$owner]);$user=$q->fetch();
    if(!$user)throw new RuntimeException('Fixture account missing.');
    session_save_path(STONEFELLOW_ROOT.'/sessions');
    session_id('pricing-'.bin2hex(random_bytes(16)));session_start();
    $csrf=bin2hex(random_bytes(32));
    $_SESSION=['user_id'=>$owner,'auth_password_fingerprint'=>auth_password_fingerprint($owner,(string)$user['password_hash']),
        'csrf_token'=>$csrf];
    $session=session_id();$binding=vp3_specialist_management_http_binding_v1(['id'=>$owner],$session,$csrf);
    session_write_close();
    return ['cookie'=>'PHPSESSID='.$session,'binding'=>$binding,'csrf'=>$csrf];
}

function pricing_http_snapshot():array
{
    $pdo=db();$mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $names=$pdo->query($mysql
        ?'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME'
        :"SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $tables=[];$settings=[];
    foreach($names as $name){
        if(!preg_match('/\A[a-z0-9_]+\z/D',$name))throw new RuntimeException('Unexpected fixture table.');
        $rows=$pdo->query('SELECT * FROM '.$name)->fetchAll(PDO::FETCH_ASSOC);
        if($name==='settings'){
            foreach($rows as $row)$settings[$row['setting_key']]=$row['setting_value'];
            ksort($settings,SORT_STRING);
        }
        $encoded=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$rows);
        sort($encoded,SORT_STRING);$tables[$name]=hash('sha256',json_encode($encoded,JSON_THROW_ON_ERROR));
    }
    return ['hash'=>hash('sha256',json_encode($tables,JSON_THROW_ON_ERROR)),'tables'=>$tables,'settings'=>$settings,
        'due'=>$pdo->query('SELECT current_period_start,current_period_end,period_sequence,package_snapshot_json FROM user_subscriptions WHERE user_id=7')->fetch()];
}
if($action==='snapshot'){echo json_encode(pricing_http_snapshot(),JSON_THROW_ON_ERROR);exit;}
if($action==='session'){echo json_encode(pricing_http_session((int)($argv[2]??0)),JSON_THROW_ON_ERROR);exit;}
if($action==='sql'){
    $q=$pdo->query($argv[2]??'');echo json_encode($q->columnCount()>0?$q->fetchAll(PDO::FETCH_ASSOC):[],JSON_THROW_ON_ERROR);exit;
}
if($action==='hold-package'){
    if(!$mysql)throw new RuntimeException('Use native row locks.');
    $pdo->beginTransaction();$q=$pdo->prepare('SELECT id FROM subscription_packages WHERE id=? FOR UPDATE');
    $q->execute([(int)($argv[2]??1)]);
    if($q->fetchColumn()===false)throw new RuntimeException('Choose an existing fixture package.');
    try{echo "locked\n";fflush(STDOUT);if(fread(STDIN,1)==='')throw new RuntimeException('Release the native package lock.');}
    finally{$pdo->rollBack();}
    exit;
}
if($action==='blocked'){
    if(!$mysql)throw new RuntimeException('Use native lock observation.');
    $blocked=0;
    foreach($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process){
        // The fixture still owns the requested row lock. Seeing this exact
        // locking read proves admission; MariaDB may label its wait Statistics
        // and omit it transiently from the cached INNODB_TRX projection.
        if(($process['User']??'')===$roles['writer']&&($process['db']??'')===$database
            &&preg_match('/FROM subscription_packages WHERE id=.*FOR UPDATE\s*$/i',(string)($process['Info']??'')))$blocked++;
    }
    echo json_encode($blocked,JSON_THROW_ON_ERROR);exit;
}
if($action==='hold-policy'){
    if(!$mysql)throw new RuntimeException('Use native policy lock observation.');
    $pdo->exec('LOCK TABLES package_entitlements WRITE');
    try{echo "locked\n";fflush(STDOUT);if(fread(STDIN,1)==='')throw new RuntimeException('Release the native policy lock.');}
    finally{$pdo->exec('UNLOCK TABLES');}
    exit;
}
if($action==='blocked-reader'){
    if(!$mysql)throw new RuntimeException('Use native policy lock observation.');
    $blocked=0;
    foreach($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process){
        if(($process['User']??'')===$roles['reader']&&str_contains(strtolower((string)($process['State']??'')),'lock'))$blocked++;
    }
    echo json_encode($blocked,JSON_THROW_ON_ERROR);exit;
}
if($action==='hold-insert-gate'){
    if(!$mysql)throw new RuntimeException('Use native insert admission.');
    $name='pricing_insert_gate_'.$suffix;
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$name]);
    if((int)$q->fetchColumn()!==1)throw new RuntimeException('Could not acquire the native insert gate.');
    try{echo "locked\n";fflush(STDOUT);if(fread(STDIN,1)==='')throw new RuntimeException('Release the native insert gate.');}
    finally{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$name]);}
    exit;
}
if($action==='blocked-insert-gate'){
    if(!$mysql)throw new RuntimeException('Use native insert observation.');
    $blocked=0;
    foreach($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process){
        // MariaDB reports the trigger DEFINER as User while inside its body;
        // engines also differ in whether Info shows the outer or inner SQL.
        // This isolated database has only our two trigger admission waiters.
        if(($process['db']??'')===$database
            &&str_contains(strtolower((string)($process['State']??'')),'user lock'))$blocked++;
    }
    echo json_encode($blocked,JSON_THROW_ON_ERROR);exit;
}
if($action==='processes'){
    if(!$mysql)throw new RuntimeException('Use native process observation.');
    echo json_encode($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);exit;
}
if($action!=='setup')throw new RuntimeException('Unknown fixture action.');

$auto=$mysql?'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
$userIdType=$mysql?'INT UNSIGNED':'INTEGER';
$pdo->exec('CREATE TABLE settings(setting_key VARCHAR(190) PRIMARY KEY,setting_value TEXT)');
$pdo->exec("CREATE TABLE users(id $userIdType PRIMARY KEY,email VARCHAR(190),display_name VARCHAR(120),role VARCHAR(30),
    is_active INTEGER,password_hash VARCHAR(255),last_login_at DATETIME,avatar_path VARCHAR(255))");
$pdo->exec('CREATE TABLE permissions(permission_key VARCHAR(120) PRIMARY KEY)');
$pdo->exec('CREATE TABLE role_permissions(role VARCHAR(30),permission_key VARCHAR(120),PRIMARY KEY(role,permission_key))');
$pdo->exec("INSERT INTO permissions VALUES('account.access'),('chat.access'),('ai.manage'),('users.manage')");
$pdo->exec("INSERT INTO role_permissions VALUES('fan','account.access'),('fan','chat.access'),
    ('manager','account.access'),('manager','users.manage'),('producer','account.access'),('producer','ai.manage'),
    ('artist','users.manage')");
$insert=$pdo->prepare('INSERT INTO users VALUES(?,?,?,?,?,?,NULL,?)');
foreach([1=>'fan',2=>'manager',3=>'admin',4=>'manager',5=>'producer',6=>'artist',7=>'manager',8=>'manager'] as $id=>$role){
    $insert->execute([$id,'private-email-'.$id.'@example.test','Pricing Account '.$id,$role,$id===4?0:1,
        'private-password-canary-'.$id,'private-avatar-'.$id]);
}
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug VARCHAR(80),name VARCHAR(120),description TEXT,
    monthly_price_cents BIGINT,annual_price_cents BIGINT,ai_tokens_monthly BIGINT,trial_days INTEGER,trial_tokens BIGINT,
    is_trial INTEGER,is_default INTEGER,is_public INTEGER,is_active INTEGER,sort_order INTEGER,created_at DATETIME,updated_at DATETIME)');
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key VARCHAR(120),is_enabled INTEGER,limit_value BIGINT,
    metadata_json TEXT,updated_at DATETIME,PRIMARY KEY(package_id,capability_key))');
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
$pdo->exec("CREATE TABLE ai_execution_ledger(id $auto,user_id INTEGER,source VARCHAR(40),total_tokens BIGINT,
    cloud_tokens_charged BIGINT,estimated_cost_micros BIGINT,created_at DATETIME)");
$pdo->exec("CREATE TABLE package_billing_prices(id $auto,package_id INTEGER,provider_price_id VARCHAR(80),currency VARCHAR(3),unit_amount_cents BIGINT)");
$pdo->exec("CREATE TABLE billing_events(id $auto,event_key VARCHAR(80),payload_json TEXT)");
$at=gmdate('Y-m-d H:i:s',time()-60);$start=gmdate('Y-m-d H:i:s',time()-86400*32);$end=gmdate('Y-m-d H:i:s',time()-3600);
$insert=$pdo->prepare('INSERT INTO subscription_packages VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
foreach([1=>'Two specialist plan',2=>'Zero specialist plan',3=>'Legacy unconfigured',4=>'Trial package',5=>'Second package',6=>'Invalid null slots',7=>'Disabled slot row'] as $id=>$name){
    $insert->execute([$id,'pricing-fixture-'.$id,$name,'Retained package description',2900,30000,10000,14,1000,
        $id===4?1:0,0,1,1,$id*10,$at,$at]);
}
$insert=$pdo->prepare('INSERT INTO package_entitlements VALUES(?,?,?,?,?,?)');
foreach([1,2,4,5,6,7] as $id){
    $insert->execute([$id,'specialists.extra_slots',$id===7?0:1,$id===6?null:($id===2?0:2),'{"specialist_policy_revision":"fixture-epoch-'.$id.'"}',$at]);
    foreach(['coding','gmail','marketing','development'] as $group)$insert->execute([$id,'specialist.'.$group.'.access',1,null,null,$at]);
}
$insert->execute([1,'main_ai.access',1,null,null,$at]);
$pdo->prepare("INSERT INTO user_subscriptions VALUES(7,7,1,'complimentary','complimentary',?,NULL,?,?,NULL,7,NULL,?,?)")
    ->execute([$start,$start,$end,'private-subscription-metadata-canary',$at]);
$pdo->prepare("INSERT INTO user_entitlement_grants(user_id,capability_key,is_enabled,limit_value,status,starts_at,ends_at)
    VALUES(7,'specialists.extra_slots',1,3,'active',?,NULL)")->execute([$start]);
$pdo->prepare("INSERT INTO ai_usage_ledger(user_id,subscription_id,scope,provider,model,input_tokens,output_tokens,total_tokens,
    credit_tokens_used,package_tokens_used,trace_id,request_key,created_at)
    VALUES(7,7,'fixture','openai','private-model-canary',80,20,100,0,100,'private-trace-canary','pricing-ledger-canary',?)")->execute([$at]);
$pdo->prepare('INSERT INTO ai_token_credits(user_id,remaining_amount,expires_at) VALUES(7,900,?)')->execute([$end]);
$pdo->prepare("INSERT INTO ai_token_reservations(user_id,subscription_id,scope,reserved_tokens,expires_at) VALUES(7,7,'fixture',50,?)")->execute([$end]);
$pdo->exec("INSERT INTO subscription_audit_log(user_id,action) VALUES(7,'retained-audit-canary')");
$pdo->prepare("INSERT INTO ai_execution_ledger(user_id,source,total_tokens,cloud_tokens_charged,estimated_cost_micros,created_at)
    VALUES(7,'vp3_cloud',100,100,80,?)")->execute([$at]);
$pdo->exec("INSERT INTO package_billing_prices(package_id,provider_price_id,currency,unit_amount_cents)
    VALUES(1,'private-live-price-canary','usd',2900)");
$pdo->exec("INSERT INTO billing_events(event_key,payload_json) VALUES('private-live-event-canary','{\"invoice\":\"private-invoice-canary\"}')");
$pdo->exec("INSERT INTO settings VALUES('private_api_key','private-key-canary'),('private_soul_text','private-soul-canary')");

$appDsn=$mysql?$dsn.';dbname='.$database:'sqlite:'.$root.'/pricing.sqlite';
$readDsn=$mysql?$appDsn:'sqlite:file:'.$root.'/pricing.sqlite?mode=ro';
$password=bin2hex(random_bytes(24));$dbRoles=[];
foreach($roles as $kind=>$role){
    if($mysql){
        $pdo->exec('CREATE USER '.$pdo->quote($role)."@'%' IDENTIFIED BY ".$pdo->quote($password));
        // MySQL locking reads require SELECT plus LOCK TABLES (or broader DML
        // privileges). Grant the lock capability without permitting package DML.
        $privileges=$kind==='page'?'ALL PRIVILEGES':($kind==='writer'?'SELECT,LOCK TABLES':'SELECT');
        $pdo->exec('GRANT '.$privileges.' ON '.$database.'.* TO '.$pdo->quote($role)."@'%'");
        if($kind==='writer')$pdo->exec('GRANT INSERT,UPDATE ON '.$database.'.settings TO '.$pdo->quote($role)."@'%'");
    }
    $dbRoles[$kind]=['dsn'=>$kind==='reader'?$readDsn:$appDsn,'user'=>$mysql?$role:'','pass'=>$mysql?$password:''];
}
$config=['site'=>['name'=>'Isolated pricing test','email'=>'fixture@example.test','base_path'=>'','send_contact_email'=>false],
    'private_provider_key'=>'private-config-canary'];
file_put_contents($root.'/config.php',"<?php\n\$roles=".var_export($dbRoles,true).";\n\$config=".var_export($config,true).";\n"
    ."\$config['db']=\$roles[getenv('VP3_PRICING_HTTP_ROLE')?:'reader'];\n"
    ."\$config['billing']=['currency'=>getenv('VP3_PRICING_HTTP_CURRENCY')?:'usd'];\nreturn \$config;\n");
$readonly=new PDO($readDsn,$mysql?$roles['reader']:null,$mysql?$password:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$rejected=false;try{$readonly->exec('UPDATE users SET id=id WHERE id=1');}catch(PDOException $error){$rejected=true;}
if(!$rejected)throw new RuntimeException('The preview database credential must reject writes.');
$writerLimited=false;
if($mysql){
    $writer=new PDO($appDsn,$roles['writer'],$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $writerLimited=false;try{$writer->exec('UPDATE subscription_packages SET monthly_price_cents=monthly_price_cents WHERE id=1');}
    catch(PDOException $error){$writerLimited=true;}
    if(!$writerLimited)throw new RuntimeException('The assumptions writer must not update package prices.');
}
if(!is_dir($root.'/sessions'))mkdir($root.'/sessions',0700,true);
$sessions=[];foreach(range(1,8) as $owner)$sessions[$owner]=pricing_http_session($owner);
echo json_encode(['sessions'=>$sessions,'snapshot'=>pricing_http_snapshot(),'readonly_enforced'=>true,
    'writer_limited'=>$writerLimited,'package_id'=>1,'groups'=>['coding','gmail','marketing'],'due_end'=>$end],JSON_THROW_ON_ERROR);
