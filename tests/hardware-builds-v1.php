<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/hardware-builds-v1.php';

$dsn=getenv('VP3_TEST_MYSQL_DSN');
$pdo=$dsn?new PDO($dsn,getenv('VP3_TEST_MYSQL_USER'),getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]):new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($dsn){$database='hardware_builds_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$pdo->exec('DROP DATABASE '.$database));$pdo->exec('USE '.$database);}else $pdo->exec('PRAGMA foreign_keys=ON');
$enabled=true;$participant=null;$checks=0;
function setting(string $key,mixed $default=null):mixed{return $key==='vp3_hardware_builds_enabled_v1'?($GLOBALS['enabled']?'1':'0'):$default;}
function has_permission(string $key,array $user):bool{return ($user['allow']??true)&&in_array($key,['chat.access','account.access'],true);}
function vp3_participant_scope_v1():?array{return $GLOBALS['participant'];}
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);$GLOBALS['checks']++;}
function denied(int $code,callable $work,string $message):void{try{$work();}catch(Throwable $e){check($e->getCode()===$code,$message.' ('.get_class($e).': '.$e->getMessage().')');return;}throw new RuntimeException($message.' was allowed');}
function uuid(int $n):string{return 'ab000000-0000-4000-8000-'.str_pad((string)$n,12,'0',STR_PAD_LEFT);}
function draft():array{return ['name'=>'VP3 private audio build','configuration'=>['board'=>'lyrat','battery'=>'lipo','speaker'=>true,'lcd'=>false,'camera'=>false,'custom_name'=>'My board','custom_width_mm'=>null,'custom_depth_mm'=>null,'component_records'=>[],'custom_components'=>[]],
    'service_mode'=>'self_install','custom_sdk_request'=>'','homeserver_required'=>false,'homeserver_notes'=>''];}
