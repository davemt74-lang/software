<?php
declare(strict_types=1);
define('VP3_TASK_CONTROLS_FIXTURE_ONLY_V2',true);
require __DIR__.'/agent-task-controls-v1.php';
$root=sys_get_temp_dir().'/vp3-reminder-push-'.bin2hex(random_bytes(8));mkdir($root.'/private',0700,true);define('STONEFELLOW_ROOT',$root);file_put_contents($root.'/private/ai-key.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
register_shutdown_function(static function()use($root):void{unlink($root.'/private/ai-key.php');rmdir($root.'/private');rmdir($root);});
require_once dirname(__DIR__).'/includes/ai-settings.php';require_once dirname(__DIR__).'/includes/phone-tracking-v1.php';require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
$u=['id'=>1,'is_active'=>1];$p=['kind'=>'user_agent','owner_user_id'=>1,'agent_id'=>7];$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$epoch=$now->getTimestamp();$checks=0;
$pdo->exec("ALTER TABLE users ADD password_hash TEXT DEFAULT 'fixture';ALTER TABLE users ADD display_name TEXT DEFAULT 'Fixture Owner';CREATE TABLE user_agents(id INTEGER PRIMARY KEY,owner_user_id INTEGER,display_name TEXT,is_active INTEGER);INSERT INTO user_agents VALUES(7,1,'Agent',1),(8,1,'Other Agent',1),(9,2,'Other Owner Agent',1)");
vp3_phone_schema_v1($pdo);vp3_phone_agent_workspace_install_v1($pdo);
vp3_phone_push_configure_v1($pdo,['role'=>'admin'],true,$epoch);vp3_phone_push_delivery_configure_v1($pdo,['role'=>'admin'],['enabled'=>true,'subject'=>'mailto:fixture@example.com','revision'=>1],$epoch);
vp3_phone_push_delivery_heartbeat_v1($pdo,$epoch,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'ready']);
$phones=[];foreach([1,1,2] as $i=>$owner){$id=bin2hex(random_bytes(16));$token=vp3_phone_token_v1(random_bytes(32));
 $pdo->prepare("INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at) VALUES(?,?,?,?,?,'approved',1,'off',?,?,?)")->execute([$id,$owner,vp3_extension_hash_v2000($token),'Fixture','owner',$epoch,$epoch+86400,$epoch]);$d=vp3_phone_row_v1($pdo,$owner,$id);$cfg=vp3_phone_push_config_v1($pdo);
 $sub=['endpoint'=>'https://web.push.apple.com/reminder_fixture_'.$id,'expirationTime'=>null,'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
 vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_holder_v1($pdo,$d,'push_register',['device_id'=>$id,'subscription_revision'=>0,'confirmed'=>true,'key_id'=>hash('sha256',$cfg['public_key']),'subscription'=>$sub],$epoch));$phones[]=['d'=>$d,'token'=>$token];
}
[$a,$b,$foreign]=$phones;$grant=bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO vp3_phone_agent_enrollments_v1(owner_user_id,device_id,grant_id,credential_hash,owner_fingerprint,enabled,selected_agent_id,conversation_id,notifications_enabled,notifications_since_epoch,created_epoch,updated_epoch) VALUES(?,?,?,?,?,1,7,10,1,?,?,?)')->execute([1,$a['d']['id'],$grant,$a['d']['token_hash'],hash('sha256','1:fixture'),$epoch-10,$epoch,$epoch]);
$r=runControl(['action'=>'save','kind'=>'task','title'=>'Private push task','request_id'=>'push-reminder-task','schedule'=>['days'=>1,'timezone'=>'America/Phoenix']])['record'];
require_once dirname(__DIR__).'/includes/main-feed-push-schema-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-push-sources-v2.php';
vp3_main_push_install_v1($pdo);
$pdo->exec("INSERT INTO vp3_main_push_v1(installation,owner_user_id,session_hash,owner_hash,endpoint_hash,key_id,subscription_cipher,
    agent_id,conversation_id,cursor_id,updated_at) VALUES('fixture',1,'s','o','e','k','fixture',7,10,0,0)");
