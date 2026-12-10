<?php
declare(strict_types=1);

// Isolated trip/status/queue acceptance. No production account, GPS or push provider.
$root=sys_get_temp_dir().'/vp3-owner-trip-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);define('STONEFELLOW_ROOT',$root);
$key=random_bytes(32);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
register_shutdown_function(static function()use($root):void{unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);});
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__).'/includes/notifications.php';
function url(string $path):string{return $path;}
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($dsn!==''){$dsn=preg_replace('/;dbname=[^;]*/','',$dsn);$server=ppd_connect($dsn);$database='vp3_owner_trip_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database);register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));$dsn.=';dbname='.$database;}
$GLOBALS['ppd_db']=$pdo=ppd_connect($dsn?:'sqlite::memory:');$base=time();
ppd_schema($pdo);vp3_phone_push_delivery_install_v1($pdo);vp3_phone_owner_location_install_v1($pdo);
$pdo->exec('CREATE TABLE notifications(id INTEGER,user_id INTEGER,type VARCHAR(50),title VARCHAR(190),body VARCHAR(500),target_url VARCHAR(500),source_type VARCHAR(80),source_id INTEGER)');
ppd_check(vp3_phone_owner_trip_ready_v1($pdo)&&vp3_phone_trip_history_ready_v1($pdo)
    &&schema_metadata_column_exists($pdo,'vp3_phone_trip_here_v1','coming_out_epoch'),'explicit trip migration is repeatable');
vp3_phone_push_configure_v1($pdo,['role'=>'admin'],true,$base,$key);
vp3_phone_push_delivery_configure_v1($pdo,['role'=>'admin'],['enabled'=>true,'revision'=>1,'subject'=>'ops@example.test'],$base,$key);
vp3_phone_push_delivery_heartbeat_v1($pdo,$base,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
$a=ppd_make($pdo,1,'Trip receiver');$b=ppd_make($pdo,1,'Other phone');$c=ppd_make($pdo,2,'Other account');ppd_subscribe($pdo,$a,$base,$key);
$pdo->exec("DELETE FROM vp3_phone_push_outbox_v1 WHERE source_type='approval'");
$id=$a['device']['id'];$d=ppd_row($pdo,$a);
$body=['request_id'=>bin2hex(random_bytes(16)),'device_id'=>$id,'generation'=>(int)$d['generation'],'duration_minutes'=>15,'latitude'=>33.455,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>$base];
$start=fn(array $input)=>vp3_phone_owner_location_action_v1($pdo,1,'owner_trip_start',$input);
$end=fn(string $ref)=>vp3_phone_owner_location_action_v1($pdo,1,'owner_trip_end',['device_id'=>$id,'share_ref'=>$ref,'request_id'=>bin2hex(random_bytes(16))]);
$count=fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_trip'")->fetchColumn();
$event=fn(string $state)=>vp3_phone_sql_v1($pdo,'SELECT e.* FROM vp3_phone_owner_trip_events_v1 e JOIN vp3_phone_owner_trips_v1 t ON t.trip_ref=e.trip_ref WHERE e.owner_user_id=1 AND e.device_id=? AND e.state=?',[$id,$state])->fetch(PDO::FETCH_ASSOC);
$source=fn(array $e)=>['type'=>'owner_trip','id'=>$e['event_ref'],'revision'=>(int)$e['revision'],'expires_epoch'=>(int)$e['expires_epoch']];
ppd_reject(404,fn()=>vp3_phone_owner_location_action_v1($pdo,2,'owner_trip_start',$body),'another account cannot start a trip to this phone');
ppd_reject(422,fn()=>$start($body+['trip_state'=>'arrived']),'caller cannot choose a proximity state');
ppd_reject(422,fn()=>$start(array_replace($body,['fix_at'=>$base-65])),'trip start needs fresh owner GPS');
ppd_reject(403,fn()=>vp3_phone_device_v1($pdo,$a['token'],'owner_trip_start',$body),'paired-device credentials cannot impersonate the owner trip writer');
$r=$start($body);$o=$r['owner_location'];$share=$o['point']['share_ref'];$t=$o['trip']['current'];
ppd_check($t['state']==='on_my_way'&&$o['point']['ends_epoch']-$o['point']['shared_epoch']===900,'On my way atomically starts a timed location share');
ppd_check($count()===1&&$o['notification']['state']==='queued','On my way queues exactly one status notification');
ppd_check(!vp3_phone_device_v1($pdo,$a['token'],'status',[])['device']['allow_location'],'receiving a trip does not enable phone GPS');
ppd_check(vp3_phone_device_v1($pdo,$b['token'],'status',[])['device']['owner_location']['trip']['current']===null,'another paired phone cannot read the trip');
ppd_check(vp3_phone_device_v1($pdo,$c['token'],'status',[])['device']['owner_location']['trip']['current']===null,'another account cannot read the trip');
$replay=$start($body);ppd_check($replay['duplicate']&&$replay['owner_location']['trip']['current']['trip_ref']===$t['trip_ref']&&$count()===1,'lost trip acknowledgement cannot duplicate the trip or notification');
$onWay=$source($event('on_my_way'));ppd_check(vp3_phone_push_source_target_v1($pdo,$d,$onWay,$base)===['tab'=>'location'],'On my way opens the authenticated Location tab without receiver GPS');
$ackInput=['trip_ref'=>$t['trip_ref']];
$ack=fn(array $phone,array $input)=>vp3_phone_device_v1($pdo,$phone['token'],'trip_acknowledge',$input)['trip_acknowledgment'];
ppd_check($t['acknowledged_epoch']===null,'a trip starts without an acknowledgment');
ppd_reject(409,fn()=>$ack($b,$ackInput),'a different phone on the same account cannot acknowledge this trip');
ppd_reject(409,fn()=>$ack($c,$ackInput),'a different account cannot acknowledge this trip');
ppd_reject(422,fn()=>$ack($a,$ackInput+['acknowledged_epoch'=>1]),'a holder cannot supply the acknowledgment time');
$acknowledged=$ack($a,$ackInput);
$readBack=vp3_phone_owner_location_view_v1($pdo,$d,time());
ppd_check($acknowledged['acknowledged_epoch']>=$t['started_epoch']&&$readBack['trip']['current']['acknowledged_epoch']===$acknowledged['acknowledged_epoch'],'the selected phone acknowledges without GPS and the owner sees the recorded time');
ppd_check($count()===1&&$readBack['trip']['current']['timeline']===$t['timeline'],'acknowledgment does not add a trip stage or push event');
$retry=vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$ackInput,$acknowledged):array{
    vp3_phone_account_v1($pdo,(int)$d['owner_user_id'],true);
    return vp3_phone_owner_trip_acknowledge_v1($pdo,$d,$ackInput,$acknowledged['acknowledged_epoch']+10);
});
ppd_check($retry===$acknowledged,'repeating the request later preserves its first timestamp');
$sent=[];$clock=time();
vp3_phone_push_delivery_run_v1($pdo,10,'vp3_phone_push_source_current_v1',static function(array $sub,array $vapid,string $payload)use(&$sent):array{$sent[]=json_decode($payload,true);return ppd_accepted();},$clock,$key,static fn():int=>$clock);
ppd_check(count($sent)===1&&array_keys($sent[0])===['v','event_ref','receipt_token'],'trip transport uses only the existing opaque push envelope');
$delayInput=['device_id'=>$id,'trip_ref'=>$t['trip_ref'],'request_id'=>bin2hex(random_bytes(16)),'delay_minutes'=>10];
$sendDelay=fn(array $input)=>vp3_phone_trip_delay_owner_v1($pdo,1,$input);
$delayCount=fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_trip_delay'")->fetchColumn();
vp3_phone_device_v1($pdo,$a['token'],'push_lock_screen',['device_id'=>$id,'mode'=>'preview','expected_mode'=>'action']);
$preview=fn(array $phone,string $ref)=>vp3_phone_device_v1($pdo,$phone['token'],'push_preview',['event_ref'=>$ref])['trip_delay_minutes'];
$tripPreview=fn(array $phone)=>vp3_phone_device_v1($pdo,$phone['token'],'push_preview',['event_ref'=>$sent[0]['event_ref']]);
ppd_check($tripPreview($a)['activity_preview']['body']===vp3_phone_account_v1($pdo,1,false).' is on the way. Tap to view the trip.','trip notification shows the current stage');
ppd_check(!isset($tripPreview($b)['activity_preview'])&&!isset($tripPreview($c)['activity_preview']),'another phone or account cannot preview trip activity');
foreach([0,7,'10',null] as $invalid)ppd_reject(422,fn()=>$sendDelay(array_replace($delayInput,['delay_minutes'=>$invalid])),'only a supported integer delay is accepted');
ppd_reject(404,fn()=>vp3_phone_trip_delay_owner_v1($pdo,2,$delayInput),'another owner cannot send a delay to the selected phone');
ppd_reject(422,fn()=>vp3_phone_device_v1($pdo,$a['token'],'owner_trip_delay',$delayInput),'a receiving phone cannot send an owner delay');
vp3_phone_owner_location_action_v1($pdo,1,'owner_trip_pause',['device_id'=>$id,'share_ref'=>$share,'request_id'=>bin2hex(random_bytes(16))]);
$firstDelay=$sendDelay($delayInput);
$delayEventRef=$firstDelay['delay']['notification']['event_ref'];
ppd_check($firstDelay['delay']['minutes']===10&&$firstDelay['delay']['notification']['state']==='queued'&&$delayCount()===1,'a paused trip queues a delay without receiver GPS');
ppd_check($preview($a,$delayEventRef)===null,'a queue reference cannot preview a notification that has not been dispatched');
ppd_check($sendDelay($delayInput)['duplicate']&&$sendDelay($delayInput)['delay']['created_epoch']===$firstDelay['delay']['created_epoch']&&$delayCount()===1,'replaying the exact delay preserves the timestamp and outbox count');
ppd_reject(409,fn()=>$sendDelay(array_replace($delayInput,['delay_minutes'=>15])),'a request identifier cannot be reused for different minutes');
$secondDelay=$sendDelay(array_replace($delayInput,['request_id'=>bin2hex(random_bytes(16)),'delay_minutes'=>15]));
$newDelayRef=$secondDelay['delay']['notification']['event_ref'];
$firstSource=vp3_phone_push_delivery_event_source_v1(vp3_phone_push_delivery_event_v1($pdo,$delayEventRef));
ppd_check(!vp3_phone_push_source_current_v1($pdo,$d,$firstSource,time()),'a newer delay withdraws the earlier queued target');
$clock=time();$delayPush=[];
vp3_phone_push_delivery_run_v1($pdo,10,'vp3_phone_push_source_current_v1',static function(array $sub,array $vapid,string $payload)use(&$delayPush):array{$delayPush[]=json_decode($payload,true);return ppd_accepted();},$clock,$key,static fn():int=>$clock);
ppd_check(count($delayPush)===1&&$delayPush[0]['event_ref']===$newDelayRef&&array_keys($delayPush[0])===['v','event_ref','receipt_token'],'only the latest queued delay dispatches, with unchanged opaque data');
ppd_check($preview($a,$newDelayRef)===15&&$preview($b,$newDelayRef)===null&&$preview($c,$newDelayRef)===null,'only the matched paired phone can preview the preset');
ppd_check((int)vp3_phone_push_delivery_event_v1($pdo,$newDelayRef)['opened_epoch']===0,'display preview does not record an open');
$resolved=vp3_phone_device_v1($pdo,$a['token'],'push_resolve',['device_id'=>$id,'event_ref'=>$newDelayRef]);
ppd_check($resolved['target']===['tab'=>'location'],'a current delay opens Location through the existing authenticated tap');
$delayView=vp3_phone_owner_location_view_v1($pdo,$d,time());
ppd_check($delayView['point']['paused']&&$delayView['trip']['current']['delay']['minutes']===15&&array_column($delayView['trip']['current']['timeline'],'state')===['on_my_way'],'the delay projects independently of GPS and trip stages');
$delays=array_values(array_filter(vp3_phone_notification_history_v1($pdo,$d,time(),true)['items'],static fn(array $item):bool=>$item['kind']==='owner_trip_delay'));
ppd_check(count($delays)===2&&in_array(15,array_column($delays,'delay_minutes'),true),'notification history identifies delays and their preset minutes');
$ended=$end($share)['owner_location'];ppd_check($ended['point']===null&&$ended['trip']['current']['state']==='ended'&&$count()===2,'End trip clears owner GPS and queues Trip ended');
ppd_check($ended['trip']['current']['delay']['minutes']===15&&$preview($a,$newDelayRef)===null,'the trip keeps its last delay, and the stale alert can no longer preview');
$endedHistory=vp3_phone_device_v1($pdo,$a['token'],'trip_history',[])['trip_history']['items'][0];
$archivedDelays=array_values(array_filter($endedHistory['events'],static fn(array $item):bool=>$item['kind']==='running_late'));
ppd_check($endedHistory['trip_ref']===$t['trip_ref']&&$archivedDelays===[
    ['kind'=>'running_late','epoch'=>$firstDelay['delay']['created_epoch'],'minutes'=>10],
    ['kind'=>'running_late','epoch'=>$secondDelay['delay']['created_epoch'],'minutes'=>15],
],'the completed trip archive keeps both timestamped delay updates');
ppd_reject(409,fn()=>$sendDelay(array_replace($delayInput,['request_id'=>bin2hex(random_bytes(16))])),'an ended trip cannot send a new delay');
ppd_check($ended['trip']['current']['acknowledged_epoch']===$acknowledged['acknowledged_epoch']&&$ack($a,$ackInput)===$acknowledged,'an ended trip keeps its original acknowledgment and can confirm a retry');
$end($share);ppd_check($count()===2,'retrying End trip cannot duplicate its notification');
$firstEnded=$source($event('ended'));
ppd_check(!vp3_phone_push_source_current_v1($pdo,$d,$onWay,time())&&vp3_phone_push_source_current_v1($pdo,$d,$firstEnded,time()),'ending cancels old intent but its ended receipt remains deliverable');
ppd_check($start($body)['owner_location']['trip']['current']['state']==='ended','replaying the original intent never restarts an ended trip');
// A failed queue write must not leave a new trip, GPS share or retry receipt.
$before=vp3_phone_owner_trip_row_v1($pdo,$d);$beforeCount=$count();
if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec("CREATE TRIGGER trip_queue_failure BEFORE INSERT ON vp3_phone_push_outbox_v1 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated queue failure'");
else $pdo->exec("CREATE TRIGGER trip_queue_failure BEFORE INSERT ON vp3_phone_push_outbox_v1 BEGIN SELECT RAISE(ABORT,'isolated queue failure'); END");
$failed=false;try{$start(array_replace($body,['request_id'=>bin2hex(random_bytes(16))]));}catch(PDOException){$failed=true;}
$pdo->exec('DROP TRIGGER trip_queue_failure');
ppd_check($failed&&vp3_phone_owner_trip_row_v1($pdo,$d)===$before&&$count()===$beforeCount,'failed notification enqueue rolls back trip and sharing changes');
$r=$start($body=array_replace($body,['request_id'=>bin2hex(random_bytes(16))]));$share=$r['owner_location']['point']['share_ref'];$trip=$r['owner_location']['trip']['current']['trip_ref'];
ppd_check($trip!==$t['trip_ref']&&!vp3_phone_push_source_current_v1($pdo,$d,$firstEnded,time()),'a new explicit trip supersedes old delivery sources');
ppd_reject(409,fn()=>$sendDelay($delayInput),'a request tied to the previous trip cannot update a new trip');
ppd_reject(409,fn()=>$ack($a,$ackInput),'a delayed request cannot acknowledge the replacement trip');
ppd_check($r['owner_location']['trip']['current']['acknowledged_epoch']===null,'a new trip cannot inherit an acknowledgment');
$beforeCount=$count();vp3_phone_device_v1($pdo,$a['token'],'status',[]);vp3_phone_owner_v1($pdo,1,'state',[]);
ppd_check($count()===$beforeCount&&vp3_phone_owner_trip_row_v1($pdo,$d)['state']==='on_my_way','polling cannot manufacture a trip stage');
// Model independently accepted phone GPS, with explicit observation clocks.
vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_devices_v1 SET allow_location=1,location_state='live',latitude=33.45,longitude=-112.07,accuracy=8,fix_at=?,started_at=?,first_fix_at=? WHERE id=?",[$base,$base,$base,$id]);$d=ppd_row($pdo,$a);
$read=static function(float $latitude,int $tick,array $phone=[],array $owner=[])use($pdo,$a,$base):void{
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$a,$base,$latitude,$tick,$phone,$owner):array{
        vp3_phone_account_v1($pdo,1,true);$d=vp3_phone_row_v1($pdo,1,$a['device']['id']);$now=$base+$tick;
        $d=array_replace($d,['latitude'=>33.45,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>$now],$phone);vp3_phone_save_row_v1($pdo,$d);
        $o=array_replace(vp3_phone_owner_location_row_v1($pdo,$d),['latitude'=>$latitude,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>$now,'updated_epoch'=>$now,'expires_epoch'=>$now+300,'state'=>'active'],$owner);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET state=?,latitude=?,longitude=?,accuracy=?,fix_at=?,updated_epoch=?,expires_epoch=? WHERE owner_user_id=? AND device_id=?',[$o['state'],$o['latitude'],$o['longitude'],$o['accuracy'],$o['fix_at'],$o['updated_epoch'],$o['expires_epoch'],1,$d['id']]);
        vp3_phone_owner_arrival_observe_v1($pdo,$d,$o,$now);vp3_phone_owner_trip_observe_v1($pdo,$d,$o,$now);return [];
    });
};
$read(33.452,1,[],['accuracy'=>150]);$read(33.452,2,['fix_at'=>$base-60]);
ppd_check(vp3_phone_owner_trip_row_v1($pdo,$d)['state']==='on_my_way','inaccurate or stale GPS cannot claim Nearby');
$read(33.455,5);$read(33.452,10);$near=$source($event('nearby'));
ppd_check(vp3_phone_owner_trip_row_v1($pdo,$d)['state']==='nearby'&&$count()===$beforeCount+1,'accurate approach within 300 metres commits one Nearby status');
$read(33.452,15);ppd_check($count()===$beforeCount+1,'remaining nearby cannot repeat the Nearby alert');
$d=ppd_row($pdo,$a);ppd_check(vp3_phone_push_source_current_v1($pdo,$d,$near,$base+15),'Nearby notification rechecks current accurate proximity');
$read(33.455,20);$d=ppd_row($pdo,$a);ppd_check(!vp3_phone_push_source_current_v1($pdo,$d,$near,$base+20),'moving away invalidates a delayed Nearby alert');
$read(33.452,25);$read(33.4501,30);$read(33.4501,35);
ppd_check(vp3_phone_owner_trip_row_v1($pdo,$d)['state']==='nearby','arrival dwell is required before Arrived');
$read(33.4501,40);$d=ppd_row($pdo,$a);$arrived=$source($event('arrived'));
ppd_check(vp3_phone_owner_trip_row_v1($pdo,$d)['state']==='arrived'&&$count()===$beforeCount+2,'existing arrival confirmation advances the trip to Arrived once');
ppd_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_arrival'")->fetchColumn()===0,'trip arrival does not also send the legacy arrival notification');
$read(33.4501,45);ppd_check($count()===$beforeCount+2&&!vp3_phone_push_source_current_v1($pdo,$d,$near,$base+45),'Arrived supersedes Nearby and does not repeat');
foreach(['other phone'=>ppd_row($pdo,$b),'other account'=>ppd_row($pdo,$c),'rotated credential'=>array_replace($d,['token_hash'=>str_repeat('f',64)]),'withdrawn GPS'=>array_replace($d,['allow_location'=>0]),'new GPS generation'=>array_replace($d,['generation'=>(int)$d['generation']+1])] as $label=>$invalid)ppd_check(!vp3_phone_push_source_current_v1($pdo,$invalid,$arrived,$base+45),$label.' cannot resolve a trip arrival');
ppd_check(vp3_phone_push_source_target_v1($pdo,$d,$arrived,$base+45)===['tab'=>'location'],'confirmed trip arrival resolves to Location');
ppd_check(!vp3_phone_push_source_current_v1($pdo,$d,array_replace($arrived,['expires_epoch'=>$arrived['expires_epoch']+1]),$base+45),'a notification cannot extend its receipt lifetime');
$view=vp3_phone_owner_location_view_v1($pdo,$d,$base+45)['trip']['current'];
ppd_check(array_column($view['timeline'],'state')===['on_my_way','nearby','arrived'],'Location presents the canonical ordered trip stages');
$history=vp3_phone_notification_history_v1($pdo,$d,$base+45,true)['items'];
ppd_check(count(array_filter($history,static fn(array $i):bool=>($i['trip_ref']??null)===$trip&&in_array($i['trip_state']??null,['on_my_way','nearby','arrived'],true)))===3,'shared notification history identifies each real trip state');
$end($share);$ended=vp3_phone_owner_location_view_v1($pdo,$d,$base+46)['trip']['current'];
ppd_reject(409,fn()=>$ack($a,['trip_ref'=>$trip]),'a trip that ended without an acknowledgment cannot receive one later');
ppd_check(array_column($ended['timeline'],'state')===['on_my_way','nearby','arrived','ended']&&$ended['ended_reason']==='completed','End trip completes the four-stage timeline');
ppd_check(vp3_phone_push_source_current_v1($pdo,$d,$arrived,$base+46),'confirmed arrival can finish delivery after the trip ends');
$endedSource=$source($event('ended'));ppd_check(vp3_phone_push_source_current_v1($pdo,array_replace($d,['allow_location'=>0,'location_state'=>'off']),$endedSource,$base+46),'Trip ended does not require continued receiver GPS');
ppd_reject(409,fn()=>vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',['device_id'=>$id,'request_id'=>bin2hex(random_bytes(16)),'share_ref'=>$share,'latitude'=>33.45,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>time()]),'late sensor updates cannot restart an ended trip');
// New trip and both expiry paths use one terminal receipt, even through repeated polls.
$body=array_replace($body,['request_id'=>bin2hex(random_bytes(16)),'fix_at'=>time()]);$new=$start($body)['owner_location']['point'];
ppd_check(vp3_phone_owner_arrival_view_v1($pdo,$d,time())['arrived_epoch']===0,'a new trip cannot display the previous trip arrival');
ppd_reject(409,fn()=>$end($share),'a stale End trip control cannot stop the new share');
$session=['device_id'=>$id,'share_ref'=>$new['share_ref']];
$locationFields=['latitude'=>33.455,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>time()];
$write=static function(string $action,array $fields=[])use($pdo,&$session):array {
    return vp3_phone_owner_location_action_v1($pdo,1,$action,$fields+$session+['request_id'=>bin2hex(random_bytes(16))])['owner_location'];
};
$beforeCount=$count();
$paused=$write('owner_trip_pause');
ppd_check($paused['point']['paused']===true&&$paused['point']['expires_epoch']===$new['expires_epoch']&&$paused['trip']['current']['state']==='on_my_way'&&$count()===$beforeCount,'pause retains the last point, deadline and trip stage without a notification');
$pausedAck=$ack($a,['trip_ref'=>$paused['trip']['current']['trip_ref']]);
ppd_check($pausedAck['acknowledged_epoch']>0,'paused owner GPS still allows the phone to acknowledge');
ppd_check(vp3_phone_push_source_current_v1($pdo,$d,$source($event('on_my_way')),time()),'pausing GPS preserves the current On my way notification');
ppd_reject(409,fn()=>$write('owner_location_fix',$locationFields),'late active GPS cannot unpause a trip');
$publisher=bin2hex(random_bytes(16));
ppd_reject(422,fn()=>$write('owner_trip_resume',['fix_at'=>time()-25,'publisher_ref'=>$publisher]+$locationFields),'resume needs a current location');
$resumed=$write('owner_trip_resume',['publisher_ref'=>$publisher]+$locationFields);
ppd_check(!$resumed['point']['paused']&&$resumed['point']['share_ref']===$new['share_ref']&&$resumed['point']['ends_epoch']===$new['ends_epoch']&&$count()===$beforeCount,'resume restores GPS without replacing the trip, extending its deadline or duplicating a notification');
ppd_check($resumed['trip']['current']['acknowledged_epoch']===$pausedAck['acknowledged_epoch'],'resume preserves the acknowledgment');
ppd_check(!str_contains(json_encode(vp3_phone_device_v1($pdo,$a['token'],'status',[])),$publisher),'the publisher reference stays outside the receiver projection');
ppd_reject(409,fn()=>$write('owner_trip_pause'),'a late pause from the earlier publisher cannot pause the resumed trip');
ppd_reject(409,fn()=>$write('owner_location_fix',$locationFields),'the earlier publisher cannot post updates after resume');
ppd_check(!$write('owner_location_fix',['publisher_ref'=>$publisher]+$locationFields)['point']['paused'],'the resumed publisher can keep sending fixes');
$write('owner_trip_pause',['publisher_ref'=>$publisher]);
ppd_reject(409,fn()=>$write('owner_trip_resume',['publisher_ref'=>$publisher]+$locationFields),'replaying an earlier resume cannot undo a later pause');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET ends_epoch=? WHERE owner_user_id=1 AND device_id=?',[time()-1,$id]);
ppd_reject(409,fn()=>$write('owner_trip_resume',['publisher_ref'=>bin2hex(random_bytes(16))]+$locationFields),'resume cannot reopen a trip after its original deadline');
$expiry=vp3_phone_owner_location_view_v1($pdo,$d,time());$beforeCount=$count();vp3_phone_owner_location_view_v1($pdo,$d,time());
ppd_check($expiry['point']===null&&$expiry['trip']['current']['ended_reason']==='duration_ended'&&$count()===$beforeCount,'duration expiry ends and notifies once, without GPS renewal');
$abandoned=$start(array_replace($body,['request_id'=>bin2hex(random_bytes(16))]))['owner_location']['point'];
$session['share_ref']=$abandoned['share_ref'];
$write('owner_trip_pause');
vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET expires_epoch=? WHERE owner_user_id=1 AND device_id=?',[time()-1,$id]);
ppd_reject(409,fn()=>$ack($a,['trip_ref'=>vp3_phone_owner_trip_row_v1($pdo,$d)['trip_ref']]),'an expired trip rejects acknowledgment before the next status poll');
ppd_reject(409,fn()=>$write('owner_trip_resume',['publisher_ref'=>bin2hex(random_bytes(16))]+$locationFields),'resume cannot reopen a trip after its recovery window expired');
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,time())['trip']['current']['ended_reason']==='updates_expired','abandoned updates end the trip truthfully');
$abandoned=$start(array_replace($body,['request_id'=>bin2hex(random_bytes(16))]))['owner_location']['point'];
$session['share_ref']=$abandoned['share_ref'];
$end($session['share_ref']);
ppd_reject(409,fn()=>$write('owner_trip_resume',['publisher_ref'=>bin2hex(random_bytes(16))]+$locationFields),'explicitly ended trips cannot resume');
$data=json_encode([$pdo->query('SELECT * FROM vp3_phone_owner_trips_v1')->fetchAll(),$pdo->query('SELECT * FROM vp3_phone_owner_trip_events_v1')->fetchAll()]);
ppd_check(!str_contains($data,'latitude')&&!str_contains($data,'longitude')&&!str_contains($data,'33.45'),'trip status receipts and history contain no GPS coordinates');
$unsubscribed=ppd_row($pdo,$b);
$without=vp3_phone_owner_location_action_v1($pdo,1,'owner_trip_start',array_replace($body,['device_id'=>$b['device']['id'],'generation'=>(int)$unsubscribed['generation'],'request_id'=>bin2hex(random_bytes(16)),'fix_at'=>time()]))['owner_location'];
ppd_check($without['trip']['current']['state']==='on_my_way'&&$without['trip']['current']['timeline'][0]['notification']===null,'without notifications the trip timeline remains truthful and available');
$withoutPush=$sendDelay(['device_id'=>$b['device']['id'],'trip_ref'=>$without['trip']['current']['trip_ref'],'request_id'=>bin2hex(random_bytes(16)),'delay_minutes'=>5]);
ppd_check($withoutPush['delay']['notification']===null&&vp3_phone_owner_location_view_v1($pdo,$unsubscribed,time())['trip']['current']['delay']['minutes']===5,'the in-app update remains available when push is disabled for that phone');
$unsubscribedInput=['trip_ref'=>$without['trip']['current']['trip_ref']];
$pdo->exec('ALTER TABLE vp3_phone_owner_trips_v1 DROP COLUMN acknowledged_epoch');
unset(schema_metadata_state($pdo)->columns['vp3_phone_owner_trips_v1']);
ppd_check(!array_key_exists('acknowledged_epoch',vp3_phone_owner_trip_view_v1($pdo,$unsubscribed,time())['current']),'an old schema still shows existing trips and hides the unavailable acknowledgment');
ppd_reject(503,fn()=>$ack($b,$unsubscribedInput),'acknowledgment never installs a missing column during a live request');
vp3_phone_owner_location_install_v1($pdo);
ppd_check($ack($b,$unsubscribedInput)['acknowledged_epoch']>0,'the additive upgrade preserves the trip and enables acknowledgment without a push subscription');
vp3_phone_owner_location_clear_v1($pdo,$unsubscribed);
$saveDestination=['request_id'=>bin2hex(random_bytes(16)),'name'=>'Studio','latitude'=>33.45,'longitude'=>-112.07,'favorite'=>true];
$destination=vp3_phone_places_owner_v1($pdo,1,'save_destination',$saveDestination)['place'];
ppd_check($destination['favorite']&&vp3_phone_places_owner_v1($pdo,1,'save_destination',$saveDestination)['duplicate'],'a destination can be saved and favorited without a phone fix');
$otherPlace=vp3_phone_places_owner_v1($pdo,2,'save_destination',array_replace($saveDestination,['request_id'=>bin2hex(random_bytes(16))]))['place'];
$favorite=['request_id'=>bin2hex(random_bytes(16)),'place_id'=>$destination['id'],'favorite'=>false];
ppd_reject(404,fn()=>vp3_phone_places_owner_v1($pdo,2,'favorite_destination',$favorite),'another account cannot change a destination favorite');
ppd_check(!vp3_phone_places_owner_v1($pdo,1,'favorite_destination',$favorite)['place']['favorite'],'favorites can be removed');
$fixedIntent=array_replace($body,['request_id'=>bin2hex(random_bytes(16)),'fix_at'=>time(),'destination_place_id'=>$destination['id']]);
ppd_reject(404,fn()=>$start(array_replace($fixedIntent,['destination_place_id'=>$otherPlace['id']])),'another account’s saved destination cannot be selected');
$fixed=$start($fixedIntent)['owner_location'];
ppd_check($fixed['trip']['current']['destination']['name']==='Studio'&&$start($fixedIntent)['duplicate'],'the exact selected destination is included in the trip receipt');
$destinationAck=$ack($a,['trip_ref'=>$fixed['trip']['current']['trip_ref']]);
$withAck=vp3_phone_owner_location_view_v1($pdo,$d,time())['trip']['current'];
ppd_check($withAck['destination']===$fixed['trip']['current']['destination']&&$withAck['acknowledged_epoch']===$destinationAck['acknowledged_epoch'],
    'saved destination and acknowledgment remain together in the same trip response');
