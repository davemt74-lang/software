<?php
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';
$history=function_exists('request_performance_chat_history_read') && request_performance_chat_history_read();
if($history){
    $input=json_decode((string)file_get_contents('php://input'),true);
    if(!is_array($input))$input=$_POST;
}
if($history&&($input['action']??null)==='load'){
    require_once dirname(__DIR__).'/includes/agent-chat-replay-v1.php';
}else{
    require_once dirname(__DIR__) . '/includes/chat-execution-v019.php';
    require_once dirname(__DIR__) . '/includes/homeserver-agent-v025.php';
    require_once dirname(__DIR__) . '/includes/agent-chat-boundary-v380.php';
    require_once dirname(__DIR__) . '/includes/agent-tool-authorization-v400.php';
    require_once dirname(__DIR__) . '/includes/agent-work-control-v173.php';
    require_once dirname(__DIR__) . '/includes/user-calendar-v1300.php';
    require_once dirname(__DIR__) . '/includes/user-calendar-agent-v1300.php';
    require_once dirname(__DIR__) . '/includes/knowledge-retrieval-v162.php';
    require_once dirname(__DIR__) . '/includes/browser-context-v2130.php';
    require_once dirname(__DIR__) . '/includes/video-meetings-memory-v18120.php';
    require_once dirname(__DIR__) . '/includes/video-meetings-commitment-command-v18230-chat.php';
    require_once dirname(__DIR__) . '/includes/agent-chat-runtime-v2160.php';
    require_once dirname(__DIR__) . '/includes/initiative-product-launch-v1.php';
    require_once dirname(__DIR__) . '/includes/agent-initiative-research-canvas-v1.php';
    require_once dirname(__DIR__) . '/includes/agent-connection-gmail-inbox-initial-v1.php';
}
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
$user=current_user();if(!$user||!has_permission('chat.access',$user)){http_response_code(403);echo json_encode(['ok'=>false,'error'=>'Chat access is not available for this account.']);exit;}
if(isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])&&!hash_equals(vp3_catch_up_page_binding_v1($user),(string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])){
    http_response_code(403);echo json_encode(['ok'=>false,'code'=>'account_changed','error'=>'Your Chat session changed. Refresh the page and try again.']);exit;
}
$pdo=db();if(!$pdo||!table_exists('chat_conversations')||!user_agent_system_schema_ready_v236($pdo)){http_response_code(503);echo json_encode(['ok'=>false,'error'=>'Agent Chat storage is not ready. An administrator needs to run the database upgrade.']);exit;}
$userId=(int)$user['id'];
$requestedAgentId=max(0,(int)($_GET['agent']??0));
try{$activeAgent=vp3_agent_chat_resolve_agent_v380($pdo,$user,$requestedAgentId);}catch(RuntimeException $e){http_response_code(404);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);exit;}
$principal=vp3_agent_chat_principal_v380($user,$activeAgent,$pdo);
if(!$history){
    $input=json_decode((string)file_get_contents('php://input'),true);
    if(!is_array($input))$input=$_POST;
}
if (isset($_SERVER['HTTP_X_VP3_CHAT_STORAGE']) ||
    array_intersect(['chat_storage','storage_destination','home_storage','private_home'],array_keys($input+$_GET+$_POST))) {
    require_once dirname(__DIR__).'/includes/chat-storage-gate-r7.php';
    vp3_check_chat_storage_r7($input);
}
$action=(string)($input['action']??'send');
$csrf=(string)($input['csrf_token']??'');if($csrf===''||!hash_equals(csrf_token(),$csrf)){http_response_code(419);echo json_encode(['ok'=>false,'error'=>'Session expired. Refresh the page and try again.']);exit;}
// Authentication, page binding and CSRF have been verified. Release the session
// before history checks and activity polls wait for storage or source proofs.
if(in_array($action,['list','load','messages_after','history_findings','activity'],true)&&session_status()===PHP_SESSION_ACTIVE)session_write_close();

