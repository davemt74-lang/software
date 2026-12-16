<?php
declare(strict_types=1);

require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-folder-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('Use POST.',405);
    if((empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off')&&!(PHP_SAPI==='cli-server'&&in_array($_SERVER['REMOTE_ADDR'],['127.0.0.1','::1'],true)))
        throw new RuntimeException('Use a secure connection to manage uploads.',403);
    $pdo=db();
    if(!$pdo||!music_folder_ready_v1($pdo))throw new RuntimeException('Run Admin → Database Upgrade to enable folder uploads.',503);
    $action=$_POST['action']??null;
    if(!is_string($action))throw new RuntimeException('Choose a folder action.',422);
    if(isset($_SERVER['HTTP_X_VP3_MUSIC_KEY'])){
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $result=music_folder_scan_v1($pdo,$action,$_SERVER['HTTP_X_VP3_MUSIC_KEY'],$_POST,$_FILES);
    }else{
        $user=current_user();
        if(!$user)throw new RuntimeException('Sign in to manage uploads.',401);
        if(!is_string($_POST['csrf_token']??null)||!hash_equals(csrf_token(),$_POST['csrf_token']))throw new RuntimeException('Reload the page to refresh your session.',419);
        if((int)($_POST['owner']??0)!==(int)$user['id'])throw new RuntimeException('The signed-in account changed.',403);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        if($action==='review'||$action==='reviewed'){
            $result=music_folder_review_v1($pdo,$user,(int)($_POST['message']??0),(int)($_POST['conversation']??0),$action==='reviewed');
        }else{
            $result=music_folder_manage_v1($pdo,$user,(int)($_POST['workspace']??0),$action);
        }
    }
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){
    $status=(int)$e->getCode();
    $known=$e instanceof RuntimeException&&!($e instanceof PDOException)&&in_array($status,[401,403,404,405,409,410,413,419,422,423,429,503],true);
    if(!$known)error_log('Music folder request failed ('.get_class($e).').');
    http_response_code($known?$status:500);
    echo json_encode(['ok'=>false,'error'=>$known?$e->getMessage():'Could not complete this request. Try again.']);
}
