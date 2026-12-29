<?php
declare(strict_types=1);
require_once __DIR__.'/cloud-alert-wake-v1.php';
require_once __DIR__.'/private-alert-policy-r7.php';

require_once __DIR__.'/phone-transactions-v1.php';

require_once __DIR__.'/phone-tracking-v1.php';
require_once __DIR__.'/phone-push-vapid-cache-v1.php';

// Production entry points load protected credential helpers through bootstrap.
// Ordinary phone reads must not load the AI provider stack just for this optional queue.

/** PS5C.4: private, per-device outbox. Installation and transport are explicit.
 * No source text, endpoint, browser secret or VAPID private key is copied here.
 * A source validator is REQUIRED at enqueue, claim, final send and open. It must
 * read the canonical exact-device source under the existing owner/device locks;
 * being an owner's paired phone is not permission to read that owner's Chat.
 */
const VP3_PHONE_PUSH_DELIVERY_LEASE_V1 = 60;
const VP3_PHONE_PUSH_DELIVERY_MAX_ATTEMPTS_V1 = 5;
const VP3_PHONE_PUSH_DELIVERY_WORKER_FRESH_V1 = 180;

function vp3_phone_push_delivery_install_v1(PDO $pdo,string $options=''):void
{
    if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Install notification delivery outside transactions.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    if($mysql&&$options==='')$options=' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_push_delivery_config_v1 (
        id SMALLINT PRIMARY KEY,enabled SMALLINT NOT NULL DEFAULT 0,revision BIGINT NOT NULL DEFAULT 1,
        subject VARCHAR(254) NOT NULL DEFAULT '',updated_epoch BIGINT NOT NULL DEFAULT 0,
        worker_epoch BIGINT NOT NULL DEFAULT 0,worker_runtime VARCHAR(32) NOT NULL DEFAULT '',
        worker_transport_ready SMALLINT NOT NULL DEFAULT 0,worker_code VARCHAR(64) NOT NULL DEFAULT 'never_seen',
        capacity_skipped_count BIGINT NOT NULL DEFAULT 0,last_skipped_epoch BIGINT NOT NULL DEFAULT 0
    )".$options);
    foreach(['capacity_skipped_count','last_skipped_epoch'] as $column){
        if(schema_metadata_column_exists($pdo,'vp3_phone_push_delivery_config_v1',$column))continue;
        try{$pdo->exec('ALTER TABLE vp3_phone_push_delivery_config_v1 ADD COLUMN '.$column.' BIGINT NOT NULL DEFAULT 0');}
        catch(PDOException $e){
            $native=(int)($e->errorInfo[1]??0);
            $duplicate=$native===1060||$native===1&&str_contains(strtolower($e->getMessage()),'duplicate column name:');
            if(!$duplicate||!schema_metadata_column_exists($pdo,'vp3_phone_push_delivery_config_v1',$column))throw $e;
        }
    }
    $insert=$mysql?'INSERT IGNORE':'INSERT OR IGNORE';
    $pdo->exec($insert.' INTO vp3_phone_push_delivery_config_v1(id) VALUES(1)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_push_outbox_v1 (
        event_ref CHAR(32) NOT NULL PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,
        source_type VARCHAR(16) NOT NULL,source_id VARCHAR(96) NOT NULL,source_revision BIGINT NOT NULL,
        source_key CHAR(64) NOT NULL,source_wake_revision BIGINT NOT NULL DEFAULT 0,source_grant_id CHAR(32) NULL,credential_hash CHAR(64) NOT NULL,subscription_revision BIGINT NOT NULL,
        key_id CHAR(64) NOT NULL,payload_hash CHAR(64) NOT NULL,config_revision BIGINT NOT NULL,
        receipt_hash CHAR(64) NOT NULL,state VARCHAR(16) NOT NULL,attempts SMALLINT NOT NULL DEFAULT 0,
        available_epoch BIGINT NOT NULL,expires_epoch BIGINT NOT NULL,created_epoch BIGINT NOT NULL,
        updated_epoch BIGINT NOT NULL,lease_token CHAR(32) NULL,lease_expires_epoch BIGINT NOT NULL DEFAULT 0,
        send_started_epoch BIGINT NOT NULL DEFAULT 0,provider_state VARCHAR(16) NULL,
        provider_http_status SMALLINT NOT NULL DEFAULT 0,provider_accepted_epoch BIGINT NOT NULL DEFAULT 0,
        client_observed_epoch BIGINT NOT NULL DEFAULT 0,opened_epoch BIGINT NOT NULL DEFAULT 0,
        last_code VARCHAR(64) NOT NULL DEFAULT '',
        UNIQUE(owner_user_id,device_id,source_key),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    if(!schema_metadata_column_exists($pdo,'vp3_phone_push_outbox_v1','source_wake_revision')){
        try{$pdo->exec('ALTER TABLE vp3_phone_push_outbox_v1 ADD COLUMN source_wake_revision BIGINT NOT NULL DEFAULT 0');}
        catch(PDOException $e){if(!in_array((int)($e->errorInfo[1]??0),[1,1060],true)||!schema_metadata_column_exists($pdo,'vp3_phone_push_outbox_v1','source_wake_revision'))throw $e;}
    }
    if(!schema_metadata_column_exists($pdo,'vp3_phone_push_outbox_v1','source_grant_id')){
        try{$pdo->exec('ALTER TABLE vp3_phone_push_outbox_v1 ADD COLUMN source_grant_id CHAR(32) NULL');}
        catch(PDOException $e){if(!in_array((int)($e->errorInfo[1]??0),[1,1060],true)||!schema_metadata_column_exists($pdo,'vp3_phone_push_outbox_v1','source_grant_id'))throw $e;}
    }
    foreach ([
        ['vp3_phone_devices_v1','lock_screen_mode',"VARCHAR(10) NOT NULL DEFAULT 'preview'"],
        ['vp3_phone_devices_v1','lock_screen_binding','CHAR(64) NULL'],
        ['vp3_phone_push_outbox_v1','preview_result','VARCHAR(24) NULL'],
    ] as [$table,$column,$definition]) {
        if (schema_metadata_column_exists($pdo,$table,$column)) continue;
        try { $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition"); }
        catch (PDOException $e) { if (!schema_metadata_column_exists($pdo,$table,$column)) throw $e; }
    }
    foreach(['vp3_phone_push_dispatch_v1'=>'state,available_epoch,lease_expires_epoch,expires_epoch',
        'vp3_phone_push_device_events_v1'=>'owner_user_id,device_id,created_epoch'] as $name=>$columns){
        if(!$mysql){$pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON vp3_phone_push_outbox_v1('.$columns.')');continue;}
        $exists=static function()use($pdo,$name):bool{
            $q=$pdo->prepare('SHOW INDEX FROM vp3_phone_push_outbox_v1 WHERE Key_name=?');$q->execute([$name]);
            $found=(bool)$q->fetch();$q->closeCursor();return $found;
        };
        if(!$exists())try{$pdo->exec('CREATE INDEX '.$name.' ON vp3_phone_push_outbox_v1('.$columns.')');}
        catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1061||!$exists())throw $e;}
    }
    vp3_phone_push_vapid_cache_install_v1($pdo,$options);
}

