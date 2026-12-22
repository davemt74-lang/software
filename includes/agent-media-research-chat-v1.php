<?php
declare(strict_types=1);

/** A transport cache stores only this reference. Every display reads the
 * canonical saved tool result again under the current private Chat scope. */
function vp3_media_research_chat_project_v1(PDO $pdo,array $user,int $agentId,int $cid,int $messageId,?array $expected=null): array
{
    require_once __DIR__.'/agent-media-research-v1.php';
    $reference=['kind'=>'chat','message_id'=>$messageId];
    if($expected!==null&&(($expected['owner_user_id']??null)!==(int)$user['id']
        ||($expected['agent_id']??null)!==$agentId||($expected['conversation_id']??null)!==$cid
        ||($expected['reference']??null)!==$reference))throw new RuntimeException('Saved research response belongs to another request.',409);
    $entry=vp3_media_research_read_v1($pdo,$user,$agentId,$cid,$reference);
    if($expected!==null)vp3_media_research_assert_hash_v1($entry,(string)($expected['result_hash']??''));
    return ['answer'=>$entry['body'],'sources'=>$entry['sources'],'actions'=>[],'tool_receipt'=>$entry['tool_receipt'],
        'media_research_v1'=>['protocol'=>VP3_MEDIA_RESEARCH_PROTOCOL_V1,'owner_user_id'=>(int)$user['id'],'agent_id'=>$agentId,'conversation_id'=>$cid,
            'reference'=>$entry['reference'],'result_hash'=>$entry['result_hash']],
        'research_canvas_v1'=>$entry['research_canvas_v1']+['owner_user_id'=>(int)$user['id'],'agent_id'=>$agentId,'conversation_id'=>$cid,'message_id'=>$messageId]];
}

/** Never trust a serialized client projection as a current read grant. */
function vp3_media_research_chat_history_v1(PDO $pdo,array $user,int $agentId,int $cid,array $rows): array
{
    foreach($rows as &$row){
        if(($row['role']??null)!=='assistant')continue;
        $context=json_decode((string)($row['context_json']??''),true);
        if(!is_array($context))continue;
        $direct=($context['artist_research_v1']['mode']??null)==='direct'||($context['topic_research_v1']['mode']??null)==='direct';
        $hadReference=array_key_exists('media_research_v1',$context);
        if(!$direct&&!$hadReference)continue;
        require_once __DIR__.'/agent-media-research-v1.php';
        unset($context['media_research_v1']);
        if($direct)unset($context['research_canvas_v1']);
        try{
            if($direct){
                $marker=vp3_media_research_chat_reference_v1($pdo,$user,$agentId,$cid,(int)$row['id']);
                if($marker!==null){
                    $view=vp3_media_research_chat_project_v1($pdo,$user,$agentId,$cid,(int)$row['id'],$marker);
                    $row['message']=$view['answer'];$context['sources']=$view['sources'];$context['actions']=$view['actions'];
                    $context['media_research_v1']=$view['media_research_v1'];
                    $context['research_canvas_v1']=$view['research_canvas_v1'];$context['tool_receipt']=$view['tool_receipt'];
                }elseif(in_array($context['tool_receipt']['status']??null,['read_complete','no_matches'],true)){
                    throw new RuntimeException('Saved research evidence is unavailable.',409);
                }
            }elseif(is_array($context['reminder']??null)){
                require_once __DIR__.'/agent-media-research-reminders-v1.php';
                $saved=$context['reminder'];
                $q=$pdo->prepare('SELECT r.* FROM agent_reminders_v1 r JOIN agent_reminder_occurrences_v1 o ON o.reminder_id=r.id AND o.owner_user_id=r.owner_user_id
                    WHERE r.id=? AND r.owner_user_id=? AND r.conversation_id=? AND o.id=? AND o.message_id=? AND o.scheduled_at=?');
                $q->execute([(int)($saved['id']??0),(int)$user['id'],$cid,(int)($saved['occurrence_id']??0),(int)$row['id'],(string)($saved['scheduled_at']??'')]);
                $reminder=$q->fetch(PDO::FETCH_ASSOC);
                if($reminder){
                    $marker=vp3_media_research_reminder_current_v1($pdo,$reminder,$cid);
                    if($marker!==null&&$marker['agent_id']===$agentId)$context['media_research_v1']=$marker;
                }
            }
        }catch(RuntimeException $error){
            if($error instanceof PDOException||!in_array((int)$error->getCode(),[403,404,409,410,503],true))throw $error;
            if($direct){
                $row['message']='This saved research is unavailable with current access.';
                $context['sources']=$context['actions']=[];
                unset($context['artist_research_v1'],$context['topic_research_v1'],$context['research_canvas_v1']);
            }
        }
        $row['context_json']=json_encode($context,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
    unset($row);
    return $rows;
}
