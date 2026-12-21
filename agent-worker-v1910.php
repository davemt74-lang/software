<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){
    http_response_code(404);
    exit;
}

require_once __DIR__.'/includes/agent-worker-health-v1.php';
if(!defined('VP3_CLOUD_RUNNER_DEFINITIONS_ONLY')){
    if(!isset($argv)||!is_array($argv)){
        fwrite(STDERR,"PHP CLI arguments unavailable. Check the PHP CLI path and register_argc_argv.\n");
        exit(2);
    }
    $vp3MinuteStart=microtime(true);
    $vp3MinuteStep=static function(string $stage)use($vp3MinuteStart):void{
        if(!vp3_minute_checkpoint_v1(__DIR__.'/private/runtime-v125/workers',$vp3MinuteStart,$stage)){
            fwrite(STDERR,"Minute worker could not record its checkpoint. Check private runtime storage permissions.\n");
        }
    };
    if(strtolower(agent_worker_runner_option_v1910($argv,'executor'))==='minute')$vp3MinuteStep('bootstrap');
}
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-job-worker-v1900.php';
require_once __DIR__.'/includes/agent-worker-cloud-v1910.php';
require_once __DIR__.'/includes/cloud-mission-schedules-v1.php';
require_once __DIR__.'/includes/agent-initiative-v1.php';

const VP3_AGENT_WORKER_RUNNER_V1910='agent-worker-runner-v1910-20260914';

// Optional instrumentation cannot prevent cleanup during an in-place upgrade.
function agent_worker_runner_observe_v1910(string $phase,string $issue=''):void
{
    if(!class_exists('Vp3CloudProcessV1',false))return;
    Vp3CloudProcessV1::stage($phase);
    if($issue!=='')Vp3CloudProcessV1::issue($issue);
}

function agent_worker_runner_option_v1910(array $argv,string $name,string $fallback=''): string
{
    $prefix='--'.$name.'=';
    foreach($argv as $arg)if(str_starts_with((string)$arg,$prefix))return substr((string)$arg,strlen($prefix));
    return $fallback;
}

function agent_worker_runner_owner_ids_v1910(PDO $pdo,int $limit=50): array
{
    if(!agent_job_engine_schema_ready_v1900($pdo))return [];
    $limit=max(1,min(250,$limit));
    $pause=agent_job_control_ready_v1900($pdo)?' AND pause_requested_at IS NULL':'';
    $sql="SELECT owner_user_id FROM agent_workflow_runs
          WHERE status IN ('approved','executing')
            AND (next_attempt_at IS NULL OR next_attempt_at<=UTC_TIMESTAMP())
            AND (current_action_id IS NULL OR lease_expires_at IS NULL OR lease_expires_at<=UTC_TIMESTAMP())
          {$pause}
          GROUP BY owner_user_id ORDER BY MIN(COALESCE(next_attempt_at,created_at)),owner_user_id";
    $rows=agent_job_fair_owners_v2($pdo,$sql,[],$limit,'worker-owners');
    return array_values(array_filter(array_map(static fn(array $r):int=>(int)($r['owner_user_id']??0),$rows),static fn(int $id):bool=>$id>0));
}

function agent_worker_runner_lock_v1910(string $executor='all'): mixed
{
    $dir=agent_runtime_v125_dir('workers');
    $path=$dir.($executor==='profile'?'/profile-handoff-pa3.lock':'/distributed-v1910.lock');
    $fh=@fopen($path,'c+');
    if(!$fh)return null;
    @chmod($path,0600);
    if(!flock($fh,LOCK_EX|LOCK_NB)){fclose($fh);return null;}
    ftruncate($fh,0);rewind($fh);
    fwrite($fh,json_encode(['pid'=>getmypid(),'started_at'=>gmdate('c'),'build'=>VP3_AGENT_WORKER_RUNNER_V1910],JSON_UNESCAPED_SLASHES));
    fflush($fh);
    return $fh;
}

