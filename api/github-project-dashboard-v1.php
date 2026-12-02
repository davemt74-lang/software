<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/github-project-dashboard-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('Use the dashboard controls.',405);
    $actor=current_user();$pdo=db();if(!$actor||!$pdo)throw new RuntimeException('Sign in to your own account.',401);
    $raw=file_get_contents('php://input',false,null,0,4097);if(!is_string($raw)||strlen($raw)>4096)throw new RuntimeException('Dashboard request too large.',413);
    $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($input)||array_is_list($input)||array_diff(array_keys($input),['action','owner_key','csrf_token','cursor'])||($input['action']??null)!=='overview'||!is_string($input['cursor']??''))throw new RuntimeException('Choose a supported dashboard view.',422);
    if(($input['owner_key']??null)!==(string)$actor['id']||!is_string($input['csrf_token']??null)||!hash_equals(csrf_token(),$input['csrf_token']))throw new RuntimeException('Your account or session changed. Reload first.',419);
    // Retain the existing session lock for this bounded read, so logout/account changes cannot race disclosure.
    $dashboard=vp3_github_dashboard_v1($pdo,$actor,$input['cursor']??'');
    echo json_encode(['ok'=>true,'owner_key'=>(string)$actor['id'],'dashboard'=>$dashboard],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){$status=$e instanceof JsonException?422:(int)$e->getCode();if(!in_array($status,[401,403,404,405,409,413,419,422,503],true))$status=503;
    http_response_code($status);echo json_encode(['ok'=>false,'clear'=>true,'error'=>$status===503?'The overview is temporarily unavailable. Retry shortly.':($e instanceof JsonException?'Choose a valid dashboard request.':$e->getMessage())],JSON_INVALID_UTF8_SUBSTITUTE);
}
