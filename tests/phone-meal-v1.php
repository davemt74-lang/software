<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require_once dirname(__DIR__).'/includes/phone-meal-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';

function has_permission(string $key,array $user):bool {return empty($GLOBALS['denied']);}
function vp3_participant_scope_v1():?array {return $GLOBALS['participant']??null;}
function check_meal(bool $condition,string $description):void {
    if (!$condition) throw new RuntimeException($description);
    echo "ok - $description\n";
}

$secret=bin2hex(random_bytes(32));
putenv('VP3_FITNESS_CLIENT_SECRET='.$secret);
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE users(id INTEGER PRIMARY KEY,display_name TEXT,is_active INTEGER);
    INSERT INTO users VALUES(1,'Owner',1),(2,'Other',1);
    CREATE TABLE user_connected_sites(id INTEGER PRIMARY KEY,user_id INTEGER,app_key TEXT,client_id TEXT,status TEXT,metadata_json TEXT);
    INSERT INTO user_connected_sites VALUES(8,1,'fitness','fitness','active',NULL),(9,2,'fitness','fitness','active',NULL)");
vp3_phone_schema_v1($db);
$pair=static function(int $owner,string $role)use($db):array {
    $invite=vp3_phone_owner_v1($db,$owner,'invite',['request_id'=>bin2hex(random_bytes(16))]);
    $phone=vp3_phone_device_v1($db,'','claim',['invite'=>$invite['invite'],'name'=>'Test phone']);
    $device=['device_id'=>$phone['device']['id']];
    $pending=vp3_phone_meal_holder_v1($db,$phone['token'],'meal_status',$device);
    if ($pending!==['eligible'=>false]) throw new RuntimeException('Pending device allowed');
    vp3_phone_owner_v1($db,$owner,'approve',$device+['request_id'=>bin2hex(random_bytes(16)),
        'generation'=>$phone['device']['generation'],'allow_location'=>false,'role'=>$role]);
    return [$phone['token'],$device];
};
[$token,$device]=$pair(1,'owner');
[$guestToken,$guest]=$pair(1,'guest');
[$otherToken,$other]=$pair(2,'owner');
$holder=static fn(string $action='meal_open')=>vp3_phone_meal_holder_v1($db,$token,$action,$device);
$wire=static function(array $extra,int $owner=1)use($db,$secret):array {
    $body=json_encode($extra+['uid'=>$owner,'ts'=>time(),'op'=>'meal'],JSON_THROW_ON_ERROR);
    return vp3_fit_receive_v1($db,$secret,$body,hash_hmac('sha256',"VP3-Fitness/13\n".$body,$secret));
};
$verify=static fn(string $proof,int $owner=1)=>$wire(['proof'=>$proof],$owner);
$off=['eligible'=>false];
$locked=['state'=>'locked'];
$ready=['state'=>'ready'];
$changes=static fn()=>(int)$db->query('SELECT total_changes()')->fetchColumn();
$before=$changes();
ob_start();
vp3_phone_http_send_v1($holder('meal_status'));
check_meal(json_decode(ob_get_clean(),true)===['ok'=>true,'eligible'=>true],'legacy login-only link gets only a menu flag');
$open=$holder();
$proof=$open['proof'];
check_meal(array_keys($open)===['eligible','proof'] && $open['eligible']
    && preg_match('/^[0-9]{10}\.[a-f0-9]{32}\.[a-f0-9]{64}$/D',$proof)
    && !str_contains($proof,$device['device_id']) && $holder()['proof']!==$proof,'open returns fresh opaque proof');
check_meal($verify($proof)===$ready && $verify($proof,2)===$locked,'signed verification binds the exact Fitness owner');
check_meal($changes()===$before && !vp3_fit_schema_ready_v1($db),'no mutation, reporting consent or specialist setup');
check_meal(vp3_phone_meal_holder_v1($db,$guestToken,'meal_open',$guest)===$off
    && vp3_phone_meal_holder_v1($db,$otherToken,'meal_open',$device)===$off
    && vp3_phone_meal_holder_v1($db,$token,'meal_status',$other)===$off,'reject guests and mismatched pairings');
try {
    vp3_phone_meal_holder_v1($db,$token,'meal_open',$device+['photo'=>'private']);
    throw new LogicException('Unexpected field accepted');
} catch (RuntimeException $e) {
    check_meal($e->getCode()===422,'reject extra holder fields');
}
check_meal($wire([])===$locked && $wire(['proof'=>[]])===$locked && $wire(['proof'=>$proof,'photo'=>'private'])===$locked
    && $verify($proof."\n")===$locked && $verify(substr($proof,0,-1).($proof[-1]==='0'?'1':'0'))===$locked,
    'reject wrong payload, extra fields and tampering');
