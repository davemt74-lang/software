<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-connection-github-v1.php';
header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
$pending=[];$popupResult='failed';$message='GitHub sign-in could not be completed. Start again in Connections.';
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='GET')throw new Vp3DevelopmentGitHubErrorV1('Use the GitHub sign-in response.',405);
    $actor=current_user();if(!$actor)throw new Vp3DevelopmentGitHubErrorV1('Sign in to the same VP3 account, then reconnect GitHub.',401);
    $pending=$_SESSION['connection_github_oauth_v1']??[];unset($_SESSION['connection_github_oauth_v1']);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    vp3_github_complete_v1(db(),$actor,is_array($pending)?$pending:[],$_GET);
    $popupResult='connected';
    if(empty($pending['popup']))redirect(url('/connection-github.php?result=connected'));
}catch(Throwable $error){
    $message=$error instanceof Vp3DevelopmentGitHubErrorV1?$error->getMessage():'GitHub sign-in could not be completed. Start again in Connections.';
    http_response_code(400);header('Content-Type: text/html; charset=UTF-8');
}
if(is_array($pending['popup']??null)&&preg_match('/\A[a-f0-9]{32}\z/D',(string)($pending['popup']['attempt']??''))
    &&is_string($pending['popup']['origin']??null)&&is_int($pending['owner']??null)){
    require __DIR__.'/includes/agent-connection-github-popup-view-v2.php';
}else{
    echo '<!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GitHub connection</title><h1>GitHub connection</h1><p>'.e($message).'</p><a href="'.e(url('/connection-github.php')).'">Return to GitHub settings</a></html>';
}
