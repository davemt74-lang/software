<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-owner-alert-v1.php';
$availability=static function(string $mode)use($pdo,$owner,$closed):void{
    static $sequence=1;
    pa3_login(1);
    $result=vp3_profile_handoff_presence_pa3($pdo,$owner,ps_scope([
        'visible'=>!$closed,'presence_sequence'=>++$sequence,'availability'=>$mode,
    ]));
    pa3_check($result['accepted']&&$result['availability']===$mode,'Saved Profile pickup setting: '.$mode);
    if($closed){$pdo->exec('DELETE FROM profile_agent_handoff_presence_pa3');unset($_SESSION);}
};
// Reproduce both timing windows. A live offer is only possible before DND.
if($closed)$availability('dnd');
$ctx=ps_context(2);
ps_page($ctx);
ps_message('Can we discuss a portrait? artist@example.test https://example.test/private OTP 654321','auto',$ctx);
if(!$closed){
    pa3c_offer('visitor',$ctx,'video');
    $availability('dnd');
}
pa3_check(!vp3_profile_handoff_reachable_pa3($pdo,1),'Live pickup stays paused while the independent alerts are queued.');
if($closed)unset($_SESSION);else pa3_login(1);
$sent=[];
$sender=static function(array $wire)use(&$sent,$sub):array{
    $sent[]=$wire['endpoint']===$sub['endpoint']?'phone':'unexpected';
    return vp3_phone_push_transport_result_v1('accepted','provider_accepted',201,0,true);
};
$drain=static function()use($pdo,$sender):void{
    for($i=0;$i<3;$i++)vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
};
$drain();
$count=$closed?2:3;
pa3_check($sent===array_fill(0,$count,'phone'),'One owner delivery per distinct card through the push worker.');
pa3_check(!(int)$pdo->query('SELECT COUNT(*) FROM vp3_main_push_v1')->fetchColumn(),'The phone works without a desktop subscription.');
$queue=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_feed' ORDER BY source_id")->fetchAll(PDO::FETCH_ASSOC);
pa3_check(count($queue)===$count,'Only the owner feed receives these cards.');
$bodies=[];
foreach($queue as $event){
    $source=vp3_phone_push_delivery_event_source_v1($event);
    $caption=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true);
    $private=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),false);
    pa3_check($caption['title']==='Fixture Owl'&&$private['title']==='Fixture Owl','Configured agent title in both modes.');
    pa3_check(!preg_match('/example\.test|654321/u',$caption['body']),'URLs, email addresses and verification codes stay off the lock screen.');
    pa3_check(str_contains($caption['body'],'Visitor A')&&!str_contains($private['body'],'Visitor A')
        &&!str_contains($private['body'],'portrait'),'Names and chat excerpts respect preview preferences.');
    pa3_check(!str_contains(json_encode($event),'portrait'),'The outbox stores references, not profile message text.');
    $bodies[]=$caption['body'];
}
pa3_check(str_contains($bodies[0],'visited your profile')&&str_contains($bodies[0],'First recorded'),'Specific arrival caption.');
pa3_check(str_contains($bodies[1],'Profile chat')&&str_contains($bodies[1],'portrait'),'Chat preview identifies the visitor request.');
if(!$closed)pa3_check(str_contains($bodies[2],'Incoming profile video call'),'Current video call offer.');
$pdo->exec('UPDATE user_profiles SET share_visit_identity=0 WHERE user_id=2');
foreach($queue as $event){
    $source=vp3_phone_push_delivery_event_source_v1($event);
    $caption=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true);
    pa3_check($caption!==null&&!str_contains($caption['body'],'Visitor A'),'Withdrawn visitor disclosure is honored at delivery.');
}
ps_page(ps_context(2));$drain();
pa3_check(count($sent)===$count,'Page reload and queue replay do not re-alert.');
if(!$closed){
    ps_tick(100000,false);
    $late=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true);
    pa3_check(str_contains($late['body'],'Missed profile video call'),'Delayed worker never advertises an expired call as ringing.');
}
// A guest with no disclosed identity should get the same owner routing even
// when narration is unavailable. No browser, voice or mic is required.
$GLOBALS['psReady']=false;
$pdo->exec('UPDATE team_user_presence SET agent_voice_enabled=0 WHERE user_id=1');
$anonymous=static function(string $browser)use($pdo):array{
    pa3_login(0);
    $_COOKIE=['sf_profile_visitor'=>str_repeat($browser,64),'sf_profile_conversation'=>str_repeat($browser,64)];
    return vp3_profile_agent_public_context_v110($pdo,profile_by_username($pdo,'fixture-owner'),null);
};
$guest=$anonymous('d');
pa3_check(vp3_profile_handoff_availability_pa3($pdo,1)==='dnd','DND is already in effect at guest arrival.');
ps_page($guest);
ps_message('Can I book a session?','agent',$guest);
unset($_SESSION);$drain();
pa3_check(count($sent)===$count+2,'Anonymous arrival and Agent-only chat each produce an owner alert without speech.');
$more=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_feed' ORDER BY source_id")->fetchAll(PDO::FETCH_ASSOC);
$guestText=[];
foreach(array_slice($more,$count) as $event){
    $ref=vp3_phone_push_delivery_event_source_v1($event);
    $guestText[]=vp3_owner_pwa_caption_v1($pdo,$d,$ref,time(),true)['body'];
}
pa3_check(str_contains($guestText[0],'A visitor visited your profile.')&&str_contains($guestText[1],'book a session')
    &&!str_contains(implode(' ',$guestText),'Visitor A'),'Anonymous previews never inherit another visitor identity.');
