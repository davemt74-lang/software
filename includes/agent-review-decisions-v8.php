<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';
require_once __DIR__.'/agent-review-peers-v8.php';
require_once __DIR__.'/agent-review-trace-v2.php';

/** Review codes can only narrow discretionary planning. They never authorize an action or close a request. */
const VP3_ROLE_REVIEW_CODES_V8=[
    'depth'=>['routine','compare','verify'],
    'basis'=>['unchanged','deadline','obligation','conflict','missing','preference','new_fact','no_evidence'],
    'preference'=>['applied','unrelated','default'],
    'alternative'=>['wait','prepare','verify','ask','none'],
    'next'=>['hold','verify','continue','prepare','review','idle'],
];

/** Permission to inspect a record comes from its adapter. A routing rule alone does not grant access. */
function vp3_review_rights_v8(array $access,?array $settings):array
{
    $out=[];
    foreach(vp3_specialist_catalog_v1() as $id=>$definition){
        $row=$access[$id]??[];
        $mode=$row['activity_mode']??'unknown';
        $allowed=($row['allowed']??false)===true&&$mode==='proactive';
        $why=$row['reason']??'';
        $state=$allowed?'eligible':($why!==''?$why:($mode==='on_request'?'on_request_only':'unavailable'));
        $rules=$settings['rules'][$id]??[];
        $out[$id]=['enabled'=>!empty($row['enabled']),'mode'=>$mode,'review'=>$state,
            'shared_rules'=>$settings===null?'unavailable':($rules?'configured':'no_shared_rule'),
            'routes'=>$allowed?$rules:[]];
    }
    $out['ob1']=['mode'=>'coordinate','review'=>'coordinator','shared_rules'=>'inherited','routes'=>[]];
    return $out;
}

function vp3_review_rules_v8(PDO $db,array $user,int $agent):?array
{
    require_once __DIR__.'/agent-coordination-rules-v1.php';
    try{return vp3_coordination_rules_v1($db,$user,$agent);}
    catch(RuntimeException $error){
        if($error instanceof PDOException||$error->getCode()!==503)throw $error;
        // Never substitute a new account's defaults for unreadable user preferences.
        return null;
    }
}

/** Use current evidence and tasks independently of prior inspection counts. A single OB1 request
 * covers all relevant roles. No account IDs, lease tokens or policy stamps go to the model.
 */
function vp3_review_inputs_v8(array $roles,array $evidence,array $reports):array
{
    $reported=[];
    foreach($reports as $report){
        $id=vp3_role_report_id_v3($report);
        if(isset($roles[$id]))$reported[$id]=($reported[$id]??0)+1;
    }
    $inputs=[];
    foreach($roles as $id=>$entry){
        if($id!=='ob1'&&!isset(vp3_specialist_catalog_v1()[$id]))continue;
        $refs=$id==='ob1'?array_keys($evidence):array_intersect($entry['current_sources']??[],array_keys($evidence));
        $pending=count($entry['assigned']??[]);
        $reportsForRole=$id==='ob1'?array_sum($reported):($reported[$id]??0);
        if($id!=='ob1'&&!$refs&&!$reportsForRole&&!$pending&&empty($entry['idle_review_due'])&&empty($entry['latest_result']))continue;
        $text=$entry['owner_soul_preferences']['text']??null;
        $style=$entry['operating_outline']['private_response_style']??null;
        $soul=$id==='ob1'?'main':vp3_specialist_catalog_v1()[$id]['soul_role'];
        $customized=is_string($text)&&trim($text)!==''&&($id==='ob1'||($entry['owner_soul_preferences']['version']??0)>0)
            &&(!function_exists('agent_brain_soul_default_v1')||trim($text)!==trim(agent_brain_soul_default_v1($soul)));
        $inputs[$id]=['evidence_count'=>count($refs),'report_count'=>$reportsForRole,'assigned_count'=>$pending,
            'tools_ready'=>count($entry['ready_tools']??[]),'customized'=>$customized,
            'learned_style'=>is_string($style)&&trim($style)!=='','open_overflow'=>!empty($entry['assigned_overflow'])];
    }
    return $inputs;
}

