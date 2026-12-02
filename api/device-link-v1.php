<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/hardware-device-http-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $authorization=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
    $credential=preg_match('/\ABearer (vp3kit_[a-f0-9]{64})\z/D',$authorization,$match)===1?$match[1]:'';
    $raw=file_get_contents('php://input',false,null,0,16385);
    echo json_encode(['ok'=>true]+vp3_device_http_v1(db(),'device',(string)($_SERVER['REQUEST_METHOD']??''),$raw===false?'':$raw,null,'',true,vp3_device_transport_secure_v1($_SERVER),$credential,(string)($_SERVER['HTTP_X_VP3_DEVICE_SESSION']??''),(string)($_SERVER['REMOTE_ADDR']??'unknown')),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){$out=vp3_device_error_v1($error);http_response_code($out['status']);echo json_encode($out['body'],JSON_INVALID_UTF8_SUBSTITUTE);}
