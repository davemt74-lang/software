<?php
declare(strict_types=1);

/** Source-bound Operator signals reuse Phone deliveries, private Chat turns and the voice queue. */
require_once __DIR__.'/phone-recording-pipeline-v1.php';

function vp3_operator_phone_signal_source_v1(PDO $pdo,array $scope,array $phone,string $kind): array
{
    vp3_phone_voicemail_require_private_v1();
    if($kind==='voicemail'){
        $opaque=$phone['voicemail_id']??'';if(!is_string($opaque))throw new RuntimeException('Voicemail unavailable.',404);
        $message=vp3_phone_voicemail_message_v1($pdo,$scope,$opaque);
        if(vp3_phone_voicemail_deleted_v1($pdo,$message['sid'])||($message['job']['state']??'')==='deleted'||($message['job']['error_code']??'')==='recording_unavailable')throw new RuntimeException('Voicemail unavailable.',404);
        $call=$message['call'];$job=$message['job'];
        if((string)$call['public_id']!==($phone['call_id']??null))throw new RuntimeException('Voicemail changed.',409);
        $transcript='';
        if($job&&(int)$job['session_id']>0){
            $q=$pdo->prepare('SELECT id FROM artist_transcript_sessions_v172 WHERE id=? AND created_by_user_id=? AND discarded_at IS NULL');$q->execute([(int)$job['session_id'],$scope['owner_user_id']]);
            if(!$q->fetchColumn())throw new RuntimeException('The saved voicemail source was removed.',404);
        }
        if($job&&(int)$job['session_id']>0&&has_permission('artist_listening.access',$scope['user'])){
            $q=$pdo->prepare("SELECT s.transcript_text FROM artist_transcript_segments_v172 s JOIN artist_transcript_sessions_v172 t ON t.id=s.session_id
                WHERE t.id=? AND t.created_by_user_id=? AND t.discarded_at IS NULL AND s.segment_type='transcript' ORDER BY s.segment_index,s.id LIMIT 50");
            $q->execute([(int)$job['session_id'],$scope['owner_user_id']]);$transcript=mb_substr(implode("\n",array_column($q->fetchAll(PDO::FETCH_ASSOC),'transcript_text')),0,8000);
        }
        return ['call'=>$call,'message'=>$message,'transcript'=>$transcript,'playable'=>$job?($job['state']==='ready'):true,'audio_url'=>url('/api/phone-recording-audio-v1.php?id='.$opaque)];
    }
    $id=$phone['call_id']??'';
    if(is_string($id)&&preg_match('/\Alegacy-([1-9][0-9]{0,14})\z/D',$id,$m)){
        $q=$pdo->prepare('SELECT * FROM phone_voice_calls_v130 WHERE id=? AND owner_user_id=?');$q->execute([(int)$m[1],$scope['owner_user_id']]);$call=$q->fetch(PDO::FETCH_ASSOC);
    }elseif(is_string($id)&&preg_match('/\A[a-f0-9]{32}\z/D',$id)){
        $q=$pdo->prepare("SELECT * FROM phone_browser_calls_v1 WHERE public_id=? AND owner_user_id=? AND direction='inbound'");$q->execute([$id,$scope['owner_user_id']]);$call=$q->fetch(PDO::FETCH_ASSOC);
    }else $call=null;
    if(!$call||($scope['agent_id']>0&&(int)$call['agent_id']!==$scope['agent_id']))throw new RuntimeException('Incoming call unavailable.',404);
    return ['call'=>$call];
}

function vp3_operator_phone_signal_rows_v1(PDO $pdo,array $scope,int $limit=5): array
{
    if($scope['conversation_id']<1||!vp3_phone_voicemail_owner_private_v1())return [];
    $q=$pdo->prepare("SELECT d.event_key,d.chat_message_id,m.context_json,m.created_at
        FROM phone_browser_deliveries_v1 d JOIN chat_messages m ON m.id=d.chat_message_id AND m.conversation_id=d.conversation_id AND m.role='assistant'
        JOIN chat_conversations c ON c.id=d.conversation_id AND c.user_id=d.owner_user_id AND COALESCE(c.user_agent_id,0)=d.chat_agent_id
        WHERE d.owner_user_id=? AND d.chat_agent_id=? AND d.conversation_id=? ORDER BY d.chat_message_id DESC LIMIT 60");
    $q->execute([$scope['owner_user_id'],$scope['agent_id'],$scope['conversation_id']]);$out=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $context=vp3_phone_recording_decode_v1($row['context_json']);$phone=$context['phone_v1']??[];$signal=$phone['operator_signal']??[];
        if(($signal['version']??null)!==1||($signal['specialist']??null)!=='operator'||($signal['priority']??null)!=='high'||!in_array($signal['kind']??null,['incoming','voicemail'],true))continue;
        try{$source=vp3_operator_phone_signal_source_v1($pdo,$scope,$phone,$signal['kind']);}catch(RuntimeException){continue;}
        $out[]=$row+['context'=>$context,'phone'=>$phone,'signal'=>$signal,'source'=>$source];
        if(count($out)>=max(1,min(20,$limit)))break;
    }return $out;
}

function vp3_operator_phone_signal_summary_v1(PDO $pdo,array $scope): array
{
    $out=[];foreach(vp3_operator_phone_signal_rows_v1($pdo,$scope) as $row){
        $out[]=['message_id'=>(int)$row['chat_message_id'],'kind'=>$row['signal']['kind'],'priority'=>'high',
            'title'=>$row['signal']['kind']==='voicemail'?'Voicemail received':'Incoming call received','created_at'=>$row['created_at'],
            'announced'=>(int)($row['signal']['announced_epoch']??0)>0,'announcement_state'=>$row['signal']['voice_state']??'pending','conversation_id'=>$scope['conversation_id']];
    }return $out;
}

function vp3_operator_phone_signal_due_v1(array $row,int $now):bool
{
    $signal=$row['signal'];
    if((int)($signal['announced_epoch']??0)>0||(int)($signal['lease_until']??0)>$now
        ||($signal['voice_state']??'')==='unknown')return false;
    // Expired claims still need their terminal, unconfirmed receipt recorded.
    return isset($signal['claim'])||$signal['kind']!=='voicemail'
        ||$row['source']['transcript']!==''||$row['source']['playable'];
}

/** Only completed playback consumes a signal; a short owner-locked lease fences competing tabs. */
function vp3_operator_phone_signal_action_v1(PDO $pdo,array $scope,array $input): array
{
    vp3_phone_voicemail_require_private_v1();
    if(array_diff(array_keys($input),['action','agent_id','conversation_id','csrf_token','message_id','claim','spoken']))throw new InvalidArgumentException('Choose a current Operator signal.');
    // Most background checks have no work. Never lock the owner for those.
    // This non-locking read cannot authorize a claim. Revalidate under lock.
    if($input['action']==='operator_signal_claim'){
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('signal_scan');
        $due=false;
        foreach(vp3_operator_phone_signal_rows_v1($pdo,$scope,20) as $row){
            if(vp3_operator_phone_signal_due_v1($row,time())){$due=true;break;}
        }
        if(!$due)return ['signal'=>null];
    }
    return vp3_phone_workspace_atomic_v1($pdo,function()use($pdo,$scope,$input){
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('owner_lock');
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1'.vp3_phone_workspace_lock_v1($pdo));$q->execute([$scope['owner_user_id']]);if(!$q->fetchColumn())vp3_phone_workspace_error_v1();
        if(class_exists('Vp3CloudProcessV1',false))Vp3CloudProcessV1::stage('owner_locked');
        $scope=vp3_phone_workspace_scope_v1($pdo,$scope['user'],['agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id']]);
        foreach(array_reverse(vp3_operator_phone_signal_rows_v1($pdo,$scope,20)) as $row){
            $mid=(int)$row['chat_message_id'];$signal=$row['signal'];$now=time();
            if($input['action']==='operator_signal_ack'){
                if(($input['message_id']??null)!==$mid)continue;
                if(!is_string($input['claim']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$input['claim'])||!hash_equals((string)($signal['claim']??''),$input['claim'])||!is_bool($input['spoken']??null))throw new RuntimeException('Operator announcement changed.',409);
                if($input['spoken'])$signal['announced_epoch']=$now;
                $signal['voice_state']=$input['spoken']?'spoken':'deferred';
                unset($signal['claim'],$signal['lease_until']);
            }else{
                if(!vp3_operator_phone_signal_due_v1($row,$now))continue;
                if(isset($signal['claim'])){
                    $signal['voice_state']='unknown';$context=$row['context'];$context['phone_v1']['operator_signal']=$signal;
                    $pdo->prepare("UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=? AND role='assistant'")->execute([json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$mid,$scope['conversation_id']]);
                    continue; // An absent playback receipt is not permission to speak it twice.
                }
                $signal['claim']=bin2hex(random_bytes(16));$signal['lease_until']=$now+90;$signal['voice_state']='claimed';
            }
            $context=$row['context'];$context['phone_v1']['operator_signal']=$signal;
            $pdo->prepare("UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=? AND role='assistant'")->execute([json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$mid,$scope['conversation_id']]);
            if($input['action']==='operator_signal_ack')return ['acknowledged'=>true];
            $call=$row['source']['call'];$ringing=in_array($call['state']??'',['prepared','dialing','ringing','voicemail_offered'],true);
            $q=$pdo->prepare('SELECT context_json FROM chat_messages WHERE conversation_id=? ORDER BY id DESC LIMIT 1');$q->execute([$scope['conversation_id']]);$latest=vp3_phone_recording_decode_v1($q->fetchColumn())['phone_v1']??[];
            $sameOffer=($latest['voicemail_id']??null)===($row['phone']['voicemail_id']??null)&&(($latest['voicemail_offer']??false)===true||($latest['operator_signal']['kind']??null)==='voicemail');
            $speech=$signal['kind']==='incoming'?'Operator: '.($ringing?'You have an incoming phone call.':'You received a phone call.').' The call card is in Chat.':
                'Operator: You have a new voicemail. '.($sameOffer?($row['source']['transcript']!==''?'Would you like me to read it?':'Would you like to hear the recording?').' Reply YES in Chat.':'Open its voicemail card in Chat to listen.');
            if($signal['kind']==='incoming'&&empty($call['paired_profile_id'])&&vp3_phone_caller_names_v1($pdo,$scope['owner_user_id'])['enabled']){
                $peer=$call['peer_e164']??$call['caller_e164']??'';
                $contacts=vp3_phone_caller_contacts_lookup_v1($pdo,$scope['owner_user_id'],[$peer]);
                $name=trim((string)($contacts[$peer]['name']??''));
                if($name!==''&&mb_strlen($name)<=80&&preg_match("/^[\p{L}\p{M} .’'-]+$/uD",$name)){
                    $speech='Operator: '.($ringing?'Incoming call from ':'You received a call from ').$name.'. The call card is in Chat.';
                }
            }
            return ['signal'=>['message_id'=>$mid,'claim'=>$signal['claim'],'priority'=>'high','specialist'=>'operator','kind'=>$signal['kind'],
                'owner_user_id'=>$scope['owner_user_id'],'agent_id'=>$scope['agent_id'],'conversation_id'=>$scope['conversation_id'],'speech'=>$speech]];
        }
        return $input['action']==='operator_signal_ack'?['acknowledged'=>false]:['signal'=>null];
    });
}

