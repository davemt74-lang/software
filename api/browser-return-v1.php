<?php
declare(strict_types=1);

// This probe cannot sign in, renew a credential, issue a CSRF token or start
// any work. Only a subsequent top-level navigation can restore a session.
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');
$probe = (string)($_SERVER['HTTP_X_VP3_RETURN'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
    || !preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\.([a-f0-9]{64})\z/D',$probe,$parts)) {
    http_response_code(400);
    exit;
}
$token = vp3_web_decode_v1($_COOKIE[VP3_WEB_COOKIE] ?? null);
$current = current_user();
$id = $current ? ($_SESSION['vp3_web_login'] ?? '') : ($token[0] ?? '');
$status = 'changed';
if ($id !== '' && hash_equals(hash_hmac('sha256',$parts[1],$id),$parts[2])) {
    if ($current) {
        $same = hash_equals(hash_hmac('sha256',$parts[1],(string)($_SESSION['csrf_token'] ?? '')),$parts[3]);
        $status = $same ? 'current' : 'refresh';
    } elseif ($token && vp3_web_enabled_v1()) {
        // Match the profile before suggesting a refresh. Authorization and
        // rotation remain exclusively in the interactive document path.
        $status = 'refresh';
    }
}
echo json_encode(['status'=>$status]);