function agent_worker_profile_speech_maintenance_v1910(PDO $pdo,int $limit): array
{
    require_once __DIR__.'/includes/profile-visitor-speech-pa4a.php';
    require_once __DIR__.'/includes/profile-speech-elevenlabs-pa4a.php';
    $limit=max(1,min(20,$limit));
    $result=[];
    try{$result['attempts']=vp3_profile_speech_maintenance_pa4a($pdo,$limit);}
    catch(Throwable $e){$result['attempts']=['failed'=>1,'reason'=>'speech_recovery_unavailable'];agent_runtime_v125_trace('worker.profile_speech.failed',['error_class'=>get_class($e)]);}
    try{$result['audio']=vp3_profile_speech_audio_cleanup_pa4a($pdo,$limit);}
    catch(Throwable $e){$result['audio']=['failed'=>1,'reason'=>'speech_cleanup_unavailable'];agent_runtime_v125_trace('worker.profile_speech_cleanup.failed',['error_class'=>get_class($e)]);}
    return $result;
}

function agent_worker_profile_attention_maintenance_v1910(PDO $pdo,int $limit): array
{
    require_once __DIR__.'/includes/profile-attention-pa4b.php';
    require_once __DIR__.'/includes/profile-event-projection-pa4b.php';
    $limit=max(1,min(20,$limit));
    $result=[];
    // Maintenance only advances saved local evidence. It never installs tables,
    // synthesizes speech, creates a public reply or retries a payment.
    try{
        $result['attention']=vp3_profile_attention_schema_ready_pa4b($pdo)
            ? vp3_profile_attention_maintenance_pa4b($pdo,$limit)
            : ['failed'=>1,'reason'=>'attention_schema_unavailable'];
    }catch(Throwable $e){$result['attention']=['failed'=>1,'reason'=>'attention_recovery_unavailable'];agent_runtime_v125_trace('worker.profile_attention.failed',['error_class'=>get_class($e)]);}
    try{
        $result['projections']=vp3_profile_projection_schema_ready_pa4b($pdo)
            ? vp3_profile_projection_sweep_pa4b($pdo,$limit)
            : ['failed'=>1,'reason'=>'projection_schema_unavailable'];
    }catch(Throwable $e){$result['projections']=['failed'=>1,'reason'=>'projection_recovery_unavailable'];agent_runtime_v125_trace('worker.profile_projection.failed',['error_class'=>get_class($e)]);}
    return $result;
}

function agent_worker_profile_reply_maintenance_v1(PDO $pdo,int $limit): array
{
    require_once __DIR__.'/includes/profile-visitor-replies-v1.php';
    try{return vp3_profile_visitor_replies_maintenance_v1($pdo,max(1,min(20,$limit)));}
    catch(Throwable $error){
        agent_runtime_v125_trace('worker.profile_replies.failed',['error_class'=>get_class($error)]);
        return ['failed'=>1,'reason'=>'profile_reply_delivery_unavailable'];
    }
}

function agent_worker_full_maintenance_v1910(PDO $pdo,int $ownerLimit,array &$counts):void
{
    if(table_exists('vp3_phone_test_runs_v1')){
        require_once __DIR__.'/includes/phone-test-mode-v1.php';
        try{$counts['test_mode']=vp3_phone_test_tick_v1($pdo);}
        catch(Throwable $error){$counts['failed']++;agent_runtime_v125_trace('worker.test_mode.failed',['error_class'=>get_class($error)]);}
    }
    require_once __DIR__.'/includes/profile-calls-pa3c.php';
    try{$counts['profile_calls']=vp3_profile_call_runner_pa3c($pdo,$ownerLimit);}
    catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.profile_calls.failed',['error_class'=>get_class($e)]);}
    if (table_exists('vp3_phone_history_points_v1')) {
        require_once __DIR__.'/includes/phone-tracking-history-v1.php';
        try { $counts['expired_phone_history_points']=vp3_phone_history_sweep_v1($pdo,time()); }
        catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.phone_history.sweep_failed',['error_class'=>get_class($e)]);}
    }
    require_once __DIR__.'/includes/specialist-events-v1.php';
    try{$counts['specialist_events']=vp3_specialist_events_drain_v1($pdo,$ownerLimit);}
    catch(Throwable $error){$counts['failed']++;agent_runtime_v125_trace('worker.specialist_events.failed',['error_class'=>get_class($error)]);}
    $counts['profile_speech']=agent_worker_profile_speech_maintenance_v1910($pdo,$ownerLimit);
    $counts['profile_attention']=agent_worker_profile_attention_maintenance_v1910($pdo,$ownerLimit);
    $counts['profile_reply_notifications']=agent_worker_profile_reply_maintenance_v1($pdo,$ownerLimit);
}

