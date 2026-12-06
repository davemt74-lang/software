<?php
declare(strict_types=1);

function vp3_place_list_chat_plan_v1(string $text):?array
{
    if(!preg_match('/^(when i (?:get to|arrive at)|next time i (?:get to|arrive at)|every time i (?:get to|arrive at)) (.{1,100}?),? show me my (.{1,120}?) list$/iu',$text,$m))return null;
    return ['action'=>'attachlist','place'=>trim($m[2]),'list'=>trim($m[3]),'frequency'=>str_starts_with(mb_strtolower($m[1]),'every')?'every':'next'];
}

function vp3_place_list_scope_v1(PDO $pdo,int $uid,int $cid,bool $lock):array
{
    $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],0,$cid,$lock);
    if(!empty($scope['conversation']['artist_workspace_id'])||!personal_capability_has_v242('agent_brain.access',$scope['user'],$lock))
        throw new RuntimeException('Open your private main Agent Chat to manage place lists.',403);
    return $scope['user'];
}

function vp3_place_list_source_v1(PDO $pdo,int $uid,string $key,int $now):?array
{
    if(!preg_match('/^(saved|stop):([a-f0-9]{32})$/D',$key,$m))return null;
    if($m[1]==='stop'){
        $row=vp3_past_stop_rows_v1($pdo,$uid,$now,$m[2])->fetch(PDO::FETCH_ASSOC);
        if($row)return $row;
        return vp3_phone_sql_v1($pdo,"SELECT s.* FROM vp3_phone_trip_stop_history_v1 s
            JOIN vp3_phone_owner_trips_v1 t ON t.trip_ref=s.trip_ref AND t.owner_user_id=s.owner_user_id AND t.device_id=s.device_id AND t.credential_hash=s.credential_hash
            JOIN vp3_phone_devices_v1 d ON d.id=t.device_id AND d.owner_user_id=t.owner_user_id AND d.token_hash=t.credential_hash
            WHERE s.owner_user_id=? AND s.stop_ref=? AND s.parked_epoch>0 AND t.state<>'ended' AND d.device_status='approved' AND d.expires_at>?",[$uid,$m[2],$now])->fetch(PDO::FETCH_ASSOC)?:null;
    }
    return vp3_phone_sql_v1($pdo,'SELECT name,latitude,longitude,accuracy FROM vp3_phone_places_v1 WHERE owner_user_id=? AND id=? AND accuracy<=50',[$uid,$m[2]])->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_place_list_catalog_v1(PDO $pdo,int $uid,int $now):array
{
    $sources=[];
    foreach(vp3_phone_sql_v1($pdo,'SELECT name,id FROM vp3_phone_places_v1 WHERE owner_user_id=? AND accuracy<=50 ORDER BY name,id',[$uid]) as $r)
        $sources[]=['key'=>'saved:'.$r['id'],'name'=>$r['name'],'label'=>$r['name'],'device'=>null];
    foreach(vp3_past_stop_rows_v1($pdo,$uid,$now) as $r)
        $sources[]=['key'=>'stop:'.$r['stop_ref'],'name'=>$r['name'],'label'=>$r['name'].' · '.gmdate('M j H:i',$r['parked_epoch']).' UTC · '.$r['destination_label'],'device'=>$r['device_id']];
    $devices=vp3_phone_sql_v1($pdo,"SELECT id,device_name AS name FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND expires_at>? AND device_status='approved' ORDER BY device_name,id",[$uid,$now])->fetchAll(PDO::FETCH_ASSOC);
    return ['sources'=>$sources,'devices'=>$devices];
}

function vp3_place_list_rule_v1(PDO $pdo,int $uid,int $list):?array
{
    return vp3_phone_sql_v1($pdo,'SELECT source_key,device_id,frequency,version,conversation_id FROM agent_place_lists_v1 WHERE owner_user_id=? AND list_id=?',[$uid,$list])->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Read canonical titles and statuses, with optional membership in the original arrival. */
function vp3_place_list_items_v1(PDO $pdo,int $uid,int $list,?int $message=null):array
{
    $sql="SELECT t.id,t.subject,t.metadata_json FROM agent_task_list_items_v1 i
        JOIN agent_memory_items t ON t.id=i.task_id AND t.user_id=? AND t.user_agent_id IS NULL
        LEFT JOIN agent_task_controls_v1 c ON c.owner_user_id=t.user_id AND c.agent_scope_id=0 AND c.kind='task' AND c.record_id=t.id";
    $args=[$uid];
    if($message!==null){$sql.=' JOIN agent_place_list_items_v1 snap ON snap.task_id=t.id AND snap.message_id=?';$args[]=$message;}
    $sql.=" WHERE i.list_id=? AND t.is_active=1 AND t.memory_type IN ('task','commitment') AND c.archived_at IS NULL ORDER BY i.created_at,t.id";
    $items=[];
    foreach(vp3_phone_sql_v1($pdo,$sql,[...$args,$list]) as $row){
        $status=json_decode((string)$row['metadata_json'],true)['task_status']??'open';
        if($status==='cancelled'||($status==='completed'&&$message===null))continue;
        $items[]=['id'=>(int)$row['id'],'title'=>$row['subject'],'done'=>$status==='completed'];
    }
    return $items;
}

function vp3_place_list_active_v1(PDO $pdo,int $uid,int $list):?string
{
    $title=vp3_phone_sql_v1($pdo,"SELECT l.name FROM agent_task_lists_v1 l LEFT JOIN agent_task_controls_v1 c
        ON c.record_id=l.id AND c.kind='list' AND c.owner_user_id=l.owner_user_id AND c.agent_scope_id=0
        WHERE l.id=? AND l.owner_user_id=? AND l.agent_scope_id=0 AND c.archived_at IS NULL",[$list,$uid])->fetchColumn();
    return $title===false?null:(string)$title;
}

/** Caller holds the owner lock. A revision also fences removal and replacement from another tab. */
function vp3_place_list_save_v1(PDO $pdo,int $uid,int $cid,int $list,string $key,string $device,string $frequency,string $expected):string
{
    $old=vp3_place_list_rule_v1($pdo,$uid,$list);
    if(($old['version']??'')!==$expected)throw new RuntimeException('This attachment changed. Reopen Attach to a place.',409);
    if($frequency==='off'){
        vp3_phone_sql_v1($pdo,'DELETE FROM agent_place_lists_v1 WHERE list_id=? AND owner_user_id=?',[$list,$uid]);
        return 'Place attachment removed.';
    }
    if(!in_array($frequency,['next','every'],true))throw new InvalidArgumentException('Choose Next visit or Every visit.');
    $now=time();$place=vp3_place_list_source_v1($pdo,$uid,$key,$now);
    $phone=vp3_phone_sql_v1($pdo,"SELECT token_hash FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=? AND device_status='approved' AND expires_at>?",[$uid,$device,$now])->fetchColumn();
    if(!$place||!$phone||isset($place['device_id'])&&$place['device_id']!==$device)throw new RuntimeException('Choose an available place and trip connection.',409);
    if(!$cid)$cid=vp3_phone_main_chat_v1($pdo,$uid,'Place lists');
    vp3_place_list_scope_v1($pdo,$uid,$cid,true);
    if($old&&$old['source_key']===$key&&$old['device_id']===$device&&$old['frequency']===$frequency&&(int)$old['conversation_id']===$cid)
        return 'This place attachment is already active.';
    vp3_phone_sql_v1($pdo,'DELETE FROM agent_place_lists_v1 WHERE list_id=? AND owner_user_id=?',[$list,$uid]);
    vp3_phone_sql_v1($pdo,'INSERT INTO agent_place_lists_v1(list_id,owner_user_id,conversation_id,source_key,device_id,credential_hash,frequency,version) VALUES(?,?,?,?,?,?,?,?)',
        [$list,$uid,$cid,$key,$device,$phone,$frequency,bin2hex(random_bytes(16))]);
    return ($frequency==='every'?'Every visit':'Next visit').' to '.vp3_location_memory_chat_label_v1($place['name']).' will show the unchecked items in your private Agent Chat.';
}

function vp3_place_list_chat_attach_v1(PDO $pdo,int $uid,int $aid,int $cid,array $plan):string
{
    require_once __DIR__.'/agent-task-controls-v1.php';
    if($aid!==0)throw new RuntimeException('Open your private main Agent Chat to attach a list.',403);
    $u=vp3_place_list_scope_v1($pdo,$uid,$cid,true);
    vp3_task_controls_scope_v1($pdo,$u,['kind'=>'system'],$cid);
    if(!schema_metadata_table_exists($pdo,'agent_place_lists_v1'))throw new RuntimeException('Run Database Upgrade to attach a list.',503);
    $list=vp3_task_list_find_v1($pdo,$u,['kind'=>'system'],$plan['list'])??vp3_task_list_find_v1($pdo,$u,['kind'=>'system'],$plan['list'].' list');
    if(!$list||vp3_place_list_active_v1($pdo,$uid,(int)$list['id'])===null)return 'Choose an active list, or create it first in Tasks & Lists.';
    $catalog=vp3_place_list_catalog_v1($pdo,$uid,time());
    $matches=array_values(array_filter($catalog['sources'],static fn($s)=>mb_strtolower($s['name'])===mb_strtolower($plan['place'])));
    if(count($matches)!==1)return 'Open Attach to a place in Tasks & Lists to choose the saved place or confirmed stop.';
    $source=$matches[0];$devices=$catalog['devices'];
    $id=(int)$list['id'];$rule=vp3_place_list_rule_v1($pdo,$uid,$id);
    $previous=$rule&&$rule['source_key']===$source['key']&&in_array($rule['device_id'],array_column($devices,'id'),true)?$rule['device_id']:null;
    $device=$source['device']??$previous??(count($devices)===1?$devices[0]['id']:null);
    if(!$device)return 'Open Attach to a place in Tasks & Lists to choose which trip connection to use.';
    return vp3_place_list_save_v1($pdo,$uid,$cid,$id,$source['key'],$device,$plan['frequency'],$rule['version']??'');
}

function vp3_place_list_card_v1(PDO $pdo,array $u,int $cid,array $row):array
{
    $uid=(int)$u['id'];
    $unavailable=['available'=>false,'heading'=>'This place list is no longer available.','items'=>[]];
    try{vp3_place_list_scope_v1($pdo,$uid,$cid,false);}catch(RuntimeException $e){if($e->getCode()===403)return $unavailable;throw $e;}
    $info=json_decode($row['answer'],true);
    $title=vp3_place_list_active_v1($pdo,$uid,(int)$info['list']);
    if($title===null)return $unavailable;
    return ['available'=>true,'heading'=>'Location Specialist · '.vp3_location_memory_chat_label_v1($title).' at '.vp3_location_memory_chat_label_v1($info['place']),
        'items'=>vp3_place_list_items_v1($pdo,$uid,(int)$info['list'],(int)$row['assistant_message_id'])];
}

function vp3_place_lists_request_v1(PDO $pdo,array $u,array $p,int $cid,array $in):array
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    $uid=(int)$u['id'];$action=$in['action'];
    if(vp3_task_list_agent_v1($p)!==0)throw new RuntimeException('Use your private main Agent Chat for place lists.',403);
    if(!schema_metadata_table_exists($pdo,'agent_place_lists_v1'))throw new RuntimeException('Run Database Upgrade for place lists.',503);
    if($cid)vp3_place_list_scope_v1($pdo,$uid,$cid,false);
    if(in_array($action,['place_list_items','place_list_check'],true)){
        $mid=vp3_task_controls_id_v1($in['message_id']??0);
        $pdo->beginTransaction();
        try{
            reminder_owner_lock_v1($pdo,$uid);vp3_place_list_scope_v1($pdo,$uid,$cid,true);
            $row=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_chat_turns_v1 WHERE owner_user_id=? AND agent_id=0 AND conversation_id=? AND assistant_message_id=? AND map_link='placelist'",[$uid,$cid,$mid])->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new RuntimeException('This arrival is unavailable.',404);
            $model=vp3_place_list_card_v1($pdo,$u,$cid,$row);
            if(!$model['available'])throw new RuntimeException($model['heading'],409);
            if($action==='place_list_check'){
                $id=vp3_task_controls_id_v1($in['task_id']??0);
                $items=array_column($model['items'],null,'id');
                if(!isset($items[$id]))throw new RuntimeException('This item is no longer on this arrival list.',409);
                if(!$items[$id]['done']){
                    vp3_task_controls_execute_v1($pdo,$u,$p,$cid,['action'=>'status','kind'=>'task','id'=>$id,'status'=>'completed',
                        'revision'=>$in['task_revision']??'','request_id'=>$in['request_id']??'','_place_list_message'=>$mid]);
                }
                $model=vp3_place_list_card_v1($pdo,$u,$cid,$row);
            }
            foreach($model['items'] as &$item){
                if(!$item['done'])$item['revision']=vp3_task_controls_record_v1($pdo,$u,$p,'task',$item['id'])['revision'];
            }
            unset($item);
            $pdo->commit();return ['ok'=>true,'items'=>$model['items']];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    $list=vp3_task_controls_id_v1($in['id']??0);
    if(vp3_place_list_active_v1($pdo,$uid,$list)===null)throw new RuntimeException('Choose an active list in your main Agent.',404);
    if($action==='place_list_read')return ['ok'=>true,'rule'=>vp3_place_list_rule_v1($pdo,$uid,$list)]+vp3_place_list_catalog_v1($pdo,$uid,time());
    if($action==='place_list_preview'){
        $source=vp3_place_list_source_v1($pdo,$uid,(string)($in['source_key']??''),time());
        if(!$source)throw new RuntimeException('Choose an available place to preview.',409);
        return ['ok'=>true,'items'=>vp3_place_list_items_v1($pdo,$uid,$list),'place'=>$source['name']];
    }
    $request=$in['request_id']??'';
    if(!is_string($request)||!preg_match('/^[A-Za-z0-9:_-]{8,80}$/D',$request))throw new InvalidArgumentException('A save request is required.');
    $pdo->beginTransaction();
    try{
        reminder_owner_lock_v1($pdo,$uid);vp3_task_controls_scope_v1($pdo,$u,$p,$cid);
        if($cid)vp3_place_list_scope_v1($pdo,$uid,$cid,true);
        if(vp3_place_list_active_v1($pdo,$uid,$list)===null)throw new RuntimeException('List unavailable.',409);
        $hash=hash('sha256',json_encode([$cid,$in],JSON_THROW_ON_ERROR));
        $prior=vp3_phone_sql_v1($pdo,'SELECT payload_hash,result_json FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=0 AND request_key=?',[$uid,$request])->fetch(PDO::FETCH_ASSOC);
        if($prior){
            if(!hash_equals($prior['payload_hash'],$hash))throw new RuntimeException('This save request changed.',409);
            $result=json_decode($prior['result_json'],true);
        }else{
            $message=vp3_place_list_save_v1($pdo,$uid,$cid,$list,(string)($in['source_key']??''),(string)($in['device_id']??''),
                $action==='place_list_remove'?'off':($in['frequency']??''),(string)($in['rule_version']??''));
            $result=['ok'=>true,'message'=>$message];
            vp3_phone_sql_v1($pdo,'INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,0,?,?,?,?)',
                [$uid,$request,$hash,json_encode($result,JSON_THROW_ON_ERROR),gmdate('Y-m-d\TH:i:s\Z')]);
        }
        $pdo->commit();return $result;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Runs under the trip writer's owner lock and shares the reminder arrival detector. */
function vp3_place_lists_observe_v1(PDO $pdo,array $d,array $point,int $now):void
{
    if(!schema_metadata_table_exists($pdo,'agent_place_lists_v1'))return;
    $uid=(int)$d['owner_user_id'];
    $rules=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_place_lists_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=?',[$uid,$d['id'],$d['token_hash']])->fetchAll(PDO::FETCH_ASSOC);
    if(!$rules)return;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(!$trip||$trip['share_ref']!==$point['share_ref']||$trip['state']==='ended')return;
    foreach($rules as $r){
        $id=(int)$r['list_id'];$cid=(int)$r['conversation_id'];
        $source=vp3_place_list_source_v1($pdo,$uid,$r['source_key'],$now);
        if(!$source||vp3_place_list_active_v1($pdo,$uid,$id)===null){
            vp3_phone_sql_v1($pdo,'DELETE FROM agent_place_lists_v1 WHERE list_id=?',[$id]);continue;
        }
        $progress=vp3_trip_visit_progress_v1($d,$point,$r+$source,$now);
        if($progress===null)continue;
        [$at,$outside,$since,$state]=$progress;
        if($state==='due'){
            $outside=false;$since=0;
            try{vp3_place_list_scope_v1($pdo,$uid,$cid,true);}catch(RuntimeException $e){
                if($e->getCode()!==403)throw $e;
                vp3_phone_sql_v1($pdo,'DELETE FROM agent_place_lists_v1 WHERE list_id=?',[$id]);continue;
            }
            $items=vp3_place_list_items_v1($pdo,$uid,$id);
            if($items){
                vp3_place_list_deliver_v1($pdo,$d,$trip,$cid,$id,$r['source_key'],$source['name'],$items,$now,true);
                if($r['frequency']==='next'){
                    vp3_phone_sql_v1($pdo,'DELETE FROM agent_place_lists_v1 WHERE list_id=?',[$id]);continue;
                }
            }
        }
        vp3_phone_sql_v1($pdo,'UPDATE agent_place_lists_v1 SET share_ref=?,publisher_ref=?,last_fix=?,saw_outside=?,inside_since=? WHERE list_id=?',
            [$point['share_ref'],$point['publisher_ref'],$at,(int)$outside,$since,$id]);
    }
}

function vp3_place_list_deliver_v1(PDO $pdo,array $device,array $trip,int $cid,int $id,string $key,string $place,array $items,int $now,bool $arrived=false):void
{
    $uid=(int)$device['owner_user_id'];
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    $saved=vp3_phone_chat_store_v1($pdo,$uid,0,$cid,'',json_encode(['list'=>$id,'place'=>$place],JSON_THROW_ON_ERROR),'placelist',null,null,$device['id']);
    $mid=(int)$saved['assistant_message_id'];
    $insert=$pdo->prepare('INSERT INTO agent_place_list_items_v1(message_id,task_id) VALUES(?,?)');
    foreach($items as $item)$insert->execute([$mid,$item['id']]);
    require_once __DIR__.'/notifications.php';
    notification_create_locked($uid,'place_list','Your place list is ready','Open the checklist in your private Agent Chat.',
        url('/chat.php?agent=system&conversation_id='.$cid.'&message_id='.$mid),'place_list',$mid);
    if(schema_metadata_table_exists($pdo,'agent_trip_checklist_visits_v1')){
        require_once __DIR__.'/trip-checklist-recap-v1.php';
        vp3_checklist_recap_open_v1($pdo,$device,$trip,$cid,$id,$key,$place,$mid,$now,$arrived);
    }
    if(schema_metadata_table_exists($pdo,'agent_trip_list_offers_v1')){
        require_once __DIR__.'/trip-list-suggestions-v1.php';
        vp3_trip_list_shown_v1($pdo,$device,$trip,$cid,$id,$key,$now,$mid);
        vp3_trip_list_phone_notice_v1($pdo,$device,$id,$now,$arrived?$key:null);
    }
}
