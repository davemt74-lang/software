<?php
declare(strict_types=1);

/** PH3C: provider-neutral call metadata with signed Twilio voice callbacks. */
require_once __DIR__.'/phone-voicemail-v1.php';
require_once __DIR__.'/profile-browser-phone-schema-v1.php';

function vp3_phone_voice_schema_ready_v130(): bool
{
    return table_exists('phone_voice_calls_v130') && table_exists('phone_voice_recordings_v130');
}

function vp3_phone_voice_ensure_schema_v130(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_voice_calls_v130 (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      provider VARCHAR(24) NOT NULL,
      provider_call_sid VARCHAR(40) NOT NULL,
      owner_user_id BIGINT UNSIGNED NOT NULL,
      phone_number_id BIGINT UNSIGNED NOT NULL,
      agent_id BIGINT UNSIGNED NOT NULL,
      caller_e164 VARCHAR(20) NOT NULL DEFAULT \'\',
      called_e164 VARCHAR(20) NOT NULL,
      state VARCHAR(24) NOT NULL DEFAULT \'voicemail_offered\',
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_phone_voice_provider_call (provider,provider_call_sid),
      KEY idx_phone_voice_owner_recent (owner_user_id,id),
      KEY idx_phone_voice_number (phone_number_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_voice_recordings_v130 (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      call_id BIGINT UNSIGNED NOT NULL,
      owner_user_id BIGINT UNSIGNED NOT NULL,
      provider VARCHAR(24) NOT NULL,
      provider_recording_sid VARCHAR(40) NOT NULL,
      recording_status VARCHAR(24) NOT NULL,
      duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY uq_phone_voice_recording (provider,provider_recording_sid),
      KEY idx_phone_voice_recording_call (call_id,id),
      KEY idx_phone_voice_recording_owner (owner_user_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

function vp3_phone_voice_callback_url_v130(): string
{
    return trim((string)setting('phone_voice_webhook_url_v130',''));
}

function vp3_phone_voice_validate_url_v130(string $url): string
{
    $url=trim($url);
    $parts=parse_url($url);
    if (!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])
        ||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])
        ||isset($parts['query'])||($parts['path']??'')!=='/api/phone-voice-inbound-v130.php') {
        throw new InvalidArgumentException('Use the public HTTPS Cloud URL ending /api/phone-voice-inbound-v130.php with no query or fragment.');
    }
    return $url;
}

function vp3_phone_voice_sibling_url_v130(string $callback,string $name): string
{
    vp3_phone_voice_validate_url_v130($callback);
    if (!in_array($name,['phone-voice-complete-v130.php','phone-voice-recording-v130.php','phone-voice-turn-v140.php',
        'phone-voice-stream-complete-v150.php'],true)) {
        throw new InvalidArgumentException('Invalid carrier callback path.');
    }
    return substr($callback,0,-strlen('phone-voice-inbound-v130.php')).$name;
}

function vp3_phone_voice_activate_v130(PDO $pdo,int $numberId): void
{
    $q=$pdo->prepare('SELECT * FROM phone_cloud_numbers_v100 WHERE id=? AND provider=\'twilio\' LIMIT 1');
    $q->execute([$numberId]);$number=$q->fetch(PDO::FETCH_ASSOC);
    if (!$number||empty($number['owner_user_id'])||empty($number['agent_id']))
        throw new RuntimeException('Assign the number to a member and active agent first.');
    $ownerId=(int)$number['owner_user_id'];$agentId=(int)$number['agent_id'];
    $plan=vp3_phone_package_v100($pdo,$ownerId);
    if (!$plan['voice']||!vp3_phone_agent_owned_v100($pdo,$ownerId,$agentId)) {
        throw new RuntimeException('This member needs an active agent and a package including voice calls.');
    }
    $url=vp3_phone_voice_validate_url_v130(vp3_phone_voice_callback_url_v130());
    $sid=(string)$number['provider_sid'];
    if (!preg_match('/^PN[a-f0-9]{32}$/iD',$sid)) throw new RuntimeException('Invalid carrier number identifier.');
    $accountSid=vp3_phone_twilio_credentials_v100()[0];
    // Only mark locally enabled after the non-billable carrier configuration succeeds.
    vp3_phone_twilio_http_v100('POST','/2010-04-01/Accounts/'.$accountSid.'/IncomingPhoneNumbers/'.$sid.'.json',[
        'VoiceUrl'=>$url,'VoiceMethod'=>'POST']);
    $pdo->prepare('UPDATE phone_cloud_numbers_v100 SET voice_enabled=1 WHERE id=? AND owner_user_id=?')
        ->execute([$numberId,$ownerId]);
}

function vp3_phone_voice_twiml_v130(string $agentName,string $callback,string $greetingUrl=''): string
{
    $name=trim(preg_replace('/[^\p{L}\p{N} ._-]/u','', $agentName)??'');
    $name=substr($name,0,60);
    $intro=$name!=='' ? 'You have reached the voicemail for '.$name.'. ' : 'You have reached this voicemail service. ';
    $play='';
    if($greetingUrl!==''){
        $base=substr(vp3_phone_voice_validate_url_v130($callback),0,-strlen('phone-voice-inbound-v130.php')).'phone-voicemail-greeting-v1.php?token=';
        if(!str_starts_with($greetingUrl,$base)||!preg_match('/^[a-f0-9]{64}$/D',substr($greetingUrl,strlen($base))))throw new InvalidArgumentException('Invalid voicemail greeting.');
        $play='<Play>'.htmlspecialchars($greetingUrl,ENT_XML1|ENT_QUOTES,'UTF-8').'</Play>';
    }
    $message=($play===''?$intro.'This is an automated answering service. ':'').'Your message will be recorded. Please leave a message after the tone.';
    $message=htmlspecialchars($message,ENT_XML1|ENT_QUOTES,'UTF-8');
    $action=htmlspecialchars(vp3_phone_voice_sibling_url_v130($callback,'phone-voice-complete-v130.php'),ENT_XML1|ENT_QUOTES,'UTF-8');
    $status=htmlspecialchars(vp3_phone_voice_sibling_url_v130($callback,'phone-voice-recording-v130.php'),ENT_XML1|ENT_QUOTES,'UTF-8');
    return '<?xml version="1.0" encoding="UTF-8"?><Response>'.$play.'<Say language="en-US">'.$message.'</Say>'
      .'<Record playBeep="true" maxLength="120" trim="do-not-trim" action="'.$action.'" method="POST" '
      .'recordingStatusCallback="'.$status.'" recordingStatusCallbackMethod="POST" recordingStatusCallbackEvent="completed" /></Response>';
}

function vp3_phone_voice_check_event_v130(array $form,string $signature,string $callback,
    string $token,string $accountSid): string
{
    if (!vp3_phone_sms_verify_twilio_v110($callback,$form,$signature,$token))
        throw new RuntimeException('Invalid provider signature.');
    $received=$form['AccountSid']??null;
    if (!is_string($received)||!hash_equals($accountSid,$received))
        throw new RuntimeException('Provider account mismatch.');
    $sid=$form['CallSid']??null;
    if (!is_string($sid)||!preg_match('/^CA[a-f0-9]{32}$/iD',$sid))
        throw new InvalidArgumentException('Unsupported call identifier.');
    return $sid;
}

/**
 * PH3E: revalidate a carrier-proven call against the *current* Cloud tenant.
 * The signed inbound event creates the immutable receipt; this function has no
 * network side effects and grants no browser/session or agent tool authority.
 * It is also the eligibility boundary a future live audio bridge must use.
 */
function vp3_phone_voice_current_route_v131(PDO $pdo,string $callSid,int $maxAgeSeconds=14400,
    array $allowedStates=['voicemail_offered']): array
{
    if (!preg_match('/^CA[a-f0-9]{32}$/iD',$callSid)||$maxAgeSeconds<1||$maxAgeSeconds>86400)
        return ['accepted'=>false,'reason'=>'invalid_call'];
    $q=$pdo->prepare('SELECT c.owner_user_id,c.phone_number_id,c.agent_id,c.caller_e164,c.called_e164,
        c.state,c.created_at,n.owner_user_id AS current_owner,n.agent_id AS current_agent,
        n.voice_enabled,n.phone_e164 AS current_did,n.provider AS current_provider
        FROM phone_voice_calls_v130 c
        LEFT JOIN phone_cloud_numbers_v100 n ON n.id=c.phone_number_id
        WHERE c.provider=\'twilio\' AND c.provider_call_sid=? LIMIT 1');
    $q->execute([$callSid]);$receipt=$q->fetch(PDO::FETCH_ASSOC);
    if (!$receipt) return ['accepted'=>false,'reason'=>'unknown_call'];
    $owner=(int)$receipt['owner_user_id'];$numberId=(int)$receipt['phone_number_id'];
    $agent=(int)$receipt['agent_id'];
    // A reallocation, agent switch, or voicemail completion invalidates any
    // future routing turn. Historical voicemail remains with the old owner.
    if ($owner<1||$numberId<1||$agent<1||(int)$receipt['current_owner']!==$owner
        ||(int)$receipt['current_agent']!==$agent||(int)$receipt['voice_enabled']!==1
        ||(string)$receipt['current_provider']!=='twilio'
        ||(string)$receipt['current_did']!==(string)$receipt['called_e164']
        ||!in_array((string)$receipt['state'],$allowedStates,true))
        return ['accepted'=>false,'reason'=>'assignment_changed'];
    // Database DATETIME receipts use UTC, independently of the PHP host's
    // configured timezone. Reject invalid calendar values rather than letting
    // strtotime normalize or interpret them as a new local call.
    $rawCreated=(string)$receipt['created_at'];
    $createdAt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$rawCreated,new DateTimeZone('UTC'));
    $created=$createdAt && $createdAt->format('Y-m-d H:i:s')===$rawCreated?$createdAt->getTimestamp():false;
    if ($created===false||$created>time()+60||time()-$created>$maxAgeSeconds)
        return ['accepted'=>false,'reason'=>'call_expired'];
    if (!vp3_phone_package_v100($pdo,$owner)['voice']
        ||!vp3_phone_agent_owned_v100($pdo,$owner,$agent))
        return ['accepted'=>false,'reason'=>'account_ineligible'];
    if (vp3_profile_browser_phone_find_sid_v1($pdo,$callSid)!==null) {
        if (time()-$created>600) return ['accepted'=>false,'reason'=>'call_expired'];
        require_once __DIR__.'/profile-browser-phone-v1.php';
        if (!vp3_profile_browser_phone_current_sid_v1($pdo,$callSid))
            return ['accepted'=>false,'reason'=>'profile_call_changed'];
    }
    return ['accepted'=>true,'owner_user_id'=>$owner,'phone_number_id'=>$numberId,
        'agent_id'=>$agent,'caller_e164'=>(string)$receipt['caller_e164'],
        'called_e164'=>(string)$receipt['called_e164'],
        // Neither the carrier caller ID nor this receipt authenticates a member.
        'authority'=>'unauthenticated_caller','execution'=>'disabled'];
}

