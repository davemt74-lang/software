<?php
declare(strict_types=1);

const VP3_MAIN_TEST_TTL_V1=600;

/** A browser test is identified by installation and enqueue time. Its enqueue
 * timestamp survives worker cleanup. Never invent a transport receipt for it. */
function vp3_main_test_expiry_v1(int $created,int $now,?string $outcome):?string
{
    if($created<1||$created>$now-VP3_MAIN_TEST_TTL_V1)return null;
    return match($outcome){
        null=>'expired_before_pickup','retry'=>'retry_expired',default=>null
    };
}

/** Only process checkpoints live here. An event wake never certifies the
 * scheduled heartbeat. Diagnostics must not be able to abort a delivery. */
function vp3_notification_issue_v1(Throwable $error):string
{
    if(!$error instanceof PDOException)return 'worker_error';
    return match((int)($error->errorInfo[1]??0)){
        1205=>'lock_timeout',1213=>'deadlock',3572=>'row_busy',default=>'database_error'
    };
}

function vp3_notification_mark_v1(string $mode,string $stage,int $start,string $issue=''):void
{
    if(!defined('STONEFELLOW_ROOT')||!in_array($mode,['minute','cloud_backup','temporary_run','dedicated','event','wake'],true))return;
    $dir=STONEFELLOW_ROOT.'/private/phone-push-v1';
    $tmp=null;
    try{
        if(is_link($dir)||!is_dir($dir))return;
        $lane=$stage==='lock_busy'?'contention':$mode;
        $target=$dir.'/checkpoint-'.$lane.'.json';
        $tmp=$target.'.'.bin2hex(random_bytes(6));
        $row=['mode'=>$mode,'stage'=>$stage,'issue'=>$issue,'started'=>$start,'at'=>time()];
        $json=json_encode($row,JSON_THROW_ON_ERROR);
        if(@file_put_contents($tmp,$json)===strlen($json)&&@chmod($tmp,0600))@rename($tmp,$target);
    }catch(Throwable){}
    finally{if($tmp&&is_file($tmp))@unlink($tmp);}
}

function vp3_notification_workers_v1(array $delivery,int $now):array
{
    $worker=$delivery['worker'];
    $code=static fn($value)=>is_string($value)&&preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$value)?$value:'';
    $out=['at'=>$now,'heartbeat'=>$worker['state'],'worker_at'=>(int)$worker['last_observed_epoch'],
        'code'=>$code($worker['code']),'transport'=>(bool)$worker['transport_ready'],
        'runtime'=>preg_match('/^[0-9]+[.][0-9]+(?:[.][0-9]+)?$/D',$worker['runtime'])?$worker['runtime']:'',
        'fresh_for'=>VP3_PHONE_PUSH_DELIVERY_WORKER_FRESH_V1,'checkpoints'=>[]];
    if(!defined('STONEFELLOW_ROOT'))return $out;
    require_once __DIR__.'/agent-worker-interval-v1.php';
    $pref=vp3_worker_interval_read_v1(STONEFELLOW_ROOT.'/private/runtime-v125/workers');
    $out['interval']=$pref['seconds']??0;
    $out['wake']=match(true){
        !vp3_cloud_alert_release_v1()=>'response_release_unavailable',
        !function_exists('proc_open')||!function_exists('proc_close')=>'process_launch_disabled',
        default=>'available'
    };
    if($out['wake']==='available'){
        require_once __DIR__.'/phone-push-cron-v1.php';
        if(!vp3_phone_push_cron_v1()['can_run'])$out['wake']='cli_unavailable';
    }
    $dir=STONEFELLOW_ROOT.'/private/phone-push-v1';
    if(is_link($dir))return $out;
    foreach(['minute','dedicated','cloud_backup','temporary_run','event','wake','contention'] as $lane){
        $file=$dir.'/checkpoint-'.$lane.'.json';
        if(!is_file($file)||is_link($file))continue;
        $row=json_decode((string)@file_get_contents($file,false,null,0,512),true);
        if(!is_int($row['at']??null)||!is_int($row['started']??null)||!$code($row['stage']??null))continue;
        $out['checkpoints'][]=['mode'=>$code($row['mode']??null),'stage'=>$row['stage'],
            'issue'=>$code($row['issue']??null),'at'=>$row['at'],'started'=>$row['started']];
    }
    return $out;
}

/** Per-owner counts include work waiting for a route, browser pickup or
 * phone dispatch. These are different stages and must never be added together. */
function vp3_notification_queue_v1(PDO $db,int $owner,int $now):array
{
    $queue=[];
    $query=static fn($sql)=>vp3_phone_sql_v1($db,$sql,[$owner]);
    foreach($query("SELECT state,COUNT(*) AS quantity,MIN(created_epoch) AS oldest,MIN(available_epoch) AS due
        FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND state IN ('queued','retry','claimed','sending')
        GROUP BY state") as $row){
        $queue[$row['state']]=['count'=>(int)$row['quantity'],'oldest'=>(int)$row['oldest'],'due'=>(int)$row['due']];
    }
    $queue['browser_tests']=(int)vp3_phone_sql_v1($db,'SELECT COUNT(*) FROM vp3_main_push_v1
        WHERE owner_user_id=? AND test_pending=1 AND test_at>?',[$owner,$now-VP3_MAIN_TEST_TTL_V1])->fetchColumn();
    if(schema_metadata_table_exists($db,'vp3_main_pending_v2')){
        $queue['browser_items']=(int)$query('SELECT COUNT(*) FROM vp3_main_pending_v2 p JOIN vp3_main_push_v1 s
            ON s.installation=p.installation WHERE s.owner_user_id=?')->fetchColumn();
    }
    if(schema_metadata_table_exists($db,'vp3_alert_targets_v4')){
        $queue['routing']=0;$queue['due']=0;
        $row=vp3_phone_sql_v1($db,'SELECT COUNT(*) AS quantity, SUM(CASE WHEN next_epoch<=? THEN 1 ELSE 0 END) AS due
            FROM vp3_alert_targets_v4 WHERE owner_user_id=? AND next_epoch>0',[$now,$owner])->fetch(PDO::FETCH_ASSOC);
        $queue['routing']=(int)$row['quantity'];$queue['due']=(int)$row['due'];
    }
    return $queue;
}
