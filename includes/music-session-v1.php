<?php
declare(strict_types=1);

require_once __DIR__.'/music-preferences-v1.php';

const VP3_MUSIC_SESSION_PROTOCOL_V1='vp3_music_session_v1';
const VP3_MUSIC_SESSION_LIMIT_V1=100;

/** An explicit upgrade only. Session references do not duplicate provider metadata or listening evidence. */
function vp3_music_session_schema_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Run the listening session upgrade outside a transaction.');
    $sqlite=agent_commerce_sqlite_pa2($pdo);$text=$sqlite?'TEXT':'LONGTEXT';
    $tail=$sqlite?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_sessions_v1 (
        owner_user_id INT UNSIGNED NOT NULL,agent_id BIGINT UNSIGNED NOT NULL,
        session_id CHAR(32) NOT NULL,revision BIGINT NOT NULL,status VARCHAR(8) NOT NULL,
        entries_json {$text} NOT NULL,current_index INT NOT NULL,receipt_json {$text} NULL,
        created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL,
        PRIMARY KEY(owner_user_id,agent_id),UNIQUE(session_id),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ){$tail}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS music_session_requests_v1 (
        owner_user_id INT UNSIGNED NOT NULL,request_key CHAR(64) NOT NULL,
        agent_id BIGINT UNSIGNED NOT NULL,conversation_id BIGINT UNSIGNED NOT NULL,
        request_hash CHAR(64) NOT NULL,chat_hash CHAR(64) NOT NULL DEFAULT '',
        session_id CHAR(32) NOT NULL,operation VARCHAR(16) NOT NULL,playlist_id CHAR(32) NULL,
        created_at BIGINT NOT NULL,PRIMARY KEY(owner_user_id,request_key),
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    ){$tail}");
}

function vp3_music_session_ready_v1(PDO $pdo): bool
{
    return vp3_music_history_columns_v1($pdo,'music_sessions_v1','owner_user_id,agent_id,session_id,revision,status,entries_json,current_index,receipt_json,created_at,updated_at')
        &&vp3_music_history_columns_v1($pdo,'music_session_requests_v1','owner_user_id,request_key,agent_id,conversation_id,request_hash,chat_hash,session_id,operation,playlist_id,created_at');
}