function vp3_phone_voice_incoming_v130(PDO $pdo,array $form,string $signature,
    string $callback,string $token,string $accountSid): array
{
    $callSid=vp3_phone_voice_check_event_v130($form,$signature,$callback,$token,$accountSid);
    $to=$form['To']??null;$from=$form['From']??null;
    if (!is_string($to)||!is_string($from))
        throw new InvalidArgumentException('Unsupported call payload.');
    $to=vp3_phone_e164_v100($to);
    $caller='';
    try {$caller=vp3_phone_e164_v100($from);} catch(InvalidArgumentException) { /* private caller */ }
    if (isset($form['Direction']) && $form['Direction']!=='inbound')
        throw new InvalidArgumentException('Unsupported call direction.');
    $q=$pdo->prepare('SELECT id,owner_user_id,agent_id,voice_enabled FROM phone_cloud_numbers_v100
      WHERE provider=\'twilio\' AND phone_e164=? LIMIT 1');
    $q->execute([$to]);$number=$q->fetch(PDO::FETCH_ASSOC);
    if (!$number||!(int)$number['voice_enabled']||!(int)$number['owner_user_id']||!(int)$number['agent_id'])
        return ['accepted'=>false,'reason'=>'number_inactive'];
    $owner=(int)$number['owner_user_id'];$agent=(int)$number['agent_id'];
    if (!vp3_phone_package_v100($pdo,$owner)['voice']||!vp3_phone_agent_owned_v100($pdo,$owner,$agent))
        return ['accepted'=>false,'reason'=>'account_ineligible'];
    require_once __DIR__.'/phone-native-dialthrough-schema-v1.php';
    if(vp3_native_dialthrough_ready_v1($pdo)){
        require_once __DIR__.'/phone-native-dialthrough-v1.php';
        $native=vp3_native_dialthrough_inbound_v1($pdo,$number,$callSid,$caller,$to,time());
        if($native!==null)return $native;
    }
    $pdo->beginTransaction();
    try {
        $exists=$pdo->prepare('SELECT id,owner_user_id,phone_number_id,agent_id,caller_e164,called_e164,state
          FROM phone_voice_calls_v130 WHERE provider=\'twilio\' AND provider_call_sid=? LIMIT 1');
        $exists->execute([$callSid]);$row=$exists->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if ((int)$row['owner_user_id']!==$owner||(int)$row['phone_number_id']!==(int)$number['id']
                ||!in_array((string)$row['state'],['voicemail_offered','conversation_active','streaming_active'],true)
                ||(int)$row['agent_id']!==$agent
                ||(string)$row['called_e164']!==$to||(string)$row['caller_e164']!==$caller)
                throw new RuntimeException('Call receipt conflicts with number assignment.');
        } else {
            // Route freshness interprets DATETIME receipts as UTC, independently
            // of the database session's timezone and CURRENT_TIMESTAMP default.
            $pdo->prepare('INSERT INTO phone_voice_calls_v130
              (provider,provider_call_sid,owner_user_id,phone_number_id,agent_id,caller_e164,called_e164,created_at)
              VALUES (\'twilio\',?,?,?,?,?,?,?)')
              ->execute([$callSid,$owner,(int)$number['id'],$agent,$caller,$to,gmdate('Y-m-d H:i:s')]);
        }
        $pdo->commit();
    } catch(Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    return vp3_phone_voice_route_accepted_v130($pdo,$callSid,$callback);
}

/** Route an existing carrier-proven receipt without granting caller identity or tool authority. */
function vp3_phone_voice_route_accepted_v130(PDO $pdo,string $callSid,string $callback): array
{
    $route=vp3_phone_voice_current_route_v131($pdo,$callSid,14400,['voicemail_offered','conversation_active','streaming_active']);
    if (!$route['accepted']) return $route;
    $q=$pdo->prepare('SELECT id,state FROM phone_voice_calls_v130 WHERE provider=\'twilio\' AND provider_call_sid=? LIMIT 1');
    $q->execute([$callSid]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['accepted'=>false,'reason'=>'unknown_call'];
    $q=$pdo->prepare('SELECT display_name FROM user_agents WHERE id=? AND owner_user_id=? AND is_active=1 LIMIT 1');
    $q->execute([(int)$route['agent_id'],(int)$route['owner_user_id']]);$agentName=(string)($q->fetchColumn()?:'');
    $profileCall=vp3_profile_browser_phone_find_sid_v1($pdo,$callSid);
    // A signed server-stored voicemail intent skips owner ringing and Agent inference.
    if(($profileCall['requested_route']??'call')==='voicemail'){
        if(!vp3_phone_voicemail_ready_v1($pdo)||($row['state']??'')!=='voicemail_offered')return ['accepted'=>false,'reason'=>'voicemail_unavailable'];
        if(function_exists('vp3_phone_workspace_legacy_incoming_v1'))vp3_phone_workspace_legacy_incoming_v1($pdo,$route,$callSid,'direct_voicemail');
        vp3_profile_browser_phone_route_v1($pdo,$callSid,'voicemail');
        return ['accepted'=>true,'twiml'=>vp3_phone_voicemail_twiml_v1($pdo,$route,$callSid,$agentName,$callback)];
    }
    $browserReason='browser_unavailable';
    if(function_exists('vp3_phone_browser_incoming_v1')&&vp3_phone_workspace_schema_ready_v1($pdo)){
        $browserTwiml=null;
        try{$browserTwiml=vp3_phone_browser_incoming_v1($pdo,$route,$callSid,$browserReason);}
        catch(Throwable){error_log('Phone browser incoming projection is temporarily unavailable.');}
        if($browserTwiml!==null)return ['accepted'=>true,'twiml'=>$browserTwiml];
    }
    if(function_exists('vp3_phone_workspace_legacy_incoming_v1')){
        try{vp3_phone_workspace_legacy_incoming_v1($pdo,$route,$callSid,$browserReason);}
        catch(Throwable){error_log('Phone incoming Chat projection is temporarily unavailable.');}
    }
    // The existing HomeServer bridge requires a carrier-proven caller number.
    // Public SDK callers have no member or telephone-number identity to supply.
    if (!($profileCall!==null&&$route['caller_e164']==='')
        && function_exists('vp3_phone_stream_route_v150') && vp3_phone_stream_route_v150($pdo,$route)) {
        if ($row && (string)$row['state']==='streaming_active')
            return ['accepted'=>false,'reason'=>'call_already_streaming'];
        $start=$pdo->prepare("UPDATE phone_voice_calls_v130 SET state='streaming_active'
          WHERE provider='twilio' AND provider_call_sid=? AND state='voicemail_offered'");
        $start->execute([$callSid]);
        if ($start->rowCount()!==1) return ['accepted'=>false,'reason'=>'call_already_routed'];
        $stream=vp3_phone_stream_route_v150($pdo,$route);
        if ($profileCall!==null) vp3_profile_browser_phone_route_v1($pdo,$callSid,'agent');
        return ['accepted'=>true,'twiml'=>vp3_phone_stream_dial_v150($callSid,$route,
            (int)$stream['homeserver_agent_id'],$callback,time())];
    }
    if (($row['state']??'')==='streaming_active')
        return ['accepted'=>false,'reason'=>'streaming_mode_changed'];
    if (function_exists('vp3_phone_voice_live_config_v140')
        && vp3_phone_voice_live_config_v140($pdo,$route)) {
        $pdo->prepare('UPDATE phone_voice_calls_v130 SET state=\'conversation_active\'
          WHERE provider=\'twilio\' AND provider_call_sid=? AND state=\'voicemail_offered\'')
          ->execute([$callSid]);
        $step=1;
        $spoken='Hello. I am '.$agentName.', an AI phone assistant. How can I help?';
        if($profileCall!==null){
            require_once __DIR__.'/profile-browser-voice-v1.php';
            $spoken=vp3_profile_browser_voice_greeting_v1($pdo,$profileCall);
        }
        if ($row&&(string)$row['state']==='conversation_active') {
            // Twilio can retry the original inbound webhook. Resume at the
            // next saved step; never restart a live caller at step one.
            $prior=$pdo->prepare('SELECT step_number,response_text,state FROM phone_voice_turns_v140
              WHERE call_sid=? ORDER BY step_number DESC LIMIT 1');
            $prior->execute([$callSid]);$last=$prior->fetch(PDO::FETCH_ASSOC);
            if ($last) {
                if($profileCall!==null){
                    $map=vp3_profile_browser_voice_ready_v1($pdo)?vp3_profile_browser_voice_row_v1($pdo,$profileCall['public_id'],(int)$last['step_number']):null;
                    return $map?vp3_profile_browser_voice_replay_v1($pdo,$profileCall,$map,$callback):['accepted'=>false,'reason'=>'profile_voice_unavailable'];
                }
                if ((string)$last['state']!=='ready'||(int)$last['step_number']>=8)
                    return ['accepted'=>false,'reason'=>'call_processing'];
                $step=(int)$last['step_number']+1;
                $spoken=(string)$last['response_text'];
            }
        }
        if ($profileCall!==null) vp3_profile_browser_phone_route_v1($pdo,$callSid,'agent');
        return ['accepted'=>true,'twiml'=>vp3_phone_voice_gather_v140(
            $agentName,$callback,$spoken,$step)];
    }
    if ((string)($row['state']??'')==='conversation_active')
        return ['accepted'=>false,'reason'=>'conversation_mode_changed'];
    if ($profileCall!==null) vp3_profile_browser_phone_route_v1($pdo,$callSid,'voicemail');
    return ['accepted'=>true,'twiml'=>vp3_phone_voicemail_twiml_v1($pdo,$route,$callSid,$agentName,$callback)];
}

function vp3_phone_voice_recording_event_v130(PDO $pdo,array $form,string $signature,
    string $callback,string $token,string $accountSid): array
{
    $sid=vp3_phone_voice_check_event_v130($form,$signature,$callback,$token,$accountSid);
    // RecordingStatusCallback carries AccountSid/CallSid/RecordingSid/status,
    // not the original To/From Voice request fields. The immutable CallSid
    // receipt binds this provider event to its original member and number.
    $recordingSid=$form['RecordingSid']??null;
    $status=$form['RecordingStatus']??null;
    if (!is_string($recordingSid)||!preg_match('/^RE[a-f0-9]{32}$/iD',$recordingSid)
        ||!is_string($status)||!in_array($status,['completed','absent','failed','processing'],true)) {
        throw new InvalidArgumentException('Unsupported recording event.');
    }
    $duration=(string)($form['RecordingDuration']??'0');
    if (!preg_match('/^[0-9]{1,5}$/D',$duration)) throw new InvalidArgumentException('Invalid recording duration.');
    $seconds=min((int)$duration,3600);
    if(vp3_phone_voicemail_deleted_v1($pdo,$recordingSid))return ['accepted'=>true,'duplicate'=>true,'deleted'=>true];
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT id,owner_user_id,caller_e164,called_e164 FROM phone_voice_calls_v130
          WHERE provider=\'twilio\' AND provider_call_sid=? LIMIT 1');
        $q->execute([$sid]);$call=$q->fetch(PDO::FETCH_ASSOC);
        if (!$call) { $pdo->commit(); return ['accepted'=>false,'reason'=>'unknown_call']; }
        $q=$pdo->prepare('SELECT id,call_id,owner_user_id,recording_status FROM phone_voice_recordings_v130
          WHERE provider=\'twilio\' AND provider_recording_sid=? LIMIT 1');
        $q->execute([$recordingSid]);$existing=$q->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int)$existing['call_id']!==(int)$call['id']||(int)$existing['owner_user_id']!==(int)$call['owner_user_id'])
                throw new RuntimeException('Recording receipt conflicts with original call.');
            // Final states are monotonic: delayed callbacks cannot resurrect a recording.
            if (in_array((string)$existing['recording_status'],['completed','absent','failed','deleted'],true)) {
                $pdo->commit();return ['accepted'=>true,'duplicate'=>true];
            }
            $pdo->prepare('UPDATE phone_voice_recordings_v130 SET recording_status=?,duration_seconds=? WHERE id=?')
                ->execute([$status,$seconds,(int)$existing['id']]);
        } else {
            $pdo->prepare('INSERT INTO phone_voice_recordings_v130
              (call_id,owner_user_id,provider,provider_recording_sid,recording_status,duration_seconds)
              VALUES (?,?,\'twilio\',?,?,?)')
              ->execute([(int)$call['id'],(int)$call['owner_user_id'],$recordingSid,$status,$seconds]);
        }
        if ($status==='completed')
            $pdo->prepare('UPDATE phone_voice_calls_v130 SET state=\'voicemail_ready\' WHERE id=?')
                ->execute([(int)$call['id']]);
        elseif (in_array($status,['absent','failed'],true))
            $pdo->prepare('UPDATE phone_voice_calls_v130 SET state=\'completed\' WHERE id=? AND state<>\'voicemail_ready\'')
                ->execute([(int)$call['id']]);
        $pdo->commit();
        return ['accepted'=>true,'duplicate'=>false];
    } catch(Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function vp3_phone_voice_calls_v130(PDO $pdo,int $ownerId): array
{
    $q=$pdo->prepare('SELECT c.id,c.caller_e164,c.called_e164,c.created_at,c.state,
      a.display_name AS agent_name,r.id AS voicemail_id,r.duration_seconds
      FROM phone_voice_calls_v130 c
      LEFT JOIN user_agents a ON a.id=c.agent_id AND a.owner_user_id=c.owner_user_id
      LEFT JOIN phone_voice_recordings_v130 r ON r.call_id=c.id AND r.recording_status=\'completed\'
      WHERE c.owner_user_id=? ORDER BY c.id DESC LIMIT 100');
    $q->execute([$ownerId]);
    return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
}

