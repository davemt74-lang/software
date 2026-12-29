<?php
declare(strict_types=1);

require_once __DIR__.'/agent-role-journal-v3.php';

/**
 * Keep a separate bounded review page per contributing specialist. Rebuild
 * from currently permitted rows every time. Only hashes travel to the worker
 * commit, so an older position never supplies access or resurrects old text.
 */
function vp3_brainstorm_review_page_v5(array $pool,array $positions,array $prior=[],string $epoch=''):array
{
    require_once __DIR__.'/agent-role-continuity-v3.php';
    require_once __DIR__.'/agent-initiative-specialist-evidence-v1.php';
    $rows=[];$next=[];$manifest=[];$sizes=[];$now=time();$keys=[];
    foreach($pool as $ref=>$source){
        if(!is_string($ref)||$ref!==($source['ref']??null)||!is_string($source['revision']??null)
            ||!preg_match('/^[a-f0-9]{64}$/D',$source['revision']))
            throw new InvalidArgumentException('Invalid brief revision.');
        $id=vp3_initiative_source_specialist_v1($source)??'context';
        $rows[$ref]=['specialist'=>$id];
        $entry=[$id,$ref,$source['revision']];
        $manifest[]=$entry;
        $keys[$ref]=vp3_role_hash_v3($entry);
        $sizes[$id]=($sizes[$id]??0)+1;
    }
    // A page attests to individual revisions. Rebuild the current manifest from
    // the authorized readers each turn and retain credit only for exact matches.
    // The first page starts a fixed lifetime. Subsequent edits cannot renew it.
    $signature=vp3_role_hash_v3([$epoch,$manifest]);
    $continuing=$epoch!==''&&is_int($prior['at']??null)&&$prior['at']<=$now
        &&$now-$prior['at']<VP3_INSPECTION_TTL_V7&&is_array($prior['counts']??null)
        &&is_array($prior['seen']??null)&&array_is_list($prior['seen'])
        &&($prior['seal']??null)===vp3_role_hash_v3([$epoch,$positions,$prior['counts'],$prior['seen'],$prior['at']]);
    $started=$continuing?$prior['at']:$now;
    $previous=$continuing?array_fill_keys($prior['seen'],true):[];
    $counts=array_fill_keys(array_keys($sizes),0);
    // Reuse spare capacity in the already authorized manifest. Small groups
    // keep their two-source turns. Distribute spare slots round-robin among
    // deeper groups to target four turns without starving a quieter peer.
    $groups=[];$page=[];$budget=64;
    foreach($rows as $ref=>$entry)$groups[$entry['specialist']][$ref]=$entry;
    foreach($sizes as $id=>$size){
        $limits[$id]=min(2,$size);
        $budget-=$limits[$id];
    }
    for($depth=3;$depth<=8&&$budget>0;$depth++){
        foreach($sizes as $id=>$size){
            if($size<=4*($depth-1))continue;
            $limits[$id]++;if(--$budget===0)break;
        }
    }
    foreach($groups as $id=>$group)$page+=vp3_role_page_v3($group,$positions,$limits[$id]);
    $seen=[];
    foreach($rows as $ref=>$row){
        $id=$row['specialist'];
        if(isset($page[$ref]))$next[$id]=hash('sha256',$ref);
        elseif(!isset($previous[$keys[$ref]]))continue;
        // Removed rows disappear here. If later restored they require a new read.
        $seen[]=$keys[$ref];
        ++$counts[$id];
    }
    $limited=$counts!==$sizes;
    $scan=$limited?['counts'=>$counts,'at'=>$started,'seen'=>$seen,
        'seal'=>vp3_role_hash_v3([$epoch,$next,$counts,$seen,$started])]:null;
    return ['items'=>array_intersect_key($pool,$page),'positions'=>$next,'limited'=>$limited,
        'scan'=>$scan,'signature'=>$signature];
}

/**
 * Ordinary tool discovery exposes six products. For a private Brainstorm scan,
 * resolve the complete small owner inventory through the same exact readers.
 * Preserve the limit for missing rows, changed sources and truncated bindings.
 */
