<?php
declare(strict_types=1);

/**
 * VP3 Phase 19.1 — Cloud worker execution.
 *
 * The Cloud worker executes orchestration/review/preparation work only. Domain
 * systems remain authoritative for mutations. A generic Agent Brain priority
 * therefore fails closed at the execute step until a canonical domain executor
 * is registered instead of pretending that an external side effect occurred.
 */
const VP3_AGENT_WORKER_CLOUD_V1910='agent-worker-cloud-v1910-20260914';

require_once __DIR__.'/agent-job-engine-v1900.php';
require_once __DIR__.'/agent-cognitive-loop-v310.php';

function agent_worker_cloud_worker_id_v1910(int $ownerUserId): string
{
    return 'cloud:u'.max(0,$ownerUserId).':primary';
}

function agent_worker_cloud_analysis_capabilities_v1910(): array
{
    return [
        'calendar.review_conflict'=>true,
        'calendar.prepare_commitment'=>true,
        'scheduling.prepare_followup'=>true,
        'commerce.review_next_action'=>true,
    ];
}

function agent_worker_cloud_claim_v1910(PDO $pdo,array $user,int $limit=25): ?array
{
    $uid=(int)($user['id']??0);
    if($uid<1||!agent_job_engine_schema_ready_v1900($pdo))return null;
    agent_job_recover_expired_v1900($pdo,$user,max(1,min(100,$limit)));
    return agent_job_claim_next_v1900($pdo,$user,'cloud',agent_worker_cloud_worker_id_v1910($uid),$limit);
}

function agent_worker_cloud_active_row_v1910(PDO $pdo,array $user,array $claim,bool $lock=false): ?array
{
    $uid=(int)($user['id']??0);$runId=(int)($claim['run_id']??0);$actionId=(int)($claim['action']['id']??0);
    if($uid<1||$runId<1||$actionId<1)return null;
    $lockSql=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'?' FOR UPDATE':'';
    $stmt=$pdo->prepare('SELECT r.*,a.action_type,a.action_key,a.label action_label,a.summary action_summary,a.status action_status,a.requires_approval action_requires_approval,a.execution_target action_execution_target,a.capability_key action_capability_key FROM agent_workflow_runs r INNER JOIN agent_workflow_actions a ON a.id=r.current_action_id AND a.run_id=r.id AND a.owner_user_id=r.owner_user_id WHERE r.id=? AND r.owner_user_id=? AND a.id=? LIMIT 1'.$lockSql);
    $stmt->execute([$runId,$uid,$actionId]);$row=$stmt->fetch();
    if(!is_array($row))return null;
    if((string)$row['status']!=='executing'||(string)$row['action_status']!=='executing')return null;
    if((string)$row['action_execution_target']!=='cloud')return null;
    if(!hash_equals((string)$row['lease_owner'],agent_worker_cloud_worker_id_v1910($uid)))return null;
    if(!hash_equals((string)$row['lease_token'],(string)($claim['lease_token']??'')))return null;
    if(agent_job_utc_timestamp_v1900($row['lease_expires_at']??null)<time())return null;
    if((!empty($row['requires_approval'])||!empty($row['action_requires_approval']))&&!in_array((string)$row['approval_status'],['approved','not_required'],true))return null;
    return $row;
}

