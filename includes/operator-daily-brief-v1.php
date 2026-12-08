<?php
declare(strict_types=1);

/** Keep the daily assessment's original incoming calls; re-read their outstanding state on each presentation. */
function vp3_operator_daily_brief_v1(PDO $pdo,array $user,int $agent,int $cid,int $through=0,?int $anchor=null,bool $withRequest=false): ?array
{
    if (!table_exists('phone_browser_deliveries_v1')) return null;
    require_once __DIR__.'/phone-workspace-v1.php';
    require_once __DIR__.'/private-owner-chat-v1.php';
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    try {
        $private=vp3_private_owner_chat_scope_v1($pdo,$user,$agent,$cid,false,true);
        if (!vp3_specialist_runtime_access_v1($pdo,$private['user'],'operator',true)['allowed']) return null;
        $scope=vp3_phone_workspace_scope_v1($pdo,$private['user'],['agent_id'=>$agent,'conversation_id'=>$cid]);
        $lines=array_column(vp3_phone_workspace_numbers_v1($pdo,$scope),null,'id');
        if (!$lines) return null;
        $states=[];
        $queue=vp3_phone_returns_v1($pdo,$scope,$lines,[],$states,$through,$anchor);
        $groups=$queue['groups'];
        $names=vp3_phone_caller_contacts_lookup_v1($pdo,$scope['owner_user_id'],array_column($groups,'peer_e164'));
        $items=[];
        foreach ($groups as $group) {
            $line=$lines[$group['number_id']];
            $items[]=['caller'=>$names[$group['peer_e164']]['name']??$group['peer_e164'],
                'line'=>$line['phone_e164'],'number_id'=>$group['number_id'],'through'=>$group['latest_message_id'],
                'scheduled_event_id'=>$group['scheduled_event_id']??null,'scheduled_at'=>$group['scheduled_at']??null,'attempts'=>$group['attempts'],'message_id'=>$group['anchor']
            ]+vp3_operator_brief_voicemail_v1($pdo,$scope,$line,$group,$withRequest);
        }
        return ['count'=>$queue['count'],'items'=>$items,'through'=>$through?:($groups[0]['latest_message_id']??0)];
    } catch (Vp3PrivateOwnerChatExceptionV1|VP3PhoneWorkspaceException $e) {
        return null;
    }
}

