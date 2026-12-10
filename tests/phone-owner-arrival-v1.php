<?php
declare(strict_types=1);

// Accepted GPS fixtures and an explicit detector/transport clock. No real push.
$root=sys_get_temp_dir().'/vp3-owner-arrival-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);define('STONEFELLOW_ROOT',$root);
$key=random_bytes(32);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode($key),true).';');
register_shutdown_function(static function()use($root):void{unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);});
require_once __DIR__.'/phone-push-delivery-fixture-v1.php';
$dsn=(string)getenv('VP3_TEST_MYSQL_DSN');
if($dsn!==''){$dsn=preg_replace('/;dbname=[^;]*/','',$dsn);$server=ppd_connect($dsn);$database='vp3_owner_arrival_'.bin2hex(random_bytes(6));$server->exec('CREATE DATABASE '.$database);register_shutdown_function(static fn()=>$server->exec('DROP DATABASE IF EXISTS '.$database));$dsn.=';dbname='.$database;}
$GLOBALS['ppd_db']=$pdo=ppd_connect($dsn?:'sqlite::memory:');
ppd_schema($pdo);vp3_phone_push_delivery_install_v1($pdo);vp3_phone_owner_location_install_v1($pdo);
ppd_check(vp3_phone_owner_arrival_ready_v1($pdo),'explicit arrival upgrade is repeatable');
$base=time();
vp3_phone_push_configure_v1($pdo,['role'=>'admin'],true,$base,$key);
vp3_phone_push_delivery_configure_v1($pdo,['role'=>'admin'],['enabled'=>true,'revision'=>1,'subject'=>'ops@example.test'],$base,$key);
vp3_phone_push_delivery_heartbeat_v1($pdo,$base,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
$a=ppd_make($pdo,1,'Arrival receiver');$b=ppd_make($pdo,1,'Other phone');$c=ppd_make($pdo,2,'Other owner');ppd_subscribe($pdo,$a,$base,$key);
$id=$a['device']['id'];
// Model the holder's already accepted, accurate sharing session.
$base=time();
vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_devices_v1 SET allow_location=1,location_state='live',latitude=33.45,longitude=-112.07,accuracy=8,fix_at=?,started_at=?,first_fix_at=? WHERE id=?",[$base,$base,$base,$id]);
$d=ppd_row($pdo,$a);
$start=fn(float $latitude=33.454)=>vp3_phone_owner_location_action_v1($pdo,1,'push_location',['request_id'=>bin2hex(random_bytes(16)),'device_id'=>$id,'generation'=>(int)ppd_row($pdo,$a)['generation'],'latitude'=>$latitude,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>time()]);
$share=$start()['owner_location']['point']['share_ref'];$pdo->exec('DELETE FROM vp3_phone_push_outbox_v1');
$count=fn()=>(int)$pdo->query('SELECT COUNT(*) FROM vp3_phone_owner_arrival_events_v1')->fetchColumn();
$queued=fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_arrival'")->fetchColumn();
$near=$start(33.4501);ppd_check($count()===0&&$near['owner_location']['arrival']['state']==='already_nearby','pushing a location while already together is not a new arrival');
$share=$start()['owner_location']['point']['share_ref'];$pdo->exec('DELETE FROM vp3_phone_push_outbox_v1');
// Measure each simulated GPS tick from the accepted outside fix. Database setup
// and pairing can take longer than the first five-second interval on MySQL.
$base=(int)vp3_phone_owner_location_row_v1($pdo,$d)['fix_at'];
$read=static function(float $latitude,int $tick,array $phone=[],array $owner=[])use($pdo,$a,$base):void{
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$a,$base,$latitude,$tick,$phone,$owner):array{
        vp3_phone_account_v1($pdo,1,true);$d=vp3_phone_row_v1($pdo,1,$a['device']['id']);$now=$base+$tick;
        $d=array_replace($d,['latitude'=>33.45,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>$now],$phone);vp3_phone_save_row_v1($pdo,$d);
        $o=array_replace(vp3_phone_owner_location_row_v1($pdo,$d),['latitude'=>$latitude,'longitude'=>-112.07,'accuracy'=>8,'fix_at'=>$now,'updated_epoch'=>$now,'expires_epoch'=>$now+300,'state'=>'active'],$owner);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_locations_v1 SET state=?,latitude=?,longitude=?,accuracy=?,fix_at=?,updated_epoch=?,expires_epoch=? WHERE owner_user_id=? AND device_id=?',[$o['state'],$o['latitude'],$o['longitude'],$o['accuracy'],$o['fix_at'],$o['updated_epoch'],$o['expires_epoch'],1,$d['id']]);
        vp3_phone_owner_arrival_observe_v1($pdo,$d,$o,$now);
        return [];
    });
};
ppd_check(vp3_phone_owner_arrival_state_v1($pdo,$d)['zone_state']==='outside','pushing from outside primes this selected phone only');
$read(33.4501,5);ppd_check($count()===0,'a single near reading cannot announce arrival');
$read(33.4501,10);ppd_check($count()===0,'arrival dwell has not completed after five seconds');
$read(33.4501,15);ppd_check($count()===1&&$queued()===1,'owner movement plus ten seconds of accurate proximity commits one arrival and alert');
$read(33.4501,15);$read(33.4502,20);ppd_check($count()===1&&$queued()===1,'duplicate readings and remaining nearby cannot repeat an alert');
$read(33.4501,25,['fix_at'=>$base-40]);ppd_check(vp3_phone_owner_arrival_state_v1($pdo,$d)===null,'stale receiver GPS clears unconfirmed observation');
$read(33.4501,30);ppd_check($count()===1,'resuming while already nearby cannot fabricate a new arrival');
$read(33.454,35);$read(33.4501,40);$read(33.4501,45);$read(33.4501,50);
ppd_check($count()===2&&$queued()===2,'leaving the outer radius rearms a later genuine owner arrival');
$read(33.454,55);$read(33.4501,60);$read(33.4501,65,[],['accuracy'=>150]);$read(33.4501,70);
ppd_check($count()===2,'an inaccurate owner sample cancels a pending arrival');
$read(33.454,75);$read(33.4501,80,['accuracy'=>150]);$read(33.4501,85);
ppd_check($count()===2,'an inaccurate recipient location cannot trigger an arrival');
$read(33.454,90);$read(33.4501,95,['fix_at'=>$base+64]);$read(33.4501,100);
ppd_check($count()===2,'receiver readings older than thirty seconds cannot bridge an arrival');
$read(33.454,105);$read(33.4501,110,[],['fix_at'=>$base+75]);$read(33.4501,115);
ppd_check($count()===2,'stale owner readings cannot bridge an arrival');
$read(33.454,120);$read(33.4501,125);$read(33.4512,130);$read(33.4501,135);$read(33.4501,140);
ppd_check($count()===2,'uncertain readings between the radii restart proximity confirmation');
$read(33.4501,145);ppd_check($count()===3,'fresh uninterrupted proximity confirms the next visit');
$read(33.4501,190);ppd_check($count()===3,'a long observation gap cannot manufacture a resumed arrival');
$before=$queued();vp3_phone_device_v1($pdo,$a['token'],'status',[]);vp3_phone_owner_v1($pdo,1,'state',[]);
ppd_check($queued()===$before,'ordinary phone and owner polls never generate arrival alerts');
$share=$start()['owner_location']['point']['share_ref'];
$read(33.45,200,['latitude'=>33.454]);$read(33.45,205,['latitude'=>33.4501]);$read(33.45,210,['latitude'=>33.4501]);$read(33.45,215,['latitude'=>33.4501]);
ppd_check($count()===3,'the phone holder approaching a stationary owner is not an owner arrival');
$read(33.454,220);$read(33.4501,225);$read(33.4501,230);$read(33.4501,235);
ppd_check($count()===4,'a later owner trip to the phone location produces its own receipt');
$d=ppd_row($pdo,$a);$events=$pdo->query('SELECT * FROM vp3_phone_owner_arrival_events_v1 ORDER BY arrived_epoch DESC')->fetchAll(PDO::FETCH_ASSOC);$receipt=$events[0];
$event=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_arrival' AND source_id=?",[$receipt['arrival_ref']])->fetch(PDO::FETCH_ASSOC);$source=vp3_phone_push_delivery_event_source_v1($event);$clock=$base+240;
ppd_check(vp3_phone_push_source_target_v1($pdo,$d,$source,$clock)===['tab'=>'location'],'arrival notification opens the Location map');
foreach([
    'another phone'=>ppd_row($pdo,$b),'another account'=>ppd_row($pdo,$c),
    'rotated installation'=>array_replace($d,['token_hash'=>str_repeat('f',64)]),
    'new sharing generation'=>array_replace($d,['generation'=>(int)$d['generation']+1]),
    'withdrawn GPS permission'=>array_replace($d,['allow_location'=>0]),
    'stopped holder sharing'=>array_replace($d,['location_state'=>'off']),
    'revoked device'=>array_replace($d,['device_status'=>'revoked'])
] as $label=>$invalid)ppd_check(!vp3_phone_owner_arrival_source_v1($pdo,$invalid,$source,$clock),$label.' cannot resolve this arrival');
ppd_check(!vp3_phone_owner_arrival_source_v1($pdo,$d,$source,$base+900),'expired receipt cannot resolve');
ppd_check(!vp3_phone_owner_arrival_source_v1($pdo,$d,array_replace($source,['expires_epoch'=>$source['expires_epoch']+1]),$clock),'notification cannot extend the canonical receipt lifetime');
ppd_check(!str_contains(json_encode($event),'latitude')&&!str_contains(json_encode($receipt),'latitude'),'arrival outbox and receipts contain no GPS coordinates');
$sent=[];
vp3_phone_push_delivery_run_v1($pdo,10,'vp3_phone_push_source_current_v1',static function(array $sub,array $vapid,string $payload)use(&$sent):array{$sent[]=json_decode($payload,true);return ppd_accepted();},$clock,$key,static fn()=>$clock);
ppd_check(count($sent)>=4&&array_reduce($sent,static fn($ok,$p)=>$ok&&array_keys($p)===['v','event_ref','receipt_token'],true),'arrival sends through the existing opaque notification transport');
$opened=vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_push_delivery_holder_v1($pdo,$d,'push_resolve',['device_id'=>$id,'event_ref'=>$event['event_ref']],$clock,$key));
ppd_check($opened['target']===['tab'=>'location']&&$opened['opened_epoch']===$clock,'authenticated arrival tap records its real opened outcome');
$history=vp3_phone_notification_history_v1($pdo,$d,$clock,true);
ppd_check(count(array_filter($history['items'],static fn($r)=>$r['kind']==='owner_arrival'&&$r['stage']==='opened'))===1,'the common notification history identifies the opened arrival');
vp3_phone_owner_location_action_v1($pdo,1,'owner_location_stop',['device_id'=>$id,'share_ref'=>$share,'request_id'=>bin2hex(random_bytes(16))]);
ppd_check(vp3_phone_owner_arrival_state_v1($pdo,$d)===null&&vp3_phone_owner_arrival_source_v1($pdo,$d,$source,$clock),'closing the sender page clears tracking but preserves delivery of a confirmed arrival');
vp3_phone_device_v1($pdo,$a['token'],'stop',['device_id'=>$id,'generation'=>(int)$d['generation']]);$d=ppd_row($pdo,$a);
ppd_check($count()===0&&!vp3_phone_owner_arrival_source_v1($pdo,$d,$source,$clock),'holder Stop immediately erases arrival receipts and invalidates old alerts');
$pdo->exec('DROP TABLE vp3_phone_owner_arrival_state_v1');
ppd_check(!vp3_phone_owner_arrival_ready_v1($pdo),'partial arrival migration fails readiness');
ppd_check(vp3_phone_owner_location_view_v1($pdo,$d,$clock)['arrival']['ready']===false,'map remains readable while arrival migration is missing');
vp3_phone_owner_location_install_v1($pdo);
ppd_check(vp3_phone_owner_arrival_ready_v1($pdo),'explicit upgrade repairs the missing arrival table');
echo 'PHONE_OWNER_ARRIVAL_V1=PASS ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
