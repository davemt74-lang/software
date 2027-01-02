<?php
declare(strict_types=1);
require_once __DIR__.'/ai-runtime-v100.php';

/** Private Cloud jobs must use the same Initiative policy for preflight and dispatch. */
function vp3_specialist_cloud_job_v1(PDO $pdo,array $user,array $job,callable $dispatch): array
{
    $service=['service'=>'initiative']+$job;
    $plan=vp3_agent_runtime_plan_v420($pdo,$user,$service['agent_id'],'chat',$service);
    // A reviewed Cloud Mission binds its evidence to the Cloud executor. An
    // automatic account may use that executor only within the wrapper's scope.
    $mission=in_array($service['stage'],['mission_analysis','mission_brief'],true);
    $permitted=$mission&&($plan['effective_preference']??'')==='auto'
        &&!empty($plan['allow_vp3_fallback'])&&!empty($plan['home']['cloud_allowed']);
    if(!empty($plan['blocked'])||empty($plan['cloud']['ready'])
        ||($plan['effective_preference']??'')==='homeserver_only'
        ||(($plan['route']??'')!=='vp3_cloud'&&!$permitted)){
        throw new DomainException('Cloud drafting is unavailable under your Agent settings.',503);
    }
    return ai_v100_with_service_context($service,$dispatch);
}
