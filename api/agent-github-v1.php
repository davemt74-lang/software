<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';require_once dirname(__DIR__).'/includes/agent-github-specialist-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new Vp3DevelopmentGitHubErrorV1('Use the GitHub controls.',405);
    $actor=current_user();$pdo=db();if(!$actor||!$pdo)throw new Vp3DevelopmentGitHubErrorV1('Sign in to your VP3 account.',401);
    $actor=vp3_github_user_v1($pdo,$actor);$raw=file_get_contents('php://input',false,null,0,4097);if(!is_string($raw)||strlen($raw)>4096)throw new Vp3DevelopmentGitHubErrorV1('This GitHub request is too large.',413);
    $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input)||array_diff(array_keys($input),['action','csrf_token','owner_key','repository_id','number','page','revision']))throw new Vp3DevelopmentGitHubErrorV1('Choose a GitHub action.',422);
    if(($input['owner_key']??null)!==(string)$actor['id']||!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new Vp3DevelopmentGitHubErrorV1('Your account or session changed. Reload first.',419);
    $action=$input['action']??'';if(!in_array($action,['state','list','pr','events'],true))throw new Vp3DevelopmentGitHubErrorV1('Choose a supported GitHub action.',422);
    if($action!=='state'){
        if(!is_string($input['revision']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['revision']))throw new Vp3DevelopmentGitHubErrorV1('Reload GitHub permissions.',409);
        vp3_github_grant_v1($pdo,$actor,$input['revision']);
    }
    if(in_array($action,['list','pr'],true)&&(!is_int($input['repository_id']??null)||$input['repository_id']<1))throw new Vp3DevelopmentGitHubErrorV1('Choose a connected repository.',422);
    if($action==='list'&&(!is_int($input['page']??null)||$input['page']<1||$input['page']>100))throw new Vp3DevelopmentGitHubErrorV1('Choose a PR page.',422);
    if($action==='pr'&&(!is_int($input['number']??null)||$input['number']<1))throw new Vp3DevelopmentGitHubErrorV1('Choose a PR.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=match($action){'state'=>['state'=>vp3_github_state_v1($pdo,$actor)],'events'=>['events'=>vp3_github_events_v1($pdo,$actor)],
        'list'=>vp3_github_discover_v1($pdo,$actor,$input['repository_id'],$input['page']),'pr'=>['record'=>vp3_github_read_pr_v1($pdo,$actor,$input['repository_id'],$input['number'])]};
    vp3_github_user_v1($pdo,$actor);if($action!=='state')vp3_github_grant_v1($pdo,$actor,$input['revision']);
    echo json_encode(['ok'=>true,'owner_key'=>(string)$actor['id']]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){$status=$e instanceof JsonException?422:(int)$e->getCode();if(!in_array($status,[401,403,404,405,409,413,419,422,429,503],true))$status=503;$retry=$e instanceof Vp3DevelopmentGitHubErrorV1?$e->retryAfter:0;
    http_response_code($status);if($retry)header('Retry-After: '.min(86400,$retry));echo json_encode(['ok'=>false,'error'=>$e instanceof Vp3DevelopmentGitHubErrorV1?$e->getMessage():'GitHub is temporarily unavailable. Retry shortly.','clear'=>in_array($status,[401,403,404,409,419],true),'retry_after'=>$retry],JSON_INVALID_UTF8_SUBSTITUTE);
}
