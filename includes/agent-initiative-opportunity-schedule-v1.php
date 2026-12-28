<?php
declare(strict_types=1);

require_once __DIR__.'/agent-initiative-followthrough-v1.php';

const VP3_INITIATIVE_OPPORTUNITY_LANES_V1=['app_suggestions','research','missions','media_images','curiosity_analysis','brainstorm'];
const VP3_INITIATIVE_OPPORTUNITY_INTERVAL_V1=120;
const VP3_INITIATIVE_OPPORTUNITY_STATES_V1=['checking','queued','capacity','already_handled','no_opportunity','not_ready','blocked','failed','held_for_new_brief'];

/** Only fixed failure codes and bounded SQL metadata belong in a diagnostic checkpoint. */
function vp3_initiative_opportunity_failure_v1(mixed $value): ?array
{
    if(!is_array($value)||!in_array($value['phase']??null,['opportunity_check','source_check'],true)
        ||!in_array($value['code']??null,['storage_error','storage_schema','storage_contention','storage_duplicate','storage_collation',
            'invalid_internal_type','invalid_data','access_changed','state_changed','verification_unavailable','code_error','unconfirmed'],true))return null;
    $failure=['phase'=>$value['phase'],'code'=>$value['code']];
    $sqlState=$value['sqlstate']??null;
    $databaseCode=$value['database_code']??null;
    if(is_string($sqlState)&&preg_match('/\A[A-Z0-9]{5}\z/D',$sqlState))$failure['sqlstate']=$sqlState;
    if(is_int($databaseCode)&&$databaseCode>0&&$databaseCode<=65535)$failure['database_code']=$databaseCode;
    return $failure;
}

function vp3_initiative_opportunity_checkpoint_v1(array $user,array $policy): array
{
    $saved=agent_brain_v122_memory($user,'initiative_sweep','opportunity-scheduling')['metadata']??[];
    if(($saved['conversation_id']??null)!==$policy['conversation_id']
        ||($saved['revision']??null)!==$policy['revision'])return [];
    $lanes=[];
    foreach(VP3_INITIATIVE_OPPORTUNITY_LANES_V1 as $lane){
        $entry=$saved['lanes'][$lane]??null;
        if(!is_int($entry['checked_at']??null)||$entry['checked_at']<1||$entry['checked_at']>time()
            ||!in_array($entry['state']??null,VP3_INITIATIVE_OPPORTUNITY_STATES_V1,true))continue;
        $lanes[$lane]=['checked_at'=>$entry['checked_at'],'state'=>$entry['state']];
        // checked_at is the legacy reservation field and must remain readable during rollback.
        if(is_int($entry['verified_at']??null)&&$entry['verified_at']>0&&$entry['verified_at']<=time())
            $lanes[$lane]['verified_at']=$entry['verified_at'];
        if($entry['state']==='failed'&&($failure=vp3_initiative_opportunity_failure_v1($entry['failure']??null))!==null){
            $lanes[$lane]['failure']=$failure;
        }
    }
    return $lanes;
}

function vp3_initiative_opportunity_save_v1(array $user,array $policy,array $lanes): void
{
    if(agent_brain_v122_upsert_system_memory($user,'initiative_sweep','opportunity-scheduling','Initiative opportunity checks.',[
        'conversation_id'=>$policy['conversation_id'],'revision'=>$policy['revision'],'lanes'=>$lanes,
    ])<1)throw new RuntimeException('The opportunity check could not be recorded.',503);
}

/**
 * Check every due source in one visit. Claim each lane immediately before its
 * reader so that an interrupted check cannot use another source's turn. The
 * owner lock fences concurrent Chat and cron checks, never the full batch.
 */
