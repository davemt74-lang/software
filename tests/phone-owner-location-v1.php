<?php
declare(strict_types=1);

// Isolated location and notification integration: no real sensors or push provider.
$root=sys_get_temp_dir().'/vp3-owner-location-'.bin2hex(random_bytes(8));
mkdir($root.'/private',0700,true);define('STONEFELLOW_ROOT',$root);
$key=random_bytes(32);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
register_shutdown_function(static function()use($root):void{unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);});
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($dsn!==''){
    $dsn=preg_replace('/;dbname=[^;]*/','',$dsn);$server=ppd_connect($dsn);$database='vp3_owner_location_'.bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE '.$database);register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));$dsn.=';dbname='.$database;
}
$GLOBALS['ppd_db']=$pdo=ppd_connect($dsn?:'sqlite::memory:');$now=time();
ppd_schema($pdo);vp3_phone_push_delivery_install_v1($pdo);vp3_phone_owner_location_install_v1($pdo);
ppd_check(vp3_phone_owner_location_ready_v1($pdo),'repeatable explicit location migration');
vp3_phone_push_configure_v1($pdo,['role'=>'admin'],true,$now,$key);
vp3_phone_push_delivery_configure_v1($pdo,['role'=>'admin'],['enabled'=>true,'revision'=>1,'subject'=>'ops@example.test'],$now,$key);
vp3_phone_push_delivery_heartbeat_v1($pdo,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
$a=ppd_make($pdo,1,'Selected phone');$b=ppd_make($pdo,1,'Other phone');$c=ppd_make($pdo,2,'Other account');
ppd_subscribe($pdo,$a,$now,$key);
// Approval alerts have their own audit suite; isolate the location-source transport.
$pdo->exec("DELETE FROM vp3_phone_push_outbox_v1 WHERE source_type='approval'");
$id=$a['device']['id'];$d=ppd_row($pdo,$a);
$body=['request_id'=>bin2hex(random_bytes(16)),'device_id'=>$id,'generation'=>(int)$d['generation'],'latitude'=>33.44838,'longitude'=>-112.07404,'accuracy'=>8,'fix_at'=>$now];
$push=fn(array $input)=>vp3_phone_owner_location_action_v1($pdo,1,'push_location',$input);
foreach([null,'15',15.5,-1,5,61,false] as $invalid)ppd_reject(422,fn()=>$push($body+['duration_minutes'=>$invalid]),'invalid sharing duration rejected');
ppd_reject(404,fn()=>vp3_phone_owner_location_action_v1($pdo,2,'push_location',$body),'another owner cannot share to this phone');
ppd_reject(422,fn()=>$push(array_replace($body,['latitude'=>91])),'invalid coordinates rejected');
ppd_reject(422,fn()=>$push(array_replace($body,['fix_at'=>$now-65])),'stale sensor readings rejected');
ppd_reject(409,fn()=>$push(array_replace($body,['generation'=>0])),'stale pairing version rejected');
ppd_reject(422,fn()=>$push($body+['target_url'=>'https://example.test']),'unrecognized fields rejected');
$pendingInvite=vp3_phone_owner_v1($pdo,1,'invite',['request_id'=>bin2hex(random_bytes(16))]);
$pending=vp3_phone_device_v1($pdo,'','claim',['invite'=>$pendingInvite['invite'],'name'=>'Pending phone']);
ppd_reject(403,fn()=>$push(array_replace($body,['device_id'=>$pending['device']['id'],'generation'=>1])),'pending phones cannot receive location shares');
$result=$push($body);$point=$result['owner_location']['point'];$ref=$point['share_ref'];
// An existing installation can upgrade in place, retaining its share and receipt.
$pdo->exec('ALTER TABLE vp3_phone_owner_locations_v1 DROP COLUMN ends_epoch');
unset(schema_metadata_state($pdo)->columns['vp3_phone_owner_locations_v1']);
ppd_check(!vp3_phone_owner_location_ready_v1($pdo)&&!vp3_phone_owner_location_view_v1($pdo,$d,$now)['ready'],'unupgraded reads fail closed without installing columns');
vp3_phone_owner_location_install_v1($pdo);vp3_phone_owner_location_install_v1($pdo);
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,$now)['point']===$point&&$point['ends_epoch']===0,'additive repeatable duration migration preserves an existing share');
ppd_check($point['latitude']===33.44838&&$point['longitude']===-112.07404,'owner shares a fresh exact location');
ppd_check($result['owner_location']['notification']['state']==='queued','share atomically queues a notification');
$status=vp3_phone_device_v1($pdo,$a['token'],'status',[]);
ppd_check($status['device']['owner_location']['point']===$point&&!$status['device']['allow_location']&&$status['device']['location_state']==='off','receiving owner location never starts or requires holder GPS');
ppd_check(vp3_phone_device_v1($pdo,$b['token'],'status',[])['device']['owner_location']['point']===null,'another phone on the same account cannot see the point');
ppd_check(vp3_phone_device_v1($pdo,$c['token'],'status',[])['device']['owner_location']['point']===null,'another account cannot see the point');
$replay=$push($body);
ppd_check($replay['duplicate']&&$replay['owner_location']['point']['share_ref']===$ref&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_push_outbox_v1')->fetchColumn()===1,'lost start acknowledgement cannot duplicate a session or alert');
ppd_reject(409,fn()=>$push(array_replace($body,['latitude'=>34])),'same operation cannot share different coordinates');
ppd_reject(403,fn()=>vp3_phone_device_v1($pdo,$a['token'],'push_location',$body),'holder credential cannot impersonate the owner writer');
$fix=['device_id'=>$id,'request_id'=>bin2hex(random_bytes(16)),'share_ref'=>$ref,'latitude'=>33.449,'longitude'=>-112.075,'accuracy'=>7,'fix_at'=>$now+1];
$updated=vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',$fix);
ppd_check($updated['owner_location']['point']['latitude']===33.449&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_push_outbox_v1')->fetchColumn()===1,'live movement updates the same share without another alert');
vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',array_replace($fix,['fix_at'=>$now,'latitude'=>32]));
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,$now)['point']['latitude']===33.449,'out-of-order sensor responses cannot move the map backwards');
ppd_reject(409,fn()=>vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',array_replace($fix,['share_ref'=>str_repeat('a',32)])),'replaced session updates rejected');
$event=$pdo->query('SELECT * FROM vp3_phone_push_outbox_v1')->fetch(PDO::FETCH_ASSOC);$source=vp3_phone_push_delivery_event_source_v1($event);
ppd_check(vp3_phone_push_source_target_v1($pdo,$d,$source,$now)===['tab'=>'location'],'notification targets the dedicated Location tab');
ppd_check(vp3_phone_push_source_target_v1($pdo,ppd_row($pdo,$b),$source,$now)===null,'notification cannot resolve on a different phone');
ppd_check(!str_contains(json_encode($event),'33.44838')&&!str_contains(json_encode($event),'latitude'),'notification queue excludes GPS coordinates');
$sent=[];$dispatch=time();
vp3_phone_push_delivery_run_v1($pdo,5,'vp3_phone_push_source_current_v1',static function(array $sub,array $vapid,string $payload)use(&$sent):array{$sent[]=json_decode($payload,true);return ppd_accepted();},$dispatch,$key,static fn():int=>$dispatch);
ppd_check(count($sent)===1&&array_keys($sent[0])===['v','event_ref','receipt_token'],'transport sends only the existing opaque notification envelope');
$opened=vp3_phone_device_v1($pdo,$a['token'],'push_resolve',['device_id'=>$id,'event_ref'=>$event['event_ref']]);
ppd_check($opened['target']===['tab'=>'location']&&$opened['opened_epoch']>0,'authenticated tap resolves and records opened status');
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,$now)['notification']['opened_epoch']>0,'owner panel sees the real notification outcome');
ppd_check(vp3_phone_notification_history_v1($pdo,$d,time(),true)['items'][0]['kind']==='owner_location','location alerts appear in the shared notification history');
// Expiry is measured from the last server-accepted update, independent of test speed.
$leaseEnd=(int)$pdo->query('SELECT expires_epoch FROM vp3_phone_owner_locations_v1')->fetchColumn();
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,$leaseEnd-1)['point']!==null,'share remains available immediately before its accepted-update lease expires');
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,$leaseEnd)['point']===null,'abandoned share expires at its exact accepted-update lease boundary');
$stop=['device_id'=>$id,'share_ref'=>$ref,'request_id'=>bin2hex(random_bytes(16))];
vp3_phone_owner_location_action_v1($pdo,1,'owner_location_stop',$stop);
ppd_check(vp3_phone_device_v1($pdo,$a['token'],'status',[])['device']['owner_location']['point']===null,'stopping clears the point from the phone');
ppd_check($pdo->query('SELECT latitude FROM vp3_phone_owner_locations_v1')->fetchColumn()===null,'stopping erases stored coordinates');
ppd_check(!vp3_phone_push_source_current_v1($pdo,$d,$source,$now),'stopped share invalidates its notification source');
ppd_reject(409,fn()=>vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',$fix),'late movement cannot restart a stopped share');
ppd_check($push($body)['owner_location']['point']===null,'replaying an old start cannot resurrect a stopped share');
$again=$push(array_replace($body,['request_id'=>bin2hex(random_bytes(16))]));
ppd_check($again['owner_location']['point']['share_ref']!==$ref,'a new explicit share gets a new notification identity');
foreach([0,15,30,60] as $minutes){
    $timedBody=array_replace($body,['request_id'=>bin2hex(random_bytes(16)),'duration_minutes'=>$minutes,'fix_at'=>time()]);
    $timed=$push($timedBody)['owner_location']['point'];
    ppd_check($timed['ends_epoch']===($minutes?$timed['shared_epoch']+$minutes*60:0),'selected sharing duration is fixed by the server: '.$minutes);
    ppd_check($push($timedBody)['duplicate'],'timed request replay preserves its exact share');
    ppd_reject(409,fn()=>$push(array_replace($timedBody,['duration_minutes'=>$minutes===15?30:15])),'reused operation cannot change sharing duration');
}
$timedRef=$timed['share_ref'];
$timedFix=array_replace($fix,['share_ref'=>$timedRef,'fix_at'=>time()]);
ppd_reject(422,fn()=>vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',$timedFix+['duration_minutes'=>0]),'movement cannot remove a sharing time limit');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET ends_epoch=? WHERE owner_user_id=? AND device_id=?',[$nearEnd=time()+20,1,$id]);
$renewed=vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',$timedFix)['owner_location']['point'];
ppd_check($renewed['ends_epoch']===$nearEnd&&$renewed['expires_epoch']===$nearEnd,'fresh updates cap their lease at the original time limit');
$timedEvent=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_location' AND source_id=?",[$timedRef])->fetch(PDO::FETCH_ASSOC);
$timedSource=vp3_phone_push_delivery_event_source_v1($timedEvent);
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET ends_epoch=?,expires_epoch=? WHERE owner_user_id=? AND device_id=?',[time()-1,time()+300,1,$id]);
ppd_check(!vp3_phone_push_source_current_v1($pdo,$d,$timedSource,time()),'time limit independently invalidates notification resolution');
ppd_reject(409,fn()=>vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',$timedFix),'fresh GPS cannot extend or restart an elapsed trip');
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,time())['point']===null&&$pdo->query('SELECT latitude FROM vp3_phone_owner_locations_v1')->fetchColumn()===null,'time limit hides and erases coordinates even when the refresh lease is later');
ppd_check($push($timedBody)['owner_location']['point']===null,'timed start replay cannot resurrect an expired trip');
vp3_phone_owner_v1($pdo,1,'revoke',['device_id'=>$id,'request_id'=>bin2hex(random_bytes(16)),'generation'=>(int)$d['generation']]);
ppd_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_owner_locations_v1')->fetchColumn()===0,'disconnect erases owner coordinates for that phone');
echo "PHONE_OWNER_LOCATION_V1=PASS\n";
