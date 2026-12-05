<?php
declare(strict_types=1);
require_once __DIR__.'/task-place-lists-v1.php';

function vp3_checklist_recap_schema_v1(PDO $pdo,string $tail):void
{
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $index=$sqlite?'':'INDEX idx_trip_checklist_visit (trip_ref,source_key,departed_epoch),';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_trip_checklist_visits_v1 (
        checklist_id BIGINT UNSIGNED PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, device_id CHAR(32) NOT NULL,
        credential_hash CHAR(64) NOT NULL, trip_ref CHAR(32) NOT NULL, list_id BIGINT UNSIGNED NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL, source_key VARCHAR(40) NOT NULL, place_name VARCHAR(180) NOT NULL,
        arrived SMALLINT NOT NULL DEFAULT 0, exit_since BIGINT NOT NULL DEFAULT 0, exit_last BIGINT NOT NULL DEFAULT 0, exit_publisher CHAR(32) NULL, departed_epoch BIGINT NOT NULL DEFAULT 0, created_epoch BIGINT NOT NULL,
        total_items INT NOT NULL DEFAULT 0, pending_json TEXT NULL, recap_message_id BIGINT NULL UNIQUE,
        $index FOREIGN KEY(checklist_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
        FOREIGN KEY(list_id) REFERENCES agent_task_lists_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(owner_user_id,device_id) REFERENCES vp3_phone_devices_v1(owner_user_id,id) ON DELETE CASCADE
    )".$tail);
    if($sqlite)$pdo->exec('CREATE INDEX IF NOT EXISTS idx_trip_checklist_visit ON agent_trip_checklist_visits_v1(trip_ref,source_key,departed_epoch)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_trip_checklist_returns_v1 (
        device_id CHAR(32) NOT NULL, credential_hash CHAR(64) NOT NULL, source_key VARCHAR(40) NOT NULL,
        list_id BIGINT UNSIGNED NOT NULL, task_id BIGINT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL,
        checklist_id BIGINT UNSIGNED NOT NULL, delivered SMALLINT NOT NULL DEFAULT 0,
        PRIMARY KEY(device_id,source_key,list_id,task_id),
        FOREIGN KEY(device_id) REFERENCES vp3_phone_devices_v1(id) ON DELETE CASCADE,
        FOREIGN KEY(list_id,task_id) REFERENCES agent_task_list_items_v1(list_id,task_id) ON DELETE CASCADE,
        FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_task_research_questions_v1 (
        owner_user_id INT UNSIGNED NOT NULL, conversation_id BIGINT UNSIGNED NOT NULL, task_id BIGINT UNSIGNED NOT NULL,
        question VARCHAR(240) NOT NULL, question_hash CHAR(64) NOT NULL,
        PRIMARY KEY(conversation_id,task_id,question_hash),
        FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE,
        FOREIGN KEY(task_id) REFERENCES agent_memory_items(id) ON DELETE CASCADE,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$tail);
}

function vp3_checklist_recap_open_v1(PDO $pdo,array $d,array $trip,int $cid,int $list,string $key,string $place,int $mid,int $now,bool $arrived):void
{
    $args=[$trip['trip_ref'],$list,$key,$cid];
    $prior=vp3_phone_sql_v1($pdo,'SELECT checklist_id FROM agent_trip_checklist_visits_v1 WHERE trip_ref=? AND list_id=? AND source_key=? AND conversation_id=? AND departed_epoch=0',$args)->fetchColumn();
    if($prior){
        if($arrived)vp3_phone_sql_v1($pdo,'UPDATE agent_trip_checklist_visits_v1 SET arrived=1 WHERE checklist_id=?',[$prior]);
        return;
    }
    vp3_phone_sql_v1($pdo,'INSERT INTO agent_trip_checklist_visits_v1(trip_ref,list_id,source_key,conversation_id,owner_user_id,device_id,credential_hash,place_name,checklist_id,created_epoch,arrived) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
        [...$args,(int)$d['owner_user_id'],$d['id'],$d['token_hash'],$place,$mid,$now,(int)$arrived]);
}

/** Adopt an already-open checklist when an active trip straddles Database Upgrade. */
function vp3_checklist_recap_restore_v1(PDO $pdo,array $d,array $trip,int $now):void
{
    $rows=vp3_phone_sql_v1($pdo,"SELECT o.*,t.answer FROM agent_trip_list_offers_v1 o
        JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=o.list_message_id AND t.conversation_id=o.conversation_id
            AND t.owner_user_id=o.owner_user_id AND t.map_link='placelist' AND t.agent_id=0
        LEFT JOIN agent_trip_checklist_visits_v1 v ON v.trip_ref=o.trip_ref AND v.list_id=o.list_id AND v.source_key=o.source_key
        WHERE o.trip_ref=? AND o.status='shown' AND o.owner_user_id=? AND o.device_id=? AND v.checklist_id IS NULL",
        [$trip['trip_ref'],(int)$d['owner_user_id'],$d['id']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $r){
        $info=json_decode($r['answer'],true);
        if(!isset($info['place'])||(int)($info['list']??0)!==(int)$r['list_id'])continue;
        $dwell=vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_trip_list_dwell_v1 WHERE device_id=? AND trip_ref=? AND source_key=? AND last_fix-first_fix>=20 AND last_fix>=?',
            [$d['id'],$trip['trip_ref'],$r['source_key'],$now-30])->fetchColumn();
        vp3_checklist_recap_open_v1($pdo,$d,$trip,(int)$r['conversation_id'],(int)$r['list_id'],$r['source_key'],$info['place'],(int)$r['list_message_id'],$now,(bool)$dwell);
    }
}

/** Called only on a confirmed dwell, including when a list was opened before driving. */
function vp3_checklist_recap_arrival_v1(PDO $pdo,array $d,array $trip,array $place):void
{
    $key=$place['key'];$uid=(int)$d['owner_user_id'];
    vp3_phone_sql_v1($pdo,'UPDATE agent_trip_checklist_visits_v1 SET arrived=1 WHERE trip_ref=? AND source_key=? AND departed_epoch=0 AND arrived=0',[$trip['trip_ref'],$key]);
    $rules=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_trip_checklist_returns_v1 WHERE device_id=? AND credential_hash=? AND delivered=0',[$d['id'],$d['token_hash']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rules as $r){
        $sourceKey=$r['source_key'];
        if($sourceKey!==$key){
            $source=vp3_place_list_source_v1($pdo,$uid,$sourceKey,time());
            if(!$source||vp3_trip_list_name_v1($source['name'])!==vp3_trip_list_name_v1($place['name'])||vp3_phone_drive_distance_v1($source,$place)>20)continue;
        }
        $cid=(int)$r['conversation_id'];$list=(int)$r['list_id'];$task=(int)$r['task_id'];
        vp3_phone_sql_v1($pdo,'UPDATE agent_trip_checklist_returns_v1 SET delivered=1 WHERE device_id=? AND source_key=? AND list_id=? AND task_id=?',[$d['id'],$sourceKey,$list,$task]);
        if(!vp3_checklist_recap_allowed_v1($pdo,$uid,$cid,$list))continue;
        $items=array_column(vp3_place_list_items_v1($pdo,$uid,$list),null,'id');
        if(!isset($items[$task]))continue;
        require_once __DIR__.'/phone-tracking-chat-v1.php';
        $answer='Location Specialist · At '.vp3_location_memory_chat_label_v1($place['name']).', you asked to be reminded about '.vp3_location_memory_chat_label_v1($items[$task]['title']).'.';
        $post=vp3_phone_chat_store_v1($pdo,$uid,0,$cid,'',$answer,'placealert',null,null,$d['id']);
        vp3_checklist_recap_notify_v1($uid,$cid,(int)$post['assistant_message_id'],'Place reminder');
    }
}

function vp3_checklist_recap_allowed_v1(PDO $pdo,int $uid,int $cid,int $list):bool
{
    try{vp3_place_list_scope_v1($pdo,$uid,$cid,false);}
    catch(RuntimeException $e){if(in_array($e->getCode(),[403,404],true))return false;throw $e;}
    return vp3_place_list_active_v1($pdo,$uid,$list)!==null;
}

function vp3_checklist_recap_notify_v1(int $uid,int $cid,int $mid,string $title):void
{
    require_once __DIR__.'/notifications.php';
    notification_create_locked($uid,'trip_checklist',$title,'Open your private Agent Chat.',url('/chat.php?agent=system&conversation_id='.$cid.'&message_id='.$mid),'trip_checklist',$mid);
}

/** Consecutive fresh samples outside a previously visited place confirm departure. No GPS trail is stored. */
function vp3_checklist_recap_departure_v1(PDO $pdo,array $d,array $trip,array $point,?array $previous,int $now):void
{
    if(!$previous||$point['publisher_ref']!==$previous['publisher_ref']||$point['share_ref']!==$previous['share_ref'])return;
    $elapsed=(int)$point['fix_at']-(int)$previous['fix_at'];
    if($elapsed<1||$elapsed>VP3_PHONE_OWNER_ARRIVAL_FRESH_V1)return;
    $uid=(int)$d['owner_user_id'];
    $visits=vp3_phone_sql_v1($pdo,'SELECT * FROM agent_trip_checklist_visits_v1 WHERE owner_user_id=? AND device_id=? AND credential_hash=? AND trip_ref=? AND arrived=1 AND departed_epoch=0',[$uid,$d['id'],$d['token_hash'],$trip['trip_ref']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($visits as $v){
        $source=vp3_place_list_source_v1($pdo,$uid,$v['source_key'],$now);
        if(!$source)continue;
        $source['accuracy']??=0;
        $mid=(int)$v['checklist_id'];
        $outer=static fn(array $p):bool=>vp3_phone_owner_arrival_inputs_v1($d,$p,$now,$source)&&$p['accuracy']<=VP3_PHONE_STOP_ACCURACY_V1
            &&vp3_phone_drive_distance_v1($p,$source)-$p['accuracy']-$source['accuracy']>=VP3_PHONE_STOP_DEPARTURE_RADIUS_V1;
        if(!$outer($point)){
            if($v['exit_since'])vp3_phone_sql_v1($pdo,'UPDATE agent_trip_checklist_visits_v1 SET exit_since=0 WHERE checklist_id=?',[$mid]);
            continue;
        }
        $continuous=$v['exit_since']&&$v['exit_publisher']===$point['publisher_ref']&&(int)$v['exit_last']===(int)$previous['fix_at']&&$outer($previous);
        $since=$continuous?(int)$v['exit_since']:(int)$point['fix_at'];
        vp3_phone_sql_v1($pdo,'UPDATE agent_trip_checklist_visits_v1 SET exit_since=?,exit_last=?,exit_publisher=? WHERE checklist_id=?',[$since,$point['fix_at'],$point['publisher_ref'],$mid]);
        if($point['fix_at']-$since<VP3_PHONE_STOP_DEPARTURE_SECONDS_V1)continue;
        $cid=(int)$v['conversation_id'];$list=(int)$v['list_id'];
        if(!vp3_checklist_recap_allowed_v1($pdo,$uid,$cid,$list)){
            vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_checklist_visits_v1 WHERE checklist_id=?',[$mid]);continue;
        }
        $items=vp3_place_list_items_v1($pdo,$uid,$list,$mid);
        $pending=array_column(array_filter($items,static fn($i)=>!$i['done']),'id');
        $postId=null;
        if($pending){
            require_once __DIR__.'/phone-tracking-chat-v1.php';
            $post=vp3_phone_chat_store_v1($pdo,$uid,0,$cid,'','','listrecap',null,null,$d['id']);
            $postId=(int)$post['assistant_message_id'];
            vp3_checklist_recap_notify_v1($uid,$cid,$postId,'Your trip checklist recap');
        }
        vp3_phone_sql_v1($pdo,'UPDATE agent_trip_checklist_visits_v1 SET departed_epoch=?,total_items=?,pending_json=?,recap_message_id=? WHERE checklist_id=?',
            [$point['fix_at'],count($items),json_encode(array_values($pending),JSON_THROW_ON_ERROR),$postId,$mid]);
    }
}

function vp3_checklist_recap_heading_v1(PDO $pdo,array $row):string
{
    $pending=json_decode($row['pending_json'],true,512,JSON_THROW_ON_ERROR);
    $total=(int)$row['total_items'];$done=$total-count($pending);
    $heading=vp3_location_memory_chat_label_v1($row['place_name']).' · '.$done.' of '.$total.' checked off at departure.';
    if(!$pending)return $heading;
    $items=vp3_place_list_items_v1($pdo,(int)$row['owner_user_id'],(int)$row['list_id'],(int)$row['checklist_id']);
    $names=[];
    foreach($items as $item)if(in_array($item['id'],$pending,true))$names[]=vp3_location_memory_chat_label_v1($item['title']);
    if($names)$heading.=' Left at departure: '.implode(', ',array_slice($names,0,3)).(count($names)>3?' and '.(count($names)-3).' more':'').'.';
    return $heading;
}

function vp3_checklist_recap_row_v1(PDO $pdo,int $uid,int $cid,int $mid):?array
{
    $row=vp3_phone_sql_v1($pdo,"SELECT v.* FROM agent_trip_checklist_visits_v1 v JOIN vp3_phone_devices_v1 d ON d.id=v.device_id AND d.owner_user_id=v.owner_user_id AND d.token_hash=v.credential_hash WHERE v.owner_user_id=? AND v.conversation_id=? AND v.recap_message_id=? AND v.departed_epoch>? AND d.device_status='approved' AND d.expires_at>?",
        [$uid,$cid,$mid,time()-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400,time()])->fetch(PDO::FETCH_ASSOC);
    return $row&&vp3_checklist_recap_allowed_v1($pdo,$uid,$cid,(int)$row['list_id'])?$row:null;
}

function vp3_checklist_recap_request_v1(PDO $pdo,array $u,array $p,int $cid,array $in):array
{
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    if(vp3_task_list_agent_v1($p)!==0)throw new RuntimeException('Open the original private Agent Chat.',403);
    $uid=(int)$u['id'];$mid=vp3_task_controls_id_v1($in['message_id']??0);
    $pdo->beginTransaction();
    try{
        reminder_owner_lock_v1($pdo,$uid);vp3_place_list_scope_v1($pdo,$uid,$cid,true);
        $row=vp3_checklist_recap_row_v1($pdo,$uid,$cid,$mid);
        if(!$row)throw new RuntimeException('This trip recap is unavailable.',404);
        $list=(int)$row['list_id'];$snapshot=(int)$row['checklist_id'];
        $pending=json_decode($row['pending_json'],true,512,JSON_THROW_ON_ERROR);
        $items=array_column(array_filter(vp3_place_list_items_v1($pdo,$uid,$list,$snapshot),static fn($i)=>in_array($i['id'],$pending,true)),null,'id');
        $message='';
        if($in['action']==='recap_item'){
            $id=vp3_task_controls_id_v1($in['task_id']??0);$choice=$in['choice']??'';
            if(!isset($items[$id]))throw new RuntimeException('This item is no longer available on this recap.',409);
            if($items[$id]['done']&&$choice!=='done')throw new RuntimeException('This item has already been checked off.',409);
            if($choice==='done'){
                if(!$items[$id]['done'])vp3_task_controls_execute_v1($pdo,$u,$p,$cid,['action'=>'status','kind'=>'task','id'=>$id,'status'=>'completed','revision'=>$in['task_revision']??'','request_id'=>$in['request_id']??'']);
                $items[$id]['done']=true;$message='Marked done on your list.';
            }elseif($choice==='remind'){
                if(!vp3_place_list_source_v1($pdo,$uid,$row['source_key'],time()))throw new RuntimeException('This place is no longer available.',409);
                $args=[$row['device_id'],$row['source_key'],$list,$id];
                $prior=vp3_phone_sql_v1($pdo,'SELECT checklist_id,delivered FROM agent_trip_checklist_returns_v1 WHERE device_id=? AND source_key=? AND list_id=? AND task_id=?',$args)->fetch(PDO::FETCH_ASSOC);
                if(!$prior||((int)$prior['checklist_id']<$snapshot&&(int)$prior['delivered'])){
                    vp3_phone_sql_v1($pdo,'DELETE FROM agent_trip_checklist_returns_v1 WHERE device_id=? AND source_key=? AND list_id=? AND task_id=?',$args);
                    vp3_phone_sql_v1($pdo,'INSERT INTO agent_trip_checklist_returns_v1(device_id,source_key,list_id,task_id,credential_hash,conversation_id,checklist_id) VALUES(?,?,?,?,?,?,?)',[...$args,$row['credential_hash'],$cid,$snapshot]);
                }
                $message=$prior&&(int)$prior['delivered']&&(int)$prior['checklist_id']>=$snapshot?'Reminder already delivered.':'Reminder set for your next visit.';
            }elseif($choice==='research'){
                $question=vp3_task_list_text_v1($in['notes']??'',240);
                vp3_trip_list_request_v1($pdo,$u,$p,$cid,['action'=>'research_interest','kind'=>'task','id'=>$id]);
                if($question!==''){
                    $args=[$uid,$cid,$id,hash('sha256',$question)];
                    if(!vp3_phone_sql_v1($pdo,'SELECT 1 FROM agent_task_research_questions_v1 WHERE owner_user_id=? AND conversation_id=? AND task_id=? AND question_hash=?',$args)->fetchColumn())
                        vp3_phone_sql_v1($pdo,'INSERT INTO agent_task_research_questions_v1(owner_user_id,conversation_id,task_id,question_hash,question) VALUES(?,?,?,?,?)',[...$args,$question]);
                }
                $message='Research request saved.';
            }else throw new InvalidArgumentException('Choose an item action.');
        }
        foreach($items as &$item)if(!$item['done'])$item['revision']=vp3_task_controls_record_v1($pdo,$u,$p,'task',$item['id'])['revision'];
        unset($item);
        $pdo->commit();return ['ok'=>true,'items'=>array_values($items),'message'=>$message];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
