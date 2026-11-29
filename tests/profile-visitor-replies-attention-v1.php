<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-visitor-replies-v1.php';

$checks=0;
function vra_check(bool $condition,string $label):void
{if(!$condition)throw new RuntimeException($label);$GLOBALS['checks']++;echo 'PASS '.$label."\n";}
function vra_seed(int $visitor=0):array
{
    vr_reset();vp3_profile_event_clock_install_v1(db());
    db()->beginTransaction();vp3_profile_response_settings_save_v1(db(),1,'user_responses',0);db()->commit();
    $case=vr_new($visitor);vr_subscribe($case,'email');vp3_profile_visitor_replies_maintenance_v1(db(),20,'vr_mail');
    $mail=end($GLOBALS['vrMail']);$fresh=vr_context($visitor,'c');vp3_profile_visitor_replies_redeem_v1(db(),$fresh,vr_token($mail['body']));
    $ctx=vp3_profile_visitor_replies_return_context_v1(db(),$fresh,$case['cid']);
    db()->exec("UPDATE profile_agent_messages SET created_at='2000-01-01 00:00:00' WHERE sender_type='visitor'");
    $GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
    $sent=vp3_profile_agent_public_message_service_v110(db(),$ctx,'Exact question from the verified return browser.',$case['cid'],['async'=>true,'chat_mode'=>'agent','client_request_id'=>bin2hex(random_bytes(16))]);
    $events=[];foreach(db()->query("SELECT id,event_type,metadata_json FROM profile_events WHERE owner_user_id=1 AND event_type IN ('message_received','needs_owner') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $row){
        $meta=json_decode($row['metadata_json'],true);if(($meta['message_id']??0)===(int)$sent['visitor_message_id'])$events[$row['event_type']]=(int)$row['id'];
    }
    if(count($events)!==2)throw new RuntimeException('Exact returned-message events missing.');
    return $case+['returned'=>$ctx,'grant_id'=>$ctx['visitor_return_grant']['grant_id'],'mid'=>(int)$sent['visitor_message_id'],'returned_turn_id'=>(int)$sent['handoff']['turn_id'],'events'=>$events];
}
function vra_source(array $case,string $type='message_received'):array
{return vp3_profile_event_source_pa4b(db(),pa4b_owner(),$case['events'][$type],pa4b_scope());}
function vra_metadata(array $case,string $type,callable $change):void
{
    $q=db()->prepare('SELECT metadata_json FROM profile_events WHERE id=?');$q->execute([$case['events'][$type]]);$metadata=json_decode($q->fetchColumn(),true);$metadata=$change($metadata);
    db()->prepare('UPDATE profile_events SET metadata_json=? WHERE id=?')->execute([json_encode($metadata,JSON_THROW_ON_ERROR),$case['events'][$type]]);
}
function vra_fallback(array $case):void
{
    foreach(array_keys($case['events']) as $type)vra_metadata($case,$type,static function(array $metadata):array{unset($metadata['source_authority']);return $metadata;});
    db()->prepare('DELETE FROM profile_speech_items_pa4a WHERE owner_user_id=1 AND public_conversation_id=? AND visitor_message_id=?')->execute([$case['cid'],$case['mid']]);
}
function vra_age(array $case):void
{
    // Model an intact admission from 31 days ago. All canonical source clocks
    // and its saved receipt move together; the current grant is now expired.
    $delta=31*86400000;$q=db()->prepare('SELECT token_id FROM profile_visitor_reply_grants_v1 WHERE id=?');$q->execute([$case['grant_id']]);$token=$q->fetchColumn();
    db()->prepare('UPDATE profile_visitor_reply_grants_v1 SET created_at_ms=created_at_ms-?,expires_at_ms=expires_at_ms-? WHERE id=?')->execute([$delta,$delta,$case['grant_id']]);
    db()->prepare('UPDATE profile_visitor_reply_tokens_v1 SET created_at_ms=created_at_ms-?,expires_at_ms=expires_at_ms-?,used_at_ms=used_at_ms-? WHERE id=?')->execute([$delta,$delta,$delta,$token]);
    foreach($case['events'] as $type=>$id){
        vra_metadata($case,$type,static function(array $metadata)use($delta):array{if(isset($metadata['source_authority']['visitor_return']['admitted_at_ms']))$metadata['source_authority']['visitor_return']['admitted_at_ms']-=$delta;return $metadata;});
        $q=db()->prepare('SELECT recorded_at_utc_ms FROM profile_events WHERE id=?');$q->execute([$id]);$at=(int)$q->fetchColumn()-$delta;
        db()->prepare('UPDATE profile_events SET created_at=?,recorded_at_utc_ms=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',intdiv($at,1000)),$at,$id]);
    }
    $turn=vp3_profile_handoff_row_pa3(db(),$case['returned_turn_id']);$snapshot=json_decode($turn['accepted_json'],true);
    if(isset($snapshot['visitor_return']['admitted_at_ms']))$snapshot['visitor_return']['admitted_at_ms']-=$delta;
    $at=vp3_profile_attention_timestamp_pa4b($turn['created_at'])-$delta;
    db()->prepare('UPDATE profile_agent_handoff_turns_pa3 SET created_at=?,accepted_json=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',intdiv($at,1000)),json_encode($snapshot,JSON_THROW_ON_ERROR),$case['returned_turn_id']]);
    db()->prepare('UPDATE profile_agent_messages SET created_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s',intdiv($at,1000)),$case['mid']]);
}

