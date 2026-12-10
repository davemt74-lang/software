<?php
declare(strict_types=1);

function vp3_phone_transcript_install(PDO $db, string $options): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_phone_transcript_grants (
        device_id CHAR(32) NOT NULL, session_id BIGINT UNSIGNED NOT NULL,
        credential_hash CHAR(64) NOT NULL, grant_id CHAR(32) NOT NULL,
        take_id CHAR(32) NULL, take_epoch BIGINT NOT NULL DEFAULT 0,
        take_offset BIGINT NOT NULL DEFAULT 0, heartbeat BIGINT NOT NULL DEFAULT 0,
        session_state VARCHAR(64) NOT NULL DEFAULT '',
        PRIMARY KEY (device_id,session_id), FOREIGN KEY (device_id) REFERENCES vp3_phone_devices_v1(id) ON DELETE CASCADE
    )".$options);
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_phone_transcript_settings (
        session_id BIGINT UNSIGNED PRIMARY KEY, plugins TEXT NOT NULL
    )".$options);
}

function vp3_phone_transcript_catalog(): array
{
    require_once __DIR__.'/transcription-app-registry.php';
    require_once __DIR__.'/transcription-apps-wave2.php';
    require_once __DIR__.'/transcription-intelligence-outputs.php';
    require_once __DIR__.'/transcription-deeper-intelligence.php';
    return array_column(transcription_app_registry_public_v307(),'title','id');
}

function vp3_phone_transcript_eligible(array $session): bool
{
    $meta=json_decode($session['metadata_json'] ?: '{}',true);
    return is_array($meta) && !isset($meta['video_meeting_id']) && !isset($meta['video_meeting_public_id'])
        && ($meta['capture_mode']??'')!=='vp3_video_meeting'
        && in_array($session['status'],['draft','active'],true);
}

