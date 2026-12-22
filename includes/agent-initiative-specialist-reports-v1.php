<?php
declare(strict_types=1);

/** Gmail monitoring is owner-wide. Reuse its verified destination to limit assessment to the linked Chat. */
function vp3_initiative_specialist_gmail_scope_v1(PDO $pdo,array $user,array $binding): ?array
{
    if(!table_exists('agent_connection_gmail_inbox_v1'))return null;
    require_once __DIR__.'/agent-connection-gmail-inbox-status-v1.php';
    require_once __DIR__.'/agent-connection-gmail-inbox-initial-v1.php';
    $scope=agent_connection_gmail_inbox_bound_scope_v1($pdo,$user);
    if($scope['state']!=='ready'||!$scope['provider_ready']||$scope['generation']===null
        ||!agent_connection_gmail_inbox_batches_ready_v1($pdo))return null;
    $destination=agent_connection_gmail_inbox_update_destination_v1($pdo,$scope);
    return ($destination['agent_id']??null)===vp3_initiative_binding_agent_v1($binding)
        &&($destination['conversation_id']??null)===$binding['conversation_id']?$scope:null;
}

function vp3_initiative_specialist_gmail_authority_v1(array $scope): string
{
    return agent_connection_gmail_inbox_key_v1($scope['policy'],'initiative-report-v1:'.$scope['generation']);
}

function vp3_initiative_specialist_research_sources_v1(PDO $pdo,array $user,array $binding,array $refs,int $now,
    ?array &$coverage=null): array
{
    $coverage=[];
    if(!$refs)return [];
    $scope=vp3_initiative_tools_scope_v1($pdo,$user,$binding);
    $at=new DateTimeImmutable('@'.$now);
    return vp3_initiative_research_evidence_v1($pdo,$scope,$at,$refs,$coverage)
        +vp3_initiative_task_research_evidence_v1($pdo,$scope,$refs,$coverage)
        +vp3_initiative_transcript_research_evidence_v1($pdo,$scope,$binding,$at,$refs,$coverage);
}

