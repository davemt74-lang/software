<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-browser-phone-v1.php';
require_once dirname(__DIR__).'/includes/profile-browser-voice-v1.php';
require_once dirname(__DIR__).'/includes/profile-browser-voice-owner-v1.php';

function profile_voice_start_fixture_v1(int $visitor=0,int $cid=0): array
{
    $p=db();$ctx=pa3_context($visitor);
    $p->exec("INSERT INTO phone_voice_modes_v140(phone_number_id,owner_user_id,agent_id,mode) VALUES(61,1,8,'conversation')");
    $prepared=vp3_profile_browser_phone_prepare_v1($p,$ctx,profile_phone_fixture_input_v1('voice-test',$cid));
    [$xml,$form]=profile_phone_fixture_voice_v1($prepared,'voice-test');
    pa3_check(str_contains($xml,'Fixture Public Guide')&&!str_contains($xml,'Other Guide'),'Profile greeting identifies the public Agent while retaining separate Phone assignment');
    return ['prepared'=>$prepared,'form'=>$form,'call'=>vp3_profile_browser_phone_row_v1($p,$prepared['call']['id']),'ctx'=>$ctx];
}
function profile_voice_turn_fixture_v1(array $fixture,string $question='What are the public hours?',int $step=1,?callable $generator=null): array
{
    $form=$fixture['form']+['SpeechResult'=>$question];$callback=vp3_phone_voice_callback_url_v130();
    $generator??=static fn($q,$h,$c,$u,$s,$control)=>ai_generate_chat_response($q,$h,$c,$u,$s,$control);
    return vp3_phone_voice_turn_v140(db(),$form,vp3_phone_sms_twilio_signature_v110(vp3_phone_voice_turn_url_v140($callback,$step),$form,'profile-phone-carrier-fixture'),$callback,'profile-phone-carrier-fixture',(string)setting('phone_twilio_account_sid'),$step,$generator);
}
function profile_voice_map_fixture_v1(array $fixture,int $step=1): array
{return vp3_profile_browser_voice_row_v1(db(),$fixture['call']['public_id'],$step)??throw new RuntimeException('Missing exact voice turn.');}
function profile_voice_policy_fixture_v1(string $mode): void
{
    $p=db();vp3_profile_handoff_atomic_pa3($p,static function()use($p,$mode){$policy=vp3_profile_response_settings_v1($p,1,true);vp3_profile_response_settings_save_v1($p,1,$mode,(int)$policy['revision']);});
}

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();
pa3_check(pa3_count('profile_browser_phone_events_v1',"event_kind='prepared'")===1&&pa3_count('profile_browser_phone_events_v1',"event_kind='agent_routed'")===1&&pa3_count('profile_browser_phone_events_v1',"event_kind='connected'")===0,'requested and routed evidence cannot invent a connected carrier call');
profile_phone_fixture_parent_v1($f['form']['CallSid'],'in-progress','0');
$e=$pdo->query("SELECT * FROM profile_browser_phone_events_v1 WHERE event_kind='connected'")->fetch(PDO::FETCH_ASSOC);
profile_phone_fixture_parent_v1($f['form']['CallSid'],'in-progress','0');
pa3_check($e!==false&&pa3_count('profile_browser_phone_events_v1',"event_kind='connected'")===1&&$e===$pdo->query("SELECT * FROM profile_browser_phone_events_v1 WHERE event_kind='connected'")->fetch(PDO::FETCH_ASSOC),'exact signed parent connected evidence is immutable across retries');
$GLOBALS['pa3ModelHook']=static function(){pa3_check(!db()->inTransaction(),'carrier inference executes outside all SQL transactions');pa3_check(vp3_ai_budget_remaining_v1()!==null&&vp3_ai_budget_remaining_v1()<=10,'admission and Knowledge retrieval share the ten-second inference deadline');};
$reply=profile_voice_turn_fixture_v1($f);$map=profile_voice_map_fixture_v1($f);$turn=vp3_profile_handoff_row_pa3($pdo,(int)$map['handoff_turn_id']);
pa3_check($reply['accepted']&&str_contains($reply['twiml'],'PA3 approved public answer')&&$map['state']==='answered','a supported spoken question is answered and recorded in its exact Profile conversation');
pa3_check(count($GLOBALS['pa3ModelCalls'])===1&&$GLOBALS['pa3HomeCalls']===[],'one voice turn invokes one model and never HomeServer inference');
$used=$GLOBALS['pa3ModelCalls'][0];$encoded=json_encode($used);
pa3_check($used['scope']==='profile_agent'&&(int)$used['control']['profile_agent_id']===7&&$used['control']['profile_answer_contract']==='vp3.profile-answer.v1'&&$used['control']['profile_voice_call_id']===$f['call']['public_id']&&$used['control']['profile_voice_step']===1&&$used['control']['profile_voice_conversation_id']===(int)$f['call']['conversation_id'],'bounded dispatch retains Profile identity, structured disposition and exact call/step/conversation billing key');
pa3_check(str_contains($encoded,'Public hours are Monday')&&!str_contains($encoded,'PRIVATE_KNOWLEDGE_SECRET')&&!str_contains($encoded,'FOREIGN_KNOWLEDGE_SECRET')&&!str_contains($encoded,'PRIVATE_CHAT_SECRET')&&!str_contains($encoded,'Home hours are Tuesday'),'voice shares existing public Knowledge Access without private Chat, foreign Knowledge or HomeServer retrieval');
pa3_check($turn['state']==='replied'&&(int)$turn['answer_message_id']===(int)$map['answer_message_id']&&pa3_count('agent_workflow_receipts',"run_id=".(int)$turn['run_id']." AND status='completed'")===1,'spoken answer closes the real PA3 turn through a canonical workflow receipt');
$q=$pdo->prepare('SELECT context_json FROM profile_agent_messages WHERE id=?');$q->execute([(int)$map['answer_message_id']]);$answerContext=json_decode((string)$q->fetchColumn(),true);
pa3_check($answerContext['profile_voice']===vp3_profile_browser_voice_marker_v1($f['call'],1)&&$answerContext['source_dependencies']===json_decode($map['source_dependencies_json'],true),'timeline markers and stored source dependencies bind the exact answer');
$GLOBALS['pa3ModelHook']=null;$duplicate=profile_voice_turn_fixture_v1($f);
pa3_check($duplicate===$reply&&count($GLOBALS['pa3ModelCalls'])===1&&pa3_count('profile_browser_voice_turns_v1')===1&&pa3_count('phone_voice_turns_v140')===1,'exact signed step retry replays the authorized result without another paid attempt or message');
pa3_check(!profile_voice_turn_fixture_v1($f,'A changed replay')['accepted']&&!profile_voice_turn_fixture_v1($f,'Skipped step',3)['accepted']&&count($GLOBALS['pa3ModelCalls'])===1,'changed and future carrier steps cannot infer or overwrite a saved turn');
$second=profile_voice_turn_fixture_v1($f,'Does that answer apply next week?',2);
pa3_check($second['accepted']&&str_contains(json_encode($GLOBALS['pa3ModelCalls'][1]['history']),'PA3 approved public answer'),'a later spoken turn receives the earlier authorized Profile answer in history');
pa3_check(!profile_voice_turn_fixture_v1($f)['accepted']&&count($GLOBALS['pa3ModelCalls'])===2,'an older out-of-order step cannot replay after a later turn');
profile_phone_fixture_parent_v1($f['form']['CallSid'],'completed','14');$terminal=$pdo->query("SELECT * FROM profile_browser_phone_events_v1 WHERE event_kind='terminal'")->fetch(PDO::FETCH_ASSOC);
profile_phone_fixture_parent_v1($f['form']['CallSid'],'failed','0');
pa3_check((int)$terminal['duration_seconds']===14&&$terminal===$pdo->query("SELECT * FROM profile_browser_phone_events_v1 WHERE event_kind='terminal'")->fetch(PDO::FETCH_ASSOC)&&pa3_count('profile_browser_phone_events_v1',"event_kind='owner_answered'")===0,'terminal evidence is monotonic and Agent routing never counts as owner pickup');
$textCtx=pa3_context();$history=vp3_profile_agent_public_history_v1($pdo,$textCtx,(int)$f['call']['conversation_id']);
pa3_check(str_contains(json_encode($history['messages']),'Does that answer apply next week?')&&str_contains(json_encode($history['messages']),'PA3 approved public answer'),'authorized spoken questions and answers are available to following Profile text turns');

