<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-connection-youtube-playback-v1.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
function vp3_youtube_playback_reply_v1(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    vp3_youtube_playback_reply_v1(405, ['ok'=>false]);
}
$user = current_user();
if (!$user || !has_permission('chat.access', $user) || !has_permission('account.access', $user)
    || vp3_participant_scope_v1() !== null || !is_string($_POST['csrf_token'] ?? null) || !verify_csrf()) {
    vp3_youtube_playback_reply_v1(403, ['ok'=>false]);
}

try {
    $pdo = db();
    $owner = (int)$user['id'];
    if (!$pdo || !vp3_youtube_playback_ready_v1($pdo)) vp3_youtube_playback_reply_v1(503, ['ok'=>false]);
    if (!agent_connection_youtube_consent_v1($pdo, $owner) || !agent_connection_youtube_enabled_v1()) {
        vp3_youtube_playback_reply_v1(403, ['ok'=>false]);
    }
    $field = static fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    $action = $field('action');
    $playlist = $field('playlist_id');
    if ($playlist !== '' && (!preg_match('/\A[a-f0-9]{32}\z/',$playlist) || !vp3_youtube_playlists_ready_v1($pdo))) {
        vp3_youtube_playback_reply_v1(422, ['ok'=>false]);
    }
    switch ($action) {
        case 'checkin':
        case 'checkin_interest':
            require_once dirname(__DIR__).'/includes/agent-connection-youtube-checkin-v1.php';
            $agent=filter_var($field('agent_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            $chat=filter_var($field('conversation_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $mid=filter_var($field('message_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($field('owner_id')!==(string)$owner||$agent===false||!$chat||!$mid)vp3_youtube_playback_reply_v1(403,['ok'=>false]);
            try{
                if($action==='checkin_interest'){
                    if(!is_string($_POST['topic']??null))vp3_youtube_playback_reply_v1(422,['ok'=>false]);
                    vp3_youtube_checkin_save_v1($pdo,$user,$agent,$chat,$mid,$field('topic'),$field('revision'));
                }
                $card=vp3_youtube_checkin_v1($pdo,$user,$agent,$chat,$mid);
                vp3_youtube_playback_reply_v1(200,['ok'=>true,'card'=>$card]);
            }catch(InvalidArgumentException){vp3_youtube_playback_reply_v1(422,['ok'=>false]);}
            catch(RuntimeException $error){
                $code=(int)$error->getCode();
                vp3_youtube_playback_reply_v1(in_array($code,[403,404,409],true)?$code:503,['ok'=>false]);
            }
        case 'dock_source':
            require_once dirname(__DIR__).'/includes/footer-media-youtube-v1.php';
            $source=vp3_footer_media_youtube_source_v1($pdo,$user,$_POST);
            vp3_youtube_playback_reply_v1($source?200:404,['ok'=>(bool)$source,'source'=>$source]);
        case 'playlists':
        case 'playlist_save':
        case 'playlist_open':
        case 'playlist_remove':
            if (!vp3_youtube_playlists_ready_v1($pdo)) vp3_youtube_playback_reply_v1(503, ['ok'=>false]);
            if ($action === 'playlists') {
                vp3_youtube_playback_reply_v1(200, ['ok'=>true,'playlists'=>vp3_youtube_playlists_list_v1($pdo,$owner)]);
            }
            if ($action === 'playlist_save') {
                $messageId = filter_var($field('message_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $saved = $messageId ? vp3_youtube_playlist_save_v1($pdo,$owner,$messageId) : null;
                vp3_youtube_playback_reply_v1($saved?200:404,['ok'=>(bool)$saved,'playlist_id'=>$saved]);
            }
            if ($playlist === '') vp3_youtube_playback_reply_v1(422, ['ok'=>false]);
            if ($action === 'playlist_remove') {
                vp3_youtube_playlist_remove_v1($pdo,$owner,$playlist);
                vp3_youtube_playback_reply_v1(200, ['ok'=>true]);
            }
            $results = vp3_youtube_playlist_open_v1($pdo,$owner,$playlist);
            vp3_youtube_playback_reply_v1($results?200:404,['ok'=>(bool)$results,'results'=>$results]);
        case 'offer':
        case 'save_taste':
            if (!vp3_youtube_picks_ready_v1($pdo)) vp3_youtube_playback_reply_v1(503, ['ok'=>false]);
            $stmt = $pdo->prepare('SELECT r.payload_json FROM agent_connection_youtube_results_v1 r
                JOIN chat_messages m ON m.id=r.message_id JOIN chat_conversations c ON c.id=m.conversation_id
                WHERE r.message_id=? AND c.user_id=? AND r.expires_at>?');
            $messageId = filter_var($field('message_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $stmt->execute([$messageId ?: 0,$owner,time()]);
            $pick = json_decode((string)$stmt->fetchColumn(),true);
            if (empty($pick['suggestion_reason'])) vp3_youtube_playback_reply_v1(404, ['ok'=>false]);
            if ($field('action') === 'offer') {
                require_once dirname(__DIR__).'/includes/agent-media-entertainment-v1.php';
                require_once dirname(__DIR__).'/includes/agent-commerce-recovery-pa2.php';
                $offer = vp3_youtube_history_video_v1(json_encode($pick, JSON_THROW_ON_ERROR), $field('video_id'))
                    && agent_commerce_atomic_pa2($pdo,static function()use($pdo,$owner):bool{
                        $lock=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.agent_commerce_lock_pa2($pdo));
                        $lock->execute([$owner]);
                        return $lock->fetchColumn()&&vp3_media_cooldown_ready_v1($pdo,$owner)
                            &&vp3_youtube_reserve_offer_v1($pdo,$owner,time());
                    });
                vp3_youtube_playback_reply_v1(200, ['ok'=>true,'offer'=>(bool)$offer]);
            }
            vp3_youtube_picks_save_v1($pdo,$owner,(string)($pick['taste_topic'] ?? ''),null);
            vp3_youtube_playback_reply_v1(200, ['ok'=>true]);
        case 'snooze':
            if (!vp3_youtube_picks_ready_v1($pdo)) vp3_youtube_playback_reply_v1(503, ['ok'=>false]);
            $pdo->prepare('UPDATE vp3_youtube_picks_v1 SET next_offer=? WHERE owner_user_id=? AND proactive=1')
                ->execute([time()+86400,$owner]);
            vp3_youtube_playback_reply_v1(200, ['ok'=>true]);
        case 'record':
            $messageId = filter_var($field('message_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $recorded = $playlist !== ''
                ? vp3_youtube_playlist_play_v1($pdo,$owner,$playlist,$field('video_id'),$field('play_id'),$field('capture_key'),$action)
                : ($messageId && vp3_youtube_history_record_v1($pdo, $owner, $messageId, $field('video_id'), $field('play_id'), $field('capture_key')));
            vp3_youtube_playback_reply_v1(200, ['ok'=>true, 'recorded'=>(bool)$recorded]);
        case 'watch':
            if (!vp3_youtube_watch_ready_v1($pdo)) vp3_youtube_playback_reply_v1(503, ['ok'=>false]);
            $messageId = filter_var($field('message_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $seconds = filter_var($field('watch_seconds'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>VP3_YOUTUBE_MAX_WATCH_SECONDS_V1]]);
            if (($playlist === '' && $messageId === false) || $seconds === false) vp3_youtube_playback_reply_v1(422, ['ok'=>false]);
            $recorded = $playlist !== ''
                ? vp3_youtube_playlist_play_v1($pdo,$owner,$playlist,$field('video_id'),$field('play_id'),$field('capture_key'),$action,$seconds)
                : vp3_youtube_watch_record_v1($pdo, $owner, $messageId, $field('video_id'), $field('play_id'), $field('capture_key'), $seconds);
            vp3_youtube_playback_reply_v1(200, ['ok'=>true, 'recorded'=>$recorded]);
        case 'position':
            if (!vp3_youtube_playhead_ready_v1($pdo)) vp3_youtube_playback_reply_v1(503,['ok'=>false]);
            vp3_youtube_playback_reply_v1(200,['ok'=>true,'resume_ms'=>vp3_youtube_position_read_v1($pdo,$owner,$field('video_id'),$field('capture_key'))]);
        case 'position_save':
            if (!vp3_youtube_playhead_ready_v1($pdo)) vp3_youtube_playback_reply_v1(503,['ok'=>false]);
            $messageId = filter_var($field('message_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $position = filter_var($field('position_ms'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>VP3_YOUTUBE_MAX_POSITION_MS_V1]]);
            $sequence = filter_var($field('position_seq'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
            if (($playlist === '' && $messageId === false) || $position === false || $sequence === false) {
                vp3_youtube_playback_reply_v1(422,['ok'=>false]);
            }
            $saved = $playlist !== ''
                ? vp3_youtube_playlist_play_v1($pdo,$owner,$playlist,$field('video_id'),$field('play_id'),$field('capture_key'),$action,$position,$sequence)
                : vp3_youtube_position_record_v1($pdo,$owner,$messageId,$field('video_id'),$field('play_id'),$field('capture_key'),$position,$sequence);
            vp3_youtube_playback_reply_v1(200,['ok'=>true,'recorded'=>$saved]);
        case 'remove':
            $id = $field('play_id');
            if (!preg_match('/\A[a-f0-9-]{36}\z/', $id)) vp3_youtube_playback_reply_v1(422, ['ok'=>false]);
            vp3_youtube_history_change_v1($pdo, $owner, 'remove_history', $id);
            vp3_youtube_playback_reply_v1(200, ['ok'=>true, 'capture_key'=>vp3_youtube_capture_key_v1($pdo, $owner)]);
        case 'recent':
            agent_connection_youtube_results_cleanup_v1($pdo);
            vp3_youtube_playback_reply_v1(200, ['ok'=>true, 'enabled'=>vp3_youtube_capture_key_v1($pdo, $owner) !== '',
                'history'=>vp3_youtube_history_recent_v1($pdo, $owner)]);
        default:
            vp3_youtube_playback_reply_v1(422, ['ok'=>false]);
    }
} catch (AgentConnectionYoutubeExceptionV1 $error) {
    $status = $error->getCode();
    vp3_youtube_playback_reply_v1(in_array($status,[403,409,429,502,503],true)?$status:503,['ok'=>false]);
} catch (Throwable) {
    vp3_youtube_playback_reply_v1(503, ['ok'=>false]);
}
