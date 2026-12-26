<?php
declare(strict_types=1);
require_once __DIR__.'/profile-main-feed-v1.php';
require_once __DIR__.'/owner-phone-alerts-v1.php';
require_once __DIR__.'/alert-history-v4.php';

/** The report is a projection, never a queue drain, receipt or speech claim. */
function vp3_ddd_profile_route_v1(array $row,string $channel,int $index,int $now):array
{
    if(!empty($row['opened']))$row['stage']='opened';
    elseif(!empty($row['shown']))$row['stage']='shown';
    elseif(in_array($row['preview']??null,['display_failed','preview_failed'],true)){
        $row['stage']='not_displayed';$row['reason']=$row['preview'];
    }elseif(!empty($row['expires'])&&(int)$row['expires']<=$now&&in_array($row['stage'],['queued','retry'],true)){
        $row['stage']='expired';$row['retry']=0;
    }
    if(!in_array($row['stage'],['queued','sending','retry','uncertain','accepted','shown','opened',
        'skipped','expired','failed','cancelled','not_displayed','suppressed'],true))$row['stage']='unknown';
    if(!in_array($row['reason']??'',[
        'owner_off','phone_off','no_subscription','expired','key_changed','renew','source_unavailable',
        'no_browser','unavailable','grant_changed','worker_retry','waiting','display_failed','preview_failed',
        'delivery_disabled','transport_unavailable','provider_rejected','subscription_gone','timeout','source_missing',
        'source_expired','source_changed','outbox_missing','not_current','no_match','off'
    ],true))unset($row['reason']);
    return ['channel'=>$channel,'number'=>$index]+vp3_alert_projection_v4($row);
}

