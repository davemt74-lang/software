<?php
declare(strict_types=1);

/** A tool request linked to a post can coexist with the prior specialist decision. */
function vp3_initiative_decision_reply_v1(array $state): array
{
    $saved=$state['specialist_decision_v1']??null;
    if(is_array($saved)&&($saved['linked_reply_message_id']??null)===($state['last_reply_message_id']??null)){
        return array_intersect_key($saved,['message_id'=>true,'hash'=>true,'revision'=>true]);
    }
    $messageId=$state['last_reply_message_id']??0;
    return ['message_id'=>$messageId,'hash'=>$state['last_reply_hash']??'','revision'=>$messageId>0?($state['revision']??0):0];
}

/** Verify the saved owner turn before using its response outside the Chat feed. */
function vp3_initiative_engagement_reply_verified_v1(PDO $pdo,array $user,int $cid,int $messageId,array $state): bool
{
    $decision=vp3_initiative_decision_reply_v1($state);
    $replyId=$decision['message_id']??null;
    if (!is_int($replyId) || $replyId <= $messageId || !is_string($decision['hash'] ?? null)) return false;
    $query = $pdo->prepare("SELECT message,context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
    $query->execute([$replyId,$cid,(int)$user['id']]);
    $reply = $query->fetch(PDO::FETCH_ASSOC);
    $context=json_decode((string)($reply['context_json']??''),true);
    if(isset($context['initiative_reply_tool_v1']))return false;
    $text = $reply['message']??null;
    return is_string($text) && hash_equals($decision['hash'],hash('sha256',$text));
}

/** Read only canonical owner decision events for this exact Agent. */
function vp3_initiative_engagement_events_v1(PDO $pdo,int $owner,int $agentId,?int $cid,int $limit,?string $since=null,array $checkInPrimaries=[],string $sourceTool='chat.check_in'): array
{
    if($owner<1||$agentId<0||($cid!==null&&$cid<1)||!in_array($sourceTool,['chat.check_in','canvas.prepare'],true))return [];
    $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
    $jsonGoal="CASE WHEN JSON_VALID(r.goal) THEN r.goal ELSE '{}' END";
    $jsonEvent="CASE WHEN JSON_VALID(e.metadata_json) THEN e.metadata_json ELSE '{}' END";
    $intent="JSON_EXTRACT($jsonEvent,'$.intent')";
    if(!$sqlite)$intent="JSON_UNQUOTE($intent)";
    $scope=$agentId===0?'(r.agent_id IS NULL OR r.agent_id=0)':'r.agent_id=?';
    $params=[$owner];
    if($agentId>0)$params[]=$agentId;
    if($cid!==null){
        $scope.=" AND CAST(JSON_EXTRACT($jsonGoal,'$.binding.conversation_id') AS ".($sqlite?'INTEGER':'UNSIGNED').')=?';
        $params[]=$cid;
    }
    if($since!==null){$scope.=' AND e.created_at>=?';$params[]=$since;}
    if($checkInPrimaries){
        $tool="JSON_EXTRACT($jsonGoal,'$.tool')";$primary="JSON_EXTRACT($jsonGoal,'$.primary')";
        if(!$sqlite){$tool="JSON_UNQUOTE($tool)";$primary="JSON_UNQUOTE($primary)";}
        $scope.=" AND $tool=? AND $primary IN (".implode(',',array_fill(0,count($checkInPrimaries),'?')).')';
        $params=array_merge($params,[$sourceTool],$checkInPrimaries);
    }
    try{
        $q=$pdo->prepare("SELECT e.id,e.run_id,e.metadata_json,r.goal FROM agent_workflow_events e
            JOIN agent_workflow_runs r ON r.id=e.run_id AND r.owner_user_id=e.owner_user_id
            WHERE e.owner_user_id=? AND $scope AND e.event_type='initiative_owner_decision' AND e.actor_kind='owner'
              AND r.source_kind='agent_initiative' AND r.capability_key='initiative.prepare' AND r.status='completed'
              AND $intent IN ('discuss','advance','defer','decline','resolve')
            ORDER BY e.id DESC LIMIT ".max(1,min(32,$limit)));
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }catch(PDOException $error){return [];}
}

function vp3_initiative_youtube_interest_ref_v1(string $source): ?string
{
    if(!preg_match('/\A(?:youtube-interest-checkin:(artist|topic):|(artist|topic)-interest:)([a-f0-9]{64})\z/D',$source,$match))return null;
    return ($match[1]!==''?$match[1]:$match[2]).'-interest:'.$match[3];
}

/** This wake-up key contains no owner text and does not reopen a source. */
function vp3_initiative_engagement_revision_v1(PDO $pdo,array $user,array $binding): string
{
    $cid=(int)($binding['conversation_id']??0);
    $events=vp3_initiative_engagement_events_v1($pdo,(int)($user['id']??0),(int)($binding['agent_id']??0),$cid,1);
    require_once __DIR__.'/agent-discovery-v1.php';
    $revision=isset($events[0]['id'])?(string)$events[0]['id']:'';
    $direction=vp3_education_direction_v1($pdo,$user,$binding,vp3_discovery_read_v1($pdo,$user,$binding));
    return $direction?hash('sha256',json_encode([$revision,$direction],JSON_THROW_ON_ERROR)):$revision;
}

/** Reuse the immutable origin receipt, not the current evidence lookup. The caller owns current source/consent checks. */
function vp3_initiative_youtube_interest_feedback_v1(PDO $pdo,array $user,int $agentId,array $interestRefs,?DateTimeImmutable $now=null,?array &$decisions=null): array
{
    if($decisions!==null)$decisions=[];
    $owner=(int)($user['id']??0);
    if(!$interestRefs||$owner<1||$agentId<0||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return [];
    $wanted=[];$primaries=[];
    foreach(array_slice($interestRefs,0,48) as $ref){
        if(!is_string($ref)||!preg_match('/\A(artist|topic)-interest:([a-f0-9]{64})\z/D',$ref,$match)||isset($wanted[$ref]))continue;
        $wanted[$ref]=true;
        $primaries[]=$ref;
        $primaries[]='youtube-interest-checkin:'.$match[1].':'.$match[2];
    }
    if(!$wanted)return [];
    $at=($now??new DateTimeImmutable())->getTimestamp();
    $since=gmdate('Y-m-d H:i:s',$at-604800);
    $events=vp3_initiative_engagement_events_v1($pdo,$owner,$agentId,null,32,$since,$primaries);
    if(!$events)return [];
    require_once __DIR__.'/agent-initiative-followthrough-v1.php';
    try{$principal=vp3_initiative_principal_v1($pdo,$user,$agentId);}
    catch(Throwable $error){return [];}
    $seen=[];$feedback=[];
    $replyEpoch=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'UNIX_TIMESTAMP(created_at)':"strftime('%s',created_at)";
    foreach($events as $event){
        $goal=json_decode((string)$event['goal'],true);
        $source=$goal['primary']??null;
        if(($goal['tool']??null)!=='chat.check_in'||!is_string($source))continue;
        $interestRef=vp3_initiative_youtube_interest_ref_v1($source);
        if($interestRef===null)continue;
        if(!isset($wanted[$interestRef])||isset($seen[$interestRef]))continue;
        $cid=$goal['binding']['conversation_id']??null;
        $metadata=json_decode((string)$event['metadata_json'],true);
        $messageId=$metadata['message_id']??null;$replyId=$metadata['reply_message_id']??null;
        $intent=$metadata['intent']??null;
        if(!is_int($cid)||!is_int($messageId)||!is_int($replyId)||$replyId<=$messageId||!is_string($intent))continue;
        try{
            $post=vp3_initiative_followthrough_origin_load_v1($pdo,$user,$principal,$cid,$messageId);
            $state=$post['state'];
            $decision=vp3_initiative_decision_reply_v1($state);
            if((int)$post['run']['id']!==(int)$event['run_id']||($decision['message_id']??null)!==$replyId
                ||($state['last_intent']??null)!==$intent
                ||($post['context']['initiative_output']['type']??null)!=='initiative_chat_check_in'
                ||($state['interest_confirmed']??false)!==($metadata['interest_confirmed']??false))continue;
            $q=$pdo->prepare("SELECT message,$replyEpoch AS created_at_epoch FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
            $q->execute([$replyId,$cid,$owner]);$reply=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_string($reply['message']??null)||!hash_equals($decision['hash'],hash('sha256',$reply['message'])))continue;
        }catch(Throwable $error){continue;}
        $seen[$interestRef]=true;
        if(in_array($intent,['discuss','advance'],true)&&($state['interest_confirmed']??false)===true)$feedback[$interestRef]='positive';
        elseif(in_array($intent,['defer','decline','resolve'],true))$feedback[$interestRef]='suppress';
        $savedAt=(int)($reply['created_at_epoch']??0);
        if($decisions!==null&&isset($feedback[$interestRef])&&$savedAt>0&&$savedAt<=$at){
            $decisions[$interestRef]=['intent'=>$intent,'at'=>$savedAt];
        }
    }
    return $feedback;
}

/**
 * Exact-source Canvas decisions survive switching the linked Chat. The caller
 * supplies its currently authorized evidence; this projection neither fetches
 * source content nor grants permission to build. Reconsideration needs a new
 * primary source revision or a separately verified explicit owner request.
 */
function vp3_initiative_canvas_feedback_v1(PDO $pdo,array $user,int $agentId,array $evidence,?DateTimeImmutable $now=null): array
{
    $owner=(int)($user['id']??0);
    if($owner<1||$agentId<0||!$evidence
        ||(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null))return [];
    $wanted=[];
    foreach(array_slice($evidence,0,48,true) as $ref=>$source){
        $revision=is_array($source)?($source['revision']??null):null;
        if(is_string($ref)&&$ref!==''&&strlen($ref)<=256&&!preg_match('/[\x00-\x1f\x7f]/',$ref)
            &&is_string($revision)&&preg_match('/\A[a-f0-9]{64}\z/D',$revision))$wanted[$ref]=$revision;
    }
    if(!$wanted)return [];
    $events=vp3_initiative_engagement_events_v1($pdo,$owner,$agentId,null,32,null,array_keys($wanted),'canvas.prepare');
    if(!$events)return [];
    require_once __DIR__.'/agent-initiative-followthrough-v1.php';
    try{$principal=vp3_initiative_principal_v1($pdo,$user,$agentId);}
    catch(Throwable){return [];}
    $at=($now??new DateTimeImmutable())->getTimestamp();$seen=[];$feedback=[];
    $replyEpoch=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'UNIX_TIMESTAMP(created_at)':"strftime('%s',created_at)";
    foreach($events as $event){
        $goal=json_decode((string)$event['goal'],true);
        $source=$goal['primary']??null;
        if(($goal['tool']??null)!=='canvas.prepare'||!is_string($source)||!isset($wanted[$source])||isset($seen[$source]))continue;
        $metadata=json_decode((string)$event['metadata_json'],true);
        $cid=$goal['binding']['conversation_id']??null;$messageId=$metadata['message_id']??null;
        $replyId=$metadata['reply_message_id']??null;$intent=$metadata['intent']??null;
        if(!is_int($cid)||$cid<1||!is_int($messageId)||$messageId<1||!is_int($replyId)||$replyId<=$messageId
            ||!in_array($intent,['discuss','advance','defer','decline','resolve'],true))continue;
        try{
            // Origin validation proves the immutable completed run, receipt and
            // displayed proposal without reopening that historical Chat's data.
            $post=vp3_initiative_followthrough_origin_load_v1($pdo,$user,$principal,$cid,$messageId);
            $state=$post['state'];$output=$post['context']['initiative_output']??null;
            $decision=vp3_initiative_decision_reply_v1($state);
            if((int)$post['run']['id']!==(int)$event['run_id']||($post['goal']['tool']??null)!=='canvas.prepare'
                ||($post['goal']['primary']??null)!==$source||($decision['message_id']??null)!==$replyId
                ||($state['last_intent']??null)!==$intent||!is_array($output)
                ||($output['type']??null)!=='initiative_canvas'
                ||!in_array($output['status']??null,['proposal_ready','draft_queued'],true)
                ||($output['parent_run_id']??null)!==(int)$event['run_id']
                ||($output['source_ref']??null)!==$source||($output['source_revision']??null)!==$wanted[$source]
                ||($post['goal']['sources'][$source]??null)!==$wanted[$source])continue;
            $query=$pdo->prepare("SELECT message,$replyEpoch AS created_at_epoch FROM chat_messages
                WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
            $query->execute([$replyId,$cid,$owner]);$reply=$query->fetch(PDO::FETCH_ASSOC);
            $savedAt=(int)($reply['created_at_epoch']??0);
            if(!is_string($reply['message']??null)||!hash_equals((string)$decision['hash'],hash('sha256',$reply['message']))
                ||$savedAt<1||$savedAt>$at)continue;
        }catch(Throwable){continue;}
        $seen[$source]=true;
        $feedback[$source]=['intent'=>$intent,
            'disposition'=>in_array($intent,['defer','decline','resolve'],true)?'suppress':'positive',
            'at'=>$savedAt,'source_revision'=>$wanted[$source],'build_permission'=>false];
    }
    return $feedback;
}
