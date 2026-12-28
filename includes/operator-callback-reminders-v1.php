<?php
declare(strict_types=1);

require_once __DIR__.'/operator-daily-brief-v1.php';
require_once __DIR__.'/section12-data.php';
require_once __DIR__.'/phone-transactions-v1.php';

/** Called by the reminder cron and by the activity check for an open private Chat. */
function vp3_callback_reminder_tick_v1(PDO $pdo,?array $chat=null,?int $now=null): int
{
    if(!table_exists('phone_callback_reminder_receipts_v1')||!table_exists('user_calendar_events'))return 0;
    $until=gmdate('Y-m-d H:i:s',$now??time());
    $due=" FROM phone_return_schedules_v1 s JOIN user_calendar_events e ON e.id=s.event_id AND e.owner_user_id=s.owner_user_id
        JOIN phone_browser_deliveries_v1 d ON d.owner_user_id=s.owner_user_id AND d.chat_message_id=s.anchor AND d.event_key LIKE 'call:%'
        JOIN users u ON u.id=s.owner_user_id AND u.is_active=1
        WHERE e.status='active' AND e.recurrence='none' AND e.agent_notifications=1 AND e.start_at_utc<=?
        AND NOT EXISTS(SELECT 1 FROM phone_callback_reminder_receipts_v1 seen WHERE seen.owner_user_id=s.owner_user_id AND seen.event_id=e.id)";
    $args=[$until];
    if($chat!==null){
        $due.=' AND s.owner_user_id=? AND d.chat_agent_id=? AND d.conversation_id=?';
        array_push($args,$chat['owner_user_id'],$chat['agent_id'],$chat['conversation_id']);
    }
    // Advance past ineligible accounts so an unavailable Operator cannot block another owner's reminder.
    $cursor=0;$sent=0;
    do{
        $q=$pdo->prepare('SELECT s.owner_user_id,s.event_id,s.anchor,d.conversation_id,d.chat_agent_id'.$due.' AND e.id>? ORDER BY e.id LIMIT 50');
        $q->execute([...$args,$cursor]);$batch=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        foreach($batch as $candidate){
            $id=(int)$candidate['event_id'];$cursor=$id;$owner=(int)$candidate['owner_user_id'];
            $result=vp3_phone_transaction_v1($pdo,function()use($pdo,$due,$args,$id,$owner){
                section12_lock_owner($pdo,$owner);
                $q=$pdo->prepare('SELECT s.anchor,d.conversation_id,d.chat_agent_id'.$due.' AND e.id=? AND s.owner_user_id=?');
                $q->execute([...$args,$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
                if(!$row)return ['sent'=>0];
                $cid=(int)$row['conversation_id'];$agent=(int)$row['chat_agent_id'];$anchor=(int)$row['anchor'];
                $card=vp3_operator_daily_brief_v1($pdo,['id'=>$owner],$agent,$cid,0,$anchor);
                if($card===null)return ['sent'=>0];
                $group=$card['items'][0]??null;
                $mid=null;
                if($group&&$group['scheduled_event_id']===$id){
                    $context=['source'=>'operator_callback_reminder','event_id'=>$id,'skip_brain_archive'=>true];
                    $stamp=gmdate('Y-m-d H:i:s');
                    $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
                        VALUES(?,NULL,'assistant','Operator callback reminder.',?,?)")->execute([$cid,json_encode($context,JSON_THROW_ON_ERROR),$stamp]);
                    $mid=(int)$pdo->lastInsertId();
                    require_once __DIR__.'/cloud-alert-wake-v1.php';
                    require_once __DIR__.'/owner-alert-events-v3.php';
                    vp3_owner_alert_event_v3($pdo,$owner,'agent_post',(string)$mid);
                    vp3_cloud_alert_wake_v1($pdo);
                    $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE user_id=? AND id=?')->execute([$stamp,$owner,$cid]);
                }
                $pdo->prepare('INSERT INTO phone_callback_reminder_receipts_v1(owner_user_id,event_id,anchor,chat_message_id) VALUES(?,?,?,?)')
                    ->execute([$owner,$id,$anchor,$mid]);
                return ['sent'=>$mid===null?0:1];
            });
            $sent+=$result['sent'];
        }
    }while(count($batch)===50);
    return $sent;
}

/** Only a delivered receipt can project a card. The saved message contains no caller details. */
function vp3_callback_reminder_history_v1(PDO $pdo,array $user,int $agent,int $cid,array $row,array $context,?int $now=null,bool $withRequest=true): array
{
    $view=['source'=>'operator_callback_reminder','skip_brain_archive'=>true];
    $row['message']='Operator callback reminder.';
    try{
        $id=$context['event_id']??0;
        $q=$pdo->prepare("SELECT r.anchor FROM phone_callback_reminder_receipts_v1 r
            JOIN phone_return_schedules_v1 s ON s.owner_user_id=r.owner_user_id AND s.anchor=r.anchor AND s.event_id=r.event_id
            JOIN user_calendar_events e ON e.owner_user_id=s.owner_user_id AND e.id=s.event_id
            JOIN phone_browser_deliveries_v1 d ON d.owner_user_id=s.owner_user_id AND d.chat_message_id=s.anchor AND d.event_key LIKE 'call:%'
            WHERE r.owner_user_id=? AND r.event_id=? AND r.chat_message_id=? AND d.conversation_id=? AND d.chat_agent_id=?
            AND e.status='active' AND e.agent_notifications=1 AND e.recurrence='none'");
        $q->execute([$user['id'],$id,$row['id'],$cid,$agent]);$anchor=(int)$q->fetchColumn();$q->closeCursor();
        $card=$anchor?vp3_operator_daily_brief_v1($pdo,$user,$agent,$cid,0,$anchor,$withRequest):null;
        $group=$card['items'][0]??null;
        if($group&&$group['scheduled_event_id']===$id){
            $due=strtotime($group['scheduled_at'])<=($now??time());
            $view['operator_brief']=['count'=>1,'items'=>[$group],'reminder'=>$due?'due':'scheduled'];
        }
    }catch(PDOException){/* During an upgrade, retain only the neutral message. */}
    $row['context_json']=json_encode($view,JSON_THROW_ON_ERROR);
    return $row;
}
