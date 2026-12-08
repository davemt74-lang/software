<?php
declare(strict_types=1);

function vp3_phone_return_settings_install_v1(PDO $pdo,string $suffix): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_callback_reminder_receipts_v1(owner_user_id BIGINT NOT NULL,event_id BIGINT NOT NULL,anchor BIGINT NOT NULL,chat_message_id BIGINT NULL,PRIMARY KEY(owner_user_id,event_id))'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_callback_dismissals_v1(owner_user_id BIGINT NOT NULL,through_message_id BIGINT NOT NULL,PRIMARY KEY(owner_user_id,through_message_id))'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_return_schedules_v1(owner_user_id BIGINT NOT NULL,anchor BIGINT NOT NULL,event_id BIGINT NOT NULL,PRIMARY KEY(owner_user_id,anchor))'.$suffix);
    $pdo->exec('CREATE TABLE IF NOT EXISTS phone_caller_name_settings_v1(owner_user_id BIGINT PRIMARY KEY,enabled SMALLINT NOT NULL DEFAULT 0,revision BIGINT NOT NULL)'.$suffix);
    require_once __DIR__.'/schema-metadata.php';
    schema_metadata_ensure_index($pdo,'phone_browser_deliveries_v1','idx_phone_return_chat_v1',['owner_user_id','conversation_id','chat_agent_id','chat_message_id']);
}

