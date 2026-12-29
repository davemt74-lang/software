<?php
declare(strict_types=1);

require_once __DIR__.'/agent-coordination-sources-v1.php';
require_once __DIR__.'/agent-coordination-work-v1.php';
require_once __DIR__.'/agent-role-continuity-v3.php';

/** Project current reports into the same revision-bound evidence used by Initiative jobs. */
function vp3_initiative_specialist_evidence_v1(PDO $pdo,array $user,array $binding,DateTimeImmutable $now,
    ?array $selectedRefs,array &$coverage,int $perSpecialist=2,?string $specialistOnly=null): array
{
    $prefix='specialist:';
    $nativeRefs=null;
    if($selectedRefs!==null){
        $nativeRefs=[];
        foreach($selectedRefs as $ref){
            if(!is_string($ref)||!str_starts_with($ref,$prefix))continue;
            $native=substr($ref,strlen($prefix));
            if(vp3_coordination_source_ref_valid_v1($native))$nativeRefs[]=$native;
        }
        if(!$nativeRefs)return [];
    }
    $coverage['specialist_reports']='unavailable';
    $settings=vp3_coordination_rules_v1($pdo,$user,vp3_initiative_binding_agent_v1($binding));
    $items=[];$coverageBySpecialist=[];
    foreach($nativeRefs===null?[null]:array_chunk(array_unique($nativeRefs),24) as $batch){
        $snapshot=vp3_coordination_sources_v1($pdo,$user,$binding,$batch,$now,specialistOnly:$specialistOnly);
        $items+=$snapshot['items'];
        foreach($snapshot['coverage'] as $specialist=>$state){
            if(($coverageBySpecialist[$specialist]??null)==='unavailable')continue;
            $coverageBySpecialist[$specialist]=$state;
        }
    }
    $coverage['specialist_reports']=in_array('ready',$coverageBySpecialist,true)?'ready':
        (in_array('limited',$coverageBySpecialist,true)?'limited':'unavailable');
    foreach($coverageBySpecialist as $specialist=>$state)$coverage['specialist_'.$specialist]=$state;
    $rank=['high'=>0,'normal'=>1,'low'=>2];
    uasort($items,static fn(array $a,array $b):int=>
        ($rank[$a['priority']]??2)<=>($rank[$b['priority']]??2));
    $evidence=[];
    foreach($items as $ref=>$item){
        $specialist=$item['specialist'];
        // Gmail content requires its dedicated mailbox path. Proposed Curiosity
        // questions are not evidence of owner preferences.
        if(in_array($specialist,['gmail','curiosity','casual','operator'],true))continue;
        if(!empty($item['site_case'])&&!empty($item['history_only']))continue;
        $route=vp3_coordination_item_route_v1($settings,$item);
        $ownedProduct=$specialist==='marketing'&&vp3_product_marketing_ref_kind_v1($ref)!==null;
        if(($route['action']==='watch'&&$specialist!=='profile'&&!$ownedProduct)||$route['trigger']==='start_plan')continue;
        $key=$prefix.$ref;
        $evidence[$key]=[
            'ref'=>$key,'kind'=>'specialist_finding','specialist'=>$specialist,
            'title'=>$item['title'],'detail'=>mb_substr($item['summary'],0,480),'url'=>$item['url'],
            'next_step'=>$item['next_step'],'question'=>$item['question'],
            'priority'=>$item['priority'],'status'=>$item['status'],'routing'=>$route['action'],
            'private_summary_only'=>in_array($specialist,['canvas','connected-sites','marketing','profile'],true),
            'revision'=>vp3_coordination_source_hash_v1([$item['revision'],$route]),
        ];
        if(!empty($item['site_case'])&&isset($item['case_ref'])){
            $evidence[$key]['case_ref']=$item['case_ref'];
            $evidence[$key]['site_kind']=$item['site_kind']??'';
        }
        if(!empty($item['limited']))$evidence[$key]['coverage']='limited';
        if($specialist==='tasks'&&!empty($item['limited'])&&isset($item['inventory_revision'])){
            $evidence[$key]['inventory_revision']=$item['inventory_revision'];
        }
        if($specialist==='profile'){
            $evidence[$key]['public_evidence_untrusted']=true;
            $evidence[$key]['profile_presentation_owned']=($item['profile_presentation_owned']??false)===true;
            $evidence[$key]['profile_source_kind']=$item['profile_source_kind'];
            if(isset($item['profile_canonical_ref']))$evidence[$key]['profile_canonical_ref']=$item['profile_canonical_ref'];
            if(isset($item['presentation_owner']))$evidence[$key]['presentation_owner']=$item['presentation_owner'];
        }
        if($specialist==='marketing'&&vp3_product_marketing_ref_kind_v1($ref)!==null){
            $evidence[$key]['public_evidence_untrusted']=true;
            $evidence[$key]['marketing_presentation_owned']=($item['marketing_presentation_owned']??false)===true;
            $evidence[$key]['marketing_source_kind']=$item['marketing_source_kind'];
            $evidence[$key]['presentation_owner']=$item['presentation_owner'];
        }
        if(isset($item['canonical_ref'],$item['canonical_revision'])){
            $evidence[$key]['canonical_ref']=$item['canonical_ref'];
            $evidence[$key]['canonical_revision']=$item['canonical_revision'];
        }
    }
    return $nativeRefs===null?vp3_role_page_v3($evidence,vp3_role_positions_v3($pdo,$user,$binding),$perSpecialist):$evidence;
}

