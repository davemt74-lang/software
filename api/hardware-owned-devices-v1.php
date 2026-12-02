<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/hardware-device-http-v1.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    $user=current_user();$raw=file_get_contents('php://input',false,null,0,16385);
    $bound=$user&&isset($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])&&hash_equals(vp3_catch_up_page_binding_v1($user),(string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION']);
    $pdo=db();$csrf=csrf_token();if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    echo json_encode(['ok'=>true]+vp3_device_http_v1($pdo,'owner',(string)($_SERVER['REQUEST_METHOD']??''),$raw===false?'':$raw,$user,$csrf,(bool)$bound,vp3_device_transport_secure_v1($_SERVER)),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){$out=vp3_device_error_v1($error);http_response_code($out['status']);echo json_encode($out['body'],JSON_INVALID_UTF8_SUBSTITUTE);}
