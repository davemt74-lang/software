<?php
declare(strict_types=1);

require_once __DIR__.'/media-studio-v86.php';
require_once __DIR__.'/video-project-state-v1.php';

/** Review is a receipt-backed workflow, separate from asset ownership or timeline edits. */
function vp3_phone_media_review_schema_v1(PDO $pdo,string $options): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_media_reviews_v1 (
        asset_id BIGINT UNSIGNED PRIMARY KEY,review_ref CHAR(32) NOT NULL UNIQUE,
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,
        source_binding CHAR(64) NOT NULL,source_json TEXT NOT NULL,root_asset_id BIGINT UNSIGNED NOT NULL,parent_asset_id BIGINT UNSIGNED NULL,
        state VARCHAR(24) NOT NULL,revision INT NOT NULL,updated_epoch BIGINT NOT NULL,
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_media_retakes_v1 (
        request_ref CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,
        asset_id BIGINT UNSIGNED NOT NULL,credential_hash CHAR(64) NOT NULL,source_binding CHAR(64) NOT NULL,
        editor_revision INT NOT NULL,review_revision INT NOT NULL,project_id BIGINT UNSIGNED NULL,note TEXT NOT NULL,
        state VARCHAR(16) NOT NULL,submission_id CHAR(32) NULL,completed_asset_id BIGINT UNSIGNED NULL,
        created_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,
        FOREIGN KEY(asset_id) REFERENCES vp3_phone_media_reviews_v1(asset_id) ON DELETE CASCADE
    )".$options);
    // Discarded attempts are tombstones: delayed chunks can never rebind a request.
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_media_retake_uploads_v1 (
        submission_id CHAR(32) PRIMARY KEY,request_ref CHAR(32) NOT NULL,state VARCHAR(16) NOT NULL,
        FOREIGN KEY(request_ref) REFERENCES vp3_phone_media_retakes_v1(request_ref) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_media_review_events_v1 (
        operation_id CHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,asset_id BIGINT UNSIGNED NOT NULL,
        signature CHAR(64) NOT NULL,action VARCHAR(24) NOT NULL,revision INT NOT NULL,created_epoch BIGINT NOT NULL,
        FOREIGN KEY(asset_id) REFERENCES vp3_phone_media_reviews_v1(asset_id) ON DELETE CASCADE
    )".$options);
}

function vp3_phone_media_review_ready_v1(PDO $pdo): bool
{
    foreach(['reviews','retakes','retake_uploads','review_events'] as $name)
        if(!schema_metadata_table_exists($pdo,'vp3_phone_media_'.$name.'_v1'))return false;
    return true;
}

/** A real private Chat receipt, its native phone source and the actual file must still agree. */
function vp3_phone_media_review_source_v1(PDO $pdo,int $owner,int $asset): array
{
    foreach(['user_media_assets','vp3_phone_chat_turns_v1','chat_messages','chat_conversations'] as $table)
        if(!schema_metadata_table_exists($pdo,$table))throw new RuntimeException('Submitted media unavailable.',404);
    $a=vp3_phone_sql_v1($pdo,'SELECT * FROM user_media_assets WHERE id=? AND user_id=?',[$asset,$owner])->fetch(PDO::FETCH_ASSOC);
    $root=realpath(media_studio_user_root($owner));
    $path=$a?realpath(STONEFELLOW_ROOT.'/'.ltrim((string)$a['file_path'],'/')):false;
    // Publication/cron callers need no web URL formatter or browser session.
    if(!$a||!in_array($a['media_type'],['photo','video'],true)||!is_string($root)||!is_string($path)
        ||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_file($path)||filesize($path)<=0)
        throw new RuntimeException('Submitted media unavailable.',404);
    if($a['source']==='phone_companion'){
        if(!schema_metadata_table_exists($pdo,'vp3_phone_media_submissions_v1'))throw new RuntimeException('Submitted media unavailable.',404);
        $s=vp3_phone_sql_v1($pdo,'SELECT id AS source_id,device_id,agent_id,conversation_id,receipt_id,signature FROM vp3_phone_media_submissions_v1 WHERE owner_user_id=? AND asset_id=?',[$owner,$asset])->fetch(PDO::FETCH_ASSOC);
        $link='phone_media';
    }elseif($a['source']==='phone_camera'){
        $s=schema_metadata_table_exists($pdo,'vp3_phone_camera_recordings_v1')&&schema_metadata_table_exists($pdo,'vp3_phone_camera_sessions_v1')?vp3_phone_sql_v1($pdo,"SELECT r.id AS source_id,s.device_id,s.agent_id,s.conversation_id,r.receipt_id,r.take_id AS signature
            FROM vp3_phone_camera_recordings_v1 r JOIN vp3_phone_camera_sessions_v1 s ON s.id=r.session_id
            WHERE s.owner_user_id=? AND r.asset_id=? AND r.state='submitted'",[$owner,$asset])->fetch(PDO::FETCH_ASSOC):false;
        $link='camera_clip';
        // The camera session may be cleaned up after submission. A source witness
        // frozen during native publication still requires the real private Chat
        // receipt and original private asset; it grants no live camera authority.
        if(!$s&&vp3_phone_media_review_ready_v1($pdo)){
            $w=vp3_phone_sql_v1($pdo,'SELECT source_json FROM vp3_phone_media_reviews_v1 WHERE owner_user_id=? AND asset_id=?',[$owner,$asset])->fetchColumn();
            $saved=is_string($w)?json_decode($w,true):null;
            if(is_array($saved)&&!array_diff(['source_id','device_id','agent_id','conversation_id','receipt_id','signature'],array_keys($saved)))$s=$saved;
        }
    }else $s=false;
    if(!$s||!vp3_phone_camera_scope_v1($pdo,$owner,(int)$s['agent_id'],(int)$s['conversation_id']))throw new RuntimeException('Private media receipt unavailable.',404);
    $t=vp3_phone_sql_v1($pdo,"SELECT t.assistant_message_id FROM vp3_phone_chat_turns_v1 t
        JOIN chat_messages m ON m.id=t.assistant_message_id AND m.conversation_id=t.conversation_id AND m.user_id=t.owner_user_id AND m.role='assistant'
        WHERE t.owner_user_id=? AND t.agent_id=? AND t.conversation_id=? AND t.assistant_message_id=? AND t.map_link=? AND t.map_device_id=?",
        [$owner,(int)$s['agent_id'],(int)$s['conversation_id'],(int)$s['receipt_id'],$link,(string)$asset])->fetchColumn();
    if(!$t)throw new RuntimeException('Private media receipt unavailable.',404);
    $s['binding']=hash('sha256',json_encode([$owner,$asset,$a['source'],$a['file_path'],(int)$a['file_size'],$a['mime_type'],$s['source_id'],$s['device_id'],(int)$s['agent_id'],(int)$s['conversation_id'],(int)$s['receipt_id'],$s['signature']],JSON_THROW_ON_ERROR));
    return $s+['asset'=>$a];
}

function vp3_phone_media_review_row_v1(PDO $pdo,int $owner,int $asset): ?array
{
    $r=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_reviews_v1 WHERE owner_user_id=? AND asset_id=?',[$owner,$asset])->fetch(PDO::FETCH_ASSOC);
    return $r?:null;
}

/** Source validation is read-only; legacy binding is an explicit owner action. */
function vp3_phone_media_review_thread_v1(PDO $pdo,array $device): ?array
{
    if(!schema_metadata_table_exists($pdo,'vp3_paired_phone_threads_v1'))return null;
    $row=vp3_phone_sql_v1($pdo,'SELECT agent_id,conversation_id FROM vp3_paired_phone_threads_v1 WHERE owner_user_id=? AND device_id=?',[(int)$device['owner_user_id'],$device['id']])->fetch(PDO::FETCH_ASSOC);
    return $row?:null;
}

/** Called in the native publication transaction. Older installs safely omit the optional hook. */
function vp3_phone_media_review_receive_v1(PDO $pdo,array $device,int $asset,?array $parent=null): void
{
    if(!vp3_phone_media_review_ready_v1($pdo))return;
    $owner=(int)$device['owner_user_id'];$source=vp3_phone_media_review_source_v1($pdo,$owner,$asset);
    if(vp3_phone_media_review_row_v1($pdo,$owner,$asset))return;
    $witness=array_intersect_key($source,array_fill_keys(['source_id','device_id','agent_id','conversation_id','receipt_id','signature'],true));
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_media_reviews_v1(asset_id,review_ref,owner_user_id,device_id,credential_hash,source_binding,source_json,root_asset_id,parent_asset_id,state,revision,updated_epoch)
        VALUES(?,?,?,?,?,?,?,?,?,'received',0,?)",[$asset,bin2hex(random_bytes(16)),$owner,$device['id'],$device['token_hash'],$source['binding'],json_encode($witness,JSON_THROW_ON_ERROR),(int)($parent['root_asset_id']??$asset),$parent['asset_id']??null,time()]);
}

function vp3_phone_media_review_request_v1(PDO $pdo,int $owner,int $asset): ?array
{
    $r=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_retakes_v1 WHERE owner_user_id=? AND asset_id=? ORDER BY review_revision DESC LIMIT 1',[$owner,$asset])->fetch(PDO::FETCH_ASSOC);
    return $r?:null;
}

function vp3_phone_media_review_state_v1(array $row,?array $request): string
{
    if($row['state']==='retake_requested'&&$request&&$request['state']==='pending'&&(int)$request['expires_epoch']<=time())return 'retake_expired';
    return $row['state'];
}

function vp3_phone_media_retake_cancel_v1(PDO $pdo,int $owner,array $request): void
{
    if($request['submission_id']!==null){
        vp3_phone_media_retake_discard_v1($pdo,$owner,$request['submission_id']);
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_chunks_v1 WHERE submission_id=?',[$request['submission_id']]);
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_phone_media_submissions_v1 WHERE id=? AND owner_user_id=? AND asset_id IS NULL',[$request['submission_id'],$owner]);
    }
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_media_retakes_v1 SET state='cancelled' WHERE request_ref=? AND owner_user_id=?",[$request['request_ref'],$owner]);
}

function vp3_phone_media_review_view_v1(PDO $pdo,int $owner,array $source,?array $row,bool $holder=false,bool $includeVersions=true): array
{
    $asset=(int)$source['asset']['id'];$request=$row?vp3_phone_media_review_request_v1($pdo,$owner,$asset):null;
    if($row&&!hash_equals($row['source_binding'],$source['binding']))throw new RuntimeException('Media source changed.',409);
    $state=$row?vp3_phone_media_review_state_v1($row,$request):'received';
    $out=['review_ref'=>$row['review_ref']??'','state'=>$state,'revision'=>(int)($row['revision']??0),
        'title'=>(string)$source['asset']['title'],'media_type'=>$source['asset']['media_type'],
        'updated_epoch'=>(int)($row['updated_epoch']??0),'parent_ref'=>'','versions'=>[],
        'retake'=>null];
    if($request)$out['retake']=['request_ref'=>$request['request_ref'],'state'=>$request['state']==='pending'&&(int)$request['expires_epoch']<=time()?'expired':$request['state'],
        'instructions'=>$request['note'],'expires_epoch'=>(int)$request['expires_epoch']];
    if($out['retake']&&$out['retake']['state']==='pending'){
        $d=vp3_phone_row_v1($pdo,$owner,$source['device_id']);$editor=vp3_phone_editor_view_v1($pdo,$d);
        if(!$editor['enabled']||(int)$request['editor_revision']!==$editor['revision']||!hash_equals($request['credential_hash'],$d['token_hash']))$out['retake']['state']='permission_changed';
    }
    $out['has_history']=$row&&(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_phone_media_reviews_v1 WHERE owner_user_id=? AND root_asset_id=?',[$owner,(int)$row['root_asset_id']])->fetchColumn()>1;
    if($row&&$includeVersions){
        $versions=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_reviews_v1 WHERE owner_user_id=? AND root_asset_id=? ORDER BY asset_id LIMIT 50',[$owner,(int)$row['root_asset_id']])->fetchAll(PDO::FETCH_ASSOC);
        foreach($versions as $v){
            if($holder&&($v['device_id']!==$row['device_id']||!hash_equals($v['credential_hash'],$row['credential_hash'])))continue;
            try{$s=vp3_phone_media_review_source_v1($pdo,$owner,(int)$v['asset_id']);if(!hash_equals($v['source_binding'],$s['binding']))continue;}catch(RuntimeException){continue;}
            $version=['review_ref'=>$v['review_ref'],'title'=>$s['asset']['title'],'state'=>vp3_phone_media_review_state_v1($v,vp3_phone_media_review_request_v1($pdo,$owner,(int)$v['asset_id']))];
            if(!$holder)$version+=['asset_id'=>(int)$v['asset_id'],'media_url'=>media_studio_asset_url((int)$v['asset_id']),
                'agent_id'=>(int)$s['agent_id'],'conversation_id'=>(int)$s['conversation_id'],'message_id'=>(int)$s['receipt_id']];
            $out['versions'][]=$version;
            if((int)$v['asset_id']===(int)$row['parent_asset_id'])$out['parent_ref']=$v['review_ref'];
        }
    }
    if(!$holder){
        $device=vp3_phone_row_v1($pdo,$owner,$source['device_id']);$access=vp3_phone_editor_view_v1($pdo,$device);
        $out+=['asset_id'=>$asset,'agent_id'=>(int)$source['agent_id'],'conversation_id'=>(int)$source['conversation_id'],'message_id'=>(int)$source['receipt_id'],
            'duration_ms'=>(int)round(1000 * (float)($source['asset']['duration_seconds'] ?? 0)),
            'media_url'=>media_studio_asset_url($asset),'can_request'=>$access['enabled']&&!in_array($state,['retake_requested','approved','new_take_received'],true),
            'can_replace'=>$state==='approved'&&(int)($row['parent_asset_id']??0)>0];
    }
    return $out;
}

/** All mutations lock account first; nonce + expected revision fence retries and concurrent tabs. */
function vp3_phone_media_review_owner_v1(PDO $pdo,int $owner,string $action,array $input,callable $authority): array
{
    $allowed=['asset_id','agent_id','conversation_id','message_id'];
    if($action!=='media_review_get')$allowed=[...$allowed,'operation_id','expected_revision','instructions','preview_digest','project_revision'];
    if(array_diff(array_keys($input),$allowed)||!is_int($input['asset_id']??null)||$input['asset_id']<1
        ||!is_int($input['agent_id']??null)||!is_int($input['conversation_id']??null)||!is_int($input['message_id']??null))throw new RuntimeException('Choose a saved phone media receipt.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$action,$input,$authority):array{
        vp3_phone_account_v1($pdo,$owner,true);$authority();
        if(!vp3_phone_media_review_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for media reviews.',503);
        $asset=$input['asset_id'];$s=vp3_phone_media_review_source_v1($pdo,$owner,$asset);
        foreach(['agent_id','conversation_id','message_id'] as $key)if($input[$key] !== (int)$s[$key==='message_id'?'receipt_id':$key])throw new RuntimeException('Private media context changed.',403);
        $row=vp3_phone_media_review_row_v1($pdo,$owner,$asset);
        if($row&&!hash_equals($row['source_binding'],$s['binding']))throw new RuntimeException('Media source changed.',409);
        if($action==='media_review_get')return ['review'=>vp3_phone_media_review_view_v1($pdo,$owner,$s,$row)];
        $op=vp3_phone_camera_id_v1($input['operation_id']??null);
        if(!is_int($input['expected_revision']??null)||$input['expected_revision']<0)throw new RuntimeException('Invalid review revision.',422);
        $sig=hash('sha256',json_encode([$action,$input],JSON_THROW_ON_ERROR));
        $event=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_review_events_v1 WHERE operation_id=?',[$op])->fetch(PDO::FETCH_ASSOC);
        if($event){
            if((int)$event['owner_user_id']!==$owner||(int)$event['asset_id']!==$asset||!hash_equals($event['signature'],$sig))throw new RuntimeException('Review operation changed.',409);
            return ['review'=>vp3_phone_media_review_view_v1($pdo,$owner,$s,$row),'replayed'=>true];
        }
        if($input['expected_revision']!==(int)($row['revision']??0))throw new RuntimeException('This review changed. Refresh it before choosing an action.',409);
        $device=vp3_phone_row_v1($pdo,$owner,$s['device_id']);
        if(!$row){vp3_phone_media_review_receive_v1($pdo,$device,$asset);$row=vp3_phone_media_review_row_v1($pdo,$owner,$asset);}
        $request=vp3_phone_media_review_request_v1($pdo,$owner,$asset);$state=vp3_phone_media_review_state_v1($row,$request);
        if($action==='media_review_replace_preview')return ['review'=>vp3_phone_media_review_view_v1($pdo,$owner,$s,$row),'preview'=>vp3_phone_media_review_plan_v1($pdo,$owner,$s,$row)['preview']];
        $next=match($action){'media_review_mark'=>'reviewed','media_review_approve'=>'approved','media_review_retake'=>'retake_requested','media_review_cancel'=>'reviewed','media_review_replace'=>'approved',default=>throw new RuntimeException('Unknown review action.',422)};
        if($action==='media_review_replace'){
            $plan=vp3_phone_media_review_plan_v1($pdo,$owner,$s,$row);
            if(($input['preview_digest']??'')!==$plan['preview']['digest']||($input['project_revision']??'')!==$plan['preview']['project_revision'])throw new RuntimeException('Timeline changed. Preview the replacement again.',409);
            vp3_video_project_write_v1($pdo,$owner,$plan['project']['project_id'],$plan['project']['title'],$plan['project']['settings'],$plan['timeline'],$plan['project']['revision']);
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_project_deliveries_v1 SET state='project_media',clip_id='' WHERE owner_user_id=? AND submission_id=?",[$owner,$plan['parent_submission']]);
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_project_deliveries_v1 SET state='timeline_added',clip_id=? WHERE owner_user_id=? AND submission_id=?",[$plan['preview']['clip_id'],$owner,$s['source_id']]);
            foreach([[(int)$row['parent_asset_id'],$plan['parent_submission']],[$asset,$s['source_id']]] as [$id,$submission]){
                $metadata=json_decode((string)vp3_phone_sql_v1($pdo,'SELECT metadata_json FROM user_media_assets WHERE id=? AND user_id=?',[$id,$owner])->fetchColumn(),true);
                if(!is_array($metadata))$metadata=[];$metadata['phone_project_routing_v1']=vp3_phone_project_delivery_v1($pdo,$owner,$submission);
                vp3_phone_sql_v1($pdo,'UPDATE user_media_assets SET metadata_json=? WHERE id=? AND user_id=?',[json_encode($metadata,JSON_THROW_ON_ERROR),$id,$owner]);
            }
        }elseif($action==='media_review_retake'){
            $note=$input['instructions']??null;
            if(!is_string($note)||trim($note)===''||mb_strlen($note)>1000||strlen($note)>4000)throw new RuntimeException('Enter retake instructions up to 1,000 characters.',422);
            $editor=vp3_phone_editor_view_v1($pdo,$device);
            if(!$editor['enabled']||!hash_equals($row['credential_hash'],$device['token_hash']))throw new RuntimeException('Enable Editor uploads for this same phone before requesting a retake.',403);
            if(!vp3_paired_phone_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for media reviews.',503);
            $thread=vp3_phone_media_review_thread_v1($pdo,$device);
            if(!$thread){vp3_paired_phone_bind_v1($pdo,$device['id'],$owner,(int)$s['agent_id'],(int)$s['conversation_id']);$thread=vp3_phone_media_review_thread_v1($pdo,$device);}
            if(!$thread||(int)$thread['agent_id']!==(int)$s['agent_id']||(int)$thread['conversation_id']!==(int)$s['conversation_id'])throw new RuntimeException('The phone moved to another private conversation. Open its current Chat.',409);
            if(in_array($state,['retake_requested','approved','new_take_received'],true))throw new RuntimeException('Review the current take or cancel the pending request first.',409);
            $routing=$s['asset']['source']==='phone_companion'?vp3_phone_project_delivery_v1($pdo,$owner,$s['source_id']):['project_id'=>0];
            vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_media_retakes_v1(request_ref,owner_user_id,device_id,asset_id,credential_hash,source_binding,editor_revision,review_revision,project_id,note,state,created_epoch,expires_epoch)
                VALUES(?,?,?,?,?,?,?,?,?,?,'pending',?,?)",[bin2hex(random_bytes(16)),$owner,$device['id'],$asset,$device['token_hash'],$s['binding'],$editor['revision'],(int)$row['revision']+1,$routing['project_id']?:null,trim($note),time(),time()+7*86400]);
        }elseif($action==='media_review_cancel'){
            if(!$request||$request['state']!=='pending')throw new RuntimeException('No pending retake to cancel.',409);
            vp3_phone_media_retake_cancel_v1($pdo,$owner,$request);
        }elseif($state==='retake_requested'||$state==='new_take_received'||$state==='approved')throw new RuntimeException('Review the newest take or cancel the pending retake first.',409);
        if($state==='retake_expired'&&!in_array($action,['media_review_retake','media_review_cancel','media_review_replace'],true))
            vp3_phone_media_retake_cancel_v1($pdo,$owner,$request);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_reviews_v1 SET state=?,revision=revision+1,updated_epoch=? WHERE asset_id=? AND owner_user_id=?',[$next,time(),$asset,$owner]);
        $row=vp3_phone_media_review_row_v1($pdo,$owner,$asset);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_media_review_events_v1(operation_id,owner_user_id,asset_id,signature,action,revision,created_epoch) VALUES(?,?,?,?,?,?,?)',[$op,$owner,$asset,$sig,$action,(int)$row['revision'],time()]);
        $source=['type'=>'media_review','id'=>$row['review_ref'],'revision'=>(int)$row['revision'],'expires_epoch'=>time()+86400];
        if(hash_equals($row['credential_hash'],$device['token_hash'])&&vp3_phone_push_source_target_v1($pdo,$device,$source,time())!==null)
            vp3_phone_push_event_enqueue_v1($pdo,$device,$source,time());
        return ['review'=>vp3_phone_media_review_view_v1($pdo,$owner,$s,$row)];
    });
}

/** Revalidated for holder reads, push dispatch/open, and every retake chunk. */
function vp3_phone_media_review_holder_source_v1(PDO $pdo,array $device,string $ref): array
{
    require_once __DIR__.'/paired-phone-agent-v1.php';
    if(!vp3_phone_media_review_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for media reviews.',503);
    $r=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_reviews_v1 WHERE review_ref=? AND owner_user_id=? AND device_id=?',[$ref,(int)$device['owner_user_id'],$device['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$r||!hash_equals($r['credential_hash'],$device['token_hash'])||!vp3_phone_editor_view_v1($pdo,$device)['enabled'])throw new RuntimeException('Media review unavailable.',404);
    $s=vp3_phone_media_review_source_v1($pdo,(int)$device['owner_user_id'],(int)$r['asset_id']);
    if(!hash_equals($r['source_binding'],$s['binding']))throw new RuntimeException('Media review unavailable.',404);
    $thread=vp3_phone_media_review_thread_v1($pdo,$device);
    if(!$thread||(int)$thread['agent_id']!==(int)$s['agent_id']||(int)$thread['conversation_id']!==(int)$s['conversation_id'])throw new RuntimeException('Media review unavailable.',404);
    return ['row'=>$r,'source'=>$s];
}

function vp3_phone_media_review_holder_v1(PDO $pdo,string $token,string $action,array $input): array
{
    if(array_diff(array_keys($input),$action==='media_review_list'?['device_id','generation']:['device_id','generation','review_ref']))throw new RuntimeException('Invalid review fields.',422);
    $hint=vp3_phone_record_device_hint_v1($pdo,$token);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$hint,$action,$input):array{
        $owner=(int)$hint['owner_user_id'];vp3_phone_account_v1($pdo,$owner,true);$d=vp3_phone_row_v1($pdo,$owner,$hint['id']);
        if(($input['device_id']??null)!==$d['id']||$d['device_status']!=='approved'||(int)$d['expires_at']<=time()||!hash_equals($hint['token_hash'],$d['token_hash']))throw new RuntimeException('Phone unavailable.',403);
        vp3_phone_generation_v1($d,$input);
        if(!vp3_phone_media_review_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for media reviews.',503);
        if(!vp3_phone_editor_view_v1($pdo,$d)['enabled'])throw new RuntimeException('Editor uploads are disabled for this phone.',403);
        if($action==='media_review_list'){
            $refs=vp3_phone_sql_v1($pdo,'SELECT review_ref FROM vp3_phone_media_reviews_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? ORDER BY updated_epoch DESC,asset_id DESC LIMIT 30',[$owner,$d['id'],$d['token_hash']])->fetchAll(PDO::FETCH_COLUMN);$out=[];
            foreach($refs as $ref)try{$current=vp3_phone_media_review_holder_source_v1($pdo,$d,$ref);$out[]=vp3_phone_media_review_view_v1($pdo,$owner,$current['source'],$current['row'],true,false);}catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404,409],true))throw $e;}
            return ['reviews'=>$out];
        }
        $current=vp3_phone_media_review_holder_source_v1($pdo,$d,vp3_phone_camera_id_v1($input['review_ref']??null));
        if($action==='media_review_file')return ['asset'=>$current['source']['asset']];
        return ['review'=>vp3_phone_media_review_view_v1($pdo,$owner,$current['source'],$current['row'],true)];
    });
}

