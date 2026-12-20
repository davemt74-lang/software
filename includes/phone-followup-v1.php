<?php
declare(strict_types=1);

/** Delivery belongs to one request on one approved pairing and communication
 * revision. A push receipt never implies that the holder provided an answer. */
function vp3_followup_install_v1(PDO $pdo):void
{
    foreach(['accepted_epoch','owner_reminder_epoch','delivery_alert_epoch'] as $column){
        if(schema_metadata_column_exists($pdo,'vp3_phone_information_v1',$column))continue;
        try{$pdo->exec("ALTER TABLE vp3_phone_information_v1 ADD COLUMN $column BIGINT NOT NULL DEFAULT 0");}
        catch(PDOException $e){if(!schema_metadata_column_exists($pdo,'vp3_phone_information_v1',$column))throw $e;}
    }
}

function vp3_followup_ready_v1(PDO $pdo):bool
{
    return schema_metadata_column_exists($pdo,'vp3_phone_information_v1','delivery_alert_epoch');
}

function vp3_followup_kind_v1(string $kind):string
{
    return match($kind){
        'photo_request'=>'photo request','file_request'=>'file request','question'=>'question',
        'task'=>'task request','availability'=>'availability request','file_share'=>'shared file',default=>'update'
    };
}

/** Fetch only status evidence, never the outbound payload, push endpoint or file. */
function vp3_followup_events_v1(PDO $pdo,array $d,array $p,array $ids):array
{
    if(!$ids||!vp3_phone_push_delivery_ready_v1($pdo))return [];
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $preview=schema_metadata_column_exists($pdo,'vp3_phone_push_outbox_v1','preview_result')?'preview_result':"'' AS preview_result";
    $sql="SELECT source_id,source_wake_revision,state,created_epoch,updated_epoch,expires_epoch,available_epoch,
        client_observed_epoch,opened_epoch,provider_accepted_epoch,last_code,$preview
        FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=?
        AND source_type='agent_request' AND source_wake_revision<1000000000 AND source_revision=? AND source_id IN ($marks)
        ORDER BY source_wake_revision DESC,created_epoch DESC,event_ref DESC";
    $events=[];
    foreach(vp3_phone_sql_v1($pdo,$sql,[$d['owner_user_id'],$d['id'],$d['token_hash'],$p['revision'],...$ids])->fetchAll(PDO::FETCH_ASSOC) as $event)
        $events[$event['source_id']][]=$event;
    return $events;
}

function vp3_followup_progress_v1(array $r,array $p,array $events,int $now):array
{
    $state=vp3_phone_information_state_v1($r,$p,$now);
    $shown=$opened=0;
    foreach($events as $event){
        $display=(int)$event['client_observed_epoch'];$tap=(int)$event['opened_epoch'];
        if($display&&(!$shown||$display<$shown))$shown=$display;
        if($tap&&(!$opened||$tap<$opened))$opened=$tap;
    }
    $latest=$events[0]??null;
    $stage=$latest?vp3_phone_assist_receipt_v1($latest,$now):'no_push';
    if($latest&&$stage==='queued'&&(int)$latest['available_epoch']>$now)$stage='scheduled';
    $answered=in_array($state,['completed','declined','acknowledged'],true);
    return ['sent'=>(int)$r['created_epoch'],'displayed'=>$shown,'opened'=>$opened,
        'accepted'=>(int)($r['accepted_epoch']??0),'responded'=>$answered?(int)$r['updated_epoch']:0,
        'completed'=>in_array($state,['completed','acknowledged'],true)?(int)$r['updated_epoch']:0,
        'state'=>$state,'delivery'=>$stage,'reminded'=>(int)($r['owner_reminder_epoch']??0),
        'can_remind'=>array_key_exists('owner_reminder_epoch',$r)&&$state==='pending'
            &&(int)$r['owner_reminder_epoch']===0&&empty($r['remind_epoch'])
            &&!in_array($stage,['queued','retry','scheduled','uncertain'],true)];
}

