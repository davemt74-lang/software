<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';require_once __DIR__.'/includes/github-release-management-v1.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='GET'||array_diff(array_keys($_GET),['id']))throw new DomainException('Choose a private retained package.',405);
    $actor=current_user();$pdo=db();if(!$actor||!$pdo)throw new DomainException('Sign in to download your private release.',401);$file=vp3_github_release_download_v1($pdo,$actor,is_string($_GET['id']??null)?$_GET['id']:'');
    $handle=fopen($file['path'],'rb');if(!$handle)throw new DomainException('The retained package is unavailable.',409);
    header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="'.$file['filename'].'"');header('Content-Length: '.$file['bytes']);header('X-VP3-Package-SHA256: '.$file['sha256']);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$last=0.0;
    try{while(!feof($handle)){if(microtime(true)-$last>=1){$file['guard']();$last=microtime(true);}$chunk=fread($handle,65536);if($chunk===false)break;echo $chunk;}}finally{fclose($handle);}
}catch(Throwable $error){if(headers_sent())exit;$status=(int)$error->getCode();if(!in_array($status,[401,403,404,405,409,422,503],true))$status=503;http_response_code($status);header_remove('Content-Length');header_remove('Content-Disposition');header_remove('X-VP3-Package-SHA256');header('Content-Type: text/plain; charset=UTF-8');echo 'The private approved package could not be verified. Return to its original release review.';}
