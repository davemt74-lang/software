<?php
declare(strict_types=1);

/**
 * Chronological DB rows. Shared conversation display is independent of what
 * may be passed to the owner's model, tools and personal memory.
 */
function vp3_chat_owner_history_v1(array $rows): array
{
    $keep=[];
    $previous=[];
    foreach ($rows as $key=>$row) {
        $cid=(int)($row['conversation_id']??0);
        $context=$row['context_json']??null;
        if(is_string($context))$context=json_decode($context,true);
        if(is_array($context)&&array_key_exists('participant_tasks_v1',$context)){
            // Older clients persisted only the assistant attribution. Exclude
            // the adjacent untagged input in this conversation without rewriting it.
            $prior=$previous[$cid]??null;
            if(($row['role']??'')==='assistant'&&!isset($context['participant_tasks_v1']['input_attributed'])
                &&$prior!==null&&($rows[$prior]['role']??'')==='user'&&empty($rows[$prior]['context_json'])){
                unset($keep[$prior]);
            }
        }else{
            $keep[$key]=$row;
        }
        $previous[$cid]=$key;
    }
    return array_values($keep);
}