/** Recheck consent, holder snoozes and the version while holding the same owner
 * lock as worker dispatch. A reminder reuses this exchange, never copies it. */
function vp3_followup_remind_v1(PDO $pdo,array $d,array $p,array $r,array $input,int $now):array
{
    vp3_phone_information_need_v1(vp3_followup_ready_v1($pdo),503);
    $version=$input['version']??null;
    vp3_phone_information_need_v1(is_int($version)&&$version>0&&($input['confirmed']??false)===true);
    $id=$r['exchange_id'];
    if((int)$r['owner_reminder_epoch']>0&&$version+1===(int)$r['version'])
        return vp3_phone_information_list_v1($pdo,$d,$p,$now,$id);
    $events=vp3_followup_events_v1($pdo,$d,$p,[$id]);
    $status=vp3_followup_progress_v1($r,$p,$events[$id]??[],$now);
    vp3_phone_information_need_v1($status['can_remind']&&$version===(int)$r['version'],409);
    vp3_phone_information_need_v1(!empty(vp3_phone_notification_preference_v1($pdo,$d,true)['enabled']),409);
    $update=vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_information_v1 SET owner_reminder_epoch=?,version=version+1
        WHERE owner_user_id=? AND device_id=? AND exchange_id=? AND version=? AND owner_reminder_epoch=0 AND state='pending'",
        [$now,$d['owner_user_id'],$d['id'],$id,$version]);
    vp3_phone_information_need_v1($update->rowCount()===1,409);
    $receipt=vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'agent_request','id'=>$id,'revision'=>(int)$p['revision'],
        'wake_revision'=>$version+1,'expires_epoch'=>(int)$r['expires_epoch']],$now);
    vp3_phone_information_need_v1(($receipt['state']??null)==='queued',409);
    return vp3_phone_information_list_v1($pdo,$d,$p,$now,$id);
}

function vp3_followup_can_notify_v1(PDO $pdo,array $d,int $now):bool
{
    if(!vp3_phone_push_delivery_ready_v1($pdo)||empty(vp3_phone_notification_preference_v1($pdo,$d)['enabled']))return false;
    $sub=vp3_phone_push_row_v1($pdo,$d);
    return $sub&&$sub['state']==='registered'&&$sub['credential_hash']===$d['token_hash']
        &&($sub['expires_epoch']===null||(int)$sub['expires_epoch']>$now)
        &&!empty(vp3_phone_push_delivery_config_v1($pdo)['enabled']);
}

function vp3_followup_list_v1(PDO $pdo,array $d,array $data,int $now):array
{
    if(empty($data['items'])||!vp3_followup_ready_v1($pdo))return $data;
    $p=vp3_phone_communication_row_v1($pdo,$d);
    if(!vp3_phone_information_allowed_v1($p))return $data;
    $ids=array_column($data['items'],'exchange_id');
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $rows=vp3_phone_sql_v1($pdo,"SELECT exchange_id,version,profile_revision,created_epoch,updated_epoch,expires_epoch,
        state,accepted_epoch,owner_reminder_epoch,remind_epoch FROM vp3_phone_information_v1
        WHERE owner_user_id=? AND device_id=? AND profile_id=? AND profile_revision=? AND exchange_id IN ($marks)",
        [$d['owner_user_id'],$d['id'],$p['profile_id'],$p['revision'],...$ids])->fetchAll(PDO::FETCH_ASSOC);
    $byId=array_column($rows,null,'exchange_id');
    $events=vp3_followup_events_v1($pdo,$d,$p,$ids);
    $enabled=vp3_followup_can_notify_v1($pdo,$d,$now);
    foreach($data['items'] as &$item){
        $id=$item['exchange_id'];
        if(!isset($byId[$id]))continue;
        $progress=vp3_followup_progress_v1($byId[$id],$p,$events[$id]??[],$now);
        $progress['can_remind']=$progress['can_remind']&&$enabled;
        $item['progress']=$progress;
    }
    unset($item);
    return $data;
}