function vp3_music_session_scope_v1(PDO $pdo,array $user,int $agent,int $cid,bool $lock=false): array
{
    $scope=vp3_music_chat_scope_v1($pdo,$user,$agent,$cid,$lock);
    vp3_music_history_scope_v1($pdo,$user,$agent,$cid);
    if(!vp3_music_session_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to enable listening sessions.',503);
    return $scope;
}

function vp3_music_session_row_v1(PDO $pdo,array $scope): ?array
{
    $q=$pdo->prepare('SELECT * FROM music_sessions_v1 WHERE owner_user_id=? AND agent_id=?');
    $q->execute([$scope['owner_user_id'],$scope['agent_id']]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_music_session_expected_v1(?array $row,?string $id,int $revision): void
{
    if($revision<0||$revision>9007199254740990||(int)($row['revision']??0)!==$revision
        ||($id!==null&&(!$row||!hash_equals($row['session_id'],vp3_music_chat_id_v1($id)))))
        throw new RuntimeException('The listening session changed. Refresh it before continuing.',409);
}

function vp3_music_session_entries_v1(array $row): array
{
    $entries=vp3_music_chat_json_v1($row['entries_json']);
    if(!array_is_list($entries)||count($entries)>VP3_MUSIC_SESSION_LIMIT_V1)throw new RuntimeException('Listening session is unavailable.',503);
    return $entries;
}

/** Recheck the original private saved assistant message, including its named Agent and owner turn. */
function vp3_music_session_origin_v1(PDO $pdo,array $scope,int $message): ?array
{
    $q=$pdo->prepare('SELECT m.id AS message_id,m.role AS message_role,m.user_id AS message_user_id,m.context_json,
        c.id AS conversation_id,c.user_id AS conversation_owner,c.user_agent_id AS source_agent_id
        FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id WHERE m.id=?');
    $q->execute([$message]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return $row&&vp3_music_history_youtube_context_v1($pdo,$scope,$row)?$row:null;
}

/** Current local caches only. Reading/restoring a session never searches or refreshes a provider. */
function vp3_music_session_video_v1(PDO $pdo,array $scope,array $entry): ?array
{
    if(!vp3_music_chat_youtube_allowed_v1($pdo,$scope))return null;
    $child=$entry['youtube_playlist_id']??null;$now=time();
    if($child!==null){
        $q=$pdo->prepare('SELECT videos_json AS payload_json,cached_until AS expires_at,source_message_id FROM vp3_youtube_saved_playlists_v1 WHERE owner_user_id=? AND playlist_id=?');
        $q->execute([$scope['owner_user_id'],$child]);
    }else{
        $q=$pdo->prepare('SELECT payload_json,expires_at,message_id AS source_message_id FROM agent_connection_youtube_results_v1 WHERE message_id=?');
        $q->execute([(int)$entry['origin_message_id']]);
    }
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||(int)$row['expires_at']<=$now||!vp3_music_session_origin_v1($pdo,$scope,(int)$row['source_message_id']))return null;
    $payload=vp3_music_chat_json_v1($row['payload_json']);$expires=(int)$row['expires_at'];
    if($child===null&&isset($payload['expires_at']))$expires=min($expires,(int)$payload['expires_at']);
    if($expires<=$now)return null;
    foreach(($child!==null?$payload:($payload['videos']??[])) as $raw){
        $id=is_array($raw)?($raw['video_id']??null):null;
        if(!is_string($id)||!hash_equals($entry['source_key'],hash('sha256',$id)))continue;
        try{$video=vp3_music_chat_video_v1($raw,$id);}catch(RuntimeException){return null;}
        return ['source'=>'youtube','source_id'=>$id,'title'=>$video['title'],'artist'=>$video['channel_title'],
            'album'=>'','duration'=>'','cover'=>$video['thumbnail_url'],'youtube_video'=>$video,
            'expires_at'=>$expires,'source_message_id'=>(int)$row['source_message_id'],'youtube_playlist_id'=>$child];
    }
    return null;
}

function vp3_music_session_item_v1(PDO $pdo,array $scope,array $sources,array $entry): ?array
{
    if(!vp3_music_session_origin_v1($pdo,$scope,(int)$entry['origin_message_id']))return null;
    if($entry['source']==='vp3'){
        $id=(string)$entry['native_track_id'];
        return hash_equals($entry['source_key'],hash('sha256',$id))?vp3_music_chat_native_item_v1($pdo,$scope,$id):null;
    }
    if($entry['source']!=='youtube'||!$sources['youtube']||(int)$entry['consent_at']!==$sources['consent_at'])return null;
    return vp3_music_session_video_v1($pdo,$scope,$entry);
}

/** A position is always re-read from the exact canonical receipt. It is never supplied by the client. */
function vp3_music_session_position_v1(PDO $pdo,array $scope,array $sources,array $entry,?array $receipt,bool $strict=false): ?array
{
    if($receipt===null)return null;
    vp3_music_preferences_fields_v1($receipt,['kind','id']);
    if(!is_string($receipt['kind']??null)||!is_string($receipt['id']??null))throw new RuntimeException('Choose an acknowledged music play.',422);
    $ref=vp3_music_history_reference_v1($scope['owner_user_id'],$receipt['kind'],$receipt['id']);
    [$kind,$id]=vp3_music_history_reference_parse_v1($scope,$ref);
    $project=vp3_music_history_project_v1($pdo,$scope,$sources,$kind,$id,'UTC',time());
    $actual=$project['entry']??null;
    if(!$actual||empty($actual['metadata_available'])||$actual['source']!==$entry['source']
        ||!hash_equals($entry['source_key'],hash('sha256',(string)$actual['source_id']))){
        if($strict)throw new RuntimeException('The recorded play does not match this listening session entry.',409);
        return null;
    }
    return ['reference'=>$ref,'resume_seconds'=>$project['resume_seconds'],'entry'=>$actual];
}

function vp3_music_session_projection_v1(PDO $pdo,array $scope,?array $row,array $sources): array
{
    $entries=$row?vp3_music_session_entries_v1($row):[];$items=[];$unavailable=0;
    foreach($entries as $entry){
        $item=vp3_music_session_item_v1($pdo,$scope,$sources,$entry);
        $items[]=$item?vp3_music_chat_public_item_v1($item+['item_id'=>$entry['entry_id']])
            :vp3_music_chat_unavailable_item_v1(['item_id'=>$entry['entry_id'],'source'=>$entry['source']],'source_unavailable');
        if(!$item)++$unavailable;
    }
    $index=(int)($row['current_index']??0);$position=null;
    if(isset($entries[$index])&&!empty($items[$index]['available'])&&$row['receipt_json']!==null){
        $position=vp3_music_session_position_v1($pdo,$scope,$sources,$entries[$index],vp3_music_chat_json_v1($row['receipt_json']));
    }
    $sourceList=array_values(array_unique(array_column($entries,'source')));
    return ['protocol'=>VP3_MUSIC_CHAT_PROTOCOL_V1,'version'=>1]+vp3_music_chat_scope_fields_v1($scope)+[
        'intent'=>'session','source'=>count($sourceList)===1?$sourceList[0]:'both','requested_count'=>count($items),
        'items'=>$items,'selection_index'=>$index,'bound'=>true,'replayed'=>true,
        'coverage'=>['returned_count'=>count($items),'unavailable_count'=>$unavailable],
        'session'=>['id'=>$row['session_id']??null,'revision'=>(int)($row['revision']??0),
            'status'=>$row['status']??'empty','current_index'=>$index,'resume_seconds'=>$position['resume_seconds']??null,
            'resume_available'=>isset($position['resume_seconds']),'updated_at'=>(int)($row['updated_at']??0)]];
}

function vp3_music_session_read_v1(PDO $pdo,array $user,int $agent,int $cid,?string $sessionId=null): array
{
    $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid);$row=vp3_music_session_row_v1($pdo,$scope);
    if($sessionId!==null&&(!$row||!hash_equals($row['session_id'],vp3_music_chat_id_v1($sessionId))))throw new RuntimeException('That listening session has ended or been replaced.',410);
    $sources=vp3_music_history_sources_v1($pdo,$scope);
    vp3_music_session_projection_v1($pdo,$scope,$row,$sources);
    $out=vp3_music_session_projection_v1($pdo,$scope,$row,$sources);
    // A later source lookup can invalidate an earlier projected title. Validate
    // the completed page rather than assuming two projection passes made every
    // earlier item current. A changed identity/metadata discards the whole page.
    foreach(($row?vp3_music_session_entries_v1($row):[]) as $index=>$entry){
        $item=vp3_music_session_item_v1($pdo,$scope,$sources,$entry);
        $verified=$item?vp3_music_chat_public_item_v1($item+['item_id'=>$entry['entry_id']])
            :vp3_music_chat_unavailable_item_v1(['item_id'=>$entry['entry_id'],'source'=>$entry['source']],'source_unavailable');
        if($verified!==$out['items'][$index])throw new RuntimeException('Music source access changed while reading the session. Refresh it.',409);
    }
    $fresh=vp3_music_session_scope_v1($pdo,$user,$agent,$cid);$latest=vp3_music_session_row_v1($pdo,$fresh);
    if(($latest['session_id']??null)!==($row['session_id']??null)||(int)($latest['revision']??0)!==(int)($row['revision']??0)
        ||vp3_music_history_sources_v1($pdo,$fresh)!==$sources)throw new RuntimeException('The listening session or source access changed. Refresh it.',409);
    return $out;
}

function vp3_music_session_prior_v1(PDO $pdo,array $scope,string $key,string $hash,?string $chatHash=null): ?array
{
    $q=$pdo->prepare('SELECT * FROM music_session_requests_v1 WHERE owner_user_id=? AND request_key=?');$q->execute([$scope['owner_user_id'],$key]);$row=$q->fetch(PDO::FETCH_ASSOC)?:null;
    if($row&&((int)$row['agent_id']!==$scope['agent_id']||(int)$row['conversation_id']!==$scope['conversation_id']
        ||(!hash_equals($row['request_hash'],$hash)&&!($chatHash!==null&&$row['chat_hash']!==''&&hash_equals($row['chat_hash'],$chatHash)))))
        throw new RuntimeException('This request identity was used for another listening session action.',409);
    return $row;
}

function vp3_music_session_record_v1(PDO $pdo,array $scope,string $key,string $hash,string $id,string $operation,?string $playlist=null,?string $chatHash=null): void
{
    if($chatHash!==null&&!preg_match('/\A[a-f0-9]{64}\z/D',$chatHash))throw new RuntimeException('Invalid listening session Chat request.',422);
    $pdo->prepare('INSERT INTO music_session_requests_v1(owner_user_id,request_key,agent_id,conversation_id,request_hash,chat_hash,session_id,operation,playlist_id,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
        ->execute([$scope['owner_user_id'],$key,$scope['agent_id'],$scope['conversation_id'],$hash,$chatHash??'',$id,$operation,$playlist,time()]);
}

/** Project an existing saved playlist using the same local-only source reader. */
function vp3_music_session_playlist_projection_v1(PDO $pdo,array $scope,string $id): ?array
{
    try{$row=vp3_music_chat_playlist_row_v1($pdo,$scope,$id);}catch(RuntimeException $e){if($e->getCode()===404)return null;throw $e;}
    $sources=vp3_music_history_sources_v1($pdo,$scope);$refs=vp3_music_chat_json_v1($row['items_json']);$items=[];$unavailable=0;
    foreach($refs as $ref){
        if($ref['source']==='vp3')$item=vp3_music_chat_native_item_v1($pdo,$scope,(string)$ref['source_id']);
        else $item=vp3_music_session_video_v1($pdo,$scope,$ref+['origin_message_id'=>0]);
        $items[]=$item?vp3_music_chat_public_item_v1($item+['item_id'=>$ref['item_id']]):vp3_music_chat_unavailable_item_v1($ref,'source_unavailable');
        if(!$item)++$unavailable;
    }
    foreach($refs as $index=>$ref){
        $item=$ref['source']==='vp3'?vp3_music_chat_native_item_v1($pdo,$scope,(string)$ref['source_id'])
            :vp3_music_session_video_v1($pdo,$scope,$ref+['origin_message_id'=>0]);
        $verified=$item?vp3_music_chat_public_item_v1($item+['item_id'=>$ref['item_id']]):vp3_music_chat_unavailable_item_v1($ref,'source_unavailable');
        if($verified!==$items[$index])throw new RuntimeException('Music source access changed while reading the saved playlist. Open it again.',409);
    }
    $latest=vp3_music_chat_playlist_row_v1($pdo,$scope,$id);
    if((int)$row['revision']!==(int)$latest['revision']||vp3_music_history_sources_v1($pdo,$scope)!==$sources)throw new RuntimeException('The saved playlist changed. Open it again.',409);
    $ss=array_values(array_unique(array_column($refs,'source')));
    return ['protocol'=>VP3_MUSIC_CHAT_PROTOCOL_V1,'version'=>1]+vp3_music_chat_scope_fields_v1($scope)+[
        'intent'=>'playlist','revision'=>(int)$row['revision'],'source'=>count($ss)===1?$ss[0]:'both',
        'requested_count'=>count($items),'items'=>$items,'playlist'=>vp3_music_chat_playlist_summary_v1($row),
        'coverage'=>['returned_count'=>count($items),'unavailable_count'=>$unavailable],'replayed'=>true];
}

function vp3_music_session_replayed_v1(PDO $pdo,array $user,int $agent,int $cid,array $prior): array
{
    $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid);
    $out=['session'=>vp3_music_session_read_v1($pdo,$user,$agent,$cid),'replayed'=>true];
    if($prior['operation']==='save_playlist'){
        $out['playlist']=vp3_music_session_playlist_projection_v1($pdo,$scope,$prior['playlist_id']);
        if($out['playlist']===null)$out['playlist_unavailable']=true;
    }
    vp3_music_session_scope_v1($pdo,$user,$agent,$cid);return $out;
}

/** Exact query replay is checked before looking up a newer current session. */
function vp3_music_session_replay_v1(PDO $pdo,array $user,int $agent,int $cid,string $requestId,string $chatHash): ?array
{
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$chatHash))throw new RuntimeException('Invalid listening session Chat request.',422);
    $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid);$key=vp3_music_preferences_request_v1($requestId);
    $q=$pdo->prepare('SELECT * FROM music_session_requests_v1 WHERE owner_user_id=? AND request_key=?');$q->execute([$scope['owner_user_id'],$key]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    if((int)$row['agent_id']!==$agent||(int)$row['conversation_id']!==$cid||!hash_equals($row['chat_hash'],$chatHash))throw new RuntimeException('This request identity was used for another listening session action.',409);
    return vp3_music_session_replayed_v1($pdo,$user,$agent,$cid,$row);
}

function vp3_music_session_capture_v1(PDO $pdo,array $scope,array $sources,array $selection): array
{
    $kind=$selection['kind']??null;
    if(!in_array($kind,['result','playlist'],true))throw new RuntimeException('Choose a current music result, playlist or session entry.',422);
    vp3_music_preferences_fields_v1($selection,['kind',$kind.'_id','revision','index']);
    $index=$selection['index']??null;
    if(!is_int($index)||$index<0||$index>=VP3_MUSIC_SESSION_LIMIT_V1)throw new RuntimeException('Choose an exact music entry.',422);
    $child=null;
    if($kind==='result'){
        $row=vp3_music_chat_result_row_v1($pdo,$scope,vp3_music_chat_id_v1($selection['result_id']??null));
        if($row['playlist_id']!==null||!is_string($selection['revision']??null)||!hash_equals($row['revision'],$selection['revision'])||(int)$row['assistant_message_id']<1)throw new RuntimeException('The displayed music result changed.',409);
        vp3_music_chat_history_selection_v1($pdo,$scope,$row);$refs=vp3_music_chat_json_v1($row['items_json']);$ref=$refs[$index]??null;
        $message=(int)$row['assistant_message_id'];$origin=$row['result_id'];
    }else{
        $row=vp3_music_chat_playlist_row_v1($pdo,$scope,vp3_music_chat_id_v1($selection['playlist_id']??null));
        if(!is_int($selection['revision']??null)||(int)$row['revision']!==$selection['revision'])throw new RuntimeException('The displayed private playlist changed.',409);
        $refs=vp3_music_chat_json_v1($row['items_json']);$ref=$refs[$index]??null;$origin=$row['source_result_id'];
        $q=$pdo->prepare('SELECT assistant_message_id FROM music_chat_results_v1 WHERE result_id=? AND owner_user_id=?');$q->execute([$origin,$scope['owner_user_id']]);$message=(int)$q->fetchColumn();
        if(is_array($ref)&&$ref['source']==='youtube'){
            $child=$ref['youtube_playlist_id']??null;
            $q=$pdo->prepare('SELECT source_message_id FROM vp3_youtube_saved_playlists_v1 WHERE owner_user_id=? AND playlist_id=?');$q->execute([$scope['owner_user_id'],$child]);$message=(int)$q->fetchColumn();
        }
    }
    if(!is_array($ref)||!vp3_music_session_origin_v1($pdo,$scope,$message))throw new RuntimeException('The source music entry is unavailable.',409);
    $entry=['entry_id'=>bin2hex(random_bytes(16)),'source'=>$ref['source'],
        'source_key'=>$ref['source']==='youtube'&&$kind==='playlist'?(string)$ref['source_key']:vp3_music_preferences_source_key_v1($ref['source'],(string)$ref['source_id']),
        'native_track_id'=>$ref['source']==='vp3'?(int)$ref['source_id']:null,'origin_message_id'=>$message,
        'origin_result_id'=>$origin,'youtube_playlist_id'=>$child,'consent_at'=>$ref['source']==='youtube'?$sources['consent_at']:0,'selection'=>$selection];
    if(!vp3_music_session_item_v1($pdo,$scope,$sources,$entry))throw new RuntimeException('This music entry is unavailable. Refresh its source.',409);
    return $entry;
}

function vp3_music_session_checkpoint_v1(PDO $pdo,array $user,int $agent,int $cid,array $entries,int $currentIndex,?array $receipt,int $expectedRevision,string $requestId): array
{
    if(!array_is_list($entries)||count($entries)<1||count($entries)>VP3_MUSIC_SESSION_LIMIT_V1||$currentIndex<0||$currentIndex>=count($entries))throw new RuntimeException('Choose a listening queue of 1 to 100 entries and its current song.',422);
    $key=vp3_music_preferences_request_v1($requestId);$hash=vp3_music_preferences_request_hash_v1($agent,$cid,'checkpoint',[$entries,$currentIndex,$receipt,$expectedRevision]);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$cid,$entries,$currentIndex,$receipt,$expectedRevision,$key,$hash):array{
        $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid,true);
        if($prior=vp3_music_session_prior_v1($pdo,$scope,$key,$hash))return vp3_music_session_replayed_v1($pdo,$user,$agent,$cid,$prior);
        $row=vp3_music_session_row_v1($pdo,$scope);vp3_music_session_expected_v1($row,null,$expectedRevision);
        $old=$row?vp3_music_session_entries_v1($row):[];$sources=vp3_music_history_sources_v1($pdo,$scope);$next=[];$used=[];
        foreach($entries as $selection){
            if(!is_array($selection)||array_is_list($selection))throw new RuntimeException('Choose an exact music entry.',422);
            $entry=null;
            if(($selection['kind']??null)==='session'){
                vp3_music_preferences_fields_v1($selection,['kind','session_id','revision','index']);
                if(!is_int($selection['revision']??null)||!is_string($selection['session_id']??null))throw new RuntimeException('Choose a current listening session.',422);
                vp3_music_session_expected_v1($row,$selection['session_id'],$selection['revision']);$index=$selection['index']??null;
                if(!is_int($index)||$index<0||!isset($old[$index]))throw new RuntimeException('Choose an exact session entry.',422);$entry=$old[$index];
            }else{
                // The already-checkpointed selector names its frozen identity, even after its source list is reordered.
                foreach($old as $candidate)if(!isset($used[$candidate['entry_id']])&&($candidate['selection']??null)===$selection){$entry=$candidate;break;}
                if($entry===null)$entry=vp3_music_session_capture_v1($pdo,$scope,$sources,$selection);
            }
            if(isset($used[$entry['entry_id']]))$entry['entry_id']=bin2hex(random_bytes(16));
            $used[$entry['entry_id']]=true;$next[]=$entry;
        }
        $selected=$next[$currentIndex];$kept=$receipt;
        if($kept===null&&isset($old[(int)($row['current_index']??0)])&&$old[(int)$row['current_index']]['entry_id']===$selected['entry_id']&&$row['receipt_json']!==null)$kept=vp3_music_chat_json_v1($row['receipt_json']);
        if($receipt!==null)vp3_music_session_position_v1($pdo,$scope,$sources,$selected,$receipt,true);
        $id=$row&&$row['status']==='active'?$row['session_id']:bin2hex(random_bytes(16));$now=time();
        $json=json_encode($next,JSON_THROW_ON_ERROR);$receiptJson=$kept===null?null:json_encode($kept,JSON_THROW_ON_ERROR);
        if($row){
            $q=$pdo->prepare("UPDATE music_sessions_v1 SET session_id=?,revision=revision+1,status='active',entries_json=?,current_index=?,receipt_json=?,created_at=?,updated_at=? WHERE owner_user_id=? AND agent_id=? AND revision=?");
            $q->execute([$id,$json,$currentIndex,$receiptJson,$row['status']==='active'?(int)$row['created_at']:$now,$now,$scope['owner_user_id'],$agent,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('The listening session changed. Refresh it.',409);
        }else $pdo->prepare("INSERT INTO music_sessions_v1(owner_user_id,agent_id,session_id,revision,status,entries_json,current_index,receipt_json,created_at,updated_at) VALUES(?,?,?,1,'active',?,?,?,?,?)")
            ->execute([$scope['owner_user_id'],$agent,$id,$json,$currentIndex,$receiptJson,$now,$now]);
        if(vp3_music_history_sources_v1($pdo,$scope)!==$sources)throw new RuntimeException('Music source access changed while saving the session.',409);
        vp3_music_session_record_v1($pdo,$scope,$key,$hash,$id,'checkpoint');
        return ['session'=>vp3_music_session_read_v1($pdo,$user,$agent,$cid,$id),'replayed'=>false];
    });
}

