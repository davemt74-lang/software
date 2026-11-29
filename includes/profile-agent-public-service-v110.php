<?php
declare(strict_types=1);

const VP3_PROFILE_AGENT_PUBLIC_SERVICE_V110='vp3-profile-agent-public-service-v110-20260928';
require_once __DIR__.'/profile-agent-handoff-pa3.php';
require_once __DIR__.'/profile-agent-answer-v1.php';
require_once __DIR__.'/profile-agent-responses-v1.php';
require_once __DIR__.'/profile-visitor-replies-v1.php';

final class VP3ProfileAgentPublicException extends RuntimeException
{
    public function __construct(
        public readonly string $publicCode,
        string $message,
        public readonly int $httpStatus=400
    ){ parent::__construct($message); }
}

function vp3_profile_agent_public_unavailable_v1(): never
{
    throw new VP3ProfileAgentPublicException('PROFILE_AGENT_UNAVAILABLE','This Profile Agent chat is not available.',404);
}

/** Re-read authority. A CRM contact row never authenticates the current visitor. */
function vp3_profile_agent_public_live_v1(PDO $pdo,array $ctx,bool $lock=false): array
{
    $owner=(int)($ctx['owner_user_id']??0);$agentId=(int)($ctx['agent_id']??0);
    $authority=$ctx['conversation_authority']??null;
    if(!vp3_profile_agent_conversation_authority_valid_v1(is_array($authority)?$authority:null,$owner))vp3_profile_agent_public_unavailable_v1();
    $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'?' FOR UPDATE':'';
    $q=$pdo->prepare('SELECT p.*,u.display_name,u.role,u.is_active,u.avatar_path FROM user_profiles p INNER JOIN users u ON u.id=p.user_id WHERE p.user_id=? LIMIT 1'.$suffix);
    $q->execute([$owner]);$profile=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT * FROM user_agents WHERE id=? AND owner_user_id=? LIMIT 1'.$suffix);
    $q->execute([$agentId,$owner]);$agent=$q->fetch(PDO::FETCH_ASSOC);
    $ownerUser=profile_user_row($pdo,$owner);
    if(!$profile||!$ownerUser||empty($ownerUser['is_active'])||empty($profile['is_active'])||empty($profile['is_public'])
       ||empty($profile['profile_agent_enabled'])||(int)($profile['profile_agent_id']??0)!==$agentId
       ||!$agent||empty($agent['is_active']))vp3_profile_agent_public_unavailable_v1();
    foreach(['username','display_name','bio','profile_agent_instructions','profile_agent_greeting'] as $field){
        if((string)($profile[$field]??'')!==(string)($ctx['profile'][$field]??''))vp3_profile_agent_public_unavailable_v1();
    }
    if(!function_exists('vp3_observation_personal_permission_v1'))require_once __DIR__.'/agent-observation-authority-v1.php';
    if(!vp3_observation_personal_permission_v1($pdo,$ownerUser,'profile_agent.access')
       ||!vp3_observation_personal_permission_v1($pdo,$ownerUser,'profile_chat.access'))vp3_profile_agent_public_unavailable_v1();
    $visitorId=(int)($ctx['visitor']['id']??0);
    if($visitorId!==$authority['visitor_user_id']||$visitorId===$owner)vp3_profile_agent_public_unavailable_v1();
    if($authority['transport']==='native'){
        if(function_exists('reset_current_user_cache'))reset_current_user_cache();
        $current=function_exists('current_user')?current_user():null;
        if((int)($current['id']??0)!==$visitorId)vp3_profile_agent_public_unavailable_v1();
        $freshAuthority=profile_conversation_native_authority_v1($owner,$visitorId);
        if(!hash_equals($authority['credential_hash'],$freshAuthority['credential_hash']))vp3_profile_agent_public_unavailable_v1();
        if($visitorId>0){
            $q=$pdo->prepare('SELECT id,is_active,password_hash FROM users WHERE id=? LIMIT 1'.$suffix);$q->execute([$visitorId]);$member=$q->fetch(PDO::FETCH_ASSOC);
            if(!$member||empty($member['is_active']))vp3_profile_agent_public_unavailable_v1();
            $ctx['accepted_visitor_auth_revision']=hash('sha256',(string)$visitorId.'|'.(string)($member['password_hash']??''));
        }
    }elseif(!function_exists('vp3_profile_webmcp_external_chat_authorized_v1')||!vp3_profile_webmcp_external_chat_authorized_v1($pdo,$ctx,$lock)){
        vp3_profile_agent_public_unavailable_v1();
    }
    $q=$pdo->prepare('SELECT * FROM profile_visit_sessions WHERE id=? AND owner_user_id=? LIMIT 1'.$suffix);
    $q->execute([(int)($ctx['session_id']??0),$owner]);$session=$q->fetch(PDO::FETCH_ASSOC);
    if(!$session||!is_string($ctx['session']['session_key']??null)
       ||!hash_equals((string)$session['session_key'],$ctx['session']['session_key']))vp3_profile_agent_public_unavailable_v1();
    if(array_key_exists('visitor_return_grant',$ctx)){
        $marker=$ctx['visitor_return_grant'];
        if(!is_array($marker)||(int)($marker['conversation_id']??0)<1)vp3_profile_agent_public_unavailable_v1();
        $q=$pdo->prepare('SELECT * FROM profile_agent_conversations WHERE id=? AND owner_user_id=? AND profile_agent_id=? AND profile_session_id=? LIMIT 1'.$suffix);
        $q->execute([(int)$marker['conversation_id'],$owner,$agentId,(int)$ctx['session_id']]);$returned=$q->fetch(PDO::FETCH_ASSOC);
        if(!$returned||!vp3_profile_visitor_replies_grant_valid_v1($pdo,$returned,$authority,$marker,$lock))vp3_profile_agent_public_unavailable_v1();
    }
    $ctx['profile']=$profile;$ctx['agent']=$agent;$ctx['owner_user']=$ownerUser;$ctx['session']=$session;
    return $ctx;
}

