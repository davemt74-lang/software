<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-operating-outline-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/agent-specialist-task-history-v1.php';

const VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1=300;

require_once __DIR__.'/agent-specialist-review-v2.php';

function vp3_specialist_cycle_read_v1(PDO $pdo,int $owner,int $agentId): array
{
    return vp3_review_load_v2($pdo,$owner,$agentId);
}

function vp3_specialist_cycle_access_v1(PDO $pdo,array $user,bool $background=true): array
{
    $out=[];
    if(vp3_specialist_management_rollout_v1($pdo)!==null){
        $state=vp3_specialist_management_state_v1($pdo,$user);
        foreach($state['specialists'] as $row){
            if($background&&$row['allowed']&&$row['activity_mode']!=='proactive'){
                $row['allowed']=false;$row['reason']='on_request_only';
            }
            $row['ready']=$state['ready'];$out[$row['id']]=$row;
        }
        return $out;
    }
    foreach(vp3_specialist_catalog_v1() as $id=>$definition){
        $out[$id]=vp3_specialist_runtime_access_v1($pdo,$user,$id,$background);
    }
    return $out;
}

function vp3_specialist_cycle_reduce_v1(array $previous,array $access,array $work,int $now): array
{
    $rows=[];$due=[];
    foreach($access as $id=>$permission){
        if(!isset(vp3_specialist_catalog_v1()[$id]))continue;
        $stamp=vp3_specialist_runtime_stamp_v1($permission);
        $row=$previous[$id]??null;
        if(($row['stamp']??null)!==$stamp||in_array($row['outcome']??null,['paused','on_request'],true))
            $row=vp3_review_initial_v2($stamp,$now);
        if(($permission['allowed']??false)!==true){
            $row=vp3_review_initial_v2($stamp,0);
            $row['outcome']=in_array($permission['reason']??null,['on_request_only','on_request'],true)?'on_request':'paused';
            $row['next_review_epoch']=0;
        }else{
            $latest=$work[$id]??[];
            $row['last_work_epoch']=max($row['last_work_epoch'],min($now,max(0,(int)($latest['last_work_epoch']??0))));
            $row['idle_since_epoch']=max($row['idle_since_epoch'],$row['last_work_epoch']);
            $row['pending']=($latest['pending']??false)===true;
            $row['workload']=vp3_review_workload_v1($latest['workload']??[]);
            $row['last_attempt_epoch']=min($now,max(0,(int)($latest['last_attempt_epoch']??0)));
            // Waiting, running and failed work never buy five more minutes of discovery time.
            if(vp3_review_eligible_at_v2($row)<=$now)$due[]=$id;
        }
        $rows[$id]=$row;
    }
    // Eligibility above still respects live leases and retry deadlines. Once
    // a lease expires, count the time already spent on that attempt so newer
    // repeat checks cannot push its replacement out of the recovery batch.
    $order=static fn($id)=>[max($rows[$id]['next_review_epoch'],$rows[$id]['retry_epoch']??0,
        $rows[$id]['attempt_epoch']),$rows[$id]['attempt_epoch'],$id];
    usort($due,static fn($a,$b)=>$order($a)<=>$order($b));
    return ['specialists'=>$rows,'due'=>$due,'next_review_epoch'=>vp3_review_next_v2($rows,$now)];
}

function vp3_specialist_cycle_write_v1(PDO $pdo,array $user,int $agentId,array $state): void
{
    vp3_review_save_v2($pdo,$user,$agentId,$state);
}

function vp3_specialist_cycle_due_v1(PDO $pdo,array $user,int $agentId,int $now): bool
{
    $state=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    return !$state||$state['next_review_epoch']<=$now;
}

function vp3_specialist_cycle_tick_v1(PDO $pdo,array $user,array $binding,int $now,bool $persist=true,bool $openOnly=false): array
{
    $agentId=vp3_initiative_binding_agent_v1($binding);
    $previous=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    $access=array_diff_key(vp3_specialist_cycle_access_v1($pdo,$user),$previous['invalid']??[]);
    $queueFault=null;
    try{$work=vp3_specialist_task_activity_v1($pdo,(int)$user['id'],$agentId,$access,$binding,$openOnly);}
    catch(PDOException $error){
        // Activity is optional telemetry. A failed aggregate must not stop
        // all native inspections or authorize work from stale records.
        if(!$pdo->inTransaction()||in_array((int)($error->errorInfo[1]??0),[1205,1213],true))throw $error;
        $queueFault=vp3_specialist_fault_v1($error,'queue');
        $work=[];
    }
    $expired=!empty($previous['binding_revision'])&&$previous['binding_revision']!==($binding['revision']??'');
    $state=vp3_specialist_cycle_reduce_v1($expired?[]:($previous['specialists']??[]),$access,$work,$now);
    $state['binding_revision']=$binding['revision']??'';
    $state['invalid']=$previous['invalid']??[];
    foreach($state['specialists'] as &$row){
        // An extra loop check reads open work only. Preserve the last
        // completed attempt from the ordinary full worker pass.
        if($openOnly&&!$expired){
            $prior=$previous['specialists'][$row['stamp']['id']]??null;
            if($prior&&$row['stamp']===$prior['stamp']&&!in_array($row['outcome'],['paused','on_request'],true))
                $row['last_attempt_epoch']=max($row['last_attempt_epoch'],$prior['last_attempt_epoch']??0);
        }
        if($queueFault){$row['queue_fault']=$queueFault;unset($row['workload']);}
        else unset($row['queue_fault']);
    }
    unset($row);
    if($persist)vp3_specialist_cycle_write_v1($pdo,$user,$agentId,$state);
    return $state;
}