/** Removing a request field cannot relabel an already-bound or discarded take. */
function vp3_phone_media_retake_binding_v1(PDO $pdo,int $owner,string $submission,?string $ref): void
{
    if(!vp3_phone_media_review_ready_v1($pdo))return;
    $r=vp3_phone_sql_v1($pdo,'SELECT u.request_ref,u.state,r.owner_user_id FROM vp3_phone_media_retake_uploads_v1 u JOIN vp3_phone_media_retakes_v1 r ON r.request_ref=u.request_ref WHERE u.submission_id=?',[$submission])->fetch(PDO::FETCH_ASSOC);
    if($r&&((int)$r['owner_user_id']!==$owner||$r['request_ref']!==$ref||$r['state']==='discarded'))throw new RuntimeException('This retake upload was discarded or changed.',409);
}

function vp3_phone_media_retake_grant_v1(PDO $pdo,array $d,string $ref,string $submission,string $type,bool $bind): array
{
    if(!vp3_phone_media_review_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for retakes.',503);
    $r=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_retakes_v1 WHERE request_ref=? AND owner_user_id=? AND device_id=?',[$ref,(int)$d['owner_user_id'],$d['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$r||!hash_equals($r['credential_hash'],$d['token_hash']))throw new RuntimeException('Retake request unavailable.',404);
    $row=vp3_phone_media_review_row_v1($pdo,(int)$d['owner_user_id'],(int)$r['asset_id']);
    $s=vp3_phone_media_review_source_v1($pdo,(int)$d['owner_user_id'],(int)$r['asset_id']);
    if(!$row||!hash_equals($r['source_binding'],$s['binding'])||$s['asset']['media_type']!==$type)throw new RuntimeException('Retake media or source changed.',409);
    $thread=vp3_phone_media_review_thread_v1($pdo,$d);
    if(!$thread||(int)$thread['agent_id']!==(int)$s['agent_id']||(int)$thread['conversation_id']!==(int)$s['conversation_id'])throw new RuntimeException('Retake conversation changed.',409);
    vp3_production_retake_guard_v1($pdo,$d,(int)$row['root_asset_id']);
    if($r['state']==='completed'&&$r['submission_id']===$submission)return $r;
    if($r['state']==='completed')throw new RuntimeException('A replacement was already received for this request. Save a copy of this take.',409);
    if($r['state']!=='pending')throw new RuntimeException('This retake request was cancelled. Save a copy of this take.',409);
    if((int)$r['expires_epoch']<=time())throw new RuntimeException('This retake request expired. Ask the owner for another request.',409);
    if($row['state']!=='retake_requested')throw new RuntimeException('The owner already reviewed another take. Save a copy of this take.',409);
    if((int)$r['editor_revision']!==vp3_phone_editor_view_v1($pdo,$d)['revision'])throw new RuntimeException('Editor permission changed. Save a copy or discard this draft.',409);
    $attempt=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_media_retake_uploads_v1 WHERE submission_id=?',[$submission])->fetch(PDO::FETCH_ASSOC);
    if($attempt&&($attempt['request_ref']!==$ref||$attempt['state']==='discarded'))throw new RuntimeException('This retake upload was discarded or changed.',409);
    if($r['submission_id']!==null&&$r['submission_id']!==$submission)throw new RuntimeException('Another take is already uploading for this request.',409);
    if($bind){
        if(!$attempt&&(int)vp3_phone_sql_v1($pdo,'SELECT COUNT(*) FROM vp3_phone_media_retake_uploads_v1 WHERE request_ref=?',[$ref])->fetchColumn()>=20)
            throw new RuntimeException('Too many discarded uploads for this request. Ask the owner for another request.',429);
        if(!$attempt)vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_media_retake_uploads_v1(submission_id,request_ref,state) VALUES(?,?,'active')",[$submission,$ref]);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_retakes_v1 SET submission_id=? WHERE request_ref=?',[$submission,$ref]);
    }
    return $r;
}