/** Current policy for only the sources actually supplied to inference; no provider calls. */
function vp3_profile_agent_context_authorized_v1(PDO $pdo,array $profile,array $agent,?array $visitor,array $context): bool
{
    $owner=(int)($profile['user_id']??0);
    if($owner<1||count($context)>24||(int)($agent['owner_user_id']??0)!==$owner)return false;
    $principal=user_agent_principal_v236($visitor,$agent,true);$catalog=null;$booking=null;$commerce=null;
    foreach($context as $item){
        if(!is_array($item)||!is_string($item['source']??null))return false;
        $source=$item['source'];
        if(in_array($source,['profile:identity','profile:rules'],true))continue;
        if(preg_match('/^knowledge:([1-9][0-9]*)$/D',$source,$m)){
            $q=$pdo->prepare('SELECT created_by_user_id,visibility,is_published FROM knowledge_items WHERE id=? LIMIT 1');$q->execute([(int)$m[1]]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||(int)$row['created_by_user_id']!==$owner||!user_data_policy_can_use_v236($pdo,$principal,$owner,'knowledge',$m[1],!empty($row['is_published'])&&$row['visibility']==='public'))return false;
        }elseif(preg_match('/^profile:(track|album|show|photo|post|merch):([1-9][0-9]*)$/D',$source,$m)){
            if($catalog===null)$catalog=profile_public_catalog($pdo,$profile,$visitor);
            $kinds=['track'=>'tracks','album'=>'albums','show'=>'shows','photo'=>'photos','post'=>'posts','merch'=>'merch'];$found=null;
            foreach($catalog[$kinds[$m[1]]]??[] as $row)if((int)($row['id']??0)===(int)$m[2]){$found=$row;break;}
            if(!$found||!user_data_policy_can_use_v236($pdo,$principal,$owner,$m[1],$m[2],$m[1]==='show'||($found['visibility']??'public')==='public'))return false;
        }elseif(preg_match('/^homeserver:(memory|knowledge|contacts|tasks|calendar|files|notifications):/D',$source,$m)){
            if(!user_data_policy_can_use_v236($pdo,$principal,$owner,'homeserver_'.$m[1],'*',false))return false;
        }elseif(preg_match('/^agent-brain:transcript-analysis:([1-9][0-9]*)$/D',$source,$m)){
            if(!function_exists('vp3_observation_personal_permission_v1'))require_once __DIR__.'/agent-observation-authority-v1.php';
            $ownerUser=profile_user_row($pdo,$owner);
            if(!$ownerUser||!vp3_observation_personal_permission_v1($pdo,$ownerUser,'agent_brain.access'))return false;
            $q=$pdo->prepare('SELECT user_id,is_active,memory_type FROM agent_memory_items WHERE id=? LIMIT 1');$q->execute([(int)$m[1]]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||(int)$row['user_id']!==$owner||empty($row['is_active'])||!in_array($row['memory_type'],['transcript_analysis','transcript_highlight','transcript_intelligence','transcript_note'],true)
               ||!user_data_policy_can_use_v236($pdo,$principal,$owner,'knowledge','brain:'.$m[1],false))return false;
        }elseif(preg_match('/^profile:booking:([1-9][0-9]*)$/D',$source,$m)){
            if(!function_exists('agent_scheduling_public_schedule_v450')||!function_exists('agent_scheduling_public_events_v450'))return false;
            if($booking===null){$schedule=agent_scheduling_public_schedule_v450($pdo,$owner);$booking=$schedule?agent_scheduling_public_events_v450($pdo,(int)$schedule['id']):[];}
            if(!in_array((int)$m[1],array_map('intval',array_column($booking,'id')),true))return false;
        }elseif(preg_match('/^profile:commerce:([1-9][0-9]*)$/D',$source,$m)){
            if(!function_exists('profile_commerce_products_for_profile_v900'))return false;
            if($commerce===null)$commerce=profile_commerce_products_for_profile_v900($pdo,$profile,true,200);
            if(!in_array((int)$m[1],array_map('intval',array_column($commerce,'id')),true))return false;
        }elseif($source==='profile:webmcp-capabilities'){
            if(!function_exists('vp3_profile_webmcp_agent_capability_context_v190'))return false;
            $current=vp3_profile_webmcp_agent_capability_context_v190($pdo,$profile,$visitor);
            foreach((array)($item['capabilities']??[]) as $capability)if(!in_array($capability,(array)($current['capabilities']??[]),true))return false;
        }else return false;
    }
    return true;
}

