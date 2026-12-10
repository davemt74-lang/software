<?php
declare(strict_types=1);

require_once __DIR__.'/media-studio-v86.php';
require_once __DIR__.'/phone-project-routing-v1.php';
require_once __DIR__.'/phone-video-scenes-v1.php';
require_once __DIR__.'/phone-media-review-v1.php';
require_once __DIR__.'/agent-video-rough-cut-v1.php';

/** Phone-initiated uploads use the pairing, independently of live camera sessions. */
function vp3_phone_media_schema_v1(PDO $pdo,string $options): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_editor_access_v1 (
        owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL, enabled SMALLINT NOT NULL DEFAULT 0,
        revision INT NOT NULL, credential_hash CHAR(64) NOT NULL,
        PRIMARY KEY(owner_user_id,device_id),
        FOREIGN KEY (owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_media_submissions_v1 (
        id CHAR(32) PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL,
        generation INT NOT NULL, agent_id INT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
        signature CHAR(64) NOT NULL, total_bytes INT NOT NULL, hashes TEXT NOT NULL,
        asset_id BIGINT UNSIGNED NULL, receipt_id BIGINT UNSIGNED NULL, announced SMALLINT NOT NULL DEFAULT 0,
        expires_at BIGINT NOT NULL,
        FOREIGN KEY (owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_media_chunks_v1 (
        submission_id CHAR(32) NOT NULL, chunk_index INT NOT NULL, contents MEDIUMBLOB NOT NULL,
        PRIMARY KEY(submission_id,chunk_index),
        FOREIGN KEY (submission_id) REFERENCES vp3_phone_media_submissions_v1(id) ON DELETE CASCADE
    )".$options);
    vp3_phone_project_routing_schema_v1($pdo,$options);
    vp3_phone_media_review_schema_v1($pdo,$options);
    vp3_video_rough_cut_schema_v1($pdo,$options);
    vp3_production_schema_v1($pdo,$options);
}

function vp3_phone_editor_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_editor_access_v1') && vp3_phone_media_ready_v1($pdo)
        && vp3_phone_project_routing_ready_v1($pdo);
}

/** The Editor permission grants submission only; it never grants owner library or project reads. */
function vp3_phone_editor_view_v1(PDO $pdo,array $device): array
{
    $ready=vp3_phone_editor_ready_v1($pdo);
    $row=$ready?vp3_phone_sql_v1($pdo,'SELECT enabled,revision,credential_hash FROM vp3_phone_editor_access_v1 WHERE owner_user_id=? AND device_id=?',
        [(int)$device['owner_user_id'],$device['id']])->fetch(PDO::FETCH_ASSOC):false;
    $enabled=$row && (int)$row['enabled']===1 && $device['device_status']==='approved'
        && (int)$device['expires_at']>time() && hash_equals($row['credential_hash'],$device['token_hash']);
    return ['ready'=>$ready,'enabled'=>$enabled,
        'revision'=>(int)($row['revision']??0),
        'destination'=>$enabled
            ?vp3_phone_project_route_view_v1($pdo,$device):['ready'=>$ready,'revision'=>0,'project_id'=>0,'project_title'=>'','auto_add'=>false,'needs_review'=>false],
        'photo_max_bytes'=>min(25*1024*1024,max(0,media_studio_max_bytes('photo'))),
        'video_max_bytes'=>min(VP3_PHONE_RECORD_MAX_V1,max(0,media_studio_max_bytes('video')))];
}

function vp3_phone_editor_owner_v1(PDO $pdo,int $owner,array $input,?callable $authority=null): array
{
    if (array_diff(array_keys($input),['device_id','generation','expected_revision','enabled'])
        || !is_bool($input['enabled']??null) || !is_int($input['expected_revision']??null) || $input['expected_revision']<0)
        throw new RuntimeException('Invalid Editor permission.',422);
    $id=vp3_phone_camera_id_v1($input['device_id']??null);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$input,$id,$authority):array {
        vp3_phone_account_v1($pdo,$owner,true);
        if ($authority) $authority();
        $device=vp3_phone_row_v1($pdo,$owner,$id);
        if ($device['device_status']!=='approved' || (int)$device['expires_at']<=time()) throw new RuntimeException('Phone unavailable.',403);
        vp3_phone_generation_v1($device,$input);
        if (!vp3_phone_editor_ready_v1($pdo)) throw new RuntimeException('Upgrade required.',503);
        $old=vp3_phone_editor_view_v1($pdo,$device);
        if ($old['revision']!==$input['expected_revision']) throw new RuntimeException('Editor permission changed.',409);
        if ($old['revision']===0) vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_editor_access_v1(owner_user_id,device_id,enabled,revision,credential_hash) VALUES(?,?,?,1,?)',
            [$owner,$id,(int)$input['enabled'],$device['token_hash']]);
        else vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_editor_access_v1 SET enabled=?,revision=revision+1,credential_hash=? WHERE owner_user_id=? AND device_id=?',
            [(int)$input['enabled'],$device['token_hash'],$owner,$id]);
        if (!$input['enabled']) {
            $pending=vp3_phone_sql_v1($pdo,'SELECT id FROM vp3_phone_media_submissions_v1 WHERE owner_user_id=? AND device_id=? AND asset_id IS NULL',[$owner,$id])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($pending as $submission) {
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_chunks_v1 WHERE submission_id=?',[$submission]);
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_submissions_v1 WHERE id=?',[$submission]);
            }
        }
        $access=vp3_phone_editor_view_v1($pdo,$device);
        return ['editor_access'=>$access,'device'=>vp3_phone_public_v1($device,time())+['editor_access'=>$access]];
    });
}

