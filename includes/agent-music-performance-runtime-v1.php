<?php
declare(strict_types=1);
require_once __DIR__.'/music-performance-chat-v1.php';

const VP3_MUSIC_PERFORMANCE_CHAT_RECEIPT_V1='A private Music Workspace report is available in this Chat.';

/** A client retry key identifies a request; it never grants report access. */
function vp3_agent_chat_performance_request_id_v1(array $user,array $principal,array $input,int $messageId=0): ?string
{
    if(array_key_exists('music_performance_request_id',$input)){
        $id=$input['music_performance_request_id'];
        if(!is_string($id)||preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/Di',$id)!==1)
            throw new RuntimeException('The music performance request identity is invalid.',422);
        return strtolower($id);
    }
    $voice=$input['idempotency_key']??null;
    if(is_string($voice)&&trim($voice)!==''&&mb_strlen(trim($voice))<=160&&!preg_match('/[\x00-\x1f\x7f]/',$voice)){
        $identity=['voice',trim($voice)];
    }elseif($messageId>0){
        $identity=['message',$messageId];
    }else return null;
    // UUIDv5 in a private fixed namespace. The original requested Chat is bound
    // in the immutable request hash, so changing 0 to a positive ID conflicts.
    $name=json_encode([(int)($user['id']??0),(int)($principal['agent_id']??0),$identity],JSON_THROW_ON_ERROR);
    $hex=hash('sha1',hex2bin('4946e60302785a9a94b90d5e0c7ce13e').$name);
    $hex[12]='5';$hex[16]=dechex((hexdec($hex[16])&3)|8);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20,12);
}

/** Only the server voice adapter can carry the original zero across Chat creation. */
function vp3_agent_chat_performance_requested_cid_v1(array $user,array $principal,array $input): int
{
    $actual=max(0,(int)($input['conversation_id']??0));
    $binding=$GLOBALS['vp3_music_performance_voice_origin_v1']??null;
    if(is_array($binding)&&$binding['owner_user_id']===(int)($user['id']??0)
        &&$binding['agent_id']===(int)($principal['agent_id']??0)&&$binding['conversation_id']===$actual){
        return $binding['requested_conversation_id'];
    }
    return $actual;
}

function vp3_agent_chat_performance_context_v1(array $user,array $principal,array $input,int $requestedCid,int $messageId): array
{
    return [
        'music_performance_request_id'=>vp3_agent_chat_performance_request_id_v1($user,$principal,$input,$messageId),
        'music_performance_requested_conversation_id'=>$requestedCid,
        'chat_user_message_id'=>$messageId,
    ];
}

/** The shared binder invokes this callback at most once under its row lock. */
function vp3_agent_chat_performance_persist_v1(PDO $pdo,array $tool,int $cid,int $userMessageId,array $principal=[]): int
{
    if($cid<1||$userMessageId<1)throw new RuntimeException('A saved private request is required.',409);
    $marker=is_array($tool['music_performance_v1']??null)
        ?vp3_music_performance_chat_reference_v1($tool['music_performance_v1']):null;
    $context=[
        'music_performance_v1'=>$marker,'music_performance_private_v1'=>true,'skip_brain_archive'=>true,
        'chat_user_message_id'=>$userMessageId,'sources'=>[],'actions'=>[],'media'=>[],
        'tool_receipt'=>vp3_tool_receipt_normalize_v1($tool['tool_receipt']??null),
        'agent'=>['id'=>(int)($marker['agent_id']??$principal['agent_id']??0),'name'=>(string)($principal['display_name']??''),
            'kind'=>(string)($principal['kind']??((int)($marker['agent_id']??0)>0?'user_agent':'system'))],
    ];
    $pdo->prepare("INSERT INTO chat_messages (conversation_id,user_id,role,message,context_json) VALUES (?,NULL,'assistant',?,?)")
        ->execute([$cid,VP3_MUSIC_PERFORMANCE_CHAT_RECEIPT_V1,json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)]);
    $id=(int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE chat_conversations SET updated_at=NOW() WHERE id=?')->execute([$cid]);
    return $id;
}

function vp3_agent_chat_performance_response_v1(array $binding,array $principal,string $mode='text',bool $replayed=false): array
{
    $tool=$binding['tool_result'];
    $out=[
        'ok'=>true,'conversation_id'=>(int)$binding['conversation_id'],
        'user_message_id'=>(int)$binding['user_message_id'],'assistant_message_id'=>(int)$binding['assistant_message_id'],
        'agent_id'=>(int)($principal['agent_id']??0),'agent_name'=>(string)($principal['display_name']??''),
        'input_mode'=>$mode==='voice'?'voice':'text','replayed'=>$replayed,
        'answer'=>(string)($tool['answer']??''),'sources'=>$tool['sources']??[],'actions'=>$tool['actions']??[],
        'tool_receipt'=>vp3_tool_receipt_normalize_v1($tool['tool_receipt']??null),
        'music_performance_v1'=>$tool['music_performance_v1']??null,
        'media'=>[],'stem_media'=>[],'canvas_media'=>null,'sticky_notes'=>[],'cards'=>[],
        'knowledge_actions_r9'=>null,'project_knowledge_r6'=>null,'knowledge'=>['citations'=>[],'provenance'=>[]],
        'system_app_plan'=>null,'system_app_action_card'=>null,'profile_webmcp_plan'=>null,'profile_webmcp_return'=>null,
        'playlist_title'=>'','ephemeral_protocol'=>false,'stream_partial'=>false,
        'execution'=>function_exists('chat_execution_v019_tool')?chat_execution_v019_tool():[],
    ];
    if(is_array($tool['music_performance_review_v1']??null))$out['music_performance_review_v1']=$tool['music_performance_review_v1'];
    return $out;
}