/**
 * Let another pass schedule unrelated work during a slow, claimed Cloud action.
 * Keep an owner guard and at most one detached action per host. All scheduling
 * and unclaimed maintenance still require the shared runner lock.
 */
function agent_worker_runner_dispatch_v2(int $uid,mixed $runner,callable $dispatch,bool &$yielded):array
{
    $yielded=false;
    if(!is_resource($runner))return $dispatch(null);
    $dir=agent_runtime_v125_dir('workers');
    $path=$dir.'/dispatch-'.hash('sha256',(string)$uid).'.lock';
    if(is_link($path)||!($owner=@fopen($path,'c+')))return ['ok'=>false,'reason'=>'guard_unavailable'];
    $slot=null;
    $released=false;
    try{
        if(!flock($owner,LOCK_EX|LOCK_NB))return ['ok'=>true,'reason'=>'owner_busy'];
        @chmod($path,0600);
        $authorized=static function()use($runner,$dir,&$slot,&$released):void{
            $path=$dir.'/cloud-in-flight-v2.lock';
            if(is_link($path)||!($slot=@fopen($path,'c+')))return;
            if(!flock($slot,LOCK_EX|LOCK_NB))return;
            @chmod($path,0600);
            $released=flock($runner,LOCK_UN);
        };
        return $dispatch($authorized);
    }finally{
        // Never wait for another scheduler or run a second unguarded sweep.
        if($released)$yielded=!flock($runner,LOCK_EX|LOCK_NB);
        if(is_resource($slot))fclose($slot);
        fclose($owner);
    }
}

