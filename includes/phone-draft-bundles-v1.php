<?php
declare(strict_types=1);

/** Member rows and the grouped send commit together in the same worker sweep. */
function vp3_phone_draft_bundle_queue_v1(PDO $pdo,array $device,array $enrollment,array $events,int $now):int
{
    if(count($events)<2 || !schema_metadata_table_exists($pdo,'vp3_phone_draft_bundle_items_v1'))return 0;
    $removed=0;
    foreach(array_chunk($events,12) as $chunk){
        if(count($chunk)<2)continue;
        $bundle=bin2hex(random_bytes(16));$grant=$enrollment['grant_id'];
        foreach($chunk as $e){
            vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_draft_bundle_items_v1(bundle_ref,member_event,owner_user_id,device_id,grant_id,item_ref,item_revision) VALUES(?,?,?,?,?,?,?)',
                [$bundle,$e['event_ref'],$device['owner_user_id'],$device['id'],$grant,$e['item_ref'],$e['revision']]);
        }
        $source=['type'=>'draft_bundle','id'=>$bundle,'revision'=>1,'grant_id'=>$grant,'expires_epoch'=>min($now+3600,(int)$device['expires_at'])];
        $group=vp3_phone_push_event_enqueue_v1($pdo,$device,$source,$now);
        if(($group['state']??'')!=='queued'){
            vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_draft_bundle_items_v1 WHERE bundle_ref=?',[$bundle]);
            continue;
        }
        foreach($chunk as $e)vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET state='cancelled',last_code='draft_grouped',updated_epoch=? WHERE event_ref=? AND state='queued'",[$now,$e['event_ref']]);
        $removed+=count($chunk)-1;
    }
    return $removed;
}

function vp3_phone_draft_bundle_target_v1(PDO $pdo,array $device,array $source,int $now,bool $opening):?array
{
    if(!isset($source['grant_id']) || !schema_metadata_table_exists($pdo,'vp3_phone_draft_bundle_items_v1'))return null;
    $q=vp3_phone_sql_v1($pdo,'SELECT item_ref,item_revision FROM vp3_phone_draft_bundle_items_v1 WHERE bundle_ref=? AND owner_user_id=? AND device_id=? AND grant_id=? ORDER BY member_event LIMIT 12',
        [$source['id'],$device['owner_user_id'],$device['id'],$source['grant_id']]);
    $refs=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $member=array_replace($source,['type'=>'agent_item','id'=>$row['item_ref'],'revision'=>(int)$row['item_revision']]);
        if(vp3_phone_agent_workspace_push_current_v1($pdo,$device,$member,$now,$opening))$refs[]=$row['item_ref'];
    }
    return $refs?['tab'=>'agent','item_refs'=>$refs]:null;
}
