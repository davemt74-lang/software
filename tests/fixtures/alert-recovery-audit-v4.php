<?php
declare(strict_types=1);

// Invoked only from the disposable phone audit. No provider I/O or connected client.
if(PHP_SAPI!=='cli'||!isset($pdo,$ownerRow,$receiver,$key))exit(64);
if(!function_exists('setting')){function setting(string $name,mixed $default=''):mixed{return $default;}}
require_once dirname(__DIR__,2).'/includes/user-agent-system-v236.php';
require_once dirname(__DIR__,2).'/includes/phone-push-cloud-v1.php';
require_once dirname(__DIR__,2).'/includes/phone-push-transport-v1.php';
require_once dirname(__DIR__,2).'/includes/agent-connection-youtube-playback-v1.php';
// Start the simulated outage in the past so the later signed send uses the real clock.
$now=time()-902;
$pdo->exec('UPDATE vp3_phone_push_delivery_config_v1 SET worker_epoch=0');
$sends=0;
$exchange=static function(array $wire)use(&$sends):array{++$sends;return ppd_accepted();};
$pdo->exec('UPDATE vp3_main_push_v1 SET cursor_id=(SELECT MAX(id) FROM chat_messages),test_pending=0,test_at=0,next_at=0');
vp3_phone_push_delivery_heartbeat_v1($pdo,$now,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'minute']);
$control=static fn(string $action,int $at)=>vp3_main_push_control_v1($pdo,['id'=>1],
    $browserId+['action'=>$action,'installation'=>$ownerRow['installation']],$at);
$test=$control('test',$now+1);
$late=$control('status',$now+601);
ppd_check($test['last_test']['stage']==='queued'&&$control('status',$now+600)['last_test']['stage']==='queued'
    &&$late['last_test']['stage']==='expired_before_pickup'&&$late['last_test']['attempts']===0
    &&$late['last_test']['worker_at']===$now&&$late['last_test']['created']===$now+1
    &&$late['queue']['browser_tests']===0,'test expires at 600s with separate queue and worker times');
vp3_main_push_tick_v1($pdo,$now+900,$exchange);
$late=$control('status',$now+901);
ppd_check(!$sends&&$late['last_test']['stage']==='expired_before_pickup'
    &&$late['routes']['devices'][0]['test']['stage']==='expired_before_pickup'
    &&$late['routes']['devices'][0]['test']['worker']===$now+900
    &&!isset($late['routes']['devices'][0]['test']['attempt'])
    &&!$pdo->query("SELECT 1 FROM vp3_main_receipts_v2 WHERE category='test'")->fetchColumn(),
    'first worker pass at 900s preserves the expiry in history without a provider attempt or receipt');
$pickup=$now+902;
vp3_phone_push_delivery_heartbeat_v1($pdo,$pickup,['runtime'=>PHP_VERSION,'transport_ready'=>true,'code'=>'minute']);
$control('test',$pickup);
$stale=array_replace($ownerRow,['installation'=>bin2hex(random_bytes(16)),'session_hash'=>bin2hex(random_bytes(32)),
    'endpoint_hash'=>bin2hex(random_bytes(32)),'key_id'=>bin2hex(random_bytes(32)),
    'updated_at'=>$pickup-10000,'test_pending'=>1,'test_at'=>$pickup]);
$pdo->prepare('INSERT INTO vp3_main_push_v1('.implode(',',array_keys($stale)).') VALUES ('
    .implode(',',array_fill(0,count($stale),'?')).')')->execute(array_values($stale));
$pdo->exec('UPDATE vp3_phone_push_delivery_config_v1 SET enabled=0');
vp3_main_push_tick_v1($pdo,$pickup,$exchange);
ppd_check(!$sends,'global Off still allows no browser attempts');
$pdo->exec('UPDATE vp3_phone_push_delivery_config_v1 SET enabled=1');
$other=vp3_main_push_control_v1($pdo,['id'=>1],['action'=>'status','endpoint_hash'=>$stale['endpoint_hash']],$pickup);
ppd_check(!$other['subscribed']&&$other['result']==='key_changed'
    &&vp3_main_push_tick_v1($pdo,$pickup,$exchange)==='accepted'&&$sends===1,
    'stale registration requests reconnect and another installation sends in the same bounded tick');
for($i=1;$i<=5;++$i)vp3_main_push_tick_v1($pdo,$pickup+$i,$exchange);
$final=$control('status',$pickup+901);
$here=array_values(array_filter($final['routes']['devices'],static fn($d)=>!empty($d['here'])))[0];
ppd_check(array_column($here['tests'],'stage')===['accepted','expired_before_pickup'],
    'later tests keep the previous missed pickup distinct in history');
ppd_check($sends===1&&(int)$pdo->query('SELECT COUNT(*) FROM vp3_main_push_v1')->fetchColumn()===2
    &&$final['last_test']['stage']==='accepted','both registrations survive and acceptance never turns into an unsent test');

