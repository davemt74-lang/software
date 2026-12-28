<?php
declare(strict_types=1);

/** Closed vocabulary for evidence of a decision. A malformed or absent review
 * is never credited as a decision, even if independent jobs were accepted. */
const VP3_REVIEW_ERRORS_V2=['missing','invalid_shape','invalid_code','invalid_preference','invalid_source','invalid_peer','contract_omitted'];

function vp3_review_mode_v2(array $input):string
{
    if(empty($input['review_contract']['roles']))return 'omitted';
    return isset($input['review_contract']['criteria'])?'full':'compact';
}

/** Keep only exact vetoes across a single source repair. Never reuse an approval,
 * original prose, or the rejected job list. */
function vp3_review_vetoes_v2(array $checks):array
{
    return array_filter($checks,static fn($r)=>is_string($r['source']??null)
        &&in_array($r['next']??null,['hold','verify'],true));
}

/** Compare only server-validated review references. This same decision
 * controls admission and the private, ordinal-only subject trace. */
function vp3_review_dependency_v10(array $job,array ...$sets):?string
{
    $primary=$job['primary']??null;
    if(!is_string($primary))return null;
    $reason=null;
    foreach($sets as $checks)foreach($checks as $r){
        $ref=$r['source']??null;
        if(!is_string($ref)||($ref!==$primary&&!in_array($ref,$job['refs']??[],true)))continue;
        if(($r['next']??null)==='hold')return 'hold';
        if(($r['next']??null)==='verify')$reason='verify';
    }
    return $reason;
}

/** Give the same subject the same ordinal within this plan. Neither the key
 * nor any private source or preference text leaves the scope of this call. */
function vp3_review_trace_v2(array $inputs,array $checks,array $vetoes,array $trace,array $proposed,array $queued):array
{
    $subjects=[];$out=[];$jobsByRole=[];
    foreach($proposed as $job)$jobsByRole[vp3_initiative_goal_specialist_v1($job)??'ob1'][]=$job;
    $ordinal=static function(string $ref)use(&$subjects):int{return $subjects[$ref]??=count($subjects)+1;};
    foreach($inputs as $id=>$summary){
        $mode=$trace['contract_mode']??'omitted';
        $detail=['decision_status'=>isset($checks[$id])?'validated':($mode==='omitted'?'contract_omitted':($trace['status'][$id]??'missing')),
            'contract_mode'=>$mode,'repair_attempted'=>!empty($trace['repair_attempted']),
            'preserved_holds'=>(int)isset($vetoes[$id]),'assignment_runs'=>[]];
        $states=[];
        foreach([$checks[$id]??null,$vetoes[$id]??null] as $r){
            if(!is_string($r['source']??null))continue;
            $ref=$r['source'];
            if(($states[$ref]['state']??null)!=='hold')$states[$ref]=['subject'=>$ordinal($ref),'state'=>$r['next']];
        }
        foreach($jobsByRole[$id]??[] as $job){
            $ref=$job['primary'];
            $state=vp3_review_dependency_v10($job,$checks,$vetoes)??'not_admitted';
            $states[$ref]=['subject'=>$ordinal($ref),'state'=>$state];
        }
        $admissions=[];
        foreach($queued[$id]??[] as [$ref,$run]){
            unset($states[$ref]);
            $admissions[]=['subject'=>$ordinal($ref),'state'=>'queued','run_id'=>$run];
            $detail['assignment_runs'][]=$run;
        }
        $out[$id]=$detail+['subject_outcomes'=>[...array_values($states),...$admissions]];
    }
    return $out;
}

/** Revalidate the projection both when saving and reading. Never accept
 * provider-supplied subject IDs or a run absent from the parent receipt. */
function vp3_review_trace_safe_v2(array $row,bool $validated,?array $parentRuns=null):array
{
    $safe=[];
    foreach(['learned_style','open_overflow','repair_attempted'] as $key)
        if(is_bool($row[$key]??null))$safe[$key]=$row[$key];
    if(in_array($row['contract_mode']??null,['full','compact','omitted'],true))$safe['contract_mode']=$row['contract_mode'];
    if(in_array($row['preserved_holds']??null,[0,1],true)&&!empty($safe['repair_attempted']))$safe['preserved_holds']=$row['preserved_holds'];
    elseif(isset($row['preserved_holds']))$safe['preserved_holds']=0;
    $safe['decision_status']=$validated?'validated':(in_array($row['decision_status']??null,VP3_REVIEW_ERRORS_V2,true)
        ?$row['decision_status']:'missing');
    $runs=$row['assignment_runs']??null;$subjects=$row['subject_outcomes']??null;
    if(!is_array($runs)||!array_is_list($runs)||count($runs)>8||!is_array($subjects)||!array_is_list($subjects)||count($subjects)>10)return $safe;
    $clean=[];$seen=[];$states=[];
    foreach($subjects as $item){
        $key=$item['subject']??null;$state=$item['state']??null;
        if(!is_int($key)||$key<1||$key>66
            ||(isset($states[$key])&&($states[$key]!=='queued'||$state!=='queued'))
            ||!in_array($state,['hold','verify','queued','not_admitted','idle','continue','prepare','review'],true))return $safe;
        $states[$key]=$state;
        $projection=['subject'=>$key,'state'=>$state];
        if($state==='queued'){
            $run=$item['run_id']??null;
            if(!is_int($run)||$run<1||isset($seen[$run])||!in_array($run,$runs,true)
                ||($parentRuns!==null&&!in_array($run,$parentRuns,true)))return $safe;
            $seen[$run]=true;
            $projection['run_id']=$run;
        }
        $clean[]=$projection;
    }
    if(count($seen)!==count($runs)||($runs&&($row['outcome']??null)!=='queued'))return $safe;
    return $safe+['assignment_runs'=>$runs,'subject_outcomes'=>$clean];
}
