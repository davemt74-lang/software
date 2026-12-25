<?php
declare(strict_types=1);

// Reproduce a phone whose management role is Owner but whose separately
// approved Inbox points at the named agent with no remaining private Chat.
$pdo->exec("UPDATE chat_conversations SET user_agent_id=8 WHERE user_id=1 AND user_agent_id=7");
// The parent simulates a future scan. Resume at real worker time for HTTP actions.
$pdo->exec("UPDATE vp3_phone_push_delivery_config_v1 SET worker_epoch=0");
vp3_phone_push_delivery_heartbeat_v1($pdo,time(),["runtime"=>PHP_VERSION,"transport_ready"=>true,"code"=>"ready"]);
$status=static fn()=>vp3_main_push_control_v1($pdo,$owner,['action'=>'status'],time());
$control=static fn(string $action,array $card,array $extra=[])=>vp3_main_push_control_v1($pdo,$owner,
    ['action'=>'phone_'.$action,'phone'=>$card['ref'],'version'=>$card['version']]+$extra,time(),false);
pas_check($status()['owner_phones']===[],'A guest is not an owner alert destination.');
$changeRole=static function(string $role)use($pdo,$device){
    $c=vp3_phone_dashboard_control_v1($pdo,$device);
    $c['policy']['role']=$role;
    vp3_phone_dashboard_save_v1($pdo,$device,$c);
};
$changeRole('owner');
$before=vp3_phone_agent_device_owner_view_v1($pdo,$device);
pas_check($before['approval_reason']==='no_private_chat','The old Inbox warning is reproducible.');
$off=$status()['owner_phones'][0];
pas_check($off['reason']==='off'&&!$off['enabled'],'The role alone grants no delivery.');
pas_reject(403,fn()=>$control('enable',array_replace($off,['ref'=>str_repeat('0',32)])),'Reject a foreign or replaced destination.');
$on=$control('enable',$off)['owner_phones'][0];
$routes=$status()['routes'];
pas_check(!$routes['wrong_agent']&&$routes['owner_phones']===1&&$routes['registered']===1&&$routes['companions']['phones']===0,
    'The owner card never reports an unrelated Inbox mismatch.');
pas_reject(409,fn()=>$control('enable',$off),'Reject stale control revision.');
pas_check($on['enabled']&&$on['agent']==='Longfellow'&&$before===vp3_phone_agent_device_owner_view_v1($pdo,$device),
    'Turn on grants only Main Feed alerts, leaving the old Inbox intact.');
$test=['request_id'=>bin2hex(random_bytes(16))];
$pdo->exec("UPDATE vp3_phone_push_delivery_config_v1 SET worker_epoch=worker_epoch-544");
$stale=$status();
pas_check($stale['state']==='worker_unavailable'&&$stale['test_available']&&$stale['push_debug']['heartbeat']==='stale'
    &&$stale['push_debug']['fresh_for']===180,'Stale check-in remains visible while a signed-in owner can queue a test.');
$other=new PDO(preg_replace('/;dbname=[^;]+/','',$dsn).';dbname='.$pdo->query('SELECT DATABASE()')->fetchColumn(),$login,$password,$options);
$other->beginTransaction();
try{
    $other->query('SELECT id FROM users WHERE id=1 FOR UPDATE')->fetchColumn();
    $other->query('SELECT id FROM vp3_phone_push_config_v1 WHERE id=1 FOR UPDATE')->fetchColumn();
    $queued=$control('test',$on,$test)['owner_phones'][0];
}finally{$other->rollBack();}
$other->beginTransaction();
try{
    $other->query('SELECT id FROM vp3_phone_devices_v1 WHERE owner_user_id=1 FOR UPDATE')->fetchColumn();
    try{
        $control('test',$on,$test);
        throw new RuntimeException('The destination lock was bypassed.');
    }catch(PDOException $error){
        pas_check(vp3_notification_issue_v1($error)==='lock_timeout'&&!$pdo->inTransaction(),
            'Contention on the actual phone rolls back and reports a typed timeout.');
    }
}finally{$other->rollBack();}
unset($other);
$snapshot=$status();
pas_check($snapshot['queue']['queued']['count']>=1&&$snapshot['owner_phones'][0]['history']['test']['stage']==='queued'
    &&!str_contains(json_encode($snapshot['owner_phones'][0]['history']),$test['request_id']),'A pending test is visible without its request id.');
pas_check($queued['test']['stage']==='queued'&&$control('test',$on,$test)['owner_phones'][0]['test']['trace']===$queued['test']['trace']
    &&(int)$pdo->query("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE source_type='test' AND source_grant_id IS NOT NULL")->fetchColumn()===1,
    'A repeated test request is idempotent.');
