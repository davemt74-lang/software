<?php
declare(strict_types=1);
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-task-controls-v1.php';
require_once dirname(__DIR__).'/includes/agent-chat-boundary-v380.php';
require_once dirname(__DIR__).'/includes/knowledge-retrieval-v162.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('POST required.',405);
    $raw=(string)file_get_contents('php://input',false,null,0,18001);if(strlen($raw)>18000)throw new RuntimeException('Task request too large.',413);
    $input=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input))throw new InvalidArgumentException('Use a task request object.');
    $u=current_user();if(!$u)throw new RuntimeException('Sign in to manage tasks.',401);
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new RuntimeException('Refresh this page before saving.',419);
    if((string)($input['owner_key']??'')!==(string)$u['id'])throw new RuntimeException('Your account changed. Refresh this page.',409);
    $aid=vp3_task_controls_id_v1($input['agent_id']??0,true);$cid=vp3_task_controls_id_v1($input['conversation_id']??0,true);
    $pdo=db();if(!$pdo)throw new RuntimeException('Task storage unavailable.',503);
    // The fallback path for sessions without a complete bootstrap snapshot
    // must also release PHP's lock before building the foreground card.
    if(in_array($input['action']??null,['replacement_pending','attention_execute'],true)
        &&session_status()===PHP_SESSION_ACTIVE&&!session_write_close())throw new RuntimeException('Task session unavailable.',503);
    $agent=$aid?vp3_agent_chat_resolve_agent_v380($pdo,$u,$aid):null;$p=vp3_agent_chat_principal_v380($u,$agent);
    unset($input['csrf_token'],$input['owner_key'],$input['agent_id'],$input['conversation_id']);
    foreach(array_keys($input) as $key)if(!in_array($key,['action','kind','id','revision','title','notes','priority_rating','due_at','list_id','schedule','status','operation','minutes','collection','filter','search','cursor','request_id','message_id','choice','days','timezone','day_view','event_ref','followup_rule','items','destination_list_id','destination_revision','source_list_id','source_revision','name','template_id','routine_id','expected_revision','enabled','cadence','interval_days','start_local','shares','task_id','task_revision','assignment_revision','assignee_ref','share_revision','settings','settings_revision','source_key','source_keys','device_id','frequency','rule_version'],true))throw new InvalidArgumentException('Unsupported task control field.');
    if(in_array($input['action']??'',['confirm_list','cancel_list'],true))throw new InvalidArgumentException('Use the saved Chat question to respond.');
    echo json_encode(vp3_task_controls_execute_v1($pdo,$u,$p,$cid,$input),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){$code=(int)$e->getCode();if(!in_array($code,[401,403,404,405,409,413,419,422,429,503],true))$code=$e instanceof InvalidArgumentException||$e instanceof JsonException?422:500;
    http_response_code($code);echo json_encode(['ok'=>false,'error'=>$code===500?'The task change could not be verified. Your entry is kept.':($e instanceof JsonException?'Invalid task request.':$e->getMessage())]);
}