function agent_worker_runner_cycle_v1910(PDO $pdo,string $executor,int $ownerLimit,mixed $runnerLock=null): array
{
    if($executor==='profile'){
        require_once __DIR__.'/includes/profile-agent-handoff-pa3.php';
        require_once __DIR__.'/includes/profile-calls-pa3c.php';
        try{$calls=vp3_profile_call_runner_pa3c($pdo,$ownerLimit);}
        catch(Throwable $e){$calls=['failed'=>1,'reason'=>'call_recovery_unavailable'];agent_runtime_v125_trace('worker.profile_calls.failed',['error_class'=>get_class($e)]);}
        return vp3_profile_handoff_runner_pa3($pdo,$ownerLimit)+['calls'=>$calls,'speech'=>agent_worker_profile_speech_maintenance_v1910($pdo,$ownerLimit),'attention'=>agent_worker_profile_attention_maintenance_v1910($pdo,$ownerLimit),'reply_notifications'=>agent_worker_profile_reply_maintenance_v1($pdo,$ownerLimit),'completed_at'=>gmdate('c')];
    }
    $ready=false;
    $minute=$executor==='minute';
    if($minute){
        // Same queue, locking and permissions as the full Cloud pass. No profile
        // calls, test mode, publishing, retention, or HomeServer work here.
        $ownerLimit=min(3,$ownerLimit);
        $executor='cloud';
    }
    $counts=['owners'=>0,'cloud_completed'=>0,'homeserver_completed'=>0,'no_work'=>0,'failed'=>0];
    if($executor==='all'||$executor==='cloud'){
        // Service due reminders and inbox work before unrelated model and media work
        // can use the entire scheduled invocation. Each uses its own durable claim.
        agent_worker_runner_observe_v1910('followups');
        try{
            require_once __DIR__.'/includes/agent-initiative-followups-v1.php';
            $counts['scheduled_followups']=vp3_initiative_followup_worker_maintenance_v1($pdo,$ownerLimit);
        }catch(Throwable $e){
            if($pdo->inTransaction())throw $e;
            $counts['failed']++;
            agent_runtime_v125_trace('worker.followups.sweep_failed',['error_class'=>get_class($e)]);
        }
        agent_worker_runner_observe_v1910('inbox');
        if(table_exists('agent_connection_gmail_inbox_v1')){
            try{
                require_once __DIR__.'/includes/agent-connection-gmail-inbox-v1.php';
                $counts['gmail_inbox_review']=agent_connection_gmail_inbox_sweep_v1($pdo,$minute?min(2,$ownerLimit):$ownerLimit);
                $counts['failed']+=(int)($counts['gmail_inbox_review']['failed']??0);
            }catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.gmail_inbox.sweep_failed',['error_class'=>get_class($e)]);}
        }
        if($minute || !empty($counts['gmail_inbox_review']['processed'])){
            $counts['inbox_alerts']=vp3_agent_runner_push_tick_v1($pdo,'event');
        }
        agent_worker_runner_observe_v1910('initiative');
        try{
            $service=vp3_initiative_sweep_v1($pdo,$ownerLimit);
            $counts['initiative_service']=$service;
            $counts['failed']+=$service['failed'];
            $ready=agent_brain_schema_ready()&&agent_job_engine_schema_ready_v1900($pdo);
            agent_worker_health_observe_v1($ready,null,null,$service);
            if(!$ready)$counts['failed']++;
        }catch(Throwable $e){$counts['failed']++;agent_worker_health_observe_v1(false);agent_runtime_v125_trace('initiative.sweep_failed',['error_class'=>get_class($e)]);}
        // Optional retention and publishing cannot hold the worker heartbeat.
        if(!$minute){
            agent_worker_runner_observe_v1910('maintenance');
            try{agent_worker_full_maintenance_v1910($pdo,$ownerLimit,$counts);}
            catch(Throwable $e){
                if($pdo->inTransaction())throw $e;
                $counts['failed']++;
                agent_runtime_v125_trace('worker.maintenance_failed',['error_class'=>get_class($e)]);
            }
        }
    }
    agent_worker_runner_observe_v1910('dispatch');
    try {
        $ownerIds=agent_worker_runner_owner_ids_v1910($pdo,$ownerLimit);
    } catch(Throwable $error) {
        $ownerIds=[];
        $counts['failed']++;
        agent_runtime_v125_trace('worker.workflow_queue.read_failed',['error_class'=>get_class($error)]);
    }
    $schedulesReady=false;
    if(($executor==='all'||$executor==='cloud')&&(!$minute||table_exists('agent_cloud_mission_schedules_v1'))){
        try{
            if(!$minute){
                cloud_mission_schema_v1($pdo);
                cloud_mission_schedules_schema_v1($pdo);
            }
            cloud_mission_schedule_background_v1($pdo);
            $scheduled=cloud_mission_schedule_owner_ids_v1($pdo,$ownerLimit);
            // Keep a slot for each lane even when many schedules are due.
            $ownerIds=array_values(array_unique($minute
                ?array_merge(array_slice($ownerIds,0,1),array_slice($scheduled,0,1),$ownerIds,$scheduled)
                :array_merge($scheduled,$ownerIds)));
            $schedulesReady=true;
        }catch(Throwable $e){
            $counts['failed']++;
            agent_runtime_v125_trace('worker.mission_schedules.failed',['error_class'=>get_class($e)]);
        }
    }
    if($minute)$ownerIds=array_slice($ownerIds,0,$ownerLimit);
    foreach($ownerIds as $uid){
        try {
            $user=agent_cognitive_loop_v310_user($uid);
        } catch(Throwable $error) {
            $counts['failed']++;
            agent_runtime_v125_trace('worker.workflow_owner.read_failed',['user_id'=>$uid,'error_class'=>get_class($error)]);
            continue;
        }
        if(!$user)continue;
        $counts['owners']++;
        if($executor==='all'||$executor==='cloud'){
            $yielded=false;
            try{
                $result=agent_worker_runner_dispatch_v2($uid,$runnerLock,
                    static function(?callable $authorized)use($schedulesReady,$pdo,$user):array{
                        if($schedulesReady)cloud_mission_schedule_tick_v1($pdo,$user);
                        return agent_worker_cloud_execute_once_v1910($pdo,$user,25,$authorized);
                    },$yielded);
                if($schedulesReady&&!$yielded&&!in_array($result['reason']??'',['owner_busy','guard_unavailable'],true))
                    cloud_mission_schedule_tick_v1($pdo,$user);
                if(($result['reason']??'')==='completed')$counts['cloud_completed']++;
                elseif(in_array($result['reason']??'',['no_eligible_work','search_deferred','owner_busy'],true)){
                    $reason=$result['reason'];
                    $counts[$reason]=($counts[$reason]??0)+1;
                }
                elseif(($result['reason']??'')==='no_work')$counts['no_work']++;
                elseif(empty($result['ok']))$counts['failed']++;
            }catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.cloud.failed',['user_id'=>$uid,'error_class'=>get_class($e)]);}
            if($yielded){
                $counts['dispatch_yielded']=true;
                if($minute)$counts['completion_alerts']='deferred';
                $counts['completed_at']=gmdate('c');
                return $counts;
            }
        }
        if($executor==='all'||$executor==='homeserver'){
            try{
                $result=agent_job_worker_execute_homeserver_v1910($pdo,$user,25);
                if(in_array((string)($result['reason']??''),['completed','homeserver_approval_pending'],true))$counts['homeserver_completed']++;
                elseif(($result['reason']??'')==='no_work')$counts['no_work']++;
                elseif(empty($result['ok']))$counts['failed']++;
            }catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.homeserver.failed',['user_id'=>$uid,'error_class'=>get_class($e)]);}
        }
    }
    if($minute){
        // Publish completed, verified autonomous results in the same pass.
        if($counts['cloud_completed']>0&&$ready){
            try{$counts['published']=vp3_initiative_delivery_sweep_v1($pdo,$ownerLimit);}
            catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.delivery.failed',['error_class'=>get_class($e)]);}
        }
        $counts['completion_alerts']=vp3_agent_runner_push_tick_v1($pdo,'event');
        $counts['completed_at']=gmdate('c');
        return $counts;
    }
    if(($executor==='all'||$executor==='cloud')&&table_exists('agent_product_launches_v1')){
        try{
            require_once __DIR__.'/includes/initiative-product-launch-v1.php';
            $counts['product_launch_updates']=initiative_product_launch_sweep_v1($pdo,$ownerLimit);
        }
        catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.product_launch.sweep_failed',['error_class'=>get_class($e)]);}
    }
    if(($executor==='all'||$executor==='cloud')&&table_exists('agent_promotion_publications_v1')){
        try{
            require_once __DIR__.'/includes/initiative-promotion-outcomes-v1.php';
            $counts['promotion_outcome_updates']=initiative_promotion_outcome_sweep_v1($pdo,$ownerLimit);
        }
        catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.promotion_outcome.sweep_failed',['error_class'=>get_class($e)]);}
    }
    if(($executor==='all'||$executor==='cloud')&&table_exists('agent_connection_email_followups_v1')){
        try{
            require_once __DIR__.'/includes/agent-connection-email-followup-v1.php';
            $counts['email_followups']=agent_connection_email_followup_sweep_v1($pdo,$ownerLimit);
        }
        catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.email_followup.sweep_failed',['error_class'=>get_class($e)]);}
    }
    if(($executor==='all'||$executor==='cloud')&&table_exists('agent_connection_gmail_inbox_v1')){
        try{
            require_once __DIR__.'/includes/agent-connection-gmail-inbox-initial-v1.php';
            $counts['gmail_first_review']=agent_connection_gmail_inbox_initial_sweep_v1($pdo);
        }catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.gmail_initial.sweep_failed',['error_class'=>get_class($e)]);}
        try{
            require_once __DIR__.'/includes/agent-email-running-report-v1.php';
            $counts['gmail_content_report']=agent_email_running_report_sweep_v1($pdo);
        }catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.gmail_report.sweep_failed',['error_class'=>get_class($e)]);}
    }
    if(($executor==='all'||$executor==='cloud')&&table_exists('vp3_desk_email_watch_v1')){
        try {
            require_once __DIR__.'/includes/production-desk-v1.php';
            $counts['production_email_filters']=vp3_desk_email_sweep_v1($pdo,min(3,$ownerLimit));
        } catch(Throwable $e) {
            $counts['failed']++;agent_runtime_v125_trace('worker.production_email_filters.failed',['error_class'=>get_class($e)]);
        }
    }
    if(($executor==='all'||$executor==='cloud')&&table_exists('vp3_phone_agent_enrollments_v1')){
        try{
            require_once __DIR__.'/includes/phone-agent-workspace-worker-v1.php';
            $counts['phone_agent_workspace']=vp3_phone_agent_workspace_sweep_v1($pdo,time(),min(10,max(1,$ownerLimit)));
        }
        catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.phone_agent_workspace.sweep_failed',['error_class'=>get_class($e)]);}
    }
    if(($executor==='all'||$executor==='cloud')&&table_exists('agent_connection_gmail_github_v1')){
        try{
            require_once __DIR__.'/includes/agent-connection-gmail-github-v1.php';
            $counts['gmail_github_review']=agent_connection_gmail_github_sweep_v1($pdo,$ownerLimit);
        }
        catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.gmail_github.sweep_failed',['error_class'=>get_class($e)]);}
    }
    if($executor==='all'||$executor==='cloud'){
        try{
            if(table_exists('agent_connection_youtube_results_v1')){
                require_once __DIR__.'/includes/agent-connection-youtube-chat-v1.php';
                $counts['youtube_expired_results']=agent_connection_youtube_results_cleanup_v1($pdo);
            }
            if(table_exists('agent_connection_youtube_usage_v1')){
                require_once __DIR__.'/includes/agent-connection-youtube-quota-v1.php';
                $counts['youtube_expired_usage']=agent_connection_youtube_quota_cleanup_v1($pdo);
            }
            require_once __DIR__.'/includes/agent-connection-youtube-playback-v1.php';
            $counts['youtube_saved_playlist_maintenance']=vp3_youtube_playlists_maintain_v1($pdo);
        }
        catch(Throwable $e){$counts['failed']++;agent_runtime_v125_trace('worker.youtube.retention_failed',['error_class'=>get_class($e)]);}
    }
    if($executor==='cloud'||$executor==='all')$counts['completion_alerts']=vp3_agent_runner_push_tick_v1($pdo,'event');
    $counts['completed_at']=gmdate('c');
    return $counts;
}