/** YES attaches only to the immediately preceding source-backed voicemail, never to a guessed latest mailbox. */
function vp3_operator_phone_reply_plan_v1(PDO $pdo,array $user,array $principal,array $input): ?array
{
    if(!is_string($input['message']??null))return null;
    $query=trim($input['message']);$cid=(int)($input['conversation_id']??0);$aid=(int)($principal['agent_id']??0);
    if($cid<1||!preg_match('/\A(?:yes|yes[,. ]+(?:please|read it|play it)|read (?:it|the voicemail)|play (?:it|the voicemail))[.!?]*\z/iu',$query)
        ||isset($input['initiative_reply'])||!vp3_phone_workspace_schema_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT m.id,m.role,m.context_json FROM chat_messages m JOIN chat_conversations c ON c.id=m.conversation_id AND c.user_id=? AND COALESCE(c.user_agent_id,0)=? WHERE m.conversation_id=? ORDER BY m.id DESC LIMIT 1');
    // SQLite gives COALESCE no column affinity; keep native IDs integer-bound on both drivers.
    $q->bindValue(1,(int)$user['id'],PDO::PARAM_INT);$q->bindValue(2,$aid,PDO::PARAM_INT);$q->bindValue(3,$cid,PDO::PARAM_INT);$q->execute();$last=$q->fetch(PDO::FETCH_ASSOC);
    if(!$last||$last['role']!=='assistant')return null;
    $phone=vp3_phone_recording_decode_v1($last['context_json'])['phone_v1']??[];
    if((($phone['operator_signal']['version']??null)!==1||($phone['operator_signal']['kind']??null)!=='voicemail')&&($phone['voicemail_offer']??false)!==true)return null;
    $scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid,'conversation_id'=>$cid]);vp3_phone_voicemail_require_private_v1();
    $source=vp3_operator_phone_signal_source_v1($pdo,$scope,$phone,'voicemail');
    if(!$source['playable']&&$source['transcript']==='')return null;
    return ['action'=>'operator_read_voicemail','source_message_id'=>(int)$last['id']];
}

