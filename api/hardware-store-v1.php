<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/hardware-store-v1.php';
require_once dirname(__DIR__).'/includes/hardware-store-payments-v1.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')header('Allow: POST');
    $raw=file_get_contents('php://input',false,null,0,262145);if($raw===false||strlen($raw)>262144)throw new RuntimeException('This Hardware Store request is too large.',413);
    $user=current_user();$bound=!isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])||!$user||!function_exists('vp3_catch_up_page_binding_v1')||hash_equals(vp3_catch_up_page_binding_v1($user),(string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']);
    $pdo=db();$csrf=csrf_token();if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=vp3_hardware_store_http_request_v1($pdo,$user,(string)($_SERVER['REQUEST_METHOD']??''),$raw,$csrf,$bound);
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}catch(Throwable $error){
    $status=match(true){$error instanceof InvalidArgumentException,$error instanceof JsonException=>422,$error instanceof PDOException=>503,in_array($error->getCode(),[401,403,404,405,409,413,419,422,503],true)=>$error->getCode(),default=>503};
    http_response_code($status);if($status===503)error_log('VP3 Hardware Store unavailable ['.get_class($error).'].');
    echo json_encode(['ok'=>false,'error'=>$status===503?'The Hardware Store is temporarily unavailable. Try again or check Database Upgrade.':($error instanceof JsonException?'Enter a valid Hardware Store request.':$error->getMessage())],JSON_INVALID_UTF8_SUBSTITUTE);
}
