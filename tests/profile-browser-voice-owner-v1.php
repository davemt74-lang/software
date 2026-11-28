<?php
declare(strict_types=1);
require __DIR__.'/fixtures/profile-browser-phone-v1.php';
require_once dirname(__DIR__).'/includes/profile-browser-voice-owner-v1.php';

profile_phone_fixture_reset_v1();vp3_phone_recording_ensure_schema_v1($pdo);
$pdo->exec("INSERT INTO role_permissions VALUES('member','artist_listening.access')");
$pdo->exec('CREATE TABLE artist_transcript_sessions_v172(id INTEGER PRIMARY KEY,created_by_user_id INTEGER,metadata_json TEXT,discarded_at DATETIME NULL)');
$pdo->exec('CREATE TABLE artist_transcript_segments_v172(id INTEGER PRIMARY KEY,session_id INTEGER,segment_type VARCHAR(20),transcript_text TEXT)');
$ctx=pa3_context();$prepared=vp3_profile_browser_phone_prepare_v1($pdo,$ctx,profile_phone_fixture_input_v1('owner-artifacts'));
[$xml,$form]=profile_phone_fixture_voice_v1($prepared,'owner-artifacts');$call=vp3_profile_browser_phone_row_v1($pdo,$prepared['call']['id']);
$phone=$pdo->query('SELECT * FROM phone_voice_calls_v130 LIMIT 1')->fetch(PDO::FETCH_ASSOC);$recording='RE'.md5('artifact-job');$key=md5('private-recording');$hash=hash('sha256','private transcript source');$public=md5('artifact-public');
$pdo->prepare("INSERT INTO phone_voice_recordings_v130(call_id,owner_user_id,provider,provider_recording_sid,recording_status,duration_seconds) VALUES(?,1,'twilio',?,'completed',12)")->execute([(int)$phone['id'],$recording]);
$pdo->prepare("INSERT INTO phone_recording_jobs_v1(id,public_id,owner_user_id,agent_id,phone_number_id,origin_kind,call_id,call_public_id,provider_call_sid,provider_account_sid,provider_recording_sid,phone_e164,peer_e164,duration_seconds,state,stage,policy_json,session_id,recording_key,transcript_hash,conversation_id,created_epoch,updated_epoch) VALUES(1,?,1,8,61,'legacy',?,?,?,?,?,'+16025550101','',12,'ready','ready',?,900,?,?,14,?,?)")
    ->execute([$public,(int)$phone['id'],'legacy-'.$phone['id'],$call['provider_call_sid'],$call['provider_account_sid'],$recording,json_encode(['purpose'=>'voicemail','transcribe'=>true]),$key,$hash,time(),time()]);
$metadata=['source'=>'phone_call_v1','phone_recording_v1'=>['job_id'=>1,'call_kind'=>'legacy','call_id'=>'legacy-'.$phone['id'],'agent_id'=>8,'recording_key'=>$key],'recordings_v197'=>[['key'=>$key]]];
$pdo->prepare('INSERT INTO artist_transcript_sessions_v172 VALUES(900,1,?,NULL),(901,4,?,NULL)')->execute([json_encode($metadata),json_encode($metadata)]);
$pdo->exec("INSERT INTO artist_transcript_segments_v172 VALUES(1,900,'transcript','PRIVATE_PHONE_TRANSCRIPT_SENTINEL'),(2,901,'transcript','FOREIGN_TRANSCRIPT_SENTINEL')");
$report=['phone_v1'=>['kind'=>'voicemail','call_id'=>'legacy-'.$phone['id'],'voicemail_id'=>'job-1','report'=>['text'=>'PRIVATE_PHONE_REPORT_SENTINEL','source_hash'=>$hash,'review_state'=>'unreviewed']]];
$pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(14,1,'assistant','PRIVATE_PHONE_REPORT_SENTINEL',?)")->execute([json_encode($report)]);$reportId=(int)$pdo->lastInsertId();
$event='phone-recording-report:'.$public.':'.$hash;
$pdo->prepare('INSERT INTO phone_browser_deliveries_v1(owner_user_id,event_key,chat_message_id,conversation_id,chat_agent_id) VALUES(1,?,?,14,0)')->execute([$event,$reportId]);
$pdo->prepare('UPDATE phone_recording_jobs_v1 SET report_message_id=? WHERE id=1')->execute([$reportId]);
$read=static fn(array $owner=[],?array $source=null)=>vp3_profile_browser_voice_owner_artifacts_v1(db(),$owner?:pa3_owner(),[$source??$call]);
$rows=$read();$row=$rows[$call['public_id']][0];
pa3_check($row['id']==='job-1'&&$row['audio_url']==='/api/phone-recording-audio-v1.php?id=job-1'&&$row['transcript_url']==='/artist-listening.php?session=900'&&$row['report_url']===$row['transcript_url'],'owner projection reuses exact authorized Phone audio, transcript and saved report links');
pa3_check($row['report_message_id']===$reportId&&$row['conversation_id']===14&&$row['recording_refs']===[['session_id'=>900,'key'=>$key]],'saved Phone report and recording metadata match their original private owner Chat');
pa3_check(!str_contains(json_encode($rows),'PRIVATE_PHONE_TRANSCRIPT_SENTINEL')&&!str_contains(json_encode($rows),'PRIVATE_PHONE_REPORT_SENTINEL')&&$row['transcript']==='','owner timeline links artifacts without copying their private text into Profile history');
pa3_check($read(pa3_owner(4))===[]&&$read(['id'=>0])===[],'a foreign owner or unauthenticated caller cannot read Profile-linked Phone artifacts');
foreach(['owner_user_id'=>4,'conversation_id'=>999,'phone_agent_id'=>7,'phone_number_id'=>62,'provider_call_sid'=>'CA'.md5('wrong'),'provider_account_sid'=>'AC'.str_repeat('f',32)] as $field=>$value)
    pa3_check($read([],array_replace($call,[$field=>$value]))===[],'caller-supplied '.$field.' cannot substitute another artifact binding');

