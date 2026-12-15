<?php
declare(strict_types=1);
require_once __DIR__.'/agent-discovery-learning-v1.php';
require_once __DIR__.'/agent-strategy-trials-v1.php';

/** The library stores references. Read the original evidence again on each
 * use, including during an approved trial. No task, call or phone content. */
function vp3_strategy_hash_v1(array $data):string
{
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}

function vp3_strategy_need_v1(bool $ok,int $status=409):void
{
    if(!$ok)throw new RuntimeException('Refresh the strategy library to review the current choices.',$status);
}

function vp3_strategy_empty_v1(string $scope):array
{
    return ['format'=>1,'scope'=>$scope,'saved'=>[],'dismissed'=>[],'trials'=>[]];
}

function vp3_strategy_valid_v1(array $b):bool
{
    $hash=static fn($x)=>is_string($x)&&preg_match('/^[a-f0-9]{64}$/D',$x);
    if(array_keys($b)!==array_keys(vp3_strategy_empty_v1(''))||$b['format']!==1||!$hash($b['scope']))return false;
    foreach(['saved','dismissed'] as $key){
        if(!is_array($b[$key])||!array_is_list($b[$key])||count($b[$key])>32)return false;
        foreach($b[$key] as $v)if(!$hash($v))return false;
        if(count(array_unique($b[$key]))!==count($b[$key]))return false;
    }
    if(array_intersect($b['saved'],$b['dismissed'])||!is_array($b['trials'])||count($b['trials'])>10)return false;
    foreach($b['trials'] as $kind=>$t){
        if(!isset(vp3_specialist_catalog_v1()[$kind])||!is_array($t)
            ||array_keys($t)!==['source','id','binding','floor','until','kept','votes','watch','offset']
            ||!in_array($t['source'],$b['saved'],true)||!$hash($t['id'])||!$hash($t['binding'])
            ||!is_int($t['floor'])||$t['floor']<0||!is_int($t['until'])||$t['until']<=0
            ||!is_int($t['offset'])||$t['offset']<0||!is_bool($t['kept']))return false;
        $last=$t['floor'];
        foreach(['votes'=>24,'watch'=>8] as $set=>$limit){
            if(!is_array($t[$set])||!array_is_list($t[$set])||count($t[$set])>$limit)return false;
            foreach($t[$set] as $v){
                if(!is_array($v)||array_keys($v)!==[0,1,2]||!is_int($v[0])||$v[0]<=$last||!$hash($v[1])||!is_bool($v[2]))return false;
                $last=$v[0];
            }
        }
        if(!$t['kept']&&($t['watch']||$t['offset']))return false;
        if($t['kept']&&!vp3_strategy_score_v1($t)['qualified'])return false;
    }
    return true;
}

function vp3_strategy_read_v1(PDO $pdo,int $uid,int $aid,string $scope,bool $write=false):array
{
    $r=vp3_personal_setting_read_v1($pdo,$uid,$aid,'directory','strategy_library',$write);
    if($r['revision'])vp3_strategy_need_v1(vp3_strategy_valid_v1($r['body']));
    if(($r['body']['scope']??null)!==$scope)$r['body']=vp3_strategy_empty_v1($scope);
    return $r;
}

// Re-sharing a preference must never silently restart its old comparisons.
function vp3_strategy_detach_v1(PDO $pdo,int $uid,int $aid,string $scope,string $kind,array $old,bool $forget):void
{
    $row=vp3_strategy_read_v1($pdo,$uid,$aid,$scope,true);$b=$row['body'];
    if($forget)unset($b['trials'][$kind]);
    $h=current(array_filter($old['history'],static fn($h)=>$h['decision']==='kept'));
    if($h){
        $id=vp3_strategy_hash_v1([$scope,$old['stamp'],$kind,$h,$old['after']]);
        foreach(['saved','dismissed'] as $key)$b[$key]=array_values(array_diff($b[$key],[$id]));
        foreach($b['trials'] as $k=>$t)if($t['source']===$id)unset($b['trials'][$k]);
    }
    if($row['body']!==$b)vp3_personal_setting_store_v1($pdo,$uid,$aid,'directory','strategy_library',$row['revision'],$b);
}

