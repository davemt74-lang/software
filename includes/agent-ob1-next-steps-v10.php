<?php
declare(strict_types=1);

/**
 * A shortlist for one existing assessment. Reuse the exact references already
 * sent to this model, plus the server's source proofs. A suggestion cannot add
 * a tool, start an assignment, count as a review or acknowledge a handoff.
 */
function vp3_ob1_next_steps_v10(array $packet,array $evidence,int $now):array
{
    $limit=min(8,$packet['budget']['max_jobs']??0);
    if($limit<1||!vp3_review_accessible_v8($packet,'ob1'))return [];
    $packet['evidence']=vp3_review_bound_sources_v8($packet['evidence']??[],$evidence);
    $items=vp3_review_observations_v8($packet);
    $occupied=$menu=$ranked=$observations=[];
    foreach($packet['assignment_menu']??[] as $group){
        if(!empty($group['tools']))foreach($group['primary'] as $ref)$menu[$ref]=true;
    }
    // A paused, interrupted or retrying item still belongs to its worker.
    // Exclude its other projections as well, without pausing the whole role.
    foreach($packet['specialists'] as $id=>$role){
        if(!vp3_review_accessible_v8($packet,$id))continue;
        $work=$role['assigned']??[];
        if(isset($role['latest_result']))$work[]=$role['latest_result'];
        foreach($work as $entry)foreach($entry['sources']??[] as $ref){
            if(isset($items[$ref]))foreach(vp3_peer_origins_v8($ref,$items[$ref]) as $key)$occupied[$key]=true;
        }
    }
    foreach($items as $ref=>$item){
        $report=str_starts_with((string)$ref,'@report:');
        $role=$report?vp3_role_report_id_v3($item):(vp3_initiative_source_specialist_v1($item)??'ob1');
        if(!isset(VP3_REVIEW_DOMAINS_V8[$role])||!vp3_review_accessible_v8($packet,$role))continue;
        if(!$report&&$role!=='ob1'&&!in_array($ref,$packet['specialists'][$role]['current_sources']??[],true))continue;
        $origins=vp3_peer_origins_v8((string)$ref,$item);
        if(!$origins)continue;
        $check=vp3_review_depth_v8($role,['source'=>$ref,'basis'=>'new_fact','next'=>'review','alternative'=>'none'],$item,$now);
        $gap=$check['inspection']['gap'];
        if(!in_array($gap,['none','conflict'],true))continue;
        // Compare only current, eligible observations. Reserve room for
        // conflicting facts even when they cannot ground an assignment.
        if($role!=='ob1'&&count($observations[$role]??[])<3)$observations[$role][]=[$ref,$item,$origins];
        if($report||$gap!=='none'||!isset($menu[$ref])||array_intersect_key($occupied,array_flip($origins))
            ||in_array($item['kind']??null,['account_readiness','scheduling_readiness','calendar_readiness',
                'product_readiness','business_readiness','creative_starter'],true))continue;
        if(!empty($packet['evidence_disagreements'])&&!vp3_review_eligible_v5($packet['evidence_disagreements'],['primary'=>$ref]))continue;
        $due=vp3_ob1_deadline_v9([$item],$now);
        $ranked[$ref]=[$due?:PHP_INT_MAX,($item['priority']??'')==='high'?0:1,count($ranked),$role,$origins];
    }
    $out=[];
    $pairs=vp3_ob1_peer_options_v10($observations,$packet['review_contract']['optional_comparisons']['pairs']??[]);
    foreach($pairs as $pair){
        if(!in_array($pair['check'],[...VP3_PEER_CONFLICTS_V8,'setup_margin','replacement_choice','verify_resolution'],true))continue;
        unset($ranked[$pair['source']],$ranked[$pair['peer_source']]);
    }
    if($ranked){
        asort($ranked);
        $picks=[];
        foreach($ranked as $ref=>[,,,$role,$origins]){
            if(isset($picks[$role])||array_intersect_key($occupied,array_flip($origins)))continue;
            $picks[$role]=$ref;
            foreach($origins as $key)$occupied[$key]=true;
            if(count($picks)>=$limit)break;
        }
        if($picks)$out['consider_by_source_role']=$picks;
    }
    if($pairs)$out['compare']=$pairs;
    if($out)$out['instructions']='Check these current leads first. The queue is a sample. Confirm a useful unmet need and a valid tool before assigning. '
        .'Keep held inputs out of dependent work. Advance unrelated evidence even for the same specialist. '
        .'Compare separate observations only where they bear on one decision. Resolve conflicts before relying on them. Suggestions confer no permission.';
    return $out;
}

/** Only suggest pairs the existing two-source validator can actually check.
 * Historical handoff offers retain their slots. Each role participates
 * in at most one comparison as reviewer or advisor. */
function vp3_ob1_peer_options_v10(array $observations,array $existing):array
{
    $left=VP3_PEER_LIMIT_V8-count($existing);
    if($left<1)return [];
    $busy=$ranked=$pairs=[];
    foreach($existing as $pair)$busy[$pair['from']]=$busy[$pair['to']]=true;
    foreach($observations as $to=>$sources)foreach($observations as $from=>$advisors){
        if($from===$to||isset($busy[$to])||isset($busy[$from]))continue;
        foreach($sources as [$ref,$a,$origin])foreach($advisors as [$other,$b,$proof]){
            if(array_intersect($origin,$proof))continue;
            $relation=vp3_peer_relation_v8($to,$from,$a,$b);
            if($relation==='unlinked')continue;
            $rank=in_array($relation,VP3_PEER_CONFLICTS_V8,true)?0:($relation==='related'?2:1);
            $ranked[]=[$rank,$to,$from,$ref,$other,$relation];
        }
    }
    sort($ranked);
    foreach($ranked as [,$to,$from,$ref,$other,$relation]){
        if(isset($busy[$to])||isset($busy[$from]))continue;
        $busy[$to]=$busy[$from]=true;
        $pairs[]=['reviewer'=>$to,'source'=>$ref,'peer'=>$from,'peer_source'=>$other,'check'=>$relation];
        if(count($pairs)>=$left)break;
    }
    return $pairs;
}