/** Use private app, site, and campaign reports only for preparation in the bound Agent. */
function vp3_initiative_specialist_job_v1(array $job,array $evidence): array
{
    foreach($job['refs'] as $ref){
        $source=$evidence[$ref]??[];
        if(($source['kind']??null)!=='specialist_finding')continue;
        if(!empty($source['private_summary_only'])&&$job['tool']!=='work.prepare_private'){
            throw new Vp3InitiativePlanValidationV1('invalid_job_sources','This specialist report is available only for private preparation.');
        }
        if((($source['specialist']??null)==='profile'
            ||(($source['specialist']??null)==='marketing'&&($source['marketing_presentation_owned']??false)===true))
            &&($job['primary']??null)===$ref){
            // Profile's current native presenters and shared report route own
            // automatic Chat updates. General planning may retain private context.
            $job['report']=false;
        }
        if(($source['specialist']??null)==='transcripts'){
            if($job['tool']==='chat.check_in'){
                throw new Vp3InitiativePlanValidationV1('invalid_job_sources','The Transcriptions specialist handles recording follow-ups.');
            }
            if($job['tool']==='work.prepare_private'&&($job['primary']??null)===$ref)$job['report']=false;
        }
        if(($source['routing']??null)==='prepare'){
            if($job['tool']==='chat.check_in'){
                throw new Vp3InitiativePlanValidationV1('invalid_job_sources','This report is set to private preparation.');
            }
            $job['report']=false;
        }
    }
    return $job;
}

/** Attribute a verified source consistently in planning and assessment receipts. */
function vp3_initiative_source_specialist_v1(array $source): ?string
{
    require_once __DIR__.'/agent-initiative-specialist-registry-v1.php';
    return $source['specialist']??match($source['kind']??''){
        'task','task_list','open_task','task_research','reminder'=>'tasks',
        'calendar','meeting_prep','calendar_readiness','scheduling_readiness'=>'planning',
        'artist_interest','topic_interest','song_history','youtube_interest_checkin'=>'media',
        'canvas_work','canvas_feedback'=>'canvas',
        'email_canvas_opportunity'=>'gmail',
        'curiosity_finding'=>'curiosity',
        'mission','mission_evidence'=>'mission',
        'transcript','transcript_research'=>'transcripts',
        'saved_place'=>'location',
        'product_content','product_context','product_readiness','order','campaign','reward'=>'commerce',
        default=>vp3_initiative_tool_specialist_v1((string)($source['capability_tool']??'')),
    };
}