function vp3_brainstorm_products_v5(PDO $db,array $user,array $binding,DateTimeImmutable $now,array &$base,array &$coverage):void
{
    if(($coverage['product_context']??null)!=='limited')return;
    require_once __DIR__.'/agent-initiative-product-context-v1.php';
    $scope=vp3_initiative_tools_scope_v1($db,$user,$binding);
    $q=$db->prepare('SELECT id FROM agent_commerce_products_v800 WHERE owner_user_id=? ORDER BY id LIMIT 26');
    $inventory=static function()use($q,$user):array{
        $q->execute([(int)$user['id']]);
        return array_map(static fn($id)=>'product-context:'.$id,$q->fetchAll(PDO::FETCH_COLUMN));
    };
    $refs=$inventory();
    if(!$refs||count($refs)>25)return;
    $resolved=[];
    foreach(array_chunk($refs,5) as $batch){
        $verified=[];
        $page=vp3_initiative_product_capabilities_evidence_v1($db,$scope,$binding,$now,$batch,$verified);
        if(($verified['product_context']??null)!=='ready'||array_keys($page)!==$batch)return;
        $resolved+=$page;
    }
    foreach($base as $ref=>$original){
        if(str_starts_with($ref,'product-context:')&&($resolved[$ref]['revision']??null)!==$original['revision'])return;
    }
    if($inventory()!==$refs)return;
    $base+=$resolved;
    $coverage['product_context']='ready';
}

/** Discovery only. These roles have native planners, not generic coordination routes.
 * No URL request, model call, assignment or permission change occurs in this reader.
 */
function vp3_specialist_discovery_v5(PDO $db,array $user,array $binding,string $role,array $claim):array
{
    if($db->inTransaction()||empty($binding['enabled'])||!in_array($role,['research','brainstorm'],true))
        throw new LogicException('Invalid specialist discovery boundary.');
    return vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($binding),static function()use($db,$user,$binding,$role,$claim){
        $live=vp3_initiative_access_v1($db,$user,$binding);
        vp3_specialist_runtime_assert_v1($db,$live,$role,true,$claim['stamp']);
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        $versions=[];$coverage=[];$proofs=[];
        if($role==='research'){
            require_once __DIR__.'/agent-initiative-research-schedule-v1.php';
            require_once __DIR__.'/agent-initiative-specialist-reports-v1.php';
            $scope=vp3_initiative_tools_scope_v1($db,$live,$binding);
            $page=[];
            $items=vp3_initiative_research_candidates_v1($db,$scope,$binding,$now,null,$coverage,$page);
            $extra=[];$keys=[];
            vp3_initiative_specialist_research_reports_v1($db,$live,$binding,$items,$now->getTimestamp(),$extra,$keys,true);
            foreach($keys as $key=>$report){
                $proofs[$key]=$report['verification'];
                if($report['verification']!=='quoted')$coverage['pages']='limited';
            }
            foreach($items as $ref=>$item){
                $kind=$item['kind']==='artist_interest'?'artist':'topic';
                if(!vp3_public_research_source_ref_valid_v1($kind,$ref))throw new InvalidArgumentException('Invalid research origin.');
            }
        }else{
            require_once __DIR__.'/agent-initiative-brainstorm-specialist-v1.php';
            $base=vp3_initiative_evidence_v1($db,$live,$now,false,[],$coverage,null,vp3_initiative_binding_agent_v1($binding),false);
            vp3_brainstorm_products_v5($db,$live,$binding,$now,$base,$coverage);
            $snapshot=vp3_brainstorm_snapshot_v1($db,$live,$binding,$base,$coverage);
            $scanEpoch=empty($claim['epoch'])?'':vp3_role_hash_v3([vp3_role_scope_v3($live,$binding),$claim['epoch']]);
            $briefPage=vp3_brainstorm_review_page_v5(vp3_brainstorm_sources_v1($base,$binding,null),
                $claim['brief_positions']??[],$claim['brief_scan']??[],$scanEpoch);
            $items=$briefPage['items'];
            $proofs=[$snapshot['revision'],$briefPage['signature']];
            $coverage=$snapshot['input_coverage'];
            // A current brief is not proof of every item in the underlying specialist's archive.
        }
        foreach($items as $ref=>$item){
            if(!is_string($ref)||$ref!==($item['ref']??null)||!preg_match('/^[a-f0-9]{64}$/D',$item['revision']??''))
                throw new InvalidArgumentException('Invalid source revision.');
            $versions[$ref]=$item['revision'];
        }
        ksort($versions);ksort($coverage);
        $available=$items||$proofs||in_array('ready',$coverage,true);
        $state=match(true){
            in_array('unavailable',$coverage,true)=>$available?'limited':'unavailable',
            in_array('limited',$coverage,true)=>'limited',
            !empty($briefPage['limited'])=>'limited',
            !$available=>'unconfigured',
            default=>'ready',
        };
        $detail=[];
        foreach(['unavailable','limited','unconfigured'] as $status){
            if(in_array($status,$coverage,true)){$detail['inputs']=$status;break;}
        }
        if(isset($briefPage))$detail['briefs']=$briefPage['limited']?'scanning':($items?'reviewed':'empty');
        return ['role'=>$role,'coverage'=>$state,'found'=>count($items),'coverage_detail'=>$detail,
            'evidence'=>vp3_role_hash_v3([$role,$versions,$coverage,$proofs,$state])]
            +(isset($briefPage)?['brief_positions'=>$briefPage['positions'],'brief_scan'=>$briefPage['scan'],
                'more_records'=>$briefPage['limited']]:[]);
    });
}

