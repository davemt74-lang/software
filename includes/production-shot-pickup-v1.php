<?php
declare(strict_types=1);

function vp3_pickup_schema_v1(PDO $pdo,string $options): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_story_pickups_v1 (
        id CHAR(32) PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, story_id CHAR(32) NOT NULL, task_id CHAR(32) NOT NULL,
        original_asset BIGINT UNSIGNED NOT NULL, parent_asset BIGINT UNSIGNED NOT NULL, asset_id BIGINT UNSIGNED NULL UNIQUE,
        state VARCHAR(12) NOT NULL, signature CHAR(64) NOT NULL, hashes TEXT NOT NULL, created_epoch BIGINT NOT NULL,
        FOREIGN KEY(story_id) REFERENCES vp3_production_stories_v1(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_story_pickup_chunks_v1 (
        pickup_id CHAR(32) NOT NULL, position_index INT NOT NULL, contents MEDIUMBLOB NOT NULL,
        PRIMARY KEY(pickup_id,position_index), FOREIGN KEY(pickup_id) REFERENCES vp3_story_pickups_v1(id) ON DELETE CASCADE
    )".$options);
}

function vp3_pickup_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_story_pickups_v1') && schema_metadata_table_exists($pdo,'vp3_story_pickup_chunks_v1');
}

