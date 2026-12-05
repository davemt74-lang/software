<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
require_once dirname(__DIR__).'/includes/video-export-v1.php';
require_once dirname(__DIR__).'/includes/video-export-chat-v1.php';

vp3_phone_http_headers_v1();
try {
    vp3_phone_http_transport_v1();
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') throw new RuntimeException('Use POST for video exports.',405);
    $user = current_user();
    if (!$user) throw new RuntimeException('Sign in to export this project.',401);
    if (!hash_equals(vp3_catch_up_page_binding_v1($user),(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??''))) {
        throw new RuntimeException('Reload the Video Editor before continuing.',403);
    }
    $input = vp3_phone_http_json_v1();
    if (!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token'])) {
        throw new RuntimeException('Your session changed. Reload the editor.',419);
    }
    $pdo = db();
    if (!$pdo) throw new RuntimeException('Video export storage is unavailable.',503);
    $authority = static fn(bool $lock):array=>vp3_phone_agent_workspace_owner_v1($pdo,$user,$lock);
    $live = $authority(false);
    if (!vp3_video_export_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade to enable MP4 export.',503);
    $action = $input['action']??null;
    if ($action==='retry') {
        $id = $input['export_id']??null;
        $message = $input['message_id']??null;
        if (array_diff(array_keys($input),['action','export_id','message_id','csrf_token'])
            || !is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) || !is_int($message) || $message<1) {
            throw new RuntimeException('Choose an exact failed export in Chat.',422);
        }
        vp3_phone_http_send_v1(vp3_video_export_chat_retry_v1($pdo,$id,$message,$authority));
        exit;
    }
    $project = $input['project_id']??null;
    $fields = ['action','project_id','csrf_token'];
    if ($action==='enqueue') $fields = [...$fields,'revision','chat_origin'];
    if (!in_array($action,['list','enqueue'],true)||!is_int($project)||$project<1||array_diff(array_keys($input),$fields)) {
        throw new RuntimeException('Choose a saved project to export.',422);
    }
    if ($action==='list') {
        vp3_phone_http_send_v1(vp3_video_export_list_v1($pdo,$live,$project));
        exit;
    }
    $revision = $input['revision']??null;
    if (!is_string($revision)||!preg_match('/^[a-f0-9]{64}$/D',$revision)) throw new RuntimeException('Save the project before exporting.',422);
    $origin = $input['chat_origin']??[];
    if (!is_array($origin) || ($origin && (array_diff(array_keys($origin),['agent_id','conversation_id'])
        || !is_int($origin['agent_id']??null) || $origin['agent_id']<0
        || !is_int($origin['conversation_id']??null) || $origin['conversation_id']<1))) {
        throw new RuntimeException('Choose a private Chat for this export.',422);
    }
    vp3_phone_http_send_v1(vp3_video_export_enqueue_v1($pdo,(int)$live['id'],$project,$revision,$authority,$origin));
} catch (Throwable $error) {
    $status = (int)$error->getCode();
    if (!($error instanceof RuntimeException)||$error instanceof PDOException
        ||!in_array($status,[401,403,404,405,409,413,415,419,422,503],true)) $status=500;
    http_response_code($status);
    $message = match ($status) {
        500=>'The export request could not be confirmed. Try again.',
        403=>'Open the export from your authorized private account session.',
        default=>$error->getMessage(),
    };
    echo json_encode(['ok'=>false,'error'=>$message],JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
}
