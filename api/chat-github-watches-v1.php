<?php
declare(strict_types=1);

// Viewing/reconciling a card does not run bootstrap maintenance or install storage.
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/chat-sources-v1.php';
require_once dirname(__DIR__).'/includes/chat-github-watches-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-repair-publication-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-retries-v1.php';
require_once dirname(__DIR__).'/includes/chat-github-dependencies-v1.php';
require_once dirname(__DIR__).'/includes/agent-email-preferences-http-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Use POST to review GitHub watches.',405);
    $raw=file_get_contents('php://input',false,null,0,16001);
    if(!is_string($raw)||strlen($raw)>16000)throw new DomainException('The watch request is too large.',413);
    $input=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
    if(!is_array($input)||array_is_list($input))throw new DomainException('Choose a valid watch action.',422);
    $action=$input['action']??null;
    $fields=match($action){
        'review'=>['source_group_id','source_revision'],
        'create'=>['source_group_id','source_revision','request_id','review_revision','github_revision'],
        'request','cancel'=>['request_id'],
        'get'=>['group_id'],
        'control'=>['group_id','watch_id','watch_revision','operation','github_revision'],
        'repair_review'=>['watch_id'],
        'repair_assign'=>['watch_id','review_revision'],
        'repair_cancel'=>['assignment_id','revision'],
        'repair_publication_review','repair_recover'=>['assignment_id'],
        'repair_publish'=>['assignment_id','review_revision'],
        'retry_review'=>['watch_id','run_id'],
        'retry_approve'=>['watch_id','run_id','review_epoch','review_revision'],
        'retry_status'=>['retry_id'],
        'dependencies_review'=>['group_id','edges'],
        'dependencies_save'=>['group_id','edges','plan_revision','review_revision'],
        default=>throw new DomainException('Choose a watch action.',422),
    };
    if(array_diff(array_keys($input),['action','owner_key','agent_id','conversation_id','csrf_token',...$fields]))
        throw new DomainException('Choose a valid watch action.',422);
    $user=current_user();
    if(!$user||!has_permission('chat.access',$user))throw new DomainException('Sign in to your private Chat.',401);
    if(($input['owner_key']??null)!==(string)$user['id'])throw new DomainException('The Chat account changed.',409);
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))
        throw new DomainException('Refresh Chat before changing watches.',419);
    if(!is_int($input['agent_id']??null)||$input['agent_id']<0||$input['agent_id']>9007199254740991
        ||!is_int($input['conversation_id']??null)||$input['conversation_id']<1||$input['conversation_id']>9007199254740991)
        throw new DomainException('Open the original saved private Chat.',422);
    $hex=static fn(mixed $value,int $length):bool=>is_string($value)&&preg_match('/\A[a-f0-9]{'.$length.'}\z/D',$value)===1;
    foreach($fields as $field){
        if($field==='edges'){
            if(!is_array($input[$field]??null)||!array_is_list($input[$field])||count($input[$field])>20)throw new DomainException('Choose up to 20 PR dependencies.',422);
            continue;
        }
        if(in_array($field,['run_id','review_epoch'],true)){
            if(!is_int($input[$field]??null)||$input[$field]<1||$input[$field]>9007199254740991)throw new DomainException('Choose an exact workflow retry review.',422);
            continue;
        }
        if($field==='operation'||$field==='github_revision'&&$action==='control')continue;
        $length=in_array($field,['source_revision','review_revision'],true)?64:32;
        if(!$hex($input[$field]??null,$length))throw new DomainException('Choose an exact reviewed watch request.',422);
    }
    if($action==='control'){
        if(!in_array($input['operation']??null,['pause','resume','stop','remove'],true))throw new DomainException('Choose a shared watch control.',422);
        if(array_key_exists('github_revision',$input)&&!$hex($input['github_revision'],32))throw new DomainException('Refresh GitHub access before resuming this watch.',422);
        if($input['operation']==='resume'&&!$hex($input['github_revision']??null,32))throw new DomainException('Review current GitHub access before resuming this watch.',409);
    }
    $pdo=db();if(!$pdo instanceof PDO)throw new DomainException('Watch storage is unavailable.',503);
    $scope=vp3_chat_sources_scope_v1($pdo,$user,$input['agent_id'],$input['conversation_id']);
    $_SESSION['agent_connection_email_review_v1']??=bin2hex(random_bytes(32));
    $current=agent_email_preferences_http_current_v1($pdo,$user,$scope['principal'],$scope['conversation_id']);
    session_write_close();$current();
    $result=match($action){
        'review'=>['review'=>vp3_chat_github_watch_review_v1($pdo,$scope,$input['source_group_id'],$input['source_revision'])],
        'create'=>vp3_chat_github_watch_create_v1($pdo,$scope,array_intersect_key($input,array_flip($fields)),null,null,null,$current),
        'request'=>vp3_chat_github_watch_request_v1($pdo,$scope,$input['request_id'],null,$current),
        'cancel'=>vp3_chat_github_watch_cancel_v1($pdo,$scope,$input['request_id'],null,$current),
        'get'=>['group'=>vp3_chat_github_watch_group_v1($pdo,$scope,$input['group_id'])],
        'control'=>['group'=>vp3_chat_github_watch_control_v1($pdo,$scope,$input['group_id'],$input['watch_id'],$input['watch_revision'],$input['operation'],$input['github_revision']??null,null,$current)],
        'repair_review'=>['review'=>vp3_github_repair_review_v1($pdo,$scope,$input['watch_id'])],
        'repair_assign'=>['assignment'=>vp3_github_repair_assign_v1($pdo,$scope,$input['watch_id'],$input['review_revision'],null,$current)],
        'repair_cancel'=>['assignment'=>vp3_github_repair_cancel_v1($pdo,$scope,$input['assignment_id'],$input['revision'],$current)],
        'repair_publication_review'=>['review'=>vp3_github_repair_publication_review_v1($pdo,$scope,$input['assignment_id'])],
        'repair_publish'=>['assignment'=>vp3_github_repair_publication_approve_v1($pdo,$scope,$input['assignment_id'],$input['review_revision'],null,$current)],
        'repair_recover'=>vp3_github_repair_publication_recover_v1($pdo,$scope,$input['assignment_id'],null,$current),
        'retry_review'=>['review'=>vp3_github_retry_review_v1($pdo,$scope,$input['watch_id'],$input['run_id'])],
        'retry_approve'=>['retry'=>vp3_github_retry_approve_v1($pdo,$scope,$input['watch_id'],$input['run_id'],$input['review_epoch'],$input['review_revision'],null,null,$current)],
        'retry_status'=>['retry'=>vp3_github_retry_public_v1($pdo,$scope,$input['retry_id'])],
        'dependencies_review'=>['review'=>vp3_github_dependencies_review_v1($pdo,$scope,$input['group_id'],$input['edges'])],
        'dependencies_save'=>['group'=>vp3_github_dependencies_save_v1($pdo,$scope,$input['group_id'],$input['edges'],$input['plan_revision'],$input['review_revision'],$current)],
    };
    $current();
    echo json_encode(['ok'=>true,'owner_key'=>(string)$user['id'],'agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id']]+$result,
        JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){
    $status=in_array((int)$error->getCode(),[401,403,404,405,409,413,419,422,429,502,503],true)?(int)$error->getCode():503;
    if($error instanceof JsonException)$status=422;
    $message=$error instanceof DomainException||$error instanceof Vp3DevelopmentGitHubErrorV1||$error instanceof Vp3PrivateOwnerChatExceptionV1?
        $error->getMessage():'The watch request could not be confirmed. Check the original request before trying again.';
    if($status===401)$message='Your Chat session changed. Sign in and reopen the original conversation.';
    elseif($status===403)$message='Current access to this private Chat or GitHub selection is unavailable.';
    elseif($error instanceof JsonException)$message='Choose a valid watch request.';
    if($status===405)header('Allow: POST');
    http_response_code($status);header('Cache-Control: private, no-store');
    echo json_encode(['ok'=>false,'error'=>$message],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
