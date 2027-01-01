<?php
declare(strict_types=1);
// Exercise the actual Cloud membership policy, consent store and specialist
// projection. No network, credentials, camera, production data or model calls.
if (PHP_SAPI !== 'cli') exit(1);
$secret=bin2hex(random_bytes(32));
putenv('VP3_FITNESS_CLIENT_SECRET='.$secret);
require_once dirname(__DIR__).'/includes/subscription-schema.php';
require_once dirname(__DIR__).'/includes/subscription-entitlements-v340.php';
require_once dirname(__DIR__).'/includes/subscription-access.php';
require_once dirname(__DIR__).'/includes/fitness-connection-v2.php';
require_once dirname(__DIR__).'/includes/agent-specialist-connected-v5.php';

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
function db():PDO {return $GLOBALS['db'];}
function table_exists(string $table):bool {return schema_metadata_table_exists(db(),$table);}
function vp3_participant_scope_v1():?array {return $GLOBALS['participant']??null;}
function has_permission(string $key,?array $user=null):bool {return in_array($key,['account.access','chat.access'],true);}
function expect_report(bool $ok,string $reason):void {if(!$ok) throw new RuntimeException($reason);}
function reject_report(callable $call):void {
    try {$call();} catch (InvalidArgumentException $expected) {return;}
    throw new RuntimeException('Invalid report accepted');
}
$db->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT);
    CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER);
    CREATE TABLE user_connected_sites(id INTEGER PRIMARY KEY,user_id INTEGER,app_key TEXT,client_id TEXT,status TEXT,metadata_json TEXT,revoked_at TEXT,updated_at TEXT);
    CREATE TABLE user_connected_site_codes(connection_id INTEGER);
    CREATE TABLE user_connected_site_tokens(connection_id INTEGER,revoked_at TEXT,updated_at TEXT);
    CREATE TABLE subscription_packages(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,description TEXT,ai_tokens_monthly INTEGER,trial_tokens INTEGER,trial_days INTEGER,is_trial INTEGER,is_public INTEGER,is_active INTEGER);
    CREATE TABLE package_entitlements(package_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,metadata_json TEXT,PRIMARY KEY(package_id,capability_key));
    CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY,user_id INTEGER,package_id INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME);
    CREATE TABLE user_entitlement_grants(id INTEGER PRIMARY KEY,user_id INTEGER,capability_key TEXT,is_enabled INTEGER,limit_value INTEGER,status TEXT,starts_at DATETIME,ends_at DATETIME)");
