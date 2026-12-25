<?php
declare(strict_types=1);

/** Current enrollments only. IDs used for joining never leave this projection.
 * One physical device can have a different recipient and result from a browser.
 * A registration, queue entry and accepted attempt are all distinct. */
function vp3_owner_companion_v8(PDO $db,array $scope,int $now):array
{
    [$owner,$agent,$chat]=$scope;
    $empty=['reason'=>'not_configured','events'=>[],'oldest_unsent'=>null];
    foreach(['vp3_phone_agent_enrollments_v1','vp3_phone_devices_v1','vp3_phone_push_subscriptions_v1',
        'vp3_phone_push_outbox_v1','vp3_phone_agent_items_v1'] as $table)
        if(!schema_metadata_table_exists($db,$table))return $empty;
    $pref=schema_metadata_table_exists($db,'vp3_phone_notification_preferences_v1');
    $join=$pref?'LEFT JOIN vp3_phone_notification_preferences_v1 p ON p.owner_user_id=g.owner_user_id AND p.device_id=g.device_id':'';
    $enabled=$pref?'COALESCE(p.enabled,1)':'1';
    $q=$db->prepare("SELECT g.device_id,g.grant_id,g.credential_hash,g.notifications_enabled,
        g.owner_fingerprint,u.password_hash,$enabled AS permitted,s.revision,s.state,s.expires_epoch,s.key_id,s.payload_hash
        FROM vp3_phone_agent_enrollments_v1 g
        JOIN users u ON u.id=g.owner_user_id
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=g.owner_user_id AND d.id=g.device_id
            AND d.device_status='approved' AND d.expires_at>? AND d.token_hash=g.credential_hash
        LEFT JOIN vp3_phone_push_subscriptions_v1 s ON s.owner_user_id=g.owner_user_id AND s.device_id=g.device_id
            AND s.credential_hash=g.credential_hash
        $join WHERE g.owner_user_id=? AND g.selected_agent_id=? AND g.enabled=1 ORDER BY g.device_id");
    $q->execute([$now,$owner,$agent]);
    $grants=[];$reason='no_current_grant';
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $g){
        if(!hash_equals(hash('sha256',$owner.':'.($g['password_hash']??'')),(string)$g['owner_fingerprint']))continue;
        if(!$g['notifications_enabled']||!$g['permitted']){$reason='notifications_off';continue;}
        if($g['state']!=='registered'||($g['expires_epoch']!==null&&(int)$g['expires_epoch']<=$now)){
            $reason='no_subscription';continue;
        }
        $grants[]=$g;
    }
    if(!$grants)return ['reason'=>$reason]+$empty;
    $parts=[];$args=[$owner];
    foreach($grants as $g){
        $parts[]='(o.device_id=? AND o.source_grant_id=? AND o.credential_hash=? AND o.subscription_revision=?
            AND o.key_id=? AND o.payload_hash=?)';
        array_push($args,$g['device_id'],$g['grant_id'],$g['credential_hash'],$g['revision'],$g['key_id'],$g['payload_hash']);
    }
    $where='o.owner_user_id=? AND ('.implode(' OR ',$parts).')';
    $joins="LEFT JOIN vp3_phone_agent_items_v1 i ON o.source_type='agent_item' AND i.owner_user_id=o.owner_user_id
        AND i.item_ref=o.source_id AND i.revision=o.source_revision AND i.agent_id=? AND i.conversation_id=?";
    $params=[$agent,$chat];$fields=['i.source_kind','i.source_id AS original'];
    $kinds=['i.item_ref IS NOT NULL'];
    if(schema_metadata_table_exists($db,'agent_reminder_delivery_events_v2')){
        $joins.=" LEFT JOIN agent_reminder_delivery_events_v2 r ON o.source_type='task_reminder'
            AND r.event_ref=o.source_id AND r.owner_user_id=o.owner_user_id AND r.agent_scope_id=?
            AND r.dispatch_revision=o.source_revision";
        $params[]=$agent;
        $fields[]='r.message_id AS reminder_post';
        $kinds[]='r.message_id IS NOT NULL';
    }
    if(schema_metadata_table_exists($db,'vp3_phone_owner_notices_v1')){
        $joins.=" LEFT JOIN vp3_phone_owner_notices_v1 n ON o.source_type='owner_notice'
            AND n.notice_ref=o.source_id AND n.owner_user_id=o.owner_user_id AND o.source_revision=1";
        $fields[]='n.target_url';$fields[]='n.source_ref';$kinds[]='n.notice_ref IS NOT NULL';
    }
    if(schema_metadata_table_exists($db,'vp3_phone_draft_bundle_items_v1')){
        $kinds[]="(o.source_type='draft_bundle' AND o.source_revision=1 AND EXISTS(
            SELECT 1 FROM vp3_phone_draft_bundle_items_v1 b JOIN vp3_phone_agent_items_v1 a
                ON a.item_ref=b.item_ref AND a.owner_user_id=b.owner_user_id AND a.revision=b.item_revision
            WHERE b.bundle_ref=o.source_id AND b.owner_user_id=o.owner_user_id AND b.grant_id=o.source_grant_id
                AND b.device_id=o.device_id AND a.agent_id=? AND a.conversation_id=? AND a.source_kind='gmail_draft'))";
        array_push($args,$agent,$chat);
    }
    $fields[]=schema_metadata_column_exists($db,'vp3_phone_push_outbox_v1','preview_result')
        ?'o.preview_result':'NULL AS preview_result';
    $q=$db->prepare("SELECT o.source_type,o.state,o.provider_http_status,o.attempts,o.created_epoch,o.expires_epoch,o.provider_accepted_epoch,
        o.client_observed_epoch,o.opened_epoch,o.send_started_epoch,o.source_revision,".implode(',',$fields)."
        FROM vp3_phone_push_outbox_v1 o $joins WHERE $where AND (".implode(' OR ',$kinds).")
        ORDER BY o.created_epoch DESC,o.event_ref DESC LIMIT 120");
    $q->execute([...$params,...$args]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $events=[];$oldest=null;$posts=[];
    foreach($rows as $row){
        $type=$row['source_type'];$kind=$row['source_kind']??$type;
        $mid=0;
        if($type==='owner_notice'){
            parse_str((string)parse_url($row['target_url'],PHP_URL_QUERY),$t);
            $mid=(int)($t['message_id']??0);
            if(!$mid||$row['source_ref']!=='chat:'.$mid||($t['conversation_id']??null)!==(string)$chat
                ||!in_array($t['agent']??null,[$agent?(string)$agent:'system',(string)$agent],true))continue;
        }elseif($type==='task_reminder')$mid=(int)$row['reminder_post'];
        elseif(in_array($kind,['agent_result','gmail_arrival','sponsored_ad'],true)){
            if(!preg_match('/^[1-9][0-9]{0,17}$/D',$row['original']))continue;
            $mid=(int)$row['original'];
        }elseif(!in_array($kind,['gmail_draft','draft_bundle','canvas','image','shopping_watch','gmail_attention'],true))continue;
        if($mid>0)$posts[$mid]=true;
        $events[]=['message'=>$mid,'kind'=>$kind,'revision'=>(int)$row['source_revision'],
            'state'=>vp3_owner_push_state_v6(in_array($row['state'],['accepted','uncertain'],true)&&empty($row['client_observed_epoch'])
                &&in_array($row['preview_result'],['preview_failed','display_failed'],true)
                ?'not_displayed':$row['state'],$row['provider_accepted_epoch'],$row['client_observed_epoch'],$row['opened_epoch']),
            'attempts'=>(int)$row['attempts'],'queued'=>(int)$row['created_epoch'],'expires'=>(int)$row['expires_epoch'],
            'dispatch_started'=>(int)$row['send_started_epoch']>0,'provider_replied'=>(int)$row['provider_http_status']>0,
            'display'=>(int)$row['client_observed_epoch']>0?'displayed':
                (in_array($row['preview_result'],['preview_failed','display_failed'],true)?$row['preview_result']:'unconfirmed'),
            'accepted'=>(int)$row['provider_accepted_epoch']>0,
            'observed'=>(int)$row['client_observed_epoch']>0,'opened'=>(int)$row['opened_epoch']>0];
    }
    if($posts){
        $slots=implode(',',array_fill(0,count($posts),'?'));
        $bound=schema_metadata_column_exists($db,'chat_conversations','user_agent_id');
        $guard=$bound?' AND COALESCE(c.user_agent_id,0)=CAST(? AS SIGNED)':'';
        $q=$db->prepare("SELECT m.id,m.role FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id
            WHERE c.user_id=? AND c.id=? $guard AND m.id IN ($slots)
            AND ((m.role='assistant' AND m.user_id IS NULL) OR (m.role='user' AND m.user_id=c.user_id))");
        $q->execute([$owner,$chat,...($bound?[$agent]:[]),...array_keys($posts)]);
        $valid=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        $events=array_values(array_filter($events,static fn($e)=>!$e['message']
            ||($valid[$e['message']]??null)===($e['kind']==='owner_notice'?'user':'assistant')));
    }
    foreach($events as $e)if(in_array($e['state'],['queued','retry','claimed'],true)&&$e['expires']>$now)
        $oldest=max($oldest??0,$now-$e['queued']);
    return ['reason'=>$events?'recorded':'no_matching_attempt','events'=>$events,'oldest_unsent'=>$oldest,
        'limited'=>count($rows)===120];
}

/** Keep recent browser-only results visible even if the phone was never enrolled. */
function vp3_owner_browser_posts_v8(PDO $db,array $scope):array
{
    if(!schema_metadata_table_exists($db,'vp3_main_push_v1')
        ||!schema_metadata_table_exists($db,'vp3_main_receipts_v2')
        ||!schema_metadata_column_exists($db,'vp3_main_receipts_v2','message_id'))return [];
    // Match the source Chat, including a second private Chat on the
    // same agent. No receipt may be attributed to a different message.
    $bound=schema_metadata_column_exists($db,'chat_conversations','user_agent_id');
    $guard=$bound?' AND COALESCE(c.user_agent_id,0)=s.agent_id':'';
    $q=$db->prepare("SELECT r.message_id FROM vp3_main_receipts_v2 r
        JOIN vp3_main_push_v1 s ON s.installation=r.installation
        JOIN chat_messages m ON m.id=r.message_id
        JOIN chat_conversations c ON c.id=m.conversation_id AND c.user_id=s.owner_user_id
        WHERE s.owner_user_id=? AND s.agent_id=? AND m.conversation_id=? AND r.message_id>0 $guard
        ORDER BY r.attempt_epoch DESC,r.event_ref DESC LIMIT 24");
    $q->execute([$scope[0],$scope[1],$scope[2]]);
    return array_slice(array_unique(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))),0,8);
}

/** Only emit read/unread for an exact current notification link. */
function vp3_owner_bells_v8(PDO $db,array $scope,array $messages):array
{
    if(!$messages||!schema_metadata_table_exists($db,'notifications'))return [];
    $ids=array_keys($messages);$slots=implode(',',array_fill(0,count($ids),'?'));$out=[];
    foreach(['agent_reminder_delivery_events_v2'=>'agent_scope_id','agent_connection_gmail_inbox_batches_v1'=>'agent_id'] as $table=>$agent){
        if(!schema_metadata_table_exists($db,$table))continue;
        $q=$db->prepare("SELECT a.message_id,n.is_read FROM $table a JOIN notifications n ON n.user_id=a.owner_user_id
            AND n.id=a.notification_id WHERE a.owner_user_id=? AND COALESCE(a.$agent,0)=CAST(? AS SIGNED) AND a.message_id IN ($slots)");
        $q->execute([$scope[0],$scope[1],...$ids]);
        foreach($q as $row)$out[(int)$row['message_id']]=$row['is_read']?'read':'unread';
    }
    return $out;
}

/** A claim without an end event is never evidence that the owner heard speech. */
function vp3_voice_outcome_v8(array $voice,int $now):array
{
    require_once __DIR__.'/agent-initiative-voice-v1.php';
    $claim=vp3_initiative_voice_metadata_v1($voice);
    if(!$claim)return ['voice'=>'unconfirmed'];
    $status=$claim['status'];$reason=$claim['suppression_reason']??null;
    if($status==='claimed'&&strtotime($claim['claimed_at'])+120<=$now)return ['voice'=>'expired','voice_reason'=>'no_completion'];
    if($status==='suppressed'&&in_array($reason,['voice_unavailable','no_speech_output','playback_failed','playback_device',
        'playback_voice','playback_autoplay','playback_timeout'],true))$status='unavailable';
    if($reason==='post_expired')$status='expired';
    return ['voice'=>$status,'voice_reason'=>$reason];
}