/** Batch exact card references for one current grant. Never correlate by time alone. */
function vp3_ddd_profile_routes_v1(PDO $db,array &$events,int $owner,int $now,string $channel,int $index,string $id,string $grant):void
{
    $ids=array_map('strval',array_keys($events));
    if(!$ids)return;
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $main=$channel==='browser';
    $query=$db->prepare("SELECT source_ref AS mid,created_epoch AS created,checked_epoch AS worker,next_epoch AS retry,reason
        FROM vp3_alert_targets_v4 WHERE owner_user_id=? AND channel=? AND destination=? AND grant_ref=?
        AND kind='agent_post' AND source_ref IN ($marks)");
    $query->execute([$owner,$main?'main':'owner',$id,$grant,...$ids]);
    $rows=[];
    foreach($query as $r){
        $r['stage']=$r['retry']?($r['reason']==='waiting'?'queued':'retry'):'skipped';
        if($r['reason']==='waiting')unset($r['retry']);
        if($r['reason']==='outbox'){$r['reason']='outbox_missing';$r['stage']='unknown';}
        $rows[$r['mid']]=$r;
    }
    if($main){
        $query=$db->prepare("SELECT source_ref AS mid,created_epoch AS queued FROM vp3_main_pending_v2
            WHERE installation=? AND kind='agent_post' AND source_ref IN ($marks)");
        $query->execute([$id,...$ids]);
        foreach($query as $r)$rows[$r['mid']]=['stage'=>'queued']+$r;
        $query=$db->prepare("SELECT event_ref,message_id AS mid,source_ref,outcome AS stage,post_epoch AS created,
            attempt_epoch AS attempt,accepted_epoch AS accepted,opened_epoch AS opened,delivery_code AS reason,
            CASE WHEN outcome IN ('shown','opened') THEN observed_epoch ELSE 0 END AS shown,
            CASE WHEN outcome='not_displayed' THEN observed_epoch ELSE 0 END AS failed
            FROM vp3_main_receipts_v2 WHERE installation=? AND category IN ('agent_post','chat')
            AND (message_id IN ($marks) OR (category='agent_post' AND source_ref IN ($marks)))
            ORDER BY attempt_epoch DESC LIMIT 128");
        $query->execute([$id,...$ids,...$ids]);
    }else{
        $preview=schema_metadata_column_exists($db,'vp3_phone_push_outbox_v1','preview_result')?'preview_result':'NULL';
        $query=$db->prepare("SELECT event_ref,source_id,state AS stage,created_epoch AS queued,send_started_epoch AS attempt,
            provider_accepted_epoch AS accepted,client_observed_epoch AS shown,opened_epoch AS opened,last_code AS reason,
            $preview AS preview,attempts,provider_http_status,expires_epoch AS expires,
            CASE WHEN state='retry' THEN available_epoch ELSE 0 END AS retry
            FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND source_grant_id=?
            AND source_type='owner_feed' AND source_id IN ($marks) ORDER BY created_epoch DESC LIMIT 128");
        $query->execute([$owner,$id,$grant,...array_map(fn($mid)=>'agent_post:'.$mid,$ids)]);
    }
    $seen=[];
    foreach($query as $r){
        $mid=$main?(int)($r['mid']?:$r['source_ref']):(int)substr($r['source_id'],11);
        if(!isset($events[$mid])||isset($seen[$mid]))continue;
        $seen[$mid]=true;
        foreach(['worker','queued','created'] as $key)if(isset($rows[$mid][$key]))$r[$key]??=$rows[$mid][$key];
        $rows[$mid]=$r;
    }
    foreach($rows as $mid=>$r)if(isset($events[$mid]))$events[$mid]['routes'][]=vp3_ddd_profile_route_v1($r,$channel,$index,$now);
}

/** Only the saved private Main Feed under a freshly verified Profile role may read these facts.
 * A missing visit binding on an older build is a gap in evidence, never proof of a failed alert. */
function vp3_ddd_profile_delivery_v1(PDO $db,int $owner,int $agent,int $cid,int $now):array
{
    $missing=['status'=>'main_feed_only','events'=>[]];
    $unavailable=['status'=>'unavailable','events'=>[]];
    $matches=static function()use($db,$owner,$agent,$cid){
        $feed=vp3_saved_main_feed_v1($db,$owner);
        return $feed&&$feed['agent_id']===$agent&&$feed['conversation_id']===$cid&&vp3_profile_main_feed_scope_v1($db,$owner);
    };
    try{
        if(!$matches())return $missing;
        $q=$db->prepare("SELECT * FROM (
            SELECT id,created_at,CASE WHEN LENGTH(context_json)<=65536 THEN context_json END AS marker
            FROM chat_messages WHERE conversation_id=? AND role='assistant' AND user_id IS NULL
            ORDER BY id DESC LIMIT 512) recent WHERE marker LIKE '%profile%' ORDER BY id DESC LIMIT 64");
        $q->execute([$cid]);
        $events=[];$source=[];
        foreach($q as $r){
            $marker=json_decode((string)$r['marker'],true,16);
            if(!is_array($marker)||!($kind=vp3_profile_alert_kind_v1($marker)))continue;
            $mid=(int)$r['id'];$block=$marker['profile_alert_v1']??'';
            $events[$mid]=['kind'=>$kind,'message_id'=>$mid,'recorded'=>0,'posted'=>(int)strtotime($r['created_at'].' UTC'),
                'block'=>in_array($block,VP3_PROFILE_ALERT_BLOCKS_V1,true)?$block:'','routes'=>[]];
            $source[$mid]=$marker;
            if(count($events)===25)break;
        }
        $q->closeCursor();
    }catch(Throwable){return $unavailable;}
    $status='ready';$visits=[];$phones=0;$enabled=0;$browsers=0;
    try{
        $hasMs=schema_metadata_column_exists($db,'profile_events','recorded_at_utc_ms');
        $time=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'UNIX_TIMESTAMP(e.created_at)':"strftime('%s',e.created_at)";
        if($hasMs)$time="COALESCE(NULLIF(e.recorded_at_utc_ms,0)/1000,$time)";
        $q=$db->prepare("SELECT $time AS recorded,s.chat_message_id,s.chat_conversation_id,s.chat_agent_id,s.id AS item
            FROM (SELECT id,owner_user_id,created_at".($hasMs?',recorded_at_utc_ms':'')." FROM profile_events
            WHERE owner_user_id=? AND event_type='profile_view' ORDER BY id DESC LIMIT 25) e
            LEFT JOIN profile_speech_items_pa4a s ON s.source_event_id=e.id AND s.owner_user_id=e.owner_user_id AND s.kind='arrival'");
        $q->execute([$owner]);
        foreach($q as $r){
            $mid=(int)$r['chat_message_id'];
            if(!$mid){
                $visits[]=['kind'=>'profile_visit','message_id'=>0,'recorded'=>(int)$r['recorded'],'posted'=>0,'block'=>'unlinked','routes'=>[]];
            }elseif((int)$r['chat_agent_id']===$agent&&(int)$r['chat_conversation_id']===$cid
                &&(int)($source[$mid]['profile_speech']['item_id']??0)===(int)$r['item']){
                $events[$mid]['recorded']=(int)$r['recorded'];
            }
        }
        if($events){
            $marks=implode(',',array_fill(0,count($events),'?'));
            $turnTime=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'UNIX_TIMESTAMP(t.created_at)':"strftime('%s',t.created_at)";
            foreach([
                'profile_speech'=>"SELECT d.chat_message_id,d.created_at_ms/1000 AS stamped FROM profile_speech_items_pa4a d",
                'profile_call'=>"SELECT d.chat_message_id,t.created_at_ms/1000 AS stamped FROM profile_call_deliveries_pa3c d
                    JOIN profile_calls_pa3c t ON t.id=d.call_id AND t.owner_user_id=d.owner_user_id",
                'profile_handoff'=>"SELECT d.chat_message_id,$turnTime AS stamped FROM profile_agent_handoff_deliveries_pa3 d
                    JOIN profile_agent_handoff_turns_pa3 t ON t.id=d.turn_id AND t.owner_user_id=d.owner_user_id"
            ] as $key=>$sql){
                if(!array_column($source,$key))continue;
                $q=$db->prepare($sql." WHERE d.owner_user_id=? AND d.chat_agent_id=? AND d.chat_conversation_id=? AND d.chat_message_id IN ($marks)");
                $q->execute([$owner,$agent,$cid,...array_keys($events)]);
                foreach($q as $r){
                    $mid=(int)$r['chat_message_id'];
                    if(isset($source[$mid][$key])&&!$events[$mid]['recorded'])$events[$mid]['recorded']=(int)$r['stamped'];
                }
            }
        }
    }catch(Throwable){$status='partial';}
    try{
        foreach(vp3_owner_pwa_devices_v1($db,$owner,$now,true) as $device){
            $grant=vp3_owner_pwa_policy_v1($device,$device['control_json'])['main_alerts_v1']??[];
            if(($grant['agent']??null)!==$agent||empty($grant['id']))continue;
            if($phones>=12){$status='partial';break;}
            $phones++;if(!empty($grant['enabled']))$enabled++;
            vp3_ddd_profile_routes_v1($db,$events,$owner,$now,'owner',$phones,$device['id'],$grant['id']);
        }
    }catch(Throwable){$status='partial';}
    try{
        $q=$db->prepare("SELECT installation FROM vp3_main_push_v1 WHERE owner_user_id=? AND agent_id=?
            AND conversation_id=? AND last_result<>'expired' ORDER BY installation LIMIT 13");
        $q->execute([$owner,$agent,$cid]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){
            if($browsers>=12){$status='partial';break;}
            vp3_ddd_profile_routes_v1($db,$events,$owner,$now,'browser',++$browsers,$id,'');
        }
    }catch(Throwable){$status='partial';}
    try{if(!$matches())return $missing;}catch(Throwable){return $unavailable;}
    $events=array_merge(array_values($events),$visits);
    usort($events,fn($a,$b)=>($b['posted']?:$b['recorded'])<=>($a['posted']?:$a['recorded']));
    return compact('status','phones','enabled','browsers')+['events'=>array_slice($events,0,25)];
}
