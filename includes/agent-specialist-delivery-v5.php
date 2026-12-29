<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-evidence-v5.php';

const VP3_DELIVERY_ROLES_V5=['github','development','annotation','mission'];

function vp3_delivery_discovery_v5(PDO $db,array $user,array $binding,string $role,array $claim,?array $catalog=null):array
{
    // GitHub's catalog also carries manual reads and repairs. The annotation
    // reader already covers all three sources, including the workspace's first page.
    return vp3_evidence_discovery_v5($db,$user,$binding,$role,$claim,'vp3_delivery_page_v5',$role==='github',$catalog);
}

function vp3_delivery_reports_v5(PDO $db,array $user,array $binding,array &$coverage):array
{
    return vp3_evidence_reports_v5($db,$user,$binding,$coverage,[...VP3_DELIVERY_ROLES_V5,'coding'],'vp3_delivery_page_v5');
}

function vp3_delivery_page_v5(PDO $db,array $user,array $binding,string $role,int $offset,array $stamp):array
{
    return vp3_evidence_private_page_v5($db,$user,$binding,$role,$offset,$stamp,
        static fn(array $scope)=>match($role){
            'github'=>vp3_delivery_github_v5($db,$scope,$offset),
            'coding'=>vp3_delivery_repair_page_v12($db,$scope,$offset),
            'development'=>vp3_delivery_development_v5($db,$scope,$offset),
            'annotation'=>vp3_delivery_annotation_v5($db,$scope,$offset),
            'mission'=>vp3_delivery_mission_v5($db,$scope,$offset),
        });
}

/** Fixed observations and evidence identity only. Never include titles, notes, logs, output or credentials. */
function vp3_delivery_report_v5(string $role,string $kind,array $identity,array $proof,array $facts):array
{
    $report=['specialist'=>$role,'state'=>'ready','delivery_review'=>true,'source_kind'=>$kind,
        'case_ref'=>vp3_role_hash_v3([$role,$identity]),'source_revision'=>vp3_role_hash_v3($proof)]+$facts;
    return [vp3_role_hash_v3($report)=>$report];
}

function vp3_delivery_sha_v5(mixed $value):bool
{
    return is_string($value)&&preg_match('/\A[0-9a-f]{40}\z/D',$value)===1;
}

// Compare the exact recorded attempt. No log, name or job URL enters a report.
function vp3_delivery_jobs_v13(array $jobs):?string
{
    if(!$jobs||count($jobs)>4)return null;
    $items=[];
    foreach($jobs as $job){
        foreach(['run_id','attempt','job_id'] as $key)if(!is_int($job[$key]??null)||$job[$key]<1)return null;
        $items[]=vp3_role_hash_v3([$job['run_id'],$job['attempt'],$job['job_id']]);
    }
    if(count(array_unique($items))!==count($items))return null;
    sort($items);
    return vp3_role_hash_v3($items);
}

/** An assigned repair is proof of its pinned input, never of reproduction,
 * a passing test or permission to publish. Match the Coding canvas page size.
 * Only read the existing queue and the private watch grants, never GitHub.
 */
