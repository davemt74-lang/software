<?php
declare(strict_types=1);
require_once __DIR__.'/phone-voice-conversation-v140.php';

function vp3_operator_conversation_url_v1(int $step):string
{
    if($step<1||$step>8)throw new InvalidArgumentException('Invalid conversation step.');
    return vp3_phone_browser_callback_v1('operator_answer',['event'=>'turn'.$step]);
}
function vp3_operator_conversation_gather_v1(string $spoken,int $step):string
{
    return '<?xml version="1.0" encoding="UTF-8"?><Response><Gather input="speech" action="'.
        vp3_phone_browser_xml_v1(vp3_operator_conversation_url_v1($step)).
        '" method="POST" timeout="5" speechTimeout="auto" actionOnEmptyResult="true">'.
        vp3_phone_voice_say_v140($spoken).'</Gather><Hangup/></Response>';
}
function vp3_operator_conversation_context_v1(PDO $pdo,int $owner,string $sid,int $now,bool $lock=false):array
{
    $q=$pdo->prepare("SELECT o.* FROM phone_operator_occurrences_v1 o JOIN phone_operator_carrier_attempts_v1 a
        ON a.owner_user_id=o.owner_user_id AND a.event_id=o.event_id AND a.start_epoch=o.start_epoch
        WHERE a.owner_user_id=? AND a.provider_sid=? AND a.state='submitted' AND a.recording_state='started'
        AND a.recording_sid IS NOT NULL AND o.state='submitted'".
        ($lock?vp3_phone_workspace_lock_v1($pdo):''));
    $q->execute([$owner,$sid]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||!in_array($row['reason'],['answer_consented','conversation_active'],true))return [];
    try{$current=vp3_operator_current_request_v1($pdo,$row,$now,$sid);}
    catch(VP3PhoneWorkspaceException){return [];}
    if($current['reason']!=='eligible')return [];
    $context=['row'=>$row,'current'=>$current];
    // Replays and owner-decision polls must also respect revocation, even without new inference.
    if($row['reason']==='conversation_active'){
        $context['guidance']=vp3_call_guidance_live_v1($pdo,$context,$sid);
        if($context['guidance']===[])return [];
    }
    return $context;
}
/** A current connected-phone memory grant. The token fences changes while inference is in flight. */
function vp3_operator_conversation_memory_v1(PDO $pdo,array $context,int $now):array
{
    $current=$context['current'];$row=$context['row'];
    try{
        $q=$pdo->prepare("SELECT p.profile_id,p.revision,p.phone_revision,d.id device_id
            FROM crm_contacts c JOIN vp3_phone_devices_v1 d
              ON d.owner_user_id=c.owner_user_id AND d.id=c.connected_phone_id
            JOIN vp3_phone_communication_profiles_v1 p
              ON p.owner_user_id=d.owner_user_id AND p.device_id=d.id
            WHERE c.owner_user_id=? AND c.id=? AND c.status<>'archived'
              AND d.device_status='approved' AND d.expires_at>? AND p.phone_e164=?
              AND p.phone_revision>0 AND p.owner_calls=1 AND p.holder_calls=1 AND p.holder_memory=1");
        $q->execute([(int)$row['owner_user_id'],(int)$current['contact_id'],$now,(string)$current['fields']['To']]);
        $grant=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    }catch(PDOException){return [];}
    if(!$grant)return [];
    $proof=implode('|',[(int)$row['owner_user_id'],(int)$current['contact_id'],(int)$row['event_id'],
        $current['fields']['To'],$grant['device_id'],$grant['profile_id'],(int)$grant['revision'],(int)$grant['phone_revision']]);
    return ['token'=>hash('sha256',$proof),'event_id'=>(int)$row['event_id'],'start_epoch'=>(int)$row['start_epoch'],
        'contact_id'=>(int)$current['contact_id'],'conversation_id'=>(int)$current['conversation_id'],
        'chat_agent_id'=>(int)$current['chat_agent_id'],'agent_id'=>(int)$current['agent_id'],
        'destination_hash'=>hash('sha256',(string)$current['fields']['To'])];
}
/** At most four prior, consented turns from this exact recurring series. */
function vp3_operator_conversation_prior_v1(PDO $pdo,array $memory,int $owner,int $now):array
{
    if(!$memory)return [];
    $q=$pdo->prepare("SELECT t.speech_text,t.response_text FROM phone_operator_occurrences_v1 o
        JOIN phone_operator_carrier_attempts_v1 a
          ON a.owner_user_id=o.owner_user_id AND a.event_id=o.event_id AND a.start_epoch=o.start_epoch
        JOIN phone_voice_turns_v140 t ON t.call_sid=a.provider_sid AND t.owner_user_id=o.owner_user_id
        WHERE o.owner_user_id=? AND o.event_id=? AND o.contact_id=? AND o.conversation_id=? AND o.chat_agent_id=?
          AND t.agent_id=? AND a.destination_hash=? AND o.start_epoch<? AND o.start_epoch>=?
          AND o.state='ended' AND a.state='submitted' AND t.state='ready'
        ORDER BY o.start_epoch DESC,t.step_number DESC LIMIT 4");
    $q->execute([$owner,$memory['event_id'],$memory['contact_id'],$memory['conversation_id'],$memory['chat_agent_id'],
        $memory['agent_id'],$memory['destination_hash'],$memory['start_epoch'],$now-90*86400]);
    $rows=array_reverse($q->fetchAll(PDO::FETCH_ASSOC));$q->closeCursor();$history=[];
    foreach($rows as $item){
        $history[]=['role'=>'user','message'=>$item['speech_text']];
        $history[]=['role'=>'assistant','message'=>$item['response_text']];
    }
    return $history;
}
function vp3_operator_conversation_turn_v1(PDO $pdo,int $owner,string $sid,int $step,array $form,callable $clock,?callable $generator=null):string
{
    $hangup=vp3_phone_browser_hangup_v1();
    if(isset($form['SpeechResult'])&&!is_string($form['SpeechResult']))throw new InvalidArgumentException('Invalid carrier speech text.');
    $speech=trim((string)($form['SpeechResult']??''));
    if(mb_strlen($speech)>1200)$speech=mb_substr($speech,0,1200);
    $prepared=section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$sid,$step,$speech,$clock){
        $context=vp3_operator_conversation_context_v1($pdo,$owner,$sid,$clock(),true);if(!$context)return ['kind'=>'hangup'];
        $row=$context['row'];$key=[$owner,$row['event_id'],$row['start_epoch']];
        $hash=hash('sha256',$speech);$q=$pdo->prepare('SELECT * FROM phone_voice_turns_v140 WHERE call_sid=? ORDER BY step_number DESC LIMIT 1');
        $q->execute([$sid]);$latest=$q->fetch(PDO::FETCH_ASSOC);$last=$latest?(int)$latest['step_number']:0;
        if($step>$last+1||$step<$last)return ['kind'=>'hangup'];
        if($step===$last){
            if($latest['state']==='owner_wait'&&hash_equals((string)$latest['speech_hash'],$hash))return ['kind'=>'decision'];
            if(!hash_equals((string)$latest['speech_hash'],$hash)||$latest['state']!=='ready')return ['kind'=>'hangup'];
            return ['kind'=>'ready','reply'=>(string)$latest['response_text']];
        }
        if($latest&&$latest['state']!=='ready')return ['kind'=>'hangup'];
        if(isset($context['current']['owner_email_request_id'])
            &&vp3_operator_owner_email_withdraw_v1($pdo,$context,$speech,$clock()))
            return ['kind'=>'end','reason'=>'conversation_opted_out'];
        if(isset($context['current']['owner_github_request_id'])
            &&vp3_operator_owner_github_withdraw_v1($pdo,$context,$speech,$clock()))
            return ['kind'=>'end','reason'=>'conversation_opted_out'];
        if($speech===''||preg_match('/^\s*(?:goodbye|bye|hang up|end call|stop call)[.! ]*$/iu',$speech)){
            $reason=$speech===''?'conversation_silent':'conversation_completed';
            $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET reason=? WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='submitted'")->execute([$reason,...$key]);
            if(isset($context['current']['owner_email_request_id']))vp3_operator_owner_email_sync_v1($pdo,$key[0],(int)$key[1],(int)$key[2],$clock());
            if(isset($context['current']['owner_github_request_id']))vp3_operator_owner_github_sync_v1($pdo,$key[0],(int)$key[1],(int)$key[2],$clock());
            return ['kind'=>'end','reason'=>$reason];
        }
        $guidance=$step===1?vp3_call_guidance_live_v1($pdo,$context,$sid,true):($context['guidance']??null);
        if($guidance===[])return ['kind'=>'hangup'];
        $q=$pdo->prepare("INSERT INTO phone_voice_turns_v140(call_sid,step_number,owner_user_id,agent_id,speech_hash,speech_text,state) VALUES (?,?,?,?,?,?,'processing')");
        $q->execute([$sid,$step,$owner,$context['current']['agent_id'],$hash,$speech]);
        $pdo->prepare("UPDATE phone_operator_occurrences_v1 SET reason='conversation_active' WHERE owner_user_id=? AND event_id=? AND start_epoch=? AND state='submitted'")->execute($key);
        $ownerEmail=isset($context['current']['owner_email_request_id']);
        $ownerGitHub=isset($context['current']['owner_github_request_id']);
        $phrase=$guidance['pause_phrase']??'';
        $pause=$phrase!==''&&mb_stripos($speech,$phrase)!==false;
        if(!$ownerEmail&&!$ownerGitHub&&(int)$row['contact_id']>0&&($pause||vp3_operator_decision_required_v1($speech))){
            if($guidance)vp3_call_guidance_count_v1($pdo,$owner,$guidance,true);
            $pdo->prepare("UPDATE phone_voice_turns_v140 SET state='owner_wait' WHERE owner_user_id=? AND call_sid=? AND step_number=?")->execute([$owner,$sid,$step]);
            vp3_operator_decision_open_v1($pdo,$context,$sid,$step,$clock());
            return ['kind'=>'decision'];
        }
        if($ownerEmail)vp3_operator_owner_email_sync_v1($pdo,$key[0],(int)$key[1],(int)$key[2],$clock());
        if($ownerGitHub)vp3_operator_owner_github_sync_v1($pdo,$key[0],(int)$key[1],(int)$key[2],$clock());
        $memory=$ownerEmail||$ownerGitHub?[]:vp3_operator_conversation_memory_v1($pdo,$context,$clock());
        $history=vp3_operator_conversation_prior_v1($pdo,$memory,$owner,$clock());
        $prior=$pdo->prepare("SELECT speech_text,response_text FROM phone_voice_turns_v140 WHERE call_sid=? AND step_number<? AND state='ready' ORDER BY step_number DESC LIMIT 4");
        $prior->execute([$sid,$step]);
        foreach(array_reverse($prior->fetchAll(PDO::FETCH_ASSOC)) as $item){$history[]=['role'=>'user','message'=>$item['speech_text']];$history[]=['role'=>'assistant','message'=>$item['response_text']];}
        if($guidance)$context['current']['approved_approach']=$guidance['approach'];
        return ['kind'=>'generate','guidance'=>$guidance,'speech'=>$speech,'history'=>array_slice($history,-8),
            'question_fingerprint'=>(string)($context['current']['question_preparation']['fingerprint']??''),
            'memory_token'=>$memory&&$history?$memory['token']:'','current'=>$context['current']];
    });
    if($prepared['kind']==='decision')return vp3_operator_decision_pause_v1($step,true);
    if($prepared['kind']==='hangup')return $hangup;
    if($prepared['kind']==='end')return vp3_phone_voice_end_v140(match($prepared['reason']){
        'conversation_silent'=>'I did not hear a response. Goodbye.',
        'conversation_opted_out'=>'I will stop calling this number. Goodbye.',
        default=>'Thank you. Goodbye.',
    });
    $reply=$prepared['reply']??'';
    if($prepared['kind']==='generate'){
        try{
            if(isset($prepared['current']['owner_github_request_id']))
                $result=vp3_operator_owner_github_reply_v1($pdo,$prepared['current'],$sid,$step,$prepared['speech'],$clock());
            elseif(isset($prepared['current']['owner_email_request_id']))
                $result=vp3_operator_owner_email_reply_v1($pdo,$prepared['current'],$sid,$step,$prepared['speech'],$clock());
            else $result=$generator?$generator($prepared['speech'],$prepared['history'],$prepared['current']):
                vp3_phone_voice_ai_v140($pdo,$owner,$prepared['current']['agent_id'],$prepared['speech'],$prepared['history'],
                    "Gather information only. Never agree to terms, spend money, place orders or confirm bookings. Ask for owner review if needed.\n".$prepared['current']['objectives'],
                    $prepared['current']['approved_approach']??'');
        }
        catch(Throwable){$result=['ok'=>false];}
        $reply=mb_strimwidth(trim((string)($result['answer']??'')),0,650,'…');
        $hasReply=!empty($result['ok'])&&$reply!=='';
        $guidance=$prepared['guidance'];$memoryToken=$prepared['memory_token'];$questionFingerprint=$prepared['question_fingerprint'];
        $saved=section12_owner_transaction($pdo,$owner,static function()use($pdo,$owner,$sid,$step,$clock,$reply,$hasReply,$memoryToken,$questionFingerprint,$guidance){
            $context=vp3_operator_conversation_context_v1($pdo,$owner,$sid,$clock(),true);
            $authorized=(bool)$context&&($context['guidance']??null)===$guidance;
            if($authorized&&!hash_equals($questionFingerprint,(string)($context['current']['question_preparation']['fingerprint']??'')))$authorized=false;
            if($authorized&&$memoryToken!==''){
                $memory=vp3_operator_conversation_memory_v1($pdo,$context,$clock());
                $authorized=is_string($memory['token']??null)&&hash_equals($memoryToken,$memory['token']);
            }
            $state=$authorized?($hasReply?'ready':'failed'):'withheld';
            $q=$pdo->prepare("UPDATE phone_voice_turns_v140 SET response_text=?,state=? WHERE owner_user_id=? AND call_sid=? AND step_number=? AND state='processing'");
            $q->execute([$state==='ready'?$reply:null,$state,$owner,$sid,$step]);
            if(!$authorized||$q->rowCount()!==1)return false;
            if($hasReply&&$guidance)vp3_call_guidance_count_v1($pdo,$owner,$guidance,false);
            return true;
        });
        if(!$saved)return $hangup;
        if(!$hasReply)return vp3_phone_voice_end_v140('The assistant is unavailable. Goodbye.');
    }
    return $step===8?vp3_phone_voice_end_v140($reply.' Thank you. Goodbye.'):vp3_operator_conversation_gather_v1($reply,$step+1);
}
