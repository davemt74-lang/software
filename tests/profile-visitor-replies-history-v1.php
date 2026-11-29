<?php
declare(strict_types=1);

require __DIR__.'/fixtures/profile-visitor-replies-v1.php';
require_once __DIR__.'/fixtures/profile-analytics-period-data-v1.php';
require_once __DIR__.'/fixtures/profile-voice-reporting-data-v1.php';
require_once dirname(__DIR__).'/includes/profile-specialist-workspace-v1.php';

// Actual return and native admissions. Browser-phone rows below are canonical
// frozen receipt fixtures; no carrier, media room or external model is called.
$historyChecks=0;
function vrh_check(bool $ok,string $label):void
{if(!$ok)throw new RuntimeException($label);++$GLOBALS['historyChecks'];echo 'PASS '.$label.PHP_EOL;}
function vrh_read(callable $read):mixed
{
    $own=!db()->inTransaction();if($own)db()->beginTransaction();
    try{return $read();}finally{if($own&&db()->inTransaction())db()->rollBack();}
}
function vrh_history():array{return vrh_read(static fn()=>vp3_profile_analytics_native_history_v1(db(),1));}
function vrh_native_calls():array{return vrh_read(static fn()=>vp3_profile_analytics_calls_v1(db(),1,vrh_window(),vrh_history()));}
function vrh_voice_calls():array{return vrh_read(static fn()=>vp3_profile_voice_analytics_v1(db(),1,vrh_window(),vrh_history(),(int)floor(microtime(true)*1000)));}
function vrh_window():array
{
    $now=(int)floor(microtime(true)*1000);return ['from_utc_ms'=>$now-60000,'to_utc_ms'=>$now+60000,
        'previous'=>['from_utc_ms'=>$now-120000,'to_utc_ms'=>$now-60000]];
}
function vrh_voice_metric(array $result,string $key):array
{foreach($result['activity']['metrics'] as $row)if($row['key']===$key)return $row['current'];throw new RuntimeException('Missing voice metric.');}
function vrh_source(array $case):array
{return vp3_profile_workspace_source_v1(db(),['user'=>pa3_owner(),'agent_id'=>7,'conversation_id'=>11],$case['cid']);}

$pdo=db();$case=vr_new(2);$cid=$case['cid'];vr_subscribe($case,'email');vp3_profile_visitor_replies_maintenance_v1($pdo,20,'vr_mail');
$fresh=vr_context(2,'c');vp3_profile_visitor_replies_redeem_v1($pdo,$fresh,vr_token($GLOBALS['vrMail'][0]['body']));
$ctx=vr_resume($case,'c');$binding=vp3_profile_visitor_replies_source_v1($pdo,1,$cid)['binding'];
pa3_age();$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
$sent=vp3_profile_agent_public_message_service_v110($pdo,$ctx,'A new question from the verified returned browser.',$cid,
    ['async'=>true,'chat_mode'=>'agent','client_request_id'=>str_repeat('5',32)]);
$turn=vp3_profile_handoff_row_pa3($pdo,(int)$sent['handoff']['turn_id']);$snapshot=json_decode($turn['accepted_json'],true,16,JSON_THROW_ON_ERROR);
vrh_check($turn['credential_hash']!==$binding['credential_hash']&&$snapshot['visitor_return']['grant_id']===$ctx['visitor_return_grant']['grant_id'],
    'actual returned turn freezes its exact grant without replacing original identity');
vrh_check(vp3_profile_analytics_turn_valid_v1($turn,vrh_history(),1,$pdo),'historical native turn reader verifies the returned browser admission');
$source=vrh_source($case);
vrh_check($source['assistance_reason']==='owner_claim_required'&&(int)$source['turn']['id']===(int)$turn['id'],
    'specialist source recognizes the returned turn and keeps the existing owner-claim requirement');
$handoff=vrh_read(static fn()=>vp3_profile_analytics_conversations_v1($pdo,1,vrh_window(),vrh_history()));
vrh_check($handoff['points']['accepted_visitor_turns']['current']['value']===2,'period conversation metrics include both original and returned accepted questions');

$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
$offered=vp3_profile_call_visitor_action_pa3c($pdo,$ctx,['operation'=>'offer','request_id'=>str_repeat('6',32),'conversation_id'=>$cid,'mode'=>'audio']);
$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
vp3_profile_call_owner_action_pa3c($pdo,pa3c_owner(),pa3c_owner_input($offered,'decline'));
$native=vrh_native_calls();
vrh_check($native['points']['calls_offered']['current']['value']===1&&$native['points']['calls_finished']['current']['value']===1,
    'native call history recognizes exact returned-browser offer and decline clocks');
$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
$ownerOffer=vp3_profile_call_owner_action_pa3c($pdo,pa3c_owner(),['operation'=>'offer','request_id'=>str_repeat('7',32),'conversation_id'=>$cid,'mode'=>'audio','chat_conversation_id'=>11,'chat_agent_id'=>7]);
$ctx=vr_resume($case,'c');$GLOBALS['pa3Now']=(int)floor(microtime(true)*1000);
vp3_profile_call_visitor_action_pa3c($pdo,$ctx,pa3c_visitor_input($ownerOffer,'decline'));
$native=vrh_native_calls();
vrh_check($native['points']['calls_offered']['current']['value']===2&&$native['points']['calls_finished']['current']['value']===2,
    'owner offer claimed by a returned visitor is proven at its actual decline admission');

