<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/phone-tracking-http-v1.php';
require_once dirname(__DIR__).'/includes/main-feed-push-v1.php';

vp3_phone_http_headers_v1();
try{
    vp3_phone_http_transport_v1();
    vp3_phone_push_need_v1(($_SERVER['REQUEST_METHOD']??'')==='POST',405);
    $origin=$_SERVER['HTTP_ORIGIN']??'';
    $expected=(vp3_phone_http_secure_v1()?'https://':'http://').($_SERVER['HTTP_HOST']??'');
    vp3_phone_push_need_v1(($_SERVER['HTTP_X_VP3_MAIN']??'')==='1'
        &&($origin===''||strcasecmp($expected,$origin)===0)
        &&in_array($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin',['same-origin','none'],true),403);
    $input=vp3_phone_http_json_v1();
    $pdo=db();
    vp3_phone_push_need_v1($pdo instanceof PDO,503);
    if(($input['action']??null)==='confirm_installation'){
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        vp3_phone_http_send_v1(['confirmed'=>vp3_main_push_confirm_v4($pdo,$input,time())]);
    }elseif(in_array($input['action']??null,['displayed','not_displayed','test_opened','opened'],true)){
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        vp3_main_push_observed_v1($pdo,$input,time());
        vp3_phone_http_send_v1([]);
    }else{
        $user=current_user();
        vp3_phone_push_need_v1($user!==null&&vp3_participant_scope_v1()===null
            &&is_int($input['owner']??null)&&$input['owner']===(int)$user['id'],403);
        vp3_phone_push_need_v1(is_string($input['csrf']??null)&&hash_equals(csrf_token(),$input['csrf']),419);
        // Keep the authenticated session snapshot for the owner fingerprint check.
        // Release the PHP lock before waiting on the delivery database or the worker.
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        unset($input['csrf'],$input['owner']);
        vp3_phone_http_send_v1(vp3_main_push_control_v1($pdo,$user,$input,time(),($_SERVER['HTTP_X_VP3_MAIN_CORE']??'')!=='1'));
    }
}catch(Throwable $error){
    if($error->getMessage()==='main_feed_required'){
        http_response_code(409);echo '{"ok":false,"code":"main_feed_required"}';
    }elseif(request_performance_poll_busy_v1($error)){
        http_response_code(409);
        $reason=vp3_notification_issue_v1($error);
        echo json_encode(['ok'=>false,'code'=>'alert_busy','reason'=>$reason]);
    }else vp3_phone_http_error_v1($error);
}