/** Supply the planner with current source references and exact, already assigned work. */
function vp3_initiative_specialist_plan_context_v1(PDO $pdo,array $user,array $binding,array $tools,array $evidence,array $idleReviews=[],?array &$epochs=null,?string &$routeRevision=null): array
{
    require_once __DIR__.'/agent-initiative-specialist-registry-v1.php';
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    require_once __DIR__.'/agent-coordination-schedule-v1.php';
    $catalog=vp3_initiative_specialist_catalog_v1($tools);
    $checkpoint=vp3_coordination_scan_checkpoint_v1($user,$binding);
    foreach($checkpoint['specialists']??[] as $id=>$state){
        if(!isset($catalog[$id]))continue;
        $catalog[$id]['last_scan']=array_intersect_key($state,array_flip(['coverage','found','chat_matches','queued']));
        $catalog[$id]['last_scan']['at']=$checkpoint['at'];
    }
    foreach($evidence as $ref=>$source){
        $id=vp3_initiative_source_specialist_v1($source);
        if(isset($catalog[$id]))$catalog[$id]['current_sources'][]=$ref;
    }
    require_once __DIR__.'/agent-specialist-work-cycle-v1.php';
    $runs=vp3_specialist_open_assignments_v1($pdo,(int)$user['id'],vp3_initiative_binding_agent_v1($binding),$binding,intdiv(time(),300));
    $permissions=vp3_specialist_cycle_access_v1($pdo,$user);
    foreach($runs as $run){
        if($run['capability_key']!=='initiative.prepare')continue;
        $goal=json_decode((string)$run['goal'],true,16);
        if(!is_array($goal))continue;
        $id=vp3_initiative_goal_specialist_v1($goal);
        if(!isset($catalog[$id])||count($catalog[$id]['assigned']??[])>=5)continue;
        if($id!=='ob1'&&(empty($permissions[$id]['allowed'])||(!empty($permissions[$id]['ready'])
            &&isset($goal['_specialist_management'])&&$goal['_specialist_management']!==vp3_specialist_runtime_stamp_v1($permissions[$id]))))continue;
        $revisions=$goal['sources']??[];
        // This is advisory state only. Reuse exact input refs when their
        // revisions are in the current assessment, and omit all other refs.
        if(!is_array($revisions))$revisions=[];
        $current=array_filter($revisions,static fn(mixed $revision,string $ref):bool=>is_string($revision)
            &&($evidence[$ref]['revision']??null)===$revision,
            ARRAY_FILTER_USE_BOTH);
        if((int)$run['open_count']>5)$catalog[$id]['assigned_overflow']=true;
        $catalog[$id]['assigned'][]=['tool'=>$goal['tool'],
            'state'=>match(true){
                $run['status']==='paused'=>'paused',
                $run['status']==='executing'=>agent_job_utc_timestamp_v1900($run['lease_expires_at']??null)>time()?'working':'interrupted',
                agent_job_utc_timestamp_v1900($run['next_attempt_at']??null)>time()=>'retry_scheduled',
                default=>'queued',
            },
            'sources'=>array_keys($current)];
    }
    if($evidence){
        try{
            foreach(vp3_initiative_specialist_completed_work_v1($pdo,$user,$binding,$evidence,$permissions) as $id=>$result){
                if(isset($catalog[$id]))$catalog[$id]['latest_result']=$result;
            }
        }catch(PDOException $error){
            if(function_exists('agent_runtime_v125_trace')){
                agent_runtime_v125_trace('initiative.specialist_result_read_failed',['error_class'=>get_class($error)]);
            }
        }
    }
    require_once __DIR__.'/agent-specialist-operating-outline-v1.php';
    require_once __DIR__.'/agent-review-decisions-v8.php';
    $settings=vp3_review_rules_v8($pdo,$user,vp3_initiative_binding_agent_v1($binding));
    $routeRevision=$settings['revision']??'unavailable';
    $rights=vp3_review_rights_v8($permissions,$settings);
    require_once __DIR__.'/agent-discovery-learning-v1.php';
    $guidance=vp3_response_planner_v1($pdo,$user,$binding,$permissions,time());
    $cycle=vp3_specialist_cycle_read_v1($pdo,(int)$user['id'],vp3_initiative_binding_agent_v1($binding));
    foreach(vp3_specialist_catalog_v1() as $id=>$definition){
        $access=$permissions[$id];
        if(!$access['allowed']){unset($catalog[$id]);continue;}
        $catalog[$id]??=['label'=>$definition['label'],'state'=>'no_ready_tool','ready_tools'=>[],'report_sources'=>[]];
        $check=$cycle['specialists'][$id]??null;
        if($check&&($cycle['binding_revision']??null)===$binding['revision']&&$check['stamp']===vp3_specialist_runtime_stamp_v1($access)
            &&$check['checked_epoch']>=time()-360&&($reflection=vp3_review_explanation_v1($check))){
            $catalog[$id]['work_review']=['reason'=>$reflection['reason'],'findings'=>$check['found'],
                'queue'=>isset($check['workload'])?vp3_review_workload_v1($check['workload']):null];
        }
        $outline=vp3_specialist_operating_outline_v1($id);
        $catalog[$id]['operating_outline']=array_intersect_key($outline,array_flip(['objective','onboarding','sequence','budget']));
        if(isset($guidance[$id]))$catalog[$id]['operating_outline']['private_response_style']=$guidance[$id];
        $catalog[$id]['idle_review_due']=in_array($id,$idleReviews,true);
        $catalog[$id]['cooperation']=$outline['cooperation'];
        $catalog[$id]['review_access']=$rights[$id];
        $profile=vp3_role_profile_v3($user,$id);
        $epochs[$id]=vp3_role_epoch_v3($user,$id,$access,$profile);
        $preferences=vp3_role_preferences_v3($profile);
        if($preferences!==null)$catalog[$id]['owner_soul_preferences']=$preferences;
    }
    $catalog['ob1']['review_access']=$rights['ob1'];
    $catalog['ob1']['operating_outline']=['objective'=>'Coordinate independent contributions. Keep commitments and native notices separate. Check open decisions before proposing a new one.'];
    $main=vp3_role_profile_v3($user,'ob1');
    $epochs['ob1']=vp3_role_epoch_v3($user,'ob1',null,$main);
    $preferences=vp3_role_preferences_v3($main);
    if($preferences!==null)$catalog['ob1']['owner_soul_preferences']=$preferences;
    return $catalog;
}

