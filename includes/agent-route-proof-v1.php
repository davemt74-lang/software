<?php
declare(strict_types=1);

/** Match only the last actual inference attempt, never an injected planner,
 * a readiness probe, a prior retry or a fallback that did not answer. */
function vp3_background_attempt_ref_v1(int $owner,int $run,int $attempt):string
{
    return substr(hash('sha256',"initiative-meter|$owner|$run|$attempt"),0,24);
}

function vp3_background_failure_v1(string $error,array $detail):?string
{
    if($error==='quota_exhausted')return 'quota';
    if($error==='route_unavailable')return 'configuration';
    if($error!=='model_unavailable')return null;
    return match($detail['model_diagnostic']??null){
        'provider_authentication'=>'credential',
        'provider_billing','anthropic_credit_balance_low'=>'billing',
        'provider_access'=>'access',
        'provider_target'=>'model',
        'provider_rate_limit','request_rate_limit'=>'rate_limit',
        'provider_configuration','service_configuration'=>'configuration',
        default=>'other',
    };
}

/** Resolve the current target from policy and public preference fields only.
 * A replacement key invalidates evidence predating that settings change. */
function vp3_background_targets_v1(PDO $db,array $user,?array $service=null):array
{
    if(!function_exists('ai_v100_service_policy')||!function_exists('ai_v100_service_targets'))return [];
    require_once __DIR__.'/user-llm-v1.php';
    $owner=(int)$user['id'];
    $service??=ai_v100_service_policy($db,$user,['service'=>'initiative','background'=>true]);
    if(empty($service['enabled']))return [];
    $preference=vp3_user_llm_v1_preference($db,$owner);
    $funding=$preference['route'];$changed=[];$personal=[];
    if($funding==='own_key'){
        $at=vp3_initiative_db_wall_epoch_sql_v1($db,'updated_at');
        $q=$db->prepare("SELECT provider,model,$at AS changed FROM user_llm_credentials WHERE user_id=?");
        $q->execute([$owner]);
        foreach($q as $row){
            if((int)$row['changed']<1)continue;
            $changed[$row['provider']]=(int)$row['changed'];
            if($row['provider']===$preference['provider'])$personal[]=$row['model'];
        }
    }elseif($funding==='system'){
        foreach(['openai','anthropic'] as $name)$changed[$name]=(int)setting('ai_'.$name.'_changed_epoch','0');
    }else return [];
    // An inherited policy may have answered on either provider. Filter the
    // supported catalog through the service allow-list without opening a key.
    if(!empty($service['configured'])){
        $allowed=ai_v100_service_targets($service,$funding,'',[]);
    }elseif($funding==='own_key'){
        $allowed=ai_v100_service_targets($service,$funding,$preference['provider'],$personal);
    }else{
        $catalog=vp3_ai_service_models_v1($db,'initiative');
        $allowed=[];
        foreach(['openai','anthropic'] as $provider){
            $allowed=array_merge($allowed,ai_v100_service_targets($service,$funding,$provider,array_keys($catalog[$provider]??[])));
        }
    }
    $targets=[];
    foreach($allowed as $target){
        $name=$target['provider'];
        $primary=$service['primary']??null;
        $fallback=!empty($service['configured'])&&(!is_array($primary)
            ||$primary['provider']!==$name||$primary['model']!==$target['model']);
        if(isset($changed[$name]))$targets[$name][$target['model']]=['funding'=>$funding,'changed'=>$changed[$name],
            'fallback'=>$fallback];
    }
    return $targets;
}

/** Account-level Cloud attempts can come from another Chat. Only the scoped
 * receipt and ledger check below can verify a particular background run. */
function vp3_background_cloud_history_v1(PDO $db,int $owner,int $now):array
{
    if(!function_exists('vp3_auto_cloud_status_v1'))require_once __DIR__.'/ai-automatic-routing-v1.php';
    $history=[];
    foreach(['conversation','initiative'] as $name){
        $row=vp3_auto_cloud_status_v1($db,$owner,$name);
        $at=$row['at']??null;
        if(!is_int($at)||$at<1||$at>$now||!in_array($row['provider']??null,['openai','anthropic'],true)
            ||!in_array($row['result']??null,['success','auth','rate','credit','unavailable'],true))continue;
        $history[$name]=['provider'=>$row['provider'],'result'=>$row['result'],'at'=>$at,
            'switched'=>($row['switched']??false)===true,
            'until'=>is_int($row['until']??null)&&$row['until']>$now?$row['until']:0];
    }
    return $history;
}

/** One bounded receipt batch plus one indexed service ledger batch for the
 * same owner, agent, Chat and policy. Never infer success from zero errors. */