/** Must be called with the owner/session row locked, before allocating a new thread. */
function vp3_profile_agent_public_admit_v1(PDO $pdo,array $ctx): void
{
    if(!$pdo->inTransaction())throw new RuntimeException('Message admission requires a transaction.');
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $minute=$sqlite?"datetime('now','-1 minute')":'DATE_SUB(NOW(),INTERVAL 1 MINUTE)';
    $seconds=$sqlite?"datetime('now','-2 seconds')":'DATE_SUB(NOW(),INTERVAL 2 SECOND)';
    $q=$pdo->prepare("SELECT COUNT(*) total,MAX(CASE WHEN m.created_at>$seconds THEN 1 ELSE 0 END) too_fast
      FROM profile_agent_messages m INNER JOIN profile_agent_conversations c ON c.id=m.conversation_id
      WHERE c.owner_user_id=? AND c.profile_session_id=? AND m.sender_type='visitor' AND m.created_at>=$minute");
    $q->execute([(int)$ctx['owner_user_id'],(int)$ctx['session_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if((int)($row['total']??0)>=8||(int)($row['too_fast']??0)>0){
        throw new VP3ProfileAgentPublicException('RATE_LIMITED','Please wait a moment before sending another message.',429);
    }
}

function vp3_profile_agent_public_bound_conversation_v1(PDO $pdo,array $ctx,int $id,bool $lock=false): array
{
    if(isset($ctx['visitor_return_grant'])&&(int)($ctx['visitor_return_grant']['conversation_id']??0)!==$id){
        throw new VP3ProfileAgentPublicException('CONVERSATION_NOT_FOUND','Conversation not found for this Profile Agent.',404);
    }
    $conversation=vp3_profile_agent_public_conversation_v390($pdo,$id,(int)$ctx['owner_user_id'],(int)$ctx['agent_id'],(int)$ctx['session_id'],$lock,$ctx['conversation_authority']??null);
    if(!$conversation)throw new VP3ProfileAgentPublicException('CONVERSATION_NOT_FOUND','Conversation not found for this Profile Agent.',404);
    return $conversation;
}

function vp3_profile_agent_public_create_bound_v1(PDO $pdo,array $ctx): array
{
    $session=vp3_profile_agent_public_event_session_v1($ctx);
    $conversation=profile_agent_conversation_create($pdo,$ctx['profile'],$ctx['agent'],$session,true);
    vp3_profile_agent_conversation_bind_v1($pdo,$conversation,$ctx['conversation_authority']);
    profile_agent_conversation_started_pa4b($pdo,$ctx['profile'],$ctx['agent'],$session,(int)$conversation['id']);
    return $conversation;
}

function vp3_profile_agent_public_event_session_v1(array $ctx): array
{
    $session=$ctx['session'];$visitorId=(int)($ctx['visitor']['id']??0);
    if($visitorId<1||(int)($session['visitor_user_id']??0)!==$visitorId)$session['identity_disclosed']=0;
    $session['visitor_user_id']=$visitorId?:null;
    return $session;
}

/** Reusing a past Agent answer also requires its recorded sources to remain shared. */
function vp3_profile_agent_public_history_v1(PDO $pdo,array $ctx,int $conversationId,int $throughMessageId=0): array
{
    $through=$throughMessageId>0?' AND id<=?':'';
    $q=$pdo->prepare("SELECT sender_type,message,SUBSTR(context_json,1,65537) context_json FROM profile_agent_messages WHERE conversation_id=? AND sender_type IN ('visitor','agent','owner')".$through." ORDER BY id DESC LIMIT 14");
    $q->execute($throughMessageId>0?[$conversationId,$throughMessageId]:[$conversationId]);$history=[];$sourceSets=[];
    foreach(array_reverse($q->fetchAll(PDO::FETCH_ASSOC)) as $row){
        if($row['sender_type']==='visitor'&&$row['context_json']===VP3_PROFILE_CHAT_ATTACHMENT_CONTEXT_V1)continue;
        if($row['sender_type']==='agent'){
            if(strlen((string)$row['context_json'])>65536)continue;
            $metadata=json_decode((string)$row['context_json'],true);$sources=$metadata['source_dependencies']??$metadata['sources']??null;
            if(!is_array($sources)||!array_is_list($sources)||!vp3_profile_agent_public_sources_current_v1($pdo,$ctx,[],[$sources]))continue;
            $sourceSets[]=$sources;
        }
        $history[]=['role'=>$row['sender_type']==='visitor'?'user':'assistant','message'=>(string)$row['message']];
    }
    return ['messages'=>$history,'source_sets'=>$sourceSets];
}

function vp3_profile_agent_public_sources_current_v1(PDO $pdo,array $ctx,array $context,array $historySources): bool
{
    foreach([...$historySources,$context] as $sources){
        if(count($sources)>128)return false;
        foreach(array_chunk($sources,24) as $batch){
            if(!vp3_profile_agent_context_authorized_v1($pdo,$ctx['profile'],$ctx['agent'],$ctx['visitor'],$batch))return false;
        }
    }
    return true;
}

function vp3_profile_agent_public_source_dependencies_v1(array $context,array $historySources): array
{
    $dependencies=[];
    foreach([...$historySources,$context] as $sources){
        foreach($sources as $item){
            $source=(string)($item['source']??'');
            if(in_array($source,['profile:identity','profile:rules'],true))continue;
            $entry=['source'=>$source];
            if($source==='profile:webmcp-capabilities')$entry['capabilities']=array_values(array_unique([...(array)($dependencies[$source]['capabilities']??[]),...(array)($item['capabilities']??[])]));
            $dependencies[$source]=$entry;
            if(count($dependencies)>128)vp3_profile_agent_public_unavailable_v1();
        }
    }
    return array_values($dependencies);
}

function vp3_profile_agent_public_start_v1(PDO $pdo,array $ctx): array
{
    // A call-only offer may compose this canonical start with its own atomic
    // admission. Standalone chat/WebMCP callers retain the original transaction.
    $ownTransaction=!$pdo->inTransaction();
    if($ownTransaction)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT profile_public_start_v1');
    try{
        $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        $q=$pdo->prepare("SELECT id FROM profile_agent_conversations WHERE owner_user_id=? AND profile_agent_id=? AND profile_session_id=? AND status IN ('open','owner_joined','resolved') ORDER BY id DESC LIMIT 20");
        $q->execute([(int)$ctx['owner_user_id'],(int)$ctx['agent_id'],(int)$ctx['session_id']]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$conversation=null;
        foreach($ids as $id){
            $conversation=vp3_profile_agent_public_conversation_v390($pdo,(int)$id,(int)$ctx['owner_user_id'],(int)$ctx['agent_id'],(int)$ctx['session_id'],true,$ctx['conversation_authority']);
            if($conversation)break;
        }
        if(!$conversation){vp3_profile_agent_public_admit_v1($pdo,$ctx);$conversation=vp3_profile_agent_public_create_bound_v1($pdo,$ctx);}
        vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        if($ownTransaction)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT profile_public_start_v1');
    }catch(Throwable $e){if($pdo->inTransaction()){if($ownTransaction)$pdo->rollBack();else{$pdo->exec('ROLLBACK TO SAVEPOINT profile_public_start_v1');$pdo->exec('RELEASE SAVEPOINT profile_public_start_v1');}}throw $e;}
    return vp3_profile_agent_public_state_service_v110($pdo,$ctx,(int)$conversation['id']);
}

function vp3_profile_agent_public_context_v110(PDO $pdo,array $profile,?array $visitor,bool $readOnly=false,int $conversationId=0): array
{
    $owner=(int)($profile['user_id']??0);
    $fresh=$owner>0?profile_for_user($pdo,$owner,false):null;
    if(!$fresh||!hash_equals((string)($profile['username']??''),(string)($fresh['username']??'')))vp3_profile_agent_public_unavailable_v1();
    $profile=$fresh;
    $ownerUser=$owner>0?profile_user_row($pdo,$owner):null;
    if(!$ownerUser
       || !personal_capability_has_v242('profile_agent.access',$ownerUser)
       || !personal_capability_has_v242('profile_chat.access',$ownerUser)){
        throw new VP3ProfileAgentPublicException('PROFILE_AGENT_UNAVAILABLE','This Profile Agent chat is not available.',404);
    }
    if((int)($visitor['id']??0)===$owner){
        throw new VP3ProfileAgentPublicException('OWNER_VISITOR_PREVIEW_REQUIRED','Use visitor preview from your Profile Agent dashboard.',403);
    }
    $agent=profile_active_agent($pdo,$profile);
    if(!$agent){
        throw new VP3ProfileAgentPublicException('PROFILE_AGENT_UNAVAILABLE','This Profile Agent is not available.',404);
    }
    if($readOnly){
        $hash=function_exists('profile_visitor_session_hash_v243')?profile_visitor_session_hash_v243($owner):profile_session_hash($owner);
        $q=$pdo->prepare('SELECT * FROM profile_visit_sessions WHERE owner_user_id=? AND session_key=? LIMIT 1');$q->execute([$owner,$hash]);$session=$q->fetch(PDO::FETCH_ASSOC);
    }else $session=profile_runtime_session($pdo,$owner,$visitor,false);
    if(!is_array($session)||(int)($session['id']??0)<1){
        throw new VP3ProfileAgentPublicException('PROFILE_SESSION_UNAVAILABLE','The visitor session could not be established.',503);
    }
    $ctx=[
        'profile'=>$profile,
        'owner_user_id'=>$owner,
        'owner_user'=>$ownerUser,
        'visitor'=>$visitor,
        'agent'=>$agent,
        'agent_id'=>(int)$agent['id'],
        'session'=>$session,
        'session_id'=>(int)$session['id'],
        'conversation_authority'=>profile_conversation_native_authority_v1($owner,(int)($visitor['id']??0)),
    ];
    $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx);
    if($conversationId>0)$ctx=vp3_profile_visitor_replies_return_context_v1($pdo,$ctx,$conversationId);
    return vp3_profile_agent_public_live_v1($pdo,$ctx);
}

function vp3_profile_agent_public_agent_projection_v110(array $ctx): array
{
    return [
        'id'=>(int)$ctx['agent_id'],
        'name'=>(string)($ctx['agent']['display_name']??''),
        'system_name'=>system_agent_name(),
        'greeting'=>trim((string)($ctx['profile']['profile_agent_greeting']??'')),
    ];
}

function vp3_profile_agent_public_state_service_v110(PDO $pdo,array $ctx,int $conversationId=0,int $replyMessageId=0): array
{
    require_once __DIR__.'/profile-product-promotion-v1.php';
    $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx);
    $messages=[];$conversationState=null;
    if($conversationId>0){
        $conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId);
        $messages=profile_agent_messages($pdo,$conversationId);
        if($replyMessageId>0){
            $q=$pdo->prepare("SELECT id FROM profile_agent_messages WHERE id=? AND conversation_id=? AND sender_type='owner' AND sender_user_id=?");
            $q->execute([$replyMessageId,$conversationId,(int)$ctx['owner_user_id']]);
            if(!$q->fetchColumn())throw new VP3ProfileAgentPublicException('CONVERSATION_REPLY_NOT_FOUND','The selected reply is not available in this conversation.',404);
            // Keep a return link useful after a long conversation. Both bounded
            // halves use the normal message and private-media projections below.
            $q=$pdo->prepare("SELECT id,CASE WHEN sender_type='receipt' THEN 'system' ELSE sender_type END AS sender_type,message,created_at FROM profile_agent_messages WHERE conversation_id=? AND id<=? AND sender_type IN ('visitor','agent','owner','receipt') ORDER BY id DESC LIMIT 60");
            $q->execute([$conversationId,$replyMessageId]);$messages=array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
            $q=$pdo->prepare("SELECT id,CASE WHEN sender_type='receipt' THEN 'system' ELSE sender_type END AS sender_type,message,created_at FROM profile_agent_messages WHERE conversation_id=? AND id>? AND sender_type IN ('visitor','agent','owner','receipt') ORDER BY id ASC LIMIT 60");
            $q->execute([$conversationId,$replyMessageId]);$messages=array_merge($messages,$q->fetchAll(PDO::FETCH_ASSOC));
        }
        $conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId);
        $conversationState=vp3_profile_agent_public_state_v390($conversation);
    }
    $handoff=$conversationId>0?vp3_profile_agent_public_handoff_pa3($pdo,$ctx,$conversationId):null;
    $chat=vp3_profile_handoff_chat_pa3d($pdo,(int)$ctx['owner_user_id'],$conversationId);
    if($conversationId>0)$conversationState=vp3_profile_agent_public_state_v390(vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId));
    $cards=profile_product_promotion_chat_cards_v1($pdo,$ctx['profile'],$conversationId,$messages);
    vp3_profile_agent_public_live_v1($pdo,$ctx);
    return $cards+[
        'agent'=>vp3_profile_agent_public_agent_projection_v110($ctx),
        'conversation'=>$conversationState,
        'handoff'=>$handoff,
        'chat'=>$chat,
        'response'=>vp3_profile_response_projection_v1($pdo,(int)$ctx['owner_user_id'],$conversationId),
    ];
}

