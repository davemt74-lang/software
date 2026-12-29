<?php
declare(strict_types=1);
require_once __DIR__.'/agent-project-planning-v1.php';
require_once __DIR__.'/agent-task-lifecycle-v123.php';

function vp3_plan_empty_v1(string $scope):array
{
    return ['version'=>1,'scope'=>$scope,'projects'=>[],'history'=>[]];
}

function vp3_plan_valid_v1(array $b):bool
{
    $digest=static fn($v)=>is_string($v)&&preg_match('/\A[a-f0-9]{64}\z/D',$v);
    $num=static fn($v)=>is_int($v)&&$v>=0;
    if(array_keys($b)!==array_keys(vp3_plan_empty_v1(''))||$b['version']!==1||!$digest($b['scope'])
        ||!is_array($b['projects'])||count($b['projects'])>3||!is_array($b['history'])||!array_is_list($b['history'])
        ||count($b['history'])>18||strlen(json_encode($b,JSON_THROW_ON_ERROR))>61000)return false;
    $seen=[];
    foreach($b['projects'] as $id=>$p){
        if(is_array($p)&&array_key_exists('preference',$p)){
            if(!$digest($p['preference']))return false;
            unset($p['preference']);
        }
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_array($p)
            ||array_keys($p)!==['spec','list','start','due','mode','original','changes','paused','steps','undo']
            ||!is_array($p['spec'])||!$num($p['start'])||!$num($p['due'])||!$num($p['list'])||!$p['list']||!isset(VP3_PLAN_MODES_V1[$p['mode']],VP3_PLAN_MODES_V1[$p['original']])
            ||!$num($p['changes'])||!is_bool($p['paused'])||!is_array($p['steps'])||!array_is_list($p['steps']))return false;
        try{if(vp3_plan_input_v1($p['spec'],$p['start'],true)!==$p['spec'])return false;}catch(Throwable){return false;}
        $graph=vp3_plan_nodes_v2($p['spec']);
        $v2=isset($p['spec']['graph_version']);
        if(count($graph)!==count($p['steps']))return false;
        foreach($p['steps'] as $i=>$s){
            if($v2){
                if(($s['step_id']??null)!==$graph[$i]['step_id']||!$num($s['forecast_due']??null))return false;
                if(($s['done']??0)&&!$digest($s['completion']??null))return false;
                if(!($s['done']??0)&&array_key_exists('completion',$s))return false;
                unset($s['step_id'],$s['forecast_due'],$s['completion']);
            }
            if(!is_array($s)||array_keys($s)!==['role','stamp','hours','due','task','key','done','cost','issue','revised','used']
                ||!in_array($s['role'],$graph[$i]['roles'],true)||!$digest($s['stamp'])||!$digest($s['key'])
                ||!$num($s['hours'])||!$s['hours']||!$num($s['due'])||!$num($s['task'])||!$s['task']||isset($seen[$s['task']])
                ||!$num($s['done'])||!$num($s['cost'])||!is_bool($s['revised'])||!is_bool($s['used'])
                ||($s['issue']!==''&&!isset(VP3_PLAN_BLOCKS_V1[$s['issue']]))||(!$s['done']&&$s['cost']))return false;
            $seen[$s['task']]=true;
        }
        if($p['undo']!==null){
            $u=$p['undo'];
            if($v2){
                if(($u['step_ids']??null)!==array_column($graph,'step_id'))return false;
                unset($u['step_ids']);
            }
            if(!is_array($u)||array_keys($u)!==['mode','due','assignments']||!isset(VP3_PLAN_MODES_V1[$u['mode']])
                ||!$num($u['due'])||!is_array($u['assignments'])||count($u['assignments'])!==count($graph))return false;
            foreach($u['assignments'] as $i=>$a)if(!isset($graph[$i])||!is_array($a)||array_keys($a)!==[0,1,2]
                ||!in_array($a[0],$graph[$i]['roles'],true)||!$digest($a[1])||!$num($a[2]))return false;
        }
    }
    foreach($b['history'] as $h){
        if(is_array($h)&&isset($h['step_ids'])){
            if(!is_array($h['step_ids'])||!array_is_list($h['step_ids'])||!is_array($h['tasks']??null)
                ||count($h['step_ids'])!==count($h['tasks'])||!$num($h['forecast_due']??null))return false;
            foreach($h['step_ids'] as $step)if(!is_string($step)||!preg_match('/^[a-f0-9]{24}$/D',$step))return false;
            if(count(array_unique($h['step_ids']))!==count($h['step_ids']))return false;
            unset($h['step_ids'],$h['forecast_due']);
        }
        if(!is_array($h)||array_keys($h)!==['id','group','kind','mode','closed','late','seconds','cost','changes','over','roles','used','clean','tasks','proof']
            ||!$digest($h['id'])||!$digest($h['group'])||!$digest($h['proof'])||!isset(VP3_PLAN_KINDS_V1[$h['kind']],VP3_PLAN_MODES_V1[$h['mode']])
            ||!is_bool($h['closed'])||!is_bool($h['late'])||!is_bool($h['over'])||!$num($h['seconds'])||!$num($h['cost'])||!$num($h['changes']))return false;
        foreach(['roles','clean','used','tasks'] as $f)if(!is_array($h[$f])||!array_is_list($h[$f])||count($h[$f])!==count($h['roles']))return false;
        if(count($h['tasks'])>10||!$h['tasks'])return false;
        foreach($h['roles'] as $i=>$k)if(!is_string($k)||!isset(vp3_specialist_catalog_v1()[$k])||!is_bool($h['clean'][$i])||!is_bool($h['used'][$i])||!$num($h['tasks'][$i]))return false;
    }
    return true;
}

