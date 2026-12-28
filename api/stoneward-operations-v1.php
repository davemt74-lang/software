<?php
declare(strict_types=1);
define('VP3_SPECIALIST_USAGE_READ_ONLY',true);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/stoneward-operations-v1.php';
require_once dirname(__DIR__).'/includes/participant-updates-v1.php';
require_once dirname(__DIR__).'/includes/connected-sites-reports-v1.php';
header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
try{
    $user=current_user();
    if(!$user||($_SERVER['REQUEST_METHOD']??'')!=='POST'||$_GET||$_FILES||vp3_participant_scope_v1()!==null)
        throw new RuntimeException('Private owner access required.',403);
    $owner=vp3_connected_sites_report_owner_v1($user);
    $in=json_decode((string)file_get_contents('php://input',false,null,0,4097),true,6);
    if(!is_array($in)||!is_string($in['csrf']??null)||!hash_equals(csrf_token(),$in['csrf'])||
        ($in['owner']??0)!==$owner)throw new RuntimeException('Refresh your private session.',403);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $db=db();
    if(!sw_ops_ready($db))throw new RuntimeException('Upgrade needed.',503);
    if(($in['action']??null)!=='list')sw_ops_decide($db,$owner,$in);
    echo json_encode(['ok'=>true,'owner'=>$owner,'sites'=>sw_ops_views($db,$owner,true)],JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $status=$e instanceof MusicProviderV1Exception?$e->httpStatus:$e->getCode();
    http_response_code(in_array($status,[403,409,422],true)?$status:503);
    echo '{"ok":false}';
}
