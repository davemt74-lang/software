<?php
declare(strict_types=1);
require_once __DIR__.'/agent-project-evidence-v1.php';
require_once __DIR__.'/agent-preference-projects-v1.php';

function vp3_plan_preview_v1(array $input,array $roles,array $facts,int $now):array
{
    $spec=vp3_plan_input_v1($input,$now);
    $prior=vp3_plan_history_v1($facts['history'],vp3_plan_cohort_v1($spec));
    if(!empty($facts['missing'][vp3_plan_cohort_v1($spec)])){
        $prior['requireChoice']=true;$prior['records']=[];
        $prior['reason']='Some comparable task evidence is unavailable. Choose a workflow manually.';
    }
    $prior=vp3_pref_rank_v1($prior,$facts['priority']??null,$spec,$now);
    $selected=$spec['mode']==='auto'?$prior['suggested']:$spec['mode'];
    $steps=[];$load=$facts['load'];$ok=!$prior['requireChoice']||$spec['mode']!=='auto';
    foreach(vp3_plan_nodes_v2($spec) as $i=>$node){
        $rank=vp3_plan_rank_v1($node,$roles,$load,$prior['records'],$i,$spec['roles'][$i]??'');
        if(!$rank['role'])$ok=false;
        else $load[$rank['role']]=1+($load[$rank['role']]??0);
        $bad=count(array_filter($prior['records'],static fn($h)=>empty($h['clean'][$i])));
        if($bad>=2)$node['hours']+=(int)ceil($node['hours']/2);
        $steps[]=$node+$rank+['done'=>0,'setbacks'=>$bad];
    }
    $schedule=vp3_plan_schedule_v1($steps,$selected,$now,$spec['due']);
    foreach($steps as $i=>&$s){
        $s['due']=$schedule['due'][$i];$s['wait']=$schedule['deps'][$i];
        unset($s['roles']);
    }
    unset($s,$prior['records']);
    $risk=$schedule['finish']>$spec['due'];
    $avg=$prior['comparison'][$selected]['meanCost'];
    $cost=$spec['budget']!==null&&$avg!==null&&$avg>$spec['budget'];
    $view=['spec'=>$spec,'mode'=>$selected,'steps'=>$steps,'risk'=>$risk,'costRisk'=>$cost,'ready'=>$ok]+$prior;
    return $view+['token'=>vp3_strategy_hash_v1([$view,$facts['priority']['run']??null]),'finish'=>$schedule['finish']];
}