profile_phone_fixture_reset_v1();$text=pa3_admit('Please remember this public text question.');$f=profile_voice_start_fixture_v1(0,(int)$text['conversation_id']);
$GLOBALS['pa3ModelHook']=static function()use($text){$claim=agent_job_claim_run_v1900(db(),pa3_owner(),(int)pa3_turn($text)['run_id'],'cloud','competing-text-worker');pa3_check($claim===null,'ordinary text worker cannot claim while the signed Profile call holds the conversation');};
profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;
pa3_check(str_contains(json_encode($GLOBALS['pa3ModelCalls'][0]['history']),'Please remember this public text question.'),'spoken turn reads the previously admitted public text history');

profile_phone_fixture_reset_v1();profile_voice_policy_fixture_v1('user_responses');$f=profile_voice_start_fixture_v1();
$reply=profile_voice_turn_fixture_v1($f);$map=profile_voice_map_fixture_v1($f);
pa3_check($reply['accepted']&&str_contains($reply['twiml'],'Submitted to Fixture Owner. Waiting for a response.')&&$GLOBALS['pa3ModelCalls']===[]&&$GLOBALS['pa3HomeCalls']===[],'User responses speaks the canonical submitted/waiting receipt without model work');
pa3_check($map['state']==='submitted'&&(int)$map['owner_request_id']>0&&pa3_count('profile_agent_owner_requests_v1',"status='waiting' AND reason='user_responses'")===1&&pa3_count('profile_agent_messages',"sender_type='agent'")===0,'User responses creates one real owner request and no synthetic Agent answer');
pa3_check(profile_voice_turn_fixture_v1($f)===$reply&&pa3_count('profile_agent_owner_requests_v1')===1&&$GLOBALS['pa3ModelCalls']===[],'lost waiting-receipt acknowledgment replays the exact signed step before carrier termination without another request');
pa3_check(!profile_voice_turn_fixture_v1($f,'An altered closing question')['accepted']&&pa3_count('profile_agent_owner_requests_v1')===1&&$GLOBALS['pa3ModelCalls']===[],'a changed final submitted question cannot reuse the waiting receipt or create another request');
pa3_check(!profile_voice_turn_fixture_v1($f,'A later question',2)['accepted'],'a final submitted voice turn cannot admit a later paid question while waiting for carrier termination');
profile_phone_fixture_parent_v1($f['form']['CallSid']);
pa3_check(!profile_voice_turn_fixture_v1($f)['accepted'],'actual parent termination fences even an otherwise exact submitted-receipt replay');
pa3_check(vp3_profile_handoff_thread_pa3($pdo,1,(int)$f['call']['conversation_id'])['mode']==='owner_waiting','ending the media hold preserves owner waiting and cannot wake a competing text response');
$turn=vp3_profile_handoff_row_pa3($pdo,(int)$map['handoff_turn_id']);$owned=vp3_profile_handoff_owner_action_pa3($pdo,pa3_owner(),pa3_action_input($turn,'reply',['message'=>'The owner confirms Monday hours.']));
pa3_check((int)$owned['message_id']>0&&pa3_count('profile_agent_owner_requests_v1',"status='answered' AND reply_message_id=".(int)$owned['message_id'])===1,'the existing owner reply settles the exact spoken question for Knowledge review');

