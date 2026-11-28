<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-specialist-management-http-v1.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

try {
    $user = current_user();
    if (!$user) throw new RuntimeException('Sign in to manage your specialists.', 401);
    $pdo = db();
    if (!$pdo) throw new RuntimeException('Specialist settings are unavailable.', 503);
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); throw new RuntimeException('Use GET or POST.', 405); }
    $input = $_GET;
    if ($method === 'POST') {
        $raw = (string)file_get_contents('php://input', false, null, 0, 200001);
        if (strlen($raw) > 200000) throw new InvalidArgumentException('Specialist settings are too large.');
        $input = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    }
    if (!is_array($input)) throw new InvalidArgumentException('Choose specialist settings.');
    $csrf = csrf_token();
    $context = ['csrf'=>$csrf, 'binding'=>vp3_specialist_management_http_binding_v1($user, session_id(), $csrf)];
    if (isset($_SERVER['HTTP_X_VP3_OWNER_BINDING'])) $context['request_binding'] = $_SERVER['HTTP_X_VP3_OWNER_BINDING'];
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) $context['request_csrf'] = $_SERVER['HTTP_X_CSRF_TOKEN'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $result = vp3_specialist_management_http_v1($pdo, $user, $method, $input, $context);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    $status = $error instanceof InvalidArgumentException || $error instanceof JsonException ? 422
        : (in_array($error->getCode(), [401,403,405,409,419,503], true) ? (int)$error->getCode() : 503);
    http_response_code($status);
    $message = $status === 503 ? 'Specialist settings are unavailable. Ask an administrator to check Database Upgrade and stored settings.' : $error->getMessage();
    echo json_encode(['ok'=>false, 'error'=>$message, 'message'=>$message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
