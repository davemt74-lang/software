<?php
declare(strict_types=1);

/**
 * The source row is the durable work item. A wake is only a hint. Never start a
 * provider request in the PHP web process or keep the browser waiting for CLI.
 */
function vp3_cloud_alert_release_v1(): ?string
{
    foreach (['fastcgi_finish_request','litespeed_finish_request'] as $fn) {
        if (function_exists($fn)) return $fn;
    }
    return null;
}

/** Match only installations enrolled with the active public key, before
 * limiting a worker batch. A stale enrollment must not keep event wakes busy. */
function vp3_main_due_key_v2(PDO $pdo):string
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_push_config_v1'))return '';
    $public=$pdo->query('SELECT public_key FROM vp3_phone_push_config_v1 WHERE id=1')->fetchColumn();
    return $public?hash('sha256',$public):'';
}

function vp3_main_due_sql_v2(PDO $pdo):string
{
    $pending=schema_metadata_table_exists($pdo,'vp3_main_pending_v2')
        ?' OR EXISTS(SELECT 1 FROM vp3_main_pending_v2 p WHERE p.installation=s.installation)':'';
    return "s.next_at<=? AND s.key_id=? AND s.last_result<>'expired' AND (s.test_pending=1 $pending OR EXISTS(
        SELECT 1 FROM chat_messages m WHERE m.conversation_id=s.conversation_id AND m.id>s.cursor_id))";
}

/** Same predicates as the existing lease/cursor readers. No claims, credentials or message bodies. */
function vp3_cloud_alert_due_v1(PDO $pdo,int $now): bool
{
    if ($pdo->inTransaction() || (function_exists('vp3_phone_transaction_active_v1') && vp3_phone_transaction_active_v1($pdo))) return false;
    require_once __DIR__.'/schema-metadata.php';
    if (!schema_metadata_table_exists($pdo,'vp3_phone_push_delivery_config_v1')
        || !(int)$pdo->query('SELECT enabled FROM vp3_phone_push_delivery_config_v1 WHERE id=1')->fetchColumn()) return false;
    if (schema_metadata_table_exists($pdo,'vp3_phone_push_outbox_v1')) {
        $q=$pdo->prepare("SELECT 1 FROM vp3_phone_push_outbox_v1 WHERE
            (state IN ('queued','retry') AND (available_epoch<=? OR expires_epoch<=?))
            OR (state IN ('claimed','sending') AND lease_expires_epoch<=?) LIMIT 1");
        $q->execute([$now,$now,$now]);
        if ($q->fetchColumn()) return true;
    }
    if(schema_metadata_table_exists($pdo,'vp3_alert_targets_v4')){
        $q=$pdo->prepare('SELECT 1 FROM vp3_alert_targets_v4 WHERE next_epoch>0 AND next_epoch<=? LIMIT 1');
        $q->execute([$now]);
        if($q->fetchColumn())return true;
    }
    if (!schema_metadata_table_exists($pdo,'vp3_main_push_v1')) return false;
    $q=$pdo->prepare('SELECT 1 FROM vp3_main_push_v1 s WHERE '.vp3_main_due_sql_v2($pdo).' LIMIT 1');
    $q->execute([$now,vp3_main_due_key_v2($pdo)]);
    return (bool)$q->fetchColumn();
}

/** Coalesce a burst across web processes. The worker also holds the send lock
 * shared with normal cron. If busy, the minute pass reads the remaining rows. */
function vp3_cloud_alert_gate_v1(string $directory,int $now,callable $run,?callable $stillDue=null): string
{
    if (!is_dir($directory) && !@mkdir($directory,0700,true) && !is_dir($directory)) return 'unavailable';
    $lock=@fopen($directory.'/event-wake.lock','c+');
    if (!$lock) return 'unavailable';
    try {
        // After releasing HTTP, give an overlapping launcher a short chance to
        // finish. Only start again if the previous child left real work behind.
        $tries=0;
        while(!flock($lock,LOCK_EX|LOCK_NB)){
            if(!$stillDue||++$tries>10)return 'busy';
            usleep(50000);
        }
        $previous=(int)fgets($lock,32);
        if($stillDue&&!$stillDue())return 'coalesced';
        if($previous>0 && $previous<=$now && $now-$previous<2)return 'coalesced';
        rewind($lock);
        if (!ftruncate($lock,0) || !fwrite($lock,(string)$now) || !fflush($lock)) return 'unavailable';
        $run();
        // Preserve the two-second throttle for failed starts. Successful starts
        // already hold the gate for the child's lifetime and recheck the queue.
        if($stillDue)ftruncate($lock,0);
        return 'started';
    } finally { fclose($lock); }
}

/** The handoff has no client-supplied executable, arguments or destination. */
function vp3_cloud_alert_handoff_v1(PDO $pdo,callable $release,callable $launch):void
{
    if ($pdo->inTransaction() || (function_exists('vp3_phone_transaction_active_v1') && vp3_phone_transaction_active_v1($pdo))) return;
    if ($release()===false) return;
    if(function_exists('vp3_owner_alert_hints_v3')){
        try{vp3_owner_alert_hints_v3($pdo);}
        catch(Throwable $e){error_log('VP3 device alerts deferred to the scheduled inbox sweep ('.get_class($e).').');}
    }
    if (!vp3_cloud_alert_due_v1($pdo,time())) return;
    $launch();
}

function vp3_cloud_alert_start_v1(PDO $pdo):void
{
    require_once __DIR__.'/phone-push-cron-v1.php';
    $cron=vp3_phone_push_cron_v1();
    require_once __DIR__.'/notification-diagnostics-v1.php';
    $start=time();
    if (!$cron['can_run']){vp3_notification_mark_v1('wake','cli_unavailable',$start);return;}
    vp3_notification_mark_v1('wake','launching',$start);
    $result=vp3_cloud_alert_gate_v1(STONEFELLOW_ROOT.'/private/phone-push-v1',time(),static function() use($cron):void {
        $handles=[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']];
        $child=@proc_open([$cron['path'],$cron['worker'],'--events'],$handles,$pipes,STONEFELLOW_ROOT);
        if (!is_resource($child) || proc_close($child)!==0) throw new RuntimeException('Notification startup failed.');
    },static fn()=>vp3_cloud_alert_due_v1($pdo,time()));
    vp3_notification_mark_v1('wake',$result,$start);
}

function vp3_cloud_alert_wake_v1(PDO $pdo): void
{
    static $scheduled=false;
    if ($scheduled || PHP_SAPI==='cli' || !defined('STONEFELLOW_ROOT')) return;
    $finish=vp3_cloud_alert_release_v1();
    if (!$finish || !function_exists('proc_open') || !function_exists('proc_close')) return;
    $scheduled=true;
    register_shutdown_function(static function() use($pdo,$finish): void {
        try {
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            vp3_cloud_alert_handoff_v1($pdo,$finish,static fn()=>vp3_cloud_alert_start_v1($pdo));
        } catch (Throwable $e) {
            require_once __DIR__.'/notification-diagnostics-v1.php';
            vp3_notification_mark_v1('wake','failed',time(),vp3_notification_issue_v1($e));
            error_log('VP3 event wake unavailable. Scheduled delivery will retry.');
        }
    });
}