ppd_reject(409,fn()=>$start(array_replace($fixedIntent,['destination_place_id'=>$otherPlace['id']])),'a retried start cannot substitute a different destination');
ppd_check(vp3_phone_device_v1($pdo,$b['token'],'status',[])['device']['owner_location']['trip']['current']===null,'the destination is not disclosed to another connected phone');
$gpsOff=['allow_location'=>0,'location_state'=>'off','latitude'=>null,'longitude'=>null,'accuracy'=>null,'fix_at'=>null];
$read(33.455,5,$gpsOff);
$read(33.452,10,$gpsOff);
ppd_check(vp3_phone_owner_trip_row_v1($pdo,$d)['state']==='nearby','Nearby uses a saved target while holder GPS is off');
$read(33.4501,15,$gpsOff);$read(33.4501,20,$gpsOff);$read(33.4501,25,$gpsOff);
$d=ppd_row($pdo,$a);
$fixedArrival=$source($event('arrived'));
ppd_check(vp3_phone_push_source_current_v1($pdo,$d,$fixedArrival,$base+25),'the fixed destination arrival can deliver without receiver GPS');
ppd_check(vp3_phone_push_source_current_v1($pdo,array_replace($d,['generation'=>(int)$d['generation']+1]),$fixedArrival,$base+25),'receiver GPS generation changes do not withdraw fixed destination receipts');
vp3_phone_places_owner_v1($pdo,1,'delete_place',['request_id'=>bin2hex(random_bytes(16)),'place_id'=>$destination['id']]);
ppd_check(vp3_phone_device_v1($pdo,$a['token'],'status',[])['device']['owner_location']['trip']['current']['destination']===['unavailable'=>true]
    &&!vp3_phone_push_source_current_v1($pdo,$d,$fixedArrival,$base+25),'deleting a saved place withdraws its pin and pending arrival alert');
