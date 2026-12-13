<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/stem-inspection.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    $user=current_user();$pdo=db();
    if(!$user||!$pdo)throw new DomainException('Sign in to see your inspections.',403);
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('POST required.',405);
    $token=(string)($_SERVER['HTTP_X_VP3_CSRF']??'');
    if($token===''||!hash_equals(csrf_token(),$token))throw new DomainException('Reload Studio to renew your session.',419);
    if(($_SERVER['CONTENT_TYPE']??'')!=='application/json')throw new DomainException('Expected report data only.',422);
    $body=file_get_contents('php://input',false,null,0,1048577);
    if(!$body||strlen($body)>1048576)throw new DomainException('Choose fewer sources to save.',422);
    $input=json_decode($body,true,10);
    if(!is_array($input)||!is_int($input['track']??null))throw new DomainException('Invalid report request.',422);
    if(!stem_inspection_ready($pdo))throw new DomainException('Run Database Upgrade to save inspections.',503);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    echo json_encode(['ok'=>true]+stem_inspection_handle($pdo,$user,$input['track'],$input),JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $known=$e instanceof DomainException&&in_array($e->getCode(),[403,404,405,409,419,422,503],true);
    http_response_code($known?$e->getCode():503);
    echo json_encode(['ok'=>false,'error'=>$known?$e->getMessage():'Saved inspections unavailable. You can still inspect locally.']);
}
