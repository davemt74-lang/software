<?php
declare(strict_types=1);

// Real disposable MariaDB/MySQL only. No named user or production schema is used.
if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args','1');
$dsn = getenv('VP3_CONNECTION_MYSQL_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:')) throw new RuntimeException('Missing disposable database.');
$opts = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
         PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$pdo = new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',getenv('VP3_CONNECTION_MYSQL_PASSWORD'),$opts);
$name = 'hs_read_'.bin2hex(random_bytes(7));
define('STONEFELLOW_ROOT',sys_get_temp_dir().'/'.$name);
mkdir(STONEFELLOW_ROOT,0700);
$pdo->exec("CREATE DATABASE $name");
register_shutdown_function(static function() use($pdo,$name) {
    $pdo->exec("DROP USER IF EXISTS '$name'@'%'");
    $pdo->exec("DROP DATABASE $name");
    @unlink(STONEFELLOW_ROOT.'/private/homeserver-vp3.key');
    @rmdir(STONEFELLOW_ROOT.'/private');
    @rmdir(STONEFELLOW_ROOT);
});
$pdo->exec("USE $name");
function db(): PDO {return $GLOBALS['pdo'];}
function ready_check(bool $condition,string $label): void {
    if (!$condition) throw new LogicException($label);
    echo "PASS $label\n";
}
foreach (['homeserver-vp3','homeserver-https-relay-v1300','homeserver-scheduling-connector-v620',
          'homeserver-commerce-agent-v1000','homeserver-workspace-sync-v1','homeserver-transient-schema-v1',
          'homeserver-readiness-r7'] as $module) require_once __DIR__."/../includes/$module.php";

function r7_schema(PDO $pdo): void {
    homeserver_https_v1300_ensure_schema($pdo);
    homeserver_transient_schema_ensure_v1($pdo);
    homeserver_scheduling_v620_ensure_schema($pdo);
    homeserver_commerce_agent_v1000_ensure_schema($pdo);
    workspace_sync_schema_v1($pdo);
}
$pipe = null;
if (($argv[1] ?? '') === '--fixture-fd' && (int)$argv[2]>=3) {
    $pipe=fopen('php://fd/'.(int)$argv[2],'r+');
    if (!$pipe) throw new RuntimeException('Missing test channel.');
}
$bearer = $pipe ? trim((string)fgets($pipe)) : 'test-local';
if (!$bearer) throw new RuntimeException('Missing test app.');
function r7_known_request(string $secret,string $device,string $version):void {
    global $pipe,$bearer;
    $session=homeserver_https_v1300_authenticate($secret,$device);
    $id=homeserver_https_v1300_queue(1,$pipe?'memory.read':'agent.chat',$pipe?[]:['message'=>'disposable']);
    $delivered=homeserver_https_v1300_poll($session,['version'=>$version]);
    ready_check(count($delivered['requests'])===1 && $delivered['requests'][0]['bearer_token']===$bearer
        && $delivered['requests'][0]['request_id']===$id,'Known request using saved identity '.$version);
    if ($pipe) {
        fwrite($pipe,json_encode($delivered['requests'][0],JSON_THROW_ON_ERROR)."\n");
        $reply=json_decode((string)fgets($pipe),true,64,JSON_THROW_ON_ERROR);
        homeserver_https_v1300_poll($session,['version'=>$version,'results'=>[['request_id'=>$id]+$reply]]);
        $records=homeserver_https_v1300_wait($id,3000)['items'];
        ready_check(array_column($records,'content','memory_key')['r7']==='confirmed','Loopback record through Cloud queue');
        return;
    }
    homeserver_https_v1300_poll($session,['version'=>$version,'results'=>[
        ['request_id'=>$id,'ok'=>true,'status'=>200,'payload'=>['reply'=>'verified']]]]);
    ready_check(homeserver_https_v1300_wait($id,2000)['reply']==='verified','Synthetic reply '.$version);
}
echo 'Database '.$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)."\n";
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INT NOT NULL) ENGINE=InnoDB');
$pdo->exec('INSERT INTO users VALUES (1,1)');
ready_check(!homeserver_readiness_r7($pdo)['ready'],'Empty schema fails closed');
r7_schema($pdo);
$pdo->beginTransaction();
$report=homeserver_readiness_r7($pdo);
ready_check($report['ready'] && $pdo->inTransaction(),'Clean schema, no implicit DDL commit');
$pdo->rollBack();
$secret=homeserver_https_v1300_token();
$device='hs-'.str_repeat('a',24);
$pdo->prepare("INSERT INTO homeserver_connections(user_id,device_id,status,homeserver_token_enc)
 VALUES(1,?,'paired',?)")->execute([$device,homeserver_vp3_encrypt($bearer)]);
$pdo->prepare("INSERT INTO homeserver_https_sessions(user_id,device_id,status,session_token_hash,last_seen_at)
 VALUES(1,?,'active',?,UTC_TIMESTAMP())")->execute([$device,hash('sha256',$secret)]);
$pdo->exec('ALTER TABLE homeserver_https_requests DROP INDEX idx_homeserver_https_transient_expiry, DROP COLUMN transient_context');
ready_check(homeserver_readiness_r7($pdo)['blockers']===['private_inference']
    && !homeserver_https_v1300_transient_ready($pdo),'Legacy transient column missing, transport distinct');
r7_known_request($secret,$device,'2.2');
$pdo->exec('ALTER TABLE homeserver_https_requests ADD COLUMN transient_context TINYINT NOT NULL DEFAULT 0');
ready_check(homeserver_readiness_r7($pdo)['features']['private_inference']['blockers']===['index_or_engine'],
            'Interrupted extension upgrade with missing index');
$pdo->exec('DROP TABLE homeserver_connector_grants');
ready_check(homeserver_readiness_r7($pdo)['blockers']===['private_inference','scheduling','commerce'],
            'Missing grant schema isolates both reverse connectors');
for ($pass=1;$pass<=2;$pass++) {
    r7_schema($pdo);
    ready_check(homeserver_readiness_r7($pdo)['ready'],"Upgrade $pass completed");
    r7_known_request($secret,$device,$pass===1?'2.2':'2.4');
}
$pdo->exec("CREATE USER '$name'@'%' IDENTIFIED BY '$name'");
$pdo->exec("GRANT SELECT ON $name.homeserver_connections TO '$name'@'%'");
$limited=new PDO(preg_replace('/dbname=[^;]+/','dbname='.$name,$dsn),$name,$name,$opts);
$public=homeserver_readiness_public_r7($limited);
ready_check(!$public['ready'] && $public['features']['connection'] && !$public['features']['https']
    && !str_contains(json_encode($public),$name),'Read denied, safe per-feature output');
try {
    homeserver_https_v1300_transient_ready($limited);
    throw new LogicException('Denied column read enabled fallback');
} catch (RuntimeException $e) {
    ready_check($e->getCode()===503 && $e->getPrevious()===null,'Denied read never enters legacy mode');
}
$pdo->exec('ALTER TABLE homeserver_scheduling_idempotency DROP INDEX uq_hs_sched_idempotency, ADD INDEX uq_hs_sched_idempotency (user_id,operation,idempotency_key)');
ready_check(homeserver_readiness_r7($pdo)['blockers']===['scheduling'],'Wrong uniqueness blocks only scheduling');
