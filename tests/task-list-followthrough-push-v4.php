<?php
declare(strict_types=1);
require __DIR__.'/fixtures/task-followthrough-v4.php';
$root=sys_get_temp_dir().'/task-list-push-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);define('STONEFELLOW_ROOT',$root);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
register_shutdown_function(static function()use($root):void{unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);});
require_once dirname(__DIR__).'/includes/ai-settings.php';
$epoch=$now->getTimestamp();vp3_phone_push_configure_v1($pdo,['role'=>'admin'],true,$epoch);vp3_phone_push_delivery_configure_v1($pdo,['role'=>'admin'],['enabled'=>true,'subject'=>'mailto:fixture@example.com','revision'=>1],$epoch);
vp3_phone_push_delivery_heartbeat_v1($pdo,$epoch,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
$devices=[];foreach(['a','b','c'] as $letter){$d=vp3_phone_row_v1($pdo,$letter==='c'?2:1,str_repeat($letter,32));$cfg=vp3_phone_push_config_v1($pdo);$sub=['endpoint'=>'https://web.push.apple.com/list_fixture_'.$letter,'expirationTime'=>null,'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
    vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_holder_v1($pdo,$d,'push_register',['device_id'=>$d['id'],'subscription_revision'=>0,'confirmed'=>true,'key_id'=>hash('sha256',$cfg['public_key']),'subscription'=>$sub],$epoch));$devices[$letter]=$d;
}
function ftOpt(string $letter,array $l,bool $enabled):array{$v=ftRead($letter,$l);return ftPhone($letter,'task_list_preferences',['share_ref'=>$v['ref'],'share_revision'=>$v['share_revision'],'preference_revision'=>(int)$v['followthrough']['preferences']['revision'],'enabled'=>$enabled,'request_id'=>bin2hex(random_bytes(12))]);}
function ftOutbox():array{return $GLOBALS['pdo']->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='shared_list' ORDER BY created_epoch,event_ref")->fetchAll();}
function ftLastSource():array{$rows=ftOutbox();return vp3_phone_push_delivery_event_source_v1(end($rows));}
$l=ftMake('list','Private shared work');$task=ftMake('task','Do not put this title in push',['list_id'=>$l['id'],'notes'=>'Private recipe']);ftShare($l,['a'=>[true,false],'b'=>[true,true]]);ftSettings($l);
runControl(ftAssignInput($l,$task['id'],'a'));vp3_task_ft_tick_v4($pdo,$now);
ck(ftOutbox()===[],'a registered subscription and owner list alerts do not imply holder opt-in');
ftOpt('a',$l,true);vp3_task_ft_tick_v4($pdo,$now);ck(ftOutbox()===[],'opting in does not send old assignment events retroactively');
runControl(ftAssignInput($l,$task['id'],'a'));vp3_task_ft_tick_v4($pdo,$now);$events=ftOutbox();
ck(count($events)===1&&$events[0]['device_id']===$devices['a']['id'],'only the assigned, explicitly opted-in phone receives an assignment wake');
$event=$events[0];$source=vp3_phone_push_delivery_event_source_v1($event);$target=vp3_phone_push_source_target_v1($pdo,$devices['a'],$source,$epoch);
ck($target['tab']==='requests'&&$target['shared_list_ref']===ftRead('a',$l)['ref']&&$target['shared_task_id']===$task['id'],'push resolves into the exact shared list in Requests, without owner Agent enrollment');
ck(!vp3_phone_push_source_current_v1($pdo,$devices['b'],$source,$epoch)&&!vp3_phone_push_source_current_v1($pdo,$devices['c'],$source,$epoch),'other and foreign phones cannot resolve the event capability');
ck(!str_contains(json_encode($event),'Do not put this title')&&!str_contains(json_encode($event),'Private recipe')&&!str_contains(json_encode($event),'web.push.apple.com'),'outbox omits task title, notes and subscription endpoint');
$payload=null;$sent=0;$transport=static function($subscription,$vapid,$data,$options)use($pdo,&$payload,&$sent){ck(!vp3_phone_transaction_active_v1($pdo),'phone push transport runs after source locks release');$payload=json_decode($data,true,8,JSON_THROW_ON_ERROR);$sent++;return ['state'=>'accepted','code'=>'provider_accepted','http_status'=>201,'retry_after'=>0,'dispatched'=>true];};
vp3_phone_push_delivery_run_v1($pdo,1,'vp3_phone_push_source_current_v1',$transport,$epoch);
ck($sent===1&&array_keys($payload)===['v','event_ref','receipt_token'],'actual encrypted outbox path supplies an opaque device payload');
$caption=fn(bool $actionOnly)=>vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_activity_preview_v1($pdo,$devices['a'],['event_ref'=>$event['event_ref']],$epoch,'',$actionOnly))['activity_preview'];
ck($caption(true)['body']==='You were assigned a shared task.','the encrypted action describes the assignment without private titles');
ck(str_contains($caption(false)['body'],$task['title'])&&str_contains($caption(false)['body'],$l['title'])
    &&!str_contains($caption(false)['body'],'Private recipe'),'a live preview names the assigned task and list without exposing notes');
$e=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE event_ref=?',[$source['id']]);ck($e['notice_state']==='push_accepted','provider acceptance is recorded without inventing display');
vp3_phone_push_delivery_receipt_v1($pdo,['event_ref'=>$event['event_ref'],'receipt_token'=>$payload['receipt_token'],'kind'=>'displayed'],$epoch+1);
$e=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE event_ref=?',[$source['id']]);ck($e['notice_state']==='device_reported_display','device display is recorded only after its signed receipt');
vp3_phone_push_delivery_resolve_v1($pdo,$devices['a'],$event['event_ref'],$epoch+2,'vp3_phone_push_source_current_v1');
$e=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE event_ref=?',[$source['id']]);ck($e['notice_state']==='opened','current authenticated holder opening records a separate opening fact');
vp3_task_ft_tick_v4($pdo,$now);ck(count(ftOutbox())===1,'repeated scheduler tick cannot duplicate an assignment push');
ftOpt('a',$l,false);ftOpt('a',$l,true);ck(!vp3_phone_push_source_current_v1($pdo,$devices['a'],$source,$epoch+3),'opting out and back in during one clock second does not revive an old source');
runControl(ftAssignInput($l,$task['id'],'a'));vp3_task_ft_tick_v4($pdo,$now);$source=ftLastSource();
$GLOBALS['denied']['brain:'.$task['id']]=true;ck(!vp3_phone_push_source_current_v1($pdo,$devices['a'],$source,$epoch),'source policy loss fences final dispatch and deep-link resolution');unset($GLOBALS['denied']['brain:'.$task['id']]);
runControl(ftAssignInput($l,$task['id'],'b'));ck(!vp3_phone_push_source_current_v1($pdo,$devices['a'],$source,$epoch),'reassignment invalidates a previously queued notification');
ftOpt('b',$l,true);runControl(ftAssignInput($l,$task['id'],'b'));vp3_task_ft_tick_v4($pdo,$now);$source=ftLastSource();$b=ftRead('b',$l);ftPhone('b','task_list_reply',ftInput($b,$task['id'],['choice'=>'done']));
ck(!vp3_phone_push_source_current_v1($pdo,$devices['b'],$source,$epoch),'completion invalidates outstanding assignment alerts');
$open=ftFresh($task);runControl(['action'=>'status','kind'=>'task','id'=>$task['id'],'revision'=>$open['revision'],'status'=>'open','request_id'=>'push-reopen-for-quiet']);
$quiet=$now->setTimezone(new DateTimeZone('America/Phoenix'))->format('H:i');$end=$now->setTimezone(new DateTimeZone('America/Phoenix'))->modify('+1 hour')->format('H:i');ftSettings($l,['quiet_start'=>$quiet,'quiet_end'=>$end]);
runControl(ftAssignInput($l,$task['id'],'b'));$before=count(ftOutbox());vp3_task_ft_tick_v4($pdo,$now);ck(count(ftOutbox())===$before,'quiet hours defer new assignment wakes');
$now=$now->modify('+2 hours');vp3_task_ft_tick_v4($pdo,$now);ck(count(ftOutbox())===$before+1,'deferred assignment wake becomes eligible after quiet hours');
$source=ftLastSource();ftSettings($l,['alerts'=>false]);ftSettings($l,['alerts'=>true]);ck(!vp3_phone_push_source_current_v1($pdo,$devices['b'],$source,$now->getTimestamp()),'owner list opt-out and re-enable do not revive old notifications');
runControl(ftAssignInput($l,$task['id'],'b'));vp3_task_ft_tick_v4($pdo,$now);$source=ftLastSource();ftShare($l,['b'=>null]);
ck(!vp3_phone_push_source_current_v1($pdo,$devices['b'],$source,$now->getTimestamp()),'share revocation prevents queue dispatch and notification opening');
echo "TASK_LIST_FOLLOWTHROUGH_PUSH=PASS ($checks cases)\n";
