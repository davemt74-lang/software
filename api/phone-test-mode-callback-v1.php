<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/phone-test-mode-native-v1.php';
require_once dirname(__DIR__).'/includes/phone-test-mode-conversation-v1.php';
header('Cache-Control: private, no-store');header('Content-Type: application/xml; charset=UTF-8');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/x-www-form-urlencoded'){http_response_code(405);exit;}
try{
    $id=$_GET['test']??'';$event=$_GET['event']??'';
    if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||!is_string($event)||!vp3_phone_test_voice_event_v1($event)
        ||($_SERVER['QUERY_STRING']??'')!==http_build_query(['test'=>$id,'event'=>$event],'','&',PHP_QUERY_RFC3986)
        ||(int)($_SERVER['CONTENT_LENGTH']??0)>12000||count($_POST)>60)throw new InvalidArgumentException('Invalid test callback.');
    foreach($_POST as $key=>$value)if(!is_string($value)||strlen((string)$key)>100||strlen($value)>3000)throw new InvalidArgumentException('Invalid provider field.');
    $response=vp3_phone_test_webhook_v1(db(),$id,$event,$_POST,(string)($_SERVER['HTTP_X_TWILIO_SIGNATURE']??''),time());
    http_response_code($response['status']);echo $response['xml'];
}catch(InvalidArgumentException){http_response_code(422);echo '<Response><Hangup/></Response>';}
catch(Throwable $error){
    error_log(json_encode(['event'=>'phone_test_callback_failed','callback'=>$event??'','class'=>get_class($error),'file'=>basename($error->getFile()),'line'=>$error->getLine()]));
    http_response_code(in_array($error->getMessage(),['Invalid provider signature.','Provider account mismatch.'],true)?403:503);echo '<Response><Hangup/></Response>';
}
