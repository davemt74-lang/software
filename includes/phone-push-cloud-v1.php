<?php
declare(strict_types=1);
require_once __DIR__.'/main-feed-push-worker-v1.php';
require_once __DIR__.'/notification-diagnostics-v1.php';
require_once __DIR__.'/request-performance.php';

/** Both CLI schedulers share the same file lock, phone leases and Main Feed cursors.
 * Reserve one of the three provider attempts for Main Feed only when there is work. */
function vp3_cloud_push_dispatch_v1(PDO $pdo,int $now,?callable $exchange=null):array
{
    if(PHP_SAPI!=='cli'||vp3_phone_transaction_active_v1($pdo))throw new LogicException('CLI delivery requires a released transaction.');
    try{vp3_alert_resume_v4($pdo,$now);}
    catch(Throwable $error){error_log('VP3 target recovery deferred ('.get_class($error).').');}
    $main='idle';
    try{$main=vp3_main_push_tick_v1($pdo,$now,$exchange);}
    catch(Throwable $error){$main='unavailable';error_log('VP3 Main Feed notification check failed ('.get_class($error).').');}
    $send=static fn(array $subscription,array $vapid,string $payload,array $options):array=>
        vp3_phone_push_worker_send_v1($pdo,$subscription,$vapid,$payload,$options,$exchange);
    $result=vp3_phone_push_delivery_run_v1($pdo,$main==='idle'?3:2,'vp3_phone_push_source_current_v1',$send,time());
    // Reuse unused capacity for a burst of Main Feed items, including a second
    // enrolled device. The original three-attempt ceiling still holds.
    if($main==='accepted'){
        for($i=(int)$result['attempted']+1;$i<3;$i++){
            if(vp3_main_push_tick_v1($pdo,time(),$exchange)!=='accepted')break;
        }
    }
    return $result+['main_feed'=>$main];
}

// A short scheduled pass should use its remaining time when the provider is fast.
// Each dispatch still enforces the ordinary lease and three-attempt limit.
// Stop on backoff, no progress or the deadline. Due rows survive the next cron.
function vp3_cloud_push_catch_up_v4(PDO $db,int $now,?callable $exchange=null):array
{
    $deadline=hrtime(true)+3500000000;
    $result=vp3_cloud_push_dispatch_v1($db,$now,$exchange);
    $result['passes']=1;
    while($result['passes']<32&&hrtime(true)<$deadline&&vp3_cloud_alert_due_v1($db,time())){
        $next=vp3_cloud_push_dispatch_v1($db,time(),$exchange);
        $result['passes']++;
        foreach(['processed','attempted'] as $key)$result[$key]+=$next[$key];
        foreach($next['states'] as $state=>$count)$result['states'][$state]=($result['states'][$state]??0)+$count;
        if($next['main_feed']!=='idle')$result['main_feed']=$next['main_feed'];
        if(!$next['processed']&&$next['main_feed']!=='accepted')break;
    }
    $result['more_due']=vp3_cloud_alert_due_v1($db,time());
    return $result;
}

/** Existing work, including explicit tests, must not sit behind optional
 * reconciliation. Both schedulers use the same lease checks and dispatch cap.
 * A busy optional row should only delay the affected sweep. */
function vp3_notification_scheduled_pass_v1(PDO $db,string $mode,int $start,?callable $exchange=null):array
{
    $issue='';
    $early=null;
    // Preserve the ordinary activity pass. Only advance dispatch when a test
    // was explicitly requested and is currently eligible for pickup.
    $phone=vp3_phone_sql_v1($db,"SELECT 1 FROM vp3_phone_push_outbox_v1
        WHERE source_type='test' AND state IN ('queued','retry') AND available_epoch<=? AND expires_epoch>? LIMIT 1",
        [$start,$start])->fetchColumn();
    if($phone||(schema_metadata_table_exists($db,'vp3_main_push_v1')&&vp3_phone_sql_v1($db,
        "SELECT 1 FROM vp3_main_push_v1 WHERE test_pending=1 AND last_result<>'expired' AND next_at<=? LIMIT 1",[$start])->fetchColumn())){
        vp3_notification_mark_v1($mode,'dispatch_pending',$start);
        $early=vp3_cloud_push_dispatch_v1($db,$start,$exchange);
    }
    vp3_notification_mark_v1($mode,'reconciling',$start);
    try{
        $reconciled=request_performance_poll_transaction_v1($db,static fn()=>vp3_phone_notification_reconcile_v1($db,$start));
    }catch(Throwable $error){
        $reconciled=['state'=>'unavailable'];
        $issue='reconcile_'.vp3_notification_issue_v1($error);
        error_log('VP3 notification reconciliation deferred ('.$issue.').');
    }
    vp3_notification_mark_v1($mode,'checking_inbox',$start,$issue);
    try{
        require_once __DIR__.'/phone-agent-workspace-worker-v1.php';
        $items=request_performance_poll_transaction_v1($db,static fn()=>vp3_phone_agent_workspace_sweep_v1($db,$start,3));
    }catch(Throwable $error){
        $items=['state'=>'unavailable'];
        $issue='inbox_'.vp3_notification_issue_v1($error);
        error_log('VP3 phone inbox deferred ('.$issue.').');
    }
    vp3_notification_mark_v1($mode,'dispatching',$start,$issue);
    $result=vp3_cloud_push_catch_up_v4($db,$start,$exchange);
    if($early){
        $result['passes']++;
        foreach(['processed','attempted'] as $key)$result[$key]+=$early[$key];
        foreach($early['states'] as $state=>$count)$result['states'][$state]=($result['states'][$state]??0)+$count;
        if($result['main_feed']==='idle')$result['main_feed']=$early['main_feed'];
    }
    if($result['main_feed']==='unavailable')$issue='main_feed_unavailable';
    return $result+['agent_items'=>$items,'reconciled'=>$reconciled,'issue'=>$issue];
}

