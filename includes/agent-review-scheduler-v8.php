<?php
declare(strict_types=1);

/** Select only a change to an unassigned, near-term draft or a crossing
 * into the attention window. The owner selector never reads the brief.
 * Both uses share the same indexed predicate and integer server clock. */
function vp3_review_capture_clause_v8(PDO $pdo,int $now,array &$params,?int $owner=null,int $after=0):string
{
    if(!schema_metadata_column_exists($pdo,'vp3_production_tasks_v1','due_epoch')
        ||!schema_metadata_table_exists($pdo,'vp3_productions_v1')
        ||!schema_metadata_table_exists($pdo,'vp3_report_attention_v8'))return '';
    if($owner===null){
        $who='p.user_id';
        $stamp="COALESCE(CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(c.metadata_json)
            THEN c.metadata_json ELSE '{}' END,'$.capture_after_v8') AS SIGNED),0)";
    }else{
        $who=(string)$owner;
        $stamp=(string)$after;
    }
    // Include writes in the same second as a claim. A repeat inspection is
    // safe, whereas ignoring an edit during that second can miss a deadline.
    array_push($params,$now,$now+3600);
    return " OR ($stamp>=0 AND $stamp<$now AND EXISTS(
        SELECT 1 FROM vp3_production_tasks_v1 t INNER JOIN vp3_productions_v1 b
            ON b.owner_user_id=t.owner_user_id AND b.id=t.production_id AND b.state='active'
        WHERE t.owner_user_id=$who AND t.state='draft' AND t.agent_id=0 AND t.conversation_id=0
            AND t.due_epoch>? AND t.due_epoch<=?
            AND (t.updated_epoch>=$stamp OR t.due_epoch>=$stamp+3600)))";
}

function vp3_review_capture_wake_v8(PDO $pdo,array $live,array $policy,array $state,int $now):array
{
    // On the very first pass the locked reservation creates the role clocks.
    // An already urgent draft need not wait for the first idle interval.
    [$role,$after]=$state?vp3_review_capture_checkpoint_v8($state['specialists']):['',0];
    if($after<0||$after>=$now||($role!==''&&$state['specialists'][$role]['next_review_epoch']<=$now))return [];
    $args=[];
    $clause=vp3_review_capture_clause_v8($pdo,$now,$args,(int)$live['id'],$after);
    if($clause==='')return [];
    $query=$pdo->prepare("SELECT 1 WHERE 0".$clause);
    $query->execute($args);
    if(!$query->fetchColumn())return [];
    if($role==='')$role=!empty(vp3_specialist_runtime_access_v1($pdo,$live,'production',true)['allowed'])?'production':'video';
    if(empty(vp3_specialist_runtime_access_v1($pdo,$live,$role,true)['allowed']))return [];
    require_once __DIR__.'/agent-initiative-tools-v1.php';
    $scope=vp3_initiative_tools_scope_v1($pdo,$live,$policy);
    if($scope['agent_id']>0&&(!function_exists('user_data_policy_can_use_v236')
        ||!user_data_policy_can_use_v236($pdo,$scope['principal'],(int)$live['id'],'knowledge','productions',false)))return [];
    return [$role,$after];
}

/**
 * One bounded reservation per owner/agent per round. Never hold leases on
 * a later batch while earlier sources run. The worker's job budget and OB1
 * claim are independent of these read-only inspections.
 */
function vp3_review_rounds_v8(PDO $pdo,array $targets,bool $worker=false):array
{
    $service=['failed'=>0,'attempted'=>0,'verified'=>0];
    if($pdo->inTransaction())throw new LogicException('Review cannot run inside a transaction.');
    $seen=[];
    $size=count(vp3_specialist_catalog_v1());
    for($offset=0;$targets&&$offset<$size;$offset+=VP3_REVIEW_BATCH_V2){
        foreach($targets as $key=>$target){
            $user=$target['user'];
            $agent=$target['agent'];
            $coordinate=$offset===0&&!empty($target['coordinate']);
            $omit=$seen[$key]??[];
            $batch=static function()use($pdo,$user,$agent,$coordinate,$omit,$worker,&$service):array{
                $policy=vp3_initiative_policy_v1($user);
                if(empty($policy['enabled'])||vp3_initiative_binding_agent_v1($policy)!==$agent)return [];
                $live=vp3_initiative_access_v1($pdo,$user,$policy);
                $now=time();
                $state=vp3_specialist_cycle_read_v1($pdo,(int)$live['id'],$agent);
                $capture=$omit?[]:vp3_review_capture_wake_v8($pdo,$live,$policy,$state,$now);
                $claims=($capture||!$state||$state['next_review_epoch']<=$now)
                    ?vp3_review_reserve_v2($pdo,$live,$policy,$omit,$capture,$worker&&!$state):[];
                $service['attempted']+=count($claims);
                // Only the planner may coordinate. Reuse observations from
                // this reservation, never a prior batch or a different owner.
                $observations=[];$coordinationFault=null;
                if($coordinate){
                    // Even without due inspections, this is the worker clock.
                    // The commitment reader checks its own schema before use.
                    if(!vp3_initiative_schedule_coordination_v1($pdo,$live,$policy,failure:$failure,observations:$observations)){
                        $observations=[];
                        $coordinationFault=vp3_specialist_fault_public_v1(['stage'=>'coordination']+($failure??[]));
                    }
                }
                if($claims){
                    $accepted=vp3_review_discover_v2($pdo,$live,$policy,$claims,$observations??[],$coordinationFault);
                    $service['verified']+=count(array_filter($accepted,static fn($c)=>$c==='ready'));
                }
                return array_keys($claims);
            };
            try{
                $roles=vp3_initiative_in_scope_v1($user,$agent,
                    static fn()=>schema_metadata_review_v1($pdo,$batch));
                $seen[$key]=array_merge($omit,$roles);
                if(count($roles)<VP3_REVIEW_BATCH_V2)unset($targets[$key]);
            }catch(Throwable $e){
                if($pdo->inTransaction())throw $e;
                $service['failed']++;
                unset($targets[$key]);
                if(function_exists('agent_runtime_v125_trace'))agent_runtime_v125_trace('initiative.review_failed',
                    ['user_id'=>(int)$user['id'],'error_class'=>get_class($e)]);
            }
        }
    }
    return $service;
}
