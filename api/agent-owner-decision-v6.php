<?php
declare(strict_types=1);
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-initiative-v1.php';
require_once dirname(__DIR__).'/includes/agent-owner-experience-v6.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('Invalid method.',405);
    $actor=current_user();
    $binding=(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??'');
    if(!$actor||!has_permission('chat.access',$actor)||$binding===''||!hash_equals(vp3_catch_up_page_binding_v1($actor),$binding))
        throw new RuntimeException('Session changed.',403);
    $body=(string)file_get_contents('php://input',false,null,0,4097);
    $input=strlen($body)<=4096?json_decode($body,true,8):null;
    if(!is_array($input)||!is_int($input['agent_id']??null))throw new RuntimeException('Invalid request.',422);
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))
        throw new RuntimeException('Session changed.',419);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $version=vp3_initiative_in_scope_v1($actor,$input['agent_id'],static fn()=>vp3_owner_change_v6(db(),$actor,$input));
    echo json_encode(['ok'=>true,'version'=>$version]);
}catch(Throwable $error){
    $status=$error->getCode();
    http_response_code(in_array($status,[403,405,409,419,422],true)?$status:503);
    echo json_encode(['ok'=>false,'error'=>$status===409?'This choice changed. Refresh and try again.':'Could not save your choice.']);
}
