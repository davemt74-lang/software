<?php
declare(strict_types=1);

require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-arrival-chat-v1.php';
require_once dirname(__DIR__).'/includes/phone-location-memory-chat-v1.php';

$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($dsn!==''){
    $dsn=preg_replace('/;dbname=[^;]*/','',$dsn);
    $server=ppd_connect($dsn);$database='vp3_location_memory_'.bin2hex(random_bytes(5));
    $server->exec('CREATE DATABASE '.$database);
    register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));
    $dsn.=';dbname='.$database;
}
$GLOBALS['ppd_db']=$pdo=ppd_connect($dsn?:'sqlite::memory:');
ppd_schema($pdo);vp3_phone_owner_location_install_v1($pdo);
ppd_check(vp3_location_memory_ready_v1($pdo),'Location memory installs repeatedly');

putenv('VP3_PHONE_ROUTE_OSRM_URL=http://127.0.0.1:1');
putenv('VP3_PHONE_DRIVE_OVERPASS_URL=http://127.0.0.1:1/interpreter');
$paired=ppd_make($pdo,1,'Owner companion');
$other=ppd_make($pdo,2,'Other companion');
$device=$paired['device'];$now=time();
$write=static fn(array $fields,int $owner=1):array=>vp3_location_memory_owner_v1($pdo,$owner,'location_memory_write',$fields)['location_memory'];
$view=static fn(int $owner=1):array=>vp3_location_memory_owner_v1($pdo,$owner,'location_memory',[])['location_memory'];
$keys=['device_id'=>$device['id'],'generation'=>$device['generation'],'duration_minutes'=>30,
    'latitude'=>33.451,'longitude'=>-112.08,'accuracy'=>5.0,'fix_at'=>$now];
$start=static fn(array $extra=[]):array=>vp3_phone_owner_location_action_v1($pdo,1,'owner_trip_start',
    ['request_id'=>bin2hex(random_bytes(16))]+$extra+$keys)['owner_location'];
$trip=$start();
$current=$trip['trip']['current'];$ref=$current['trip_ref'];
$scope=['device_id'=>$device['id'],'trip_ref'=>$ref];
$end=static fn(string $share)=>vp3_phone_owner_location_action_v1($pdo,1,'owner_trip_end',
    ['device_id'=>$device['id'],'share_ref'=>$share,'request_id'=>bin2hex(random_bytes(16))]);

$place=['id'=>'node:101','name'=>'Route Tacos','latitude'=>33.46,'longitude'=>-112.06,'phone'=>'+16025550137',
    'cuisines'=>['mexican'],'eta_seconds'=>450,'detour_seconds'=>90];
vp3_phone_drive_owner_v1($pdo,1,'drive_discovery_set',$scope+['enabled'=>true]);
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_drive_discovery_v1 SET checked_epoch=?,target_hash=?,motion_epoch=?,bearing=?,scan_bearing=?,result_json=? WHERE trip_ref=?',
    [$now,vp3_phone_drive_target_hash_v1(null),$now,90,90,json_encode([$place],JSON_THROW_ON_ERROR),$ref]);