$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL)');$pdo->exec('INSERT INTO users VALUES(1,1),(2,1)');
$a=['id'=>1,'is_active'=>1];$b=['id'=>2,'is_active'=>1];$id=uuid(1);
check(!vp3_hardware_builds_ready_v1($pdo),'Uninstalled schema is reported unavailable');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT);
check(!vp3_hardware_builds_ready_v1($pdo),'Missing storage stays unavailable with silent PDO errors');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
denied(503,fn()=>vp3_hardware_request_v1($pdo,$a,['action'=>'list']),'Normal reads never install schema');
vp3_hardware_builds_install_v1($pdo);vp3_hardware_builds_install_v1($pdo);
check(vp3_hardware_builds_ready_v1($pdo),'Schema installation is repeatable');
check((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===2,'Upgrade preserves populated user records');
$result=vp3_hardware_request_v1($pdo,$a,['action'=>'list']);
check($result['builds']===[]&&count($result['catalog']['kits'])===2&&count($result['catalog']['services'])===3,'Two kits and three SDK service preferences have one catalog');
foreach($result['catalog']['sdk_profiles'] as $profile)check($profile['version']===null&&$profile['artifact']===null,'Unreleased SDK profiles never invent an installer');
$build=vp3_hardware_save_v1($pdo,$a,$id,0,draft());
check($build['revision']===1&&$build['draft']['name']==='VP3 private audio build','An owner creates an account-backed build');
check($build['binding']===['device_id'=>null,'installation_id'=>null,'paired'=>false],'A saved build does not create device authority');
check($build['sdk']['verified_version']===null&&!$build['sdk']['installation_execution_available'],'Build tracking does not claim executable firmware installation');
check(vp3_hardware_save_v1($pdo,$a,$id,0,draft())['revision']===1,'Retrying an identical create is idempotent');
check(count(vp3_hardware_request_v1($pdo,$a,['action'=>'list'])['builds'])===1,'Owner sees the saved build');
check(vp3_hardware_request_v1($pdo,$b,['action'=>'list'])['builds']===[],'Other owners cannot list the build');
denied(404,fn()=>vp3_hardware_request_v1($pdo,$b,['action'=>'get','id'=>$id]),'Cross-account detail is unavailable');
denied(404,fn()=>vp3_hardware_save_v1($pdo,$b,$id,1,draft()),'Cross-account edits are unavailable');
denied(403,fn()=>vp3_hardware_request_v1($pdo,$a+['allow'=>false],['action'=>'list']),'Account and Chat access are required');
$participant=['owner_user_id'=>1];denied(403,fn()=>vp3_hardware_request_v1($pdo,$a,['action'=>'list']),'Participant contexts cannot inspect owner builds');$participant=null;
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');denied(403,fn()=>vp3_hardware_request_v1($pdo,$a,['action'=>'list']),'Live account deactivation overrides a stale user snapshot');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$enabled=false;denied(403,fn()=>vp3_hardware_request_v1($pdo,$a,['action'=>'list']),'The feature can be disabled without changing legacy devices');$enabled=true;
$changed=draft();$changed['name']='Second revision';$build=vp3_hardware_save_v1($pdo,$a,$id,1,$changed);
check($build['revision']===2,'Saving changes advances the revision');
denied(409,fn()=>vp3_hardware_save_v1($pdo,$a,$id,1,draft()),'A stale editor cannot overwrite a newer build');
check(vp3_hardware_save_v1($pdo,$a,$id,1,$changed)['revision']===2,'An immediately retried identical edit is idempotent');
$report=['id'=>uuid(2),'operation'=>'install','version'=>'1.0.0','outcome'=>'succeeded','note'=>'USB flash and audio checked on my bench.'];
$build=vp3_hardware_sdk_event_v1($pdo,$a,$id,2,$report);
check($build['revision']===3&&$build['sdk']['reported_version']==='1.0.0','Successful user reports track the reported version');
check($build['sdk']['verified_version']===null&&$build['sdk']['events'][0]['verified']===false&&$build['sdk']['events'][0]['source']==='user_report','Manual success never becomes device verification');
check(strlen($build['sdk']['events'][0]['report']['hardware_sha256'])===64,'SDK reports bind to the reviewed hardware configuration');
check(vp3_hardware_sdk_event_v1($pdo,$a,$id,2,$report)['revision']===3,'Retrying a report never records the installation twice');
$different=$report;$different['version']='2.0.0';denied(409,fn()=>vp3_hardware_sdk_event_v1($pdo,$a,$id,3,$different),'A report reference cannot be reused for changed contents');
denied(404,fn()=>vp3_hardware_sdk_event_v1($pdo,$b,$id,3,$report),'Other accounts cannot append installation history');
$failed=['id'=>uuid(3),'operation'=>'update','version'=>'1.1.0','outcome'=>'failed','note'=>'Flash interrupted'];$build=vp3_hardware_sdk_event_v1($pdo,$a,$id,3,$failed);
check($build['sdk']['reported_version']==='1.0.0'&&count($build['sdk']['events'])===2,'A failed update preserves the prior reported version and history');
$changed['configuration']['component_records']['part:board|espressif.lyrat-mini.1_2']='installed';$build=vp3_hardware_save_v1($pdo,$a,$id,4,$changed);
check($build['sdk']['reported_version']==='1.0.0','Assembly notes do not invalidate the same hardware installation report');
$changed['configuration']['board']='s31';$changed['configuration']['lcd']=true;$changed['configuration']['camera']=true;
$changed['service_mode']='custom_sdk';$changed['custom_sdk_request']='Need camera streaming and a sensor driver.';$changed['homeserver_required']=true;$changed['homeserver_notes']='Local USB adapter and offline processing.';
$build=vp3_hardware_save_v1($pdo,$a,$id,5,$changed);
check($build['sdk']['reported_version']===null&&count($build['sdk']['events'])===2,'Changing hardware clears current installation claims and preserves history');
check($build['homeserver']['required']&&!$build['homeserver']['execution_available'],'HomeServer requirements are tracked without provisioning a native adapter');
check($build['draft']['service_mode']==='custom_sdk'&&str_contains($build['draft']['custom_sdk_request'],'sensor'),'Custom SDK work is stored as requirements');
$part=['id'=>uuid(7),'name'=>'Temperature sensor <script>','category'=>'sensor','width_mm'=>10.5,'depth_mm'=>12,'height_mm'=>3,'connector'=>'I2C · pinout unverified','notes'=>'Needs a custom driver','sdk_change_required'=>true];
$changed['configuration']['custom_components']=[$part];$build=vp3_hardware_save_v1($pdo,$a,$id,6,$changed);
check($build['draft']['configuration']['custom_components'][0]['width_mm']===10.5,'Additional component dimensions and SDK requirements persist');
denied(0,fn()=>vp3_hardware_draft_v1($changed+['device_id'=>'forged']),'Device identities cannot be written as build fields');
$forged=$changed;$forged['configuration']['verified_sdk_version']='99';denied(0,fn()=>vp3_hardware_draft_v1($forged),'Device-verified state cannot be forged through configuration');
$bad=draft();$bad['configuration']['board']='unknown';denied(0,fn()=>vp3_hardware_draft_v1($bad),'Unknown catalog parts are rejected');
$bad=draft();$bad['configuration']['lcd']=true;denied(0,fn()=>vp3_hardware_draft_v1($bad),'Unsupported native screen options are rejected');
$bad=$changed;$bad['configuration']['custom_components']=[$part,$part];denied(0,fn()=>vp3_hardware_draft_v1($bad),'Duplicate custom component IDs are rejected');
$bad=$changed;$bad['configuration']['custom_components'][0]['width_mm']=INF;denied(0,fn()=>vp3_hardware_draft_v1($bad),'Nonfinite dimensions are rejected');
$bad=$changed;$bad['configuration']['component_records']['part:board|x']='verified';denied(0,fn()=>vp3_hardware_draft_v1($bad),'Manual statuses cannot certify hardware');
$archived=vp3_hardware_request_v1($pdo,$a,['action'=>'archive','id'=>$id,'expected_revision'=>7,'archived'=>true])['build'];
check($archived['archived']&&$archived['revision']===8,'An owner can archive a build reversibly');
check(vp3_hardware_request_v1($pdo,$a,['action'=>'list'])['builds']===[]&&count(vp3_hardware_request_v1($pdo,$a,['action'=>'list','include_archived'=>true])['builds'])===1,'Archived builds can be included explicitly');
denied(409,fn()=>vp3_hardware_save_v1($pdo,$a,$id,8,$changed),'Archived builds cannot be edited');
$restored=vp3_hardware_request_v1($pdo,$a,['action'=>'archive','id'=>$id,'expected_revision'=>8,'archived'=>false])['build'];check(!$restored['archived']&&$restored['revision']===9,'Restoring preserves the SDK history');
$raw=json_encode(['action'=>'list','csrf_token'=>'fixture'],JSON_THROW_ON_ERROR);
check(count(vp3_hardware_http_request_v1($pdo,$a,'POST',$raw,'fixture')['builds'])===1,'The real HTTP boundary dispatches a scoped request');
denied(405,fn()=>vp3_hardware_http_request_v1($pdo,$a,'GET',$raw,'fixture'),'GET cannot mutate build storage');
denied(401,fn()=>vp3_hardware_http_request_v1($pdo,null,'POST',$raw,'fixture'),'Anonymous HTTP requests are rejected');
denied(419,fn()=>vp3_hardware_http_request_v1($pdo,$a,'POST',$raw,'wrong'),'Forged CSRF tokens are rejected');
denied(403,fn()=>vp3_hardware_http_request_v1($pdo,$a,'POST',$raw,'fixture',false),'An old owner page binding is rejected');
denied(413,fn()=>vp3_hardware_http_request_v1($pdo,$a,'POST',str_repeat('x',65537),'fixture'),'HTTP payloads are bounded');
denied(0,fn()=>vp3_hardware_http_request_v1($pdo,$a,'POST','[]','fixture'),'The HTTP boundary requires a JSON object');
denied(0,fn()=>vp3_hardware_request_v1($pdo,$a,['action'=>'list','owner_user_id'=>2]),'Caller-supplied owner IDs are rejected');
$tables=(int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_sdk_events_v1')->fetchColumn();
vp3_hardware_request_v1($pdo,$a,['action'=>'get','id'=>$id]);
check((int)$pdo->query('SELECT COUNT(*) FROM vp3_hardware_sdk_events_v1')->fetchColumn()===$tables,'Reads never create install reports');
require __DIR__.'/hardware-builds-lab-v1.php';
echo 'Hardware Builds: '.$checks.' checks passed ('.($dsn?'MySQL':'SQLite').").\n";
