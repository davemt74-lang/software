<?php
declare(strict_types=1);

/** Reuses the native push outbox and the canonical owner notification carrier. */
function vp3_phone_notification_ready_v1(PDO $pdo):bool
{
    try{$pdo->query('SELECT owner_user_id,device_id,enabled,revision,approval_ref,credential_hash,approved_epoch FROM vp3_phone_notification_preferences_v1 WHERE 1=0');$pdo->query('SELECT id,notice_ref,owner_user_id,device_id,credential_hash,kind,source_ref,source_key,target_url,created_epoch FROM vp3_phone_owner_notices_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
function vp3_phone_notification_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_notification_preferences_v1 (
        owner_user_id INT UNSIGNED NOT NULL,device_id CHAR(32) NOT NULL,enabled SMALLINT NOT NULL DEFAULT 1,
        revision BIGINT NOT NULL DEFAULT 1,approval_ref CHAR(32) NULL,credential_hash CHAR(64) NULL,
        approved_epoch BIGINT NOT NULL DEFAULT 0,PRIMARY KEY(owner_user_id,device_id),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    $sequence=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_phone_owner_notices_v1 (
        id $sequence,notice_ref CHAR(32) NOT NULL UNIQUE,owner_user_id INT UNSIGNED NOT NULL,
        device_id CHAR(32) NOT NULL,credential_hash CHAR(64) NOT NULL,kind VARCHAR(16) NOT NULL,
        source_key CHAR(64) NOT NULL,source_ref VARCHAR(190) NOT NULL,target_url VARCHAR(500) NOT NULL,created_epoch BIGINT NOT NULL,
        UNIQUE(owner_user_id,device_id,kind,source_key),
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$options);
    // Historical off rows cannot be distinguished from an explicit saved Off. Preserve them.
    $insert=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
    $pdo->exec($insert." INTO vp3_phone_notification_preferences_v1(owner_user_id,device_id,enabled)
        SELECT owner_user_id,device_id,0 FROM vp3_phone_push_subscriptions_v1 WHERE state='off'");
}
function vp3_phone_notification_preference_v1(PDO $pdo,array $d,bool $lock=false):array
{
    if(!vp3_phone_notification_ready_v1($pdo))return ['enabled'=>false,'revision'=>0,'upgrade_required'=>true];
    $q=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_notification_preferences_v1 WHERE owner_user_id=? AND device_id=?'.($lock?vp3_phone_lock_v1($pdo):''),[(int)$d['owner_user_id'],$d['id']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if($row)return $row;
    $old=vp3_phone_push_row_v1($pdo,$d,$lock);
    return ['enabled'=>!$old||$old['state']!=='off','revision'=>0,'approval_ref'=>null,'credential_hash'=>null,'approved_epoch'=>0];
}
function vp3_phone_notification_choice_v1(PDO $pdo,array $d,bool $enabled):void
{
    if(!vp3_phone_notification_ready_v1($pdo))return;
    $p=vp3_phone_notification_preference_v1($pdo,$d,true);
    if((int)$p['revision']===0)vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_notification_preferences_v1(owner_user_id,device_id,enabled) VALUES(?,?,?)',[(int)$d['owner_user_id'],$d['id'],(int)$enabled]);
    elseif((bool)$p['enabled']!==$enabled)vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_notification_preferences_v1 SET enabled=?,revision=revision+1 WHERE owner_user_id=? AND device_id=?',[(int)$enabled,(int)$d['owner_user_id'],$d['id']]);
    if(!$enabled)vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_notification_preferences_v1 SET approval_ref=NULL WHERE owner_user_id=? AND device_id=?',[(int)$d['owner_user_id'],$d['id']]);
}
function vp3_phone_notification_approval_v1(PDO $pdo,array $d,int $now,?string $operation=null,?string $testKey=null):?array
{
    if(!vp3_phone_notification_ready_v1($pdo))return null;
    $p=vp3_phone_notification_preference_v1($pdo,$d,true);
    if($operation!==null){
        vp3_phone_notification_choice_v1($pdo,$d,(bool)$p['enabled']);
        vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_notification_preferences_v1 SET approval_ref=?,credential_hash=?,approved_epoch=? WHERE owner_user_id=? AND device_id=?',
            [substr($operation,0,32),$d['token_hash'],$now,(int)$d['owner_user_id'],$d['id']]);
        $p=vp3_phone_notification_preference_v1($pdo,$d,true);
    }
    if(!vp3_phone_push_delivery_ready_v1($pdo))return null;
    if($now<(int)$p['approved_epoch'])return null;
    if(empty($p['approval_ref'])||empty($p['enabled'])||!is_string($p['credential_hash'])||!hash_equals($d['token_hash'],$p['credential_hash'])||$now>=(int)$p['approved_epoch']+86400)return null;
    $old=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_type='approval' AND source_id=?",[(int)$d['owner_user_id'],$d['id'],$p['approval_ref']])->fetch(PDO::FETCH_ASSOC);
    if($old)return vp3_phone_push_delivery_public_v1($old);
    return vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'approval','id'=>$p['approval_ref'],'revision'=>1,'expires_epoch'=>(int)$p['approved_epoch']+86400],$now,$testKey);
}
function vp3_phone_notification_explanation_v1(array $event,array $status,int $now):string
{
    $started=(int)$event['send_started_epoch'];$created=(int)$event['created_epoch'];
    $reason=match(true){
        (int)$event['opened_epoch']>0=>'Opened in VP3 Phone.',
        (int)$event['client_observed_epoch']>0=>'The browser accepted the notification request. Display on the phone is unconfirmed.',
        ($event['preview_result']??'')==='display_failed'=>'The phone could not display this alert. Check notification permission on the phone and send a test.',
        ($event['preview_result']??'')==='preview_failed'=>'The phone could not load a verified description. Check the connection and open the item from notification history.',
        (int)$event['provider_accepted_epoch']>0=>'The push service accepted the alert. Browser acceptance is unconfirmed.',
        ($event['last_code']??'')==='draft_grouped'=>'Included in a grouped email draft notification.',
        ($event['last_code']??'')==='reminder_rescheduled'=>'A later reminder replaced this notification.',
        ($event['last_code']??'')==='draft_reviewed'=>'You reviewed this draft before the phone alert was sent.',
        $event['state']==='retry'=>'The last delivery attempt did not complete. A retry was scheduled.',
        $event['state']==='cancelled'=>'Delivery was canceled before confirmation.',
        $event['state']==='failed'=>'Delivery failed.',
        $event['state']==='uncertain'=>'The sender could not confirm delivery. An automatic resend could duplicate the alert.',
        $event['state']==='expired'||(int)$event['expires_epoch']<=$now=>'The alert expired before delivery was confirmed.',
        $started>0=>'The worker started a delivery attempt.',
        ($status['worker']['state']??'')==='stale'=>'No attempt is recorded. The notification worker has stopped checking in recently.',
        ($status['worker']['state']??'')==='never_seen'=>'No attempt is recorded. The notification worker has not checked in.',
        default=>'Queued and waiting for the notification worker.',
    };
    if($started>$created)$reason.=' Time from queue to last attempt: '.($started-$created).' seconds.';
    return $reason;
}

function vp3_phone_notification_history_v1(PDO $pdo,array $d,int $now,bool $holder=false):array
{
    if(!vp3_phone_push_delivery_ready_v1($pdo))return ['items'=>[],'retention_days'=>30,'available'=>false];
    $sql='SELECT * FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND created_epoch>=?';
    $args=[(int)$d['owner_user_id'],$d['id'],$now-30*86400];
    if($holder){$sql.=' AND credential_hash=?';$args[]=$d['token_hash'];}
    $q=vp3_phone_sql_v1($pdo,$sql.' ORDER BY created_epoch DESC,event_ref DESC LIMIT 30',$args);$items=[];
    $saved=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();$trips=[];
    $tripIds=array_column(array_filter($saved,static fn(array $e):bool=>$e['source_type']==='owner_trip'),'source_id');
    if($tripIds&&vp3_phone_owner_trip_ready_v1($pdo)){
        $marks=implode(',',array_fill(0,count($tripIds),'?'));
        foreach(vp3_phone_sql_v1($pdo,"SELECT event_ref,state,trip_ref FROM vp3_phone_owner_trip_events_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND event_ref IN ($marks)",[(int)$d['owner_user_id'],$d['id'],$d['token_hash'],...$tripIds])->fetchAll(PDO::FETCH_ASSOC) as $t)$trips[$t['event_ref']]=$t;
    }
    $delays=[];
    $delayIds=array_column(array_filter($saved,static fn(array $e):bool=>$e['source_type']==='owner_trip_delay'),'source_id');
    if($delayIds&&schema_metadata_table_exists($pdo,'vp3_phone_trip_delays_v1')){
        $marks=implode(',',array_fill(0,count($delayIds),'?'));
        foreach(vp3_phone_sql_v1($pdo,"SELECT delay_ref,minutes FROM vp3_phone_trip_delays_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND delay_ref IN ($marks)",
            [(int)$d['owner_user_id'],$d['id'],$d['token_hash'],...$delayIds])->fetchAll(PDO::FETCH_ASSOC) as $delay)$delays[$delay['delay_ref']]=(int)$delay['minutes'];
    }
    $etas=[];
    $etaIds=array_column(array_filter($saved,static fn(array $e):bool=>$e['source_type']==='owner_trip_eta'),'source_id');
    if($etaIds&&schema_metadata_table_exists($pdo,'vp3_phone_trip_eta_alerts_v1')){
        $marks=implode(',',array_fill(0,count($etaIds),'?'));
        foreach(vp3_phone_sql_v1($pdo,"SELECT alert_ref,arrival_epoch FROM vp3_phone_trip_eta_alerts_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND alert_ref IN ($marks)",
            [(int)$d['owner_user_id'],$d['id'],$d['token_hash'],...$etaIds])->fetchAll(PDO::FETCH_ASSOC) as $eta)$etas[$eta['alert_ref']]=(int)$eta['arrival_epoch'];
    }
    $codes=[''=>'','provider_accepted'=>'','provider_busy'=>'The push service is busy. Delivery will retry at the saved time.','provider_auth_failed'=>'The push service rejected server credentials. Check Admin → Phone.','subscription_expired'=>'The phone subscription expired. Reopen the installed phone app.','provider_outcome_unknown'=>'The push service outcome is unknown. No automatic resend.','transport_outcome_unknown'=>'The network outcome is unknown. No automatic resend.','push_transport_unavailable'=>'The notification transport is unavailable. Check Admin → Phone.','dispatch_preflight_unavailable'=>'The sender preflight could not complete. Delivery will retry.','vapid_cache_unavailable'=>'The sender authorization cache is unavailable. Check private storage permissions.','configuration_changed'=>'Notification settings changed.','device_changed'=>'The connection changed.',
        'subscription_changed'=>'The phone subscription changed.','permission_changed'=>'Notification permission changed.',
        'draft_grouped'=>'Included in one email draft alert.','reminder_rescheduled'=>'Reminder rescheduled.','draft_reviewed'=>'Draft reviewed in Agent Chat.','source_unavailable'=>'The original item is no longer available.','event_expired'=>'The notification expired.',
        'dispatch_outcome_unknown'=>'The send outcome is unknown. It will not be sent again automatically.','attempt_limit'=>'The retry limit was reached.','credential_unavailable'=>'The protected notification key is unavailable. Ask the administrator to check Admin → Phone.','provider_redirect_blocked'=>'The push service returned an unsupported redirect.','worker_failed'=>'The notification worker failed.','transport_unavailable'=>'The sending service is unavailable.',
        'provider_rejected'=>'The push service rejected the notification.','subscription_gone'=>'The push subscription expired.',
        'client_observed'=>'The app reported receiving this event.'];
    $deliveryStatus=$saved?vp3_phone_push_delivery_status_v1($pdo,$now):[];
    foreach($saved as $e){
        $row=vp3_phone_push_delivery_public_v1($e);$row['kind']=$e['source_type'];$row['explanation']=vp3_phone_notification_explanation_v1($e,$deliveryStatus,$now);$row['updated_epoch']=(int)$e['updated_epoch'];
        $displayFailed=in_array($e['preview_result']??'',['display_failed','preview_failed'],true);
        if (!empty($e['preview_result']) && (!$displayFailed || !$row['opened_epoch'])) $row['preview_result']=$e['preview_result'];
        if($e['source_type']==='owner_trip'){
            $trip=$trips[$e['source_id']]??null;
            if($trip){$row['trip_state']=$trip['state'];$row['trip_ref']=$trip['trip_ref'];}
        }
        if(isset($delays[$e['source_id']])&&$e['source_type']==='owner_trip_delay')$row['delay_minutes']=$delays[$e['source_id']];
        if(isset($etas[$e['source_id']])&&$e['source_type']==='owner_trip_eta')$row['eta_arrival_epoch']=$etas[$e['source_id']];
        $row['stage']=match(true){
            in_array($row['state'],['failed','cancelled','expired'],true)=>$row['state'],
            $row['opened_epoch']>0=>'opened',$row['client_observed_epoch']>0=>'shown',
            $displayFailed && in_array($row['state'],['accepted','uncertain'],true)=>'not_shown',
            $row['state']==='uncertain'=>'uncertain',$row['expires_epoch']<=$now=>'expired',
            $row['provider_accepted_epoch']>0=>'accepted',in_array($e['state'],['claimed','sending'],true)=>'attempting',
            default=>$row['state'],
        };
        $row['send_started_epoch']=(int)$e['send_started_epoch'];
        $row['reason']=$codes[$e['last_code']]??($e['last_code']!==''?'The notification could not complete. Review notification setup.':'');
        if($row['stage']==='expired'&&$row['state']!=='expired'){$row['reason']='The notification window expired without a browser receipt.';$row['retry_at']=0;}
        $items[]=$row;
    }
    return ['items'=>$items,'retention_days'=>30,'available'=>true];
}
/** Private owner API; transport/CSRF/current owner are checked by the existing endpoint. */
function vp3_phone_notification_owner_v1(PDO $pdo,int $owner,string $action,array $input,int $now,?string $testKey=null):array
{
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Open your private Phone workspace.',403);
    if($action==='push_notice'){
        $ref=$input['notice_ref']??null;
        if(!is_string($ref)||!preg_match('/^[a-f0-9]{32}$/D',$ref))throw new RuntimeException('Choose a phone notification.',422);
        vp3_phone_account_v1($pdo,$owner,false);
        $n=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND notice_ref=?',[$owner,$ref])->fetch(PDO::FETCH_ASSOC);
        if(!$n)throw new RuntimeException('Phone notification unavailable.',404);
        $d=vp3_phone_row_v1($pdo,$owner,$n['device_id']);
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now||!hash_equals($d['token_hash'],$n['credential_hash'])||!vp3_phone_owner_notice_source_v1($pdo,$n,$now))throw new RuntimeException('Phone notification unavailable.',404);
        if ($n['kind']==='response' && preg_match('/^[a-f0-9]{32}:/D',$n['source_ref'])) {
            $receipt=vp3_phone_request_receipt_v1($pdo,$n,$now);
            if (!$receipt) throw new RuntimeException('Phone response unavailable.',404);
            return ['response_receipt'=>$receipt+['phone'=>$d['device_name'],'device_id'=>$d['id'],'generation'=>(int)$d['generation']]];
        }
        $take=vp3_phone_assignment_submission_v1($pdo,$n);
        if ($take) return ['target_url'=>'chat.php?agent='.((int)$take['agent_id']?:'system').'&conversation_id='.(int)$take['conversation_id'].'&message_id='.(int)$take['message_id']];
        return ['target_url'=>$n['target_url']];
    }
    if(array_diff(array_keys($input),['device_id','request_id','subscription_revision','config_revision','confirmed']))throw new RuntimeException('Choose supported notification fields.',422);
    $id=$input['device_id']??null;if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException('Choose a connected phone.',422);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$action,$input,$id,$now,$testKey):array{
        vp3_phone_account_v1($pdo,$owner,true);$d=vp3_phone_row_v1($pdo,$owner,$id);
        if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)throw new RuntimeException('This phone is unavailable.',403);
        $s=vp3_phone_push_view_v1($pdo,$d,$now,true,$testKey);$status=vp3_phone_push_delivery_status_v1($pdo,$now,$testKey);
        $receipt=null;
        if($action==='push_test_owner'){
            if(!vp3_phone_notification_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade for Phone notifications.',503);
            if(($input['confirmed']??null)!==true||($input['subscription_revision']??null)!==($s['revision']??null)
                ||($input['config_revision']??null)!==($status['revision']??null))throw new RuntimeException('Notification settings changed. Refresh before testing.',409);
            $request=$input['request_id']??null;
            if(!is_string($request)||!preg_match('/^[a-f0-9]{32}$/D',$request))throw new RuntimeException('Open a fresh notification test.',422);
            $receipt=vp3_phone_push_delivery_enqueue_v1($pdo,$d,['type'=>'test','id'=>$request,'revision'=>1,'expires_epoch'=>$now+600],$now,'vp3_phone_push_source_current_v1',$testKey);
        }elseif($action!=='push_status')throw new RuntimeException('Choose a notification action.',422);
        return ['device_id'=>$id,'subscription_revision'=>$s['revision']??0,'subscribed'=>($s['state']??'')==='registered','enrollment_enabled'=>(bool)($s['enrollment_enabled']??false),
            'upgrade_required'=>!vp3_phone_notification_ready_v1($pdo),'enabled'=>(bool)vp3_phone_notification_preference_v1($pdo,$d)['enabled'],'delivery'=>$status,
            'history'=>vp3_phone_notification_history_v1($pdo,$d,$now),'test'=>$receipt];
    });
}
/** One native bell notice per committed source. The existing Chat path remains its sole announcer. */
function vp3_phone_owner_activity_notice_v1(PDO $pdo,int $owner,string $device,string $kind,string $source,string $target,?int $now=null,?string $testKey=null):void
{
    if(!function_exists('notification_create_locked')||!schema_metadata_table_exists($pdo,'notifications')
        ||!schema_metadata_table_exists($pdo,'vp3_phone_owner_notices_v1'))return;
    if(!vp3_phone_transaction_active_v1($pdo))throw new LogicException('Phone notices must share the native source transaction.');
    $titles=['response'=>'Connected phone responded','stream'=>'Connected phone started streaming','location'=>'Connected phone started sharing location','editor'=>'Connected phone submitted an editor update'];
    if($kind==='response'&&str_starts_with($source,'project:'))$titles['response']='Phone project needs attention';
    if(!isset($titles[$kind])||$source===''||strlen($source)>190||!preg_match('~^(?:chat|phone-tracking|video-editor)\.php(?:\?[^#\r\n]*)?$~D',$target))return;
    $now??=time();$d=vp3_phone_row_v1($pdo,$owner,$device);
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now)return;
    $key=hash('sha256',$source);$args=[$owner,$device,$kind,$key];
    $old=vp3_phone_sql_v1($pdo,'SELECT id FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND device_id=? AND kind=? AND source_key=?'.vp3_phone_lock_v1($pdo),$args)->fetchColumn();
    if($old)return;
    $ref=bin2hex(random_bytes(16));
    vp3_phone_sql_v1($pdo,'INSERT INTO vp3_phone_owner_notices_v1(notice_ref,owner_user_id,device_id,credential_hash,kind,source_key,source_ref,target_url,created_epoch) VALUES(?,?,?,?,?,?,?,?,?)',
        [$ref,$owner,$device,$d['token_hash'],$kind,$key,$source,$target,$now]);
    $id=(int)$pdo->lastInsertId();
    if($kind==='response'&&preg_match('/^chat:([1-9][0-9]*)$/D',$source,$message)){
        // Reuse the existing cross-page Phone activity carrier and exact message
        // identity, so the normal Chat publisher cannot create a second notice.
        notification_create_locked($owner,'connected_phone_activity','Connected phone activity','A connected phone sent a chat message.',url('/'.$target),'phone_chat',(int)$message[1]);
    }else notification_create_locked($owner,'phone_'.$kind,$titles[$kind],mb_substr($d['device_name'],0,48),url('/'.$target),'phone_'.$kind,$id);
    if(in_array($kind,['stream','location'],true)){
        require_once __DIR__.'/owner-alert-events-v3.php';
        vp3_owner_alert_event_v3($pdo,$owner,'phone_'.$kind,(string)$id,$now);
    }
    // Reuse the explicitly owner-authenticated Agent workspace receiving grant.
    // Sharing an owner_user_id alone never turns a companion into an owner inbox.
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    if(!vp3_phone_agent_workspace_ready_v1($pdo))return;
    $receivers=vp3_phone_sql_v1($pdo,'SELECT device_id,grant_id FROM vp3_phone_agent_enrollments_v1 WHERE owner_user_id=? AND enabled=1 AND notifications_enabled=1 ORDER BY device_id',[$owner])->fetchAll(PDO::FETCH_ASSOC);
    foreach($receivers as $receiver){
        $receiving=vp3_phone_row_v1($pdo,$owner,$receiver['device_id']);
        $event=['type'=>'owner_notice','id'=>$ref,'revision'=>1,'grant_id'=>$receiver['grant_id'],'expires_epoch'=>$now+86400];
        // A stale receiving grant must never turn a valid sender's Chat into a 403.
        // Validate each recipient independently. Dispatch and tap recheck the same source.
        if(!vp3_phone_push_source_current_v1($pdo,$receiving,$event,$now))continue;
        vp3_phone_push_event_enqueue_v1($pdo,$receiving,$event,$now,$testKey);
    }
}
/** Owner receiving grant and native source are rechecked at enqueue, dispatch and tap. */
function vp3_phone_owner_notice_current_v1(PDO $pdo,array $device,array $source,int $now):bool
{
    if(($source['revision']??null)!==1||!is_string($source['id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$source['id']))return false;
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    if(!vp3_phone_agent_workspace_ready_v1($pdo)||!schema_metadata_table_exists($pdo,'vp3_phone_owner_notices_v1'))return false;
    try{
        $owner=(int)$device['owner_user_id'];$user=vp3_phone_agent_workspace_user_v1($pdo,$owner);
        $e=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$device['id']);
        if(!$e||!(int)$e['enabled']||!(int)$e['notifications_enabled']||($source['grant_id']??null)!==$e['grant_id']
            ||!hash_equals($e['credential_hash'],$device['token_hash'])
            ||!hash_equals($e['owner_fingerprint'],hash('sha256',$owner.':'.(string)($user['password_hash']??''))))return false;
        vp3_phone_agent_workspace_chat_v1($pdo,$owner,(int)$e['selected_agent_id'],(int)$e['conversation_id']);
        $n=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND notice_ref=?',[$owner,$source['id']])->fetch(PDO::FETCH_ASSOC);
        if(!$n||(int)$n['created_epoch']<(int)$e['notifications_since_epoch'])return false;
        require_once __DIR__.'/owner-phone-alerts-v1.php';
        if(in_array($n['kind'],['opportunity','listening','youtube_play','playlist_play'],true)){
            $ref=explode(':',$n['source_ref'],2)[1]??'';
            if(vp3_owner_pwa_handles_v1($pdo,$device,$n['kind'],$ref))return false;
        }elseif(vp3_owner_pwa_handles_v1($pdo,$device,'phone_'.$n['kind'],(string)$n['id']))return false;
        if(in_array($n['kind'],['location','stream'],true)){
            require_once __DIR__.'/phone-alert-routing-v1.php';
            if((vp3_phone_alert_routes_v1($pdo,$device)['activity']??'now')!=='now')return false;
            if(schema_metadata_table_exists($pdo,'agent_main_feeds_v1')){
                require_once __DIR__.'/main-feed-v1.php';
                $feed=vp3_saved_main_feed_v1($pdo,$owner);
                if($feed&&$feed['agent_id']!==(int)$e['selected_agent_id'])return false;
            }
        }
        if(in_array($n['kind'],['listening','youtube_play','playlist_play','opportunity'],true)){
            require_once __DIR__.'/owner-alert-events-v3.php';
            return $device['id']===$n['device_id']&&vp3_owner_activity_current_v3($pdo,$n,$now,false)!==null;
        }
        $from=vp3_phone_row_v1($pdo,$owner,$n['device_id']);
        return $from['device_status']==='approved'&&(int)$from['expires_at']>$now&&hash_equals($from['token_hash'],$n['credential_hash'])&&vp3_phone_owner_notice_source_v1($pdo,$n,$now);
    }catch(RuntimeException|DomainException $error){if($error instanceof PDOException)throw $error;return false;}
}

/** Bounded recovery of committed approval markers and accepted editor receipts.
 * No Chat generation, inference, email or carrier operations run here. */
function vp3_phone_notification_reconcile_v1(PDO $pdo,int $now,?string $testKey=null):int
{
    if(!vp3_phone_notification_ready_v1($pdo)||!vp3_phone_push_delivery_ready_v1($pdo))return 0;
    $count=0;$config=vp3_phone_push_config_v1($pdo);$keyId=hash('sha256',(string)($config['public_key']??''));
    $rows=vp3_phone_sql_v1($pdo,"SELECT p.owner_user_id,p.device_id FROM vp3_phone_notification_preferences_v1 p
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=p.owner_user_id AND d.id=p.device_id AND d.device_status='approved' AND d.expires_at>? AND d.token_hash=p.credential_hash
        JOIN vp3_phone_push_subscriptions_v1 s ON s.owner_user_id=p.owner_user_id AND s.device_id=p.device_id AND s.state='registered' AND s.credential_hash=d.token_hash AND s.key_id=? AND (s.expires_epoch IS NULL OR s.expires_epoch>?)
        LEFT JOIN vp3_phone_push_outbox_v1 o ON o.owner_user_id=p.owner_user_id AND o.device_id=p.device_id AND o.source_type='approval' AND o.source_id=p.approval_ref
        WHERE p.enabled=1 AND p.approval_ref IS NOT NULL AND p.approved_epoch>? AND o.event_ref IS NULL
        ORDER BY p.approved_epoch,p.device_id LIMIT 30",[$now,$keyId,$now,$now-86400])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $r)vp3_phone_transaction_v1($pdo,static function()use($pdo,$r,$now,$testKey,&$count){
        if(vp3_phone_authorized_owner_v1($pdo,(int)$r['owner_user_id'],true)===null)return [];$d=vp3_phone_row_v1($pdo,(int)$r['owner_user_id'],$r['device_id']);
        if($d['device_status']==='approved'&&(int)$d['expires_at']>$now&&vp3_phone_notification_approval_v1($pdo,$d,$now,null,$testKey)!==null)$count++;return [];
    });
    // Phone Editor is released separately. Its native accepted-submission table
    // is the integration boundary; uploading chunks never creates an alert.
    if(!schema_metadata_table_exists($pdo,'vp3_phone_media_submissions_v1')||!function_exists('notification_create_locked')||!schema_metadata_table_exists($pdo,'notifications'))return $count;
    try{$pdo->query('SELECT id,owner_user_id,device_id,asset_id,receipt_id FROM vp3_phone_media_submissions_v1 WHERE 1=0');}catch(PDOException){return $count;}
    $rows=vp3_phone_sql_v1($pdo,"SELECT s.id,s.owner_user_id,s.device_id,s.asset_id FROM vp3_phone_media_submissions_v1 s
        JOIN chat_messages m ON m.id=s.receipt_id AND m.user_id=s.owner_user_id
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=s.owner_user_id AND d.id=s.device_id AND d.device_status='approved' AND d.expires_at>?
        LEFT JOIN vp3_phone_owner_notices_v1 n ON n.owner_user_id=s.owner_user_id AND n.device_id=s.device_id AND n.kind='editor' AND n.source_ref=".
        ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?"CONCAT('submission:',s.id)":"('submission:' || s.id)")."
        WHERE s.asset_id IS NOT NULL AND s.receipt_id IS NOT NULL AND m.created_at>=? AND n.id IS NULL ORDER BY s.receipt_id LIMIT 30",[$now,gmdate('Y-m-d H:i:s',$now-86400)])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $r)vp3_phone_transaction_v1($pdo,static function()use($pdo,$r,$now,$testKey,&$count){
        if(vp3_phone_authorized_owner_v1($pdo,(int)$r['owner_user_id'],true)===null)return [];
        vp3_phone_owner_activity_notice_v1($pdo,(int)$r['owner_user_id'],$r['device_id'],'editor','submission:'.$r['id'],vp3_phone_notification_editor_target_v1($pdo,(int)$r['owner_user_id'],$r['id'],(int)$r['asset_id']),$now,$testKey);$count++;return [];
    });
    return $count;
}

