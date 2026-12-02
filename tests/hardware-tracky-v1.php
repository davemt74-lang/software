<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/hardware-tracky-v1.php';

$dsn=getenv('VP3_TEST_MYSQL_DSN');
$pdo=$dsn?new PDO($dsn,getenv('VP3_TEST_MYSQL_USER'),getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]):new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($dsn){$database='hardware_tracky_'.bin2hex(random_bytes(6));$pdo->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE=utf8mb4_unicode_ci');register_shutdown_function(static fn()=>$pdo->exec('DROP DATABASE '.$database));$pdo->exec('USE '.$database);}
$plugin=true;$participant=null;$checks=0;
function has_permission(string $key,array $user):bool{return ($user['allow']??true)&&in_array($key,['account.access','chat.access'],true);}
function vp3_plugin_effective_enabled_v360(PDO $pdo,array $user,string $key):bool{return $key==='tracky'&&$GLOBALS['plugin'];}
function vp3_participant_scope_v1():?array{return $GLOBALS['participant'];}
function ht_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);$GLOBALS['checks']++;}
function ht_denied(int $code,callable $work,string $message):void{try{$work();}catch(Throwable $e){ht_check($e->getCode()===$code,$message.' ('.$e->getCode().': '.$e->getMessage().')');return;}throw new RuntimeException($message.' was allowed');}
function ht_sqltime(int $offset=0):string{return gmdate('Y-m-d H:i:s',time()+$offset);}
function ht_isotime(int $offset=0):string{return gmdate('Y-m-d\TH:i:s\Z',time()+$offset);}