// Notification delivery has its own lock and schema. A busy or uninitialized
// Agent job engine must not skip the independent notification deadline.
function vp3_agent_runner_push_tick_v1(?PDO $pdo,string $executor):?string
{
    if(!$pdo||!in_array($executor,['cloud','all','minute','event'],true))return null;
    try{
        if(!table_exists('vp3_phone_push_delivery_config_v1'))return null;
        require_once __DIR__.'/includes/phone-push-cloud-v1.php';
        if($executor==='event')return vp3_cloud_alert_drain_v2($pdo);
        if($executor==='minute'){
            return vp3_cloud_alert_run_v1($pdo,time(),null,$executor);
        }
        return vp3_cloud_push_backup_v1($pdo,time());
    }catch(Throwable $error){
        agent_runtime_v125_trace('worker.notification_backup.failed',['error_class'=>get_class($error)]);
        return 'unavailable';
    }
}

// The optional second cron reuses the same bounded pass and lock. Loading
// the definitions alone must never start a default all-executor sweep.
if(defined('VP3_CLOUD_RUNNER_DEFINITIONS_ONLY'))return;

$executor=strtolower(agent_worker_runner_option_v1910($argv,'executor','all'));
if(!in_array($executor,['all','cloud','homeserver','profile','minute'],true)){
    fwrite(STDERR,"Invalid --executor. Use all, cloud, homeserver, profile, or minute.\n");
    exit(2);
}
$loop=in_array('--loop',$argv,true);
if($loop&&$executor==='minute'){
    $vp3MinuteStep('invalid_loop');
    fwrite(STDERR,"The minute worker is single pass. Remove --loop.\n");
    exit(2);
}
$sleep=max(1,min(60,(int)agent_worker_runner_option_v1910($argv,'sleep',$executor==='profile'?'1':'5')));
$ownerLimit=max(1,min(250,(int)agent_worker_runner_option_v1910($argv,'max-owners','50')));
if($executor==='minute')$vp3MinuteStep('database');
$pdo=db();
$started=$executor==='minute'?$vp3MinuteStart:microtime(true);
if($executor==='minute')$vp3MinuteStep('delivery');
$pushCheck=vp3_agent_runner_push_tick_v1($pdo,$executor);
if($executor==='minute')$vp3MinuteStep('lock');
$lock=agent_worker_runner_lock_v1910($executor);
if(!$lock){
    agent_worker_runner_observe_v1910('busy','busy');
    if($executor==='minute'){$vp3MinuteStep('result');vp3_minute_observe_v1('busy',$started);}
    fwrite(STDOUT,json_encode(['ok'=>true,'reason'=>'runner_already_active','build'=>VP3_AGENT_WORKER_RUNNER_V1910]).PHP_EOL);exit(0);}

