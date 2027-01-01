<?php
declare(strict_types=1);
require_once __DIR__.'/private-alert-policy-r7.php';

/** Canonical sources for PS5C.4. A paired phone is never a general owner inbox.
 * These reads run under the delivery core's owner/device locks. They neither
 * create a Chat thread nor grant access to contacts, voicemail or another phone.
 */
function vp3_phone_push_source_target_v1(PDO $pdo,array $d,array $source,int $now,bool $opening=false):?array
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now
        ||!is_int($source['expires_epoch']??null)||($source['expires_epoch']<=$now && !($opening&&in_array($source['type']??null,['agent_item','draft_bundle','owner_notice'],true))))return null;
    if(!vp3_cloud_alert_fields_r7($source)||vp3_home_alert_kind_r7((string)($source['id']??'')))return null;
    $type=$source['type']??null;$id=$source['id']??null;$revision=$source['revision']??null;
    if($type==='owner_feed'||($type==='test'&&isset($source['grant_id']))){
        require_once __DIR__.'/owner-phone-alerts-v1.php';
        if($revision!==1||!vp3_owner_pwa_caption_v1($pdo,$d,$source,$now,false))return null;
        return ['tab'=>$type==='test'?'info':'main_feed'];
    }
    if($type==='shared_list'){
        require_once __DIR__.'/agent-task-controls-v1.php';
        $target=vp3_task_ft_push_target_v4($pdo,$d,$source,$now);
        if($target||!schema_metadata_table_exists($pdo,'agent_place_list_phone_v1'))return $target;
        require_once __DIR__.'/trip-list-suggestions-v1.php';
        return vp3_trip_list_push_target_v1($pdo,$d,$source,$now);
    }
    if($type==='task_reminder'){
        require_once __DIR__.'/owner-phone-alerts-v1.php';
        if(!$opening&&vp3_owner_pwa_handles_v1($pdo,$d,'reminder',(string)$id))return null;
        require_once __DIR__.'/task-reminder-followthrough-v2.php';
        return vp3_task_daily_push_target_v2($pdo,$d,$source,$now);
    }
    if($type==='mix_review'){
        require_once __DIR__.'/phone-agent-workspace-v1.php';
        require_once __DIR__.'/stem-mastering.php';
        return stem_master_target($pdo,$d,$source,$now);
    }
    if($type==='capture_task'){
        if(!vp3_production_ready_v1($pdo)||!is_string($id)||preg_match('/^[a-f0-9]{32}$/D',$id)!==1||!is_int($revision))return null;
        try{$t=vp3_production_row_v1($pdo,(int)$d['owner_user_id'],'task',$id);vp3_production_task_grant_v1($pdo,$d,$t,false);return (int)$t['revision']===$revision?['tab'=>'editor','assignment_ref'=>$id]:null;}
        catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404,409],true))throw $e;return null;}
    }
    if($type==='media_review'){
        if(!is_string($id)||preg_match('/^[a-f0-9]{32}$/D',$id)!==1||!is_int($revision))return null;
        require_once __DIR__.'/phone-media-review-v1.php';
        try{$current=vp3_phone_media_review_holder_source_v1($pdo,$d,$id);
            $request=vp3_phone_media_review_request_v1($pdo,(int)$d['owner_user_id'],(int)$current['row']['asset_id']);
            if($request&&$request['state']==='pending'&&((int)$request['editor_revision']!==vp3_phone_editor_view_v1($pdo,$d)['revision']||(int)$request['expires_epoch']<=$now))return null;
            return (int)$current['row']['revision']===$revision?['tab'=>'editor','media_review_ref'=>$id]:null;
        }catch(RuntimeException $e){if(!in_array($e->getCode(),[403,404,409,503],true))throw $e;return null;}
    }
    if($type==='owner_notice')return vp3_phone_owner_notice_current_v1($pdo,$d,$source,$now)?['tab'=>'owner','notice_ref'=>$id]:null;
    if($type==='approval'){
        if(!vp3_phone_notification_ready_v1($pdo))return null;
        $p=vp3_phone_notification_preference_v1($pdo,$d);
        return !empty($p['enabled'])&&($p['approval_ref']??null)===$id&&$revision===1&&is_string($p['credential_hash']??null)&&hash_equals($d['token_hash'],$p['credential_hash'])?['tab'=>'info']:null;
    }
    if($type==='test')return is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id)===1&&$revision===1?['tab'=>'info']:null;
    if($type==='draft_bundle'){
        require_once __DIR__.'/phone-agent-workspace-v1.php';
        require_once __DIR__.'/phone-draft-bundles-v1.php';
        return vp3_phone_draft_bundle_target_v1($pdo,$d,$source,$now,$opening);
    }
    if($type==='agent_item'){
        require_once __DIR__.'/phone-agent-workspace-v1.php';
        // This opaque navigation target never grants private content access.
        // The owner-only workspace API independently requires the real session.
        return vp3_phone_agent_workspace_push_current_v1($pdo,$d,$source,$now,$opening)
            ?['tab'=>'agent','item_ref'=>$id]:null;
    }
    if($type==='private_chat'){
        if(!is_string($id)||preg_match('/^[1-9][0-9]{0,18}$/D',$id)!==1||$revision!==1)return null;
        require_once __DIR__.'/paired-phone-agent-v1.php';
        if(!vp3_paired_phone_ready_v1($pdo))return null;
        $q=vp3_phone_sql_v1($pdo,'SELECT t.request_id,t.agent_id,t.conversation_id FROM vp3_paired_phone_owner_replies_v1 o
            JOIN vp3_paired_phone_turns_v1 t ON t.user_message_id=o.phone_message_id
            JOIN vp3_paired_phone_threads_v1 b ON b.owner_user_id=t.owner_user_id AND b.device_id=t.device_id
                '.vp3_paired_phone_origin_sql_v1($pdo).' JOIN chat_conversations tc ON tc.id=t.conversation_id AND tc.user_id=t.owner_user_id AND COALESCE(tc.user_agent_id,0)=t.agent_id
            JOIN chat_messages m ON m.id=o.owner_message_id AND m.user_id=t.owner_user_id AND m.conversation_id=t.conversation_id
            WHERE o.owner_message_id=? AND t.owner_user_id=? AND t.device_id=?',[$id,(int)$d['owner_user_id'],$d['id']]);
        $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$row)$row=vp3_phone_outbound_v1($pdo,$d,(int)$id);
        if(!$row||!vp3_phone_camera_scope_v1($pdo,(int)$d['owner_user_id'],(int)$row['agent_id'],(int)$row['conversation_id']))return null;
        return ['tab'=>'chat','request_id'=>$row['request_id']];
    }
    if($type==='location_visit'){
        if(!$d['allow_location'])return null;
        if(!is_string($id)||preg_match('/^[a-f0-9]{32}$/D',$id)!==1||!is_int($revision)||!vp3_phone_checkin_ready_v1($pdo))return null;
        $found=vp3_phone_sql_v1($pdo,"SELECT 1 FROM vp3_phone_checkins_v1 WHERE owner_user_id=? AND device_id=? AND visit_id=? AND version=? AND generation=? AND ended_epoch IS NOT NULL AND reason='left_area'",[(int)$d['owner_user_id'],$d['id'],$id,$revision,(int)$d['generation']])->fetchColumn();
        return $found?['tab'=>'location']:null;
    }
    if($type==='owner_location'){
        if(!is_string($id)||preg_match('/^[a-f0-9]{32}$/D',$id)!==1||$revision!==1||!vp3_phone_owner_location_ready_v1($pdo))return null;
        $r=vp3_phone_owner_location_row_v1($pdo,$d);
        return $r&&$r['share_ref']===$id&&$r['state']==='active'&&hash_equals($d['token_hash'],$r['credential_hash'])&&(int)$r['expires_epoch']>$now&&((int)$r['ends_epoch']===0||(int)$r['ends_epoch']>$now)?['tab'=>'location']:null;
    }
    if($type==='owner_arrival')return vp3_phone_owner_arrival_source_v1($pdo,$d,$source,$now)?['tab'=>'location']:null;
    if($type==='owner_trip')return vp3_phone_owner_trip_source_v1($pdo,$d,$source,$now)?['tab'=>'location']:null;
    if($type==='owner_trip_delay')return vp3_phone_trip_delay_source_minutes_v1($pdo,$d,$source,$now)!==null?['tab'=>'location']:null;
    if($type==='owner_trip_eta')return vp3_phone_trip_eta_alert_source_v1($pdo,$d,$source,$now)!==null?['tab'=>'location']:null;
    if($type==='owner_trip_dest')return vp3_phone_trip_destination_source_v1($pdo,$d,$source,$now)?['tab'=>'location']:null;
    if($type==='owner_trip_here')return vp3_phone_trip_here_source_v1($pdo,$d,$source,$now)?['tab'=>'location']:null;
    if($type==='agent_request'){
        if(!is_string($id)||preg_match('/^[a-f0-9]{32}$/D',$id)!==1||!is_int($revision)||$revision<1
            ||!vp3_phone_communication_ready_v1($pdo)||!vp3_phone_information_ready_v1($pdo))return null;
        $p=vp3_phone_communication_row_v1($pdo,$d);
        if(!vp3_phone_information_allowed_v1($p)||(int)$p['revision']!==$revision)return null;
        $wake=(int)($source['wake_revision']??0);
        if($wake>VP3_WORK_WAKE_V1){
            $data=vp3_work_event_v1($pdo,(int)$d['owner_user_id'],$d['id'],$id.':'.($wake-VP3_WORK_WAKE_V1),$now);
            if(!$data)return null;
            [$row,$event]=$data;
            $valid=match($event['type']){
                'approved'=>$row['work_stage']==='approved',
                'answer'=>!$row['work_question']&&vp3_work_live_v1($row,$now),
                'check'=>vp3_work_live_v1($row,$now)&&vp3_dispatch_current_v1($pdo,$row)&&(int)$row['work_revision']===$event['revision'],
                'reminder','overdue','reschedule','extended','refused'=>(int)$row['work_revision']===$event['revision']&&vp3_work_live_v1($row,$now)&&vp3_work_task_open_v1($pdo,$row),
                default=>false
            };
            return $opening||$valid?['tab'=>'requests','exchange_id'=>$id]:null;
        }
        if(in_array($wake,[VP3_REQUEST_REVIEW_WAKE+1,VP3_REQUEST_REVIEW_WAKE+2],true)){
            if(!vp3_request_thread_runtime_ready_v1($pdo))return null;
            $review=vp3_phone_sql_v1($pdo,"SELECT response_review FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=?
                AND exchange_id=? AND profile_id=? AND profile_revision=? AND state='completed' AND created_epoch>?",
                [$d['owner_user_id'],$d['id'],$id,$p['profile_id'],$revision,$now-VP3_PHONE_INFO_RETENTION_V1])->fetchColumn();
            return $review&&($opening||(int)$review===$wake-VP3_REQUEST_REVIEW_WAKE)?['tab'=>'requests','exchange_id'=>$id]:null;
        }
        $q=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?
            AND profile_id=? AND profile_revision=? AND expires_epoch>?",
            [(int)$d['owner_user_id'],$d['id'],$id,$p['profile_id'],$revision,$now]);
        $request=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if (!$request||($request['work_stage']??'')==='withdrawn') return null;
        if(!empty($request['work_id'])&&in_array($request['state'],['pending','accepted'],true)&&!vp3_dispatch_current_v1($pdo,$request))return null;
        if ($request['state']==='pending' && (int)$request['version']===(int)($source['wake_revision']??1)) return ['tab'=>'requests','exchange_id'=>$id];
        // Opening the exact request shows its current status. Only a pending request can generate an alert.
        return $opening && in_array($request['state'],['pending','accepted','completed','acknowledged','declined','canceled'],true)
            ? ['tab'=>'requests','exchange_id'=>$id] : null;
    }
    return null;
}

