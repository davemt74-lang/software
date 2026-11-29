<?php
declare(strict_types=1);

require_once __DIR__.'/profile-browser-phone-schema-v1.php';
require_once __DIR__.'/profile-browser-voice-schema-v1.php';
require_once __DIR__.'/profile-browser-voice-owner-v1.php';
require_once __DIR__.'/profile-response-followthrough-v1.php';
require_once __DIR__.'/profile-visitor-replies-v1.php';

const VP3_PROFILE_VOICE_OWNER_VIEW_V1='vp3.profile-voice-owner-view.v1';

/** Add owner-only presentation after the workspace has authorized its exact conversation. */
function vp3_profile_voice_owner_view_v1(PDO $pdo,array $ownerUser,array $conversation,array $messages,?int $now=null): array
{
    $now??=(int)floor(microtime(true)*1000);$owner=(int)($ownerUser['id']??0);$cid=(int)($conversation['id']??0);
    $view=['contract'=>VP3_PROFILE_VOICE_OWNER_VIEW_V1,'ready'=>false,'coverage'=>'unavailable','calls'=>[],'truncated'=>false];
    $out=['messages'=>$messages,'voice_timeline'=>$view];
    if($owner<1||$cid<1||(int)($conversation['owner_user_id']??0)!==$owner)return $out;
    if(!vp3_profile_browser_phone_ready_v1($pdo)||!vp3_profile_browser_voice_ready_v1($pdo))return $out;
    $query=static function(string $sql,array $args=[])use($pdo):array{$q=$pdo->prepare($sql);$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();return $rows;};
    $decode=static function(mixed $raw):array{$v=is_string($raw)?json_decode($raw,true):null;return is_array($v)?$v:[];};
    try{
        $view['ready']=true;$view['coverage']='complete';
        $calls=$query('SELECT * FROM profile_browser_phone_calls_v1 WHERE owner_user_id=? AND conversation_id=? ORDER BY created_ms DESC,public_id DESC LIMIT 21',[$owner,$cid]);
        $turns=$query('SELECT * FROM profile_browser_voice_turns_v1 WHERE owner_user_id=? AND conversation_id=? ORDER BY created_at_ms DESC,step_number DESC LIMIT 101',[$owner,$cid]);
        $view['truncated']=count($calls)>20||count($turns)>100;$calls=array_slice($calls,0,20);$turns=array_slice($turns,0,100);
        if($view['truncated'])$view['coverage']='partial';
        $bindings=$query("SELECT context_json FROM profile_agent_messages WHERE conversation_id=? AND sender_type='system' ORDER BY id LIMIT 2",[$cid]);
        $binding=count($bindings)===1?$decode($bindings[0]['context_json']):[];
        $session=$query('SELECT s.* FROM profile_visit_sessions s INNER JOIN user_agents a ON a.id=? AND a.owner_user_id=s.owner_user_id WHERE s.id=? AND s.owner_user_id=?',[(int)$conversation['profile_agent_id'],(int)$conversation['profile_session_id'],$owner])[0]??null;
        $bound=$session&&vp3_profile_agent_conversation_authority_valid_v1($binding,$owner)&&($binding['transport']??null)==='native'
            &&(int)($binding['profile_agent_id']??0)===(int)$conversation['profile_agent_id']&&(int)($binding['profile_session_id']??0)===(int)$conversation['profile_session_id']
            &&(int)$binding['visitor_user_id']===(int)($conversation['visitor_user_id']??0);
        $messageIds=[];foreach($calls as $call)$messageIds[(int)$call['receipt_message_id']]=true;
        foreach($turns as $turn){$messageIds[(int)$turn['visitor_message_id']]=true;$messageIds[(int)$turn['answer_message_id']]=true;}unset($messageIds[0]);
        $native=[];
        if($messageIds)foreach($query('SELECT * FROM profile_agent_messages WHERE conversation_id=? AND id IN ('.implode(',',array_fill(0,count($messageIds),'?')).')',[$cid,...array_keys($messageIds)]) as $message)$native[(int)$message['id']]=$message;
        $events=$query('SELECT * FROM profile_browser_phone_events_v1 WHERE owner_user_id=? AND conversation_id=? ORDER BY recorded_at_ms,event_key LIMIT 161',[$owner,$cid]);
        if(count($events)>160){$view['truncated']=true;$view['coverage']='partial';}$events=array_slice($events,0,160);
        $validCalls=[];$indexed=[];$annotations=[];
        foreach($calls as $call){
            $id=(string)$call['public_id'];$receipt=$native[(int)$call['receipt_message_id']]??null;$meta=$receipt?$decode($receipt['context_json']):[];
            if(!$bound||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||(int)$call['profile_agent_id']!==(int)$conversation['profile_agent_id']
                ||(int)$call['profile_session_id']!==(int)$session['id']||(int)$call['visitor_user_id']!==(int)$binding['visitor_user_id']
                ||(!hash_equals($binding['credential_hash'],(string)$call['credential_hash'])
                    &&!vp3_profile_visitor_replies_saved_authority_v1($pdo,$conversation,array_replace($binding,['credential_hash'=>(string)$call['credential_hash']]),(int)$call['created_ms'],(string)($call['visitor_auth_revision']??'')))
                ||!hash_equals(hash('sha256',(string)$session['session_key']),(string)$call['session_fingerprint'])
                ||!$receipt||$receipt['sender_type']!=='receipt'||!empty($receipt['sender_user_id'])||($meta['contract']??null)!==VP3_PROFILE_BROWSER_PHONE_V1||($meta['call_id']??null)!==$id
                ||(int)$call['created_ms']<946684800000||(int)$call['created_ms']>$now){$view['coverage']='partial';continue;}
            $validCalls[$id]=$call;$indexed[$id]=['call_id'=>$id,'created_at_ms'=>(int)$call['created_ms'],'events'=>[],'turns'=>[],'recordings'=>[]];
        }
        $kinds=['prepared','connected','owner_ringing','owner_answered','agent_routed','voicemail_routed','terminal'];$terminal=['completed','busy','no_answer','failed','canceled','expired'];$seen=[];
        foreach($events as $event){$id=(string)$event['call_id'];if(!isset($indexed[$id]))continue;$kind=(string)$event['event_kind'];$at=(int)$event['recorded_at_ms'];
            if(!in_array($kind,$kinds,true)||$event['event_key']!==$kind||isset($seen[$id.':'.$kind])||$at<(int)$validCalls[$id]['created_ms']||$at>$now
                ||!in_array($event['route_kind'],['pending','owner','agent','voicemail'],true)||!in_array($event['call_state'],['prepared','dialing','ringing','answered',...$terminal],true)
                ||($kind==='prepared'&&($event['call_state']!=='prepared'||$event['route_kind']!=='pending'))
                ||($kind==='owner_answered'&&$event['route_kind']!=='owner')||($kind==='agent_routed'&&$event['route_kind']!=='agent')||($kind==='voicemail_routed'&&$event['route_kind']!=='voicemail')
                ||($kind==='terminal'&&(!in_array($event['call_state'],$terminal,true)||(int)$event['duration_seconds']<0||(int)$event['duration_seconds']>86400))){$view['coverage']='partial';continue;}
            $seen[$id.':'.$kind]=true;$indexed[$id]['events'][]=['kind'=>$kind,'at_ms'=>$at,'state'=>(string)$event['call_state'],'route'=>(string)$event['route_kind'],'duration_seconds'=>$kind==='terminal'?(int)$event['duration_seconds']:null];
        }
        foreach($indexed as $id=>$item)if(!isset($seen[$id.':prepared']))$view['coverage']='partial';
        foreach(array_reverse($turns) as $turn){$id=(string)$turn['call_id'];$step=(int)$turn['step_number'];if(!isset($indexed[$id]))continue;
            $call=$validCalls[$id];$visitor=$native[(int)$turn['visitor_message_id']]??null;$answer=$native[(int)$turn['answer_message_id']]??null;
            $marker=['contract'=>VP3_PROFILE_BROWSER_VOICE_V1,'call_id'=>$id,'step_number'=>$step];$visitorMeta=$visitor?$decode($visitor['context_json']):[];
            $matches=static function(mixed $value)use($marker):bool{return is_array($value)&&($value['contract']??null)===$marker['contract']&&($value['call_id']??null)===$marker['call_id']&&($value['step_number']??null)===$marker['step_number'];};
            if($step<1||(int)$turn['profile_agent_id']!==(int)$call['profile_agent_id']||!$visitor||$visitor['sender_type']!=='visitor'
                ||(int)($visitor['sender_user_id']??0)!==(int)$call['visitor_user_id']||!$matches($visitorMeta['profile_voice']??null)
                ||!hash_equals((string)$turn['speech_hash'],hash('sha256',(string)$visitor['message']))||!in_array($turn['state'],['processing','answered','submitted','suppressed'],true)
                ||(int)$turn['created_at_ms']<(int)$call['created_ms']||(int)$turn['created_at_ms']>$now){$view['coverage']='partial';continue;}
            $handoff=$query('SELECT * FROM profile_agent_handoff_turns_pa3 WHERE id=? AND owner_user_id=? AND conversation_id=? AND visitor_message_id=?',[(int)$turn['handoff_turn_id'],$owner,$cid,(int)$visitor['id']])[0]??null;
            if(!$handoff||(int)$handoff['profile_agent_id']!==(int)$call['profile_agent_id']||!hash_equals((string)$handoff['credential_hash'],(string)$call['credential_hash'])){$view['coverage']='partial';continue;}
            $accepted=$decode($handoff['accepted_json']);if(($accepted['contract']??null)!=='vp3.profile-accepted-turn.pa3'||!hash_equals((string)($accepted['message_sha256']??''),(string)$turn['speech_hash'])){$view['coverage']='partial';continue;}
            $answerId=null;$requestId=null;
            if($turn['state']==='answered'){$answerMeta=$answer?$decode($answer['context_json']):[];
                if(!$answer||$answer['sender_type']!=='agent'||!empty($answer['sender_user_id'])||!$matches($answerMeta['profile_voice']??null)
                    ||(int)$answer['id']<=(int)$visitor['id']||(int)($answerMeta['visitor_message_id']??0)!==(int)$visitor['id']
                    ||(int)($answerMeta['handoff_turn_id']??0)!==(int)$handoff['id']){$view['coverage']='partial';continue;}$answerId=(int)$answer['id'];
            }
            if($turn['state']==='submitted'){
                $request=$query('SELECT id FROM profile_agent_owner_requests_v1 WHERE id=? AND owner_user_id=? AND conversation_id=? AND profile_agent_id=? AND visitor_message_id=?',[(int)$turn['owner_request_id'],$owner,$cid,(int)$call['profile_agent_id'],(int)$visitor['id']])[0]??null;
                if(!$request){$view['coverage']='partial';continue;}$requestId=(int)$request['id'];
            }
            $annotations[(int)$visitor['id']]=$marker+['kind'=>'visitor_question'];if($answerId!==null)$annotations[$answerId]=$marker+['kind'=>'agent_answer'];
            $indexed[$id]['turns'][]=['step_number'=>$step,'visitor_message_id'=>(int)$visitor['id'],'answer_message_id'=>$answerId,'owner_request_id'=>$requestId,'state'=>$turn['state']];
        }
        // This owner-authorized adapter reuses the Phone pipeline. It must never
        // be called by the public Profile poll or added to a visitor projection.
        if(function_exists('vp3_profile_browser_voice_owner_artifacts_v1')){
            try{$artifacts=vp3_profile_browser_voice_owner_artifacts_v1($pdo,$ownerUser,array_values($validCalls));}catch(Throwable){$artifacts=[];}
            foreach($indexed as $id=>&$item)foreach($artifacts[$id]??[] as $record){
                if(!is_array($record)||!preg_match('/\A(?:job|legacy)-[1-9][0-9]*\z/D',(string)($record['id']??'')))continue;
                $session=(int)($record['transcript_session_id']??0);$audio=url('/api/phone-recording-audio-v1.php?id='.$record['id']);$analysis=$session>0?url('/artist-listening.php?session='.$session):'';
                $links=['audio_url'=>($record['audio_url']??'')===$audio?$audio:'','transcript_url'=>$analysis!==''&&($record['transcript_url']??'')===$analysis?$analysis:'',
                    'report_url'=>$analysis!==''&&($record['report_url']??'')===$analysis?$analysis:''];
                if(!array_filter($links))continue;$item['recordings'][]=['id'=>$record['id'],'kind'=>($record['kind']??'')==='voicemail'?'voicemail':'call_recording','state'=>mb_substr((string)($record['state']??''),0,32)]+$links;
            }unset($item);
        }
        foreach($messages as &$message)if(isset($annotations[(int)$message['message_id']]))$message['voice']=$annotations[(int)$message['message_id']];unset($message);
        $view['calls']=array_values($indexed);return ['messages'=>$messages,'voice_timeline'=>$view];
    }catch(Throwable){$out['voice_timeline']['ready']=true;return $out;}
}
