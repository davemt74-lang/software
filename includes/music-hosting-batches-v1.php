<?php
declare(strict_types=1);
require_once __DIR__.'/schema-metadata.php';

/** Ordered, durable receipts. Kept apart from player state and listening history. */
function music_hosting_batches_install(PDO $pdo):void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS music_hosting_batches_v1 (
        site_id CHAR(36) NOT NULL, site_revision INTEGER NOT NULL, batch_id CHAR(36) NOT NULL,
        slot_number INTEGER NOT NULL, song_count INTEGER NOT NULL, recording_id CHAR(36) NOT NULL,
        asset_id CHAR(36) NOT NULL, stage VARCHAR(16) NOT NULL, confirmed_ms BIGINT NOT NULL,
        PRIMARY KEY(site_id,site_revision,batch_id,slot_number),
        UNIQUE(site_id,site_revision,batch_id,recording_id)
    )'.$tail);
}
function music_hosting_batch_check_v1(mixed $batch):array
{
    if(!is_array($batch)||array_diff(array_keys($batch),['id','count','position']))
        music_provider_v1_error('invalid_request',422,'Check the reviewed selection.');
    $total=music_provider_v1_management_integer($batch['count']??null,1,4096);
    return ['id'=>music_provider_v1_uuid($batch['id']??null),'count'=>$total,
        'position'=>music_provider_v1_management_integer($batch['position']??null,1,$total)];
}
function music_hosting_batch_confirm_v1(PDO $pdo,array $site,array $batch,array $published,string $stage):void
{
    // Caller owns the workspace and site lock. An exact replay is harmless.
    // A reused position, a different total or a changed recording is a conflict.
    if(!$pdo->inTransaction())throw new LogicException('Write the playlist receipt in the catalog transaction.');
    $scope=[$site['site_id'],$site['revision'],$batch['id']];
    $q=$pdo->prepare('SELECT song_count,slot_number,recording_id,asset_id,stage FROM music_hosting_batches_v1
        WHERE site_id=? AND site_revision=? AND batch_id=? AND (slot_number=? OR recording_id=? OR song_count<>?)');
    $q->execute([...$scope,$batch['position'],$published['recording_id'],$batch['count']]);
    $existing=$q->fetchAll(PDO::FETCH_ASSOC);
    if($existing){
        $row=$existing[0];
        if(count($existing)!==1||(int)$row['song_count']!==$batch['count']||(int)$row['slot_number']!==$batch['position']||
            $row['recording_id']!==$published['recording_id']||$row['asset_id']!==$published['asset_id']||$row['stage']!==$stage)
            music_provider_v1_error('batch_conflict',409,'The reviewed playlist changed. Refresh songs before retrying.');
        return;
    }
    $pdo->prepare('INSERT INTO music_hosting_batches_v1
        (site_id,site_revision,batch_id,slot_number,song_count,recording_id,asset_id,stage,confirmed_ms)
        VALUES (?,?,?,?,?,?,?,?,?)')->execute([...$scope,$batch['position'],$batch['count'],
            $published['recording_id'],$published['asset_id'],$stage,music_provider_v1_now()]);
}

/** Repair an interrupted legacy receipt from its reviewed order, never browser-provided asset IDs.
 * Re-read current publications and the active grant under the same locks as a catalog write. */
function music_hosting_batch_repair_v1(PDO $pdo,array $site,?array $grant,mixed $review):int
{
    if(!$grant||!is_array($review)||($review['grant']??null)!==$grant['grant_id'])
        music_provider_v1_error('publishing_disabled',403,'Review publishing access for this site.');
    $stage=$review['stage']??null;
    $slots=$review['slots']??null;
    if(!in_array($stage,['uploaded','synced'],true)||!is_array($slots)||!array_is_list($slots)||!$slots||count($slots)>50)
        music_provider_v1_error('invalid_request',422,'Check the reviewed playlist.');
    $claims=[];
    foreach($slots as $slot){
        if(!is_array($slot)||!array_is_list($slot)||count($slot)!==3)music_provider_v1_error('invalid_request',422,'Invalid playlist slot.');
        $key=music_publish_digest($slot[0]);
        if(isset($claims[$key]))music_provider_v1_error('batch_conflict',409,'Duplicate playlist recording.');
        $claims[$key]=[music_publish_digest($slot[1]),music_hosting_batch_check_v1([
            'id'=>$review['id']??null,'count'=>$review['count']??null,'position'=>$slot[2]])];
    }
    return music_catalog_transaction($pdo,(int)$site['workspace_id'],static function()use($pdo,$site,$grant,$claims,$stage){
        music_publish_verify_grant($pdo,$site,$grant);
        $receipts=music_publish_receipts($pdo,$site,array_keys($claims));
        foreach($claims as $key=>[$revision,$batch]){
            $r=$receipts[$key]??null;
            if(!$r||!$r['can_sync']||$r['status']!=='published'||$revision!==$r['source_revision']||
                in_array($r['metadata_state']??null,['native_changed','album_changed'],true))music_publish_conflict();
            music_hosting_batch_confirm_v1($pdo,$site,$batch,$r,$stage);
        }
        return count($claims);
    });
}
/** A missing feed write can be reconstructed from authenticated receipts without another upload. */
function music_hosting_reconcile_v1(PDO $pdo,array $site,array $receipts):bool
{
    $ids=[];
    foreach($receipts as $r)if(($r['status']??null)==='published')$ids[$r['recording_id']]=$r['asset_id'];
    if(!$ids||$pdo->inTransaction())return !$ids;
    try{
        $slots=implode(',',array_fill(0,count($ids),'?'));
        $q=$pdo->prepare("SELECT e.recording_id,e.asset_id FROM music_hosting_events_v1 e
            JOIN music_hosting_cards_v1 c ON c.owner_user_id=e.owner_user_id AND c.site_id=e.site_id AND c.site_revision=e.site_revision
            WHERE e.owner_user_id=? AND e.site_id=? AND e.site_revision=? AND e.stage IN ('uploaded','linked','synced') AND c.message_id IS NOT NULL AND e.recording_id IN ($slots)");
        $params=[$site['creator_user_id'],$site['site_id'],$site['revision'],...array_keys($ids)];
        $q->execute($params);
        foreach($q as $row)if(($ids[$row['recording_id']]??null)===$row['asset_id'])unset($ids[$row['recording_id']]);
        if($ids){
            require_once __DIR__.'/music-hosting-activity-v1.php';
            music_hosting_write_v1($pdo,$site,array_keys($ids),'linked');
            // A disabled Chat grant or an unavailable owner feed can return
            // without writing a card. Preserve the journal until it exists.
            $q->execute($params);
            foreach($q as $row)if(($ids[$row['recording_id']]??null)===$row['asset_id'])unset($ids[$row['recording_id']]);
            if($ids)return false;
        }
        return true;
    }catch(Throwable){error_log('Catalog receipt reconciliation deferred.');return false;}
}