function vp3_phone_push_delivery_ready_v1(PDO $pdo):bool
{
    try{
        $pdo->query('SELECT id,enabled,revision,subject,updated_epoch,worker_epoch,worker_runtime,worker_transport_ready,worker_code,capacity_skipped_count,last_skipped_epoch FROM vp3_phone_push_delivery_config_v1 WHERE 1=0');
        $pdo->query('SELECT event_ref,owner_user_id,device_id,source_type,source_id,source_revision,source_key,source_wake_revision,source_grant_id,credential_hash,subscription_revision,key_id,payload_hash,config_revision,receipt_hash,state,attempts,available_epoch,expires_epoch,created_epoch,updated_epoch,lease_token,lease_expires_epoch,send_started_epoch,provider_state,provider_http_status,provider_accepted_epoch,client_observed_epoch,opened_epoch,last_code FROM vp3_phone_push_outbox_v1 WHERE 1=0');
        return vp3_phone_push_ready_v1($pdo)&&vp3_phone_push_vapid_cache_ready_v1($pdo);
    }catch(PDOException){return false;}
}

function vp3_phone_push_delivery_need_v1(bool $ok,int $code=422):void
{if(!$ok)throw new RuntimeException('Phone notification unavailable.',$code);}

function vp3_phone_push_delivery_config_v1(PDO $pdo,bool $lock=false):?array
{
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_push_delivery_config_v1 WHERE id=1'.($lock?vp3_phone_lock_v1($pdo):''),[]);
    $r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $r?:null;
}

function vp3_phone_push_delivery_subject_v1(mixed $subject):bool
{
    if(!is_string($subject)||strlen($subject)>254||preg_match('/[^\x21-\x7e]/',$subject))return false;
    if(str_starts_with($subject,'mailto:'))return filter_var(substr($subject,7),FILTER_VALIDATE_EMAIL)!==false;
    $p=parse_url($subject);
    return is_array($p)&&($p['scheme']??'')==='https'&&is_string($p['host']??null)&&str_contains($p['host'],'.')
        &&!array_intersect(array_keys($p),['user','pass','port','query','fragment'])
        &&filter_var($p['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)!==false
        &&filter_var($p['host'],FILTER_VALIDATE_IP)===false&&!str_ends_with(strtolower($p['host']),'.localhost');
}

/** Accept the contact people enter in Admin; transport always gets a VAPID URI. */
function vp3_phone_push_delivery_contact_v1(string $contact):?string
{
    $contact=trim($contact);
    if(filter_var($contact,FILTER_VALIDATE_EMAIL)!==false)$contact='mailto:'.$contact;
    return vp3_phone_push_delivery_subject_v1($contact)?$contact:null;
}

/** Admin web PHP need not be the same version as the scheduled transport PHP. */
function vp3_phone_push_delivery_configure_v1(PDO $pdo,array $admin,array $input,int $now,?string $testKey=null):array
{
    if(!function_exists('has_permission')||!has_permission('users.manage',$admin)
        ||function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)
        throw new RuntimeException('An administrator with user-management access must save notification delivery.',403);
    if(!vp3_phone_push_delivery_ready_v1($pdo))
        throw new RuntimeException('Run Database Upgrade before saving connected phone notification delivery.',503);
    if(array_diff(array_keys($input),['enabled','subject','revision'])
        ||!is_bool($input['enabled']??null)||!is_int($input['revision']??null)||!is_string($input['subject']??null))
        throw new RuntimeException('Refresh Admin → Phone and try saving notification delivery again.',422);
    $contact=vp3_phone_push_delivery_contact_v1($input['subject']);
    if($contact===null&&($input['enabled']||trim($input['subject'])!==''))
        throw new RuntimeException('Enter a notification support contact: an email address (admin@example.com) or a public HTTPS URL.',422);
    $input['subject']=$contact??'';
    vp3_phone_transaction_v1($pdo,static function()use($pdo,$input,$now,$testKey):array{
        // Enrollment already locks this row before delivery configuration.
        $push=vp3_phone_push_config_v1($pdo,true);$c=vp3_phone_push_delivery_config_v1($pdo,true);
        if($c===null)throw new RuntimeException('Run Database Upgrade before saving connected phone notification delivery.',503);
        if((int)$c['revision']!==$input['revision']||(int)$c['revision']>=9007199254740990)
            throw new RuntimeException('Notification settings changed in another tab. Review the current settings and save again.',409);
        if($input['enabled']&&!vp3_phone_push_config_valid_v1($push,vp3_phone_push_master_v1($testKey)))
            throw new RuntimeException(empty($push['public_key'])&&empty($push['private_cipher'])
                ?'Enable notification enrollment above to prepare the server keys, then save delivery.'
                :'The saved notification keys cannot be opened. Restore the existing protected VP3 credential key before enabling delivery; preserve existing phone subscriptions.',503);
        if((bool)$c['enabled']===$input['enabled']&&$c['subject']===$input['subject'])return [];
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_delivery_config_v1 SET enabled=?,subject=?,revision=revision+1,updated_epoch=? WHERE id=1',
            [(int)$input['enabled'],$input['subject'],$now]);
        // Re-enabling never revives notifications from an earlier grant/config.
        vp3_phone_push_delivery_cancel_where_v1($pdo,'1=1',[],$now,'configuration_changed');
        return [];
    });
    return vp3_phone_push_delivery_status_v1($pdo,$now,$testKey);
}

/** Called only by the worker after a real runtime/dependency preflight, never by a web poll. */
function vp3_phone_push_delivery_heartbeat_v1(PDO $pdo,int $now,array $health):void
{
    vp3_phone_push_delivery_need_v1(vp3_phone_push_delivery_ready_v1($pdo),503);
    vp3_phone_push_delivery_need_v1(!array_diff(array_keys($health),['runtime','transport_ready','code'])
        &&is_string($health['runtime']??null)&&preg_match('/^[A-Za-z0-9 ._+()-]{1,32}$/D',$health['runtime'])===1
        &&is_bool($health['transport_ready']??null)&&is_string($health['code']??null)
        &&preg_match('/^[a-z0-9_]{1,64}$/D',$health['code'])===1);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_delivery_config_v1 SET worker_epoch=?,worker_runtime=?,worker_transport_ready=?,worker_code=? WHERE id=1 AND worker_epoch<=?',
        [$now,$health['runtime'],(int)$health['transport_ready'],$health['code'],$now]);
}

/** Optional Chat/request delivery may reach capacity without rejecting its source.
 * Record only the aggregate reason, atomically with that source; no private text,
 * source identity or endpoint is logged. Explicit test-button limits still fail.
 */
function vp3_phone_push_delivery_capacity_skipped_v1(PDO $pdo,int $now):void
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Queue-capacity accounting requires the source transaction.');
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_delivery_config_v1 SET capacity_skipped_count=CASE WHEN capacity_skipped_count<9007199254740990 THEN capacity_skipped_count+1 ELSE capacity_skipped_count END,last_skipped_epoch=CASE WHEN last_skipped_epoch<? THEN ? ELSE last_skipped_epoch END WHERE id=1',[$now,$now]);
}

