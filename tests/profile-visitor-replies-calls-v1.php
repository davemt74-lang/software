<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-visitor-replies-v1.php';

// Real SQL, email verification grants, native call admission and media lease
// lifecycle. The inherited mail and media callbacks are local fixture spies.
$checks=0;
function vrc_check(bool $condition,string $label):void
{if(!$condition)throw new RuntimeException($label);$GLOBALS['checks']++;echo 'PASS '.$label."\n";}
function vrc_reject(callable $run,string $label):void
{try{$run();}catch(VP3ProfileCallException|VP3ProfileAgentPublicException|VP3ProfileVisitorRepliesException){vrc_check(true,$label);return;}throw new RuntimeException($label.' unexpectedly succeeded');}
function vrc_case(int $visitor=0):array
{
    vr_reset();$case=vr_new($visitor);vr_subscribe($case,'email');vp3_profile_visitor_replies_maintenance_v1(db(),20,'vr_mail');
    $mail=end($GLOBALS['vrMail']);$fresh=vr_context($visitor,'c');vp3_profile_visitor_replies_redeem_v1(db(),$fresh,vr_token($mail['body']));
    $ctx=vp3_profile_visitor_replies_return_context_v1(db(),$fresh,$case['cid']);
    $q=db()->prepare("SELECT context_json FROM profile_agent_messages WHERE conversation_id=? AND sender_type='system'");$q->execute([$case['cid']]);
    return $case+['returned'=>$ctx,'grant_id'=>$ctx['visitor_return_grant']['grant_id'],'binding_json'=>$q->fetchColumn()];
}
function vrc_row(int $id):array{return vp3_profile_call_row_pa3c(db(),$id)??throw new RuntimeException('Expected call missing.');}
function vrc_offer(array $case,string $role='visitor',?array $ctx=null):array
{
    $ctx??=vr_resume($case,'c');$input=['operation'=>'offer','request_id'=>bin2hex(random_bytes(16)),'conversation_id'=>$case['cid'],'mode'=>'audio'];
    $result=$role==='visitor'?vp3_profile_call_visitor_action_pa3c(db(),$ctx,$input):vp3_profile_call_owner_action_pa3c(db(),pa3c_owner(),$input+['chat_conversation_id'=>11,'chat_agent_id'=>7]);
    return $result+['input'=>$input];
}
function vrc_accept(array $offer):array
{return vp3_profile_call_owner_action_pa3c(db(),pa3c_owner(),pa3c_owner_input($offer,'accept'));}
function vrc_join(array $case,int $id):array
{
    $ctx=vr_resume($case,'c');$projection=vp3_profile_call_projection_pa3c(vrc_row($id),'visitor');
    return vp3_profile_call_join_pa3c(db(),'visitor',$ctx,pa3c_visitor_input($projection,'join',['microphone'=>true,'camera'=>false,'client_instance_id'=>str_repeat('d',32)]),'pa3c_provider');
}
function vrc_binding_unchanged(array $case):bool
{
    $q=db()->prepare("SELECT context_json FROM profile_agent_messages WHERE conversation_id=? AND sender_type='system'");$q->execute([$case['cid']]);$current=json_decode($q->fetchColumn(),true);$original=json_decode($case['binding_json'],true);
    // Ordinary owner takeover rotates the response token to discard old Agent
    // output. The conversation's browser/visitor/Agent identity stays intact.
    unset($current['response_token'],$original['response_token']);return $current===$original;
}
function vrc_revoke(array $case,string $kind):void
{
    $now=vp3_profile_visitor_replies_now_v1();
    if($kind==='grant')db()->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE id=?')->execute([$now,$case['grant_id']]);
    elseif($kind==='ticket')db()->prepare('UPDATE profile_visitor_reply_tokens_v1 SET revoked_at_ms=? WHERE id=(SELECT token_id FROM profile_visitor_reply_grants_v1 WHERE id=?)')->execute([$now,$case['grant_id']]);
    elseif($kind==='expires')db()->prepare('UPDATE profile_visitor_reply_grants_v1 SET expires_at_ms=? WHERE id=?')->execute([$now-1,$case['grant_id']]);
    elseif($kind==='member')db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute(['new-password-revision',$case['visitor']]);
    elseif($kind==='profile')db()->exec('UPDATE user_profiles SET profile_agent_enabled=0 WHERE user_id=1');
}