function vp3_followup_plan_v1(string $text):?array
{
    $text=str_replace('’',"'",$text);
    $type='(?:(photo|picture|image|file|document|task|availability|information) )?(request|question|update)';
    $ref='(?: #([a-f0-9]{8,32}))?';
    $which='(?:my |the )?(?:(last|latest|most recent) )?';
    $verb='(?:get|got|receive|received|see|seen|open|opened|accept|accepted|answer|answered|complete|completed|respond to|responded to|reply to|replied to)';
    if(preg_match('/^(?:did|has) (.{1,60}?) '.$verb.' '.$which.$type.$ref.'$/iu',$text,$m)){
        [, $target,$latest,$kind,$noun]=$m;$prefix=$m[5]??'';
    }elseif(preg_match('/^(?:(?:show|check)(?: me)? (?:the )?(?:delivery |status of )?|what(?: is|\x27s) the status of |track )'.$which.$type.$ref.'(?: (?:to|for|on|from) (.{1,60}?))?$/iu',$text,$m)){
        [, $latest,$kind,$noun]=$m;$prefix=$m[4]??'';$target=$m[5]??'';
        if(!$prefix&&!$kind&&!$target)return null;
    }elseif(preg_match('/^(?:did|has) (.{1,60}?) (?:respond|responded|reply|replied|send the photo|sent the photo)(?: yet)?$/iu',$text,$m)){
        $target=$m[1];$kind=preg_match('/photo(?: yet)?$/i',$text)?'photo':'';
        return ['action'=>'followup','target'=>$target,'kind'=>$kind?'photo_request':'','latest'=>false,'prefix'=>'','implicit'=>true];
    }else return null;
    $kind=match(strtolower($kind?:$noun)){
        'photo','picture','image'=>'photo_request','document','file'=>'file_request',
        'question'=>'question','update'=>'update','task'=>'task','availability'=>'availability',default=>''
    };
    return ['action'=>'followup','target'=>$target,'kind'=>$kind,'latest'=>$latest!=='','prefix'=>strtolower($prefix)];
}

/** Main Feed may show owner request status. Test-mode and workspace-specific
 * responses keep their original private conversation boundary. */
function vp3_followup_visible_v1(PDO $pdo,int $uid,int $aid,int $cid,array $row):bool
{
    $origin=vp3_phone_information_test_origin_v1($pdo,$uid,$row['exchange_id']);
    if($origin!==null)return vp3_phone_information_chat_scope_v1($pdo,$uid,$aid,$cid,$row);
    $feed=vp3_main_feed_v1($pdo,$uid);
    if($feed&&$feed['conversation_id']===$cid&&$feed['agent_id']===$aid)return true;
    return schema_metadata_table_exists($pdo,'vp3_paired_phone_threads_v1')&&vp3_phone_information_chat_scope_v1($pdo,$uid,$aid,$cid,$row);
}