/** Only current authorized research sources can carry a saved worker report into the assessment. */
function vp3_initiative_specialist_research_reports_v1(PDO $pdo,array $user,array $binding,array $evidence,int $now,array &$extraSources,
    array &$reportKeys,bool $completedOnly): array
{
    require_once __DIR__.'/agent-initiative-research-status-v1.php';
    $owner=(int)$user['id'];
    $agentId=vp3_initiative_binding_agent_v1($binding);
    $rows=vp3_initiative_research_status_candidates_v1($pdo,$owner,$agentId,$binding,$now,1800,$completedOnly);
    $candidates=[];$missingRefs=[];
    foreach($rows as $row){
        $goal=json_decode((string)$row['goal'],true);
        $primary=$goal['primary']??null;
        $kind=match($goal['tool']??null){'topic.research'=>'topic','artist.research'=>'artist',default=>null};
        if(($goal['binding']??null)!==$binding||($goal['report']??null)!==true||$kind===null||!is_string($primary)
            ||!vp3_public_research_source_ref_valid_v1($kind,$primary)
            ||!is_array($goal['sources']??null)||array_keys($goal['sources'])!==[$primary]
            ||!is_string($goal['sources'][$primary])||!preg_match('/\A[a-f0-9]{64}\z/D',$goal['sources'][$primary]))continue;
        $candidates[]=['row'=>$row,'goal'=>$goal,'primary'=>$primary];
        if(!isset($evidence[$primary]))$missingRefs[$primary]=true;
    }
    $order=static fn(array $row):array=>[match($row['run_status']){
        'executing'=>0,'queued','approved'=>1,default=>2,
    },-(int)$row['run_id']];
    usort($candidates,static fn(array $left,array $right):int=>$order($left['row'])<=>$order($right['row']));
    // Scheduled assessments exclude already assigned transcript questions from dispatchable evidence.
    $sources=$evidence+vp3_initiative_specialist_research_sources_v1($pdo,$user,$binding,array_keys($missingRefs),$now);
    $reports=[];
    // Preserve the old display limit. The durable planner must also be able to select a
    // previously staged fourth result from the same bounded, authorized candidate set.
    $journal= !$completedOnly&&function_exists('vp3_role_ready_v3')&&vp3_role_ready_v3($pdo);
    foreach($candidates as ['row'=>$row,'goal'=>$goal,'primary'=>$primary]){
        if(isset($reports[$primary])||($sources[$primary]['revision']??null)!==$goal['sources'][$primary])continue;
        $state=match($row['run_status']){'executing'=>'running','failed'=>'failed','completed'=>'ready',default=>'queued'};
        if($state==='running'&&vp3_top_of_mind_lease_time_v1($row['lease_expires_at'])<=time())continue;
        $report=['specialist'=>'research','state'=>$state,'source_kind'=>$sources[$primary]['kind']];
        if(isset($evidence[$primary]))$report['source_ref']=$primary;
        if($state==='failed'&&!vp3_initiative_research_status_receipt_v1($pdo,$owner,$row))continue;
        if($state==='ready'){
            $completion=vp3_initiative_research_status_completion_v1($pdo,$owner,$agentId,$binding['conversation_id'],$row,$goal,$now,true);
            if($completion===null)continue;
            $result=json_decode((string)$row['result_json'],true);
            $research=vp3_initiative_research_tool_result_v1($result['initiative_tool_result']);
            $report['state']=$completion['state'];
            $report['outcome']=$research['output']['status'];
            $report['checked_at']=$research['output']['checked_at'];
            require_once __DIR__.'/agent-initiative-research-artifact-v1.php';
            $report+=vp3_research_evidence_review_v5($research);
            $report['summary']=vp3_top_of_mind_text_v1($research['draft'],750);
            if($report['outcome']==='read_complete'){
                if(!$report['distinct_excerpts']){
                    $report['outcome']='unverified';
                    $report['summary']='The search finished without a verified quotation. '.$report['next_check'];
                }
                $key=hash('sha256',json_encode(['research',(int)$row['run_id'],$research],JSON_THROW_ON_ERROR));
                $reportKeys[$key]=$report;
            }
        }
        if(!$completedOnly&&count($reports)>=3&&!in_array($report,$reportKeys,true))continue;
        $reports[$primary]=$report;
        if(!isset($evidence[$primary]))$extraSources[$primary]=$sources[$primary]['revision'];
        if(!$completedOnly&&!$journal&&count($reports)>=3)break;
    }
    return array_values($completedOnly?$reports:array_slice($reports,0,3,true));
}

