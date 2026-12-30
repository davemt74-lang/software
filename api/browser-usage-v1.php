<?php
declare(strict_types=1);

// Read-only request mode keeps provider, worker and housekeeping calls out of
// both the private report and the isolated interval write.
define('VP3_SPECIALIST_USAGE_READ_ONLY', true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/browser-usage-v1.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
if (!site_config('web_usage_enabled', true)) {
    http_response_code(404);
    exit;
}
try {
    $owner = current_user();
    $binding = vp3_usage_binding_v1();
    $revision = (string)($_SESSION['auth_password_fingerprint'] ?? '');
    if (!$owner || !$revision || $binding === ''
        || !hash_equals($binding, (string)($_SERVER['HTTP_X_VP3_USAGE'] ?? ''))
        || ($method === 'POST' && (!is_string($_POST['csrf_token'] ?? null) || !verify_csrf()))
        || ($method === 'GET' && !has_permission('account.access', $owner))) {
        throw new DomainException('Account changed.', 403);
    }
    $id = $_SESSION['vp3_web_login'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $db = db();
    if (!$db) throw new RuntimeException('Device data unavailable.');
    if ($method === 'POST') {
        $started = hrtime(true);
        try {
            request_performance_poll_transaction_v1($db, static fn() =>
                vp3_usage_record_v1($db, (int)$owner['id'], $id, $revision, $_POST, time()));
        } finally {
            if (method_exists('Vp3CloudProcessV1','duration')) Vp3CloudProcessV1::duration('db.device_write',$started);
        }
        http_response_code(204);
    } else {
        $timezone = new DateTimeZone(user_calendar_default_timezone_v1300($db, $owner));
        $summary = vp3_usage_summary_v1($db, (int)$owner['id'], $id, $revision, $timezone, time());
        if (!vp3_web_session_valid_v1($db, $_SESSION)) throw new DomainException('Sign-in changed.', 403);
        echo json_encode($summary, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
} catch (Throwable $error) {
    $code = $error instanceof DomainException || $error instanceof InvalidArgumentException ? $error->getCode() : 503;
    http_response_code(in_array($code,[403,409,422],true) ? $code : 503);
    echo '{"ok":false}';
}