function vp3_phone_push_delivery_status_v1(PDO $pdo,int $now,?string $testKey=null):array
{
    $worker=['state'=>'never_seen','last_observed_epoch'=>0,'runtime'=>'','transport_ready'=>false,'code'=>'never_seen'];
    $counts=['capacity_skipped_count'=>0,'last_skipped_epoch'=>0];
    if(!vp3_phone_push_delivery_ready_v1($pdo))return ['state'=>'upgrade_required','enabled'=>false,'ready'=>false,'revision'=>0,'subject'=>'','worker'=>$worker]+$counts;
    $c=vp3_phone_push_delivery_config_v1($pdo);$push=vp3_phone_push_config_v1($pdo);
    if(!$c)return ['state'=>'upgrade_required','enabled'=>false,'ready'=>false,'revision'=>0,'subject'=>'','worker'=>$worker]+$counts;
    $fresh=(int)$c['worker_epoch']>0&&(int)$c['worker_epoch']<=$now+5&&(int)$c['worker_epoch']>$now-VP3_PHONE_PUSH_DELIVERY_WORKER_FRESH_V1;
    $worker=['state'=>(int)$c['worker_epoch']===0?'never_seen':($fresh?'observed':'stale'),
        'last_observed_epoch'=>(int)$c['worker_epoch'],'runtime'=>(string)$c['worker_runtime'],
        'transport_ready'=>(bool)$c['worker_transport_ready'],'code'=>(string)$c['worker_code']];
    $keys=vp3_phone_push_config_valid_v1($push,vp3_phone_push_master_v1($testKey));
    $state=!(bool)$c['enabled']?'off':(!$keys?'credential_unavailable':
        (!$fresh?'worker_unavailable':(!$worker['transport_ready']?'transport_unavailable':'ready')));
    return ['state'=>$state,'enabled'=>(bool)$c['enabled'],'ready'=>$state==='ready','revision'=>(int)$c['revision'],
        'subject'=>$c['subject'],'worker'=>$worker,'capacity_skipped_count'=>(int)$c['capacity_skipped_count'],'last_skipped_epoch'=>(int)$c['last_skipped_epoch']];
}

/** Safe holder receipt, never a bearer credential or a private source projection. */
function vp3_phone_push_delivery_public_v1(array $e):array
{
    return ['event_ref'=>$e['event_ref'],'device_id'=>$e['device_id'],'subscription_revision'=>(int)$e['subscription_revision'],
        'state'=>in_array($e['state'],['claimed','sending'],true)?'queued':$e['state'],'attempts'=>(int)$e['attempts'],
        'created_epoch'=>(int)$e['created_epoch'],'expires_epoch'=>(int)$e['expires_epoch'],
        'provider_accepted_epoch'=>(int)$e['provider_accepted_epoch'],'client_observed_epoch'=>(int)$e['client_observed_epoch'],
        'opened_epoch'=>(int)$e['opened_epoch'],'retry_at'=>$e['state']==='retry'?(int)$e['available_epoch']:0,'last_code'=>$e['last_code']];
}

function vp3_phone_push_delivery_view_v1(PDO $pdo,array $d,int $now,?string $testKey=null):array
{
    $s=vp3_phone_push_delivery_status_v1($pdo,$now,$testKey);
    $out=['state'=>$s['state'],'enabled'=>$s['enabled'],'ready'=>false,'worker'=>$s['worker'],'last_test'=>null];
    if(function_exists('vp3_phone_notification_history_v1'))$out['history']=vp3_phone_notification_history_v1($pdo,$d,$now,true);
    if(!vp3_phone_push_delivery_ready_v1($pdo))return $out;
    $subscription=vp3_phone_push_row_v1($pdo,$d);$push=vp3_phone_push_config_v1($pdo);
    $valid=$d['device_status']==='approved'&&(int)$d['expires_at']>$now&&$subscription&&$subscription['state']==='registered'
        &&!empty(vp3_phone_notification_preference_v1($pdo,$d)['enabled'])
        &&is_string($subscription['credential_hash'])&&hash_equals($d['token_hash'],$subscription['credential_hash'])
        &&($subscription['expires_epoch']===null||(int)$subscription['expires_epoch']>$now)
        &&$push&&$subscription['key_id']===hash('sha256',$push['public_key']);
    $out['ready']=$s['ready']&&$valid;
    if(!$valid)return $out;
    $q=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_type='test' AND credential_hash=? AND subscription_revision=? AND config_revision=? ORDER BY created_epoch DESC,event_ref DESC LIMIT 1",
        [(int)$d['owner_user_id'],$d['id'],$d['token_hash'],(int)$subscription['revision'],$s['revision']]);
    $e=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if($e)$out['last_test']=vp3_phone_push_delivery_public_v1($e);
    return $out;
}

function vp3_phone_push_delivery_source_v1(array $source,int $now):array
{
    vp3_phone_push_delivery_need_v1(!array_diff(array_keys($source),['type','id','revision','expires_epoch','wake_revision','grant_id'])
        &&(!array_key_exists('wake_revision',$source)||in_array($source['type']??null,['agent_item','agent_request'],true)&&is_int($source['wake_revision'])&&$source['wake_revision']>0&&$source['wake_revision']<=9007199254740990)
        &&(!array_key_exists('grant_id',$source)||in_array($source['type']??null,['test','owner_feed','agent_item','draft_bundle','owner_notice','task_reminder','shared_list'],true)&&is_string($source['grant_id'])&&preg_match('/^[a-f0-9]{32}$/D',$source['grant_id'])===1)
        &&in_array($source['type']??null,['test','owner_feed','approval','owner_notice','private_chat','agent_request','agent_item','draft_bundle','location_visit','owner_location','owner_arrival','owner_trip','owner_trip_dest','owner_trip_here','owner_trip_delay','owner_trip_eta','media_review','mix_review','capture_task','task_reminder','shared_list'],true)
        &&is_string($source['id']??null)&&preg_match('/^[A-Za-z0-9._:-]{1,96}$/D',$source['id'])===1
        &&!vp3_home_alert_kind_r7($source['id'])
        &&is_int($source['revision']??null)&&$source['revision']>0&&$source['revision']<=9007199254740990
        &&is_int($source['expires_epoch']??null)&&$source['expires_epoch']>$now&&$source['expires_epoch']<=$now+86400);
    // Reject malformed owner references before lookup, deduplication or queue
    // admission. Only ordinary Phone app tests may omit the slideout approval.
    if($source['type']==='owner_feed'){
        vp3_phone_push_delivery_need_v1(isset($source['grant_id'])&&$source['revision']===1
            &&preg_match('/^[a-z][a-z0-9_]{0,49}:[A-Za-z0-9._:-]{1,64}$/D',$source['id'])===1);
    }elseif($source['type']==='test'&&isset($source['grant_id'])){
        vp3_phone_push_delivery_need_v1($source['revision']===1&&preg_match('/^[a-f0-9]{32}$/D',$source['id'])===1);
    }
    return ['type'=>$source['type'],'id'=>$source['id'],'revision'=>$source['revision'],'expires_epoch'=>$source['expires_epoch']]
        +(isset($source['wake_revision'])?['wake_revision'=>$source['wake_revision']]:[])
        +(isset($source['grant_id'])?['grant_id'=>$source['grant_id']]:[]);
}

function vp3_phone_push_delivery_event_source_v1(array $e):array
{return ['type'=>$e['source_type'],'id'=>$e['source_id'],'revision'=>(int)$e['source_revision'],'expires_epoch'=>(int)$e['expires_epoch']]
    +((int)($e['source_wake_revision']??0)>0?['wake_revision'=>(int)$e['source_wake_revision']]:[])
    +(!empty($e['source_grant_id'])?['grant_id'=>$e['source_grant_id']]:[]);}

/** Acquires the established account→device→subscription→configuration lock order.
 * A caller must already own a transaction. Returning a reason fails closed.
 */
/** Admission can queue an owner test while other account work runs. Claim,
 * preparation and dispatch always revalidate live account and key revisions. */