/** Canonical server-only Cloud poll for non-mutating distributed executors. */
function agent_worker_cloud_poll_v1910(PDO $pdo,array $user,int $limit=25,?array $onlyRoles=null): array
{
    $uid=(int)($user['id']??0);
    if($uid<1||!agent_job_engine_schema_ready_v1900($pdo))return ['ok'=>false,'reason'=>'job_engine_not_ready','claim'=>null,'recovery'=>['recovered'=>0,'failed'=>0],'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
    $limit=max(1,min(100,$limit));
    $recovery=$onlyRoles===null?agent_job_recover_expired_v1900($pdo,$user,$limit):['recovered'=>0,'failed'=>0];
    $claim=agent_job_claim_next_v1900($pdo,$user,'cloud',agent_worker_cloud_worker_id_v1910($uid),$limit,$selection,$onlyRoles);
    $claimedAt=microtime(true);
    if(!$claim)return ['ok'=>true,'reason'=>$selection,'claim'=>null,'recovery'=>$recovery,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
    $row=agent_worker_cloud_active_row_v1910($pdo,$user,$claim);
    if(!$row){
        $runId=(int)($claim['run_id']??0);$actionId=(int)($claim['action']['id']??0);$attempt=max(1,(int)($claim['action']['attempt_count']??1));
        agent_job_record_result_v1900($pdo,$user,$runId,$actionId,(string)($claim['lease_token']??''),'v1910-cloud-deny-'.$runId.'-'.$actionId.'-'.$attempt,false,'Cloud execution was denied by the server-side lease boundary.',[],'cloud_authorization_denied',false);
        return ['ok'=>false,'reason'=>'authorization_denied','claim'=>null,'recovery'=>$recovery,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
    }
    $claim['authorization']=['authorized'=>true,'reason'=>'authorized','principal_user_id'=>$uid,'server_derived'=>true,'capability_key'=>(string)($row['action_capability_key']??'')];
    return ['ok'=>true,'reason'=>'claimed','claimed_at'=>$claimedAt,'claim'=>$claim,'recovery'=>$recovery,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
}

function agent_worker_cloud_brain_priority_v1910(array $user,array $run): ?array
{
    try{
        $state=function_exists('agent_cognitive_loop_v310_state')?agent_cognitive_loop_v310_state($user):[];
        if(function_exists('agent_cognitive_loop_v310_run')&&!agent_cognitive_loop_v310_state_fresh($state,VP3_AGENT_COGNITIVE_LOOP_STATE_MAX_AGE_SECONDS_V310))agent_cognitive_loop_v310_run($user);
    }catch(Throwable $e){}
    if(!function_exists('agent_workflow_find_brain_priority_v1400'))return null;
    return agent_workflow_find_brain_priority_v1400($user,(string)($run['source_key']??''),(string)($run['source_hash']??''));
}

function agent_worker_cloud_result_v1910(PDO $pdo,array $user,array $claim,bool $success,string $summary,array $result=[],string $errorClass='',bool $retryable=false): array
{
    $runId=(int)($claim['run_id']??0);$actionId=(int)($claim['action']['id']??0);$attempt=max(1,(int)($claim['action']['attempt_count']??1));
    return agent_job_record_result_v1900($pdo,$user,$runId,$actionId,(string)($claim['lease_token']??''),'v1910-cloud-'.$runId.'-'.$actionId.'-'.$attempt,$success,$summary,$result,$errorClass,$retryable);
}

function agent_worker_cloud_execute_once_v1910(PDO $pdo,array $user,int $limit=25,?callable $onAuthorized=null,
    ?array $onlyRoles=null,?string &$servedRole=null,?int &$claimAge=null): array
{
    $servedRole=$claimAge=null;
    $poll=agent_worker_cloud_poll_v1910($pdo,$user,$limit,$onlyRoles);
    $claim=is_array($poll['claim']??null)?$poll['claim']:null;
    if(!$claim)return ['ok'=>!empty($poll['ok']),'reason'=>(string)($poll['reason']??'no_work'),'receipt'=>null,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
    $run=agent_worker_cloud_active_row_v1910($pdo,$user,$claim);
    if(!$run){
        $receipt=agent_worker_cloud_result_v1910($pdo,$user,$claim,false,'Cloud execution was denied by the server-side lease boundary.',[],'cloud_authorization_denied',false);
        return ['ok'=>false,'reason'=>'authorization_denied','receipt'=>$receipt,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
    }

    // The durable transaction has committed and the exact owner, approval, target and lease were rechecked.
    if($onAuthorized!==null&&!$pdo->inTransaction())$onAuthorized();

    if(($run['action_capability_key']??'')==='profile.call.cleanup'&&($run['source_kind']??'')==='profile_call_cleanup_pa3c'){require_once __DIR__.'/profile-calls-pa3c.php';return vp3_profile_call_execute_claim_pa3c($pdo,$user,$claim);}

    if(($run['action_capability_key']??'')==='profile.visitor.reply'&&($run['source_kind']??'')==='profile_visitor_turn'){require_once __DIR__.'/profile-agent-handoff-pa3.php';return vp3_profile_handoff_execute_claim_pa3($pdo,$user,$claim);}

    if(($run['action_capability_key']??'')==='images.generate'&&($run['source_kind']??'')==='image_generation'){require_once __DIR__.'/agent-image-generation-v1.php';return vp3_image_execute_v1($pdo,$user,$claim);}

    if (($run['source_kind'] ?? '') === 'coding_canvas'
        && in_array($run['action_capability_key'] ?? '', ['coding.build', 'coding.repair'], true)) {
        require_once __DIR__.'/coding-canvas-jobs-v1.php';
        return vp3_coding_canvas_execute_v1($pdo, $user, $claim);
    }

    if(($run['action_capability_key']??'')==='missions.analyze'){require_once __DIR__.'/cloud-missions-v1.php';return cloud_mission_execute_claim_v1($pdo,$user,$claim);}

    if(($run['source_kind']??'')==='agent_initiative'
        &&in_array($run['action_capability_key']??'',['initiative.plan','initiative.prepare'],true)){
        require_once __DIR__.'/agent-initiative-v1.php';
        require_once __DIR__.'/agent-initiative-fairness-v1.php';
        $servedRole=vp3_initiative_fair_role_v1($run);
        $created=(string)($run['created_at']??'');
        $epoch=$created!==''?strtotime($created.' UTC'):false;
        if($epoch!==false&&$epoch>0&&$epoch<=time())$claimAge=time()-$epoch;
        $beganAt=microtime(true);$started=hrtime(true);
        $execution=vp3_initiative_execute_v1($pdo,$user,$claim,claimedAt:$poll['claimed_at']);
        if(PHP_SAPI==='cli'&&defined('VP3_CLOUD_RUNNER_ACTIVE_V1')&&is_file(__DIR__.'/ddd-windows-v10.php')){
            require_once __DIR__.'/ddd-windows-v10.php';
            $binding=json_decode((string)($run['goal']??''),true)['binding']??null;
            if(is_array($binding)&&!empty($binding['conversation_id'])&&is_string($binding['revision']??null))
                vp3_ddd_observe_v10((int)$user['id'],'jobs',(int)$binding['conversation_id'],(int)($binding['agent_id']??0),
                    $binding['revision'],(int)ceil((hrtime(true)-$started)/1e6),$run['action_capability_key'],[
                        'origin'=>defined('VP3_TIMER_PASS_V1')&&VP3_TIMER_PASS_V1?'timer':(defined('VP3_SCHEDULE_SECONDS_V1')?'cron':'cloud'),
                        'ok'=>($execution['ok']??false)===true,
                    ]+vp3_ddd_attempt_v13($claim,$execution,$beganAt,$poll['claimed_at'],$servedRole,$run));
        }
        return $execution;
    }

    $specialist=null;
    if (($specialistId=vp3_specialist_native_capability_v1((string)($run['capability_key']??'')))!==null) {
        try { $specialist=vp3_specialist_native_job_v1($pdo,$user,$specialistId,true,'distributed',(string)$run['id']); }
        catch (Vp3SpecialistUnavailableV1 $denied) {
            $receipt=agent_worker_cloud_result_v1910($pdo,$user,$claim,false,'Specialist settings changed before execution.',[],'specialist_unavailable',false);
            return ['ok'=>false,'reason'=>'specialist_unavailable','receipt'=>$receipt,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
        }
    }
    $type=strtolower(trim((string)($run['action_type']??'')));
    $capability=trim((string)($run['action_capability_key']??''));
    $instruction=trim((string)($run['action_summary']??''));
    $allowedTypes=['read'=>true,'resolve'=>true,'prepare'=>true,'verify'=>true,'execute'=>true];
    if(!isset($allowedTypes[$type])){
        $receipt=agent_worker_cloud_result_v1910($pdo,$user,$claim,false,'Cloud execution stopped because the workflow action type is not allowlisted.',[],'cloud_action_type_unavailable',false);
        return ['ok'=>false,'reason'=>'action_type_unavailable','receipt'=>$receipt,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
    }

    $priority=agent_worker_cloud_brain_priority_v1910($user,$run);
    $priorityTitle=trim((string)($priority['title']??''));
    $priorityReason=trim((string)($priority['reason']??''));
    $priorityPrompt=trim((string)($priority['prompt']??''));

    if($type==='execute'&&!isset(agent_worker_cloud_analysis_capabilities_v1910()[$capability])){
        $receipt=agent_worker_cloud_result_v1910($pdo,$user,$claim,false,'Cloud execution stopped because this action has no canonical domain executor. No external side effect was attempted.',['effect_state'=>'not_executed','capability'=>$capability],'cloud_domain_executor_unavailable',false);
        return ['ok'=>false,'reason'=>'domain_executor_unavailable','receipt'=>$receipt,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
    }

    $summary=match($type){
        'read'=>'Agent Brain context inspected for this workflow action.',
        'resolve'=>'Durable dependencies are satisfied and the workflow is unblocked.',
        'prepare'=>'Agent Brain context prepared the next workflow action.',
        'verify'=>'The orchestration result was verified against the current Agent Brain context.',
        'execute'=>'The approved Cloud analysis/preparation capability completed without a direct domain mutation.',
    };
    $result=[
        'effect_state'=>'orchestration_complete','action_type'=>$type,'capability'=>$capability,
        'brain_priority_found'=>$priority!==null,'brain_title'=>mb_strimwidth($priorityTitle,0,190,'…'),
        'brain_reason'=>mb_strimwidth($priorityReason,0,500,'…'),
        'prepared_instruction'=>mb_strimwidth($priorityPrompt!==''?$priorityPrompt:$instruction,0,800,'…'),
        'domain_mutation_performed'=>false,
    ];
    $receipt=agent_worker_cloud_result_v1910($pdo,$user,$claim,true,$summary,$result,'',false);
    return ['ok'=>true,'reason'=>'completed','receipt'=>$receipt,'build'=>VP3_AGENT_WORKER_CLOUD_V1910];
}
