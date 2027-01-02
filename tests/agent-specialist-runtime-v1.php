<?php
declare(strict_types=1);
require __DIR__.'/fixtures/specialist-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-model-v1.php';
require_once dirname(__DIR__).'/includes/ai-runtime-v100.php';
require_once dirname(__DIR__).'/includes/ai-settings.php';
require_once dirname(__DIR__).'/includes/ai-service-usage-v1.php';

function vp3_agent_runtime_plan_v420(PDO $pdo,array $user,int $agentId,string $surface):array{
    return ['route'=>'homeserver','effective_preference'=>'homeserver_only','blocked'=>false,'try_homeserver'=>true,
        'home'=>['supported'=>true],'cloud'=>['ready'=>false]];
}
function homeserver_execution_v220_registry(int $owner):array{
    return ['available'=>true,'capabilities'=>['unified_execution'=>['profile_safe_local_inference'=>[
        'operation'=>'agent.infer.local','stateless'=>true,'local_only'=>true,'caller_supplied_context_only'=>true,'tools_enabled'=>false]]]];
}
function homeserver_execution_v230_execute(int $owner,string $operation,array $payload,?callable $fallback=null,bool $transient=false):array{
    $GLOBALS['runtimeProviderCalls'][]=[$owner,$operation,$payload];
    if(isset($GLOBALS['runtimeProviderHook']))($GLOBALS['runtimeProviderHook'])();
    return ['result'=>['reply'=>'{"draft":"Verified result"}','provider'=>'ollama','model'=>'fixture','requested_provider'=>'ollama','requested_model'=>'fixture',
        'fallback'=>false,'cloud_tokens_debited'=>0,'compute_source'=>'homeserver_local','stateless'=>true,'tools_enabled'=>false,
        'usage'=>['prompt_tokens'=>1,'completion_tokens'=>2,'total_tokens'=>3]],
        'execution'=>['status'=>'completed']];
}
// The fixture uses a fake key choice and a real canonical reservation ledger.
function vp3_user_llm_v1_funding(PDO $pdo,?array $user):string{return 'own_key';}

$user=sr_user();
$uninstalled=Vp3SpecialistRuntimeV1::begin($pdo,$user,'research',true);
sr_check($uninstalled->instructions()===''&&$uninstalled->receipt()===[],'wholly uninstalled management preserves the native prompt and receipt');
vp3_specialist_management_ensure_schema_v1($pdo);
sr_reject(fn()=>vp3_specialist_runtime_assert_v1($pdo,$user,'research',false,null,true),
    'installed queues cannot accept an unstamped assignment even before any user toggle');
$pdo->exec("INSERT INTO users VALUES(4,'member',1);INSERT INTO user_subscriptions(user_id,package_id,status,starts_at) VALUES(4,1,'active','2020-01-01')");
sr_reject(fn()=>vp3_specialist_runtime_assert_v1($pdo,sr_user(4),'tasks',false,null,true),
    'a new account created after installation cannot execute an unstamped default specialist assignment');
sr_edit('research',['display_name'=>'Scout','activity_mode'=>'proactive']);
$profile=agent_brain_soul_profile_v1($user,'research');
agent_brain_soul_update_v1($user,'research',$profile['revision'],'save',"Use owner-one violet research notes.\n");
$other=sr_user(2);$otherProfile=agent_brain_soul_profile_v1($other,'research');
agent_brain_soul_update_v1($other,'research',$otherProfile['revision'],'save',"Use owner-two amber notes.\n");
$runtime=Vp3SpecialistRuntimeV1::begin($pdo,$user,'research',true);
$stamp=$runtime->stamp();$receipt=$runtime->receipt();
sr_check($receipt['specialist_key']==='research'&&$receipt['specialist_soul_version']===1&&strlen($receipt['specialist_soul_revision'])===64,'snapshot records the canonical specialist and exact published Soul version');
$control=['surface'=>'tool_json','protocol'=>'vp3.topic-research.v1','_specialist_runtime'=>$runtime];
$prompt=ai_system_prompt([],$user,$control);
sr_check(str_contains($prompt,'Scout')&&str_contains($prompt,'owner-one violet')&&!str_contains($prompt,'owner-two amber'),'private Cloud system prompt uses only this owner’s named specialist Soul');
sr_check(str_contains($prompt,'cannot grant tools')&&str_contains($prompt,'output contract'),'private preferences remain subordinate to tool authorization and required output');
foreach(['phone_voice','paired_phone_chat','profile_agent'] as $surface){
    $public=vp3_specialist_runtime_control_v1($pdo,$user,['surface'=>$surface,'profile_owner_user_id'=>1,'_specialist_runtime'=>$runtime]);
    sr_check(!isset($public['_specialist_runtime'])&&!str_contains(ai_system_prompt([],$user,$public),'owner-one violet'),$surface.' never receives the owner’s private specialist Soul');
}
sr_reject(fn()=>vp3_specialist_runtime_control_v1($pdo,$other,$control),'a sealed snapshot cannot be reused by a different owner');
sr_reject(fn()=>vp3_specialist_runtime_control_v1($pdo,$user,['surface'=>'tool_json','protocol'=>'vp3.gmail-reply-draft.v1','_specialist_runtime'=>$runtime]),'delegating to a different fixed protocol cannot reuse another specialist’s authority');
$forged=vp3_specialist_runtime_control_v1($pdo,$user,['surface'=>'tool_json','protocol'=>'vp3.topic-research.v1',
    '_specialist_runtime'=>['id'=>'development','soul'=>'FORGED PRIVATE TEXT']]);