function vp3_phone_push_delivery_context_v1(PDO $pdo,int $owner,string $device,int $now,?string $testKey=null,bool $queueOwnerTest=false):array
{
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Notification authority requires a transaction.');
    $account=vp3_phone_authorized_owner_v1($pdo,$owner,!$queueOwnerTest);
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?'.vp3_phone_lock_v1($pdo),[$owner,$device]);
    $d=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    $s=$d?vp3_phone_push_row_v1($pdo,$d,true):null;
    $push=vp3_phone_push_config_v1($pdo,!$queueOwnerTest);$c=vp3_phone_push_delivery_config_v1($pdo,!$queueOwnerTest);
    $key=vp3_phone_push_master_v1($testKey);
    $reason=$account===null?'account_unavailable':(!$d||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now?'device_unavailable':
        (!$s||$s['state']!=='registered'||!is_string($s['credential_hash'])||!hash_equals($d['token_hash'],$s['credential_hash'])
        ||$s['expires_epoch']!==null&&(int)$s['expires_epoch']<=$now?'subscription_unavailable':
        (!$push||!$c||!(bool)$c['enabled']?'delivery_disabled':
        (!vp3_phone_push_delivery_subject_v1($c['subject'])||!vp3_phone_push_config_valid_v1($push,$key)?'credential_unavailable':
        ($s['key_id']!==hash('sha256',$push['public_key'])||!is_string($s['payload_hash'])||!is_string($s['subscription_cipher'])?'subscription_unavailable':'')))));
    // A stale registration must never override a saved Off, even during a repair.
    if($reason===''&&empty(vp3_phone_notification_preference_v1($pdo,$d,true)['enabled']))$reason='permission_changed';
    return ['device'=>$d?:null,'subscription'=>$s,'push'=>$push,'config'=>$c,'key'=>$key,'reason'=>$reason];
}

function vp3_phone_push_delivery_bound_v1(array $e,array $ctx):bool
{
    return $ctx['reason']===''&&hash_equals($e['credential_hash'],$ctx['device']['token_hash'])
        &&(int)$e['subscription_revision']===(int)$ctx['subscription']['revision']
        &&hash_equals($e['key_id'],$ctx['subscription']['key_id'])&&hash_equals($e['payload_hash'],$ctx['subscription']['payload_hash'])
        &&(int)$e['config_revision']===(int)$ctx['config']['revision'];
}

/** Event-only display capability. It cannot authenticate a holder or retrieve a source. */
function vp3_phone_push_delivery_receipt_token_v1(array $e,string $key):string
{
    return vp3_phone_push_b64_v1(hash_hmac('sha256',"vp3-phone-push-display-v1\0".json_encode([
        $e['event_ref'],(int)$e['owner_user_id'],$e['device_id'],$e['credential_hash'],(int)$e['subscription_revision'],
        (int)$e['config_revision'],(int)$e['expires_epoch']],JSON_THROW_ON_ERROR),$key,true));
}

/** Caller supplies the current authorized holder/owner device and a canonical source validator.
 * It may join the source's existing transaction: source and outbox commit together.
 */
function vp3_phone_push_delivery_enqueue_v1(PDO $pdo,array $d,array $source,int $now,callable $sourceCurrent,?string $testKey=null):array
{
    vp3_phone_push_delivery_need_v1(vp3_phone_push_delivery_ready_v1($pdo),503);
    $source=vp3_phone_push_delivery_source_v1($source,$now);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$source,$now,$sourceCurrent,$testKey):array{
        $queueOwnerTest=$source['type']==='test'&&isset($source['grant_id']);
        $ctx=vp3_phone_push_delivery_context_v1($pdo,(int)$d['owner_user_id'],$d['id'],$now,$testKey,$queueOwnerTest);
        vp3_phone_push_delivery_need_v1($ctx['reason']==='',503);
        vp3_phone_push_delivery_need_v1(isset($d['token_hash'])&&hash_equals($ctx['device']['token_hash'],$d['token_hash']),403);
        $identity=[$source['type'],$source['id'],$source['revision']];
        if(isset($source['grant_id']))$identity[]=$source['grant_id'];
        if(isset($source['wake_revision']))$identity[]=$source['wake_revision'];
        $sourceKey=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
        $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_key=?'.vp3_phone_lock_v1($pdo),
            [(int)$d['owner_user_id'],$d['id'],$sourceKey]);
        $old=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if($old){
            vp3_phone_push_delivery_need_v1(hash_equals($old['credential_hash'],$d['token_hash']),409);
            return vp3_phone_push_delivery_public_v1($old);
        }
        vp3_phone_push_delivery_need_v1($sourceCurrent($pdo,$ctx['device'],$source,$now)===true,403);
        if($source['type']==='test'){
            $rows=vp3_phone_sql_v1($pdo,"SELECT device_id,created_epoch FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND source_type='test' AND created_epoch>?",
                [(int)$d['owner_user_id'],$now-3600])->fetchAll(PDO::FETCH_ASSOC);
            $deviceTests=0;$recent=false;
            foreach($rows as $r)if($r['device_id']===$d['id']){$deviceTests++;if((int)$r['created_epoch']>$now-30)$recent=true;}
            vp3_phone_push_delivery_need_v1(!$recent&&$deviceTests<10&&count($rows)<30,429);
        }
        $count=vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND state IN ('queued','retry','claimed','sending') AND expires_epoch>?",
            [(int)$d['owner_user_id'],$d['id'],$now])->fetchColumn();
        vp3_phone_push_delivery_need_v1((int)$count<64,429);
        $e=['event_ref'=>bin2hex(random_bytes(16)),'owner_user_id'=>(int)$d['owner_user_id'],'device_id'=>$d['id'],
            'source_type'=>$source['type'],'source_id'=>$source['id'],'source_revision'=>$source['revision'],'source_key'=>$sourceKey,'source_wake_revision'=>$source['wake_revision']??0,'source_grant_id'=>$source['grant_id']??null,
            'credential_hash'=>$ctx['device']['token_hash'],'subscription_revision'=>(int)$ctx['subscription']['revision'],
            'key_id'=>$ctx['subscription']['key_id'],'payload_hash'=>$ctx['subscription']['payload_hash'],'config_revision'=>(int)$ctx['config']['revision'],
            'state'=>'queued','attempts'=>0,'available_epoch'=>$now,'expires_epoch'=>$source['expires_epoch'],'created_epoch'=>$now,'updated_epoch'=>$now,
            'provider_accepted_epoch'=>0,'client_observed_epoch'=>0,'opened_epoch'=>0,'last_code'=>''];
        $e['receipt_hash']=hash('sha256',vp3_phone_push_delivery_receipt_token_v1($e,$ctx['key']));
        $columns=array_keys($e);
        vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_push_outbox_v1('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')',array_values($e));
        vp3_cloud_alert_wake_v1($pdo);
        return vp3_phone_push_delivery_public_v1($e);
    });
}

/** Internal SQL predicate is never caller input. Preserve an in-flight lease so a
 * late, already-started provider result can be recorded without reviving it.
 */