$before=$r['reminder'];runControl(['action'=>'delivery_test','kind'=>'task','id'=>$r['id'],'revision'=>$r['revision'],'request_id'=>'push-reminder-test']);
$events=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='task_reminder'")->fetchAll();ck(count($events)===1&&$events[0]['device_id']===$a['d']['id'],'only explicitly enrolled owner Agent phone receives reminder push');
$outbox=$events[0];$source=vp3_phone_push_delivery_event_source_v1($outbox);$ref=$source['id'];
require_once dirname(__DIR__).'/includes/agent-owner-decisions-v6.php';
$scope8=[1,7,10,str_repeat('a',32)];
$mid8=(int)vp3_task_daily_row_v2($pdo,'SELECT message_id FROM agent_reminder_delivery_events_v2 WHERE event_ref=?',[$ref])['message_id'];
$attempt8=static fn()=>vp3_owner_companion_v8($pdo,$scope8,$epoch+3);
$channel8=static fn()=>vp3_owner_channels_v6($pdo,$scope8,[$mid8],[],$attempt8())[$mid8];
ck($mid8>0&&$channel8()['phone_push']===['queued']&&$channel8()['bell']==='unread'&&$attempt8()['oldest_unsent']>=0,
    'A queued reminder has an exact Chat post and unread bell before any provider reply');
ck(vp3_phone_push_source_target_v1($pdo,$a['d'],$source,$epoch)===['tab'=>'reminder','reminder_ref'=>$ref],'source resolves fixed opaque reminder target');
ck(!vp3_phone_push_source_current_v1($pdo,$b['d'],$source,$epoch),'paired companion with owner label has no implicit grant');
ck(!vp3_phone_push_source_current_v1($pdo,$foreign['d'],$source,$epoch),'foreign owner cannot receive source');
ck(!str_contains(json_encode($outbox),'Private push task')&&!str_contains(json_encode($outbox),'web.push.apple.com'),'outbox contains no task text or endpoint');
$payload=null;$transport=static function($subscription,$vapid,$data,$options)use($pdo,&$payload){ck(!vp3_phone_transaction_active_v1($pdo),'transport executes after source locks release');$payload=json_decode($data,true,8,JSON_THROW_ON_ERROR);return ['state'=>'accepted','code'=>'provider_accepted','http_status'=>201,'retry_after'=>0,'dispatched'=>true];};
vp3_phone_push_delivery_run_v1($pdo,1,'vp3_phone_push_source_current_v1',$transport,$epoch);
ck(array_keys($payload)===['v','event_ref','receipt_token'],'device payload remains opaque and content-free');
$caption=vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_activity_preview_v1($pdo,$a['d'],['event_ref'=>$outbox['event_ref']],$epoch,'',true));
ck($caption['activity_preview']===['title'=>'Agent','body'=>'Agent sent a task reminder.'],'background reminders name the correct enrolled agent without revealing the private task');
$e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE event_ref=?',[$ref]);ck((int)$e['push_accepted_epoch']===$epoch&&!(int)$e['displayed_epoch'],'accepted push retained without inventing display');
ck($channel8()['phone_push']===['accepted']&&$attempt8()['events'][0]['display']==='unconfirmed',
    'The owner view distinguishes acceptance from a confirmed display');
vp3_phone_push_delivery_receipt_v1($pdo,['event_ref'=>$outbox['event_ref'],'receipt_token'=>$payload['receipt_token'],'kind'=>'displayed'],$epoch+1);
$e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE event_ref=?',[$ref]);ck((int)$e['displayed_epoch']===$epoch+1,'real device receipt persists display fact');
ck($channel8()['phone_push']===['observed']&&$attempt8()['events'][0]['display']==='displayed',
    'A matching device receipt confirms display independently of opening');
$opened=vp3_phone_push_delivery_resolve_v1($pdo,$a['d'],$outbox['event_ref'],$epoch+2,'vp3_phone_push_source_current_v1');$e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE event_ref=?',[$ref]);ck((int)$e['opened_epoch']===$epoch+2,'holder open persists verified opening');
ck($channel8()['phone_push']===['opened']&&$channel8()['bell']==='unread'&&!$channel8()['main_push'],
    'Opening the reminder on a phone does not mark the separate bell or browser receipt');