function vp3_phone_transcript_owner(PDO $db,array $user,string $action,array $input): array
{
    $owner=(int)$user['id'];
    if(vp3_participant_scope_v1()!==null || !has_permission('artist_listening.access',$user,true))
        throw new RuntimeException('Transcription access required.',403);
    return vp3_phone_transaction_v1($db,static function()use($db,$owner,$action,$input){
        vp3_phone_account_v1($db,$owner,true);
        $phone=vp3_phone_row_v1($db,$owner,(string)($input['device_id']??''));
        if($phone['device_status']!=='approved'||(int)$phone['expires_at']<=time())throw new RuntimeException('Phone unavailable.',403);
        $catalog=vp3_phone_transcript_catalog();
        if($action==='transcript_configure'){
            $sid=(int)($input['session_id']??0);
            $session=vp3_phone_sql_v1($db,'SELECT * FROM artist_transcript_sessions_v172 WHERE id=? AND created_by_user_id=?'.vp3_phone_lock_v1($db),[$sid,$owner])->fetch(PDO::FETCH_ASSOC);
            if(!$session||!vp3_phone_transcript_eligible($session))throw new RuntimeException('Transcript unavailable.',403);
            $grant=vp3_phone_sql_v1($db,'SELECT * FROM vp3_phone_transcript_grants WHERE device_id=? AND session_id=?',[$phone['id'],$sid])->fetch(PDO::FETCH_ASSOC);
            $current=$grant && hash_equals($phone['token_hash'],$grant['credential_hash'])?$grant['grant_id']:'';
            $settings=vp3_phone_sql_v1($db,'SELECT plugins FROM vp3_phone_transcript_settings WHERE session_id=?',[$sid])->fetchColumn();
            $previous=$settings===false?[]:json_decode($settings,true);
            if(($input['expected_grant']??null)!==$current || ($input['expected_plugins']??null)!==$previous)throw new RuntimeException('Settings changed.',409);
            $plugins=$input['plugins']??null;
            if(!is_bool($input['allowed']??null)||!is_array($plugins)||!array_is_list($plugins)||count($plugins)>count($catalog))throw new RuntimeException('Invalid settings.',422);
            foreach($plugins as $id)if(!is_string($id)||!isset($catalog[$id]))throw new RuntimeException('Invalid plugin.',422);
            $plugins=array_values(array_unique($plugins));
            if($plugins!==$previous){
                if($settings===false)vp3_phone_sql_v1($db,'INSERT INTO vp3_phone_transcript_settings(session_id,plugins) VALUES (?,?)',[$sid,json_encode($plugins)]);
                else vp3_phone_sql_v1($db,'UPDATE vp3_phone_transcript_settings SET plugins=? WHERE session_id=?',[json_encode($plugins),$sid]);
            }
            if(!$input['allowed']||!$current){
                vp3_phone_sql_v1($db,'DELETE FROM vp3_phone_transcript_grants WHERE device_id=? AND session_id=?',[$phone['id'],$sid]);
                if($input['allowed'])vp3_phone_sql_v1($db,'INSERT INTO vp3_phone_transcript_grants(device_id,session_id,credential_hash,grant_id) VALUES (?,?,?,?)',[$phone['id'],$sid,$phone['token_hash'],bin2hex(random_bytes(16))]);
            }
        }
        $rows=vp3_phone_sql_v1($db,"SELECT s.id,s.title,s.metadata_json,s.status,g.grant_id,t.plugins FROM artist_transcript_sessions_v172 s
            LEFT JOIN vp3_phone_transcript_grants g ON g.session_id=s.id AND g.device_id=? AND g.credential_hash=?
            LEFT JOIN vp3_phone_transcript_settings t ON t.session_id=s.id WHERE s.created_by_user_id=? AND s.status IN ('active','draft')
            ORDER BY s.last_activity_at DESC,s.id DESC",[$phone['id'],$phone['token_hash'],$owner]);
        $sessions=[];
        foreach($rows as $row)if(vp3_phone_transcript_eligible($row))$sessions[]=['id'=>(int)$row['id'],'title'=>$row['title'],'grant'=>$row['grant_id']??'','plugins'=>json_decode($row['plugins']??'[]',true)];
        return ['sessions'=>$sessions,'catalog'=>$catalog];
    });
}

function vp3_phone_transcript_holder(PDO $db,string $token,string $action,array $input): array
{
    if(!vp3_phone_secret_valid_v1($token))throw new RuntimeException('Pair this phone.',403);
    $hash=vp3_extension_hash_v2000($token);
    $owner=(int)vp3_phone_sql_v1($db,'SELECT owner_user_id FROM vp3_phone_devices_v1 WHERE token_hash=?',[$hash])->fetchColumn();
    return vp3_phone_transaction_v1($db,static function()use($db,$owner,$hash,$action,$input){
        vp3_phone_account_v1($db,$owner,true);
        $user=vp3_phone_sql_v1($db,'SELECT * FROM users WHERE id=?',[$owner])->fetch(PDO::FETCH_ASSOC);
        if(!$user||!has_permission('artist_listening.access',$user,true))throw new RuntimeException('Transcription access required.',403);
        $phone=vp3_phone_row_v1($db,$owner,(string)($input['device_id']??''));
        if(!hash_equals($hash,$phone['token_hash'])||$phone['device_status']!=='approved'||(int)$phone['expires_at']<=time())throw new RuntimeException('Phone unavailable.',403);
        $query="SELECT s.id,s.title,s.status,s.metadata_json,s.language,s.duration_ms,s.stopped_at,g.* FROM vp3_phone_transcript_grants g
            JOIN artist_transcript_sessions_v172 s ON s.id=g.session_id AND s.created_by_user_id=?
            WHERE g.device_id=? AND g.credential_hash=? AND s.status IN ('draft','active')";
        $params=[$owner,$phone['id'],$hash];
        if($action==='transcript_list'){
            $sessions=[];
            foreach(vp3_phone_sql_v1($db,$query.' ORDER BY s.last_activity_at DESC',$params) as $row)
                if(vp3_phone_transcript_eligible($row))$sessions[]=['id'=>(int)$row['session_id'],'title'=>$row['title'],'language'=>$row['language']];
            return ['sessions'=>$sessions,'source'=>$phone['device_name']];
        }
        $sid=(int)($input['session_id']??0);
        $row=vp3_phone_sql_v1($db,$query.' AND s.id=?'.vp3_phone_lock_v1($db),[...$params,$sid])->fetch(PDO::FETCH_ASSOC);
        if(!$row||!vp3_phone_transcript_eligible($row))throw new RuntimeException('Transcript no longer assigned.',403);
        $now=(int)round(microtime(true)*1000);
        $state=$row['status'].'/'.$row['stopped_at'];
        $device=$phone['id'];
        if($action==='transcript_begin'){
            $peer=vp3_phone_sql_v1($db,'SELECT take_offset,take_epoch FROM vp3_phone_transcript_grants WHERE session_id=? AND heartbeat>? AND take_id IS NOT NULL ORDER BY heartbeat DESC LIMIT 1',[$sid,$now-65000])->fetch(PDO::FETCH_ASSOC);
            $lastEnd=(int)vp3_phone_sql_v1($db,'SELECT MAX(ended_ms) FROM artist_transcript_segments_v172 WHERE session_id=?',[$sid])->fetchColumn();
            $offset=$peer?(int)$peer['take_offset']+$now-(int)$peer['take_epoch']:max($lastEnd,(int)$row['duration_ms']);
            $take=bin2hex(random_bytes(16));
            vp3_phone_sql_v1($db,'UPDATE vp3_phone_transcript_grants SET take_id=?,take_epoch=?,take_offset=?,heartbeat=?,session_state=? WHERE session_id=? AND device_id=?',[$take,$now,$offset,$now,$state,$sid,$device]);
            return ['take'=>$take,'language'=>$row['language'],'title'=>$row['title'],'source'=>$phone['device_name']];
        }
        if(!$row['take_id']||!hash_equals($row['take_id'],(string)($input['take']??''))||$state!==$row['session_state']||$now-(int)$row['heartbeat']>65000)
            throw new RuntimeException('Start recording again.',409);
        if($action==='transcript_append'){
            $text=$input['text']??null;
            $key=$input['key']??null;
            $start=$input['start_ms']??null;
            $end=$input['end_ms']??null;
            if(!is_string($text)||trim($text)===''||mb_strlen($text)>8000||!is_string($key)||!preg_match('/^[a-f0-9-]{36}$/D',$key)
                ||!is_int($start)||!is_int($end)||$start<0||$start>$end||$end>$now-(int)$row['take_epoch']+1500)throw new RuntimeException('Invalid segment.',422);
            $sourceKey='mic:'.$device.substr(hash('sha256',$row['take_id'].$key),0,28);
            $prior=vp3_phone_sql_v1($db,'SELECT transcript_text FROM artist_transcript_segments_v172 WHERE session_id=? AND client_segment_key=?',[$sid,$sourceKey])->fetchColumn();
            if($prior!==false && $prior!==$text)throw new RuntimeException('Segment changed.',409);
            if($prior===false){
                $index=(int)vp3_phone_sql_v1($db,'SELECT COALESCE(MAX(segment_index),-1)+1 FROM artist_transcript_segments_v172 WHERE session_id=?',[$sid])->fetchColumn();
                $offset=(int)$row['take_offset'];
                $label='Mic · '.$phone['device_name'].' · '.substr($device,0,6);
                vp3_phone_sql_v1($db,"INSERT INTO artist_transcript_segments_v172(session_id,client_segment_key,segment_index,segment_type,speaker_label,transcript_text,started_ms,ended_ms) VALUES (?,?,?,'transcript',?,?,?,?)",[$sid,$sourceKey,$index,$label,$text,$offset+$start,$offset+$end]);
                vp3_phone_sql_v1($db,'UPDATE artist_transcript_sessions_v172 SET duration_ms=CASE WHEN duration_ms<? THEN ? ELSE duration_ms END,last_activity_at=CURRENT_TIMESTAMP WHERE id=?',[$offset+$end,$offset+$end,$sid]);
            }
        }
        if($action==='transcript_end')vp3_phone_sql_v1($db,'UPDATE vp3_phone_transcript_grants SET take_id=NULL,heartbeat=0 WHERE session_id=? AND device_id=?',[$sid,$device]);
        else vp3_phone_sql_v1($db,'UPDATE vp3_phone_transcript_grants SET heartbeat=? WHERE session_id=? AND device_id=?',[$now,$sid,$device]);
        return ['saved'=>true];
    });
}
