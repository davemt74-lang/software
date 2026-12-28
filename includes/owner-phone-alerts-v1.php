<?php
declare(strict_types=1);

require_once __DIR__.'/schema-metadata.php';

/**
 * The signed-in owner can subscribe a particular Owner PWA to Main Feed.
 * This is a delivery preference only. It never signs the phone in, changes
 * Inbox grants, or copies a subscription into the browser registration table.
 */
function vp3_owner_pwa_policy_v1(array $d,?string $json):?array
{
    $policy=$json===null?[]:json_decode($json,true,32);
    if(!is_array($policy)||($policy['role']??$d['device_role'])!=='owner'||!empty($policy['assigned']))return null;
    return $policy;
}

function vp3_owner_pwa_devices_v1(PDO $db,int $owner,int $now,bool $subscribedOnly=false):array
{
    if(!schema_metadata_table_exists($db,'vp3_phone_controls_v1'))return [];
    $sql="SELECT d.*,c.policy AS control_json FROM vp3_phone_devices_v1 d
        LEFT JOIN vp3_phone_controls_v1 c ON c.owner_user_id=d.owner_user_id AND c.device_id=d.id
        WHERE d.owner_user_id=? AND d.device_status='approved' AND d.expires_at>?";
    if($subscribedOnly)$sql.=" AND c.policy LIKE '%\"main_alerts_v1\"%'";
    $q=$db->prepare($sql.' ORDER BY d.id');
    $q->execute([$owner,$now]);
    $devices=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $d){
        $policy=vp3_owner_pwa_policy_v1($d,$d['control_json']);
        if($policy===null)continue;
        $ref=substr(hash('sha256','owner-phone:'.$owner.':'.$d['id'].':'.$d['token_hash']),0,32);
        $devices[$ref]=$d;
    }
    return $devices;
}

function vp3_owner_pwa_binding_v1(array $d,array $user,array $feed,?array $subscription):string
{
    return hash('sha256',json_encode([(int)$user['id'],$user['password_hash']??'',$d['id'],$d['token_hash'],
        $feed['agent_id'],$feed['conversation_id'],$subscription['endpoint_hash']??'',
        (int)($subscription['revision']??0),$subscription['key_id']??''],JSON_THROW_ON_ERROR));
}

function vp3_owner_pwa_state_v1(PDO $db,array $d,array $user,array $feed,string $key,int $now,bool $lock=false):array
{
    $policy=vp3_owner_pwa_policy_v1($d,$d['control_json']);
    $grant=$policy['main_alerts_v1']??[];
    $s=vp3_phone_push_row_v1($db,$d,$lock);
    $pref=vp3_phone_notification_preference_v1($db,$d,$lock);
    $binding=vp3_owner_pwa_binding_v1($d,$user,$feed,$s);
    $reason=match(true){
        $policy===null||$d['device_status']!=='approved'||(int)$d['expires_at']<=$now=>'unavailable',
        empty($pref['enabled'])=>'phone_off',
        !$s||$s['state']!=='registered'||$s['credential_hash']!==$d['token_hash']=>'no_subscription',
        $s['expires_epoch']!==null&&(int)$s['expires_epoch']<=$now=>'expired',
        $key===''||$s['key_id']!==$key=>'key_changed',
        empty($grant['enabled'])=>'off',
        ($grant['binding']??'')!==$binding=>'renew',
        default=>'ready',
    };
    $version=substr(hash('sha256',$binding.':'.($grant['id']??'').':'.$reason.':'.$d['device_name']),0,32);
    return compact('binding','grant','reason','version');
}

