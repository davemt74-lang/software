<?php
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
require_once dirname(__DIR__).'/includes/initiative-product-launch-v1.php';
require_once dirname(__DIR__).'/includes/agent-initiative-research-canvas-v1.php';
require_once dirname(__DIR__).'/includes/agent-connection-gmail-inbox-initial-v1.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$user = current_user();
if (!$user || !has_permission('chat.access', $user)) {
    http_response_code(403);
    echo json_encode(['ok'=>false,'error'=>'Chat access is not available for this account.']);
    exit;
}

if (isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']) &&
    !hash_equals(vp3_catch_up_page_binding_v1($user), (string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])) {
    http_response_code(403);
    echo json_encode(['ok'=>false,'code'=>'account_changed','error'=>'Your Chat session changed. Refresh the page and try again.']);
    exit;
}

$pdo = db();
if (!$pdo || !table_exists('chat_conversations')) {
    http_response_code(503);
    echo json_encode(['ok'=>false,'error'=>'Chat storage is not ready. An administrator needs to run the database upgrade.']);
    exit;
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

if (isset($_SERVER['HTTP_X_VP3_CHAT_STORAGE']) ||
    array_intersect(['chat_storage','storage_destination','home_storage','private_home'],array_keys($input+$_GET+$_POST))) {
    require_once dirname(__DIR__).'/includes/chat-storage-gate-r7.php';
    vp3_check_chat_storage_r7($input);
}
$csrf = (string)($input['csrf_token'] ?? '');
if ($csrf === '' || !hash_equals(csrf_token(), $csrf)) {
    http_response_code(419);
    echo json_encode(['ok'=>false,'error'=>'Session expired. Refresh the page and try again.']);
    exit;
}

$action = (string)($input['action'] ?? 'send');
$userId = (int)$user['id'];
if (in_array($action, ['list','load','messages_after','history_findings'], true) && session_status() === PHP_SESSION_ACTIVE) session_write_close();

function chat_conversation_owned(PDO $pdo, int $conversationId, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM chat_conversations WHERE id=? AND user_id=? LIMIT 1');
    $stmt->execute([$conversationId, $userId]);
    $row = $stmt->fetch();
    if($row&&(int)($row['user_agent_id']??0)>0&&!user_agent_get_v236($pdo,$userId,(int)$row['user_agent_id']))return null;
    return $row ?: null;
}

try {
    if ($action === 'list') {
        $mainId=vp3_main_feed_v1($pdo,$userId)['conversation_id']??0;
        $adminExclusion=user_agent_system_schema_ready_v236($pdo)?" AND NOT EXISTS (SELECT 1 FROM user_agents admin_a WHERE admin_a.id=c.user_agent_id AND admin_a.agent_role='platform_admin')":'';
        $stmt = $pdo->prepare(
            'SELECT c.id,(c.id='.(int)$mainId.') AS is_main_feed,c.title,c.created_at,c.updated_at,COALESCE(MAX(m.id),0) AS latest_message_id
             FROM chat_conversations c
             LEFT JOIN chat_messages m ON m.conversation_id=c.id
             WHERE c.user_id=?'.$adminExclusion.'
             GROUP BY c.id
             ORDER BY is_main_feed DESC,latest_message_id DESC,c.updated_at DESC,c.id DESC LIMIT 50'
        );
        $stmt->execute([$userId]);
        echo json_encode(['ok'=>true,'conversations'=>$stmt->fetchAll()]);
        exit;
    }

    if ($action === 'activity') {
        $watchRefreshAt=(int)($_SESSION['vp3_agent_crm_watch_refresh'][$userId]??0);
        $refreshWatch=function_exists('vp3_agent_crm_watchlist_refresh')&&$watchRefreshAt<time()-60;
        if($refreshWatch)$_SESSION['vp3_agent_crm_watch_refresh'][$userId]=time();
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        player_process_show_reminders($user);
        if($refreshWatch){
            try{vp3_agent_crm_watchlist_refresh($pdo,$user,7);}catch(Throwable $e){error_log('Agent CRM watchlist refresh failed: '.$e->getMessage());}
        }
        $activityScope = array_key_exists('conversation_id',$input) ? vp3_agent_chat_stream_scope_v380($pdo,$user,$input) : null;
        $activeConversationId = $activityScope['conversation_id'] ?? vp3_main_feed_v1($pdo,$userId)['conversation_id'] ?? 0;
        if ($activityScope) initiative_product_launch_chat_v1($pdo,$userId,$activityScope['agent_id'],$activeConversationId);
        $phoneUpdates=$activityScope?vp3_phone_chat_updates_v1($pdo,$user,$activityScope['principal'],$input):[];
        $initiativeUpdates=[];
        if(array_key_exists('initiative_message_ids',$input)){
            $activityScope??=vp3_agent_chat_stream_scope_v380($pdo,$user,$input);
            $initiativeUpdates=vp3_agent_chat_followthrough_updates_v2160($pdo,$user,$activityScope['principal'],$activeConversationId,$input);
        }
        $activeMessageId = 0;
        if ($activeConversationId > 0) {
            $messageStmt=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM chat_messages WHERE conversation_id=?');
            $messageStmt->execute([$activeConversationId]);
            $activeMessageId=(int)$messageStmt->fetchColumn();
        }

        if (!table_exists('notifications')) {
            echo json_encode([
                'ok'=>true,
                'updates'=>[],
                'latest_id'=>0,
                'unread_count'=>0,
                'conversation_id'=>$activeConversationId,
                'latest_message_id'=>$activeMessageId,
                'phone_updates'=>$phoneUpdates,'initiative_updates'=>$initiativeUpdates,
            ]);
            exit;
        }

        $afterId = max(0,(int)($input['after_id'] ?? 0));
        $activityTypes = "'agent_track_share','producer_track_share','agent_supervisor_listen','stem_region_note','production_note','new_track_release','new_album_release','show_reminder','artist_post','release_deadline','release_action','radar_security_action','radar_agent_visit_needs_attention','radar_external_security_action','radar_external_visit_needs_attention','agent_activity_radar_rate_limited','radar_agent_access_request','radar_agent_opportunity','radar_agent_conversion','radar_agent_watchlist'";

        if ($afterId > 0) {
            $stmt = $pdo->prepare(
                "SELECT id,type,title,body,target_url,created_at
                 FROM notifications
                 WHERE user_id=? AND id>?
                   AND type IN ({$activityTypes})
                 ORDER BY id ASC LIMIT 30"
            );
            $stmt->execute([$userId,$afterId]);
            $updates = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare(
                "SELECT id,type,title,body,target_url,created_at
                 FROM notifications
                 WHERE user_id=?
                   AND type IN ({$activityTypes})
                   AND created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)
                 ORDER BY id DESC LIMIT 10"
            );
            $stmt->execute([$userId]);
            $updates = array_reverse($stmt->fetchAll());
        }

        $latestStmt = $pdo->prepare(
            "SELECT COALESCE(MAX(id),0) FROM notifications
             WHERE user_id=?
               AND type IN ({$activityTypes})"
        );
        $latestStmt->execute([$userId]);
        $latestId = (int)$latestStmt->fetchColumn();

        echo json_encode([
            'ok'=>true,'updates'=>$updates,'latest_id'=>$latestId,
            'unread_count'=>notification_unread_count($user),
            'conversation_id'=>$activeConversationId,'latest_message_id'=>$activeMessageId,
            'phone_updates'=>$phoneUpdates,'initiative_updates'=>$initiativeUpdates,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if($action==='first_chat'){
    $row=vp3_first_chat_v1($pdo,$userId,(int)($activeAgent['id']??0),(int)artist_workspace_v181_scope_id($user));
    echo json_encode(['ok'=>true,'conversation_id'=>(int)($row['id']??0)]);exit;
}
if ($action === 'new') {
        $workspaceId = artist_workspace_v181_scope_id($user);
        $stmt = $pdo->prepare('INSERT INTO chat_conversations (user_id,artist_workspace_id,title) VALUES (?,?,?)');
        $stmt->execute([$userId, $workspaceId ?: null, 'New chat']);
        echo json_encode(['ok'=>true,'conversation_id'=>(int)$pdo->lastInsertId()]);
        exit;
    }

    if ($action === 'load') {
        $historyStarted=hrtime(true);
        if(isset($_SERVER['REQUEST_TIME_FLOAT'])){
            header(sprintf('Server-Timing: history_setup;dur=%.1F',max(0,microtime(true)-(float)$_SERVER['REQUEST_TIME_FLOAT'])*1000),false);
        }
        $conversationId = (int)($input['conversation_id'] ?? 0);
        $conversation = chat_conversation_owned($pdo, $conversationId, $userId);
        if (!$conversation) {
            http_response_code(404);
            echo json_encode(['ok'=>false,'code'=>'conversation_not_found','error'=>'Conversation not found.']);
            exit;
        }
        require_once dirname(__DIR__).'/includes/agent-chat-history-page-v1.php';
        $agentId=(int)($conversation['user_agent_id']??0);
        header('X-VP3-History-Stage: rows');
        $window=vp3_chat_history_window_v1($pdo,$conversationId,$input,$userId,$agentId);
        $rows=vp3_agent_chat_include_source_v380($pdo,$user,$agentId>0?['id'=>$agentId]:null,$conversationId,$window['rows'],$input['source_message_id']??null);
        $rowsReady=hrtime(true);
        header(sprintf('Server-Timing: history_rows;dur=%.1F',($rowsReady-$historyStarted)/1e6),false);
        header('X-VP3-History-Stage: cards');
        $timings = new Vp3ChatCardTimings();
        try {
            $messages=vp3_agent_chat_history_content_v2160($pdo,$user,$agentId,$conversationId,$rows,$input,$timings);
        } finally {
            $metrics = $timings->serverTiming();
            if ($metrics !== '') header('Server-Timing: '.$metrics, false);
        }
        header(sprintf('Server-Timing: history_cards;dur=%.1F',(hrtime(true)-$rowsReady)/1e6),false);
        header('X-VP3-History-Stage: encoding');
        $json=json_encode(['ok'=>true,'conversation'=>$conversation,'messages'=>$messages,'history_page'=>$window['page']],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        header('X-VP3-History-Stage: ready');
        echo $json;
        exit;
    }

    if ($action === 'messages_after' || $action==='history_findings') {
        $scope=vp3_agent_chat_stream_scope_v380($pdo,$user,$input);
        $conversationId=$scope['conversation_id'];
        if($conversationId<1)throw new RuntimeException('Conversation not found.');
        if($action==='history_findings'){
            require_once dirname(__DIR__).'/includes/agent-chat-history-page-v1.php';
            $result=vp3_chat_history_findings_v1($pdo,$user,(int)$scope['agent_id'],$conversationId,$input);
            echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
            exit;
        }
        $afterId=max(0,(int)($input['after_id']??0));
        $pending=$input['pending_message_ids']??[];
        if(!is_array($pending)||!array_is_list($pending)||count($pending)>40)throw new RuntimeException('Invalid pending message IDs.',422);
        foreach($pending as $id)if(!is_int($id)||$id<1||$id>9007199254740991)throw new RuntimeException('Invalid pending message ID.',422);
        $pending=array_values(array_unique($pending));
        $retry=$pending?' OR id IN ('.implode(',',array_fill(0,count($pending),'?')).')':'';
        $stmt=$pdo->prepare('SELECT id,role,message,context_json,created_at FROM chat_messages WHERE conversation_id=? AND (id>?'.$retry.') ORDER BY id ASC LIMIT '.(80+count($pending)));
        $stmt->execute([$conversationId,$afterId,...$pending]);
        $messages=vp3_agent_chat_history_content_v2160($pdo,$user,$scope['agent_id'],$conversationId,$stmt->fetchAll(),$input);
        echo json_encode(['ok'=>true,'conversation_id'=>$conversationId,'messages'=>$messages],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        exit;
    }

    if ($action === 'delete') {
        $conversationId = (int)($input['conversation_id'] ?? 0);
        if (!chat_conversation_owned($pdo, $conversationId, $userId)) throw new RuntimeException('Conversation not found.');
        vp3_main_feed_guard_v1($pdo,$userId,$conversationId);
        $pdo->prepare('DELETE FROM chat_conversations WHERE id=? AND user_id=?')->execute([$conversationId,$userId]);
        echo json_encode(['ok'=>true]);
        exit;
    }

    if ($action === 'send') {
        if(($_SERVER['HTTP_X_VP3_CONVERSATION_TRACE']??null)==='1'){
            require_once dirname(__DIR__).'/includes/conversation-trace-v1.php';
            Vp3ConversationTraceV1::start();
        }
        $scope=vp3_agent_chat_stream_scope_v380($pdo,$user,$input);
        $brainAllowed=personal_capability_has_v242('agent_brain.access',$user);
        $payload=vp3_agent_chat_send_v2160($pdo,$user,$scope['agent'],$scope['principal'],$input,$brainAllowed,allowConnectedSites:true);
        $payload=($GLOBALS['vp3_conversation_trace_v1']??null)?->response($payload)??$payload;
        echo json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        exit;
    }

    throw new RuntimeException('Unknown chat action.');
} catch (Throwable $e) {
    $captureError=array_key_exists('gmail_capture_v1',$input??[])||array_key_exists('chat_sources_v1',$input??[]);
    $followthroughError=$e instanceof VP3InitiativeReplyExceptionV2160||array_key_exists('initiative_reply',$input??[])||($action==='activity'&&array_key_exists('initiative_message_ids',$input??[]));
    $status=$followthroughError&&(in_array((int)$e->getCode(),[403,404,409,422,503],true))?(int)$e->getCode():($followthroughError?503:400);
    if($e instanceof Vp3AdminReportExceptionV1)$status=(int)$e->getCode();
    if($captureError)$status=in_array((int)$e->getCode(),[403,404,409,422,429,502,503],true)?(int)$e->getCode():503;
    http_response_code($status);
    $error=$followthroughError?($status===409?'initiative_reply_stale':($status===403?'initiative_reply_forbidden':'initiative_reply_unavailable')):$e->getMessage();
    if($captureError)$error=$e instanceof DomainException?$e->getMessage():'The source request could not be confirmed. Your request is kept; refresh its results before trying again.';
    $reason=$action==='send'&&$followthroughError&&$status===503?vp3_agent_chat_followthrough_failure_reason_v2160($e):null;
    $failure=['ok'=>false,'error'=>$error]+($reason===null?[]:['followthrough_reason'=>$reason]);
    echo json_encode(($GLOBALS['vp3_conversation_trace_v1']??null)?->response($failure,$e)??$failure);
}