ppd_check($view()['visits']===[]&&$view()['saved']===[]&&$view()['preferences']===[],'viewing a suggested restaurant creates no memory');
ppd_reject(409,fn()=>$write($scope+['choice'=>'remember']),'a live trip cannot be archived as a completed summary');
ppd_reject(404,fn()=>$write($scope+['choice'=>'save','stop_id'=>$place['id']],2),'another account cannot save this trip result');
ppd_reject(409,fn()=>$write($scope+['choice'=>'visit','stop_id'=>'node:999']),'a forged stop cannot be confirmed');
ppd_reject(422,fn()=>$write($scope+['choice'=>'save','stop_id'=>$place['id'],'label'=>'Forged Place']),'the browser cannot supply memory labels');
$saved=$write($scope+['choice'=>'save','stop_id'=>$place['id']]);
ppd_check($saved['saved'][0]['label']==='Route Tacos'&&$saved['visits']===[]&&$saved['preferences']===[],'saving a stop does not claim a visit or infer a cuisine preference');
$pref=$write($scope+['choice'=>'prefer','stop_id'=>$place['id']]);
ppd_check(count($pref['preferences'])===1&&isset(vp3_location_memory_hints_v1($pdo,1)['cuisines']['mexican']),'More like this makes a cuisine hint explicit');
ppd_check($view(2)['saved']===[]&&$view(2)['preferences']===[]&&$view(2)['visits']===[],'other owners cannot read the preferences');
$stops=[['id'=>'node:102','cuisines'=>['american']],['id'=>'node:103','cuisines'=>['mexican']],['id'=>'node:101','cuisines'=>['mexican']]];
ppd_check(array_column(vp3_location_memory_rank_v1($stops,vp3_location_memory_hints_v1($pdo,1)),'id')===['node:101','node:103','node:102'],'preferences rerank already eligible stops without introducing a new candidate');
$write(['choice'=>'forget','memory_ref'=>$pref['preferences'][0]['memory_ref']],2);
ppd_check(count($view()['preferences'])===1,'forgetting another owner’s reference cannot remove it');
$write(['choice'=>'forget','memory_ref'=>$pref['preferences'][0]['memory_ref']]);
ppd_check(vp3_location_memory_hints_v1($pdo,1)['cuisines']===[],'forgetting a preference removes its cuisine hint');
vp3_phone_drive_owner_v1($pdo,1,'drive_discovery_set',$scope+['enabled'=>false]);
ppd_reject(409,fn()=>$write($scope+['choice'=>'visit','stop_id'=>$place['id']]),'discarded discovery results cannot be replayed as visits');
$visit=$write($scope+['choice'=>'visit','saved_ref'=>$saved['saved'][0]['memory_ref']]);
$dup=$write($scope+['choice'=>'visit','saved_ref'=>$saved['saved'][0]['memory_ref']]);
ppd_check(count($dup['visits'])===1&&$dup['visits'][0]['memory_ref']===$visit['visits'][0]['memory_ref'],'a saved stop can be confirmed even after the discovery window ends, and retries are idempotent');
ppd_check(!preg_match('/latitude|longitude|phone|\+16025550137|scan_bearing/',json_encode($view()['saved'],JSON_THROW_ON_ERROR)),
    'saved stop data contains no coordinates, phone or heading');
$end($current['share_ref']);
$memory=$write($scope+['choice'=>'remember']);
ppd_check(count($memory['summaries'])===1&&$memory['visits'][0]['ended_epoch']!==null,'the ended trip exposes an explicitly saved private summary and confirmed visit');
[$answer,$kind]=vp3_location_memory_chat_snapshot_v1($pdo,1,['action'=>'tripstops','target'=>''],$now+1);
$reply=['owner_user_id'=>1,'map_link'=>$kind,'answer'=>$answer];
ppd_check(!str_contains($answer,'Route Tacos')&&str_contains(vp3_location_memory_chat_answer_v1($pdo,$reply,$now+1),'Route Tacos'),'Chat stores a reference and resolves the confirmed stop');
$reply['owner_user_id']=2;
ppd_check(!str_contains(vp3_location_memory_chat_answer_v1($pdo,$reply,$now+1),'Route Tacos'),'a reference cannot be resolved by another owner');
$reply['owner_user_id']=1;
ppd_check(!str_contains(vp3_location_memory_chat_answer_v1($pdo,$reply,$now+31*86400),'Route Tacos'),'expired history cannot be hydrated by private Chat');
$write(['choice'=>'forget','memory_ref'=>$memory['visits'][0]['memory_ref']]);
ppd_check(!str_contains(vp3_location_memory_chat_answer_v1($pdo,$reply,$now+1),'Route Tacos'),'forgetting the visit removes it from existing private Chat answers');
vp3_phone_owner_v1($pdo,1,'revoke',['device_id'=>$device['id'],'generation'=>$device['generation'],'request_id'=>bin2hex(random_bytes(16))]);
ppd_check($view()['summaries']===[]&&count($view()['saved'])===1,'revoking a phone removes its trip memories and retains the account-owned saved stop');

echo 'PHONE_LOCATION_MEMORY_V1=PASS ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