// Use real consent, saved results and private Chat source records.
$now=time();
$pdo->exec("UPDATE vp3_phone_agent_enrollments_v1 SET notifications_enabled=1,notifications_since_epoch=$now-10");
$pdo->exec("CREATE TABLE agent_proactive_events(id INTEGER PRIMARY KEY,user_id INTEGER,event_type VARCHAR(14),source_kind VARCHAR(22),title TEXT,suggestion_hash VARCHAR(6));
    INSERT INTO agent_proactive_events VALUES (711,1,'shown','objective_proposal','Test opportunity','foo');
    CREATE TABLE track_play_sessions(id INTEGER PRIMARY KEY,user_id INTEGER,source_context VARCHAR(24));
    CREATE TABLE music_listening_sessions_v1(session_id INTEGER PRIMARY KEY,requested_track_id INTEGER,accepted_played_ms BIGINT);
    INSERT INTO track_play_sessions VALUES(123,1,'agent_player');
    INSERT INTO music_listening_sessions_v1 VALUES(123,1234,4000);
    CREATE TABLE IF NOT EXISTS settings(setting_key VARCHAR(100) PRIMARY KEY,setting_value TEXT)");
agent_connection_youtube_consent_schema_v1($pdo);
agent_connection_youtube_results_schema_v1($pdo);
vp3_youtube_playback_install_v1($pdo);
$pdo->prepare('INSERT INTO agent_connection_youtube_consent_v1 VALUES (?,?,?)')->execute([1,VP3_YOUTUBE_CONSENT_POLICY_V1,$now]);
$pdo->exec("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(8,1,'assistant','Private results','{}')");
$mid=(int)$pdo->lastInsertId();
$videos=[['title'=>'Test video','video_id'=>'abc_def-123','channel_title'=>'Example channel','made_for_kids'=>false]];
agent_connection_youtube_results_save_v1($pdo,1,8,$mid,['query'=>'Example','videos'=>$videos,'expires_at'=>$now+3600]);
$events=['opportunity'=>'711','listening'=>'123','youtube_play'=>'00000000-0000-4000-8000-000000000001',
    'playlist_play'=>'00000000-0000-4000-8000-000000000002'];
$list=bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO vp3_youtube_playback_v1 VALUES (?,?,?,?,?)')->execute([1,$events['youtube_play'],$mid,'abc_def-123',$now]);
$pdo->prepare('INSERT INTO vp3_youtube_saved_playlists_v1 VALUES (?,?,?,?,?,?,?,?,?,?,0)')
    ->execute([1,$list,$mid,'Example','["abc_def-123"]',json_encode($videos),$now,$now+3600,$now+3600,$now+3600]);
$pdo->prepare('INSERT INTO vp3_youtube_playlist_plays_v1(owner_user_id,play_id,playlist_id,video_id,played_at) VALUES (?,?,?,?,?)')
    ->execute([1,$events['playlist_play'],$list,'abc_def-123',$now]);
$depth=static fn()=>(int)vp3_phone_sql_v1($pdo,"SELECT COUNT(*) FROM vp3_phone_push_outbox_v1
    WHERE device_id=? AND state IN ('queued','retry','claimed','sending') AND expires_epoch>?",[$rd['id'],$now])->fetchColumn();
for($i=$depth();$i<64;$i++)ppd_enqueue($pdo,$receiver,ppd_source($pdo,$receiver,$now),$now,$key);
ppd_check($depth()===64,'full connected phone queue');
$notice=static fn($kind)=>vp3_phone_sql_v1($pdo,"SELECT n.notice_ref,COUNT(o.source_id) AS quantity
    FROM vp3_phone_owner_notices_v1 n LEFT JOIN vp3_phone_push_outbox_v1 o ON o.source_type='owner_notice'
        AND o.source_id=n.notice_ref AND o.device_id=n.device_id
    WHERE n.device_id=? AND n.kind=? AND n.source_ref=? GROUP BY n.notice_ref",[$rd['id'],$kind,'0:'.$events[$kind]])->fetch(PDO::FETCH_ASSOC);
$target=static fn($kind)=>vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_alert_targets_v4
    WHERE destination=? AND source_ref=? AND kind=? AND channel='phone'",[$rd['id'],$events[$kind],$kind])->fetch(PDO::FETCH_ASSOC);
foreach($events as $kind=>$ref){
    vp3_owner_alert_event_v3($pdo,1,$kind,$ref,$now);
    $row=$notice($kind);
    ppd_check($row&&(int)$row['quantity']===0,"$kind stores the notice while outbox is full");
}
vp3_alert_resume_v4($pdo,$now+1,50);
vp3_phone_sql_v1($pdo,"DELETE FROM vp3_phone_push_outbox_v1 WHERE device_id=? AND source_type='private_chat'",[$rd['id']]);
foreach($events as $kind=>$ref){
    $row=$target($kind);
    ppd_check($row['reason']==='queue_capacity'&&vp3_alert_resolve_v4($pdo,$row,$now+3600)==='expired'
        &&vp3_alert_resolve_v4($pdo,['grant_ref'=>'withdrawn']+$row,$now+2)==='grant_changed'
        &&(int)$notice($kind)['quantity']===0,"$kind never retries an expired notice or a replaced grant");
}
vp3_alert_resume_v4($pdo,$now+31,50);
vp3_alert_resume_v4($pdo,$now+62,50);
foreach($events as $kind=>$ref){
    $row=$target($kind);
    ppd_check($row['reason']==='outbox'&&!(int)$row['next_epoch']&&(int)$notice($kind)['quantity']===1,
        "$kind recovers the original notice exactly once");
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_push_outbox_v1 SET state='accepted' WHERE source_id=?",[$notice($kind)['notice_ref']]);
    vp3_alert_resolve_v4($pdo,$row,$now+63);
    ppd_check((int)$notice($kind)['quantity']===1,"$kind cannot replay an accepted notice");
}
