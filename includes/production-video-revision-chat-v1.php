<?php
declare(strict_types=1);
require_once __DIR__.'/production-desk-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/phone-tracking-chat-v1.php';

function vp3_desk_video_revision_chat_pending_v1(PDO $pdo,int $owner,int $agent,int $conversation): bool
{
    if (!vp3_desk_video_revisions_ready_v1($pdo)) return false;
    return (bool)vp3_desk_q_v1($pdo,'SELECT 1 FROM vp3_desk_video_revision_signals_v1
        WHERE recipient_id=? AND agent_id=? AND conversation_id=? AND announced=0
        AND (delivered=0 OR message_id IS NOT NULL) LIMIT 1',[$owner,$agent,$conversation])->fetchColumn();
}

/** Deliver after the owner decision commits; never acquire the recipient's Chat
 * lock inside a different member's production mutation. */
function vp3_desk_video_revision_chat_flush_v1(PDO $pdo,?int $owner=null,int $agent=0,int $conversation=0): void
{
    if (!vp3_desk_video_revisions_ready_v1($pdo)||!schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1')) return;
    $sql='SELECT a.*,n.production_id FROM vp3_desk_video_revision_signals_v1 a
        JOIN vp3_desk_nodes_v1 n ON n.id=a.task_id WHERE a.delivered=0';
    $args=[];
    if ($owner!==null) {$sql.=' AND a.recipient_id=? AND a.agent_id=? AND a.conversation_id=?';$args=[$owner,$agent,$conversation];}
    $pending=vp3_desk_q_v1($pdo,$sql.' ORDER BY a.created_epoch,a.event_id LIMIT 8',$args)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pending as $item) {
        try {
            vp3_desk_transaction_v1($pdo,static function() use($pdo,$item): array {
                $recipient=(int)$item['recipient_id'];$aid=(int)$item['agent_id'];$cid=(int)$item['conversation_id'];
                $scope=null;$s=null;
                try {
                    $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$recipient],$aid,$cid,true);
                    $s=vp3_desk_scope_v1($pdo,$recipient,$item['production_id'],true);
                } catch (RuntimeException $e) {
                    if ($e instanceof PDOException||!in_array((int)$e->getCode(),[403,404],true)) throw $e;
                }
                $signal=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_revision_signals_v1 WHERE event_id=?'.vp3_phone_lock_v1($pdo),[$item['event_id']])->fetch(PDO::FETCH_ASSOC);
                if (!$signal||$signal['delivered']) return [];
                $message=null;
                if ($scope&&$s) {
                    $r=vp3_desk_video_revision_row_v1($pdo,$signal['task_id']);
                    $task=$r?vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$r['task_id']])->fetch(PDO::FETCH_ASSOC):null;
                    if ($task&&(int)$task['assignee_id']===$recipient&&$r['request_event_id']===$signal['request_event_id']) {
                        $n=vp3_desk_row_v1($pdo,$s,'nodes',$r['task_id']);
                        $view=vp3_desk_video_revision_view_v1($pdo,$s,$n,$task,$r);
                        if ($view['can_respond']) {
                            $receipt=vp3_phone_chat_store_v1($pdo,$recipient,$aid,$cid,'','Private production revision update.',
                                'video_revise',null,null,$signal['event_id']);
                            $message=(int)$receipt['assistant_message_id'];
                        }
                    }
                }
                // A revoked original Chat or source never causes a reroute into another conversation.
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_signals_v1 SET delivered=1,message_id=?,announced=? WHERE event_id=?',
                    [$message,$message===null?1:0,$signal['event_id']]);
                return [];
            });
        } catch (Throwable $error) {
            error_log('Production revision Chat delivery will retry. '.get_class($error).' (' . $error->getCode().') at '.basename($error->getFile()).':'.$error->getLine());
        }
    }
}

