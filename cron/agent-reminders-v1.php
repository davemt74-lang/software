<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit("CLI only.\n");}
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-task-controls-v1.php';
require_once dirname(__DIR__).'/includes/specialist-training-calendar-v1.php';
require_once dirname(__DIR__).'/includes/operator-callback-reminders-v1.php';
$pdo=db();
if(!$pdo||!reminder_ready_v1($pdo)){fwrite(STDERR,"Run the VP3 database upgrade to enable reminders.\n");exit(1);}
try{
    $cycles=vp3_task_routine_tick_v3($pdo,null,20);
    $phoneReminders=vp3_task_ft_tick_v4($pdo,null,20);
    $delivered=reminder_tick_v1($pdo,null,null,200);vp3_task_daily_heartbeat_v2($pdo,time(),true);
    $training=vp3_training_reminder_tick_v1($pdo);
    $callbacks=vp3_callback_reminder_tick_v1($pdo);
    try{
        require_once dirname(__DIR__).'/includes/phone-push-cloud-v1.php';
        vp3_cloud_alert_drain_v2($pdo);
    }catch(Throwable){error_log('Reminder alerts will retry on the regular worker.');}
    echo json_encode(['ok'=>true,'operator_callbacks'=>$callbacks,'training_reminders'=>$training,'routines_created'=>$cycles,'phone_list_reminders'=>$phoneReminders,'delivered'=>$delivered,'followups'=>$GLOBALS['VP3_TASK_DAILY_FOLLOWUPS_V2']??0,'at'=>gmdate(DATE_ATOM)],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){vp3_task_daily_heartbeat_v2($pdo,time(),false);fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
