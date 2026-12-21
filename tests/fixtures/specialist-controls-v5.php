<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__,2).'/includes/agent-media-stoneward-v1.php';
function subscription_schema_ready(?PDO $pdo=null):bool{return table_exists('subscription_packages');}
function subscription_is_internal_admin(?array $user=null):bool{return ($user['role']??'')==='admin';}
function subscription_current_for_user_id(int $owner,?PDO $pdo=null,bool $lock=false):?array{
    $q=($pdo??db())->prepare("SELECT s.*,p.name package_name FROM user_subscriptions s JOIN subscription_packages p ON p.id=s.package_id WHERE user_id=? AND status='active' AND starts_at<=CURRENT_TIMESTAMP AND (ends_at IS NULL OR ends_at>CURRENT_TIMESTAMP) ORDER BY s.id DESC LIMIT 1");$q->execute([$owner]);return $q->fetch()?:null;
}
function subscription_current(?array $user=null):?array{return $user?subscription_current_for_user_id((int)$user['id']):null;}
function subscription_entitlement_row(int $package,string $key):?array{$q=db()->prepare('SELECT is_enabled,limit_value,metadata_json FROM package_entitlements WHERE package_id=? AND capability_key=?');$q->execute([$package,$key]);return $q->fetch()?:null;}
function si_edit(string $id,array $changes):void{$state=vp3_specialist_management_state_v1(db(),$GLOBALS['one']);vp3_specialist_management_update_v1(db(),$GLOBALS['one'],$id,$state['revision'],$changes);}
if(!table_exists('settings'))$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
$pdo->exec('CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,name TEXT)');
$pdo->exec("INSERT INTO subscription_packages VALUES(1,'Initiative fixture')");
$pdo->exec('CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key))');
$pdo->exec('CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$pdo->exec("INSERT INTO user_subscriptions VALUES(1,1,1,'active','2020-01-01',NULL),(2,2,1,'active','2020-01-01',NULL)");
$pdo->exec('CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at TEXT,ends_at TEXT)');
$keys=['main_ai.access'=>true,'specialists.extra_slots'=>true,'profile_agent.access'=>true,'transcription.access'=>true];
foreach(vp3_specialist_catalog_v1() as $definition)if($definition['capability_key']!==null)$keys[$definition['capability_key']]=true;
foreach(array_keys($keys) as $key)$pdo->prepare('INSERT INTO package_entitlements VALUES(1,?,1,?,NULL)')->execute([$key,$key==='specialists.extra_slots'?30:null]);
$GLOBALS['profileSpecialistCapabilities']['profile_agent.access']=true;
vp3_specialist_management_ensure_schema_v1($pdo);
