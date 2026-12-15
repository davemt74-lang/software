<?php
declare(strict_types=1);
require_once __DIR__."/phone-project-misses-v1.php";

// Only move a branch when all its remaining dependencies can travel with it.
// In particular an "all prior steps" hold cannot be silently narrowed.
function vp3_recovery_branch_v1(array $steps,int $n):array
{
    if(($steps[$n]['state']??null)!=='assigned')return [];
    $branch=[$n=>1];
    foreach($steps as $k=>$s){
        if($k<=$n||$s['state']!=='waiting')continue;
        $after=(int)$s['prerequisite'];
        if($after===-1){
            foreach($steps as $i=>$prior){
                if($i>=$k)break;
                if(!isset($branch[$i])&&!in_array($prior['state'],['approved','skipped','moved'],true))return [];
            }
        }elseif(!isset($branch[$after]))continue;
        $branch[$k]=count($branch)+1;
    }
    return $branch;
}

function vp3_recovery_links_v1(PDO $pdo,int $uid,string $id):array
{
    if(!vp3_recovery_ready_v1($pdo))return [];
    return vp3_phone_sql_v1($pdo,'SELECT parent_id,child_id,ordinal FROM vp3_phone_separations_v1
        WHERE owner_user_id=? AND (parent_id=? OR child_id=?)',[$uid,$id,$id])->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_recovery_backups_v1(PDO $pdo,array $ctx,array $route,array $people):array
{
    // Also exclude phones that declined or lost access during this offer.
    $current=vp3_phone_sql_v1($pdo,'SELECT DISTINCT device_id FROM vp3_phone_information_v1
        WHERE owner_user_id=? AND work_id=? AND work_round=?',[$ctx[0],$route['work_id'],$route['work_round']])->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter($people,static fn($p)=>!in_array($p['binding']['device_id'],$current,true)
        &&$p['preference']!=='avoid'&&!$p['load']['blocked']&&!$p['load']['overdue']));
}

function vp3_recovery_decide_v1(PDO $pdo,array $ctx,array $input,int $now):array
{
    vp3_phone_information_need_v1(vp3_recovery_ready_v1($pdo),503);
    $uid=$ctx[0];$id=vp3_phone_information_id_v1($input['project_id']??null);
    $project=vp3_project_get_v1($pdo,$ctx,$id);
    $n=$input['step']??null;
    vp3_phone_information_need_v1($project&&$project['state']==='active'&&is_int($n)
        &&(int)$project['revision']===($input['revision']??null),409);
    $steps=vp3_project_steps_v1($pdo,$uid,$id);
    $step=$steps[$n]??null;
    vp3_phone_information_need_v1($step&&$step['state']==='assigned'&&$step['task_id'],409);
    $route=vp3_dispatch_route_v1($pdo,$ctx,(int)$step['task_id']);
    $card=vp3_dispatch_card_v1($pdo,$route,$now);
    vp3_phone_information_need_v1($card['stamp']===($input['stamp']??null)&&$card['status']!=='review'&&vp3_work_task_open_v1($pdo,$route),409);
    if($input['operation']==='project_backup'){
        $backups=vp3_recovery_backups_v1($pdo,$ctx,$route,vp3_dispatch_people_v1($pdo,$ctx,$now));
        $binding=vp3_project_binding_v1($pdo,$uid,$input['recipient']??null,$now);
        vp3_phone_information_need_v1(in_array($binding,array_column($backups,'binding'),true),409);
        $hours=$input['hours']??null;
        vp3_phone_information_need_v1(is_int($hours)&&$hours>=1&&$hours<=672);
        $sent=vp3_dispatch_send_v1($pdo,$ctx,['message'=>$input['message']??null,'recipients'=>[$binding],
            'due'=>$now+3600*$hours,'timezone'=>$project['zone']],$now,$route);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_steps_v1 SET hours_due=? WHERE owner_user_id=? AND project_id=? AND ordinal=?',[$hours,$uid,$id,$n]);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_projects_v1 SET revision=revision+1,updated_epoch=? WHERE owner_user_id=? AND project_id=?',[$now,$uid,$id]);
        vp3_project_monitor_v1($pdo,$ctx,$id,$now,false);
        vp3_project_post_v1($pdo,$ctx,$id);
        return ['project_id'=>$id]+$sent;
    }
    $branch=vp3_recovery_branch_v1($steps,$n);
    vp3_phone_information_need_v1($branch&&count($steps)>1&&count($branch)<count($steps),409);
    // Keep the canonical task and exchange, including any in-flight evidence. No
    // new dispatch or completion is implied by separating the follow-up.
    vp3_phone_information_need_v1((int)vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_phone_projects_v1
        WHERE owner_user_id=? AND state IN ('active','paused')",[$uid])->fetchColumn()<12,429);
    $child=bin2hex(random_bytes(16));
    $title='Follow-up · '.$step['label'];
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_projects_v1(owner_user_id,agent_id,conversation_id,project_id,title,zone,fingerprint,state,revision,updated_epoch)
        VALUES(?,?,?,?,?,?,?,'active',1,?)",[...$ctx,$child,$title,$project['zone'],hash('sha256',$child),$now]);
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_project_runs_v1(owner_user_id,project_id,started_epoch,finished_epoch,check_epoch)
        VALUES(?,?,?,0,?)',[$uid,$child,$now,$now]);
    foreach($branch as $old=>$new){
        $s=$steps[$old];$after=(int)$s['prerequisite'];
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_steps_v1 SET state='moved',task_id=NULL,recipient=NULL,payload=NULL
            WHERE owner_user_id=? AND project_id=? AND ordinal=?",[$uid,$id,$old]);
        vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_steps_v1(owner_user_id,project_id,ordinal,label,prerequisite,trigger_on,requirement,hold,hours_due,recipient,payload,state,task_id)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)",[$uid,$child,$new,$s['label'],$old===$n?0:($after===-1?-1:$branch[$after]),
                $old===$n?'always':$s['trigger_on'],$s['requirement'],$s['hold'],$s['hours_due'],$s['recipient'],$s['payload'],$s['state'],$s['task_id']]);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_separations_v1(owner_user_id,parent_id,ordinal,child_id) VALUES(?,?,?,?)',[$uid,$id,$old,$child]);
    }
    // No call to advance here. A split cannot release an instruction.
    $open=array_filter($steps,static fn($s)=>!isset($branch[$s['ordinal']])&&!in_array($s['state'],['approved','skipped','moved'],true));
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_projects_v1 SET revision=revision+1,state=?,updated_epoch=? WHERE owner_user_id=? AND project_id=?',
        [$open?'active':'complete',$now,$uid,$id]);
    foreach([$id,$child] as $pid){
        vp3_project_monitor_v1($pdo,$ctx,$pid,$now,false);
        vp3_project_post_v1($pdo,$ctx,$pid);
    }
    return ['project_id'=>$child,'parent_id'=>$id,'sent'=>0];
}

