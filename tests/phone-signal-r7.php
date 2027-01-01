<?php
declare(strict_types=1);
require_once __DIR__.'/phone-diagnostics-fixture-r7.php';
require_once dirname(__DIR__).'/includes/homeserver-https-relay-v1300.php';
require_once dirname(__DIR__).'/includes/phone-signal-r7.php';
function db(): PDO { return $GLOBALS['db']; }

// Run the real file-backed exchange inside a fresh temp root. A test must
// never open a rendezvous for a user in an installation sharing this path.
if ($argc===1) {
    $tmp=sys_get_temp_dir().'/phone-check-'.bin2hex(random_bytes(12));
    if (!mkdir($tmp,0700)) exit(1);
    try {
        $process=proc_open([PHP_BINARY,'-d','sys_temp_dir='.$tmp,__FILE__,$tmp],[STDIN,STDOUT,STDERR],$pipes);
        $status=proc_close($process);
    } finally {
        foreach (glob($tmp.'/vp3-r7-*') as $dir) {
            foreach (glob($dir.'/*') as $file) unlink($file);
            rmdir($dir);
        }
        rmdir($tmp);
    }
    exit($status);
}
if ($argc!==2 || realpath(sys_get_temp_dir())!==realpath($argv[1]) ||
    !preg_match('/^phone-check-[a-f0-9]{24}$/D',basename($argv[1])) || glob($argv[1].'/*')) exit(1);