/** Link a displayed request to its own voicemail, falling back to the newest surviving voicemail card. */
function vp3_operator_brief_voicemail_v1(PDO $pdo,array $scope,array $line,array $group,bool $withRequest=false): array
{
    $fallback=['voicemail_message_id'=>null];
    if (!table_exists('phone_recording_jobs_v1')||!table_exists('phone_voicemail_deletions_v1')) return $fallback;
    $canQuote=$withRequest&&has_permission('artist_listening.access',$scope['user'],true);
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $callKey=$sqlite?"'call:' || j.call_public_id":"CONCAT('call:',j.call_public_id)";
    $vmKey=$sqlite?"'phone-recording:' || j.public_id":"CONCAT('phone-recording:',j.public_id)";
    $q=$pdo->prepare("SELECT m.id AS message_id,m.context_json,j.*
        FROM phone_recording_jobs_v1 j
        JOIN phone_browser_deliveries_v1 c ON c.owner_user_id=j.owner_user_id AND c.event_key=$callKey
        JOIN phone_browser_deliveries_v1 v ON v.owner_user_id=c.owner_user_id AND v.event_key=$vmKey
            AND v.conversation_id=c.conversation_id AND v.chat_agent_id=c.chat_agent_id
        JOIN chat_messages m ON m.id=v.chat_message_id AND m.conversation_id=v.conversation_id AND m.role='assistant'
        WHERE j.owner_user_id=? AND j.agent_id=? AND j.phone_number_id=? AND j.peer_e164=?
            AND c.conversation_id=? AND c.chat_agent_id=? AND c.chat_message_id BETWEEN ? AND ?
            AND j.state NOT IN ('failed','deleted') AND j.error_code<>'recording_unavailable'
            AND NOT EXISTS(SELECT 1 FROM phone_voicemail_deletions_v1 t WHERE t.provider_recording_sid=j.provider_recording_sid)
        ORDER BY m.id DESC");
    $q->execute([$scope['owner_user_id'],$line['agent_id'],$line['id'],$group['peer_e164'],$scope['conversation_id'],
        $scope['agent_id'],$group['anchor'],$group['latest_message_id']]);
    while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
        $phone=json_decode((string)$row['context_json'],true)['phone_v1']??[];
        if (($phone['kind']??null)!=='voicemail'||($phone['voicemail_offer']??false)!==true
            ||($phone['voicemail_id']??null)!=='job-'.$row['id']||($phone['call_id']??null)!==$row['call_public_id'])continue;
        $mid=(int)$row['message_id'];
        $fallback['voicemail_message_id']??=$mid;
        if(!$canQuote)return $fallback;
        if($row['state']!=='ready'||(int)$row['session_id']<1||(int)$row['conversation_id']!==$scope['conversation_id']
            ||!vp3_phone_voicemail_job_v1($row))continue;
        require_once __DIR__.'/agent-operator-history-v1.php';
        try{
            $call=vp3_phone_recording_call_v1($pdo,$row);
            if((int)($call['conversation_id']??0)!==$scope['conversation_id']||($call['peer_e164']??$call['caller_e164']??'')!==$group['peer_e164']
                ||($call['transport_kind']??'browser')!=='browser'||!empty($call['paired_profile_id'])
                ||($call['direction']??'inbound')!=='inbound')continue;
            $evidence=vp3_operator_recording_evidence_v1($pdo,$scope['user'],$scope['agent_id'],$row,$call);
            if(empty($evidence['transcript_saved']))continue;
            $quote=vp3_phone_callback_quote_v1($pdo,(int)$row['session_id'],true);
            if($quote!=='')return ['voicemail_message_id'=>$mid,'voicemail_quote'=>$quote];
        }catch(RuntimeException){continue;}
    }
    return $fallback;
}

