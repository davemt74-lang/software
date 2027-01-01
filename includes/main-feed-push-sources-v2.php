<?php
declare(strict_types=1);
require_once __DIR__.'/private-alert-policy-r7.php';

require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/cloud-alert-wake-v1.php';

/** Exactly one carrier per event. Chat handles paired messages, assignments, calls,
 * Gmail arrivals and published results. Never relay the whole Activity Center. */
function vp3_main_notice_labels_v2():array
{
    return [
        'phone_response'=>'A phone responded to your request.',
        'phone_editor'=>'A phone submitted media for review.',
        'phone_stream'=>'A phone started streaming.',
        'phone_location'=>'A phone started sharing its location.',
        'phone_ai_budget'=>'Phone usage needs your attention.',
        'phone_trip_reply'=>'A phone replied to your trip update.',
        'phone_drive_discovery'=>'There are stops to review on your route.',
        'place_reminder'=>'A place reminder is due.',
        'place_list'=>'Your place list is ready.',
        'github_update'=>'A GitHub update is ready for review.',
        'agent_email_followup'=>'An email follow-up is ready.',
        'agent_email_followthrough'=>'An email follow-up needs attention.',
        'training_reminder'=>'Your next training lesson is due.',
        'profile_commerce_order_paid'=>'A new order needs review.',
        'production_task_reminder'=>'A production task is due.',
        'production_task_blocked'=>'A production task is blocked.',
        'production_task_reply'=>'A production task received a reply.',
        'production_task_due_changed'=>'A production deadline changed.',
        'production_video_review_reminder'=>'A video review is due.',
        'production_video_review_ready'=>'A video is ready for review.',
        'video_meeting_updated'=>'A meeting changed.',
        'video_meeting_cancelled'=>'A meeting was cancelled.',
        'video_meeting_intelligence_ready'=>'Your meeting summary is ready.',
        'radar_agent_access_request'=>'A visitor requested agent access.',
        'radar_external_visit_needs_attention'=>'A site visitor needs attention.',
        'radar_external_security_action'=>'Site activity needs review.',
        'agent_token_balance'=>'Your agent balance needs attention.',
    ];
}

/** The four phone references point to immutable device notices, not bell rows. */
function vp3_main_bell_source_v2(string $kind):bool
{
    return isset(vp3_main_notice_labels_v2()[$kind])
        &&!in_array($kind,['phone_response','phone_stream','phone_location','phone_editor'],true);
}

/** An existing notice can be replayed through several dispatch paths. Recheck
 * the same owner, source and unread state on both enqueue and delivery. */
function vp3_main_bell_notice_v2(PDO $pdo,int $owner,string $kind,string $ref):?array
{
    if(!ctype_digit($ref)||(int)$ref<1)return null;
    $source=schema_metadata_column_exists($pdo,'notifications','source_type');
    $columns=$source?'source_type':'1 AS present';
    if($kind==='github_update'&&$source&&schema_metadata_column_exists($pdo,'notifications','body'))$columns.=',body';
    if(schema_metadata_column_exists($pdo,'notifications','target_url'))$columns.=',target_url';
    $query=$pdo->prepare("SELECT $columns FROM notifications WHERE user_id=? AND id=? AND type=? AND is_read=0");
    $query->execute([$owner,$ref,$kind]);
    $notice=$query->fetch(PDO::FETCH_ASSOC);
    return $notice&&vp3_cloud_alert_notice_r7($notice)?$notice:null;
}

/** Join the native write. A rollback leaves nothing for the dispatcher to send.
 * No replay on enrollment, no implicit grants for a paired phone. */
