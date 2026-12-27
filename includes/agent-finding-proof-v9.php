<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-review-v2.php';

final class Vp3FindingPendingV9 extends RuntimeException {}

/**
 * The two recent inspection pages are a discovery sample, never the lifetime
 * of an accepted question. Store a private lookup hint in the existing journal.
 * The hint carries no text, native identifier, or permission to deliver.
 * An accepted joint capture also binds the secondary reviewer's generation.
 */
function vp3_finding_pin_v9(PDO $db,array $scope,array $decision,array $item,int $now):void
{
    if(!schema_metadata_table_exists($db,'agent_memory_items'))return;
    $state=vp3_review_load_v2($db,$scope[0],$scope[1]);
    if(($state['binding_revision']??null)!==$scope[3])return;
    $role=$decision['role_id'];
    $review=$state['specialists'][$role]??null;
    if(($review['role_epoch']??null)!==$decision['authority'])return;
    $digest=vp3_role_hash_v3($item);
    $joint=$role==='production'&&($item['reviewed_by']??null)===['production','video'];
    $proof=$joint?($state['specialists']['video']['role_epoch']??null):$digest;
    if(!$proof)return;
    $offset=0;
    foreach($review['source_pages']??$review['creative_pages']??[] as $page){
        if(in_array($digest,$page['keys'],true)){$offset=$page['offset'];break;}
    }
    vp3_role_record_v3($db,$scope,$role,'report_seek',$decision['report_id'],$decision['authority'],
        $proof,$joint?'joint':'single',$offset,$now,$now,(int)$decision['expiry_epoch']);
}

/** Rebuild only the original native adapter. In particular a shot check
 * never reads the unrelated incoming-video inbox. */
function vp3_finding_page_v9(PDO $db,array $user,array $policy,string $role,int $offset,array $stamp):array
{
    switch($role){
        case 'commerce':
            require_once __DIR__.'/agent-specialist-business-v5.php';
            return vp3_business_page_v5($db,$user,$policy,$role,$offset,$stamp);
        case 'mission':case 'development':
            require_once __DIR__.'/agent-specialist-delivery-v5.php';
            return vp3_delivery_page_v5($db,$user,$policy,$role,$offset,$stamp);
        case 'hardware':
            require_once __DIR__.'/agent-specialist-connected-v5.php';
            return vp3_connected_page_v5($db,$user,$policy,$role,$offset,$stamp);
        case 'production':case 'video':
            require_once __DIR__.'/agent-specialist-creative-v5.php';
            return vp3_evidence_private_page_v5($db,$user,$policy,$role,$offset,$stamp,
                static fn(array $scope)=>vp3_creative_capture_page_v5($db,$scope,$role,$offset));
        default:return ['unconfigured',[],0,[]];
    }
}

/**
 * Recheck a scoped journal digest using the current native source, even after
 * it moves. A partial traversal can disprove a revision of the same subject,
 * but never prove disappearance. Advance only from locked delivery, never on
 * a read of Chat history. Retry inside the original receipt lifetime.
 */
function vp3_finding_source_v9(PDO $db,array $user,array $policy,array $decision,string $digest,int $now,bool $advance):?array
{
    $scope=vp3_role_scope_v3($user,$policy);
    $role=$decision['role_id'];
    $state=vp3_review_load_v2($db,$scope[0],$scope[1]);
    if(($state['binding_revision']??null)!==$scope[3])return null;
    $key=vp3_role_hash_v3([$scope,$role,'report_seek',$decision['report_id'],$decision['authority']]);
    $q=$db->prepare("SELECT item_count,status,evidence FROM vp3_role_journal_v3 WHERE entry_key=? AND "
        .VP3_ROLE_WHERE_V3." AND kind='report_seek' AND role_id=? AND authority=? AND expiry_epoch>?");
    $q->execute([$key,...$scope,$role,$decision['authority'],$now]);
    $pin=$q->fetch(PDO::FETCH_ASSOC);
    $joint=($pin['status']??null)==='joint';
    $legacy=$role==='production'&&(!$pin||$pin['status']==='legacy');
    $stamps=[];
    foreach(($joint||$legacy)?['production','video']:[$role] as $id){
        $review=$state['specialists'][$id]??null;
        if($legacy&&$id==='video'&&!$review)continue;
        if(!$review||!in_array($review['coverage'],['ready','limited'],true))
            throw new Vp3FindingPendingV9('Waiting for an authorized source review.',503);
        $access=vp3_specialist_runtime_access_v1($db,$user,$id,true);
        if(empty($access['allowed'])||($review['role_epoch']??null)!==vp3_role_epoch_v3($user,$id,$access)
            ||($id===$role&&$review['role_epoch']!==$decision['authority'])
            ||($id!==$role&&$joint&&$review['role_epoch']!==$pin['evidence'])){
            if($legacy&&$id==='video')continue;
            return null;
        }
        $stamps[$id]=$review['stamp'];
    }
    $offset=max(0,(int)($pin['item_count']??0));
    $initial=$offset;
    $complete=true;
    $found=null;
    // Most deliveries need one lookup. Keep each recovery pass short even
    // if new records have shifted the source several pages in either direction.
    for($page=0;$page<3;++$page){
        $batch=[];$next=0;
        foreach($stamps as $id=>$stamp){
            $native=vp3_finding_page_v9($db,$user,$policy,$id,$offset,$stamp);
            if(!in_array($native[0],['limited','ready'],true))
                throw new Vp3FindingPendingV9('Waiting for current source proof.',503);
            $batch+=$native[1];
            $next=max($next,$native[2]);
            $complete=$complete&&($native[4]??false);
        }
        $items=$joint?vp3_creative_decisions_v5($batch):$batch;
        if($legacy&&isset($stamps['video']))$items+=vp3_creative_decisions_v5($batch);
        $item=$items[$digest]??null;
        if($item&&$item['specialist']===$role&&vp3_role_hash_v3($item)===$digest){
            $found=$item;
            break;
        }
        foreach($items as $candidate){
            if($candidate['specialist']!==$role)continue;
            if($joint&&!$complete&&empty($candidate['reviewed_by']))continue;
            $ref=$candidate['shot_key']??$candidate['case_ref']??$candidate['case_key']??null;
            if(!$ref)continue;
            // A verified revision of the same subject is conclusive, even
            // on a page that contains other, unrelated incomplete records.
            foreach(isset($candidate['shot_key'])?[$role,'capture']:[$role] as $family){
                if(vp3_role_hash_v3([$scope,$family,'report',$ref])===$decision['topic'])return null;
            }
        }
        if(!$next&&$initial===0&&$complete)return null;
        $offset=$next;
        if(!$next)break;
    }
    if($advance&&$db->inTransaction()){
        if(!$pin){
            vp3_role_record_v3($db,$scope,$role,'report_seek',$decision['report_id'],$decision['authority'],
                $digest,'legacy',$offset,$now,$now,(int)$decision['expiry_epoch']);
        }elseif($initial!==$offset){
            $db->prepare("UPDATE vp3_role_journal_v3 SET item_count=?,observed_epoch=? WHERE entry_key=?
                AND kind='report_seek' AND item_count=? AND ".VP3_ROLE_WHERE_V3)
                ->execute([$offset,$now,$key,$initial,...$scope]);
        }
    }
    if(!$found)throw new Vp3FindingPendingV9('Waiting for current source proof.',503);
    return $found;
}