function chat_v236_scope_sql(?array $agent,string $alias='c'): array{return vp3_agent_chat_scope_sql_v380($agent,$alias);}
function chat_v236_conversation(PDO $pdo,int $conversationId,int $userId,?array $agent): ?array{return vp3_agent_chat_conversation_v380($pdo,$conversationId,$userId,$agent);}
function chat_v236_authorized_media(array $media,array $context): array{$titles=[];foreach($context as $item){$source=(string)($item['source']??'');if(str_starts_with($source,'database:track:')||str_starts_with($source,'artist:track:'))$titles[mb_strtolower(trim((string)($item['title']??'')))]=true;}if(!$titles)return [];return array_values(array_filter($media,static function(array $item)use($titles):bool{$title=mb_strtolower(trim((string)($item['title']??'')));return $title!==''&&isset($titles[$title]);}));}
function chat_v236_calendar_context_events(array $awareness): array{$events=[];if(empty($awareness['available']))return $events;$current=is_array($awareness['current']??null)?$awareness['current']:null;if($current){$events[]=['id'=>'calendar-current-'.(string)($current['ref']??''),'type'=>'event','event_kind'=>'calendar_current','title'=>(string)($current['title']??'Current commitment'),'summary'=>'In progress until '.(string)($current['end_local']??'').'.','source'=>'calendar_awareness'];}$next=is_array($awareness['next']??null)?$awareness['next']:null;if($next){$events[]=['id'=>'calendar-next-'.(string)($next['ref']??''),'type'=>'event','event_kind'=>'calendar_next','title'=>(string)($next['title']??'Next commitment'),'summary'=>'Starts '.(string)($next['start_local']??'').' · '.max(0,(int)($next['starts_in_minutes']??0)).' minutes from now.','source'=>'calendar_awareness'];}foreach(array_slice((array)($awareness['conflicts']??[]),0,2) as $index=>$conflict){if(!is_array($conflict))continue;$events[]=['id'=>'calendar-conflict-'.$index.'-'.sha1((string)($conflict['left_ref']??'').'|'.(string)($conflict['right_ref']??'')),'type'=>'event','event_kind'=>'calendar_conflict','title'=>'Calendar overlap','summary'=>(string)($conflict['left_title']??'Scheduled item').' overlaps '.(string)($conflict['right_title']??'Scheduled item').' by about '.max(1,(int)($conflict['overlap_minutes']??0)).' minutes.','source'=>'calendar_awareness'];}return array_slice($events,0,4);}

