<?php
declare(strict_types=1);

// A project alternative is a bounded edit to a previously authorized template.
// These functions never contact a phone or change a pending assignment.
function vp3_improve_method_v1(array $plan):array
{
    return array_intersect_key($plan,array_flip(['step','kind','hours','fields','numbered']));
}

function vp3_improve_method_key_v1(array $plan):string
{
    $fields=$plan['fields']??[];sort($fields);
    return vp3_lesson_digest_v1([$plan['kind'],$plan['step'],$fields,$plan['hours']??0,!empty($plan['numbered'])]);
}

function vp3_improve_alternatives_v1(array $cases,array $initial,array $failed=[]):array
{
    $pool=[];$blocked=array_column($failed,'method');
    foreach($initial as $item){
        $method=vp3_improve_method_v1($item);
        $pool[]=$method;
        if($method['kind']==='timing'){
            // Offer a tighter window only if it still covers at least two late replies.
            $late=[];
            foreach($cases as $case){
                $row=$case['steps'][$method['step']];
                if(!$row['skip']&&$row['late'])$late[]=(int)ceil($row['work']/3600);
            }
            sort($late);
            if(isset($late[1])&&$late[1]>$row['hours']&&$late[1]<$method['hours'])$pool[]=['hours'=>$late[1]]+$method;
            // A half-day boundary is useful for shift planning. Never go past the project cap.
            $shift=(int)ceil($method['hours']/12)*12;
            if($shift>$method['hours']&&$shift<=672)$pool[]=['hours'=>$shift]+$method;
        }
        if($method['kind']!=='collect')continue;
        // Narrow requests can avoid asking for an entire bundle when only
        // one item matters. After a setback also try a structured checklist.
        if(count($method['fields'])>1)foreach($method['fields'] as $field)$pool[]=['fields'=>[$field]]+$method;
        if($failed||count($method['fields'])===1)$pool[]=['numbered'=>true]+$method;
    }
    $out=[];
    foreach($pool as $plan){
        $id=vp3_improve_method_key_v1($plan);
        if(isset($out[$id])||in_array($id,$blocked,true))continue;
        $covered=$observed=$hits=$seconds=$complete=$affected=0;
        foreach($cases as $case){
            $row=$case['steps'][$plan['step']];
            if($row['skip'])continue;
            $observed++;
            $r=vp3_lesson_replay_v1($case,$plan);
            $hits+=$r['covered'];$seconds+=$r['seconds'];$covered+=(int)($r['covered']>0);
            $complete+=(int)($r['covered']>0&&($plan['kind']!=='collect'||!array_diff($row['missing'],$plan['fields'])));
            if($row['late']||$row['questions']||$row['corrections']||$row['blocks'])$affected++;
        }
        if($observed<3||$covered<2)continue;
        $out[$id]=$plan+['instruction'=>vp3_lesson_instruction_v1($plan),'observed'=>$observed,'affected'=>$covered,
            'hits'=>$hits,'seconds'=>$seconds,'complete'=>$complete,'problems'=>$affected,'label'=>$row['label']];
    }
    // Compare coverage on the same eligible cases, never add estimates across alternatives.
    usort($out,static fn($a,$b)=>($b['complete']*$a['observed']<=>$a['complete']*$b['observed'])
        ?:($b['affected']<=>$a['affected'])?:($a['step']<=>$b['step']));
    return array_slice($out,0,12);
}

function vp3_improve_project_result_v1(array $saved,array $history,array $results):array
{
    $n=$saved['plan']['step'];$before=$baseline=$during=$actual=$misses=$seconds=0;
    $why=['corrections'=>0,'questions'=>0,'blocks'=>0,'late'=>0,'slower'=>0];
    foreach($saved['proof'] as $id=>$_){
        $s=$history[$id]['steps'][$n];
        if($s['skip'])continue;
        $baseline++;
        $before+=(int)($s['corrections']||$s['questions']||$s['blocks']||$s['late']);
        $seconds+=$history[$id]['duration'];
    }
    $old=$baseline?(int)round($seconds/$baseline):0;
    foreach($saved['finished'] as $id){
        $case=$history[$id]??null;$s=$case['steps'][$n]??null;
        if(!$s||$s['skip'])continue;
        $during++;$actual+=$case['duration'];
        foreach(['corrections','questions','blocks','late'] as $k)$why[$k]+=(int)($s[$k]>0);
        $why['slower']+=(int)($saved['plan']['kind']==='parallel'&&$case['duration']>=$old);
        $misses+=(int)($s['corrections']||$s['questions']||$s['blocks']||$s['late']);
    }
    $average=$during?(int)round($actual/$during):null;
    $improved=!array_diff($saved['finished'],array_keys($history))&&$baseline>=3&&$during>=3&&$results['good']*2>$during&&$results['streak']===0
        &&($saved['plan']['kind']==='parallel'?($average<$old&&$misses*$baseline<=$before*$during)
            :$misses*$baseline<$before*$during);
    return $results+['prior'=>[$before,$baseline],'recent'=>[$misses,$during],'causes'=>$why,
        'difference'=>$average===null?null:$old-$average,'kept'=>!empty($saved['kept']),
        'can_keep'=>$improved&&empty($saved['kept'])];
}

function vp3_improve_failure_v1(array &$state,string $key,array $saved):void
{
    $state['failures'][$key][]= ['method'=>vp3_improve_method_key_v1($saved['plan']),
        'step'=>$saved['plan']['step'],'kind'=>$saved['plan']['kind'],'last'=>array_slice($saved['finished'],-2)];
    $state['failures'][$key]=array_slice($state['failures'][$key],-4);
    $state['failures']=array_slice($state['failures'],-24,null,true);
}

// A setback only explains another suggestion while both relevant trials
// remain authorized. No persisted copy of a reason, answer or project title.
function vp3_improve_failure_reason_v1(array $failed,array $history):?string
{
    if(!$failed)return null;
    $event=end($failed);$counts=['corrections'=>0,'questions'=>0,'blocks'=>0,'late'=>0];
    foreach($event['last'] as $id){
        $s=$history[$id]['steps'][$event['step']]??null;
        if(!$s||$s['skip'])return null;
        foreach($counts as $k=>$_)$counts[$k]+=(int)($s[$k]>0);
    }
    $reasons=[];
    foreach(['corrections'=>'needed corrections','questions'=>'needed clarification','blocks'=>'were blocked','late'=>'were late'] as $k=>$label){
        if($counts[$k]===2)$reasons[]=$label;
    }
    return $reasons?'Both trials '.implode(' and ',$reasons).'.':
        ($event['kind']==='parallel'&&array_sum($counts)===0?'Neither trial finished faster.':'The last two trials had different setbacks.');
}
