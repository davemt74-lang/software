<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
require_once dirname(__DIR__).'/includes/production-desk-v1.php';
vp3_phone_http_headers_v1();
try {
    vp3_phone_http_transport_v1();
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST');throw new RuntimeException('Use POST for Production Desk.',405); }
    $user=current_user();
    if (!$user) throw new RuntimeException('Sign in to open your productions.',401);
    if (!hash_equals(vp3_catch_up_page_binding_v1($user),(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??''))) throw new RuntimeException('Your session changed. Refresh Production Desk.',403);
    $in=vp3_phone_http_json_v1(['layout_save','node_edit','node_add','story_create','series_create','folder_create','filter_save','task_create','task_progress','task_reply','video_record_delivery','video_review','video_release_checklist','video_revision_response']);
    if (!is_string($in['csrf_token']??null)||!hash_equals(csrf_token(),$in['csrf_token'])) throw new RuntimeException('Your session expired. Refresh Production Desk.',419);
    $action=$in['action']??null;
    if (!is_string($action)) throw new RuntimeException('Choose a desk action.',422);
    unset($in['action'],$in['csrf_token']);
    $pdo=db();if (!$pdo) throw new RuntimeException('Production Desk is temporarily unavailable.',503);
    $authority=static fn()=>vp3_phone_agent_workspace_owner_v1($pdo,$user,true);
    $authority();
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if (!vp3_desk_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for Production Desk.',503);
    $result=match($action) {
        'email_check'=>vp3_desk_email_check_v1($pdo,(int)$user['id'],$in,$authority),
        'email_read'=>vp3_desk_email_read_v1($pdo,(int)$user['id'],$in,$authority),
        'email_destinations'=>vp3_desk_email_destinations_v1($pdo,(int)$user['id'],$in,$authority),
        'email_picker'=>vp3_desk_email_picker_v1($pdo,(int)$user['id'],$in,$authority),
        'email_preview'=>vp3_desk_email_preview_v1($pdo,(int)$user['id'],$in,$authority),
        'email_attach'=>vp3_desk_email_attach_v1($pdo,(int)$user['id'],$in,$authority),
        'task_queue'=>vp3_production_task_queue_v1($pdo,(int)$user['id'],$in,$authority),
        default=>vp3_desk_call_v1($pdo,(int)$user['id'],$action,$in,$authority)
    };
    vp3_phone_http_send_v1($result);
} catch (Throwable $e) {
    $status=$e instanceof RuntimeException&&!($e instanceof PDOException)&&in_array((int)$e->getCode(),[401,403,404,405,409,413,415,419,422,429,503],true)?(int)$e->getCode():503;
    http_response_code($status);
    $message=$status===503?'Production Desk is unavailable. Run Database Upgrade if this release was just uploaded.':$e->getMessage();
    if(in_array($action??'', ['email_picker','email_preview','email_attach'],true)&&$e instanceof AgentConnectionGmailExceptionV1){
        $status=in_array((int)$e->getCode(),[401,403],true)?403:((int)$e->getCode()===404?404:503);
        http_response_code($status);
        $message=match($status){403=>'Gmail read access changed. Reconnect your inbox and reopen the email.',404=>'This email is no longer available. Search again.',default=>'Gmail could not be reached. Retry this email action.'};
    }
    elseif(in_array($action??'', ['email_picker','email_preview','email_attach'],true)&&(int)$e->getCode()===502){$status=503;http_response_code($status);$message='The Gmail response could not be verified. Search or open the email again.';}
    echo json_encode(['ok'=>false,'error'=>$message],JSON_THROW_ON_ERROR);
}
