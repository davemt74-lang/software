<?php
declare(strict_types=1);

require_once __DIR__.'/music-performance-chat-v1.php';

/** A retry identity never includes a regenerated Chat or message ID. */
function vp3_music_performance_runtime_request_id_v1(array $user,array $principal,array $input,int $requestedCid,int $userMessageId=0,bool $legacy=false): ?string
{
    if(array_key_exists('music_performance_request_id',$input)){
        $id=$input['music_performance_request_id'];
        if(!is_string($id)||!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/Di',$id))
            throw new RuntimeException('The performance request identity is invalid.',422);
        return strtolower($id);
    }
    $voice=$input['idempotency_key']??null;
    if(is_string($voice)&&preg_match('/\A[A-Za-z0-9:_.-]{8,160}\z/D',$voice))$seed=['voice',$voice];
    elseif($userMessageId>0)$seed=['message',$userMessageId];
    else return null;
    $identity=['music-performance-v1',(int)$user['id'],(int)$principal['agent_id']];
    // The old form is used solely for existing-only compatibility lookup.
    // New transport identities bind requested CID in their immutable hash.
    if($legacy)$identity[]=$requestedCid;
    $identity[]=$seed;$hash=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
    return substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
}

/** Called only with authenticated transport values, never client agent_context. */
function vp3_music_performance_runtime_context_v1(array $user,array $principal,array $input,int $requestedCid,int $cid,int $userMessageId): array
{
    return ['conversation_id'=>$cid,'user_message_id'=>$userMessageId,
        'request_id'=>vp3_music_performance_runtime_request_id_v1($user,$principal,$input,$requestedCid,$userMessageId),
        'requested_conversation_id'=>$requestedCid,'query'=>trim((string)($input['message']??''))];
}

/** Both normal completion and crash recovery call this inside the snapshot lock. */
function vp3_music_performance_runtime_persist_v1(PDO $pdo,array $user,array $principal): Closure
{
    return static function(array $tool,array $marker)use($pdo,$user,$principal):int{
        if(($marker['owner_user_id']??null)!==(int)$user['id']||($marker['agent_id']??null)!==(int)$principal['agent_id']
            ||!is_int($marker['conversation_id']??null)||$marker['conversation_id']<1)
            throw new RuntimeException('The performance reply scope changed.',409);
        $context=['skip_brain_archive'=>true,'music_performance_v1'=>$marker,
            'tool_receipt'=>vp3_tool_receipt_normalize_v1($tool['tool_receipt']??null),
            'chat_user_message_id'=>(int)($tool['music_performance_user_message_id']??0)];
        if($context['chat_user_message_id']<1)throw new RuntimeException('The original performance turn is unavailable.',409);
        $q=$pdo->prepare("INSERT INTO chat_messages (conversation_id,user_id,role,message,context_json) VALUES (?,NULL,'assistant',?,?)");
        $q->execute([$marker['conversation_id'],'A private Music Workspace report is available from this saved reply.',
            json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)]);
        $mid=(int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE chat_conversations SET updated_at=NOW() WHERE id=? AND user_id=?')->execute([$marker['conversation_id'],(int)$user['id']]);
        return $mid;
    };
}

/** The transport receives a current projection; persisted messages contain only its marker. */
function vp3_music_performance_runtime_response_v1(array $bound,array $user,array $principal,array $input): array
{
    $tool=$bound['tool_result']??null;
    if(!is_array($tool)||(int)($bound['assistant_message_id']??0)<1)
        throw new RuntimeException('The saved report reply is not ready. Retry the same request.',503);
    $execution=vp3_agent_runtime_finalize_v420(vp3_agent_runtime_tool_plan_v420((int)$user['id'],(int)$principal['agent_id'],'chat'),chat_execution_v019_tool(),'vp3_tool');
    return ['ok'=>true,'conversation_id'=>(int)$bound['conversation_id'],'user_message_id'=>(int)$bound['user_message_id'],
        'assistant_message_id'=>(int)$bound['assistant_message_id'],'agent_id'=>(int)$principal['agent_id'],
        'agent_name'=>(string)$principal['display_name'],'input_mode'=>($input['input_mode']??null)==='voice'?'voice':'text',
        'answer'=>(string)$tool['answer'],'sources'=>$tool['sources']??[],'actions'=>$tool['actions']??[],
        'tool_receipt'=>$tool['tool_receipt']??null,'music_performance_v1'=>$tool['music_performance_v1'],
        'media'=>[],'stem_media'=>[],'cards'=>[],'playlist_title'=>'','execution'=>$execution,
        'replayed'=>!empty($tool['replayed'])]
        +(is_array($tool['music_performance_review_v1']??null)?['music_performance_review_v1'=>$tool['music_performance_review_v1']]:[]);
}

function vp3_music_performance_runtime_finish_v1(PDO $pdo,array $user,array $principal,int $cid,array $tool,array $input,?callable $authority=null): array
{
    if($authority)$authority();
    vp3_agent_chat_followthrough_owner_v2160($pdo,$user,$input);
    $bound=vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,$cid,$tool,
        vp3_music_performance_runtime_persist_v1($pdo,$user,$principal));
    if($authority)$authority();
    $bound=vp3_music_performance_runtime_release_v1($pdo,$user,$principal,$bound);
    return vp3_music_performance_runtime_response_v1($bound,$user,$principal,$input);
}