foreach(['knowledge_gap'=>['ok'=>true,'answer'=>'{"disposition":"needs_owner","answer":"Missing details"}'],'service_unavailable'=>['ok'=>false],'quota_exhausted'=>['ok'=>false,'quota_exhausted'=>true]] as $reason=>$result){
    profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();$GLOBALS['pa3ModelResult']=$result;$reply=profile_voice_turn_fixture_v1($f);$map=profile_voice_map_fixture_v1($f);
    pa3_check($reply['accepted']&&str_contains($reply['twiml'],'Waiting for a response.')&&$map['state']==='submitted'&&pa3_count('profile_agent_owner_requests_v1',"reason='$reason' AND status='waiting'")===1&&count($GLOBALS['pa3ModelCalls'])===1,$reason.' creates one durable owner request after at most one inference attempt');
}

// The carrier callback never inherits the browser account making this request.
profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1(2);pa3_context(3,'f');
$reply=profile_voice_turn_fixture_v1($f);$map=profile_voice_map_fixture_v1($f);
$q=$pdo->prepare('SELECT sender_user_id FROM profile_agent_messages WHERE id=?');$q->execute([(int)$map['visitor_message_id']]);
pa3_check($reply['accepted']&&(int)$q->fetchColumn()===2,'signed carrier continuation uses the original member admission despite an unrelated current browser account');
$pdo->exec("UPDATE users SET password_hash='revoked' WHERE id=2");
pa3_check(!profile_voice_turn_fixture_v1($f)['accepted']&&count($GLOBALS['pa3ModelCalls'])===1,'member authentication revocation also fences a previously paid answer replay');

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();$reply=profile_voice_turn_fixture_v1($f);
$pdo->exec("UPDATE user_data_policies SET profile_agent_allowed=0 WHERE owner_user_id=1 AND resource_type='knowledge'");
pa3_check(!profile_voice_turn_fixture_v1($f)['accepted']&&count($GLOBALS['pa3ModelCalls'])===1,'revoked Knowledge Access prevents replay of a cached spoken answer');
$history=vp3_profile_agent_public_history_v1($pdo,pa3_context(),(int)$f['call']['conversation_id']);
pa3_check(!str_contains(json_encode($history['messages']),'PA3 approved public answer'),'the same revoked voice answer is excluded from future text history');