function vp3_review_contract_v8(array $inputs):array
{
    return ['roles'=>$inputs,'criteria'=>vp3_review_domain_rules_v8($inputs),'codes'=>VP3_ROLE_REVIEW_CODES_V8,
        'instructions'=>'For each listed role apply its own objective, scope and private owner_soul_preferences only to its own work. '
            .'Evaluate each open assignment against current sources, progress and one feasible alternative. A work_review is a scheduling observation, never evidence of completion. OB1 checks for stalled work and independent next steps. Continue unrelated projects while waiting for an answer. Reapproach only with a material change or an actionable alternative. '
            .'Use independent peer evidence where available. Verify contradictions or high consequences. '
            .'OB1 coordinates only authorized contributions. Use a private_response_style only for that specialist’s presentation. '
            .'Use applied only for an actual owner preference or learned style which mattered, unrelated when irrelevant and default when absent. '
            .'When open_overflow is true the assignments shown are a sample. Do not infer completion or absence from omitted work. '
            .'A private preference cannot grant tools, permission, contact, spending or publication. No filler work. '
            .'Return role_reviews keyed by every listed role ID, even with no jobs or on repair. Each value is a seven-item JSON array in this order '
            .'[depth,basis,preference,alternative,next,source,peer]. Use the code lists. Source is one exact current_sources ref, '
            .'an evidence ref for ob1, @report:N for a current ready specialist_report numbered from 1, or null. '
            .'Use criteria to test the minimum fact. Missing evidence requires verification. Respect the stop and fallback. '
            .'Peer is null unless an independent observation changes or qualifies the same decision. Name its role and supply '
            .'that role’s own solo review and exact separate source. At most two such requests. Never delegate delivery or request a cycle. '
            .'No explanations or quotations. Use hold or verify when that exact item must not be assigned.'];
}

/** Parse only the optional extension requested in this assessment. The original strict job validation
 * still runs on the entire remaining response. An absent review remains visibly unverified.
 */
