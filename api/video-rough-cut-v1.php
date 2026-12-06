<?php
declare(strict_types=1);

define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
require_once dirname(__DIR__).'/includes/agent-specialist-runtime-v1.php';
require_once dirname(__DIR__).'/includes/agent-video-rough-cut-v1.php';

vp3_phone_http_headers_v1();
try {
    vp3_phone_http_transport_v1();
    if (($_SERVER['REQUEST_METHOD']??'') !== 'POST') throw new RuntimeException('Use POST for rough cuts.',405);
    $user = current_user();
    if (!$user) throw new RuntimeException('Sign in to create a rough cut.',401);
    if (!hash_equals(vp3_catch_up_page_binding_v1($user),(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??''))) {
        throw new RuntimeException('Your page changed. Reload it before continuing.',403);
    }
    $input = vp3_phone_http_json_v1(['save','story_save']);
    if (!is_string($input['csrf_token']??null) || !hash_equals(csrf_token(),$input['csrf_token'])) {
        throw new RuntimeException('Your session changed. Reload the page before continuing.',419);
    }
    $pdo = db();
    if (!$pdo) throw new RuntimeException('Video project storage is unavailable.',503);
    $authority = static function(bool $lock) use ($pdo,$user): void {
        $live = vp3_phone_agent_workspace_owner_v1($pdo,$user,$lock);
        vp3_specialist_runtime_assert_v1($pdo,$live,'video');
    };
    $authority(false);
    if (!vp3_video_rough_cut_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade to create rough cuts.',503);
    $action = $input['action']??null;
    $owner = (int)$user['id'];
    $allowed = match ($action) {
        'projects'=>['before'],
        'preview'=>['project_id'],
        'story_preview'=>['production_id','story_id'],
        'story_save'=>['production_id','story_id','project_revision','operation_id','takes'],
        'save'=>['project_id','project_revision','operation_id','takes'],
        default=>throw new RuntimeException('Unknown rough cut action.',422),
    };
    if (array_diff(array_keys($input),['csrf_token','action',...$allowed])) throw new RuntimeException('Invalid rough cut request.',422);
    if ($action === 'projects') {
        $before = $input['before']??0;
        if (!is_int($before) || $before < 0) throw new RuntimeException('Invalid project page.',422);
        vp3_phone_http_send_v1(vp3_video_rough_cut_projects_v1($pdo,$owner,$before));
        exit;
    }
    if ($action==='story_preview' || $action==='story_save') {
        $scope=['production_id'=>vp3_phone_camera_id_v1($input['production_id']??null),'story_id'=>vp3_phone_camera_id_v1($input['story_id']??null)];
        $result=$action==='story_save'?vp3_video_rough_cut_save_v1($pdo,$owner,0,$input,$authority,$scope)
            :vp3_phone_transaction_v1($pdo,static function() use ($pdo,$owner,$scope,$authority) {
                $authority(true);
                return vp3_video_rough_cut_story_preview_v1($pdo,$owner,$scope);
            });
        vp3_phone_http_send_v1($result);
        exit;
    }
    $project = $input['project_id']??null;
    if (!is_int($project) || $project < 1) throw new RuntimeException('Choose a saved video project.',422);
    vp3_phone_http_send_v1($action === 'preview' ? vp3_video_rough_cut_preview_v1($pdo,$owner,$project)
        : vp3_video_rough_cut_save_v1($pdo,$owner,$project,$input,$authority));
} catch (Throwable $error) {
    $status = (int)$error->getCode();
    if (!($error instanceof RuntimeException) || $error instanceof PDOException
        || !in_array($status,[401,403,404,405,409,413,415,419,422,503],true)) $status=500;
    http_response_code($status);
    $message = match ($status) {
        500=>'The rough cut could not be saved. Retry the same draft.',
        401=>'Sign in to use the Video Specialist.',
        403=>$error instanceof Vp3SpecialistUnavailableV1 && in_array($error->reason,['owner_disabled','user_disabled'],true)
            ? 'Enable Video Specialist in your specialist settings, then reopen the rough cut.'
            : 'Open the Video Specialist from an authorized private owner session.',
        default=>$error->getMessage(),
    };
    echo json_encode(['ok'=>false,'error'=>$message],JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}