vp3_profile_browser_phone_install_v1($pdo);vp3_profile_browser_voice_install_v1($pdo);
$call=profile_voice_reporting_call_v1($pdo,['conversation_id'=>$cid],1,(int)floor(microtime(true)*1000),'pending','prepared',0,['prepared']);
$call['credential_hash']=$ctx['conversation_authority']['credential_hash'];$call['visitor_auth_revision']=$ctx['accepted_visitor_auth_revision'];
$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET credential_hash=?,visitor_auth_revision=? WHERE public_id=?')->execute([$call['credential_hash'],$call['visitor_auth_revision'],$call['public_id']]);
$voice=vrh_voice_calls();
vrh_check(vrh_voice_metric($voice,'browser_calls_requested')['value']===1&&vrh_voice_metric($voice,'browser_calls_connected')['value']===0,
    'saved returned-browser phone receipt counts a request without inventing a connection');
$conversation=vrh_history()['conversations'][$cid];$view=vp3_profile_voice_owner_view_v1($pdo,pa3_owner(),$conversation,[]);
vrh_check(count($view['voice_timeline']['calls'])===1&&$view['voice_timeline']['calls'][0]['call_id']===$call['public_id'],
    'owner timeline keeps the exact returned-browser phone receipt');
vrh_check(vp3_profile_voice_owner_view_v1($pdo,pa3_owner(4),$conversation,[])['voice_timeline']['calls']===[],
    'saved browser authority cannot transfer the private timeline to another owner');

$pdo->exec("UPDATE users SET password_hash='new-member-password' WHERE id=2");
vrh_check(vp3_profile_analytics_turn_valid_v1($turn,vrh_history(),1,$pdo)
    &&vrh_native_calls()['points']['calls_offered']['current']['value']===2
    &&vrh_voice_metric(vrh_voice_calls(),'browser_calls_requested')['value']===1,
    'a later member password change preserves independently proven turn and call history');
$pdo->exec('UPDATE user_profiles SET is_public=0,profile_agent_enabled=0 WHERE user_id=1');
vrh_check(vp3_profile_analytics_turn_valid_v1($turn,vrh_history(),1,$pdo)
    &&count(vp3_profile_voice_owner_view_v1($pdo,pa3_owner(),$conversation,[])['voice_timeline']['calls'])===1,
    'current public disablement does not erase already authorized private source facts');
usleep(2000);$expired=(int)floor(microtime(true)*1000)-1;
$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET expires_at_ms=? WHERE id=?')->execute([$expired,$ctx['visitor_return_grant']['grant_id']]);
vrh_check(vp3_profile_analytics_turn_valid_v1($turn,vrh_history(),1,$pdo)
    &&vrh_source($case)['assistance_reason']==='owner_claim_required'
    &&vrh_voice_metric(vrh_voice_calls(),'browser_calls_requested')['value']===1,
    'normal grant expiry preserves completed admission history without granting a fresh public session');
$bad=$turn;$badSnapshot=$snapshot;$badSnapshot['visitor_return']['admitted_at_ms']+=2000;$bad['accepted_json']=json_encode($badSnapshot,JSON_THROW_ON_ERROR);
vrh_check(!vp3_profile_analytics_turn_valid_v1($bad,vrh_history(),1,$pdo),'a returned-turn marker from another second cannot certify the saved message');
$bad=$turn;$bad['credential_hash']=str_repeat('0',64);
vrh_check(!vp3_profile_analytics_turn_valid_v1($bad,vrh_history(),1,$pdo),'an unrelated browser credential cannot inherit saved return authority');
$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET visitor_auth_revision=? WHERE public_id=?')->execute([str_repeat('0',64),$call['public_id']]);
$voice=vrh_voice_calls();
vrh_check(vrh_voice_metric($voice,'browser_calls_requested')['coverage']==='partial'
    &&vp3_profile_voice_owner_view_v1($pdo,pa3_owner(),$conversation,[])['voice_timeline']['calls']===[],
    'a phone receipt with changed admitted member revision becomes unknown and loses owner links');
$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET visitor_auth_revision=? WHERE public_id=?')->execute([$call['visitor_auth_revision'],$call['public_id']]);
$pdo->prepare('UPDATE profile_visitor_reply_grants_v1 SET revoked_at_ms=? WHERE id=?')->execute([$snapshot['visitor_return']['admitted_at_ms'],$ctx['visitor_return_grant']['grant_id']]);
vrh_check(!vp3_profile_analytics_turn_valid_v1($turn,vrh_history(),1,$pdo),'a grant revoked at admission cannot certify a historical returned turn');
vrh_check(vp3_profile_visitor_replies_source_v1($pdo,1,$cid)['binding']['credential_hash']===$binding['credential_hash']
    &&$GLOBALS['pa3cProviderCalls']===[]&&$GLOBALS['pa3ModelCalls']===[],
    'history reads preserve the original binding and perform no media or model transport work');

echo 'PROFILE_VISITOR_REPLIES_HISTORY_V1=PASS ('.$historyChecks.' checks; '.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).')'.PHP_EOL;