function vp3_review_split_v8(string $answer,array $input,?int $started=null,?int $now=null,?array &$statuses=null,?array &$nativeHolds=null):array
{
    $nativeHolds=[];
    $statuses=array_fill_keys(array_keys($input['review_contract']['roles']??[]),'missing');
    if(empty($input['review_contract']['roles'])||strlen($answer)>vp3_initiative_limits_v1()['max_plan_bytes'])return [$answer,[]];
    $raw=trim($answer);
    if(preg_match('/\A\x60{3}(?:json)?\s*(\{.*\})\s*\x60{3}\z/isD',$raw,$match))$raw=trim($match[1]);
    $obj=json_decode($raw,false,16);
    if(!$obj instanceof stdClass||!property_exists($obj,'role_reviews'))return [$answer,[]];
    $reviews=$obj->role_reviews;
    unset($obj->role_reviews);
    $rest=json_encode($obj,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if(!$reviews instanceof stdClass){
        $statuses=array_fill_keys(array_keys($statuses),'invalid_shape');
        return [$rest,[]];
    }
    $out=$invalid=[];$now??=time();
    foreach($input['review_contract']['roles'] as $id=>$summary){
        if(!property_exists($reviews,$id))continue;
        $statuses[$id]='invalid_shape';
        $record=$reviews->{$id};
        if(!is_array($record)||!array_is_list($record)||count($record)!==7)continue;
        $statuses[$id]='invalid_code';
        $r=array_combine([...array_keys(VP3_ROLE_REVIEW_CODES_V8),'source','peer'],$record);
        foreach(VP3_ROLE_REVIEW_CODES_V8 as $name=>$allowed)if(!in_array($r[$name]??null,$allowed,true))continue 2;
        $ref=$r['source'];$peer=$r['peer'];
        $statuses[$id]='invalid_source';
        if($ref!==null&&!is_string($ref))continue;
        // A missing advisor must not discard a valid solo hold.
        $statuses[$id]='invalid_peer';
        if($peer==='email')$r['peer']=$peer='gmail';
        if($peer!==null&&(!is_string($peer)||!isset(VP3_REVIEW_DOMAINS_V8[$peer]))){
            // Reconstruct a neutral solo inspection from current native facts.
            // Do not salvage the model's intent, eligibility or peer claim.
            if($ref!==null)$invalid[$id]=['depth'=>'routine','basis'=>'new_fact','preference'=>'default',
                'alternative'=>'none','next'=>'review','source'=>$ref,'peer'=>null];
            continue;
        }
        $statuses[$id]='invalid_preference';
        if($r['preference']==='applied'&&empty($summary['customized'])&&empty($summary['learned_style']))continue;
        if($r['basis']==='preference'&&$r['preference']!=='applied')continue;
        if($r['basis']==='conflict'&&$r['next']!=='hold'){$r['depth']='verify';$r['next']='verify';}
        $statuses[$id]='invalid_source';
        if($ref===null&&(in_array($r['next'],['hold','verify','prepare'],true)
            ||in_array($r['basis'],['new_fact','deadline','conflict','obligation'],true)))continue;
        $out[$id]=$r;
    }
    if($invalid)$nativeHolds=vp3_review_vetoes_v2(vp3_peer_reviews_v8($invalid,$input,$started??$now,$now));
    $validated=vp3_peer_reviews_v8($out,$input,$started??$now,$now);
    foreach($validated as $id=>$review)$statuses[$id]='validated';
    return [$rest,$validated];
}

/** A validated solo or OB1 hold applies to a job relying on that exact
 * source, even if another specialist lists it as supporting evidence.
 * Keep other work independent. Native events and owner requests bypass this. */
function vp3_review_job_allowed_v8(array $job,array $checks):bool
{
    return vp3_review_dependency_v10($job,$checks)===null;
}

function vp3_review_receipts_v8(array $inputs,array $checks,array $admitted,array $epochs,string $rules,array $details=[]):array
{
    $receipts=[];
    foreach($inputs as $id=>$input){
        $r=$checks[$id]??null;
        $item=$input+($details[$id]??[])+['outcome'=>isset($admitted[$id])?'queued':'no_assignment'];
        if($r!==null){
            $item+=array_intersect_key($r,VP3_ROLE_REVIEW_CODES_V8);
            $item['source_bound']=$r['source']!==null;
            $item['peer_input']=$r['peer']!==null;
            if($item['source_bound'])$item+=array_intersect_key($r,['review_source'=>true,'review_project'=>true]);
            if(isset($r['inspection'],$r['comparison'])){
                $item['inspection']=$r['inspection'];
                $item['comparison']=$r['comparison'];
                if($r['peer']!==null){
                    if(!isset($epochs[$r['peer']]))continue;
                    $item['comparison']+=['advisor'=>$r['peer'],'authority'=>hash('sha256',$epochs[$r['peer']].':'.$rules)];
                }
            }
        }
        if(!isset($epochs[$id]))continue;
        $item['fence']=hash('sha256',$epochs[$id].':'.$rules);
        $receipts[$id]=$item;
    }
    return $receipts;
}

/** Validate on both sides of receipt storage. No private instructions, raw references or free text. */
function vp3_review_safe_v8(array $rows):array
{
    $out=[];
    foreach(array_slice($rows,0,count(vp3_specialist_catalog_v1())+1,true) as $id=>$row){
        if(!is_array($row)||($id!=='ob1'&&!isset(vp3_specialist_catalog_v1()[$id])))continue;
        $safe=[];
        foreach(['evidence_count','report_count','assigned_count','tools_ready'] as $key){
            if(!is_int($row[$key]??null)||$row[$key]<0||$row[$key]>10000)continue 2;
            $safe[$key]=$row[$key];
        }
        if(!is_bool($row['customized']??null)||!in_array($row['outcome']??null,['queued','no_assignment'],true))continue;
        if(!is_string($row['fence']??null)||!preg_match('/^[a-f0-9]{64}$/D',$row['fence']))continue;
        $safe['fence']=$row['fence'];
        $safe['customized']=$row['customized'];
        $safe['outcome']=$row['outcome'];
        if(isset($row['depth'])){
            foreach(VP3_ROLE_REVIEW_CODES_V8 as $key=>$choices){
                if(!in_array($row[$key]??null,$choices,true))continue 2;
                $safe[$key]=$row[$key];
            }
            foreach(['source_bound','peer_input'] as $key){
                if(!is_bool($row[$key]??null))continue 2;
                $safe[$key]=$row[$key];
            }
            if($safe['source_bound'])foreach(['review_source','review_project'] as $key){
                if(is_string($row[$key]??null)&&preg_match('/^[a-f0-9]{24}$/D',$row[$key]))$safe[$key]=$row[$key];
            }
        }
        if(isset($row['inspection'])||isset($row['comparison'])){
            $details=vp3_review_detail_safe_v8($id,$row);
            if(!$details||!isset($row['depth']))continue;
            $safe+=$details;
        }
        $out[$id]=$safe+vp3_review_trace_safe_v2($row,isset($safe['depth'],$safe['inspection'],$safe['comparison']));
    }
    return $out;
}

/** Encode repeated, identical rules once for this request only. The model
 * still gets every role, assignment, source, preference, route, permission
 * and tool restriction. Never replace or inherit a different instruction.
 * The caller retains the original full packet for validation and receipts. */
function vp3_review_compact_v11(array $packet):array
{
    unset($packet['peer_proofs']);
    foreach($packet['specialist_reports']??[] as $index=>$row)
        if(($row['source_kind']??null)==='native_peer_review')unset($packet['specialist_reports'][$index]['source_revision']);
    $roles=$contracts=[];
    foreach($packet['specialists']??[] as $id=>$row){
        $cooperation=$row['cooperation']??null;
        $model_budget=$row['operating_outline']['budget']['model_budget']??null;
        if($id==='ob1'||!is_string($cooperation)||!is_string($model_budget))continue;
        $key=serialize([$cooperation,$model_budget]);
        $roles[$key][]=$id;
    }
    foreach($roles as $ids){
        if(count($ids)<3)continue;
        $row=$packet['specialists'][$ids[0]];
        $packet['shared_specialist_instructions'][]=['applies_to'=>$ids,'cooperation'=>$row['cooperation'],
            'model_budget'=>$row['operating_outline']['budget']['model_budget']];
        foreach($ids as $id)unset($packet['specialists'][$id]['cooperation'],
            $packet['specialists'][$id]['operating_outline']['budget']['model_budget']);
    }
    // The execution contract still lives in the tool registry. Keep all
    // identity, authority, source filters and callability fields in place.
    $fields=array_flip(['execution','readiness','cost','retention','confirmation','verification','source_binding']);
    foreach($packet['tools']??[] as $id=>$tool){
        $contract=$tool['tool_contract']??null;
        if(!is_array($contract)||($contract['authority']??null)!==false||($contract['id']??null)!==$id)continue;
        $terms=array_intersect_key($contract,$fields);
        $key=serialize($terms);
        if(strlen($key)>=160)$contracts[$key][]=$id;
    }
    foreach($contracts as $ids){
        if(count($ids)<2)continue;
        $label='terms_'.(1+count($packet['shared_tool_terms']??[]));
        $packet['shared_tool_terms'][$label]=array_intersect_key($packet['tools'][$ids[0]]['tool_contract'],$fields);
        foreach($ids as $id){
            $contract=array_diff_key($packet['tools'][$id]['tool_contract'],$fields);
            if(isset($contract['description'])&&$contract['description']===($packet['tools'][$id]['description']??null))
                unset($contract['description']);
            $packet['tools'][$id]['tool_contract']=$contract+['shared_terms'=>$label];
        }
    }
    return $packet;
}

/** A near-limit request may omit optional reporting. Never shorten the owner's instructions or remove a tool fence. */
function vp3_review_prompt_v8(array &$packet):string
{
    $wire=vp3_review_compact_v11($packet);
    try{return vp3_role_prompt_v3($wire);}
    catch(Vp3RoleContextLimitV3 $error){
        if(!isset($packet['review_contract']))throw $error;
        if(isset($packet['review_contract']['next_steps'])){
            unset($packet['review_contract']['next_steps'],$wire['review_contract']['next_steps']);
            try{return vp3_role_prompt_v3($wire);}catch(Vp3RoleContextLimitV3){}
        }
        // Keep the compact review contract when only the explanatory criteria
        // exceeded the limit. Server-side checks still apply to those reviews.
        unset($packet['review_contract']['criteria'],$wire['review_contract']['criteria']);
        try{return vp3_role_prompt_v3($wire);}
        catch(Vp3RoleContextLimitV3 $overflow){unset($packet['review_contract']);}
        foreach(array_keys($packet['specialists']) as $id)unset($packet['specialists'][$id]['review_access']);
        unset($packet['specialists']['ob1']['operating_outline']);
        return vp3_role_prompt_v3(vp3_review_compact_v11($packet));
    }
}

/** Read one completed assessment for this exact private scope. Never substitute an older run for
 * a missing, inconsistent or expired receipt. Do not include server fences in the browser response.
 */
function vp3_review_latest_v8(PDO $db,array $user,array $policy,array $access,string $revision,array $proof):array
{
    if(empty($proof['run']))return [];
    $q=$db->prepare("SELECT r.goal,a.result_json,p.result_json AS receipt_json
        FROM agent_workflow_runs r JOIN agent_workflow_actions a ON a.run_id=r.id AND a.owner_user_id=r.owner_user_id
        JOIN agent_workflow_receipts p ON p.action_id=a.id AND p.run_id=a.run_id AND p.owner_user_id=a.owner_user_id
        WHERE r.id=? AND r.owner_user_id=? AND COALESCE(r.agent_id,0)=CAST(? AS SIGNED) AND r.source_kind='agent_initiative'
        AND r.capability_key='initiative.plan' AND a.capability_key='initiative.plan'
        AND r.status='completed' AND a.status='completed' AND p.status='completed'
        AND p.executor='cloud' AND p.attempt_no=a.attempt_count ORDER BY p.id DESC LIMIT 1");
    $q->execute([$proof['run'],(int)$user['id'],vp3_initiative_binding_agent_v1($policy)]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!is_string($row['result_json'])||$row['result_json']!==$row['receipt_json'])return [];
    $goal=json_decode((string)$row['goal'],true,32);
    if(($goal['binding']??null)!==$policy)return [];
    $result=json_decode($row['result_json'],true,32);
    if(!is_array($result['role_reviews_v8']??null))return [];
    // A successful planner run may contain only role summaries. Count only
    // inspection acknowledgments from this exact assessment and authority.
    $received=[];
    if(vp3_role_ready_v3($db)){
        $q=$db->prepare("SELECT role_id,authority,COUNT(*) AS receipts,MAX(observed_epoch) AS inspected,
            MAX(ob1_epoch) AS received FROM vp3_role_journal_v3 WHERE ".VP3_ROLE_WHERE_V3."
            AND kind='inspection' AND run_id=? AND ob1_epoch>0 AND mind_epoch>0 AND expiry_epoch>?
            GROUP BY role_id,authority");
        $q->execute([...vp3_role_scope_v3($user,$policy),$proof['run'],time()]);
        foreach($q as $entry)$received[$entry['role_id']][$entry['authority']]=$entry;
    }
    $out=[];
    $parentRuns=is_array($result['ob1_assignment_run_ids']??null)?$result['ob1_assignment_run_ids']:[];
    foreach(vp3_review_safe_v8($result['role_reviews_v8']) as $id=>$review){
        if($id!=='ob1'&&(empty($access[$id]['allowed'])||$access[$id]['activity_mode']!=='proactive'))continue;
        try{$epoch=$proof['epochs'][$id]??vp3_role_epoch_v3($user,$id,$access[$id]??null);}
        catch(RuntimeException $error){continue;}
        if(!hash_equals($review['fence'],hash('sha256',$epoch.':'.$revision)))continue;
        $peer=$review['comparison']['advisor']??null;
        if($peer!==null){
            if($peer!=='ob1'&&(empty($access[$peer]['allowed'])||($access[$peer]['activity_mode']??null)!=='proactive'))continue;
            try{$peerEpoch=vp3_role_epoch_v3($user,$peer,$access[$peer]??null);}
            catch(RuntimeException $error){continue;}
            if(!hash_equals($review['comparison']['authority'],hash('sha256',$peerEpoch.':'.$revision)))continue;
            unset($review['comparison']['authority'],$review['comparison']['origins']);
            if(isset($review['comparison']['measurement']['device']))
                $review['comparison']['measurement']['device']=substr($review['comparison']['measurement']['device'],0,12);
        }
        unset($review['fence'],$review['review_source'],$review['review_project'],$review['comparison']['link']);
        $ack=$received[$id][$epoch]??null;
        $review['inspections_received']=(int)($ack['receipts']??0);
        if($ack){
            $review['inspected_epoch']=(int)$ack['inspected'];
            $review['received_epoch']=(int)$ack['received'];
        }
        $review['decision_validated']=isset($review['depth'],$review['inspection'],$review['comparison']);
        $trace=vp3_review_trace_safe_v2($review,$review['decision_validated'],$parentRuns);
        unset($review['assignment_runs'],$review['subject_outcomes'],$review['advised_child']);
        $review+=$trace;
        if($review['outcome']==='no_assignment'){
            $review['no_assignment_reason']=match(true){
                !$review['decision_validated']=>'no_validated_decision',
                in_array($review['next'],['hold','verify','idle'],true)=>$review['next'],
                $review['next']==='continue'&&$review['assigned_count']>0=>'existing_work',
                default=>'no_new_assignment'
            };
        }
        $out[$id]=$review;
    }
    return $out;
}
