<?php
declare(strict_types=1);

if(!defined('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY'))define('VP3_PROFILE_VISITOR_REPLIES_HELPERS_ONLY',true);
require_once __DIR__.'/profile-visitor-replies-v1.php';

/** Canonical native replies and real evidence reads; no mail callback or provider call. */
function profile_reply_reporting_fixture_v1(PDO $pdo,array $period): array
{
    vr_fixture_schema($pdo);
    foreach(['profile_visitor_reply_grants_v1','profile_visitor_reply_tokens_v1','profile_visitor_reply_events_v1','profile_visitor_reply_operations_v1','profile_visitor_reply_subscriptions_v1',
        'profile_visitor_reply_crm_links_v1','browser_notifications_v2080','browser_notification_preferences_v2080'] as $table)$pdo->exec('DELETE FROM '.$table);
    $GLOBALS['vrConfig']=['send_profile_reply_email'=>false];$GLOBALS['vrMail']=[];
    $base=((int)$period['cutoff']-86400+36000)*1000;$out=[];
    foreach(['viewed'=>'5','failed'=>'6','unseen'=>'7'] as $name=>$browser){
        $case=vr_new(2,$browser,'A reply tracking question for '.$name.'.');
        if($name==='viewed')vr_subscribe($case);
        $reply=vr_reply($case,'The saved owner answer for '.$name.'.');$mid=(int)$reply['message_id'];
        $out[$name]=$case+['message_id'=>$mid];
        $pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET saved_at_ms=?,queued_at_ms=CASE WHEN queued_at_ms IS NULL THEN NULL ELSE ? END WHERE reply_message_id=?')->execute([$base,$base+1000,$mid]);
    }
    // Account notification uses its real durable notification carrier. No email
    // or external provider is involved in this fixture.
    vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
    $sentAt=$base+2000;$viewed=$out['viewed'];
    $pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET sent_at_ms=?,viewed_at_ms=? WHERE reply_message_id=?')->execute([$sentAt,$base+60000,$viewed['message_id']]);
    $visitorId=$viewed['message_id']+50000;
    profile_analytics_period_fixture_row_v1($pdo,'profile_agent_messages',['id'=>$visitorId,'conversation_id'=>$viewed['cid'],'sender_type'=>'visitor','sender_user_id'=>2,
        'message'=>'Thank you. I have another question.','context_json'=>'{}','created_at'=>gmdate('Y-m-d H:i:s',intdiv($base+120000,1000))]);
    $pdo->prepare('UPDATE profile_visitor_reply_events_v1 SET replied_at_ms=?,visitor_reply_message_id=? WHERE reply_message_id=?')->execute([$base+120000,$visitorId,$viewed['message_id']]);
    // A worker failure is an explicit saved outcome. Merely queued or uncertain
    // attempts are never counted as failed by the report.
    $pdo->prepare("UPDATE profile_visitor_reply_events_v1 SET channel='email',notification_status='failed',queued_at_ms=?,failed_at_ms=? WHERE reply_message_id=?")
        ->execute([$base+1000,$base+3000,$out['failed']['message_id']]);
    // Leave more than one page after the unseen answer to verify exact bounded
    // report navigation, without treating these fixture messages as new events.
    for($i=1;$i<=45;$i++)profile_analytics_period_fixture_row_v1($pdo,'profile_agent_messages',[
        'id'=>$visitorId+$i,'conversation_id'=>$out['unseen']['cid'],'sender_type'=>'visitor','sender_user_id'=>2,
        'message'=>'Later conversation history '.$i.'.','context_json'=>'{}','created_at'=>gmdate('Y-m-d H:i:s',intdiv($base+180000,1000))]);
    pa3_login(1);return $out+['base_ms'=>$base];
}
