<?php
declare(strict_types=1);

function vp3_past_stop_install_v1(PDO $pdo,string $options):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_trip_stop_categories_v1 (
        stop_ref CHAR(32) PRIMARY KEY, category VARCHAR(12) NOT NULL,
        FOREIGN KEY(stop_ref) REFERENCES vp3_phone_trip_stop_history_v1(stop_ref) ON DELETE CASCADE
    )".$options);
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $index=$mysql?'INDEX idx_place_reminders_chat(owner_user_id,state,conversation_id),':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_trip_place_reminders_v1 (
        reminder_ref CHAR(32) PRIMARY KEY, stop_ref CHAR(32) NOT NULL, owner_user_id INT UNSIGNED NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL, note VARCHAR(180) NOT NULL, state VARCHAR(12) NOT NULL,
        share_ref CHAR(32) NOT NULL DEFAULT '', publisher_ref CHAR(32) NOT NULL DEFAULT '',
        last_fix BIGINT NOT NULL DEFAULT 0, saw_outside SMALLINT NOT NULL DEFAULT 0, inside_since BIGINT NOT NULL DEFAULT 0,
        $index FOREIGN KEY(stop_ref) REFERENCES vp3_phone_trip_stop_history_v1(stop_ref) ON DELETE CASCADE
    )".$options);
    if(!$mysql){
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_place_reminders_chat ON vp3_trip_place_reminders_v1(owner_user_id,state,conversation_id)');
    }
}

function vp3_past_stop_ready_v1(PDO $pdo):bool
{
    return schema_metadata_table_exists($pdo,'vp3_trip_stop_categories_v1')&&schema_metadata_table_exists($pdo,'vp3_trip_place_reminders_v1');
}

function vp3_past_stop_plan_v1(string $text):?array
{
    if(preg_match('/^(?:where did (?:i|we) (?:last )?stop for (.{1,100}?)(?: last time)?|find (?:my |a |the )?(?:last|past|previous) (.{1,100}?) stop)$/iu',$text,$m))
        return ['action'=>'paststop','target'=>trim(preg_replace('/^(?:a|an|the) /iu','',$m[1]?:$m[2]))];
    if(preg_match('/^find (?:a |my |the )?past stop(?: (?:named |called |for )?(.{1,100}))?$/iu',$text,$m))
        return ['action'=>'paststop','target'=>trim($m[1]??'')];
    if(preg_match('/^next time (?:i[’\x27]m|i am|we[’\x27]re|we are) (?:here|there),? remind me to (.{1,180})$/iu',$text,$m))
        return ['action'=>'stoparm','target'=>trim($m[1])];
    if(preg_match('/^cancel (?:my |the |this )?place reminder$/iu',$text))return ['action'=>'stopcancel','target'=>''];
    return null;
}

/** Only the current credential and a retained, completed trip can supply evidence. */
function vp3_past_stop_rows_v1(PDO $pdo,int $owner,int $now,?string $ref=null):PDOStatement
{
    $sql="SELECT s.*,h.destination_label,h.ended_epoch,c.category FROM vp3_phone_trip_stop_history_v1 s
        JOIN vp3_phone_trip_history_v1 h ON h.trip_ref=s.trip_ref AND h.owner_user_id=s.owner_user_id
            AND h.device_id=s.device_id AND h.credential_hash=s.credential_hash
        JOIN vp3_phone_devices_v1 d ON d.id=s.device_id AND d.owner_user_id=s.owner_user_id AND d.token_hash=s.credential_hash
        LEFT JOIN vp3_trip_stop_categories_v1 c ON c.stop_ref=s.stop_ref
        WHERE s.owner_user_id=? AND h.ended_epoch>? AND d.device_status='approved' AND d.expires_at>?
            AND s.outcome IN ('stopped','visited') AND s.parked_epoch>0 AND s.finished_epoch>=s.parked_epoch";
    $args=[$owner,$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400,$now];
    if($ref!==null){$sql.=' AND s.stop_ref=?';$args[]=$ref;}
    return vp3_phone_sql_v1($pdo,$sql.' ORDER BY s.parked_epoch DESC,s.stop_ref DESC',$args);
}

