<?php
declare(strict_types=1);

require_once __DIR__.'/music-session-v1.php';
require_once __DIR__.'/agent-tool-receipts-v1.php';

/** Explicit session instructions only; ordinary song resume and DJ commands keep their existing routes. */
function vp3_music_session_chat_plan_v1(string $request): ?array
{
    if(!mb_check_encoding($request,'UTF-8')||mb_strlen($request)>320||preg_match('/[\p{Cc}\p{Cf}]/u',$request))return null;
    $text=trim(str_replace('’',"'",$request));$text=rtrim($text,' .!');
    $text=preg_replace('/\Aplease\s+/iu','',$text)??'';
    $session='(?:(?:my|the|this)\s+)?(?:(?:saved|last|current)\s+)?(?:listening|music)\s+session';
    if(preg_match('/\A(?:show|open|review)(?: me)? '.$session.'\z/iu',$text))return ['operation'=>'read'];
    if(preg_match('/\A(?:resume|continue|play) '.$session.'\z/iu',$text))return ['operation'=>'resume'];
    $short='(?:(?:my|the|this)\s+)?(?:(?:saved|last|current)\s+)?(?:(?:listening|music)\s+)?session';
    if(preg_match('/\A(?:end|clear|discard) '.$session.'\z/iu',$text)
        ||preg_match('/\A(?:end|clear|discard) (?:this|my saved|my current) session\z/iu',$text))return ['operation'=>'end'];
    if(preg_match('/\Asave '.$short.'(?: as (?:a |my )?playlist)?\z/iu',$text))return ['operation'=>'clarify'];
    if(!preg_match('/\Asave '.$short.' as (.+)\z/iu',$text,$match))return null;
    $title=trim($match[1]);
    if(preg_match('/\A(?:(?:a|my) )?playlist (?:called|named) (.+)\z/iu',$title,$named))$title=trim($named[1]);
    else{
        $title=preg_replace('/\A(?:my|a)\s+/iu','',$title)??'';
        $title=preg_replace('/\s+playlist\z/iu','',$title)??'';
    }
    $quoted=preg_match('/\A(?:"([^"]+)"|“([^”]+)”|\'([^\']+)\')\z/u',$title,$quotes)===1;
    if($quoted)$title=(string)($quotes[1]!==''?$quotes[1]:($quotes[2]!==''?$quotes[2]:$quotes[3]));
    elseif(preg_match('/["“”]|\b(?:and|then)\s+(?:play|send|email|delete|clear|end|discard|resume|continue|save)\b/iu',$title))return null;
    $title=trim(preg_replace('/\s+/u',' ',$title)??'');
    if($title===''||mb_strlen($title)>200)return null;
    return ['operation'=>'save_playlist','title'=>$title];
}

function vp3_music_session_chat_request_v1(string $query): bool
{
    return vp3_music_session_chat_plan_v1($query)!==null;
}

/** Durable Chat and voice caches retain no titles, source IDs, progress, queue entries or execution claims. */
function vp3_music_session_chat_reference_v1(array $payload): array
{
    $out=['protocol'=>'vp3_music_session_v1']+array_intersect_key($payload,array_flip(['owner_user_id','agent_id','conversation_id']));
    $out['session_id']=$payload['session']['id']??$payload['session_id']??null;
    $out['action']=in_array($payload['action']??null,['read','resume','end','save_playlist','clarify'],true)?$payload['action']:'read';
    $playlist=$payload['saved_playlist']['id']??$payload['saved_playlist_id']??null;
    if(is_string($playlist))$out['saved_playlist_id']=$playlist;
    return $out;
}