$count+=2;
foreach(['away'=>'a','available'=>'c'] as $mode=>$browser){
    $availability($mode);
    ps_page($anonymous($browser));
    if($closed)unset($_SESSION);else pa3_login(1);
    $drain();
    pa3_check(count($sent)===++$count,'One new visitor alert with narration off and pickup set to '.$mode);
}
$availability('dnd');
ps_page($anonymous('e'));
pa3_check((int)$pdo->query("SELECT COUNT(*) FROM vp3_alert_targets_v4 WHERE reason='waiting'")->fetchColumn()===1,'Another visitor has a pending alert.');
pa3_login(1);
$off=$toggle($on,'disable');
unset($_SESSION);
$drain();
pa3_check(!$off['enabled']&&count($sent)===$count,'Turning off the owner switch cancels queued profile alerts.');
pa3_check(vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true)===null,'Old grants cannot fetch previews after revocation.');
$muted=ps_page($anonymous('f'));
$status=$pdo->prepare("SELECT reason FROM vp3_alert_targets_v4 WHERE channel='owner' AND kind='agent_post' AND source_ref=?");
$status->execute([(string)$muted['chat_message_id']]);
pa3_check($status->fetchColumn()==='owner_off','A visit while opted out records the owner preference.');
pa3_login(1);
$on=$toggle($off,'enable');
if($closed)unset($_SESSION);
$drain();
pa3_check($on['enabled']&&count($sent)===$count,'Re-enabling alerts cannot replay visits made while opted out.');
$errorLog=tempnam(sys_get_temp_dir(),'vp3-profile-queue-');
$oldLog=ini_get('error_log');
try{
    ini_set('error_log',$errorLog);
    $pdo->failSql='INSERT INTO vp3_main_pending_v2';
    $failed=ps_page($anonymous('1'));
    $record=file_get_contents($errorLog);
    pa3_check(str_contains($record,'Profile Main Feed enqueue failed')&&!str_contains($record,'SECRET'),
        'The server logs the failed step without raw database exception text.');
}finally{
    $pdo->failSql='';
    ini_set('error_log',$oldLog);
    unlink($errorLog);
}
$read=$pdo->prepare('SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=11');
$read->execute([$failed['chat_message_id']]);
$marker=$read->fetchColumn();
pa3_check((json_decode($marker,true,16,JSON_THROW_ON_ERROR)['profile_alert_v1']??null)==='enqueue_failed'
    &&!str_contains($marker,'SECRET')&&vp3_profile_main_feed_source_v1($pdo,1,7,11,(int)$failed['chat_message_id'])['kind']==='arrival',
    'An enqueue error preserves a readable visitor card with only the safe diagnostic code.');
$drain();
pa3_check(count($sent)===$count,'A failed queue write never claims a delivery.');
pa3_check(!$GLOBALS['psProviderCalls'],'Posting and notifying never start a speech provider.');
echo 'PROFILE_MAIN_FEED_ALERT_V1=PASS '.($closed?'owner session absent':'Chat open')." ($checks checks)\n";
