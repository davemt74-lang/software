<?php
declare(strict_types=1);

define('VP3_SPECIALIST_USAGE_READ_ONLY', true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-specialist-usage-http-v1.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

try {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET') { header('Allow: GET'); throw new RuntimeException('Use GET to view specialist usage.', 405); }
    $actor = current_user();
    if (!$actor) throw new RuntimeException('Sign in to view specialist usage.', 401);
    $pdo = db();
    if (!$pdo) throw new RuntimeException('Specialist usage is unavailable.', 503);
    $csrf = csrf_token();
    $context = ['binding'=>vp3_specialist_management_http_binding_v1($actor, session_id(), $csrf),
        'auth_fingerprint'=>$_SESSION['auth_password_fingerprint'] ?? null];
    if (isset($_SERVER['HTTP_X_VP3_OWNER_BINDING'])) $context['request_binding'] = $_SERVER['HTTP_X_VP3_OWNER_BINDING'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $result = vp3_specialist_usage_http_v1($pdo, $actor, $method, $_GET, $context);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    $status = $error instanceof InvalidArgumentException || $error instanceof JsonException ? 422
        : (in_array($error->getCode(), [401,403,404,405,409,419,503], true) ? (int)$error->getCode() : 503);
    http_response_code($status);
    $message = $status === 503 ? 'Specialist usage is unavailable. Ask an administrator to check Database Upgrade and accounting storage.' : $error->getMessage();
    echo json_encode(['ok'=>false, 'error'=>$message, 'message'=>$message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