/** The outer callback may observe a later access change; rebuild before release. */
function vp3_music_performance_runtime_release_v1(PDO $pdo,array $user,array $principal,array $bound): array
{
    $original=$bound['tool_result'];$marker=$original['music_performance_snapshot_v1']??null;
    if(!is_array($marker))throw new RuntimeException('The saved report reference is unavailable.',409);
    $cid=(int)$bound['conversation_id'];$agent=(int)$principal['agent_id'];
    $tool=vp3_music_performance_chat_project_v1($pdo,$user,$agent,$cid,$marker,(int)$bound['assistant_message_id']);
    if(is_array($original['music_performance_review_v1']??null)){
        $scope=vp3_music_performance_scope_v1($pdo,$user,$agent,$cid);$row=vp3_music_performance_row_v1($pdo,$scope,$marker['reference']);
        $proof=vp3_music_performance_replay_proof_v1($pdo,$user,$agent,$cid,$marker['reference'],$marker['result_hash'],
            $row['request_key'],(int)$row['requested_conversation_id'],(int)$row['user_message_id']);
        if($proof!==null&&$proof===$original['music_performance_review_v1'])$tool['music_performance_review_v1']=$proof;
    }
    $tool['replayed']=!empty($original['replayed']);$tool['music_performance_user_message_id']=(int)$bound['user_message_id'];
    $bound['tool_result']=$tool;return $bound;
}

/** Existing-only lookup precedes Chat creation, classification and aggregation. */
function vp3_music_performance_runtime_replay_v1(PDO $pdo,array $user,array $principal,array $input,?callable $authority=null): ?array
{
    if(!empty($input['ephemeral_protocol'])||isset($input['initiative_reply'])||!is_string($input['message']??null))return null;
    if(vp3_participant_scope_v1()!==null||vp3_participant_chat_actor_v1($pdo,$user,$input)!==null)return null;
    $requestedCid=(int)($input['conversation_id']??0);
    $id=vp3_music_performance_runtime_request_id_v1($user,$principal,$input,$requestedCid);
    if($id===null)return null;
    if($authority)$authority();
    vp3_agent_chat_followthrough_owner_v2160($pdo,$user,$input);
    $bound=vp3_music_performance_chat_replay_v1($pdo,$user,(int)$principal['agent_id'],$id,$requestedCid,trim($input['message']),
        vp3_music_performance_runtime_persist_v1($pdo,$user,$principal));
    if($bound===null&&!array_key_exists('music_performance_request_id',$input)){
        // Earlier exact voice receipts are never silently reaggregated. They
        // either retain sufficient provenance or ask for an explicit Refresh.
        foreach(array_unique([$requestedCid,0]) as $legacyCid){
            $legacyId=vp3_music_performance_runtime_request_id_v1($user,$principal,$input,$legacyCid,0,true);
            if($legacyId===null||$legacyId===$id)continue;
            $bound=vp3_music_performance_chat_replay_v1($pdo,$user,(int)$principal['agent_id'],$legacyId,$requestedCid,trim($input['message']),
                vp3_music_performance_runtime_persist_v1($pdo,$user,$principal));
            if($bound!==null)break;
        }
    }
    if($bound===null)return null;
    if($authority)$authority();
    $bound=vp3_music_performance_runtime_release_v1($pdo,$user,$principal,$bound);
    return vp3_music_performance_runtime_response_v1($bound,$user,$principal,$input);
}

/** Voice caches retain opaque server references, never report metrics or review secrets. */
function vp3_music_performance_runtime_cache_v1(array $response,array $input,int $requestedCid): array
{
    if(!is_array($response['music_performance_v1']??null)){
        if(($response['tool_receipt']['capability']??null)!=='music.performance.read')return $response;
        [$answer,$response]=vp3_music_performance_chat_storage_v1($response,(string)($response['answer']??''),$response);
        $response['answer']=$answer;$response['music_performance_query_hash']=hash('sha256',trim((string)$input['message']));
        $response['music_performance_requested_conversation_id']=$requestedCid;
        unset($response['music_performance_review_v1']);return $response;
    }
    $response['music_performance_v1']=vp3_music_performance_chat_reference_v1($response['music_performance_v1']);
    $response['music_performance_query_hash']=hash('sha256',trim((string)$input['message']));
    $response['music_performance_requested_conversation_id']=$requestedCid;
    $response['answer']='A private Music Workspace report is available from this saved reply.';
    $response['sources']=$response['actions']=$response['media']=[];
    unset($response['music_performance_review_v1']);
    return $response;
}
