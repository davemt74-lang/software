<?php
declare(strict_types=1);

require_once __DIR__.'/profile-browser-phone-schema-v1.php';
require_once __DIR__.'/phone-cloud-v100.php';
require_once __DIR__.'/phone-recording-pipeline-v1.php';

/** Owner-only references to existing Phone artifacts; never public chat history. */
function vp3_profile_browser_voice_owner_artifacts_v1(PDO $pdo,array $ownerUser,array $calls): array
{
    if(!vp3_profile_browser_phone_ready_v1($pdo)||!vp3_phone_recording_schema_ready_v1($pdo))return [];
    $owner=(int)($ownerUser['id']??0);if($owner<1)return [];
    try{$user=vp3_phone_recording_owner_v1($pdo,$owner);}catch(RuntimeException){return [];}
    $out=[];
    foreach(array_slice($calls,0,100) as $given){
        $id=$given['public_id']??null;if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id))continue;
        $q=$pdo->prepare('SELECT * FROM profile_browser_phone_calls_v1 WHERE public_id=? AND owner_user_id=?');$q->execute([$id,$owner]);$call=$q->fetch(PDO::FETCH_ASSOC);
        if(!$call||!is_string($call['provider_call_sid'])||$call['provider_call_sid']==='')continue;
        // Caller-supplied links, Phone IDs and transcript IDs grant no access.
        $same=true;
        foreach(['owner_user_id','conversation_id','phone_agent_id','phone_number_id'] as $key)if(isset($given[$key])&&(int)$given[$key]!==(int)$call[$key])$same=false;
        foreach(['provider_call_sid','provider_account_sid'] as $key)if(isset($given[$key])&&(!is_string($given[$key])||!hash_equals((string)$call[$key],$given[$key])))$same=false;
        if(!$same)continue;
        $out[$id]=[];
        $q=$pdo->prepare("SELECT * FROM phone_recording_jobs_v1 WHERE owner_user_id=? AND provider_call_sid=? AND provider_account_sid=? AND agent_id=? AND phone_number_id=? AND state<>'deleted' ORDER BY id DESC LIMIT 10");
        $q->execute([$owner,$call['provider_call_sid'],$call['provider_account_sid'],(int)$call['phone_agent_id'],(int)$call['phone_number_id']]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $job){
            try{$authority=vp3_phone_recording_authorize_v1($pdo,$job,false);}catch(RuntimeException){continue;}
            if(!hash_equals((string)$job['call_public_id'],(string)$authority['call']['public_id']))continue;
            $row=vp3_phone_recording_public_v1($job);$row['transcript']='';
            $row['report_url']='';$row['report_message_id']=0;$row['conversation_id']=0;
            if((int)$job['session_id']>0){
                $retained=false;$metadata=[];
                if(has_permission('artist_listening.access',$user)){
                    try{$s=$pdo->prepare('SELECT metadata_json FROM artist_transcript_sessions_v172 WHERE id=? AND created_by_user_id=? AND discarded_at IS NULL');$s->execute([(int)$job['session_id'],$owner]);$metadata=vp3_phone_recording_decode_v1($s->fetchColumn());
                        $source=$metadata['phone_recording_v1']??[];
                        $retained=($metadata['source']??null)==='phone_call_v1'&&(int)($source['job_id']??0)===(int)$job['id']
                            &&($source['call_kind']??null)===$job['origin_kind']&&($source['call_id']??null)===$job['call_public_id']&&(int)($source['agent_id']??0)===(int)$job['agent_id'];
                    }catch(PDOException){}
                }
                if(!$retained){$row['transcript_url']='';$row['report_url']='';$row['audio_url']='';$row['recording_refs']=[];$row['transcript_session_id']=0;$row['report_message_id']=0;}
                else{
                    $audio=false;foreach($metadata['recordings_v197']??[] as $recording)if(($recording['key']??null)===$job['recording_key']&&$job['recording_key']!=='')$audio=true;
                    if(!$audio){$row['audio_url']='';$row['recording_refs']=[];}
                    $transcript=false;
                    try{$t=$pdo->prepare("SELECT 1 FROM artist_transcript_segments_v172 WHERE session_id=? AND segment_type='transcript' AND transcript_text IS NOT NULL AND transcript_text<>'' LIMIT 1");$t->execute([(int)$job['session_id']]);$transcript=(bool)$t->fetchColumn();}catch(PDOException){}
                    if(!$transcript)$row['transcript_url']='';
                    if($job['state']==='ready'&&(int)$job['report_message_id']>0&&$transcript){
                        try{
                            $event='phone-recording-report:'.$job['public_id'];
                            $r=$pdo->prepare("SELECT m.context_json FROM phone_browser_deliveries_v1 d INNER JOIN chat_messages m ON m.id=d.chat_message_id AND m.conversation_id=d.conversation_id AND m.role='assistant' INNER JOIN chat_conversations c ON c.id=d.conversation_id AND c.user_id=d.owner_user_id AND COALESCE(c.user_agent_id,0)=d.chat_agent_id WHERE d.owner_user_id=? AND d.event_key IN (?,?) AND d.chat_message_id=? AND d.conversation_id=?");
                            $r->execute([$owner,$event,$event.':'.$job['transcript_hash'],(int)$job['report_message_id'],(int)$job['conversation_id']]);$report=vp3_phone_recording_decode_v1($r->fetchColumn())['phone_v1']??[];
                            if(($report['kind']??null)==='voicemail'&&($report['call_id']??null)===$job['call_public_id']&&($report['voicemail_id']??null)==='job-'.(int)$job['id']
                                &&is_array($report['report']??null)&&($report['report']['source_hash']??null)===$job['transcript_hash']){
                                $row['report_url']=url('/artist-listening.php?session='.(int)$job['session_id']);$row['report_message_id']=(int)$job['report_message_id'];$row['conversation_id']=(int)$job['conversation_id'];
                            }
                        }catch(PDOException){}
                    }
                }
            }
            $out[$id][]=$row;
        }
        // A retained voicemail may predate automatic post-call processing.
        // Legacy Phone rows have no AccountSid column. Only the currently
        // configured account can corroborate that historical SID namespace.
        if(!hash_equals((string)$call['provider_account_sid'],(string)vp3_phone_twilio_state_v100()['account_sid']))continue;
        $q=$pdo->prepare("SELECT r.id FROM phone_voice_recordings_v130 r INNER JOIN phone_voice_calls_v130 c ON c.id=r.call_id AND c.owner_user_id=r.owner_user_id WHERE r.owner_user_id=? AND c.provider_call_sid=? AND c.agent_id=? AND c.phone_number_id=? AND r.provider='twilio' AND r.recording_status='completed' AND NOT EXISTS(SELECT 1 FROM phone_recording_jobs_v1 j WHERE j.provider_recording_sid=r.provider_recording_sid) ORDER BY r.id DESC LIMIT 10");
        $q->execute([$owner,$call['provider_call_sid'],(int)$call['phone_agent_id'],(int)$call['phone_number_id']]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $recordingId){
            try{$recording=vp3_phone_recording_legacy_row_v1($pdo,$user,(int)$recordingId,(int)$call['phone_agent_id']);$out[$id][]=vp3_phone_recording_legacy_public_v1($recording);}catch(RuntimeException){}
        }
    }
    return $out;
}
