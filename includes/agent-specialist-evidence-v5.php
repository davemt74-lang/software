<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-journal-v3.php';
require_once __DIR__.'/schema-metadata.php';

/** A rotating source inspection supplements an existing catalog where the role has one. */
function vp3_evidence_discovery_v5(PDO $db,array $user,array $binding,string $role,array $claim,
    callable $read,bool $withCatalog,?array $catalog):array
{
    if($db->inTransaction()||empty($binding['enabled']))throw new LogicException('Invalid private review.');
    $offset=$claim['review_offset']??0;
    $page=$read($db,$user,$binding,$role,$offset,$claim['stamp']);
    [$state,$reports,$next,$versions]=$page;
    // Pagination and missing evidence are different. Only an explicitly verified
    // native page and, where required, its current catalog can advance a scan.
    $pageComplete=$page[4]??false;
    $detail=[];
    if(!$pageComplete&&$state!=='ready')$detail['native']=$state;
    if($role==='github'&&$reports){
        $health=array_column($reports,'observed');
        foreach(['awaiting_first_observation','watch_deferred','worker_busy','snapshot_unavailable'] as $reason){
            if(in_array($reason,$health,true)){$detail['watch']=$reason;break;}
        }
        // Only a single, complete watch page proves the current watched set.
        // This is independent of repository, dependency and repair discovery.
        if($state==='ready'&&$pageComplete&&!$next&&!$offset
            &&array_unique(array_column($reports,'source_kind'))===['watched_pull_request'])
            $detail['watch']='observed_current';
    }
    $count=count($reports);
    if($withCatalog){
        if(!$catalog){
            require_once __DIR__.'/agent-coordination-sources-v1.php';
            $snapshot=vp3_coordination_sources_v1($db,$user,$binding,specialistOnly:$role);
            $catalog=vp3_review_result_v2($role,$snapshot);
        }
        if($state==='unconfigured')return $catalog+['source_keys'=>[],'source_page'=>$offset,'reset_pages'=>true];
        if($catalog['coverage']!=='ready')$detail['catalog']=$catalog['coverage'];
        // Connected Sites already counts individual cases in its catalog. A grouped
        // receipt for those same records must not inflate OB1's finding count.
        if($role==='connected-sites')foreach($reports as $report){
            if(str_starts_with($report['source_kind']??'','stoneward_'))$count--;
        }
        $count+=$catalog['found'];
        $versions[]=$catalog['evidence'];
        $pageComplete=$pageComplete&&$catalog['coverage']==='ready';
        if($catalog['coverage']!=='ready'||$state!=='ready')
            $state=$state==='unavailable'&&$catalog['coverage']==='unavailable'?'unavailable':'limited';
    }
    $priority=false;
    foreach($reports as $report){
        if(in_array($report['observed']??'',['awaiting_review','step_failed','stage_needs_revalidation',
            'repeated_failure','component_conflict','simulation_fault','failure'],true)
            ||!empty($report['customer_decision'])||!empty($report['affected_cuts'])
            ||($report['capture_state']??null)==='type_mismatch'){$priority=true;break;}
    }
    return ['role'=>$role,'coverage'=>$state,'found'=>$count,'review_offset'=>$next,'more_records'=>$next>0,
        'page_priority'=>$priority,
        'source_page'=>$offset,'source_keys'=>array_keys($reports),'page_complete'=>$pageComplete,'coverage_detail'=>$detail,
        'evidence'=>vp3_role_hash_v3([$role,$state,$versions,array_keys($reports)])];
}

/**
 * A stored hash is a receipt for a prior inspection. Only exact, currently authorized
 * matches can become reports. Keep earlier creative receipts readable during upgrades.
 */
function vp3_evidence_reports_v5(PDO $db,array $user,array $policy,array &$coverage,array $roles,callable $read):array
{
    $state=vp3_review_load_v2($db,(int)$user['id'],vp3_initiative_binding_agent_v1($policy));
    if(($state['binding_revision']??null)!==($policy['revision']??null))return [];
    $reports=[];
    foreach($roles as $role){
        $row=$state['specialists'][$role]??null;
        $pages=$row['source_pages']??$row['creative_pages']??[];
        if(!$pages||!in_array($row['coverage'],['limited','ready'],true))continue;
        try{
            $access=vp3_specialist_runtime_access_v1($db,$user,$role,true);
            if(!$access['allowed']||$row['role_epoch']!==vp3_role_epoch_v3($user,$role,$access))continue;
            $current=[];
            foreach($pages as $page){
                if(isset($page['at'])&&($page['at']<=time()-VP3_INSPECTION_TTL_V7||$page['at']>time()))continue;
                [$status,$native]=$read($db,$user,$policy,$role,$page['offset'],$row['stamp']);
                if(in_array($status,['limited','ready'],true))$current+=array_intersect_key($native,array_flip($page['keys']));
            }
            $reports+=$current;
            $coverage[$role]='limited';
        }catch(Throwable $error){
            $coverage[$role]='unavailable';
            if(function_exists('agent_runtime_v125_trace'))agent_runtime_v125_trace('initiative.private_read_failed',
                ['specialist'=>$role,'error_class'=>get_class($error)]);
        }
    }
    return $reports;
}

const VP3_EVIDENCE_PAGE_V5=4;

/** Use the same Agent, private conversation and control revision on inspection and revalidation. */
function vp3_evidence_private_page_v5(PDO $db,array $user,array $binding,string $role,int $offset,array $stamp,callable $read):array
{
    require_once __DIR__.'/agent-initiative-tools-v1.php';
    return vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($binding),static function()use($db,$user,$binding,$role,$offset,$stamp,$read){
        $live=vp3_initiative_access_v1($db,$user,$binding);
        vp3_specialist_runtime_assert_v1($db,$live,$role,true,$stamp);
        $scope=vp3_initiative_tools_scope_v1($db,$live,$binding);
        if($offset<0||$scope['conversation_id']<1||!vp3_agent_chat_conversation_v380($db,$scope['conversation_id'],(int)$live['id'],
            $scope['agent_id']===0?null:['id'=>$scope['agent_id']]))throw new RuntimeException('Private specialist review required.',403);
        $page=$read($scope);
        if(in_array($role,['connected-sites','media','commerce','marketing'],true)
            &&schema_metadata_table_exists($db,'music_provider_ops_v1')){
            require_once __DIR__.'/agent-stoneward-cases-v1.php';
            $page=vp3_site_case_page_v1($db,$scope,$role,$page);
        }
        vp3_specialist_runtime_assert_v1($db,$live,$role,true,$stamp);
        return $page;
    });
}

/** Always rotate by inspected records, including withheld ones. Only digests are saved in the cycle. */
function vp3_evidence_rows_v5(PDO $db,string $sql,array $args,int $offset):array
{
    $q=$db->prepare($sql.' LIMIT '.(VP3_EVIDENCE_PAGE_V5+1).' OFFSET '.max(0,$offset));
    $q->execute($args);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $next=count($rows)>VP3_EVIDENCE_PAGE_V5?$offset+VP3_EVIDENCE_PAGE_V5:0;
    return [array_slice($rows,0,VP3_EVIDENCE_PAGE_V5),$next];
}

function vp3_evidence_page_result_v5(array $reports,int $offset,int $next,bool $limited=false):array
{
    return vp3_evidence_page_v7($reports,$offset,$next,array_keys($reports),!$limited);
}

function vp3_evidence_page_v7(array $reports,int $offset,int $next,array $proof,bool $complete):array
{
    return [$offset||$next||!$complete?'limited':'ready',$reports,$next,$proof,$complete];
}