function vp3_followup_find_v1(PDO $pdo,array $d,array $p,int $now,string $kind='',string $prefix=''):array
{
    if(!vp3_phone_communication_active_v1($d,$now)||!vp3_phone_information_allowed_v1($p))return [];
    $sql="SELECT exchange_id,owner_user_id,device_id,profile_id,profile_revision,version,kind,state,created_epoch,
        updated_epoch,expires_epoch,accepted_epoch,remind_epoch,owner_reminder_epoch,delivery_alert_epoch
        FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND profile_id=? AND profile_revision=? AND created_epoch>?";
    $params=[$d['owner_user_id'],$d['id'],$p['profile_id'],$p['revision'],$now-VP3_PHONE_INFO_RETENTION_V1];
    if($kind!==''){$sql.=' AND kind=?';$params[]=$kind;}
    if($prefix!==''){$sql.=' AND exchange_id LIKE ?';$params[]=$prefix.'%';}
    return vp3_phone_sql_v1($pdo,$sql.' ORDER BY created_epoch DESC,exchange_id DESC LIMIT 250',$params)->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_followup_chat_v1(PDO $pdo,int $uid,int $aid,int $cid,array $plan):array
{
    vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,true,true);
    if(!vp3_followup_ready_v1($pdo))return ['Run Database Upgrade for request tracking.','health'];
    $now=time();
    $devices=vp3_phone_sql_v1($pdo,"SELECT id,device_name AS name,device_role AS role FROM vp3_phone_devices_v1
        WHERE owner_user_id=? AND device_status='approved' AND expires_at>? ORDER BY device_name,id",[$uid,$now])->fetchAll(PDO::FETCH_ASSOC);
    $phones=vp3_phone_chat_matches_v1($devices,$plan['target']);
    if(!$phones&&$plan['target']!==''){
        // “Dave” may refer to “Dave's iPhone”. Retain every exact stem
        // match so the owner can choose when there are several devices.
        $stem=vp3_phone_chat_name_key_v1($plan['target']);
        $phones=array_values(array_filter($devices,static fn($phone)=>
            preg_replace('/(?:\x27s)? (?:phone|iphone|android)$/u','',vp3_phone_chat_name_key_v1($phone['name']))===$stem));
    }
    if(!$phones)return ['I could not match that approved phone. Check the exact name in Phone Tracking.','health'];
    if(count($phones)>1&&!$plan['prefix'])return ['Which phone? Use the name from Phone Tracking or ask about a specific request #ID.','health'];
    $matches=[];
    foreach($phones as $phone){
        $d=vp3_phone_row_v1($pdo,$uid,$phone['id']);
        $p=vp3_phone_communication_row_v1($pdo,$d,true);
        foreach(vp3_followup_find_v1($pdo,$d,$p,$now,$plan['kind'],$plan['prefix']) as $row){
            if(!vp3_followup_visible_v1($pdo,$uid,$aid,$cid,$row+['token_hash'=>$d['token_hash']]))continue;
            $matches[]=$row;
            if(count($matches)>=5)break 2;
            if($plan['latest']&&!$plan['prefix'])break;
        }
    }
    if(!$matches)return ['No matching request is available in this private Chat. Check the phone name and both request permissions.','health'];
    if(count($matches)>1){
        $choices=array_map(static fn($r)=>'#'.substr($r['exchange_id'],0,8).' · '.vp3_followup_kind_v1($r['kind']).' · '.gmdate('M j H:i',$r['created_epoch']).' UTC',$matches);
        return ["Which request? Ask “Check request #” followed by its ID, or ask for the latest one.\n".implode("\n",$choices),'health'];
    }
    // Store only the reference. Every history read rechecks the current grant.
    return [$matches[0]['exchange_id'],'followup','device_id'=>$matches[0]['device_id']];
}

function vp3_followup_result_v1(PDO $pdo,array $turn):array
{
    $uid=(int)$turn['owner_user_id'];$aid=(int)$turn['agent_id'];$cid=(int)$turn['conversation_id'];
    $device=$turn['map_device_id'];$id=$turn['answer'];$now=time();
    $denied=['answer'=>'This request is no longer available in this Chat.','actions'=>[]];
    vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,false,true);
    if(!vp3_followup_ready_v1($pdo)||!preg_match('/^[a-f0-9]{32}$/D',$id))return $denied;
    $d=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$uid,$device])->fetch(PDO::FETCH_ASSOC);
    if(!$d)return $denied;
    $p=vp3_phone_communication_row_v1($pdo,$d);
    $r=vp3_followup_find_v1($pdo,$d,$p,$now,'',$id)[0]??null;
    if(!$r||!vp3_followup_visible_v1($pdo,$uid,$aid,$cid,$r+['token_hash'=>$d['token_hash']]))return $denied;
    $events=vp3_followup_events_v1($pdo,$d,$p,[$id]);
    $info=vp3_followup_progress_v1($r,$p,$events[$id]??[],$now);
    $name=vp3_phone_chat_label_v1(['name'=>$d['device_name']]);
    $stamp=static fn(int $t)=>gmdate('M j H:i',$t).' UTC';
    $pending=in_array($info['state'],['pending','accepted'],true);
    $title=$name.' · '.ucfirst(vp3_followup_kind_v1($r['kind'])).' #'.substr($id,0,8);
    $parts=[$title.' sent '.$stamp($info['sent']).'.'];
    if($turn['map_link']==='followalert'&&$info['state']==='pending'&&!$info['displayed']&&!$info['opened']&&!$info['reminded'])
        $parts[]='Delivery has been stalled for at least five minutes.';
    if($info['displayed']&&!$info['opened'])$parts[]='The browser accepted the notification request at '.$stamp($info['displayed']).'. Display on the phone is unconfirmed.';
    if($info['opened'])$parts[]='The alert was opened at '.$stamp($info['opened']).'.';
    if($info['accepted'])$parts[]='Accepted at '.$stamp($info['accepted']).'.';
    if($info['reminded'])$parts[]='Reminder requested at '.$stamp($info['reminded']).'.';
    $enabled=(bool)vp3_phone_notification_preference_v1($pdo,$d)['enabled'];
    if($info['state']==='pending'){
        if(!$enabled)$parts[]='Notifications are Off.';
        elseif(!$info['opened']&&!$info['displayed'])$parts[]=match($info['delivery']){
            'no_push'=>'No push was recorded. The request is available in Requests.',
            'scheduled'=>'The phone holder scheduled a reminder.',
            'accepted'=>'The push service accepted the alert. Display is unconfirmed.',
            'queued','retry'=>'The alert is waiting for delivery.',
            'cancelled'=>'The alert was canceled.',
            default=>vp3_phone_assist_issue_v1('delivery',$info['delivery'])
        };
        elseif(!$info['opened'])$parts[]='Opening is unconfirmed.';
    }
    if($pending){
        $parts[]=match($r['kind']){
            'photo_request'=>'Waiting for the photo.','file_request'=>'Waiting for the file.',
            'file_share','update'=>'Waiting for acknowledgment.',default=>'Waiting for a response.'
        };
    }elseif($info['state']==='completed'){
        $parts[]=match($r['kind']){'photo_request'=>'Photo submitted','file_request'=>'File submitted',default=>'Response submitted'}
            .' at '.$stamp($info['responded']).'. Request completed.';
    }else $parts[]=ucfirst($info['state']).' at '.$stamp($info['state']==='expired'?(int)$r['expires_epoch']:(int)$r['updated_epoch']).'.';
    $base='/phone-tracking.php?device_id='.$device.'&profile=information&exchange_id='.$id;
    $action=static fn($label,$op='')=>['type'=>'open_url','label'=>$label,'url'=>url($base.($op?'&follow='.$op.'&version='.(int)$r['version']:'').'#phone-communication-profile')];
    $actions=[$action('View request')];
    if($enabled&&$info['can_remind']&&vp3_followup_can_notify_v1($pdo,$d,$now))$actions[]=$action('Send reminder','remind');
    if($pending)$actions[]=$action('Cancel request','cancel');
    return ['answer'=>implode(' ',$parts),'actions'=>$actions];
}