$mainCount=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM vp3_main_push_v1 WHERE test_pending=1")->fetchColumn();
pas_check(!$mainCount(),'Phone Send test cannot queue a browser test.');
$sent=[];
$sender=static function(array $wire)use(&$sent,$mainSub,$subscription):array{
    $sent[]=$wire['endpoint']===$mainSub['endpoint']?'main':($wire['endpoint']===$subscription['endpoint']?'phone':'unexpected');
    return vp3_phone_push_transport_result_v1('accepted','provider_accepted',201,0,true);
};
$drain=static function()use($pdo,$sender):void{
    for($i=0;$i<3;$i++)vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
};
$sessionBefore=$_SESSION;
if($argv[1]==='owner-pwa-closed')unset($_SESSION);
$drain();
pas_check($sent===['phone'],'Only the selected PWA receives Send test.');
$_SESSION=$sessionBefore;
$observed=$status();$record=$observed['owner_phones'][0]['history']['test'];
pas_check($observed['owner_phones'][0]['test']['stage']==='accepted'&&$record['stage']==='accepted'&&$record['http']===201
    &&$record['attempts']===1&&$record['accepted']>0&&!isset($record['shown'],$record['opened'])
    &&$observed['push_debug']['heartbeat']==='stale','Provider acceptance is separate from display, opening and the scheduled heartbeat.');
vp3_phone_push_delivery_heartbeat_v1($pdo,time(),["runtime"=>PHP_VERSION,"transport_ready"=>true,"code"=>"ready"]);
$pdo->exec('UPDATE vp3_phone_agent_enrollments_v1 SET enabled=0,notifications_enabled=0 WHERE owner_user_id=1');
if($argv[1]==='owner-pwa-closed')unset($_SESSION);
$sent=[];
$current=$post(14,time());
$foreign=$post(11,time());
pas_check(vp3_owner_pwa_handles_v1($pdo,$device,'agent_post',$current)
    &&!vp3_owner_pwa_handles_v1($pdo,$device,'agent_post',$foreign),'Only the actual Main Feed agent may claim a phone alert.');
$drain();sort($sent);
pas_check($sent===['main','phone'],'One Main Feed alert per endpoint with Inbox off, no cross-agent delivery.');
pas_check(!(int)$pdo->query("SELECT COUNT(*) FROM vp3_alert_targets_v4 WHERE channel='owner' AND next_epoch>0")->fetchColumn(),
    'Dispatched owner targets release their worker slots.');
$pdo->exec("DELETE FROM vp3_main_push_v1 WHERE owner_user_id=1");
$sent=[];
$arrival=['message_id'=>'owner_pwa','from'=>'inbox@example.test','subject'=>'Receipt confirmed','category'=>'new','important'=>false,'reply'=>false];
agent_commerce_atomic_pa2($pdo,static function()use($pdo,$policy,$arrival,$mailbox):void{
    $report=['at'=>gmdate('Y-m-d H:i:s'),'total'=>1,'arrival_list'=>true,'items'=>[agent_connection_gmail_inbox_saved_item_v1($arrival)]];
    agent_connection_gmail_inbox_batch_save_v1($pdo,$policy,json_encode($report,JSON_THROW_ON_ERROR));
    $destination=agent_connection_gmail_inbox_arrival_destination_v1($pdo,$mailbox);
    agent_connection_gmail_inbox_update_post_v1($pdo,$mailbox,$destination['agent_id'],$destination['conversation_id']);
});
$drain();
pas_check($sent===['phone'],'Gmail reaches the owner PWA without any browser or Inbox subscription.');
$event=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_feed' ORDER BY CAST(SUBSTRING(source_id,12) AS UNSIGNED) DESC LIMIT 1")->fetch();
$source=vp3_phone_push_delivery_event_source_v1($event);
$caption=vp3_owner_pwa_caption_v1($pdo,$device,$source,time(),false);
pas_check(vp3_phone_transaction_v1($pdo,fn()=>vp3_phone_push_activity_preview_v1($pdo,$device,
    ['event_ref'=>$event['event_ref']],time(),'',true))['activity_preview']===$caption,
    'Background PWA caption matches the validated action without a signed-in Chat session.');
pas_check($caption['title']==='Longfellow'&&str_contains($caption['body'],'Gmail'),'Configured name and Gmail action on the lock screen.');
$proof=vp3_phone_push_b64_v1(hash_hmac('sha256','vp3-phone-action-preview-v1:'.$event['event_ref'],
    vp3_phone_push_decode_v1($subscription['keys']['auth'],16),true));
