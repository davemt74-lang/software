<?php
declare(strict_types=1);

/**
 * One bounded reservation per owner/agent per round. Never hold leases on
 * a later batch while earlier sources run. The worker's job budget and OB1
 * claim are independent of these read-only inspections.
 */
function vp3_review_rounds_v8(PDO $pdo,array $targets):array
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
            $batch=static function()use($pdo,$user,$agent,$coordinate,$omit,&$service):array{
                $policy=vp3_initiative_policy_v1($user);
                if(empty($policy['enabled'])||vp3_initiative_binding_agent_v1($policy)!==$agent)return [];
                $live=vp3_initiative_access_v1($pdo,$user,$policy);
                $claims=vp3_specialist_cycle_due_v1($pdo,$live,$agent,time())
                    ?vp3_review_reserve_v2($pdo,$live,$policy,$omit):[];
                $service['attempted']+=count($claims);
                // Only the planner may coordinate. Reuse observations from
                // this reservation, never a prior batch or a different owner.
                $observations=[];
                if($coordinate){
                    if(!$claims&&!vp3_role_ready_v3($pdo))$observations=null;
                    if(!vp3_initiative_schedule_coordination_v1($pdo,$live,$policy,observations:$observations))
                        $observations=[];
                }
                if($claims){
                    $accepted=vp3_review_discover_v2($pdo,$live,$policy,$claims,$observations??[]);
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