// A project approval covers one context. A recipient's baseline and votes
// are always its own. Only the bounded method vocabulary leaves this reader.
function vp3_strategy_projects_v1(PDO $pdo,array $ctx,string $scope,array $roles):array
{
    if(!isset($roles['tasks'])||!schema_metadata_table_exists($pdo,'vp3_phone_project_learning_v1')
        ||!schema_metadata_table_exists($pdo,'vp3_phone_projects_v1'))return [];
    try{
        require_once __DIR__.'/phone-tracking-chat-v1.php';
        $s=vp3_lesson_read_v1($pdo,$ctx);
        if($s['paused']||!$s['active']||!vp3_request_thread_ready_v1($pdo))return [];
        vp3_dispatch_context_v1($pdo,$ctx[0],['agent_id'=>$ctx[1],'conversation_id'=>$ctx[2]]);
        $history=vp3_lesson_history_v1($pdo,$ctx,$s,time(),$outcomes);
        $list=[];
        foreach($s['active'] as $key=>$a){
            if(empty($a['test']['kept'])||!vp3_lesson_trusted_v1($a,$history))continue;
            $p=$a['plan'];$base=$history[array_key_first($a['proof'])];
            foreach(VP3_DECISION_CONTEXTS_V1 as $context=>$label){
                if(empty($a['test']['kept'][$context]))continue;
                // Recheck promotion with the current outcomes, including starts
                // that fell behind or lost visibility after the original approval.
                $probe=$a;unset($probe['test']['kept'][$context]);
                $r=vp3_decision_comparison_v1($probe,$context,$outcomes,$base['steps'][$p['step']]['hours']);
                if(!$r['canAdopt'])continue;
                $method=$p['kind'];
                $id=vp3_strategy_hash_v1([$scope,$roles['tasks']['stamp'],$key,$a['nonce'],$p,$context,$a['test']['runs'][$context]]);
                $name=match($method){'collect'=>'Collect details first','timing'=>'Allow more time','parallel'=>'Prepare independent steps together'};
                $list[$id]=['id'=>$id,'origin'=>'tasks','project'=>true,'context'=>$context,'method'=>$method,
                    'fields'=>$p['fields']??[],'title'=>$name,'from'=>'Phone projects · '.$label,'cue'=>vp3_lesson_instruction_v1($p),
                    'evidence'=>VP3_DECISION_GOALS_V1[$r['goal']].' · B won '.$r['wins'].' of '.$r['pairs'].' pairs. '
                        .'Completed A '.$r['a']['totals']['completed'].'/'.$r['a']['started'].', B '.$r['b']['totals']['completed'].'/'.$r['b']['started'].'.'];
            }
        }
        return $list;
    }catch(RuntimeException $e){
        if($e instanceof PDOException||!in_array($e->getCode(),[403,404,409,503],true))throw $e;
        return [];
    }
}

function vp3_strategy_catalog_v1(PDO $pdo,array $user,int $aid,int $cid,string $scope,bool $worker=false):array
{
    $uid=(int)$user['id'];$roles=[];$sources=[];
    $management=vp3_specialist_management_state_v1($pdo,$user);
    vp3_strategy_need_v1(!empty($management['ready']),403);
    $q=$pdo->prepare("SELECT specialist,body_json FROM agent_personal_settings_v1 WHERE owner_user_id=? AND agent_id=? AND setting_name='response_learning'");
    $q->execute([$uid,$aid]);$saved=array_column($q->fetchAll(PDO::FETCH_ASSOC),'body_json','specialist');
    foreach($management['specialists'] as $p){
        if(!$p['allowed']||empty($p['rail_visible'])||($worker&&$p['activity_mode']!=='proactive'))continue;
        $k=$p['id'];$stamp=vp3_response_stamp_v1($scope,$p);
        $b=isset($saved[$k])?json_decode($saved[$k],true,12):vp3_response_initial_v1($stamp);
        if(!vp3_response_valid_v1($k,$b)||$b['paused']||$b['stamp']!==$stamp)continue;
        $name=vp3_specialist_catalog_v1()[$k]['label'];
        $monitor=vp3_monitor_live_v1($pdo,$user,$aid,$cid,$k,$b);
        $busy=$b['test']!==null||!empty($monitor['token']);
        foreach($b['activities']??[] as $child)if($child['test'])$busy=true;
        $ratings=$b['ratings'];
        if($ratings&&!$worker){
            $pairs=vp3_response_pairs_v1($pdo,$uid,$aid,$cid,$k,$b['style'],$b['after'],$ratings,0,0,$b,$user);
            $ratings=array_filter($ratings,static fn($v)=>($pairs[$v['question']]['hash']??null)===$v['hash']);
        }
        $roles[$k]=['name'=>$name,'stamp'=>$stamp,'base'=>$b['style'],'busy'=>$busy,
            'epoch'=>$b['after'],'avoid'=>vp3_everyday_avoid_v1($b),'choices'=>array_count_values(array_column($ratings,'choice'))];
        if($busy||empty($b['progress']['shared'])||!vp3_outcome_positive_v1($b))continue;
        $h=current(array_filter($b['history'],static fn($h)=>$h['decision']==='kept'));
        $m=$h['measure']??$h;
        $id=vp3_strategy_hash_v1([$scope,$stamp,$k,$h,$b['after']]);
        $style=$b['style'];$definition=vp3_response_styles_v1($k)[$style];
        $sources[$id]=['id'=>$id,'origin'=>$k,'project'=>false,'context'=>'','method'=>$style,'title'=>$definition['label'],
            'from'=>$name,'cue'=>$definition['cue'],'evidence'=>(isset($h['measure'])?'Completed actions':'Helpful ratings')
                .' · Before '.implode('/',$m['before']).', after '.implode('/',$m['during']).'.'];
    }
    return [$roles,$sources+vp3_strategy_projects_v1($pdo,[$uid,$aid,$cid],$scope,$roles)];
}

