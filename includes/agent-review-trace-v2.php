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
        if(isset($trace['offers'][$id])){
            $detail+=array_intersect_key($trace['offers'][$id],array_flip(['peer_suggested','peer_transmitted','peer_replied']));
        }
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
        // A single review cannot distinguish multiple intents with the
        // same primary. Only one exact, unambiguous child can earn credit.
        $source=$checks[$id]['source']??null;
        if($source!==null&&isset($checks[$id]['peer'],$checks[$id]['review_source'])){
            $matched=[];
            foreach($queued[$id]??[] as [$ref,$run])if($ref===$source)$matched[]=$run;
            if(count($matched)===1)$detail['advised_child']=$matched[0];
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
    if(in_array($row['preserved_holds']??null,[0,1],true)
        &&(!empty($safe['repair_attempted'])||($row['decision_status']??null)==='invalid_peer'))$safe['preserved_holds']=$row['preserved_holds'];
    elseif(isset($row['preserved_holds']))$safe['preserved_holds']=0;
    $safe['decision_status']=$validated?'validated':(in_array($row['decision_status']??null,VP3_REVIEW_ERRORS_V2,true)
        ?$row['decision_status']:'missing');
    if(($row['peer_suggested']??null)===true){
        $safe['peer_suggested']=true;
        $safe['peer_transmitted']=($row['peer_transmitted']??null)===true;
        $safe['peer_replied']=$safe['peer_transmitted']&&($row['peer_replied']??null)===true;
    }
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
    if($validated&&($row['peer_input']??null)===true&&isset($row['review_source'])
        &&is_int($row['advised_child']??null)&&isset($seen[$row['advised_child']]))$safe['advised_child']=$row['advised_child'];
    return $safe+['assignment_runs' =>$runs,'subject_outcomes'=>$clean];
}

/** The shortlist is provisional. The post-encoding contract is the only
 * evidence that a request was sent. Never infer acceptance from a role name. */
function vp3_review_offers_v13(array $packet):array
{
    $offers=[];
    $contract=$packet['review_contract']??[];
    foreach($contract['optional_comparisons']['pairs']??[] as $pair){
        $to=$pair['to']??'';$from=$pair['from']??'';
        if(isset($contract['roles'][$to],$contract['roles'][$from]))$offers[$to]=['advisor'=>$from,'handoff'=>true]
            +(isset($pair['source'],$pair['peer_source'])?['left'=>$pair['source'],'right'=>$pair['peer_source']]:[]);
    }
    foreach($contract['next_steps']['compare']??[] as $pair){
        $to=$pair['reviewer']??'';$from=$pair['peer']??'';
        if(isset($contract['roles'][$to],$contract['roles'][$from]))$offers[$to]=['advisor'=>$from,'handoff'=>false,
            'left'=>$pair['source'],'right'=>$pair['peer_source']];
    }
    return $offers;
}

/** A comparison can be accepted independently of a suggested handoff.
 * Preserve the unanswered handoff for another permitted assessment. */
function vp3_review_offers_trace_v13(array $proposed,array $sent,array $checks):array
{
    $out=[];
    foreach($proposed as $role=>$row){
        $peer=$row['advisor'];
        $delivered=($sent[$role]??null)===$row;
        $answered=$delivered&&($checks[$role]['requested_advisor']??null)===$peer&&isset($checks[$peer])
            &&(!isset($row['left'])||($checks[$role]['source']===$row['left']&&$checks[$peer]['source']===$row['right']));
        $accepted=$answered&&($checks[$role]['peer']??null)===$peer;
        $out[$role]=['peer_suggested'=>true,'peer_transmitted'=>$delivered,'peer_replied'=>$answered,
            'consume'=>$accepted&&$row['handoff']?$peer:null];
    }
    return $out;
}

/** A report's ordinal changes across requests. Resolve its evidence version,
 * falling back to an opaque report identity only when there is no source.
 * Do not link a different revision of its parent by name. */
function vp3_review_bind_sources_v13(array &$checks,array $packet,array $scope):void
{
    $items=vp3_review_observations_v8($packet);
    foreach($checks as &$check){
        $ref=$check['source']??null;
        $item=is_string($ref)?($items[$ref]??null):null;
        if(!$item)continue;
        $rev=$item['revision']??$item['source_revision']??null;
        if(str_starts_with($ref,'@report:')){
            $parent=$item['source_ref']??null;
            if(is_string($parent)&&is_string($rev)&&($items[$parent]['revision']??null)===$rev)$ref=$parent;
            else $ref='report:'.vp3_role_hash_v3([vp3_role_report_id_v3($item),$item['source_kind']??'',$rev]);
        }
        if(!is_string($rev)||!preg_match('/^[a-f0-9]{64}$/D',$rev))continue;
        $check['review_project']=vp3_prod_id_v1($scope,'project',$ref);
        $check['review_source']=vp3_prod_id_v1($scope,'source',vp3_role_hash_v3([$scope,$ref,$rev]));
    }
    unset($check);
}
