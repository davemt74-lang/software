<?php
declare(strict_types=1);

/** Binary reads retain all account/resource gates but do not trigger unrelated maintenance. */
function request_performance_media_read(): bool
{
    return in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)
        && in_array(basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')), [
            'media.php','stem-media-v34.php','artist-track-audio.php','artist-music-image.php',
        ], true);
}

/** History reads must not run unrelated queues or reconciliation before returning saved messages. */
function request_performance_chat_history_read(): bool
{
    static $read = null;
    if ($read !== null) return $read;
    $read = false;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return false;
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (!in_array($script, [STONEFELLOW_ROOT.'/api/chat.php', STONEFELLOW_ROOT.'/api/chat-v236.php'], true)) return false;
    // Match the controllers' JSON/form action parsing. This affects optional
    // maintenance only; authentication, subscription and permission gates still run.
    $raw = (string)file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) return false;
    $input = json_decode($raw, true);
    if (!is_array($input)) $input = $_POST;
    return $read = in_array($input['action'] ?? 'send', ['list','load','messages_after','history_findings'], true);
}

function request_performance_interactive_agent_request(): bool
{
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    // Voice issues and consumes one-use tickets in a writable session.
    // Keep that short write. Never run unrelated maintenance before it.
    if ($script === STONEFELLOW_ROOT.'/api/agent-voice-v117.php') {
        return in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','POST'], true);
    }
    return match ($_SERVER['REQUEST_METHOD'] ?? '') {
        'POST' => in_array($script, [STONEFELLOW_ROOT.'/api/chat.php', STONEFELLOW_ROOT.'/api/chat-v236.php', STONEFELLOW_ROOT.'/api/chat-email-v1.php', STONEFELLOW_ROOT.'/api/chat-image-studio-v1.php'], true),
        'GET' => in_array($script, [STONEFELLOW_ROOT.'/chat.php', STONEFELLOW_ROOT.'/api/agent-chat-read-v1.php', STONEFELLOW_ROOT.'/api/agent-top-of-mind-v1.php', STONEFELLOW_ROOT.'/api/agent-activity-hub-v1.php'], true),
        default => false,
    };
}

final class Vp3ChatSessionExceptionV8 extends RuntimeException {}

/**
 * Some tools issue a one-use grant after routing. Commit the last mutation,
 * let other requests proceed during inference, and reacquire the live session
 * before interpreting the result. Never write a stale copy back after logout.
 */
function request_performance_chat_route_v8(PDO $pdo,callable $infer):array
{
    if($pdo->inTransaction())throw new Vp3ChatSessionExceptionV8('Chat routing cannot run inside a transaction.',503);
    $resume=session_status()===PHP_SESSION_ACTIVE;
    $identity=static fn()=>[$_SESSION['user_id']??null,$_SESSION['auth_password_fingerprint']??null,$_SESSION['csrf_token']??null,$_SESSION['vp3_web_login']??null];
    if($resume){
        $before=$identity();
        $id=session_id();
        if(headers_sent()||!session_write_close())throw new Vp3ChatSessionExceptionV8('Chat session unavailable.',503);
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('released');
    }
    $start=hrtime(true);
    try{return $infer();}
    finally{
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('provider.routing',$start);
        if($resume){
            $_SESSION=[];
            $recheck=hrtime(true);
            $opened=session_start(['use_cookies'=>false,'use_trans_sid'=>false,'use_strict_mode'=>true,'cache_limiter'=>'']);
            if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::duration('session.routing',$recheck);
            if(!$opened||session_id()!==$id||$identity()!==$before){
                if($opened)session_abort();
                $_SESSION=[];
                if(function_exists('reset_current_user_cache'))reset_current_user_cache();
                throw new Vp3ChatSessionExceptionV8('Chat session changed. Refresh before trying again.',$opened?403:503);
            }
        }
    }
}

