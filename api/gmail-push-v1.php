<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-connection-gmail-inbox-v1.php';
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: no-store');
try {
    $pushConfig=vp3_gmail_push_config_v1();
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST'); http_response_code(405); }
    elseif (!$pushConfig) http_response_code(503);
    elseif (!vp3_gmail_push_auth_v1($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'',$pushConfig,time())) http_response_code(403);
    else {
        $raw=file_get_contents('php://input',false,null,0,16385);
        $body=is_string($raw)&&strlen($raw)<=16384 ? json_decode($raw,true,12) : null;
        http_response_code(is_array($body) ? vp3_gmail_push_receive_v1(db(),$body,$pushConfig) : 400);
    }
} catch (Throwable $error) {
    error_log('VP3 Gmail push temporarily unavailable ('.get_class($error).')');
    http_response_code(503);
}
