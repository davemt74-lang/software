<?php
declare(strict_types=1);
require_once __DIR__.'/alert-history-v4.php';
require_once __DIR__.'/phone-alert-routing-v1.php';
require_once __DIR__.'/notification-diagnostics-v1.php';

/** Show the signed-in owner which route is missing without exposing endpoints or grants. */
function vp3_main_alert_health_v3(PDO $db,int $owner,array $feed,string $password,string $key,?string $installation,int $now):array
{
    $state=['phones'=>0,'registered'=>0,'authorized'=>0,'wrong_agent'=>0,'off'=>0,'renew'=>0,'deferred'=>0,'available'=>false];
    $companions=$state;
    unset($companions['available']);
    $args=[$owner,$feed['agent_id'],$feed['conversation_id'],$password,$key];
    $q=$db->prepare("SELECT COUNT(*) FROM vp3_main_push_v1 WHERE owner_user_id=? AND agent_id=? AND conversation_id=?
        AND owner_hash=? AND key_id=? AND last_result<>'expired'");
    $q->execute($args);
    $state['browsers']=(int)$q->fetchColumn();
    $agent=vp3_phone_agent_workspace_agent_v1($db,$owner,$feed['agent_id']);
    $state['agent']=vp3_phone_push_caption_v1($agent['name'],40)?:'Your agent';
    $state['feed_scope']=$feed['agent_id']===0?'original':'named';
    if($installation&&schema_metadata_table_exists($db,'vp3_main_receipts_v2')){
        $q=$db->prepare("SELECT category,outcome,attempt_epoch FROM vp3_main_receipts_v2
            WHERE installation=? AND category<>'test' AND attempt_epoch>=? ORDER BY attempt_epoch DESC,event_ref DESC LIMIT 1");
        $q->execute([$installation,$now-86400]);
        if($event=$q->fetch(PDO::FETCH_ASSOC)){
            $state['last']=['kind'=>$event['category'],'outcome'=>$event['outcome'],'age'=>max(0,$now-(int)$event['attempt_epoch'])];
        }
    }
    $state['devices']=[];
    $q=$db->prepare('SELECT installation,agent_id,conversation_id,owner_hash,key_id,last_result,next_at,test_pending,test_at
        FROM vp3_main_push_v1 WHERE owner_user_id=? ORDER BY installation');
    $q->execute([$owner]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $i=>$browser){
        $id=$browser['installation'];
        $reason=match(true){
            !hash_equals($password,$browser['owner_hash'])=>'renew_approval',
            (int)$browser['agent_id']!==$feed['agent_id']||(int)$browser['conversation_id']!==$feed['conversation_id']=>'wrong_agent',
            $browser['last_result']==='expired'=>'expired',
            $browser['key_id']!==$key||$key===''=>'key_changed',
            default=>'ready'};
        $history=vp3_alert_history_v4($db,$owner,'main',$id,$now,(int)$browser['next_at'],'',(int)$feed['conversation_id']);
        $created=(int)$browser['test_at'];
        if($created>0&&$created>=$now-86400){
            $same=array_filter($history['tests'],static fn($event)=>($event['created']??0)===$created);
            $last=reset($same);
            $expiry=vp3_main_test_expiry_v1($created,$now,$last['stage']??null);
            if($expiry||$browser['test_pending']){
                $history['test']=['kind'=>'test','stage'=>$expiry??'queued','created'=>$created,'attempts'=>count($same)];
                array_unshift($history['tests'],$history['test']);
            }
        }
        $state['devices'][]=['channel'=>'main','label'=>$id===$installation?'This browser':'Main Feed browser '.($i+1),
            'here'=>$id===$installation,'reason'=>$reason,'registered'=>$reason==='ready','agent'=>$state['agent']]+$history;
    }
    foreach(['main','phone'] as $channel){
        $missed=vp3_alert_history_v4($db,$owner,$channel,'',$now)['activity'];
        if($missed)$state['unrouted'][$channel]=$missed;
    }
    $state['available']=true;
    require_once __DIR__.'/owner-phone-alerts-v1.php';
    $personal=array_flip(array_column(vp3_owner_pwa_devices_v1($db,$owner,$now),'id'));
    $state['owner_phones']=count($personal);
    foreach(['vp3_phone_devices_v1','vp3_phone_agent_enrollments_v1','vp3_phone_push_subscriptions_v1','vp3_phone_notification_preferences_v1'] as $table)
        if(!schema_metadata_table_exists($db,$table))return $state;
    $routes=schema_metadata_table_exists($db,'vp3_phone_alert_routes_v1');
    $route=$routes?"COALESCE(a.route,'now')":"'now'";
    $join=$routes?"LEFT JOIN vp3_phone_alert_routes_v1 a ON a.owner_user_id=d.owner_user_id AND a.device_id=d.id
        AND a.credential_hash=d.token_hash AND a.category='activity'":'';
    $q=$db->prepare("SELECT d.id,d.device_name,d.owner_user_id,g.grant_id,g.conversation_id,$route AS route,g.enabled,g.notifications_enabled,g.notifications_since_epoch,g.selected_agent_id,g.owner_fingerprint,
        g.credential_hash,d.token_hash,COALESCE(p.enabled,1) AS permitted,s.state,s.key_id,s.expires_epoch
        FROM vp3_phone_devices_v1 d
        LEFT JOIN vp3_phone_agent_enrollments_v1 g ON g.owner_user_id=d.owner_user_id AND g.device_id=d.id
        LEFT JOIN vp3_phone_push_subscriptions_v1 s ON s.owner_user_id=d.owner_user_id AND s.device_id=d.id AND s.credential_hash=d.token_hash
        LEFT JOIN vp3_phone_notification_preferences_v1 p ON p.owner_user_id=d.owner_user_id AND p.device_id=d.id
        $join WHERE d.owner_user_id=? AND d.device_status='approved' AND d.expires_at>? ORDER BY d.id");
    $q->execute([$owner,$now]);
    $state['available']=true;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $d){
        $isOwner=isset($personal[$d['id']]);
        $registered=$d['state']==='registered'&&$key!==''&&$d['key_id']===$key&&($d['expires_epoch']===null||(int)$d['expires_epoch']>$now);
        $selected=null;$name='';
        if($d['enabled']){
            $selected=(int)$d['selected_agent_id'];
            try{$name=vp3_phone_push_caption_v1(vp3_phone_agent_workspace_agent_v1($db,$owner,$selected)['name'],40);}
            catch(RuntimeException $error){if($error instanceof PDOException)throw $error;}
        }
        $reason=match(true){
            !$d['enabled']=>'chat_only',
            $d['credential_hash']!==$d['token_hash']=>'pairing_changed',
            !hash_equals($password,(string)$d['owner_fingerprint'])=>'renew_approval',
            $name==='' => 'agent_unavailable',
            $selected!==$feed['agent_id']=>'wrong_agent',
            !$d['permitted']=>'phone_off',
            !$d['notifications_enabled']||!(int)$d['notifications_since_epoch']=>'inbox_off',
            !$registered&&$d['state']==='registered'&&$d['key_id']!==$key=>'key_changed',
            !$registered&&$d['expires_epoch']!==null&&(int)$d['expires_epoch']<=$now=>'expired',
            !$registered=>'no_subscription',
            $d['route']!=='now'=>'deferred',
            default=>'ready'};
        // Preserve the all-phone Inbox audit (including valid and stale Inbox
        // grants on owner devices). Only companion counts drive Inbox guidance.
        $counter=match(true){
            !$d['enabled']=>null,
            in_array($reason,['renew_approval','pairing_changed'],true)=>'renew',
            $selected!==$feed['agent_id']=>$isOwner?null:'wrong_agent',
            !$d['permitted']||!$d['notifications_enabled']||!(int)$d['notifications_since_epoch']=>'off',
            $d['route']!=='now'=>'deferred',
            $reason==='ready'=>'authorized',
            default=>null};
        ++$state['phones'];
        if($registered)++$state['registered'];
        if($counter!==null)++$state[$counter];
        if($isOwner)continue;
        ++$companions['phones'];
        if($registered)++$companions['registered'];
        if($counter!==null)++$companions[$counter];
        $d['device_id']=$d['id'];
        $approval=!$d['enabled']?'none':(vp3_phone_agent_device_marker_v1($db,$d)?'device':'owner_session');
        $routes=vp3_phone_alert_routes_v1($db,$d);
        $state['devices'][]=['channel'=>'phone','label'=>vp3_phone_push_caption_v1($d['device_name'],48)?:'Connected phone',
            'registered'=>$registered,'approval'=>$approval,'agent'=>$name,'reason'=>$reason,
            'agent_scope'=>$selected===null?null:($selected===0?'original':'named'),
            'notifications'=>(bool)$d['permitted'],'inbox'=>!empty($d['notifications_enabled'])&&!!$d['notifications_since_epoch'],
            'activity_route'=>$d['route'],'draft_route'=>$routes['draft']??'now']
            +vp3_alert_history_v4($db,$owner,'phone',$d['id'],$now);
    }
    if($personal)$state['companions']=$companions;
    if($personal&&!$companions['phones'])unset($state['unrouted']['phone']);
    return $state;
}