function vp3_music_session_end_v1(PDO $pdo,array $user,int $agent,int $cid,string $sessionId,int $expectedRevision,string $requestId,?string $chatHash=null): array
{
    $key=vp3_music_preferences_request_v1($requestId);$hash=vp3_music_preferences_request_hash_v1($agent,$cid,'end',[$sessionId,$expectedRevision]);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$cid,$sessionId,$expectedRevision,$key,$hash,$chatHash):array{
        $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid,true);
        if($prior=vp3_music_session_prior_v1($pdo,$scope,$key,$hash,$chatHash))return vp3_music_session_replayed_v1($pdo,$user,$agent,$cid,$prior);
        $row=vp3_music_session_row_v1($pdo,$scope);vp3_music_session_expected_v1($row,$sessionId,$expectedRevision);
        if(!$row||$row['status']!=='active')throw new RuntimeException('There is no active listening session to end.',409);
        $pdo->prepare("UPDATE music_sessions_v1 SET revision=revision+1,status='ended',entries_json='[]',current_index=0,receipt_json=NULL,updated_at=? WHERE owner_user_id=? AND agent_id=? AND revision=?")
            ->execute([time(),$scope['owner_user_id'],$agent,$expectedRevision]);
        vp3_music_session_record_v1($pdo,$scope,$key,$hash,$sessionId,'end',null,$chatHash);
        return ['session'=>vp3_music_session_read_v1($pdo,$user,$agent,$cid,$sessionId),'replayed'=>false];
    });
}

