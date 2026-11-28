<?php
declare(strict_types=1);

require __DIR__.'/fixtures/profile-webmcp-owner-health-v201.php';
require dirname(__DIR__).'/includes/profile-webmcp-owner-health-v201.php';
set_error_handler(static function($level,$message,$file,$line){throw new ErrorException($message,0,$level,$file,$line);});

class OwnerHealthStatement extends PDOStatement
{
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array{
        $rows=parent::fetchAll($mode,...$args);
        if(str_contains($this->queryString,'FROM vp3_radar_events')){
            $GLOBALS['health_activity_reads']++;
            if(is_callable($GLOBALS['health_read_race']??null)){$race=$GLOBALS['health_read_race'];unset($GLOBALS['health_read_race']);$race();}
        }
        return $rows;
    }
}
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');$server=null;$database=null;
if(str_starts_with($dsn,'mysql:')){
    $server=new PDO($dsn,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $database='vp3_owner_health_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo=new PDO(preg_replace('/;dbname=[^;]+/','',$dsn).';dbname='.$database,getenv('VP3_TEST_MYSQL_USER')?:'root',(string)getenv('VP3_TEST_MYSQL_PASS'));
}else $pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[OwnerHealthStatement::class]);$GLOBALS['health_pdo']=$pdo;$GLOBALS['health_activity_reads']=0;
$checks=0;
function oh_check(bool $ok,string $label): void{if(!$ok)throw new RuntimeException($label);$GLOBALS['checks']++;echo 'PASS '.$label.PHP_EOL;}
function oh_denied(callable $read,int $code,string $label): void{
    try{$read();}catch(RuntimeException $error){if($error instanceof PDOException)throw $error;oh_check($error->getCode()===$code,$label);return;}throw new RuntimeException($label);
}
function oh_dump(PDO $pdo): string{
    $state=[];foreach(['users','user_profiles','role_permissions','vp3_radar_properties','vp3_radar_events'] as $table)$state[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
    return json_encode($state,JSON_THROW_ON_ERROR);
}
try{
    owner_health_fixture_schema_v201($pdo);$profile=profile_for_user($pdo,1,false);$owner=current_user();
    owner_health_fixture_event_v201($pdo,1);owner_health_fixture_event_v201($pdo,2,1,12,'external_site',['client_registered_tool_count'=>1,'client_expected_tool_count'=>1,'server_expected_tool_count'=>1]);
    owner_health_fixture_event_v201($pdo,3,2,21,'native_profile',['result_code'=>'OTHER_OWNER_PRIVATE']);
    owner_health_fixture_event_v201($pdo,4,1,11,'agent_brain',['result_code'=>'BRAIN_PRIVATE']);
    $before=oh_dump($pdo);
    foreach(['native_profile','external_site'] as $surface)foreach([null,$owner,['id'=>2]] as $viewer){
        $reads=$GLOBALS['health_activity_reads'];
        $public=vp3_profile_webmcp_health_v201($pdo,$profile,$viewer,$surface,['resolver'=>[],'allowed_tools'=>[]]);
        oh_check(array_keys($public)===['contract','version','status','healthy','surface','contains_sensitive_payload']
            &&$GLOBALS['health_activity_reads']===$reads,'public health does not query or return owner diagnostics: '.$surface.' viewer '.($viewer['id']??'guest'));
    }
    $snapshot=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);
    oh_check($snapshot['surface']==='native_profile'&&$snapshot['property']['id']===11&&$snapshot['recent']['sample_size']===1,'default diagnostics use only the exact native property and surface');
    oh_check($snapshot['status']==='healthy'&&$snapshot['registration']['state']==='counts_match'&&$snapshot['registration']['server_expected_tool_count']===2,'current server readiness and reported matching counts are explicit');
    oh_check($snapshot['registration']['actual_registration_verified']===false&&$snapshot['registration']['evidence']==='client_reported_counts','reported counts do not claim independent browser verification');
    oh_check(!str_contains(json_encode($snapshot),'SECRET')&&!str_contains(json_encode($snapshot),'OTHER_OWNER_PRIVATE')&&!str_contains(json_encode($snapshot),'BRAIN_PRIVATE'),'private projection omits credentials, arguments, PII and other scopes');
    $external=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner,12);
    oh_check($external['healthy']&&$external['surface']==='external_site'&&$external['registration']['server_expected_tool_count']===1&&$external['current_anonymous_tool_count']===1,'external property uses its own server expectations and history');
    $GLOBALS['health_allowed_tools']=['vp3.profile.get'];
    $changed=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);
    oh_check($changed['registration']['state']==='count_mismatch'&&$changed['registration']['current_server_expected_tool_count']===1,'current policy changes invalidate previously matching registration counts');unset($GLOBALS['health_allowed_tools']);
    oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,null),403,'guest cannot read owner history');
    oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,['id'=>2,'role'=>'admin']),403,'a different signed-in admin is not the profile owner');
    oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner,21),404,'another owner property is unavailable');
    $GLOBALS['health_participant']=true;oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner),403,'participant context cannot borrow owner identity');unset($GLOBALS['health_participant']);
    $pdo->beginTransaction();oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner),503,'an inherited database snapshot cannot serve current authority');$pdo->rollBack();
    oh_check(oh_dump($pdo)===$before,'diagnostics and public readiness do not mutate canonical rows');
    foreach(['is_active','account_allowed','profile_allowed'] as $column){
        $pdo->exec('UPDATE users SET '.$column.'=0 WHERE id=1');oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner),403,'current owner revocation is enforced: '.$column);$pdo->exec('UPDATE users SET '.$column.'=1 WHERE id=1');
        $GLOBALS['health_read_race']=static fn()=>$pdo->exec('UPDATE users SET '.$column.'=0 WHERE id=1');
        oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner),403,'revocation during the real history projection is enforced: '.$column);$pdo->exec('UPDATE users SET '.$column.'=1 WHERE id=1');
    }
    $GLOBALS['health_seeded_grants']=true;
    $GLOBALS['health_read_race']=static fn()=>$pdo->exec("DELETE FROM role_permissions WHERE role='member'");
    oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner),403,'canonical seeded permission revocation during projection denies release');
    $pdo->exec('DROP TABLE role_permissions');
    try{vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);throw new RuntimeException('Failed seeded grants must not fall back to default access.');}
    catch(PDOException $error){oh_check(true,'failed canonical permission queries cannot fall back to permissive defaults');}
    unset($GLOBALS['health_seeded_grants']);
    $GLOBALS['health_read_race']=static fn()=>$pdo->exec('UPDATE vp3_radar_properties SET owner_user_id=2 WHERE id=12');
    oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner,12),404,'property transfer during projection cannot release old-owner history');$pdo->exec('UPDATE vp3_radar_properties SET owner_user_id=1 WHERE id=12');
    $GLOBALS['health_read_race']=static fn()=>$pdo->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=1');
    oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner),409,'profile privacy changed during projection requires a new scoped read');$pdo->exec('UPDATE user_profiles SET is_public=1 WHERE user_id=1');
    $GLOBALS['health_read_race']=static fn()=>$pdo->exec('UPDATE vp3_radar_properties SET is_active=0 WHERE id=12');
    oh_denied(fn()=>vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner,12),409,'property pause during projection requires a new scoped read');$pdo->exec('UPDATE vp3_radar_properties SET is_active=1 WHERE id=12');
    owner_health_fixture_event_v201($pdo,5,1,11,'native_profile',['client_registered_tool_count'=>null]);
    $unknown=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);
    oh_check($unknown['status']==='unknown'&&$unknown['registration']['registered_tool_count']===null,'newer clients without observations cannot borrow older healthy registration');
    $pdo->exec('DELETE FROM vp3_radar_events WHERE id=5');
    owner_health_fixture_event_v201($pdo,5,1,11,'native_profile',['client_registered_tool_count'=>0]);
    $mismatch=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);
    oh_check($mismatch['registration']['state']==='count_mismatch'&&!$mismatch['healthy'],'an observed registration failure is not healthy');
    $pdo->exec('DELETE FROM vp3_radar_events WHERE property_id=11');
    owner_health_fixture_event_v201($pdo,6,1,11,'native_profile',[],gmdate('Y-m-d H:i:s',time()-7200));
    $stale=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);
    oh_check($stale['status']==='unknown'&&$stale['registration']['state']==='stale'&&$stale['registration']['count_mismatch']===null,'old client reports are stale rather than a current match');
    $pdo->exec('DELETE FROM vp3_radar_events WHERE property_id=11');
    owner_health_fixture_event_v201($pdo,6,1,11,'native_profile',[],gmdate('Y-m-d H:i:s',time()+7200));
    oh_check(vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner)['registration']['state']==='stale','future-dated evidence cannot claim a current match');
    $pdo->exec('DELETE FROM vp3_radar_events WHERE property_id=11');$missing=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);
    oh_check($missing['status']==='unknown'&&$missing['registration']['registered_tool_count']===null,'missing observations are unknown rather than zero or healthy');
    $pdo->exec('UPDATE vp3_radar_properties SET is_active=0 WHERE id=12');$paused=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner,12);
    oh_check($paused['status']==='degraded'&&!$paused['property']['active'],'owner can diagnose a paused site without reactivating it');
    oh_check((int)$pdo->query('SELECT is_active FROM vp3_radar_properties WHERE id=12')->fetchColumn()===0,'reading a paused site keeps it paused');
    $pdo->exec('DELETE FROM vp3_radar_properties WHERE id=11');$noNative=vp3_profile_webmcp_health_snapshot_v201($pdo,$profile,$owner);
    oh_check($noNative['property']===null&&$noNative['recent']['sample_size']===0,'absent native property does not fall back to all owner sites');
    oh_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_radar_properties WHERE property_type='native' AND owner_user_id=1")->fetchColumn()===0,'diagnostics do not create a native property');
    foreach([null,-1,513,1.5,true,[],new stdClass(),'01','1e2','2.0'] as $invalid)oh_check(vp3_profile_webmcp_health_count_v201($invalid)===null,'invalid or unobserved count is not trusted: '.get_debug_type($invalid));
    foreach([0,512,'0','512'] as $valid)oh_check(vp3_profile_webmcp_health_count_v201($valid)===(int)$valid,'bounded observed counts remain numeric');
    echo 'PROFILE_WEBMCP_OWNER_HEALTH_V201=PASS ('.$checks.' checks, '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
}finally{if($server&&$database)$server->exec('DROP DATABASE '.$database);}