function vp3_phone_push_source_current_v1(PDO $pdo,array $d,array $source,int $now):bool
{return vp3_phone_push_source_target_v1($pdo,$d,$source,$now)!==null;}

/** Bounded plain text for the operating system's notification surface. */
function vp3_phone_push_caption_v1(string $text,int $limit):string
{
    $text=trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u',' ',strip_tags($text))??'');
    return mb_strlen($text)>$limit?mb_substr($text,0,$limit-1).'…':$text;
}

function vp3_phone_lock_screen_mode_v1(array $d): string
{
    return ($d['lock_screen_binding']??null)===($d['token_hash']??'') && in_array($d['lock_screen_mode']??null,['action','preview','private'],true)
        ? $d['lock_screen_mode'] : 'preview';
}

function vp3_phone_lock_screen_agent_v1(PDO $pdo,int $owner): string
{
    $name='';
    if (schema_metadata_column_exists($pdo,'user_agents','is_default')) {
        $name=(string)vp3_phone_sql_v1($pdo,"SELECT display_name FROM user_agents WHERE owner_user_id=? AND is_active=1 AND is_default=1 AND agent_role<>'platform_admin' ORDER BY id LIMIT 1",[$owner])->fetchColumn();
    }
    return vp3_phone_push_caption_v1($name,40) ?: (function_exists('system_agent_name') ? vp3_phone_push_caption_v1(system_agent_name(),40) : '') ?: 'Your agent';
}

