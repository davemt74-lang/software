<?php
declare(strict_types=1);
// Continue the isolated Profile fixture with its freshly re-enabled owner grant.
// The transport is local. Display and open use the real receipt and holder APIs.
require __DIR__.'/profile-main-feed-alert-v1.php';
require_once dirname(__DIR__).'/includes/profile-attention-pa4b.php';
require_once dirname(__DIR__).'/includes/ddd-profile-delivery-v1.php';
$checks=0;
vp3_profile_attention_ensure_schema_pa4b($pdo);
$report=static function(int $uid=1,int $aid=7,int $cid=11)use($pdo):array{
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    if($sqlite)$pdo->exec('PRAGMA query_only=ON');
    try{return vp3_ddd_profile_delivery_v1($pdo,$uid,$aid,$cid,time()+5);}
    finally{if($sqlite)$pdo->exec('PRAGMA query_only=OFF');}
};
$lookup=static function(array $result,int $mid):array{
    $index=array_column($result['events'],null,'message_id');
    pa3_check(isset($index[$mid]),'Report finds the exact private Chat card '.$mid);
    return $index[$mid];
};
$card=static fn()=>vp3_owner_pwa_cards_v1($pdo,$owner,$feed,$key,time()+5,true)[0];
$latest=static fn()=>(int)$pdo->query("SELECT MAX(id) FROM chat_messages WHERE conversation_id=11 AND role='assistant'")->fetchColumn();
$profile=profile_by_username($pdo,'fixture-owner');
$availability('available');
$guest=$anonymous('2');
profile_runtime_record_view($pdo,$profile,current_user());
$arrival=$latest();
if($closed)unset($_SESSION);else pa3_login(1);
$result=$report();
$entry=$lookup($result,$arrival);
pa3_check($result['status']==='ready'&&$result['enabled']===1&&$result['browsers']===0,'The report can run read-only for the current owner phone.');
pa3_check($entry['kind']==='profile_visit'&&$entry['posted']>0&&$entry['recorded']>0
    &&$entry['block']===''&&array_column($entry['routes'],'stage')===['queued'],'Recorded visit, saved announcement and waiting alert are distinct facts.');
pa3_check($lookup($result,(int)$failed['chat_message_id'])['block']==='enqueue_failed','The earlier failed enqueue has its own diagnostic, independent of this visit.');
$summary=$card();
pa3_check($summary['activity']['kind']==='profile_visit'&&$summary['activity']['stage']==='queued'
    &&$summary['history']['activity'][0]['kind']==='profile_visit','The owner summary and history label the visit before dispatch.');
$drain();
$accepted=$lookup($report(),$arrival)['routes'][0];
pa3_check($accepted['channel']==='owner'&&$accepted['stage']==='accepted'&&$accepted['queued']>0&&$accepted['attempt']>0
    &&$accepted['accepted']>0&&!isset($accepted['shown'])&&!isset($accepted['opened']),'Provider acceptance cannot stand in for display or tap.');
$read=$pdo->prepare("SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=1 AND device_id=? AND source_type='owner_feed' AND source_id=?");
$read->execute([$d['id'],'agent_post:'.$arrival]);
$event=$read->fetch(PDO::FETCH_ASSOC);
$read->closeCursor();
$token=vp3_phone_push_delivery_receipt_token_v1($event,ai_master_key());
$at=time();
vp3_phone_push_delivery_receipt_v1($pdo,['event_ref'=>$event['event_ref'],'kind'=>'displayed','receipt_token'=>$token],$at+1);
$shown=$lookup($report(),$arrival)['routes'][0];
pa3_check($shown['stage']==='shown'&&$shown['shown']===$at+1&&!isset($shown['opened'])
    &&$card()['activity']['stage']==='shown','The synthetic display changes only the display stage.');
vp3_phone_transaction_v1($pdo,static fn()=>vp3_phone_push_delivery_holder_v1($pdo,$d,'push_resolve',
    ['device_id'=>$d['id'],'event_ref'=>$event['event_ref']],$at+2));
$opened=$lookup($report(),$arrival)['routes'][0];
pa3_check($opened['stage']==='opened'&&$opened['shown']===$at+1&&$opened['opened']===$at+2
    &&$card()['activity']['stage']==='opened','A verified tap preserves the separate display timestamp.');

