<?php
declare(strict_types=1);

/** Cross-surface evidence. Only stable codes, counts and timestamps cross the
 * owner boundary. Never include exception messages, source content or leases. */
function vp3_specialist_failure_build_v1():array
{
    require_once __DIR__.'/cloud-process-debug-v1.php';
    $build=Vp3CloudProcessV1::build();
    return $build!==''?['failure_build'=>$build]:[];
}

function vp3_specialist_fault_v1(Throwable $error,string $stage):array
{
    $failure=function_exists('vp3_initiative_coordination_failure_v1')
        ?vp3_initiative_coordination_failure_v1($error,$stage):['code'=>$error instanceof PDOException?'storage_error':'unconfirmed'];
    $inspection=[];
    if($stage==='inspection'){
        $inspection=vp3_specialist_failure_build_v1();
        if($error instanceof PDOException){
            // Only published operation identifiers. Never export query strings, arguments or stack frames.
            $functions=array_column($error->getTrace(),'function');
            if(in_array('vp3_connected_eyes_page_v5',$functions,true)&&in_array('vp3_evidence_rows_v5',$functions,true))
                $inspection['operation']='eyes_consent_join';
        }
    }
    return $inspection+['stage'=>$stage,'reference'=>substr(hash('sha256',implode('|',[$stage,get_class($error),
        $error->getCode(),basename($error->getFile()),$error->getLine()])),0,12)]
        +array_intersect_key($failure,array_flip(['code','sqlstate','database_code']));
}

function vp3_specialist_fault_public_v1(mixed $value,bool $workflow=false):?array
{
    $stages=$workflow?['binding','sources','assessment','tool','validation','commit','delivery','site_access','site_lease','site_receipt']
        :['inspection','queue','history','eligibility','commit','planning','onboarding','reminders','coordination'];
    if(!is_array($value)||!in_array($value['stage']??null,$stages,true)
        ||!in_array($value['code']??null,['storage_error','storage_schema','storage_contention','storage_duplicate','storage_collation',
            'invalid_internal_type','invalid_data','access_changed','state_changed','verification_unavailable','code_error',
            'unconfirmed','provider_unavailable','storage_unavailable','source_unavailable','permission_denied','connection_required'],true))return null;
    $out=['stage'=>$value['stage'],'code'=>$value['code']];
    if($out['stage']==='inspection'){
        if(($value['operation']??null)==='eyes_consent_join')$out['operation']='eyes_consent_join';
        if(is_string($value['failure_build']??null)&&preg_match('/^[a-f0-9]{12}$/D',$value['failure_build']))
            $out['failure_build']=$value['failure_build'];
    }
    if(is_string($value['reference']??null)&&preg_match('/^[0-9a-f]{12}$/D',$value['reference']))$out['reference']=$value['reference'];
    if(is_string($value['sqlstate']??null)&&preg_match('/^[A-Z0-9]{5}$/D',$value['sqlstate']))$out['sqlstate']=$value['sqlstate'];
    if(is_int($value['database_code']??null)&&$value['database_code']>0&&$value['database_code']<=65535)$out['database_code']=$value['database_code'];
    return $out;
}

/**
 * Both the writer and the scoped DDD reader project only bounded database facts.
 * Keep the workflow's original failure_cause intact for recovery decisions.
 */
function vp3_specialist_workflow_storage_v1(mixed $value,mixed $phase,mixed $cause):array
{
    $codes=['storage_error','storage_schema','storage_contention','storage_duplicate','storage_collation'];
    if(!is_string($phase)||!in_array($cause,$codes,true))return [];
    if($value instanceof PDOException)$value=vp3_specialist_fault_v1($value,$phase);
    $safe=vp3_specialist_fault_public_v1($value,true);
    if(!isset($safe['reference'])||$safe['stage']!==$phase
        ||!in_array($safe['code'],$codes,true)
        ||($cause!=='storage_error'&&$safe['code']!==$cause))return [];
    return ['storage_diagnostic'=>$safe];
}