foreach(['Knowledge revoked'=>static fn()=>db()->exec("UPDATE user_data_policies SET profile_agent_allowed=0 WHERE resource_type='knowledge'"),
    'User responses selected'=>static fn()=>profile_voice_policy_fixture_v1('user_responses'),
    'Explicit job pause'=>static fn()=>db()->exec("UPDATE agent_workflow_runs SET pause_requested_at=UTC_TIMESTAMP() WHERE status='executing'")] as $label=>$revoke){
    profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();$GLOBALS['pa3ModelHook']=$revoke;
    $reply=profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;$map=profile_voice_map_fixture_v1($f);
    pa3_check(!str_contains((string)($reply['twiml']??''),'PA3 approved public answer')&&$map['state']==='submitted'&&pa3_count('profile_agent_messages',"sender_type='agent'")===0&&pa3_count('profile_agent_owner_requests_v1',"status='waiting'")===1,$label.' during inference suppresses model disclosure and retains a real owner request');
}
foreach(['Profile publication'=>static fn()=>db()->exec('UPDATE user_profiles SET is_public=0 WHERE user_id=1'),
    'Profile agent'=>static fn()=>db()->exec('UPDATE user_agents SET is_active=0 WHERE id=7'),
    'Phone assignment'=>static fn()=>db()->exec('UPDATE phone_cloud_numbers_v100 SET agent_id=7 WHERE id=61'),
    'Owner permission'=>static fn()=>db()->exec("DELETE FROM role_permissions WHERE permission_key='profile_chat.access'"),
    'Carrier ending'=>static function(){$id=db()->query('SELECT public_id FROM profile_browser_phone_calls_v1 LIMIT 1')->fetchColumn();db()->prepare('UPDATE profile_browser_phone_calls_v1 SET end_requested_ms=? WHERE public_id=?')->execute([vp3_profile_browser_phone_now_v1(),$id]);}] as $label=>$revoke){
    profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();$GLOBALS['pa3ModelHook']=$revoke;
    $reply=profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;$map=profile_voice_map_fixture_v1($f);
    pa3_check(empty($reply['accepted'])&&$map['state']===($label==='Carrier ending'?'submitted':'suppressed')&&pa3_count('profile_agent_messages',"sender_type='agent'")===0&&count($GLOBALS['pa3ModelCalls'])===1,$label.' revoked during inference cannot publish or speak a stale answer');
    if($label==='Carrier ending'){
        profile_phone_fixture_parent_v1($f['form']['CallSid']);
        pa3_check(pa3_count('profile_agent_owner_requests_v1',"status='waiting'")===1&&vp3_profile_handoff_thread_pa3($pdo,1,(int)$f['call']['conversation_id'])['mode']==='owner_waiting','an explicit mid-inference end preserves the accepted question for owner response after media settles');
    }
}

