<?php
declare(strict_types=1);

/** Keep shared origin protection for comparisons. An occupied site
 * assignment only reserves that exact source, never the whole kind. */
function vp3_ob1_occupancy_v12(string $ref,array $item):array
{
    $origins=vp3_peer_origins_v8($ref,$item);
    if(!empty($item['site_kind'])&&($item['specialist']??'')==='connected-sites')
        return array_values(array_filter($origins,static fn($id)=>!str_starts_with($id,'case_ref/')));
    return $origins;
}

function vp3_ob1_urgency_v12(array $item,int $due,int $now):int
{
    if($due>$now&&$due<=$now+600)return 0;
    if(($item['specialist']??'')==='connected-sites'&&($item['status']??'')==='open'
        &&in_array($item['site_kind']??'',['vinyl_blocked','playback','health','commerce_review'],true))return 1;
    if(($item['priority']??'')==='high'||($due>$now&&$due<=$now+3600))return 2;
    return $due?3:4;
}

/**
 * A shortlist for one existing assessment. Reuse the exact references already
 * sent to this model, plus the server's source proofs. A suggestion cannot add
 * a tool, start an assignment, count as a review or acknowledge a handoff.
 */
function vp3_ob1_next_steps_v10(array $packet,array $evidence,int $now,?array &$vetoes=null,bool $compareOnly=false,?array $progress=null):array
{
    $limit=min(8,$packet['budget']['max_jobs']??0);
    $vetoes=[];
    if(($limit<1&&!$compareOnly)||!vp3_review_accessible_v8($packet,'ob1'))return [];
    $packet['evidence']=vp3_review_bound_sources_v8($packet['evidence']??[],$evidence);
    $items=vp3_review_observations_v8($packet,$now);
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
            if(isset($items[$ref]))foreach(vp3_ob1_occupancy_v12($ref,$items[$ref]) as $key)$occupied[$key]=true;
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
        // A matching excerpt permits this comparison only. The historic note
        // and the owner's interpretation remain unverified for any assignment.
        if(!in_array($gap,['none','conflict'],true)
            &&!($role==='annotation'&&$report&&$gap==='incomplete'&&!empty($item['exact_excerpt_match']))
            &&!($role==='hardware'&&$report&&$gap==='incomplete'&&($item['simulated']??false)===true))continue;
        // Compare only current, eligible observations. Reserve room for
        // conflicting facts even when they cannot ground an assignment.
        if($role!=='ob1')$observations[$role][]=[$ref,$item,$origins];
        $occupiedKeys=vp3_ob1_occupancy_v12((string)$ref,$item);
        if($compareOnly||$report||$gap!=='none'||!isset($menu[$ref])||array_intersect_key($occupied,array_flip($occupiedKeys))
            ||in_array($item['kind']??null,['account_readiness','scheduling_readiness','calendar_readiness',
                'product_readiness','business_readiness','creative_starter'],true))continue;
        if(!empty($packet['evidence_disagreements'])&&!vp3_review_eligible_v5($packet['evidence_disagreements'],['primary'=>$ref]))continue;
        $due=vp3_ob1_deadline_v9([$item],$now);
        $ranked[$ref]=[vp3_ob1_urgency_v12($item,$due,$now),$due?:PHP_INT_MAX,
            ($item['priority']??'')==='high'?0:1,(string)$ref,$role,$occupiedKeys];
    }
    $out=[];
    // Detect conflicts before allocating comparison slots. A second projection
    // cannot evade a restriction, and the same role may still have other work.
    $blocked=[];
    $pairs=vp3_ob1_peer_options_v10($observations,$progress===null?($packet['review_contract']['optional_comparisons']['pairs']??[]):[],$blocked,$now,$progress);
    if($blocked)foreach($items as $ref=>$item){
        if(str_starts_with((string)$ref,'@report:'))continue;
        if(!array_intersect_key($blocked,array_flip(vp3_peer_origins_v8((string)$ref,$item))))continue;
        $vetoes[]=['source'=>$ref,'next'=>'verify'];
        unset($ranked[$ref]);
    }
    if($ranked){
        asort($ranked);
        $picks=[];
        foreach($ranked as $ref=>[,,,,$role,$origins]){
            if(isset($picks[$role])||array_intersect_key($occupied,array_flip($origins)))continue;
            $picks[$role]=$ref;
            foreach($origins as $key)$occupied[$key]=true;
            if(count($picks)>=$limit)break;
        }
        if($picks)$out['consider_by_source_role']=$picks;
        // Reuse spare room only for independent, actionable obligations.
        $extra=[];
        foreach($ranked as $ref=>[$tier,,,,$role,$origins]){
            if(count($picks)+count($extra)>=$limit||$tier>1)break;
            if(array_intersect_key($occupied,array_flip($origins)))continue;
            $extra[]=$ref;
            foreach($origins as $key)$occupied[$key]=true;
        }
        if($extra)$out['additional_obligations']=$extra;
    }
    if($pairs)$out['compare']=$pairs;
    if($compareOnly)return $pairs?['compare'=>$pairs,'instructions'=>'Compare only these independent current reports. No assignments or opportunities.']:[];
    if($out)$out['instructions']='Check imminent deadlines and verified paid holds first. The queue is a sample. Confirm a useful unmet need and a valid tool before assigning. '
        .'Keep held inputs out of dependent work. Advance unrelated evidence even for the same specialist. '
        .'Compare separate observations only where they bear on one decision. Resolve conflicts before relying on them. Prefer one useful response per issue. Confirm outcomes from current records, never from routing or a draft. Suggestions confer no permission.';
    return $out;
}

