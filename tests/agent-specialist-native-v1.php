<?php
declare(strict_types=1);
require __DIR__.'/fixtures/specialist-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-native-v1.php';
require_once dirname(__DIR__).'/includes/artist-listening-transcript.php';
require_once dirname(__DIR__).'/includes/agent-operator-live-assist-v1.php';
require_once dirname(__DIR__).'/includes/agent-development-v1.php';

// Only transport/funding selection are fake: canonical admission, scope, provider
// adapter, persistence, Soul files and native development executor are real.
function vp3_user_llm_v1_effective(PDO $pdo,array $user): array { return ['route'=>'own_key','provider'=>'openai','model'=>'fixture','api_key'=>'fixture-only']; }
function vp3_user_llm_v1_funding(PDO $pdo,array $user): string { return 'own_key'; }
function ai_v100_rate_limit(string $scope,array $user): void { $GLOBALS['nativeRateCalls']=($GLOBALS['nativeRateCalls']??0)+1; }
function ai_v100_usage(string $provider,array $data): array { return []; }
function ai_v100_telemetry(array $data): void {}
function ai_curl_json(string $url,array $headers,array $payload,int $timeout,mixed ...$extra): array
{
    $GLOBALS['nativePayloads'][]=$payload;
    if (isset($GLOBALS['nativeTransportHook'])) ($GLOBALS['nativeTransportHook'])();
    return ['ok'=>true,'status'=>200,'data'=>['output'=>[['content'=>[['type'=>'output_text','text'=>'Verified native result.']]]]]];
}
function user_has_role(string $role,?array $user=null): bool
{
    $q=db()->prepare('SELECT role FROM users WHERE id=?'); $q->execute([(int)($user['id']??0)]);
    return $q->fetchColumn()===$role;
}
function site_config(string $key,mixed $default=null): mixed { return $key==='base_url'?'https://app.example.test':$default; }

$GLOBALS['nativePayloads']=[];
$pdo->exec("INSERT INTO package_entitlements VALUES(1,'artist_listening.access',1,NULL,NULL)");
vp3_specialist_management_ensure_schema_v1($pdo);
vp3_specialist_management_migrate_existing_accounts_v1($pdo);
$user=sr_user();

// Native sidecars carry exact immutable assignment identity and cannot be
// borrowed by another owner, rebound to another specialist, or replayed.
$job=vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','100',true);
$same=vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','100',true);
sr_check($same->stamp()===$job->stamp()&&(int)$pdo->query('SELECT COUNT(*) FROM agent_specialist_management_jobs_v1')->fetchColumn()===1,
    'native admission is idempotent and stores exactly one immutable owner/job stamp');
sr_check($pdo->query('SELECT receipt_json FROM agent_specialist_management_jobs_v1')->fetchColumn()===json_encode($job->receipt()),
    'native sidecar stores version attribution without private Soul text');
$admissionReceipt=$pdo->query('SELECT receipt_json FROM agent_specialist_management_jobs_v1')->fetchColumn();
$planningSoul=agent_brain_soul_profile_v1($user,'planning');
agent_brain_soul_update_v1($user,'planning',$planningSoul['revision'],'save',"Use the updated owner planning preferences.\n");
$nextExecution=vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','100',true);
sr_check($pdo->query('SELECT receipt_json FROM agent_specialist_management_jobs_v1')->fetchColumn()===$admissionReceipt
    &&$nextExecution->receipt()['specialist_soul_version']!==$job->receipt()['specialist_soul_version'],
    'admission metadata remains immutable while a later execution attributes its newly selected Soul version');