function vp3_plan_view_v1(string $id,array $p,array $facts,array $roles,int $now):array
{
    $spec=$p['spec'];$nodes=vp3_plan_nodes_v2($spec);
    $past=vp3_plan_history_v1($facts['history'],vp3_plan_cohort_v1($spec));
    $steps=[];$proof=true;$count=0;$risks=[];$spend=0;
    foreach($p['steps'] as $i=>$s){
        $t=$facts['tasks'][$s['task']]??null;$owner=$roles[$s['role']]??null;
        $ok=$t&&vp3_plan_task_key_v1($t)===$s['key']&&(!$s['done']||$t['status']==='completed');
        $sameGrant=$s['stamp']===($owner['stamp']??$facts['accepted_stamps'][$s['role']]??null);
        $renew=$ok&&$s['done']&&isset($s['completion'])&&($t['completion']??null)!==$s['completion'];
        if($renew||($s['done']&&$s['used']&&!$sameGrant))$ok=false;
        if(!$ok)$proof=false;
        $available=$owner&&!$owner['busy']&&$s['stamp']===$owner['stamp'];
        $bad=count(array_filter($past['records'],static fn($h)=>empty($h['clean'][$i])));
        $spend+=$s['cost'];$count+=(int)(bool)$s['done'];
        $steps[]=$s+$nodes[$i]+['native'=>$ok?$t['status']:'unavailable','available'=>$available,
            'name'=>$owner['name']??'Unavailable specialist','setbacks'=>$bad,
            'can_reconfirm'=>$renew&&$available];
    }
    // Rebuild the entire dependency chain from current native receipts.
    // A reopened accepted step and its descendants stay on hold even when
    // another independent branch has work ready for the owner.
    $scheduleSteps=$steps;$invalid=[];
    foreach($scheduleSteps as $i=>&$node){
        $blocked=$node['native']==='unavailable'||array_intersect($node['needs'],array_keys($invalid))
            ||($p['mode']==='sequence'&&$invalid);
        if(!$blocked)continue;
        $invalid[$i]=true;
        if($node['done'])$count--;
        $node['done']=0;
    }
    unset($node);
    $schedule=vp3_plan_schedule_v1($scheduleSteps,$p['mode'],$now,$p['due']);
    $next=[];$reassign=false;
    foreach($steps as $i=>&$s){
        $wait=$schedule['deps'][$i]??[];$s['wait']=$wait;
        $state=match(true){
            $s['native']==='unavailable'=>'missing',
            isset($invalid[$i])=>'waiting',
            (bool)$s['done']=>'accepted',
            !$s['available']=>'access',
            $s['native']==='cancelled'=>'cancelled',
            $s['issue']!==''=>'blocked',
            (bool)$wait=>'waiting',
            $s['native']==='completed'=>'review',
            $s['native']==='waiting'=>'waiting_task',
            default=>'ready'
        };
        if($wait||$p['paused'])$s['can_reconfirm']=false;
        $s['state']=$state;
        if($state==='accepted')continue;
        if(in_array($state,['ready','review'],true))$next[]=$i;
        $problem=match($state){
            'missing'=>$s['can_reconfirm']?'Task completed again. Review the updated result.':'Task changed, reopened or is no longer accessible. Restore the original evidence.',
            'access'=>'Specialist unavailable. Review a replacement.',
            'blocked'=>VP3_PLAN_BLOCKS_V1[$s['issue']].'. Resolve the blocker before continuing.',
            'cancelled'=>'Task cancelled. Replace it or end the project.',
            'waiting_task'=>'Task waiting. Check its prerequisites in Tasks & Lists.',
            default=>null
        };
        if($problem)$risks[]='Step '.($i+1).' · '.$problem;
        if($s['due']<$now)$risks[]='Step '.($i+1).' is overdue.';
        elseif($schedule['finish']>$p['due']||$s['due']<=$now+$s['hours']*3600){
            if(!$wait)$risks[]='Step '.($i+1).' needs attention now to protect the deadline.';
        }
        if($s['setbacks']>=2)$risks[]='Step '.($i+1).' had setbacks in '.$s['setbacks'].' similar projects. Check inputs early.';
        if(!$s['available'])$reassign=true;
    }
    unset($s);
    $total=count($steps);$cap=$spec['budget'];$avg=$past['comparison'][$p['mode']]['meanCost'];
    if($cap!==null&&$spend>$cap)array_unshift($risks,'Recorded spending exceeds the project budget.');
    elseif($cap!==null&&$avg!==null&&$avg>$cap)$risks[]='Average cost of comparable work exceeds this budget.';
    if($count<$total&&$schedule['finish']>$p['due'])array_unshift($risks,'Remaining work is forecast to miss the deadline.');
    $release=$spec['release_ref']??null;
    if($release!==null&&!isset($facts['releases'][$release])){
        $proof=false;$next=[];
        foreach($steps as $index=>$step)$steps[$index]['can_reconfirm']=false;
        array_unshift($risks,'Release facts or permissions changed. Confirm a current review before resuming.');
    }
    $status=match(true){
        $p['paused']=>'paused',!$proof&&!$next=>'suspended',$reassign=>'reassign',!$next=>'blocked',$risks!==[]=>'risk',default=>'active'
    };
    $res=['id'=>$id,'goal'=>$spec['goal'],'kind'=>$spec['kind'],'list'=>$p['list'],'mode'=>$p['mode'],'due'=>$p['due'],
        'total'=>$total,'accepted'=>$count,'spent'=>$spend,'budget'=>$cap,'changes'=>$p['changes'],'paused'=>$p['paused'],
        'status'=>$status,'risks'=>$risks,'next'=>$next,'steps'=>$steps,'undo'=>$p['undo']!==null,'comparison'=>$past['comparison']];
    $res['graph_version']=$spec['graph_version']??1;
    $res['forecast_due']=$spec['due'];
    $res['evidence_missing']=!$proof;
    foreach($res['steps'] as $i=>&$step){
        $step['receipt']=vp3_strategy_hash_v1([$id,$step['step_id'],$step['task'],$step['key'],$step['native'],$step['done'],
            $facts['tasks'][$step['task']]['completion']??null]);
        $step['outcome']=match(true){
            isset($invalid[$i])=>'unverified',
            $step['state']==='accepted'=>$step['used']?'owner_confirmed_contribution':'owner_completed',
            default=>'pending'
        };
    }
    unset($step);
    $res['token']=vp3_strategy_hash_v1([$id,$p,$res]);
    foreach($res['steps'] as &$s)unset($s['key'],$s['stamp'],$s['roles'],$s['completion']);
    return $res+['finish'=>$schedule['finish']];
}

