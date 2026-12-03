<?php
declare(strict_types=1);
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-task-controls-v1.php';
require_once __DIR__.'/includes/agent-chat-boundary-v380.php';
require_once __DIR__.'/includes/knowledge-retrieval-v162.php';
require_once __DIR__.'/includes/participant-updates-v1.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='GET')throw new RuntimeException('GET required.',405);
    $ref=vp3_task_daily_ref_v2($_GET['event']??null);$u=current_user();
    if(!$u){header('Location: '.url('/login.php?return_to='.rawurlencode('/task-reminder-open-v2.php?event='.$ref)),true,303);exit;}
    if(!vp3_task_daily_ready_v2())throw new RuntimeException('Run upgrade.php to open reminder history.',503);
    $pdo=db();$e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE owner_user_id=? AND event_ref=?',[(int)$u['id'],$ref]);if(!$e)throw new RuntimeException('Reminder unavailable.',404);
    $aid=(int)$e['agent_scope_id'];$a=$aid?vp3_agent_chat_resolve_agent_v380($pdo,$u,$aid):null;$p=vp3_agent_chat_principal_v380($u,$a);vp3_task_controls_scope_v1($pdo,$u,$p,0);
    $r=vp3_task_controls_record_v1($pdo,$u,$p,'reminder',(int)$e['reminder_id']);
    $query=['agent'=>$aid?(string)$aid:'system','task_reminder'=>$ref];if((int)$r['reminder']['conversation_id']>0)$query['conversation_id']=(int)$r['reminder']['conversation_id'];
    header('Location: '.url('/chat.php?'.http_build_query($query)),true,303);
}catch(Throwable $e){$code=in_array((int)$e->getCode(),[401,403,404,405,503],true)?(int)$e->getCode():422;http_response_code($code);echo htmlspecialchars($code===422?'Invalid reminder link.':$e->getMessage(),ENT_QUOTES,'UTF-8');}