/** Only acknowledge the latest persisted handoff. Never rewrite a clock from a caller's old snapshot. */
function vp3_specialist_cycle_assigned_v1(PDO $pdo,array $user,array $binding,array $cycle,int $runId): void
{
    if($runId<1||!$cycle['due'])return;
    $agentId=vp3_initiative_binding_agent_v1($binding);
    $current=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    if(!$current||$current['binding_revision']!==($binding['revision']??''))return;
    foreach($cycle['due'] as $id){
        if(!isset($current['specialists'][$id])||($cycle['specialists'][$id]['stamp']??null)!==$current['specialists'][$id]['stamp'])continue;
        $row=&$current['specialists'][$id];
        $row['outcome']='review_queued';
        $row['assignment']='queued';
        $row['assessment_run_id']=$runId;
        $row['handoff']=false;
        unset($row);
    }
    vp3_specialist_cycle_write_v1($pdo,$user,$agentId,$current);
}

/** Complete only the current generation's exact queued review. Revocation or a newer review wins. */
function vp3_specialist_cycle_complete_v1(PDO $pdo,array $user,array $binding,int $runId,array $admitted,int $now): void
{
    $agentId=vp3_initiative_binding_agent_v1($binding);
    $cycle=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    if(!$cycle||$cycle['binding_revision']!==($binding['revision']??''))return;
    $access=vp3_specialist_cycle_access_v1($pdo,$user);$changed=false;
    foreach($cycle['specialists'] as $id=>&$row){
        if(($row['assessment_run_id']??null)!==$runId||($access[$id]['allowed']??false)!==true
            ||$row['stamp']!==vp3_specialist_runtime_stamp_v1($access[$id]))continue;
        vp3_review_assignment_v2($row,$runId,isset($admitted[$id]));
        $changed=true;
    }
    unset($row);
    if($changed)vp3_specialist_cycle_write_v1($pdo,$user,$agentId,$cycle);
}

/** Read-only presentation, after the caller's native owner/Agent/conversation checks. */
function vp3_specialist_cycle_present_v1(PDO $pdo,array $user,int $agentId,int $cid,array $policy,array $specialists,
    array $items,int $now,bool $includeTasks,array &$issues=[]): array
{
    require_once __DIR__.'/agent-top-of-mind-specialists-v1.php';
    // Check access once, before either independent read. A failed grant
    // check must never fall back to previous tasks or a cached checkpoint.
    $access=vp3_specialist_cycle_access_v1($pdo,$user,false);
    $rows=array_column($specialists,null,'id');
    foreach($access as $id=>$permission){
        if(!$permission['allowed']){unset($rows[$id]);continue;}
        $rows[$id]??=['id'=>$id,'state'=>'idle','detail'=>'','progress'=>null];
    }
    $tasks=$includeTasks&&$cid>0?vp3_history_view_v8($pdo,$user,$agentId,$cid,$policy,$access,$items,$now,$issues):[];
    require_once __DIR__.'/agent-specialist-starters-v1.php';
    $intros=$includeTasks?vp3_starter_status_v1($pdo,$user,$agentId,$cid,$policy,$access):[];
    foreach($rows as $id=>&$row){
        if(isset($intros[$id]))$row['onboarding']=$intros[$id];
        unset($row['recent_tasks'],$row['task_history_unavailable'],$row['task_history']);
        if(!isset($tasks[$id]))continue;
        $history=$tasks[$id];
        if($history['state']==='unavailable')$row['task_history_unavailable']=true;
        else $row['recent_tasks']=$history['rows'];
        unset($history['rows']);
        $row['task_history']=$history;
    }
    unset($row);
    $progress=vp3_work_projection_v1('cycle',static fn()=>
        vp3_specialist_cycle_progress_v1($pdo,$user,$agentId,$cid,$policy,$access,$rows,$now,!empty($tasks)&&($issues['task_history']??null)!=='unavailable'),$issues);
    return array_values($progress??$rows);
}

