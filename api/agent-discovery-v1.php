<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-discovery-controls-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('POST required.',405);
    $raw=(string)file_get_contents('php://input',false,null,0,16385);
    if(strlen($raw)>16384)throw new InvalidArgumentException('Too large.',413);
    $input=json_decode($raw,true,10,JSON_THROW_ON_ERROR);
    if(!is_array($input)||array_is_list($input))throw new InvalidArgumentException('Invalid request.',422);
    if(strlen($raw)>4096&&!(($input['action']??null)==='specialist_dashboard'&&($input['operation']??null)==='save_prompt'))
        throw new InvalidArgumentException('Too large.',413);
    $user=current_user();
    if(!$user||($input['owner']??null)!==(int)$user['id']||!is_string($input['csrf_token']??null)
        ||!hash_equals(csrf_token(),$input['csrf_token'])||empty($_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])
        ||!hash_equals(vp3_catch_up_page_binding_v1($user),(string)$_SERVER['HTTP_X_VP3_WORKING_ATTENTION'])){
        throw new RuntimeException('Your session changed.',403);
    }
    if(!is_int($input['agent']??null)||!is_int($input['cid']??null))throw new InvalidArgumentException('Select a Chat.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $state=vp3_discovery_controls_v1(db(),$user,$input['agent'],$input['cid'],$input);
    echo json_encode(['ok'=>true,'state'=>$state],JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $code=$e instanceof JsonException?422:(in_array($e->getCode(),[403,405,409,413,422,503],true)?$e->getCode():503);
    http_response_code($code);
    echo json_encode(['ok'=>false,'error'=>match($code){
        409=>'This Chat changed. Reopen the current activity.',
        422=>'Check the topic or choice and try again.',
        403=>'Private Agent access changed.',
        default=>'Discovery is unavailable right now.'}]);
}