$end($fixed['point']['share_ref']);
$pdo->exec('ALTER TABLE vp3_phone_places_v1 DROP COLUMN favorite');
$pdo->exec('ALTER TABLE vp3_phone_owner_trips_v1 DROP COLUMN destination_place_id');
unset(schema_metadata_state($pdo)->columns['vp3_phone_places_v1'],schema_metadata_state($pdo)->columns['vp3_phone_owner_trips_v1']);
ppd_check(!vp3_phone_places_owner_v1($pdo,2,'places')['destinations_ready'],'older installations can read saved places before the destination upgrade');
vp3_phone_places_schema_v1($pdo);vp3_phone_owner_location_install_v1($pdo);
$afterUpgrade=vp3_phone_places_owner_v1($pdo,2,'places');
ppd_check($afterUpgrade['destinations_ready']&&$afterUpgrade['places'][0]['id']===$otherPlace['id'],'the destination upgrade preserves existing places');
$pdo->exec('DROP TABLE vp3_phone_owner_trip_events_v1');
ppd_check(!vp3_phone_owner_trip_ready_v1($pdo),'partial trip upgrade fails closed');
ppd_reject(503,fn()=>$start(array_replace($body,['request_id'=>bin2hex(random_bytes(16))])),'missing trip upgrade never installs tables during a live request');
$plain=vp3_phone_owner_location_action_v1($pdo,1,'push_location',array_replace($body,['request_id'=>bin2hex(random_bytes(16))]));
ppd_check($plain['owner_location']['point']!==null&&!$plain['owner_location']['trip']['ready'],'ordinary location sharing still works without trip migration');
vp3_phone_owner_location_install_v1($pdo);ppd_check(vp3_phone_owner_trip_ready_v1($pdo),'explicit upgrade repairs missing trip storage');
$pdo->exec('ALTER TABLE vp3_phone_owner_locations_v1 DROP COLUMN publisher_ref');
unset(schema_metadata_state($pdo)->columns['vp3_phone_owner_locations_v1']);
ppd_check(!vp3_phone_owner_location_recovery_ready_v1($pdo)&&vp3_phone_owner_location_view_v1($pdo,$d,time())['point']!==null,'ordinary sharing remains readable before the recovery upgrade');
vp3_phone_owner_location_install_v1($pdo);vp3_phone_owner_location_install_v1($pdo);
ppd_check(vp3_phone_owner_location_recovery_ready_v1($pdo)&&vp3_phone_owner_location_view_v1($pdo,$d,time())['point']['share_ref']===$plain['owner_location']['point']['share_ref'],'recovery schema upgrade is repeatable and preserves earlier shares');
if(function_exists('curl_init')){
    $routePlace=vp3_phone_places_owner_v1($pdo,1,'save_destination',array_replace($saveDestination,['request_id'=>bin2hex(random_bytes(16))]))['place'];
    $routeIntent=array_replace($body,['request_id'=>bin2hex(random_bytes(16)),'fix_at'=>time()-8,'destination_place_id'=>$routePlace['id'],'route_eta'=>true]);
    $provider='https://routing.example.test';
    putenv('VP3_PHONE_ROUTE_OSRM_URL=http://remote.example.test');
    ppd_check(!vp3_phone_places_owner_v1($pdo,1,'places')['route_eta_ready'],'routing without a trusted HTTPS or loopback URL stays off');
    ppd_reject(503,fn()=>$start($routeIntent),'missing routing configuration can be recovered by starting without ETA');
    putenv('VP3_PHONE_ROUTE_OSRM_URL='.$provider);
    ppd_check(vp3_phone_places_owner_v1($pdo,1,'places')['route_eta_ready'],'installed routing exposes the opt-in');
    ppd_reject(422,fn()=>$start(array_replace($routeIntent,['destination_place_id'=>null])),'route consent needs a saved destination');
    $withRoute=$start($routeIntent)['owner_location'];
    $routeTrip=$withRoute['trip']['current'];$routeRef=$routeTrip['trip_ref'];$routeInput=['trip_ref'=>$routeRef];
    $guestIntent=['device_id'=>$id,'trip_ref'=>$routeRef,'mode'=>'eta','request_id'=>bin2hex(random_bytes(16))];
    $guest=fn(array $input)=>vp3_phone_trip_guest_owner_v1($pdo,1,$input)['trip_guest']['link'];
    ppd_reject(404,fn()=>vp3_phone_trip_guest_owner_v1($pdo,2,$guestIntent),'a different account cannot issue a link for the trip');
    $etaLink=$guest($guestIntent);
    $capability=fn(array $link)=>explode('#',$link['href'],2)[1];
    $readGuest=fn(array $link,?int $now=null)=>vp3_phone_trip_guest_read_v1($pdo,$capability($link),$now??time());
    $etaGuest=$readGuest($etaLink);
    ppd_check($etaGuest['mode']==='eta'&&!isset($etaGuest['point'],$etaGuest['path'])&&$guest($guestIntent)===$etaLink,
        'guest ETA projection contains no coordinates and a retried create preserves its link');
    $etaClock=time();$arrival=$etaClock+600;
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET checked_epoch=?,arrival_epoch=? WHERE trip_ref=?',[$etaClock,$arrival,$routeRef]);
    ppd_check($readGuest($etaLink,$etaClock)['arrival_epoch']===$arrival,'a guest sees the current cached ETA without requesting a route');
    $waiting=$readGuest($etaLink,$etaClock+21);
    ppd_check($waiting['state']==='waiting'&&$waiting['arrival_epoch']===null&&$waiting['last_fix_epoch']===$withRoute['point']['fix_at']
        &&!isset($waiting['point'])&&!isset($waiting['path']),'a stale ETA link shows only GPS timing and withholds the estimate and coordinates');
    vp3_phone_trip_route_clear_v1($pdo,$routeRef,true);
    ppd_check($readGuest($etaLink,$etaLink['expires_epoch'])===null,'guest access expires at the trip link deadline');
    $mapLink=$guest(array_replace($guestIntent,['mode'=>'map','request_id'=>bin2hex(random_bytes(16))]));
    ppd_check($readGuest($etaLink)===null&&$readGuest($mapLink)['point']===[33.455,-112.07],
        'changing guest detail replaces the capability and shares the live point only in map mode');
    require_once dirname(__DIR__).'/includes/phone-tracking-chat-v1.php';
    $chatPk=$dsn?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY';
    $pdo->exec("CREATE TABLE chat_conversations(id $chatPk,user_id INT,user_agent_id INT,artist_workspace_id INT,is_shared INT,title VARCHAR(80),updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE chat_messages(id $chatPk,conversation_id BIGINT UNSIGNED,user_id INT,role VARCHAR(16),message TEXT,context_json TEXT)");
    $pdo->exec("INSERT INTO chat_conversations(id,user_id,title,is_shared) VALUES(20,1,'Personal',0),(21,2,'Other owner',0),(22,1,'Shared',1)");
    vp3_phone_chat_schema_v1($pdo);
    $toggle=['device_id'=>$id,'trip_ref'=>$routeRef,'link_ref'=>$mapLink['link_ref']];
    $reply=fn($choice,$revision)=>vp3_phone_trip_guest_read_v1($pdo,$capability($mapLink),time(),compact('choice','revision'));
    ppd_reject(403,fn()=>$reply('outside',0),'existing links start read-only');
    ppd_reject(404,fn()=>vp3_phone_trip_guest_toggle_v1($pdo,2,$toggle+['allow_replies'=>true]),'another account cannot enable replies on this trip');
    vp3_phone_trip_guest_toggle_v1($pdo,1,$toggle+['allow_replies'=>true]);
    ppd_check($reply('five_minutes',0)['sent']&&$reply('five_minutes',0)['sent'],'link and retry acknowledge the same fixed guest choice');
    ppd_check(vp3_location_pickup_pending_v1($pdo,1,0,20)&&!vp3_location_pickup_pending_v1($pdo,2,0,20)
        &&!vp3_location_pickup_pending_v1($pdo,1,0,22)&&!vp3_location_pickup_pending_v1($pdo,1,3,20),'Location Specialist delivery targets only the owner’s private main Agent Chat');
    ppd_reject(429,fn()=>$reply('coming_out',1),'rapid changes wait before adding a Chat turn');
    ppd_reject(409,fn()=>$reply('coming_out',0),'a stale tab cannot overwrite a newer status');
    ppd_reject(422,fn()=>$reply('arbitrary text',1),'only fixed guest replies enter Chat');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_trip_pickup_replies_v1 SET created_epoch=created_epoch-11 WHERE link_ref=?',[$mapLink['link_ref']]);
    ppd_check($reply('coming_out',1)['sent'],'the guest can change their pickup status');
    $ownerReply=vp3_phone_trip_guest_owner_view_v1($pdo,$d,time())['last_reply'];
    ppd_check($ownerReply['label']==='Coming out'&&$ownerReply['conversation_id']===20,'owner trip card points to the same private Chat');
    $pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=20');
    ppd_reject(403,fn()=>$reply('outside',2),'a conversation changed to shared cannot receive guest text');
    $pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=20');
    vp3_phone_trip_guest_toggle_v1($pdo,1,$toggle+['allow_replies'=>false]);
    ppd_reject(403,fn()=>$reply('outside',2),'turning replies off takes effect on an already-open guest page');
    $updates=vp3_phone_transaction_v1($pdo,fn()=>vp3_location_pickup_updates_v1($pdo,1,20));
    ppd_check(count($updates)===2&&$updates[0]['speech']==='Location Specialist · Guest reply: Give me 5 min'
        &&$updates[1]['specialist']==='location'&&!vp3_location_pickup_pending_v1($pdo,1,0,20),'private reply receipts survive disabling and announce once in order');
    $guest(array_replace($guestIntent,['mode'=>null,'request_id'=>bin2hex(random_bytes(16))]));
    ppd_check($readGuest($mapLink)===null&&vp3_phone_trip_guest_owner_view_v1($pdo,$d,time())['link']===null,
        'ending guest access revokes that capability immediately');
    $routeStatus=fn()=>vp3_phone_device_v1($pdo,$a['token'],'status',[])['device']['owner_location']['trip']['current']['route_eta']??null;
    $clock=time();
    $claimRoute=fn(int $now)=>vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$routeInput,$now):array{
        vp3_phone_account_v1($pdo,(int)$d['owner_user_id'],true);
        return ['claim'=>vp3_phone_trip_route_claim_v1($pdo,$d,$routeInput,$now)];
    })['claim'];
    ppd_check($routeTrip['route_eta']['status']==='updating'&&$start($routeIntent)['duplicate'],'trip stores route consent with the original retry intent');
    ppd_reject(409,fn()=>$start(array_replace($routeIntent,['route_eta'=>false])),'a retried intent cannot change route consent');
    ppd_check(!vp3_phone_device_v1($pdo,$b['token'],'trip_eta',$routeInput)['refreshed'],'other paired phones cannot request a route for the selected receiver');
    ppd_reject(422,fn()=>vp3_phone_device_v1($pdo,$a['token'],'trip_eta',$routeInput+['latitude'=>33]),'the receiver cannot supply coordinates to the routing service');
    $routeClaim=$claimRoute($clock);
    ppd_check($routeClaim['place']['latitude']===33.45&&$claimRoute($clock)===null,'canonical owner destination and atomic refresh throttle govern routing');
    vp3_phone_trip_route_finish_v1($pdo,$routeClaim,$d['token_hash'],null);
    ppd_check($routeStatus()['status']==='unavailable','provider failure leaves an unavailable estimate through the retry interval');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=? WHERE trip_ref=?',[$clock,$routeRef]);
    $routeClaim=$claimRoute($clock);
    $mainRoute=['seconds'=>615,'path'=>[
        ['latitude'=>33.455,'longitude'=>-112.07],['latitude'=>33.4535,'longitude'=>-112.07],['latitude'=>33.45,'longitude'=>-112.07],
    ]];
    vp3_phone_trip_route_finish_v1($pdo,$routeClaim,$d['token_hash'],$mainRoute);
    $estimate=$routeStatus();
    ppd_check($estimate['status']==='estimated'&&abs($estimate['arrival_epoch']-($clock+615))<3&&$estimate['valid_until']<$estimate['arrival_epoch']
        &&$estimate['path']===[[33.455,-112.07],[33.4535,-112.07],[33.45,-112.07]],'the routed trip publishes an expiring ETA and geometry without discovery');
    $routeFix=fn(int $offset,float $latitude,float $longitude,int $accuracy=8)=>vp3_phone_owner_location_action_v1($pdo,1,'owner_location_fix',[
        'request_id'=>bin2hex(random_bytes(16)),
        'device_id'=>$id,'share_ref'=>$withRoute['point']['share_ref'],'latitude'=>$latitude,'longitude'=>$longitude,
        'accuracy'=>$accuracy,'fix_at'=>$routeIntent['fix_at']+$offset,
    ]);
    $routeFix(1,33.4534,-112.07);
    ppd_check($routeStatus()['path']===[[33.4534,-112.07],[33.45,-112.07]],'the remaining road line drops the driven segment after an on-route owner fix');
    $routeFix(2,33.4534,-112.0725);
    $routeFix(2,33.4534,-112.0725);
    ppd_check((int)vp3_phone_trip_route_row_v1($pdo,$routeRef)['off_route_fixes']===1,'a GPS retry counts as only one off-route fix');
    $routeFix(3,33.4534,-112.0725,90);
    ppd_check((int)vp3_phone_trip_route_row_v1($pdo,$routeRef)['off_route_fixes']===0,'an inaccurate reading breaks the consecutive detour streak');
    $routeFix(4,33.4534,-112.0725);
    $routeFix(5,33.4535,-112.0725);
    ppd_check($routeStatus()['status']==='estimated','two consecutive accurate off-route fixes keep the route');
    $routeFix(6,33.4536,-112.0725);
    $rerouting=$routeStatus();
    ppd_check($rerouting['status']==='rerouting'&&!isset($rerouting['path'],$rerouting['arrival_epoch'])&&$claimRoute($clock)===null,
        'the third off-route fix invalidates route and ETA without bypassing the refresh throttle');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=? WHERE trip_ref=?',[$clock,$routeRef]);
    $detourClaim=$claimRoute($clock);
    $detour=['seconds'=>780,'path'=>[
        ['latitude'=>33.4536,'longitude'=>-112.0725],['latitude'=>33.452,'longitude'=>-112.071],['latitude'=>33.45,'longitude'=>-112.07],
    ]];
    vp3_phone_trip_route_finish_v1($pdo,$detourClaim,$d['token_hash'],$detour);
    ppd_check($routeStatus()['path'][0]===[33.4536,-112.0725]&&(int)vp3_phone_trip_route_row_v1($pdo,$routeRef)['off_route_fixes']===0,
        'a successful reroute starts at the newest owner fix and resets off-route evidence');
    $dateline=vp3_phone_trip_route_match_v1([[0,179.9],[0,-179.9]],['latitude'=>0.001,'longitude'=>180]);
    ppd_check($dateline['metres']>100&&$dateline['metres']<120&&abs($dateline['point'][1])===180.0,'route matching handles a road segment across the date line');
    $routeAck=vp3_phone_device_v1($pdo,$a['token'],'trip_acknowledge',$routeInput)['trip_acknowledgment'];
    $combined=vp3_phone_device_v1($pdo,$a['token'],'status',[])['device']['owner_location']['trip']['current'];
    ppd_check($combined['destination']===$routeTrip['destination']&&$combined['route_eta']['status']==='estimated'
        &&$combined['acknowledged_epoch']===$routeAck['acknowledged_epoch'],'acknowledging the routed trip preserves its destination and active estimate');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET checked_epoch=?,retry_epoch=? WHERE trip_ref=?',[$clock-90,$clock,$routeRef]);
    ppd_check($routeStatus()['status']==='updating','the earlier estimate expires independently of the live position');
    $late=$claimRoute($clock);
    $routeAlternate=vp3_phone_places_owner_v1($pdo,1,'save_destination',array_replace($saveDestination,['name'=>'Route alternate','latitude'=>33.47,'request_id'=>bin2hex(random_bytes(16))]))['place'];
    $moveRoute=['device_id'=>$id,'trip_ref'=>$routeRef,'destination_revision'=>0,'destination_place_id'=>$routeAlternate['id'],'request_id'=>bin2hex(random_bytes(16))];
    vp3_phone_trip_destination_owner_v1($pdo,1,'owner_trip_change_destination',$moveRoute);
    vp3_phone_trip_route_finish_v1($pdo,$late,$d['token_hash'],$mainRoute);
    ppd_check($routeStatus()['status']!=='estimated','changing a destination fences the old in-flight drive estimate');
    vp3_phone_trip_destination_owner_v1($pdo,1,'owner_trip_change_destination',array_replace($moveRoute,['destination_revision'=>1,'destination_place_id'=>$routePlace['id'],'request_id'=>bin2hex(random_bytes(16))]));
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=? WHERE trip_ref=?',[$clock,$routeRef]);
    $late=$claimRoute($clock);
    $editTrip=fn(string $action,array $fields=[])=>vp3_phone_owner_location_action_v1($pdo,1,$action,$fields+['device_id'=>$id,'share_ref'=>$withRoute['point']['share_ref'],'request_id'=>bin2hex(random_bytes(16))]);
    $editTrip('owner_trip_pause');
    $editTrip('owner_trip_resume',['publisher_ref'=>bin2hex(random_bytes(16)),'latitude'=>33.455,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>time()]);
    vp3_phone_trip_route_finish_v1($pdo,$late,$d['token_hash'],$mainRoute);
    ppd_check($routeStatus()['status']!=='estimated','pause and resume fence an in-flight route result');
    putenv('VP3_PHONE_ROUTE_OSRM_URL=https://different.example.test');
    ppd_check($routeStatus()===['status'=>'unavailable']&&$claimRoute($clock)===null,'existing consent cannot transfer coordinates to a different routing endpoint');
    putenv('VP3_PHONE_ROUTE_OSRM_URL='.$provider);
    $pdo->exec('ALTER TABLE vp3_phone_trip_routes_v1 DROP COLUMN path_json');
    $pdo->exec('ALTER TABLE vp3_phone_trip_routes_v1 DROP COLUMN off_route_fixes');
    $pdo->exec('ALTER TABLE vp3_phone_trip_routes_v1 DROP COLUMN sharing_enabled');
    $pdo->exec('ALTER TABLE vp3_phone_trip_routes_v1 DROP COLUMN sharing_revision');
    unset(schema_metadata_state($pdo)->columns['vp3_phone_trip_routes_v1']);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=? WHERE trip_ref=?',[$clock,$routeRef]);
    vp3_phone_trip_route_finish_v1($pdo,$claimRoute($clock),$d['token_hash'],$mainRoute);
    ppd_check($routeStatus()['status']==='estimated'&&!isset($routeStatus()['path']),'the earlier database schema still serves ETA');
    vp3_phone_owner_location_install_v1($pdo);
    vp3_phone_owner_location_install_v1($pdo);
    ppd_check(schema_metadata_column_exists($pdo,'vp3_phone_trip_routes_v1','path_json')
        &&$routeStatus()['status']==='estimated','an additive route map upgrade preserves the existing consent and ETA');
    $setRoute=fn(array $fields)=>vp3_phone_trip_route_owner_v1($pdo,1,$fields);
    $disableRoute=['device_id'=>$id,'trip_ref'=>$routeRef,'enabled'=>false,'route_revision'=>0,'destination_revision'=>2,'request_id'=>bin2hex(random_bytes(16))];
    ppd_reject(404,fn()=>vp3_phone_trip_route_owner_v1($pdo,2,$disableRoute),'another account cannot alter route sharing');
    ppd_reject(422,fn()=>vp3_phone_device_v1($pdo,$a['token'],'owner_trip_route_set',$disableRoute),'a receiving phone cannot alter route sharing');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=? WHERE trip_ref=?',[$clock,$routeRef]);
    $flight=$claimRoute($clock);
    $previousRouteNotices=$count();
    putenv('VP3_PHONE_ROUTE_OSRM_URL=');
    $stoppedRoute=$setRoute($disableRoute);
    $stoppedLocation=$stoppedRoute['owner_location'];
    ppd_check($stoppedLocation['point']['share_ref']===$withRoute['point']['share_ref']&&$stoppedLocation['trip']['current']['route_sharing']===
        ['enabled'=>false,'revision'=>1,'can_enable'=>false]&&$routeStatus()===null&&$count()===$previousRouteNotices,
        'the owner can revoke routing during a provider outage without ending GPS or sending an alert');
    putenv('VP3_PHONE_ROUTE_OSRM_URL='.$provider);
    vp3_phone_trip_route_finish_v1($pdo,$flight,$d['token_hash'],$mainRoute);
    ppd_check($routeStatus()===null&&vp3_phone_trip_route_row_v1($pdo,$routeRef)['path_json']===null&&$claimRoute($clock+60)===null,
        'revocation deletes route data, fences in-flight provider results and prevents new requests');
    ppd_check($setRoute($disableRoute)['duplicate'],'repeating the same withdrawal does not change its revision');
    ppd_reject(409,fn()=>$setRoute(array_replace($disableRoute,['enabled'=>true])),'a request identifier cannot switch the routing decision');
    $enableRoute=array_replace($disableRoute,['enabled'=>true,'route_revision'=>1,'request_id'=>bin2hex(random_bytes(16))]);
    ppd_reject(409,fn()=>$setRoute(array_replace($enableRoute,['destination_revision'=>1])),'the owner cannot consent to routing a different destination than the one shown');
    $newConsent=$setRoute($enableRoute);
    ppd_check($newConsent['owner_location']['trip']['current']['route_sharing']===['enabled'=>true,'revision'=>2,'can_enable'=>true,
        'eta_alerts'=>['enabled'=>false,'can_enable'=>true]]
        &&$claimRoute($clock)===null,'opting in again preserves the existing request throttle');
    ppd_check($setRoute($disableRoute)['duplicate']&&vp3_phone_trip_route_enabled_v1(vp3_phone_trip_route_row_v1($pdo,$routeRef)),
        'an old withdrawal retry cannot undo newer consent');
    ppd_reject(409,fn()=>$setRoute(array_replace($disableRoute,['request_id'=>bin2hex(random_bytes(16))])),'stale tabs cannot withdraw a newer explicit opt-in');
    $stopRef=bin2hex(random_bytes(16));
    $stopInput=['device_id'=>$id,'trip_ref'=>$routeRef,'stop_revision'=>0,'destination_revision'=>2,
        'preview_ref'=>$stopRef,'request_id'=>bin2hex(random_bytes(16))];
    $setStop=fn(array $fields)=>vp3_phone_trip_stop_owner_v1($pdo,1,'owner_trip_stop_set',$fields);
    ppd_reject(404,fn()=>vp3_phone_trip_stop_owner_v1($pdo,2,'owner_trip_stop_set',$stopInput),'another account cannot add an optional stop');
    ppd_reject(422,fn()=>vp3_phone_device_v1($pdo,$a['token'],'owner_trip_stop_set',$stopInput),'the companion cannot add an owner stop');
    ppd_reject(422,fn()=>$setStop($stopInput+['latitude'=>33.47]),'stop confirmation cannot supply coordinates');
    ppd_reject(409,fn()=>$setStop($stopInput),'a stop requires a current preview');
    $stopPlace=['name'=>'Test stop','latitude'=>33.46,'longitude'=>-112.074,'detour_seconds'=>180];
    $review=['stop'=>$stopPlace,'expires_epoch'=>time()+60,'destination_revision'=>2,'route_revision'=>2,
        'publisher'=>vp3_phone_owner_location_row_v1($pdo,$d)['publisher_ref'],'provider_hash'=>hash('sha256',$provider),'kind'=>'suggestion','source'=>'node:123'];
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_trip_stops_v1(trip_ref,preview_ref,preview_json) VALUES(?,?,?)',
        [$routeRef,$stopRef,json_encode($review,JSON_THROW_ON_ERROR)]);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=? WHERE trip_ref=?',[$clock,$routeRef]);
    $oldRouteClaim=$claimRoute($clock);
    $planned=$setStop($stopInput)['owner_location'];
    vp3_phone_trip_route_finish_v1($pdo,$oldRouteClaim,$d['token_hash'],$mainRoute);
    ppd_check($planned['trip']['current']['stop_plan']['stop']===$stopPlace
        &&$planned['trip']['current']['destination']===$routeTrip['destination']&&$planned['point']['share_ref']===$withRoute['point']['share_ref']
        &&$routeStatus()['status']!=='estimated','adding one waypoint preserves the destination and fences an in-flight direct route result');
    ppd_check($setStop($stopInput)['duplicate'],'retrying the confirmation cannot add or replace the stop');
    ppd_reject(409,fn()=>$setStop(array_replace($stopInput,['stop_revision'=>1,'request_id'=>bin2hex(random_bytes(16))])),
        'a second stop cannot replace the active one');
    $waypointRoute=vp3_phone_trip_route_context_v1($pdo,$d,$routeRef,$provider,time());
    ppd_check($waypointRoute['stop']===$stopPlace&&!vp3_phone_trip_route_path_matches_v1($mainRoute['path'],$mainRoute['path'][0],$mainRoute['path'][2],$stopPlace),
        'a route that bypasses the waypoint cannot be shown as the new route');
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$waypointRoute):array{
        vp3_phone_account_v1($pdo,1,true);
        $now=time();$atDestination=array_replace($waypointRoute['point'],$waypointRoute['place'],['fix_at'=>$now]);
        vp3_phone_owner_arrival_observe_v1($pdo,$d,$atDestination,$now);
        vp3_phone_owner_trip_observe_v1($pdo,$d,$atDestination,$now);
        return [];
    });
    ppd_check(vp3_phone_owner_trip_row_v1($pdo,$d)['state']==='on_my_way','final-destination proximity stays suspended while a stop is pending');
    $skipStop=array_replace($stopInput,['stop_revision'=>1,'preview_ref'=>null,'request_id'=>bin2hex(random_bytes(16))]);
    $skipped=$setStop($skipStop)['owner_location'];
    ppd_check($skipped['trip']['current']['stop_plan']['stop']===null&&$skipped['trip']['current']['stop_plan']['revision']===2
        &&$skipped['trip']['current']['destination']===$routeTrip['destination']&&$setStop($skipStop)['duplicate'],'skipping the waypoint is idempotent and continues the same trip');
    foreach(['shared_favorite','suggestion_json','suggestion_retry'] as $column){
        $pdo->exec("ALTER TABLE vp3_phone_trip_stops_v1 DROP COLUMN $column");
        unset(schema_metadata_state($pdo)->columns['vp3_phone_trip_stops_v1'][$column]);
    }
    $favorite=vp3_phone_places_owner_v1($pdo,1,'save_destination',[
        'request_id'=>bin2hex(random_bytes(16)),'name'=>'Shared cafe','latitude'=>33.46,'longitude'=>-112.074,'favorite'=>true])['place'];
    $holderSuggestion=['trip_ref'=>$routeRef,'stop_revision'=>2,'destination_revision'=>2,
        'source_kind'=>'favorite','source_id'=>$favorite['id'],'request_id'=>bin2hex(random_bytes(16))];
    ppd_reject(503,fn()=>vp3_phone_device_v1($pdo,$a['token'],'trip_stop_suggest',$holderSuggestion),'an earlier stop schema still serves normal stops and requires an upgrade for suggestions');
    vp3_phone_trip_stop_install_v1($pdo,$dsn?' ENGINE=InnoDB':'');
    ppd_check((int)vp3_phone_trip_stop_row_v1($pdo,$routeRef)['revision']===2&&vp3_phone_trip_stop_suggestions_ready_v1($pdo),
        'the additive suggestion migration preserves trip stop revisions');
    ppd_reject(409,fn()=>vp3_phone_device_v1($pdo,$a['token'],'trip_stop_suggest',$holderSuggestion),'private owner favorites are unavailable to the phone');
    $shareFavorite=['device_id'=>$id,'trip_ref'=>$routeRef,'destination_revision'=>2,'choice'=>'share_favorite',
        'target_ref'=>$favorite['id'],'request_id'=>bin2hex(random_bytes(16))];
    $editSuggestion=fn(array $input)=>vp3_phone_trip_stop_suggestion_owner_v1($pdo,1,$input);
    ppd_reject(404,fn()=>vp3_phone_trip_stop_suggestion_owner_v1($pdo,2,$shareFavorite),'another account cannot share a favorite on the trip');
    $favoriteView=$editSuggestion($shareFavorite)['owner_location']['trip']['current']['stop_plan'];
    ppd_check($favoriteView['shared_favorite']===['id'=>$favorite['id'],'name'=>'Shared cafe']&&$editSuggestion($shareFavorite)['duplicate'],
        'only the explicit favorite name and ID are projected for the trip');
    $suggestionLease=vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$holderSuggestion):array{
        vp3_phone_account_v1($pdo,1,true);
        return vp3_phone_trip_stop_suggest_claim_v1($pdo,$d,$holderSuggestion,time());
    });
    ppd_check($suggestionLease['stop']['name']==='Shared cafe'&&vp3_phone_trip_stop_active_v1($pdo,$routeRef)===null,
        'claiming a suggestion only reserves a route comparison');
    ppd_reject(409,fn()=>vp3_phone_device_v1($pdo,$a['token'],'trip_stop_suggest',$holderSuggestion),'a concurrent send cannot start a second comparison');
    $withdrawFavorite=$editSuggestion(array_replace($shareFavorite,['choice'=>'remove_favorite','request_id'=>bin2hex(random_bytes(16))]));
    ppd_check($withdrawFavorite['owner_location']['trip']['current']['stop_plan']['shared_favorite']===null
        &&vp3_phone_trip_stop_suggestion_v1(vp3_phone_trip_stop_row_v1($pdo,$routeRef),time())===null,
        'withdrawing a shared favorite immediately fences its pending comparison');
    $setAlerts=fn(array $fields)=>vp3_phone_trip_route_owner_v1($pdo,1,$fields,true);
    $enableAlerts=array_replace($enableRoute,['route_revision'=>2,'request_id'=>bin2hex(random_bytes(16))]);
    $refreshEta=['device_id'=>$id,'trip_ref'=>$routeRef,'share_ref'=>$withRoute['point']['share_ref'],'publisher_ref'=>''];
    ppd_check(vp3_phone_trip_route_owner_refresh_v1($pdo,1,$refreshEta)===['refreshed'=>false],
        'owner GPS cannot trigger provider refreshes without ETA alert consent');
    ppd_reject(404,fn()=>vp3_phone_trip_route_owner_v1($pdo,2,$enableAlerts,true),'another account cannot enable ETA alerts');
    ppd_reject(422,fn()=>vp3_phone_device_v1($pdo,$a['token'],'owner_trip_eta_alerts_set',$enableAlerts),'the receiving phone cannot enable automatic ETA alerts');
    $alertConsent=$setAlerts($enableAlerts)['owner_location']['trip']['current']['route_sharing'];
    ppd_check($alertConsent['eta_alerts']['enabled']&&$alertConsent['revision']===3&&$setAlerts($enableAlerts)['duplicate'],
        'ETA notification consent is explicit and idempotent');
    ppd_check(vp3_phone_trip_route_owner_refresh_v1($pdo,1,$refreshEta)===['refreshed'=>false],'a replaced GPS publisher cannot refresh the ETA');
    $alertCount=fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_trip_eta'")->fetchColumn();
    $estimatedArrival=$clock+1200;
    $finishEta=static function(int $offset,?int $arrival)use($pdo,$clock,$id,$d,$claimRoute,$mainRoute):void{
        $now=$clock+$offset;
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET fix_at=?,updated_epoch=?,expires_epoch=? WHERE owner_user_id=1 AND device_id=?',
            [$now,$now,$now+300,$id]);
        $claim=$claimRoute($now);
        ppd_check($claim!==null&&$claimRoute($now)===null,'owner and holder share a single active route refresh lease');
        vp3_phone_trip_route_finish_v1($pdo,$claim,$d['token_hash'],$arrival===null?null:array_replace($mainRoute,['seconds'=>$arrival-$now]),$now);
    };
    $finishEta(30,$estimatedArrival);$finishEta(60,$estimatedArrival+299);
    ppd_check($alertCount()===0,'the initial ETA and a shift below five minutes are quiet');
    $finishEta(90,$estimatedArrival+600);$finishEta(120,null);$finishEta(150,$estimatedArrival+600);
    ppd_check($alertCount()===0,'a failed estimate breaks the confirmation streak');
    $finishEta(180,$estimatedArrival-600);
    ppd_check($alertCount()===0,'two shifts in opposite directions are not a confirmed change');
    $finishEta(210,$estimatedArrival-605);
    ppd_check($alertCount()===1,'two fresh estimates confirming an earlier arrival create one alert');
    $etaOutbox=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_trip_eta'")->fetch(PDO::FETCH_ASSOC);
    $etaSource=vp3_phone_push_delivery_event_source_v1($etaOutbox);
    $etaNow=$clock+210;
    ppd_check(vp3_phone_push_source_target_v1($pdo,$d,$etaSource,$etaNow)===['tab'=>'location']
        &&vp3_phone_push_source_target_v1($pdo,$unsubscribed,$etaSource,$etaNow)===null,'the ETA source is restricted to the selected phone');
    $etaHistory=array_values(array_filter(vp3_phone_notification_history_v1($pdo,$d,$etaNow,true)['items'],
        static fn(array $item):bool=>$item['kind']==='owner_trip_eta'));
    ppd_check(count($etaHistory)===1&&$etaHistory[0]['eta_arrival_epoch']===$estimatedArrival-605,'notification history records the new ETA');
    $finishEta(240,$estimatedArrival-605);$finishEta(270,$estimatedArrival);$finishEta(300,$estimatedArrival);
    ppd_check($alertCount()===1,'unchanged ETAs and repeated threshold crossings within ten minutes stay quiet');
    $pdo->exec('ALTER TABLE vp3_phone_trip_stops_v1 DROP COLUMN progress_json');
    unset(schema_metadata_state($pdo)->columns['vp3_phone_trip_stops_v1']['progress_json']);
    vp3_phone_trip_stop_install_v1($pdo,$dsn?' ENGINE=InnoDB':'');
    ppd_check((int)vp3_phone_trip_stop_row_v1($pdo,$routeRef)['revision']===2,
        'the stop detector migration preserves existing stop plans and revisions');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET stop_json=?,revision=3 WHERE trip_ref=?',
        [json_encode($stopPlace,JSON_THROW_ON_ERROR),$routeRef]);
    $driveFix=static function(int $offset,float $latOffset=0,int $accuracy=6,?int $fixOffset=null)use($pdo,$d,$clock,$stopPlace):array{
        return vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$clock,$stopPlace,$offset,$latOffset,$accuracy,$fixOffset):array{
            vp3_phone_account_v1($pdo,1,true);
            $now=$clock+$offset;
            $previous=vp3_phone_owner_location_row_v1($pdo,$d);
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET latitude=?,longitude=?,accuracy=?,fix_at=?,updated_epoch=?,expires_epoch=? WHERE device_id=?',
                [$stopPlace['latitude']+$latOffset,$stopPlace['longitude'],$accuracy,$clock+($fixOffset??$offset),$now,$now+300,$d['id']]);
            vp3_phone_trip_stop_track_v1($pdo,$d,$previous,vp3_phone_owner_location_row_v1($pdo,$d),$now);
            return vp3_phone_owner_location_view_v1($pdo,$d,$now)['trip']['current'];
        });
    };
    $driveFix(305,-0.0006);$driveFix(315,-0.0003);
    ppd_check(!$driveFix(325)['stop_plan']['at_stop'],'a slow drive through the waypoint keeps the stop pending');
    $driveFix(335,0.00005);$driveFix(345,0,55);$driveFix(355);
    ppd_check(!$driveFix(360,0,6,355)['stop_plan']['at_stop']&&!$driveFix(365)['stop_plan']['at_stop'],
        'a poor-accuracy reading breaks the dwell and a replay cannot advance it');
    $baseline=(int)vp3_phone_trip_route_row_v1($pdo,$routeRef)['eta_alert_baseline'];
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=0,checked_epoch=?,arrival_epoch=? WHERE trip_ref=?',
        [$clock+365,$estimatedArrival-605,$routeRef]);
    $viaInFlight=$claimRoute($clock+365);
    ppd_check($viaInFlight['stop']===$stopPlace&&vp3_phone_trip_eta_alert_source_v1($pdo,$d,$etaSource,$clock+365)!==null,
        'a pending waypoint can still have a current ETA and provider request');
    $parked=$driveFix(375,0.00003);
    vp3_phone_trip_route_finish_v1($pdo,$viaInFlight,$d['token_hash'],$mainRoute,$clock+375);
    ppd_check($parked['stop_plan']['at_stop']&&$parked['route_eta']===['status'=>'at_stop']&&$parked['state']==='on_my_way',
        'a sustained accurate stop appears without changing the final trip stage');
    ppd_check($claimRoute($clock+375)===null&&$alertCount()===1&&vp3_phone_trip_eta_alert_source_v1($pdo,$d,$etaSource,$clock+375)===null
        &&(int)vp3_phone_trip_route_row_v1($pdo,$routeRef)['eta_alert_baseline']===$baseline,
        'parking fences route requests and queued ETA delivery while preserving the last alert baseline');
    $driveFix(385,0.0025);$driveFix(395);
    $driveFix(405,0.0025);
    ppd_check($driveFix(415,0.0025)['stop_plan']['at_stop'],'a single jump or repeated stationary jump does not clear the stop');
    vp3_phone_trip_stop_progress_pause_v1($pdo,$routeRef);
    ppd_check($driveFix(425,0.0035)['stop_plan']['at_stop'],'a publisher break drops earlier departure evidence');
    $departed=$driveFix(435,0.0045);
    ppd_check($departed['stop_plan']['revision']===4&&$departed['stop_plan']['stop']===null
        &&$departed['destination']===$routeTrip['destination']&&$departed['trip_ref']===$routeRef
        &&isset($departed['route_eta']['departure_refresh_epoch']),'confirmed departure clears the waypoint and requests a fresh direct estimate');
    ppd_check(!isset(vp3_phone_trip_stop_progress_v1(vp3_phone_trip_stop_row_v1($pdo,$routeRef))['anchor']),
        'automatic departure discards the temporary GPS evidence');
    $directAfterStop=$claimRoute($clock+435);
    ppd_check($directAfterStop!==null&&$directAfterStop['stop']===null,'the next provider request routes straight to the final destination');
    vp3_phone_trip_route_finish_v1($pdo,$directAfterStop,$d['token_hash'],$mainRoute,$clock+435);
    ppd_check(vp3_phone_trip_stop_progress_v1(vp3_phone_trip_stop_row_v1($pdo,$routeRef))===[]&&$alertCount()===1,
        'the accepted direct route closes the one-time refresh and a single estimate stays quiet');
    $queuedPlace=['name'=>'Next cafe','latitude'=>33.46,'longitude'=>-112.070,'detour_seconds'=>120];
    $visit=vp3_phone_trip_stop_history_add_v1($pdo,$d,$routeRef,$stopPlace+['history_category'=>'coffee'],'node:17',$clock+430);
    $next=vp3_phone_trip_stop_history_add_v1($pdo,$d,$routeRef,$queuedPlace,'node:18',$clock+440);
    vp3_phone_trip_stop_history_park_v1($pdo,$visit['record_ref'],$clock+435);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_trip_stops_v1 SET stop_json=?,queue_json=?,progress_json=? WHERE trip_ref=?',
        [json_encode($visit,JSON_THROW_ON_ERROR),json_encode([$next],JSON_THROW_ON_ERROR),'{"at_stop":true}',$routeRef]);
    $driveFix(445,0.0050);
    $promoted=$driveFix(455,0.0060);
    ppd_check($promoted['stop_plan']['stop']===$queuedPlace&&$promoted['stop_plan']['upcoming']===[]&&!$promoted['stop_plan']['at_stop']
        &&isset($promoted['route_eta']['departure_refresh_epoch']),'automatic departure promotes the next waypoint and clears the previous approach state');
    $recap=vp3_phone_trip_stop_history_view_v1($pdo,$d,$routeRef,true);
    ppd_check(count($recap)===2&&$recap[1]['outcome']==='visited'&&$recap[1]['parked_seconds']===20&&isset($recap[1]['ref']),
        'the stop recap records observed parking and makes the confirmed visit available only to owner actions');
    $publisher=vp3_phone_owner_location_row_v1($pdo,$d)['publisher_ref'];
    $pauseLocation=$editTrip('owner_trip_pause',['publisher_ref'=>$publisher])['owner_location'];
    ppd_check($pauseLocation['trip']['current']['route_sharing']['eta_alerts']['enabled']
        &&vp3_phone_push_source_target_v1($pdo,$d,$etaSource,$clock+300)===null
        &&(int)vp3_phone_trip_route_row_v1($pdo,$routeRef)['eta_alert_baseline']===0,'pausing withdraws stale ETA notifications and clears the baseline while preserving opt-in');
    vp3_phone_places_owner_v1($pdo,1,'delete_place',['place_id'=>$routePlace['id'],'request_id'=>bin2hex(random_bytes(16))]);
    ppd_check($routeStatus()===null&&vp3_phone_trip_route_row_v1($pdo,$routeRef)===null,'deleting a destination removes route consent and its cached estimate');
    putenv('VP3_PHONE_ROUTE_OSRM_URL');
}
$lastShare=vp3_phone_owner_location_view_v1($pdo,$d,time())['point'];
if($lastShare)$end($lastShare['share_ref']);
$nonce=static fn():string=>bin2hex(random_bytes(16));
$newPlace=fn(string $name,float $latitude)=>vp3_phone_places_owner_v1($pdo,1,'save_destination',array_replace($saveDestination,['request_id'=>$nonce(),'name'=>$name,'latitude'=>$latitude]))['place'];
$firstPlace=$newPlace('North lot',33.46);$secondPlace=$newPlace('South lot',33.45);
$shortcutInput=['device_id'=>$id,'destination_place_id'=>$firstPlace['id'],'duration_minutes'=>0];
$shortcut=vp3_phone_trip_shortcut_owner_v1($pdo,1,'owner_trip_save_shortcut',$shortcutInput)['trip_shortcuts'][0];
ppd_check($shortcut['name']==='North lot'&&$shortcut['duration_minutes']===0&&$shortcut['device_id']===$id,'favorite shortcut stores the selected place, phone and duration');
ppd_check(count(vp3_phone_trip_shortcut_owner_v1($pdo,1,'owner_trip_save_shortcut',$shortcutInput)['trip_shortcuts'])===1,'saving the same shortcut is idempotent');
ppd_check(vp3_phone_trip_shortcuts_v1($pdo,2)===[],'shortcuts are private to the owning account');
$shortcutStart=array_replace($body,$shortcutInput,['fix_at'=>time(),'request_id'=>$nonce(),'shortcut_ref'=>$shortcut['shortcut_ref'],'auto_end_minutes'=>2]);
ppd_reject(409,fn()=>$start(array_replace($shortcutStart,['duration_minutes'=>30])),'shortcut intent must match its saved duration');
$planStart=$start($shortcutStart)['owner_location'];$planRef=$planStart['trip']['current']['trip_ref'];
if(isset($visit)){
    $found=vp3_past_stop_find_v1($pdo,1,'coffee',$base);
    ppd_check(($found['stop_ref']??null)===$visit['record_ref']&&!str_contains($found['name'],'coffee'),'category search recognizes a confirmed venue independently of its name');
    ppd_check(vp3_past_stop_find_v1($pdo,1,'Next cafe',$base)===null&&vp3_past_stop_find_v1($pdo,2,'coffee',$base)===null,'unvisited waypoints and other accounts never match');
    $ask=static function(string $text)use($pdo):array{
        $plan=vp3_phone_chat_plan_v1($text);
        return vp3_phone_transaction_v1($pdo,static function()use($pdo,$plan,$text):array{
            $turn=vp3_past_stop_turn_v1($pdo,1,0,20,$plan,time());
            return vp3_phone_chat_store_v1($pdo,1,0,20,$text,$turn[0],$turn[1]?:'placecmd',null,null,$turn['device_id']??null);
        });
    };
    $answer=$ask('Where did I stop for coffee last time?');
    ppd_check($answer['answer']===$visit['record_ref']&&str_contains(vp3_past_stop_answer_v1($pdo,$answer,$base),'20 sec parked'),'Chat stores a reference and projects the recorded dwell');
    ppd_check(vp3_past_stop_find_v1($pdo,1,'coffee',$base+31*86400)===null&&str_contains(vp3_past_stop_answer_v1($pdo,$answer,$base+31*86400),'no longer available'),'expired matches disappear from search and Chat');
    ppd_check(str_contains($ask('Next time I’m here, remind me to buy beans')['answer'],'Reminder set'),'a follow-up arms the matched stop');
    ppd_check(str_contains($ask('Cancel my place reminder')['answer'],'cancelled'),'cancel removes the pending reminder');
    ppd_check(str_contains($ask('Next time I’m here, remind me to buy beans')['answer'],'Find the past stop first'),'unrelated intervening turns cannot bind here to an old search');
    $ask('Find my last coffee stop');$ask('Next time I’m here, remind me to buy beans');
    $point=vp3_phone_owner_location_row_v1($pdo,$d);
    $at=time();
    $sample=static function(int $dt,float $offset,int $accuracy=5)use($pdo,$d,$point,$stopPlace,$at):void{
        $fix=array_replace($point,['latitude'=>$stopPlace['latitude']+$offset,'longitude'=>$stopPlace['longitude'],'accuracy'=>$accuracy,'fix_at'=>$at+$dt]);
        vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$fix,$at,$dt):array{
            vp3_place_reminder_observe_v1($pdo,$d,$fix,$at+$dt);
            return [];
        });
    };
    $sample(0,0);$sample(11,0);
    ppd_check(!vp3_place_reminder_due_v1($pdo,1,0,20),'starting inside the place does not invent a return visit');
    $sample(12,0.005);$sample(17,0);$sample(22,0,100);$sample(30,0);
    ppd_check(!vp3_place_reminder_due_v1($pdo,1,0,20),'a poor fix interrupts arrival evidence');
    $sample(31,0.005);$sample(36,0);$sample(36,0);$sample(45,0);
    ppd_check(!vp3_place_reminder_due_v1($pdo,1,0,20),'duplicate fixes and a short dwell do not trigger a reminder');
    $sample(47,0);
    $sample(49,0);
    $turns=$pdo->query("SELECT COUNT(*) FROM vp3_phone_chat_turns_v1 WHERE map_link='placealert' AND conversation_id=20")->fetchColumn();
    $notices=$pdo->query("SELECT * FROM notifications WHERE type='place_reminder'")->fetchAll(PDO::FETCH_ASSOC);
    ppd_check((int)$turns===1&&count($notices)===1&&(int)$notices[0]['user_id']===1&&!str_contains($notices[0]['body'],'beans')
        &&str_contains($notices[0]['target_url'],'&message_id='),'arrival writes one private message and a generic owner notice while Chat is closed');

    ppd_check(count(vp3_place_reminder_due_v1($pdo,1,0,20))===1&&!vp3_place_reminder_due_v1($pdo,1,0,22),'a confirmed return is due only in the original conversation');
    $pdo->exec('UPDATE chat_conversations SET is_shared=1 WHERE id=20');
    ppd_check(!vp3_place_reminder_deliver_v1($pdo,1,20),'a private reminder cannot deliver into a shared conversation');
    $pdo->exec('UPDATE chat_conversations SET is_shared=0 WHERE id=20');
    $sent=vp3_phone_transaction_v1($pdo,fn()=>vp3_place_reminder_deliver_v1($pdo,1,20));
    ppd_check(count($sent)===1&&str_contains($sent[0]['speech'],'buy beans')&&!vp3_place_reminder_due_v1($pdo,1,0,20),'the Location Specialist delivers the reminder once');
}

