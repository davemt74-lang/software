<?php
declare(strict_types=1);

// Observations are rebuilt from the current owner, routes and grants. Only
// opaque project references, choices and the original proof survive a review.
const VP3_DECISION_GOALS_V1=['accuracy'=>'Accuracy','interruptions'=>'Fewer interruptions','speed'=>'Speed','quality'=>'First-pass quality'];
const VP3_DECISION_CONTEXTS_V1=['routine'=>'Routine','unfamiliar'=>'Unfamiliar'];
const VP3_DECISION_STATES_V1=['completed','pending','overdue','abandoned','rejected','unsuccessful'];

function vp3_decision_status_v1(string $project,array $rows,int $now):string
{
    if($project==='stopped')return 'abandoned';
    $overdue=$failed=$rejected=false;
    foreach($rows as $r){
        $stage=$r['work_stage'];$state=$r['state'];
        if($stage==='approved'||$stage==='review')continue;
        if($state==='declined'||$stage==='declined')$rejected=true;
        elseif(in_array($state,['canceled','expired','failed'],true)||$stage==='canceled'||(int)$r['expires_epoch']<=$now)$failed=true;
        elseif((int)$r['work_due']>0&&(int)$r['work_due']<=$now)$overdue=true;
    }
    return $rejected?'rejected':($failed?'unsuccessful':($overdue?'overdue':'pending'));
}

function vp3_decision_open_v1(PDO $pdo,array $ctx,array $p,int $now):?array
{
    $steps=vp3_project_steps_v1($pdo,$ctx[0],$p['project_id']);
    if(count($steps)<2||count($steps)>8)return null;
    $shape=$rows=[];$start=(int)$p['started_epoch'];$failed=false;
    foreach($steps as $s){
        $shape[]=['label'=>$s['label'],'need'=>$s['requirement'],'after'=>(int)$s['prerequisite'],'when'=>$s['trigger_on'],
            'hold'=>(bool)$s['hold'],'hours'=>(int)$s['hours_due']];
        if(!$s['task_id']){
            if($s['state']==='attention')$failed=true;
            continue;
        }
        try{$route=vp3_dispatch_route_v1($pdo,$ctx,(int)$s['task_id']);}
        catch(RuntimeException $e){if(!$e instanceof PDOException&&$e->getCode()===404)return null;throw $e;}
        $meta=json_decode($route['metadata_json']??'',true);
        if(!is_array($meta)||!empty($meta['archived_at']))return null;
        if(($meta['task_status']??'')==='cancelled')$failed=true;
        $current=vp3_dispatch_rows_v1($pdo,$route,$now);
        if(!$current)return null;
        // A handoff can have multiple offers. One live offer still counts as open.
        $live=array_filter($current,static fn($r)=>vp3_dispatch_live_v1($r,$now)||$r['work_stage']==='approved');
        foreach($live?:$current as $r){
            $start=min($start,(int)$r['created_epoch']);$rows[]=$r;
        }
    }
    $status=vp3_decision_status_v1($p['state'],$rows,$now);
    if($failed&&$status==='pending')$status='unsuccessful';
    return ['key'=>vp3_lesson_shape_v1($shape),'start'=>$start,'status'=>$status,'title'=>$p['title']];
}

function vp3_decision_completed_v1(array $case):array
{
    $questions=$corrections=$late=0;$skipped=$work=[];
    foreach($case['steps'] as $i=>$s){
        if($s['skip']){$skipped[]=$i;continue;}
        $questions+=$s['questions']+$s['blocks'];$corrections+=$s['corrections'];
        $late+=(int)($s['late']>0);$work[$i]=$s['work'];
    }
    return ['key'=>$case['key'],'title'=>$case['title'],'status'=>'completed','start'=>$case['start'],
        'speed'=>$case['duration'],'accuracy'=>$corrections,'interruptions'=>$questions,'late'=>$late,
        'quality'=>(int)(bool)($questions+$corrections+$late),'skipped'=>$skipped,'work'=>$work];
}

function vp3_decision_totals_v1(array $rows):array
{
    $counts=array_fill_keys(VP3_DECISION_STATES_V1,0);
    foreach($rows as $r)$counts[$r['status']]++;
    return $counts;
}

function vp3_decision_goal_v1(array $rows,?string $choice):array
{
    // Count affected projects rather than letting a single long exchange
    // define a preference. An explicit owner choice always takes precedence.
    $signals=['accuracy'=>0,'interruptions'=>0,'speed'=>0];
    foreach($rows as $row){
        $signals['accuracy']+=(int)!empty($row['accuracy']);
        $signals['interruptions']+=(int)!empty($row['interruptions']);
        $signals['speed']+=(int)($row['status']==='overdue'||!empty($row['late']));
    }
    arsort($signals);$best=array_key_first($signals);$votes=array_values($signals);
    $learned=$votes[0]>=2&&$votes[0]>$votes[1]?$best:'quality';
    $goal=$choice??$learned;
    $why=$choice?'Your choice for this workflow.':match($learned){
        'accuracy'=>$votes[0].' projects needed corrections.',
        'interruptions'=>$votes[0].' projects had questions or blockers.',
        'speed'=>$votes[0].' projects missed a deadline.',
        default=>'No single problem dominates. Look for clean, on-time completion.'
    };
    return ['goal'=>$goal,'label'=>VP3_DECISION_GOALS_V1[$goal],'manual'=>$choice!==null,'why'=>$why,
        'totals'=>vp3_decision_totals_v1($rows)];
}

// Recent projects are bounded. Pin all referenced projects for current
// comparisons so unrelated work cannot evict a control or original proof.
function vp3_decision_projects_v1(PDO $pdo,array $ctx,array $state,int $now):array
{
    $runs=schema_metadata_table_exists($pdo,'vp3_phone_project_runs_v1');
    $select=$runs?'COALESCE(r.started_epoch,p.updated_epoch) AS started_epoch':'p.updated_epoch AS started_epoch';
    $join=$runs?' LEFT JOIN vp3_phone_project_runs_v1 r ON r.owner_user_id=p.owner_user_id AND r.project_id=p.project_id':'';
    $sql="SELECT p.*,$select FROM vp3_phone_projects_v1 p$join
        WHERE p.owner_user_id=? AND p.agent_id=? AND p.conversation_id=? AND p.updated_epoch>? AND p.revision>0";
    $args=[...$ctx,max($state['after'],$now-VP3_PHONE_INFO_RETENTION_V1)];
    $recent=vp3_phone_sql_v1($pdo,$sql.' ORDER BY p.updated_epoch DESC,p.project_id DESC LIMIT 48',$args)->fetchAll(PDO::FETCH_ASSOC);
    $seen=array_column($recent,null,'project_id');$pinned=[];
    foreach($state['active'] as $saved){
        array_push($pinned,...array_keys($saved['proof']),...$saved['trials']);
        foreach($saved['test']['runs']??[] as $list)foreach($list as [$id])$pinned[]=$id;
        foreach($saved['test']['watch']??[] as $list)array_push($pinned,...$list);
    }
    $missing=array_values(array_diff(array_unique($pinned),array_keys($seen)));
    if($missing){
        $where=implode(',',array_fill(0,count($missing),'?'));
        $q=vp3_phone_sql_v1($pdo,$sql." AND p.project_id IN ($where) ORDER BY p.project_id",[...$args,...$missing]);
        array_push($recent,...$q->fetchAll(PDO::FETCH_ASSOC));
    }
    return $recent;
}