/** Saved Phone tabs must not wait on unrelated request-driven queues. */
function request_performance_phone_state_read(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
        && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === STONEFELLOW_ROOT.'/api/phone-workspace-v1.php'
        && ($_GET['action'] ?? 'state') === 'state';
}

/** Appointment delivery can wait on mail transport. Run request-driven maintenance only on its own surfaces. */
function request_performance_appointment_housekeeping(): bool
{
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($script === STONEFELLOW_ROOT.'/api/agent-workflow-runs-v1400.php') {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    }
    return in_array($script, [
        STONEFELLOW_ROOT.'/appointment-lifecycle.php', STONEFELLOW_ROOT.'/public-booking.php',
        STONEFELLOW_ROOT.'/team-book.php', STONEFELLOW_ROOT.'/calendar.php',
        STONEFELLOW_ROOT.'/calendar-event.php', STONEFELLOW_ROOT.'/agent-workflows.php',
    ], true);
}

/**
 * The listed operations use session data for identity only. The controller
 * still verifies the binding, permissions, CSRF and live conversation scope.
 * Never detach uploads, login, session settings or generic mutations.
 */
function request_performance_snapshot_v1(): bool
{
    $script=realpath((string)($_SERVER['SCRIPT_FILENAME']??''));
    if(!$script||!str_starts_with($script,STONEFELLOW_ROOT.'/'))return false;
    $route=substr($script,strlen(STONEFELLOW_ROOT)+1);
    $method=$_SERVER['REQUEST_METHOD']??'';
    // This dedicated controller reads identity and CSRF only. Even POSTs
    // (including automatic Operator claims) persist their state in the DB.
    // Do not dispatch unrelated request housekeeping on a Phone poll.
    if(in_array($route,['api/phone-workspace-v1.php','api/agent-eyes.php'],true))return in_array($method,['GET','POST'],true);
    // These dedicated endpoints keep durable state outside the PHP session.
    // Authentication, current scope and CSRF checks still run in the controller.
    if($route==='api/browser-return-v1.php')return $method==='GET' && !empty($_SESSION['user_id']);
    if($route==='api/browser-usage-v1.php')return in_array($method,['GET','POST'],true);
    if($route==='api/ddd-tests-v10.php'&&$method==='POST')
        return in_array($_POST['action']??null,['status','start','cancel'],true);
    if($method==='GET'&&$route==='admin/index.php')return empty($_SESSION['flash']);
    if(request_performance_media_read() && !str_contains($route,'/'))return true;
    if($method==='GET'){
        $action=$_GET['action']??'';
        return match($route){
            // The initial application reads use the authenticated session only
            // for identity. Close it before account lookup and maintenance,
            // including controllers that already close it after bootstrap.
            'api/artist-listening.php','api/artist-listening-v172.php'=>in_array($action,['','bootstrap','recording','session'],true),
            'api/coding-canvas-artwork-v1.php'=>true,
            'api/chat-settings-v237.php','api/studio-voice-profile.php'=>in_array($action,['','state'],true),
            'api/participant-updates-v1.php'=>$action==='settings',
            'api/agent-screen-sessions-v1.php'=>in_array($action,['list','initiative_status'],true),
            'api/tv-watching-v1.php'=>$action==='status',
            'api/agent-discovery-v1.php','api/music-session-v1.php'=>$action==='read',
            'api/ui-permissions-v187.php','api/user-agent-system-v236.php','api/phone-cloud-v100.php',
            'api/knowledge-scopes-v162.php','api/chat-onboarding-v241.php','api/specialist-management-v1.php',
            'api/coding-canvas-settings-v1.php','api/initiative-canvas-settings-v1.php'=>$action==='',
            'chat.php','upgrade.php','admin/process-debug-v1.php','api/agent-top-of-mind-v1.php',
            'api/agent-chat-read-v1.php','api/initiative-research-status-v1.php',
            'api/agent-activity-hub-v1.php','api/agent-coordination-rules-v1.php',
            'api/homeserver-status.php','api/homeserver-health-r7.php'=>true,
            'api/agent-page-engagement-v1.php'=>in_array($action,['','state'],true),
            'api/profile-calls-pa3c.php','api/profile-speech-pa4a.php'=>$action==='owner_state',
            'api/chat-notifications-brain-v240.php'=>in_array($action,['attention','profile_attention_state','history'],true),
            'api/reward-tray-v110.php'=>in_array($action,['','state'],true),
            'api/artist-recordings-v198.php'=>$action==='library',
            'api/cognitive-presentation-v510.php'=>in_array($action,['','state','initiative_diagnostics'],true),
            'api/team-chat-v109.php','api/team-chat-v320.php'=>in_array($action,['','poll'],true),
            'api/studio-participants.php'=>in_array($action,['','profiles','context'],true),
            default=>false,
        };
    }
    if($method!=='POST')return false;
    // The departing document uses a multipart beacon. Only the explicit
    // departure shape may take this path. Never detach generic form uploads.
    if($route==='api/agent-activity-v94.php'&&($_POST['action']??null)==='heartbeat'
        &&($_POST['reason']??null)==='pagehide'&&($_POST['state']??null)==='idle'
        &&empty($_FILES)&&is_string($_POST['context']??null)&&strlen($_POST['context'])<=65536
        &&is_string($_POST['working_attention_binding']??null)&&$_POST['working_attention_binding']!==''
        &&is_string($_POST['csrf_token']??null)&&$_POST['csrf_token']!=='')return true;
    $reads=match($route){
        // Receipt and activity updates persist in SQL. Authenticate and recheck the
        // live session, then keep all DB work and maintenance outside its lock.
        'api/player-library-v76.php'=>['recent_history'],
        'api/phone-location-v1.php'=>empty($_GET)?['camera_status','chat_status']:[],
        'api/chat-settings-v237.php','api/studio-voice-profile.php'=>['state'],
        'api/tv-watching-v1.php'=>['status'],
        'api/participant-updates-v1.php'=>['settings'],
        'api/agent-discovery-v1.php','api/music-session-v1.php'=>['read'],
        'api/agent-screen-sessions-v1.php'=>['list','initiative_status'],
        'api/agent-chat-read-v1.php'=>['acknowledge'],
        'api/cognitive-presentation-v510.php'=>['initiative_tick','voice_candidates','voice_claim','voice_finish',
            'interaction','digest_ack','voice_delivered','voice_suppressed'],
        'api/agent-activity-v94.php'=>['heartbeat','snapshot','voice_health'],
        'api/agent-proactive-v93.php'=>['list','tasks'],
        'api/agent-page-engagement-v1.php'=>['pulse'],
        'api/agent-phone-shell-v1.php'=>['activity','phone_context'],
        'api/chat-v236.php'=>['activity','list','messages_after','history_findings'],
        'api/chat-notifications-brain-v240.php'=>['doorbell_list','profile_attention_state','state','doorbell_presence'],
        // These actions only write database state. The controllers still check
        // CSRF, page ownership and grants. Never include arm, cancel or settings.
        'api/phone-test-mode-v1.php'=>['tab'],
        'api/agent-reminders-v1.php'=>['claim','ack'],
        'api/main-feed-push-v1.php'=>['status','test','enable','disable','restore','preview',
            'phone_enable','phone_disable','phone_test',
            'displayed','not_displayed','test_opened','opened','confirm_installation'],
        'api/agent-development-chat-v1.php','api/gmail-inbox-initial-v1.php'=>['status'],
        'api/coding-canvas-v1.php'=>['list','resume'],
        // These requests consume identity and CSRF only. The current task,
        // occurrence and idempotency receipt are verified under the SQL lock.
        'api/agent-task-controls-v1.php'=>['replacement_pending','attention_execute'],
        'api/chat-email-v1.php'=>['specialist_status'],
        default=>[],
    };
    if(!$reads)return false;
    $raw=(string)file_get_contents('php://input',false,null,0,65537);
    if(strlen($raw)>65536)return false;
    $payload=json_decode($raw,true);
    return is_array($payload)&&in_array($payload['action']??null,$reads,true);
}