/** An inline mutation requires an exact private Chat turn, a fresh version
 * and explicit confirmation. URL navigation by itself is always read-only. */
function vp3_followup_action_v1(PDO $pdo,int $uid,array $input):array
{
    $id=vp3_phone_information_id_v1($input['exchange_id']??null);
    $device=vp3_phone_information_id_v1($input['device_id']??null);
    $cid=(int)($input['conversation_id']??0);$aid=(int)($input['agent_id']??-1);
    $mid=(int)($input['message_id']??0);
    $op=$input['operation']??null;
    vp3_phone_information_need_v1(in_array($op,['cancel','remind'],true)&&($input['confirmed']??null)===true
        &&is_int($input['version']??null)&&$mid>0);
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$uid,$aid,$cid,$mid,$device,$id,$op,$input){
        vp3_phone_account_v1($pdo,$uid,true);
        vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,true,true);
        $turn=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_chat_turns_v1 WHERE owner_user_id=? AND agent_id=?
            AND conversation_id=? AND assistant_message_id=? AND map_device_id=? AND map_link IN ('followup','followalert')",
            [$uid,$aid,$cid,$mid,$device])->fetch(PDO::FETCH_ASSOC);
        vp3_phone_information_need_v1($turn&&hash_equals($turn['answer'],$id),403);
        $now=time();$d=vp3_phone_row_v1($pdo,$uid,$device);
        $p=vp3_phone_communication_row_v1($pdo,$d,true);
        $r=vp3_followup_find_v1($pdo,$d,$p,$now,'',$id)[0]??null;
        vp3_phone_information_need_v1($r&&vp3_followup_visible_v1($pdo,$uid,$aid,$cid,$r+['token_hash'=>$d['token_hash']]),403);
        vp3_phone_information_action_v1($pdo,$d,'information_'.$op,['device_id'=>$device,'exchange_id'=>$id,
            'profile_id'=>$p['profile_id'],'profile_revision'=>(int)$p['revision'],'generation'=>(int)$d['generation'],
            'confirmed'=>true,'version'=>$input['version']],$now,false);
        $result=vp3_followup_result_v1($pdo,$turn);
        return ['device_id'=>$device,'exchange_id'=>$id,'answer'=>$result['answer'],'version'=>$input['version']+1];
    });
}