function vp3_specialist_cycle_progress_v1(PDO $pdo,array $user,int $agentId,int $cid,array $policy,array $access,
    array $rows,int $now,bool $includeTasks):array
{
    $cycle=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    $queueFault=null;
    try{$activity=$includeTasks?vp3_specialist_task_activity_v1($pdo,(int)$user['id'],$agentId,$access,$policy):[];}
    catch(PDOException $error){$activity=[];$queueFault=vp3_specialist_fault_v1($error,'queue');}
    $reviews=[];
    foreach($cycle['specialists']??[] as $row){
        if(is_int($row['assessment_run_id']??null)&&$row['assessment_run_id']>0)$reviews[$row['assessment_run_id']]=true;
    }
    $reviewStates=[];
    if($reviews){
        $slots=implode(',',array_fill(0,count($reviews),'?'));
        $q=$pdo->prepare("SELECT id,status,lease_expires_at FROM agent_workflow_runs WHERE owner_user_id=?
            AND CAST(COALESCE(agent_id,0) AS CHAR)=? AND source_kind='agent_initiative' AND capability_key='initiative.plan'
            AND id IN ($slots)");
        $q->execute([(int)$user['id'],(string)$agentId,...array_keys($reviews)]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $run)$reviewStates[(int)$run['id']]=$run;
    }
    foreach($access as $id=>$permission){
        if(!$permission['allowed'])continue;
        $checkpoint=$cycle['specialists'][$id]??null;
        if(is_array($checkpoint)&&($checkpoint['stamp']!==vp3_specialist_runtime_stamp_v1($permission)
            ||(!empty($cycle['binding_revision'])&&($policy['revision']??'')!==$cycle['binding_revision'])))$checkpoint=null;
        $review=$reviewStates[$checkpoint['assessment_run_id']??0]??null;
        if(is_array($review)&&in_array($review['status'],['failed','cancelled','paused'],true))$checkpoint['outcome']='review_failed';
        elseif(is_array($review)&&$review['status']==='executing'
            &&vp3_specialist_task_epoch_v1($review['lease_expires_at'])<=$now)$checkpoint['outcome']='review_interrupted';
        $enabled=($policy['enabled']??false)===true&&($permission['activity_mode']??null)==='proactive';
        $rows[$id]['work_cycle']=['enabled'=>$enabled,'observed_epoch'=>$now,'interval_seconds'=>300,
            'idle_since_epoch'=>$checkpoint['idle_since_epoch']??null,
            'checked_epoch'=>($checkpoint['checked_epoch']??0)?:null,
            'coverage'=>isset($cycle['invalid'][$id])?'invalid':($checkpoint['coverage']??'unobserved'),
            'attempt_epoch'=>($checkpoint['attempt_epoch']??0)?:null,
            'retry_epoch'=>($checkpoint['retry_epoch']??0)?:null,
            'checking'=>$enabled&&($checkpoint['lease_until']??0)>$now,
            'assignment'=>$checkpoint['assignment']??'none',
            'pending'=>$includeTasks?($activity[$id]['pending']??false):($checkpoint['pending']??false),
            'awaiting_ob1'=>$enabled&&($checkpoint['handoff']??false),
            'next_review_epoch'=>$enabled?($checkpoint['next_review_epoch']??null):null,
            'outcome'=>$enabled?($checkpoint['outcome']??'worker_not_observed'):
                (($permission['activity_mode']??null)==='on_request'?'on_request':'paused')];
        if($includeTasks&&isset($activity[$id]['workload']))$rows[$id]['work_cycle']['workload']=vp3_review_workload_v1($activity[$id]['workload']);
        if($queueFault)$rows[$id]['work_cycle']['failure']=$queueFault;
        if(is_array($checkpoint)){
            $rows[$id]['work_cycle']['interval_seconds']=$checkpoint['reflection']['interval']??300;
            $rows[$id]['work_cycle']['diagnostics']=vp3_specialist_review_facts_v1($checkpoint,$now);
            if($queueFault)$rows[$id]['work_cycle']['diagnostics']['queue_fault']=$queueFault;
        }
        if(is_array($checkpoint)&&!empty($activity[$id]['pending'])){
            $rows[$id]['work_cycle']['idle_since_epoch']=null;
            if($enabled&&!in_array($rows[$id]['work_cycle']['outcome'],['review_failed','review_interrupted'],true))
                $rows[$id]['work_cycle']['outcome']='assigned';
        }elseif(is_array($checkpoint)&&($activity[$id]['last_work_epoch']??0)>($checkpoint['idle_since_epoch']??0)
            &&$activity[$id]['last_work_epoch']<=$now){
            $rows[$id]['work_cycle']['idle_since_epoch']=$activity[$id]['last_work_epoch'];
        }
        if(in_array($rows[$id]['state'],['working','thinking'],true)){
            $rows[$id]['work_cycle']['idle_since_epoch']=null;
            foreach($rows[$id]['recent_tasks']??[] as $task){
                if($task['state']==='working'){$rows[$id]['work_phase']=$task['phase'];break;}
            }
        }
    }
    if($agentId===($policy['agent_id']??0)&&$cid===($policy['conversation_id']??0)){
        foreach(vp3_role_progress_v3($pdo,$user,$policy,$access,$now) as $id=>$summary){
            if(!isset($rows[$id]))continue;
            $rows[$id]['report_progress']=$summary;
            if(!empty($summary['waiting_inspection'])&&isset($rows[$id]['work_cycle']))$rows[$id]['work_cycle']['awaiting_ob1']=true;
        }
    }
    return $rows;
}
