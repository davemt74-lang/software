<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/hardware-builds-v1.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') header('Allow: POST');
    $user=current_user();
    $raw=file_get_contents('php://input',false,null,0,65537);
    if ($raw===false || strlen($raw)>65536) throw new RuntimeException('This build request is too large.',413);
    $bound=!isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])||!$user||!function_exists('vp3_catch_up_page_binding_v1')
        ||hash_equals(vp3_catch_up_page_binding_v1($user),(string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']);
    $pdo=db();$csrf=csrf_token();
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $result=vp3_hardware_http_request_v1($pdo,$user,(string)($_SERVER['REQUEST_METHOD']??''),$raw,$csrf,$bound);
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    $status=match(true){$error instanceof InvalidArgumentException,$error instanceof JsonException=>422,$error instanceof PDOException=>503,
        in_array($error->getCode(),[401,403,404,405,409,413,419,503],true)=>$error->getCode(),default=>503};
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>$status===503?'Hardware Builds is unavailable. Check Database Upgrade and try again.':($error instanceof JsonException?'Enter a valid build request.':$error->getMessage())],JSON_INVALID_UTF8_SUBSTITUTE);
}