/** The general Cloud cron can carry an enabled queue when the dedicated cron is absent.
 * Never switch on administration, enroll a device or send from an HTTP request. */
function vp3_cloud_push_backup_v1(PDO $pdo,int $now,?callable $exchange=null,bool $temporary=false):string
{
    return vp3_cloud_alert_run_v1($pdo,$now,$exchange,$temporary?'temporary_run':'cloud_backup');
}

/** Event wakes use the durable cursor even when the previous scheduled check was
 * fresh. They cannot certify a working cron or perform unrelated maintenance. */
function vp3_cloud_alert_run_v1(PDO $pdo,int $now,?callable $exchange=null,string $mode='event'):string
{
    if(!in_array($mode,['event','minute','temporary_run','cloud_backup'],true))throw new InvalidArgumentException('Invalid alert run.');
    $event=$mode==='event';
    if(PHP_SAPI!=='cli'||vp3_phone_transaction_active_v1($pdo)||!vp3_phone_push_delivery_ready_v1($pdo))return 'idle';
    $cfg=vp3_phone_push_delivery_config_v1($pdo);
    if(!$cfg||!(int)$cfg['enabled'])return 'off';
    if($event&&!vp3_cloud_alert_due_v1($pdo,$now))return 'idle';
    $due=static fn(array $c):bool=>$event||$mode==='minute'||(int)$c['worker_epoch']<=$now-(in_array($c['worker_code']??'',['cloud_backup','temporary_run'],true)?55:VP3_PHONE_PUSH_DELIVERY_WORKER_FRESH_V1);
    if(!$due($cfg))return 'covered';

    $directory=STONEFELLOW_ROOT.'/private/phone-push-v1';
    if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))return 'unavailable';
    $lock=@fopen($directory.'/worker.lock','c+');
    $start=$now;
    if(!$lock){vp3_notification_mark_v1($mode,'storage_unavailable',$start);return 'unavailable';}
    try{
        if(!flock($lock,LOCK_EX|LOCK_NB)){vp3_notification_mark_v1($mode,'lock_busy',$start);return 'busy';}
        $cfg=vp3_phone_push_delivery_config_v1($pdo);
        if(!$cfg||!$cfg['enabled']||!$due($cfg))return 'covered';
        vp3_notification_mark_v1($mode,'preflight',$start);
        $transport=vp3_phone_push_transport_ready_v1();
        if(!$transport['available']){
            if(!$event)vp3_phone_push_delivery_heartbeat_v1($pdo,time(),['runtime'=>PHP_VERSION,'transport_ready'=>false,'code'=>$transport['code']]);
            vp3_notification_mark_v1($mode,'transport_unavailable',$start,$transport['code']);
            return 'transport_unavailable';
        }
        if($event){
            if(!vp3_cloud_alert_due_v1($pdo,$now)){vp3_notification_mark_v1($mode,'idle',$start);return 'idle';}
            vp3_notification_mark_v1($mode,'dispatching',$start);
            $result=vp3_cloud_push_dispatch_v1($pdo,$now,$exchange);
            vp3_notification_mark_v1($mode,'finished',$start,$result['main_feed']==='unavailable'?'main_feed_unavailable':'');
            return 'checked';
        }
        $result=vp3_notification_scheduled_pass_v1($pdo,$mode,$start,$exchange);
        vp3_notification_mark_v1($mode,'saving_check_in',$start,$result['issue']);
        vp3_phone_push_delivery_heartbeat_v1($pdo,time(),['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>$mode]);
        if($mode!=='minute')vp3_phone_push_delivery_prune_v1($pdo,time(),100);
        vp3_notification_mark_v1($mode,'finished',$start,$result['issue']);
        return 'checked';
    }catch(Throwable $error){
        vp3_notification_mark_v1($mode,'failed',$start,vp3_notification_issue_v1($error));
        throw $error;
    }finally{fclose($lock);}
}

/** Bounded event-only passes. Recheck durable work between passes, give the
 * scheduled worker its lock back, and never update the scheduled heartbeat.
 * A slow provider is allowed to finish an in-flight pass before we stop. */
function vp3_cloud_alert_drain_v2(PDO $pdo,?callable $exchange=null):string
{
    $deadline=hrtime(true)+3500000000;
    $checked=false;
    for($pass=0;$pass<6&&hrtime(true)<$deadline;$pass++){
        $state=vp3_cloud_alert_run_v1($pdo,time(),$exchange,'event');
        if($state==='busy'){usleep(100000);continue;}
        if($state!=='checked')return $state==='idle'&&$checked?'checked':$state;
        $checked=true;
        if(!vp3_cloud_alert_due_v1($pdo,time()))break;
    }
    return $checked?'checked':'busy';
}