$pdo->exec('CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,is_active SMALLINT NOT NULL)');$pdo->exec('INSERT INTO users VALUES(1,1),(2,1)');
$a=['id'=>1,'is_active'=>1];$b=['id'=>2,'is_active'=>1];
ht_check(!vp3_hardware_tracky_ready_v1($pdo),'Missing Tracky tables are unavailable, not created');
$options=vp3_hardware_tracky_sources_v1($pdo,$a);
ht_check(!$options['available']&&$options['sources']===[],'Uninstalled read returns safe upgrade guidance');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT);
ht_check(!vp3_hardware_tracky_ready_v1($pdo),'Silent PDO errors do not mark missing tables ready');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE tracky_cloud_sites(user_id INT NOT NULL,site_id VARCHAR(100) NOT NULL,device_id VARCHAR(100) NOT NULL,label VARCHAR(160),protocol_version VARCHAR(40),status VARCHAR(30),last_seen_at VARCHAR(80),PRIMARY KEY(user_id,site_id))');
$pdo->exec('CREATE TABLE homeserver_https_sessions(user_id INT PRIMARY KEY,device_id VARCHAR(100),status VARCHAR(20),session_token_hash CHAR(64))');
$pdo->exec('CREATE TABLE homeserver_reconciliation_state_v246(user_id INT PRIMARY KEY,needs_reconciliation SMALLINT,last_reconciled_at VARCHAR(80),last_disconnect_at VARCHAR(80))');
$pdo->exec('CREATE TABLE tracky_cloud_events(id BIGINT PRIMARY KEY,user_id INT,site_id VARCHAR(100),event_id VARCHAR(128),event_type VARCHAR(100),severity VARCHAR(30),confidence REAL,privacy_class VARCHAR(40),occurred_at VARCHAR(80),received_at VARCHAR(80),event_json LONGTEXT)');
$pdo->exec('CREATE TABLE tracky_cloud_federation_fleet_health(user_id INT,reporting_site_id VARCHAR(100),local_site_uuid CHAR(36),generated_at_ms BIGINT,semantic_hash CHAR(64),snapshot_json LONGTEXT,received_at VARCHAR(80),updated_at VARCHAR(80),PRIMARY KEY(user_id,reporting_site_id))');
$q=$pdo->prepare('INSERT INTO tracky_cloud_sites VALUES(?,?,?,?,?,?,?)');
$q->execute([1,'hs-owner-one','hs-owner-one','Owner HomeServer','physical_context.v1','healthy',ht_sqltime(-1)]);
$q->execute([2,'hs-owner-two','hs-owner-two','Private Other HomeServer','physical_context.v1','healthy',ht_sqltime(-1)]);
$q->execute([1,'hs-stale-site','old-device','Old HomeServer','physical_context.v1','healthy',ht_sqltime(-1)]);
$q=$pdo->prepare('INSERT INTO homeserver_https_sessions VALUES(?,?,?,?)');
$q->execute([1,'hs-owner-one','active',hash('sha256','fixture-session-one')]);$q->execute([2,'hs-owner-two','active',hash('sha256','fixture-session-two')]);
$q=$pdo->prepare('INSERT INTO homeserver_reconciliation_state_v246 VALUES(?,?,?,?)');$q->execute([1,0,ht_sqltime(-5),null]);$q->execute([2,0,ht_sqltime(-5),null]);
ht_check(vp3_hardware_tracky_ready_v1($pdo),'Installed native mirror schema is available');
$nativeSite='11111111-1111-4111-8111-111111111111';$remoteSite='22222222-2222-4222-8222-222222222222';$deviceId='native-controller-001';
$fleet=[
    'protocol'=>'physical_federation_fleet_health.v1','local_site_id'=>$nativeSite,'generated_at'=>(time()-1)*1000,'overall_state'=>'healthy',
    'sites'=>[['site_id'=>$nativeSite,'label'=>'Home','state'=>'healthy','diagnostics_allowed'=>true,'diagnostics_current'=>true,
        'federation_state'=>'current','federation_recovery_complete'=>true,'agent_visible'=>true,'current_claims_allowed'=>true,
        'devices'=>[['device_id'=>$deviceId,'label'=>'Local native controller','runtime_status'=>'online','runtime_version'=>'fixture-runtime-1',
            'last_seen_at'=>ht_isotime(-1),'state'=>'healthy','stale_age_ms'=>1000]]],
        ['site_id'=>$remoteSite,'label'=>'Remote peer','state'=>'healthy','diagnostics_allowed'=>true,'diagnostics_current'=>true,
        'federation_state'=>'current','federation_recovery_complete'=>true,'agent_visible'=>true,'current_claims_allowed'=>true,
        'devices'=>[['device_id'=>'remote-controller','label'=>'Other site device','last_seen_at'=>ht_isotime(-1),'state'=>'healthy']]]],
];
function ht_fleet(PDO $pdo,array $input):void{
    $normal=tracky_v280_ffh_normalize($input);$json=tracky_cloud_v270_json($normal);
    $pdo->prepare('DELETE FROM tracky_cloud_federation_fleet_health WHERE user_id=1 AND reporting_site_id=?')->execute(['hs-owner-one']);
    $pdo->prepare('INSERT INTO tracky_cloud_federation_fleet_health VALUES(?,?,?,?,?,?,?,?)')->execute([1,'hs-owner-one',$normal['local_site_id'],$normal['generated_at'],hash('sha256',$json),$json,ht_sqltime(-1),ht_sqltime(-1)]);
}
ht_fleet($pdo,$fleet);
$sourceId=vp3_hardware_tracky_source_id_v1($nativeSite,$deviceId);
$options=vp3_hardware_tracky_sources_v1($pdo,$a);
ht_check(count($options['sources'])===2,'Only current owner-authorized HomeServer and its local native source are selectable');
ht_check($options['sources'][0]['kind']==='site'&&$options['sources'][1]['source_id']===$sourceId,'Native source has an exact opaque identity distinct from the site');
ht_check(!str_contains(json_encode($options),'Private Other')&&!str_contains(json_encode($options),'remote-controller'),'Cross-owner and remote peer diagnostics never leak through source choices');
ht_check(vp3_hardware_tracky_validate_v1($pdo,$a,'hs-owner-one',$sourceId)===['site_id'=>'hs-owner-one','source_id'=>$sourceId],'Existing exact native identity may be linked');
ht_check(vp3_hardware_tracky_validate_v1($pdo,$a,'hs-owner-one')===['site_id'=>'hs-owner-one','source_id'=>''],'Site activity association is explicit and separate');
ht_denied(404,fn()=>vp3_hardware_tracky_validate_v1($pdo,$a,'hs-owner-two'),'Another owner site cannot be linked');
ht_denied(404,fn()=>vp3_hardware_tracky_validate_v1($pdo,$a,'HS-owner-one'),'Case-folded SQL matching cannot substitute a different site identity');
ht_denied(404,fn()=>vp3_hardware_tracky_validate_v1($pdo,$a,'hs-owner-one','native:'.str_repeat('a',64)),'Invented source IDs cannot create native bindings');
ht_denied(0,fn()=>vp3_hardware_tracky_validate_v1($pdo,$a,'https://attacker.invalid'),'External URLs are not sources');
$row=['id'=>'hardware-one','owner_user_id'=>1,'tracky_site_id'=>'hs-owner-one','tracky_source_id'=>$sourceId];
$siteRow=array_replace($row,['tracky_source_id'=>'']);
function ht_event(PDO $pdo,int $id,array $changes=[],array $rowChanges=[]):void{
    $event=array_replace(['event_id'=>'event-hardware-'.str_pad((string)$id,5,'0',STR_PAD_LEFT),'event_type'=>'sensor.state_changed','severity'=>'informational',
        'confidence'=>0.9,'privacy_class'=>'system_health','occurred_at'=>ht_isotime(-2),'summary'=>'Native source reported a state change.',
        'subject'=>['entity_id'=>'native-controller-001','type'=>'device']],$changes);
    $row=array_replace(['id'=>$id,'user_id'=>1,'site_id'=>'hs-owner-one','event_id'=>$event['event_id'],'event_type'=>$event['event_type'],
        'severity'=>$event['severity'],'confidence'=>0.9,'privacy_class'=>$event['privacy_class'],'occurred_at'=>ht_sqltime(-2),'received_at'=>ht_sqltime(-1),'event_json'=>json_encode($event,JSON_THROW_ON_ERROR)],$rowChanges);
    $pdo->prepare('INSERT INTO tracky_cloud_events VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute(array_values($row));
}
ht_event($pdo,1);
ht_event($pdo,2,['subject'=>['entity_id'=>'another-device','type'=>'device'],'summary'=>'Unrelated device activity.']);
ht_event($pdo,3,['subject'=>['entity_id'=>$deviceId,'type'=>'person'],'summary'=>'A person ID is not a device ID.']);
ht_event($pdo,4,['subject'=>['entity_id'=>$deviceId.'-different','type'=>'device']]);
ht_event($pdo,5,[],['user_id'=>2,'site_id'=>'hs-owner-two']);
ht_event($pdo,6,['privacy_class'=>'local_only']);
ht_event($pdo,7,[],['event_id'=>'mismatched-event-id']);
ht_event($pdo,8,['occurred_at'=>ht_isotime(600)],['occurred_at'=>ht_sqltime(600)]);
ht_event($pdo,9,['raw_logs'=>'private diagnostic material']);
ht_event($pdo,10,['event_id'=>'agent-eyes:private-scene']);
ht_event($pdo,11,[],['received_at'=>ht_sqltime(-31*86400)]);
ht_event($pdo,12,[],['received_at'=>ht_sqltime(600)]);
ht_event($pdo,13,['subject'=>['entity_id'=>'another-device','type'=>'device'],'object'=>['entity_id'=>$deviceId,'type'=>'hardware'],'summary'=>'Exact selected object reference.']);
$view=vp3_hardware_tracky_view_v1($pdo,$a,$row);
ht_check($view['available']&&$view['state']==='observed'&&$view['device']['fresh'],'Fresh native observations require current report, native authorization and reconciliation');
ht_check($view['paired']===false&&$view['verified_sdk_version']===null&&$view['device']['identity_verified_for_kit']===false,'Association never manufactures kit pairing, identity verification or SDK version');
ht_check(array_column($view['events'],'id')===[13,1],'Exact device activity excludes unrelated, cross-owner, future, private, malformed and expired events');
ht_check($view['log_scope']==='device'&&str_contains($view['log_label'],'HomeServer-reported'),'Device source log states its native reporting provenance');
ht_check(vp3_hardware_tracky_view_v1($pdo,$a,$row,0,false)['events']===[],'List summaries retain safe state without fetching event histories');
ht_check(!str_contains(json_encode($view),'raw_logs')&&!str_contains(json_encode($view),'private diagnostic material'),'Projection never returns raw private diagnostics');
$siteView=vp3_hardware_tracky_view_v1($pdo,$a,$siteRow);
ht_check($siteView['device']===null&&$siteView['log_scope']==='site'&&count($siteView['events'])===5,'Site activity is visibly separate from exact device activity');
ht_check(str_contains($siteView['source']['tracky_url'],'/tracky.php?site=hs-owner-one'),'Source links back to the existing Tracky page');
ht_denied(404,fn()=>vp3_hardware_tracky_view_v1($pdo,$b,$row),'Cross-owner hardware projection is denied');
$participant=['owner_user_id'=>1];ht_denied(403,fn()=>vp3_hardware_tracky_sources_v1($pdo,$a),'Participant context cannot list owner sources');$participant=null;
ht_denied(403,fn()=>vp3_hardware_tracky_sources_v1($pdo,$a+['allow'=>false]),'Current account and Chat permissions are required');
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');ht_denied(403,fn()=>vp3_hardware_tracky_view_v1($pdo,$a,$row),'Current account deactivation fences stale user snapshots');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$plugin=false;ht_check(vp3_hardware_tracky_view_v1($pdo,$a,$row)['events']===[]&&!vp3_hardware_tracky_sources_v1($pdo,$a)['available'],'Disabled Tracky hides observations and choices');ht_denied(403,fn()=>vp3_hardware_tracky_validate_v1($pdo,$a,'hs-owner-one'),'Disabled Tracky cannot accept new associations');$plugin=true;
$pdo->exec("UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=1");
$view=vp3_hardware_tracky_view_v1($pdo,$a,$row);ht_check($view['state']==='revoked'&&$view['events']===[]&&$view['device']===null,'Native revocation immediately suppresses saved-link data');
ht_check(vp3_hardware_tracky_sources_v1($pdo,$a)['sources']===[],'Revoked HomeServer is absent from selections');
$pdo->exec("UPDATE homeserver_https_sessions SET status='active',device_id='new-homeserver' WHERE user_id=1");
ht_check(vp3_hardware_tracky_view_v1($pdo,$a,$row)['state']==='revoked','Replacing the HomeServer cannot inherit old reporter bindings');
$pdo->exec("UPDATE homeserver_https_sessions SET device_id='hs-owner-one' WHERE user_id=1");
foreach([null,ht_sqltime(600),ht_sqltime(-400),'2026-02-31 12:00:00'] as $timestamp){
    $pdo->prepare('UPDATE tracky_cloud_sites SET last_seen_at=? WHERE user_id=1 AND site_id=?')->execute([$timestamp,'hs-owner-one']);
    $view=vp3_hardware_tracky_view_v1($pdo,$a,$row);ht_check($view['state']==='stale'&&!$view['source']['fresh']&&!$view['device']['fresh'],'Missing, future, stale or invalid source time cannot become live');
}
$pdo->prepare('UPDATE tracky_cloud_sites SET last_seen_at=? WHERE user_id=1 AND site_id=?')->execute([ht_sqltime(-1),'hs-owner-one']);
$pdo->exec('UPDATE homeserver_reconciliation_state_v246 SET needs_reconciliation=1 WHERE user_id=1');
ht_check(!vp3_hardware_tracky_view_v1($pdo,$a,$row)['device']['fresh'],'Connectivity alone does not complete native reconciliation');
$pdo->exec('UPDATE homeserver_reconciliation_state_v246 SET needs_reconciliation=0 WHERE user_id=1');
$changed=$fleet;$changed['generated_at']=(time()+600)*1000;ht_fleet($pdo,$changed);
ht_check(!vp3_hardware_tracky_view_v1($pdo,$a,$row)['device']['fresh'],'Future generated mirror is not current');
$changed=$fleet;$changed['sites'][0]['devices'][0]['last_seen_at']=ht_isotime(600);ht_fleet($pdo,$changed);
ht_check(!vp3_hardware_tracky_view_v1($pdo,$a,$row)['device']['fresh'],'Future native device time is not current');
$changed=$fleet;$changed['sites'][0]['current_claims_allowed']=false;ht_fleet($pdo,$changed);
ht_check(!vp3_hardware_tracky_view_v1($pdo,$a,$row)['device']['fresh'],'Native policy suppresses currentness even while transport stays healthy');
// Security regression: truthy text/numbers are not JSON permission booleans.
foreach(['diagnostics_allowed','diagnostics_current','agent_visible','current_claims_allowed','federation_recovery_complete'] as $flag){
    foreach(['false','true',1,[],null] as $invalid){
        $changed=$fleet;$changed['sites'][0][$flag]=$invalid;
        ht_denied(0,fn()=>tracky_v280_ffh_normalize($changed),'Ambiguous fleet permission '.$flag.' is rejected');
    }
}
foreach(['cloud_read_only','authority_mutation','remote_command_execution'] as $flag){
    $changed=$fleet;$changed[$flag]='false';
    ht_denied(0,fn()=>tracky_v280_ffh_normalize($changed),'Ambiguous top-level fleet authority flag '.$flag.' is rejected');
}
$changed=$fleet;$changed['sites'][0]['diagnostics_allowed']=false;ht_fleet($pdo,$changed);
$view=vp3_hardware_tracky_view_v1($pdo,$a,$row);
ht_check(!$view['available']&&$view['device']===null&&$view['events']===[],'Native diagnostic withdrawal suppresses linked device data instead of substituting site events');
ht_check(count(vp3_hardware_tracky_sources_v1($pdo,$a)['sources'])===1,'Withheld diagnostics remain unavailable for new native selection');
ht_fleet($pdo,$fleet);$pdo->exec("UPDATE tracky_cloud_federation_fleet_health SET semantic_hash='tampered' WHERE user_id=1");
ht_check(vp3_hardware_tracky_view_v1($pdo,$a,$row)['device']===null,'A corrupted diagnostic mirror cannot become source evidence');
ht_fleet($pdo,$fleet);
for($id=100;$id<132;$id++)ht_event($pdo,$id);
$page1=vp3_hardware_tracky_view_v1($pdo,$a,$row);
ht_check(count($page1['events'])===25&&$page1['next_cursor']===107,'Activity pages have a bounded stable descending cursor');
$page2=vp3_hardware_tracky_view_v1($pdo,$a,$row,$page1['next_cursor']);
ht_check(count($page2['events'])===9&&$page2['next_cursor']===null,'The next page returns remaining exact device events without duplication');
ht_check(!array_intersect(array_column($page1['events'],'id'),array_column($page2['events'],'id')),'Pagination never repeats an event');
ht_denied(0,fn()=>vp3_hardware_tracky_view_v1($pdo,$a,$row,-1),'Invalid activity cursor is rejected');
for($id=200;$id<410;$id++)ht_event($pdo,$id,['subject'=>['entity_id'=>'unrelated','type'=>'device']]);
$sparse=vp3_hardware_tracky_view_v1($pdo,$a,$row);
ht_check($sparse['events']===[]&&$sparse['next_cursor']===210,'A sparse device log scans only its fixed bound and returns a continuation');
$next=vp3_hardware_tracky_view_v1($pdo,$a,$row,$sparse['next_cursor']);
ht_check(count($next['events'])===25,'Continuation progresses beyond unrelated site events');
$count=(int)$pdo->query('SELECT COUNT(*) FROM tracky_cloud_events')->fetchColumn();
vp3_hardware_tracky_sources_v1($pdo,$a);vp3_hardware_tracky_view_v1($pdo,$a,$row);
ht_check((int)$pdo->query('SELECT COUNT(*) FROM tracky_cloud_events')->fetchColumn()===$count,'Observation reads never manufacture activity');
final class HardwareTrackyRaceStatementV1 extends PDOStatement
{
    protected function __construct(){}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array
    {
        $rows=parent::fetchAll($mode,...$args);
        if(isset($GLOBALS['tracky_read_race'])&&str_contains($this->queryString,'FROM tracky_cloud_events WHERE')){
            $race=$GLOBALS['tracky_read_race'];unset($GLOBALS['tracky_read_race']);$race();
        }
        if(isset($GLOBALS['fleet_read_race'])&&str_contains($this->queryString,'FROM tracky_cloud_federation_fleet_health WHERE')){
            $race=$GLOBALS['fleet_read_race'];unset($GLOBALS['fleet_read_race']);$race();
        }
        return $rows;
    }
}
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[HardwareTrackyRaceStatementV1::class,[]]);
$GLOBALS['tracky_read_race']=fn()=>$pdo->exec("UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=1");
$view=vp3_hardware_tracky_view_v1($pdo,$a,$row);
ht_check($view['state']==='revoked'&&$view['source']===null&&$view['device']===null&&$view['events']===[],'Revocation during a read fences every collected observation');
$pdo->exec("UPDATE homeserver_https_sessions SET status='active' WHERE user_id=1");
$GLOBALS['tracky_read_race']=fn()=>$pdo->prepare('UPDATE homeserver_https_sessions SET session_token_hash=? WHERE user_id=1')->execute([hash('sha256','replacement-session')]);
$view=vp3_hardware_tracky_view_v1($pdo,$a,$siteRow);
ht_check($view['state']==='revoked'&&$view['events']===[],'Re-pairing the same HomeServer ID during a read does not inherit the old session result');
$GLOBALS['tracky_read_race']=static function():void{$GLOBALS['plugin']=false;};
$view=vp3_hardware_tracky_view_v1($pdo,$a,$siteRow);
ht_check($view['state']==='revoked'&&$view['events']===[],'Tracky disable during a read suppresses collected activity');$plugin=true;
$GLOBALS['tracky_read_race']=static function()use($pdo,$fleet):void{$changed=$fleet;$changed['sites'][0]['diagnostics_allowed']=false;ht_fleet($pdo,$changed);};
$view=vp3_hardware_tracky_view_v1($pdo,$a,$row);
ht_check($view['state']==='unavailable'&&$view['device']===null&&$view['events']===[],'Native diagnostic withdrawal during a read suppresses collected device events');ht_fleet($pdo,$fleet);
$GLOBALS['tracky_read_race']=fn()=>$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
ht_denied(403,fn()=>vp3_hardware_tracky_view_v1($pdo,$a,$siteRow),'Account deactivation during a read rejects the whole result');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
ht_check(!str_contains(json_encode(vp3_hardware_tracky_view_v1($pdo,$a,$siteRow)),'authorization_hash')
    &&!str_contains(json_encode(vp3_hardware_tracky_sources_v1($pdo,$a)),'session_token_hash'),'Internal session fencing never exposes credential hashes');