$wake=static fn()=>vp3_phone_push_background_action_v1($pdo,['event_ref'=>$event['event_ref'],'proof'=>$proof],time());
$detail=$wake()['activity_preview'];
pas_check($detail===vp3_owner_pwa_caption_v1($pdo,$device,$source,time(),true)&&$detail['title']==='Longfellow'
    &&str_contains($detail['body'],'inbox@example.test — Receipt confirmed')&&!str_contains($caption['body'],'inbox@example.test'),
    'An owner grant with previews can recover the live Gmail details using only its bound subscription.');
$changeMode=$pdo->prepare('UPDATE vp3_phone_devices_v1 SET lock_screen_mode=?,lock_screen_binding=token_hash WHERE id=?');
try{
    $changeMode->execute(['action',$device['id']]);
    pas_check($wake()['activity_preview']===$caption,'Switching to action only removes the excerpt from a pending wake.');
    $changeMode->execute(['private',$device['id']]);
    $hidden=$wake();
    pas_check(!isset($hidden['activity_preview'])&&$hidden['preview_result']==='private','Private mode withholds the entire caption.');
}finally{
    $pdo->prepare('UPDATE vp3_phone_devices_v1 SET lock_screen_mode=?,lock_screen_binding=? WHERE id=?')
        ->execute([$device['lock_screen_mode'],$device['lock_screen_binding'],$device['id']]);
}
pas_check(vp3_phone_push_source_target_v1($pdo,$device,$source,time(),true)===['tab'=>'main_feed'],'Tap opens authenticated Chat without conferring an owner session.');
$_SESSION=$sessionBefore;
$history=$status()['owner_phones'][0]['history'];
pas_check(in_array('gmail_arrival',array_column($history['activity'],'kind'),true)
    &&!str_contains(json_encode($history),'inbox@example.test')&&!str_contains(json_encode($history),'Receipt confirmed'),
    'Recent owner history recognizes an actual Gmail arrival without sender, subject or message.');
$grant(0,$named['revision']);
// Test actual overlap after the Inbox consent boundary, not a same-second skip.
$since=(int)$pdo->query('SELECT notifications_since_epoch FROM vp3_phone_agent_enrollments_v1 WHERE owner_user_id=1')->fetchColumn();
pas_check($since<=time(),'The new Inbox approval is effective.');
while(time()<=$since)usleep(20000);
$sent=[];
$matching=$post(14,time());
vp3_phone_agent_workspace_sweep_v1($pdo,time(),3);
$drain();
pas_check($sent===['phone'],'Matching Inbox and owner routes share one physical phone dispatch.');
// A batch larger than the 12-target page must progress without starving later work.
$sent=[];
for($i=0;$i<18;$i++)$post(14,time());
vp3_phone_agent_workspace_sweep_v1($pdo,time(),3);
for($i=0;$i<4;$i++)$drain();
pas_check(count($sent)===18&&array_unique($sent)===['phone']&&
    !$pdo->query("SELECT 1 FROM vp3_alert_targets_v4 WHERE channel='owner' AND next_epoch>0 LIMIT 1")->fetchColumn(),
    'All 18 additional posts dispatched once across multiple pages and Inbox sweeps.');
$sent=[];$post(14,time());
vp3_alert_resume_v4($pdo,time());
$disabled=$control('disable',$on)['owner_phones'][0];
$drain();
pas_check(!$disabled['enabled']&&!$sent&&!vp3_phone_push_source_current_v1($pdo,$device,$source,time()),'Off cancels queued delivery and old taps.');
$post(14,time());
vp3_phone_agent_workspace_sweep_v1($pdo,time(),3);
$drain();
pas_check(!$sent,'The companion sweep cannot send a second copy around the owner Off switch.');
$on=$control('enable',$disabled)['owner_phones'][0];
vp3_phone_notification_choice_v1($pdo,$device,false);
$phoneOff=$status()['owner_phones'][0];
pas_check(!$phoneOff['enabled']&&$phoneOff['reason']==='phone_off','The owner cannot override a phone notification opt-out.');
pas_reject(409,fn()=>$control('enable',$phoneOff),'Phone opt-out cannot be overridden from Chat.');
$post(14,time());
$drain();
pas_check(!$sent,'No activity sent with phone notifications off.');
vp3_phone_notification_choice_v1($pdo,$device,true);
$post(14,time());
$changeRole('family');
$drain();
pas_check(!$sent&&!$status()['owner_phones'],'Role loss blocks a pending owner alert.');
echo "PASS $argv[1] · signed owner controls, independent phone PWA, simulated provider\n";