function vp3_phone_media_retake_intent_v1(PDO $pdo,array $d,string $submission,array $r): void
{
    vp3_phone_sql_v1($pdo,"INSERT INTO vp3_phone_project_deliveries_v1(submission_id,owner_user_id,route_revision,project_id,auto_add,state,reason) VALUES(?,?,?,?,0,'pending','')",[$submission,(int)$d['owner_user_id'],(int)$r['review_revision'],$r['project_id']]);
}

function vp3_phone_media_retake_publish_v1(PDO $pdo,int $owner,string $submission): ?array
{
    if(!vp3_phone_media_review_ready_v1($pdo))return null;
    $r=vp3_phone_sql_v1($pdo,'SELECT r.* FROM vp3_phone_media_retake_uploads_v1 u JOIN vp3_phone_media_retakes_v1 r ON r.request_ref=u.request_ref WHERE u.submission_id=? AND r.owner_user_id=?',[$submission,$owner])->fetch(PDO::FETCH_ASSOC);
    if(!$r)return null;
    $state='library';$reason='';
    if((int)$r['project_id']>0){$state=vp3_video_project_row_v1($pdo,$owner,(int)$r['project_id'],true)?'project_media':'needs_review';if($state==='needs_review')$reason='project_unavailable';}
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_project_deliveries_v1 SET state=?,reason=? WHERE submission_id=? AND owner_user_id=?',[$state,$reason,$submission,$owner]);
    return vp3_phone_project_delivery_v1($pdo,$owner,$submission);
}