ppd_check($planStart['point']['ends_epoch']===0&&$planStart['trip']['current']['plan']['auto_end_minutes']===2&&$start($shortcutStart)['duplicate'],'shortcut starts one trip with the exact duration and opt-in arrival timer');
ppd_reject(409,fn()=>$start(array_replace($shortcutStart,['request_id'=>$nonce()])),'another shortcut tap cannot replace an active trip');
$read(33.464,55,$gpsOff);$read(33.461,60,$gpsOff);
$oldNearby=$source($event('nearby'));
$changeInput=['device_id'=>$id,'trip_ref'=>$planRef,'destination_revision'=>0,'destination_place_id'=>$secondPlace['id'],'request_id'=>$nonce()];
$change=fn(array $values,string $action='owner_trip_change_destination')=>vp3_phone_trip_destination_owner_v1($pdo,1,$action,$values);
$changed=$change($changeInput);$changedTrip=$changed['owner_location']['trip']['current'];
ppd_check($changedTrip['trip_ref']===$planRef&&$changedTrip['destination']['name']==='South lot'&&$changedTrip['state']==='on_my_way','destination change preserves the trip and resets proximity');
ppd_check($changed['notification']['state']==='queued'&&!vp3_phone_push_source_current_v1($pdo,$d,$oldNearby,time()),'destination change queues the update and invalidates Nearby for the earlier pin');
ppd_check($change($changeInput)['duplicate'],'a retried destination change keeps one revision and notification');
ppd_reject(409,fn()=>$change(array_replace($changeInput,['request_id'=>$nonce()])),'a second owner tab cannot overwrite a newer destination with a stale revision');
$changeSource=vp3_phone_push_delivery_event_source_v1(vp3_phone_push_delivery_event_v1($pdo,$changed['notification']['event_ref']));
ppd_check(vp3_phone_push_source_target_v1($pdo,$d,$changeSource,time())===['tab'=>'location'],'the destination alert targets Location for its paired phone');
$pin=['trip_ref'=>$planRef,'pickup_ref'=>$nonce(),'destination_revision'=>1,'latitude'=>33.4512,'longitude'=>-112.07,'accuracy'=>7];
$propose=fn(array $phone,array $intent)=>vp3_phone_device_v1($pdo,$phone['token'],'trip_pickup',$intent)['owner_location']['trip']['current'];
ppd_reject(409,fn()=>$propose($b,$pin),'an unselected phone cannot propose a pin for this trip');
ppd_reject(422,fn()=>$propose($a,array_replace($pin,['accuracy'=>51])),'poor pickup GPS cannot start fixed-target arrival detection');
$pending=$propose($a,$pin);
ppd_check($pending['plan']['pickup']['pickup_ref']===$pin['pickup_ref']&&$pending['destination']['name']==='South lot','one-time pickup keeps the current destination until the owner accepts');
$proposalExpiry=$pending['plan']['pickup']['expires_epoch'];
$expiredPickup=vp3_phone_owner_trip_view_v1($pdo,$d,$proposalExpiry)['current'];
ppd_check(!isset($expiredPickup['plan']['pickup'])&&vp3_phone_trip_pickup_row_v1($pdo,$planRef,'pending')===null,'a timed-out proposal is no longer readable and its coordinates are removed');
$pin['pickup_ref']=$nonce();$propose($a,$pin);
$withdrawn=vp3_phone_device_v1($pdo,$a['token'],'trip_pickup_withdraw',['trip_ref'=>$planRef,'pickup_ref'=>$pin['pickup_ref']]);
ppd_check(!isset($withdrawn['owner_location']['trip']['current']['plan']['pickup'])&&!isset($propose($a,$pin)['plan']['pickup']),'withdrawing a pickup prevents an old retry from recreating it');
$pin['pickup_ref']=$nonce();$propose($a,$pin);
$approve=['device_id'=>$id,'trip_ref'=>$planRef,'destination_revision'=>1,'pickup_ref'=>$pin['pickup_ref'],'request_id'=>$nonce()];
$accepted=$change($approve)['owner_location']['trip']['current'];
ppd_check($accepted['destination']['pickup']&&$accepted['destination']['latitude']===33.4512&&!isset($accepted['plan']['pickup']),'owner approval converts the exact proposal into the fixed pickup destination');
ppd_check(!vp3_phone_push_source_current_v1($pdo,$d,$changeSource,time()),'accepting another pin invalidates the previous destination notification');
$read(33.456,65,$gpsOff);$read(33.45125,75,$gpsOff);$read(33.45125,80,$gpsOff);
ppd_check(vp3_phone_owner_trip_row_v1($pdo,$d)['state']!=='arrived','confirming a pickup still requires the arrival dwell');
$read(33.45125,85,$gpsOff);
$arrivalView=vp3_phone_owner_location_view_v1($pdo,$d,$base+85);
$deadline=$arrivalView['trip']['current']['plan']['auto_end_epoch'];
ppd_check($arrivalView['trip']['current']['state']==='arrived'&&$deadline===$base+205&&$arrivalView['point']['ends_epoch']===$deadline,'confirmed pickup arrival schedules the exact two-minute deadline');
$until=vp3_phone_owner_location_view_v1($pdo,$d,$deadline-1);
ppd_check($until['point']!==null,'sharing is still available just before its scheduled end');
$autoEnded=vp3_phone_owner_location_view_v1($pdo,$d,$deadline);
ppd_check($autoEnded['point']===null&&$autoEnded['trip']['current']['ended_reason']==='arrival_auto_end'&&$autoEnded['trip']['current']['destination']===['name'=>'Pickup pin'],'automatic expiry clears precise coordinates and records Trip ended');
ppd_check(vp3_phone_trip_pickup_row_v1($pdo,$planRef,'accepted')===null,'the finished pickup does not retain its pin');
$earlier=$start(array_replace($body,['request_id'=>$nonce(),'fix_at'=>time(),'auto_end_minutes'=>5]))['owner_location'];
$earlyDeadline=$earlier['point']['ends_epoch'];
$beforeEnd=time();
vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$earlyDeadline):array{
    vp3_phone_account_v1($pdo,(int)$d['owner_user_id'],true);
    vp3_phone_trip_schedule_auto_end_v1($pdo,$d,vp3_phone_owner_trip_row_v1($pdo,$d),$earlyDeadline-45);
    return [];
});
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,$beforeEnd)['point']['ends_epoch']===$earlyDeadline,'auto-end never extends an earlier sharing deadline');
vp3_phone_places_owner_v1($pdo,1,'delete_place',['request_id'=>$nonce(),'place_id'=>$firstPlace['id']]);
ppd_check(vp3_phone_trip_shortcuts_v1($pdo,1)===[],'deleting the saved place removes its shortcut');
$end($earlier['point']['share_ref']);
$requestPickup=fn(array $input)=>vp3_phone_device_v1($pdo,$a['token'],'pickup_request',$input)['owner_location'];
$pickupIntent=['pickup_ref'=>$nonce(),'latitude'=>33.4512,'longitude'=>-112.07,'accuracy'=>6];
$pendingPickup=$requestPickup($pickupIntent);
ppd_check($pendingPickup['point']===null&&$pendingPickup['pickup_request']['pickup_ref']===$pickupIntent['pickup_ref'],'a phone can request a pickup without starting a share');
ppd_check($pendingPickup['pickup_request']['expires_epoch']-$pendingPickup['pickup_request']['created_epoch']===900,'a pickup request expires after 15 minutes');
ppd_check($requestPickup($pickupIntent)['pickup_request']===$pendingPickup['pickup_request'],'a retry keeps the original request and expiry');
ppd_reject(409,fn()=>$requestPickup(array_replace($pickupIntent,['latitude'=>38])),'an exact pickup request cannot substitute a different point');
ppd_check(vp3_phone_device_v1($pdo,$b['token'],'status',[])['device']['owner_location']['pickup_request']===null,'other paired phones cannot see the request pin');
$pickupStart=array_replace($body,['request_id'=>$nonce(),'fix_at'=>time(),'pickup_request_ref'=>$pickupIntent['pickup_ref']]);
ppd_reject(404,fn()=>vp3_phone_owner_location_action_v1($pdo,2,'owner_trip_start',$pickupStart),'another account cannot turn a pickup request into a trip');
vp3_phone_device_v1($pdo,$a['token'],'pickup_request_withdraw',['pickup_ref'=>$pickupIntent['pickup_ref']]);
ppd_check($requestPickup($pickupIntent)['pickup_request']===null,'a withdrawn request cannot reappear through a delayed retry');
ppd_reject(409,fn()=>$start($pickupStart),'On my way cannot use a withdrawn pickup request');
$pickupIntent['pickup_ref']=$nonce();$pendingPickup=$requestPickup($pickupIntent);
$expiry=$pendingPickup['pickup_request']['expires_epoch'];
ppd_check(vp3_phone_pickup_request_view_v1($pdo,$d,$expiry)===null&&vp3_phone_pickup_request_row_v1($pdo,$d,$expiry-1)===null,'expiry deletes the archived coordinates rather than reviving them');
$pickupIntent['pickup_ref']=$nonce();$requestPickup($pickupIntent);
vp3_phone_trip_meetup_owner_v1($pdo,1,'owner_pickup_request_dismiss',['device_id'=>$id,'pickup_ref'=>$pickupIntent['pickup_ref']]);
ppd_check($requestPickup($pickupIntent)['pickup_request']===null,'owner dismissal is scoped and keeps the pin withdrawn on retry');
$pickupIntent['pickup_ref']=$nonce();$requestPickup($pickupIntent);
$pickupStart=array_replace($pickupStart,['request_id'=>$nonce(),'fix_at'=>time(),'pickup_request_ref'=>$pickupIntent['pickup_ref']]);
$startedPickup=$start($pickupStart)['owner_location'];$startedRef=$startedPickup['trip']['current']['trip_ref'];
ppd_check($startedPickup['point']!==null&&$startedPickup['pickup_request']===null&&$startedPickup['trip']['current']['destination']['pickup']===true
    &&$startedPickup['trip']['current']['destination']['latitude']===33.4512,'On my way atomically consumes the pin and starts a fixed-destination trip');