function vp3_music_session_remove_v1(PDO $pdo,array $user,int $agent,int $cid,string $sessionId,int $expectedRevision,int $index,string $requestId): array
{
    $key=vp3_music_preferences_request_v1($requestId);$hash=vp3_music_preferences_request_hash_v1($agent,$cid,'remove',[$sessionId,$expectedRevision,$index]);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$cid,$sessionId,$expectedRevision,$index,$key,$hash):array{
        $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid,true);
        if($prior=vp3_music_session_prior_v1($pdo,$scope,$key,$hash))return vp3_music_session_replayed_v1($pdo,$user,$agent,$cid,$prior);
        $row=vp3_music_session_row_v1($pdo,$scope);vp3_music_session_expected_v1($row,$sessionId,$expectedRevision);
        $entries=$row?vp3_music_session_entries_v1($row):[];
        if($index<0||!isset($entries[$index])||$row['status']!=='active')throw new RuntimeException('Choose a saved session entry to remove.',422);
        $current=(int)$row['current_index'];$receipt=$row['receipt_json'];array_splice($entries,$index,1);
        if($index===$current)$receipt=null;
        if($index<$current)--$current;$current=max(0,min($current,count($entries)-1));
        $pdo->prepare('UPDATE music_sessions_v1 SET revision=revision+1,status=?,entries_json=?,current_index=?,receipt_json=?,updated_at=? WHERE owner_user_id=? AND agent_id=? AND revision=?')
            ->execute([$entries?'active':'ended',json_encode($entries,JSON_THROW_ON_ERROR),$current,$entries?$receipt:null,time(),$scope['owner_user_id'],$agent,$expectedRevision]);
        vp3_music_session_record_v1($pdo,$scope,$key,$hash,$sessionId,'remove');
        return ['session'=>vp3_music_session_read_v1($pdo,$user,$agent,$cid,$sessionId),'replayed'=>false];
    });
}