$case=vra_seed();pa3_login(1);$_COOKIE=[];
foreach(['message_received','needs_owner'] as $type){
    $source=vra_source($case,$type);
    vra_check($source['status']==='verified'&&$source['public_conversation_id']===$case['cid']&&$source['public_message_id']===$case['mid'],'returned '.$type.' is an exact verified owner source without visitor browser globals');
    $q=db()->prepare("SELECT id FROM notifications WHERE user_id=1 AND source_type='profile_event' AND source_id=?");$q->execute([$case['events'][$type]]);$notification=(int)$q->fetchColumn();
    $attention=vp3_profile_attention_source_pa4b(db(),pa4b_owner(),$notification,pa4b_scope());
    vra_check($attention['status']==='verified'&&$attention['public_message_id']===$case['mid'],'canonical owner attention resolves the returned '.$type.' source');
}
$q=db()->prepare("SELECT * FROM profile_speech_items_pa4a WHERE owner_user_id=1 AND public_conversation_id=? AND visitor_message_id=? AND kind='visitor_message'");$q->execute([$case['cid'],$case['mid']]);$speech=$q->fetch(PDO::FETCH_ASSOC);
vra_check($speech&&vp3_profile_speech_source_pa4a(db(),$speech)['text']==='Exact question from the verified return browser.','owner speech source keeps the exact returned question without fabricating announcement delivery');
$snapshot=json_decode(vp3_profile_handoff_row_pa3(db(),$case['returned_turn_id'])['accepted_json'],true);
vra_check(($snapshot['visitor_return']['contract']??null)==='vp3.profile-visitor-return-admission.v1','durable accepted turn freezes the exact return admission for later owner evidence');
vra_fallback($case);
foreach(['message_received','needs_owner'] as $type)vra_check(vra_source($case,$type)['status']==='verified','accepted-turn fallback verifies returned '.$type.' without captured event metadata or speech rows');
$replyCase=$case;$replyCase['turn_id']=$case['returned_turn_id'];$reply=vr_reply($replyCase,'Owner answer to the returned visitor.');
$q=db()->query("SELECT id,metadata_json FROM profile_events WHERE event_type='message_sent' ORDER BY id DESC");$replyEvent=null;
foreach($q->fetchAll(PDO::FETCH_ASSOC) as $event)if((json_decode($event['metadata_json'],true)['message_id']??0)===$reply['message_id']){$replyEvent=$event;break;}
vra_check($replyEvent&&vp3_profile_event_source_pa4b(db(),pa4b_owner(),(int)$replyEvent['id'],pa4b_scope())['status']==='verified','later owner answer uses the exact original returned-turn admission proof');

foreach([false,true] as $fallback){
    $case=vra_seed();vra_age($case);if($fallback)vra_fallback($case);
    foreach(['message_received','needs_owner'] as $type)vra_check(vra_source($case,$type)['status']==='verified','grant expiry preserves '.($fallback?'accepted':'captured').' historical '.$type.' evidence');
    $fresh=vr_context(0,'c');$current=vp3_profile_visitor_replies_return_context_v1(db(),$fresh,$case['cid']);$denied=false;
    try{vp3_profile_agent_public_bound_conversation_v1(db(),$current,$case['cid']);}catch(VP3ProfileAgentPublicException){$denied=true;}
    vra_check($denied,'historical source evidence does not revive expired public conversation authority');
}

foreach(['credential','grant_id','session','message','body','sender'] as $tamper){
    $case=vra_seed();
    if($tamper==='body')db()->prepare('UPDATE profile_agent_messages SET message=? WHERE id=?')->execute(['Altered after admission',$case['mid']]);
    elseif($tamper==='sender')db()->prepare('UPDATE profile_agent_messages SET sender_user_id=3 WHERE id=?')->execute([$case['mid']]);
    else vra_metadata($case,'message_received',static function(array $metadata)use($tamper,$case):array{
        if($tamper==='credential')$metadata['source_authority']['credential_hash']=str_repeat('f',64);
        elseif($tamper==='grant_id')$metadata['source_authority']['visitor_return']['grant_id']=str_repeat('e',32);
        elseif($tamper==='session')$metadata['source_authority']['profile_session_id']++;
        else $metadata['source_authority']['accepted_message_id']=$case['visitor_message_id'];
        return $metadata;
    });
    vra_check(vra_source($case)['status']!=='verified','tampered returned '.$tamper.' cannot become a verified owner source');
}

foreach(['owner_permission','profile','member_password','block'] as $revoke){
    $case=vra_seed(in_array($revoke,['member_password','block'],true)?2:0);
    if($revoke==='owner_permission')db()->exec("DELETE FROM role_permissions WHERE permission_key='profile_chat.access'");
    elseif($revoke==='profile')db()->exec('UPDATE user_profiles SET profile_agent_enabled=0 WHERE user_id=1');
    elseif($revoke==='member_password')db()->exec("UPDATE users SET password_hash='changed-password' WHERE id=2");
    else db()->exec('INSERT INTO user_blocks(blocker_user_id,blocked_user_id) VALUES(1,2)');
    $unavailable=false;try{$unavailable=vra_source($case)['status']==='unavailable';}catch(VP3ProfileAttentionException $error){$unavailable=$error->httpStatus===403;}
    vra_check($unavailable,'historical return proof preserves existing '.$revoke.' presentation denial');
}
vra_check($GLOBALS['pa3ModelCalls']===[]&&$GLOBALS['pa3HomeCalls']===[]&&$GLOBALS['pa3cProviderCalls']===[],'attention source verification performs no inference, HomeServer or media work');

echo 'PROFILE_VISITOR_REPLIES_ATTENTION_V1=PASS ('.$checks.' checks; '.db()->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