/** The first element describes the event. Only an authorized preview may add a second, private excerpt. */
function vp3_phone_action_caption_v1(string $kind,string $actor): array
{
    return match ($kind) {
        'photo_request'=>[$actor.' has requested a photo'],
        'file_request'=>[$actor.' has requested a file'],
        'file_share'=>[$actor.' shared a file'],
        'update'=>[$actor.' sent a message in Requests'],
        'question'=>[$actor.' asked a question'],
        'availability'=>[$actor.' asked about your availability'],
        'task'=>[$actor.' sent a task request'],
        'shopping_watch'=>[$actor.' has a shopping update'],
        'gmail_arrival'=>['New email in Gmail'],
        'gmail_draft'=>[$actor.' prepared an email draft'],
        'gmail_attention'=>[$actor.' flagged an email'],
        'sponsored_ad'=>[$actor.' sent a sponsored ad'],
        'agent_result'=>[$actor.' posted a result in Agent Chat'],
        'image'=>[$actor.' finished generating an image'],
        'canvas'=>[$actor.' updated a canvas'],
        'private_chat'=>[$actor.' replied'],
        'task_reminder'=>[$actor.' sent a task reminder'],
        default=>throw new RuntimeException('Unsupported notification action.',409),
    };
}

/** Requires the same live workspace grant as opening the item. */
function vp3_phone_agent_item_caption_v1(PDO $pdo,array $scope,string $ref,string $mode): array
{
    $item=vp3_phone_agent_workspace_item_v1($pdo,$scope,$ref)['item'];
    $actor=vp3_phone_push_caption_v1((string)($scope['agent']['name']??''),40)?:'Your agent';
    $caption=vp3_phone_action_caption_v1($item['source_kind'],$actor);
    if ($mode==='preview') {
        if ($item['source_kind']==='gmail_arrival' && $item['priority']==='important') {
            $caption[0]='Priority email in Gmail';
        }
        $details=implode(' · ',array_filter([$item['title'],$item['summary']],static fn($text)=>trim($text)!==''));
        if ($details!=='') $caption[1]=$details;
    }
    return $caption;
}

