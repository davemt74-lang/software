<?php
declare(strict_types=1);

/**
 * The caller has already admitted one signed, server-bound Profile voice turn.
 * Use only its supplied Profile context, one metered Cloud attempt, and no
 * HomeServer discovery or fallback inside the carrier callback deadline.
 */
function vp3_profile_voice_infer_v1(string $query,array $history,array $context,array $ownerUser,
    string $scope,array $control,callable $guard): array
{
    require_once __DIR__.'/agent-inference-budget-v1.php';
    if(!function_exists('vp3_agent_runtime_plan_v420'))require_once __DIR__.'/agent-runtime-routing-v420.php';
    $failure=static fn():array=>['ok'=>false,'failure_code'=>'profile_voice_unavailable','stop_service_fallback'=>true];
    $owner=(int)($ownerUser['id']??0);$agent=(int)($control['profile_agent_id']??0);
    $call=$control['profile_voice_call_id']??null;$step=$control['profile_voice_step']??null;
    $cid=$control['profile_voice_conversation_id']??null;
    if($scope!=='profile_agent'||$owner<1||$agent<1||($control['surface']??null)!=='profile_agent'
        ||(int)($control['profile_owner_user_id']??0)!==$owner
        ||($control['profile_answer_contract']??null)!=='vp3.profile-answer.v1'
        ||!is_string($call)||!preg_match('/\A[a-f0-9]{32}\z/',$call)
        ||!is_int($step)||$step<1||$step>100||!is_int($cid)||$cid<1
        ||!function_exists('ai_v100_with_service_context')||!function_exists('db'))return $failure();
    $pdo=db();if(!$pdo instanceof PDO||$pdo->inTransaction())return $failure();
    return vp3_ai_with_budget_v1(10,static function()use($pdo,$query,$history,$context,$ownerUser,$scope,$control,$guard,$owner,$agent,$call,$step,$cid,$failure):array{
        $service=['service'=>'conversation','background'=>false,'stage'=>'vp3.profile-browser-voice.v1',
            'agent_id'=>$agent,'conversation_id'=>0,
            // The usage ledger's conversation_id is a private Chat foreign key;
            // bind the public Profile conversation in the durable job identity.
            'job_key'=>'profile-voice:'.$call.':'.$cid.':'.$step];
        try{
            if($guard()===false)return $failure();
            $preference=vp3_agent_runtime_preference_readonly_v420($pdo,$owner,$agent);
            $hash=hash('sha256',json_encode($preference,JSON_THROW_ON_ERROR));
            // Observe-only never calls a HomeServer. An Automatic route that
            // needs a paired-server scope check remains unavailable here.
            $plan=vp3_agent_runtime_plan_v420($pdo,$ownerUser,$agent,'chat',$service,true);
            if(!empty($plan['blocked'])||($plan['route']??'')!=='vp3_cloud')return $failure();
            $dispatch=static function()use($pdo,$ownerUser,$owner,$agent,$service,$hash,$guard):bool{
                if($guard()===false)return false;
                $current=vp3_agent_runtime_preference_readonly_v420($pdo,$owner,$agent);
                if(!hash_equals($hash,hash('sha256',json_encode($current,JSON_THROW_ON_ERROR))))return false;
                $plan=vp3_agent_runtime_plan_v420($pdo,$ownerUser,$agent,'chat',$service,true);
                if(!empty($plan['blocked'])||($plan['route']??'')!=='vp3_cloud')return false;
                return $guard()!==false;
            };
            $control['profile_voice']=true;$control['profile_max_output_tokens']=320;
            $control['before_profile_voice_dispatch']=$dispatch;
            return ai_v100_with_service_context($service,
                static fn()=>ai_generate_chat_response($query,$history,$context,$ownerUser,$scope,$control));
        }catch(Throwable){return $failure();}
    });
}