// The main Tracky API must enforce the same read boundaries as My hardware.
$report=tracky_v280_ffh_report($pdo,1);
ht_check($report['available']&&$report['preferred_fleet_health']['sites'][0]['diagnostics_current'],'Current authorized fleet report is read from installed storage');
$pdo->exec("UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=1");
ht_check(!tracky_v280_ffh_report($pdo,1)['available'],'Fleet API suppresses revoked HomeServer snapshots');
$pdo->exec("UPDATE homeserver_https_sessions SET status='active' WHERE user_id=1");
$pdo->prepare('UPDATE tracky_cloud_sites SET last_seen_at=? WHERE user_id=1')->execute([ht_sqltime(-400)]);
$report=tracky_v280_ffh_report($pdo,1)['preferred_fleet_health'];
ht_check($report['overall_state']==='stale'&&!$report['sites'][0]['diagnostics_current']&&!$report['sites'][0]['current_claims_allowed'],'Fresh snapshot cannot override a stale HomeServer connection');
ht_check($report['sites'][0]['devices'][0]['state']==='stale'&&$report['sites'][0]['devices'][0]['runtime_status']==='last_known','Stale fleet snapshot never presents an online runtime');
$pdo->prepare('UPDATE tracky_cloud_sites SET last_seen_at=? WHERE user_id=1')->execute([ht_sqltime(-1)]);
$plugin=false;ht_check(!tracky_v280_ffh_report($pdo,1)['available'],'Fleet API respects current Tracky disable');$plugin=true;
$participant=['owner_user_id'=>1];ht_denied(403,fn()=>tracky_v280_ffh_report($pdo,1),'Participant context cannot read owner fleet diagnostics');$participant=null;
$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');ht_denied(403,fn()=>tracky_v280_ffh_report($pdo,1),'Fleet API rechecks current active account');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$GLOBALS['fleet_read_race']=fn()=>$pdo->exec("UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=1");
ht_check(!tracky_v280_ffh_report($pdo,1)['available'],'Fleet revocation during collection suppresses all pending snapshots');
$pdo->exec("UPDATE homeserver_https_sessions SET status='active' WHERE user_id=1");
$GLOBALS['fleet_read_race']=fn()=>$pdo->prepare('UPDATE homeserver_https_sessions SET session_token_hash=? WHERE user_id=1')->execute([hash('sha256','new-fleet-session')]);
ht_check(!tracky_v280_ffh_report($pdo,1)['available'],'Fleet re-pairing during collection cannot inherit the old generation result');
$GLOBALS['fleet_read_race']=static function():void{$GLOBALS['plugin']=false;};
ht_check(!tracky_v280_ffh_report($pdo,1)['available'],'Fleet policy disable during collection suppresses pending diagnostics');$plugin=true;
$GLOBALS['fleet_read_race']=fn()=>$pdo->exec('UPDATE users SET is_active=0 WHERE id=1');
ht_denied(403,fn()=>tracky_v280_ffh_report($pdo,1),'Fleet owner deactivation during collection rejects the full response');$pdo->exec('UPDATE users SET is_active=1 WHERE id=1');
$changed=$fleet;$changed['sites'][0]['diagnostics_allowed']=false;ht_fleet($pdo,$changed);
ht_check(tracky_v280_ffh_report($pdo,1)['preferred_fleet_health']['sites'][0]['devices']===[],'Fleet diagnostic withdrawal never exposes cached device records');
$changed=$fleet;$changed['generated_at']=(time()+600)*1000;ht_fleet($pdo,$changed);
ht_check(tracky_v280_ffh_report($pdo,1)['preferred_fleet_health']['overall_state']==='stale','A future-generated fleet snapshot cannot be current');
$changed=$fleet;$changed['sites'][0]['devices'][0]['last_seen_at']=ht_isotime(-400);ht_fleet($pdo,$changed);
$report=tracky_v280_ffh_report($pdo,1)['preferred_fleet_health'];
ht_check($report['sites'][0]['devices'][0]['state']==='stale','A live HomeServer cannot make an absent native device current');
$changed['sites'][0]['healthy_device_count']=1;ht_fleet($pdo,$changed);
$report=tracky_v280_ffh_report($pdo,1)['preferred_fleet_health'];
ht_check($report['sites'][0]['state']==='stale'&&$report['sites'][0]['healthy_device_count']===0
    &&$report['sites'][0]['degraded_device_count']===1,'Stale device qualification also updates its site health and visible counts');