/**
 * Only for the allowlisted API reads above. The account lookup can block on
 * storage. Let other requests run during that lookup, then verify the live
 * session before making the lookup result available to any controller.
 */
function request_performance_account_snapshot_v1(): bool
{
    $script=(string)realpath((string)($_SERVER['SCRIPT_FILENAME']??''));
    $document=$script===STONEFELLOW_ROOT.'/chat.php'||request_performance_media_read();
    if((!$document && !str_starts_with($script,STONEFELLOW_ROOT.'/api/'))
        || empty($_SESSION['user_id']) || empty($_SESSION['auth_password_fingerprint'])
        || empty($_SESSION['csrf_token']) || headers_sent())return false;
    $binding=static fn()=>[$_SESSION['user_id']??null,$_SESSION['auth_password_fingerprint']??null,$_SESSION['csrf_token']??null,$_SESSION['vp3_web_login']??null];
    $before=$binding();
    $id=session_id();
    $stop=static function(int $status): void {
        if(session_status()===PHP_SESSION_ACTIVE)session_abort();
        reset_current_user_cache();
        $_SESSION=[];
        if(class_exists('Vp3CloudProcessV1',false)){
            Vp3CloudProcessV1::issue($status===503?'account_unavailable':'session_changed');
            Vp3CloudProcessV1::decision('auth',$status===503?'retry':'changed');
        }
        if($status===503&&function_exists('vp3_web_unavailable_v1'))vp3_web_unavailable_v1();
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        if($status===503)header('Retry-After: 3');
        echo json_encode(['ok'=>false,'error'=>$status===503?'Account check temporarily unavailable.':'Session changed.']);
        exit;
    };
    if(!session_write_close())$stop(503);
    if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('released');
    // current_user checks durable authorization while we hold no session lock.
    $user=current_user();
    if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('account_read');
    if(!empty($GLOBALS['vp3_auth_unavailable']))$stop(503);
    $revoked=!$user && !isset($_SESSION['user_id']);
    // Never put snapshot data back. In particular, a concurrent logout,
    // password change or account switch must win, without setting a cookie.
    $_SESSION=[];
    if(!session_start(['use_cookies'=>false,'use_strict_mode'=>true,'cache_limiter'=>'']))$stop(503);
    if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('session_rechecked');
    if(session_id()!==$id)$stop(403);
    $after=$binding();
    if($after!==$before){
        // A concurrent first document can attach a profile to a legacy
        // session. Discard the stale lookup. No controller has executed yet.
        // Re-read the account once only for allowlisted history lookups.
        if($user && $before[3]===null && is_string($after[3]) && preg_match('/^[a-f0-9]{32}$/D',$after[3])
            && array_slice($before,0,3)===array_slice($after,0,3)){
            header('X-VP3-Session-Transition: enrolled');
            $history=request_performance_chat_history_read();
            if($script===STONEFELLOW_ROOT.'/api/player-library-v76.php' && ($_SERVER['REQUEST_METHOD']??'')==='POST'){
                $payload=json_decode((string)file_get_contents('php://input',false,null,0,65537),true);
                $history=($payload['action']??null)==='recent_history';
            }
            if($history){
                reset_current_user_cache();
                // The new snapshot starts with a nonempty binding, so a second
                // change (including logout) fails closed without another retry.
                return request_performance_account_snapshot_v1();
            }
        }
        $stop(403);
    }
    if($revoked){
        unset($_SESSION['user_id'],$_SESSION['auth_password_fingerprint'],$_SESSION['vp3_web_login'],$_SESSION['vp3_web_checked']);
        if(!session_write_close())$stop(503);
    }else{
        if(!$user)$stop(503);
        session_abort();
    }
    return true;
}