/** Only call after validating the event against this device's current Inbox grant. */
function vp3_phone_push_inbox_sender_v1(PDO $pdo,array $device,string $fallback):string
{
    $owner=(int)$device['owner_user_id'];
    $grant=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$device['id']);
    if(!is_array($grant)||!isset($grant['selected_agent_id']))return $fallback;
    // Resolve the approved Inbox, including an original Main Feed, by ID.
    $id=(int)$grant['selected_agent_id'];
    $agent=vp3_phone_agent_workspace_agent_v1($pdo,$owner,$id);
    return vp3_phone_push_caption_v1($agent['name'],40) ?: 'Your agent';
}

/** A place suggestion and a task change use the same list route, with different actions. */
function vp3_phone_push_list_caption_v1(PDO $pdo,array $device,string $id,array $target,int $now,string $mode):array
{
    $detail='';
    if(!isset($target['shared_task_id'])){
        if($mode==='preview'){
            [,,,$list]=vp3_task_phone_grant_v3($pdo,$device,$target['shared_list_ref']);
            $detail=$list['title'];
        }
        return ['A shared list is ready for this trip',$detail];
    }
    $event=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE owner_user_id=? AND event_ref=?',
        [(int)$device['owner_user_id'],$id]);
    $action=match($event['kind']){
        'assigned'=>'You were assigned a shared task','unassigned'=>'A shared task was unassigned',
        'overdue'=>'A shared task is overdue','urgent'=>'A shared task needs urgent attention',
        'reminder_due'=>'Your shared task reminder is due','reminder_requested'=>'A task reminder was requested',
        'accepted'=>'A shared task was accepted','completed'=>'A shared task was completed',
        'blocked'=>'A shared task is blocked','reopened'=>'A shared task was reopened',
        'reply'=>'Someone replied about a shared task',default=>'A shared task changed',
    };
    if($mode==='preview'){
        [,,$list,$task]=vp3_task_ft_event_source_v4($pdo,$event,$now);
        $detail=$task['title'].' · '.$list['title'];
    }
    return [$action,$detail];
}

/** A background PWA can identify its active subscription even when the browser omits the pairing cookie. */
function vp3_phone_push_background_action_v1(PDO $pdo,array $input,int $now):array
{
    $ref=$input['event_ref']??null;
    $proof=vp3_phone_push_decode_v1($input['proof']??null,32);
    vp3_phone_push_delivery_need_v1(count($input)===2&&is_string($ref)&&preg_match('/^[a-f0-9]{32}$/D',$ref)&&$proof!==null,422);
    $event=vp3_phone_push_delivery_event_v1($pdo,$ref);
    vp3_phone_push_delivery_need_v1($event!==null,404);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$event,$ref,$proof,$now):array{
        $ctx=vp3_phone_push_delivery_context_v1($pdo,(int)$event['owner_user_id'],$event['device_id'],$now);
        vp3_phone_push_delivery_need_v1(vp3_phone_push_delivery_bound_v1($event,$ctx),404);
        $saved=json_decode(ai_decrypt_secret_with_key($ctx['subscription']['subscription_cipher'],$ctx['key']),true,16,JSON_THROW_ON_ERROR);
        $sub=vp3_phone_push_parse_v1($saved['subscription']??null,$now);
        $key=vp3_phone_push_decode_v1($sub['keys']['auth'],16);
        vp3_phone_push_delivery_need_v1(hash_equals($event['payload_hash'],hash('sha256',json_encode($sub,JSON_THROW_ON_ERROR)))
            &&$key!==null&&hash_equals(hash_hmac('sha256','vp3-phone-action-preview-v1:'.$ref,$key,true),$proof),404);
        return vp3_phone_push_bound_caption_v1($pdo,$ctx['device'],$event,$now);
    });
}

/** Only agent activities with a dedicated owner grant can carry detail without
 * the holder cookie. Revalidate the grant, device mode and source inside the same lock.
 * Paired Inbox, direct messages and other events still require the holder for excerpts. */
function vp3_phone_push_bound_caption_v1(PDO $pdo,array $device,array $event,int $now):array
{
    $ownerActivity=$event['source_type']==='owner_feed'&&!empty($event['source_grant_id'])
        &&in_array(explode(':',$event['source_id'],2)[0],
            ['agent_post','image_ready','opportunity','listening','youtube_play','playlist_play'],true);
    return vp3_phone_push_activity_preview_v1($pdo,$device,['event_ref'=>$event['event_ref']],$now,'',!$ownerActivity);
}

