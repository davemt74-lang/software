<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';require_once dirname(__DIR__).'/includes/github-release-management-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Use the private release controls.',405);$actor=current_user();$pdo=db();if(!$actor||!$pdo)throw new DomainException('Sign in to your own private account.',401);
    $raw=file_get_contents('php://input',false,null,0,4097);if(!is_string($raw)||strlen($raw)>4096)throw new DomainException('Release request too large.',413);$input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);$action=$input['action']??null;
    if(!is_array($input)||array_is_list($input)||!in_array($action,['read','review','prepare','approve','propose','approve_proposal','report_installed','verify_installation','cancel'],true))throw new DomainException('Choose a supported release control.',422);
    $fields=['action','owner_key','csrf_token','agent_id','conversation_id','group_id'];$extra=match($action){'read'=>[],'review'=>['request_id','context_revision'],'approve'=>['release_id','revision','review_revision'],'propose'=>['release_id','revision','kind'],'approve_proposal'=>['release_id','revision','kind','review_revision'],default=>['release_id','revision']};
    if(array_diff(array_keys($input),array_merge($fields,$extra)))throw new DomainException('Choose a supported release request.',422);
    if(($input['owner_key']??null)!==(string)$actor['id']||!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new DomainException('Your account or session changed. Reload first.',419);
    foreach(['agent_id','conversation_id'] as $field)if(!is_int($input[$field]??null)||$input[$field]<1)throw new DomainException('Choose an original private Chat.',422);
    foreach(['group_id'=>32]+array_fill_keys(array_diff($extra,['kind']),32) as $field=>$length){if(in_array($field,['review_revision','context_revision'],true))$length=64;if(!vp3_chat_github_watch_hex_v1($input[$field]??null,$length))throw new DomainException('Refresh the exact release review first.',422);}
    if(in_array($action,['propose','approve_proposal'],true)&&!in_array($input['kind']??null,['deploy','rollback'],true))throw new DomainException('Choose a supported release proposal.',422);
    if($action!=='read')ignore_user_abort(true);if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $scope=[$pdo,$actor,$input['agent_id'],$input['conversation_id'],$input['group_id']];
    $value=match($action){
        'read'=>vp3_github_release_history_v1(...$scope),
        'review'=>vp3_github_release_review_v1(...array_merge($scope,[$input['request_id'],$input['context_revision']])),
        'prepare'=>vp3_github_release_prepare_v1(...array_merge($scope,[$input['release_id'],$input['revision']])),
        'approve'=>vp3_github_release_approve_v1(...array_merge($scope,[$input['release_id'],$input['revision'],$input['review_revision']])),
        'propose','approve_proposal'=>vp3_github_release_proposal_v1(...array_merge($scope,[$input['release_id'],$input['revision'],$input['kind'],$action==='approve_proposal'?$input['review_revision']:null])),
        'report_installed','verify_installation'=>vp3_github_release_observe_v1(...array_merge($scope,[$input['release_id'],$input['revision'],$action==='verify_installation'])),
        'cancel'=>vp3_github_release_cancel_v1(...array_merge($scope,[$input['release_id'],$input['revision']]))
    };
    echo json_encode(['ok'=>true,'owner_key'=>(string)$actor['id'],'agent_id'=>$input['agent_id'],'conversation_id'=>$input['conversation_id'],'group_id'=>$input['group_id'],'result'=>$value],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $error){$status=$error instanceof JsonException?422:(int)$error->getCode();if(!in_array($status,[401,403,404,405,409,413,419,422,429,503],true))$status=503;http_response_code($status);if($error instanceof Vp3DevelopmentGitHubErrorV1&&$error->retryAfter>0)header('Retry-After: '.$error->retryAfter);
    echo json_encode(['ok'=>false,'clear'=>true,'error'=>$status===503?'Release evidence is unavailable. Read the saved receipt before retrying.':($error instanceof JsonException?'Choose a valid release request.':$error->getMessage())],JSON_INVALID_UTF8_SUBSTITUTE);
}