function vp3_operator_phone_read_turn_v1(PDO $pdo,array $user,int $aid,int $cid,array $plan): array
{
    $scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid,'conversation_id'=>$cid]);vp3_phone_voicemail_require_private_v1();
    $q=$pdo->prepare("SELECT m.context_json FROM phone_browser_deliveries_v1 d JOIN chat_messages m ON m.id=d.chat_message_id AND m.conversation_id=d.conversation_id AND m.role='assistant'
        WHERE d.owner_user_id=? AND d.chat_agent_id=? AND d.conversation_id=? AND d.chat_message_id=?");$q->execute([$scope['owner_user_id'],$aid,$cid,$plan['source_message_id']]);
    $phone=vp3_phone_recording_decode_v1($q->fetchColumn())['phone_v1']??[];
    if(($phone['operator_signal']['kind']??null)!=='voicemail'&&($phone['voicemail_offer']??false)!==true)throw new RuntimeException('The voicemail offer changed.',409);
    $q=$pdo->prepare('SELECT id FROM chat_messages WHERE conversation_id=? ORDER BY id DESC LIMIT 1');$q->execute([$cid]);
    if((int)$q->fetchColumn()!==(int)$plan['source_message_id'])throw new RuntimeException('A newer message changed the voicemail reply. Open its card again.',409);
    $source=vp3_operator_phone_signal_source_v1($pdo,$scope,$phone,'voicemail');
    if(!$source['playable']&&$source['transcript']==='')throw new RuntimeException('Voicemail playback is unavailable.',409);
    return ['The requested voicemail readout is available.','voicemail','operator_voicemail'=>[
        'voicemail_id'=>$phone['voicemail_id'],'call_id'=>$phone['call_id'],'source_message_id'=>$plan['source_message_id'],'recording_sid'=>$source['message']['sid']]];
}

