<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('{"state":"denied"}');
}
$body = $_POST['body'] ?? null;
$signature = $_POST['signature'] ?? null;
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 49152 || !is_string($body) || strlen($body) > 15360
    || !is_string($signature) || !preg_match('/^[a-f0-9]{64}$/D', $signature)) {
    http_response_code(403);
    exit('{"state":"denied"}');
}
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/connected-sites-v100.php';
require_once dirname(__DIR__).'/includes/fitness-reports-v1.php';
try {
    $app = vp3_connected_site_app_v100('fitness');
    $result = vp3_fit_receive_v1(db(), (string)($app['client_secret'] ?? ''), $body, $signature);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $error) {
    http_response_code(403);
    echo '{"state":"denied"}';
} catch (Throwable $error) {
    http_response_code(503);
    echo '{"state":"unavailable"}';
}
