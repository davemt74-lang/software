<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-catch-up-v1.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
require_once dirname(__DIR__).'/includes/production-workspace-v1.php';
vp3_phone_http_headers_v1();
try{
    vp3_phone_http_transport_v1();
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');throw new RuntimeException('Use POST for Productions.',405);}
    $user=current_user();if(!$user)throw new RuntimeException('Sign in to manage productions.',401);
    if(!hash_equals(vp3_catch_up_page_binding_v1($user),(string)($_SERVER['HTTP_X_VP3_WORKING_ATTENTION']??'')))throw new RuntimeException('Session changed. Refresh Productions.',403);
    $input=vp3_phone_http_json_v1(['production_save','story_save','task_save','task_reply','shot_assign','shot_list_send'],['shot_list_save'=>1048576,'shot_pickup_chunk'=>720896]);
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new RuntimeException('Session expired. Refresh Productions.',419);
    $action=$input['action']??'';if(!is_string($action))throw new RuntimeException('Choose a production action.',422);
    unset($input['action'],$input['csrf_token']);$pdo=db();
    if(!$pdo)throw new RuntimeException('Productions are temporarily unavailable.',503);
    $result=vp3_production_owner_v1($pdo,(int)$user['id'],$action,$input,static fn()=>vp3_phone_agent_workspace_owner_v1($pdo,$user,true));
    vp3_phone_http_send_v1($result);
}catch(Throwable $e){
    $code=$e instanceof RuntimeException&&!($e instanceof PDOException)&&(int)$e->getCode()>=400&&(int)$e->getCode()<=503?(int)$e->getCode():503;
    http_response_code($code);echo json_encode(['ok'=>false,'error'=>$code===503?'Productions are unavailable. Run Database Upgrade if this release was just uploaded.':$e->getMessage()],JSON_THROW_ON_ERROR);
}