/** Resolve only the selected item. Restore itself has no executable action and never records a listen. */
function vp3_music_session_resolve_v1(PDO $pdo,array $user,int $agent,int $cid,string $sessionId,int $revision,int $index,bool $resume=false): array
{
    $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid);$row=vp3_music_session_row_v1($pdo,$scope);
    vp3_music_session_expected_v1($row,$sessionId,$revision);$entries=$row?vp3_music_session_entries_v1($row):[];
    if($index<0||!isset($entries[$index])||$row['status']!=='active')throw new RuntimeException('Choose a saved session song.',422);
    $entry=$entries[$index];$sources=vp3_music_history_sources_v1($pdo,$scope);$item=vp3_music_session_item_v1($pdo,$scope,$sources,$entry);
    if(!$item)throw new RuntimeException('This session song is unavailable. Remove it or choose another entry.',409);
    if($resume&&$index!==(int)$row['current_index'])throw new RuntimeException('Resume the current saved song, or choose Play for another entry.',409);
    $position=$resume&&$row['receipt_json']!==null?vp3_music_session_position_v1($pdo,$scope,$sources,$entry,vp3_music_chat_json_v1($row['receipt_json'])):null;
    $out=vp3_music_chat_scope_fields_v1($scope)+['item'=>vp3_music_chat_public_item_v1($item+['item_id'=>$entry['entry_id']])];
    if($item['source']==='vp3'){
        $selection=['track_id'=>(int)$item['source_id'],'revision'=>$item['native_revision']];$operation='play';
        if(isset($position['resume_seconds'])){$selection['history_ref']=$position['reference'];$selection['position_seconds']=(float)$position['resume_seconds'];$operation='resume';}
        $out['media_playback']=vp3_media_playback_action_v1($scope['user'],$agent,$cid,$operation,$selection);
    }else{
        $out['youtube_results']=['query'=>$item['title'],'expires_at'=>$item['expires_at'],'videos'=>[$item['youtube_video']],'music_suggestion'=>true];
        $out['source_message_id']=$item['source_message_id'];
        if($item['youtube_playlist_id']!==null)$out['youtube_playlist_id']=$item['youtube_playlist_id'];
        if(isset($position['resume_seconds']))$out['resume_ms']=(int)round($position['resume_seconds']*1000);
    }
    $fresh=vp3_music_session_read_v1($pdo,$user,$agent,$cid,$sessionId);
    if($fresh['session']['revision']!==$revision||empty($fresh['items'][$index]['available'])
        ||$fresh['items'][$index]['source_id']!==$item['source_id']||vp3_music_history_sources_v1($pdo,$scope)!==$sources)
        throw new RuntimeException('The session or music source changed before playback. Refresh it.',409);
    if($resume&&($fresh['session']['resume_seconds']??null)!==($position['resume_seconds']??null))throw new RuntimeException('The saved playback position changed. Try Resume again.',409);
    return $out+['session'=>$fresh];
}