if(!$pdo||!agent_job_engine_schema_ready_v1900($pdo)){
    agent_worker_runner_observe_v1910('bootstrap','unavailable');
    if($executor==='minute'){$vp3MinuteStep('result');vp3_minute_observe_v1('failed',$started);}
    if(in_array($executor,['cloud','all','minute'],true))agent_worker_health_observe_v1(false);
    if($pdo instanceof PDO){
        try{vp3_initiative_sweep_v1($pdo,$ownerLimit);}
        catch(Throwable $e){agent_runtime_v125_trace('live_context.cleanup_unavailable',['error_class'=>get_class($e)]);}
    }
    flock($lock,LOCK_UN);fclose($lock);
    fwrite(STDERR,"Phase 19.0 durable job schema is not ready.\n");
    exit(3);
}

if($executor==='minute')$vp3MinuteStep('sweep');
do{
    try{$cycle=agent_worker_runner_cycle_v1910($pdo,$executor,$ownerLimit,$lock);}
    catch(Throwable $e){
        if($executor==='minute'){$vp3MinuteStep('result');vp3_minute_observe_v1('failed',$started);}
        throw $e;
    }
    if($executor==='minute'){
        $limited=$cycle['failed']>0 || !empty($cycle['dispatch_yielded']) || array_intersect([$pushCheck,$cycle['inbox_alerts'],$cycle['completion_alerts']],['unavailable','transport_unavailable']);
        $vp3MinuteStep('result');
        vp3_minute_observe_v1($limited?'limited':'completed',$started);
    }
    agent_worker_runner_observe_v1910('complete',$cycle['failed']>0||($executor==='minute'&&$limited)?'partial':'');
    if($pushCheck!==null)$cycle['notification_backup']=$pushCheck;
    fwrite(STDOUT,json_encode(['ok'=>true,'executor'=>$executor,'cycle'=>$cycle,'build'=>VP3_AGENT_WORKER_RUNNER_V1910],JSON_UNESCAPED_SLASHES).PHP_EOL);
    // Never keep the shared runner lock during a Chat handoff. Chat work
    // rechecks its own lock, durable claims and permissions independently.
    flock($lock,LOCK_UN);fclose($lock);
    if(in_array($executor,['all','cloud','minute'],true)){
        try{
            require_once __DIR__.'/includes/agent-initiative-runtime-v1.php';
            require_once __DIR__.'/includes/agent-initiative-wake-v1.php';
            vp3_initiative_wake_drain_v1($pdo);
        }catch(Throwable $error){
            agent_runtime_v125_trace('initiative.wake_failed',['error_class'=>get_class($error)]);
        }
    }
    if($loop){
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::finish();
        // Reacquire the runner lock before the next shared sweep.
        do{sleep($sleep);$lock=agent_worker_runner_lock_v1910($executor);}while(!$lock);
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::begin();
        $pushCheck=vp3_agent_runner_push_tick_v1($pdo,$executor);
    }
}while($loop);