function vp3_profile_agent_public_message_service_v110(PDO $pdo,array $ctx,string $query,int $conversationId=0,array $delivery=[]): array
{
    $query=trim($query);
    if($query===''||mb_strlen($query)>2000){
        throw new VP3ProfileAgentPublicException('VALIDATION_FAILED','Enter a message up to 2,000 characters.',422);
    }
    // Native explicit choices use the durable queue; retained signed external
    // callers keep their existing synchronous contract.
    if(($delivery['async']??false)===true||array_key_exists('chat_mode',$delivery)||array_key_exists('continue_live',$delivery))return vp3_profile_agent_public_accept_pa3($pdo,$ctx,$query,$conversationId,$delivery);
    $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx);
    // A retained native caller cannot bypass a thread already owned by the
    // durable service. Its new turn joins the same ordered work queue.
    if($conversationId>0&&($ctx['conversation_authority']['transport']??null)==='native'){
        if(vp3_profile_handoff_exists_pa3d($pdo,(int)$ctx['owner_user_id'],$conversationId))return vp3_profile_agent_public_accept_pa3($pdo,$ctx,$query,$conversationId,$delivery);
    }
    $profile=$ctx['profile'];$owner=(int)$ctx['owner_user_id'];$ownerUser=$ctx['owner_user'];
    $visitor=$ctx['visitor'];$agent=$ctx['agent'];$agentId=(int)$ctx['agent_id'];
    $session=vp3_profile_agent_public_event_session_v1($ctx);$sessionId=(int)$ctx['session_id'];$cid=max(0,$conversationId);$submitted=false;

    $pdo->beginTransaction();
    try{
        $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        if($cid>0)$conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid,true);
        vp3_profile_agent_public_admit_v1($pdo,$ctx);
        if($cid<1){$conversation=vp3_profile_agent_public_create_bound_v1($pdo,$ctx);$cid=(int)$conversation['id'];}
        $conversation=vp3_profile_agent_prepare_visitor_turn_v390($pdo,$conversation);
        $pdo->prepare("INSERT INTO profile_agent_messages (conversation_id,sender_type,sender_user_id,message) VALUES (?,'visitor',?,?)")
            ->execute([$cid,(int)($visitor['id']??0)?:null,$query]);
        $visitorMessageId=(int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE profile_visit_sessions SET last_message_at=NOW(),last_seen_at=NOW() WHERE id=? AND owner_user_id=?')
            ->execute([$sessionId,$owner]);
        $pdo->prepare('UPDATE profile_agent_conversations SET last_summary=?,last_message_at=NOW(),updated_at=NOW() WHERE id=? AND owner_user_id=? AND profile_agent_id=? AND profile_session_id=?')
            ->execute([mb_strimwidth($query,0,900,'…'),$cid,$owner,$agentId,$sessionId]);
        profile_agent_message_received_v1341($pdo,$profile,$agent,$session,$conversation,$visitorMessageId,$query);
        $responseToken=vp3_profile_agent_response_token_v1($pdo,$cid,true);
        if($responseToken==='')vp3_profile_agent_public_unavailable_v1();
        $policy=vp3_profile_response_settings_v1($pdo,$owner,true);
        if($policy['mode']==='user_responses'||vp3_profile_owner_request_pending_v1($pdo,$owner,$cid)){
            vp3_profile_owner_request_create_v1($pdo,$ctx,$conversation,$visitorMessageId,$policy['mode']==='user_responses'?'user_responses':'knowledge_gap');
            $submitted=true;
        }
        vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }

    if($submitted||!vp3_profile_agent_agent_may_reply_v390($conversation)){
        $chat=vp3_profile_handoff_chat_pa3d($pdo,$owner,$cid);
        vp3_profile_agent_public_live_v1($pdo,$ctx);
        return [
            'conversation_id'=>$cid,'answer'=>'','awaiting_owner'=>true,
            'response'=>vp3_profile_response_projection_v1($pdo,$owner,$cid),
            'conversation'=>vp3_profile_agent_public_state_v390($conversation),
            'agent'=>['name'=>(string)$agent['display_name'],'system_name'=>system_agent_name()],
            'chat'=>$chat,
        ];
    }

    $historical=vp3_profile_agent_public_history_v1($pdo,$ctx,$cid);
    $history=$historical['messages'];$historySources=$historical['source_sets'];
    $context=profile_agent_context($pdo,$profile,$agent,$visitor,$query);
    if(function_exists('profile_agent_transcript_brain_context_v255')){
        foreach(profile_agent_transcript_brain_context_v255($pdo,$ownerUser,$agent,$visitor,$query,$cid) as $item)$context[]=$item;
    }
    if(function_exists('vp3_profile_webmcp_agent_capability_context_v190')){
        $capabilityContext=vp3_profile_webmcp_agent_capability_context_v190($pdo,$profile,$visitor);
        if(!empty($capabilityContext['capabilities']))$context[]=$capabilityContext;
    }
    if(count($context)>24)$context=array_slice($context,0,24);
    $sourceDependencies=vp3_profile_agent_public_source_dependencies_v1($context,$historySources);
    if(!vp3_profile_agent_public_sources_current_v1($pdo,$ctx,$context,$historySources))vp3_profile_agent_public_unavailable_v1();
    vp3_profile_agent_public_live_v1($pdo,$ctx);

    $guard=static function()use($pdo,$ctx,$context,$historySources):void{
        if(!vp3_profile_agent_public_sources_current_v1($pdo,$ctx,$context,$historySources))vp3_profile_agent_public_unavailable_v1();
        vp3_profile_agent_public_live_v1($pdo,$ctx);
    };
    $generation=vp3_profile_answer_generate_v1($pdo,$ctx,$query,$history,$context,$guard);
    $answer=$generation['answer'];$answerMode=$generation['answer_mode'];$needsOwner=$generation['needs_owner'];$profileHome=$generation['homeserver_compute'];
    if($needsOwner){$context=[];$historySources=[];$sourceDependencies=[];}

    $sources=[];
    foreach($context as $c){
        if(!in_array((string)$c['source'],['profile:identity','profile:rules'],true)){
            $sources[]=['source'=>(string)$c['source'],'title'=>(string)$c['title']];
        }
    }

    require_once __DIR__.'/profile-product-promotion-v1.php';
    $promotionKey=!$needsOwner&&$answerMode!=='configured_greeting'
        ?profile_product_promotion_match_v1($pdo,$profile,$query,$context):null;
    $pdo->beginTransaction();
    try{
        vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        $current=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid,true);
        $policy=vp3_profile_response_settings_v1($pdo,$owner,true);
        if($policy['mode']==='user_responses'||(int)$policy['revision']!==(int)$generation['response_policy_revision']){
            $generation=vp3_profile_answer_owner_v1($policy['mode']==='user_responses'?'user_responses':'service_unavailable',(int)$policy['revision']);
            $answer='';$answerMode=$generation['answer_mode'];$needsOwner=true;$context=[];$historySources=[];$sourceDependencies=[];$sources=[];$promotionKey=null;
        }
        if(!vp3_profile_agent_public_sources_current_v1($pdo,$ctx,$context,$historySources))vp3_profile_agent_public_unavailable_v1();
        vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        $current=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid,true);
        if(!vp3_profile_agent_agent_may_reply_v390($current)||!hash_equals($responseToken,vp3_profile_agent_response_token_v1($pdo,$cid))){
            $chat=vp3_profile_handoff_chat_pa3d($pdo,$owner,$cid);vp3_profile_agent_public_live_v1($pdo,$ctx,true);
            $pdo->commit();
            return [
                'conversation_id'=>$cid,'answer'=>'',
                'awaiting_owner'=>vp3_profile_agent_status_v390($current)==='owner_joined'||vp3_profile_owner_request_pending_v1($pdo,$owner,$cid),
                'response'=>vp3_profile_response_projection_v1($pdo,$owner,$cid),
                'conversation'=>vp3_profile_agent_public_state_v390($current),
                'agent'=>['name'=>(string)$agent['display_name'],'system_name'=>system_agent_name()],
                'chat'=>$chat,
            ];
        }
        if($needsOwner){
            vp3_profile_owner_request_create_v1($pdo,$ctx,$current,$visitorMessageId,(string)$generation['owner_request_reason']);
            vp3_profile_agent_response_token_v1($pdo,$cid,true);
            $response=vp3_profile_response_projection_v1($pdo,$owner,$cid);$chat=vp3_profile_handoff_chat_pa3d($pdo,$owner,$cid);
            vp3_profile_agent_public_live_v1($pdo,$ctx,true);$pdo->commit();
            return ['conversation_id'=>$cid,'answer'=>'','sources'=>[],'answer_mode'=>$answerMode,'awaiting_owner'=>true,'response'=>$response,
                'conversation'=>vp3_profile_agent_public_state_v390($current),'agent'=>vp3_profile_agent_public_agent_projection_v110($ctx),'chat'=>$chat];
        }
        $messageContext=['sources'=>$sources,'source_dependencies'=>$sourceDependencies,'answer_mode'=>$answerMode];
        if($promotionKey!==null)$messageContext['product_promotion_key']=$promotionKey;
        if(!empty($profileHome['attempted'])){
            $messageContext['homeserver_compute']=[
                'success'=>!empty($profileHome['success']),
                'failure_class'=>mb_strimwidth(trim((string)($profileHome['failure_class']??'none')),0,80,''),
                'provider'=>mb_strimwidth(trim((string)($profileHome['provider']??'')),0,80,''),
                'model'=>mb_strimwidth(trim((string)($profileHome['model']??'')),0,160,''),
                'execution'=>is_array($profileHome['execution']??null)?$profileHome['execution']:null,
            ];
        }
        $pdo->prepare("INSERT INTO profile_agent_messages (conversation_id,sender_type,sender_user_id,message,context_json) VALUES (?,'agent',NULL,?,?)")
            ->execute([$cid,$answer,json_encode($messageContext,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)]);
        $answerMessageId=(int)$pdo->lastInsertId();
        if(function_exists('vp3_profile_attention_message_sent_pa4b'))vp3_profile_attention_message_sent_pa4b($pdo,$current,$answerMessageId);
        $pdo->prepare('UPDATE profile_agent_conversations SET last_message_at=NOW(),updated_at=NOW() WHERE id=? AND owner_user_id=? AND profile_agent_id=? AND profile_session_id=?')
            ->execute([$cid,$owner,$agentId,$sessionId]);
        if(!vp3_profile_agent_public_sources_current_v1($pdo,$ctx,$context,$historySources))vp3_profile_agent_public_unavailable_v1();
        $chat=vp3_profile_handoff_chat_pa3d($pdo,$owner,$cid);
        vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }

    return [
        'conversation_id'=>$cid,'answer'=>$answer,'sources'=>$sources,'answer_mode'=>$answerMode,
        'response'=>vp3_profile_response_projection_v1($pdo,$owner,$cid),
        'conversation'=>vp3_profile_agent_public_state_v390($current),
        'agent'=>['name'=>(string)$agent['display_name'],'system_name'=>system_agent_name()],
        'chat'=>$chat,
    ];
}