sr_check($forged['_specialist_runtime'] instanceof Vp3SpecialistRuntimeV1&&!str_contains($forged['_specialist_runtime']->instructions(),'FORGED'),'client-shaped runtime arrays cannot select identity or Soul text');

$GLOBALS['runtimeProviderCalls']=[];
$reply=vp3_initiative_infer_v1($pdo,$user,0,'{"question":"Test source"}','vp3.topic-research.v1',false,null,
    ['background'=>true,'_specialist_runtime'=>$runtime]);
sr_check($reply==='{"draft":"Verified result"}'&&count($GLOBALS['runtimeProviderCalls'])===1,'the native Initiative executor dispatches one allowed local model request');
$localPrompt=$GLOBALS['runtimeProviderCalls'][0][2]['messages'][0]['content'];
sr_check(str_contains($localPrompt,'owner-one violet')&&$GLOBALS['vp3_initiative_inference_last_v1']['specialist_receipt']===$receipt,'native local dispatch uses the same Soul snapshot and records its exact version');
$developer=Vp3SpecialistRuntimeV1::begin($pdo,sr_user(3),'development');
vp3_initiative_infer_v1($pdo,sr_user(3),0,'{"request":"Propose a test"}','vp3.agent-development-outline.v1',false,null,
    ['background'=>false,'_specialist_runtime'=>$developer]);
sr_check(count($GLOBALS['runtimeProviderCalls'])===2&&str_contains($GLOBALS['runtimeProviderCalls'][1][2]['messages'][0]['content'],
    'no repository, tools, credentials, or execution authority'),'development can use a local model with only its restricted outline contract');
sr_reject(fn()=>vp3_initiative_infer_v1($pdo,$user,0,'{}','vp3.agent-development-outline.v1',false,null,
    ['background'=>false,'_specialist_runtime'=>$runtime]),'a different specialist may not impersonate the development executor');

$new=agent_brain_soul_profile_v1($user,'research');
agent_brain_soul_update_v1($user,'research',$new['revision'],'save',"Updated owner-one turquoise notes.\n");
sr_edit('research',['display_name'=>'Renamed Scout']);
sr_check($runtime->assertCurrent()&&$runtime->receipt()===$receipt&&str_contains($runtime->instructions(),'violet'),'name and Soul edits do not silently alter an in-flight snapshot or revoke a valid assignment');
sr_check(Vp3SpecialistRuntimeV1::begin($pdo,$user,'research')->receipt()['specialist_soul_version']===2,'the next execution loads the new immutable Soul version');

$lateLocal=Vp3SpecialistRuntimeV1::begin($pdo,$user,'brainstorm');
$GLOBALS['runtimeProviderHook']=static fn()=>sr_edit('brainstorm',['enabled'=>false]);
try{
    sr_reject(fn()=>vp3_initiative_infer_v1($pdo,$user,0,'{}','vp3.initiative-draft.v1',false,null,
        ['background'=>false,'_specialist_runtime'=>$lateLocal]),'the actual local dispatcher discards a result after specialist revocation during inference');
}finally{unset($GLOBALS['runtimeProviderHook']);sr_edit('brainstorm',['enabled'=>true]);}

$legacyCallbacks=0;$before=vp3_specialist_runtime_before_dispatch_v1($control,static function()use(&$legacyCallbacks):bool{$legacyCallbacks++;return true;});
sr_check($before()===true&&$legacyCallbacks===1,'the original native approval callback still runs on an allowed dispatch');
sr_edit('research',['enabled'=>false]);
sr_reject(fn()=>$before(),'revocation stops execution before the native callback can consume an approval');
sr_check($legacyCallbacks===1,'a revoked dispatch does not consume a one-use native approval');
$beforeCount=count($GLOBALS['runtimeProviderCalls']);
sr_reject(fn()=>vp3_initiative_infer_v1($pdo,$user,0,'{"question":"Test"}','vp3.topic-research.v1',false,null,
    ['background'=>true,'_specialist_runtime'=>$runtime]),'disabled research never reaches the native local transport');
sr_check(count($GLOBALS['runtimeProviderCalls'])===$beforeCount,'disabled dispatch performs zero additional provider calls');
$transportResult=ai_curl_json('https://api.openai.com/v1/responses',['Authorization: Bearer fixture-unused'],
    ['model'=>'fixture','input'=>[],'max_output_tokens'=>64],5,null,null,null,true,null,$before);
