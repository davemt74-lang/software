<?php
declare(strict_types=1);
require_once __DIR__.'/agent-connection-youtube-playback-v1.php';

/** Reauthorize a navigation hint. Browser storage is never a source grant. */
function vp3_footer_media_youtube_source_v1(PDO $pdo,array $user,array $input): ?array
{
    if(array_diff(array_keys($input),['action','csrf_token','message_id','video_id','playlist_id','play_id']))return null;
    $owner=(int)$user['id'];$video=$input['video_id']??null;$playlist=$input['playlist_id']??'';$play=$input['play_id']??'';
    $message=filter_var($input['message_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!$message||!is_string($video)||preg_match('/\A[A-Za-z0-9_-]{11}\z/D',$video)!==1||!is_string($playlist)||!is_string($play)
        ||($playlist!==''&&preg_match('/\A[a-f0-9]{32}\z/D',$playlist)!==1)
        ||($play!==''&&preg_match('/\A[a-f0-9-]{36}\z/D',$play)!==1)
        ||!agent_connection_youtube_enabled_v1()||!agent_connection_youtube_consent_v1($pdo,$owner))return null;
    $q=$pdo->prepare("SELECT r.payload_json,r.expires_at,m.conversation_id,COALESCE(c.user_agent_id,0) AS agent_id
        FROM agent_connection_youtube_results_v1 r JOIN chat_messages m ON m.id=r.message_id AND m.role='assistant'
        JOIN chat_conversations c ON c.id=m.conversation_id AND c.user_id=?
        WHERE r.message_id=? AND (c.user_agent_id IS NULL OR EXISTS(SELECT 1 FROM user_agents a WHERE a.id=c.user_agent_id AND a.owner_user_id=c.user_id AND a.is_active=1))");
    $q->execute([$owner,$message]);$source=$q->fetch(PDO::FETCH_ASSOC);
    $payload=$source&&time()<(int)$source['expires_at']?json_decode($source['payload_json'],true):null;
    $until=(int)($source['expires_at']??0);
    if($playlist!==''){
        if(!vp3_youtube_playlists_ready_v1($pdo))return null;
        $saved=vp3_youtube_playlist_row_v1($pdo,$owner,$playlist);
        if(!$saved||(int)$saved['source_message_id']!==$message||time()>=(int)$saved['cached_until']||time()>=(int)$saved['references_until'])return null;
        // The native private playlist remains usable after its source Chat is deleted.
        $source=$source?:['conversation_id'=>0,'agent_id'=>0];
        $payload=['videos'=>json_decode($saved['videos_json'],true)];$until=(int)$saved['cached_until'];
    }
    if(!is_array($payload))return null;
    $selected=null;foreach($payload['videos']??[] as $candidate){if(is_array($candidate)&&($candidate['video_id']??null)===$video&&is_bool($candidate['made_for_kids']??null)){$selected=$candidate;break;}}if(!$selected)return null;
    $continuation=['recorded'=>false,'play_id'=>$play,'watch_seconds'=>0,'position_seq'=>0];
    if($play!==''&&$playlist===''){
        $watch=vp3_youtube_watch_ready_v1($pdo);$head=vp3_youtube_playhead_ready_v1($pdo);
        $q=$pdo->prepare('SELECT p.message_id,p.video_id,'.($watch?'COALESCE(w.watch_seconds,0)':'0').' AS watch_seconds,'.($head?'COALESCE(h.position_seq,0)':'0').' AS position_seq
            FROM vp3_youtube_playback_v1 p '.($watch?'LEFT JOIN vp3_youtube_watch_v1 w ON w.owner_user_id=p.owner_user_id AND w.play_id=p.play_id ':'')
            .($head?'LEFT JOIN vp3_youtube_playhead_v1 h ON h.owner_user_id=p.owner_user_id AND h.play_id=p.play_id ':'').'WHERE p.owner_user_id=? AND p.play_id=?');
        $q->execute([$owner,$play]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){if((int)$prior['message_id']!==$message||$prior['video_id']!==$video)return null;
            $continuation['recorded']=true;$continuation['watch_seconds']=(int)$prior['watch_seconds'];$continuation['position_seq']=(int)$prior['position_seq'];}
    }elseif($play!==''){
        $q=$pdo->prepare('SELECT playlist_id,video_id,watch_seconds,position_seq FROM vp3_youtube_playlist_plays_v1 WHERE owner_user_id=? AND play_id=?');$q->execute([$owner,$play]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){if($prior['playlist_id']!==$playlist||$prior['video_id']!==$video)return null;
            $continuation['recorded']=true;$continuation['watch_seconds']=(int)$prior['watch_seconds'];$continuation['position_seq']=(int)$prior['position_seq'];}
    }
    // Removed history is never silently recreated by a page reload.
    $capture=$selected['made_for_kids']===false&&($play===''||$continuation['recorded']);
    return ['owner_user_id'=>$owner,'source_message_id'=>$message,'conversation_id'=>(int)$source['conversation_id'],'agent_id'=>(int)$source['agent_id'],
        'playlist_id'=>$playlist,'video'=>$selected,'expires_at'=>$until,'continuation'=>$continuation,
        'playback'=>['captureKey'=>$capture?vp3_youtube_capture_key_v1($pdo,$owner):'',
            'watchCapture'=>$capture&&vp3_youtube_watch_ready_v1($pdo)&&vp3_youtube_watch_research_enabled_v1($pdo,$owner),
            'resumeCapture'=>$capture&&vp3_youtube_playhead_ready_v1($pdo),'playlistReady'=>vp3_youtube_playlists_ready_v1($pdo)]];
}