/** The phone receipt retains its provenance. A selected owner pickup is an editorial choice for this shot. */
function vp3_pickup_selected_v1(PDO $pdo,int $owner,array $task,int $original): ?array
{
    if (!schema_metadata_table_exists($pdo,'vp3_story_pickups_v1')) return null;
    $row=vp3_phone_sql_v1($pdo,"SELECT p.asset_id,a.title,a.duration_seconds,a.file_path,a.media_type FROM vp3_story_pickups_v1 p
        LEFT JOIN user_media_assets a ON a.id=p.asset_id AND a.user_id=p.owner_user_id AND a.source='production_pickup'
        WHERE p.owner_user_id=? AND p.story_id=? AND p.task_id=? AND p.original_asset=? AND p.state='selected'",
        [$owner,$task['story_id'],$task['id'],$original])->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function vp3_pickup_pending_v1(PDO $pdo,int $owner,array $task,int $parent): array
{
    $rows=vp3_phone_sql_v1($pdo,"SELECT p.id,p.asset_id,a.title FROM vp3_story_pickups_v1 p JOIN user_media_assets a
        ON a.id=p.asset_id AND a.user_id=p.owner_user_id WHERE p.owner_user_id=? AND p.task_id=? AND p.story_id=?
        AND p.parent_asset=? AND p.state='pending' ORDER BY p.created_epoch,p.id",[$owner,$task['id'],$task['story_id'],$parent])->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn($r)=>['id'=>$r['id'],'title'=>$r['title'],'media_url'=>media_studio_asset_url((int)$r['asset_id'])],$rows);
}

function vp3_pickup_choose_v1(PDO $pdo,int $owner,array $input): array
{
    $take=vp3_shot_match_v1($pdo,$owner,$input,false,true);
    $id=vp3_phone_camera_id_v1($input['pickup_id']??null);
    $row=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_story_pickups_v1 WHERE id=? AND owner_user_id=? AND story_id=? AND task_id=?',
        [$id,$owner,$input['story_id'],$input['task_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('Pickup unavailable for this shot.',404);
    if ($row['state']==='selected' && $take['asset_id']===(int)$row['asset_id']) return $take;
    if ($row['state']!=='pending' || (isset($input['expected_revision']) && $take['approval_revision']!==$input['expected_revision']) || $take['asset_id']!==($input['expected_asset']??null) || $take['asset_id']!==(int)$row['parent_asset'])
        throw new RuntimeException('The approved take changed. Reopen the shot to review it.',409);
    $asset=vp3_phone_sql_v1($pdo,"SELECT file_path FROM user_media_assets WHERE id=? AND user_id=? AND source='production_pickup'",[$row['asset_id'],$owner])->fetchColumn();
    if (!$asset || !is_file(STONEFELLOW_ROOT.'/'.$asset)) throw new RuntimeException('The pickup media is unavailable.',404);
    vp3_shot_history_apply_v1($pdo,$owner,$input['task_id'],$id);
    return vp3_shot_match_v1($pdo,$owner,$input,false);
}

function vp3_pickup_chunk_v1(PDO $pdo,int $owner,array $input,callable $authority): array
{
    $published=null;
    try {
        return vp3_phone_transaction_v1($pdo,static function() use ($pdo,$owner,$input,$authority,&$published): array {
            vp3_phone_account_v1($pdo,$owner,true);$authority();vp3_production_need_v1($pdo);
            $take=vp3_shot_match_v1($pdo,$owner,$input,false,true);
            $id=vp3_phone_camera_id_v1($input['pickup_id']??null);
            $size=$input['total_bytes']??null;$index=$input['index']??null;$ms=$input['duration_ms']??null;
            $mime=$input['mime_type']??null;$parent=$input['expected_asset']??null;
            if (!is_int($size)||$size<32||$size>vp3_phone_record_max_v1()||!is_int($index)||$index<0||
                !is_int($ms)||$ms<1||$ms>86400000||!in_array($mime,['video/webm','video/mp4'],true)||!is_int($parent))
                throw new RuntimeException('Invalid pickup recording.',422);
            $parts=(int)ceil($size/VP3_PHONE_RECORD_CHUNK_V1);
            $bytes=is_string($input['chunk']??null)?base64_decode($input['chunk'],true):false;
            if ($index>=$parts||!is_string($bytes)||strlen($bytes)!==min(VP3_PHONE_RECORD_CHUNK_V1,$size-$index*VP3_PHONE_RECORD_CHUNK_V1))
                throw new RuntimeException('Incomplete pickup chunk.',422);
            $scope=[$owner,$input['story_id'],$input['task_id'],$parent];
            $recorded=$input['recorded_epoch']??null;
            if ($recorded!==null && (!is_int($recorded)||$recorded<1||$recorded>4102444800)) throw new RuntimeException('Invalid recording time.',422);
            $descriptor=[...$scope,$size,$mime,$ms];
            if ($recorded!==null) $descriptor[]=$recorded;
            $signature=hash('sha256',json_encode($descriptor,JSON_THROW_ON_ERROR));
            vp3_phone_sql_v1($pdo,"DELETE FROM vp3_story_pickups_v1 WHERE owner_user_id=? AND state='uploading' AND created_epoch<?",[$owner,time()-86400]);
            $row=vp3_phone_sql_v1($pdo,'SELECT signature,hashes,asset_id FROM vp3_story_pickups_v1 WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
            if ($row && !hash_equals($row['signature'],$signature)) throw new RuntimeException('Pickup upload changed.',409);
            $hashes=$row?json_decode($row['hashes'],true,512,JSON_THROW_ON_ERROR):[];
            $hash=hash('sha256',$bytes);$next=count($hashes);
            if ($index>$next||($index<$next && !hash_equals($hashes[$index],$hash))) throw new RuntimeException('Pickup chunks changed or arrived out of order.',409);
            if ($row && $row['asset_id']) return ['next_index'=>$next,'saved'=>true];
            if ($take['asset_id']!==$parent) throw new RuntimeException('The approved take changed. Reopen this shot.',409);
            if ($index<$next) return ['next_index'=>$next,'saved'=>false];
            if (!$row) {
                $open=vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_story_pickups_v1 WHERE owner_user_id=? AND state='uploading'",[$owner])->fetchColumn();
                if ((int)$open>=3) throw new RuntimeException('Finish an existing pickup upload first.',429);
                vp3_phone_sql_v1($pdo,"INSERT INTO vp3_story_pickups_v1(id,owner_user_id,story_id,task_id,parent_asset,original_asset,state,signature,hashes,created_epoch)
                    VALUES(?,?,?,?,?,?,'uploading',?,'[]',?)",[$id,...$scope,$take['original_asset'],$signature,time()]);
            }
            vp3_phone_sql_v1($pdo,'INSERT INTO vp3_story_pickup_chunks_v1(pickup_id,position_index,contents) VALUES(?,?,?)',[$id,$index,$bytes]);
            $hashes[]=$hash;
            vp3_phone_sql_v1($pdo,'UPDATE vp3_story_pickups_v1 SET hashes=? WHERE id=?',[json_encode($hashes,JSON_THROW_ON_ERROR),$id]);
            if ($index+1<$parts) return ['next_index'=>$index+1,'saved'=>false];
            $filename='pickup-'.bin2hex(random_bytes(16)).'.'.media_studio_extension_for_mime($mime);
            $root=media_studio_ensure_user_root($owner);$path=$root.'/'.$filename;
            $out=fopen($path,'xb');
            if (!$out) throw new RuntimeException('Pickup storage unavailable.',503);
            $published=$path;
            try {
                chmod($path,0600);
                for ($i=0;$i<$parts;$i++) {
                    $part=vp3_phone_sql_v1($pdo,'SELECT contents FROM vp3_story_pickup_chunks_v1 WHERE pickup_id=? AND position_index=?',[$id,$i])->fetchColumn();
                    if (!is_string($part)||fwrite($out,$part)!==strlen($part)) throw new RuntimeException('Incomplete pickup recording.',503);
                }
                if (ftell($out)!==$size||!fflush($out)) throw new RuntimeException('Incomplete pickup recording.',503);
            } finally { fclose($out); }
            require_once __DIR__.'/phone-recording-media-v1.php';
            vp3_phone_record_validate_media_v1($path,$mime);
            $task=vp3_production_row_v1($pdo,$owner,'task',$input['task_id']);
            $title=mb_substr($task['title'].' · Pickup',0,190);
            vp3_phone_sql_v1($pdo,"INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,metadata_json,created_at,updated_at)
                VALUES(?,'video',?,?,?,?,?,'production_pickup',?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)",
                [$owner,$title,$mime,'private/user-media/'.$owner.'/'.$filename,$size,$ms/1000,$recorded===null?'{}':json_encode(['recorded_epoch'=>$recorded],JSON_THROW_ON_ERROR)]);
            $asset=(int)$pdo->lastInsertId();
            vp3_phone_sql_v1($pdo,"UPDATE vp3_story_pickups_v1 SET asset_id=?,state='pending' WHERE id=?",[$asset,$id]);
            vp3_phone_sql_v1($pdo,'DELETE FROM vp3_story_pickup_chunks_v1 WHERE pickup_id=?',[$id]);
            return ['next_index'=>$parts,'saved'=>true];
        });
    } catch (Throwable $error) {
        if ($published!==null && is_file($published)) unlink($published);
        throw $error;
    }
}
