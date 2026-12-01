<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/admin-agent-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
try{
    $user=current_user();$pdo=db();
    if(!$user||!$pdo)throw new RuntimeException('Sign in with your administrator account.',403);
    vp3_admin_agent_authorize_v1($pdo,$user);
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')throw new RuntimeException('Use the Admin Agent controls to open a conversation.',405);
    $input=json_decode((string)file_get_contents('php://input'),true);
    if(!is_array($input)||!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))
        throw new RuntimeException('Your session changed. Refresh Admin and try again.',419);
    $action=$input['action']??'';
    if(!in_array($action,['prepare','new_chat'],true)||array_diff(array_keys($input),['action','csrf_token']))
        throw new RuntimeException('Choose a supported Admin Agent action.',422);
    $agent=vp3_admin_agent_prepare_v1($pdo,$user);
    $state=vp3_admin_agent_state_v1($pdo,$user,$agent);
    if($action==='new_chat'){
        $conversation=vp3_agent_chat_create_conversation_v380($pdo,$user,$agent,'Admin conversation');
        $state=vp3_admin_agent_state_v1($pdo,$user,$agent);$state['conversation_id']=(int)$conversation['id'];
    }
    echo json_encode(['ok'=>true]+$state,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
}catch(Throwable $error){
    $code=in_array((int)$error->getCode(),[403,405,409,419,422,503],true)?(int)$error->getCode():503;
    http_response_code($code);echo json_encode(['ok'=>false,'error'=>$error instanceof PDOException?'The Admin Agent is not ready. Run Database Upgrade and try again.':($code===503?'The Admin Agent is temporarily unavailable. Run Database Upgrade if this installation needs it.':$error->getMessage())]);
}
