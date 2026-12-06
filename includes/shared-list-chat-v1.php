<?php
declare(strict_types=1);

/** Two read-only questions about canonical list membership and phone assignments. */
function vp3_shared_list_question_v1(string $query): ?array
{
    $query=rtrim(trim($query),"?.! \t\n\r");
    if(preg_match('/^what(?:[’\']s| is) (?:left|remaining) on (?:the |my |our )?(.+? list|list .+)$/iu',$query,$m))
        return ['remaining',trim($m[1]),''];
    if(preg_match('/^who(?:[’\']s| is) (?:getting|picking up|handling) (?:the )?(.+?)(?: (?:on|from) (?:the |my |our )?(.+? list))?$/iu',$query,$m))
        return ['claim',trim($m[2]??''),trim($m[1])];
    return null;
}

function vp3_shared_list_answer_v1(PDO $pdo,array $user,array $principal,int $cid,array $question): array
{
    require_once __DIR__.'/agent-task-controls-v1.php';
    if($cid<1)throw new RuntimeException('Open a conversation first.',403);
    vp3_task_controls_scope_v1($pdo,$user,$principal,$cid);
    [$kind,$name,$item]=$question;
    $name=vp3_task_list_text_v1($name,120);$item=vp3_task_list_text_v1($item,180);
    $owner=(int)$user['id'];$agent=vp3_task_list_agent_v1($principal);$list=null;
    if($name!==''){
        foreach(array_unique([$name,preg_replace('/^list | list$/iu','',$name)]) as $candidate){
            $list=vp3_task_list_find_v1($pdo,$user,$principal,$candidate);
            if($list)break;
        }
        if(!$list||!vp3_task_controls_active_v1($pdo,$owner,$agent,'list',(int)$list['id']))
            return vp3_task_list_result_v1('I couldn’t find an active list named “'.$name.'”.','show','no_matches');
    }
    $sql="SELECT l.id AS list_id,l.name,t.id,t.subject,t.metadata_json
        FROM agent_task_list_items_v1 i JOIN agent_task_lists_v1 l ON l.id=i.list_id
        JOIN agent_memory_items t ON t.id=i.task_id AND t.user_id=l.owner_user_id
        WHERE l.owner_user_id=? AND l.agent_scope_id=? AND COALESCE(t.user_agent_id,0)=l.agent_scope_id
        AND t.is_active=1 AND t.memory_type IN ('task','commitment')";
    $params=[$owner,$agent];
    if($list){$sql.=' AND l.id=?';$params[]=$list['id'];}
    if($kind==='claim'){$sql.=' AND i.item_key=?';$params[]=vp3_task_list_key_v1($item);}
    $q=$pdo->prepare($sql.' ORDER BY l.name,i.created_at,t.id');$q->execute($params);
    $rows=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        $id=(int)$row['id'];
        if(!vp3_task_controls_active_v1($pdo,$owner,$agent,'list',(int)$row['list_id'])
            ||!vp3_task_controls_active_v1($pdo,$owner,$agent,'task',$id)
            ||!vp3_task_list_task_allowed_v1($pdo,$user,$principal,$id))continue;
        $row['status']=json_decode((string)$row['metadata_json'],true)['task_status']??'open';
        if($kind==='remaining'&&in_array($row['status'],['completed','cancelled'],true))continue;
        $rows[]=$row;
        if(count($rows)===21)break;
    }
    $q->closeCursor();
    if($kind==='remaining'){
        $title=$list['name'];$id=(int)$list['id'];
        $answer=$rows?'Still on “'.$title.'”'."\n• ".implode("\n• ",array_column(array_slice($rows,0,20),'subject')):'No open items remain on “'.$title.'”.';
        if(count($rows)>20)$answer.="\nOpen the list to see the rest.";
    }else{
        if(!$rows)return vp3_task_list_result_v1('I couldn’t find “'.$item.'” on an active list.','show','no_matches');
        if(count($rows)>1)return vp3_task_list_result_v1('Which list do you mean? “'.$item.'” appears on '.implode(', ',array_column(array_slice($rows,0,20),'name')).'.','show','clarification_required');
        $row=$rows[0];$id=(int)$row['list_id'];$title=$row['subject'];
        if(in_array($row['status'],['completed','cancelled'],true))$answer='“'.$title.'” is already '.$row['status'].' on “'.$row['name'].'”.';
        else{
            if(!vp3_task_ft_ready_v4())throw new RuntimeException('List assignments are unavailable.',503);
            $assignment=vp3_task_ft_assignment_v4($pdo,['owner_user_id'=>$owner,'agent_scope_id'=>$agent,'list_id'=>$id],(int)$row['id']);
            $ref=$assignment['assignee_ref'];
            if($ref===null)$answer='“'.$title.'” is available. Nobody has claimed it.';
            else{
                $bound=vp3_task_ft_bound_v4($pdo,$ref,$owner,$agent,$id,time());
                $answer=$bound&&$bound[0]['can_check']?$bound[1]['device_name'].($assignment['response']==='accepted'?' claimed ':' is assigned to ').'“'.$title.'”.':'The phone assigned to “'.$title.'” is unavailable.';
            }
        }
    }
    $result=vp3_task_list_result_v1($answer,'show','read_complete',$id,min(20,count($rows)));
    $result['task_context']=['shared_list_id'=>$id];
    return $result;
}