function vp3_phone_media_retake_complete_v1(PDO $pdo,array $d,string $submission,int $asset,?array $r): void
{
    $owner=(int)$d['owner_user_id'];$parent=$r?vp3_phone_media_review_row_v1($pdo,$owner,(int)$r['asset_id']):null;
    vp3_phone_media_review_receive_v1($pdo,$d,$asset,$parent);
    if(!$r)return;
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_media_retakes_v1 SET state='completed',completed_asset_id=? WHERE request_ref=?",[$asset,$r['request_ref']]);
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_media_retake_uploads_v1 SET state='completed' WHERE submission_id=?",[$submission]);
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_media_reviews_v1 SET state='new_take_received',revision=revision+1,updated_epoch=? WHERE asset_id=? AND owner_user_id=?",[time(),(int)$r['asset_id'],$owner]);
}

function vp3_phone_media_retake_discard_v1(PDO $pdo,int $owner,string $submission): void
{
    if(!vp3_phone_media_review_ready_v1($pdo))return;
    $r=vp3_phone_sql_v1($pdo,'SELECT r.* FROM vp3_phone_media_retake_uploads_v1 u JOIN vp3_phone_media_retakes_v1 r ON r.request_ref=u.request_ref WHERE u.submission_id=? AND r.owner_user_id=? AND u.state=\'active\'',[$submission,$owner])->fetch(PDO::FETCH_ASSOC);
    if(!$r)return;
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_media_retake_uploads_v1 SET state='discarded' WHERE submission_id=?",[$submission]);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_media_retakes_v1 SET submission_id=NULL WHERE request_ref=? AND submission_id=? AND state=\'pending\'',[$r['request_ref'],$submission]);
}