try{
if($action==='list'){
    $mainId=vp3_main_feed_v1($pdo,$userId)['conversation_id']??0;
    $rows=vp3_agent_chat_history_v380($pdo,$userId,$activeAgent,$mainId);
    echo json_encode(['ok'=>true,'conversations'=>$rows,'agent_name'=>(string)$principal['display_name'],'agent_id'=>(int)$principal['agent_id']]);exit;
}
if($action==='activity'){
    $activeConversationId=0;
    if(array_key_exists('conversation_id',$input)){
        $activeConversationId=max(0,(int)$input['conversation_id']);
        if($activeConversationId>0&&!chat_v236_conversation($pdo,$activeConversationId,$userId,$activeAgent)){
            throw new RuntimeException('Conversation not found for this agent.');
        }
    }else{
        $feed=vp3_main_feed_v1($pdo,$userId);
        if($feed && $feed['agent_id']===(int)($activeAgent['id']??0)) $activeConversationId=$feed['conversation_id'];
    }
    if($activeConversationId>0){
        require_once dirname(__DIR__).'/includes/operator-callback-reminders-v1.php';
        vp3_callback_reminder_tick_v1($pdo,['owner_user_id'=>$userId,'agent_id'=>(int)$principal['agent_id'],'conversation_id'=>$activeConversationId]);
    }
    $phoneUpdates=vp3_phone_chat_updates_v1($pdo,$user,$principal,$input);
    $initiativeUpdates=vp3_agent_chat_followthrough_updates_v2160($pdo,$user,$principal,$activeConversationId,$input);
    initiative_product_launch_chat_v1($pdo,$userId,(int)$principal['agent_id'],$activeConversationId);
    player_process_show_reminders($user);
    $activeMessageId=0;if($activeConversationId>0){$m=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM chat_messages WHERE conversation_id=?');$m->execute([$activeConversationId]);$activeMessageId=(int)$m->fetchColumn();}if(!table_exists('notifications')){echo json_encode(['ok'=>true,'updates'=>[],'latest_id'=>0,'unread_count'=>0,'conversation_id'=>$activeConversationId,'latest_message_id'=>$activeMessageId,'phone_updates'=>$phoneUpdates,'initiative_updates'=>$initiativeUpdates]);exit;}$afterId=max(0,(int)($input['after_id']??0));if($afterId>0){$n=$pdo->prepare("SELECT id,type,title,body,target_url,created_at FROM notifications WHERE user_id=? AND id>? AND type IN ('agent_track_share','producer_track_share','agent_supervisor_listen','stem_region_note','production_note','new_track_release','new_album_release','show_reminder','artist_post','release_deadline','release_action') ORDER BY id ASC LIMIT 30");$n->execute([$userId,$afterId]);$updates=$n->fetchAll();}else{$n=$pdo->prepare("SELECT id,type,title,body,target_url,created_at FROM notifications WHERE user_id=? AND type IN ('agent_track_share','producer_track_share','agent_supervisor_listen','stem_region_note','production_note','new_track_release','new_album_release','show_reminder','artist_post','release_deadline','release_action') AND created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY) ORDER BY id DESC LIMIT 10");$n->execute([$userId]);$updates=array_reverse($n->fetchAll());}$latest=$pdo->prepare("SELECT COALESCE(MAX(id),0) FROM notifications WHERE user_id=? AND type IN ('agent_track_share','producer_track_share','agent_supervisor_listen','stem_region_note','production_note','new_track_release','new_album_release','show_reminder','artist_post','release_deadline','release_action')");$latest->execute([$userId]);echo json_encode(['ok'=>true,'updates'=>$updates,'latest_id'=>(int)$latest->fetchColumn(),'unread_count'=>notification_unread_count($user),'conversation_id'=>$activeConversationId,'latest_message_id'=>$activeMessageId,'phone_updates'=>$phoneUpdates,'initiative_updates'=>$initiativeUpdates],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
if($action==='first_chat'){
    $row=vp3_first_chat_v1($pdo,$userId,(int)($activeAgent['id']??0),(int)artist_workspace_v181_scope_id($user));
    echo json_encode(['ok'=>true,'conversation_id'=>(int)($row['id']??0)]);exit;
}
if($action==='new'){$workspaceId=artist_workspace_v181_scope_id($user);$conversation=vp3_agent_chat_create_conversation_v380($pdo,$user,$activeAgent,'New chat',$workspaceId);echo json_encode(['ok'=>true,'conversation_id'=>(int)$conversation['id']]);exit;}
if($action==='load'){
    $historyStarted=hrtime(true);
    if(isset($_SERVER['REQUEST_TIME_FLOAT'])){
        header(sprintf('Server-Timing: history_setup;dur=%.1F',max(0,microtime(true)-(float)$_SERVER['REQUEST_TIME_FLOAT'])*1000),false);
    }
    $conversationId=(int)($input['conversation_id']??0);
    $conversation=chat_v236_conversation($pdo,$conversationId,$userId,$activeAgent);
    if(!$conversation){http_response_code(404);echo json_encode(['ok'=>false,'code'=>'conversation_not_found','error'=>'Conversation not found for this agent.']);exit;}
    require_once dirname(__DIR__).'/includes/agent-chat-history-page-v1.php';
    $agentId=(int)$principal['agent_id'];
    header('X-VP3-History-Stage: rows');
    $window=vp3_chat_history_window_v1($pdo,$conversationId,$input,$userId,$agentId);
    $rows=vp3_agent_chat_include_source_v380($pdo,$user,$activeAgent,$conversationId,$window['rows'],$input['source_message_id']??null);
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
    $json=json_encode(['ok'=>true,'conversation'=>$conversation,'messages'=>$messages,'history_page'=>$window['page'],'agent_name'=>(string)$principal['display_name']],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    header('X-VP3-History-Stage: ready');
    echo $json;
    exit;
}
if($action==='messages_after' || $action==='history_findings'){
    $conversationId=(int)($input['conversation_id']??0);
    if(!chat_v236_conversation($pdo,$conversationId,$userId,$activeAgent))throw new RuntimeException('Conversation not found for this agent.');
    if($action==='history_findings'){
        require_once dirname(__DIR__).'/includes/agent-chat-history-page-v1.php';
        $result=vp3_chat_history_findings_v1($pdo,$user,(int)$principal['agent_id'],$conversationId,$input);
        echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        exit;
    }
    $afterId=max(0,(int)($input['after_id']??0));
    $pending=$input['pending_message_ids']??[];
    if(!is_array($pending)||!array_is_list($pending)||count($pending)>40){
        throw new RuntimeException('Invalid pending message IDs.',422);
    }
    foreach($pending as $id){
        if(!is_int($id)||$id<1||$id>9007199254740991)throw new RuntimeException('Invalid pending message ID.',422);
    }
    $pending=array_values(array_unique($pending));
    $retry=$pending?' OR id IN ('.implode(',',array_fill(0,count($pending),'?')).')':'';
    $stmt=$pdo->prepare('SELECT id,role,message,context_json,created_at FROM chat_messages
        WHERE conversation_id=? AND (id>?'.$retry.') ORDER BY id ASC LIMIT '.(80+count($pending)));
    $stmt->execute([$conversationId,$afterId,...$pending]);
    $agentId=(int)$principal['agent_id'];
    $messages=vp3_agent_chat_history_content_v2160($pdo,$user,$agentId,$conversationId,$stmt->fetchAll(),$input);
    echo json_encode(['ok'=>true,'conversation_id'=>$conversationId,'messages'=>$messages],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    exit;
}
if($action==='delete'){$conversationId=(int)($input['conversation_id']??0);if(!chat_v236_conversation($pdo,$conversationId,$userId,$activeAgent))throw new RuntimeException('Conversation not found for this agent.');vp3_main_feed_guard_v1($pdo,$userId,$conversationId);homeserver_agent_v018_forget($userId,$conversationId);$pdo->prepare('DELETE FROM chat_conversations WHERE id=? AND user_id=?')->execute([$conversationId,$userId]);echo json_encode(['ok'=>true]);exit;}
if($action==='send'){
    if(($_SERVER['HTTP_X_VP3_CONVERSATION_TRACE']??null)==='1'){
        require_once dirname(__DIR__).'/includes/conversation-trace-v1.php';
        Vp3ConversationTraceV1::start();
    }
    $brainAllowed=personal_capability_has_v242('agent_brain.access',$user);
    $payload=vp3_agent_chat_send_v2160($pdo,$user,$activeAgent,$principal,$input,$brainAllowed,allowConnectedSites:true);
    $payload=($GLOBALS['vp3_conversation_trace_v1']??null)?->response($payload)??$payload;
    echo json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    exit;
}
throw new RuntimeException('Unknown chat action.');
}catch(Throwable $e){
    $captureError=array_key_exists('gmail_capture_v1',$input??[])||array_key_exists('chat_sources_v1',$input??[]);
    $followthroughError=$e instanceof VP3InitiativeReplyExceptionV2160||array_key_exists('initiative_reply',$input??[])||($action==='activity'&&array_key_exists('initiative_message_ids',$input??[]));
    $status=$followthroughError&&in_array((int)$e->getCode(),[403,404,409,422,503],true)?(int)$e->getCode():($followthroughError?503:400);
    if($e instanceof Vp3AdminReportExceptionV1)$status=(int)$e->getCode();
    if($e instanceof Vp3ChatSessionExceptionV8)$status=(int)$e->getCode();
    if($captureError)$status=in_array((int)$e->getCode(),[403,404,409,422,429,502,503],true)?(int)$e->getCode():503;
    http_response_code($status);
    $error=$followthroughError?($status===409?'initiative_reply_stale':($status===403?'initiative_reply_forbidden':'initiative_reply_unavailable')):$e->getMessage();
    if($captureError)$error=$e instanceof DomainException?$e->getMessage():'The source request could not be confirmed. Your request is kept; refresh its results before trying again.';
    $reason=$action==='send'&&$followthroughError&&$status===503?vp3_agent_chat_followthrough_failure_reason_v2160($e):null;
    $failure=['ok'=>false,'error'=>$error]+($reason===null?[]:['followthrough_reason'=>$reason]);
    echo json_encode(($GLOBALS['vp3_conversation_trace_v1']??null)?->response($failure,$e)??$failure);
}
