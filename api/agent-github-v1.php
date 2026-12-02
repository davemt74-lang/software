<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';require_once dirname(__DIR__).'/includes/agent-github-specialist-v1.php';require_once dirname(__DIR__).'/includes/agent-github-watches-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new Vp3DevelopmentGitHubErrorV1('Use the GitHub controls.',405);
    $actor=current_user();$pdo=db();if(!$actor||!$pdo)throw new Vp3DevelopmentGitHubErrorV1('Sign in to your VP3 account.',401);
    $actor=vp3_github_user_v1($pdo,$actor);$raw=file_get_contents('php://input',false,null,0,4097);if(!is_string($raw)||strlen($raw)>4096)throw new Vp3DevelopmentGitHubErrorV1('This GitHub request is too large.',413);
    $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);if(!is_array($input)||array_is_list($input)||array_diff(array_keys($input),['action','csrf_token','owner_key','repository_id','number','page','revision','watch_id','watch_revision','operation']))throw new Vp3DevelopmentGitHubErrorV1('Choose a GitHub action.',422);
    if(($input['owner_key']??null)!==(string)$actor['id']||!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new Vp3DevelopmentGitHubErrorV1('Your account or session changed. Reload first.',419);
    $action=$input['action']??'';if(!in_array($action,['state','list','pr','events','watches','watch_create','watch_control'],true))throw new Vp3DevelopmentGitHubErrorV1('Choose a supported GitHub action.',422);
    $fields=match($action){'list'=>['repository_id','page'],'pr','watch_create'=>['repository_id','number'],'watch_control'=>['watch_id','watch_revision','operation'],default=>[]};
    if(array_diff(array_keys($input),array_merge(['action','csrf_token','owner_key','revision'],$fields)))throw new Vp3DevelopmentGitHubErrorV1('This GitHub action contains unrelated fields.',422);
    if($action==='watch_control'&&(!is_string($input['watch_id']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['watch_id'])
        ||!is_string($input['watch_revision']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['watch_revision'])||!in_array($input['operation']??null,['pause','resume','stop','remove'],true)))throw new Vp3DevelopmentGitHubErrorV1('Choose a current saved watch and action.',422);
    // An owner can inspect redacted watches and pause or stop them after a grant is withdrawn.
    $requiresGrant=!in_array($action,['state','watches'],true)&&!($action==='watch_control'&&in_array($input['operation'],['pause','stop','remove'],true));
    if($requiresGrant){
        if(!is_string($input['revision']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['revision']))throw new Vp3DevelopmentGitHubErrorV1('Reload GitHub permissions.',409);
        vp3_github_grant_v1($pdo,$actor,$input['revision']);
    }
    if(in_array($action,['list','pr','watch_create'],true)&&(!is_int($input['repository_id']??null)||$input['repository_id']<1))throw new Vp3DevelopmentGitHubErrorV1('Choose a connected repository.',422);
    if($action==='list'&&(!is_int($input['page']??null)||$input['page']<1||$input['page']>100))throw new Vp3DevelopmentGitHubErrorV1('Choose a PR page.',422);
    if(in_array($action,['pr','watch_create'],true)&&(!is_int($input['number']??null)||$input['number']<1||$input['number']>2147483647))throw new Vp3DevelopmentGitHubErrorV1('Choose a PR.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=match($action){'state'=>['state'=>vp3_github_state_v1($pdo,$actor)],'events'=>['events'=>vp3_github_events_v1($pdo,$actor)],
        'list'=>vp3_github_discover_v1($pdo,$actor,$input['repository_id'],$input['page']),'pr'=>['record'=>vp3_github_read_pr_v1($pdo,$actor,$input['repository_id'],$input['number'])],
        'watches'=>['monitoring'=>vp3_github_watches_state_v1($pdo,$actor)],
        'watch_create'=>['watch'=>vp3_github_watch_create_v1($pdo,$actor,$input['repository_id'],$input['number'],null,null,$input['revision'])],
        'watch_control'=>['watch'=>vp3_github_watch_control_v1($pdo,$actor,$input['watch_id'],$input['watch_revision'],$input['operation'],null,$requiresGrant?$input['revision']:null)]};
    vp3_github_user_v1($pdo,$actor);if($requiresGrant)vp3_github_grant_v1($pdo,$actor,$input['revision']);
    echo json_encode(['ok'=>true,'owner_key'=>(string)$actor['id']]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){$status=$e instanceof JsonException?422:(int)$e->getCode();if(!in_array($status,[401,403,404,405,409,413,419,422,429,503],true))$status=503;$retry=$e instanceof Vp3DevelopmentGitHubErrorV1?$e->retryAfter:0;
    http_response_code($status);if($retry)header('Retry-After: '.min(86400,$retry));echo json_encode(['ok'=>false,'error'=>$e instanceof Vp3DevelopmentGitHubErrorV1?$e->getMessage():'GitHub is temporarily unavailable. Retry shortly.','clear'=>in_array($status,[401,403,404,409,419],true),'retry_after'=>$retry],JSON_INVALID_UTF8_SUBSTITUTE);
}
