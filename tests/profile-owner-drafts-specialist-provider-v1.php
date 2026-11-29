<?php
declare(strict_types=1);

// Real SM1 policy, immutable Soul, system prompts and shipped orchestration.
// Only route discovery and the two physical transport boundaries are simulated.
require __DIR__.'/fixtures/specialist-runtime-v1.php';
require_once __DIR__.'/../includes/profile-owner-draft-specialist-v1.php';
require_once __DIR__.'/../includes/agent-tool-json-v1.php';
require_once __DIR__.'/../includes/agent-inference-budget-v1.php';
require_once __DIR__.'/../includes/ai-runtime-v100.php';
require_once __DIR__.'/../includes/ai-settings.php';
define('VP3_PROFILE_OWNER_DRAFT_V1','vp3.profile-owner-reply-draft.v1');
$source=file_get_contents(__DIR__.'/../includes/profile-owner-drafts-v1.php');
$source=substr($source,strpos($source,'    function vp3_profile_owner_draft_model_v1('));
$source=substr(rtrim($source),0,-1);$source=preg_replace("/require_once __DIR__\.'\/[^']+';/",'',$source);
eval('namespace ProfileSpecialistRoute; use \\PDO; use \\Closure;'.$source);
eval(<<<'PHP'
namespace ProfileSpecialistRoute;
function vp3_agent_runtime_plan_v420(\PDO $pdo,array $user,int $agent,string $surface,array $service):array
{return ['route'=>$GLOBALS['psrRoute'],'blocked'=>false];}
function vp3_agent_runtime_preference_readonly_v420(\PDO $pdo,int $owner,int $agent):array
{return ['effective_preference'=>$GLOBALS['psrRoute']];}
function ai_v100_service_policy(\PDO $pdo,array $user,array $service):?array{return ['enabled'=>true];}
function homeserver_execution_v230_execute(int $owner,string $operation,array $payload,?callable $fallback=null,bool $transient=false,?callable $before=null):array
{
    if($operation!=='agent.infer.local'||$fallback!==null||!$transient||$before===null)throw new \LogicException('Invalid local draft transport.');
    if($hook=$GLOBALS['psrBefore']??null)$hook();
    if(!$before())return ['ok'=>false];
    $GLOBALS['psrCalls'][]=['route'=>'homeserver','owner'=>$owner,'system'=>$payload['messages'][0]['content'],'payload'=>$payload];
    if($hook=$GLOBALS['psrAfter']??null)$hook();
    return ['ok'=>true,'result'=>['reply'=>'{"body":"One private reviewed reply."}']];
}
function ai_generate_chat_response(string $query,array $history,array $context,array $user,string $scope,array $control):array
{
    $control=\vp3_specialist_runtime_control_v1(\db(),$user,$control);
    if($history!==[]||$context!==[]||$scope!=='main_ai')throw new \LogicException('Private draft context leaked.');
    if($hook=$GLOBALS['psrBefore']??null)$hook();
    if(!$control['before_profile_owner_reply_dispatch']())return ['ok'=>false];
    $GLOBALS['psrCalls'][]=['route'=>'vp3_cloud','owner'=>(int)$user['id'],'system'=>\ai_system_prompt([],$user,$control),'control'=>$control];
    if($hook=$GLOBALS['psrAfter']??null)$hook();
    return ['ok'=>true,'answer'=>'{"body":"One private reviewed reply."}','specialist_receipt'=>$control['_specialist_runtime']->receipt()];
}
PHP);
$checks=0;$GLOBALS['psrCalls']=[];
function psr_check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$checks).' '.$label.PHP_EOL;}
function psr_denied(callable $work,string $reason,string $label):void{
    try{$work();}catch(Vp3SpecialistUnavailableV1 $error){psr_check(vp3_profile_owner_draft_specialist_reason_v1($error->reason)===$reason,$label);return;}
    throw new RuntimeException('Expected specialist denial: '.$label);
}
vp3_specialist_management_ensure_schema_v1($pdo);sr_edit('profile',['enabled'=>true,'display_name'=>'Private Profile Guide']);
$user=sr_user();$soul=agent_brain_soul_profile_v1($user,'profile');
agent_brain_soul_update_v1($user,'profile',$soul['revision'],'save',"PRIVATE_PROFILE_VIOLET. Prefer one concrete next step.\n");
$other=sr_user(2);$otherSoul=agent_brain_soul_profile_v1($other,'profile');
agent_brain_soul_update_v1($other,'profile',$otherSoul['revision'],'save',"FOREIGN_PROFILE_AMBER\n");
$scope=['user'=>$user,'agent_id'=>7,'conversation_id'=>11];$wire=['prepare_request_id'=>str_repeat('a',32)];
$runtime=vp3_profile_owner_draft_specialist_begin_v1($pdo,$user);
foreach(['vp3_cloud','homeserver'] as $route){
    $GLOBALS['psrRoute']=$route;$count=count($GLOBALS['psrCalls']);$fences=0;
    $result=ProfileSpecialistRoute\vp3_profile_owner_draft_model_v1($pdo,$scope,$wire,'{"visitor":"Exact current source"}',static function()use(&$fences):bool{$fences++;return true;},$runtime);
    $call=end($GLOBALS['psrCalls']);
    psr_check(!empty($result['ok'])&&$result['answer']==='{"body":"One private reviewed reply."}'&&count($GLOBALS['psrCalls'])===$count+1&&$fences===1,$route.' dispatches exactly one explicit native-fenced attempt');
    psr_check(str_contains($call['system'],'PRIVATE_PROFILE_VIOLET')&&str_contains($call['system'],'Private Profile Guide')&&!str_contains($call['system'],'FOREIGN_PROFILE_AMBER'),$route.' receives the exact owner Profile Soul and display name');
    psr_check(str_contains($call['system'],'cannot grant tools')&&str_contains($call['system'],'never send')&&$result['specialist_receipt']===$runtime->receipt(),$route.' keeps closed draft contract and exact shared specialist receipt');
    $result=ProfileSpecialistRoute\vp3_profile_owner_draft_model_v1($pdo,$scope,$wire,'{}',static fn()=>false,$runtime);
    psr_check(empty($result['ok'])&&count($GLOBALS['psrCalls'])===$count+1,$route.' respects current native source rejection without fallback');
}
psr_check($GLOBALS['psrCalls'][0]['system']===$GLOBALS['psrCalls'][1]['system'],'Cloud and HomeServer use identical private contract and Soul instructions');
foreach(['profile_agent','phone_voice','paired_phone_chat'] as $surface){
    $control=vp3_specialist_runtime_control_v1($pdo,$user,['surface'=>$surface,'profile_owner_user_id'=>1,'_specialist_runtime'=>$runtime]);
    psr_check(!isset($control['_specialist_runtime'])&&!str_contains(ai_system_prompt([],$user,$control),'PRIVATE_PROFILE_VIOLET'),$surface.' never receives private Profile specialist preferences');
}
$count=count($GLOBALS['psrCalls']);
psr_denied(fn()=>ProfileSpecialistRoute\vp3_profile_owner_draft_model_v1($pdo,$scope,$wire,'{}',static fn()=>true),
    'specialist_superseded_assignment','installed direct model call cannot fabricate a missing saved assignment');