/** Private planning context only. This reads bounded facts and never schedules, delivers, or grants a tool. */
function vp3_initiative_specialist_reports_v1(PDO $pdo,array $user,array $binding,array $evidence,array &$authority,bool $completedOnly=false,bool $includeBrainstorm=true,bool $includeMail=true): array
{
    $reports=[];$authority=['research'=>[],'gmail'=>null,'tasks'=>[],'report_keys'=>[],'brainstorm'=>null];$now=time();
    $coverage=['research'=>'empty'];
    try{$reports=vp3_initiative_specialist_research_reports_v1($pdo,$user,$binding,$evidence,$now,$authority['research'],$authority['report_keys'],$completedOnly);}
    catch(Throwable $error){$authority['research']=[];$authority['report_keys']=[];$coverage['research']='unavailable';}
    if($includeMail){
        $coverage['gmail']='unconfigured';
        try{
            $scope=vp3_initiative_specialist_gmail_scope_v1($pdo,$user,$binding);
            if($scope!==null){
                $coverage['gmail']='empty';
                $monitor=agent_connection_gmail_inbox_background_view_v1($pdo,$scope,null,new DateTimeImmutable('@'.$now),false);
                $report=['specialist'=>'email','state'=>$monitor['state'],'last_checked_at'=>$monitor['last_checked_at']];
                // Read scan totals directly. Do not load subject, body, sender or thread records for Initiative.
                $scan=agent_email_matters_scan_status_v1($pdo,$scope);
                if(($scan['at']??null)!==null){
                    $report['latest_completed_scan']=['at'=>$scan['at'],'from'=>$scan['from'],'new'=>$scan['total'],
                        'important'=>$scan['important'],'replies'=>$scan['replies']];
                }
                $authority['gmail']=vp3_initiative_specialist_gmail_authority_v1($scope);
                $scannedAt=strtotime($report['latest_completed_scan']['at']??'');
                if(($scan['total']??0)>0&&$scannedAt!==false&&$scannedAt>=$now-1800&&$scannedAt<=$now){
                    $key=hash('sha256',json_encode(['email',$authority['gmail'],$report['latest_completed_scan']],JSON_THROW_ON_ERROR));
                    $authority['report_keys'][$key]=$report;
                    // This index is a singleton. It can supersede the previous scan without
                    // declaring that every message, thread and draft has been inspected.
                    $authority['current_scan']=$key;
                }
                $reports[]=$report;
            }
        }catch(Throwable $error){$coverage['gmail']='unavailable';}
        require_once __DIR__.'/agent-curiosity-gmail-draft-v1.php';
        try{$drafts=vp3_curiosity_gmail_progress_v1($pdo,$user,$binding);}
        catch(Throwable $error){$drafts=[];$coverage['curiosity']='unavailable';}
        if($drafts){
            $authority['curiosity_reply_drafts']=$drafts;
            $reports=array_merge($reports,array_values($drafts));
            foreach($drafts as $report)$authority['report_keys'][hash('sha256',json_encode($report,JSON_THROW_ON_ERROR))]=$report;
        }
    }
    $journal=function_exists('vp3_role_ready_v3')&&vp3_role_ready_v3($pdo);
    if(!$completedOnly||($journal&&$includeMail)){
        require_once __DIR__.'/agent-initiative-task-reports-v1.php';
        $coverage['tasks']='empty';
        try{
            $keys=$journal?[]:null;
            $tasks=vp3_initiative_task_reports_v1($pdo,$user,$binding,$now,$authority['tasks'],$keys);
            if($journal)$authority['report_keys']+=$keys;
            $reports=array_merge($reports,$completedOnly?$tasks:array_slice($tasks,0,2));
        }
        catch(Throwable $error){$authority['tasks']=[];$coverage['tasks']='unavailable';}
    }
    if(!$completedOnly){
        // These are already among the current assessment sources. The same
        // saved revisions guard their inclusion and any resulting finding.
        $confirmed=array_filter($evidence,static fn(array $source):bool=>($source['kind']??null)==='curiosity_finding');
        foreach(array_slice($confirmed,0,2,true) as $ref=>$source){
            $reports[]=['specialist'=>'curiosity','state'=>'ready','source_ref'=>$ref,'source_kind'=>'curiosity_finding',
                'summary'=>vp3_top_of_mind_text_v1($source['detail'],750)];
        }
    }
    if($includeBrainstorm){
        require_once __DIR__.'/agent-initiative-curiosity-analysis-v1.php';
        $coverage['curiosity']??='empty';
        try{$analysis=vp3_curiosity_analysis_report_v1($pdo,$user,$binding);}
        catch(Throwable $error){$analysis=null;$coverage['curiosity']='unavailable';}
        if($analysis!==null){
            $reports[]=$analysis['report'];
            $authority['curiosity_analysis']=array_intersect_key($analysis,array_flip(['run_id','key']));
            $authority['report_keys'][$analysis['key']]=$analysis['report'];
        }
        require_once __DIR__.'/agent-initiative-brainstorm-specialist-v1.php';
        $coverage['brainstorm']='empty';
        $privateOptions=[];
        try{
            $creative=vp3_brainstorm_report_v1($pdo,$user,$binding,privateOptions:$privateOptions);
            if($privateOptions)$authority['private_options']=$privateOptions;
        }catch(Throwable $error){$creative=null;$coverage['brainstorm']='unavailable';}
        if($creative!==null){
            $reports[]=$creative['report'];
            $authority['brainstorm']=array_intersect_key($creative,array_flip(['run_id','key']));
            $authority['report_keys'][$creative['key']]=$creative['report'];
        }
    }
    foreach($reports as $report){
        $id=$report['specialist']==='email'?'gmail':$report['specialist'];
        // Neither a bounded result window nor a mailbox total establishes full source coverage.
        if(($coverage[$id]??null)!=='unavailable')$coverage[$id]=in_array($id,['tasks','research','gmail'],true)?'limited':'complete';
    }
    if($journal&&$includeMail&&$includeBrainstorm){
        require_once __DIR__.'/agent-specialist-review-v2.php';
        require_once __DIR__.'/agent-specialist-creative-v5.php';
        $assets=vp3_creative_decisions_v5(vp3_creative_reports_v5($pdo,$user,$binding,$coverage));
        require_once __DIR__.'/agent-specialist-business-v5.php';
        $assets+=vp3_business_reports_v5($pdo,$user,$binding,$coverage);
        require_once __DIR__.'/agent-specialist-delivery-v5.php';
        $assets+=vp3_delivery_reports_v5($pdo,$user,$binding,$coverage);
        require_once __DIR__.'/agent-specialist-connected-v5.php';
        $assets+=vp3_connected_reports_v5($pdo,$user,$binding,$coverage);
        $authority['report_keys']+=$assets;
        $reports=array_merge($reports,array_values($assets));
    }
    $authority['coverage']=$coverage;
    return $reports;
}

