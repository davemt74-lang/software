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

/** An answer only affects this conversation. A statement about completion
 * is not evidence of a source mutation. Never infer consent from a reply. */
function vp3_finding_disposition_v3(string $answer,bool $explicit):string
{
    if(!$explicit)return 'discuss';
    return match(true){
        (bool)preg_match('/\A(?:no(?:,? (?:thanks|thank you))?|decline|please decline)[.!]*\z/iu',$answer)=>'decline',
        (bool)preg_match('/\A(?:not now|later|defer|maybe later|ask me later)[.!]*\z/iu',$answer)=>'defer',
        (bool)preg_match('/\A(?:done|already done|resolved|already handled)[.!]*\z/iu',$answer)=>'resolve',
        (bool)preg_match('/\A(?:correction|correct this)\s*[:—-]\s*\S/iu',$answer)=>'correct',
        default=>'discuss',
    };
}

function vp3_finding_state_v3(string $disposition):string
{
    return match($disposition){
        'decline'=>'declined','defer'=>'deferred','resolve'=>'owner_resolved','correct'=>'corrected',default=>'discussed',
    };
}

// Short controls need a factual acknowledgment even when inference is unavailable.
function vp3_finding_acknowledgment_v3(array $advisory):?string
{
    if(empty($advisory['finding_question'])||($advisory['no_action']??null)!==true)return null;
    return match($advisory['owner_decision']??''){
        'decline'=>'I’ve closed this suggestion. I’ll leave it aside while the facts stay the same.',
        'defer'=>'I’ve set this question aside. No reminder is scheduled. You can reopen it, or I can ask again if the facts change.',
        'correct'=>'I saved your correction with this question. The source record is unchanged.',
        'resolve'=>'I marked this conversation item as handled. I haven’t verified the underlying work.',
        default=>null,
    };
}

/** Read-only DDD attribution. Verify both ends and grant lineage in bulk.
 * Each new answer has its own digest, so a later correction cannot erase
 * earlier participation. Legacy links need the matching assistant digest. */
function vp3_finding_receipts_v3(PDO $db,int $owner,int $agent,int $cid,array $replyIds):array
{
    $ids=array_slice(array_unique(array_filter(array_map('intval',$replyIds),static fn(int $n):bool=>$n>0)),0,200);
    if(!$ids||$owner<1||$agent<0||$cid<1)return [];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $q=$db->prepare("SELECT id,message,context_json FROM chat_messages WHERE conversation_id=? AND user_id=? AND role='user' AND id IN ($slots)");
    $q->execute([$cid,$owner,...$ids]);
    $links=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $ctx=json_decode((string)$row['context_json'],true,32);
        $link=$ctx['finding_reply_v2']??null;$mid=$link['question_id']??null;$rid=(int)$row['id'];
        if(!is_int($mid)||$mid<=0||$mid>=$rid||!is_bool($link['explicit']??null)
            ||isset($ctx['initiative_reply_anchor_v1'])||isset($ctx['initiative_reply_tool_v1']))continue;
        $query=(string)$row['message'];$answer=$query;
        if($link['explicit']){
            $prefix='Regarding question #'.$mid.' —';
            if(!str_starts_with($query,$prefix))continue;
            $answer=trim(substr($query,strlen($prefix)));
        }
        $hash=hash('sha256',$query);
        if(array_key_exists('hash',$link)&&$link['hash']!==$hash)continue;
        $answer=trim(preg_replace('/\A(?:my answer is|in answer to your question|to answer your question)\b[\s,:–—-]*/iu','',$answer)??'');
        if($answer==='')continue;
        $disp=vp3_finding_disposition_v3($answer,$link['explicit']);
        if(isset($link['hash'])&&($link['disposition']??null)!==$disp)continue;
        $links[$mid][$rid]=[$link,$hash,$disp];
    }
    if(!$links)return [];
    $slots=implode(',',array_fill(0,count($links),'?'));
    $q=$db->prepare("SELECT m.id,m.message,m.context_json,e.id AS event_id,d.decision_id,d.report_id,d.role_id,d.authority,d.policy_revision
        FROM chat_messages m JOIN vp3_specialist_events_v1 e ON e.message_id=m.id AND e.chat_id=m.conversation_id
        JOIN vp3_owner_decisions_v6 d ON d.owner_id=e.owner_id AND d.agent_id=e.agent_id AND d.chat_id=e.chat_id
            AND d.policy_revision=e.policy_revision AND d.report_id=e.source_key AND d.role_id=e.specialist AND d.message_id=m.id AND d.kind='report'
        JOIN vp3_role_journal_v3 j ON j.entry_key=d.report_id AND j.authority=d.authority AND j.status='verified'
            AND j.owner_id=d.owner_id AND j.agent_id=d.agent_id AND j.chat_id=d.chat_id AND j.role_id=d.role_id
            AND j.policy_revision=d.policy_revision AND j.kind='report' AND j.run_id=d.run_id AND j.ob1_epoch>0
        WHERE m.role='assistant' AND m.user_id IS NULL AND m.conversation_id=? AND e.owner_id=? AND e.agent_id=?
            AND e.kind='review_finding' AND e.state IN ('posted','recovered') AND m.id IN ($slots)");
    $q->execute([$cid,$owner,$agent,...array_keys($links)]);
    $out=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $ctx=json_decode((string)$row['context_json'],true,32);$mid=(int)$row['id'];
        if(!is_array($ctx)||!vp3_finding_question_v2($ctx)||$ctx['owner_decision_id']!==$row['decision_id']
            ||$ctx['specialist_event_id']!==(int)$row['event_id']||$ctx['owner_report_id']!==$row['report_id'])continue;
        $last=$ctx['finding_answer_v2']??null;
        if(!is_int($last['message_id']??null))continue;
        $questionHash=hash('sha256',(string)$row['message']);
        foreach($links[$mid] as $rid=>[$link,$hash,$disp]){
            if(isset($link['hash'])&&($link['question_hash']??null)!==$questionHash)continue;
            if(($link['decision_id']??null)!==$row['decision_id']||$last['message_id']<$rid)continue;
            if($last['message_id']===$rid){
                if(($last['hash']??null)!==$hash||($last['disposition']??$disp)!==$disp)continue;
            }elseif(!isset($link['hash']))continue;
            $out[$rid]=['question_id'=>$mid,'reply_id'=>$rid,'role'=>$row['role_id'],'authority'=>$row['authority'],
                'revision'=>$row['policy_revision'],'disposition'=>$disp];
        }
    }
    return $out;
}

