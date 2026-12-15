<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
[$root,$dsn,$token,$request]=json_decode(fgets(STDIN),true,16,JSON_THROW_ON_ERROR);
define('STONEFELLOW_ROOT',$root);
require_once dirname(__DIR__).'/phone-push-delivery-fixture-v1.php';
require_once dirname(__DIR__,2).'/includes/paired-phone-agent-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-tracking-chat-v1.php';
function url(string $path):string{return '/vp3'.$path;}
$GLOBALS['ppd_db']=$pdo=ppd_connect($dsn);
echo "READY\n";fflush(STDOUT);
if(trim(fgets(STDIN))!=='GO')exit(2);
try{
    vp3_phone_device_v1($pdo,$token,'information_accept',$request);
    echo "claimed\n";
}catch(RuntimeException $e){
    if($e->getCode()!==409)throw $e;
    echo "withdrawn\n";
}
