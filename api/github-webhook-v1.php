<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-github-webhooks-v1.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new Vp3DevelopmentGitHubErrorV1('Use a GitHub webhook POST.',405);
    $contentType=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
    if($contentType!=='application/json')throw new Vp3DevelopmentGitHubErrorV1('Use a JSON webhook.',415);
    $raw=file_get_contents('php://input',false,null,0,1048577);
    if(!is_string($raw))throw new Vp3DevelopmentGitHubErrorV1('Webhook body unavailable.',422);
    $result=vp3_github_webhook_receive_v1(db(),$raw,['signature'=>$_SERVER['HTTP_X_HUB_SIGNATURE_256']??'',
        'delivery'=>$_SERVER['HTTP_X_GITHUB_DELIVERY']??'','event'=>$_SERVER['HTTP_X_GITHUB_EVENT']??'']);
    http_response_code(202);echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $status=$e instanceof Vp3DevelopmentGitHubErrorV1?(int)$e->getCode():503;
    if(!in_array($status,[403,405,409,413,415,422,503],true))$status=503;
    http_response_code($status);echo json_encode(['ok'=>false,'error'=>$e instanceof Vp3DevelopmentGitHubErrorV1?$e->getMessage():'GitHub webhook temporarily unavailable.']);
}
