<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-development-github-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
$pdo=null;$actor=null;$input=[];
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new Vp3DevelopmentGitHubErrorV1('Use the Pull requests controls.',405);
    $pdo=db();$actor=current_user();if(!$pdo||!$actor)throw new Vp3DevelopmentGitHubErrorV1('Sign in with your platform administrator account.',403);
    $actor=vp3_dev_pr_authorize_v1($pdo,$actor);
    $raw=file_get_contents('php://input',false,null,0,8193);if(!is_string($raw)||strlen($raw)>8192)throw new Vp3DevelopmentGitHubErrorV1('This tracker request is too large.',413);
    $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($input)||array_is_list($input))throw new Vp3DevelopmentGitHubErrorV1('Choose a tracker action.',422);
    if(($input['owner_key']??null)!==(string)$actor['id'])throw new Vp3DevelopmentGitHubErrorV1('The administrator account changed. Reload this view.',403);
    if(!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new Vp3DevelopmentGitHubErrorV1('Your session changed. Reload this view.',419);
    $action=$input['action']??'';$fields=['action','owner_key','csrf_token'];
    $extra=match($action){'state'=>[],'save'=>['revision','repository','watched'],'disconnect'=>['revision'],
        'discover'=>['revision','page','mine'],'refresh'=>['revision','number'],'draft'=>['revision','number','head'],default=>null};
    if($extra===null||array_diff(array_keys($input),array_merge($fields,$extra)))throw new Vp3DevelopmentGitHubErrorV1('Choose a supported tracker action.',422);
    if($action!=='state'&&(!is_string($input['revision']??null)||!preg_match('/\A(?:[a-f0-9]{32})?\z/D',$input['revision'])))throw new Vp3DevelopmentGitHubErrorV1('Reload the current GitHub connection.',409);
    if(in_array($action,['refresh','draft'],true)&&(!is_int($input['number']??null)||$input['number']<1||$input['number']>2147483647))throw new Vp3DevelopmentGitHubErrorV1('Choose a valid pull request.',422);
    if($action==='draft'&&(!is_string($input['head']??null)||!preg_match('/\A[a-f0-9]{40}\z/D',$input['head'])))throw new Vp3DevelopmentGitHubErrorV1('Refresh this pull request before preparing an investigation.',422);
    if($action==='discover'&&(!is_int($input['page']??null)||$input['page']<1||$input['page']>100||!is_bool($input['mine']??null)))throw new Vp3DevelopmentGitHubErrorV1('Choose a valid pull request page.',422);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=match($action){
        'state'=>vp3_dev_pr_state_v1($pdo,$actor),
        'save','disconnect'=>['config'=>vp3_dev_pr_save_v1($pdo,$actor,$input)],
        'discover'=>vp3_dev_pr_discover_v1($pdo,$actor,$input['revision'],$input['page'],$input['mine']),
        'refresh'=>['record'=>vp3_dev_pr_refresh_v1($pdo,$actor,$input['revision'],$input['number'])],
        'draft'=>vp3_dev_pr_draft_v1($pdo,$actor,$input['revision'],$input['number'],$input['head']),
    };
    vp3_dev_pr_authorize_v1($pdo,$actor);
    $finalConfig=$result['config']??null;
    if(is_array($finalConfig)&&!empty($finalConfig['configured']))vp3_dev_pr_current_v1($pdo,$actor,$finalConfig['revision']);
    elseif(in_array($action,['discover','refresh','draft'],true))vp3_dev_pr_current_v1($pdo,$actor,$input['revision']);
    echo json_encode(['ok'=>true,'owner_key'=>(string)$actor['id']]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $error){
    $status=$error instanceof JsonException?422:(int)$error->getCode();
    if(!in_array($status,[401,403,404,405,409,413,419,422,429,503],true))$status=503;
    $message=$error instanceof Vp3DevelopmentGitHubErrorV1?$error->getMessage():($status===422?'Choose a valid tracker request.':'Pull request tracking is temporarily unavailable.');
    $retry=$error instanceof Vp3DevelopmentGitHubErrorV1?min(86400,max(0,$error->retryAfter)):0;
    if($status===429&&$pdo&&$actor&&is_string($input['revision']??null)){
        try{[$owner]=vp3_dev_pr_current_v1($pdo,$actor,$input['revision']);vp3_dev_pr_store_v1($pdo,$owner,'backoff',['until'=>time()+max(60,$retry)]);}catch(Throwable){}
    }
    http_response_code($status);if($retry)header('Retry-After: '.$retry);
    echo json_encode(['ok'=>false,'error'=>$message,'retry_after'=>$retry,'clear'=>in_array($status,[401,403,404,409,419],true)],JSON_INVALID_UTF8_SUBSTITUTE);
}
