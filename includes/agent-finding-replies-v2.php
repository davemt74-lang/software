<?php
declare(strict_types=1);

/** A reference in the composer selects a saved question, never a tool.
 * Without that reference only an immediate, clearly directed answer qualifies. */
function vp3_finding_question_v2(?array $context):bool
{
    return ($context['source']??null)==='specialist_event_v1'
        &&($context['finding_question_v2']??null)===true
        &&is_int($context['specialist_event_id']??null)
        &&is_string($context['owner_decision_id']??null)&&is_string($context['owner_report_id']??null);
}

/** Recheck the exact delivered question, including current native evidence,
 * on both write and recall. A historical display receipt cannot grant access. */
function vp3_finding_current_question_v2(PDO $db,array $user,int $agent,int $cid,int $mid):?array
{
    require_once __DIR__.'/specialist-events-v1.php';
    require_once __DIR__.'/agent-ob1-commitments-v4.php';
    require_once __DIR__.'/agent-finding-engagement-v1.php';
    $q=$db->prepare("SELECT id,message,context_json FROM chat_messages
        WHERE id=? AND conversation_id=? AND role='assistant' AND user_id IS NULL");
    $q->execute([$mid,$cid]);$post=$q->fetch(PDO::FETCH_ASSOC);
    $ctx=json_decode((string)($post['context_json']??''),true,32);
    if(!is_array($ctx)||!vp3_finding_question_v2($ctx))return null;
    $q=$db->prepare("SELECT * FROM vp3_specialist_events_v1 WHERE id=? AND owner_id=? AND agent_id=? AND chat_id=?
        AND message_id=? AND kind='review_finding' AND state IN ('posted','recovered')");
    $q->execute([$ctx['specialist_event_id'],$user['id'],$agent,$cid,$mid]);$event=$q->fetch(PDO::FETCH_ASSOC);
    if(!$event||vp3_owner_event_id_v6($event)!==$ctx['owner_decision_id']||$event['source_key']!==$ctx['owner_report_id']
        ||!vp3_ob1_target_v4($db,$event)||vp3_role_event_v3($db,$event)!==$mid)return null;
    $live=vp3_specialist_event_scope_v1($db,$event)['user'];
    $text=vp3_engagement_history_v1($db,$event,$live,$post,false);
    if($text===null)return null;
    return ['text'=>$text,'context'=>$ctx];
}

function vp3_finding_reply_v2(PDO $db,array $user,array $principal,int $cid,int $replyId,string $query,?callable $authority):?array
{
    $explicit=str_starts_with($query,'Regarding question #');
    $clarify=['handled'=>true,'clarification_required'=>true,'sources'=>[],
        'advisory_context'=>['kind'=>'initiative_followthrough','no_action'=>true,
            'clarification_required'=>true,'reason'=>'ambiguous_proposal']];
    $mid=0;$answer=$query;
    if($explicit){
        if(!preg_match('/\ARegarding question #([1-9][0-9]*) —\s*(.*)\z/usD',$query,$m))return $clarify;
        $mid=vp3_initiative_followthrough_id_v1($m[1]);$answer=trim($m[2]);
        if(!$mid||$mid>=$replyId||$answer==='')return $clarify;
    }else{
        if(!vp3_initiative_followthrough_short_v1($query)
            &&!preg_match('/\A(?:my answer is|in answer to your question|to answer your question)\b/iu',$query))return null;
        $q=$db->prepare("SELECT id,role,context_json,created_at FROM chat_messages WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 2");
        $q->execute([$cid,$replyId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$prior=$rows[0]??[];
        $ctx=json_decode((string)($prior['context_json']??''),true,32);
        if(($prior['role']??'')!=='assistant'||!is_array($ctx)||!vp3_finding_question_v2($ctx)
            ||!vp3_initiative_followthrough_recent_post_v1((string)$prior['created_at']))return null;
        if(($rows[1]['role']??null)==='assistant')return $clarify;
        $mid=(int)$prior['id'];
    }
    $answer=trim(preg_replace('/\A(?:my answer is|in answer to your question|to answer your question)\b[\s,:–—-]*/iu','',$answer)??'');
    if($answer===''||vp3_initiative_followthrough_short_v1($answer)
        ||preg_match('/\A(?:approve[d]?|proceed|confirm(?:ed)?|send it|do that|execute)[.!?\s]*\z/iu',$answer))return $clarify;
    $agent=(int)($principal['agent_id']??0);
    if(vp3_participant_scope_v1()!==null||($principal['kind']??null)!==($agent>0?'user_agent':'system')
        ||(int)($principal['viewer_user_id']??0)!==(int)$user['id']
        ||($agent>0&&(int)($principal['owner_user_id']??0)!==(int)$user['id']))
        throw new RuntimeException('Use the private owner Chat for this reply.',403);
    return vp3_initiative_followthrough_transaction_v1($db,static function()use($db,$user,$agent,$cid,$mid,$replyId,$query,$authority,$explicit):array{
        if($authority)$authority();
        require_once __DIR__.'/private-owner-chat-v1.php';
        // Match the other Chat writers' owner-first lock order.
        vp3_private_owner_chat_scope_v1($db,$user,$agent,$cid,true,true);
        $question=vp3_finding_current_question_v2($db,$user,$agent,$cid,$mid);
        if(!$question)throw new RuntimeException('That finding is no longer current.',409);
        $turn=vp3_initiative_followthrough_latest_turn_v1($db,(int)$user['id'],$cid,$replyId);
        if(!$turn||$turn['role']!=='user'||(int)$turn['user_id']!==(int)$user['id']||!hash_equals((string)$turn['message'],$query))
            throw new RuntimeException('A newer owner turn changed this request.',409);
        $reply=json_decode((string)($turn['context_json']??'{}'),true,32);
        if(!is_array($reply)||isset($reply['initiative_reply_anchor_v1'])||isset($reply['initiative_reply_tool_v1']))
            throw new RuntimeException('That reply is already associated.',409);
        $ctx=$question['context'];
        $anchor=['question_id'=>$mid,'decision_id'=>$ctx['owner_decision_id'],'explicit'=>$explicit];
        if(isset($reply['finding_reply_v2'])&&$reply['finding_reply_v2']!==$anchor)
            throw new RuntimeException('The selected question changed.',409);
        $receipt=['message_id'=>$replyId,'hash'=>hash('sha256',$query)];
        if(isset($ctx['finding_answer_v2'])&&($ctx['finding_answer_v2']['message_id']??0)>=$replyId
            &&$ctx['finding_answer_v2']!==$receipt)throw new RuntimeException('The saved reply changed.',409);
        $ctx['finding_answer_v2']=$receipt;
        $reply['finding_reply_v2']=$anchor;
        $reply['skip_brain_archive']=true;
        $write=$db->prepare('UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=?');
        $write->execute([json_encode($ctx,JSON_THROW_ON_ERROR),$mid,$cid]);
        $write->execute([json_encode($reply,JSON_THROW_ON_ERROR),$replyId,$cid]);
        return ['handled'=>true,'sources'=>[],'advisory_context'=>['kind'=>'initiative_followthrough',
            'finding_question'=>$question['text'],'state'=>'discussed','no_action'=>true,'private_work_only'=>true]];
    });
}

/** Read the newest verified response only. Preserve older links on user turns,
 * without copying private text into workflow records or owner feedback. */
function vp3_finding_memory_v2(PDO $db,array $user,int $agent,int $cid,int $mid,?array $refs,int $budget):?array
{
    $question=vp3_finding_current_question_v2($db,$user,$agent,$cid,$mid);
    if(!$question)return null;
    $ctx=$question['context'];$saved=$ctx['finding_answer_v2']??null;$rid=$saved['message_id']??null;
    if(!is_int($rid)||$rid<=$mid||!is_string($saved['hash']??null)
        ||($refs!==null&&!isset($refs[$ctx['owner_report_id']])))return null;
    $q=$db->prepare("SELECT message,context_json FROM chat_messages WHERE id=? AND conversation_id=? AND user_id=? AND role='user'");
    $q->execute([$rid,$cid,$user['id']]);$turn=$q->fetch(PDO::FETCH_ASSOC);
    $reply=json_decode((string)($turn['context_json']??''),true,32);$anchor=$reply['finding_reply_v2']??null;
    if(($anchor['question_id']??null)!==$mid||($anchor['decision_id']??null)!==$ctx['owner_decision_id']
        ||isset($reply['initiative_reply_tool_v1'])||isset($reply['initiative_reply_anchor_v1'])
        ||!hash_equals($saved['hash'],hash('sha256',(string)$turn['message'])))return null;
    $text=$turn['message'];
    if(!empty($anchor['explicit'])){
        $prefix='Regarding question #'.$mid.' —';
        if(!str_starts_with($text,$prefix))return null;
        $text=substr($text,strlen($prefix));
    }
    $post=vp3_initiative_engagement_text_v1($question['text'],min(380,$budget));
    $answer=vp3_initiative_engagement_text_v1($text,min(220,$budget-mb_strlen($post)));
    if($answer==='')return null;
    return ['message_id'=>$mid,'agent_post'=>$post,'state'=>'discussed','owner_decision'=>'discuss',
        'owner_reply'=>$answer,'source_refs'=>[$ctx['owner_report_id']]];
}
