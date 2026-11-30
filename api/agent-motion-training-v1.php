<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-eyes.php';
require_once dirname(__DIR__).'/includes/agent-motion-training-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('POST required.',405);
    $user=current_user();if(!$user)throw new RuntimeException('Sign in to use your motion inbox.',401);
    if(!has_permission('chat.access',$user))throw new RuntimeException('Agent access required.',403);
    $raw=file_get_contents('php://input',false,null,0,70001);if(!is_string($raw)||strlen($raw)>70000)throw new RuntimeException('Motion request is too large.',413);
    $input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input))throw new InvalidArgumentException('Invalid motion request.');
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new RuntimeException('Refresh your session before saving.',419);
    unset($input['csrf_token']);$pdo=db();if(!$pdo)throw new RuntimeException('Motion inbox is temporarily unavailable.',503);
    echo json_encode(['ok'=>true]+vp3_motion_training_request_v1($pdo,$user,$input),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
    $code=$e instanceof JsonException||$e instanceof InvalidArgumentException?422:(int)$e->getCode();
    if(!in_array($code,[401,403,404,405,409,413,419,422,503],true))$code=503;
    http_response_code($code);echo json_encode(['ok'=>false,'error'=>$code<500?$e->getMessage():'Motion inbox is temporarily unavailable.'],JSON_UNESCAPED_UNICODE);
}
