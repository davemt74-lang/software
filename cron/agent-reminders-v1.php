<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit("CLI only.\n");}
require dirname(__DIR__).'/includes/bootstrap.php';
$pdo=db();
if(!$pdo||!reminder_ready_v1($pdo)){fwrite(STDERR,"Run the VP3 database upgrade to enable reminders.\n");exit(1);}
try{
    $delivered=reminder_tick_v1($pdo,null,null,200);vp3_task_daily_heartbeat_v2($pdo,time(),true);
    echo json_encode(['ok'=>true,'delivered'=>$delivered,'followups'=>$GLOBALS['VP3_TASK_DAILY_FOLLOWUPS_V2']??0,'at'=>gmdate(DATE_ATOM)],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){vp3_task_daily_heartbeat_v2($pdo,time(),false);fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
