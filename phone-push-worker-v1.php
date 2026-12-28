<?php
declare(strict_types=1);

/** Dedicated, bounded Cloud cron worker. Never run notification I/O in a web request. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/phone-tracking-v1.php';
require_once __DIR__.'/includes/schema-metadata.php';
require_once __DIR__.'/includes/phone-push-transport-v1.php';
require_once __DIR__.'/includes/phone-push-worker-v1.php';

$pdo=db();
if(!$pdo instanceof PDO||!vp3_phone_push_delivery_ready_v1($pdo)){
    fwrite(STDERR,"Phone notification schema is unavailable.\n");exit(1);
}
if (($argv[1]??'')==='--events' && count($argv)===2) {
    require_once __DIR__.'/includes/phone-push-cloud-v1.php';
    $status=vp3_cloud_alert_drain_v2($pdo);
    echo $status.PHP_EOL;
    exit(in_array($status,['checked','idle','busy','off'],true)?0:1);
}
if(in_array('--recover',$argv,true)){
    require_once __DIR__.'/includes/phone-push-cloud-v1.php';
    $status=vp3_cloud_push_backup_v1($pdo,time(),null,true);
    echo $status.PHP_EOL;
    exit(in_array($status,['checked','covered','busy'],true)?0:1);
}
$directory=STONEFELLOW_ROOT.'/private/phone-push-v1';
if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory)){
    fwrite(STDERR,"Private worker storage is unavailable.\n");exit(1);
}
$lock=fopen($directory.'/worker.lock','c+');
require_once __DIR__.'/includes/notification-diagnostics-v1.php';
$pushStart=time();
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){
    vp3_notification_mark_v1('dedicated',$lock?'lock_busy':'storage_unavailable',$pushStart);
    exit(0);
}
@chmod($directory.'/worker.lock',0600);
$exit=1;
try{
    vp3_notification_mark_v1('dedicated','preflight',$pushStart);
    $transport=vp3_phone_push_transport_ready_v1();
    $health=['runtime'=>PHP_VERSION,'transport_ready'=>$transport['available'],'code'=>$transport['code']];
    vp3_phone_push_delivery_heartbeat_v1($pdo,time(),$health);
    if($transport['available']){
        require_once __DIR__.'/includes/phone-push-cloud-v1.php';
        $result=vp3_notification_scheduled_pass_v1($pdo,'dedicated',$pushStart);
        vp3_notification_mark_v1('dedicated','cleanup',$pushStart,$result['issue']);
    }else{
        vp3_notification_mark_v1('dedicated','transport_unavailable',$pushStart,$transport['code']);
        try{vp3_phone_notification_reconcile_v1($pdo,time());}catch(Throwable){error_log('VP3 notification reconciliation deferred.');}
    }
    if(schema_metadata_table_exists($pdo,'stem_master_reviews')){
        try{
            require_once __DIR__.'/includes/stem-mastering.php';
            stem_master_expire($pdo,time());
        }catch(Throwable){error_log('VP3 private mix cleanup will retry on the next tick.');}
    }
    if(!$transport['available']){
        // PHP 8.1 may host the web app, but cannot load the PHP 8.2+ sender.
        // Preflight failure leaves jobs and their attempt counters untouched.
        fwrite(STDERR,"Phone notification transport is unavailable: ".$transport['code'].".\n");
    }else{
        // Three requests per pass, at most eight seconds each after DNS. A
        // second cron cannot overlap this process; durable leases also protect
        // multiple hosts and recover a crash without repeating an unknown send.
        $result['pruned']=vp3_phone_push_delivery_prune_v1($pdo,time(),100);
        vp3_phone_trip_eta_alert_prune_v1($pdo,time());
        vp3_phone_push_delivery_heartbeat_v1($pdo,time(),$health);
        echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
        $exit=0;
    }
    try{
        require_once __DIR__.'/includes/phone-tracking-chat-v1.php';
        vp3_delegate_tick_v1($pdo,time());
    }catch(Throwable){fwrite(STDERR,"Phone assignment scheduling was unavailable.\n");}
    try{
        require_once __DIR__.'/includes/phone-tracking-chat-v1.php';
        vp3_routine_tick_v1($pdo,time());
    }catch(Throwable){fwrite(STDERR,"Phone project scheduling was unavailable.\n");}
    try{
        require_once __DIR__.'/includes/phone-tracking-chat-v1.php';
        vp3_work_sweep_v1($pdo,time());
    }catch(Throwable){fwrite(STDERR,"Phone task reminders were unavailable.\n");}
    try{
        require_once __DIR__.'/includes/phone-tracking-chat-v1.php';
        vp3_reply_publish_v1($pdo,time());
    }catch(Throwable){fwrite(STDERR,"Phone reply publication was unavailable.\n");}
    // Diagnostics are independent of delivery. They never queue a test or delay a send.
    try{
        require_once __DIR__.'/includes/phone-tracking-chat-v1.php';
        vp3_phone_assist_scan_v1($pdo,time());
    }catch(Throwable){fwrite(STDERR,"Phone health monitoring was unavailable.\n");}
    if($exit===0)vp3_notification_mark_v1('dedicated','finished',$pushStart,$result['issue']);
}catch(Throwable $error){
    vp3_notification_mark_v1('dedicated','failed',$pushStart,vp3_notification_issue_v1($error));
    fwrite(STDERR,"Phone notification worker did not complete.\n");
    try{vp3_phone_push_delivery_heartbeat_v1($pdo,time(),['runtime'=>PHP_VERSION,'transport_ready'=>false,'code'=>'worker_failed']);}catch(Throwable){}
}finally{flock($lock,LOCK_UN);fclose($lock);}
// Explicit opt-in only. Finish delivery and release its lock first. Never
// expand event wakes, push-only recovery or the ordinary phone job.
if(count($argv)===2&&$argv[1]==='--recover-minute'){
    try{
        define('VP3_CLOUD_RUNNER_DEFINITIONS_ONLY',true);
        require_once __DIR__.'/agent-worker-v1910.php';
        $runner=agent_worker_runner_lock_v1910('minute');
        if($runner){
            try{
                $outcome=vp3_minute_backup_v1(static function()use($pdo,&$runner):array{
                    if(!agent_job_engine_schema_ready_v1900($pdo))throw new RuntimeException('Worker upgrade required.');
                    return agent_worker_runner_cycle_v1910($pdo,'minute',3,static function()use(&$runner):void{
                        fclose($runner);
                    });
                });
                if($outcome==='failed')fwrite(STDERR,"Cloud backup pass failed. Check Background delivery.\n");
            }finally{if(is_resource($runner))fclose($runner);}
        }
    }catch(Throwable){fwrite(STDERR,"Cloud backup pass unavailable.\n");}
}
exit($exit);