function vp3_main_queue_v2(PDO $pdo,int $owner,string $kind,string $ref,int $now):bool
{
    // False is a privacy veto for every related target, including phone fallback.
    if(!vp3_cloud_alert_reference_r7($pdo,$owner,$kind,$ref))return false;
    if(vp3_main_bell_source_v2($kind)&&!vp3_main_bell_notice_v2($pdo,$owner,$kind,$ref))return false;
    if(!in_array($kind,['reminder','agent_post','image_ready','listening','youtube_play','playlist_play','opportunity'],true)
        &&!isset(vp3_main_notice_labels_v2()[$kind]))return true;
    if(!schema_metadata_table_exists($pdo,'vp3_main_pending_v2'))return true;
    $sql="INSERT INTO vp3_main_pending_v2(installation,kind,source_ref,created_epoch)
        SELECT s.installation,?,?,? FROM vp3_main_push_v1 s
        WHERE s.owner_user_id=? AND s.last_result<>'expired'";
    $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ?' ON DUPLICATE KEY UPDATE source_ref=vp3_main_pending_v2.source_ref'
        :' ON CONFLICT(installation,kind,source_ref) DO NOTHING';
    $q=$pdo->prepare($sql);
    $q->execute([$kind,$ref,$now,$owner]);
    if($q->rowCount())vp3_cloud_alert_wake_v1($pdo);
    // A subscribed owner phone does not require a desktop browser installation.
    try{
        require_once __DIR__.'/alert-targets-v4.php';
        require_once __DIR__.'/owner-phone-alerts-v1.php';
        vp3_owner_pwa_capture_v1($pdo,$owner,$kind,$ref,$now);
    }catch(Throwable $error){error_log('VP3 owner phone alert unavailable ('.get_class($error).').');}
    return true;
}

/** Resolve from authoritative state at selection and again inside the claim.
 * A target is a validated native reference, never a URL from a notification. */