function vp3_delivery_repair_page_v12(PDO $db,array $scope,int $offset):array
{
    if(!schema_metadata_table_exists($db,'agent_github_repairs_v1'))return ['unconfigured',[],0,[],false];
    require_once __DIR__.'/agent-github-repairs-v1.php';
    $owner=(int)$scope['user']['id'];
    if(!vp3_dev_is_admin_v1($scope['user'])||!vp3_github_repairs_ready_v1($db)||!vp3_dev_schema_ready_v1($db))
        return ['unconfigured',[],0,[],false];
    $control=vp3_dev_control_v1($db,$owner);
    if($control['mode']!=='code_stage')return ['unconfigured',[],0,[],false];
    $q=$db->prepare("SELECT r.id,r.watch_id,r.watch_revision,r.grant_stamp,r.head_sha,r.base_sha,r.revision,r.state,r.evidence_revision,r.evidence_enc,
        r.owner_user_id,r.agent_id,r.conversation_id,d.status
        FROM agent_github_repairs_v1 r JOIN agent_development_revisions_v1 d
        ON d.id=r.id AND d.owner_user_id=r.owner_user_id AND d.conversation_id=r.conversation_id AND d.base_sha=r.head_sha
        WHERE r.owner_user_id=? AND r.agent_id=? AND r.conversation_id=? AND d.epoch=? AND d.mode='code_stage'
        AND r.state IN ('queued','investigating','working','testing','awaiting_approval','approved','failed')
        AND d.status IN ('queued','building','staged','approved','failed')
        ORDER BY r.created_epoch DESC,r.id LIMIT 13 OFFSET ".max(0,$offset));
    $q->execute([$owner,$scope['agent_id'],$scope['conversation_id'],$control['epoch']]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$rows&&!$offset)return ['unconfigured',[],0,[],false];
    $reports=[];$limited=false;
    foreach(array_slice($rows,0,12) as $row){
        try{
            $watch=vp3_github_repair_authority_v1($db,$row)['watch'];
            if($watch['status']!=='active'||$watch['revision']!==$row['watch_revision']
                ||!vp3_delivery_sha_v5($row['head_sha'])||!vp3_delivery_sha_v5($row['base_sha'])){$limited=true;continue;}
            vp3_specialist_native_job_v1($db,['id'=>$owner],'coding',false,'development','github-repair:'.$row['id'])->assertCurrent();
            vp3_specialist_native_job_v1($db,$scope['user'],'development',false,'development',$row['id'])->assertCurrent();
            try{$pin=vp3_github_repair_decode_v1($row);}
            catch(JsonException|DomainException|RuntimeException){$limited=true;continue;}
            if(($pin['head_sha']??null)!==$row['head_sha']||($pin['base_sha']??null)!==$row['base_sha']
                ||($pin['repository_id']??null)!==(int)$watch['repository_id']||($pin['pr_number']??null)!==(int)$watch['number']){
                $limited=true;continue;
            }
            unset($row['evidence_enc']);
            $reports+=vp3_delivery_report_v5('coding','pinned_repair',[$owner,$row['id']],[$control,$row],[
                'repository'=>vp3_role_hash_v3([$owner,(int)$watch['repository_id']]),'pull_request'=>(int)$watch['number'],
                'pinned_revision'=>$row['head_sha'],'base'=>$row['base_sha'],'observed'=>'assignment_pinned',
                'job'=>vp3_delivery_jobs_v13($pin['failed_jobs']??[]),
                'next_check'=>'compare_watch_before_reproducing_failure']);
        }catch(PDOException $error){throw $error;}
        catch(DomainException|RuntimeException $error){$limited=true;}
    }
    if(vp3_dev_control_v1($db,$owner)!==$control)return ['unavailable',[],0,[],false];
    return vp3_evidence_page_result_v5($reports,$offset,count($rows)>12?$offset+12:0,$limited);
}

/** Match the worker's exact current observation. Do not poll GitHub from a review. */
function vp3_delivery_github_v5(PDO $db,array $scope,int $offset):array
{
    require_once __DIR__.'/agent-github-watches-v1.php';
    $user=$scope['user'];$owner=(int)$user['id'];
    if(!vp3_github_watches_ready_v1($db))return ['unconfigured',[],0,[]];
    try{$grant=vp3_github_grant_v1($db,$user);}
    catch(Vp3DevelopmentGitHubErrorV1 $e){
        return [in_array($e->getCode(),[403,409],true)?'unconfigured':'unavailable',[],0,[]];
    }
    if(empty($grant['policy']['agent_read'])||empty($grant['policy']['updates']))return ['unconfigured',[],0,[]];
    [$rows,$next]=vp3_evidence_rows_v5($db,"SELECT * FROM agent_github_watches_v1
        WHERE owner_user_id=? AND status='active' ORDER BY id",[$owner],$offset);
    $reports=[];$limited=false;$now=time();
    $mayInspect=$rows&&vp3_github_investigation_allowed_v1($db,$grant);
    foreach($rows as $row){
        if(!vp3_github_watch_current_v1($row,$grant)){$limited=true;continue;}
        $repo=(int)$row['repository_id'];$number=(int)$row['number'];
        $identity=[$owner,$row['id'],$row['revision'],$grant['stamp'],$repo,$number];
        $checked=(int)$row['last_success_epoch'];
        if(!$checked||$checked<$now-300||$checked>$now||$row['reason']!==''||(int)$row['retry_until']>$now){
            $limited=true;
            $observed=match(true){
                (int)$row['lease_until']>$now=>'worker_busy',
                (int)$row['retry_until']>$now=>'watch_deferred',
                !$checked=>'awaiting_first_observation',
                default=>'snapshot_unavailable',
            };
            $reports+=vp3_delivery_report_v5('github','watch_health',$identity,[$observed,$checked],
                ['observed'=>$observed,'next_check'=>'obtain_current_watch_evidence']);
            continue;
        }
        $saved=vp3_github_setting_v1($db,vp3_github_cache_key_v1($owner,$repo,$number));
        $record=$saved['record']??[];
        if(($saved['stamp']??null)!==$grant['stamp']||($record['number']??null)!==$number
            ||($record['repository']??null)!==vp3_github_watch_repository_v1($grant,$repo)['full_name']
            ||!vp3_delivery_sha_v5($record['head']??null)||!vp3_delivery_sha_v5($record['base_sha']??null)
            ||($record['observed_epoch']??0)<$now-300||$record['observed_epoch']>$now){
            $limited=true;continue;
        }
        unset($record['observed_at'],$record['observed_epoch']);
        if(!hash_equals($row['evidence_revision'],hash('sha256',json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)))){
            $limited=true;continue;
        }
        $state=$record['state'];
        if(!in_array($state,['failure','conflict','changes_requested','draft','queued','running','unverified','passed','merged','closed'],true)){
            $limited=true;continue;
        }
        $memory=$saved['comparison']??[];
        if(($memory['scope']??null)!==vp3_role_hash_v3([$row['id'],$row['revision'],$grant['stamp']]))$memory=[];
        $relation=match(true){
            $state==='failure'=>'failure_observed',
            empty($memory['failure'])=>'no_comparison',
            empty($memory['same_revision'])=>'different_revision_unresolved',
            !empty($memory['rechecked'])=>'same_checks_passed',
            default=>'same_revision_unresolved',
        };
        $stalled=in_array($state,['queued','running'],true)&&isset($memory['since'])&&$memory['since']<=$now-900;
        $investigation=$mayInspect?vp3_github_investigation_previous_v1($row,$record):null;
        $job=vp3_delivery_jobs_v13($investigation['jobs']??[]);
        $reports+=vp3_delivery_report_v5('github','watched_pull_request',[...$identity,$record['head'],$record['base_sha']],
            [$row['evidence_revision'],$memory['failure']??null,$job],
            ['observed'=>$state,'head'=>$record['head'],'base'=>$record['base_sha'],'pull_request'=>$number,'job'=>$job,
             'repository'=>vp3_role_hash_v3([$owner,$repo]),'failed_checks'=>(int)$record['counts']['failure'],'pending_checks'=>$record['counts']['running']+$record['counts']['queued'],
             'comparison'=>$relation,'unchanged_pending_15m'=>$stalled,
             'original_head'=>vp3_delivery_sha_v5($memory['failure']['head']??null)?$memory['failure']['head']:null,
             'original_base'=>vp3_delivery_sha_v5($memory['failure']['base']??null)?$memory['failure']['base']:null,
             'next_check'=>match(true){
                 $stalled=>'inspect_pending_jobs',
                 str_ends_with($relation,'unresolved')=>'recheck_original_revision_and_jobs',
                 $state==='failure'=>'reproduce_on_tested_revision',
                 default=>'verify_required_checks_and_review',
             }]);
    }
    if(vp3_github_grant_v1($db,$user)['stamp']!==$grant['stamp'])return ['unavailable',[],0,[]];
    return vp3_evidence_page_result_v5($reports,$offset,$next,$limited);
}

/** One case per exact request, control epoch and base. Earlier attempts never supersede the latest. */
function vp3_delivery_development_v5(PDO $db,array $scope,int $offset):array
{
    require_once __DIR__.'/agent-development-v1.php';
    if(!vp3_dev_schema_ready_v1($db))return ['unconfigured',[],0,[]];
    $user=$scope['user'];$owner=vp3_dev_require_admin_v1($user);
    $control=vp3_dev_control_v1($db,$owner);
    if(!in_array($control['mode'],['outline','code_stage'],true))return ['unconfigured',[],0,[]];
    $args=[$owner,$scope['conversation_id'],$control['mode'],$control['epoch']];
    $where='owner_user_id=? AND conversation_id=? AND mode=? AND epoch=?';
    [$rows,$next]=vp3_evidence_rows_v5($db,"SELECT id,base_sha,request_text FROM agent_development_revisions_v1
        WHERE $where ORDER BY created_at DESC,id DESC",$args,$offset);
    $history=$db->prepare("SELECT * FROM agent_development_revisions_v1
        WHERE $where AND base_sha=? AND request_text=? ORDER BY created_at DESC,id DESC LIMIT 5");
    $reports=[];$limited=false;$timings=[];
    $configuredBase=vp3_dev_base_sha_v1();
    if(!$offset&&getenv('VP3_PROCESS_DEBUG')!=='off'&&has_permission('admin.access',$user,true)){
        require_once __DIR__.'/cloud-process-debug-v1.php';
        $timings=vp3_delivery_timings_v5(Vp3CloudProcessV1::recent(pageTimingsOnly:true));
    }
    foreach($rows as $row){
        $history->execute([...$args,$row['base_sha'],$row['request_text']]);
        $attempts=$history->fetchAll(PDO::FETCH_ASSOC);
        if(($attempts[0]['id']??null)!==$row['id'])continue;
        $proof=[];$faults=0;
        foreach($attempts as $attempt){
            if($attempt['request_text']!==$row['request_text'])continue;
            try{
                vp3_specialist_native_job_v1($db,$user,'development',false,'development',$attempt['id'])->assertCurrent();
                $repair=vp3_dev_repair_row_v1($db,$owner,$attempt['id']);
                if($repair&&((int)$repair['agent_id']!==$scope['agent_id']||(int)$repair['conversation_id']!==$scope['conversation_id']
                    ||vp3_dev_expected_base_v1($db,$owner,$attempt['id'])!==$row['base_sha']))break;
            }catch(PDOException $e){throw $e;}
            catch(DomainException|RuntimeException $e){$limited=true;break;}
            $view=vp3_dev_public_v1($attempt);
            $proof[]=[$attempt['id'],$view['status'],$attempt['result_json'],$repair['revision']??null];
            if($view['status']==='failed')$faults++;
        }
        if(!$proof)continue;
        $current=vp3_dev_public_v1($attempts[0]);
        $state=$current['status'];
        if(!in_array($state,['queued','building','outlining','proposed','staged','approved','publishing','uncertain','published','failed'],true))continue;
        $base=vp3_delivery_sha_v5($row['base_sha'])?$row['base_sha']:null;
        $baseStatus=match(true){
            !$base||$configuredBase==='' =>'unknown',
            $base===$configuredBase=>'configured_base',
            default=>'different_base',
        };
        $stage=in_array($state,['staged','approved'],true);
        $currentStage=$stage&&vp3_dev_stage_current_v1($current)&&preg_match('/\A[a-f0-9]{64}\z/D',$current['artifact_sha']);
        $outcome=match(true){
            $stage&&!$currentStage=>'stage_needs_revalidation',
            $state==='failed'&&$faults>1=>'repeated_failure',
            default=>$state,
        };
        $reports+=vp3_delivery_report_v5('development','private_revision',[...$args,$base,$row['request_text']],
            [$control,$configuredBase,$proof,$outcome],['observed'=>$outcome,'base'=>$base,'base_comparison'=>$baseStatus,
                'failed_attempts_in_last_five'=>$faults,
                'head'=>vp3_delivery_sha_v5($current['head_sha'])?$current['head_sha']:null,
                'impact'=>$faults?'attempts_interrupted':'review_pending','permission'=>'administrator_review_only',
                'next_check'=>match($outcome){
                    'repeated_failure','failed'=>'reproduce_same_case_in_isolation',
                    'uncertain','publishing','published'=>'verify_publication_receipt_and_deployment_separately',
                    'staged','approved'=>'compare_tested_preview_with_approved_artifact',
                    'stage_needs_revalidation'=>'verify_base_and_preview_before_approval',
                    default=>'await_verified_revision',
                }]);
    }
    if(!vp3_dev_is_admin_v1($user)||vp3_dev_control_v1($db,$owner)!==$control
        ||($timings&&!has_permission('admin.access',$user,true)))return ['unavailable',[],0,[]];
    return vp3_evidence_page_result_v5($timings+$reports,$offset,$next,$limited);
}

/** Page each source separately so a busy mailbox cannot crowd out private notes. */
function vp3_delivery_annotation_v5(PDO $db,array $scope,int $offset):array
{
    require_once __DIR__.'/agent-annotation-workspace-v1.php';
    $scope=vp3_annotation_scope_v1($db,$scope);
    $reports=[];$limited=false;$next=0;$configured=false;
    foreach(vp3_annotation_sources_v1($scope) as $kind=>[$table,$sql,$where,$time,$id,$unit,$args]){
        if(!table_exists($table)||($kind==='note'&&!table_exists('browser_shares_v2010')))continue;
        $configured=true;
        [$rows,$after]=vp3_evidence_rows_v5($db,"$sql WHERE $where ORDER BY $time DESC,$id DESC",$args,$offset);
        $next=max($next,$after);
        foreach($rows as $row){
            $at=$kind==='note'?(int)strtotime($row['created_at'].' UTC')*1000000:(int)$row['created_epoch']*$unit;
            try{
                $item=vp3_annotation_item_v1($db,$scope,compact('kind','row','at'));
            }catch(PDOException $e){throw $e;}
            catch(RuntimeException $e){
                if(!in_array($e->getCode(),[401,403,404,409],true))throw $e;
                $item=null;
            }catch(DomainException|InvalidArgumentException|JsonException){$item=null;}
            if(!$item){$limited=true;continue;}
            $a=$item['annotation'];
            $state=$a['state'];
            if(!in_array($state,['ready','saved','failed'],true)){$limited=true;continue;}
            $question=str_contains($a['note'],'?')||str_contains($a['note'],'？');
            $observed=match(true){
                $state==='failed'=>'reading_failed',
                trim($a['selected_text'])==='' =>'missing_region',
                $question=>'question_in_note',
                $a['manual']=>'owner_note',
                $a['quotes']!==[]=>'quotation_matches_capture',
                default=>'interpretation_without_matching_quote',
            };
            $selection=[];
            if($kind!=='email'&&$state!=='failed'){
                require_once __DIR__.'/agent-review-peers-v8.php';
                $key=vp3_peer_excerpt_key_v12($a['source_url'],$a['selected_text']);
                if($key!==null)$selection=['selection_key'=>$key,'captured_epoch'=>intdiv($at,1000000)];
            }
            // Bind the complete saved region, including text beyond the presentation limit.
            $version=hash('sha256',serialize($row));
            $reports+=vp3_delivery_report_v5('annotation','saved_'.$kind,[$args,$item['id']],[$version,$item['title'],
                $a['selected_text'],$a['note'],$a['quotes'],$item['detail']],
                $selection+['observed'=>$observed,'matching_quotes'=>count($a['quotes']),'independently_verified'=>false,
                 'next_check'=>match($observed){
                     'missing_region','reading_failed'=>'recover_source_before_interpretation',
                     'question_in_note','interpretation_without_matching_quote'=>'request_independent_research',
                     default=>'compare_saved_region_with_current_source',
                 }]);
        }
    }
    vp3_annotation_scope_v1($db,$scope);
    return $configured?vp3_evidence_page_result_v5($reports,$offset,$next,$limited):['unconfigured',[],0,[]];
}

/** One stalled assignment cannot hide another Mission. The Cloud ledger remains the only executor. */
function vp3_delivery_mission_v5(PDO $db,array $scope,int $offset):array
{
    if(!schema_metadata_table_exists($db,'agent_cloud_missions_v1'))return ['unconfigured',[],0,[]];
    require_once __DIR__.'/initiative-work-mission-v1.php';
    $owner=(int)$scope['user']['id'];
    $user=initiative_work_mission_user_v1($owner,$scope);
    [$missions,$next]=vp3_evidence_rows_v5($db,"SELECT * FROM agent_cloud_missions_v1
        WHERE owner_user_id=? AND agent_id=? ORDER BY created_at DESC,mission_id DESC",[$owner,$scope['agent_id']],$offset);
    $reports=[];$limited=false;
    foreach($missions as $mission){
        try{
            $config=json_decode($mission['config_json'],true,16,JSON_THROW_ON_ERROR);
            if(($config['thread_id']??null)!==$scope['conversation_id'])continue;
            $run=cloud_mission_run_v1($db,$user,$mission);
            if(($scope['agent_id']===0?$run['agent_id']!==null:(int)$run['agent_id']!==$scope['agent_id'])
                ||$run['status']==='cancelled')continue;
            $draft=$run['status']==='approval_pending';
            $complete=$run['status']==='completed';
            cloud_mission_authority_v1($db,$user,$mission,!$draft&&!$complete);
            if($draft||$complete)cloud_mission_web_check_catalog_v1($db,$user,$config);
            $actions=agent_workflow_actions_v1400($db,$owner,(int)$run['id']);
            $tasks=array_column($config['assignments']??[],'task_id');
            if(!$actions||count($actions)>8||count($actions)!==count($tasks)||count(array_unique($tasks))!==count($tasks)){
                $limited=true;continue;
            }
            $proof=[$mission['revision'],$config,$run['id'],$run['status'],$run['goal'],$run['approval_status']];
            $verified=0;$waiting=null;$gap=false;$assigned=array_fill_keys($tasks,true);
            foreach($actions as $i=>$action){
                if(!isset($assigned[$action['action_key']])||$action['execution_target']!=='cloud'
                    ||(int)$action['sequence_no']!==$i+1)throw new DomainException('Mission assignment changed.',409);
                unset($assigned[$action['action_key']]);
                $proof[]=[$action['id'],$action['action_key'],$action['status'],(int)$action['attempt_count']];
                if($action['status']!=='completed'){
                    $waiting??=$action;
                    continue;
                }
                if($waiting!==null)throw new DomainException('Mission prerequisite is missing.',409);
                try{
                    [$step]=initiative_work_mission_step_v1($db,$user,$mission,$action);
                    $output=json_decode($action['result_json'],true,24,JSON_THROW_ON_ERROR);
                    if(!is_string($output['mission_output']??null)||trim($output['mission_output'])==='')$gap=true;
                }catch(DomainException $e){$gap=true;}
                if($gap)break;
                $proof[]=$step;
                $verified++;
            }
            $lease=($run['status']==='executing'&&($waiting['status']??null)==='executing'&&!empty($run['lease_expires_at'])
                &&strtotime($run['lease_expires_at'].' UTC')>time()&&!empty($run['lease_owner'])&&!empty($run['lease_token'])
                &&(int)$run['current_action_id']===(int)($waiting['id']??0));
            $gap=$gap||($complete&&$verified!==count($actions));
            $limited=$limited||$gap;
            $state=match(true){
                $gap=>'evidence_gap',
                $complete=>'steps_receipted',
                $draft||$run['status']==='paused'=>'awaiting_review',
                $run['status']==='failed'||($waiting['status']??null)==='failed'=>'step_failed',
                $lease=>'worker_busy',
                $run['status']==='executing'=>'lease_needs_recovery',
                !$waiting=>'awaiting_final_receipt',
                default=>'next_step_pending',
            };
            $reports+=vp3_delivery_report_v5('mission','cloud_mission',[$owner,$scope['agent_id'],$scope['conversation_id'],
                $mission['mission_id']],$proof,['observed'=>$state,'verified_steps'=>$verified,'total_steps'=>count($actions),
                    'next_step'=>$verified<count($actions)?$verified+1:null,
                    // An Initiative proposal already has a durable approval route.
                    // Never convert it into a second independent owner question.
                    ...($draft&&str_starts_with((string)($mission['request_id']??''),'initiative-')?['proposal_route'=>true]:[]),
                    'next_check'=>match($state){
                        'steps_receipted'=>'compare_saved_results_with_objective',
                        'evidence_gap'=>'reconcile_exact_step_and_single_receipt',
                        'awaiting_review'=>'obtain_assignment_review',
                        'worker_busy'=>'inspect_independent_work_while_waiting',
                        'step_failed','lease_needs_recovery'=>'check_recovery_before_retry_and_review_independent_work',
                        default=>'wait_for_cloud_ledger',
                    }]);
        }catch(PDOException $e){throw $e;}
        catch(DomainException|InvalidArgumentException|JsonException $e){$limited=true;}
        catch(RuntimeException $e){
            if(!in_array($e->getCode(),[401,403,404,409],true))throw $e;
            $limited=true;
        }
    }
    return vp3_evidence_page_result_v5($reports,$offset,$next,$limited);
}

/**
 * The Cloud process log cannot identify an owner, installed commit or browser queue.
 * Keep one bounded diagnosis per page and require a fresh measurement to verify a fix.
 */
function vp3_delivery_timings_v5(array $records):array
{
    $pages=[];
    foreach($records as $record){
        $page=match($record['route']){'chat.php'=>'chat','upgrade.php'=>'upgrade',default=>null};
        if(!$page||$record['method']!=='GET'||$record['ms']<2000||!preg_match('/\A[a-f0-9]{16}\z/D',$record['trace']))continue;
        $pages[$page][$record['trace']]=$record;
    }
    $reports=[];
    foreach($pages as $page=>$observations){
        $sample=reset($observations);
        foreach($observations as $candidate)if($candidate['ms']>$sample['ms'])$sample=$candidate;
        $peak=$sample['ms'];
        $session=$sample['session'];$startup=$sample['setup'];
        $valid=is_int($session)&&is_int($startup)&&$session>=0&&$session<=$startup&&$startup>0&&$startup<=$peak;
        $parts=$valid?['to_session_ms'=>$session,'after_session_to_startup_ms'=>$startup-$session,
            'after_startup_ms'=>$peak-$startup]:[];
        $reports+=vp3_delivery_report_v5('development','page_timing',[$page],
            [$sample['trace'],$sample['at'],$peak,$parts],['observed'=>'measured_server_delay','page'=>$page,
                'peak_ms'=>$peak,'phases'=>$parts,'repeated'=>count($observations)>1,
                'queue_ms'=>null,'deployed_revision'=>null,'next_check'=>'compare_fresh_navigation_with_deployed_revision']);
    }
    return $reports;
}

/** A review cannot satisfy a deployment gate, even when every local check passed. */
function vp3_delivery_verification_v5(array $reports):array
{
    $observed=[];$open=[];
    foreach($reports as $report){
        if(empty($report['delivery_review']))continue;
        $observed[]=$report['observed'];
        $open[]=$report['next_check'];
        if($report['source_kind']==='page_timing')$open[]='measure_browser_queue_separately';
        if($report['source_kind']==='watched_pull_request'&&str_ends_with($report['comparison'],'unresolved'))
            $open[]='verify_original_head_base_and_jobs';
        if($report['specialist']==='annotation')$open[]='verify_current_capture_and_permissions';
    }
    return ['observed'=>array_values(array_unique($observed)),'open_verification'=>array_values(array_unique($open)),
        'deployed_outcome'=>'unverified','release_authorized'=>false];
}
