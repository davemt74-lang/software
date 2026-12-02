<?php
declare(strict_types=1);
require_once __DIR__.'/hardware-device-v1.php';

function vp3_device_http_v1(?PDO $pdo,string $plane,string $method,string $raw,?array $user=null,string $csrf='',bool $pageBound=true,bool $secure=true,string $credential='',string $session='',string $remote='unknown',?callable $clock=null): array
{
    if($method!=='POST')throw new Vp3DeviceExceptionV1('METHOD_NOT_ALLOWED','Use POST.',405);
    if(!$secure)throw new Vp3DeviceExceptionV1('HTTPS_REQUIRED','Use an HTTPS device endpoint.',403);
    $input=vp3_device_json_v1($raw);
    if(!$pdo)throw new Vp3DeviceExceptionV1('UNAVAILABLE','Device storage is unavailable.',503);
    $service=new Vp3DeviceServiceV1($pdo,$clock);
    if($plane==='owner'){
        if(!$user)throw new Vp3DeviceExceptionV1('AUTHENTICATION_REQUIRED','Sign in to manage device connections.',401);
        if(!$pageBound)throw new Vp3DeviceExceptionV1('PERMISSION_DENIED','Your workspace changed. Reopen My hardware.',403);
        if($csrf===''||!is_string($input->csrf_token??null)||!hash_equals($csrf,$input->csrf_token))throw new Vp3DeviceExceptionV1('SESSION_CHANGED','Refresh this page to restore its session.',419);
        unset($input->csrf_token);return $service->owner($user,$input);
    }
    if($plane!=='device')throw new LogicException('Unknown device authority plane.');
    return $service->device($input,$credential,$session,$remote);
}

/** No request headers may assert TLS; only the server or explicit loopback test configuration may. */
function vp3_device_transport_secure_v1(array $server): bool
{
    if(in_array(strtolower((string)($server['HTTPS']??'')),['on','1'],true))return true;
    return getenv('VP3_DEVICE_ALLOW_LOOPBACK_HTTP')==='1'
        &&in_array($server['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)
        &&in_array($server['SERVER_ADDR']??'',['127.0.0.1','::1'],true);
}

function vp3_device_error_v1(Throwable $error): array
{
    if($error instanceof Vp3DeviceExceptionV1)return ['status'=>$error->getCode(),'body'=>['ok'=>false,'code'=>$error->reason,'error'=>$error->getMessage()]];
    if($error instanceof JsonException||$error instanceof InvalidArgumentException)return ['status'=>422,'body'=>['ok'=>false,'code'=>'INVALID_MESSAGE','error'=>'Check this device request and try again.']];
    if($error instanceof Vp3PrivateOwnerChatExceptionV1)return ['status'=>403,'body'=>['ok'=>false,'code'=>'PERMISSION_DENIED','error'=>'Open the original private Agent Chat before testing this device.']];
    return ['status'=>503,'body'=>['ok'=>false,'code'=>'UNAVAILABLE','error'=>'Device connections are unavailable. Check Database Upgrade and try again.']];
}