/** The standard native Phone Chat turn supplies user-message persistence and idempotency. */
function vp3_operator_phone_read_bind_v1(PDO $pdo,array $saved,array $readout,string $requestHash): void
{
    $context=['source'=>'private_phone_tracking','phone_v1'=>['kind'=>'voicemail','voicemail_id'=>$readout['voicemail_id'],'call_id'=>$readout['call_id'],
        'operator_readout'=>['version'=>1,'source_message_id'=>$readout['source_message_id']]],'skip_brain_archive'=>true];
    $pdo->prepare("UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=? AND role='assistant'")->execute([
        json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),(int)$saved['assistant_message_id'],(int)$saved['conversation_id']]);
    $pdo->prepare('INSERT INTO phone_browser_deliveries_v1(owner_user_id,event_key,chat_message_id,conversation_id,chat_agent_id) VALUES(?,?,?,?,?)')->execute([
        (int)$saved['owner_user_id'],'voicemail-read:'.$readout['recording_sid'].':'.substr($requestHash,0,48),
        (int)$saved['assistant_message_id'],(int)$saved['conversation_id'],(int)$saved['agent_id']]);
}

function vp3_operator_phone_read_result_v1(PDO $pdo,array $saved,string $mode): array
{
    $owner=(int)$saved['owner_user_id'];$aid=(int)$saved['agent_id'];$cid=(int)$saved['conversation_id'];$mid=(int)$saved['assistant_message_id'];
    $user=vp3_phone_recording_owner_v1($pdo,$owner);$scope=vp3_phone_workspace_scope_v1($pdo,$user,['agent_id'=>$aid,'conversation_id'=>$cid]);vp3_phone_voicemail_require_private_v1();
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant'");$q->execute([$mid,$cid]);
    $phone=vp3_phone_recording_decode_v1($q->fetchColumn())['phone_v1']??[];
    if(($phone['operator_readout']['version']??null)!==1)throw new RuntimeException('The voicemail reply changed.',409);
    $source=vp3_operator_phone_signal_source_v1($pdo,$scope,$phone,'voicemail');
    $answer=$source['transcript']!==''?"Here is the voicemail transcript:\n\n".$source['transcript']:($source['playable']?'There is no saved transcript yet. The original voicemail recording is available to play.':'Your voicemail is still being prepared. Its card will update when the recording is ready.');
    return ['ok'=>true,'conversation_id'=>$cid,'agent_id'=>$aid,'user_message_id'=>(int)$saved['user_message_id'],'assistant_message_id'=>$mid,'answer'=>$answer,
        'phone_tracking_context'=>['owner_user_id'=>$owner,'agent_id'=>$aid,'conversation_id'=>$cid],
        'operator_voicemail_readout'=>['voicemail_id'=>$phone['voicemail_id'],'source_message_id'=>(int)$phone['operator_readout']['source_message_id'],
            'read_aloud'=>$source['transcript']!=='','audio_url'=>$source['transcript']===''&&$source['playable']?$source['audio_url']:''],
        'sources'=>[],'actions'=>[],'media'=>[],'input_mode'=>$mode,'execution'=>['mode'=>'cloud','status'=>'completed']];
}