function vp3_review_explanation_v1(array $row):?array
{
    $decision=$row['reflection']??[];
    if(!is_array($decision)||($row['coverage']??null)!=='ready'||($decision['at']??0)!==($row['checked_epoch']??-1)
        ||!in_array($decision['interval']??0,[30,60,120,300],true))return null;
    $reason=$decision['reason']??null;
    $label=match($reason){
        'recover_interrupted'=>'A worker claim expired. Check recovery before assigning the same task.',
        'verify_queue'=>'Work could not be verified. Recheck the queue.',
        'changed_evidence'=>'Source records changed. Reassess affected tasks with OB1.',
        'check_progress'=>'New work was recorded. Check the result for a useful next step.',
        'check_queue'=>'Tasks are queued. Check pickup and continue independent work.',
        'monitor_active'=>'Work is running. Check progress and look for independent next steps.',
        'respect_pause'=>'Keep paused tasks on hold. Check other sources for work.',
        'watch_sources'=>'No new source changes were detected. Check again on schedule.',
        default=>null,
    };
    return $label?['reason'=>$reason,'label'=>$label,'interval'=>$decision['interval']]:null;
}

function vp3_specialist_review_facts_v1(array $row,int $now):array
{
    $due=(int)($row['next_review_epoch']??0);
    $eligible=vp3_review_eligible_at_v2($row);
    $attempt=(int)($row['attempt_epoch']??0);
    $coverage=$row['coverage']??'unobserved';
    $retry=(int)($row['retry_epoch']??0);
    $lease=(int)($row['lease_until']??0);
    $phase=match(true){
        !$due=>'off',$lease>$now=>'inspecting',$retry>$now=>'retry_scheduled',
        $lease>0=>'inspection_interrupted',$eligible<=$now=>'due',
        $coverage==='unobserved'=>'first_review',$row['handoff']=>'awaiting_ob1',default=>'scheduled',
    };
    $out=['phase'=>$phase,'eligible_epoch'=>$eligible?:null,'worker_wait_seconds'=>$eligible?max(0,$now-$eligible):0,
        'coverage_wait_seconds'=>$due?max(0,$now-$due):0,'inspection_until'=>$lease?:null,
        'last_work_epoch'=>($row['last_work_epoch']??0)?:null,'attempt_epoch'=>$attempt?:null,'checked_epoch'=>($row['checked_epoch']??0)?:null,
        'failures'=>(int)$row['failures'],'findings'=>(int)$row['found'],'assignment'=>$row['assignment'],
        'assessment_run_id'=>$row['assessment_run_id']??null,'handoff'=>(bool)$row['handoff'],
        'detail'=>vp3_review_detail_v7(is_array($row['coverage_detail']??null)?$row['coverage_detail']:[])];
    if($coverage==='limited'&&!empty($row['partial_epoch'])){
        $out['partial_changed']=!empty($row['partial_changed']);
        $out['last_partial_change_epoch']=(int)$row['partial_epoch'];
    }
    if($decision=vp3_review_explanation_v1($row))$out['reflection']=$decision;
    elseif($coverage==='unconfigured'){
        $out['inactive_since_epoch']=$row['inactive_since_epoch']??null;
        $out['review_reason']='source_inactive';
    }elseif(in_array($coverage,['limited','queue_only','unavailable'],true)){
        $work=vp3_review_workload_v1($row['workload']??[]);
        $out['review_reason']=match(true){
            $coverage==='unavailable'||isset($row['reader_fault'])=>'reader_retry',
            $coverage==='queue_only'=>'queue_only',
            ($out['detail']['pages']??'')==='confirming'=>'confirm_pages',
            ($out['detail']['pages']??'')==='restarting'=>'restart_pages',
            ($out['detail']['pages']??'')==='scanning'=>'continue_pages',
            ($out['detail']['catalog']??'')==='unavailable'=>'catalog_retry',
            !empty($row['partial_changed'])=>'partial_changed',
            $work['waiting']+$work['running']+$work['expired']>0=>'partial_active',
            default=>'partial_unchanged',
        };
    }
    if(isset($row['workload']))$out['workload']=vp3_review_workload_v1($row['workload']);
    foreach(['reader_fault','queue_fault','coordination_fault'] as $key){
        if($failure=vp3_specialist_fault_public_v1($row[$key]??null))$out[$key]=$failure;
    }
    $out['recent']=[];
    foreach(array_slice(is_array($row['recent_checks']??null)?$row['recent_checks']:[],0,5) as $check){
        if(!is_array($check)||!is_int($check['at']??null)||$check['at']<1||$check['at']>$now
            ||!is_int($check['ms']??null)||!is_int($check['found']??null)
            ||!in_array($check['coverage']??null,['ready','limited','unconfigured','unavailable','queue_only'],true))continue;
        $out['recent'][]=['at'=>$check['at'],'ms'=>$check['ms'],'found'=>$check['found'],'coverage'=>$check['coverage'],
            'failure'=>vp3_specialist_fault_public_v1($check['failure']??null)];
    }
    return $out;
}