ppd_check($start($pickupStart)['duplicate'],'a delayed response can retry the same trip start after the pin is consumed');
ppd_reject(409,fn()=>$requestPickup(array_replace($pickupIntent,['pickup_ref'=>$nonce()])),'a trip in progress uses the existing Meet me here flow');
$hereIntent=['device_id'=>$id,'trip_ref'=>$startedRef,'destination_revision'=>0];
$here=fn(array $intent)=>vp3_phone_trip_meetup_owner_v1($pdo,1,'owner_trip_here',$intent);
ppd_reject(409,fn()=>$here(array_replace($hereIntent,['destination_revision'=>1])),'I’m here cannot notify a destination different from the one shown to the owner');
$shareRef=$startedPickup['point']['share_ref'];
vp3_phone_owner_location_action_v1($pdo,1,'owner_trip_pause',['device_id'=>$id,'share_ref'=>$shareRef,'request_id'=>$nonce()]);
$reply=fn(array $phone,string $hereRef)=>vp3_phone_device_v1($pdo,$phone['token'],'trip_coming_out',['trip_ref'=>$startedRef,'here_ref'=>$hereRef])['device']['owner_location'];
ppd_reject(409,fn()=>$reply($a,$nonce()),'Coming out requires an I’m here alert');
$hereResult=$here($hereIntent);$hereTrip=$hereResult['owner_location']['trip']['current'];
ppd_check($hereTrip['here_epoch']>0&&$hereTrip['state']==='on_my_way'&&$hereResult['owner_location']['point']['paused'],'I’m here preserves paused GPS and does not claim automatic arrival');
$hereRef=$hereResult['notification']['event_ref'];
$hereSource=vp3_phone_push_delivery_event_source_v1(vp3_phone_push_delivery_event_v1($pdo,$hereRef));
ppd_check(vp3_phone_push_source_target_v1($pdo,$d,$hereSource,time())===['tab'=>'location']&&vp3_phone_push_source_target_v1($pdo,ppd_row($pdo,$b),$hereSource,time())===null,'only the intended companion can open the I’m here notification');
ppd_check($here($hereIntent)['duplicate']&&(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_trip_here'")->fetchColumn()===1,'repeated I’m here sends keep one notification per destination');
$replyRef=$hereTrip['here_ref'];
ppd_reject(409,fn()=>$reply($a,$nonce()),'a reply cannot use a different I’m here alert');
ppd_reject(409,fn()=>$reply($b,$replyRef),'another paired phone cannot reply');
$replied=$reply($a,$replyRef);
$replyEpoch=$replied['trip']['current']['coming_out_epoch'];
ppd_check($replyEpoch>0&&$replied['trip']['current']['state']==='on_my_way'&&$replied['point']['paused'],'Coming out saves the reply while GPS is paused without advancing the trip');
ppd_check($reply($a,$replyRef)['trip']['current']['coming_out_epoch']===$replyEpoch,'a retried reply preserves the original timestamp');
$notices=$pdo->query("SELECT user_id,title,target_url FROM notifications WHERE type='phone_trip_reply'")->fetchAll();
ppd_check(count($notices)===1&&(int)$notices[0]['user_id']===1&&$notices[0]['title']==='Coming out'
    &&str_contains($notices[0]['target_url'],'device_id='.$id),'Coming out sends exactly one notification to the account owner’s connected trip');
$afterHere=$end($shareRef)['owner_location'];
ppd_check($afterHere['trip']['current']['here_epoch']===$hereTrip['here_epoch']&&$afterHere['trip']['current']['destination']===['name'=>'Pickup pin'],'ended pickup keeps the manual notice timestamp and clears the precise pin');
$history=fn(array $phone,array $page=[])=>vp3_phone_device_v1($pdo,$phone['token'],'trip_history',$page)['trip_history'];
$ownerPage=fn(array $page=[])=>vp3_phone_trip_history_owner_v1($pdo,1,['device_id'=>$id]+$page);
$archive=static fn(array $page)=>array_values(array_filter($page['items'],static fn(array $trip)=>$trip['trip_ref']===$startedRef))[0]??null;
$page=$history($a);$tripSummary=$archive($page);
$ownerHistory=$ownerPage();
$ownerStopActions=[];
foreach($ownerHistory['items'] as &$ownerTrip){
    foreach($ownerTrip['stops']??[] as $i=>$archivedStop){
        if(isset($archivedStop['ref']))$ownerStopActions[]=$archivedStop['ref'];
        unset($ownerTrip['stops'][$i]['ref']);
    }
}
unset($ownerTrip);
ppd_check($ownerStopActions&&$page===$ownerHistory&&$tripSummary['destination']==='Pickup pin'
    &&array_keys($tripSummary)===['trip_ref','destination','started_epoch','ended_epoch','ended_reason','events']
    &&array_column($tripSummary['events'],'kind')===['on_my_way','here','coming_out','ended'],'both sides see the completed trip, quick replies and timestamps without pickup coordinates');
ppd_check($history($b)['items']===[],'a separate paired phone has its own history');
ppd_reject(404,fn()=>vp3_phone_trip_history_owner_v1($pdo,2,['device_id'=>$id]),'another account cannot read the trip history');
ppd_reject(422,fn()=>$history($a,['before'=>'invalid']),'trip history rejects a malformed cursor');
$newTrip=$start(array_replace($body,['request_id'=>$nonce(),'fix_at'=>time()]))['owner_location'];
ppd_check($newTrip['trip']['current']['trip_ref']!==$startedRef&&$archive($history($a))===$tripSummary,'starting another trip preserves the archived quick replies');
ppd_reject(409,fn()=>$reply($a,$replyRef),'a delayed reply cannot cross into another trip');
$end($newTrip['point']['share_ref']);
$older=[];
$cursor=null;
do{
    $page=$history($a,$cursor?['before'=>$cursor]:[]);
    $older=array_merge($older,array_column($page['items'],'trip_ref'));
    $cursor=$page['next'];
}while($cursor&&count($older)<100);
ppd_check(count($older)>10&&count($older)===count(array_unique($older))&&!$cursor,'pagination crosses trips sharing an end second without dropping or repeating records');
$future=vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_trip_history_page_v1($pdo,array_replace($d,['expires_at'=>$base+32*86400]),[],$base+31*86400));
ppd_check($future['items']===[]&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_trip_history_v1')->fetchColumn()===0,'expired archives are removed from trip history');
ppd_check(count($ownerPage()['items'])===1,'the last completed trip can migrate from the legacy current-trip row');
vp3_phone_owner_v1($pdo,1,'revoke',['device_id'=>$id,'request_id'=>bin2hex(random_bytes(16)),'generation'=>(int)$d['generation']]);
ppd_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_trip_delays_v1')->fetchColumn()===0,'disconnect removes retained trip delays');
ppd_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_trip_eta_alerts_v1')->fetchColumn()===0,'disconnect removes retained ETA alert details');
ppd_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_owner_trips_v1')->fetchColumn()===0&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_owner_trip_events_v1')->fetchColumn()===0,'disconnect erases trip state and receipts');
ppd_check((int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_trip_history_v1')->fetchColumn()===0,'disconnect erases the archive');
echo 'PHONE_OWNER_TRIP_V1=PASS ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