/** Only the exact fresh, meaningful report can back an assessment with no dispatchable evidence. */
function vp3_initiative_specialist_report_only_v1(PDO $pdo,array $user,array $binding,string $reportKey,bool $includeMail=true): array
{
    $authority=[];
    vp3_initiative_specialist_reports_v1($pdo,$user,$binding,[],$authority,true,$includeMail,$includeMail);
    if(!isset($authority['report_keys'][$reportKey]))throw new Vp3InitiativeSourcesChangedV1('specialist_reports','superseded');
    return [$authority['report_keys'][$reportKey]];
}

/** Recheck a saved report's source/consent before an external inference, including a provider fallback. */
function vp3_initiative_specialist_reports_current_v1(PDO $pdo,array $user,array $binding,array $authority,
    ?Vp3Ob1PlanChangesV1 $changes=null): void
{
    if(!empty($authority['curiosity_reply_drafts'])){
        require_once __DIR__.'/agent-curiosity-gmail-draft-v1.php';
        if(vp3_curiosity_gmail_progress_v1($pdo,$user,$binding,array_keys($authority['curiosity_reply_drafts']))!==$authority['curiosity_reply_drafts'])throw new Vp3InitiativeSourcesChangedV1('curiosity_drafts','revised');
    }
    if($authority['gmail']!==null){
        $scope=vp3_initiative_specialist_gmail_scope_v1($pdo,$user,$binding);
        if($scope===null||!hash_equals($authority['gmail'],vp3_initiative_specialist_gmail_authority_v1($scope))){
            throw new Vp3InitiativeSourcesChangedV1('gmail','access');
        }
    }
    $sources=vp3_initiative_specialist_research_sources_v1($pdo,$user,$binding,array_keys($authority['research']),time());
    foreach($authority['research'] as $ref=>$revision){
        if(($sources[$ref]['revision']??null)!==$revision){
            if(!$changes||!isset($sources[$ref]))throw new Vp3InitiativeSourcesChangedV1('research','revised');
            $changes->report('research','revised',$ref);
        }
    }
    if(!empty($authority['brainstorm'])){
        require_once __DIR__.'/agent-initiative-brainstorm-specialist-v1.php';
        $current=vp3_brainstorm_report_v1($pdo,$user,$binding);
        if($current===null||array_intersect_key($current,array_flip(['run_id','key']))!==$authority['brainstorm']){
            if(!$changes||$current===null)throw new Vp3InitiativeSourcesChangedV1('brainstorm','superseded');
            $changes->report('brainstorm','superseded',(string)$authority['brainstorm']['run_id']);
        }
    }
    if(!empty($authority['curiosity_analysis'])){
        require_once __DIR__.'/agent-initiative-curiosity-analysis-v1.php';
        $current=vp3_curiosity_analysis_report_v1($pdo,$user,$binding);
        if($current===null||array_intersect_key($current,array_flip(['run_id','key']))!==$authority['curiosity_analysis']){
            if(!$changes||$current===null)throw new Vp3InitiativeSourcesChangedV1('curiosity_analysis','superseded');
            $changes->report('curiosity_analysis','superseded',(string)$authority['curiosity_analysis']['run_id']);
        }
    }
    if(!empty($authority['tasks'])){
        require_once __DIR__.'/agent-initiative-task-reports-v1.php';
        vp3_initiative_task_reports_current_v1($pdo,$user,$binding,$authority['tasks'],time());
    }
}