function vp3_phone_push_delivery_cancel_where_v1(PDO $pdo,string $where,array $params,int $now,string $reason):void
{
    $code=in_array($reason,['permission_changed','configuration_changed','subscription_changed','source_unavailable','delivery_disabled'],true)?$reason:'permission_changed';
    // A device lookup may have opened an older snapshot. After locking the
    // account/device or configuration, take a current read in primary key
    // order. Never replay the caller's subscription or preference changes.
    $active="($where) AND state IN ('queued','retry','claimed','sending')";
    $after='';
    do{
        for($attempt=1;;$attempt++){
            try{
                $q=vp3_phone_sql_v1($pdo,"SELECT event_ref FROM vp3_phone_push_outbox_v1
                    WHERE $active AND event_ref>? ORDER BY event_ref LIMIT 64".vp3_phone_lock_v1($pdo),[...$params,$after]);
                $refs=$q->fetchAll(PDO::FETCH_COLUMN);
                $q->closeCursor();
                if(!$refs)return;
                $keys=implode(',',array_fill(0,count($refs),'?'));
                vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET
                    lease_token=CASE WHEN state='sending' THEN lease_token ELSE NULL END,
                    lease_expires_epoch=CASE WHEN state='sending' THEN lease_expires_epoch ELSE 0 END,
                    state='cancelled',last_code=?,updated_epoch=?
                    WHERE event_ref IN ($keys) AND $active",[$code,$now,...$refs,...$params]);
                break;
            }catch(PDOException $e){
                if($attempt>=3||!$pdo->inTransaction()||$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
                    ||(int)($e->errorInfo[1]??0)!==1020)throw $e;
            }
        }
        $after=end($refs);
    }while(count($refs)===64);
}

function vp3_phone_push_delivery_cancel_device_v1(PDO $pdo,array $d,int $now,string $reason='permission_changed'):void
{
    if(!vp3_phone_push_delivery_ready_v1($pdo))return;
    vp3_phone_push_delivery_cancel_where_v1($pdo,'owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']],$now,$reason);
}

function vp3_phone_push_delivery_event_v1(PDO $pdo,string $ref,bool $lock=false):?array
{
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_push_outbox_v1 WHERE event_ref=?'.($lock?vp3_phone_lock_v1($pdo):''),[$ref]);
    $e=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $e?:null;
}

function vp3_phone_push_delivery_terminal_v1(PDO $pdo,array $e,string $state,string $code,int $now):array
{
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_outbox_v1 SET state=?,last_code=?,lease_token=NULL,lease_expires_epoch=0,updated_epoch=? WHERE event_ref=?',
        [$state,$code,$now,$e['event_ref']]);
    $updated=array_replace($e,['state'=>$state,'last_code'=>$code,'lease_token'=>null,'lease_expires_epoch'=>0,'updated_epoch'=>$now]);
    vp3_phone_push_delivery_observe_source_v1($pdo,$updated);return $updated;
}

function vp3_phone_push_delivery_observe_source_v1(PDO $pdo,array $event):void
{
    if(($event['source_type']??'')==='shared_list'){
        require_once __DIR__.'/agent-task-controls-v1.php';
        vp3_task_ft_observe_push_v4($pdo,$event);return;
    }
    if(($event['source_type']??'')!=='task_reminder')return;
    require_once __DIR__.'/task-reminder-followthrough-v2.php';
    vp3_task_daily_observe_push_v2($pdo,$event);
}

/** A candidate read does not take the outbox lock before the owner lock.
 * Parallel workers compete under current locks; a loser gets no claim.
 */
function vp3_phone_source_preflight_v8(PDO $db,array $event,array $device,int $now,callable $current):?array
{
    try{
        if($current($db,$device,vp3_phone_push_delivery_event_source_v1($event),$now)===true)return null;
    }catch(RuntimeException $error){
        // A missing source is final. An unreadable source is never permission to send.
        // The source read is before dispatch and must not consume a transport attempt.
        if($error instanceof PDOException||in_array($error->getCode(),[429,500,502,503,504],true)){
            if(!$db->inTransaction()&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')throw $error;
            $pass=match($event['last_code']){'source_retry_1'=>2,'source_retry_2','source_retry_3'=>3,default=>1};
            $at=$now+([1=>30,2=>120,3=>300][$pass]);
            if($at>=(int)$event['expires_epoch'])return vp3_phone_push_delivery_terminal_v1($db,$event,'expired','source_timeout',$now);
            $code='source_retry_'.$pass;
            vp3_phone_sql_v1($db,"UPDATE vp3_phone_push_outbox_v1 SET state='retry',available_epoch=?,updated_epoch=?,
                last_code=?,lease_token=NULL,lease_expires_epoch=0 WHERE event_ref=? AND state IN ('queued','retry','claimed')",
                [$at,$now,$code,$event['event_ref']]);
            return vp3_phone_push_delivery_public_v1(array_replace($event,['state'=>'retry','available_epoch'=>$at,'last_code'=>$code]));
        }
        if(!in_array($error->getCode(),[401,403,404,409,410],true))throw $error;
    }
    return vp3_phone_push_delivery_terminal_v1($db,$event,'cancelled','source_unavailable',$now);
}

function vp3_phone_push_delivery_claim_v1(PDO $pdo,int $now,callable $sourceCurrent,?string $testKey=null,?string $onlyEvent=null):?array
{
    vp3_phone_push_delivery_need_v1(!vp3_phone_transaction_active_v1($pdo),409);
    vp3_phone_push_delivery_need_v1(vp3_phone_push_delivery_ready_v1($pdo),503);
    vp3_phone_push_delivery_need_v1($onlyEvent===null||preg_match('/\A[a-f0-9]{32}\z/D',$onlyEvent)===1);
    $q=vp3_phone_sql_v1($pdo,"SELECT event_ref,owner_user_id,device_id FROM vp3_phone_push_outbox_v1
        WHERE ((state IN ('queued','retry') AND (available_epoch<=? OR expires_epoch<=?))
        OR (state IN ('claimed','sending') AND lease_expires_epoch<=?))".($onlyEvent===null?'':' AND event_ref=?').
        ' ORDER BY available_epoch,created_epoch,event_ref LIMIT 1',$onlyEvent===null?[$now,$now,$now]:[$now,$now,$now,$onlyEvent]);
    $hint=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$hint)return null;
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$hint,$now,$sourceCurrent,$testKey):array{
        $ctx=vp3_phone_push_delivery_context_v1($pdo,(int)$hint['owner_user_id'],$hint['device_id'],$now,$testKey);
        $e=vp3_phone_push_delivery_event_v1($pdo,$hint['event_ref'],true);
        if(!$e)return ['state'=>'skipped'];
        if(in_array($e['state'],['claimed','sending'],true)&&(int)$e['lease_expires_epoch']>$now)return ['state'=>'skipped'];
        if(!in_array($e['state'],['queued','retry','claimed','sending'],true))return ['state'=>'skipped'];
        if(!vp3_phone_push_delivery_bound_v1($e,$ctx))return vp3_phone_push_delivery_terminal_v1($pdo,$e,'cancelled','permission_changed',$now);
        // A crash after dispatch may have reached the provider. Never send it again.
        if($e['state']==='sending')return vp3_phone_push_delivery_terminal_v1($pdo,$e,'uncertain','dispatch_outcome_unknown',$now);
        if((int)$e['expires_epoch']<=$now)return vp3_phone_push_delivery_terminal_v1($pdo,$e,'expired','event_expired',$now);
        if((int)$e['client_observed_epoch']>0||(int)$e['opened_epoch']>0)
            return vp3_phone_push_delivery_terminal_v1($pdo,$e,'uncertain','client_observed',$now);
        if((int)$e['attempts']>=VP3_PHONE_PUSH_DELIVERY_MAX_ATTEMPTS_V1)return vp3_phone_push_delivery_terminal_v1($pdo,$e,'failed','attempt_limit',$now);
        if((int)$e['available_epoch']>$now)return ['state'=>'skipped'];
        $hold=vp3_phone_source_preflight_v8($pdo,$e,$ctx['device'],$now,$sourceCurrent);
        if($hold!==null)return $hold;
        $lease=bin2hex(random_bytes(16));$until=$now+VP3_PHONE_PUSH_DELIVERY_LEASE_V1;
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET state='claimed',lease_token=?,lease_expires_epoch=?,updated_epoch=? WHERE event_ref=?",[$lease,$until,$now,$e['event_ref']]);
        return array_replace($e,['state'=>'claimed','lease_token'=>$lease,'lease_expires_epoch'=>$until,'updated_epoch'=>$now]);
    });
}