foreach(['claim','reply'] as $operation){
    profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();
    $GLOBALS['pa3ModelHook']=static function()use($f,$operation){$map=profile_voice_map_fixture_v1($f);$turn=vp3_profile_handoff_row_pa3(db(),(int)$map['handoff_turn_id']);vp3_profile_handoff_owner_action_pa3(db(),pa3_owner(),pa3_action_input($turn,$operation,['message'=>'Owner wins this response.']));};
    $reply=profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;$map=profile_voice_map_fixture_v1($f);
    pa3_check(!str_contains((string)($reply['twiml']??''),'PA3 approved public answer')&&pa3_count('profile_agent_messages',"sender_type='agent'")===0&&vp3_profile_handoff_thread_pa3($pdo,1,(int)$f['call']['conversation_id'])['mode']==='owner','owner '.$operation.' during inference wins without a competing Agent answer');
    if($operation==='claim')pa3_check($map['state']==='submitted'&&pa3_count('profile_agent_owner_requests_v1',"status='waiting'")===1,'owner claim retains the unanswered voice question as one request');
    else pa3_check($map['state']==='suppressed'&&pa3_count('profile_agent_owner_requests_v1',"status='waiting'")===0&&pa3_count('profile_agent_messages',"sender_type='owner' AND message='Owner wins this response.'")===1,'owner reply suppresses the obsolete model and does not create a false waiting request');
}

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();
$GLOBALS['pa3ModelHook']=static function()use($f){
    db()->prepare("INSERT INTO profile_calls_pa3c(owner_user_id,profile_agent_id,profile_session_id,conversation_id,visitor_user_id,credential_hash,authority_json,public_id,room_name,owner_identity,visitor_identity,provider_snapshot,provider_config_fingerprint,mode,offered_by,state,offer_expires_at_ms,created_at_ms,updated_at_ms) VALUES(1,7,?,?,0,?,'{}',?,'fixture-native-room','owner','visitor','{}',?,'audio','owner','active',?,?,?)")
        ->execute([(int)$f['call']['profile_session_id'],(int)$f['call']['conversation_id'],$f['call']['credential_hash'],md5('native-takeover'),str_repeat('a',64),vp3_profile_browser_phone_now_v1()+30000,vp3_profile_browser_phone_now_v1(),vp3_profile_browser_phone_now_v1()]);
};
$reply=profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;
pa3_check(empty($reply['accepted'])&&profile_voice_map_fixture_v1($f)['state']==='suppressed'&&pa3_count('profile_agent_messages',"sender_type='agent'")===0,'native media takeover fences Profile voice even before any text responder projection changes');

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();$inner=null;
$GLOBALS['pa3ModelHook']=static function()use($f,&$inner){$inner=profile_voice_turn_fixture_v1($f);};
$reply=profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;
pa3_check($inner['accepted']&&!str_contains($inner['twiml'],'PA3 approved public answer')&&profile_voice_map_fixture_v1($f)['state']==='answered'&&count($GLOBALS['pa3ModelCalls'])===1,'concurrent processing retry cannot duplicate inference, messages or canonical workflow execution');

