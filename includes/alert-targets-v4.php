<?php
declare(strict_types=1);

require_once __DIR__.'/schema-metadata.php';

/** Delivery references join the source transaction. They never confer access. */
function vp3_alert_target_v4(PDO $db,int $owner,string $channel,string $destination,string $grant,
    string $kind,string $ref,int $created,string $reason,int $now):void
{
    if(!schema_metadata_table_exists($db,'vp3_alert_targets_v4'))return;
    $insert=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
    $db->prepare("$insert INTO vp3_alert_targets_v4
        (owner_user_id,channel,destination,grant_ref,kind,source_ref,created_epoch,checked_epoch,next_epoch,reason)
        VALUES(?,?,?,?,?,?,?,?,?,?)")->execute([$owner,$channel,$destination,$grant,$kind,$ref,$created,
            $reason==='waiting'?0:$now,$reason==='waiting'?$now:0,$reason]);
}

function vp3_alert_capture_v4(PDO $db,int $owner,string $kind,string $ref,int $now):void
{
    if(!schema_metadata_table_exists($db,'vp3_alert_targets_v4'))return;
    $q=$db->prepare("SELECT 1 FROM vp3_main_push_v1 WHERE owner_user_id=? AND last_result<>'expired' LIMIT 1");
    $q->execute([$owner]);
    if(!$q->fetchColumn())vp3_alert_target_v4($db,$owner,'main','','',$kind,$ref,$now,'no_browser',$now);
    if(!schema_metadata_table_exists($db,'vp3_phone_agent_enrollments_v1')||
        !schema_metadata_table_exists($db,'vp3_phone_push_subscriptions_v1'))return;
    $agent=vp3_alert_source_agent_v4($db,$owner,$kind,$ref);
    if($agent===null)return;
    $q=$db->prepare("SELECT e.device_id,e.grant_id FROM vp3_phone_agent_enrollments_v1 e
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=e.owner_user_id AND d.id=e.device_id AND d.token_hash=e.credential_hash
        JOIN vp3_phone_push_subscriptions_v1 s ON s.device_id=d.id AND s.owner_user_id=d.owner_user_id AND s.credential_hash=d.token_hash
        LEFT JOIN vp3_phone_notification_preferences_v1 p ON p.device_id=d.id AND p.owner_user_id=d.owner_user_id
        WHERE e.owner_user_id=? AND e.selected_agent_id=? AND e.enabled=1 AND e.notifications_enabled=1
        AND d.device_status='approved' AND d.expires_at>? AND s.state='registered' AND COALESCE(p.enabled,1)=1
        AND e.notifications_since_epoch>0 AND e.notifications_since_epoch<=?");
    $q->execute([$owner,$agent,$now,$now]);
    $targets=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$targets)vp3_alert_target_v4($db,$owner,'phone','','',$kind,$ref,$now,'no_inbox',$now);
    foreach($targets as $t)
        vp3_alert_target_v4($db,$owner,'phone',$t['device_id'],$t['grant_id'],$kind,$ref,$now,'waiting',$now);
    if($targets)vp3_cloud_alert_wake_v1($db);
}