/** Only suggest pairs the existing two-source validator can actually check.
 * Historical handoff offers retain their slots. Each role participates
 * in at most one comparison as reviewer or advisor. */
function vp3_ob1_peer_options_v10(array $observations,array $existing,?array &$blocked=null,?int $now=null,?array $progress=null):array
{
    $left=VP3_PEER_LIMIT_V8-count($existing);
    $blocked=$busy=$ranked=$pairs=[];
    foreach($existing as $pair)$busy[$pair['from']]=$busy[$pair['to']]=true;
    // Only rows with a join field used by vp3_peer_relation_v8 can match.
    // Avoid a full quadratic scan of unrelated tasks and inventory.
    $join=[];
    foreach($observations as $role=>$sources)foreach($sources as [$ref,$a,$origin]){
        foreach(['event_ref','order_ref','request_ref','occasion_ref','document_ref','occurrence_id',
            'project_ref','site_ref','offer_key','device_ref','pull_request'] as $field){
            if(is_string($a[$field]??null)||is_int($a[$field]??null))$join[$field][$a[$field]][$ref]=[$role,$a,$origin];
        }
        if(!empty($a['disputed']))$join['disputed'][0][$ref]=[$role,$a,$origin];
    }
    $checked=[];
    foreach($join as $groups)foreach($groups as $group){
        foreach($group as $ref=>[$to,$a,$origin])foreach($group as $other=>[$from,$b,$proof]){
            if($from===$to||isset($checked[$ref][$other]))continue;
            $checked[$ref][$other]=true;
            if(array_intersect($origin,$proof))continue;
            $relation=vp3_peer_relation_v8($to,$from,$a,$b);
            if($relation==='unlinked')continue;
            $rank=in_array($relation,VP3_PEER_CONFLICTS_V8,true)?0:($relation==='related'?2:1);
            if($rank===0||in_array($relation,['setup_margin','replacement_choice','verify_resolution'],true))
                $blocked+=array_fill_keys([...$origin,...$proof],true);
            if($left<1||isset($busy[$to])||isset($busy[$from]))continue;
            // Keep each distinct version pair until fair selection. Commit
            // history outranks wall-clock modulo in the live planner.
            $key=$to.'/'.$from;
            $served=0;
            if($progress!==null){
                $key=vp3_leadership_pair_v14($to,$from,$a,$b);
                $served=$progress[$key]??0;
            }
            $row=[$rank,$served,$to,$from,$ref,$other,$relation];
            if(!isset($ranked[$key])||$row<$ranked[$key])$ranked[$key]=$row;
        }
    }
    sort($ranked);
    // Rebuild from the authorized current set on every pass. Rotate only
    // equal priorities so the third pair cannot starve behind two repeats.
    if($progress===null&&$now!==null&&count($ranked)>$left){
        $groups=[];
        foreach($ranked as $candidate)$groups[$candidate[0]][]=$candidate;
        $ranked=[];
        foreach($groups as $group){
            $start=intdiv($now,300)%count($group);
            array_push($ranked,...array_slice($group,$start),...array_slice($group,0,$start));
        }
    }
    foreach($ranked as [,,$to,$from,$ref,$other,$relation]){
        if(isset($busy[$to])||isset($busy[$from]))continue;
        $busy[$to]=$busy[$from]=true;
        $pairs[]=['reviewer'=>$to,'source'=>$ref,'peer'=>$from,'peer_source'=>$other,'check'=>$relation];
        if(count($pairs)>=$left)break;
    }
    return $pairs;
}