function vp3_music_session_save_playlist_v1(PDO $pdo,array $user,int $agent,int $cid,string $sessionId,int $expectedRevision,string $title,string $requestId,?string $chatHash=null): array
{
    $key=vp3_music_preferences_request_v1($requestId);$hash=vp3_music_preferences_request_hash_v1($agent,$cid,'save_playlist',[$sessionId,$expectedRevision,$title]);
    return agent_commerce_atomic_pa2($pdo,static function()use($pdo,$user,$agent,$cid,$sessionId,$expectedRevision,$title,$key,$hash,$chatHash):array{
        $scope=vp3_music_session_scope_v1($pdo,$user,$agent,$cid,true);
        if($prior=vp3_music_session_prior_v1($pdo,$scope,$key,$hash,$chatHash))return vp3_music_session_replayed_v1($pdo,$user,$agent,$cid,$prior);
        $row=vp3_music_session_row_v1($pdo,$scope);vp3_music_session_expected_v1($row,$sessionId,$expectedRevision);
        $entries=$row?vp3_music_session_entries_v1($row):[];
        if(!$entries||$row['status']!=='active')throw new RuntimeException('There is no active listening session to save.',409);
        $sources=vp3_music_history_sources_v1($pdo,$scope);$refs=[];
        foreach($entries as $entry){
            $item=vp3_music_session_item_v1($pdo,$scope,$sources,$entry);
            if(!$item)throw new RuntimeException('A session song is unavailable. Remove unavailable entries before saving the playlist.',409);
            $child=$entry['youtube_playlist_id'];
            if($entry['source']==='youtube'&&$child===null){
                $origin=vp3_music_session_origin_v1($pdo,$scope,(int)$entry['origin_message_id']);
                if(!$origin)throw new RuntimeException('Music source access changed.',409);
                $sourceScope=vp3_music_chat_scope_v1($pdo,$user,(int)$origin['source_agent_id'],(int)$origin['conversation_id']);
                $result=vp3_music_chat_result_row_v1($pdo,$sourceScope,$entry['origin_result_id']);
                $child=vp3_music_chat_youtube_child_v1($pdo,$sourceScope,$result);
            }
            $item['item_id']=bin2hex(random_bytes(16));$refs[]=vp3_music_chat_playlist_refs_v1([$item],$child)[0];
        }
        // The shared canonical writer owns playlist count, title, identity and storage.
        // The first real source-result anchor is historical provenance; this frozen request binds the complete session.
        $playlist=vp3_music_chat_playlist_persist_locked_v1($pdo,$scope,$entries[0]['origin_result_id'],$title,'session:'.$key,$hash,$refs);
        if(vp3_music_history_sources_v1($pdo,$scope)!==$sources)throw new RuntimeException('Music source access changed while saving the playlist.',409);
        vp3_music_session_record_v1($pdo,$scope,$key,$hash,$sessionId,'save_playlist',$playlist['playlist_id'],$chatHash);
        $out=['session'=>vp3_music_session_read_v1($pdo,$user,$agent,$cid,$sessionId),
            'playlist'=>vp3_music_session_playlist_projection_v1($pdo,$scope,$playlist['playlist_id']),'replayed'=>false];
        vp3_music_session_scope_v1($pdo,$user,$agent,$cid);return $out;
    });
}