/** One bounded read of the current private Chat. No text or alert payloads. */
function vp3_specialist_reminder_debug_v1(PDO $db,array $user,int $agent,int $chat):array
{
    try{
        if($chat<1||!table_exists('agent_reminder_occurrences_v1')||!table_exists('agent_reminders_v1'))return ['state'=>'unavailable'];
        require_once __DIR__.'/agent-reminders-v1.php';
        $owner=(int)$user['id'];
        $principal=vp3_agent_chat_principal_v380($user,vp3_agent_chat_resolve_agent_v380($db,$user,$agent));
        $events=table_exists('agent_reminder_delivery_events_v2')?
            '(SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 d WHERE d.owner_user_id=o.owner_user_id AND d.reminder_id=r.id AND d.occurrence_id=o.id AND d.agent_scope_id=?)':'NULL';
        $query=$db->prepare("SELECT r.*,o.id AS occurrence,o.scheduled_at,o.wake_at,o.status AS occurrence_state,o.message_id AS post_id,
            o.presented_at,o.notified_at,$events AS deliveries FROM agent_reminders_v1 r JOIN agent_reminder_occurrences_v1 o
            ON o.owner_user_id=r.owner_user_id AND o.reminder_id=r.id WHERE r.owner_user_id=? AND r.conversation_id=?
            ORDER BY o.id DESC LIMIT 12");
        $query->execute($events==='NULL'?[$owner,$chat]:[$agent,$owner,$chat]);
        $items=[];
        $zones=array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true);
        foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
            if(!reminder_initiative_agent_visible_v1($db,$row,$principal)
                ||!vp3_participant_resource_v1($db,$user,$principal,'reminder',(int)$row['id']))continue;
            $item=['series'=>(int)$row['id'],'occurrence'=>(int)$row['occurrence'],'message'=>(int)$row['post_id'],
                'repeat_label'=>vp3_calendar_repeat_label_v1($row),
                'schedule_zone'=>isset($zones[$row['timezone']??''])?$row['timezone']:null,
                'deliveries'=>isset($row['deliveries'])?(int)$row['deliveries']:null,
                'state'=>in_array($row['occurrence_state'],['pending','done','dismissed'],true)?$row['occurrence_state']:'unknown'];
            foreach(['scheduled_at','wake_at','notified_at','presented_at','next_at'] as $key){
                if(is_string($row[$key]??null)&&preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\dZ?$/D',$row[$key]))$item[$key]=$row[$key];
            }
            $items[]=$item;
        }
        return ['state'=>$items?'ready':'empty','items'=>$items];
    }catch(Throwable $error){return ['state'=>'unavailable','failure'=>vp3_specialist_fault_v1($error,'reminders')];}
}
