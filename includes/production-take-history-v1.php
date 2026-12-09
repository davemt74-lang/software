<?php
declare(strict_types=1);

/** Called inside the production owner's account transaction. A null pickup restores the native approval. */
function vp3_shot_history_apply_v1(PDO $pdo,int $owner,string $task,?string $pickup): void
{
    vp3_phone_sql_v1($pdo,"UPDATE vp3_story_pickups_v1 SET state='superseded' WHERE owner_user_id=? AND task_id=? AND state='selected'",[$owner,$task]);
    if ($pickup!==null) vp3_phone_sql_v1($pdo,"UPDATE vp3_story_pickups_v1 SET state='selected' WHERE id=? AND owner_user_id=? AND task_id=?",[$pickup,$owner,$task]);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_production_tasks_v1 SET revision=revision+1,updated_epoch=? WHERE id=? AND owner_user_id=?',[time(),$task,$owner]);
}

function vp3_shot_history_v1(PDO $pdo,int $owner,array $input,bool $select): array
{
    [$task,$review]=vp3_shot_match_source_v1($pdo,$owner,$input,$select);
    if (!vp3_pickup_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade to open take history.',503);
    $original=(int)$review['asset_id'];
    $savedTime=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' ? "strftime('%s',a.created_at)" : 'UNIX_TIMESTAMP(a.created_at)';
    $native=vp3_phone_sql_v1($pdo,"SELECT a.id AS asset_id,a.file_path,a.media_type,a.duration_seconds,a.metadata_json,$savedTime AS saved_epoch
        FROM user_media_assets a WHERE a.id=? AND a.user_id=?",[$original,$owner])->fetch(PDO::FETCH_ASSOC);
    if (!$native) throw new RuntimeException('Original take unavailable.',404);
    $native+=['pickup_id'=>null,'state'=>'original'];
    $rows=vp3_phone_sql_v1($pdo,"SELECT p.asset_id,p.id AS pickup_id,p.state,a.file_path,a.media_type,a.duration_seconds,a.metadata_json,
        COALESCE($savedTime,p.created_epoch) AS saved_epoch FROM vp3_story_pickups_v1 p LEFT JOIN user_media_assets a
        ON a.id=p.asset_id AND a.user_id=p.owner_user_id AND a.source='production_pickup' WHERE p.owner_user_id=?
        AND p.task_id=? AND p.story_id=? AND p.original_asset=? AND p.asset_id IS NOT NULL
        AND p.state IN ('pending','selected','superseded') ORDER BY p.asset_id",[$owner,$task['id'],$task['story_id'],$original])->fetchAll(PDO::FETCH_ASSOC);
    $approved=$original;
    $entries=[];$target=null;
    $root=realpath(media_studio_user_root($owner));
    foreach ([$native,...$rows] as $row) {
        $id=(int)$row['asset_id'];
        $file=$row['file_path'] ? realpath(STONEFELLOW_ROOT.'/'.ltrim($row['file_path'],'/')) : false;
        $available=$root && $file && str_starts_with($file,$root.DIRECTORY_SEPARATOR) && is_file($file) && filesize($file)>0;
        $metadata=json_decode((string)$row['metadata_json'],true);
        $recorded=$metadata['recorded_epoch']??null;
        if ($row['state']==='selected') $approved=$id;
        $entries[]=['asset_id'=>$id,'original'=>$id===$original,'media_type'=>$row['media_type']??'video',
            'media_url'=>$available?media_studio_asset_url($id):null,'recorded_epoch'=>is_int($recorded)?$recorded:null,
            'duration_ms'=>(int)round(1000*(float)$row['duration_seconds']),'saved_epoch'=>(int)$row['saved_epoch']];
        if ($select && $id===($input['asset_id']??null)) $target=['available'=>$available,'pickup_id'=>$row['pickup_id'],'asset_id'=>$id];
    }
    $revision=(int)$task['revision'];
    if ($select) {
        if (!$target || !$target['available']) throw new RuntimeException('This take is unavailable for this shot.',404);
        if ($target['asset_id']!==$approved) {
            if (($input['expected_asset']??null)!==$approved || ($input['expected_revision']??null)!==$revision)
                throw new RuntimeException('The approved take changed. Refresh take history before choosing again.',409);
            vp3_shot_history_apply_v1($pdo,$owner,$task['id'],$target['pickup_id']);
            $approved=$target['asset_id'];$revision++;
        }
    }
    return ['approved_asset'=>$approved,'revision'=>$revision,'takes'=>$entries];
}
