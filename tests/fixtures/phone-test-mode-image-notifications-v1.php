<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/phone-test-mode-notifications-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-tracking-chat-v1.php';
$posts=[];foreach($pdo->query('SELECT context_json FROM chat_messages')->fetchAll(PDO::FETCH_COLUMN) as $json){$c=json_decode($json,true);if(($c['source']??null)==='phone_test_mode'&&isset($c['phone_test_v1']))$posts[$c['phone_test_v1']['test_id']][$c['phone_test_v1']['kind']]=($posts[$c['phone_test_v1']['test_id']][$c['phone_test_v1']['kind']]??0)+1;}
image_test_check((bool)array_filter($posts,static fn(array $p):bool=>($p['call']??0)===1&&($p['request']??0)===1&&($p['image']??0)===1),'repeated worker ticks keep exactly one native Chat post per test step');
$auto=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'INTEGER PRIMARY KEY AUTOINCREMENT':'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
$pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_chat_turns_v1(assistant_message_id BIGINT PRIMARY KEY,user_message_id BIGINT NULL,owner_user_id BIGINT,agent_id BIGINT,conversation_id BIGINT,request_hash VARCHAR(64),query_hash VARCHAR(64),prompt TEXT,answer TEXT,map_link VARCHAR(32),map_device_id VARCHAR(32))");
if(!is_dir(STONEFELLOW_ROOT.'/private'))mkdir(STONEFELLOW_ROOT.'/private',0700,true);

vp3_phone_push_configure_v1($pdo,['id'=>1,'role'=>'admin'],true,$now);
vp3_phone_push_delivery_configure_v1($pdo,['id'=>1,'role'=>'admin'],['enabled'=>true,'subject'=>'mailto:fixture@example.test','revision'=>1],$now);
$device=vp3_phone_row_v1($pdo,1,$selected['device_id']);$pushConfig=vp3_phone_push_config_v1($pdo);
$subscription=['endpoint'=>'https://web.push.apple.com/Qtest_mode_fixture_'.bin2hex(random_bytes(16)),'expirationTime'=>null,
    'keys'=>['p256dh'=>vp3_phone_push_keypair_v1()['public_key'],'auth'=>vp3_phone_push_b64_v1(random_bytes(16))]];
vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_push_holder_v1($pdo,$device,'push_register',[
    'device_id'=>$device['id'],'subscription_revision'=>0,'confirmed'=>true,'key_id'=>hash('sha256',$pushConfig['public_key']),'subscription'=>$subscription],$now));
$pdo->prepare('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=1,notifications_enabled=1,notifications_since_epoch=?,revision=revision+1 WHERE device_id=?')->execute([$now-1,$device['id']]);
$unrelated=vp3_phone_push_delivery_enqueue_v1($pdo,$device,['type'=>'test','id'=>bin2hex(random_bytes(16)),'revision'=>1,'expires_epoch'=>$now+600],$now,'vp3_phone_push_source_current_v1');
$pdo->exec('DELETE FROM vp3_phone_test_runs_v1');$input['request_id']=bin2hex(random_bytes(16));$input['request']=true;$input['conversation_id']=11;
$id=vp3_phone_test_arm_v1($pdo,$u,$input,$now)['test_id'];vp3_phone_test_tick_v1($pdo,$now+30,$adapters);
$row=vp3_phone_test_row_v1($pdo,1,$id);$r=json_decode($row['result_json'],true);$generation=vp3_image_row_v1($pdo,$u,$r['generation_id']);vp3_image_tick_v1($pdo,$u,$generation,'image_test_transport');
vp3_phone_test_tick_v1($pdo,$now+31,$adapters);$row=vp3_phone_test_row_v1($pdo,1,$id);$r=json_decode($row['result_json'],true);
image_test_check(json_decode($row['config_json'],true)['conversation_id']===11,'armed test retains its explicitly selected private conversation');
image_test_check($r['image_notification']==='queued'&&is_string($r['image_notification_event_ref']),'enabled Inbox notification creates a durable image event');
$sent=[];$sender=static function(array $sub,array $vapid,string $payload,array $options)use(&$sent):array{
    $sent[]=json_decode($payload,true)['event_ref'];return ['state'=>'accepted','code'=>'provider_accepted','http_status'=>201,'retry_after'=>0,'dispatched'=>true];
};
vp3_phone_test_notifications_tick_v1($pdo,$now+32,$sender);vp3_phone_test_notifications_tick_v1($pdo,$now+33,$sender);
image_test_check(count($sent)===2&&!in_array($unrelated['event_ref'],$sent,true),'test runner sends its request/image once and never drains an unrelated notification');
image_test_check(vp3_phone_push_delivery_event_v1($pdo,$unrelated['event_ref'])['state']==='queued','unrelated queued work remains untouched');
$projected=vp3_phone_test_view_v1($pdo,vp3_phone_test_row_v1($pdo,1,$id),$now+33);
image_test_check($projected['result']['image_notification']==='provider_accepted'&&$projected['result']['request_notification']==='provider_accepted','report distinguishes push acceptance from Inbox storage and handset display');
image_test_check(!isset($projected['result']['image_displayed_epoch']),'push acceptance does not invent a device display receipt');
$profile=vp3_phone_communication_row_v1($pdo,$device);$args=['device_id'=>$device['id'],'generation'=>(int)$device['generation'],
    'profile_id'=>$profile['profile_id'],'profile_revision'=>(int)$profile['revision'],'exchange_id'=>$id,'version'=>1];
vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_information_action_v1($pdo,$device,'information_accept',$args,$now+34,true));
$args['version']=2;$args['response']='Yes, I received the image. <private reply>';
vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_information_action_v1($pdo,$device,'information_reply',$args,$now+35,true));
image_test_check(vp3_phone_information_announcements_v1($pdo,1,7,12,false)===[],'test response cannot be consumed by another private conversation');
$updates=vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_information_announcements_v1($pdo,1,7,11,true));
image_test_check(count($updates)===1&&str_contains($updates[0]['speech'],$args['response']),'completed companion reply supplies the actual message for the Agent announcement');
$mid=(int)$updates[0]['message_id'];$raw=$pdo->query('SELECT * FROM chat_messages WHERE id='.$mid)->fetch();
image_test_check(!str_contains($raw['message'],$args['response']),'shared history/index marker remains content-free');
$preview=vp3_phone_information_chat_message_v1($pdo,1,7,11,$mid);
image_test_check($preview['message']===$args['response']&&$preview['device_id']===$device['id'],'private activity bridge rehydrates the exact device response');
$post=$pdo->query('SELECT context_json FROM chat_messages WHERE id='.(int)$r['chat_image_message_id'])->fetchColumn();$context=json_decode($post,true);
image_test_check($context['canvas_media']['generation_ids']===[$generation['generation_id']],'native Chat image post uses the exact saved generation preview');
$pdo->prepare("UPDATE vp3_phone_devices_v1 SET device_status='revoked' WHERE id=?")->execute([$device['id']]);
image_test_check(vp3_phone_information_chat_message_v1($pdo,1,7,11,$mid)===null,'revoked companion cannot leave a readable private reply preview');