/** Verify the current recipient and source again before showing details on a locked phone. */
function vp3_phone_push_activity_preview_v1(PDO $pdo,array $d,array $input,int $now,string $token,bool $actionOnly=false):array
{
    $ref=$input['event_ref']??null;
    vp3_phone_push_delivery_need_v1(count($input)===1&&is_string($ref)&&preg_match('/^[a-f0-9]{32}$/D',$ref)===1);
    $empty=['trip_delay_minutes'=>null,'trip_eta_arrival_epoch'=>null];
    if($d['device_status']!=='approved'||!vp3_phone_push_delivery_ready_v1($pdo))return $empty;
    try{
        [$event,$current]=vp3_phone_push_delivery_bound_event_v1($pdo,$d,$ref,$now);
        // A repeat delivery can arrive after the original worker has already exited.
        if((int)$event['client_observed_epoch']>0 || (int)$event['opened_epoch']>0)$empty['already_seen']=true;
        $source=vp3_phone_push_delivery_event_source_v1($event);
        if(!vp3_cloud_alert_fields_r7($source)||vp3_home_alert_kind_r7($source['id']))return ['preview_result'=>'unavailable'];
        $type=$source['type'];
        $mode=vp3_phone_lock_screen_mode_v1($current);
        if ($mode==='private') {
            // A hidden-details notice still discloses that an event happened.
            return $empty+['preview_result'=>vp3_phone_push_source_current_v1($pdo,$current,$source,$now)
                ?'private':'unavailable'];
        }
        if ($actionOnly) $mode='action';
        $owner=(int)$current['owner_user_id'];
        if($type==='owner_feed'||($type==='test'&&isset($source['grant_id']))){
            require_once __DIR__.'/owner-phone-alerts-v1.php';
            $caption=vp3_owner_pwa_caption_v1($pdo,$current,$source,$now,$mode==='preview');
            if(!$caption)return $empty+['preview_result'=>'unavailable'];
            return ['activity_preview'=>$caption,'already_seen'=>!empty($empty['already_seen'])];
        }
        $sender=vp3_phone_lock_screen_agent_v1($pdo,$owner);
        $empty['sender_name']=$sender;
        if($type==='owner_trip_delay'){
            $empty['trip_delay_minutes']=vp3_phone_trip_delay_source_minutes_v1($pdo,$current,$source,$now);
            if ($empty['trip_delay_minutes']===null) return $empty;
            if ($mode==='action') return ['activity_preview'=>['title'=>$sender,'body'=>'Running about '.$empty['trip_delay_minutes'].' minutes late.'],'already_seen'=>!empty($empty['already_seen'])];
            return $empty+['sender_name'=>$sender];
        }
        if($type==='owner_trip_eta'){
            $empty['trip_eta_arrival_epoch']=vp3_phone_trip_eta_alert_source_v1($pdo,$current,$source,$now);
            if ($empty['trip_eta_arrival_epoch']===null) return $empty;
            if ($mode==='action') return ['activity_preview'=>['title'=>$sender,'body'=>'The estimated arrival time for your shared trip changed.'],'already_seen'=>!empty($empty['already_seen'])];
            return $empty+['sender_name'=>$sender];
        }
        $target=vp3_phone_push_source_target_v1($pdo,$current,$source,$now);
        if(!$target)return $empty+['preview_result'=>'unavailable'];
        if(in_array($type,['agent_item','draft_bundle','task_reminder','owner_notice'],true)){
            $sender=vp3_phone_push_inbox_sender_v1($pdo,$current,$sender);
            $empty['sender_name']=$sender;
        }
        $id=$source['id'];
        $ownerName=vp3_phone_push_caption_v1(vp3_phone_account_v1($pdo,$owner,false),40);
        $caption=match($type){
            'test'=>['Your test notification reached this phone'],
            'approval'=>[$ownerName.' approved this phone'],
            'location_visit'=>['You left the shared area'],
            'owner_location'=>[$ownerName.' shared their location'],
            'owner_arrival'=>[$ownerName.' has arrived'],
            'owner_trip_dest'=>[$ownerName.' changed the trip destination'],
            'owner_trip_here'=>[$ownerName.' says “I’m here”'],
            'shared_list'=>vp3_phone_push_list_caption_v1($pdo,$current,$id,$target,$now,$mode),
            'mix_review'=>[match(stem_soundbase_query($pdo,'SELECT goal FROM stem_master_reviews WHERE review_id=?',[$id])->fetchColumn()){
                'passages'=>'A private mix review is ready. Compare each passage and send your choices',
                'revision'=>'A revised passage is ready. Compare A and B and send your feedback',
                default=>'Three private mixes are ready. Tap to compare A, B and C'
            }],
            'capture_task'=>['You have a production assignment',
                $mode==='preview'?vp3_production_row_v1($pdo,$owner,'task',$id)['title']:''],
            default=>null,
        };
        if ($type==='draft_bundle'){
            $count=count($target['item_refs']);
            $caption=[$count.' email '.($count===1?'draft':'drafts').' ready'];
        } elseif ($type==='agent_request') {
            $request=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?',[$owner,$current['id'],$id])->fetch(PDO::FETCH_ASSOC);
            if (!$request) return $empty;
            $caption=vp3_phone_action_caption_v1($request['kind'],$ownerName);
            if(($source['wake_revision']??0)>VP3_WORK_WAKE_V1){
                $event=vp3_work_event_v1($pdo,$owner,$current['id'],$id.':'.($source['wake_revision']-VP3_WORK_WAKE_V1),$now)[1]??null;
                if(!$event)return $empty;
                $caption[0]=match($event['type']){
                    'overdue'=>'Task overdue · Please send an update','reminder'=>'Task check-in · Please report your progress',
                    default=>$ownerName.' '.vp3_work_event_label_v1($event['type'])
                };
                if($request['work_stage']==='offered'&&in_array($event['type'],['reminder','overdue'],true))
                    $caption[0]=$event['type']==='overdue'?'Open offer overdue · Claim it if available':'Task still available · Claim it if you can help';
                if($event['note']!=='')$request['message']=$event['note'];
            }elseif(!empty($request['response_review']))$caption[0]=$ownerName.((int)$request['response_review']===2?' marked your request resolved':' confirmed receipt of your response');
            elseif(!empty($source['wake_revision']))$caption[0]='Reminder · '.$caption[0];
            elseif(($request['work_stage']??'')==='offered')$caption[0]=$ownerName.' offered a shared task · Claim it if available';
            elseif(!empty($request['work_id']))$caption[0]=$ownerName.' assigned you a task';
            elseif(!empty($request['thread_root']))$caption[0]='Follow-up · '.$caption[0];
            if ($mode==='preview' && trim($request['message'])!=='') $caption[1]=$request['message'];
        } elseif ($type==='private_chat') {
            $caption=vp3_phone_action_caption_v1('private_chat',$ownerName);
            if ($mode==='preview') {
                $message=(string)vp3_phone_sql_v1($pdo,'SELECT message FROM vp3_paired_phone_owner_replies_v1 WHERE owner_message_id=?',[$id])->fetchColumn();
                if($message==='')$message=vp3_phone_outbound_v1($pdo,$d,(int)$id)['body']??'';
                $first=preg_split('/\R/u',trim($message),2)[0]??'';
                if (vp3_phone_push_caption_v1($first,160)!=='') $caption[1]=$first;
            }
        }elseif($type==='owner_notice'){
            $notice=vp3_phone_sql_v1($pdo,'SELECT n.*,d.device_name FROM vp3_phone_owner_notices_v1 n JOIN vp3_phone_devices_v1 d ON d.owner_user_id=n.owner_user_id AND d.id=n.device_id WHERE n.owner_user_id=? AND n.notice_ref=?',[$owner,$id])->fetch(PDO::FETCH_ASSOC);
            if (!$notice) return $empty;
            $phoneName=vp3_phone_push_caption_v1($notice['device_name'],40);
            $caption=match ($notice['kind']) {
                'response'=>match (true) {
                    str_starts_with($notice['source_ref'],'chat:')=>[$phoneName.' sent a Phone Chat message'],
                    str_starts_with($notice['source_ref'],'capture:')=>[$phoneName.' responded to a production assignment'],
                    default=>[$phoneName.' responded to your request'],
                },
                'editor'=>[$phoneName.(str_starts_with($notice['source_ref'],'recording:')?' submitted a camera recording':' submitted media to the editor')],
                'stream'=>[$phoneName.' started streaming'],
                'location'=>[$phoneName.' started sharing live location'],
                default=>null,
            };
            if(in_array($notice['kind'],['listening','youtube_play','playlist_play','opportunity'],true)){
                require_once __DIR__.'/owner-alert-events-v3.php';
                $activity=vp3_owner_activity_current_v3($pdo,$notice,$now,$mode==='preview');
                if(!$activity)return $empty;
                $caption=[rtrim($activity['body'],'.')];
            }
            $take=vp3_phone_assignment_submission_v1($pdo,$notice);
            if ($mode==='preview' && ($notice['kind']==='response' || $take)) {
                try {
                    vp3_phone_agent_workspace_scope_v1($pdo,function_exists('current_user')?current_user():null,$token,$current['id'],true,$now);
                } catch (RuntimeException $error) {
                    if ($error instanceof PDOException || !in_array($error->getCode(),[401,403],true)) throw $error;
                    $mode='action';
                }
            }
            if ($take) {
                $media=$take['media_type']==='photo'?'a photo':'a video';
                $task=$mode==='preview'?'“'.vp3_phone_push_caption_v1($take['title'],50).'”':'your production assignment';
                $caption=[$phoneName.' submitted '.$media.' for '.$task];
            } elseif ($notice['kind']==='response' && str_starts_with($notice['source_ref'],'project:')){
                $data=vp3_project_signal_source_v1($pdo,$owner,$notice['device_id'],substr($notice['source_ref'],8),$now);
                if(!$data)return $empty;
                $caption=[$data['action'].' for '.$phoneName,$mode==='preview'?$data['summary']:''];
            } elseif ($notice['kind']==='response' && str_starts_with($notice['source_ref'],'work:')){
                $data=vp3_work_event_v1($pdo,$owner,$notice['device_id'],substr($notice['source_ref'],5),$now);
                if(!$data)return $empty;
                [$row,$event]=$data;
                if($event['type']==='extension'&&(vp3_work_extension_v1($row,$now)['revision']??null)!==$event['revision'])return $empty;
                $caption=[$phoneName.' '.vp3_work_event_label_v1($event['type']).' · #'.substr($row['exchange_id'],0,8),
                    $mode==='preview'?($event['note']?:$row['message']):''];
            } elseif ($notice['kind']==='response' && preg_match('/^[a-f0-9]{32}:/D',$notice['source_ref'])) {
                $receipt=vp3_phone_request_receipt_v1($pdo,$notice,$now);
                if (!$receipt) return $empty+['preview_result'=>'unavailable'];
                $action=$phoneName.' '.$receipt['description'];
                $requestLabel=$mode==='preview'?'“'.vp3_phone_push_caption_v1($receipt['request'],50).'”':'#'.substr($receipt['exchange_id'],0,8);
                $caption=[$action.' · '.$requestLabel,$mode==='preview'?$receipt['answer']:''];
            } elseif ($notice['kind']==='response' && str_starts_with($notice['source_ref'],'capture:')) {
                $event=vp3_phone_sql_v1($pdo,'SELECT e.label,e.note,t.title FROM vp3_production_events_v1 e JOIN vp3_production_tasks_v1 t
                    ON t.id=e.task_id AND t.owner_user_id=e.owner_user_id WHERE e.owner_user_id=? AND e.device_id=? AND e.id=?',
                    [$owner,$notice['device_id'],substr($notice['source_ref'],8)])->fetch(PDO::FETCH_ASSOC);
                if (!$event) return $empty;
                $verb=match($event['label']){'accepted'=>'accepted','declined'=>'declined','question'=>'asked about',default=>'responded to'};
                $task=$mode==='preview'?'“'.vp3_phone_push_caption_v1($event['title'],50).'”':'a production assignment';
                $caption=[$phoneName.' '.$verb.' '.$task,$mode==='preview'?$event['note']:''];
            } elseif ($notice['kind']==='response' && $mode==='preview' && str_starts_with($notice['source_ref'],'chat:')) {
                $caption[1]=(string)vp3_phone_sql_v1($pdo,'SELECT message FROM vp3_paired_phone_turns_v1
                    WHERE owner_user_id=? AND device_id=? AND user_message_id=?',[$owner,$notice['device_id'],substr($notice['source_ref'],5)])->fetchColumn();
            }
        }elseif($type==='media_review'){
            $review=vp3_phone_media_review_holder_source_v1($pdo,$current,$id);
            $view=vp3_phone_media_review_view_v1($pdo,$owner,$review['source'],$review['row'],true,false);
            $caption=['Media review · '.str_replace('_',' ',$view['state']),$mode==='preview'?$view['title']:''];
        }elseif($type==='owner_trip'){
            $trip=vp3_phone_owner_trip_event_row_v1($pdo,$current,$id);
            $body=match($trip['state']??''){'on_my_way'=>$ownerName.' is on the way','nearby'=>$ownerName.' is nearby','arrived'=>$ownerName.' has arrived','ended'=>'The shared trip has ended',default=>null};
            if($body)$caption=[$body];
        }elseif($type==='agent_item'||$type==='task_reminder'){
            // The target already verified the current notification grant, source and recipient.
            // A category can be shown while signed out. Excerpts require the normal workspace scope.
            $kind=$type==='task_reminder'?'task_reminder':vp3_phone_sql_v1($pdo,
                'SELECT source_kind FROM vp3_phone_agent_items_v1 WHERE owner_user_id=? AND item_ref=?',[$owner,$id])->fetchColumn();
            if (!$kind) return $empty;
            $caption=vp3_phone_action_caption_v1($kind,$sender);
            if ($mode==='preview') {
                try {
                    $scope=vp3_phone_agent_workspace_scope_v1($pdo,function_exists('current_user')?current_user():null,$token,$current['id'],true,$now);
                    if ($type==='agent_item') {
                        $caption=vp3_phone_agent_item_caption_v1($pdo,$scope,$id,$mode);
                    } else {
                        $reminder=vp3_phone_sql_v1($pdo,'SELECT r.title FROM agent_reminder_delivery_events_v2 e JOIN agent_reminders_v1 r ON e.owner_user_id=r.owner_user_id AND e.reminder_id=r.id WHERE e.owner_user_id=? AND e.event_ref=?',[$owner,$id])->fetchColumn();
                        if ($reminder) $caption[1]=$reminder;
                    }
                } catch (RuntimeException $error) {
                    if ($error instanceof PDOException || !in_array($error->getCode(),[401,403],true)) throw $error;
                }
            }
        }
        if($type==='agent_item'&&($kind??null)==='agent_result'){
            $saved=vp3_phone_sql_v1($pdo,"SELECT agent_id,source_id FROM vp3_phone_agent_items_v1
                WHERE owner_user_id=? AND item_ref=? AND source_kind='agent_result'",[$owner,$id])->fetch(PDO::FETCH_ASSOC);
            if(!$saved)return $empty;
            $item=vp3_phone_agent_workspace_source_v1($pdo,vp3_phone_agent_workspace_user_v1($pdo,$owner),
                (int)$saved['agent_id'],'agent_result',$saved['source_id'],$now,isset($caption[1]));
            if(!$item||empty($item['notification_eligible']))return $empty;
            $body=$item['alert_caption']??$item['title'];
        }
        if($type==='agent_item'&&($kind??null)==='gmail_arrival'){
            // The action-only mode must also use the selected agent and scan count.
            $saved=vp3_phone_sql_v1($pdo,'SELECT agent_id,source_id FROM vp3_phone_agent_items_v1
                WHERE owner_user_id=? AND item_ref=? AND source_kind=?',[$owner,$id,$kind])->fetch(PDO::FETCH_ASSOC);
            if(!$saved)return $empty;
            $agentId=(int)$saved['agent_id'];
            $mail=vp3_phone_agent_workspace_source_v1($pdo,vp3_phone_agent_workspace_user_v1($pdo,$owner),
                $agentId,'gmail_arrival',$saved['source_id'],$now,isset($caption[1]));
            if(!$mail||empty($mail['notification_eligible']))return $empty;
            // Only successful holder and Inbox verification above can select a preview.
            $body=$mail['alert_preview']??null;
            unset($caption[1]);
            if(!empty($mail['arrival_ref'])){
                $agent=vp3_phone_agent_workspace_agent_v1($pdo,$owner,$agentId);
                $sender=vp3_phone_push_caption_v1($agent['name'],40)?:$sender;
                $caption[0]=$mail['arrival_count'].' new email'.($mail['arrival_count']===1?'':'s').' in Gmail';
            }
        }
        if($type==='agent_item'&&!empty($body)){
            $line=(!empty($source['wake_revision'])?'Reminder · ':'').$body;
            return $empty+['activity_preview'=>['title'=>$sender,'body'=>vp3_phone_push_caption_v1($line,160)]];
        }
        if(!$caption)return $empty+['preview_result'=>'no_template'];
        if($type==='agent_item'&&!empty($source['wake_revision']))$caption[0]='Reminder · '.$caption[0];
        [$action]=$caption;
        $action=vp3_phone_push_caption_v1($action,100);
        $excerpt=vp3_phone_push_caption_v1((string)($caption[1]??''),160);
        // Put the event and permitted detail on the lock screen. The event
        // reference already supplies navigation, so leave the space for the message.
        $body=$action.'.';
        if($excerpt!=='')$body.=' “'.vp3_phone_push_caption_v1($excerpt,157-mb_strlen($body)).'”';
        return $empty+['activity_preview'=>['title'=>$sender,'body'=>$body]];
    }catch(RuntimeException $error){
        if($error instanceof PDOException||!in_array($error->getCode(),[401,403,404,409],true))throw $error;
        return $empty+['preview_result'=>in_array($error->getCode(),[401,403],true)?'access':'unavailable'];
    }
}

/** Optional, atomic source hook. Missing upgrade/opt-in is a normal no-op.
 * An enabled queue write failure rolls back with its source, so retrying the
 * original action cannot silently lose the notification or create a duplicate.
 */
function vp3_phone_push_event_enqueue_v1(PDO $pdo,array $d,array $source,int $now,?string $testKey=null):?array
{
    if(!vp3_phone_push_delivery_ready_v1($pdo))return null;
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$d,$source,$now,$testKey):array{
        $ctx=vp3_phone_push_delivery_context_v1($pdo,(int)$d['owner_user_id'],$d['id'],$now,$testKey);
        if($ctx['reason']!==''||!hash_equals($d['token_hash'],$ctx['device']['token_hash']))return [];
        try{
            if(($source['type']??null)==='agent_item'){
                require_once __DIR__.'/phone-agent-alerts-v1.php';
                return vp3_phone_agent_alert_enqueue_v1($pdo,$d,$source,$now,$testKey);
            }
            return vp3_phone_push_delivery_enqueue_v1($pdo,$d,$source,$now,'vp3_phone_push_source_current_v1',$testKey);
        }
        catch(RuntimeException $error){
            if($error->getCode()!==429)throw $error;
            // A bounded optional notification queue must not prevent the
            // primary message/request from being saved. Record the skip for
            // the administrator; an explicit holder test still receives429.
            vp3_phone_push_delivery_capacity_skipped_v1($pdo,$now);
            return ['state'=>'skipped','code'=>'queue_capacity'];
        }
    })?:null;
}

/** Reached only through the existing authenticated holder API transaction. */
function vp3_phone_push_delivery_holder_v1(PDO $pdo,array $d,string $action,array $input,int $now,?string $testKey=null):array
{
    vp3_phone_push_delivery_need_v1($d['device_status']==='approved'&&(int)$d['expires_at']>$now&&($input['device_id']??null)===$d['id'],403);
    vp3_phone_push_delivery_need_v1(vp3_phone_push_delivery_ready_v1($pdo),503);
    if($action==='push_test'){
        vp3_phone_push_delivery_need_v1(!array_diff(array_keys($input),['device_id','subscription_revision','confirmed','request_id'])
            &&($input['confirmed']??null)===true&&is_int($input['subscription_revision']??null)
            &&is_string($input['request_id']??null)&&preg_match('/^[a-f0-9]{32}$/D',$input['request_id'])===1);
        $s=vp3_phone_push_row_v1($pdo,$d,true);
        vp3_phone_push_delivery_need_v1($s!==null&&$input['subscription_revision']===(int)$s['revision'],409);
        return vp3_phone_push_delivery_enqueue_v1($pdo,$d,['type'=>'test','id'=>$input['request_id'],'revision'=>1,'expires_epoch'=>$now+600],
            $now,'vp3_phone_push_source_current_v1',$testKey);
    }
    vp3_phone_push_delivery_need_v1($action==='push_resolve'&&!array_diff(array_keys($input),['device_id','event_ref'])
        &&is_string($input['event_ref']??null)&&preg_match('/^[a-f0-9]{32}$/D',$input['event_ref'])===1);
    $canOpen=static fn(PDO $db,array $device,array $source,int $at):bool=>vp3_phone_push_source_target_v1($db,$device,$source,$at,true)!==null;
    $receipt=vp3_phone_push_delivery_resolve_v1($pdo,$d,$input['event_ref'],$now,$canOpen,$testKey);
    $target=vp3_phone_push_source_target_v1($pdo,$d,$receipt['source'],$now,true);
    vp3_phone_push_delivery_need_v1($target!==null,404);
    unset($receipt['source']);
    return $receipt+['target'=>$target];
}