/** Private Chat deliveries establish which calls a callback can settle. */
function vp3_phone_returns_v1(PDO $pdo,array $scope,array $numbers,array $visible=[],array &$cardStates=[],?int $briefThrough=null,?int $targetAnchor=null): array
{
    if(!$numbers||!$scope['conversation_id']||!vp3_phone_voicemail_owner_private_v1())return [];
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $browserKey=$sqlite?"'call:' || b.public_id":"CONCAT('call:',b.public_id)";
    $legacyKey=$sqlite?"'call:legacy-' || l.id":"CONCAT('call:legacy-',l.id)";
    $allowed=array_column($numbers,'agent_id','id');
    $marks=implode(',',array_fill(0,count($allowed),'?'));
    $owner=$scope['owner_user_id'];
    $args=[$owner,$scope['conversation_id'],$scope['agent_id'],$owner,...array_keys($allowed)];
    $native=table_exists('phone_voice_calls_v130');
    $voicemail=$native?" OR EXISTS(SELECT 1 FROM phone_voice_calls_v130 v WHERE v.id=b.voice_call_id AND v.owner_user_id=b.owner_user_id AND v.state='voicemail_ready')":'';
    $sources="SELECT d.chat_message_id AS mid,b.public_id,b.phone_number_id AS number_id,b.agent_id,b.peer_e164,
            CASE WHEN b.direction='outbound' THEN 1 ELSE 0 END AS returned
        FROM phone_browser_calls_v1 b JOIN deliveries d ON b.public_id=SUBSTR(d.event_key,6) AND d.event_key=$browserKey
        WHERE b.owner_user_id=? AND b.phone_number_id IN ($marks) AND b.transport_kind='browser'
        AND b.paired_profile_id IS NULL AND b.owner_phone_revision=0 AND
        ((b.direction='inbound' AND (b.state IN ('no-answer','no_answer','busy','failed','canceled','declined','missed')$voicemail))
        OR (b.direction='outbound' AND b.state='completed' AND b.provider_child_sid IS NOT NULL AND b.duration_seconds>0 AND b.ended_epoch>0))";
    // Older installations can have browser calling before native voice storage.
    if($native){
        $public=$sqlite?"'legacy-' || l.id":"CONCAT('legacy-',l.id)";
        $sources.=" UNION ALL SELECT d.chat_message_id,$public,l.phone_number_id,l.agent_id,l.caller_e164,0
            FROM phone_voice_calls_v130 l JOIN deliveries d ON l.id=CAST(SUBSTR(d.event_key,13) AS ".($sqlite?'INTEGER':'UNSIGNED').") AND d.event_key=$legacyKey
            WHERE l.owner_user_id=? AND l.phone_number_id IN ($marks) AND l.provider='twilio' AND l.state='voicemail_ready'";
        $args=[...$args,$scope['owner_user_id'],...array_keys($allowed)];
    }
    $dismissJoin='';
    $dismissal='0';
    if(table_exists('phone_callback_dismissals_v1')){
        $dismissJoin=' LEFT JOIN phone_callback_dismissals_v1 cleared ON cleared.owner_user_id=? AND cleared.through_message_id=receipts.mid';
        $args[]=$owner;
        $dismissal='COALESCE(cleared.through_message_id,0)';
    }
    $cardSql='';
    if($visible){
        $slots=implode(',',array_fill(0,count($visible),'?'));
        $cardSql=" UNION ALL SELECT public_id,number_id,agent_id,peer_e164,0,CASE WHEN mid<last_return THEN 0 WHEN mid<=last_dismissal THEN -1 ELSE mid END,0 FROM history WHERE returned=0 AND public_id IN ($slots)";
    }
    // Briefs freeze the incoming receipt boundary, but always include later return receipts.
    $cutoff='';
    $proofJoin='';
    if ($briefThrough!==null) {
        // A deleted Chat card cannot be the source link. Keep completed returns authoritative
        // even if their presentation was removed.
        $proofJoin=" AND EXISTS(SELECT 1 FROM chat_messages m WHERE m.id=history.mid AND m.role='assistant' AND m.conversation_id=?)";
        $args[]=$scope['conversation_id'];
    }
    if ($briefThrough>0) {
        $cutoff=' AND mid<=?';
        $args[]=$briefThrough;
    }
    $target='';
    if ($targetAnchor!==null){$target=$sqlite?' AND anchor=CAST(? AS INTEGER)':' AND anchor=?';$args[]=$targetAnchor;}
    if ($visible) $args=[...$args,...$visible];
    $limit=$briefThrough===null?' LIMIT 50':'';
    $q=$pdo->prepare("WITH deliveries AS (
        SELECT event_key,chat_message_id FROM phone_browser_deliveries_v1 WHERE owner_user_id=? AND conversation_id=? AND chat_agent_id=?
    ), receipts AS ($sources), history AS (
        SELECT receipts.*,MAX(CASE WHEN returned=1 THEN mid ELSE 0 END) OVER (PARTITION BY number_id,agent_id,peer_e164) AS last_return,
            MAX($dismissal) OVER (PARTITION BY number_id,agent_id,peer_e164) AS last_dismissal FROM receipts $dismissJoin
    ), outstanding AS (
        SELECT history.*,MIN(mid) OVER (PARTITION BY number_id,agent_id,peer_e164) AS anchor,COUNT(*) OVER (PARTITION BY number_id,agent_id,peer_e164) AS attempts,
            ROW_NUMBER() OVER (PARTITION BY number_id,agent_id,peer_e164 ORDER BY mid DESC) AS position_in_group
        FROM history WHERE returned=0 AND mid>last_return AND mid>last_dismissal $proofJoin $cutoff
    ), queue AS (SELECT public_id,number_id,agent_id,peer_e164,attempts,anchor,mid FROM outstanding WHERE position_in_group=1 $target ORDER BY mid DESC $limit)
    SELECT * FROM queue $cardSql ORDER BY mid DESC");
    $q->execute($args);$rows=[];$total=0;
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $line=(int)$r['number_id'];$peer=$r['peer_e164'];
        if((int)$allowed[$line] !== (int)$r['agent_id']||!preg_match('/^\+[1-9][0-9]{7,14}$/D',$peer))continue;
        if(!(int)$r['attempts']){$cardStates[$r['public_id']]=match((int)$r['anchor']){0=>'returned',-1=>'dismissed',default=>'outstanding'};continue;}
        ++$total;
        if ($briefThrough!==null && $total>3) continue;
        $rows[]=['public_id'=>$r['public_id'],'number_id'=>$line,'peer_e164'=>$peer,'attempts'=>(int)$r['attempts'],'anchor'=>(int)$r['anchor']];
        if ($briefThrough!==null) $rows[array_key_last($rows)]['latest_message_id']=(int)$r['mid'];
    }
    $q->closeCursor();
    if($rows&&vp3_phone_return_links_ready_v1($pdo)&&table_exists('user_calendar_events')){
        $anchors=array_column($rows,'anchor');$slots=implode(',',array_fill(0,count($anchors),'?'));
        $q=$pdo->prepare("SELECT r.anchor,e.id,e.start_at_utc,e.status FROM phone_return_schedules_v1 r JOIN user_calendar_events e ON e.owner_user_id=r.owner_user_id AND e.id=r.event_id WHERE r.owner_user_id=? AND r.anchor IN ($slots)");
        $q->execute([$owner,...$anchors]);$events=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'anchor');
        foreach($rows as &$row){
            $e=$events[$row['anchor']]??null;
            if($e&&$e['status']==='active'){
                $row['scheduled_event_id']=(int)$e['id'];$row['scheduled_at']=str_replace(' ','T',$e['start_at_utc']).'Z';
            }
        }unset($row);
    }
    return $briefThrough!==null ? ['count'=>$total,'groups'=>$rows] : $rows;
}

