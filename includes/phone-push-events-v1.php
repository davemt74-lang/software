<?php
declare(strict_types=1);

/** Canonical sources for PS5C.4. A paired phone is never a general owner inbox.
 * These reads run under the delivery core's owner/device locks. They neither
 * create a Chat thread nor grant access to contacts, voicemail or another phone.
 */
function vp3_phone_push_source_target_v1(PDO $pdo,array $d,array $source,int $now,bool $opening=false):?array
{
    if($d['device_status']!=='approved'||(int)$d['expires_at']<=$now
        ||!is_int($source['expires_epoch']??null)||($source['expires_epoch']<=$now && !($opening&&in_array($source['type']??null,['agent_item','draft_bundle'],true))))return null;
    $type=$source['type']??null;$id=$source['id']??null;$revision=$source['revision']??null;
    if($type==='shared_list'){
        require_once __DIR__.'/agent-task-controls-v1.php';
        $target=vp3_task_ft_push_target_v4($pdo,$d,$source,$now);
        if($target||!schema_metadata_table_exists($pdo,'agent_place_list_phone_v1'))return $target;
        require_once __DIR__.'/trip-list-suggestions-v1.php';
        return vp3_trip_list_push_target_v1($pdo,$d,$source,$now);
    }
    if($type==='task_reminder'){
        require_once __DIR__.'/task-reminder-followthrough-v2.php';
        return vp3_task_daily_push_target_v2($pdo,$d,$source,$now);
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
                AND b.agent_id=t.agent_id AND b.conversation_id=t.conversation_id
            JOIN chat_messages m ON m.id=o.owner_message_id AND m.user_id=t.owner_user_id AND m.conversation_id=t.conversation_id
            WHERE o.owner_message_id=? AND t.owner_user_id=? AND t.device_id=?',[$id,(int)$d['owner_user_id'],$d['id']]);
        $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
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
        $q=vp3_phone_sql_v1($pdo,"SELECT state,version FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?
            AND profile_id=? AND profile_revision=? AND expires_epoch>?",
            [(int)$d['owner_user_id'],$d['id'],$id,$p['profile_id'],$revision,$now]);
        $request=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if (!$request) return null;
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
        ? $d['lock_screen_mode'] : 'action';
}

function vp3_phone_lock_screen_agent_v1(PDO $pdo,int $owner): string
{
    $name='';
    if (schema_metadata_column_exists($pdo,'user_agents','is_default')) {
        $name=(string)vp3_phone_sql_v1($pdo,"SELECT display_name FROM user_agents WHERE owner_user_id=? AND is_active=1 AND is_default=1 AND agent_role<>'platform_admin' ORDER BY id LIMIT 1",[$owner])->fetchColumn();
    }
    return vp3_phone_push_caption_v1($name,40) ?: (function_exists('system_agent_name') ? vp3_phone_push_caption_v1(system_agent_name(),40) : 'Your agent');
}

function vp3_phone_action_caption_v1(string $kind,string $actor): array
{
    return match ($kind) {
        'photo_request'=>[$actor.' requested a photo','Tap to accept or decline.'],
        'file_request'=>[$actor.' requested a file','Tap to accept or decline.'],
        'file_share'=>[$actor.' shared a file','Tap to view the file.'],
        'question'=>[$actor.' asked a question','Tap to review and reply.'],
        'availability'=>[$actor.' asked about your availability','Tap to respond.'],
        'task'=>[$actor.' sent a task request','Tap to accept or decline.'],
        'gmail_draft'=>[$actor.' prepared an email draft','Tap to review the suggested reply.'],
        'gmail_attention'=>[$actor.' flagged an email','Tap to review it.'],
        'image'=>[$actor.' sent an image','Tap to view the image.'],
        'canvas'=>[$actor.' updated a canvas','Tap to open the canvas.'],
        'private_chat'=>[$actor.' replied','Tap to read the message.'],
        'task_reminder'=>[$actor.' sent a task reminder','Tap to review the task.'],
        default=>[$actor.' sent an update','Tap to view it.'],
    };
}

/** Requires the same live workspace grant as opening the item. */
function vp3_phone_agent_item_caption_v1(PDO $pdo,array $scope,string $ref,string $mode): array
{
    $item=vp3_phone_agent_workspace_item_v1($pdo,$scope,$ref)['item'];
    $actor=$scope['agent']['id'] ? vp3_phone_push_caption_v1($scope['agent']['name'],40)
        : vp3_phone_lock_screen_agent_v1($pdo,(int)$scope['user']['id']);
    $caption=vp3_phone_action_caption_v1($item['source_kind'],$actor);
    if ($mode==='preview') {
        $details=implode(' · ',array_filter([$item['title'],$item['summary']],static fn($text)=>trim($text)!==''));
        if ($details!=='') $caption[1]=$details;
    }
    return $caption;
}

/** Verify the current recipient and source again before showing details on a locked phone. */
function vp3_phone_push_activity_preview_v1(PDO $pdo,array $d,array $input,int $now,string $token):array
{
    $ref=$input['event_ref']??null;
    vp3_phone_push_delivery_need_v1(count($input)===1&&is_string($ref)&&preg_match('/^[a-f0-9]{32}$/D',$ref)===1);
    $empty=['trip_delay_minutes'=>null,'trip_eta_arrival_epoch'=>null];
    if($d['device_status']!=='approved'||!vp3_phone_push_delivery_ready_v1($pdo))return $empty;
    try{
        [$event,$current]=vp3_phone_push_delivery_bound_event_v1($pdo,$d,$ref,$now);
        $source=vp3_phone_push_delivery_event_source_v1($event);
        $type=$source['type'];
        $mode=vp3_phone_lock_screen_mode_v1($current);
        if ($mode==='private') return $empty+['preview_result'=>'private'];
        if($type==='owner_trip_delay'){
            $empty['trip_delay_minutes']=vp3_phone_trip_delay_source_minutes_v1($pdo,$current,$source,$now);
            if ($mode==='action' && $empty['trip_delay_minutes']!==null) return ['activity_preview'=>['title'=>'Running late','body'=>'Tap to see the trip update.']];
            return $empty;
        }
        if($type==='owner_trip_eta'){
            $empty['trip_eta_arrival_epoch']=vp3_phone_trip_eta_alert_source_v1($pdo,$current,$source,$now);
            if ($mode==='action' && $empty['trip_eta_arrival_epoch']!==null) return ['activity_preview'=>['title'=>'Arrival time changed','body'=>'Tap to see the updated arrival time.']];
            return $empty;
        }
        $target=vp3_phone_push_source_target_v1($pdo,$current,$source,$now);
        if(!$target)return $empty+['preview_result'=>'unavailable'];
        $owner=(int)$current['owner_user_id'];
        $id=$source['id'];
        $caption=match($type){
            'test'=>['VP3 Phone test','Your test notification reached this phone.'],
            'approval'=>['Phone approved','This phone is now connected to VP3.'],
            'location_visit'=>['Visit completed','Your phone recorded that you left the shared area.'],
            'owner_location'=>['Location shared','The account owner is sharing their location with you.'],
            'owner_arrival'=>['Arrival update','The account owner has arrived.'],
            'owner_trip_dest'=>['Trip destination changed','The shared trip has a new destination.'],
            'owner_trip_here'=>['I’m here','The account owner sent an arrival message.'],
            'shared_list'=>['Shared list updated','Your shared list has an update.'],
            'task_reminder'=>['Task reminder','Your agent has a task due for follow-up.'],
            'capture_task'=>['Production assignment',$mode==='preview'?vp3_production_row_v1($pdo,$owner,'task',$id)['title']:'Tap to view the assignment.'],
            default=>null,
        };
        if ($type==='draft_bundle'){
            $scope=vp3_phone_agent_workspace_scope_v1($pdo,function_exists('current_user')?current_user():null,$token,$current['id'],true,$now);
            $actor=$scope['agent']['id']?$scope['agent']['name']:vp3_phone_lock_screen_agent_v1($pdo,$owner);
            $count=count($target['item_refs']);
            $caption=[$actor.' has '.$count.' email '.($count===1?'draft':'drafts').' ready','Tap to review.'];
        } elseif ($type==='agent_request') {
            $request=vp3_phone_sql_v1($pdo,'SELECT kind,message FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?',[$owner,$current['id'],$id])->fetch(PDO::FETCH_ASSOC);
            if (!$request) return $empty;
            $caption=vp3_phone_action_caption_v1($request['kind'],vp3_phone_lock_screen_agent_v1($pdo,$owner));
            if ($mode==='preview' && trim($request['message'])!=='') $caption[1]=$request['message'];
        } elseif ($type==='private_chat') {
            $caption=vp3_phone_action_caption_v1('private_chat',vp3_phone_push_caption_v1(vp3_phone_account_v1($pdo,$owner,false),40));
            if ($mode==='preview') {
                $message=(string)vp3_phone_sql_v1($pdo,'SELECT message FROM vp3_paired_phone_owner_replies_v1 WHERE owner_message_id=?',[$id])->fetchColumn();
                $first=preg_split('/\R/u',trim($message),2)[0]??'';
                if (vp3_phone_push_caption_v1($first,160)!=='') $caption[1]=$first;
            }
        } elseif($mode==='preview'&&$type==='shared_list'&&isset($target['shared_task_id'])){
            $e=vp3_task_row_v3($pdo,'SELECT * FROM agent_task_list_events_v4 WHERE owner_user_id=? AND event_ref=?',[$owner,$id]);
            [,,$list,$task]=vp3_task_ft_event_source_v4($pdo,$e,$now);
            $caption=['Shared list · '.$list['title'],vp3_task_ft_text_v4(array_replace($e,['note'=>'']),$task,$list)];
        }elseif($type==='owner_notice'){
            $notice=vp3_phone_sql_v1($pdo,'SELECT n.kind,d.device_name FROM vp3_phone_owner_notices_v1 n JOIN vp3_phone_devices_v1 d ON d.owner_user_id=n.owner_user_id AND d.id=n.device_id WHERE n.owner_user_id=? AND n.notice_ref=?',[$owner,$id])->fetch(PDO::FETCH_ASSOC);
            $verb=match($notice['kind']??''){'response'=>'sent a response.','editor'=>'submitted a media update.','stream'=>'started streaming.',default=>null};
            if($verb)$caption=['Connected phone update',$notice['device_name'].' '.$verb];
        }elseif($type==='media_review'){
            $review=vp3_phone_media_review_holder_source_v1($pdo,$current,$id);
            $view=vp3_phone_media_review_view_v1($pdo,$owner,$review['source'],$review['row'],true,false);
            $caption=['Media review · '.str_replace('_',' ',$view['state']),$mode==='preview'?$view['title']:'Tap to review the item.'];
        }elseif($type==='owner_trip'){
            $trip=vp3_phone_owner_trip_event_row_v1($pdo,$current,$id);
            $body=match($trip['state']??''){'on_my_way'=>'The account owner is on the way.','nearby'=>'The account owner is nearby.','arrived'=>'The account owner has arrived.','ended'=>'The shared trip has ended.',default=>null};
            if($body)$caption=['Trip update',$body];
        }elseif($type==='agent_item'||$type==='task_reminder'){
            // Full titles and summaries require the same live AGENT access as opening the item.
            $scope=vp3_phone_agent_workspace_scope_v1($pdo,function_exists('current_user')?current_user():null,$token,$current['id'],true,$now);
            if($type==='task_reminder'){
                $caption=vp3_phone_action_caption_v1('task_reminder',$scope['agent']['name']);
                $reminder=$mode==='preview'?vp3_phone_sql_v1($pdo,'SELECT r.title FROM agent_reminder_delivery_events_v2 e JOIN agent_reminders_v1 r ON e.owner_user_id=r.owner_user_id AND e.reminder_id=r.id WHERE e.owner_user_id=? AND e.event_ref=?',[$owner,$id])->fetchColumn():null;
                if($reminder)$caption[1]=$reminder;
            }else{
                $caption=vp3_phone_agent_item_caption_v1($pdo,$scope,$id,$mode);
            }
        }
        if(!$caption)return $empty+['preview_result'=>'no_template'];
        $title=vp3_phone_push_caption_v1($caption[0],80);
        $body=vp3_phone_push_caption_v1($caption[1],160);
        return $title!==''&&$body!==''?$empty+['activity_preview'=>['title'=>$title,'body'=>$body]]:$empty;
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
