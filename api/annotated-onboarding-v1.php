<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/extension-device-auth-v2001.php';
require_once dirname(__DIR__).'/includes/annotated-limits-v1.php';
require_once dirname(__DIR__).'/includes/annotated-onboarding-v1.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
vp3_extension_apply_cors_v2001();
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-VP3-Extension-Version, X-VP3-Contract-Version');
header('Access-Control-Allow-Methods: POST, OPTIONS');
$requestId = vp3_annotated_request_id_v1();
$reply = static function(int $status, string $message = '', ?array $state = null) use ($requestId): never {
    http_response_code($status);
    if ($status !== 204) {
        $data = $state === null ? ['ok'=>false, 'error'=>['message'=>$message]] : ['ok'=>true, 'state'=>$state];
        echo json_encode(['request_id'=>$requestId] + $data, JSON_UNESCAPED_SLASHES);
    }
    exit;
};

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') $reply(204);
if ($method !== 'POST') $reply(405, 'Use the annotation setup form.');
try {
    $pdo = db();
    if (!$pdo) $reply(503, 'Annotation setup is unavailable.');
    if (isset($GLOBALS['VP3_PARTICIPANT_RESOURCE_SCOPE_V1']) || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1() !== null)) {
        $reply(403, 'Use your own account to review annotation setup.');
    }
    $action = $_POST['action'] ?? '';
    $extension = isset($_SERVER['HTTP_AUTHORIZATION']) || vp3_extension_bearer_token_v2000() !== ''
        || isset($_SERVER['HTTP_X_VP3_CONTRACT_VERSION']);
    if ($extension) {
        if (($_SERVER['HTTP_X_VP3_CONTRACT_VERSION'] ?? '') !== '1') $reply(422, 'Unsupported Browser Companion version.');
        if (!vp3_extension_device_token_schema_ready_v2100($pdo)) $reply(503, 'Browser Companion is unavailable.');
        $session = vp3_extension_session_authenticate_v2001($pdo);
        if (!$session || ($session['auth_type'] ?? '') !== 'device_token') $reply(401, 'Reconnect Browser Companion.');
        if (!vp3_extension_session_has_capability_v2001($session, 'team.chat.read') || $action !== 'review') {
            $reply(403, 'This browser cannot perform that action.');
        }
        $userId = (int)$session['user_id'];
        $account = vp3_extension_user_for_permission_v2001($pdo, $userId);
    } else {
        $account = current_user();
        $userId = (int)($account['id'] ?? 0);
        if ($userId < 1) $reply(401, 'Sign in to review annotation progress.');
        if (!is_string($_POST['csrf_token'] ?? null) || !verify_csrf()) $reply(419, 'Refresh the page and try again.');
    }
    if (!$account || !has_permission('account.access', $account)) $reply(403, 'Account access is required.');
    if (!vp3_annotated_onboarding_ready_v1($pdo)) $reply(503, 'Annotation setup needs the latest Database Upgrade.');
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (!in_array($action, ['review','dismiss'], true)) $reply(422, 'Choose an annotation setup action.');
    vp3_annotated_guard_v1($pdo, $userId, 'release_state');
    $reply(200, '', vp3_annotated_onboarding_v1($pdo, $userId, $action));
} catch (Throwable) {
    error_log('Annotation progress unavailable ['.$requestId.']');
    $reply(503, 'Annotation progress is unavailable. Try again later.');
}