// A native incoming call needs a live offer. Closing the tab after that offer
// must not withdraw the saved call or require a session to dispatch it.
if($closed)vp3_profile_handoff_presence_pa3($pdo,$owner,ps_scope(['visible'=>true,'presence_sequence'=>100,'availability'=>'available']));
$guest=$anonymous('2');
ps_message('Private DDD inquiry about a portrait','auto',$guest);
$conversation=$latest();
pa3c_offer('visitor',$guest,'audio');
$incoming=$latest();
if($closed){$pdo->exec('DELETE FROM profile_agent_handoff_presence_pa3');unset($_SESSION);}else pa3_login(1);
$drain();
$result=$report();
$summary=$card();
$history=array_column($summary['history']['activity'],null,'kind');
foreach([$arrival=>'profile_visit',$conversation=>'profile_message',$incoming=>'profile_call'] as $mid=>$kind){
    $entry=$lookup($result,$mid);
    $stage=$mid===$arrival?'opened':'accepted';
    pa3_check($entry['kind']===$kind&&$entry['routes'][0]['stage']===$stage
        &&$history[$kind]['stage']===$stage&&$history[$kind]['trace']===$entry['routes'][0]['trace'],
        'Activity Center and DDD agree on the exact route for '.$kind);
}
pa3_check(in_array($summary['activity']['kind'],array_keys($history),true)&&empty($summary['phone_history']['activity']),
    'Owner events remain independent of companion Inbox history.');
$safe=json_encode([$result,$summary['history']],JSON_THROW_ON_ERROR);
foreach(['Visitor A','portrait','example.test','SECRET','receipt_token','credential_hash','context_json','profile_session_id',
    $d['id'],$event['event_ref'],$event['source_grant_id'],$sub['endpoint'],$token] as $s){
    pa3_check(!str_contains($safe,$s),'No private content, raw device or receipt identifiers in diagnostics.');
}
foreach([[4,7,11],[1,8,11],[1,7,12]] as $scope){
    $other=$report(...$scope);
    pa3_check($other===['status'=>'main_feed_only','events'=>[]],'No timeline for the wrong owner, agent or feed.');
}
pa3_login(1);
$off=$toggle($on,'disable');
$anonymous('3');
profile_runtime_record_view($pdo,$profile,current_user());
$skipped=$latest();
$result=$report();
$skip=$lookup($result,$skipped);
$summary=$card();
pa3_check($result['enabled']===0&&$skip['routes'][0]['stage']==='skipped'&&$skip['routes'][0]['reason']==='owner_off'
    &&$summary['history']['activity'][0]['kind']==='profile_visit'&&$summary['history']['activity'][0]['reason']==='owner_off',
    'A disabled owner grant explains the skip in both history and DDD.');
pa3_check(!$lookup($result,$arrival)['routes'],'The previous grant cannot supply delivery evidence to a new one.');

// Separate synthetic browser evidence on the original card. No dispatch is run
// against this placeholder installation.
$installation=bin2hex(random_bytes(16));
$pdo->prepare("INSERT INTO vp3_main_push_v1(installation,owner_user_id,session_hash,owner_hash,endpoint_hash,key_id,subscription_cipher,
    agent_id,conversation_id,cursor_id,updated_at) VALUES(?,1,'s','o','e','k','fixture',7,11,0,?)")->execute([$installation,$at]);
$pdo->prepare("INSERT INTO vp3_main_receipts_v2(event_ref,installation,category,post_epoch,attempt_epoch,accepted_epoch,observed_epoch,outcome,source_ref,message_id)
    VALUES(?,?,'agent_post',?,?,?,?,'shown',?,?)")->execute([bin2hex(random_bytes(16)),$installation,$at,$at,$at+1,$at+2,(string)$arrival,$arrival]);
$browser=vp3_alert_history_v4($pdo,1,'main',$installation,$at+5,0,'',11);
$entry=$lookup($report(),$arrival);
pa3_check(array_column($entry['routes'],'channel')===['browser']&&$entry['routes'][0]['stage']==='shown'
    &&$browser['activity'][0]['kind']==='profile_visit'&&$browser['activity'][0]['trace']===$entry['routes'][0]['trace'],
    'A separate browser receipt cannot be misreported as an owner phone display.');
echo 'PROFILE_DDD_DELIVERY_V1=PASS '.($closed?'owner session absent':'Chat open')." ($checks checks)\n";
