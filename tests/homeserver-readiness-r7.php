<?php
declare(strict_types=1);

// Real disposable MariaDB/MySQL only. No named user or production schema is used.
if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args','1');
$dsn = getenv('VP3_CONNECTION_MYSQL_DSN');
if (!$dsn || !str_starts_with($dsn,'mysql:')) throw new RuntimeException('Missing disposable database.');
$opts = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
         PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$pdo = new PDO($dsn,getenv('VP3_CONNECTION_MYSQL_USER') ?: 'root',getenv('VP3_CONNECTION_MYSQL_PASSWORD') ?: '',$opts);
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
echo 'Database '.$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)."\n";
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active INT NOT NULL) ENGINE=InnoDB');
$pdo->exec('INSERT INTO users VALUES (1,1)');
ready_check(!homeserver_readiness_r7($pdo)['ready'],'Empty schema fails closed');
r7_schema($pdo);
$pdo->beginTransaction();
$report=homeserver_readiness_r7($pdo);
ready_check($report['ready'] && $pdo->inTransaction(),'Clean schema, no implicit DDL commit');
$pdo->rollBack();
$pdo->exec('DROP TABLE homeserver_connector_grants');
ready_check(homeserver_readiness_public_r7($pdo)['blockers']===['scheduling','commerce'],
            'Legacy installation without grants isolates both reverse connectors');
r7_schema($pdo);
$pdo->exec('ALTER TABLE homeserver_connector_grants ADD INDEX grant_owner(user_id), DROP PRIMARY KEY');
ready_check(homeserver_readiness_public_r7($pdo)['blockers']===['scheduling','commerce'],
            'Duplicate grants cannot authorize either connector');
$pdo->exec('ALTER TABLE homeserver_connector_grants ADD PRIMARY KEY (user_id,connector)');
ready_check(homeserver_readiness_r7($pdo)['ready'],'Restored grant uniqueness');
$pdo->exec('ALTER TABLE homeserver_https_requests DROP INDEX idx_homeserver_https_transient_expiry, DROP COLUMN transient_context');
$report=homeserver_readiness_public_r7($pdo);
ready_check($report['blockers']===['private_inference'] && $report['features']['https']
    && !$report['features']['private_inference'],'Legacy transient column missing, transport distinct');
ready_check(!homeserver_https_v1300_transient_ready($pdo),
    'Legacy MySQL or MariaDB reports the missing migration without a service error');
$pdo->exec('ALTER TABLE homeserver_https_requests ADD COLUMN transient_context TINYINT NOT NULL DEFAULT 0');
ready_check(homeserver_readiness_r7($pdo)['features']['private_inference']['blockers']===['index_or_engine'],
            'Interrupted extension upgrade with missing index');
$pdo->exec('DROP TABLE homeserver_scheduling_tokens');
ready_check(homeserver_readiness_r7($pdo)['blockers']===['private_inference','scheduling'],
            'Missing scheduling tokens isolate scheduling from commerce');
for ($pass=1;$pass<=2;$pass++) {
    r7_schema($pdo);
    ready_check(homeserver_readiness_r7($pdo)['ready'],"Upgrade $pass completed");
}
$pdo->exec("CREATE USER '$name'@'%' IDENTIFIED BY '$name'");
$pdo->exec("GRANT SELECT ON $name.homeserver_connections TO '$name'@'%'");
$limitedDsn=preg_replace('/dbname=[^;]*;/','',$dsn.';').'dbname='.$name;
$limited=new PDO($limitedDsn,$name,$name,$opts);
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