psr_check(count($GLOBALS['psrCalls'])===$count,'missing assignment performs no local or Cloud attempt');

foreach(['vp3_cloud','homeserver'] as $route){
    $GLOBALS['psrRoute']=$route;
    foreach(['before','after'] as $phase){
        sr_edit('profile',['enabled'=>true]);$runtime=vp3_profile_owner_draft_specialist_begin_v1($pdo,$user);$count=count($GLOBALS['psrCalls']);
        $GLOBALS[$phase==='before'?'psrBefore':'psrAfter']=static fn()=>sr_edit('profile',['enabled'=>false]);
        psr_denied(fn()=>ProfileSpecialistRoute\vp3_profile_owner_draft_model_v1($pdo,$scope,$wire,'{}',static fn()=>true,$runtime),
            'specialist_user_disabled',$route.' checks specialist revocation '.$phase.' physical inference');
        unset($GLOBALS['psrBefore'],$GLOBALS['psrAfter']);
        psr_check(count($GLOBALS['psrCalls'])===$count+($phase==='after'?1:0),$route.' revoked '.$phase.' attempt never retries or falls back');
        sr_edit('profile',['enabled'=>true]);$count=count($GLOBALS['psrCalls']);
        psr_denied(fn()=>ProfileSpecialistRoute\vp3_profile_owner_draft_model_v1($pdo,$scope,$wire,'{}',static fn()=>true,$runtime),
            'specialist_superseded_assignment',$route.' cannot refresh its old sealed runtime after re-enable');
        psr_check(count($GLOBALS['psrCalls'])===$count,$route.' superseded runtime cannot reach transport');
    }
}
echo 'PASS Profile draft specialist provider: '.$checks.' checks'.PHP_EOL;
