<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/homeserver-readiness-r7.php';
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/ddd-connections-v1.php';

header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
function vp3_ddd_reply_v1(array $data,int $status=200):never
{
    http_response_code($status);
    echo json_encode(['ok'=>$status===200]+$data,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if(($_SERVER['REQUEST_METHOD']??'')!=='POST')vp3_ddd_reply_v1([],405);
$user=current_user();$owner=(int)($user['id']??0);
if(!$owner||($_POST['owner']??null)!==(string)$owner||!has_permission('account.access',$user)||!has_permission('chat.access',$user)
    ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))vp3_ddd_reply_v1([],403);
$csrf=$_POST['csrf_token']??null;
if(!is_string($csrf)||$csrf===''||!hash_equals(csrf_token(),$csrf))vp3_ddd_reply_v1([],419);
$action=$_POST['action']??null;
if(!in_array($action,['status','hardware','models'],true)||$_GET||array_diff(array_keys($_POST),['action','owner','agent','csrf_token']))vp3_ddd_reply_v1([],422);
$pdo=db();if(!$pdo)vp3_ddd_reply_v1([],503);
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();

try{$home=vp3_ddd_home_v1($pdo,$owner);}
catch(Throwable){$home=['state'=>'Unavailable','connected'=>false,'inventory'=>false];}
if($action==='models'){
    require_once dirname(__DIR__).'/includes/agent-chat-model-v1.php';
    $agent=filter_var($_POST['agent']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($agent===false)vp3_ddd_reply_v1([],422);
    try{agent_compute_v023_assert_owned_agent($pdo,$owner,$agent);}catch(Throwable){vp3_ddd_reply_v1([],403);}
    try{
        $pref=vp3_agent_runtime_preference_readonly_v420($pdo,$owner,$agent)['effective_preference'];
        $cloud=$pref==='homeserver_only'||($pref==='auto'&&homeserver_scope_v026_last_cloud_block($owner))?[]:
            vp3_chat_cloud_choices_v1($pdo,$user,vp3_ai_service_policy_v1($pdo,$user,'conversation'));
        vp3_ddd_reply_v1(compact('owner','agent','cloud','home','pref'));
    }catch(Throwable){vp3_ddd_reply_v1([],503);}
}
$home['readiness']=homeserver_readiness_public_r7($pdo);
if(!empty($home['saved']))$home+=vp3_ddd_home_evidence_r7($pdo,$owner);
try{$hardware=vp3_ddd_hardware_v1($pdo,$user,$action==='hardware');}
catch(Throwable){$hardware=['state'=>'Unavailable'];}
vp3_ddd_reply_v1(compact('owner','home','hardware')+['checked'=>gmdate('c')]);