/** Safe owner-only ddd summary; no endpoint, bearer, owner message or payload. */
function vp3_phone_notification_health_v1(PDO $pdo,int $owner,int $now,?string $testKey=null):array
{
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)return ['state'=>'private_owner_required'];
    $health=vp3_phone_push_delivery_status_v1($pdo,$now,$testKey);
    $out=['state'=>$health['state'],'worker'=>$health['worker'],'latest_test'=>null];
    if(!vp3_phone_push_delivery_ready_v1($pdo))return $out;
    $row=vp3_phone_sql_v1($pdo,"SELECT o.* FROM vp3_phone_push_outbox_v1 o JOIN vp3_phone_devices_v1 d ON d.owner_user_id=o.owner_user_id AND d.id=o.device_id
        WHERE o.owner_user_id=? AND o.source_type='test' AND d.device_status='approved' AND d.expires_at>? ORDER BY o.created_epoch DESC,o.event_ref DESC LIMIT 1",[$owner,$now])->fetch(PDO::FETCH_ASSOC);
    if($row)$out['latest_test']=['state'=>$row['state'],'attempts'=>(int)$row['attempts'],'last_code'=>$row['last_code'],'created_epoch'=>(int)$row['created_epoch']];
    return $out;
}

/** Re-read the native receipt identity; notification rows alone grant no source access. */
/** Owner-phone access is tied to the delivered event, the current receiving grant and the original responding phone. */
function vp3_phone_owner_response_holder_v1(PDO $pdo,array $device,array $input,string $action,int $now,string $token):array
{
    $ref=$input['event_ref']??null;
    vp3_phone_push_delivery_need_v1(count($input)===2 && ($input['device_id']??null)===$device['id']
        && is_string($ref) && preg_match('/^[a-f0-9]{32}$/D',$ref)===1);
    [$event,$current]=vp3_phone_push_delivery_bound_event_v1($pdo,$device,$ref,$now,null,true);
    $source=vp3_phone_push_delivery_event_source_v1($event);
    vp3_phone_push_delivery_need_v1($source['type']==='owner_notice' && vp3_phone_owner_notice_current_v1($pdo,$current,$source,$now),404);
    $owner=(int)$device['owner_user_id'];
    $notice=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND notice_ref=?',[$owner,$source['id']])->fetch(PDO::FETCH_ASSOC);
    $receipt=vp3_phone_request_receipt_v1($pdo,$notice,$now);
    if (!$receipt && $action==='push_owner_response') return ['owner_page'=>true];
    vp3_phone_push_delivery_need_v1($receipt!==null,404);
    try {
        vp3_phone_agent_workspace_scope_v1($pdo,function_exists('current_user')?current_user():null,$token,$device['id'],true,$now);
    } catch (RuntimeException $e) {
        if ($action==='push_owner_response' && !($e instanceof PDOException) && in_array($e->getCode(),[401,403],true)) return ['owner_page'=>true];
        throw $e;
    }
    $from=vp3_phone_row_v1($pdo,$owner,$notice['device_id']);
    if ($action==='push_owner_response_file') {
        vp3_phone_push_delivery_need_v1($receipt['attachment']!==null,404);
        $file=vp3_phone_information_action_v1($pdo,$from,'information_download',['device_id'=>$from['id'],'generation'=>(int)$from['generation'],
            'profile_id'=>$receipt['profile_id'],'profile_revision'=>$receipt['profile_revision'],'exchange_id'=>$receipt['exchange_id'],'version'=>$receipt['version']],$now,false);
        return ['information'=>$file];
    }
    return ['response_receipt'=>$receipt+['phone'=>$from['device_name']]];
}

