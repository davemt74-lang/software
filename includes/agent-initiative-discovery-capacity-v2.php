<?php
declare(strict_types=1);

const VP3_DISCOVERY_PENDING_LIMIT_V2=2;

/**
 * One new assignment per lane or office kind per visit. Leave room for a second independent subject
 * when the first is waiting on a worker or retry. Office checks three independent
 * kinds of work. Neither a paused subject nor a manual Mission consumes a slot.
 * Callers must repeat this read under the owner lock before admitting work.
 */
function vp3_discovery_capacity_v2(PDO $pdo,int $owner,array $binding,string $lane): array
{
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    $scope=vp3_initiative_queue_scope_sql_v1($pdo);
    $params=[$owner,(string)vp3_initiative_binding_agent_v1($binding),(string)$binding['conversation_id'],$binding['revision']];
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $json=static function(string $path)use($sqlite):string{
        $value="JSON_EXTRACT(CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END,'$path')";
        return $sqlite?$value:"JSON_UNQUOTE($value)";
    };
    $office=$lane==='office_entry';
    if($office){
        $filter="r.source_key LIKE 'office-entry:%' AND r.capability_key='initiative.prepare'";
    }else{
        $filter=$json('$.opportunity_lane').'=?';
        $params[]=$lane;
        if($lane==='missions'){
            // A shared assessment can also have admitted this exact subject.
            $filter="($filter OR ".$json('$.tool')."='missions.prepare' OR ".$json('$.primary')." LIKE 'mission:%')";
        }
    }
    if(!$office&&$lane!=='app_suggestions')$filter.=" AND r.capability_key='initiative.prepare'";
    $q=$pdo->prepare("SELECT r.goal,r.status FROM agent_workflow_runs r
        WHERE $scope AND r.status IN ('approved','queued','executing','paused') AND $filter");
    $q->execute($params);
    $active=0;$kinds=['task'=>0,'task-list'=>0,'reminder'=>0];$subjects=[];$paused=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $goal=json_decode((string)$row['goal'],true);
        if(($goal['binding']??null)!==$binding)continue;
        $ref=$goal['primary']??null;
        $scheduled=($goal['opportunity_lane']??null)===$lane;
        if($office){
            if(($goal['office_entry']??null)!==true||!is_string($ref))continue;
            $kind=explode(':',$ref,2)[0];
            if(!isset($kinds[$kind]))continue;
        }elseif($lane==='missions'){
            if(isset($goal['followthrough'])||isset($goal['followup']))continue;
            if(!$scheduled&&($goal['tool']??null)!=='missions.prepare'
                &&(!is_string($ref)||!str_starts_with($ref,'mission:')||($goal['report']??null)!==true))continue;
        }elseif(!$scheduled)continue;
        $held=$row['status']==='paused';
        if(!$held){
            if($office)$kinds[$kind]++;
            if($office||$scheduled)$active++;
        }
        // App assessments reserve only candidates. Shared inventory is context.
        $refs=$lane==='app_suggestions'&&is_array($goal['canvas_candidate_sources']??null)
            ?$goal['canvas_candidate_sources']:[$ref];
        foreach($refs as $subject){
            if(!is_string($subject)||$subject==='')continue;
            if($held){$paused[$subject]=true;continue;}
            $revision=$goal['sources'][$subject]??null;
            $subjects[$subject][is_string($revision)?$revision:'']=true;
        }
    }
    $full=($office?min($kinds):$active)>=VP3_DISCOVERY_PENDING_LIMIT_V2;
    return compact('full','active','kinds','subjects','paused');
}

/** Stable aggregate briefs use the revision as their subject. A pause always wins. */
function vp3_discovery_occupied_v2(array $state,string $ref,?string $briefRevision=null): bool
{
    return isset($state['paused'][$ref])||($briefRevision===null?isset($state['subjects'][$ref])
        :isset($state['subjects'][$ref][$briefRevision])||isset($state['subjects'][$ref]['']));
}