function vp3_initiative_schedule_opportunities_v1(PDO $pdo,array $user,array $policy): void
{
    if($pdo->inTransaction()||($policy['enabled']??false)!==true)return;
    vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($policy),static function()use($pdo,$user,$policy):void{
        $now=time();
        $lanes=vp3_initiative_opportunity_checkpoint_v1($user,$policy);
        $due=[];
        foreach(VP3_INITIATIVE_OPPORTUNITY_LANES_V1 as $id){
            $checked=$lanes[$id]['checked_at']??0;
            if($now-$checked>=VP3_INITIATIVE_OPPORTUNITY_INTERVAL_V1)$due[$id]=$checked;
        }
        // Visit the oldest checks first in case this process runs out of time.
        asort($due,SORT_NUMERIC);
        foreach($due as $lane=>$checked){
            try{
                $claim=vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$lane):?int{
                    vp3_initiative_owner_lock_v1($pdo,$user);
                    $live=vp3_initiative_access_v1($pdo,$user,$policy);
                    $lanes=vp3_initiative_opportunity_checkpoint_v1($live,$policy);
                    $at=time();
                    if($at-($lanes[$lane]['checked_at']??0)<VP3_INITIATIVE_OPPORTUNITY_INTERVAL_V1)return null;
                    $lanes[$lane]=['checked_at'=>$at,'state'=>'checking']+array_intersect_key($lanes[$lane]??[],['verified_at'=>true]);
                    vp3_initiative_opportunity_save_v1($live,$policy,$lanes);
                    return $at;
                });
                if($claim!==null)vp3_initiative_check_opportunity_v9($pdo,$user,$policy,$lane,$claim);
            }catch(Throwable $error){
                if($pdo->inTransaction())throw $error;
                vp3_initiative_opportunity_trace_v1($user,$lane,$error);
            }
        }
    });
}

function vp3_initiative_check_opportunity_v9(PDO $pdo,array $user,array $policy,string $lane,int $now):void
{
    $failure=null;
    try{
        $laneFile=match($lane){
            'app_suggestions'=>'app-suggestions-schedule-v1.php',
            'research'=>'research-schedule-v1.php',
            'missions'=>'mission-schedule-v1.php',
            'media_images'=>'media-image-schedule-v1.php',
            'brainstorm'=>'brainstorm-specialist-v1.php',
            'curiosity_analysis'=>'curiosity-analysis-v1.php',
        };
        require_once __DIR__.'/agent-initiative-'.$laneFile;
        $state=match($lane){
            'app_suggestions'=>vp3_initiative_schedule_app_suggestions_v1($pdo,$user,$policy),
            'research'=>vp3_initiative_schedule_research_v1($pdo,$user,$policy),
            'missions'=>vp3_initiative_schedule_missions_v1($pdo,$user,$policy),
            'media_images'=>vp3_initiative_schedule_media_images_v1($pdo,$user,$policy),
            'brainstorm'=>vp3_brainstorm_schedule_v1($pdo,$user,$policy),
            'curiosity_analysis'=>vp3_curiosity_analysis_schedule_v1($pdo,$user,$policy),
        };
        if(!in_array($state,VP3_INITIATIVE_OPPORTUNITY_STATES_V1,true)||$state==='checking'){
            $state='failed';
            $failure=['phase'=>'opportunity_check','code'=>'invalid_data'];
        }elseif($state==='failed'){
            $failure=['phase'=>'source_check','code'=>'verification_unavailable'];
        }
    }catch(Throwable $error){
        $state='failed';
        $failure=vp3_initiative_opportunity_failure_v1(vp3_initiative_coordination_failure_v1($error,'opportunity_check'));
        vp3_initiative_opportunity_trace_v1($user,$lane,$error);
    }
    if($lane==='brainstorm'){
        try{
            require_once __DIR__.'/agent-opportunity-board.php';
            vp3_opportunity_announce($pdo,$user,$policy);
        }catch(Throwable $error){vp3_initiative_opportunity_trace_v1($user,$lane,$error);}
    }
    try{
        vp3_initiative_followthrough_transaction_v1($pdo,static function()use($pdo,$user,$policy,$lane,$now,$state,$failure):void{
            vp3_initiative_owner_lock_v1($pdo,$user);
            $live=vp3_initiative_access_v1($pdo,$user,$policy);
            $lanes=vp3_initiative_opportunity_checkpoint_v1($live,$policy);
            if(($lanes[$lane]['checked_at']??null)!==$now||$lanes[$lane]['state']!=='checking')return;
            if(in_array($state,['queued','already_handled','no_opportunity'],true))$lanes[$lane]['verified_at']=time();
            $lanes[$lane]['state']=$state;
            if($failure!==null)$lanes[$lane]['failure']=$failure;
            vp3_initiative_opportunity_save_v1($live,$policy,$lanes);
        });
    }catch(Throwable $error){
        vp3_initiative_opportunity_trace_v1($user,$lane,$error);
    }
}