/** Resolve actions against private call receipts again, even when the caller opens an older briefing. */
function vp3_operator_brief_action_v1(PDO $pdo,array $scope,array $input): array
{
    require_once __DIR__.'/private-owner-chat-v1.php';
    require_once __DIR__.'/agent-specialist-runtime-v1.php';
    require_once __DIR__.'/phone-contact-schedules-v1.php';
    $owner=$scope['owner_user_id'];
    return section12_owner_transaction($pdo,$owner,function()use($pdo,$scope,$owner,$input){
        try{$private=vp3_private_owner_chat_scope_v1($pdo,$scope['user'],$scope['agent_id'],$scope['conversation_id'],true,true);}
        catch(Vp3PrivateOwnerChatExceptionV1){vp3_phone_workspace_error_v1('private_chat_required',403,'Open your private Chat to manage this callback.');}
        if(!vp3_specialist_runtime_access_v1($pdo,$private['user'],'operator',true)['allowed'])
            vp3_phone_workspace_error_v1('operator_unavailable',403,'Operator is unavailable for this account.');
        $line=vp3_phone_workspace_number_v1($pdo,$scope,vp3_phone_workspace_id_v1($input['number_id']??null),false,true);
        $anchor=vp3_phone_workspace_id_v1($input['anchor']??null);
        $through=vp3_phone_workspace_id_v1($input['through']??null);
        $states=[];
        $group=vp3_phone_returns_v1($pdo,$scope,[$line],[],$states,$through,$anchor)['groups'][0]??null;
        if(!$group||$group['latest_message_id']!==$through)
            vp3_phone_workspace_error_v1('callback_changed',409,'This callback changed. Refresh the briefing.');
        $action=$input['action'];
        if($action==='brief_callback_review')return ['peer'=>$group['peer_e164'],'number_id'=>(int)$line['id'],'phone_e164'=>$line['phone_e164'],'agent_id'=>(int)$line['agent_id']];
        if($action==='brief_callback_dismiss'){
            if(!table_exists('phone_callback_dismissals_v1'))vp3_phone_workspace_error_v1('phone_upgrade_required',503,'Run Database Upgrade to clear callbacks.');
            $pdo->prepare('INSERT INTO phone_callback_dismissals_v1(owner_user_id,through_message_id) VALUES(?,?)')->execute([$owner,$through]);
            return ['cleared'=>true];
        }
        if(!vp3_phone_return_links_ready_v1($pdo)||!vp3_phone_contact_schedule_ready_v1($pdo))
            vp3_phone_workspace_error_v1('phone_upgrade_required',503,'Run Database Upgrade to schedule callbacks.');
        $reschedule=$action==='brief_callback_reschedule';
        $event=null;
        if($reschedule){
            $id=vp3_phone_workspace_id_v1($input['event_id']??null);
            if($id!==($group['scheduled_event_id']??null)||($input['scheduled_at']??null)!==$group['scheduled_at'])
                vp3_phone_workspace_error_v1('callback_changed',409,'The appointment changed. Reopen the reminder.');
            $event=user_calendar_event_v1300($pdo,$owner,$id);
            if(!$event||$event['status']!=='active'||$event['recurrence']!=='none'||empty($event['agent_notifications']))
                vp3_phone_workspace_error_v1('callback_changed',409,'The appointment changed. Open Calendar to review it.');
        }
        if(!$reschedule&&!empty($group['scheduled_event_id']))return ['event_id'=>$group['scheduled_event_id'],'created'=>false];
        $duration=$event?max(1,(int)((strtotime($event['end_at_utc'].' UTC')-strtotime($event['start_at_utc'].' UTC'))/60)):15;
        $times=vp3_phone_contact_schedule_range_v1(['date'=>$input['date']??null,'time'=>$input['time']??null,
            'timezone'=>$input['timezone']??null,'recurrence'=>'none','duration_minutes'=>$duration]);
        $range=$times['range'];
        $now=time();$start=user_calendar_validate_utc_v1300($range['start_at_utc'])->getTimestamp();
        if($start<$now+60||$start>$now+365*86400)
            vp3_phone_workspace_error_v1('phone_contact_schedule_invalid',422,'Choose a time at least one minute ahead, within the next year.');
        vp3_phone_schedule_check_conflicts_v1($pdo,$scope,$now,$start,$range,'none',$duration,(int)($event['id']??0));
        if($event){
            user_calendar_update_event_locked_v1300($pdo,$private['user'],$id,
                array_replace($event,$times['local'],['expected_revision'=>section12_revision($event)]));
            return ['event_id'=>$id,'updated'=>true];
        }
        $names=vp3_phone_caller_contacts_lookup_v1($pdo,$owner,[$group['peer_e164']]);
        $name=$names[$group['peer_e164']]['name']??$group['peer_e164'];
        $values=$range+['title'=>'Call '.mb_substr($name,0,120),'description'=>'Return call to '.$group['peer_e164'].' from '.$line['phone_e164'],
            'location'=>'','all_day'=>false,'recurrence'=>'none','agent_notifications'=>true];
        $event=user_calendar_create_event_locked_v1300($pdo,$private['user'],$values,'user',null,'brief-callback:'.$anchor.':'.bin2hex(random_bytes(8)));
        $pdo->prepare('DELETE FROM phone_return_schedules_v1 WHERE owner_user_id=? AND anchor=?')->execute([$owner,$anchor]);
        $pdo->prepare('INSERT INTO phone_return_schedules_v1(owner_user_id,anchor,event_id) VALUES(?,?,?)')->execute([$owner,$anchor,$event['id']]);
        return ['event_id'=>(int)$event['id'],'created'=>true];
    });
}