/** Only same-scope completions with an exact receipt and current evidence can inform the next plan. */
function vp3_initiative_specialist_completed_work_v1(PDO $pdo,array $user,array $binding,array $evidence,?array $permissions=null): array
{
    if(!$evidence)return [];
    require_once __DIR__.'/agent-specialist-task-history-v1.php';
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    // Rank exact successful receipts within each role before fetching result
    // content. The worker queue's 25 mixed jobs are not a history window.
    $scope=vp3_initiative_queue_scope_sql_v1($pdo);
    $role=vp3_specialist_task_sql_id_v1($pdo);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $binary=$sqlite?'BLOB':'BINARY';
    $field=static fn($column,$path)=>($sqlite?'':'JSON_UNQUOTE(')
        ."JSON_EXTRACT(CASE WHEN JSON_VALID($column) THEN $column ELSE '{}' END,'$.$path')".($sqlite?'':')');
    $success=$field('a.result_json','effect_state');
    $versions=[];
    foreach($evidence as $ref=>$source)if(is_string($source['revision']??null))$versions[$ref]=$source['revision'];
    if(!$versions)return [];
    // Match the entire saved source map before ranking. Five stale versions
    // of the same task must not hide a current verified result.
    $goalJson="CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END";
    $sourcesJson="JSON_EXTRACT($goalJson,'$.sources')";
    $current=$sqlite
        ?"JSON_TYPE($goalJson,'$.sources')='object' AND $sourcesJson<>'{}'
            AND NOT EXISTS (SELECT 1 FROM JSON_EACH($goalJson,'$.sources') src
                LEFT JOIN JSON_EACH(?) live ON live.key=src.key AND live.value=src.value
                WHERE live.key IS NULL OR src.type<>'text')"
        :"JSON_TYPE($sourcesJson)='OBJECT' AND JSON_LENGTH($sourcesJson)>0 AND JSON_CONTAINS(?,$sourcesJson)=1";
    $query=$pdo->prepare("SELECT r.goal,a.result_json FROM (
        SELECT r.id,a.id AS action_id,ROW_NUMBER() OVER(PARTITION BY $role ORDER BY r.id DESC) AS position_in_role
        FROM agent_workflow_runs r
        JOIN agent_workflow_actions a ON a.owner_user_id=r.owner_user_id AND a.run_id=r.id AND a.sequence_no=1
            AND a.action_key='initiative.prepare' AND a.capability_key='initiative.prepare'
            AND a.execution_target='cloud' AND a.status='completed'
        WHERE $scope AND r.status='completed' AND r.capability_key='initiative.prepare'
            AND ($current) AND $success='private_draft_ready'
            AND EXISTS (SELECT 1 FROM agent_workflow_receipts p
                WHERE p.run_id=a.run_id AND p.action_id=a.id AND p.owner_user_id=a.owner_user_id
                    AND p.attempt_no=a.attempt_count AND p.status='completed' AND p.executor='cloud'
                    AND CAST(a.result_json AS $binary)=CAST(p.result_json AS $binary))
        ) ranked JOIN agent_workflow_runs r ON r.id=ranked.id
        JOIN agent_workflow_actions a ON a.id=ranked.action_id AND a.run_id=r.id
        WHERE ranked.position_in_role<=5 ORDER BY r.id DESC");
    $query->execute([(int)$user['id'],(string)vp3_initiative_binding_agent_v1($binding),
        (string)$binding['conversation_id'],$binding['revision'],json_encode((object)$versions,JSON_THROW_ON_ERROR)]);
    $results=[];
    foreach($query as $row){
        $goal=json_decode((string)$row['goal'],true,32);
        if(($goal['binding']??null)!==$binding||!is_string($goal['tool']??null))continue;
        $sources=$goal['sources']??null;
        if(!is_array($sources)||!$sources||array_filter($sources,static fn(mixed $revision,string $ref):bool=>
            !is_string($revision)||($evidence[$ref]['revision']??null)!==$revision,ARRAY_FILTER_USE_BOTH))continue;
        $id=vp3_initiative_goal_specialist_v1($goal);
        if($id===null||isset($results[$id]))continue;
        if($permissions!==null&&$id!=='ob1'&&(empty($permissions[$id]['allowed'])||(!empty($permissions[$id]['ready'])
            &&isset($goal['_specialist_management'])&&$goal['_specialist_management']!==vp3_specialist_runtime_stamp_v1($permissions[$id]))))continue;
        $result=json_decode((string)$row['result_json'],true,24);
        if(($result['effect_state']??null)!=='private_draft_ready')continue;
        $output=$result['initiative_tool_result']['output']??[];
        $results[$id]=['tool'=>$goal['tool'],'sources'=>array_keys($sources),
            'status'=>vp3_initiative_brainstorm_text_v1($output['status']??null,80)??'prepared',
            'delivery'=>match($result['initiative_delivery']??null){
                'delivered'=>'posted','pending'=>'pending','withheld'=>'withheld',default=>'private',
            }];
    }
    return $results;
}