foreach(['stale retry','terminal callback'] as $recovery){
    profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();
    $GLOBALS['pa3ModelHook']=static function()use($f,$recovery){
        if($recovery==='stale retry'){db()->prepare('UPDATE profile_browser_voice_turns_v1 SET created_at_ms=? WHERE call_id=?')->execute([vp3_profile_browser_phone_now_v1()-16000,$f['call']['public_id']]);profile_voice_turn_fixture_v1($f);}
        else profile_phone_fixture_parent_v1($f['form']['CallSid'],'completed','2');
    };
    $reply=profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;$map=profile_voice_map_fixture_v1($f);
    pa3_check($map['state']==='submitted'&&pa3_count('profile_agent_owner_requests_v1',"status='waiting' AND reason='service_unavailable'")===1&&pa3_count('profile_agent_messages',"sender_type='agent'")===0&&count($GLOBALS['pa3ModelCalls'])===1,$recovery.' recovers the accepted question exactly once and fences the original late model result');
    profile_phone_fixture_parent_v1($f['form']['CallSid'],'completed','2');
    pa3_check(vp3_profile_handoff_thread_pa3($pdo,1,(int)$f['call']['conversation_id'])['mode']==='owner_waiting'&&pa3_count('profile_agent_owner_requests_v1')===1,$recovery.' leaves text paused until an explicit owner response');
}

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();$budgetObserved=false;
$pdo->beforeSql=static function($sql,$p)use(&$budgetObserved){if(str_contains($sql,'FROM knowledge_items')){$budgetObserved=vp3_ai_budget_remaining_v1()!==null;$GLOBALS['VP3_AI_INFERENCE_BUDGET_V1']['deadline']=hrtime(true)/1e9-1;$p->beforeSql=null;}};
$reply=profile_voice_turn_fixture_v1($f);$pdo->beforeSql=null;
pa3_check($budgetObserved&&$GLOBALS['pa3ModelCalls']===[]&&profile_voice_map_fixture_v1($f)['state']==='submitted'&&vp3_ai_budget_remaining_v1()===null,'Knowledge preparation consumes the shared deadline and an expired budget submits to the owner without provider dispatch');

// Ordinary PSTN calls still use the isolated Phone persona, regardless of Profile mode.
profile_phone_fixture_reset_v1();profile_voice_policy_fixture_v1('user_responses');$pdo->exec("INSERT INTO phone_voice_modes_v140(phone_number_id,owner_user_id,agent_id,mode) VALUES(61,1,8,'conversation')");
$callback=vp3_phone_voice_callback_url_v130();$form=['AccountSid'=>(string)setting('phone_twilio_account_sid'),'CallSid'=>'CA'.md5('ordinary-voice'),'From'=>'+16025550999','To'=>'+16025550101','Direction'=>'inbound'];
$routed=vp3_phone_voice_incoming_v130($pdo,$form,vp3_phone_sms_twilio_signature_v110($callback,$form,'profile-phone-carrier-fixture'),$callback,'profile-phone-carrier-fixture',(string)setting('phone_twilio_account_sid'));
pa3_check($routed['accepted']&&str_contains($routed['twiml'],'Other Guide')&&!str_contains($routed['twiml'],'Fixture Public Guide'),'unlinked ordinary PSTN keeps its independently assigned Phone Agent');
$speech=$form+['SpeechResult'=>'What can this line help with?'];$result=vp3_phone_voice_turn_v140($pdo,$speech,vp3_phone_sms_twilio_signature_v110(vp3_phone_voice_turn_url_v140($callback,1),$speech,'profile-phone-carrier-fixture'),$callback,'profile-phone-carrier-fixture',(string)setting('phone_twilio_account_sid'),1);
pa3_check($result['accepted']&&$GLOBALS['pa3ModelCalls'][0]['scope']==='phone_voice'&&$GLOBALS['pa3ModelCalls'][0]['context']===[]&&pa3_count('profile_browser_voice_turns_v1')===0&&pa3_count('profile_agent_owner_requests_v1')===0,'general Phone scope has no Profile Knowledge, Profile response policy or Profile messages');