function vp3_main_native_v2(PDO $pdo,array $row,array $pending,int $now):?array
{
    $owner=(int)$row['owner_user_id'];$kind=$pending['kind'];$ref=$pending['source_ref'];
    if((int)$pending['created_epoch']<=$now-3600)return null;
    if(in_array($kind,['agent_post','image_ready','listening','youtube_play','playlist_play','opportunity'],true)){
        require_once __DIR__.'/owner-alert-events-v3.php';
        return vp3_owner_native_alert_v3($pdo,$row,$kind,$ref,$now);
    }
    if($kind==='reminder'){
        require_once __DIR__.'/agent-task-controls-v1.php';
        if(!vp3_task_daily_ready_v2()||!preg_match('/^[a-f0-9]{32}$/D',$ref))return null;
        $e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE owner_user_id=? AND event_ref=?',[$owner,$ref]);
        if(!$e||!in_array($e['kind'],['due','followup'],true)||!vp3_task_daily_event_current_v2($pdo,$e,true,$now))return null;
        return ['body'=>$e['kind']==='due'?'Your reminder is due.':'Your reminder needs a follow-up.','reminder'=>$ref];
    }
    $label=vp3_main_notice_labels_v2()[$kind]??null;
    if(!$label||!ctype_digit($ref)||(int)$ref<1)return null;
    if(vp3_main_bell_source_v2($kind)){
        $notice=vp3_main_bell_notice_v2($pdo,$owner,$kind,$ref);
        if(!$notice)return null;
        if($kind==='github_update'&&($notice['source_type']??null)==='github_tracking_v1'&&isset($notice['body'])){
            // Only the public milestone may appear outside the private repository workspace.
            $state=explode('.',(string)$notice['body'],2)[0];
            if(in_array($state,['Checks passed','Checks need attention','Merged','Merge conflict','Review changes requested'],true))
                $label='GitHub · '.$state.'.';
        }
        return ['body'=>$label,'notice'=>(int)$ref];
    }
    require_once __DIR__.'/phone-notification-audit-v1.php';
    $n=vp3_phone_sql_v1($pdo,'SELECT n.*,d.device_name FROM vp3_phone_owner_notices_v1 n
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=n.owner_user_id AND d.id=n.device_id
        AND d.token_hash=n.credential_hash AND d.device_status=\'approved\' AND d.expires_at>?
        WHERE n.owner_user_id=? AND n.id=? AND n.kind=?',[$now,$owner,$ref,substr($kind,6)])->fetch(PDO::FETCH_ASSOC);
    if(!$n||str_starts_with($n['source_ref'],'chat:')||!vp3_phone_owner_notice_source_v1($pdo,$n,$now))return null;
    $who=!empty($row['allow_preview'])?vp3_phone_push_caption_v1($n['device_name'],40):'';
    $action=match($n['kind']){
        'stream'=>'started streaming',
        'location'=>'started sharing live location',
        'editor'=>str_starts_with($n['source_ref'],'recording:')?'submitted a camera recording':'submitted media for review',
        default=>vp3_phone_request_receipt_v1($pdo,$n,$now)['description']??match(true){
            str_starts_with($n['source_ref'],'capture:')=>'responded to a production assignment',
            str_starts_with($n['source_ref'],'project:')=>'sent a project update',
            default=>'responded to your request',
        }
    };
    return ['body'=>($who?:'Your connected phone').' '.$action.'.','phone'=>$n['notice_ref']];
}

function vp3_main_pending_remove_v2(PDO $pdo,array $item):void
{
    vp3_phone_sql_v1($pdo,'DELETE FROM vp3_main_pending_v2 WHERE installation=? AND kind=? AND source_ref=?',
        [$item['installation'],$item['kind'],$item['source_ref']]);
}

function vp3_main_next_native_v2(PDO $pdo,array $row,int $now):?array
{
    if(!schema_metadata_table_exists($pdo,'vp3_main_pending_v2'))return null;
    $items=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_main_pending_v2 WHERE installation=?
        ORDER BY created_epoch,kind,LENGTH(source_ref),source_ref LIMIT 24',[$row['installation']])->fetchAll(PDO::FETCH_ASSOC);
    if(!$items)return null;
    // A pending row can be restored independently of its previous attempt.
    // A confirmed rejection can retry. An accepted or uncertain attempt cannot.
    $proof=schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','source_ref')
        ?$pdo->prepare("SELECT 1 FROM vp3_main_receipts_v2 WHERE installation=? AND category=? AND source_ref=?
            AND outcome<>'retry' LIMIT 1"):null;
    // A scheduled scan may see a committed post before its producer queues it.
    $cursorProof=$proof&&schema_metadata_column_exists($pdo,'vp3_main_receipts_v2','message_id')
        ?$pdo->prepare("SELECT 1 FROM vp3_main_receipts_v2 WHERE installation=? AND category='chat'
            AND message_id=? AND outcome<>'retry' LIMIT 1"):null;
    foreach($items as $item){
        if($proof){
            $proof->execute([$row['installation'],$item['kind'],$item['source_ref']]);
            $sent=$proof->fetchColumn();$proof->closeCursor();
            if(!$sent&&$cursorProof&&$item['kind']==='agent_post'&&ctype_digit($item['source_ref'])){
                $cursorProof->execute([$row['installation'],(int)$item['source_ref']]);
                $sent=$cursorProof->fetchColumn();$cursorProof->closeCursor();
            }
            if($sent){vp3_main_pending_remove_v2($pdo,$item);continue;}
        }
        try{$data=vp3_main_native_v2($pdo,$row,$item,$now);}
        catch(RuntimeException $e){
            if($e instanceof PDOException||!in_array($e->getCode(),[401,403,404,409,410,422],true))throw $e;
            $data=null;
        }
        if($data)return [$item,$data];
        require_once __DIR__.'/alert-targets-v4.php';
        $reason=(int)$item['created_epoch']<=$now-3600?'expired':'source_unavailable';
        if($reason!=='expired'&&$item['kind']==='agent_post'&&ctype_digit($item['source_ref'])){
            $post=vp3_owner_post_v3($pdo,(int)$row['owner_user_id'],(int)$row['agent_id'],(int)$item['source_ref']);
            $reason=$post?'not_eligible':'outside_scope';
        }
        vp3_alert_target_v4($pdo,(int)$row['owner_user_id'],'main',$row['installation'],'',$item['kind'],$item['source_ref'],
            (int)$item['created_epoch'],$reason,$now);
        vp3_main_pending_remove_v2($pdo,$item);
    }
    return null;
}

/** Only saved assistant posts in the subscribed private Main Feed reach here.
 * Resolve private detail only after the appropriate source and recipient checks. */
function vp3_main_specialist_caption_v2(PDO $pdo,array $user,array $feed,array $post,array $context,int $now,bool $preview=false):?string
{
    require_once __DIR__.'/agent-notification-text-v1.php';
    if(!vp3_cloud_alert_fields_r7($context))return null;
    $source=$context['source']??'';
    $owner=(int)$user['id'];$cid=$feed['conversation_id'];$agent=$feed['agent_id'];
    if($source==='operator_callback_reminder'){
        require_once __DIR__.'/operator-callback-reminders-v1.php';
        $history=vp3_callback_reminder_history_v1($pdo,$user,$agent,$cid,$post,$context,$now,false);
        $card=json_decode($history['context_json'],true);
        if(($card['operator_brief']['reminder']??'')!=='due')return null;
        if(!$preview)return 'It’s time to return a call.';
        $group=$card['operator_brief']['items'][0];
        $attempts=(int)$group['attempts'];
        return vp3_alert_lines_v1('Operator',['Call back '.$group['caller'], $attempts.' missed call'.($attempts===1?'':'s')]);
    }
    if($source==='specialist_event_v1'){
        if(!schema_metadata_table_exists($pdo,'vp3_specialist_events_v1')||!is_int($context['specialist_event_id']??null))return null;
        $event=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_specialist_events_v1
            WHERE id=? AND owner_id=? AND agent_id=? AND chat_id=? AND message_id=? AND state IN ('posted','recovered')",
            [$context['specialist_event_id'],$owner,$agent,$cid,$post['id']])->fetch(PDO::FETCH_ASSOC);
        if(!$event||$event['kind']==='test')return null;
        require_once __DIR__.'/specialist-events-v1.php';
        try{
            vp3_specialist_event_scope_v1($pdo,$event);
            if(vp3_owner_interruption_v6($event)&&!vp3_owner_alert_current_v6($pdo,$event,$user,$now))return null;
            if($event['kind']==='assignment'&&!vp3_specialist_event_task_v1($pdo,$event))return null;
        }catch(RuntimeException $e){
            if($e instanceof PDOException||!in_array($e->getCode(),[401,403,404,410],true))throw $e;
            return null;
        }
        $label=vp3_specialist_catalog_v1()[$event['specialist']]['label']??'OB1';
        if($preview&&$event['state']==='posted'&&vp3_owner_interruption_v6($event)){
            $line=match($event['kind']){
                'ob1_adjustment'=>vp3_ob1_advice_current_v4($pdo,$event,$user,true),
                'report_decision'=>vp3_attention_text_v8($pdo,$event,$user,$now),
                'opportunity'=>vp3_alert_opportunity_v1($pdo,$event,$user),
            };
            if(!$line)return null;
            return vp3_alert_lines_v1($label,[$line]);
        }
        return match($event['kind']){
            'report_decision'=>$label.' has a time-sensitive decision for you.',
            'ob1_adjustment'=>'A time-sensitive schedule adjustment needs review.',
            'opportunity'=>$label.' has a high-priority opportunity for you.',
            'assignment'=>'You have a new production assignment.',
            'finding_due'=>$label.' has a finding due for review.',
            'budget'=>'An advertising budget needs review.',
            default=>null,
        };
    }
    if(in_array($source,['personal_trial_v1','specialist_review_v1','agent_initiative_reminder'],true)){
        require_once __DIR__.'/specialist-events-v1.php';
        $role=$context['specialist']??$context['initiative_reminder']['specialist']??'';
        $label=is_string($role)?(vp3_specialist_catalog_v1()[$role]['label']??null):null;
        if(!$label)return null;
        $access=vp3_specialist_runtime_access_v1($pdo,$user,$role);
        if(empty($access['allowed'])||empty($access['ready']))return null;
        if($source==='agent_initiative_reminder'){
            $origin=$context['initiative_reminder']['message_id']??null;
            if(!is_int($origin)||$origin>=(int)$post['id'])return null;
            $prior=vp3_phone_sql_v1($pdo,'SELECT id,role,user_id,context_json FROM chat_messages WHERE conversation_id=? AND id=?',
                [$cid,$origin])->fetch(PDO::FETCH_ASSOC);
            $meta=json_decode((string)($prior['context_json']??''),true);
            if(($meta['source']??'')!=='agent_initiative')return null;
            $previous=vp3_main_specialist_caption_v2($pdo,$user,$feed,$prior,$meta,$now,$preview);
            return $previous?vp3_alert_lines_v1('Follow-up',[$previous]):null;
        }
        return $label.($source==='personal_trial_v1'?' has a trial update for you.':' has a suggested change for review.');
    }
    if($source==='agent_initiative'){
        require_once __DIR__.'/agent-review-access-v8.php';
        return vp3_review_push_v8($pdo,$user,$feed,$post,$context,$preview);
    }
    return match($source){
        'phone_feed_reference'=>'A call update is ready.',
        'agent_initiative_morning_brief'=>'Your morning briefing is ready.',
        'advertising_budget_notice'=>'An advertising budget needs review.',
        'agent_coding_canvas'=>'A Canvas draft is ready to review.',
        'music_folder_review_v1'=>'A new song is ready for review.',
        'agent_curiosity_activity'=>'Your next learning activity is ready.',
        'improvement_review_v1'=>'An agent improvement is ready for review.',
        default=>null,
    };
}
