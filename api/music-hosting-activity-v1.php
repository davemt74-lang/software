<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/music-hosting-activity-v1.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try{
    $user=current_user();
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!$user||!is_string($_POST['csrf_token']??null)
        ||!hash_equals(csrf_token(),$_POST['csrf_token'])||(int)($_POST['owner']??0)!==(int)$user['id']){
        http_response_code(403);echo '{"ok":false}';exit;
    }
    $cid=(int)($_POST['conversation']??0);$agent=(int)($_POST['agent']??0);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $cards=music_hosting_cards_v1(db(),$user,$agent,$cid);
    $etag=hash('sha256',json_encode($cards,JSON_THROW_ON_ERROR));
    echo json_encode(['ok'=>true,'version'=>$etag,'cards'=>$etag===($_POST['version']??'')?null:$cards],JSON_THROW_ON_ERROR);
}catch(Throwable){http_response_code(503);echo '{"ok":false}';}
