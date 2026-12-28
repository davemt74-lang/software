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
    $insert=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
    $pdo->prepare("$insert INTO music_hosting_batches_v1
        (site_id,site_revision,batch_id,slot_number,song_count,recording_id,asset_id,stage,confirmed_ms)
        VALUES (?,?,?,?,?,?,?,?,?)")->execute([$site['site_id'],$site['revision'],$batch['id'],$batch['position'],
            $batch['count'],$published['recording_id'],$published['asset_id'],$stage,music_provider_v1_now()]);
}
/** A missing feed write can be reconstructed from authenticated receipts without another upload. */
function music_hosting_reconcile_v1(PDO $pdo,array $site,array $receipts):void
{
    $ids=[];
    foreach($receipts as $r)if(($r['status']??null)==='published')$ids[$r['recording_id']]=$r['asset_id'];
    if(!$ids||$pdo->inTransaction())return;
    try{
        $q=$pdo->prepare("SELECT e.recording_id,e.asset_id FROM music_hosting_events_v1 e
            JOIN music_hosting_cards_v1 c ON c.owner_user_id=e.owner_user_id AND c.site_id=e.site_id AND c.site_revision=e.site_revision
            WHERE e.owner_user_id=? AND e.site_id=? AND e.site_revision=? AND e.stage IN ('uploaded','linked','synced') AND c.message_id IS NOT NULL");
        $q->execute([$site['creator_user_id'],$site['site_id'],$site['revision']]);
        foreach($q as $row)if(($ids[$row['recording_id']]??null)===$row['asset_id'])unset($ids[$row['recording_id']]);
        if($ids){
            require_once __DIR__.'/music-hosting-activity-v1.php';
            music_hosting_write_v1($pdo,$site,array_keys($ids),'linked');
        }
    }catch(Throwable){error_log('Catalog receipt reconciliation deferred.');}
}