function vp3_desk_video_revision_chat_result_v1(PDO $pdo,array $user,array $receipt): ?array
{
    if (!vp3_desk_video_revisions_ready_v1($pdo)) return null;
    $uid=(int)$user['id'];$aid=(int)$receipt['agent_id'];$cid=(int)$receipt['conversation_id'];$message=(int)$receipt['assistant_message_id'];
    if ($uid!==(int)$receipt['owner_user_id']||$receipt['map_link']!=='video_revise') return null;
    $signal=vp3_desk_q_v1($pdo,'SELECT a.*,n.production_id FROM vp3_desk_video_revision_signals_v1 a
        JOIN vp3_desk_nodes_v1 n ON n.id=a.task_id WHERE a.event_id=? AND a.recipient_id=? AND a.agent_id=?
        AND a.conversation_id=? AND a.message_id=? AND a.delivered=1',
        [$receipt['map_device_id'],$uid,$aid,$cid,$message])->fetch(PDO::FETCH_ASSOC);
    if (!$signal) return null;
    $out=['owner_user_id'=>$uid,'agent_id'=>$aid,'conversation_id'=>$cid,'message_id'=>$message,'specialist'=>'video',
        'coordinator'=>'top_of_mind','signal_key'=>'video-revision:'.$message,'state'=>'unavailable',
        'speech'=>'This production revision request is no longer available.','actions'=>[]];
    try {
        vp3_private_owner_chat_scope_v1($pdo,$user,$aid,$cid);
        $s=vp3_desk_scope_v1($pdo,$uid,$signal['production_id']);
        $r=vp3_desk_video_revision_row_v1($pdo,$signal['task_id']);
        $task=$r?vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$r['task_id']])->fetch(PDO::FETCH_ASSOC):null;
        if (!$task||(int)$task['assignee_id']!==$uid) return $out;
        $n=vp3_desk_row_v1($pdo,$s,'nodes',$r['task_id']);
        $view=vp3_desk_video_revision_view_v1($pdo,$s,$n,$task,$r);
        if (!$view['available']||!$s['write']) return $out;
        $taskUrl=url('/production-desk.php?production='.$s['production']['id'].'&task='.$r['task_id']);
        $out['actions']=[['type'=>'open_url','label'=>'Open revision task','url'=>$taskUrl]];
        if ($r['request_event_id']!==$signal['request_event_id']) {
            $out['state']='updated';$out['speech']='The production revision request was updated. Open the current revision task.';
            return $out;
        }
        $label=match($view['state']) {
            'approved'=>'Video revision approved','awaiting_review'=>'Revised video awaiting approval',
            'in_progress'=>'Video revisions in progress','acknowledged'=>'Video revisions acknowledged',
            'blocked'=>'Video revisions blocked',default=>$signal['signal_kind']==='reminder'?'Video revision reminder':'Video revisions requested',
        };
        $out['state']=$view['state'];
        $out['speech']="Video Specialist · ".$label."\n".$s['production']['title'].' · Version '.$view['requested_version'].' · Priority '.$view['priority']."/10\n".$view['instructions'];
        if ($view['editor_url']!=='') $out['actions'][]=['type'=>'open_url','label'=>'Open editor','url'=>$view['editor_url']];
        if ($view['can_respond']) $out['actions'][]=['type'=>'production_video_revision','id'=>$r['task_id'],'production_id'=>$s['production']['id'],
            'revision'=>(int)$n['revision'],'agent_id'=>$aid,'conversation_id'=>$cid,'message_id'=>$message,
            'acknowledged'=>$view['acknowledged'],'in_progress'=>$view['state']==='in_progress'];
        return $out;
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException||!in_array((int)$e->getCode(),[403,404],true)) throw $e;
        return $out;
    }
}

function vp3_desk_video_revision_chat_updates_v1(PDO $pdo,array $user,int $agent,int $conversation,bool $claim): array
{
    if (!vp3_desk_video_revisions_ready_v1($pdo)) return [];
    $q=vp3_desk_q_v1($pdo,"SELECT t.* FROM vp3_desk_video_revision_signals_v1 a
        JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=a.message_id AND t.owner_user_id=a.recipient_id
            AND t.agent_id=a.agent_id AND t.conversation_id=a.conversation_id AND t.map_link='video_revise'
        JOIN chat_messages m ON m.id=t.assistant_message_id AND m.conversation_id=t.conversation_id AND m.role='assistant'
        WHERE a.recipient_id=? AND a.agent_id=? AND a.conversation_id=? AND a.delivered=1".
        ($claim?' AND a.announced=0':'').' ORDER BY t.assistant_message_id DESC LIMIT 8',[(int)$user['id'],$agent,$conversation]);
    $out=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $receipt) {
        $view=vp3_desk_video_revision_chat_result_v1($pdo,$user,$receipt);
        if ($claim) {
            $updated=vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_signals_v1 SET announced=1 WHERE event_id=? AND message_id=? AND announced=0',
                [$receipt['map_device_id'],$receipt['assistant_message_id']]);
            if ($updated->rowCount()!==1) continue;
        }
        if ($view&&!in_array($view['state'],['unavailable','updated'],true)) $out[]=$view;
    }
    return $out;
}