function vp3_profile_agent_public_poll_service_v110(PDO $pdo,array $ctx,int $conversationId,int $afterId=0): array
{
    require_once __DIR__.'/profile-product-promotion-v1.php';
    if($conversationId<1){
        throw new VP3ProfileAgentPublicException('VALIDATION_FAILED','conversation_id is required.',422);
    }
    $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx);
    $conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId);
    $s=$pdo->prepare("SELECT id,sender_type,message,created_at FROM profile_agent_messages WHERE conversation_id=? AND id>? AND sender_type IN ('visitor','agent','owner','receipt') ORDER BY id ASC LIMIT 50");
    $s->execute([$conversationId,max(0,$afterId)]);
    $messages=$s->fetchAll()?:[];
    foreach($messages as &$message){if($message['sender_type']==='receipt')$message['sender_type']='system';}unset($message);
    $conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId);
    $handoff=vp3_profile_agent_public_handoff_pa3($pdo,$ctx,$conversationId);
    $chat=vp3_profile_handoff_chat_pa3d($pdo,(int)$ctx['owner_user_id'],$conversationId);
    $conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId);
    $cards=profile_product_promotion_chat_cards_v1($pdo,$ctx['profile'],$conversationId,$messages);
    vp3_profile_agent_public_live_v1($pdo,$ctx);
    return $cards+['conversation'=>vp3_profile_agent_public_state_v390($conversation),'handoff'=>$handoff,'chat'=>$chat,'response'=>vp3_profile_response_projection_v1($pdo,(int)$ctx['owner_user_id'],$conversationId)];
}

