<?php
declare(strict_types=1);

// Suppress automatic request maintenance. The controller permits only one explicit planning-setting mutation.
define('VP3_SPECIALIST_PRICING_REQUEST', true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-specialist-pricing-http-v1.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

try {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET','POST'], true)) {
        header('Allow: GET, POST');
        throw new RuntimeException('Use GET or POST for package pricing assumptions.', 405);
    }
    $actor = current_user();
    if (!$actor) throw new RuntimeException('Sign in to manage package pricing assumptions.', 401);
    $pdo = db();
    if (!$pdo) throw new RuntimeException('Package pricing is unavailable.', 503);
    $csrf = csrf_token();
    $context = ['binding'=>vp3_specialist_management_http_binding_v1($actor, session_id(), $csrf), 'csrf'=>$csrf,
        'auth_fingerprint'=>$_SESSION['auth_password_fingerprint'] ?? null];
    if (isset($_SERVER['HTTP_X_VP3_OWNER_BINDING'])) $context['request_binding'] = $_SERVER['HTTP_X_VP3_OWNER_BINDING'];
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) $context['request_csrf'] = $_SERVER['HTTP_X_CSRF_TOKEN'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $input = $_GET;
    if ($method === 'POST') {
        if ($_GET !== []) throw new InvalidArgumentException('Send pricing preview fields in the JSON body only.');
        $contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($contentType !== 'application/json') throw new RuntimeException('Send package pricing requests as JSON.', 415);
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384 || !str_starts_with(ltrim($raw), '{')) {
            throw new InvalidArgumentException('Send one pricing request of at most 16 KiB.');
        }
        $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new InvalidArgumentException('Send pricing request fields.');
    }
    $result = vp3_specialist_pricing_http_v1($pdo, $actor, $method, $input, $context);
    // The wire contract is a group-keyed object even when no estimates have been entered.
    $result['plan']['assumptions']['extra_group_compute_monthly'] = (object)$result['plan']['assumptions']['extra_group_compute_monthly'];
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    $status = $error instanceof InvalidArgumentException || $error instanceof JsonException ? 422
        : (in_array($error->getCode(), [401,403,404,405,409,415,419,503], true) ? (int)$error->getCode() : 503);
    // Lock conflicts are safe conflicts: the entire planning transaction was rolled back.
    if ($error instanceof PDOException && in_array((string)$error->getCode(), ['40001','40P01'], true)) $status = 409;
    http_response_code($status);
    $message = $status === 503 ? 'Package pricing is unavailable. Ask an administrator to check Database Upgrade and planning storage.'
        : ($error instanceof PDOException ? 'This pricing draft changed or is busy. Reload before saving.' : $error->getMessage());
    echo json_encode(['ok'=>false, 'error'=>$message, 'message'=>$message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
