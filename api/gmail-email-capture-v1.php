<?php
declare(strict_types=1);
// Restoring highlights must not run incidental bootstrap maintenance or background work.
$gmailCaptureRaw=file_get_contents('php://input',false,null,0,460001);
$gmailCaptureProbe=is_string($gmailCaptureRaw)&&strlen($gmailCaptureRaw)<=460000?json_decode($gmailCaptureRaw,true,12):null;
if (is_array($gmailCaptureProbe)&&in_array($gmailCaptureProbe['action']??null,['highlights','chat_card','reply_get'],true)) define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
unset($gmailCaptureProbe);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
require_once dirname(__DIR__).'/includes/gmail-email-capture-v1.php';
require_once dirname(__DIR__).'/includes/agent-email-preferences-http-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') throw new DomainException('Use POST for email selections.',405);
    $raw=$gmailCaptureRaw;
    if (!is_string($raw)||strlen($raw)>460000) throw new DomainException('The email selection is too large.',413);
    $input=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
    if (!is_array($input)||array_is_list($input)) throw new DomainException('Choose a valid email selection action.',422);
    $reopen=in_array($input['action']??null,['reopen','chat_card','reply_prepare','reply_get'],true);
    $base=['action','owner_key','agent_id','conversation_id','csrf_token',...($reopen?[]:['source_ref'])];
    $fields=match($input['action']??null){'analyze'=>['request_id','mode','text','image','timezone','anchor'],'annotate'=>['request_id','text','note','anchor'],
        'prepare_chat'=>['request_id','text','note','anchor','capture_id','reading_id'],'handoff'=>['request_id','capture_id','route','query','status'],
        'action_issue'=>['request_id','capture_id','kind','status'],
        'reply_prepare'=>['capture_id','source_revision','request_id','instruction'],'reply_get'=>['capture_id','source_revision'],
        'get'=>['capture_id','request_id'],'reopen','chat_card'=>['capture_id'],'history','highlights'=>['cursor'],'calendar','reminder','task','chat'=>['text','fields','capture_id','request_id'],default=>throw new DomainException('Choose an email selection action.',422)};
    if (!is_array($input)||array_is_list($input)||array_diff(array_keys($input),[...$base,...$fields])||(!$reopen&&!is_string($input['source_ref']??null))) throw new DomainException('Choose a valid email selection action.',422);
    if (defined('VP3_PHONE_AGENT_NATIVE_V1')||vp3_participant_scope_v1()!==null) throw new DomainException('Open your private owner Chat to use email selections.',403);
    $user=current_user();
    if (!$user||!has_permission('chat.access',$user)) throw new DomainException('Sign in to use email selections.',401);
    if (($input['owner_key']??null)!==(string)$user['id']) throw new DomainException('The Chat account changed.',409);
    if (!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token'])) throw new DomainException('Refresh Chat before using this email.',419);
    if (!is_int($input['agent_id']??null)||$input['agent_id']<0||!is_int($input['conversation_id']??null)||$input['conversation_id']<1) throw new DomainException('Open a saved private Chat.',422);
    $pdo=db();if (!$pdo instanceof PDO) throw new DomainException('Email selection storage is unavailable.',503);
    $agent=vp3_agent_chat_resolve_agent_v380($pdo,$user,$input['agent_id']);$principal=vp3_agent_chat_principal_v380($user,$agent);
    $draftKey=$_SESSION['agent_connection_email_review_v1']??=bin2hex(random_bytes(32));
    $current=agent_email_preferences_http_current_v1($pdo,$user,$principal,$input['conversation_id']);
    $source=$reopen?null:gmail_email_capture_source_open_v1($user,$input['source_ref']);session_write_close();
    if ($input['action']==='get'&&isset($input['request_id'])) {
        if (isset($input['capture_id'])||!is_string($input['request_id'])||!preg_match('/\A[a-f0-9]{32}\z/D',$input['request_id'])) throw new DomainException('Choose one saved analysis request.',422);
        $input['capture_id']=substr(gmail_email_capture_hash_v1([(int)$user['id'],$input['agent_id'],$input['conversation_id'],$input['request_id']]),0,32);
    }
    if (in_array($input['action'],['get','reopen','chat_card'],true)&&(!is_string($input['capture_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['capture_id']))) throw new DomainException('Choose a saved email analysis.',422);
    if (in_array($input['action'],['history','highlights'],true)&&isset($input['cursor'])&&!is_string($input['cursor'])) throw new DomainException('Refresh the saved analysis list.',422);
    if(in_array($input['action'],['calendar','reminder','task','chat'],true)&&isset($input['request_id'])&&(!is_string($input['request_id'])||!preg_match('/\A[a-f0-9]{32}\z/D',$input['request_id'])))throw new DomainException('Choose a valid capture action request.',422);
    if($input['action']==='action_issue'&&($input['status']??null)!=='unconfirmed')throw new DomainException('Only an unconfirmed browser outcome can be reported.',422);
    if ($input['action']==='analyze') ignore_user_abort(true);
    $result=match($input['action']) {
        'analyze'=>['capture'=>gmail_email_capture_analyze_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input,$current)],
        'annotate'=>['capture'=>gmail_email_capture_annotate_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input,$current)],
        'prepare_chat'=>gmail_email_capture_chat_prepare_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input,$current),
        'handoff'=>gmail_email_capture_chat_handoff_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input,$current),
        'action_issue'=>gmail_email_capture_chat_issue_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input,$current),
        'reply_prepare'=>gmail_email_capture_reply_prepare_v1($pdo,$user,$input['agent_id'],$input['conversation_id'],$input,$draftKey,$current),
        'reply_get'=>gmail_email_capture_reply_get_v1($pdo,$user,$input['agent_id'],$input['conversation_id'],$input,$draftKey,$current),
        'chat_card'=>(static function()use($pdo,$user,$input,$current):array{
            $card=gmail_email_capture_chat_resolve_v1($pdo,$user,$input['agent_id'],$input['conversation_id'],$input['capture_id'],$current)['card'];
            return ['card'=>$card,'chat_message_id'=>$card['chat_message_id']];
        })(),
        'get'=>['capture'=>gmail_email_capture_get_v1($pdo,$user,$principal,$input['conversation_id'],$source,(string)($input['capture_id']??''),$current)],
        'reopen'=>gmail_email_capture_reopen_v1($pdo,$user,$principal,$input['conversation_id'],$input['capture_id'],$current),
        'history'=>['history'=>gmail_email_capture_history_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input['cursor']??null,$current)],
        'highlights'=>['highlights'=>gmail_email_capture_highlights_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input['cursor']??null,$current)],
        'task','chat'=>['saved'=>gmail_email_capture_finding_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input['action'],$input,$current)],
        default=>['saved'=>gmail_email_capture_save_v1($pdo,$user,$principal,$input['conversation_id'],$source,$input['action'],$input,$current)],
    };
    $current();echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    $code=(int)$e->getCode();if ($e instanceof JsonException||$e instanceof InvalidArgumentException) $code=422;
    if ($e instanceof PDOException||!in_array($code,[401,403,404,405,409,413,419,422,429,502,503],true)) $code=503;
    $issue=[];
    if(in_array($code,[422,429,502,503],true)&&isset($pdo,$user,$principal,$source,$current)&&is_array($source)
        &&in_array($input['action']??null,['calendar','reminder','task','chat'],true)&&is_string($input['capture_id']??null)
        &&is_string($input['request_id']??null)&&preg_match('/\A[a-f0-9]{32}\z/D',$input['request_id'])){
        try{$issue=gmail_email_capture_chat_issue_v1($pdo,$user,$principal,$input['conversation_id'],$source,
            ['capture_id'=>$input['capture_id'],'request_id'=>$input['request_id'],'kind'=>$input['action'],'status'=>$code===422?'failed':'unconfirmed'],$current);}
        catch(Throwable $ignored){} // Keep the original failure when its source/card cannot be verified.
    }
    http_response_code($code);
    echo json_encode(['ok'=>false,'error'=>$e instanceof DomainException||$e instanceof AgentConnectionExceptionV1||$e instanceof AgentConnectionGmailExceptionV1?$e->getMessage():'The email selection could not be verified. Reopen the email and check the saved analysis.']+$issue,JSON_INVALID_UTF8_SUBSTITUTE);
}
