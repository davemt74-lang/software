<?php
declare(strict_types=1);

// Production broker, prompt, reservation and physical-dispatch fence. Only cURL
// is simulated: no carrier call, provider request or real account debit occurs.
require __DIR__.'/agent-connection-gmail-inbox-initial-summary-v1.php';
require_once __DIR__.'/../includes/profile-voice-inference-v1.php';

function vp3_agent_runtime_preference_readonly_v420(PDO $pdo,int $owner,int $agent): array
{
    if($owner!==1||$agent!==7)throw new RuntimeException('Wrong Profile identity.');
    $GLOBALS['profileVoicePreferenceReads']=($GLOBALS['profileVoicePreferenceReads']??0)+1;
    return ['effective_preference'=>!empty($GLOBALS['profileVoicePreferenceChanged'])
        &&$GLOBALS['profileVoicePreferenceReads']>1?'homeserver_only':'vp3_cloud'];
}
$voiceChecks=0;
function voice_infer_check(bool $ok,string $label): void
{global $voiceChecks;if(!$ok)throw new RuntimeException($label);++$voiceChecks;echo 'PASS Profile voice inference: '.$label.PHP_EOL;}

$GLOBALS['gmailSummaryScenario']='profile_voice';
$pdo->exec("DELETE FROM user_llm_preferences; DELETE FROM user_llm_credentials");
vp3_ai_service_save_model_v1($pdo,'openai','fixture-model','Fixture',['conversation','initiative']);
vp3_ai_service_save_model_v1($pdo,'anthropic','fixture-model','Fixture fallback',['conversation','initiative']);
vp3_ai_service_save_route_v1($pdo,'conversation',['provider'=>'openai','model'=>'fixture-model'],['provider'=>'anthropic','model'=>'fixture-model']);
$control=['surface'=>'profile_agent','profile_owner_user_id'=>1,'profile_agent_id'=>7,'profile_agent_name'=>'Profile guide',
    'profile_owner_name'=>'Owner','profile_instructions'=>'Use my approved show schedule.',
    'profile_answer_contract'=>'vp3.profile-answer.v1','profile_voice_call_id'=>str_repeat('a',32),
    'profile_voice_step'=>1,'profile_voice_conversation_id'=>11];
$history=[['role'=>'user','message'=>'Earlier public text question.'],['role'=>'assistant','message'=>'Earlier approved Profile answer.']];
$context=[['source'=>'knowledge:81','title'=>'Approved schedule','text'=>'APPROVED_KNOWLEDGE: the show begins at seven.']];
$send=static function(?Closure $guard=null,array $patch=[])use($history,$context,$owner,$control):array{
    $GLOBALS['profileVoicePreferenceReads']=0;
    return vp3_profile_voice_infer_v1('When does the show begin?',$history,$context,$owner,'profile_agent',array_replace($control,$patch),$guard??static fn()=>true);
};
$before=count($GLOBALS['gmailSummaryDispatch']);$guardChecks=0;
$result=$send(static function()use(&$guardChecks):bool{++$guardChecks;return true;});
$call=end($GLOBALS['gmailSummaryDispatch']);$wire=json_encode($call['payload'],JSON_THROW_ON_ERROR);
$ledger=$pdo->query("SELECT * FROM ai_execution_ledger WHERE service_stage='vp3.profile-browser-voice.v1' ORDER BY id DESC LIMIT 1")->fetch();
voice_infer_check(!empty($result['ok'])&&vp3_profile_answer_parse_v1($result['answer'])['disposition']==='answered'
    &&count($GLOBALS['gmailSummaryDispatch'])===$before+1&&$guardChecks>=2,'one supported structured answer uses one physical provider attempt');
voice_infer_check(str_contains($wire,'Profile guide')&&str_contains($wire,'APPROVED_KNOWLEDGE')
    &&str_contains($wire,'Earlier public text question.')&&str_contains($wire,'Earlier approved Profile answer.')
    &&!str_contains($wire,'private-chat-persona')&&!str_contains($wire,'private-chat-tools')&&!isset($call['payload']['tools']),
    'the Profile identity, permitted Knowledge and same visitor history reach the provider without private Chat enrichment');
voice_infer_check($call['payload']['max_output_tokens']===320&&$call['timeout_ms']>0&&$call['timeout_ms']<=10000
    &&$call['connect_timeout_ms']<=$call['timeout_ms'],'the physical request retains the ten-second deadline and concise output cap');
voice_infer_check($ledger['service_key']==='conversation'&&(int)$ledger['is_background']===0
    &&(int)$ledger['agent_id']===7&&(int)$ledger['conversation_id']===0&&(int)$ledger['cloud_tokens_charged']===140
    &&hash_equals($ledger['service_job_key'],hash('sha256','turn:profile-voice:'.str_repeat('a',32).':11:1')),
    'usage belongs to the exact Profile Agent/call/step without confusing a public conversation with private Chat');