/** A projection read never advances a deadline, claims work or calls a model. */
function vp3_profile_agent_public_handoff_pa3(PDO $pdo,array $ctx,int $conversationId): ?array
{
    if(!function_exists('vp3_profile_handoff_schema_ready_pa3'))require_once __DIR__.'/profile-agent-handoff-pa3.php';
    if(!vp3_profile_handoff_schema_ready_pa3($pdo))return null;
    $state=vp3_profile_handoff_public_pa3($pdo,(int)$ctx['owner_user_id'],$conversationId);
    return $state?:null;
}

/** Native admission is durable before the HTTP request returns. */
function vp3_profile_agent_public_accept_pa3(PDO $pdo,array $ctx,string $query,int $conversationId,array $delivery): array
{
    require_once __DIR__.'/profile-agent-handoff-pa3.php';
    require_once __DIR__.'/profile-agent-accepted-turn-pa3.php';
    $chatMode=vp3_profile_handoff_chat_mode_pa3d(array_key_exists('chat_mode',$delivery)?$delivery['chat_mode']:'auto');
    $continueLive=array_key_exists('continue_live',$delivery)?$delivery['continue_live']:false;
    if(!is_bool($continueLive)||($continueLive&&$chatMode!=='live'))vp3_profile_handoff_error_pa3('HANDOFF_INVALID',422);
    $attachment=$delivery['attachment']??null;
    $imageEdit=$delivery['image_edit']??null;
    if($imageEdit!==null){
        require_once __DIR__.'/profile-image-edit-v1.php';
        if($attachment!==null||$chatMode!=='agent'||$continueLive||!is_array($imageEdit))vp3_profile_image_edit_error_v1('Choose the Profile Agent for photo editing.');
        $ctx['profile_image_edit_fingerprint']=$imageEdit['fingerprint'];$ctx['image_edit_prompt']=$query;
    }
    if($attachment!==null){
        require_once __DIR__.'/profile-chat-attachments-v1.php';
        if($conversationId<1||$query!==VP3_PROFILE_CHAT_ATTACHMENT_MESSAGE_V1)vp3_profile_chat_attachment_owner_required_v1();
        $ctx['profile_attachment_fingerprint']=$attachment['fingerprint'];
    }
    $requestId=$delivery['client_request_id']??'';
    if(!is_string($requestId)||($requestId!==''&&!preg_match('/^[a-f0-9]{32}$/D',$requestId)))throw new VP3ProfileAgentPublicException('VALIDATION_FAILED','The message retry identifier is invalid.',422);
    if($requestId==='')$requestId=bin2hex(random_bytes(16));
    $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx);
    if(($ctx['conversation_authority']['transport']??null)!=='native')vp3_profile_agent_public_unavailable_v1();
    // DDL must not implicitly commit the message, attention and job transaction.
    vp3_profile_handoff_ensure_schema_pa3($pdo);
    $cid=max(0,$conversationId);$duplicate=false;
    $pdo->beginTransaction();
    try{
        // SQLite needs its writer lock before any transaction reads; MySQL uses
        // the same owner row to serialize allowance and input admission.
        if($imageEdit!==null)vp3_ai_service_usage_lock_owner_v1($pdo,(int)$ctx['owner_user_id']);
        $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        if($cid>0)$conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid,true);
        $turn=vp3_profile_handoff_retry_pa3($pdo,$ctx,$requestId,$query,$chatMode,$continueLive);
        if($turn){
            if($cid>0&&$cid!==(int)$turn['conversation_id'])throw new VP3ProfileAgentPublicException('HANDOFF_CONFLICT','This retry belongs to another conversation.',409);
            $cid=(int)$turn['conversation_id'];$conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid,true);$duplicate=true;
        }else{
            if($attachment!==null)vp3_profile_chat_attachment_admit_v1($pdo,$conversation,$chatMode,$continueLive);
            vp3_profile_agent_public_admit_v1($pdo,$ctx);
            if($cid<1){$conversation=vp3_profile_agent_public_create_bound_v1($pdo,$ctx);$cid=(int)$conversation['id'];}
            $conversation=vp3_profile_agent_prepare_visitor_turn_v390($pdo,$conversation);
            $owner=(int)$ctx['owner_user_id'];$sessionId=(int)$ctx['session_id'];$agentId=(int)$ctx['agent_id'];
            $pdo->prepare("INSERT INTO profile_agent_messages (conversation_id,sender_type,sender_user_id,message,context_json) VALUES (?,'visitor',?,?,?)")
                ->execute([$cid,(int)($ctx['visitor']['id']??0)?:null,$query,$attachment===null?null:VP3_PROFILE_CHAT_ATTACHMENT_CONTEXT_V1]);
            $visitorMessageId=(int)$pdo->lastInsertId();
            if($attachment!==null)vp3_profile_chat_attachment_save_v1($pdo,$owner,$visitorMessageId,$attachment);
            if($imageEdit!==null)vp3_profile_image_edit_admit_v1($pdo,$ctx,$conversation,$visitorMessageId,$imageEdit);
            $pdo->prepare('UPDATE profile_visit_sessions SET last_message_at=NOW(),last_seen_at=NOW() WHERE id=? AND owner_user_id=?')->execute([$sessionId,$owner]);
            $pdo->prepare('UPDATE profile_agent_conversations SET last_summary=?,last_message_at=NOW(),updated_at=NOW() WHERE id=? AND owner_user_id=? AND profile_agent_id=? AND profile_session_id=?')
                ->execute([mb_strimwidth($query,0,900,'…'),$cid,$owner,$agentId,$sessionId]);
            profile_agent_message_received_v1341($pdo,$ctx['profile'],$ctx['agent'],vp3_profile_agent_public_event_session_v1($ctx),$conversation,$visitorMessageId,$query);
            $ctx['accepted_message_sha256']=hash('sha256',$query);
            $turn=vp3_profile_handoff_admit_pa3($pdo,$ctx,$conversation,$visitorMessageId,$requestId,vp3_profile_agent_accepted_snapshot_pa3($ctx),$chatMode,$continueLive);
            if($imageEdit!==null)vp3_profile_image_edit_bind_v1($pdo,$turn);
            if($attachment!==null&&$turn['state']!=='owner_claimed')vp3_profile_chat_attachment_owner_required_v1();
            // Admission supersedes any older synchronous request on this thread.
            vp3_profile_agent_response_token_v1($pdo,$cid,true);
        }
        if(!$duplicate&&$chatMode==='live'){vp3_profile_handoff_tick_pa3($pdo,(int)$ctx['owner_user_id'],$cid);$turn=vp3_profile_handoff_row_pa3($pdo,(int)$turn['id'],true);}
        $conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$cid,true);
        $handoff=vp3_profile_handoff_projection_pa3($turn)+vp3_profile_handoff_dispatch_projection_pa3($pdo,(int)$ctx['owner_user_id'],$cid);$chat=vp3_profile_handoff_chat_pa3d($pdo,(int)$ctx['owner_user_id'],$cid);
        vp3_profile_agent_public_live_v1($pdo,$ctx,true);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    return ['conversation_id'=>$cid,'visitor_message_id'=>(int)$turn['visitor_message_id'],'client_request_id'=>$requestId,
        'answer'=>'','accepted'=>true,'duplicate'=>$duplicate,'awaiting_owner'=>vp3_profile_agent_status_v390($conversation)==='owner_joined'||vp3_profile_owner_request_pending_v1($pdo,(int)$ctx['owner_user_id'],$cid),
        'response'=>vp3_profile_response_projection_v1($pdo,(int)$ctx['owner_user_id'],$cid),
        'conversation'=>vp3_profile_agent_public_state_v390($conversation),'agent'=>vp3_profile_agent_public_agent_projection_v110($ctx),
        'handoff'=>$handoff,'chat'=>$chat]+($attachment!==null?['attachment'=>['name'=>$attachment['name'],'mime'=>$attachment['mime'],'bytes'=>$attachment['bytes']]]:[]);
}