function vp3_owner_pwa_cards_v1(PDO $db,array $user,array $feed,string $key,int $now,bool $history=false):array
{
    $owner=(int)$user['id'];$cards=[];$activities=[];
    $preview=schema_metadata_column_exists($db,'vp3_phone_push_outbox_v1','preview_result')?'preview_result':'NULL AS preview_result';
    foreach(vp3_owner_pwa_devices_v1($db,$owner,$now) as $ref=>$d){
        $activitySource=null;
        $state=vp3_owner_pwa_state_v1($db,$d,$user,$feed,$key,$now);
        $card=['ref'=>$ref,'label'=>vp3_phone_push_caption_v1($d['device_name'],48)?:'Owner phone',
            'version'=>$state['version'],'reason'=>$state['reason'],'enabled'=>$state['reason']==='ready',
            'agent'=>vp3_phone_push_caption_v1(vp3_phone_agent_workspace_agent_v1($db,$owner,$feed['agent_id'])['name'],40)];
        if($history){
            require_once __DIR__.'/alert-history-v4.php';
            try{
                // Phone chat and other app activity are independent of Main Feed.
                $card['phone_history']=vp3_alert_history_v4($db,$owner,'phone',$d['id'],$now);
            }catch(Throwable){$card['phone_history_error']=true;}
            if($card['enabled']||($state['reason']==='off'&&($state['grant']['binding']??'')===$state['binding'])){
                try{
                    $card['history']=vp3_alert_history_v4($db,$owner,'owner',$d['id'],$now,0,$state['grant']['id'],(int)$feed['conversation_id']);
                }catch(Throwable){$card['history_error']=true;}
            }
        }
        if($card['enabled']){
            // Surface a pending or skipped decision even before an outbox row exists.
            $decision=vp3_phone_sql_v1($db,"SELECT kind,source_ref,created_epoch,reason,next_epoch FROM vp3_alert_targets_v4
                WHERE owner_user_id=? AND channel='owner' AND destination=? AND grant_ref=?
                ORDER BY created_epoch DESC,checked_epoch DESC LIMIT 1",[$owner,$d['id'],$state['grant']['id']])->fetch(PDO::FETCH_ASSOC);
            foreach(['test','owner_feed'] as $type){
                $event=vp3_phone_sql_v1($db,"SELECT source_id,state,created_epoch,client_observed_epoch,opened_epoch,
                    provider_accepted_epoch,expires_epoch,last_code,$preview FROM vp3_phone_push_outbox_v1
                    WHERE owner_user_id=? AND device_id=? AND source_type=? AND source_grant_id=?
                    ORDER BY created_epoch DESC,event_ref DESC LIMIT 1",[$owner,$d['id'],$type,$state['grant']['id']])->fetch(PDO::FETCH_ASSOC);
                if($type==='owner_feed'&&$decision&&$decision['reason']!=='outbox'
                    &&(!$event||(int)$decision['created_epoch']>(int)$event['created_epoch'])){
                    $activitySource=$decision['source_ref'];
                    $card['activity']=['stage'=>$decision['next_epoch']?($decision['reason']==='waiting'?'queued':'retry'):'skipped',
                        'age'=>max(0,$now-(int)$decision['created_epoch']),'kind'=>$decision['kind'],'code'=>$decision['reason']];
                    continue;
                }
                if(!$event)continue;
                $stage=match(true){
                    !empty($event['opened_epoch'])=>'opened',
                    !empty($event['client_observed_epoch'])=>'shown',
                    in_array($event['preview_result'],['display_failed','preview_failed'],true)=>'not_displayed',
                    in_array($event['state'],['failed','cancelled','expired'],true)=>$event['state'],
                    !empty($event['provider_accepted_epoch'])=>'accepted',
                    (int)$event['expires_epoch']<=$now=>'expired',
                    in_array($event['state'],['retry','uncertain'],true)=>$event['state'],
                    default=>'queued'};
                if($type==='owner_feed')$activitySource=explode(':',$event['source_id'],2)[1]??'';
                $card[$type==='test'?'test':'activity']=['stage'=>$stage,'age'=>max(0,$now-(int)$event['created_epoch']),
                    'kind'=>$type==='test'?'test':explode(':',$event['source_id'],2)[0],
                    'code'=>$event['last_code'],'trace'=>substr(hash('sha256',$event['source_id']),0,12)];
            }
        }
        if(($card['activity']['kind']??null)==='agent_post'&&isset($activitySource))
            $activities[count($cards)]=['kind'=>'agent_post','message_id'=>$activitySource];
        $cards[]=$card;
    }
    if($activities){
        require_once __DIR__.'/alert-history-v4.php';
        vp3_alert_label_posts_v4($db,$owner,(int)$feed['conversation_id'],$activities,true);
        foreach($activities as $n=>$activity)$cards[$n]['activity']['kind']=$activity['kind'];
    }
    return $cards;
}

/** Owner session, same-origin and CSRF are checked by main-feed-push-v1.php.
 * Approval changes serialize on the account. A test only queues an opaque
 * reference, with the exact device, approval, subscription and preference locked. */
function vp3_owner_pwa_control_v1(PDO $db,array $user,array $input,int $now):array
{
    $action=$input['action'];
    $test=$action==='phone_test';
    vp3_phone_push_need_v1(!array_diff(array_keys($input),['action','endpoint_hash','phone','version','request_id'])
        &&is_string($input['phone']??null)&&is_string($input['version']??null)
        &&(!$test||(is_string($input['request_id']??null)&&preg_match('/^[a-f0-9]{32}$/D',$input['request_id']))));
    return request_performance_poll_transaction_v1($db,static fn()=>vp3_phone_transaction_v1($db,static function()use($db,$user,$input,$action,$test,$now):array{
        $user=vp3_phone_agent_workspace_owner_v1($db,$user,!$test);
        $owner=(int)$user['id'];
        $match=vp3_owner_pwa_devices_v1($db,$owner,$now)[$input['phone']]??null;
        vp3_phone_push_need_v1($match!==null,403);
        $d=vp3_phone_row_v1($db,$owner,$match['id']);
        $c=vp3_phone_dashboard_control_v1($db,$d);
        if($test){
            $revision=vp3_phone_sql_v1($db,'SELECT revision FROM vp3_phone_controls_v1 WHERE owner_user_id=? AND device_id=?'.vp3_phone_lock_v1($db),
                [$owner,$d['id']])->fetchColumn();
            vp3_phone_push_need_v1($revision!==false&&(int)$revision===$c['revision'],409);
        }
        $d['control_json']=json_encode($c['policy'],JSON_THROW_ON_ERROR);
        $feed=vp3_main_push_feed_v1($db,$user);
        $push=vp3_phone_push_config_v1($db);
        $key=$push?hash('sha256',$push['public_key']):'';
        $state=vp3_owner_pwa_state_v1($db,$d,$user,$feed,$key,$now,true);
        vp3_phone_push_need_v1(hash_equals($state['version'],$input['version'])&&$state['reason']!=='unavailable',409);
        if($test){
            vp3_phone_push_need_v1($state['reason']==='ready'&&vp3_main_test_available_v1(vp3_phone_push_delivery_status_v1($db,$now),$now),409);
            vp3_phone_push_delivery_enqueue_v1($db,$d,['type'=>'test','id'=>$input['request_id'],'revision'=>1,
                'grant_id'=>$state['grant']['id'],'expires_epoch'=>$now+600],$now,'vp3_phone_push_source_current_v1');
            vp3_cloud_alert_wake_v1($db);
        }else{
            $enable=$action==='phone_enable';
            vp3_phone_push_need_v1($enable?in_array($state['reason'],['off','renew'],true):$action==='phone_disable',409);
            $c['policy']['main_alerts_v1']=['id'=>bin2hex(random_bytes(16)),'binding'=>$state['binding'],
                'enabled'=>$enable,'since'=>$now,'agent'=>$feed['agent_id']];
            vp3_phone_dashboard_save_v1($db,$d,$c);
        }
        return ['owner_phones'=>vp3_owner_pwa_cards_v1($db,$user,$feed,$key,$now)];
    }));
}

/** Only opaque references join the same commit as the saved Main Feed event. */
function vp3_owner_pwa_capture_v1(PDO $db,int $owner,string $kind,string $ref,int $now):void
{
    if(!schema_metadata_table_exists($db,'vp3_alert_targets_v4'))return;
    foreach(vp3_owner_pwa_devices_v1($db,$owner,$now,true) as $d){
        $grant=vp3_owner_pwa_policy_v1($d,$d['control_json'])['main_alerts_v1']??null;
        if(!$grant||$now<$grant['since'])continue;
        // An unrelated agent may still have an authorized companion Inbox.
        // Never consume its alert or report it as skipped by the owner's switch.
        $agent??=vp3_alert_source_agent_v4($db,$owner,$kind,$ref);
        if($agent===null)return;
        if($agent!==$grant['agent'])continue;
        vp3_alert_target_v4($db,$owner,'owner',$d['id'],$grant['id'],$kind,$ref,$now,$grant['enabled']?'waiting':'owner_off',$now);
        if($grant['enabled'])vp3_cloud_alert_wake_v1($db);
    }
}

/** Only suppress an overlapping companion alert when the owner slideout
 * already controls this exact event. Never suppress phone replies or drafts. */
function vp3_owner_pwa_handles_v1(PDO $db,array $device,string $kind,string $ref):bool
{
    if(!schema_metadata_table_exists($db,'vp3_alert_targets_v4'))return false;
    return (bool)vp3_phone_sql_v1($db,"SELECT 1 FROM vp3_alert_targets_v4 WHERE owner_user_id=? AND channel='owner'
        AND destination=? AND kind=? AND source_ref=? LIMIT 1",[(int)$device['owner_user_id'],$device['id'],$kind,$ref])->fetchColumn();
}

function vp3_owner_pwa_resolve_v1(PDO $db,array $row,int $now):string
{
    $created=(int)$row['created_epoch'];
    if($created<=$now-3600)return 'expired';
    $d=vp3_phone_sql_v1($db,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',
        [$row['owner_user_id'],$row['destination']])->fetch(PDO::FETCH_ASSOC);
    if(!$d)return 'grant_changed';
    $source=['type'=>'owner_feed','id'=>$row['kind'].':'.$row['source_ref'],'revision'=>1,
        'expires_epoch'=>$created+3600,'grant_id'=>$row['grant_ref']];
    if(!vp3_owner_pwa_caption_v1($db,$d,$source,$now,false))return 'source_unavailable';
    $result=vp3_phone_push_event_enqueue_v1($db,$d,$source,$now);
    return $result['code']??($result?'outbox':'delivery_disabled');
}

/** Validate the current account, pairing, PWA and source at queue, send, display
 * and tap. No Inbox access, sign-in token or private destination is delegated. */
function vp3_owner_pwa_caption_v1(PDO $db,array $d,array $source,int $now,bool $preview):?array
{
    require_once __DIR__.'/main-feed-push-worker-v1.php';
    $owner=(int)$d['owner_user_id'];
    $d['control_json']=vp3_phone_sql_v1($db,'SELECT policy FROM vp3_phone_controls_v1 WHERE owner_user_id=? AND device_id=?',
        [$owner,$d['id']])->fetchColumn()?:null;
    $feed=vp3_saved_main_feed_v1($db,$owner);
    if(!$feed)return null;
    $user=vp3_phone_agent_workspace_user_v1($db,$owner);
    $key=hash('sha256',vp3_phone_push_config_v1($db)['public_key']??'');
    $state=vp3_owner_pwa_state_v1($db,$d,$user,$feed,$key,$now);
    if($state['reason']!=='ready'||$state['grant']['id']!==($source['grant_id']??null))return null;
    if($source['type']==='test'){
        $body='Your Main Feed test reached this phone.';
    }else{
        [$kind,$ref]=array_pad(explode(':',$source['id'],2),2,'');
        $created=(int)$source['expires_epoch']-3600;
        if($ref===''||$created<$state['grant']['since'])return null;
        $row=$feed+['owner_user_id'=>$owner,'allow_preview'=>$preview];
        $item=vp3_main_native_v2($db,$row,['kind'=>$kind,'source_ref'=>$ref,'created_epoch'=>$created],$now);
        if(empty($item['body']))return null;
        $body=$item['body'];
    }
    $title=vp3_phone_agent_workspace_agent_v1($db,$owner,$feed['agent_id'])['name'];
    return ['title'=>vp3_phone_push_caption_v1($title,40)?:'Your agent','body'=>vp3_phone_push_caption_v1($body,160)];
}