voice_infer_check(vp3_ai_budget_remaining_v1()===null&&ai_v100_service_context()===[],'temporary service and deadline state is restored after the call');

foreach([['profile_voice_call_id'=>'forged'],['profile_voice_step'=>0],['profile_voice_step'=>'1'],
    ['profile_voice_conversation_id'=>0],['profile_owner_user_id'=>2],['profile_agent_id'=>8],
    ['profile_answer_contract'=>'wrong'],['surface'=>'phone_voice']] as $patch){
    $before=count($GLOBALS['gmailSummaryDispatch']);$result=$send(null,$patch);
    voice_infer_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before,'invalid exact Profile/call/step authority cannot dispatch: '.array_key_first($patch));
}
$before=count($GLOBALS['gmailSummaryDispatch']);$ledgerBefore=(int)$pdo->query('SELECT COUNT(*) FROM ai_execution_ledger')->fetchColumn();
$held=false;$result=$send(static function()use($pdo,&$held):bool{
    $held=$held||(int)$pdo->query('SELECT COUNT(*) FROM ai_token_reservations')->fetchColumn()>0;
    return !$held;
});
voice_infer_check($held&&empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before
    &&(int)$pdo->query('SELECT COUNT(*) FROM ai_token_reservations')->fetchColumn()===0
    &&(int)$pdo->query('SELECT COUNT(*) FROM ai_execution_ledger')->fetchColumn()===$ledgerBefore,
    'revocation while reserving usage aborts before dispatch and releases the reservation');
$result=$send(static function():bool{throw new RuntimeException('SECRET source authority changed.');});
voice_infer_check(empty($result['ok'])&&!str_contains(json_encode($result),'SECRET')&&count($GLOBALS['gmailSummaryDispatch'])===$before,
    'a throwing source guard cannot send data or expose a private diagnostic');
$GLOBALS['profileVoicePreferenceChanged']=true;$result=$send();unset($GLOBALS['profileVoicePreferenceChanged']);
voice_infer_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before,
    'changing the Agent compute preference during reservation blocks the paid request');
$GLOBALS['gmailSummaryOnRoute']=static fn()=>['blocked'=>true,'route'=>'none','route_reason'=>'route_check_required'];
$result=$send();unset($GLOBALS['gmailSummaryOnRoute']);
voice_infer_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before,
    'an unverifiable paired HomeServer route cannot silently become Cloud inference');

foreach(['rejected','unknown','empty'] as $scenario){
    $GLOBALS['gmailSummaryScenario']=$scenario;$before=count($GLOBALS['gmailSummaryDispatch']);$result=$send();
    voice_infer_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before+1,
        $scenario.' provider evidence cannot retry transport, a model, or the configured fallback provider');
}
$GLOBALS['gmailSummaryScenario']='profile_voice';$GLOBALS['gmailSummaryExpireReservation']=true;
$before=count($GLOBALS['gmailSummaryDispatch']);$result=$send();unset($GLOBALS['gmailSummaryExpireReservation']);
voice_infer_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before
    &&(int)$pdo->query('SELECT COUNT(*) FROM ai_token_reservations')->fetchColumn()===0,
    'an expired budget after reservation cannot escape into an unbounded physical request');
$pdo->exec("INSERT INTO user_llm_preferences VALUES(1,'own_key','openai'); INSERT INTO user_llm_credentials VALUES(1,'openai','fixture-personal-key','fixture-model')");
$before=count($GLOBALS['gmailSummaryDispatch']);$result=$send();$call=end($GLOBALS['gmailSummaryDispatch']);
$ledger=$pdo->query("SELECT * FROM ai_execution_ledger WHERE service_stage='vp3.profile-browser-voice.v1' ORDER BY id DESC LIMIT 1")->fetch();
voice_infer_check(!empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before+1&&$call['funding']==='own_key'
    &&(int)$ledger['cloud_tokens_charged']===0,'a permitted personal provider uses the same fence without debiting VP3 tokens');

foreach([[],['service'=>'conversation','background'=>true,'agent_id'=>7],['service'=>'conversation','background'=>false,'agent_id'=>8]] as $service){
    $before=count($GLOBALS['gmailSummaryDispatch']);$result=vp3_ai_with_budget_v1(10,static fn()=>ai_v100_with_service_context($service,
        static fn()=>ai_generate_chat_response('question',$history,$context,$owner,'profile_agent',$control+
            ['profile_voice'=>true,'before_profile_voice_dispatch'=>static fn()=>true])));
    voice_infer_check(empty($result['ok'])&&count($GLOBALS['gmailSummaryDispatch'])===$before,
        'direct broker calls cannot bypass foreground exact-Agent usage authority');
}
echo 'PROFILE_VOICE_INFERENCE_V1=PASS ('.$voiceChecks.' checks; production broker and simulated transport)'.PHP_EOL;