function vp3_plan_read_v1(PDO $pdo,int $uid,int $aid,string $scope,bool $write=false):array
{
    $r=vp3_personal_setting_read_v1($pdo,$uid,$aid,'directory','project_plans',$write);
    if($r['revision'])vp3_plan_require_v1(vp3_plan_valid_v1($r['body']));
    if(($r['body']['scope']??null)!==$scope)$r['body']=vp3_plan_empty_v1($scope);
    return $r;
}

function vp3_plan_task_key_v1(array $t):string
{
    return vp3_strategy_hash_v1([$t['key'],$t['title']]);
}

function vp3_plan_proof_v1(array $ids,array $tasks,bool $versioned=false):string
{
    $facts=[];
    foreach($ids as $id){
        if(!isset($tasks[$id]))return '';
        $facts[]=[vp3_plan_task_key_v1($tasks[$id]),$tasks[$id]['status'],...($versioned?[$tasks[$id]['completion']??'']:[])];
    }
    return vp3_strategy_hash_v1($facts);
}

function vp3_plan_facts_v1(PDO $pdo,array $user,int $aid,int $cid,array $b):array
{
    $ids=[];$load=[];$tasks=[];
    foreach($b['projects'] as $p)foreach($p['steps'] as $s){
        $ids[]=$s['task'];
        if(!$s['done']&&!$p['paused'])$load[$s['role']]=1+($load[$s['role']]??0);
    }
    foreach($b['history'] as $h)array_push($ids,...$h['tasks']);
    foreach(array_chunk(array_unique($ids),60) as $part)$tasks+=vp3_outcome_tasks_v1($pdo,$user,$aid,$cid,$part,true);
    $history=[];$missing=[];
    // A task moved out of its original list cannot be accepted via the planner.
    if($b['projects']){
        $q=$pdo->prepare('SELECT i.task_id FROM agent_task_list_items_v1 i JOIN agent_task_lists_v1 l ON l.id=i.list_id
            WHERE l.id=? AND l.owner_user_id=? AND l.agent_scope_id=?');
        foreach($b['projects'] as $p){
            $q->execute([$p['list'],(int)$user['id'],$aid]);
            $members=$q->fetchAll(PDO::FETCH_COLUMN);
            if(!vp3_task_controls_active_v1($pdo,(int)$user['id'],$aid,'list',$p['list']))$members=[];
            foreach(array_diff(array_column($p['steps'],'task'),$members) as $lost)unset($tasks[$lost]);
        }
    }
    foreach($b['history'] as $h){
        if($h['closed']&&$h['proof']!==vp3_plan_proof_v1($h['tasks'],$tasks,isset($h['step_ids']))){$missing[$h['group']]=true;continue;}
        $history[]=$h;
    }
    return compact('tasks','history','load','missing');
}

// Completed projects need all current task receipts and individual acceptance.
// An abandoned start always remains in the denominator, including lost access.
function vp3_plan_record_v1(string $id,array $p,bool $closed,array $tasks,int $now):array
{
    $cost=array_sum(array_column($p['steps'],'cost'));$cap=$p['spec']['budget'];
    $ids=array_column($p['steps'],'task');$proof=vp3_plan_proof_v1($ids,$tasks,isset($p['spec']['graph_version']));
    vp3_plan_require_v1(!$closed||($proof!==''&&count(array_filter($p['steps'],static fn($s)=>$s['done']&&$tasks[$s['task']]['status']==='completed'
        &&(!isset($s['step_id'])||$s['completion']===($tasks[$s['task']]['completion']??null))))===count($ids)));
    return ['id'=>hash('sha256',$id),'group'=>vp3_plan_cohort_v1($p['spec']),'kind'=>$p['spec']['kind'],'mode'=>$p['original'],
        'closed'=>$closed,'late'=>$now>$p['spec']['due'],'seconds'=>max(0,$now-$p['start']),'cost'=>$cost,'changes'=>$p['changes'],
        'over'=>$cap!==null&&$cost>$cap,'roles'=>array_column($p['steps'],'role'),
        'used'=>array_column($p['steps'],'used'),'clean'=>array_map(static fn($s)=>$s['done']>0&&$s['done']<=($s['forecast_due']??$s['due'])&&!$s['revised'],$p['steps']),
        'tasks'=>$ids,'proof'=>$proof?:str_repeat('0',64)]
        +(isset($p['spec']['graph_version'])?['step_ids'=>array_column($p['steps'],'step_id'),'forecast_due'=>$p['spec']['due']]:[]);
}

function vp3_plan_history_v1(array $history,string $group):array
{
    $matching=array_values(array_filter($history,static fn($h)=>$h['group']===$group));
    $stats=[];
    foreach(VP3_PLAN_MODES_V1 as $mode=>$name){
        $runs=array_values(array_filter($matching,static fn($h)=>$h['mode']===$mode));
        $completed=array_filter($runs,static fn($h)=>$h['closed']);
        $n=count($runs);$finished=count($completed);
        $good=static fn($h)=>$h['closed']&&!$h['late']&&!$h['over']&&!in_array(false,$h['clean'],true);
        $wins=count(array_filter($runs,$good));
        $cleanSteps=$steps=0;
        foreach($completed as $h){$cleanSteps+=count(array_filter($h['clean']));$steps+=count($h['clean']);}
        $stats[$mode]=['firstPassRate'=>$steps?$cleanSteps/$steps:0,'name'=>$name,'starts'=>$n,'finished'=>$finished,'wins'=>$wins,'abandoned'=>$n-$finished,
            'late'=>count(array_filter($runs,static fn($h)=>$h['late'])),'over'=>count(array_filter($runs,static fn($h)=>$h['over'])),
            'minutes'=>$finished?(int)ceil(array_sum(array_column($completed,'seconds'))/(60*$finished)):null,
            'meanCost'=>$finished?(int)round(array_sum(array_column($completed,'cost'))/$finished):null,
            'changes'=>$n?round(array_sum(array_column($runs,'changes'))/$n,1):null,
            'veto'=>$n>=2&&!$good($runs[0])&&!$good($runs[1])];
    }
    $pick='parallel';$reason='Independent steps may overlap. Matching project history is limited.';
    $a=$stats['parallel'];$b=$stats['sequence'];
    if($a['starts']>=3&&$b['starts']>=3){
        $reason='No clear advantage across matching projects. Use independent preparation.';
        foreach($stats as $mode=>$candidate){
            $other=$stats[$mode==='parallel'?'sequence':'parallel'];
            if($other['finished']&&!$candidate['veto']&&$candidate['wins']*$other['starts']>$other['wins']*$candidate['starts']
                &&$candidate['finished']*$other['starts']>=$other['finished']*$candidate['starts']
                &&$candidate['meanCost']<=$other['meanCost']&&$candidate['minutes']<=$other['minutes']&&$candidate['changes']<=$other['changes']){
                $pick=$mode;$reason='More clean finishes with no increase in average time, recorded cost or interventions.';break;
            }
        }
    }
    if($stats[$pick]['veto']){
        $pick=$pick==='parallel'?'sequence':'parallel';
        $reason='Two recent setbacks stopped automatic reuse. Review the alternative before approval.';
        if($stats[$pick]['veto'])$reason='Both methods had recent setbacks. Select a method explicitly before approval.';
    }
    return ['records'=>$matching,'comparison'=>$stats,'suggested'=>$pick,'reason'=>$reason,'requireChoice'=>$a['veto']&&$b['veto']];
}