$changed['sites'][0]['diagnostics_allowed']=false;ht_fleet($pdo,$changed);
$report=tracky_v280_ffh_report($pdo,1)['preferred_fleet_health'];
ht_check($report['sites'][0]['healthy_device_count']===0&&$report['sites'][0]['degraded_device_count']===0
    &&$report['sites'][0]['critical_device_count']===0,'Withdrawn diagnostics cannot leak cached device health counts');
ht_fleet($pdo,$fleet);
ht_check(!str_contains(json_encode(tracky_v280_ffh_report($pdo,1)),'session_token_hash')&&!str_contains(json_encode(tracky_v280_ffh_report($pdo,1)),'authorization_hash'),'Fleet read authority never exposes internal credential hashes');
$pdo->exec('DROP TABLE tracky_cloud_federation_fleet_health');
ht_check(count(vp3_hardware_tracky_sources_v1($pdo,$a)['sources'])===1,'Existing Tracky without optional fleet diagnostics still offers site activity');
ht_check(vp3_hardware_tracky_view_v1($pdo,$a,$siteRow)['available'],'Site-only integration does not require future device or SDK tables');
$unlinked=vp3_hardware_tracky_view_v1($pdo,$a,array_replace($row,['tracky_site_id'=>null,'tracky_source_id'=>null]));
ht_check($unlinked['state']==='unlinked'&&$unlinked['binding']===null&&$unlinked['events']===[]&&!$unlinked['paired'],'Unlinked purchased hardware has no invented device data');
echo 'Hardware Tracky bridge: '.$checks.' checks passed ('.($dsn?'MySQL':'SQLite').").\n";
