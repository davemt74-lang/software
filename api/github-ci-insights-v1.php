<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';require_once dirname(__DIR__).'/includes/github-ci-insights-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Use the CI insight controls.',405);
    $actor=current_user();$pdo=db();if(!$actor||!$pdo)throw new DomainException('Sign in to your own private account.',401);
    $raw=file_get_contents('php://input',false,null,0,4097);if(!is_string($raw)||strlen($raw)>4096)throw new DomainException('CI request too large.',413);$input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($input)||array_is_list($input)||!in_array($input['action']??null,['read','analyze'],true))throw new DomainException('Choose a supported CI action.',422);
    $fields=['action','owner_key','csrf_token','watch_id','rate'];if($input['action']==='analyze')$fields=array_merge($fields,['watch_revision','head','base_sha']);
    if(array_diff(array_keys($input),$fields))throw new DomainException('Choose a supported CI action.',422);
    if(($input['owner_key']??null)!==(string)$actor['id']||!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new DomainException('Your account or session changed. Reload first.',419);
    foreach(['watch_id'=>32]+($input['action']==='analyze'?['watch_revision'=>32,'head'=>40,'base_sha'=>40]:[]) as $field=>$length)if(!vp3_chat_github_watch_hex_v1($input[$field]??null,$length))throw new DomainException('Refresh the exact selected source before analyzing CI.',422);
    if(isset($input['rate'])&&!is_string($input['rate']))throw new DomainException('Enter the optional minute rate as a decimal.',422);
    if($input['action']==='analyze')ignore_user_abort(true); // Finish this bounded approved read and retain its recoverable snapshot.
    $value=$input['action']==='read'?vp3_github_ci_read_v1($pdo,$actor,$input['watch_id'],$input['rate']??null):vp3_github_ci_analyze_v1($pdo,$actor,$input['watch_id'],$input['watch_revision'],$input['head'],$input['base_sha'],$input['rate']??null);
    echo json_encode(['ok'=>true,'owner_key'=>(string)$actor['id'],'insights'=>$value],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $error){$status=$error instanceof JsonException?422:(int)$error->getCode();if(!in_array($status,[401,403,404,405,409,413,419,422,429,503],true))$status=503;http_response_code($status);
    if($error instanceof Vp3DevelopmentGitHubErrorV1&&$error->retryAfter>0)header('Retry-After: '.$error->retryAfter);
    echo json_encode(['ok'=>false,'clear'=>true,'reason'=>$status===429?'deferred':($status===409?'source_changed':($status===503?'evidence_unavailable':'access_or_request_changed')),
        'error'=>$status===503?'CI evidence could not be confirmed. Check storage, read permissions and the last saved snapshot.':($error instanceof JsonException?'Choose a valid CI request.':$error->getMessage())],JSON_INVALID_UTF8_SUBSTITUTE);
}