foreach(['provider_call_sid'=>'CA'.md5('wrong'),'provider_account_sid'=>'AC'.str_repeat('f',32),'agent_id'=>7,'phone_number_id'=>62,'call_id'=>999,'call_public_id'=>'legacy-999'] as $field=>$value){
    $original=$pdo->query('SELECT '.$field.' FROM phone_recording_jobs_v1 WHERE id=1')->fetchColumn();$pdo->prepare('UPDATE phone_recording_jobs_v1 SET '.$field.'=? WHERE id=1')->execute([$value]);
    pa3_check(($read()[$call['public_id']]??[])===[],'a saved recording with the wrong '.$field.' cannot attach to the Profile call');
    $pdo->prepare('UPDATE phone_recording_jobs_v1 SET '.$field.'=? WHERE id=1')->execute([$original]);
}

foreach(['discarded'=>'UPDATE artist_transcript_sessions_v172 SET discarded_at=CURRENT_TIMESTAMP WHERE id=900',
    'foreign owner'=>'UPDATE phone_recording_jobs_v1 SET session_id=901 WHERE id=1',
    'wrong same-owner source'=>"UPDATE artist_transcript_sessions_v172 SET metadata_json='{}' WHERE id=900",
    'revoked media permission'=>"DELETE FROM role_permissions WHERE permission_key='artist_listening.access'"] as $label=>$mutate){
    $pdo->exec($mutate);$row=$read()[$call['public_id']][0];
    pa3_check($row['audio_url']===''&&$row['transcript_url']===''&&$row['report_url']===''&&$row['recording_refs']===[]&&$row['transcript_session_id']===0&&$row['report_message_id']===0,$label.' removes retained artifact references without resurrecting provider audio');
    $pdo->exec('UPDATE artist_transcript_sessions_v172 SET discarded_at=NULL WHERE id=900');$pdo->prepare('UPDATE artist_transcript_sessions_v172 SET metadata_json=? WHERE id=900')->execute([json_encode($metadata)]);$pdo->exec('UPDATE phone_recording_jobs_v1 SET session_id=900 WHERE id=1');
    $pdo->exec("DELETE FROM role_permissions WHERE permission_key='artist_listening.access'");$pdo->exec("INSERT INTO role_permissions VALUES('member','artist_listening.access')");
}
$withoutAudio=$metadata;$withoutAudio['recordings_v197']=[];$pdo->prepare('UPDATE artist_transcript_sessions_v172 SET metadata_json=? WHERE id=900')->execute([json_encode($withoutAudio)]);$row=$read()[$call['public_id']][0];
pa3_check($row['audio_url']===''&&$row['recording_refs']===[]&&$row['transcript_url']!=='','removed retained audio stays absent while its independently retained transcript remains available');
$pdo->prepare('UPDATE artist_transcript_sessions_v172 SET metadata_json=? WHERE id=900')->execute([json_encode($metadata)]);
$pdo->prepare('UPDATE phone_browser_deliveries_v1 SET conversation_id=13 WHERE event_key=?')->execute([$event]);$row=$read()[$call['public_id']][0];
pa3_check($row['report_url']===''&&$row['report_message_id']===0&&$row['conversation_id']===0&&$row['transcript_url']!=='','foreign private Chat provenance cannot be advertised as this call report');
$pdo->prepare('UPDATE phone_browser_deliveries_v1 SET conversation_id=14 WHERE event_key=?')->execute([$event]);