/** Final fence, immediately before leaving the transaction for transport. */
function vp3_phone_push_delivery_prepare_v1(PDO $pdo,array $claim,int $now,callable $sourceCurrent,?string $testKey=null):?array
{
    vp3_phone_push_delivery_need_v1(!vp3_phone_transaction_active_v1($pdo),409);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$claim,$now,$sourceCurrent,$testKey):array{
        $ctx=vp3_phone_push_delivery_context_v1($pdo,(int)$claim['owner_user_id'],$claim['device_id'],$now,$testKey);
        $e=vp3_phone_push_delivery_event_v1($pdo,$claim['event_ref'],true);
        if(!$e||$e['state']!=='claimed'||!is_string($e['lease_token'])||!is_string($claim['lease_token']??null)
            ||!hash_equals($e['lease_token'],$claim['lease_token'])||(int)$e['lease_expires_epoch']<=$now)return [];
        if(!vp3_phone_push_delivery_bound_v1($e,$ctx)){vp3_phone_push_delivery_terminal_v1($pdo,$e,'cancelled','permission_changed',$now);return [];}
        if((int)$e['expires_epoch']<=$now){vp3_phone_push_delivery_terminal_v1($pdo,$e,'expired','event_expired',$now);return [];}
        if((int)$e['client_observed_epoch']>0||(int)$e['opened_epoch']>0){vp3_phone_push_delivery_terminal_v1($pdo,$e,'uncertain','client_observed',$now);return [];}
        if(vp3_phone_source_preflight_v8($pdo,$e,$ctx['device'],$now,$sourceCurrent)!==null)return [];
        try{
            $saved=json_decode(ai_decrypt_secret_with_key($ctx['subscription']['subscription_cipher'],$ctx['key']),true,16,JSON_THROW_ON_ERROR);
            vp3_phone_push_delivery_need_v1(is_array($saved)&&(int)($saved['owner_user_id']??0)===(int)$e['owner_user_id']
                &&($saved['device_id']??null)===$e['device_id']&&($saved['credential_hash']??null)===$e['credential_hash']
                &&($saved['revision']??null)===(int)$e['subscription_revision']&&($saved['key_id']??null)===$e['key_id']);
            $subscription=vp3_phone_push_parse_v1($saved['subscription']??null,$now);
            vp3_phone_push_delivery_need_v1(hash_equals($e['payload_hash'],hash('sha256',json_encode($subscription,JSON_THROW_ON_ERROR)))
                &&hash_equals($ctx['subscription']['endpoint_hash'],hash('sha256',$subscription['endpoint'])));
            $vapid=json_decode(ai_decrypt_secret_with_key($ctx['push']['private_cipher'],$ctx['key']),true,8,JSON_THROW_ON_ERROR);
            vp3_phone_push_delivery_need_v1(is_array($vapid)&&($vapid['public_key']??null)===$ctx['push']['public_key']
                &&vp3_phone_push_decode_v1($vapid['private_key']??null,32)!==null);
            $vapid['subject']=$ctx['config']['subject'];
            $vapid['config_revision']=(int)$ctx['config']['revision'];
            $token=vp3_phone_push_delivery_receipt_token_v1($e,$ctx['key']);
            vp3_phone_push_delivery_need_v1(hash_equals($e['receipt_hash'],hash('sha256',$token)));
        }catch(Throwable){vp3_phone_push_delivery_terminal_v1($pdo,$e,'failed','credential_unavailable',$now);return [];}
        vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET state='sending',attempts=attempts+1,send_started_epoch=?,lease_expires_epoch=?,updated_epoch=? WHERE event_ref=?",[$now,$now+VP3_PHONE_PUSH_DELIVERY_LEASE_V1,$now,$e['event_ref']]);
        return ['claim'=>array_replace($e,['state'=>'sending','attempts'=>(int)$e['attempts']+1,'send_started_epoch'=>$now]),
            'subscription'=>$subscription,'vapid'=>$vapid,
            'payload'=>json_encode(['v'=>1,'event_ref'=>$e['event_ref'],'receipt_token'=>$token]+(!empty($saved['named_alerts'])?['named_alerts'=>true]:[]),JSON_THROW_ON_ERROR),
            'options'=>['ttl'=>min(3600,(int)$e['expires_epoch']-$now),'topic'=>$e['event_ref'],'urgency'=>'normal']];
    })?:null;
}

/** Transport exceptions or ambiguous replies must never become successful or retryable. */
function vp3_phone_push_delivery_result_v1(mixed $result):array
{
    $fallback=['state'=>'uncertain','code'=>'transport_outcome_unknown','http_status'=>0,'retry_after'=>0,'dispatched'=>true];
    if(!is_array($result)||!in_array($result['state']??null,['accepted','expired','retry','uncertain','failed'],true)
        ||!is_bool($result['dispatched']??null)||!is_int($result['http_status']??null)||!is_int($result['retry_after']??null)
        ||!is_string($result['code']??null)||preg_match('/^[a-z0-9_]{1,64}$/D',$result['code'])!==1)return $fallback;
    $r=['state'=>$result['state'],'code'=>$result['code'],'http_status'=>$result['http_status'],
        'retry_after'=>max(0,min(86400,$result['retry_after'])),'dispatched'=>$result['dispatched']];
    $http=$r['http_status'];
    if($http!==0&&($http<100||$http>599))return $fallback;
    if($r['state']==='accepted'&&(!$r['dispatched']||$http<200||$http>=300))return $fallback;
    if($r['state']==='expired'&&(!in_array($http,[404,410],true)||!$r['dispatched']))return $fallback;
    if($r['state']==='retry'&&$r['dispatched']&&!in_array($http,[429,503],true))return $fallback;
    $redirect=$http>=300&&$http<400&&$r['code']==='provider_redirect_blocked';
    if($r['state']==='failed'&&$r['dispatched']&&!$redirect&&($http<400||$http>=500||$http===408))return $fallback;
    return $r;
}