function vp3_phone_media_ready_v1(PDO $pdo): bool
{
    return schema_metadata_table_exists($pdo,'vp3_phone_media_submissions_v1')
        && schema_metadata_table_exists($pdo,'vp3_phone_media_chunks_v1');
}

function vp3_phone_media_chunk_v1(PDO $pdo,string $token,array $input,string $chunk): array
{
    if (array_diff(array_keys($input),['device_id','generation','submission_id','index','total_bytes','mime_type','title','duration_seconds','editor_revision','route_revision','retake_request_ref','assignment_ref','assignment_revision','chat_caption','camera_session']))
        throw new RuntimeException('Invalid media fields.',422);
    $id=vp3_phone_camera_id_v1($input['submission_id']??null);
    $deviceId=vp3_phone_camera_id_v1($input['device_id']??null);
    $generation=filter_var($input['generation']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $editorRevision=filter_var($input['editor_revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $routeRevision=filter_var($input['route_revision']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    $routeResponse=array_key_exists('route_revision',$input);
    $retakeRef=array_key_exists('retake_request_ref',$input)?vp3_phone_camera_id_v1($input['retake_request_ref']):null;
    $assignmentRef=array_key_exists('assignment_ref',$input)?vp3_phone_camera_id_v1($input['assignment_ref']):null;
    $assignmentVersion=filter_var($input['assignment_revision']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    if($assignmentVersion===false||($assignmentRef===null)!==($assignmentVersion===0)||$retakeRef&&$assignmentRef)throw new RuntimeException('Invalid capture assignment.',422);
    $index=filter_var($input['index']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $size=filter_var($input['total_bytes']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $mime=is_string($input['mime_type']??null)?$input['mime_type']:'';
    $type=in_array($mime,['image/jpeg','image/png','image/webp'],true)?'photo':
        (in_array($mime,['video/mp4','video/webm','video/quicktime'],true)?'video':'');
    if (!$type) throw new RuntimeException('Choose a JPEG, PNG, WebP, MP4, MOV or WebM file.',415);
    $chatVideo=array_key_exists('chat_caption',$input);
    $caption=$input['chat_caption']??'';
    $session=array_key_exists('camera_session',$input)?vp3_phone_camera_id_v1($input['camera_session']):null;
    if (($session && !$chatVideo) || ($chatVideo && ($type!=='video' || $routeResponse || $assignmentRef || $retakeRef
        || !is_string($caption) || !mb_check_encoding($caption,'UTF-8') || mb_strlen($caption)>500))) {
        throw new RuntimeException('Invalid Chat video.',422);
    }
    $limit=min(VP3_PHONE_RECORD_MAX_V1,max(0,media_studio_max_bytes($type)));
    if ($size===false || $size>$limit) throw new RuntimeException('This file exceeds the phone submission limit.',413);
    $parts=intdiv($size+VP3_PHONE_RECORD_CHUNK_V1-1,VP3_PHONE_RECORD_CHUNK_V1);
    if ($generation===false || $editorRevision===false || $routeRevision===false || $index===false || $index>=$parts
        || strlen($chunk)!==min(VP3_PHONE_RECORD_CHUNK_V1,$size-$index*VP3_PHONE_RECORD_CHUNK_V1))
        throw new RuntimeException('Incomplete media chunk.',422);
    if (!is_string($input['title']??null)) throw new RuntimeException('Choose a media title.',422);
    $title=trim(mb_substr($input['title'],0,190));
    if ($title==='') $title='Phone '.$type;
    $duration=filter_var($input['duration_seconds']??0,FILTER_VALIDATE_FLOAT);
    if ($duration===false || !is_finite($duration) || $duration<0 || $duration>86400) throw new RuntimeException('Invalid media duration.',422);
    if ($type==='photo') $duration=0;
    $signature=hash('sha256',json_encode([$deviceId,$generation,$editorRevision,$size,$mime,$title,$duration,...($routeResponse?[$routeRevision]:[]),...($retakeRef?[$retakeRef]:[]),...($assignmentRef?['assignment',$assignmentRef,$assignmentVersion]:[]),...($chatVideo?['chat_video',$caption,$session]:[])],JSON_THROW_ON_ERROR));
    $hint=vp3_phone_record_device_hint_v1($pdo,$token);
    $published=null;
    try {
        return vp3_phone_transaction_v1($pdo,static function()use($pdo,$hint,$deviceId,$generation,$editorRevision,$routeRevision,$routeResponse,$retakeRef,$assignmentRef,$assignmentVersion,$id,$index,$size,$parts,$mime,$type,$title,$duration,$signature,$chunk,$chatVideo,$caption,$session,&$published):array {
            $owner=(int)$hint['owner_user_id'];
            vp3_phone_account_v1($pdo,$owner,true);
            $device=vp3_phone_row_v1($pdo,$owner,$hint['id']);
            if ($deviceId!==$device['id'] || !hash_equals($device['token_hash'],$hint['token_hash'])
                || $device['device_status']!=='approved' || (int)$device['expires_at']<=time())
                throw new RuntimeException('Phone connection unavailable.',403);
            vp3_phone_generation_v1($device,['generation'=>$generation]);
            if (!vp3_phone_editor_ready_v1($pdo)) throw new RuntimeException('Upgrade required.',503);
            $editor=vp3_phone_editor_view_v1($pdo,$device);
            if (!$editor['enabled']) throw new RuntimeException('Editor uploads are disabled for this phone.',403);
            if ($editor['revision']!==$editorRevision) throw new RuntimeException('Editor permission changed.',409);
            if (!vp3_phone_media_ready_v1($pdo) || !schema_metadata_table_exists($pdo,'user_media_assets')
                || !schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1')) throw new RuntimeException('Upgrade required.',503);
            require_once __DIR__.'/paired-phone-agent-v1.php';
            if (!vp3_paired_phone_ready_v1($pdo)) throw new RuntimeException('Upgrade required.',503);
            if ($session) {
                $thread=vp3_phone_sql_v1($pdo,'SELECT agent_id,conversation_id FROM vp3_phone_camera_sessions_v1 WHERE id=? AND owner_user_id=? AND device_id=? AND started_at IS NOT NULL',[$session,$owner,$deviceId])->fetch(PDO::FETCH_ASSOC);
                if (!$thread) throw new RuntimeException('Original camera session unavailable.',403);
            } else {
                $thread=vp3_paired_phone_thread_v1($pdo,$device);
            }
            $agent=(int)$thread['agent_id']; $cid=(int)$thread['conversation_id'];
            if (!vp3_phone_camera_scope_v1($pdo,$owner,$agent,$cid)) throw new RuntimeException('Private phone conversation unavailable.',403);
            if ($chatVideo) vp3_private_owner_chat_scope_v1($pdo,['id'=>$owner],$agent,$cid,true,true);
            // Expired partial uploads never accumulate indefinitely on shared hosts.
            $expired=vp3_phone_sql_v1($pdo,'SELECT id FROM vp3_phone_media_submissions_v1 WHERE owner_user_id=? AND asset_id IS NULL AND expires_at<=?',[$owner,time()])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($expired as $old) {
                vp3_phone_media_retake_discard_v1($pdo,$owner,$old);
                vp3_production_discard_v1($pdo,$owner,$old);
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_chunks_v1 WHERE submission_id=?',[$old]);
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_submissions_v1 WHERE id=?',[$old]);
            }
            vp3_phone_media_retake_binding_v1($pdo,$owner,$id,$retakeRef);
            vp3_production_upload_binding_v1($pdo,$owner,$id,$assignmentRef);
            $assignment=$assignmentRef?vp3_production_upload_grant_v1($pdo,$device,$assignmentRef,$assignmentVersion,$id,$type,true):null;
            $retake=$retakeRef?vp3_phone_media_retake_grant_v1($pdo,$device,$retakeRef,$id,$type,true):null;
            $row=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_submissions_v1 WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                if ($index!==0) throw new RuntimeException('Start this submission again.',409);
                $pending=(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_phone_media_submissions_v1 WHERE owner_user_id=? AND asset_id IS NULL',[$owner])->fetchColumn();
                if ($pending>=3) throw new RuntimeException('Finish an existing phone upload before starting another.',429);
                vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_media_submissions_v1(id,owner_user_id,device_id,generation,agent_id,conversation_id,signature,total_bytes,hashes,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?)',
                    [$id,$owner,$deviceId,$generation,$agent,$cid,$signature,$size,'[]',time()+86400]);
                if($retake)vp3_phone_media_retake_intent_v1($pdo,$device,$id,$retake);
                elseif($assignment)vp3_production_upload_intent_v1($pdo,$assignment,$id);
                elseif(!$chatVideo) vp3_phone_project_intent_v1($pdo,$device,$id,$routeRevision);
                $row=['owner_user_id'=>$owner,'device_id'=>$deviceId,'agent_id'=>$agent,'conversation_id'=>$cid,'signature'=>$signature,'hashes'=>'[]','asset_id'=>null];
            }
            if ((int)$row['owner_user_id']!==$owner || $row['device_id']!==$deviceId || (int)$row['agent_id']!==$agent
                || (int)$row['conversation_id']!==$cid || !hash_equals($row['signature'],$signature))
                throw new RuntimeException('Phone submission changed.',409);
            // A staged upload from the preceding release predates destination receipts.
            // Its old contract authorizes library delivery only, never a newly selected project.
            if(!$chatVideo&&!$routeResponse&&$row['asset_id']===null&&!vp3_phone_sql_v1($pdo,
                'SELECT 1 FROM vp3_phone_project_deliveries_v1 WHERE submission_id=? AND owner_user_id=?',[$id,$owner])->fetchColumn())
                vp3_phone_project_intent_v1($pdo,$device,$id,0);
            $hashes=json_decode($row['hashes'],true,512,JSON_THROW_ON_ERROR); $next=count($hashes);
            $digest=hash('sha256',$chunk);
            if ($index>$next || ($index<$next && !hash_equals($hashes[$index],$digest))) throw new RuntimeException('Phone upload changed.',409);
            if ($index<$next) return ['next_index'=>$next,'submitted'=>$row['asset_id']!==null]
                +($routeResponse&&$row['asset_id']!==null?['routing'=>vp3_phone_project_delivery_v1($pdo,$owner,$id)]:[]);
            if ($row['asset_id']!==null) throw new RuntimeException('Media already submitted.',409);
            vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_media_chunks_v1(submission_id,chunk_index,contents) VALUES(?,?,?)',[$id,$index,$chunk]);
            $hashes[]=$digest; $next++;
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_submissions_v1 SET hashes=? WHERE id=?',[json_encode($hashes,JSON_THROW_ON_ERROR),$id]);
            if ($next===$parts) {
                require_once __DIR__.'/phone-recording-media-v1.php';
                require_once __DIR__.'/phone-tracking-chat-v1.php';
                $root=media_studio_ensure_user_root($owner);
                $filename='companion-'.$id.'.'.media_studio_extension_for_mime($mime);
                $part=$root.'/companion-'.$id.'.part';
                $out=fopen($part,'wb');
                if (!$out) throw new RuntimeException('Private media storage unavailable.',503);
                try {
                    chmod($part,0600);
                    for ($i=0;$i<$parts;$i++) {
                        $bytes=vp3_phone_sql_v1($pdo,'SELECT contents FROM vp3_phone_media_chunks_v1 WHERE submission_id=? AND chunk_index=?',[$id,$i])->fetchColumn();
                        if (!is_string($bytes) || fwrite($out,$bytes)!==strlen($bytes)) throw new RuntimeException('Incomplete media file.',503);
                    }
                    if (ftell($out)!==$size || !fflush($out)) throw new RuntimeException('Incomplete media file.',503);
                    fclose($out);$out=null;
                    if ($type==='video') vp3_phone_record_validate_media_v1($part,$mime);
                    else {
                        $image=@getimagesize($part);
                        if (!$image || ($image['mime']??'')!==$mime || min($image[0],$image[1])<1
                            || max($image[0],$image[1])>16384 || $image[0]*$image[1]>64000000)
                            throw new RuntimeException('Choose a complete photo up to 64 megapixels.',422);
                    }
                    $relative='private/user-media/'.$owner.'/'.$filename;
                    // Holder submissions create only a private asset and receipt, without owner-side tools or AI work.
                    vp3_phone_sql_v1($pdo,"INSERT INTO user_media_assets(user_id,media_type,title,mime_type,file_path,file_size,duration_seconds,source,created_at,updated_at) VALUES(?,?,?,?,?,?,?,'phone_companion',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)",
                        [$owner,$type,$title,$mime,$relative,$size,$duration]);
                    $asset=(int)$pdo->lastInsertId();
                    if ($chatVideo) {
                        $label=vp3_phone_chat_label_v1(['name'=>$device['device_name']]);
                        $answer=$label.' sent a video.'.($caption!==''?"\n".$caption:'');
                        $receipt=vp3_phone_chat_store_v1($pdo,$owner,$agent,$cid,'',$answer,'chatvideo',null,null,(string)$asset);
                        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_submissions_v1 SET asset_id=?,receipt_id=? WHERE id=?',[$asset,$receipt['assistant_message_id'],$id]);
                    } else {
                        $routing=vp3_phone_project_publish_v1($pdo,$device,$id,$asset,$type,$title,(float)$duration);
                        vp3_phone_sql_v1($pdo,'UPDATE user_media_assets SET metadata_json=? WHERE id=? AND user_id=?',
                            [json_encode(['phone_project_routing_v1'=>$routing],JSON_THROW_ON_ERROR),$asset,$owner]);
                        require_once __DIR__.'/agent-video-specialist-v1.php';
                        $receipt=vp3_video_specialist_receive_v1($pdo,$owner,$agent,$cid,$device['device_name'],$type,$title,$asset,$routing);
                        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_submissions_v1 SET asset_id=?,receipt_id=? WHERE id=?',[$asset,$receipt['assistant_message_id'],$id]);
                        vp3_phone_owner_activity_notice_v1($pdo,$owner,$device['id'],'editor','submission:'.$id,vp3_phone_notification_editor_target_v1($pdo,$owner,$id,$asset),time());
                    }
                    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_chunks_v1 WHERE submission_id=?',[$id]);
                    if (!rename($part,$root.'/'.$filename)) throw new RuntimeException('Could not save media.',503);
                    $published=$root.'/'.$filename;
                    if ($type==='video') vp3_scene_queue_v1($pdo,'upload',$id,$device,$agent,$cid,25);
                    if (!$chatVideo) {
                        vp3_phone_media_retake_complete_v1($pdo,$device,$id,$asset,$retake);
                        vp3_production_complete_v1($pdo,$device,$id,$asset);
                    }
                } finally {
                    if (is_resource($out)) fclose($out);
                    if (is_file($part)) unlink($part);
                }
            }
            return ['next_index'=>$next,'submitted'=>$next===$parts]
                +($routeResponse&&$next===$parts?['routing'=>vp3_phone_project_delivery_v1($pdo,$owner,$id)]:[]);
        });
    } catch (Throwable $error) {
        if ($published && is_file($published)) unlink($published);
        throw $error;
    }
}

function vp3_phone_media_upload_v1(PDO $pdo,string $token,array $post,array $files): array
{
    if (($post['action']??null)!=='media_submit_chunk' || array_keys($files)!==['chunk']) throw new RuntimeException('Invalid phone upload.',422);
    unset($post['action']); $file=$files['chunk'];
    if (!is_array($file) || ($file['error']??null)!==UPLOAD_ERR_OK || !is_string($file['tmp_name']??null)
        || !is_uploaded_file($file['tmp_name']) || (int)($file['size']??0)<1 || (int)$file['size']>VP3_PHONE_RECORD_CHUNK_V1)
        throw new RuntimeException('Media chunk unavailable.',413);
    $chunk=file_get_contents($file['tmp_name'],false,null,0,VP3_PHONE_RECORD_CHUNK_V1+1);
    if (!is_string($chunk) || strlen($chunk)!==(int)$file['size']) throw new RuntimeException('Incomplete media chunk.',422);
    return vp3_phone_media_chunk_v1($pdo,$token,$post,$chunk);
}

/** Read a holder's own native receipt/progress; never grants owner media access. */
function vp3_phone_media_status_v1(PDO $pdo,string $token,array $input): array
{
    if(array_diff(array_keys($input),['device_id','generation','submission_id','editor_revision','route_revision','total_bytes','mime_type','title','duration_seconds','retake_request_ref','assignment_ref','assignment_revision']))throw new RuntimeException('Invalid media fields.',422);
    $id=vp3_phone_camera_id_v1($input['submission_id']??null);
    if(!is_int($input['editor_revision']??null)||!is_int($input['route_revision']??null)||$input['route_revision']<0)throw new RuntimeException('Invalid media revision.',422);
    $hint=vp3_phone_record_device_hint_v1($pdo,$token);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$hint,$input,$id):array{
        $owner=(int)$hint['owner_user_id'];vp3_phone_account_v1($pdo,$owner,true);
        $device=vp3_phone_row_v1($pdo,$owner,$hint['id']);
        if(($input['device_id']??null)!==$device['id']||!hash_equals($device['token_hash'],$hint['token_hash'])
            ||$device['device_status']!=='approved'||(int)$device['expires_at']<=time())throw new RuntimeException('Phone unavailable.',403);
        vp3_phone_generation_v1($device,$input);
        if(!vp3_phone_editor_ready_v1($pdo))throw new RuntimeException('Upgrade required.',503);
        $editor=vp3_phone_editor_view_v1($pdo,$device);
        if(!$editor['enabled'])throw new RuntimeException('Editor uploads are disabled for this phone.',403);
        if($editor['revision']!==$input['editor_revision'])throw new RuntimeException('Editor permission changed. Save a copy or discard this draft.',409);
        require_once __DIR__.'/paired-phone-agent-v1.php';
        $thread=vp3_paired_phone_thread_v1($pdo,$device);
        if(!vp3_phone_camera_scope_v1($pdo,$owner,(int)$thread['agent_id'],(int)$thread['conversation_id']))throw new RuntimeException('Private phone conversation unavailable.',403);
        $row=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_submissions_v1 WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        if($row&&((int)$row['owner_user_id']!==$owner||$row['device_id']!==$device['id']||(int)$row['generation']!==(int)$device['generation']
            ||(int)$row['agent_id']!==(int)$thread['agent_id']||(int)$row['conversation_id']!==(int)$thread['conversation_id']))throw new RuntimeException('Phone submission changed.',409);
        $size=filter_var($input['total_bytes']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>VP3_PHONE_RECORD_MAX_V1]]);
        $duration=filter_var($input['duration_seconds']??null,FILTER_VALIDATE_FLOAT);$mime=$input['mime_type']??null;
        if($size===false||!in_array($mime,['image/jpeg','image/png','image/webp','video/mp4','video/webm','video/quicktime'],true)
            ||!is_string($input['title']??null)||$duration===false||!is_finite($duration)||$duration<0||$duration>86400)throw new RuntimeException('Invalid media descriptor.',422);
        $title=trim(mb_substr($input['title'],0,190));if($title==='')$title='Phone '.(str_starts_with($mime,'image/')?'photo':'video');
        if(str_starts_with($mime,'image/'))$duration=0;
        $retakeRef=array_key_exists('retake_request_ref',$input)?vp3_phone_camera_id_v1($input['retake_request_ref']):null;
        $assignmentRef=array_key_exists('assignment_ref',$input)?vp3_phone_camera_id_v1($input['assignment_ref']):null;
        $assignmentVersion=$input['assignment_revision']??0;
        if(!is_int($assignmentVersion)||$assignmentVersion<0||($assignmentRef===null)!==($assignmentVersion===0)||$retakeRef&&$assignmentRef)throw new RuntimeException('Invalid capture assignment.',422);
        vp3_phone_media_retake_binding_v1($pdo,$owner,$id,$retakeRef);
        vp3_production_upload_binding_v1($pdo,$owner,$id,$assignmentRef);
        if($assignmentRef)vp3_production_upload_grant_v1($pdo,$device,$assignmentRef,$assignmentVersion,$id,str_starts_with($mime,'image/')?'photo':'video',false);
        if($retakeRef)vp3_phone_media_retake_grant_v1($pdo,$device,$retakeRef,$id,str_starts_with($mime,'image/')?'photo':'video',false);
        $descriptor=[$device['id'],(int)$device['generation'],$editor['revision'],$size,$mime,$title,$duration];
        $signature=hash('sha256',json_encode([...$descriptor,$input['route_revision'],...($retakeRef?[$retakeRef]:[]),...($assignmentRef?['assignment',$assignmentRef,$assignmentVersion]:[])],JSON_THROW_ON_ERROR));
        $legacy=hash('sha256',json_encode($descriptor,JSON_THROW_ON_ERROR));
        if($row&&!hash_equals($row['signature'],$signature)&&!(!$retakeRef&&!$assignmentRef&&$input['route_revision']===0&&hash_equals($row['signature'],$legacy)))throw new RuntimeException('The saved file descriptor changed.',409);
        $changed=!$retakeRef&&!$assignmentRef&&$editor['destination']['revision']!==$input['route_revision'];
        if(!$row||($row['asset_id']===null&&(int)$row['expires_at']<=time()))return ['next_index'=>0,'submitted'=>false,'stage'=>'not_started','chunk_hashes'=>[],'destination_changed'=>$changed];
        $submitted=$row['asset_id']!==null;
        return ['next_index'=>count(json_decode($row['hashes'],true,512,JSON_THROW_ON_ERROR)),'submitted'=>$submitted,
            'stage'=>$submitted?'received':'uploading','chunk_hashes'=>json_decode($row['hashes'],true,512,JSON_THROW_ON_ERROR),'destination_changed'=>$changed]
            +($submitted?['routing'=>vp3_phone_project_delivery_v1($pdo,$owner,$id)]:[]);
    });
}

function vp3_phone_media_discard_v1(PDO $pdo,string $token,array $input): array
{
    if (array_diff(array_keys($input),['device_id','generation','submission_id'])) throw new RuntimeException('Invalid media fields.',422);
    $id=vp3_phone_camera_id_v1($input['submission_id']??null);
    $hint=vp3_phone_record_device_hint_v1($pdo,$token);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$hint,$input,$id):array {
        $owner=(int)$hint['owner_user_id'];vp3_phone_account_v1($pdo,$owner,true);
        $device=vp3_phone_row_v1($pdo,$owner,$hint['id']);
        if (($input['device_id']??null)!==$device['id'] || !hash_equals($device['token_hash'],$hint['token_hash'])
            || $device['device_status']!=='approved' || (int)$device['expires_at']<=time()) throw new RuntimeException('Phone unavailable.',403);
        vp3_phone_generation_v1($device,$input);
        if (!vp3_phone_media_ready_v1($pdo)) throw new RuntimeException('Upgrade required.',503);
        $row=vp3_phone_sql_v1($pdo,'SELECT owner_user_id,device_id,asset_id FROM vp3_phone_media_submissions_v1 WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];
        if ((int)$row['owner_user_id']!==$owner || $row['device_id']!==$device['id']) throw new RuntimeException('Phone unavailable.',403);
        if ($row['asset_id']===null) {
            vp3_phone_media_retake_discard_v1($pdo,$owner,$id);
            vp3_production_discard_v1($pdo,$owner,$id);
            vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_chunks_v1 WHERE submission_id=?',[$id]);
            vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_submissions_v1 WHERE id=?',[$id]);
        }
        return [];
    });
}

function vp3_phone_media_announcements_v1(PDO $pdo,int $owner,int $agent,int $cid,bool $claim): array
{
    if (!vp3_phone_media_ready_v1($pdo)) return [];
    $rows=vp3_phone_sql_v1($pdo,'SELECT t.*,s.id AS submission_id FROM vp3_phone_chat_turns_v1 t JOIN vp3_phone_media_submissions_v1 s ON s.receipt_id=t.assistant_message_id WHERE s.owner_user_id=? AND s.agent_id=? AND s.conversation_id=? AND s.asset_id IS NOT NULL AND s.announced=0 ORDER BY t.assistant_message_id LIMIT 10',[$owner,$agent,$cid])->fetchAll(PDO::FETCH_ASSOC);
    if (!$claim) return $rows;
    require_once __DIR__.'/agent-video-specialist-v1.php';
    $updates=[];
    foreach ($rows as $row) {
        if ($row['map_link']!=='chatvideo') {
            array_push($updates,...vp3_top_of_mind_video_updates_v1($pdo,$owner,$agent,$cid,[$row]));
            continue;
        }
        try {
            vp3_private_owner_chat_scope_v1($pdo,['id'=>$owner],$agent,$cid,false,true);
            $asset=vp3_phone_chat_video_asset_v1($pdo,$owner,$agent,$cid,(int)$row['assistant_message_id']);
            if ($asset) $updates[]=vp3_phone_chat_announcement_v1($row)+['actions'=>[['type'=>'phone_chat_video','asset_id'=>$asset]]];
        } catch (Vp3PrivateOwnerChatExceptionV1) {}
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_submissions_v1 SET announced=1 WHERE id=? AND owner_user_id=?',[$row['submission_id'],$owner]);
    }
    return $updates;
}