/** Select the agent from the actual source, including a second private conversation. */
function vp3_alert_source_agent_v4(PDO $db,int $owner,string $kind,string $ref):?int
{
    if($kind==='agent_post'){
        $q=$db->prepare("SELECT COALESCE(c.user_agent_id,0) FROM chat_messages m
            JOIN chat_conversations c ON c.id=m.conversation_id
            WHERE c.user_id=? AND m.id=? AND m.role='assistant' AND (m.user_id IS NULL OR m.user_id=?)");
        $q->execute([$owner,$ref,$owner]);
    }elseif($kind==='image_ready'){
        $q=$db->prepare('SELECT agent_id FROM agent_image_generations_v1 WHERE owner_user_id=? AND generation_id=?');
        $q->execute([$owner,$ref]);
    }else{
        if(!schema_metadata_table_exists($db,'agent_main_feeds_v1'))return null;
        require_once __DIR__.'/main-feed-v1.php';
        return vp3_saved_main_feed_v1($db,$owner)['agent_id']??null;
    }
    $agent=$q->fetchColumn();
    return $agent===false||$agent===null?null:(int)$agent;
}

/** The normal workspace inbox and these targeted wakes use exactly the same
 * revision, duplicate guard, permission checks and encrypted outbox. */
function vp3_alert_resolve_v4(PDO $db,array $row,int $now):string
{
    $owner=(int)$row['owner_user_id'];$device=$row['destination'];$created=(int)$row['created_epoch'];
    if($created<=$now-3600)return 'expired';
    $e=vp3_phone_agent_workspace_enrollment_v1($db,$owner,$device);
    if(!$e||$row['grant_ref']!==$e['grant_id']||(int)$e['notifications_since_epoch']>$created)return 'grant_changed';
    $ctx=vp3_phone_agent_workspace_worker_scope_v1($db,$e,$now);
    $agent=(int)$e['selected_agent_id'];$kind=$row['kind'];$ref=$row['source_ref'];
    if(in_array($kind,['agent_post','image_ready'],true)){
        $family='image';
        if($kind==='agent_post'){
            $post=vp3_owner_post_v3($db,$owner,$agent,(int)$ref);
            if(!$post)return 'source_unavailable';
            $meta=json_decode((string)$post['context_json'],true);
            if(($meta['source']??'')==='agent_coding_canvas')return 'canvas_inbox';
            $family=($meta['source']??'')==='agent_connection_gmail_inbox_update'?'gmail_arrival':'agent_result';
        }
        $item=vp3_phone_agent_workspace_source_v1($db,$ctx['user'],$agent,$family,$ref,$now);
        if(!$item)return 'source_unavailable';
        if(($item['notification_eligible']??true)===false)return 'not_eligible';
        if($item['updated_epoch']<=(int)$e['notifications_since_epoch'])return 'before_consent';
        $queued=vp3_phone_agent_worker_queue_v1($db,$e,$now,[$item]);
        return $queued['decision']??'not_eligible';
    }
    if(in_array($kind,['phone_stream','phone_location'],true)){
        $q=$db->prepare('SELECT notice_ref FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND kind=? AND id=?');
        $q->execute([$owner,substr($kind,6),$ref]);
        $id=$q->fetchColumn();
    }elseif(in_array($kind,['opportunity','listening','youtube_play','playlist_play'],true)){
        $q=$db->prepare('SELECT notice_ref FROM vp3_phone_owner_notices_v1 WHERE owner_user_id=? AND device_id=? AND kind=? AND source_key=?');
        $q->execute([$owner,$device,$kind,hash('sha256',$agent.':'.$ref)]);
        // Capacity can fail after the notice was stored. Keep the first read:
        // a second fetch on the same cursor would discard the saved notice.
        $id=$q->fetchColumn();
        if(!$id){
            vp3_owner_activity_phone_v3($db,$owner,$kind,$ref,$created,$device,$e['grant_id']);
            $q->execute([$owner,$device,$kind,hash('sha256',$agent.':'.$ref)]);
            $id=$q->fetchColumn();
        }
    }else return 'not_eligible';
    if(!$id)return 'source_unavailable';
    $source=['type'=>'owner_notice','id'=>$id,'revision'=>1,'grant_id'=>$e['grant_id'],'expires_epoch'=>$created+3600];
    if(!vp3_phone_push_source_current_v1($db,$ctx['device'],$source,$now))return 'source_unavailable';
    $event=vp3_phone_push_event_enqueue_v1($db,$ctx['device'],$source,$now);
    return $event['code']??($event?'outbox':'delivery_disabled');
}

/** Work oldest-first, rotate failures and preserve capacity skips for another pass.
 * Concurrent workers may select the same ID. The native outbox owns the send lock. */
function vp3_alert_resume_v4(PDO $db,int $now,int $limit=12):void
{
    if(!schema_metadata_table_exists($db,'vp3_alert_targets_v4'))return;
    $q=$db->prepare("SELECT * FROM vp3_alert_targets_v4 WHERE next_epoch>0 AND next_epoch<=? AND channel IN ('phone','owner')
        ORDER BY next_epoch,created_epoch,owner_user_id,destination,kind,LENGTH(source_ref),source_ref LIMIT ".min(50,max(1,$limit)));
    $q->execute([$now]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$rows)return;
    require_once __DIR__.'/phone-agent-workspace-worker-v1.php';
    require_once __DIR__.'/owner-alert-events-v3.php';
    require_once __DIR__.'/owner-phone-alerts-v1.php';
    $save=$db->prepare("UPDATE vp3_alert_targets_v4 SET checked_epoch=?,next_epoch=?,reason=?
        WHERE owner_user_id=? AND channel=? AND destination=? AND grant_ref=? AND kind=? AND source_ref=? AND next_epoch=?");
    foreach($rows as $row){
        try{$reason=$row['channel']==='owner'?vp3_owner_pwa_resolve_v1($db,$row,$now):vp3_alert_resolve_v4($db,$row,$now);}
        catch(Throwable $error){
            $reason=$error instanceof PDOException?'storage_retry':match((int)$error->getCode()){
                401,403,409=>'grant_changed',404,410,422=>'source_unavailable',default=>'worker_retry'};
        }
        $retry=in_array($reason,['storage_retry','worker_retry','queue_capacity'],true);
        $save->execute([$now,$retry?$now+30:0,$reason,$row['owner_user_id'],$row['channel'],$row['destination'],$row['grant_ref'],
            $row['kind'],$row['source_ref'],$row['next_epoch']]);
    }
}
