<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/fourbag-player-v1.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$deny=static function(int $status):never{
    http_response_code($status);
    exit('{"ok":false}');
};
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')$deny(405);
try{
    $user=current_user();
    if(!$user)$deny(401);
    if(!is_string($_POST['csrf_token']??null)||!verify_csrf())$deny(419);
    if(($_POST['action']??'')!=='sync')$deny(400);
    foreach(['owner_id','agent_id','conversation_id'] as $field){
        if(!is_string($_POST[$field]??null)||!preg_match('/^(?:0|[1-9]\d{0,17})$/D',$_POST[$field]))$deny(400);
    }
    if((int)$_POST['owner_id']!==(int)$user['id']||!vp3_fb33_private($user))$deny(403);
    session_write_close();
    $data=vp3_fourbag_player_sync_v1(db(),$user,(int)$_POST['agent_id'],(int)$_POST['conversation_id']);
    echo json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Vp3PrivateOwnerChatExceptionV1){
    $deny(403);
}catch(Throwable){
    $deny(503);
}
