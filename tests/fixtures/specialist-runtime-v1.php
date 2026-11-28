<?php
declare(strict_types=1);

// Real subscription composition, real management persistence and private Soul files.
$runtimeFixtureRoot=sys_get_temp_dir().'/vp3-specialist-runtime-'.bin2hex(random_bytes(8));
mkdir($runtimeFixtureRoot,0700,true);
define('STONEFELLOW_ROOT',$runtimeFixtureRoot);
register_shutdown_function(static function()use($runtimeFixtureRoot):void{
    if(!is_dir($runtimeFixtureRoot))return;
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($runtimeFixtureRoot,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir()&&!$file->isLink())rmdir($file->getPathname());else unlink($file->getPathname());}
    rmdir($runtimeFixtureRoot);
});
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));
function db():PDO{return $GLOBALS['pdo'];}
function table_exists(string $table):bool{$q=db()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return $q->fetchColumn()!==false;}
function has_permission(string $key,?array $user=null):bool{return !empty($user['is_active'])&&($key!=='users.manage'||($user['role']??'')==='admin');}
function vp3_participant_scope_v1():mixed{return $GLOBALS['runtimeParticipant']??null;}
function setting(string $key,mixed $fallback=''):mixed{$q=db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');$q->execute([$key]);$value=$q->fetchColumn();return $value===false?$fallback:$value;}
require_once dirname(__DIR__,2).'/includes/subscription-schema.php';
require_once dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__,2).'/includes/subscription-access.php';
require_once dirname(__DIR__,2).'/includes/agent-brain-v82.php';
require_once dirname(__DIR__,2).'/includes/agent-specialist-runtime-v1.php';
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER)');
$pdo->exec("INSERT INTO users VALUES(1,'member',1),(2,'member',1),(3,'admin',1)");
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER)');
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'runtime','Runtime fixture','Runtime fixture',1000,0,0,0,1,1)");
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,package_id INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME)');
$pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME)');
foreach(['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table)$pdo->exec('CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
$capabilities=['main_ai.access'=>true,'profile_agent.access'=>true,'transcription.access'=>true,'specialists.extra_slots'=>true];
foreach(vp3_specialist_catalog_v1() as $definition)if($definition['capability_key']!==null)$capabilities[$definition['capability_key']]=true;
foreach(array_keys($capabilities) as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?30:null]);
foreach([1,2] as $id)$pdo->prepare("INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(?,1,'active',?)")->execute([$id,gmdate('Y-m-d H:i:s',time()-100)]);
function sr_user(int $id=1):array{$q=db()->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);return $q->fetch();}
function sr_edit(string $id,array $changes,int $owner=1):array{$user=sr_user($owner);$state=vp3_specialist_management_state_v1(db(),$user);return vp3_specialist_management_update_v1(db(),$user,$id,$state['revision'],$changes);}
function sr_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);$GLOBALS['runtimeChecks']=($GLOBALS['runtimeChecks']??0)+1;echo 'PASS '.$label.PHP_EOL;}
function sr_reject(callable $work,string $label,int $code=403):Throwable{try{$work();}catch(Throwable $error){sr_check($error->getCode()===$code,$label.' ('.get_class($error).')');return $error;}throw new RuntimeException('Expected rejection: '.$label);}

