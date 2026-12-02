<?php
declare(strict_types=1);
require_once __DIR__.'/agent-github-repairs-v1.php';

function vp3_github_repair_source_passed_v1(array $record):bool
{
    if(($record['state']??'')==='passed')return true;
    // "Merged" takes precedence over check state in canonical PR records.
    // A merge alone is insufficient; independently require complete passing CI.
    if(empty($record['merged'])||!empty($record['changes_requested']))return false;
    $counts=$record['counts']??[];$workflows=$record['workflows']??[];
    if(($counts['success']??0)<1||!is_array($workflows)||!$workflows||count($workflows)>=40)return false;
    foreach(['failure','cancelled','running','queued','unknown'] as $key)if(($counts[$key]??-1)!==0)return false;
    foreach($workflows as $workflow)if(!in_array($workflow['state']??'',['success','skipped','neutral'],true))return false;
    return true;
}

/** A verified publication reuses the canonical worker, budget and credential backoff. */
function vp3_github_repair_track_v1(PDO $pdo,array $row,int $number,int $now):void
{
    if(!$pdo->inTransaction())throw new LogicException('Bind repair tracking inside its owner transaction.');
    $authority=vp3_github_repair_authority_v1($pdo,$row);$evidence=vp3_github_repair_decode_v1($row);
    $watch=vp3_github_watch_create_verified_v1($pdo,$authority['grant'],$evidence['repository_id'],$number,$now);
    $pdo->prepare('UPDATE agent_github_repairs_v1 SET repair_watch_id=? WHERE id=? AND owner_user_id=?')
        ->execute([$watch['id'],$row['id'],$row['owner_user_id']]);
}

/** Runs only after the canonical worker commits an exact verified observation. No network. */
function vp3_github_repair_observe_v1(PDO $pdo,int $owner,string $watchId,int $now):void
{
    if(!$pdo->inTransaction())throw new LogicException('Observe repairs inside the watch owner transaction.');
    if(!vp3_github_repairs_ready_v1($pdo))return;
    $q=$pdo->prepare("SELECT * FROM agent_github_repairs_v1 WHERE owner_user_id=? AND (watch_id=? OR repair_watch_id=?)
        AND state NOT IN ('cancelled','resolved','superseded','blocked') ORDER BY created_epoch DESC,id DESC LIMIT 50");
    $q->execute([$owner,$watchId,$watchId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    foreach($rows as $row){
        try{$authority=vp3_github_repair_authority_v1($pdo,$row);}catch(DomainException){continue;}
        $native=vp3_dev_revision_v1($pdo,$owner,$row['id']);if(!$native)continue;
        $source=vp3_github_watch_public_v1($pdo,$authority['watch'],$authority['grant'],$now)['record'];
        if(!is_array($source))continue;
        if((int)$row['repair_number']===0){
            $evidence=vp3_github_repair_decode_v1($row);
            if($source['head']!==$row['head_sha']||$source['base_sha']!==$row['base_sha']
                ||!hash_equals($evidence['investigation_signature'],vp3_github_investigation_signature_v1($source))){
                // An external writer may already be in flight. Never imply cancellation undid it.
                if(in_array($native['status'],['publishing','uncertain'],true)){
                    vp3_github_repair_event_v1($pdo,$row,'uncertain',$now,'source_changed');
                }else{
                    $pdo->prepare("UPDATE agent_development_revisions_v1 SET status='cancelled',lease_hash=NULL,lease_expires_at=0,stage_expires_at=0,updated_at=?
                        WHERE id=? AND owner_user_id=? AND status IN ('queued','building','staged','approved')")->execute([$now,$row['id'],$owner]);
                    vp3_github_repair_event_v1($pdo,$row,'superseded',$now,'source_changed');
                }
            }
            continue;
        }
        if($row['repair_watch_id']==='')continue;
        $repair=vp3_github_watch_row_v1($pdo,$owner,$row['repair_watch_id']);
        if(!$repair||!vp3_github_watch_current_v1($repair,$authority['grant']))continue;
        $observed=vp3_github_watch_public_v1($pdo,$repair,$authority['grant'],$now)['record'];
        if(!is_array($observed)||(int)$repair['number']!==(int)$row['repair_number'])continue;
        if(($observed['head']??'')!==$native['head_sha']){
            vp3_github_repair_event_v1($pdo,$row,'blocked',$now,'source_changed');continue;
        }
        $merged=(int)$row['repair_merged_epoch'];
        if(!empty($observed['merged'])&&$merged===0){
            $merged=(int)$repair['last_success_epoch'];
            $pdo->prepare('UPDATE agent_github_repairs_v1 SET repair_merged=1,repair_merged_epoch=? WHERE id=? AND owner_user_id=?')
                ->execute([$merged,$row['id'],$owner]);
        }
        if($merged>0&&$authority['watch']['status']==='active'&&(int)$authority['watch']['last_success_epoch']>$merged
            &&($source['head']??'')!==$row['head_sha']&&vp3_github_repair_source_passed_v1($source)){
            vp3_github_repair_event_v1($pdo,$row,'resolved',$now);
        }
        vp3_github_watch_card_change_v1($pdo,$owner,$row['watch_id'],$now);
    }
}

/** OB1/Top of Mind receive only currently authorized progress in the original Chat. */
function vp3_coordination_github_repairs_v1(PDO $pdo,array $scope,?array $refs):array
{
    if(!vp3_github_repairs_ready_v1($pdo)||!isset($scope['conversation_id'],$scope['agent_id']))return [];
    $q=$pdo->prepare('SELECT id FROM agent_github_repairs_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=? ORDER BY updated_epoch DESC,id DESC LIMIT 8');
    $q->execute([(int)$scope['user']['id'],(int)$scope['agent_id'],(int)$scope['conversation_id']]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();$items=[];
    foreach($ids as $id){
        $ref=hash('sha256','repair|'.$id);if($refs!==null&&!in_array($ref,$refs,true))continue;
        try{$repair=vp3_github_repair_public_v1($pdo,$scope,$id);}catch(DomainException){continue;}
        if(!$repair['available'])continue;
        $state=$repair['state'];$e=$repair['evidence'];
        $items['github:'.$ref]=['specialist'=>'github','ref'=>'github:'.$ref,'revision'=>hash('sha256',json_encode([$repair['revision'],$state,$repair['reason']],JSON_THROW_ON_ERROR)),
            'title'=>'Repair for PR #'.$e['pr_number'],'summary'=>'Repair for '.$e['repository'].' PR #'.$e['pr_number'].': '.$state.'. Findings remain provisional.',
            'trigger'=>'progress','status'=>$state,'priority'=>in_array($state,['failed','blocked','uncertain','awaiting_approval'],true)?'high':'normal',
            'next_step'=>'Review progress and any exact publication approval in the original Chat card.','question'=>'',
            'url'=>url('/chat.php?agent='.$scope['agent_id'].'&conversation_id='.$scope['conversation_id']),'presentation_owner'=>'coordination'];
    }
    return $items;
}
