<?php
declare(strict_types=1);

/** Explicit upgrade storage; public callbacks never install or backfill evidence. */
const VP3_PROFILE_BROWSER_VOICE_V1='vp3.profile-browser-voice.v1';
function vp3_profile_browser_voice_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT call_id,step_number,owner_user_id,profile_agent_id,conversation_id,visitor_message_id,answer_message_id,owner_request_id,handoff_turn_id,speech_hash,state,source_dependencies_json,response_policy_revision,response_token,created_at_ms,completed_at_ms FROM profile_browser_voice_turns_v1 WHERE 1=0');
        $pdo->query('SELECT call_id,event_key,owner_user_id,conversation_id,event_kind,call_state,route_kind,duration_seconds,recorded_at_ms FROM profile_browser_phone_events_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}
function vp3_profile_browser_voice_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install Profile voice continuity outside transactions.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS profile_browser_voice_turns_v1 (
        call_id CHAR(32) NOT NULL,step_number INTEGER NOT NULL,owner_user_id BIGINT NOT NULL,
        profile_agent_id BIGINT NOT NULL,conversation_id BIGINT NOT NULL,visitor_message_id BIGINT NOT NULL,
        answer_message_id BIGINT NULL,owner_request_id BIGINT NULL,handoff_turn_id BIGINT NULL,
        speech_hash CHAR(64) NOT NULL,state VARCHAR(16) NOT NULL DEFAULT 'processing',
        source_dependencies_json TEXT NOT NULL,response_policy_revision BIGINT NOT NULL DEFAULT 0,
        response_token CHAR(32) NOT NULL,created_at_ms BIGINT NOT NULL,completed_at_ms BIGINT NULL,
        PRIMARY KEY(call_id,step_number),UNIQUE(visitor_message_id)
    )".$tail);
    $pdo->exec("CREATE TABLE IF NOT EXISTS profile_browser_phone_events_v1 (
        call_id CHAR(32) NOT NULL,event_key VARCHAR(40) NOT NULL,owner_user_id BIGINT NOT NULL,
        conversation_id BIGINT NOT NULL,event_kind VARCHAR(24) NOT NULL,call_state VARCHAR(20) NOT NULL,
        route_kind VARCHAR(16) NOT NULL,duration_seconds INTEGER NOT NULL DEFAULT 0,recorded_at_ms BIGINT NOT NULL,
        PRIMARY KEY(call_id,event_key)
    )".$tail);
    foreach(['profile_browser_voice_turns_v1'=>['idx_profile_voice_owner_v1','owner_user_id,conversation_id,created_at_ms'],
        'profile_browser_phone_events_v1'=>['idx_profile_phone_event_owner_v1','owner_user_id,recorded_at_ms']] as $table=>[$name,$columns]){
        if(!$mysql)$pdo->exec('CREATE INDEX IF NOT EXISTS '.$name.' ON '.$table.'('.$columns.')');
        else{$q=$pdo->prepare('SHOW INDEX FROM '.$table.' WHERE Key_name=?');$q->execute([$name]);if(!$q->fetch())$pdo->exec('CREATE INDEX '.$name.' ON '.$table.'('.$columns.')');}
    }
}
/** Called by server admission or signed carrier paths, never by a browser report. */
function vp3_profile_browser_voice_event_v1(PDO $pdo,array $call,string $kind): void
{
    if(!vp3_profile_browser_voice_ready_v1($pdo))return;
    if(!in_array($kind,['prepared','connected','owner_ringing','owner_answered','agent_routed','voicemail_routed','terminal'],true))throw new InvalidArgumentException('Invalid Profile phone evidence.');
    $sql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'INSERT OR IGNORE':'INSERT IGNORE';
    $pdo->prepare($sql.' INTO profile_browser_phone_events_v1(call_id,event_key,owner_user_id,conversation_id,event_kind,call_state,route_kind,duration_seconds,recorded_at_ms) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$call['public_id'],$kind,(int)$call['owner_user_id'],(int)$call['conversation_id'],$kind,$call['state'],$call['route_kind'],max(0,(int)$call['duration_seconds']),(int)floor(microtime(true)*1000)]);
}
