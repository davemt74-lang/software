<?php
declare(strict_types=1);
require_once __DIR__.'/phone-diagnostics-fixture-r7.php';
function db(): PDO { return $GLOBALS['db']; }

$checks=0;
$db=phone_diagnostics_test_db_r7();
$holder=phone_diagnostics_fixture_r7($db);
$other=phone_diagnostics_fixture_r7($db,2);
$_COOKIE['vp3_phone_device_v1']=$holder['token'];
$id=$holder['device_id'];
$args=['action'=>'check','device_id'=>$id,'generation'=>2];
$check=fn()=>phone_diagnostics_check_r7($db,$args);
$auth=fn()=>phone_diagnostics_authority_r7($db);
$list=fn()=>phone_diagnostics_devices_r7($db,1);
$changes=(int)$db->query('SELECT total_changes()')->fetchColumn();
$db->exec('PRAGMA query_only=1');
$first=$check();
phone_diagnostics_assert_r7($first['busy']===false && $first['receiver_id']===null && $first['device_id']===$id
    && $first['generation']===2 && $first['expires_at']>time(),'current phone preview');
phone_diagnostics_assert_r7(array_keys($first)===['device_id','generation','revision','expires_at','busy','receiver_id']
    && preg_match('/^[a-f0-9]{64}$/D',$first['revision'])===1,'bounded owner-free payload');
phone_diagnostics_assert_r7($list()===[['device'=>$id,'label'=>'Test phone','revision'=>$first['revision']]],'one available phone');
phone_diagnostics_assert_r7($auth()===['owner'=>1,'device'=>$id,'revision'=>$first['revision']],'exact holder');
phone_diagnostics_assert_r7($check()===$first && (int)$db->query('SELECT total_changes()')->fetchColumn()===$changes,'repeated reads leave storage unchanged');
phone_diagnostics_reject_r7(fn()=>phone_diagnostics_devices_r7($db,0),'missing owner');
foreach ([['action'=>'start'],['generation'=>1],['generation'=>'2'],['device_id'=>$other['device_id']],['microphone'=>true]] as $bad) {
    phone_diagnostics_reject_r7(fn()=>phone_diagnostics_check_r7($db,$bad+$args),'malformed or stale check');
}
$saved=$_SERVER;
foreach ([['HTTP_ORIGIN'=>'https://other.test'],['HTTP_SEC_FETCH_SITE'=>'same-site'],['HTTP_X_VP3_PHONE'=>''],
    ['HTTPS'=>'off'],['REQUEST_METHOD'=>'GET']] as $bad) {
    $_SERVER=$bad+$saved;
    phone_diagnostics_reject_r7($check,'bad transport');
}
$_SERVER=$saved;
foreach (['',str_repeat('a',43),$other['token'],[$holder['token']]] as $bad) {
    $_COOKIE['vp3_phone_device_v1']=$bad;
    phone_diagnostics_reject_r7($check,'credential');
}
$_COOKIE['vp3_phone_device_v1']=$holder['token'];
$db->exec('PRAGMA query_only=0');
$now=time();
foreach (["device_status='pending'","device_status='revoked'","device_role='guest'","device_role='device'",
    'expires_at='.$now,'last_seen_at='.($now-60),'last_seen_at='.($now+90)] as $update) {
    $db->beginTransaction();
    $db->exec("UPDATE vp3_phone_devices_v1 SET $update WHERE owner_user_id=1");
    phone_diagnostics_reject_r7($auth,'stale or ineligible phone');
    phone_diagnostics_assert_r7($list()===[],'hidden from receiver');
    $db->rollBack();
}
foreach (["UPDATE users SET is_active=0 WHERE id=1","DELETE FROM role_permissions WHERE permission_key='account.access'",
    "DELETE FROM role_permissions WHERE permission_key='chat.access'"] as $update) {
    $db->beginTransaction();
    $db->exec($update);
    phone_diagnostics_reject_r7($auth,'withdrawn account access');
    phone_diagnostics_reject_r7($list,'withdrawn selector access');
    $db->rollBack();
}
$db->exec("UPDATE vp3_phone_devices_v1 SET expires_at=expires_at+1,last_seen_at=$now WHERE owner_user_id=1");
phone_diagnostics_assert_r7($auth()['revision']===$first['revision'],'heartbeat does not alter revision');
$db->exec("UPDATE vp3_phone_devices_v1 SET generation=generation+1 WHERE owner_user_id=1");
phone_diagnostics_reject_r7($check,'changed generation');
phone_diagnostics_assert_r7($auth()['revision']!==$first['revision'],'new holder revision');
$db->exec('UPDATE vp3_phone_devices_v1 SET generation=2');
foreach ([['role'=>'family'],['assigned'=>true],['expires'=>$now],['expires'=>'bad']] as $policy) {
    $db->beginTransaction();
    $db->prepare('INSERT INTO vp3_phone_controls_v1(owner_user_id,device_id,revision,policy) VALUES(1,?,1,?)')
        ->execute([$id,json_encode($policy)]);
    phone_diagnostics_reject_r7($check,'revoked dashboard control');
    phone_diagnostics_assert_r7($list()===[],'restricted phone excluded');
    $db->rollBack();
}

$db->exec("CREATE TABLE phone_browser_calls_v1(owner_user_id INTEGER,state TEXT,intent_expires_epoch INTEGER);
    CREATE TABLE profile_browser_phone_calls_v1(public_id TEXT,owner_user_id INTEGER,state TEXT,expires_ms INTEGER);
    CREATE TABLE IF NOT EXISTS phone_managed_callback_requests_v1(owner_user_id INTEGER,device_id TEXT,state TEXT,expires_epoch INTEGER)");
foreach ([
    "INSERT INTO vp3_phone_camera_sessions_v1(id,owner_user_id,device_id,agent_id,conversation_id,state,expires_at,holder_seen)
        VALUES('s',1,'$id',0,1,'sharing',$now+90,$now)",
    "INSERT INTO vp3_phone_transcript_grants(device_id,session_id,credential_hash,grant_id,take_id,heartbeat)
        VALUES('$id',1,'credential','grant','taking',$now*1000)",
    "INSERT INTO phone_browser_calls_v1 VALUES(1,'answered',0)",
    "INSERT INTO profile_browser_phone_calls_v1 VALUES('call',1,'dialing',0)",
    "INSERT INTO phone_managed_callback_requests_v1(owner_user_id,device_id,state,expires_epoch)
        VALUES(1,'$id','approved',$now+20)"
] as $update) {
    $db->beginTransaction();
    $db->exec($update);
    phone_diagnostics_assert_r7($check()['busy']===true && $list()===[],'live sensor fenced');
    phone_diagnostics_reject_r7($auth,'busy phone');
    $db->rollBack();
}
$db->exec("INSERT INTO phone_browser_calls_v1 VALUES(2,'answered',0),(1,'prepared',$now-1)");
phone_diagnostics_assert_r7($check()['busy']===false,'expired and unrelated activities ignored');
echo "Phone diagnostic authority $checks checks passed\n";
