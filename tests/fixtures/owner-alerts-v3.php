<?php
declare(strict_types=1);

// Real holder API and installed owner grant. No provider calls.
(static function(PDO $db,array $sender,array $receiver,array $browser):void{
    $id=$sender['device']['id'];
    $rd=$receiver['id'];
    vp3_phone_sql_v1($db,'UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=1 WHERE device_id=?',[$rd]);
    vp3_phone_sql_v1($db,'UPDATE vp3_phone_devices_v1 SET allow_location=1 WHERE id=?',[$id]);
    $origin=vp3_phone_row_v1($db,1,$id);
    $start=vp3_phone_device_v1($db,$sender['token'],'start',['device_id'=>$id,'generation'=>(int)$origin['generation']])['device'];
    $current=['device_id'=>$id,'generation'=>(int)$start['generation']];
    $count=static fn()=>(int)$db->query("SELECT COUNT(*) FROM vp3_phone_owner_notices_v1 WHERE kind='location'")->fetchColumn();
    ppd_check(!$count(),'permission and waiting for GPS are not a shared fix');
    $fix=['latitude'=>33.451234,'longitude'=>-112.070123,'accuracy'=>10,'fix_at'=>time()];
    vp3_phone_device_v1($db,$sender['token'],'fix',$current+$fix);
    vp3_phone_device_v1($db,$sender['token'],'fix',$current+$fix);
    vp3_phone_device_v1($db,$sender['token'],'fix',$current+['fix_at'=>$fix['fix_at']+1]+$fix);
    [$pending,$alert]=vp3_main_next_native_v2($db,$browser,time());
    ppd_check($count()===1&&$pending['kind']==='phone_location'&&str_contains($alert['body'],'sharing live location')
        &&!str_contains(json_encode($alert),'33.45'),'a live location share, retry and later GPS fix create one private alert');
    $events=static fn(string $kind)=>vp3_phone_sql_v1($db,"SELECT o.* FROM vp3_phone_push_outbox_v1 o
        JOIN vp3_phone_owner_notices_v1 n ON n.notice_ref=o.source_id AND o.owner_user_id=n.owner_user_id
        WHERE o.source_type='owner_notice' AND n.kind=?",[$kind])->fetchAll(PDO::FETCH_ASSOC);
    $rows=$events('location');
    ppd_check(count($rows)===1&&$rows[0]['device_id']===$rd,'only the phone with valid private Inbox access receives a location start');
    $source=vp3_phone_push_delivery_event_source_v1($rows[0]);
    ppd_check(vp3_phone_push_source_current_v1($db,$receiver,$source,time()),'current location passes the dispatch check');
    vp3_phone_device_v1($db,$sender['token'],'stop',$current);
    ppd_check(!vp3_phone_push_source_current_v1($db,$receiver,$source,time())&&!vp3_main_next_native_v2($db,$browser,time()),
        'stop before dispatch cancels queued location on both paths');
    $db->exec("CREATE TABLE track_play_sessions(id INTEGER PRIMARY KEY,user_id INTEGER,source_context VARCHAR(24));
        CREATE TABLE music_listening_sessions_v1(session_id INTEGER PRIMARY KEY,requested_track_id INTEGER,accepted_played_ms BIGINT);
        INSERT INTO track_play_sessions VALUES(123,1,'agent_player');
        INSERT INTO music_listening_sessions_v1 VALUES(123,1234,4000)");
    vp3_owner_alert_event_v3($db,1,'listening','123');
    vp3_owner_alert_event_v3($db,1,'listening','123');
    [$p,$body]=vp3_main_next_native_v2($db,$browser,time());
    $rows=$events('listening');
    ppd_check($p['kind']==='listening'&&str_contains($body['body'],'music track')&&count($rows)===1
        &&$rows[0]['device_id']===$rd,'one listening session reaches browser and the authorized owner phone only once');
    $event=vp3_phone_push_delivery_event_source_v1($rows[0]);
    ppd_check(vp3_phone_push_source_current_v1($db,$receiver,$event,time()),'playback notification can dispatch with a current grant');
    vp3_phone_sql_v1($db,'UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=0 WHERE device_id=?',[$rd]);
    ppd_check(!vp3_phone_push_source_current_v1($db,$receiver,$event,time()),'revoked access cancels an unsent playback notification');
    $db->exec('DELETE FROM track_play_sessions');
    ppd_check(!vp3_main_next_native_v2($db,$browser,time()),'clearing playback history cancels the browser alert');
})($pdo,$b,$rd,$ownerRow);
