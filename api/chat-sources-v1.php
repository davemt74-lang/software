<?php
declare(strict_types=1);
// Listing, previewing and restoring sources must not start bootstrap maintenance.
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-chat-runtime-v2160.php';
require_once dirname(__DIR__).'/includes/chat-sources-chat-v1.php';
require_once dirname(__DIR__).'/includes/agent-email-preferences-http-v1.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Use POST to select Chat sources.',405);
    $raw=file_get_contents('php://input',false,null,0,150001);
    if(!is_string($raw)||strlen($raw)>150000)throw new DomainException('The selection is too large.',413);
    $input=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    if(!is_array($input)||array_is_list($input))throw new DomainException('Choose a valid source action.',422);
    $fields=match($input['action']??null){'list'=>['kind','query','scope','cursor','repository_id'],'github_repositories'=>['query'],'thread','preview'=>['ref','review_ids'],'review'=>['selections'],'get'=>['group_id'],default=>throw new DomainException('Choose a source action.',422)};
    if(array_diff(array_keys($input),['action','owner_key','agent_id','conversation_id','csrf_token',...$fields]))throw new DomainException('Choose a valid source action.',422);
    $user=current_user();if(!$user||!has_permission('chat.access',$user))throw new DomainException('Sign in to select sources.',401);
    if(($input['owner_key']??null)!==(string)$user['id'])throw new DomainException('The Chat account changed.',409);
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new DomainException('Refresh Chat before selecting sources.',419);
    if(!is_int($input['agent_id']??null)||$input['agent_id']<0||!is_int($input['conversation_id']??null)||$input['conversation_id']<1)throw new DomainException('Open a saved private Chat.',422);
    $pdo=db();if(!$pdo instanceof PDO)throw new DomainException('Chat source storage is unavailable.',503);
    $scope=vp3_chat_sources_scope_v1($pdo,$user,$input['agent_id'],$input['conversation_id']);
    // The source picker also works before the owner has opened the Gmail panel.
    $_SESSION['agent_connection_email_review_v1']??=bin2hex(random_bytes(32));
    $current=agent_email_preferences_http_current_v1($pdo,$user,$scope['principal'],$scope['conversation_id']);session_write_close();$current();
    if($input['action']==='github_repositories'){
        if(!is_string($input['query']??''))throw new DomainException('Choose a valid repository search.',422);
        require_once dirname(__DIR__).'/includes/chat-github-sources-v1.php';
        $result=vp3_chat_sources_github_repositories_v1($pdo,$scope,$input['query']??'');
    }elseif($input['action']==='list'){
        if(!is_string($input['query']??'')||isset($input['cursor'])&&!is_string($input['cursor'])||!is_string($input['scope']??'chat'))throw new DomainException('Choose a valid search.',422);
        if(($input['kind']??null)==='github'){
            if(!is_int($input['repository_id']??null)||$input['repository_id']<1)throw new DomainException('Choose a permitted repository.',422);
            require_once dirname(__DIR__).'/includes/chat-github-sources-v1.php';
        }elseif(array_key_exists('repository_id',$input))throw new DomainException('A repository belongs to a GitHub PR search.',422);
        $result=match($input['kind']??null){
            'emails'=>vp3_chat_sources_emails_v1($pdo,$scope,$input['query']??'',$input['cursor']??null),
            'capture'=>vp3_chat_sources_captures_v1($pdo,$scope,$input['query']??'',$input['scope']??'chat',$input['cursor']??null),
            'github'=>vp3_chat_sources_github_list_v1($pdo,$scope,$input['repository_id'],$input['query']??'',$input['cursor']??null),
            default=>throw new DomainException('Choose emails, captures or GitHub PRs.',422)};
    }elseif(in_array($input['action'],['thread','preview'],true)){
        if(!is_string($input['ref']??null)||!is_array($input['review_ids']??[]))throw new DomainException('Choose a source from the list.',422);
        $result=$input['action']==='thread'?vp3_chat_sources_thread_v1($pdo,$scope,$input['ref']):
            ['source'=>vp3_chat_sources_public_source_v1(vp3_chat_sources_preview_v1($pdo,$scope,$input['ref'],$input['review_ids']??[]),$scope)];
    }elseif($input['action']==='review'){
        if(!is_array($input['selections']??null))throw new DomainException('Choose at least one source.',422);
        $result=['group'=>vp3_chat_sources_review_v1($pdo,$scope,$input['selections'])];
    }else{
        if(!is_string($input['group_id']??null))throw new DomainException('Choose a saved source group.',422);
        $result=['group'=>vp3_chat_sources_get_v1($pdo,$scope,$input['group_id'])];
    }
    $current();header('Cache-Control: private, no-store');echo json_encode(['ok'=>true,'owner_key'=>(string)$user['id'],'agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id'],
        'limits'=>['max_sources'=>VP3_CHAT_SOURCES_MAX_V1,'max_body_characters'=>VP3_CHAT_SOURCES_BODY_V1,'max_total_characters'=>VP3_CHAT_SOURCES_TEXT_V1,'max_homeserver_request_characters'=>6000]]+$result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(Throwable $error){
    $status=in_array((int)$error->getCode(),[401,403,404,405,409,413,419,422,429,502,503],true)?(int)$error->getCode():503;
    if($error instanceof JsonException)$status=422;
    http_response_code($status);header('Cache-Control: private, no-store');echo json_encode(['ok'=>false,'error'=>$error instanceof DomainException||$error instanceof AgentConnectionExceptionV1||$error instanceof AgentConnectionGmailExceptionV1?$error->getMessage():
        ($status===422?'Choose a valid source selection.':'The selected sources could not be loaded. Your draft is kept.')],JSON_UNESCAPED_UNICODE);
}