$pdo->beginTransaction();
try{
    $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=1')->execute([$e['notification_id']]);
    ck($channel8()['bell']==='read'&&$channel8()['phone_push']===['opened'],'Reading the linked bell does not change the phone state');
    $pdo->prepare('UPDATE agent_reminder_delivery_events_v2 SET dispatch_revision=dispatch_revision+1 WHERE event_ref=?')->execute([$ref]);
    ck(!$channel8()['phone_push'],'A superseded dispatch cannot certify a newer reminder revision');
}finally{$pdo->rollBack();}
try{runControl(['action'=>'delivery_retry','kind'=>'task','id'=>$r['id'],'revision'=>$r['revision'],'event_ref'=>$ref,'request_id'=>'cannot-retry-accepted']);throw new LogicException('Accepted retry allowed');}catch(RuntimeException $e){ck($e->getCode()===409,'accepted/displayed push cannot be blindly resent');}
$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=0 WHERE device_id=?')->execute([$a['d']['id']]);ck(!vp3_phone_push_source_current_v1($pdo,$a['d'],$source,$epoch+3),'notification opt-out revokes pending source');
ck($attempt8()['reason']==='notifications_off'&&!$channel8()['phone_push'],'Off explains an empty phone record without dropping the post');
$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=1,selected_agent_id=8,conversation_id=11 WHERE device_id=?')->execute([$a['d']['id']]);ck(!vp3_phone_push_source_current_v1($pdo,$a['d'],$source,$epoch+3),'Agent switch fences old reminder');
ck($attempt8()['reason']==='no_current_grant'&&!$channel8()['phone_push'],'Switching agents hides the prior reminder receipt');
$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET selected_agent_id=7,conversation_id=10,grant_id=? WHERE device_id=?')->execute([bin2hex(random_bytes(16)),$a['d']['id']]);ck(!vp3_phone_push_source_current_v1($pdo,$a['d'],$source,$epoch+3),'grant rotation fences old reminder');
ck($attempt8()['reason']==='no_matching_attempt'&&!$channel8()['phone_push'],'A new device grant cannot inherit old delivery evidence');
$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET grant_id=? WHERE device_id=?')->execute([$grant,$a['d']['id']]);$GLOBALS['denied']['brain:'.$r['id']]=true;ck(!vp3_phone_push_source_current_v1($pdo,$a['d'],$source,$epoch+3),'canonical source revocation fences final dispatch');unset($GLOBALS['denied']['brain:'.$r['id']]);
vp3_phone_push_delivery_prune_v1($pdo,$epoch+32*86400);ck((int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='task_reminder'")->fetchColumn()===0,'bounded housekeeping removes expired outbox receipt');
$e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE event_ref=?',[$ref]);ck((int)$e['push_accepted_epoch']===$epoch&&(int)$e['displayed_epoch']===$epoch+1&&(int)$e['opened_epoch']===$epoch+2,'durable history retains transport facts after pruning');
ck(runControl(['action'=>'read','kind'=>'task','id'=>$r['id']])['record']['reminder']===$before,'native push leaves canonical reminder schedule unchanged');
ck(!$pdo->query('SELECT 1 FROM vp3_main_pending_v2')->fetchColumn(),'a connected phone test does not trigger an owner alert');
$now=$now->modify('+2 days');
reminder_tick_v1($pdo,1,$now);
$pending=$pdo->query("SELECT * FROM vp3_main_pending_v2 WHERE installation='fixture'")->fetchAll();
ck(count($pending)===1&&$pending[0]['kind']==='reminder','one due task queues one owner event');
$scope=['owner_user_id'=>1];
$due=vp3_main_native_v2($pdo,$scope,$pending[0],$now->getTimestamp());
ck($due===['body'=>'Your reminder is due.','reminder'=>$pending[0]['source_ref']],'owner reminder resolves the opaque event without private task text');
$pdo->prepare('UPDATE agent_reminder_delivery_events_v2 SET acknowledged_epoch=? WHERE event_ref=?')->execute([$now->getTimestamp(),$due['reminder']]);
ck(!vp3_main_native_v2($pdo,$scope,$pending[0],$now->getTimestamp()),'acknowledged reminders cannot deliver a stale owner push');
echo "TASK_REMINDER_PUSH=PASS ($checks cases)\n";