// Base risk on the current assignment, not the original project's clock.
// Suppress a generic warning when a more specific alert already explains it.
function vp3_recovery_risk_v1(array $card,int $now,int $next,int $hours,bool $missing):string
{
    if($missing||$card['extension']||!in_array($card['status'],['active','waiting','offered'],true)||$card['due']<=$now)return '';
    if($next>$now&&$next<=$now+86400&&$card['due']>=$next)
        return 'The next run is within 24 hours. This deadline falls at or after its start.';
    $warning=min(21600,$hours*900);
    if($card['due']-$now>$warning)return '';
    if($card['status']!=='active')return 'The deadline is close and no one has accepted the assignment.';
    if($now-$card['last']>=$warning)return 'The deadline is close and there has been no recent progress.';
    return '';
}

function vp3_recovery_advice_v1(array $s):string
{
    if(!empty($s['extension']))return 'Review the requested deadline before changing the assignment.';
    if($s['status']==='ready')return 'Check the recipient and instructions before releasing this step.';
    if($s['status']==='attention')return 'Choose a recipient with current permission before releasing this step.';
    if($s['status']==='closed')return 'Reopen the task in Tasks & Lists or stop this project.';
    if($s['status']==='review')return 'Review the submitted work before releasing the next step.';
    if($s['status']==='question')return 'Answer the open question so work can continue.';
    if($s['status']==='recovery')return 'Choose another eligible phone and write fresh instructions.';
    if($s['missing'])return 'Request the missing '.$s['need'].' before approving this step.';
    if(!empty($s['branch']))return 'Move this work and its dependent steps to a separate follow-up to keep the rest of the project moving.';
    return 'Check progress or review a backup before the next deadline.';
}