sr_reject(fn()=>vp3_specialist_native_job_v1($pdo,$user,'commerce',true,'distributed','100'),'a job cannot be rebound to a different specialist');
sr_reject(fn()=>vp3_specialist_native_job_v1($pdo,sr_user(2),'planning',true,'distributed','100'),'another owner cannot borrow a native job stamp');
sr_reject(fn()=>vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','not-admitted'),'installed workers reject jobs without an admission stamp');
sr_edit('planning',['display_name'=>'Calendar Guide']);
sr_check(vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','100')->stamp()===$job->stamp(),
    'renaming does not overwrite or invalidate admitted work');
sr_edit('planning',['enabled'=>false]); sr_edit('planning',['enabled'=>true]);
sr_reject(fn()=>vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','100'),'disable and re-enable cannot revive a native queued assignment');
sr_reject(fn()=>vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','100',true),'duplicate admission cannot refresh a stale existing job');
sr_check(vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','101',true)->assertCurrent(),
    'a new explicit native assignment can run after re-enabling');
$admin=sr_user(3);$policy=vp3_specialist_management_admin_state_v1($pdo,$admin);
$policy=vp3_specialist_management_admin_update_v1($pdo,$admin,null,$policy['revision'],'planning',false);
vp3_specialist_management_admin_update_v1($pdo,$admin,null,$policy['revision'],'planning',true);
sr_reject(fn()=>vp3_specialist_native_job_v1($pdo,$user,'planning',true,'distributed','101'),'global off and on permanently fences the previous native job');
sr_check(vp3_specialist_native_capability_v1('calendar.review_conflict')==='planning'
    && vp3_specialist_native_capability_v1('commerce.review_next_action')==='commerce'
    && vp3_specialist_native_capability_v1('profile.visitor.reply')===null,
    'distributed mapping identifies private Planning and Commerce without selecting a public Profile role');

$soul=agent_brain_soul_profile_v1($user,'transcripts');
agent_brain_soul_update_v1($user,'transcripts',$soul['revision'],'save',"Use owner-one indigo transcript preferences.\n");
$other=agent_brain_soul_profile_v1(sr_user(2),'transcripts');
agent_brain_soul_update_v1(sr_user(2),'transcripts',$other['revision'],'save',"Do not leak owner-two orange preferences.\n");
sr_edit('transcripts',['enabled'=>false]);
$calls=count($GLOBALS['nativePayloads']);
sr_reject(fn()=>artist_listening_v237_ai('Analyze my private transcript.',$user),'disabled native transcription stops before route selection and inference');
sr_check(count($GLOBALS['nativePayloads'])===$calls,'disabled transcription performs zero provider requests');
sr_edit('transcripts',['enabled'=>true,'activity_mode'=>'on_request']);
$nativeGuards=0;
$reply=vp3_ai_direct_authority_scope_v1(static function()use(&$nativeGuards):void{$nativeGuards++;},
    static fn()=>artist_listening_v237_ai('Analyze my private transcript.',$user));
$payload=end($GLOBALS['nativePayloads']);
sr_check($reply['answer']==='Verified native result.'&&($reply['specialist_key']??null)==='transcripts',
    'the canonical native transcription adapter returns the result with exact specialist attribution');
sr_check(str_contains($payload['input'],'owner-one indigo')&&!str_contains($payload['input'],'owner-two orange')&&$nativeGuards>=2,
    'private transcription appends only its owner Soul and composes the preexisting source-authority guard');
sr_reject(fn()=>Vp3SpecialistNativeScopeV1::run($pdo,$user,'transcripts',true,static fn()=>artist_listening_v237_ai('Live transcript.',$user)),
    'a live multi-call transcription scope enforces on-request mode before inference');
sr_reject(fn()=>Vp3SpecialistNativeScopeV1::run($pdo,$user,'transcripts',false,
    static fn()=>Vp3SpecialistNativeScopeV1::run($pdo,$user,'transcripts',true,static fn()=>null)),
    'nested background work cannot borrow a foreground-only transcription scope');
sr_reject(fn()=>Vp3SpecialistNativeScopeV1::run($pdo,$user,'transcripts',false,
    static fn()=>vp3_specialist_native_current_v1($pdo,$user,'transcripts',true)),
    'native current background lookup cannot reuse foreground-only authority from an active frame');
$GLOBALS['nativeTransportHook']=static fn()=>sr_edit('transcripts',['enabled'=>false]);
sr_reject(fn()=>artist_listening_v237_ai('Revoke during inference.',$user),'native transcription discards a model result after specialist revocation');
unset($GLOBALS['nativeTransportHook']);
sr_edit('transcripts',['enabled'=>true]);
sr_reject(fn()=>Vp3SpecialistNativeScopeV1::run($pdo,$user,'transcripts',false,static function()use($pdo,$user):array{
    $first=vp3_specialist_native_current_v1($pdo,$user,'transcripts');
    sr_edit('transcripts',['enabled'=>false]); sr_edit('transcripts',['enabled'=>true]);
    return artist_listening_v237_ai('A second inference in an old analysis.',$user);
}),'a multi-inference analysis cannot refresh its authority after an off/on cycle');

$soul=agent_brain_soul_profile_v1($user,'operator');
agent_brain_soul_update_v1($user,'operator',$soul['revision'],'save',"Use private owner-one silver coaching preferences.\n");
sr_edit('operator',['enabled'=>false]);
$calls=count($GLOBALS['nativePayloads']);
sr_reject(fn()=>vp3_operator_live_suggestion_model_v1($user,[],static fn()=>null),'disabled private Operator coaching never reaches the provider');
sr_check(count($GLOBALS['nativePayloads'])===$calls,'disabled Operator coaching performs zero provider requests');
sr_edit('operator',['enabled'=>true]);
$guards=0;$guard=static function()use(&$guards):void{$guards++;};
sr_check(vp3_operator_live_suggestion_model_v1($user,[],$guard)==='Verified native result.','enabled native Operator coaching produces its bounded private suggestion');
$payload=end($GLOBALS['nativePayloads']);
sr_check(str_contains($payload['instructions'],'private owner-one silver')&&$guards>=3,'private coaching composes native consent guards with the owner Soul');
vp3_operator_live_suggestion_model_v1($user,[],$guard,'Use only this approved recipient-facing conversation instruction.');
$payload=end($GLOBALS['nativePayloads']);
sr_check(!str_contains($payload['instructions'],'private owner-one silver'),'recipient-facing Operator participation does not receive the private owner Soul');
$GLOBALS['nativeTransportHook']=static fn()=>sr_edit('operator',['enabled'=>false]);
sr_reject(fn()=>vp3_operator_live_suggestion_model_v1($user,[],$guard),'Operator coaching rejects a late result after revocation');
unset($GLOBALS['nativeTransportHook']);

$pdo->exec('CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY,user_id INTEGER)');
$pdo->exec('INSERT INTO chat_conversations VALUES(31,3)');
vp3_dev_install_v1($pdo);
vp3_dev_set_mode_v1($pdo,$admin,'outline',0);
putenv('VP3_AGENT_DEVELOPMENT_BASE_SHA='.str_repeat('a',40));
sr_edit('development',['enabled'=>false],3);
$devCalls=0;$generate=static function(string $prompt)use(&$devCalls):array{
    $devCalls++;$GLOBALS['nativeDevelopmentPrompt']=$prompt;
    return ['ok'=>true,'answer'=>json_encode(['summary'=>'Private outline.','plan'=>['Review a private preview.'],'checks'=>['Verify the preview.']])];
};
sr_reject(fn()=>vp3_dev_create_v1($pdo,$admin,'Prepare a private example.',1,31,$generate),'the native Development admission obeys disabled management even when its native mode permits outlines');
sr_check($devCalls===0&&(int)$pdo->query('SELECT COUNT(*) FROM agent_development_revisions_v1')->fetchColumn()===0,
    'disabled Development saves no job and calls no model');
sr_edit('development',['enabled'=>true],3);
$soul=agent_brain_soul_profile_v1($admin,'development');
agent_brain_soul_update_v1($admin,'development',$soul['revision'],'save',"Use private administrator slate development preferences.\n");
$proposal=vp3_dev_create_v1($pdo,$admin,'Prepare a private example.',1,31,$generate);
sr_check($proposal['status']==='proposed'&&str_contains($GLOBALS['nativeDevelopmentPrompt'],'administrator slate'),
    'the native Development executor uses the owner-specific Soul in its real outline path');
$late=vp3_dev_create_v1($pdo,$admin,'A result interrupted by management.',1,31,static function(string $prompt)use($generate):array{
    $result=$generate($prompt);sr_edit('development',['enabled'=>false],3);return $result;
});
sr_check($late['status']==='cancelled','native Development cannot publish a late outline after specialist disable');
$process=proc_open([PHP_BINARY,__DIR__.'/fixtures/specialist-native-connected-v1.php'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);
if (!is_resource($process)) throw new RuntimeException('Could not launch the isolated native Connected Sites fixture.');
fclose($pipes[0]);
sr_check(proc_close($process)===0,'isolated native Connected Sites adapter checks pass');
echo 'SPECIALIST_NATIVE_V1=PASS ('.$GLOBALS['runtimeChecks'].' cases)'.PHP_EOL;