/** Recheck after every outer authority/collector callback, just before release. */
function vp3_agent_chat_performance_release_v1(PDO $pdo,array $user,array $principal,array $binding): array
{
    $original=$binding['tool_result'];
    if(!is_array($original['music_performance_v1']??null))return $binding;
    $cid=(int)$binding['conversation_id'];$agentId=(int)($principal['agent_id']??0);
    $marker=vp3_music_performance_chat_reference_v1($original['music_performance_v1']);
    $tool=vp3_music_performance_chat_project_v1($pdo,$user,$agentId,$cid,$marker);
    if(is_array($tool['music_performance_v1']??null)){
        try{
            if(is_array($original['music_performance_review_v1']??null)){
                $row=vp3_music_performance_row_v1($pdo,$marker['reference']);
                $proof=vp3_music_performance_replay_proof_v1($pdo,$user,$agentId,$cid,$marker['reference'],
                    $marker['result_hash'],(string)$row['request_key'],(int)$row['requested_conversation_id'],(int)$row['user_message_id']);
                if($proof!==null&&$proof===$original['music_performance_review_v1'])$tool['music_performance_review_v1']=$proof;
            }
            $tool['tool_receipt']=$original['tool_receipt'];
        }catch(Throwable){$tool=vp3_music_performance_chat_blocked_v1('read');}
    }
    $binding['tool_result']=$tool;
    return $binding;
}

/** Existing-only recovery precedes classification, a new Chat and user insertion. */
function vp3_agent_chat_performance_replay_v1(PDO $pdo,array $user,array $principal,array $input,?callable $authority=null): ?array
{
    if(!empty($input['ephemeral_protocol'])||!knowledge_retrieval_v162_owner_session($user,$principal)
        ||vp3_participant_scope_v1()!==null||vp3_participant_chat_actor_v1($pdo,$user,$input)!==null)return null;
    $query=$input['message']??null;
    if(!is_string($query)||trim($query)===''||mb_strlen($query)>6000)return null;
    $key=vp3_agent_chat_performance_request_id_v1($user,$principal,$input);
    if($key===null)return null;
    $prior=vp3_music_performance_chat_replay_v1($pdo,$user,(int)($principal['agent_id']??0),$key,
        vp3_agent_chat_performance_requested_cid_v1($user,$principal,$input),trim($query),
        static function(PDO $connection,array $tool,int $cid,int $mid)use($principal,$authority):int{
            if($authority)$authority();
            return vp3_agent_chat_performance_persist_v1($connection,$tool,$cid,$mid,$principal);
        });
    if($prior===null)return null;
    if($authority)$authority();
    $prior=vp3_agent_chat_performance_release_v1($pdo,$user,$principal,$prior);
    return vp3_agent_chat_performance_response_v1($prior,$principal,(string)($input['input_mode']??'text'),true);
}

/** Bind before inserting any assistant row, including normal/recovery races. */
function vp3_agent_chat_performance_finish_v1(PDO $pdo,array $user,array $principal,int $cid,array $tool,string $mode='text',?callable $authority=null,int $userMessageId=0): array
{
    if($authority)$authority();
    if(!is_array($tool['music_performance_v1']??null)){
        // A clarification or denial has no snapshot to bind. Retain only its
        // opaque receipt; workspace choices never become unguarded history.
        vp3_music_performance_scope_v1($pdo,$user,(int)($principal['agent_id']??0),$cid);
        $id=vp3_agent_chat_performance_persist_v1($pdo,$tool,$cid,$userMessageId,$principal);
        return vp3_agent_chat_performance_response_v1(['conversation_id'=>$cid,
            'user_message_id'=>$userMessageId,'assistant_message_id'=>$id,'tool_result'=>$tool],$principal,$mode);
    }
    // Concurrent initial attempts can create a transient Chat before the first
    // snapshot is committed. The immutable receipt owns the original Chat.
    $marker=vp3_music_performance_chat_reference_v1($tool['music_performance_v1']);
    vp3_music_performance_scope_v1($pdo,$user,(int)($principal['agent_id']??0),$cid);
    $bound=vp3_music_performance_chat_bind_reply_v1($pdo,$user,$principal,(int)$marker['conversation_id'],$tool,
        static function(PDO $connection,array $canonical,int $chat,int $mid)use($principal,$authority):int{
            if($authority)$authority();
            return vp3_agent_chat_performance_persist_v1($connection,$canonical,$chat,$mid,$principal);
        });
    if($authority)$authority();
    $bound=vp3_agent_chat_performance_release_v1($pdo,$user,$principal,$bound);
    return vp3_agent_chat_performance_response_v1($bound,$principal,$mode,!empty($tool['replayed']));
}