function vp3_phone_caller_names_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT owner_user_id,enabled,revision FROM phone_caller_name_settings_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}
function vp3_phone_caller_names_v1(PDO $pdo,int $owner): array
{
    if(!vp3_phone_caller_names_ready_v1($pdo))return ['available'=>false,'enabled'=>false,'revision'=>0];
    $q=$pdo->prepare('SELECT enabled,revision FROM phone_caller_name_settings_v1 WHERE owner_user_id=?');$q->execute([$owner]);$r=$q->fetch(PDO::FETCH_ASSOC);
    return ['available'=>true,'enabled'=>(bool)($r['enabled']??false),'revision'=>(int)($r['revision']??0)];
}
function vp3_phone_caller_names_save_v1(PDO $pdo,array $scope,array $input): array
{
    vp3_phone_voicemail_require_private_v1();
    if(!is_bool($input['enabled']??null)||!is_int($input['revision']??null))throw new InvalidArgumentException('Review the caller name setting.');
    return vp3_phone_workspace_atomic_v1($pdo,function()use($pdo,$scope,$input){
        $owner=$scope['owner_user_id'];
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.vp3_phone_workspace_lock_v1($pdo));$q->execute([$owner]);
        if(!$q->fetchColumn())vp3_phone_workspace_error_v1();
        $old=vp3_phone_caller_names_v1($pdo,$owner);
        if(!$old['available'])vp3_phone_workspace_error_v1('phone_upgrade_required',503,'Run Database Upgrade to save spoken caller names.');
        if($input['revision']!==$old['revision'])throw new RuntimeException('Caller name settings changed. Refresh Phone.',409);
        $sql=$old['revision']?'UPDATE phone_caller_name_settings_v1 SET enabled=?,revision=? WHERE owner_user_id=?':'INSERT INTO phone_caller_name_settings_v1(enabled,revision,owner_user_id) VALUES(?,?,?)';
        $pdo->prepare($sql)->execute([(int)$input['enabled'],$old['revision']+1,$owner]);
        return vp3_phone_caller_names_v1($pdo,$owner);
    });
}

function vp3_phone_return_links_ready_v1(PDO $pdo): bool
{
    try{$pdo->query('SELECT owner_user_id,anchor,event_id FROM phone_return_schedules_v1 WHERE 1=0');return true;}
    catch(PDOException){return false;}
}

/** Use a complete sentence from one saved segment so conditions and negation stay with the request. */
function vp3_phone_callback_quote_v1(PDO $pdo,int $session,bool $requestOnly): string
{
    $q=$pdo->prepare("SELECT transcript_text FROM artist_transcript_segments_v172 WHERE session_id=? AND segment_type='transcript' ORDER BY segment_index,id LIMIT 12");
    $q->execute([$session]);
    $segments=$q->fetchAll(PDO::FETCH_COLUMN);
    foreach($segments as $segment){
        $sentences=preg_split('/(?<=[.!?])\s+|\R+/u',trim((string)$segment),-1,PREG_SPLIT_NO_EMPTY);
        foreach($sentences?:[] as $sentence){
            if(mb_strlen($sentence)<=260 && preg_match('/\b(?:call me|call us|call back|return my call|give me a call|(?:can|could|would) you|please (?:call|send|confirm|bring|check|let|email|text|return))\b/iu',$sentence))
                return $sentence;
        }
    }
    return $requestOnly?'':mb_substr(trim(implode(' ',$segments)),0,260);
}