/** Under the monitor's owner lock, flag one unresolved delivery per pass.
 * No escalation for an unanswered message, a voluntary snooze, or missing
 * evidence alone. Receipt, withdrawal and completion update the original card. */
function vp3_followup_alert_v1(PDO $pdo,array $d,array $feed,int $now):array
{
    if(!vp3_followup_ready_v1($pdo)||!vp3_phone_push_delivery_ready_v1($pdo))return [];
    $uid=(int)$d['owner_user_id'];$device=$d['id'];
    $p=vp3_phone_communication_row_v1($pdo,$d,true);
    if(!vp3_phone_information_allowed_v1($p)||!vp3_phone_notification_preference_v1($pdo,$d)['enabled'])return [];
    $rows=vp3_phone_sql_v1($pdo,"SELECT exchange_id,state,created_epoch,updated_epoch,profile_revision,expires_epoch,
        remind_epoch,owner_reminder_epoch,accepted_epoch FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=?
        AND profile_id=? AND profile_revision=? AND state='pending' AND expires_epoch>? AND delivery_alert_epoch=0
        AND created_epoch<=? AND (remind_epoch IS NULL OR remind_epoch<=?) ORDER BY created_epoch,exchange_id LIMIT 12",
        [$uid,$device,$p['profile_id'],$p['revision'],$now,$now-300,$now-300])->fetchAll(PDO::FETCH_ASSOC);
    if(!$rows)return [];
    $events=vp3_followup_events_v1($pdo,$d,$p,array_column($rows,'exchange_id'));
    foreach($rows as $r){
        $id=$r['exchange_id'];$items=$events[$id]??[];$e=$items[0]??null;
        if(!$e||vp3_phone_information_test_origin_v1($pdo,$uid,$id)!==null)continue;
        $progress=vp3_followup_progress_v1($r,$p,$items,$now);
        if($progress['opened']||$progress['displayed'])continue;
        $stage=$progress['delivery'];
        if(!in_array($stage,['display','failed','rejected','subscription','queued','retry'],true))continue;
        if(max((int)$e['updated_epoch'],(int)$e['available_epoch'])>$now-300)continue;
        $q=vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET delivery_alert_epoch=?
            WHERE owner_user_id=? AND device_id=? AND exchange_id=? AND delivery_alert_epoch=0',[$now,$uid,$device,$id]);
        if($q->rowCount()!==1)continue;
        $turn=vp3_phone_chat_store_v1($pdo,$uid,$feed['agent_id'],$feed['conversation_id'],'',$id,'followalert',null,null,$device);
        $turn['answer']=vp3_followup_result_v1($pdo,$turn)['answer'];
        return $turn;
    }
    return [];
}