$checks=0;
$db=phone_diagnostics_test_db_r7();
$phone=phone_diagnostics_fixture_r7($db);
$second=phone_diagnostics_fixture_r7($db,1,'Other phone');
$other=phone_diagnostics_fixture_r7($db,2);
$db->exec("CREATE TABLE homeserver_https_sessions(user_id INTEGER,device_id TEXT,session_token_hash TEXT,status TEXT,last_seen_at TEXT);
    CREATE TABLE homeserver_connections(user_id INTEGER,device_id TEXT,homeserver_token_enc TEXT,relay_token_enc TEXT,status TEXT);
    CREATE TABLE phone_browser_calls_v1(owner_user_id INTEGER,state TEXT,intent_expires_epoch INTEGER);");
foreach ([1,2] as $owner) {
    $token=bin2hex(random_bytes(32));
    $device='hs-'.bin2hex(random_bytes(12));
    $credentials[$owner]=['HTTP_X_HOMESERVER_DEVICE'=>$device,'HTTP_X_VP3_HOMESERVER_SESSION'=>$token];
    $db->prepare("INSERT INTO homeserver_https_sessions VALUES(?,?,?,'active',CURRENT_TIMESTAMP)")
        ->execute([$owner,$device,hash('sha256',$token)]);
    $db->prepare("INSERT INTO homeserver_connections VALUES(?,?,'present',NULL,'paired')")
        ->execute([$owner,$device]);
}
$mobile=function(array $body,array $source=[]) use ($db,$phone): array {
    $_COOKIE['vp3_phone_device_v1']=($source?:$phone)['token'];
    return phone_signal_exchange_r7($db,$body,true);
};
$home=function(array $body,int $owner=1,array $overrides=[]) use ($db,$credentials): array {
    $_SERVER=$overrides+$credentials[$owner]+$_SERVER;
    return phone_signal_exchange_r7($db,$body,false);
};
$list=['action'=>'list'];
$review=['action'=>'review'];
$selector=$home($list);
$devices=array_column($selector['devices'],null,'device');
$id=$phone['device_id'];
phone_diagnostics_assert_r7(isset($devices[$id],$devices[$second['device_id']]) && count($devices)===2,'own devices only');
phone_diagnostics_reject_r7(fn()=>$home($list,1,['HTTP_X_HOMESERVER_DEVICE'=>$credentials[2]['HTTP_X_HOMESERVER_DEVICE']]),'foreign receiver');
phone_diagnostics_reject_r7(fn()=>$home($list,1,['HTTP_X_VP3_HOMESERVER_SESSION'=>'invalid']),'wrong session');
$sid=bin2hex(random_bytes(16));
$open=['action'=>'open','sid'=>$sid,'box'=>base64_encode(random_bytes(128)),'device'=>$id,'revision'=>$devices[$id]['revision']];
$answer=['action'=>'answer','sid'=>$sid,'box'=>base64_encode(random_bytes(128))];
$poll=['action'=>'poll','sid'=>$sid];
$close=['action'=>'close','sid'=>$sid];
foreach ([['device'=>$other['device_id']],['revision'=>str_repeat('0',64)],['sid'=>'short'],['box'=>'bad'],
    ['box'=>str_repeat('A',24580)],['action'=>'answer'],['other'=>'unexpected']] as $invalid) {
    phone_diagnostics_reject_r7(fn()=>$home($invalid+$open),'invalid request');
}
phone_diagnostics_reject_r7(fn()=>$home($open,2),'target belongs to another owner');
phone_diagnostics_reject_r7(fn()=>$mobile($open),'holder cannot open');
phone_diagnostics_reject_r7(fn()=>$mobile($list),'holder cannot enumerate');
$before=$db->query('SELECT total_changes()')->fetchColumn();
$db->exec('PRAGMA query_only=1');
phone_diagnostics_assert_r7($home($open)['remaining']===180,'offer');
phone_diagnostics_reject_r7(fn()=>$home($open),'open replay');
phone_diagnostics_reject_r7(fn()=>$mobile($review,$second),'second device');
phone_diagnostics_reject_r7(fn()=>$mobile($review,$other),'cross account');
phone_diagnostics_reject_r7(fn()=>$home($poll,2),'wrong owner receiver');
phone_diagnostics_reject_r7(fn()=>$mobile($poll),'poll before answer');
phone_diagnostics_reject_r7(fn()=>$mobile(['sid'=>bin2hex(random_bytes(16))]+$answer),'late answer');
$offer=$mobile($review);
phone_diagnostics_assert_r7($offer['box']===$open['box'] && $offer['home']===$selector['home']
    && $offer['sid']===$sid && $offer['revision']===$open['revision'] && $offer['device']===$id,'review bound to exact route');
phone_diagnostics_assert_r7(!isset($home($poll)['box']),'no response before consent');
phone_diagnostics_assert_r7($mobile($answer)['remaining']===65,'explicit answer');
phone_diagnostics_reject_r7(fn()=>$mobile($answer),'answer replay');
phone_diagnostics_reject_r7(fn()=>$mobile($review),'review after answer');
phone_diagnostics_assert_r7($home($poll)['box']===$answer['box'] && !isset($mobile($poll)['box']),'only receiver gets response');
phone_diagnostics_assert_r7($db->query('SELECT total_changes()')->fetchColumn()===$before,'no paired state modifications');
$db->exec('PRAGMA query_only=0');

foreach (["UPDATE homeserver_connections SET status='revoked' WHERE user_id=1",
    "UPDATE homeserver_connections SET device_id='other' WHERE user_id=1",
    "UPDATE homeserver_https_sessions SET last_seen_at=datetime('now','-20 seconds') WHERE user_id=1",
    "UPDATE homeserver_https_sessions SET last_seen_at=datetime('now','+30 seconds') WHERE user_id=1",
    "UPDATE homeserver_https_sessions SET status='revoked' WHERE user_id=1",
    "UPDATE homeserver_https_sessions SET session_token_hash=lower(hex(randomblob(32))) WHERE user_id=1",
    "UPDATE vp3_phone_devices_v1 SET generation=generation+1 WHERE id='$id'",
    "UPDATE vp3_phone_devices_v1 SET expires_at=1 WHERE id='$id'",
    "UPDATE vp3_phone_devices_v1 SET last_seen_at=1 WHERE id='$id'",
    "UPDATE vp3_phone_devices_v1 SET device_status='revoked' WHERE id='$id'",
    "INSERT INTO phone_browser_calls_v1 VALUES(1,'answered',0)",
    "UPDATE users SET is_active=0 WHERE id=1",
    "DELETE FROM role_permissions WHERE permission_key='account.access'"] as $mutation) {
    $db->beginTransaction();
    $db->exec($mutation);
    phone_diagnostics_reject_r7(fn()=>$home($poll),'receiver loses authority');
    phone_diagnostics_reject_r7(fn()=>$mobile($poll),'phone loses authority');
    $db->rollBack();
}
$db->exec('PRAGMA query_only=1');
phone_diagnostics_assert_r7($mobile($close)===['closed'=>true,'confirmed'=>false],'unconfirmed first stop');
phone_diagnostics_reject_r7(fn()=>$home(['sid'=>bin2hex(random_bytes(16))]+$open),'replacement before both active ends stop');
phone_diagnostics_assert_r7($home($poll)===['closed'=>true,'confirmed'=>true],'remote stop observed without media');
phone_diagnostics_assert_r7($home($close)===['closed'=>true,'confirmed'=>true],'both stops');
phone_diagnostics_assert_r7($mobile($poll)===['closed'=>true,'confirmed'=>true],'both confirmations');
phone_diagnostics_reject_r7(fn()=>$home($open),'open replay after close');
$next=['sid'=>bin2hex(random_bytes(16))]+$open;
$home($next);
phone_diagnostics_reject_r7(fn()=>$mobile($answer),'old answer');
phone_diagnostics_reject_r7(fn()=>$home($close),'old close');
phone_diagnostics_assert_r7(!$home(['sid'=>$next['sid']]+$close)['confirmed'],'receiver stop first');
phone_diagnostics_assert_r7($mobile(['sid'=>$next['sid']]+$close)['confirmed'],'holder confirms');
phone_diagnostics_reject_r7(fn()=>$home($open),'replayed first invitation across restarts');

// These files only exist under our fresh, process-private test directory.
$directory=glob($argv[1].'/vp3-r7-*')[0];
$key=hash('sha256','1');
$path=$directory.'/'.$key;
$lock=fopen($directory.'/lock-'.$key[0],'r');
$third=['sid'=>bin2hex(random_bytes(16))]+$open;
$home($third);
phone_diagnostics_assert_r7(flock($lock,LOCK_EX|LOCK_NB),'test blocker');
$start=hrtime(true);
phone_diagnostics_reject_r7(fn()=>$mobile($review),'contended reader times out');
phone_diagnostics_assert_r7((hrtime(true)-$start)<1500000000,'bounded lock wait');
flock($lock,LOCK_UN);
phone_diagnostics_assert_r7($mobile($review)['sid']===$third['sid'],'contention left invitation untouched');

// Simulate a policy changing exactly at lock acquisition. The locator read
// sees revision 0. The second read must reject revision 1 before any response.
$db->exec('PRAGMA query_only=0');
$db->sqliteCreateFunction('fenced_revision',static function() use ($lock) {
    if (!flock($lock,LOCK_EX|LOCK_NB)) return 1;
    flock($lock,LOCK_UN);
    return 0;
},0);
$db->exec("CREATE TEMP VIEW vp3_phone_controls_v1 AS SELECT 1 AS owner_user_id,'$id' AS device_id,
    '{}' AS policy,fenced_revision() AS revision");
phone_diagnostics_reject_r7(fn()=>$mobile($review),'permission changed during lock');
$db->exec('DROP VIEW temp.vp3_phone_controls_v1; PRAGMA query_only=1');
fclose($lock);
phone_diagnostics_assert_r7($mobile($review)['sid']===$third['sid'],'fresh scope restored');
file_put_contents($path.'.new','{"stopped":');
phone_diagnostics_reject_r7(fn()=>$mobile($review),'partial stop cannot resurrect the offer');
phone_diagnostics_assert_r7(!file_exists($path) && !file_exists($path.'.new'),'interrupted files discarded');
file_put_contents($path,'{"broken":');
phone_diagnostics_reject_r7(fn()=>$mobile($review),'damaged slot not served');
phone_diagnostics_assert_r7(!file_exists($path),'corrupt slot cleared');
$home(['sid'=>bin2hex(random_bytes(16))]+$open);
phone_diagnostics_assert_r7($mobile($review)['box']===$open['box'],'new invitation works after interruption');

// Clock-driven checks avoid sleeping and exercise both liveness cutoffs.
$receiver=['owner'=>1,'home'=>$selector['home'],'binding'=>bin2hex(random_bytes(32))];
$handset=['owner'=>1,'device'=>$id,'revision'=>$open['revision']];
$slot=null;
phone_signal_step_r7($slot,$open,$receiver,null,100);
phone_diagnostics_reject_r7(fn()=>phone_signal_step_r7($slot,$review,$receiver,$handset,99),'clock rollback');
phone_diagnostics_reject_r7(fn()=>phone_signal_step_r7($slot,$review,$receiver,$handset,109),'lost HomeServer');
phone_signal_step_r7($slot,$answer,$receiver,$handset,101);
phone_signal_step_r7($slot,$poll,$receiver,null,106);
phone_diagnostics_reject_r7(fn()=>phone_signal_step_r7($slot,$poll,$receiver,$handset,103),'clock rolled back after accepted answer');
phone_diagnostics_reject_r7(fn()=>phone_signal_step_r7($slot,$poll,$receiver,null,110),'lost phone');
for ($t=107;$t<166;$t+=6) {
    phone_signal_step_r7($slot,$poll,$receiver,$handset,$t);
    phone_signal_step_r7($slot,$poll,$receiver,null,$t);
}
phone_diagnostics_reject_r7(fn()=>phone_signal_step_r7($slot,$poll,$receiver,null,166),'fixed media expiry');
echo "Phone signal $checks checks passed\n";