/** Exact-turn POST assistance uses the same durable claim as the Cloud runner. */
function vp3_profile_agent_public_dispatch_pa3(PDO $pdo,array $ctx,int $conversationId,int $turnId): array
{
    if($conversationId<1||$turnId<1)throw new VP3ProfileAgentPublicException('VALIDATION_FAILED','Choose a saved visitor turn.',422);
    require_once __DIR__.'/profile-agent-handoff-pa3.php';
    require_once __DIR__.'/profile-agent-accepted-turn-pa3.php';
    $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx);
    vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId);
    $turn=vp3_profile_handoff_row_pa3($pdo,$turnId);
    if(!$turn||(int)$turn['owner_user_id']!==(int)$ctx['owner_user_id']||(int)$turn['conversation_id']!==$conversationId
       ||(int)$turn['profile_agent_id']!==(int)$ctx['agent_id']||(int)$turn['profile_session_id']!==(int)$ctx['session_id']
       ||(int)$turn['visitor_user_id']!==(int)($ctx['visitor']['id']??0)
       ||($turn['transport']??null)!==($ctx['conversation_authority']['transport']??null)
       ||!hash_equals((string)$turn['credential_hash'],(string)$ctx['conversation_authority']['credential_hash']))vp3_profile_agent_public_unavailable_v1();
    // The admitted-turn checker revalidates persisted authority during inference.
    // Releasing PHP's file lock allows the owner to claim/reply concurrently.
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    vp3_profile_handoff_dispatch_pa3($pdo,$turnId);
    // No answer text is returned from this slow request. A fresh authenticated
    // poll obtains the result, including after a member switches account.
    return ['conversation_id'=>$conversationId,'turn_id'=>$turnId,'dispatch_checked'=>true];
}

function vp3_profile_agent_public_request_owner_v110(PDO $pdo,array $ctx,int $conversationId,string $reason=''): array
{
    if($conversationId<1){
        throw new VP3ProfileAgentPublicException('VALIDATION_FAILED','conversation_id is required.',422);
    }
    $reason=trim($reason);
    if(mb_strlen($reason)>1000){
        throw new VP3ProfileAgentPublicException('VALIDATION_FAILED','Owner assistance reason is too long.',422);
    }
    $question=$reason!==''?$reason:'Visitor requested owner assistance.';
    $pdo->beginTransaction();
    try{
        $ctx=vp3_profile_agent_public_live_v1($pdo,$ctx,true);
        $conversation=vp3_profile_agent_public_bound_conversation_v1($pdo,$ctx,$conversationId,true);
        profile_agent_needs_owner($pdo,$ctx['profile'],$ctx['agent'],vp3_profile_agent_public_event_session_v1($ctx),$conversation,$question);
        vp3_profile_agent_public_live_v1($pdo,$ctx,true);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    return [
        'requested'=>true,
        'conversation'=>vp3_profile_agent_public_state_v390($conversation),
        'agent'=>['name'=>(string)$ctx['agent']['display_name'],'system_name'=>system_agent_name()],
    ];
}
