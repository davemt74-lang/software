<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/includes/phone-test-mode-conversation-v1.php';
$pdo->exec('DELETE FROM vp3_phone_test_runs_v1;DELETE FROM vp3_phone_test_tabs_v1');
$input=$make();$input['conversation']=true;
test_reject(fn()=>vp3_phone_test_arm_v1($pdo,$u,array_replace($input,['conversation'=>'true']),$now),'test conversation requires an explicit boolean choice');
$id=vp3_phone_test_arm_v1($pdo,$u,$input,$now)['test_id'];vp3_phone_test_tick_v1($pdo,$now+30,$edges);
$form=['AccountSid'=>setting('phone_twilio_account_sid'),'CallSid'=>'CA'.str_repeat('c',32),'To'=>'+16025550999','From'=>'+16025550101'];
$sign=static function(string $event,array $body)use(&$id):string{return vp3_phone_sms_twilio_signature_v110(vp3_phone_test_callback_url_v1($id,$event),$body,'carrier-auth-token-fixture');};
$hook=static function(string $event,array $body,int $at)use($pdo,&$id,$sign):array{return vp3_phone_test_webhook_v1($pdo,$id,$event,$body,$sign($event,$body),$at);};
$pending=vp3_phone_test_row_v1($pdo,1,$id);c(!vp3_phone_test_image_can_claim_v1($pending,$now+31)&&vp3_phone_test_image_can_claim_v1($pending,$now+241),'dedicated test runner reserves active-call time for speech with a bounded carrier-timeout fallback');
$answer=$hook('answer',$form,$now+31);
c($answer['status']===200&&str_contains($answer['xml'],'<Gather input="speech"')&&str_contains($answer['xml'],'event=turn1'),'signed answer opens a speech window only for the opted-in test');
$modelCalls=0;$generator=static function(string $prompt,callable $guard)use(&$modelCalls):string{
    $guard();$modelCalls++;$body=json_decode($prompt,true);c(isset($body['speech'],$body['history'],$body['agent_name'])&&!isset($body['account_records']),'conversation model sees only exact-call speech and history');
    return '{"message":"I hear you. <This is a test reply.>"}';
};
$speech=$form+['SpeechResult'=>'Hello, are you listening?'];$queued=$hook('turn1',$speech,$now+32);
c(str_contains($queued['xml'],'<Redirect')&&$modelCalls===0,'speech callback queues the native job without model I/O');
$hook('turn1',$speech,$now+33);
test_reject(fn()=>$hook('turn1',array_replace($speech,['SpeechResult'=>'Changed replay']),$now+33),'changed speech replay cannot replace a queued test turn');
test_reject(fn()=>$hook('turn3',$speech,$now+33),'skipping a test turn is rejected');
test_reject(fn()=>vp3_phone_test_webhook_v1($pdo,$id,'turn1',$speech,'invalid',$now+33),'unsigned speech cannot queue an inference');
$foreign=array_replace($speech,['To'=>'+16025550000']);test_reject(fn()=>$hook('turn1',$foreign,$now+33),'signed speech cannot change the test recipient');
vp3_phone_test_tick_v1($pdo,$now+34,$edges+['conversation_model'=>$generator]);vp3_phone_test_tick_v1($pdo,$now+35,$edges+['conversation_model'=>$generator]);
$reply=$hook('reply1',$form,$now+36);
c($modelCalls===1&&str_contains($reply['xml'],'&lt;This is a test reply.&gt;')&&str_contains($reply['xml'],'event=turn2'),'real worker prepares one escaped reply and the next speech window');
$view=vp3_phone_test_view_v1($pdo,vp3_phone_test_row_v1($pdo,1,$id),$now+36);
c($view['conversation_enabled']&&!isset($view['result']['voice_turns'])&&!str_contains(json_encode($view),'are you listening'),'copied status excludes the private transcript and model reply');
for($step=2;$step<=3;$step++){
    $hook('turn'.$step,$form+['SpeechResult'=>'Continue this test '.$step],$now+36+$step);
    vp3_phone_test_tick_v1($pdo,$now+40+$step,$edges+['conversation_model'=>$generator]);
    $reply=$hook('reply'.$step,$form,$now+45+$step);
}
c($modelCalls===3&&!str_contains($reply['xml'],'<Gather')&&str_contains($reply['xml'],'<Hangup'),'conversation ends after three approved turns');
c(!vp3_phone_test_voice_event_v1('turn4')&&!vp3_phone_test_voice_event_v1('reply0'),'unknown and excess callback steps are refused');
$done=$form+['CallStatus'=>'completed'];$hook('status',$done,$now+50);
test_reject(fn()=>$hook('reply3',$form,$now+51),'terminal carrier call cannot replay private speech');
// A changed permission during inference withholds the reply, without a second model attempt.
$pdo->exec('DELETE FROM vp3_phone_test_runs_v1');$input['request_id']=bin2hex(random_bytes(16));
$id=vp3_phone_test_arm_v1($pdo,$u,$input,$now)['test_id'];vp3_phone_test_tick_v1($pdo,$now+30,$edges);$hook('answer',$form,$now+31);$hook('turn1',$speech,$now+32);
$revoke=static function(string $prompt,callable $guard)use($pdo,&$modelCalls):string{$guard();$modelCalls++;$pdo->exec("UPDATE users SET role='member' WHERE id=1");return '{"message":"Must be withheld"}';};
vp3_phone_test_conversation_tick_v1($pdo,$now+33,$revoke);$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
$r=json_decode(vp3_phone_test_row_v1($pdo,1,$id)['result_json'],true);
c($r['conversation']==='withheld'&&!isset($r['voice_turns'][1]['reply']),'revocation while model is running prevents publication of its result');
$before=$modelCalls;vp3_phone_test_conversation_tick_v1($pdo,$now+34,$generator);c($modelCalls===$before,'withheld model turn is never automatically repeated');
// Greeting-only stays compatible and an unconsented call cannot gain speech access.
$pdo->exec('DELETE FROM vp3_phone_test_runs_v1');$input=$make();$id=vp3_phone_test_arm_v1($pdo,$u,$input,$now)['test_id'];vp3_phone_test_tick_v1($pdo,$now+30,$edges);
$answer=$hook('answer',$form,$now+31);
c(str_contains($answer['xml'],'greeting-only')&&!str_contains($answer['xml'],'<Gather'),'existing greeting-only tests retain their exact call mode');
test_reject(fn()=>$hook('turn1',$speech,$now+32),'greeting-only grant cannot be upgraded by a signed speech callback');