foreach([0,2,3] as $visitor){
    profile_phone_fixture_reset_v1();$pdo->exec("UPDATE user_data_policies SET audience_scope='connections' WHERE resource_type='knowledge'");$pdo->exec("INSERT INTO user_relationships VALUES(1,2,'connection','accepted')");
    $f=profile_voice_start_fixture_v1($visitor);profile_voice_turn_fixture_v1($f);$context=json_encode($GLOBALS['pa3ModelCalls'][0]['context']);
    pa3_check(str_contains($context,'Public hours are Monday')===($visitor===2),'Connections Knowledge audience is evaluated against saved voice visitor '.$visitor.' using current relationships');
    if($visitor===2){$pdo->exec('DELETE FROM user_relationships');pa3_check(!profile_voice_turn_fixture_v1($f)['accepted'],'relationship revocation also withdraws a saved connection-scoped spoken answer');}
}

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();
$GLOBALS['pa3ModelHook']=static function()use($f){$map=profile_voice_map_fixture_v1($f);$turn=vp3_profile_handoff_row_pa3(db(),(int)$map['handoff_turn_id']);pa3_check(agent_job_claim_run_v1900(db(),pa3_owner(),(int)$turn['run_id'],'cloud','competing-same-turn')===null,'generic worker cannot claim the already-leased exact voice PA3 job');};
profile_voice_turn_fixture_v1($f);$GLOBALS['pa3ModelHook']=null;
pa3_check(!profile_voice_turn_fixture_v1($f,'goodbye',3)['accepted']&&!profile_voice_turn_fixture_v1($f,'',1)['accepted'],'future goodbye and old timeout cannot terminate or reroute the current voice conversation');
$bye=profile_voice_turn_fixture_v1($f,'goodbye',2);
pa3_check($bye['accepted']&&str_contains($bye['twiml'],'Goodbye.')&&count($GLOBALS['pa3ModelCalls'])===1&&pa3_count('profile_browser_voice_turns_v1')===1,'current-step goodbye ends transport without inventing another question or paid turn');

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();$quiet=profile_voice_turn_fixture_v1($f,'');
pa3_check($quiet['accepted']&&str_contains($quiet['twiml'],'<Record ')&&vp3_profile_browser_phone_row_v1($pdo,$f['call']['public_id'])['route_kind']==='voicemail'&&pa3_count('profile_browser_phone_events_v1',"event_kind='voicemail_routed'")===1&&$GLOBALS['pa3ModelCalls']===[],'current speech timeout uses existing bounded voicemail with truthful route evidence and no model request');

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();
$pdo->afterSql=static function($sql,$p){if(str_starts_with($sql,'INSERT INTO agent_workflow_receipts ')){$p->afterSql=null;$p->exec("UPDATE user_data_policies SET profile_agent_allowed=0 WHERE resource_type='knowledge'");}};
$reply=profile_voice_turn_fixture_v1($f);$pdo->afterSql=null;
pa3_check(profile_voice_map_fixture_v1($f)['state']==='submitted'&&pa3_count('profile_agent_messages',"sender_type='agent'")===0&&pa3_count('agent_workflow_receipts',"status='completed'")===0&&count($GLOBALS['pa3ModelCalls'])===1,'a late source change during receipt SQL rolls back answer and completion before the disclosure boundary');

profile_phone_fixture_reset_v1();$f=profile_voice_start_fixture_v1();
for($step=1;$step<=8;$step++)$last=profile_voice_turn_fixture_v1($f,'Public hours question '.$step,$step);
pa3_check($last['accepted']&&str_contains($last['twiml'],'PA3 approved public answer')&&str_contains($last['twiml'],'<Hangup')&&!str_contains($last['twiml'],'step=9')&&count($GLOBALS['pa3ModelCalls'])===8&&pa3_count('profile_browser_voice_turns_v1',"state='answered'")===8,'eighth admitted answer ends the bounded voice conversation while retaining every exact answered turn');
pa3_check(profile_voice_turn_fixture_v1($f,'Public hours question 8',8)===$last&&count($GLOBALS['pa3ModelCalls'])===8&&pa3_count('agent_workflow_receipts',"status='completed'")===8,'lost eighth-answer acknowledgment replays the final saved answer without a ninth model attempt');
pa3_check(!profile_voice_turn_fixture_v1($f,'An altered eighth question',8)['accepted']&&count($GLOBALS['pa3ModelCalls'])===8,'altered final speech cannot borrow the saved eighth answer');
$ninthRejected=false;try{profile_voice_turn_fixture_v1($f,'A ninth question',9);}catch(InvalidArgumentException){$ninthRejected=true;}
pa3_check($ninthRejected&&count($GLOBALS['pa3ModelCalls'])===8&&pa3_count('profile_browser_voice_turns_v1')===8,'a closing eighth answer cannot admit step nine before carrier termination');
profile_phone_fixture_parent_v1($f['form']['CallSid']);
pa3_check(!profile_voice_turn_fixture_v1($f,'Public hours question 8',8)['accepted'],'verified parent termination withdraws final-answer replay authority');

echo 'PROFILE_BROWSER_VOICE_V1=PASS ('.$GLOBALS['checks']." checks)\n";
