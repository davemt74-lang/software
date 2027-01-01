<?php
declare(strict_types=1);
// Preserve normal authentication and subscription gates but skip runtime workers.
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/homeserver-health-r7.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

function homeserver_health_reply_r7(int $code,array $data=[]): never
{
    http_response_code($code);
    echo json_encode(['ok'=>$code===200]+$data, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD']??'')!=='GET') {
    header('Allow: GET');
    homeserver_health_reply_r7(405);
}
if ($_GET || $_POST) homeserver_health_reply_r7(422);
$user=current_user();
$owner=(int)($user['id']??0);
if ($owner<1 || (string)$owner!==($_SERVER['HTTP_X_VP3_HEALTH_OWNER']??'')
    || !has_permission('account.access',$user)
    || (function_exists('vp3_participant_scope_v1') && vp3_participant_scope_v1()!==null)) {
    homeserver_health_reply_r7(403);
}
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
try {
    $at=time();
    $status=homeserver_health_snapshot_r7(db(),$owner,$at);
    homeserver_health_reply_r7(200,['owner'=>$owner,'checked'=>gmdate('c',$at),'status'=>$status]);
} catch (Throwable) {
    // The older endpoint's error fallback performs a live status action.
    homeserver_health_reply_r7(503);
}