/** Preview and commit recompute the same plan from current native sources and project revision. */
function vp3_phone_media_review_plan_v1(PDO $pdo,int $owner,array $s,array $row): array
{
    if($row['state']!=='approved'||!(int)$row['parent_asset_id']||$s['asset']['source']!=='phone_companion')throw new RuntimeException('Approve the new take before replacing a timeline clip.',409);
    $parent=vp3_phone_media_review_source_v1($pdo,$owner,(int)$row['parent_asset_id']);
    if($parent['asset']['source']!=='phone_companion'||$parent['asset']['media_type']!==$s['asset']['media_type'])throw new RuntimeException('The original has no replaceable project clip.',409);
    $delivery=vp3_phone_project_delivery_v1($pdo,$owner,$parent['source_id']);$child=vp3_phone_project_delivery_v1($pdo,$owner,$s['source_id']);
    if($delivery['state']!=='timeline_added'||$delivery['project_id']<1||$child['project_id']!==$delivery['project_id']||$child['state']!=='project_media')throw new RuntimeException('The original timeline clip is no longer available for replacement.',409);
    $project=vp3_video_project_row_v1($pdo,$owner,$delivery['project_id'],true);$snapshot=vp3_video_project_snapshot_v1($project);$clips=$snapshot['timeline'];$found=[];
    foreach($clips as $i=>$clip)if(($clip['id']??null)===$delivery['clip_id'])$found[]=$i;
    if(count($found)!==1)throw new RuntimeException('The original timeline clip changed. Review it in the editor.',409);
    $i=$found[0];$old=$clips[$i];
    if(($old['source_kind']??null)!=='asset'||(int)($old['source_id']??0)!==(int)$parent['asset']['id']||($old['locked']??false)||($old['lane_locked']??false)
        ||($old['media_type']??null)!==$s['asset']['media_type'])throw new RuntimeException('The original clip changed or is locked.',409);
    foreach(['start','duration','trim_start','trim_end'] as $key)if(!is_numeric($old[$key]??null)||!is_finite((float)$old[$key])||(float)$old[$key]<0)throw new RuntimeException('The original clip needs review in the editor.',409);
    $length=(float)$old['duration'];$trim=(float)$old['trim_end']-(float)$old['trim_start'];if($trim>0)$length=min($length,$trim);
    $duration=(float)$s['asset']['duration_seconds'];
    if($s['asset']['media_type']==='video'&&(!is_finite($duration)||$duration<=0))throw new RuntimeException('Confirm the new video duration in the editor before replacing this clip.',409);
    if($s['asset']['media_type']==='video')$length=min($length,$duration);
    if($length<.1||(float)$old['start']+$length>86400)throw new RuntimeException('Replacement duration needs review in the editor.',409);
    $clips[$i]=array_replace($old,['source_id'=>(int)$s['asset']['id'],'title'=>$s['asset']['title'],'duration'=>$length,'trim_start'=>0,'trim_end'=>0,
        'fade_in'=>min((float)($old['fade_in']??0),$length),'fade_out'=>min((float)($old['fade_out']??0),$length)]);
    $preview=['project_id'=>$snapshot['project_id'],'project_title'=>$snapshot['title'],'project_revision'=>$snapshot['revision'],
        'clip_id'=>$delivery['clip_id'],'original_title'=>$parent['asset']['title'],'new_title'=>$s['asset']['title'],
        'start'=>(float)$old['start'],'duration'=>$length,'original_duration'=>(float)$old['duration'],'trim_reset'=>true];
    $preview['digest']=hash('sha256',json_encode([$owner,(int)$s['asset']['id'],(int)$row['revision'],$parent['binding'],$s['binding'],$preview,$clips[$i]],JSON_THROW_ON_ERROR));
    return ['preview'=>$preview,'project'=>$snapshot,'timeline'=>$clips,'parent_submission'=>$parent['source_id']];
}