function vp3_music_session_chat_reply_v1(array $payload,string $action='read',bool $replayed=false,?array $playlist=null,bool $changed=false): array
{
    $payload['action']=$action;$payload['replayed']=$replayed;
    unset($payload['autoplay'],$payload['media_playback'],$payload['youtube_results']);
    if($playlist!==null)$payload['saved_playlist']=array_intersect_key($playlist['playlist']??$playlist,array_flip(['id','title','revision','visibility','item_count']));
    $status=$payload['session']['status']??'empty';
    $answer=match(true){
        $action==='clarify'=>'What should I call the private playlist? Say “Save this session as Evening playlist,” using the name you want.',
        $action==='save_playlist'&&$playlist!==null=>$replayed?'Your saved private playlist and current listening session have been refreshed.':'Your listening session was saved as a private playlist. Open Saved playlists to review it.',
        $action==='save_playlist'&&$playlist===null=>'The saved private playlist is no longer available. Your current session state is shown below.',
        $status==='empty'=>'There is no saved listening session for this Agent yet. Play a song or playlist to start one.',
        $status==='ended'=>'This listening session has ended. Your playlists, listening history, and music preferences are unchanged.',
        $action==='resume'&&empty($payload['items'][$payload['session']['current_index']??0]['available'])=>'Your saved listening session is shown below. Review its unavailable song before continuing.',
        $action==='resume'&&empty($payload['session']['resume_available'])=>'Your saved listening session is ready. Use its playback control to continue; no confirmed resume position is saved.',
        $action==='resume'=>'Your saved listening session is ready. Select Resume to continue through the existing player.',
        default=>'Your current saved listening session is shown below.',
    };
    $operation=$action==='clarify'?'save_playlist':$action;
    $receiptStatus=$action==='clarify'?'clarification_required':($changed?'completed':($status==='empty'?'no_matches':'read_complete'));
    return ['handled'=>true,'music_chat_handled_v1'=>true,'music_session_handled_v1'=>true,
        'answer'=>$answer,'actions'=>[],'sources'=>[],'music_session_v1'=>$payload,'replayed'=>$replayed,
        'tool_receipt'=>vp3_tool_receipt_v1('music.sessions',$operation,$receiptStatus,'',0,count($payload['items']??[]))];
}

/** Quiet current projection for an opaque, exact-owner Chat reference. */
function vp3_music_session_chat_project_v1(PDO $pdo,array $user,int $agent,int $cid,array $reference): array
{
    if(($reference['protocol']??null)!=='vp3_music_session_v1'||($reference['owner_user_id']??null)!==(int)($user['id']??0)
        ||($reference['agent_id']??null)!==$agent||($reference['conversation_id']??null)!==$cid
        ||!array_key_exists('session_id',$reference)||(!is_string($reference['session_id'])&&$reference['session_id']!==null)){
        throw new RuntimeException('This saved listening session belongs to a different Chat.',403);
    }
    try{$payload=vp3_music_session_read_v1($pdo,$user,$agent,$cid,$reference['session_id']);}
    catch(RuntimeException $error){
        if((int)$error->getCode()!==410)throw $error;
        // A historical reference may describe an ended generation. Its quiet
        // replay reports the authorized current session and never repeats work.
        $payload=vp3_music_session_read_v1($pdo,$user,$agent,$cid);
    }
    $playlist=null;
    if(isset($reference['saved_playlist_id'])){
        if(!is_string($reference['saved_playlist_id']))throw new RuntimeException('The saved playlist reference is invalid.',422);
        try{
            $scope=vp3_music_chat_scope_v1($pdo,$user,$agent,$cid);
            $playlist=['playlist'=>vp3_music_chat_playlist_summary_v1(vp3_music_chat_playlist_row_v1($pdo,$scope,$reference['saved_playlist_id']))];
        }
        catch(RuntimeException $error){if((int)$error->getCode()!==404)throw $error;}
    }
    return vp3_music_session_chat_reply_v1($payload,(string)($reference['action']??'read'),true,$playlist);
}

function vp3_music_session_chat_execute_v1(PDO $pdo,array $user,array $principal,int $cid,int $messageId,string $query,array $input=[],?callable $authority=null): ?array
{
    $plan=vp3_music_session_chat_plan_v1($query);if($plan===null)return null;
    if($authority)$authority();$agent=(int)($principal['agent_id']??0);$action=$plan['operation'];
    if(in_array($action,['read','resume','clarify'],true))return vp3_music_session_chat_reply_v1(vp3_music_session_read_v1($pdo,$user,$agent,$cid),$action);
    $request=$input['music_request_id']??$input['idempotency_key']??('message:'.$messageId);
    if(!is_string($request)||$request===''||strlen($request)>200)throw new RuntimeException('A valid listening session request identity is required.',422);
    $request='chat-session:'.$request;$hash=hash('sha256',trim($query));
    $result=vp3_music_session_replay_v1($pdo,$user,$agent,$cid,$request,$hash);
    if($result===null){
        $payload=vp3_music_session_read_v1($pdo,$user,$agent,$cid);
        if(($payload['session']['status']??'empty')!=='active')throw new RuntimeException('There is no active saved listening session to change. Start one before sending a new request.',409);
        $id=(string)$payload['session']['id'];$revision=(int)$payload['session']['revision'];
        $result=$action==='end'
            ?vp3_music_session_end_v1($pdo,$user,$agent,$cid,$id,$revision,$request,$hash)
            :vp3_music_session_save_playlist_v1($pdo,$user,$agent,$cid,$id,$revision,$plan['title'],$request,$hash);
    }
    if($authority)$authority();
    $replayed=($result['replayed']??false)===true;
    return vp3_music_session_chat_reply_v1($result['session'],$action,$replayed,$result['playlist']??null,!$replayed);
}