function vp3_phone_push_delivery_finish_v1(PDO $pdo,array $claim,mixed $result,int $now,?string $testKey=null):?array
{
    vp3_phone_push_delivery_need_v1(!vp3_phone_transaction_active_v1($pdo),409);
    $r=vp3_phone_push_delivery_result_v1($result);
    $record=static function()use($pdo,$claim,$r,$now,$testKey):array{
        $ctx=vp3_phone_push_delivery_context_v1($pdo,(int)$claim['owner_user_id'],$claim['device_id'],$now,$testKey);
        $e=vp3_phone_push_delivery_event_v1($pdo,$claim['event_ref'],true);
        if(!$e)return [];
        if(!in_array($e['state'],['sending','cancelled'],true)||(int)$e['send_started_epoch']===0
            ||!is_string($e['lease_token'])||!is_string($claim['lease_token']??null)||!hash_equals($e['lease_token'],$claim['lease_token']))
            return vp3_phone_push_delivery_public_v1($e);
        $bound=vp3_phone_push_delivery_bound_v1($e,$ctx);
        $state=$r['state'];$code=$r['code'];$available=(int)$e['available_epoch'];
        if($state==='retry'){
            $delays=[30,120,600,1800,3600];
            $available=$now+max($delays[min(4,max(0,(int)$e['attempts']-1))],$r['retry_after']);
            if((int)$e['attempts']>=VP3_PHONE_PUSH_DELIVERY_MAX_ATTEMPTS_V1){$state='failed';$code='attempt_limit';}
            elseif($available>=(int)$e['expires_epoch']){$state='expired';$code='event_expired';}
            if((int)$e['client_observed_epoch']>0||(int)$e['opened_epoch']>0){$state='uncertain';$code='client_observed';}
        }
        if($e['state']==='cancelled'||!$bound){$state='cancelled';$code='permission_changed';}
        if($bound&&$r['state']==='expired'){
            // Exact current subscription only. A late 410 cannot revoke its replacement.
            vp3_phone_push_revoke_v1($pdo,$ctx['device'],$now);
            vp3_phone_push_delivery_cancel_device_v1($pdo,$ctx['device'],$now,'subscription_changed');
            if($e['state']!=='cancelled')$state='expired';
        }
        $accepted=$r['state']==='accepted'&&!(int)$e['provider_accepted_epoch']?$now:(int)$e['provider_accepted_epoch'];
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_outbox_v1 SET state=?,available_epoch=?,last_code=?,provider_state=?,provider_http_status=?,provider_accepted_epoch=?,lease_token=NULL,lease_expires_epoch=0,updated_epoch=? WHERE event_ref=?',
            [$state,$available,$code,$r['state'],$r['http_status'],$accepted,$now,$e['event_ref']]);
        vp3_phone_push_delivery_observe_source_v1($pdo,array_replace($e,['state'=>$state,'last_code'=>$code,'provider_accepted_epoch'=>$accepted]));
        return vp3_phone_push_delivery_public_v1(array_replace($e,['state'=>$state,'available_epoch'=>$available,'last_code'=>$code,'provider_accepted_epoch'=>$accepted]));
    };
    // Retry only local writes. Re-lock the current grant and check the exact
    // sending lease with the same provider response on every attempt.
    for($attempt=1;;$attempt++){
        try{return vp3_phone_transaction_v1($pdo,$record)?:null;}
        catch(PDOException $e){
            if($attempt>=3||vp3_phone_transaction_active_v1($pdo)||$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
                ||!in_array((int)($e->errorInfo[1]??0),[1020,1205,1213],true))throw $e;
            usleep(10000*$attempt);
        }
    }
}

/** The CLI MUST preflight transport readiness before calling. No vendor is loaded
 * here, so installation/web APIs continue to work on the existing PHP minimum.
 * clock is solely for deterministic fixtures; transport receives four arguments.
 */
function vp3_phone_push_delivery_run_v1(PDO $pdo,int $limit,callable $sourceCurrent,callable $transport,int $now,?string $testKey=null,?callable $clock=null,?string $onlyEvent=null):array
{
    vp3_phone_push_delivery_need_v1(!vp3_phone_transaction_active_v1($pdo),409);
    vp3_phone_push_delivery_need_v1($limit>=1&&$limit<=25);
    $start=microtime(true);$clock??=static fn():int=>$now+(int)floor(microtime(true)-$start);
    $out=['processed'=>0,'attempted'=>0,'states'=>[]];
    for($i=0;$i<$limit;$i++){
        $claim=vp3_phone_push_delivery_claim_v1($pdo,$clock(),$sourceCurrent,$testKey,$onlyEvent);
        if($claim===null)break;
        $out['processed']++;
        if($claim['state']!=='claimed'){$out['states'][$claim['state']]=($out['states'][$claim['state']]??0)+1;continue;}
        $send=vp3_phone_push_delivery_prepare_v1($pdo,$claim,$clock(),$sourceCurrent,$testKey);
        if($send===null){$out['states']['fenced']=($out['states']['fenced']??0)+1;continue;}
        if(vp3_phone_transaction_active_v1($pdo))throw new LogicException('Notification transport cannot hold database locks.');
        $out['attempted']++;
        try{$result=$transport($send['subscription'],$send['vapid'],$send['payload'],$send['options']);}
        catch(Throwable){$result=null;}
        $finished=vp3_phone_push_delivery_finish_v1($pdo,$send['claim'],$result,$clock(),$testKey);
        $state=$finished['state']??'unavailable';$out['states'][$state]=($out['states'][$state]??0)+1;
        unset($send);
    }
    return $out;
}

/** Narrow, event-only display outcome. No read or open.
 * A client report is separate from push-service acceptance and from a user tap.
 */
function vp3_phone_receipt_matches_v1(array $event,array $input):bool
{
    if(isset($input['receipt_token']))return hash_equals($event['receipt_hash'],hash('sha256',$input['receipt_token']));
    if(!preg_match('/^[0-9a-f]{64}$/D',$event['receipt_hash']??''))return false;
    $bytes=implode(':',['vp3-receipt-v1',$event['event_ref'],$input['kind'],$input['preview_result'],$input['observed_epoch']]);
    return hash_equals(hash_hmac('sha256',$bytes,hex2bin($event['receipt_hash'])),$input['receipt_proof']);
}