/**
 * Coalesce overlapping open-Chat passes (e.g. a reload while PHP is still
 * finishing the previous request). Separate scope for each owner, Agent and
 * conversation. The scheduled worker and saved-message delivery use their own
 * durable claims. This local optimization cannot replace those claims.
 * Return a held resource, false for contention, null for unsupported storage.
 */
function request_performance_tick_guard_v1(int $owner,int $agent,int $conversation,bool $privateOnly)
{
    if(!function_exists('agent_runtime_v125_root')||$owner<1||$conversation<1)return null;
    $root=agent_runtime_v125_root();
    $dir=$root.'/chat-passes';
    if(is_link($root)||is_link($dir)||is_link(dirname($root)))return null;
    if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return null;
    $key=hash('sha256',implode('|',[$owner,$agent,$conversation,(int)$privateOnly]));
    $file=$dir.'/'.$key.'.lock';
    if(is_link($file))return null;
    $lock=@fopen($file,'c');
    if(!$lock)return null;
    if(@flock($lock,LOCK_EX|LOCK_NB,$busy))return $lock;
    fclose($lock);
    return $busy?false:null;
}

/** A polling transaction may yield to an interactive edit. Keep the canonical
 * owner lock order and restore the exact connection setting, even on a throw. */
function request_performance_poll_transaction_v1(PDO $pdo,callable $work):mixed
{
    if($pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return $work();
    $previous=(int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
    if($previous<=1)return $work();
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
    try{return $work();}
    finally{$pdo->exec('SET SESSION innodb_lock_wait_timeout='.$previous);}
}

/**
 * Preserve the owner-before-observation lock order, but never wait behind a
 * long assessment on an interactive poll. Older servers use the enclosing
 * one-second limit. Leave an existing caller's transaction policy alone.
 */
function request_performance_poll_owner_v1(PDO $pdo,int $owner,bool $canYield,bool $heartbeat=false):bool
{
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $clause=$driver==='sqlite'?'':' FOR UPDATE';
    if($canYield&&$driver==='mysql'){
        $server=(string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $maria=stripos($server,'MariaDB')!==false;
        if($maria&&str_starts_with($server,'5.5.5-'))$server=substr($server,6);
        if(preg_match('/^[0-9]+[.][0-9]+[.][0-9]+/',$server,$v)&&version_compare($v[0],$maria?'10.3.0':'8.0.1','>='))$clause.=' NOWAIT';
    }
    $lock=$pdo->prepare('SELECT id FROM users WHERE id=?'.$clause);
    $trace=class_exists('Vp3CloudProcessV1',false);
    if($trace)Vp3CloudProcessV1::stage('owner_lock');
    $acquired=$busy=false;
    $began=hrtime(true);
    try{
        // A short worker commit can collide with the heartbeat's first
        // NOWAIT read. Retry this read only, before any observation write.
        // Never replay a transaction, a deadlock or a real lock timeout.
        $retry=$heartbeat&&str_ends_with($clause,' NOWAIT')&&$pdo->inTransaction();
        for($attempt=0;;$attempt++){
            try{
                $lock->execute([$owner]);
                $acquired=(int)$lock->fetchColumn()===$owner&&$owner>0;
                return $acquired;
            }catch(PDOException $error){
                if(!$retry||!in_array((int)($error->errorInfo[1]??0),[1205,3572],true)||!$pdo->inTransaction())throw $error;
                if($attempt>=2||hrtime(true)-$began>25000000){
                    $busy=true;
                    throw $error;
                }
                usleep($attempt===0?8000:16000);
            }
        }
    }finally{
        if($trace){
            Vp3CloudProcessV1::duration('db.owner_lock',$began);
            if($acquired)Vp3CloudProcessV1::stage('owner_locked');
            if($busy&&method_exists('Vp3CloudProcessV1','ownerOverlap'))Vp3CloudProcessV1::ownerOverlap($owner);
        }
    }
}

function request_performance_poll_busy_v1(Throwable $error):bool
{
    return $error instanceof PDOException&&in_array((int)($error->errorInfo[1]??0),[1205,1213,3572],true);
}

function request_performance_finish_response(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}