function vp3_phone_callback_preparation_v1(PDO $pdo,array $scope,array $input): array
{
    vp3_phone_voicemail_require_private_v1();
    $anchor=vp3_phone_workspace_id_v1($input['anchor']??null);
    $line=vp3_phone_workspace_number_v1($pdo,$scope,vp3_phone_workspace_id_v1($input['number_id']??null));
    $group=array_column(vp3_phone_returns_v1($pdo,$scope,[$line]),null,'anchor')[$anchor]??null;
    if(!$group)throw new RuntimeException('This call has left your return list.',409);
    $out=['quote'=>'','recorded_at'=>'','voicemail_id'=>'','followups'=>[],'report_url'=>''];
    if(!has_permission('artist_listening.access',$scope['user'])||!vp3_phone_recording_schema_ready_v1($pdo))return $out;
    require_once __DIR__.'/agent-operator-followups-v1.php';
    require_once __DIR__.'/agent-chat-boundary-v380.php';
    $callKey=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?"'call:' || j.call_public_id":"CONCAT('call:',j.call_public_id)";
    $q=$pdo->prepare("SELECT j.*,d.chat_message_id AS original_message_id FROM phone_recording_jobs_v1 j
        LEFT JOIN phone_browser_deliveries_v1 d ON d.owner_user_id=j.owner_user_id AND d.conversation_id=j.conversation_id
        AND d.chat_agent_id=? AND d.event_key=$callKey
        WHERE j.owner_user_id=? AND j.conversation_id=? AND j.agent_id=? AND j.phone_number_id=? AND j.peer_e164=?
        AND j.state='ready' AND j.error_code<>'recording_unavailable' ORDER BY j.created_epoch DESC,j.id DESC LIMIT 8");
    $q->execute([$scope['agent_id'],$scope['owner_user_id'],$scope['conversation_id'],$line['agent_id'],$line['id'],$group['peer_e164']]);
    $refs=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $job){
        if(vp3_phone_voicemail_deleted_v1($pdo,(string)$job['provider_recording_sid']))continue;
        try{$call=vp3_phone_recording_call_v1($pdo,$job);}catch(RuntimeException){continue;}
        if(($call['transport_kind']??'browser')!=='browser'||!empty($call['paired_profile_id'])||(int)($call['conversation_id']??0)!==$scope['conversation_id']
            ||($call['peer_e164']??$call['caller_e164']??'')!==$group['peer_e164'])continue;
        $latestVoicemail=!$out['recorded_at']&&(int)$job['original_message_id']>=$anchor&&vp3_phone_voicemail_job_v1($job);
        if($latestVoicemail){
            $out['voicemail_id']='job-'.(int)$job['id'];$out['recorded_at']=gmdate(DATE_ATOM,(int)$job['created_epoch']);
        }
        $ev=vp3_operator_recording_evidence_v1($pdo,$scope['user'],$scope['agent_id'],$job,$call);
        if(empty($ev['transcript_saved']))continue;
        if($ev['report_saved']){
            $refs[]='followup:'.$job['public_id'];
            if(!$out['report_url'])$out['report_url']=url('/artist-listening.php?session='.(int)$job['session_id']);
        }
        if($latestVoicemail){
            $out['quote']=vp3_phone_callback_quote_v1($pdo,(int)$job['session_id'],false);
        }
    }
    if($refs){
        require_once __DIR__.'/user-agent-system-v236.php';
        $agent=vp3_agent_chat_resolve_agent_v380($pdo,$scope['user'],$scope['agent_id']);
        $scope['principal']=vp3_agent_chat_principal_v380($scope['user'],$agent);
        $book=vp3_operator_followup_queue_v1($pdo,$scope,new DateTimeImmutable('now'),$refs);
        foreach($book['reports'] as $report)foreach($report['items'] as $item){
            $out['followups'][]=['text'=>$item['text'],'reviewed'=>$item['review_state']==='accepted'];
            if(count($out['followups'])>=5)break 2;
        }
    }
    return $out;
}


function vp3_phone_card_reports_v1(PDO $pdo,array $scope,array $calls,array $recordings): array
{
    if(!$scope['conversation_id']||!vp3_phone_voicemail_owner_private_v1()||!has_permission('artist_listening.access',$scope['user']))return [];
    $visible=array_fill_keys(array_column($calls,'public_id'),true);$messages=[];
    foreach($recordings as $row){
        if(($row['kind']??'')!=='call_recording'||empty($row['transcript'])||empty($row['report_message_id'])
            ||(int)$row['conversation_id']!==$scope['conversation_id']||!isset($visible[$row['call_id']]))continue;
        $messages[(int)$row['report_message_id']]=$row;
    }
    if(!$messages)return [];
    $slots=implode(',',array_fill(0,count($messages),'?'));
    $q=$pdo->prepare("SELECT m.id,m.context_json,d.event_key,j.public_id,j.transcript_hash FROM chat_messages m
        JOIN phone_browser_deliveries_v1 d ON d.chat_message_id=m.id AND d.conversation_id=m.conversation_id
        JOIN phone_recording_jobs_v1 j ON j.owner_user_id=d.owner_user_id AND j.conversation_id=d.conversation_id AND j.report_message_id=m.id
        WHERE d.owner_user_id=? AND d.conversation_id=? AND d.chat_agent_id=? AND m.role='assistant' AND j.state='ready' AND m.id IN ($slots) ORDER BY m.id DESC");
    $q->execute([$scope['owner_user_id'],$scope['conversation_id'],$scope['agent_id'],...array_keys($messages)]);
    $out=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        $record=$messages[$r['id']];$call=$record['call_id'];$ctx=json_decode((string)$r['context_json'],true)['phone_v1']??[];
        if(isset($out[$call])||$r['event_key']!=='phone-recording-report:'.$record['public_id']||$r['public_id']!==$record['public_id']
            ||($ctx['call_id']??null)!==$call||($ctx['voicemail_id']??null)!==$record['id']||$r['transcript_hash']===''
            ||($ctx['report']['source_hash']??null)!==$r['transcript_hash']||!is_string($ctx['report']['text']??null))continue;
        $out[$call]=mb_substr(explode("\n\nTranscript: ",$ctx['report']['text'],2)[0],0,2400);
    }
    return $out;
}