/** The hold applies only to the exact revision and scope. A normal worker sweep cannot
 * silently reset an exhausted rebuild chain. Fresh evidence releases this revision.
 */
function vp3_brainstorm_hold_v5(PDO $db,array $user,array $binding,string $revision,bool $save=false,string $lane='brainstorm'):bool
{
    if(!in_array($lane,['brainstorm','curiosity'],true))throw new InvalidArgumentException('Unknown source hold.');
    $scope=vp3_role_scope_v3($user,$binding);
    $key=vp3_role_hash_v3([$scope,$revision]);
    return vp3_initiative_in_scope_v1($user,$scope[1],static function()use($db,$user,$save,$scope,$key,$lane){
        $saved=agent_brain_v122_memory($user,'initiative_sweep',$lane.'-source-hold')['metadata']??[];
        if(($saved['key']??null)===$key)return true;
        if(!$save)return false;
        if(!$db->inTransaction())throw new LogicException('A source hold needs the owner lock.');
        $value=['key'=>$key,'conversation_id'=>$scope[2],'policy'=>$scope[3],
            'reason'=>'brief_changed_repeatedly','since'=>time()];
        if(!agent_brain_v122_upsert_system_memory($user,'initiative_sweep',$lane.'-source-hold',
            ucfirst($lane).' is waiting for a new brief after two replacements.',$value))
            throw new RuntimeException('Could not save the source hold.',503);
        return true;
    });
}

/** Time in the worker queue and the age of the oldest dated observation are distinct.
 * An undated input has no invented observation time. Neither clock changes the work key.
 */
function vp3_brainstorm_clock_v5(array $snapshot,int $now):array
{
    $dates=[];
    foreach($snapshot['reports'] as $report){
        $date=$report['checked_at']??$report['latest_completed_scan']['at']??null;
        if(is_string($date)&&($at=strtotime($date))&&$at>0&&$at<=$now)$dates[]=$at;
    }
    foreach($snapshot['evidence'] as $source){
        $date=$source['artifact']['checked_at']??$source['observed_at']??null;
        if(is_string($date)&&($at=strtotime($date))&&$at>0&&$at<=$now)$dates[]=$at;
    }
    return ['brief_checked_at'=>$now,'oldest_dated_source'=>$dates?min($dates):null];
}

function vp3_brainstorm_progress_v5(PDO $db,array $user,array $binding,int $now):array
{
    require_once __DIR__.'/agent-initiative-runtime-v1.php';
    $rows=vp3_initiative_runtime_runs_v1($db,(int)$user['id'],vp3_initiative_binding_agent_v1($binding),$binding,
        opportunityLane:'brainstorm');
    $last=$rows[0]??null;
    foreach($rows as $row)if(in_array($row['status'],['queued','approved','executing'],true)){$last=$row;break;}
    if(!$last)return [];
    $goal=json_decode($last['goal'],true);
    $clock=$goal['brainstorm_clock']??[];
    $source=$clock['oldest_dated_source']??null;
    $queued=$last['created_epoch']??null;
    $out=['state'=>$last['status'],'replacement_count'=>(int)($goal['brainstorm_rebuild']??0),
        'queued_seconds'=>in_array($last['status'],['queued','approved'],true)&&$queued>0?max(0,$now-(int)$queued):null,
        'oldest_dated_source_seconds'=>is_int($source)&&$source>0&&$source<=$now?$now-$source:null];
    if($last['status']==='failed'){
        $saved=vp3_initiative_in_scope_v1($user,vp3_initiative_binding_agent_v1($binding),
            static fn()=>agent_brain_v122_memory($user,'initiative_sweep','brainstorm-source-hold')['metadata']??[]);
        if(($saved['policy']??null)===$binding['revision']&&($saved['conversation_id']??null)===$binding['conversation_id']
            &&($saved['since']??0)>=$queued)$out['state']='held_for_new_brief';
    }
    return $out;
}