function vp3_plan_rework_v1(array $p,array $view,array $roles,array $facts,?int $deadline,int $now):array
{
    vp3_plan_require_v1(!in_array($view['status'],['paused','suspended'],true));
    $due=$deadline??$p['due'];$spec=$p['spec'];
    vp3_plan_require_v1($deadline===null||($deadline>$now&&$deadline<=$now+366*86400),422);
    $history=vp3_plan_history_v1($facts['history'],vp3_plan_cohort_v1($spec));
    if(!empty($facts['missing'][vp3_plan_cohort_v1($spec)]))$history['records']=[];
    $nodes=vp3_plan_nodes_v2($spec);$steps=[];$changes=[];$load=$facts['load'];
    $mode=$p['mode'];
    if($mode==='sequence'&&!$history['comparison']['parallel']['veto']&&($view['risks']||$view['finish']>$due)){
        $mode='parallel';$changes[]='Let independent steps run together. Keep every prerequisite.';
    }
    if($due!==$p['due'])$changes[]='Change the project deadline. The original target still counts in learning.';
    foreach($p['steps'] as $i=>$s){
        $v=$view['steps'][$i];$role=$s['role'];
        if(!$s['done']&&(!$v['available']||$s['issue']==='delay'||$s['issue']==='access')){
            $pool=$roles;unset($pool[$role]);
            $pick=vp3_plan_rank_v1($nodes[$i],$pool,$load,$history['records'],$i);
            if($pick['role']){
                $role=$pick['role'];$changes[]='Step '.($i+1).' · '.$v['name'].' → '.$roles[$role]['name'].'. '.$pick['why'];
                $load[$role]=($load[$role]??0)+1;
                $s['role']=$role;$s['stamp']=$pick['stamp'];
            }else vp3_plan_require_v1($v['available']);
        }
        $steps[]=$s+$nodes[$i];
    }
    $schedule=vp3_plan_schedule_v1($steps,$mode,$now,$due);$assignments=[];
    foreach($steps as $i=>$s){
        $target=$schedule['due'][$i]??$s['due'];
        if($target!==$s['due'])$changes[]='Step '.($i+1).' · adjust the target time.';
        $assignments[]=[$s['role'],$s['stamp'],$target];
    }
    $plan=compact('mode','due','assignments');
    if(isset($spec['graph_version']))$plan['step_ids']=array_column($nodes,'step_id');
    $labels=[];
    foreach($assignments as $i=>[$role,,$target])$labels[]=['name'=>$roles[$role]['name']??'Previously accepted','due'=>$target];
    $review=['changes'=>$changes,'mode'=>$mode,'due'=>$due,'plan'=>$labels,'risk'=>$schedule['finish']>$due];
    return ['private'=>$plan,'public'=>$review+['token'=>vp3_strategy_hash_v1([$view['token'],$plan,$review]),'finish'=>$schedule['finish']]];
}

function vp3_plan_apply_v1(array &$p,array $next,array $roles,bool $undo):void
{
    $backup=['mode'=>$p['mode'],'due'=>$p['due'],'assignments'=>[]];
    if(isset($p['spec']['graph_version'])){
        $backup['step_ids']=array_column($p['steps'],'step_id');
        vp3_plan_require_v1($backup['step_ids']===($next['step_ids']??null));
    }
    foreach($p['steps'] as $i=>&$s){
        $backup['assignments'][]=[$s['role'],$s['stamp'],$s['due']];
        if($s['done'])continue;
        [$k,$stamp,$due]=$next['assignments'][$i];
        vp3_plan_require_v1(isset($roles[$k])&&!$roles[$k]['busy']&&$roles[$k]['stamp']===$stamp);
        $s['role']=$k;$s['stamp']=$stamp;$s['due']=$due;
    }
    unset($s);
    $p['mode']=$next['mode'];$p['due']=$next['due'];$p['changes']++;$p['undo']=$undo?null:$backup;
}