function vp3_background_route_proof_v1(PDO $db,array $user,int $agentId,array $policy,int $now,
    ?array $health=null,?array $runs=null):array
{
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    $owner=(int)($user['id']??0);$cid=(int)($policy['conversation_id']??0);
    $proof=['status'=>'blocked','selected_route'=>'unavailable','window_seconds'=>2700,
        'failures'=>array_fill_keys(['credential','billing','access','model','quota','rate_limit','configuration','other'],0),
        'receipt_count'=>0,'last_success_epoch'=>null,'last_failure_epoch'=>null,
        'saved'=>false,'delivery'=>'unverified','operation_ref'=>null];
    if($owner<1||$cid<1||$agentId<0||($policy['enabled']??null)!==true||vp3_initiative_binding_agent_v1($policy)!==$agentId
        ||(int)($policy['owner_user_id']??$owner)!==$owner)return $proof;
    $route=$health['route']??null;
    if(in_array($route,['vp3_cloud','homeserver'],true))$proof['selected_route']=$route;
    if(($health['reason']??null)==='route_check_required')$proof['selected_route']='pending';
    $ready=$proof['selected_route']==='vp3_cloud'&&($health['execution_ready']??false)===true;
    $checkHistory=$ready||$proof['selected_route']==='pending';
    if($ready)$proof['status']='unverified';
    $service=function_exists('ai_v100_service_policy')
        ?ai_v100_service_policy($db,$user,['service'=>'initiative','background'=>true]):null;
    if($service){
        $proof['cloud_policy']=['mode'=>empty($service['enabled'])?'unavailable':
            (empty($service['configured'])?'inherit':'configured')];
        if($proof['cloud_policy']['mode']==='configured'){
            foreach(['primary','fallback'] as $slot){
                $provider=$service[$slot]['provider']??null;
                if(in_array($provider,['openai','anthropic'],true))$proof['cloud_policy'][$slot]=$provider;
            }
        }
    }
    $proof['account_cloud_history']=vp3_background_cloud_history_v1($db,$owner,$now);
    // Reuse DDD's scoped sample. If an entire page of new jobs arrived,
    // sample the most recent runs with receipts before applying the limit.
    if($runs===null||count($runs)>=25){
        $scope=vp3_initiative_queue_scope_sql_v1($db);
        $saved=$db->prepare("SELECT r.id,r.goal,r.owner_user_id,r.agent_id,r.source_kind,r.execution_target,r.capability_key,r.status
            FROM agent_workflow_runs r WHERE $scope AND EXISTS(
                SELECT 1 FROM agent_workflow_receipts c WHERE c.run_id=r.id AND c.owner_user_id=r.owner_user_id AND c.executor='cloud')
            ORDER BY r.id DESC LIMIT 25");
        $saved->execute([$owner,(string)$agentId,(string)$cid,(string)$policy['revision']]);
        $runs=$saved->fetchAll(PDO::FETCH_ASSOC);
    }
    $bound=[];
    foreach(array_slice($runs,0,25) as $run){
        $goal=json_decode((string)($run['goal']??''),true);
        if(($goal['binding']??null)!==$policy||(int)$run['owner_user_id']!==$owner||(int)$run['agent_id']!==$agentId
            ||$run['source_kind']!=='agent_initiative'||$run['execution_target']!=='cloud'
            ||!in_array($run['capability_key'],['initiative.plan','initiative.prepare'],true))continue;
        $bound[(int)$run['id']]=$run;
    }
    if(!$bound)return $proof;
    $slots=implode(',',array_fill(0,count($bound),'?'));
    $at=vp3_initiative_db_wall_epoch_sql_v1($db,'c.created_at');
    $q=$db->prepare("SELECT c.id,c.run_id,c.action_id,c.status,c.error_class,c.attempt_no,c.result_json,$at AS recorded,
        a.status AS action_status,a.attempt_count,a.capability_key,a.result_json AS action_json
        FROM agent_workflow_receipts c JOIN agent_workflow_actions a
        ON a.id=c.action_id AND a.run_id=c.run_id AND a.owner_user_id=c.owner_user_id AND a.sequence_no=1
        WHERE c.owner_user_id=? AND c.run_id IN ($slots) AND c.executor='cloud' AND a.execution_target='cloud'
        ORDER BY c.id DESC LIMIT 100");
    $q->execute([$owner,...array_keys($bound)]);
    $candidates=[];$cutoff=$now-$proof['window_seconds'];$failed=0;
    foreach($q as $row){
        $run=(int)$row['run_id'];$epoch=(int)$row['recorded'];
        if($epoch<1||$epoch>$now||$bound[$run]['capability_key']!==$row['capability_key'])continue;
        $detail=json_decode((string)$row['result_json'],true);
        if(!is_array($detail))$detail=[];
        if($epoch<$cutoff){
            if($ready&&$row['status']==='completed'&&isset($detail['model_attempt_ref']))$proof['status']='stale';
            continue;
        }
        ++$proof['receipt_count'];
        if(in_array($row['status'],['failed','retry_scheduled'],true)){
            $failure=vp3_background_failure_v1($row['error_class'],$detail);
            if(!$failure)continue;
            ++$proof['failures'][$failure];
            if(!$failed){
                $failed=(int)$row['id'];
                $proof['last_failure_epoch']=$epoch;
                if(in_array($detail['model_provider']??null,['openai','anthropic'],true))
                    $proof['failure_provider']=$detail['model_provider'];
                $proof['failure_operation_ref']=vp3_job_operation_v30($owner,$run,(int)$row['action_id']);
            }
            continue;
        }
        if(!$checkHistory||$row['status']!=='completed'||$bound[$run]['status']!=='completed'||$row['action_status']!=='completed'
            ||(int)$row['attempt_no']!==(int)$row['attempt_count']||$row['result_json']!==$row['action_json']
            ||!is_string($detail['model_attempt_ref']??null)||!vp3_initiative_credential_proof_v2($detail))continue;
        $candidates[hash('sha256','run:'.$run)]=[$row,$detail];
    }
    if($failed&&$ready)$proof['status']='failure';
    if(!$candidates||!schema_metadata_table_exists($db,'ai_execution_ledger'))return $proof;
    $targets=vp3_background_targets_v1($db,$user,$service);
    if(!$targets)return $proof;
    $slots=implode(',',array_fill(0,count($candidates),'?'));
    $meter=$db->prepare("SELECT id,run_id,service_job_key,service_stage,credential_source,provider,model,created_at
        FROM ai_execution_ledger WHERE user_id=? AND service_key='initiative' AND service_job_key IN ($slots)
        AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND conversation_id=? AND is_background=1
        AND service_attempt_key IS NOT NULL AND service_status='completed' AND created_at>=?
        ORDER BY id DESC LIMIT 100");
    $meter->execute([$owner,...array_keys($candidates),(string)$agentId,$cid,gmdate('Y-m-d H:i:s',$cutoff)]);
    $matched=[];
    foreach($meter as $event){
        $key=$event['service_job_key'];$run=(int)$event['run_id'];
        $target=$targets[$event['provider']][$event['model']]??null;
        if(!$target||!isset($candidates[$key]))continue;
        [$row,$detail]=$candidates[$key];
        $start=strtotime($event['created_at'].' UTC');
        $plan=$row['capability_key']==='initiative.plan';
        if($run!==(int)$row['run_id']||$start<=$target['changed']||$start<$cutoff||$start>(int)$row['recorded']
            ||$event['credential_source']!==$target['funding']||$event['provider']!==$detail['model_provider']
            ||($detail['key_source']==='account')!==($event['credential_source']==='own_key')
            ||($event['service_stage']==='vp3.initiative-plan.v1')!==$plan
            ||$detail['model_attempt_ref']!==vp3_background_attempt_ref_v1($owner,$run,(int)$event['id']))continue;
        $matched[(int)$row['id']]=[$row,$detail,$target['fallback']];
    }
    if(!$matched)return $proof;
    $receipt=max(array_keys($matched));[$row,$detail,$fallback]=$matched[$receipt];
    $run=(int)$row['run_id'];
    if(!$ready){
        $proof['prior_cloud_response']=['provider'=>$detail['model_provider'],'at'=>(int)$row['recorded'],
            'operation_ref'=>vp3_job_operation_v30($owner,$run,(int)$row['action_id'])];
        return $proof;
    }
    $proof['operation_ref']=vp3_job_operation_v30($owner,$run,(int)$row['action_id']);
    $proof['last_success_epoch']=(int)$row['recorded'];
    $proof['status']=$receipt>$failed?($fallback?'fallback':'verified'):'failure';
    $proof['saved']=true;
    $proof['provider']=$detail['model_provider'];
    if($row['capability_key']==='initiative.plan')$proof['delivery']='assessment';
    else{
        $delivery=$detail['initiative_delivery']??null;
        if(in_array($delivery,['pending','private','withheld'],true))$proof['delivery']=$delivery;
        if($delivery==='delivered'&&(int)($detail['initiative_message_id']??0)>0){
            $post=$db->prepare("SELECT c.*,m.context_json AS proof_context FROM chat_messages m JOIN chat_conversations c
                ON c.id=m.conversation_id AND c.user_id=? AND CAST(COALESCE(c.user_agent_id,0) AS CHAR)=?
                WHERE m.id=? AND m.conversation_id=? AND m.role='assistant' AND m.user_id IS NULL");
            $post->execute([$owner,$agentId,(int)$detail['initiative_message_id'],$cid]);
            $chat=$post->fetch(PDO::FETCH_ASSOC);
            $context=json_decode((string)($chat['proof_context']??''),true);
            if(empty($chat['is_shared'])&&empty($chat['team_workspace_id'])&&empty($chat['artist_workspace_id'])
                &&($context['source']??null)==='agent_initiative'&&($context['initiative_run_id']??null)===$run)$proof['delivery']='posted';
        }
    }
    return $proof;
}