foreach (['ai_token_credits','ai_usage_ledger','ai_token_reservations','subscription_audit_log'] as $table) {
    $db->exec("CREATE TABLE $table(id INTEGER PRIMARY KEY)");
}
vp3_specialist_management_ensure_schema_v1($db);
$db->exec("INSERT INTO users VALUES(1,'member',1),(2,'member',1);
    INSERT INTO user_connected_sites VALUES(10,1,'fitness','fitness','active',NULL,NULL,NULL),(12,2,'fitness','fitness','active',NULL,NULL,NULL);
    INSERT INTO subscription_packages VALUES(1,'plan','Plan','Test',100,0,0,0,1,1);
    INSERT INTO package_entitlements VALUES(1,'main_ai.access',1,NULL,NULL),
        (1,'specialists.extra_slots',1,1,NULL),(1,'specialist.fitness.access',1,NULL,NULL);
    INSERT INTO user_subscriptions VALUES(1,1,1,'active','2025-01-01',NULL),(2,2,1,'active','2025-01-01',NULL)");
$db->beginTransaction();
try {
    vp3_fit_install_v1($db);
    throw new RuntimeException('DDL allowed in open transaction');
} catch (LogicException $expected) {
    expect_report($db->inTransaction(),'Installer must not commit caller transaction');
    $db->rollBack();
}
$owner=$db->query('SELECT * FROM users WHERE id=1')->fetch();
$other=$db->query('SELECT * FROM users WHERE id=2')->fetch();
foreach ([$owner,$other] as $member) {
    $state=vp3_fitness_link_v2($db,$member);
    expect_report($state['can_enable']&&!$state['active'],'Optional specialist starts off');
    vp3_fitness_switch_v2($db,$member,true,$state['revision']);
}
$wire=static function(string $op,array $extra=[],int $uid=1)use($db,$secret):array{
    $body=json_encode($extra+['uid'=>$uid,'ts'=>time(),'op'=>$op],JSON_THROW_ON_ERROR);
    return vp3_fit_receive_v1($db,$secret,$body,hash_hmac('sha256',"VP3-Fitness/13\n".$body,$secret));
};
expect_report($wire('check')['state']==='consent'&&!vp3_fit_schema_ready_v1($db),'Reads must not provision tables or opt in');
vp3_fit_install_v1($db);
expect_report(vp3_fit_schema_ready_v1($db),'Both tables are required');
reject_report(fn()=>$wire('check',['ts'=>time()-120]));
reject_report(fn()=>vp3_fit_receive_v1($db,$secret,'{}',str_repeat('0',64)));
$participant=[];
expect_report(!vp3_fit_choice_v1($db,$owner,'allow-detail'),'Participant cannot consent');
$participant=null;
foreach([[false,false],[true,false],[false,true],[true,true]] as [$a,$b]){
    foreach([[1,$owner,$a],[2,$other,$b]] as [$uid,$member,$allow]){
        if($allow)expect_report(vp3_fit_choice_v1($db,$member,'allow'),'Individual summary opt-in');
        $approval=$wire('check',[],$uid)['approval']??'';
        $personal=['summary'=>['ref'=>hash('sha256','owner'.$uid),'started'=>time()-600,
            'seconds'=>60+$uid,'moves'=>[['Bicycle',60+$uid,null]]],
            'revision'=>1,'automatic'=>false,'legacyRef'=>hash('sha256','old'.$uid),'approval'=>$approval];
        expect_report($wire('workout-send',$personal,$uid)['state']===($allow?'sent':'consent'),'Each grant governs its own workout');
    }
    expect_report((bool)vp3_fit_progress_v1($db,$owner)===$a&&(bool)vp3_fit_progress_v1($db,$other)===$b,'Independent visibility');
    vp3_fit_choice_v1($db,$owner,'pause');
    expect_report(!vp3_fit_progress_v1($db,$owner)&&(bool)vp3_fit_progress_v1($db,$other)===$b,'Pausing one account preserves the other');
    foreach([$owner,$other] as $member)vp3_fit_choice_v1($db,$member,'clear');
}
echo "PASS R30 four two-member grant combinations and independent pause\n";
expect_report(vp3_fit_choice_v1($db,$owner,'allow-detail'),'Owner can consent');
$grant=vp3_fit_approval_v1($db,1);
$revision=vp3_fit_revision_v1(1,$grant);
$summary=['ref'=>hash('sha256','workout-1'),'started'=>time()-300,'seconds'=>75,'moves'=>[['Dumbbell curl',75,7]],
    'details'=>['sets'=>[['Dumbbell curl',4,10,10,3,7,90,9,90,90]],'totalSets'=>1,'totalReps'=>3,
        'totalVolume'=>60,'effort'=>9,'muscles'=>array_fill(0,24,10)]];
$upload=['summary'=>$summary,'approval'=>$wire('check')['approval']];
reject_report(fn()=>$wire('send',['summary'=>$summary+['video'=>'private']]+$upload));
expect_report($wire('send',$upload)['state']==='sent'&&$wire('send',$upload)['state']==='sent','Repeated sends succeed');
vp3_fit_install_v1($db);
expect_report((int)$db->query('SELECT COUNT(*) FROM vp3_fit_reports_v1')->fetchColumn()===1,'Retry and upgrade preserve exactly one report');
expect_report(vp3_fit_choice_v1($db,$other,'allow'),'Second owner can independently consent');
expect_report($wire('send',$upload,2)['state']==='consent'&&!vp3_fit_progress_v1($db,$other),'An approval cannot authorize another owner');
$page=static fn(int $viewer)=>vp3_fitness_page_v1($db,['user'=>$owner,'principal'=>['kind'=>'user_agent','owner_user_id'=>1,'viewer_user_id'=>$viewer]],0);
expect_report($page(2)[0]==='unavailable','Viewer isolation');
$item=array_values($page(1)[1])[0];
expect_report($item['strength']['detected_reps']===3&&!str_contains(json_encode($item),$summary['ref']),'Private detailed evidence excludes session id');
// R30 updates the same personal projection and permanently retires the
// legacy time alias. A different owner can choose independently.
$stable=hash('sha256','personal-workout');
$event=['legacyRef'=>$summary['ref'],'revision'=>1,'automatic'=>false,'approval'=>$upload['approval'],
    'summary'=>['ref'=>$stable]+$summary];
$head=['approval'=>$upload['approval'],'ref'=>$stable];
expect_report($wire('check')['workoutRevisions']&&$wire('workout-head',$head)['revision']===0,'R30 capability negotiated');
foreach([['partner'=>'person'],['revision'=>0],['automatic'=>'yes'],['summary'=>['room'=>'shared']+$event['summary']]] as $bad)
    reject_report(fn()=>$wire('workout-send',$bad+$event));
expect_report($wire('workout-send',$event)['state']==='sent'&&$wire('workout-send',$event)['state']==='sent','Idempotent versioned adoption');
expect_report($wire('send',$upload)['state']==='stale'&&$wire('send',['summary'=>$event['summary']]+$upload)['state']==='stale','No legacy overwrite');
$edited=['revision'=>2,'summary'=>['started'=>time()-3600]+$event['summary']]+$event;
expect_report($wire('workout-send',['revision'=>3]+$edited)['state']==='stale','Cannot skip versions');
expect_report($wire('workout-send',$edited)['state']==='sent'&&$wire('workout-send',$event)['state']==='stale','Date correction wins');
expect_report($wire('workout-send',['revision'=>2]+$event)['state']==='stale','Divergent retry denied');
$dates=$db->query("SELECT started FROM vp3_fit_reports_v1 WHERE owner_id=1")->fetchAll(PDO::FETCH_COLUMN);
expect_report($dates===[$edited['summary']['started']],'Only corrected date visible');
$erase=$head+['revision'=>3,'legacyRef'=>$summary['ref']];
expect_report($wire('workout-remove',$erase,2)['state']==='consent','Owner cannot remove another member report');
expect_report($wire('workout-remove',$erase)['state']==='removed'&&$wire('workout-remove',$erase)['state']==='removed','Delete marker idempotent');
expect_report($wire('workout-send',$edited)['state']==='stale'&&$page(1)[0]==='unconfigured','No restored evidence');
expect_report($wire('workout-send',['revision'=>4,'automatic'=>true]+$edited)['state']==='stale','Auto cannot revive deleted entry');
expect_report($wire('workout-send',['revision'=>4]+$edited)['state']==='sent','Explicit new revision can republish');
echo "PASS R30 migration, revision ordering, strict schema, cross-owner denial and withdrawal\n";
expect_report(vp3_fit_choice_v1($db,$owner,'allow',$revision),'Downgrade accepted');
expect_report(!vp3_fit_choice_v1($db,$owner,'allow-detail',$revision),'Stale form must not reauthorize details');
expect_report(!str_contains(json_encode($page(1)),'Dumbbell curl')&&!isset(vp3_fit_progress_v1($db,$owner)['detailed_weeks']),'Downgrade hides old details');
expect_report($wire('send',$upload)['state']==='consent'&&$wire('workout-remove',$erase)['state']==='consent','Old approval no longer works');
$db->exec("UPDATE package_entitlements SET is_enabled=0 WHERE capability_key='specialist.fitness.access'");
expect_report($wire('check')['state']==='locked'&&!vp3_fit_brief_v1($db,$owner),'Subscription loss hides reports');
$db->exec("UPDATE package_entitlements SET is_enabled=1 WHERE capability_key='specialist.fitness.access'");
vp3_fitness_switch_v2($db,$owner,false,vp3_fitness_link_v2($db,$owner)['revision']);
expect_report(vp3_fit_approval_v1($db,1)===''&&$wire('check')['state']==='locked','Disabling specialist cancels consent');
vp3_fitness_switch_v2($db,$owner,true,vp3_fitness_link_v2($db,$owner)['revision']);
expect_report($wire('check')['state']==='consent','Reactivation never restores consent');
vp3_fit_choice_v1($db,$owner,'allow');
vp3_connected_site_revoke_v100($db,1,10);
expect_report(vp3_fit_approval_v1($db,1)===''&&$wire('check')['state']==='disconnected'&&!vp3_fit_progress_v1($db,$owner),'Disconnect revokes report access');
expect_report(vp3_fit_choice_v1($db,$owner,'clear')&&!(int)$db->query('SELECT count(*) FROM vp3_fit_reports_v1')->fetchColumn(),'Disconnected owners retain erasure controls');
expect_report(vp3_fit_approval_v1($db,2)!=='','Disconnect and clearing do not affect other owners');
$db->exec('DELETE FROM users WHERE id=2');
expect_report(vp3_fit_approval_v1($db,2)==='','Deleted accounts retain no approvals');
echo "PASS Fitness installation, consent, signed delivery, private evidence, stale forms, plan expiry, disable, disconnect and erasure\n";