$case=vrc_case();$ctx=vr_resume($case,'c');$state=vp3_profile_call_visitor_state_pa3c(db(),$ctx,$case['cid']);
vrc_check($state['can_offer']&&$state['calls']===[],'verified returned browser can discover native calls without creating media');
$offer=vrc_offer($case);$row=vrc_row($offer['call_id']);$original=json_decode($case['binding_json'],true);
vrc_check($row['credential_hash']===$ctx['conversation_authority']['credential_hash']&&$row['credential_hash']!==$original['credential_hash'],'new returned-browser call persists its current credential rather than the original conversation browser');
vrc_check(vrc_binding_unchanged($case),'return calling never rewrites the immutable conversation binding');
$again=vp3_profile_call_visitor_action_pa3c(db(),$ctx,$offer['input']);
vrc_check($again['duplicate']&&$again['call_id']===$offer['call_id']&&(int)db()->query('SELECT COUNT(*) FROM profile_calls_pa3c')->fetchColumn()===1,'lost offer acknowledgment retries the exact returned-browser call');
$originalCtx=vr_resume($case,'b');
vrc_reject(fn()=>vp3_profile_call_visitor_action_pa3c(db(),$originalCtx,pa3c_visitor_input($offer,'cancel')),'original browser cannot cancel a call admitted by another returned browser');
$foreign=vr_context(0,'d');vrc_reject(fn()=>vp3_profile_call_visitor_state_pa3c(db(),$foreign,$case['cid']),'unverified browser cannot discover another conversation calls');
$ctx=vr_resume($case,'c');vrc_accept($offer);pa3_login(3);$_COOKIE=[];$ready=vp3_profile_call_work_pa3c(db(),$offer['call_id'],'pa3c_provider');
vrc_check($ready['state']==='ready'&&count($GLOBALS['pa3cProviderCalls'])===1,'provider callback prepares the exact returned-browser call from stored grant facts without browser cookies');
$join=vrc_join($case,$offer['call_id']);
vrc_check($join['role']==='visitor'&&$join['participant_identity']===vrc_row($offer['call_id'])['visitor_identity'],'explicit returned-browser Join receives only its server-bound visitor participant');
vrc_check(!str_contains(json_encode($offer,JSON_THROW_ON_ERROR),'credential_hash')&&!str_contains(json_encode($offer,JSON_THROW_ON_ERROR),'grant_id'),'public call receipt exposes no browser credential or return-grant metadata');
vrc_revoke($case,'grant');$after=vp3_profile_call_work_pa3c(db(),$offer['call_id'],'pa3c_provider');
vrc_check(in_array($after['state'],['ending','ended'],true)&&(int)vrc_row($offer['call_id'])['visitor_authority_until_ms']===0,'revoking the exact return grant stops media authority and performs or schedules cleanup');
$closed=vp3_profile_call_work_pa3c(db(),$offer['call_id'],'pa3c_provider');
vrc_check($closed['state']==='ended'&&!isset($GLOBALS['pa3cRooms'][vrc_row($offer['call_id'])['room_name']]),'grant revocation still allows exact old-room cleanup');

foreach(['accept','decline'] as $operation){
    $case=vrc_case();$ownerOffer=vrc_offer($case,'owner');$id=$ownerOffer['call_id'];$before=vrc_row($id);
    $ctx=vr_resume($case,'c');$state=vp3_profile_call_visitor_state_pa3c(db(),$ctx,$case['cid']);
    vrc_check($state['calls'][0]['can_accept']&&$state['calls'][0]['can_decline']&&vrc_row($id)['credential_hash']===$before['credential_hash'],'returned browser can review an unclaimed owner offer without mutating it');
    $input=pa3c_visitor_input($ownerOffer,$operation);$result=vp3_profile_call_visitor_action_pa3c(db(),$ctx,$input);$bound=vrc_row($id);
    vrc_check($bound['credential_hash']===$ctx['conversation_authority']['credential_hash']&&$bound['binding_hash']===vp3_profile_call_binding_hash_pa3c($bound)&&$bound['authority_json']===$before['authority_json'],'first owner-offer '.$operation.' atomically binds the current verified browser with unchanged authority snapshot shape');
    vrc_check($result['call']['state']===($operation==='accept'?'preparing':'declined')&&vrc_binding_unchanged($case),'owner-offer '.$operation.' preserves canonical conversation identity');
    $retry=vp3_profile_call_visitor_action_pa3c(db(),$ctx,$input);
    vrc_check($retry['duplicate']&&$retry['call_id']===$id,'owner-offer '.$operation.' retry cannot create another browser claim');
    $other=vr_resume($case,'b');vrc_reject(fn()=>vp3_profile_call_authorize_pa3c(db(),'visitor',$other,$case['cid'],[],$bound),'claimed owner offer cannot be adopted by the original browser');
    $projection=vp3_profile_call_visitor_state_pa3c(db(),$other,$case['cid'])['calls'][0];
    vrc_check(!$projection['can_accept']&&!$projection['can_join']&&!$projection['can_end'],'another browser is not shown controls for the claimed call');
    if($operation==='accept'){
        vr_resume($case,'c');$prepared=vp3_profile_call_work_pa3c(db(),$id,'pa3c_provider');
        vrc_check($prepared['state']==='ready'&&vrc_join($case,$id)['role']==='visitor','returned browser can join an owner offer after its exact claim');
    }else vrc_check(count($GLOBALS['pa3cProviderCalls'])===0,'declining an owner offer performs no provider work');
}