/** Resolve the transition identified by the notice, even if a later response exists. */
function vp3_phone_request_receipt_v1(PDO $pdo,array $notice,int $now):?array
{
    if ($notice['kind']!=='response' || !preg_match('/^([a-f0-9]{32}):([1-9][0-9]*)$/D',$notice['source_ref'],$parts)) return null;
    $scope=[(int)$notice['owner_user_id'],$notice['device_id'],$parts[1]];
    $row=vp3_phone_sql_v1($pdo,'SELECT r.* FROM vp3_phone_information_v1 r
        JOIN vp3_phone_communication_profiles_v1 p ON p.owner_user_id=r.owner_user_id AND p.device_id=r.device_id
            AND p.profile_id=r.profile_id AND p.revision=r.profile_revision AND p.owner_requests=1 AND p.holder_requests=1
        WHERE r.owner_user_id=? AND r.device_id=? AND r.exchange_id=? AND r.created_epoch>?',[...$scope,$now-VP3_PHONE_INFO_RETENTION_V1])->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $version=(int)$parts[2];
    $state=$row['state'];
    // Only an acceptance can precede a later terminal holder response. Reminders occur while pending.
    if ((int)$row['version']===$version+1 && in_array($state,['completed','declined'],true)) $state='accepted';
    elseif ((int)$row['version']!==$version || ($state==='accepted' && (int)$row['expires_epoch']<=$now)) return null;
    if (!in_array($state,['accepted','completed','acknowledged','declined'],true)) return null;
    $kind=$row['kind'];
    $label=match($kind){
        'photo_request'=>'photo request','file_request'=>'file request','file_share'=>'shared file','question'=>'question',
        'availability'=>'availability request','task'=>'task request','update'=>'update',default=>null,
    };
    if ($label===null) return null;
    $description=match($state){
        'accepted','declined','acknowledged'=>$state.' your '.$label,
        default=>match($kind){'photo_request'=>'submitted a photo','file_request'=>'submitted a file','question'=>'answered your question',
            'availability'=>'replied with availability','task'=>!empty($row['work_id'])?'submitted work for review':'completed your task',default=>'sent a reply'},
    };
    $meta=$state==='completed' && vp3_phone_file_request_kind_v1($kind)?vp3_phone_file_metadata_v1($pdo,$scope):null;
    $attachment=$meta?vp3_phone_file_view_v1($row,['revision'=>(int)$row['profile_revision']],$now,$meta):null;
    if ($kind==='file_request' && $attachment) {
        $description='submitted '.match($attachment['mime']){'application/pdf'=>'a PDF','text/plain'=>'a text file',default=>'an image file'};
    }
    return ['exchange_id'=>$row['exchange_id'],'version'=>$version,'state'=>$state,'kind'=>$kind,'description'=>$description,
        'request'=>$row['message'],'answer'=>$state==='completed'?$row['response']:'',
        'attachment'=>$attachment,'profile_id'=>$row['profile_id'],'profile_revision'=>(int)$row['profile_revision']];
}

function vp3_phone_owner_notice_source_v1(PDO $pdo,array $n,?int $now=null):bool
{
    $scope=[(int)$n['owner_user_id'],$n['device_id']];$ref=$n['source_ref'];
    if($n['kind']==='response'&&str_starts_with($ref,'project:'))
        return vp3_project_signal_source_v1($pdo,$scope[0],$scope[1],substr($ref,8),$now??time())!==null;
    if($n['kind']==='response'&&str_starts_with($ref,'work:'))
        return vp3_work_event_v1($pdo,$scope[0],$scope[1],substr($ref,5),$now??time())!==null;
    if($n['kind']==='response'&&preg_match('/^capture:([a-f0-9]{32})$/D',$ref,$m))
        return vp3_production_ready_v1($pdo)&&(bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_production_events_v1 WHERE id=? AND owner_user_id=? AND device_id=?',[$m[1],...$scope])->fetchColumn();
    if($n['kind']==='response'&&preg_match('/^chat:([1-9][0-9]*)$/D',$ref,$m))
        return (bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_paired_phone_turns_v1 WHERE owner_user_id=? AND device_id=? AND user_message_id=?',[...$scope,$m[1]])->fetchColumn();
    if($n['kind']==='response'&&preg_match('/^([a-f0-9]{32}):([1-9][0-9]*)$/D',$ref,$m))
        return vp3_phone_request_receipt_v1($pdo,$n,$now??time())!==null;
    if(in_array($n['kind'],['listening','youtube_play','playlist_play','opportunity'],true)){
        require_once __DIR__.'/owner-alert-events-v3.php';
        return vp3_owner_activity_current_v3($pdo,$n,$now??time(),false)!==null;
    }
    if($n['kind']==='location'&&preg_match('/^([0-9]+):([0-9]+)$/D',$ref,$match)){
        return (bool)vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_phone_devices_v1
            WHERE owner_user_id=? AND id=? AND generation=? AND first_fix_at=? AND allow_location=1
            AND location_state='live' AND device_status='approved' AND expires_at>?",
            [...$scope,$match[1],$match[2],$now??time()])->fetchColumn();
    }
    if($n['kind']==='stream'&&preg_match('/^[a-f0-9]{32}$/D',$ref))
        return (bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_camera_sessions_v1 WHERE owner_user_id=? AND device_id=? AND id=? AND started_at IS NOT NULL',[...$scope,$ref])->fetchColumn();
    if($n['kind']==='editor'&&preg_match('/^(recording|submission):([a-f0-9]{32})$/D',$ref,$m)){
        if($m[1]==='recording')return vp3_phone_record_ready_v1($pdo)&&(bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_camera_recordings_v1 r JOIN vp3_phone_camera_sessions_v1 s ON s.id=r.session_id WHERE s.owner_user_id=? AND s.device_id=? AND r.id=? AND r.asset_id IS NOT NULL AND r.receipt_id IS NOT NULL',[...$scope,$m[2]])->fetchColumn();
        return schema_metadata_table_exists($pdo,'vp3_phone_media_submissions_v1')&&(bool)vp3_phone_sql_v1($pdo,'SELECT 1 FROM vp3_phone_media_submissions_v1 WHERE owner_user_id=? AND device_id=? AND id=? AND asset_id IS NOT NULL AND receipt_id IS NOT NULL',[...$scope,$m[2]])->fetchColumn();
    }
    return false;
}

/** A submitted take has its own immutable Chat message, including after a retake. */
function vp3_phone_assignment_submission_v1(PDO $pdo,array $notice):?array
{
    if ($notice['kind']!=='editor' || !preg_match('/^submission:([a-f0-9]{32})$/D',$notice['source_ref'],$m)
        || !vp3_production_ready_v1($pdo)) return null;
    return vp3_phone_sql_v1($pdo,"SELECT t.title,t.media_type,e.agent_id,e.conversation_id,e.message_id FROM vp3_phone_media_submissions_v1 s
        JOIN vp3_production_events_v1 e ON e.owner_user_id=s.owner_user_id AND e.device_id=s.device_id AND e.message_id=s.receipt_id AND e.label='submitted'
        JOIN vp3_production_tasks_v1 t ON t.owner_user_id=e.owner_user_id AND t.id=e.task_id
        WHERE s.id=? AND s.owner_user_id=? AND s.device_id=? AND s.asset_id IS NOT NULL",[$m[1],$notice['owner_user_id'],$notice['device_id']])->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_phone_notification_editor_target_v1(PDO $pdo,int $owner,string $submission,int $asset):string
{
    if(function_exists('vp3_phone_project_delivery_v1')){
        $route=vp3_phone_project_delivery_v1($pdo,$owner,$submission);
        if(in_array($route['state'],['timeline_added','project_media'],true)&&$route['project_id']>0)
            return 'video-editor.php?project='.(int)$route['project_id'];
    }
    return 'video-editor.php?asset='.$asset;
}

/** Bind an already-saved information notice to its existing native Chat card.
 * No new notice or Chat post is generated by this bridge. */
function vp3_phone_owner_notice_bind_chat_v1(PDO $pdo,int $owner,string $device,string $source,int $agent,int $cid,int $mid):void
{
    if(!vp3_phone_notification_ready_v1($pdo)||!schema_metadata_table_exists($pdo,'notifications'))return;
    $n=vp3_phone_sql_v1($pdo,"SELECT id FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND device_id=? AND kind='response' AND source_key=?",[$owner,$device,hash('sha256',$source)])->fetchColumn();
    if(!$n)return;
    $target='chat.php?agent='.($agent?:'system').'&conversation_id='.$cid.'&message_id='.$mid;
    vp3_phone_sql_v1($pdo,"UPDATE notifications SET type='connected_phone_activity',title='Connected phone activity',body=?,target_url=?,source_type='phone_chat',source_id=? WHERE user_id=? AND type='phone_response' AND source_type='phone_response' AND source_id=?",
        ['A connected phone responded to an information request.',url('/'.$target),$mid,$owner,$n]);
    vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_owner_notices_v1 SET target_url=? WHERE owner_user_id=? AND id=?',[$target,$owner,$n]);
}