function vp3_initiative_opportunity_trace_v1(array $user,?string $lane,Throwable $error): void
{
    if(function_exists('agent_runtime_v125_trace')){
        agent_runtime_v125_trace('initiative.opportunity_check_failed',[
            'user_id'=>(int)$user['id'],'lane'=>$lane,'error_class'=>get_class($error),
        ]);
    }
}

/** Bounded, read-only projection for DDD. A due time means eligible for a
 * check, never a claim that a process will be running at that instant. */
function vp3_discovery_timing_v9(array $user,array $policy,?array $scan=null,?array $lanes=null):array
{
    if(($policy['enabled']??false)!==true)return [];
    require_once __DIR__.'/agent-coordination-schedule-v1.php';
    require_once __DIR__.'/agent-initiative-office-entry-scan-v1.php';
    return vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($policy),static function()use($user,$policy,$scan,$lanes):array{
        $result=[];
        $scan??=vp3_coordination_scan_checkpoint_v1($user,$policy);
        $clockKeys=['worker_at','worker_due_at','chat_at','chat_due_at'];
        $clocks=array_intersect_key($scan??[],array_fill_keys($clockKeys,true));
        $checked=isset($scan['at'])?strtotime($scan['at']):false;
        foreach($scan['specialists']??[] as $id=>$row){
            $state=match(true){
                !empty($row['queued'])=>'queued',
                $row['coverage']==='unavailable'=>'failed',
                $row['coverage']==='unconfigured'=>'unconfigured',
                !empty($row['candidate_count'])=>'waiting',
                $row['coverage']==='limited'=>'limited',
                !empty($row['already_handled'])=>'already_handled',
                default=>'no_opportunity',
            };
            $summary=['state'=>$state]+$clocks+array_intersect_key($row,array_flip(['queued','chat_matches','candidate_count']));
            if($checked){
                $summary['checked_at']=$checked;
                $summary['due_at']=min($clocks['chat_due_at']??PHP_INT_MAX,$clocks['worker_due_at']??PHP_INT_MAX,$checked+30);
                if($row['coverage']==='ready')$summary['verified_at']=$checked;
            }
            $result[$id]=$summary;
        }
        $lanes??=vp3_initiative_opportunity_checkpoint_v1($user,$policy);
        foreach(['app_suggestions'=>'app-suggestions','research'=>'research','missions'=>'mission',
            'media_images'=>'image-generator','curiosity_analysis'=>'curiosity','brainstorm'=>'brainstorm'] as $lane=>$id){
            $check=$lanes[$lane]??null;
            if(!$check)continue;
            $result[$id]=['due_at'=>$check['checked_at']+VP3_INITIATIVE_OPPORTUNITY_INTERVAL_V1]+
                array_intersect_key($check,array_flip(['checked_at','verified_at','state']))+array_diff_key($result[$id]??[],['verified_at'=>true]);
        }
        $office=vp3_initiative_office_entry_scan_state_v1($user,$policy);
        foreach(['task','task-list','reminder'] as $kind){
            $row=$office['checks'][$kind]??null;
            if(!is_int($row['checked_at']??null)||$row['checked_at']<1||$row['checked_at']>time()
                ||!in_array($row['state']??null,VP3_INITIATIVE_OPPORTUNITY_STATES_V1,true))continue;
            $entry=['state'=>$row['state'],'checked_at'=>$row['checked_at'],'due_at'=>$row['checked_at']+30];
            if(is_int($row['verified_at']??null)&&$row['verified_at']>0&&$row['verified_at']<=$row['checked_at'])
                $entry['verified_at']=$row['verified_at'];
            $result['tasks']['office'][$kind]=$entry;
        }
        return $result;
    });
}