/** Name one job per role. Only reviewed vocabulary can become a cue. */
function vp3_strategy_adapt_v1(array $s,string $target,array $role):?array
{
    $method=$s['method'];
    if($s['project']){
        $job=match($target){
            'tasks'=>'Build a checklist of prerequisites. Keep assignment and scheduling decisions separate.',
            'planning'=>'Check availability, dependencies and time zones before suggesting a calendar window.',
            'operator'=>'Prepare a call script with only the questions that remain unanswered.',
            'gmail'=>'Draft a follow-up asking only for missing information. Leave the recipient blank.',
            'mission'=>'Sequence the milestones and identify which require owner sign-off.',
            'production'=>'Prepare a shot schedule that separates setup from recording.',
            'hardware'=>'Draft a build review separating known requirements from missing specifications.',
            default=>null
        };
        if(!$job)return null;
        $cue=$job.' '.match($method){
            'collect'=>match($target){
                'tasks'=>'List only missing prerequisites. Mark known items as complete.',
                'planning'=>'Use supplied dates. Flag missing scheduling details for the checklist without repeating its questions.',
                'operator','gmail'=>'Ask only about fields that still need an answer, once.',
                default=>'Flag gaps relevant to this role without repeating the checklist.'
            }.' Reference fields: '.implode(', ',array_map(static fn($f)=>vp3_lesson_fields_v1()[$f],$s['fields'])).'.',
            'timing'=>'Use this as a proposed allowance, without changing a deadline. '.$s['cue'],
            'parallel'=>'Show which preparations could run together, preserving dependencies and approval gates.'
        };
        $reason=match($method){
            'collect'=>'Check for missing details before work starts.',
            'timing'=>'Compare the proposed allowance with the available time.',
            'parallel'=>'Look for independent work that can start earlier.'
        };
        $rank=match($method){'collect'=>['tasks','operator','planning','gmail'],'timing'=>['planning','production','mission'],default=>['mission','tasks','production']};
        $score=in_array($target,$rank,true)?6-array_search($target,$rank,true):1;
    }else{
        if($target===$s['origin']||$role['base']===$method||isset($role['avoid'][$method]))return null;
        $styles=vp3_response_styles_v1($target);
        $job=$styles['next']['cue'];
        $cue=$styles[$method]['cue'];
        if($method!=='next')$cue.=' '.$job;
        $votes=$role['choices'][$method]??0;
        $reason=$votes>=2?$votes.' recent ratings asked for this change.':'Try the same response preference on a different kind of work.';
        $score=1+2*$votes;
    }
    $cue.=' Use only the current request. Do not send, schedule, assign or contact anyone.';
    $binding=vp3_strategy_hash_v1([$s['id'],$role['stamp'],$role['epoch'],$role['base'],$target,$cue]);
    return ['kind'=>$target,'name'=>$role['name'],'cue'=>$cue,'why'=>$reason,'score'=>$score,'binding'=>$binding,
        'baseline'=>vp3_response_styles_v1($target)[$role['base']]['label']];
}