sr_check(($transportResult['failure_code']??null)==='specialist_unavailable'&&!empty($transportResult['stop_service_fallback']),
    'the actual Cloud HTTP adapter aborts before curl_exec and disables fallback after revocation');
sr_edit('research',['enabled'=>true]);
sr_reject(fn()=>vp3_specialist_runtime_assert_v1($pdo,$user,'research',true,$stamp,true),'off and on cannot revive a persisted old assignment');
sr_reject(fn()=>vp3_specialist_runtime_assert_v1($pdo,$user,'research',true,null,true),'off and on cannot revive a job from before stamps existed');
$fresh=Vp3SpecialistRuntimeV1::begin($pdo,$user,'research',true);
sr_check($fresh->assertCurrent(),'an explicit fresh assignment can run after re-enabling');
sr_edit('research',['activity_mode'=>'on_request']);
sr_reject(fn()=>Vp3SpecialistRuntimeV1::begin($pdo,$user,'research',true),'on-request mode stops automated research');
sr_check(Vp3SpecialistRuntimeV1::begin($pdo,$user,'research')->assertCurrent(),'on-request mode allows fresh owner-requested work');
$lateRuntime=Vp3SpecialistRuntimeV1::begin($pdo,$user,'research');
$lateBefore=vp3_specialist_runtime_before_dispatch_v1(['_specialist_runtime'=>$lateRuntime],static function():bool{
    sr_edit('research',['enabled'=>false]);return true;
});
sr_reject(fn()=>$lateBefore(),'a policy change inside native source verification is rechecked before provider dispatch');
sr_edit('research',['enabled'=>true]);

$beforeEpoch=Vp3SpecialistRuntimeV1::begin($pdo,$user,'research');
$pdo->exec("UPDATE package_entitlements SET metadata_json='{\"specialist_policy_epoch\":2}' WHERE capability_key='specialists.extra_slots'");
sr_reject(fn()=>$beforeEpoch->assertCurrent(),'a changed package policy epoch invalidates an existing execution even with equal slot count');
$pdo->exec("UPDATE package_entitlements SET metadata_json=NULL WHERE capability_key='specialists.extra_slots'");
$pdo->exec("DELETE FROM package_entitlements WHERE capability_key='specialists.extra_slots'");
$legacyState=vp3_specialist_runtime_assert_v1($pdo,$user,'tasks');
sr_check($legacyState['ready']&&$legacyState['management_mode']==='legacy','an installed preserved account can retain legacy commercial capacity');
$legacyStamp=vp3_specialist_runtime_stamp_v1($legacyState);sr_edit('tasks',['enabled'=>false]);sr_edit('tasks',['enabled'=>true]);
sr_reject(fn()=>vp3_specialist_runtime_assert_v1($pdo,$user,'tasks',false,$legacyStamp,true),
    'installed legacy commercial status still enforces off-on generation fences');
$pdo->exec("INSERT INTO package_entitlements VALUES(1,'specialists.extra_slots',1,30,NULL)");
$email=agent_brain_soul_profile_v1($user,'email');
agent_brain_soul_update_v1($user,'email',$email['revision'],'save',"Preserve the established private Email Soul.\n");
sr_check(str_contains(Vp3SpecialistRuntimeV1::begin($pdo,$user,'gmail')->instructions(),'established private Email Soul'),
    'Gmail resolves the existing Email Soul history instead of creating a second store');

$pdo->exec('CREATE TABLE ai_execution_ledger(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,agent_id INTEGER,conversation_id INTEGER,trace_id TEXT,source TEXT,provider TEXT,model TEXT,run_id INTEGER,created_at TEXT,cost_rate_source TEXT)');
vp3_ai_service_usage_ensure_schema_v1($pdo);
$exact=Vp3SpecialistRuntimeV1::begin($pdo,$user,'research')->receipt();
$ticket=vp3_ai_service_usage_begin_v1($pdo,$user,'initiative','openai','fixture','own_key',20,64,
    ['attempt_key'=>'specialist-ledger-exact','required'=>true]+$exact);
$row=$pdo->query('SELECT specialist_key,specialist_soul_revision,specialist_soul_version FROM ai_execution_ledger WHERE id='.(int)$ticket['id'])->fetch();
sr_check($row===$exact,'the canonical provider reservation durably attributes the exact Soul revision and version');
sr_check(!str_contains(json_encode($row),'turquoise'),'durable accounting stores identity metadata without private Soul content');

$pdo->exec('DROP TABLE agent_specialist_management_v1');
sr_reject(fn()=>vp3_specialist_runtime_access_v1($pdo,$user,'research'),'an installed marker plus missing management table fails closed',503);
echo 'SPECIALIST_RUNTIME_V1=PASS ('.$GLOBALS['runtimeChecks'].' cases)'.PHP_EOL;