// A second valid grant may read the same thread, but cannot take over an
// already accepted participant or its active device/media lease.
$case=vrc_case();vr_reply($case);vp3_profile_visitor_replies_maintenance_v1(db(),20,'vr_mail');$mail=end($GLOBALS['vrMail']);
$fresh=vr_context(0,'d');vp3_profile_visitor_replies_redeem_v1(db(),$fresh,vr_token($mail['body']));$second=vp3_profile_visitor_replies_return_context_v1(db(),$fresh,$case['cid']);
$offer=vrc_offer($case);vrc_accept($offer);vp3_profile_call_work_pa3c(db(),$offer['call_id'],'pa3c_provider');vrc_join($case,$offer['call_id']);
$second=vr_resume($case,'d');vrc_check(isset($second['visitor_return_grant']),'second return browser has its own valid exact-conversation grant');
vrc_reject(fn()=>vp3_profile_call_authorize_pa3c(db(),'visitor',$second,$case['cid'],[],vrc_row($offer['call_id'])),'a second verified browser cannot hijack an accepted visitor participant');

foreach(['grant','ticket','expires','member','profile'] as $kind){
    $case=vrc_case($kind==='member'?2:0);$offer=vrc_offer($case);vrc_accept($offer);$id=$offer['call_id'];
    $GLOBALS['pa3cProviderHook']=function(string $operation)use($case,$kind):void{if($operation!=='create')return;$GLOBALS['pa3cProviderHook']=null;vrc_revoke($case,$kind);};
    $result=vp3_profile_call_work_pa3c(db(),$id,'pa3c_provider');
    vrc_check($result['state']==='ending','late '.$kind.' revocation cannot publish prepared returned-browser media');
    $result=vp3_profile_call_work_pa3c(db(),$id,'pa3c_provider');
    vrc_check($result['state']==='ended','late '.$kind.' revocation cleans its exact returned-browser room');
}

$case=vrc_case();$offer=vrc_offer($case);vrc_accept($offer);$id=$offer['call_id'];vp3_profile_call_work_pa3c(db(),$id,'pa3c_provider');
$GLOBALS['pa3cProviderHook']=function(string $operation)use($case):void{if($operation!=='token')return;$GLOBALS['pa3cProviderHook']=null;vrc_revoke($case,'grant');};
vrc_reject(fn()=>vrc_join($case,$id),'grant revoked during participant-token work prevents token disclosure');
vrc_check(vrc_row($id)['state']==='ending'&&(int)vrc_row($id)['visitor_token_issued_at_ms']>0,'late token revocation retains exact issued-token cutoff and cleanup obligation');
$closed=vp3_profile_call_work_pa3c(db(),$id,'pa3c_provider');
vrc_check($closed['state']==='ended','late-token cleanup closes only the returned-browser room');

$case=vrc_case();$ctx=vr_resume($case,'b');$offer=vrc_offer($case,'visitor',$ctx);vrc_accept($offer);vrc_revoke($case,'grant');
$ready=vp3_profile_call_work_pa3c(db(),$offer['call_id'],'pa3c_provider');
vrc_check($ready['state']==='ready'&&vrc_row($offer['call_id'])['credential_hash']===$ctx['conversation_authority']['credential_hash'],'revoking a different return grant does not alter an original-browser call');
vrc_check(vrc_binding_unchanged($case),'original conversation authority remains unchanged after independent grant revocation');

echo 'PROFILE_VISITOR_REPLIES_CALLS_V1=PASS ('.$checks.' checks; '.db()->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
