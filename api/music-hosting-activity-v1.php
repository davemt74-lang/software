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
    if(isset($_POST['history_page'])){
        $page=max(1,min(100000,(int)$_POST['history_page']));
        $message=(int)($_POST['history_card']??0);
        $events=array_values(array_filter(music_hosting_media_v1(db(),$user,$agent,$cid),
            static fn($event)=>$message>0&&$event['message_id']===$message));
        echo json_encode(['ok'=>true,'page'=>$page,'total'=>count($events),'events'=>array_slice($events,($page-1)*20,20)],JSON_THROW_ON_ERROR);
        exit;
    }
    $etag=null;
    $cards=music_hosting_cards_v1(db(),$user,$agent,$cid,false,is_string($_POST['version']??null)?$_POST['version']:'',$etag);
    $ops=[];$opVersion='';
    if(schema_metadata_table_exists(db(),'music_provider_ops_v1')){
        try{[$ops,$opVersion]=sw_ops_feed(db(),$user,$agent,$cid,(string)($_POST['ops_version']??''));}
        catch(Throwable){$ops=[];$opVersion='';}
    }
    echo json_encode(['ok'=>true,'operations'=>$ops,'ops_version'=>$opVersion,'version'=>$etag,'cards'=>$etag===($_POST['version']??'')?null:$cards],JSON_THROW_ON_ERROR);
}catch(Throwable){http_response_code(503);echo '{"ok":false}';}
