<?php
declare(strict_types=1);

/** Called only after checking the assessment, owner, Chat, current grants and source revisions.
 * Send the minimum source references. Existing endpoints still authorize every operation.
 */
function vp3_morning_brief_actions_v1(PDO $pdo,array $user,int $agent,int $cid,array $verified): array
{
    $actions=[];$principal=null;$covered=[];
    foreach($verified as $ref=>$source){
        if(($source['trigger']??null)==='conflict'&&isset($source['related_ref']))$covered[$source['related_ref']]=true;
    }
    foreach($verified as $ref=>$source){
        if(isset($covered[$ref])||in_array($source['status']??null,['resolved','cancelled','completed'],true))continue;
        $urgent=($source['priority']??null)==='high'||in_array($source['trigger']??null,['overdue','conflict','due_today','starts_soon'],true);
        $action=['title'=>$source['title'],'next'=>$source['next_step']?:$source['question'],'urgent'=>$urgent];
        if($source['specialist']==='gmail'){
            $mail=$source['source_action']??[];
            if(($mail['type']??null)!=='gmail_triage'||!preg_match('/\A[a-f0-9]{64}\z/D',$mail['item_ref']??'')
                ||(int)($mail['generation']??0)<1)continue;
            $action+=['kind'=>'gmail','item_ref'=>$mail['item_ref'],'generation'=>(int)$mail['generation'],
                'revision'=>(int)($source['triage_revision']??0),'priority'=>($source['triage_attention']??null)==='act_soon'];
        }elseif($source['specialist']==='tasks'&&preg_match('/\Aoffice:task:([1-9][0-9]{0,14})\z/D',$ref,$match)){
            try{
                require_once __DIR__.'/agent-task-controls-v1.php';
                if(!$principal){
                    $principal=vp3_agent_chat_principal_v380($user,$agent?vp3_agent_chat_resolve_agent_v380($pdo,$user,$agent):null);
                    vp3_task_controls_scope_v1($pdo,$user,$principal,$cid);
                }
                $task=vp3_task_controls_record_v1($pdo,$user,$principal,'task',(int)$match[1]);
                if($task['archived_at']!==null||in_array($task['status'],['completed','cancelled'],true))continue;
                $action+=['kind'=>'task','id'=>$task['id'],'revision'=>$task['revision'],'due'=>(string)$task['due_at']];
                $reminder=$task['reminder'];
                if(($reminder['status']??null)==='active'){
                    $q=$pdo->prepare("SELECT id,wake_at FROM agent_reminder_occurrences_v1 WHERE owner_user_id=? AND reminder_id=?
                        AND status='pending'".reminder_current_alert_sql_v1('agent_reminder_occurrences_v1')." ORDER BY scheduled_at DESC,id DESC LIMIT 1");
                    $q->execute([(int)$user['id'],(int)$reminder['id']]);
                    $pending=$q->fetch(PDO::FETCH_ASSOC);
                    if($pending&&strtotime($pending['wake_at'])<=time())$action['occurrence']=(int)$pending['id'];
                }
                if(!$reminder)$action['can_remind']=true;
            }catch(Throwable $error){
                $principal=null;
                if(function_exists('agent_runtime_v125_trace'))agent_runtime_v125_trace('morning_brief.task_unavailable',['error_class'=>get_class($error)]);
                continue;
            }
        }elseif($source['specialist']==='planning'&&preg_match('/\Aplanning:calendar:event:([1-9][0-9]{0,14})\z/D',$ref,$match)){
            $action+=['kind'=>'calendar','id'=>(int)$match[1],'start'=>$source['start_at']??null];
            $other=$source['related_ref']??'';
            if(($source['trigger']??null)==='conflict'&&isset($verified[$other])
                &&preg_match('/\Aplanning:calendar:event:([1-9][0-9]{0,14})\z/D',$other,$linked)){
                $action['conflict']=['title'=>$verified[$other]['title'],'id'=>(int)$linked[1]];
            }
        }else continue;
        $actions[]=$action;
    }
    usort($actions,static fn(array $a,array $b):int=>$b['urgent']<=>$a['urgent']);
    return $actions;
}
