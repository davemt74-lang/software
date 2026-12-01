<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-operating-outline-v1.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';
require_once __DIR__.'/agent-specialist-task-history-v1.php';

const VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1=300;

/** A worker-owned checkpoint. Reading a panel, typing or switching Chat never writes it. */
function vp3_specialist_cycle_read_v1(PDO $pdo,int $owner,int $agentId): array
{
    if($owner<1||$agentId<0)throw new InvalidArgumentException('Invalid specialist cycle scope.');
    $q=$pdo->prepare("SELECT metadata_json FROM agent_memory_items WHERE user_id=? AND CAST(COALESCE(user_agent_id,0) AS CHAR)=?
        AND memory_type='initiative_sweep' AND subject='specialist-work-cycle' AND is_active=1 ORDER BY id DESC LIMIT 1");
    $q->execute([$owner,(string)$agentId]);$raw=$q->fetchColumn();
    if($raw===false)return [];
    $state=json_decode((string)$raw,true,16);
    if(!is_array($state)||($state['contract']??null)!=='vp3.specialist-cycle.v1'
        ||($state['owner_user_id']??null)!==$owner||($state['agent_id']??null)!==$agentId
        ||!is_array($state['specialists']??null)||!is_int($state['next_review_epoch']??null)){
        throw new RuntimeException('Specialist review checkpoint is unavailable.',503);
    }
    foreach($state['specialists'] as $id=>$row){
        if(!isset(vp3_specialist_catalog_v1()[$id])||!is_array($row)||!is_array($row['stamp']??null))
            throw new RuntimeException('Specialist review checkpoint is unavailable.',503);
        if(($row['stamp']['id']??null)!==$id||!is_string($row['stamp']['entitlement_revision']??null)
            ||!in_array($row['outcome']??null,['resting','on_request','paused','assigned','work_checked','review_queued','work_found','no_work'],true)
            ||isset($row['assessment_run_id'])&&(!is_int($row['assessment_run_id'])||$row['assessment_run_id']<1))
            throw new RuntimeException('Specialist review checkpoint is unavailable.',503);
        foreach(['generation','global_generation','account_generation'] as $field){
            if(!is_int($row['stamp'][$field]??null)||$row['stamp'][$field]<0)
                throw new RuntimeException('Specialist review checkpoint is unavailable.',503);
        }
        foreach(['idle_since_epoch','last_work_epoch','checked_epoch','next_review_epoch'] as $field){
            if(!is_int($row[$field]??null)||$row[$field]<0)throw new RuntimeException('Specialist review checkpoint is unavailable.',503);
        }
    }
    return $state;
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

/** No inference here. The native scheduler checks each due specialist, then OB1 may assign bounded work. */
function vp3_specialist_cycle_reduce_v1(array $previous,array $access,array $work,int $now): array
{
    $rows=[];$due=[];
    foreach($access as $id=>$permission){
        if(!isset(vp3_specialist_catalog_v1()[$id]))continue;
        $stamp=vp3_specialist_runtime_stamp_v1($permission);
        $old=$previous[$id]??null;
        $row=is_array($old)&&($old['stamp']??null)===$stamp?$old:
            ['stamp'=>$stamp,'idle_since_epoch'=>$now,'last_work_epoch'=>0,'checked_epoch'=>0,
                'next_review_epoch'=>$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1,'outcome'=>'resting'];
        if(($permission['allowed']??false)!==true){
            $row['outcome']=($permission['reason']??null)==='on_request_only'?'on_request':'paused';
            $row['next_review_epoch']=0;$rows[$id]=$row;continue;
        }
        // Switching automation back on starts a fresh bounded wait; it does not replay an old due tick.
        if(in_array($row['outcome']??null,['on_request','paused'],true)){
            $row['idle_since_epoch']=$now;$row['next_review_epoch']=$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
            $row['outcome']='resting';
        }
        $latest=$work[$id]??[];
        $lastWork=min($now,max(0,(int)($latest['last_work_epoch']??0)));
        if($lastWork>$row['last_work_epoch']){
            $row['last_work_epoch']=$lastWork;
            if($lastWork>$row['idle_since_epoch']){
                $row['idle_since_epoch']=$lastWork;
                $row['next_review_epoch']=$lastWork+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
            }
        }
        if(($latest['pending']??false)===true){
            $row['outcome']='assigned';
            $row['next_review_epoch']=$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
        }elseif($row['next_review_epoch']<=$now){
            $due[]=$id;$row['checked_epoch']=$now;
            $row['next_review_epoch']=$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
            $row['outcome']='work_checked';
            unset($row['assessment_run_id']);
        }
        $rows[$id]=$row;
    }
    $times=array_filter(array_column($rows,'next_review_epoch'),static fn(int $at):bool=>$at>0);
    return ['specialists'=>$rows,'due'=>$due,'next_review_epoch'=>$times?min($times):$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1];
}

function vp3_specialist_cycle_write_v1(PDO $pdo,array $user,int $agentId,array $state): void
{
    if(!$pdo->inTransaction()||vp3_agent_memory_scope_current_v410($user)!==$agentId)
        throw new LogicException('Specialist checkpoints require the native locked owner/Agent scope.');
    $record=['contract'=>'vp3.specialist-cycle.v1','owner_user_id'=>(int)$user['id'],'agent_id'=>$agentId,
        'specialists'=>$state['specialists'],'next_review_epoch'=>$state['next_review_epoch']];
    // Reuse the operational namespace excluded by native background Brain recall.
    // A review timestamp must never become fresh evidence for its own next job.
    if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep','specialist-work-cycle','Specialist work discovery checkpoint.',$record)<1)
        throw new RuntimeException('Specialist review checkpoint could not be saved.',503);
}

function vp3_specialist_cycle_due_v1(PDO $pdo,array $user,int $agentId,int $now): bool
{
    $state=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    return !$state||$state['next_review_epoch']<=$now;
}

/** Only native task timestamps affect the resting clock. No owner activity clock is consulted. */
function vp3_specialist_cycle_tick_v1(PDO $pdo,array $user,array $binding,int $now): array
{
    require_once __DIR__.'/agent-specialist-task-history-v1.php';
    $agentId=vp3_initiative_binding_agent_v1($binding);
    $previous=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    $access=vp3_specialist_cycle_access_v1($pdo,$user);
    $work=vp3_specialist_task_activity_v1($pdo,(int)$user['id'],$agentId,$access,$binding);
    $state=vp3_specialist_cycle_reduce_v1($previous['specialists']??[],$access,$work,$now);
    vp3_specialist_cycle_write_v1($pdo,$user,$agentId,$state);
    return $state;
}

/** An assessment is shared; a timer alone never marks a specialist Thinking or Working. */
function vp3_specialist_cycle_assigned_v1(PDO $pdo,array $user,array $binding,array $cycle,int $runId): void
{
    if($runId<1||!$cycle['due'])return;
    foreach($cycle['due'] as $id){
        $cycle['specialists'][$id]['outcome']='review_queued';
        $cycle['specialists'][$id]['assessment_run_id']=$runId;
    }
    vp3_specialist_cycle_write_v1($pdo,$user,vp3_initiative_binding_agent_v1($binding),$cycle);
}

/** Complete only the current generation's exact queued review. Revocation or a newer review wins. */
function vp3_specialist_cycle_complete_v1(PDO $pdo,array $user,array $binding,int $runId,array $admitted,int $now): void
{
    $agentId=vp3_initiative_binding_agent_v1($binding);
    $cycle=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    if(!$cycle)return;
    $access=vp3_specialist_cycle_access_v1($pdo,$user);$changed=false;
    foreach($cycle['specialists'] as $id=>&$row){
        if(($row['assessment_run_id']??null)!==$runId||($access[$id]['allowed']??false)!==true
            ||$row['stamp']!==vp3_specialist_runtime_stamp_v1($access[$id]))continue;
        $row['outcome']=isset($admitted[$id])?'work_found':'no_work';
        $row['checked_epoch']=$now;$row['next_review_epoch']=$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
        unset($row['assessment_run_id']);$changed=true;
    }
    unset($row);
    if($changed){
        $times=array_filter(array_column($cycle['specialists'],'next_review_epoch'),static fn(int $at):bool=>$at>0);
        $cycle['next_review_epoch']=$times?min($times):$now+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1;
        vp3_specialist_cycle_write_v1($pdo,$user,$agentId,$cycle);
    }
}

/** Read-only presentation, after the caller's native owner/Agent/conversation checks. */
function vp3_specialist_cycle_present_v1(PDO $pdo,array $user,int $agentId,int $cid,array $policy,array $specialists,
    array $items,int $now,bool $includeTasks): array
{
    $access=vp3_specialist_cycle_access_v1($pdo,$user,false);
    $cycle=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],$agentId);
    $activity=$includeTasks?vp3_specialist_task_activity_v1($pdo,(int)$user['id'],$agentId,$access,$policy):[];
    $rows=array_column($specialists,null,'id');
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
    $tasks=[];
    if($includeTasks&&$cid>0){
        require_once __DIR__.'/agent-specialist-task-history-v1.php';
        $tasks=vp3_specialist_recent_tasks_v1($pdo,$user,$agentId,$cid,$items,$now);
    }
    foreach($access as $id=>$permission){
        if(!$permission['allowed']){unset($rows[$id]);continue;}
        $rows[$id]??=['id'=>$id,'state'=>'idle','detail'=>'','progress'=>null];
        $checkpoint=$cycle['specialists'][$id]??null;
        if(is_array($checkpoint)&&$checkpoint['stamp']!==vp3_specialist_runtime_stamp_v1($permission))$checkpoint=null;
        $review=$reviewStates[$checkpoint['assessment_run_id']??0]??null;
        if(is_array($review)&&in_array($review['status'],['failed','cancelled','paused'],true))$checkpoint['outcome']='review_failed';
        elseif(is_array($review)&&$review['status']==='executing'
            &&vp3_specialist_task_epoch_v1($review['lease_expires_at'])<=$now)$checkpoint['outcome']='review_interrupted';
        $enabled=($policy['enabled']??false)===true&&($permission['activity_mode']??null)==='proactive';
        $rows[$id]['work_cycle']=['enabled'=>$enabled,'observed_epoch'=>$now,'interval_seconds'=>300,
            'idle_since_epoch'=>$checkpoint['idle_since_epoch']??null,
            'checked_epoch'=>$checkpoint['checked_epoch']??null,
            'next_review_epoch'=>$enabled?($checkpoint['next_review_epoch']??null):null,
            'outcome'=>$enabled?($checkpoint['outcome']??'worker_not_observed'):
                (($permission['activity_mode']??null)==='on_request'?'on_request':'paused')];
        if(is_array($checkpoint)&&!empty($activity[$id]['pending'])){
            $rows[$id]['work_cycle']['idle_since_epoch']=null;
            $rows[$id]['work_cycle']['next_review_epoch']=null;
            if($enabled)$rows[$id]['work_cycle']['outcome']='assigned';
        }elseif(is_array($checkpoint)&&($activity[$id]['last_work_epoch']??0)>($checkpoint['idle_since_epoch']??0)
            &&$activity[$id]['last_work_epoch']<=$now){
            $rows[$id]['work_cycle']['idle_since_epoch']=$activity[$id]['last_work_epoch'];
            if($enabled)$rows[$id]['work_cycle']['next_review_epoch']=max((int)($checkpoint['next_review_epoch']??0),
                $activity[$id]['last_work_epoch']+VP3_SPECIALIST_IDLE_REVIEW_SECONDS_V1);
        }
        if($includeTasks)$rows[$id]['recent_tasks']=$tasks[$id]??[];
        if(in_array($rows[$id]['state'],['working','thinking'],true)){
            $rows[$id]['work_cycle']['idle_since_epoch']=null;
            foreach($tasks[$id]??[] as $task){
                if($task['state']==='working'){$rows[$id]['work_phase']=$task['phase'];break;}
            }
        }
    }
    if(isset($rows['ob1'])&&$includeTasks)$rows['ob1']['recent_tasks']=$tasks['ob1']??[];
    return array_values($rows);
}