function vp3_agent_chat_performance_voice_send_v1(PDO $pdo,array $user,?array $agent,array $principal,array $input,bool $brainAllowed,int $requestedCid): array
{
    $had=array_key_exists('vp3_music_performance_voice_origin_v1',$GLOBALS);
    $prior=$GLOBALS['vp3_music_performance_voice_origin_v1']??null;
    $GLOBALS['vp3_music_performance_voice_origin_v1']=[
        'owner_user_id'=>(int)$user['id'],'agent_id'=>(int)($principal['agent_id']??0),
        'conversation_id'=>(int)($input['conversation_id']??0),'requested_conversation_id'=>$requestedCid,
    ];
    try{return vp3_agent_chat_send_v2160($pdo,$user,$agent,$principal,$input,$brainAllowed,null,true);}
    finally{if($had)$GLOBALS['vp3_music_performance_voice_origin_v1']=$prior;else unset($GLOBALS['vp3_music_performance_voice_origin_v1']);}
}

/** Transport caches retain neither figures nor the transient review proof. */
function vp3_agent_chat_performance_voice_cache_v1(array $done,array $user,array $principal,array $input,int $requestedCid,string $query): array
{
    if(!is_array($done['music_performance_v1']??null))return $done;
    $cached=$done;
    $cached['music_performance_v1']=vp3_music_performance_chat_reference_v1($done['music_performance_v1']);
    $cached['music_performance_request_key']=vp3_agent_chat_performance_request_id_v1($user,$principal,$input,(int)$done['user_message_id']);
    $cached['music_performance_requested_conversation_id']=$requestedCid;
    $cached['music_performance_query_hash']=hash('sha256',trim($query));
    $cached['answer']=VP3_MUSIC_PERFORMANCE_CHAT_RECEIPT_V1;
    $cached['sources']=$cached['actions']=$cached['media']=$cached['stem_media']=[];
    unset($cached['music_performance_review_v1']);
    return $cached;
}

/** Reconstruct every retained performance message from the current authority. */
function vp3_agent_chat_performance_history_v1(PDO $pdo,array $user,int $agentId,int $cid,array $rows): array
{
    foreach($rows as &$row){
        if(($row['role']??null)!=='assistant')continue;
        $context=json_decode((string)($row['context_json']??''),true);
        if(!is_array($context)||(!array_key_exists('music_performance_v1',$context)
            &&empty($context['music_performance_private_v1'])))continue;
        $view=vp3_music_performance_chat_project_v1($pdo,$user,$agentId,$cid,
            is_array($context['music_performance_v1']??null)?$context['music_performance_v1']:[]);
        $row['message']=(string)$view['answer'];
        foreach(['sources','actions','tool_receipt','music_performance_v1'] as $field)$context[$field]=$view[$field]??null;
        $context['media']=$context['stem_media']=[];
        $context['canvas_media']=null;
        unset($context['music_performance_review_v1'],$context['agent_context']);
        $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }
    unset($row);
    // A later row can run a collector after an earlier row was projected.
    // Validate the completed bounded page before releasing any retained figure.
    foreach($rows as &$row){
        if(($row['role']??null)!=='assistant')continue;
        $context=json_decode((string)($row['context_json']??''),true);
        if(!is_array($context['music_performance_v1']??null))continue;
        try{
            $marker=vp3_music_performance_chat_reference_v1($context['music_performance_v1']);
            vp3_music_performance_read_v1($pdo,$user,$agentId,$cid,$marker['reference'],$marker['result_hash']);
        }catch(Throwable){
            $view=vp3_music_performance_chat_blocked_v1('read');$row['message']=$view['answer'];
            foreach(['sources','actions','tool_receipt','music_performance_v1'] as $field)$context[$field]=$view[$field]??null;
            $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        }
    }
    unset($row);
    return $rows;
}

/** Private report figures stay in their current-access reader, not model history. */
function vp3_agent_chat_performance_model_history_v1(array $rows): array
{
    foreach($rows as &$row){
        if(($row['role']??null)!=='assistant')continue;
        $context=json_decode((string)($row['context_json']??''),true);
        if(!is_array($context)||(!array_key_exists('music_performance_v1',$context)&&empty($context['music_performance_private_v1'])))continue;
        $row['message']='This prior turn concerned a private Music Workspace report.';
        $row['context_json']='{"music_performance_private_v1":true,"skip_brain_archive":true,"sources":[],"actions":[]}';
    }
    unset($row);
    return $rows;
}
