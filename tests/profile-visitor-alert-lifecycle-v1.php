<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-owner-alert-v1.php';
if($closed){$pdo->exec('DELETE FROM profile_agent_handoff_presence_pa3');unset($_SESSION);}
require_once dirname(__DIR__).'/includes/profile-attention-pa4b.php';
vp3_profile_attention_ensure_schema_pa4b($pdo);
$GLOBALS['psReady']=false;
$profile=profile_by_username($pdo,'fixture-owner');
$sent=[];
$sender=static function(array $wire)use(&$sent,$sub):array{
    $sent[]=$wire['endpoint']===$sub['endpoint']?'phone':'unexpected';
    return vp3_phone_push_transport_result_v1('accepted','provider_accepted',201,0,true);
};
$drain=static function()use($pdo,$sender):void{
    for($i=0;$i<3;$i++)vp3_cloud_push_catch_up_v4($pdo,time(),$sender);
};
// Exercise profile.php's actual recording path, without first opening public
// chat or synthesizing a voice. The worker runs independently of the visitor.
$visit=static function(int $viewer=0)use($pdo,$profile,$closed,$drain):void{
    pa3_login($viewer);
    profile_runtime_record_view($pdo,$profile,current_user());
    if($closed){pa3_login(0);unset($_SESSION);}else pa3_login(1);
    $drain();
};
$verify=static function(int $visits,int $expected,string $step)use($pdo,$closed,&$sent):void{
    pa3_check(!($closed&&isset($_SESSION))&&($closed?pa3_count('profile_agent_handoff_presence_pa3')===0:pa3_count('profile_agent_handoff_presence_pa3','visible=1')>0),$step.' owner presence');
    pa3_check(pa3_count('profile_events',"event_type='profile_view'")===$visits,$step.' visit count');
    pa3_check(pa3_count('profile_speech_items_pa4a',"kind='arrival'")===$visits,$step.' announcement count');
    pa3_check(pa3_count('chat_messages',"message='Profile visitor announcement.'")===$visits,$step.' durable cards');
    $links=$pdo->query("SELECT COUNT(DISTINCT e.id) FROM profile_events e
        JOIN profile_speech_items_pa4a s ON s.source_event_id=e.id AND s.owner_user_id=e.owner_user_id
          AND s.profile_session_id=e.profile_session_id AND s.profile_agent_id=e.profile_agent_id
          AND s.visitor_user_id=COALESCE(e.visitor_user_id,0)
        JOIN chat_messages m ON m.id=s.chat_message_id AND m.conversation_id=s.chat_conversation_id
        WHERE e.owner_user_id=1 AND e.event_type='profile_view' AND s.kind='arrival' AND s.chat_agent_id=7
          AND s.chat_conversation_id=11 AND m.role='assistant'")->fetchColumn();
    pa3_check((int)$links===$visits,$step.' event to private Main Feed mapping');
    pa3_check($sent===array_fill(0,$expected,'phone'),$step.' one owner notification per eligible visit');
    pa3_check(pa3_count('vp3_phone_push_outbox_v1')===$expected&&pa3_count('vp3_phone_push_outbox_v1',"source_type='owner_feed'")===$expected,$step.' no companion Inbox fanout');
};
$caption=static function()use($pdo,$d):string{
    $event=$pdo->query("SELECT * FROM vp3_phone_push_outbox_v1 WHERE source_type='owner_feed' ORDER BY source_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $source=vp3_phone_push_delivery_event_source_v1($event);
    $shown=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),true);
    $hidden=vp3_owner_pwa_caption_v1($pdo,$d,$source,time(),false);
    pa3_check($shown['title']==='Fixture Owl'&&$hidden['title']==='Fixture Owl','Configured agent name');
    pa3_check($hidden['body']==='A visitor opened your profile.','Hidden previews suppress name and return history');
    return $shown['body'];
};
$_COOKIE=[];
$visit(1);$verify(0,0,'Owner self-view');
$visit();$verify(1,1,'First anonymous page');
pa3_check(str_contains($caption(),'A visitor visited your profile. First recorded'),'Anonymous first visit without retained credentials');
$visit();$verify(1,1,'Immediate reload');
// Reproduce 00:00 visit, 00:29 reload, 00:31 return. Move stored timestamps
// instead of advancing the worker wall clock or waiting for a real timeout.
$ageVisit=static function(int $seconds)use($pdo):void{
    $when=time()-$seconds;
    $sql='UPDATE profile_events SET created_at=?,dedupe_key=?';
    $args=[gmdate('Y-m-d H:i:s',$when),hash('sha256','previous visit bucket')];
    if(column_exists('profile_events','recorded_at_utc_ms')){$sql.=',recorded_at_utc_ms=?';$args[]=$when*1000;}
    $pdo->prepare($sql." WHERE event_type='profile_view'")->execute($args);
};
$ageVisit(29*60);
$visit();$verify(1,1,'Reload at minute 29');
$ageVisit(31*60);
$pdo->exec('UPDATE profile_visitor_voices_pa4a SET created_at_ms=created_at_ms-1860000,arrival_started_at_ms=arrival_started_at_ms-1860000,last_activity_at_ms=last_activity_at_ms-120000');
$pdo->exec("UPDATE profile_speech_items_pa4a SET created_at_ms=created_at_ms-1860000 WHERE kind='arrival'");
$visit();$verify(2,2,'Return at minute 31 after recent activity');
pa3_check(str_contains($caption(),'A visitor returned to your profile.'),'Returning caption on the second canonical visit');
$visit();$verify(2,2,'Second visit reload');
$_COOKIE=[];
$visit(2);$verify(3,3,'Signed-in member');
pa3_check(str_contains($caption(),'Visitor A visited your profile.'),'Consenting member may be named in a detailed preview');
$visit();$verify(4,4,'Same browser after logout');
pa3_check(str_contains($caption(),'A visitor visited your profile. First recorded'),'Logout cannot leak the previous identity');
$visit(2);$verify(4,4,'Return to recent member session');
$visit();$verify(4,4,'Return to recent anonymous session');
$previous=$_COOKIE['sf_profile_conversation'];
$_COOKIE['sf_profile_conversation']=str_repeat('d',64);
$visit();$verify(5,5,'Different anonymous credential in same CRM browser');
$_COOKIE['sf_profile_conversation']=$previous;
$visit();$verify(5,5,'Original anonymous credential resumes');
pa3_login(1);
$off=$toggle($on,'disable');
pa3_check(!$off['enabled'],'Owner turned alerts off');
$_COOKIE=[];
$visit();$verify(6,5,'Owner alerts disabled');
$visit();$verify(6,5,'Disabled reload');
pa3_check(!$GLOBALS['psProviderCalls']&&!pa3_count('profile_agent_messages'),'No inference, synthesized speech, or public chat message is required');
echo 'PROFILE_VISITOR_ALERT_LIFECYCLE_V1=PASS '.($closed?'owner session absent':'Chat open').' ('.$checks.' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