function vp3_phone_push_delivery_receipt_v1(PDO $pdo,array $input,int $now):array
{
    vp3_phone_push_delivery_need_v1(vp3_phone_push_delivery_ready_v1($pdo),503);
    $failure=($input['kind']??null)==='not_displayed';
    $deferred=array_key_exists('receipt_proof',$input);
    $fields=$deferred?['event_ref','kind','preview_result','observed_epoch','receipt_proof']:['event_ref','receipt_token','kind','preview_result'];
    vp3_phone_push_delivery_need_v1(!array_diff(array_keys($input),$fields)
        && ($failure ? in_array($input['preview_result']??null,['display_failed','preview_failed'],true)
            : (!array_key_exists('preview_result',$input)||in_array($input['preview_result'],['activity','background_action','dispatch_action','private','timeout','unavailable','access','no_template','network','invalid'],true)))
        &&is_string($input['event_ref']??null)&&preg_match('/^[a-f0-9]{32}$/D',$input['event_ref'])===1
        &&($deferred?is_string($input['receipt_proof'])&&preg_match('/^[a-f0-9]{64}$/D',$input['receipt_proof'])
            &&isset($input['preview_result'])&&is_int($input['observed_epoch']??null)&&$input['observed_epoch']>0
            :vp3_phone_push_decode_v1($input['receipt_token']??null,32)!==null)
        &&($failure||($input['kind']??null)==='displayed'));
    $hint=vp3_phone_push_delivery_event_v1($pdo,$input['event_ref']);
    vp3_phone_push_delivery_need_v1($hint!==null&&vp3_phone_receipt_matches_v1($hint,$input),404);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$hint,$input,$now,$failure):array{
        // Receipts do not need decryption/master-key access; current durable grants suffice.
        $account=vp3_phone_authorized_owner_v1($pdo,(int)$hint['owner_user_id'],true);
        $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?'.vp3_phone_lock_v1($pdo),[(int)$hint['owner_user_id'],$hint['device_id']]);
        $d=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();$s=$d?vp3_phone_push_row_v1($pdo,$d,true):null;
        $p=vp3_phone_push_config_v1($pdo,true);$c=vp3_phone_push_delivery_config_v1($pdo,true);
        $e=vp3_phone_push_delivery_event_v1($pdo,$hint['event_ref'],true);
        vp3_phone_push_delivery_need_v1($account!==null&&$d&&$s&&$p&&$c&&$e&&$d['device_status']==='approved'
            &&(int)$d['expires_at']>$now&&$s['state']==='registered'&&$s['credential_hash']===$d['token_hash']
            &&($s['expires_epoch']===null||(int)$s['expires_epoch']>$now)&&(int)$c['enabled']===1
            &&(int)$e['config_revision']===(int)$c['revision']&&$e['credential_hash']===$d['token_hash']
            &&(int)$e['subscription_revision']===(int)$s['revision']&&$e['key_id']===$s['key_id']&&$e['key_id']===hash('sha256',$p['public_key'])
            &&$e['payload_hash']===$s['payload_hash']&&(int)$e['expires_epoch']>$now&&(int)$e['send_started_epoch']>0
            &&in_array($e['state'],['claimed','sending','accepted','uncertain','retry','failed'],true)
            &&vp3_phone_receipt_matches_v1($e,$input)&&!empty(vp3_phone_notification_preference_v1($pdo,$d,true)['enabled']),404);
        // Keep the first successful outcome. A failure must never stop a safe server
        // retry, mark a message read or overwrite a successful display or tap.
        if((int)$e['client_observed_epoch']>0)return ['ok'=>true];
        if($failure){
            if(!(int)$e['opened_epoch'] && array_key_exists('preview_result',$e))
                vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_outbox_v1 SET preview_result=? WHERE event_ref=?',[$input['preview_result'],$e['event_ref']]);
            return ['ok'=>true];
        }
        // Device clocks can drift. Bound the original display to the actual dispatch window.
        $observed=min($now,max((int)$e['send_started_epoch'],$input['observed_epoch']??$now));
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_outbox_v1 SET client_observed_epoch=?,updated_epoch=? WHERE event_ref=?',[$observed,$now,$e['event_ref']]);
        if(array_key_exists('preview_result',$e))
            vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_outbox_v1 SET preview_result=? WHERE event_ref=?',[$input['preview_result']??null,$e['event_ref']]);
        $e['client_observed_epoch']=$observed;vp3_phone_push_delivery_observe_source_v1($pdo,$e);
        if(in_array($e['state'],['claimed','retry'],true))vp3_phone_push_delivery_terminal_v1($pdo,$e,'uncertain','client_observed',$now);
        return ['ok'=>true];
    });
}

/** Called with a holder transaction. A preview and a tap require the same receipt binding. */
function vp3_phone_push_delivery_bound_event_v1(PDO $pdo,array $d,string $eventRef,int $now,?string $testKey=null,bool $opening=false):array
{
    $ctx=vp3_phone_push_delivery_context_v1($pdo,(int)$d['owner_user_id'],$d['id'],$now,$testKey);
    $e=vp3_phone_push_delivery_event_v1($pdo,$eventRef,true);
    vp3_phone_push_delivery_need_v1($e!==null&&(int)$e['owner_user_id']===(int)$d['owner_user_id']&&$e['device_id']===$d['id']
        &&vp3_phone_push_delivery_bound_v1($e,$ctx)&&isset($d['token_hash'])&&hash_equals($d['token_hash'],$ctx['device']['token_hash'])
        &&((int)$e['expires_epoch']>$now || ($opening && in_array($e['source_type'],['agent_item','draft_bundle','owner_notice'],true) && (int)$e['expires_epoch']>$now-30*86400))
        &&(int)$e['send_started_epoch']>0
        &&in_array($e['state'],['claimed','sending','accepted','uncertain','retry','failed'],true),404);
    return [$e,$ctx['device']];
}

/** The API authenticates the holder first. Recheck the supplied credential and
 * current source, then record the tap; the caller maps source to a fixed UI tab.
 */
function vp3_phone_push_delivery_resolve_v1(PDO $pdo,array $d,string $eventRef,int $now,callable $sourceCurrent,?string $testKey=null):array
{
    vp3_phone_push_delivery_need_v1(vp3_phone_push_delivery_ready_v1($pdo),503);
    vp3_phone_push_delivery_need_v1(preg_match('/^[a-f0-9]{32}$/D',$eventRef)===1);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$eventRef,$now,$sourceCurrent,$testKey):array{
        [$e,$current]=vp3_phone_push_delivery_bound_event_v1($pdo,$d,$eventRef,$now,$testKey,true);
        $source=vp3_phone_push_delivery_event_source_v1($e);
        vp3_phone_push_delivery_need_v1($sourceCurrent($pdo,$current,$source,$now)===true,404);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_push_outbox_v1 SET opened_epoch=CASE WHEN opened_epoch=0 THEN ? ELSE opened_epoch END,updated_epoch=? WHERE event_ref=?',[$now,$now,$e['event_ref']]);
        if(in_array($e['state'],['claimed','retry'],true))$e=vp3_phone_push_delivery_terminal_v1($pdo,$e,'uncertain','client_observed',$now);
        if(!(int)$e['opened_epoch'])$e['opened_epoch']=$now;
        vp3_phone_push_delivery_observe_source_v1($pdo,$e);
        return vp3_phone_push_delivery_public_v1($e)+['source'=>$source];
    });
}

/** Bounded housekeeping; active/uncertain dispatches are retained for diagnosis. */
function vp3_phone_push_delivery_prune_v1(PDO $pdo,int $now,int $limit=100):int
{
    vp3_phone_push_delivery_need_v1($limit>=1&&$limit<=500);
    if(schema_metadata_table_exists($pdo,'vp3_alert_targets_v4')){
        $old=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_alert_targets_v4 WHERE created_epoch<? ORDER BY created_epoch LIMIT '.$limit,
            [$now-86400])->fetchAll(PDO::FETCH_ASSOC);
        foreach($old as $r)vp3_phone_sql_v1($pdo,'DELETE FROM vp3_alert_targets_v4 WHERE owner_user_id=? AND channel=? AND destination=? AND grant_ref=? AND kind=? AND source_ref=?',
            [$r['owner_user_id'],$r['channel'],$r['destination'],$r['grant_ref'],$r['kind'],$r['source_ref']]);
    }
    if(schema_metadata_table_exists($pdo,'vp3_main_receipts_v2')){
        $old=vp3_phone_sql_v1($pdo,'SELECT event_ref FROM vp3_main_receipts_v2 WHERE attempt_epoch<? ORDER BY attempt_epoch LIMIT '.$limit,
            [$now-86400])->fetchAll(PDO::FETCH_COLUMN);
        foreach($old as $ref)vp3_phone_sql_v1($pdo,'DELETE FROM vp3_main_receipts_v2 WHERE event_ref=?',[$ref]);
    }
    $refs=vp3_phone_sql_v1($pdo,"SELECT event_ref FROM vp3_phone_push_outbox_v1 WHERE state IN ('accepted','failed','expired','cancelled','uncertain') AND expires_epoch<? ORDER BY expires_epoch,event_ref LIMIT ".$limit,[$now-30*86400])->fetchAll(PDO::FETCH_COLUMN);
    $deleted=0;
    foreach($refs as $ref){
        $event=vp3_phone_push_delivery_event_v1($pdo,$ref);if($event)vp3_phone_push_delivery_observe_source_v1($pdo,$event);
        $deleted+=vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_push_outbox_v1 WHERE event_ref=? AND expires_epoch<? AND state IN ('accepted','failed','expired','cancelled','uncertain')",[$ref,$now-30*86400])->rowCount();
    }
    return $deleted;
}