$legacySid='RE'.md5('artifact-legacy');$pdo->prepare("INSERT INTO phone_voice_recordings_v130(call_id,owner_user_id,provider,provider_recording_sid,recording_status,duration_seconds) VALUES(?,1,'twilio',?,'completed',8)")->execute([(int)$phone['id'],$legacySid]);$legacyId=(int)$pdo->lastInsertId();
$rows=$read()[$call['public_id']];$legacy=array_values(array_filter($rows,static fn($r)=>str_starts_with($r['id'],'legacy-')))[0];
pa3_check(count($rows)===2&&$legacy['id']==='legacy-'.$legacyId&&$legacy['audio_url']==='/api/phone-recording-audio-v1.php?id=legacy-'.$legacyId&&$legacy['transcript_url']===''&&$legacy['report_url']==='','legacy voicemail uses its existing private audio endpoint without fabricated transcript or report links');
$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET provider_account_sid=? WHERE public_id=?')->execute(['AC'.str_repeat('f',32),$call['public_id']]);$badCall=vp3_profile_browser_phone_row_v1($pdo,$call['public_id']);
pa3_check(vp3_profile_browser_voice_owner_artifacts_v1($pdo,pa3_owner(),[$badCall])[$call['public_id']]===[],'legacy audio cannot cross an unverifiable carrier account namespace');
$pdo->prepare('UPDATE profile_browser_phone_calls_v1 SET provider_account_sid=? WHERE public_id=?')->execute([$call['provider_account_sid'],$call['public_id']]);
$pdo->prepare('INSERT INTO phone_voicemail_deletions_v1(provider_recording_sid,owner_user_id,provider_account_sid,legacy_id,deleted_epoch,updated_epoch) VALUES(?,1,?,?,?,?)')->execute([$legacySid,$call['provider_account_sid'],$legacyId,time(),time()]);
pa3_check(count($read()[$call['public_id']])===1,'deleted legacy voicemail cannot return through a Profile recording link');
$pdo->prepare('INSERT INTO phone_voicemail_deletions_v1(provider_recording_sid,owner_user_id,provider_account_sid,job_id,deleted_epoch,updated_epoch) VALUES(?,1,?,1,?,?)')->execute([$recording,$call['provider_account_sid'],time(),time()]);
pa3_check($read()[$call['public_id']]===[],'deleted pipeline recording cannot return through a Profile recording link');
$pdo->exec('DELETE FROM phone_voicemail_deletions_v1');$pdo->exec("DELETE FROM role_permissions WHERE permission_key='chat.access'");
pa3_check($read()===[],'current private Phone owner permission is required for every artifact read');
$pdo->exec("INSERT INTO role_permissions VALUES('member','chat.access')");
$before=[];foreach(['profile_agent_messages','phone_recording_jobs_v1','phone_voice_recordings_v130','phone_browser_deliveries_v1','artist_transcript_sessions_v172'] as $table)$before[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll();
$read();$after=[];foreach(array_keys($before) as $table)$after[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll();
pa3_check($before===$after&&$GLOBALS['pa3ModelCalls']===[]&&$GLOBALS['pa3HomeCalls']===[],'owner artifact reads create no rows, transcript copies, reports or paid provider work');
$public=json_encode(vp3_profile_browser_phone_result_v1($call));
pa3_check(!preg_match('/audio_url|transcript_url|report_url|recording_refs|provider_call_sid|PRIVATE_PHONE/',$public),'visitor-facing call projection never exports owner artifact links');
echo 'PROFILE_BROWSER_VOICE_OWNER_V1=PASS ('.$GLOBALS['checks']." checks)\n";