function vp3_past_stop_find_v1(PDO $pdo,int $owner,string $term,int $now):?array
{
    $term=mb_strtolower($term);
    $aliases=['coffee'=>['coffee','café','cafe','espresso'],'fuel'=>['fuel','gas','petrol'],'restroom'=>['restroom','toilet'],'dinner'=>['dinner','restaurant']];
    $needles=[$term];
    foreach($aliases as $category=>$names)if(in_array($term,$names,true)){$needles=$names;break;}
    $rows=vp3_past_stop_rows_v1($pdo,$owner,$now);
    while($row=$rows->fetch(PDO::FETCH_ASSOC)){
        $label=mb_strtolower($row['name']);
        foreach($needles as $needle)if($needle===''||$needle===$row['category']||str_contains($label,$needle))return $row;
    }
    return null;
}

function vp3_past_stop_turn_v1(PDO $pdo,int $uid,int $aid,int $cid,array $plan,int $now):array
{
    if($aid!==0)throw new RuntimeException('Open your private main Agent Chat to find a past stop.',403);
    vp3_trip_pickup_private_chat_v1($pdo,$uid,$cid,true);
    if(!vp3_past_stop_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to find past stops.',503);
    if($plan['action']==='paststop'){
        $stop=vp3_past_stop_find_v1($pdo,$uid,$plan['target'],$now);
        return [$stop['stop_ref']??'','paststop','device_id'=>$stop['device_id']??null];
    }
    // Bind “here” to the actual preceding reply, even if another kind of Chat turn intervened.
    $last=vp3_phone_sql_v1($pdo,'SELECT t.map_link,t.answer FROM chat_messages m LEFT JOIN vp3_phone_chat_turns_v1 t
        ON t.assistant_message_id=m.id AND t.owner_user_id=? AND t.agent_id=0 AND t.conversation_id=m.conversation_id
        WHERE m.conversation_id=? ORDER BY m.id DESC LIMIT 1',[$uid,$cid])->fetch(PDO::FETCH_ASSOC);
    $ref=($last['map_link']??'')==='paststop'?$last['answer']:null;
    if($plan['action']==='stopcancel'){
        $sql="SELECT reminder_ref FROM vp3_trip_place_reminders_v1 WHERE owner_user_id=? AND conversation_id=? AND state='armed'";
        $params=[$uid,$cid];
        if($ref){$sql.=' AND stop_ref=?';$params[]=$ref;}
        $ids=vp3_phone_sql_v1($pdo,$sql,$params)->fetchAll(PDO::FETCH_COLUMN);
        if(!$ids)return ['There is no matching place reminder in this Chat.',''];
        if(count($ids)>1)return ['Find the past stop first, then say “Cancel my place reminder”.',''];
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_trip_place_reminders_v1 WHERE reminder_ref=?',[$ids[0]]);
        return ['Place reminder cancelled.',''];
    }
    $stop=$ref?vp3_past_stop_rows_v1($pdo,$uid,$now,$ref)->fetch(PDO::FETCH_ASSOC):null;
    if(!$stop)return ['Find the past stop first, then send your reminder immediately after the result.',''];
    $note=$plan['target'];
    $existing=vp3_phone_sql_v1($pdo,"SELECT reminder_ref,note FROM vp3_trip_place_reminders_v1 WHERE stop_ref=? AND conversation_id=? AND owner_user_id=? AND state='armed'",[$ref,$cid,$uid])->fetch(PDO::FETCH_ASSOC);
    if($existing&&$existing['note']!==$note)return ['A reminder is already set for this stop. Say “Cancel my place reminder” before replacing it.',''];
    if(!$existing)vp3_phone_sql_v1($pdo,"INSERT INTO vp3_trip_place_reminders_v1(reminder_ref,stop_ref,owner_user_id,conversation_id,note,state) VALUES(?,?,?,?,?,'armed')",
        [bin2hex(random_bytes(16)),$ref,$uid,$cid,$note]);
    return ['Reminder set for your next visit while sharing a trip with the same phone. It expires with this Trip History entry. Say “Cancel my place reminder” to remove it.',''];
}

function vp3_past_stop_answer_v1(PDO $pdo,array $turn,int $now,?string &$stopRef=null):string
{
    if(!vp3_past_stop_ready_v1($pdo))return 'This trip entry is unavailable.';
    if(!$turn['answer'])return 'No GPS-confirmed stop matches in your recent Trip History.';
    $stop=vp3_past_stop_rows_v1($pdo,(int)$turn['owner_user_id'],$now,$turn['answer'])->fetch(PDO::FETCH_ASSOC);
    if(!$stop)return 'This trip entry is no longer available.';
    $stopRef=$stop['stop_ref'];
    $time=gmdate('M j, Y H:i',(int)$stop['parked_epoch']).' UTC';
    $answer='You stopped at **'.vp3_location_memory_chat_label_v1($stop['name']).'** on the trip to **'
        .vp3_location_memory_chat_label_v1($stop['destination_label']).'** on '.$time.'.';
    if($stop['outcome']==='visited'){
        $duration=(int)$stop['finished_epoch']-(int)$stop['parked_epoch'];
        $answer.=' GPS recorded '.($duration<60?$duration.' sec':round($duration/60).' min').' parked.';
    }
    return $answer.' To set a reminder, reply “Next time I’m here, remind me to …”.';
}

function vp3_trip_visit_progress_v1(array $d,array $point,array $r,int $now):?array
{
    $at=(int)$point['fix_at'];
    $same=$r['share_ref']===$point['share_ref']&&$r['publisher_ref']===$point['publisher_ref'];
    if($same&&$at<=(int)$r['last_fix'])return null;
    $continuous=$same&&$at-(int)$r['last_fix']<=VP3_PHONE_OWNER_ARRIVAL_FRESH_V1;
    $outside=$continuous&&(bool)$r['saw_outside'];
    $since=$outside?(int)$r['inside_since']:0;
    $state='armed';
    if(vp3_phone_owner_arrival_inputs_v1($d,$point,$now,['latitude'=>$r['latitude'],'longitude'=>$r['longitude'],'accuracy'=>$r['accuracy']??0])){
        $distance=vp3_phone_drive_distance_v1($point,$r);
        if($distance-($point['accuracy']+($r['accuracy']??0))>=VP3_PHONE_OWNER_ARRIVAL_EXIT_V1){$outside=true;$since=0;}
        elseif($outside&&$distance+($point['accuracy']+($r['accuracy']??0))<=VP3_PHONE_OWNER_ARRIVAL_ENTER_V1){
            if(!$since)$since=$at;
            elseif($at-$since>=VP3_PHONE_OWNER_ARRIVAL_DWELL_V1)$state='due';
        }else $since=0;
    }else{$outside=false;$since=0;}
    return [$at,$outside,$since,$state];
}

/** Advance only on accepted owner trip fixes. Never request a location or save a trail. */
function vp3_place_reminder_observe_v1(PDO $pdo,array $d,array $point,int $now):void
{
    if(!vp3_past_stop_ready_v1($pdo))return;
    $uid=(int)$d['owner_user_id'];
    $rules=vp3_phone_sql_v1($pdo,"SELECT r.*,s.name,s.latitude,s.longitude FROM vp3_trip_place_reminders_v1 r
        JOIN vp3_phone_trip_stop_history_v1 s ON s.stop_ref=r.stop_ref AND s.owner_user_id=r.owner_user_id
        JOIN vp3_phone_trip_history_v1 h ON h.trip_ref=s.trip_ref AND h.owner_user_id=s.owner_user_id AND h.credential_hash=s.credential_hash AND h.device_id=s.device_id
        WHERE r.owner_user_id=? AND r.state='armed' AND s.device_id=? AND s.credential_hash=? AND h.ended_epoch>?",
        [$uid,$d['id'],$d['token_hash'],$now-VP3_PHONE_TRIP_HISTORY_DAYS_V1*86400])->fetchAll(PDO::FETCH_ASSOC);
    if(!$rules)return;
    $trip=vp3_phone_owner_trip_row_v1($pdo,$d);
    if(($trip['share_ref']??null)!==$point['share_ref']||$trip['state']==='ended')return;
    foreach($rules as $r){
        $progress=vp3_trip_visit_progress_v1($d,$point,$r,$now);
        if($progress===null)continue;
        [$at,$outside,$since,$state]=$progress;
        if($state==='due'){
            $cid=(int)$r['conversation_id'];
            try{vp3_trip_pickup_private_chat_v1($pdo,$uid,$cid,true);}catch(Vp3PrivateOwnerChatExceptionV1){
                vp3_phone_sql_v1($pdo,'DELETE FROM vp3_trip_place_reminders_v1 WHERE reminder_ref=?',[$r['reminder_ref']]);
                continue;
            }
            require_once __DIR__.'/phone-tracking-chat-v1.php';
            $answer='Location Specialist · Reminder at '.vp3_location_memory_chat_label_v1($r['name']).': '.$r['note'];
            $saved=vp3_phone_chat_store_v1($pdo,$uid,0,$cid,'',$answer,'placealert',null,$r['reminder_ref'],$d['id']);
            require_once __DIR__.'/notifications.php';
            notification_create_locked($uid,'place_reminder','Place reminder','Open your private Agent Chat to read your reminder.',
                url('/chat.php?agent=system&conversation_id='.$cid.'&message_id='.$saved['assistant_message_id']),'place_reminder',(int)$saved['assistant_message_id']);
        }
        vp3_phone_sql_v1($pdo,'UPDATE vp3_trip_place_reminders_v1 SET state=?,share_ref=?,publisher_ref=?,last_fix=?,saw_outside=?,inside_since=? WHERE reminder_ref=?',
            [$state,$point['share_ref'],$point['publisher_ref'],$at,(int)$outside,$since,$r['reminder_ref']]);
    }
}

function vp3_place_reminder_due_v1(PDO $pdo,int $owner,int $aid,int $cid):array
{
    if($aid!==0||!vp3_past_stop_ready_v1($pdo))return [];
    return vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_trip_place_reminders_v1 WHERE owner_user_id=? AND conversation_id=? AND state='due' ORDER BY last_fix,reminder_ref LIMIT 8",[$owner,$cid])->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_place_reminder_deliver_v1(PDO $pdo,int $owner,int $cid):array
{
    try{vp3_trip_pickup_private_chat_v1($pdo,$owner,$cid,true);}catch(Vp3PrivateOwnerChatExceptionV1){return [];}
    $updates=[];
    foreach(vp3_place_reminder_due_v1($pdo,$owner,0,$cid) as $r){
        $stop=vp3_past_stop_rows_v1($pdo,$owner,time(),$r['stop_ref'])->fetch(PDO::FETCH_ASSOC);
        vp3_phone_sql_v1($pdo,'DELETE FROM vp3_trip_place_reminders_v1 WHERE reminder_ref=?',[$r['reminder_ref']]);
        if(!$stop)continue;
        $saved=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_chat_turns_v1 WHERE owner_user_id=? AND agent_id=0
            AND conversation_id=? AND map_link='placealert' AND query_hash=? ORDER BY assistant_message_id DESC LIMIT 1",
            [$owner,$cid,$r['reminder_ref']])->fetch(PDO::FETCH_ASSOC);
        if($saved)$updates[]=vp3_phone_chat_announcement_v1($saved)+['specialist'=>'location'];
    }
    return $updates;
}