$row=vp3_phone_row_v1($db,1,$device['device_id']);
foreach ([time()-1,time()+700] as $expiry) {
    $challenge=$expiry.'.'.bin2hex(random_bytes(16));
    check_meal($verify($challenge.'.'.vp3_phone_meal_mac_v1($secret,$row,8,$challenge))===$locked,
        'reject valid MAC outside the ten-minute window');
}
$blocked=static fn()=>$holder('meal_status')===$off && $holder()===$off && $verify($proof)===$locked;
$participant=['owner'=>1];
check_meal($blocked(),'participant cannot launch');
unset($participant);
$denied=true;
check_meal($blocked(),'lost account access invalidates a launch');
unset($denied);
putenv('VP3_FITNESS_CLIENT_SECRET=invalid');
check_meal($holder()===$off,'unconfigured Fitness client stays hidden');
putenv('VP3_FITNESS_CLIENT_SECRET='.$secret);
foreach ([['role'=>'employee'],['assigned'=>true],['expires'=>time()-1]] as $policy) {
    vp3_phone_sql_v1($db,'INSERT INTO vp3_phone_controls_v1(owner_user_id,device_id,revision,policy) VALUES(1,?,1,?)',
        [$device['device_id'],json_encode($policy,JSON_THROW_ON_ERROR)]);
    check_meal($blocked(),'live dashboard restrictions override the original owner approval');
    $db->exec('DELETE FROM vp3_phone_controls_v1');
}
foreach ([
    "UPDATE users SET is_active=0 WHERE id=1",
    "UPDATE user_connected_sites SET status='revoked' WHERE user_id=1",
    "UPDATE user_connected_sites SET metadata_json='{\"fitness_status\":\"pending\"}' WHERE user_id=1",
    "UPDATE vp3_phone_devices_v1 SET device_status='revoked' WHERE owner_user_id=1",
    "UPDATE vp3_phone_devices_v1 SET expires_at=1 WHERE owner_user_id=1",
    "UPDATE vp3_phone_devices_v1 SET token_hash='replacement' WHERE owner_user_id=1 AND device_role='owner'",
] as $sql) {
    $db->beginTransaction();
    $db->exec($sql);
    check_meal($blocked() && $db->inTransaction(),'revocation, expiry and token changes fail closed without committing');
    $db->rollBack();
}
$db->exec("UPDATE user_connected_sites SET id=11,metadata_json='{\"fitness_status\":\"confirmed\"}' WHERE user_id=1");
check_meal($verify($proof)===$locked && $verify($holder()['proof'])===$ready,'replacement confirmed grant requires a fresh launch');

$none=['fitness'=>false,'fourbag'=>false,'eligible'=>false];
$both=['fitness'=>true,'fourbag'=>true,'eligible'=>true];
$apps=static fn()=>$holder('connected_apps');
check_meal($apps()===['fitness'=>true,'fourbag'=>false,'eligible'=>true],'confirmed identity without sharing still has Meal Photo');
$db->exec("CREATE TABLE vp3_fourbag_v33(owner_id INTEGER PRIMARY KEY,link_state TEXT,created_at INTEGER)");
$db->prepare("INSERT INTO vp3_fourbag_v33 VALUES(1,'linked',?)")->execute([time()]);
check_meal($apps()===$both,'Home exposes only the connection flags for this personal owner');
check_meal(vp3_phone_meal_holder_v1($db,$guestToken,'connected_apps',$guest)===$none &&
    vp3_phone_meal_holder_v1($db,$otherToken,'connected_apps',$device)===$none &&
    !vp3_phone_meal_holder_v1($db,$otherToken,'connected_apps',$other)['fourbag'],'No guest or foreign app discovery');
$db->exec("UPDATE user_connected_sites SET status='revoked' WHERE user_id=1");
putenv('VP3_FITNESS_CLIENT_SECRET=invalid');
check_meal($apps()===['fitness'=>false,'fourbag'=>true,'eligible'=>false],'Fourbag works without Fitness or its client key');
$db->exec("UPDATE vp3_fourbag_v33 SET link_state='paused'");
check_meal($apps()===$none,'No inactive app tiles');
$db->exec("UPDATE vp3_fourbag_v33 SET link_state='linked',created_at=1");
check_meal($apps()===$none,'Expired Fourbag link hidden');