function vp3_finding_receipt_v3(PDO $db,int $owner,int $agent,int $cid,int $replyId,?int $questionId=null):?array
{
    $item=vp3_finding_receipts_v3($db,$owner,$agent,$cid,[$replyId])[$replyId]??null;
    return $item&&($questionId===null||$item['question_id']===$questionId)?$item:null;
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
    $disposition=vp3_finding_disposition_v3($answer,$explicit);
    if($answer===''||($disposition==='discuss'&&vp3_initiative_followthrough_short_v1($answer))
        ||preg_match('/\A(?:approve[d]?|proceed|confirm(?:ed)?|send it|do that|execute)[.!?\s]*\z/iu',$answer))return $clarify;
    $agent=(int)($principal['agent_id']??0);
    if(vp3_participant_scope_v1()!==null||($principal['kind']??null)!==($agent>0?'user_agent':'system')
        ||(int)($principal['viewer_user_id']??0)!==(int)$user['id']
        ||($agent>0&&(int)($principal['owner_user_id']??0)!==(int)$user['id']))
        throw new RuntimeException('Use the private owner Chat for this reply.',403);
    return vp3_initiative_followthrough_transaction_v1($db,static function()use($db,$user,$agent,$cid,$mid,$replyId,$query,$authority,$explicit,$disposition):array{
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
        $anchor=['question_id'=>$mid,'decision_id'=>$ctx['owner_decision_id'],'explicit'=>$explicit,
            'disposition'=>$disposition,'hash'=>hash('sha256',$query),'question_hash'=>hash('sha256',$question['text'])];
        if(isset($reply['finding_reply_v2'])&&$reply['finding_reply_v2']!==$anchor)
            throw new RuntimeException('The selected question changed.',409);
        $receipt=['message_id'=>$replyId,'hash'=>$anchor['hash'],'disposition'=>$disposition];
        if(isset($ctx['finding_answer_v2'])&&($ctx['finding_answer_v2']['message_id']??0)>=$replyId
            &&$ctx['finding_answer_v2']!==$receipt)throw new RuntimeException('The saved reply changed.',409);
        $ctx['finding_answer_v2']=$receipt;
        $reply['finding_reply_v2']=$anchor;
        $reply['skip_brain_archive']=true;
        $write=$db->prepare('UPDATE chat_messages SET context_json=? WHERE id=? AND conversation_id=?');
        $write->execute([json_encode($ctx,JSON_THROW_ON_ERROR),$mid,$cid]);
        $write->execute([json_encode($reply,JSON_THROW_ON_ERROR),$replyId,$cid]);
        return ['handled'=>true,'sources'=>[],'advisory_context'=>['kind'=>'initiative_followthrough',
            'finding_question'=>$question['text'],'state'=>vp3_finding_state_v3($disposition),
            'owner_decision'=>$disposition,'scheduled'=>false,'deferred_without_schedule'=>$disposition==='defer',
            'no_action'=>true,'private_work_only'=>true]];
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
    $answer=vp3_initiative_answer_excerpt_v3($text,$budget-mb_strlen($post));
    if(!$answer)return null;
    $disp=$saved['disposition']??'discuss';
    if(!is_string($disp)||($anchor['disposition']??'discuss')!==$disp||($anchor['hash']??$saved['hash'])!==$saved['hash'])return null;
    if($disp==='resolve')$answer['outcome_kind']='owner_reported_conversation_closed';
    if($disp==='defer')$answer+=['scheduled'=>false,'reconsideration'=>'owner_request_or_material_change'];
    return ['message_id'=>$mid,'agent_post'=>$post,'state'=>vp3_finding_state_v3($disp),'owner_decision'=>$disp,
        'source_refs'=>[$ctx['owner_report_id']]]+$answer;
}
