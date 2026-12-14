<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/phone-agent-workspace-v1.php';
require_once dirname(__DIR__).'/includes/stem-mastering.php';
vp3_phone_http_headers_v1();
try{
    vp3_phone_http_transport_v1();
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    $expected=(vp3_phone_http_secure_v1()?'https://':'http://').($_SERVER['HTTP_HOST']??'');
    stem_master_check(($_SERVER['REQUEST_METHOD']??'')==='POST'&&($origin===''||strcasecmp($expected,$origin)===0)
        &&($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')==='same-origin',403);
    $phone=defined('VP3_STEM_MASTER_HOLDER')&&VP3_STEM_MASTER_HOLDER===true;
    stem_master_check($phone?(($_SERVER['HTTP_X_VP3_PHONE']??'')==='1'):!isset($_SERVER['HTTP_X_VP3_PHONE']),403);
    $pdo=db();$user=current_user();$pcm=null;
    if(!$pdo||!stem_soundbase_ready($pdo))throw new DomainException('Run Database Upgrade to open private mastering.',503);
    if(function_exists('vp3_participant_scope_v1'))stem_master_check(vp3_participant_scope_v1()===null,403);
    if(!$phone)stem_master_check($user&&!empty($_SERVER['HTTP_X_VP3_CSRF'])&&hash_equals(csrf_token(),$_SERVER['HTTP_X_VP3_CSRF']),403);
    if(!$phone&&($_SERVER['CONTENT_TYPE']??'')==='application/octet-stream'){
        $info=$_SERVER['HTTP_X_VP3_BLOCK']??'';
        stem_master_check(strlen($info)<512);
        $in=json_decode($info,true,3);
        stem_master_check(is_array($in)&&($in['action']??null)==='put');
        $pcm=file_get_contents('php://input',false,null,0,STEM_MASTER_PART*4+1);
        stem_master_check(is_string($pcm)&&strlen($pcm)<=STEM_MASTER_PART*4);
    }else $in=vp3_phone_http_json_v1([],['vote'=>32768,'version_save'=>65536,'version_seal'=>65536,'version_send'=>32768]);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $result=vp3_phone_transaction_v1($pdo,static function()use($pdo,$phone,$in,$pcm,$user){
        if(!$phone)return stem_master_owner($pdo,$user,$in,$pcm);
        $scope=vp3_phone_agent_device_scope_v1($pdo,(string)($_COOKIE['vp3_phone_device_v1']??''),
            vp3_phone_agent_workspace_id_v1($in['device_id']??null),true,time());
        stem_master_check($scope!==null&&(!$user||(int)$scope['user']['id']===(int)$user['id']),403);
        return stem_master_holder($pdo,$scope,$in);
    });
    if(isset($result['pcm'])){
        header('Content-Type: application/octet-stream');header('X-VP3-Digest: '.$result['digest']);
        echo $result['pcm'];
    }else echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    $status=(int)$e->getCode();
    if((!($e instanceof DomainException)&&!($e instanceof RuntimeException))||$e instanceof PDOException||
       !in_array($status,[401,403,404,409,413,415,422,429,503],true))$status=503;
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>$e instanceof DomainException?$e->getMessage():'Private mix review unavailable. Check access and try again.']);
}
