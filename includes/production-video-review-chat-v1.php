<?php
declare(strict_types=1);
require_once __DIR__.'/production-desk-v1.php';
require_once __DIR__.'/private-owner-chat-v1.php';
require_once __DIR__.'/phone-tracking-chat-v1.php';

function vp3_desk_video_review_chat_scope_v1(PDO $pdo,array $user,int $cid,bool $lock=false): array
{
    $scope=vp3_private_owner_chat_scope_v1($pdo,$user,0,$cid,$lock);
    if (!vp3_desk_q_v1($pdo,'SELECT 1 FROM chat_conversations WHERE id=? AND user_id=? AND '.vp3_desk_video_review_chat_where_v1($pdo),
        [$cid,(int)$user['id']])->fetchColumn()) throw new Vp3PrivateOwnerChatExceptionV1('chat_unavailable');
    return $scope;
}

/** Outbox delivery runs after the contributor's transaction. Locks always go
 * from recipient to private Chat to production; a share never locks another Chat. */
function vp3_desk_video_review_chat_flush_v1(PDO $pdo,?int $owner=null,int $agent=0,int $conversation=0): void
{
    if ($agent!==0||!vp3_desk_video_review_work_ready_v1($pdo)||!schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1')||
        !schema_metadata_table_exists($pdo,'chat_conversations')) return;
    $sql='SELECT a.*,d.production_id FROM vp3_desk_video_review_signals_v1 a
        JOIN vp3_desk_video_deliveries_v1 d ON d.node_id=a.delivery_node_id WHERE a.delivered=0';
    $args=[];
    if ($owner!==null) {$sql.=' AND a.recipient_id=? AND (a.conversation_id=? OR a.conversation_id=0)';$args=[$owner,$conversation];}
    else $sql.=' AND (a.conversation_id>0 OR EXISTS (SELECT 1 FROM chat_conversations c WHERE c.user_id=a.recipient_id AND '.vp3_desk_video_review_chat_where_v1($pdo,'c').'))';
    $rows=vp3_desk_q_v1($pdo,$sql.' ORDER BY a.created_epoch,a.event_id LIMIT 8',$args)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $item) {
        try {
            vp3_desk_transaction_v1($pdo,static function() use($pdo,$item,$conversation,$owner): array {
                $uid=(int)$item['recipient_id'];
                $user=vp3_desk_q_v1($pdo,'SELECT * FROM users WHERE id=?'.vp3_phone_lock_v1($pdo),[$uid])->fetch(PDO::FETCH_ASSOC);
                $cid=(int)$item['conversation_id'];
                $scope=null;$s=null;
                try {
                    if (!$user||empty($user['is_active'])||!has_permission('account.access',$user,true)||!has_permission('chat.access',$user,true))
                        throw new Vp3PrivateOwnerChatExceptionV1('owner_unavailable');
                    if (!$cid) {
                        $cid=$owner!==null?$conversation:vp3_desk_video_review_chat_latest_v1($pdo,$uid);
                        if (!$cid) {
                            // No existing private Chat yet. A real owner session can claim
                            // the signal later; a background worker never opens shared Chat.
                            return [];
                        }
                    }
                    $scope=vp3_desk_video_review_chat_scope_v1($pdo,$user,$cid,true);
                    $s=vp3_desk_scope_v1($pdo,$uid,$item['production_id'],true);
                } catch (RuntimeException $e) {
                    if ($e instanceof PDOException||!in_array((int)$e->getCode(),[403,404],true)) throw $e;
                    if (!(int)$item['conversation_id']&&$owner!==null) return [];
                }
                $signal=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_review_signals_v1 WHERE event_id=?'.vp3_phone_lock_v1($pdo),[$item['event_id']])->fetch(PDO::FETCH_ASSOC);
                if (!$signal||$signal['delivered']||((int)$signal['conversation_id']!==0&&(int)$signal['conversation_id']!==$cid)) return [];
                $message=null;
                if ($scope&&$s&&$s['role']==='owner'&&$s['production']['state']==='active') {
                    $v=vp3_desk_video_revision_source_v1($pdo,$s,$signal['delivery_node_id']);
                    if ($v&&$v['review_state']==='pending') {
                        $receipt=vp3_phone_chat_store_v1($pdo,$uid,0,$cid,'','Private production video review update.','video_review',null,null,$signal['event_id']);
                        $message=(int)$receipt['assistant_message_id'];
                    }
                }
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_signals_v1 SET conversation_id=?,delivered=1,message_id=?,announced=? WHERE event_id=?',
                    [$cid,$message,$message===null?1:0,$signal['event_id']]);
                return [];
            });
        } catch (Throwable $e) {
            error_log('Production Review Inbox Chat delivery will retry. '.get_class($e).' ('.$e->getCode().') at '.basename($e->getFile()).':'.$e->getLine());
        }
    }
}

/** Hydration never reveals a source or actionable decision without live owner authority. */
function vp3_desk_video_review_chat_result_v1(PDO $pdo,array $user,array $receipt): ?array
{
    $uid=(int)$user['id'];$cid=(int)$receipt['conversation_id'];$mid=(int)$receipt['assistant_message_id'];
    if (!vp3_desk_video_review_work_ready_v1($pdo)||$uid!==(int)$receipt['owner_user_id']||(int)$receipt['agent_id']!==0||$receipt['map_link']!=='video_review') return null;
    $signal=vp3_desk_q_v1($pdo,'SELECT a.*,d.production_id FROM vp3_desk_video_review_signals_v1 a
        JOIN vp3_desk_video_deliveries_v1 d ON d.node_id=a.delivery_node_id
        JOIN chat_messages m ON m.id=a.message_id AND m.conversation_id=a.conversation_id AND m.user_id=a.recipient_id AND m.role=\'assistant\'
        WHERE a.event_id=? AND a.recipient_id=? AND a.conversation_id=? AND a.message_id=? AND a.delivered=1',
        [$receipt['map_device_id'],$uid,$cid,$mid])->fetch(PDO::FETCH_ASSOC);
    if (!$signal) return null;
    $out=['owner_user_id'=>$uid,'agent_id'=>0,'conversation_id'=>$cid,'message_id'=>$mid,'specialist'=>'video','coordinator'=>'top_of_mind',
        'signal_key'=>'video-review:'.$mid,'state'=>'unavailable','speech'=>'This production video review is no longer available.','actions'=>[]];
    try {
        vp3_desk_video_review_chat_scope_v1($pdo,$user,$cid);
        $s=vp3_desk_scope_v1($pdo,$uid,$signal['production_id']);
        if ($s['role']!=='owner') return $out;
        $v=vp3_desk_video_revision_source_v1($pdo,$s,$signal['delivery_node_id']);
        if (!$v) return $out;
        $n=vp3_desk_row_v1($pdo,$s,'nodes',$v['node_id']);
        $source=vp3_desk_source_safe_v1($pdo,$s,$n);
        if (!$source['available']) return $out;
        $w=vp3_desk_video_review_work_view_v1($pdo,$s,$v);
        $state=$v['review_state'];$priority=$w['priority'];
        $label=match($state) {
            'pending'=>$signal['signal_kind']==='reminder'?'Video review reminder':'Finished video ready for review',
            'changes_requested'=>'Revisions requested','approved'=>'Video approved','previously_approved'=>'Earlier approved video',
            default=>'Video review updated',
        };
        $out['state']=$state;
        $out['title']=$s['production']['title'].' · Version '.(int)$v['version_number'];
        $out['priority']=$priority;
        $out['chat_url']=url('/chat.php?'.http_build_query(['agent'=>'system','conversation_id'=>$cid,'message_id'=>$mid]));
        $out['speech']='Video Specialist · '.$label."\n".$s['production']['title'].' · Version '.(int)$v['version_number'].' · Priority '.$priority.'/10'.($priority===10?' (Urgent)':'');
        if ($w['due_epoch']&&$state==='pending') $out['speech'].="\nReview deadline: ".(new DateTimeImmutable('@'.$w['due_epoch']))->setTimezone(new DateTimeZone($w['timezone']))->format('D, M j, g:i A T');
        $out['actions']=[['type'=>'open_url','label'=>'Preview exact video','url'=>$source['preview_url']],
            ['type'=>'open_url','label'=>'Open production review','url'=>url('/production-desk.php?production='.$v['production_id'].'&source='.$v['node_id'])]];
        if ($state==='pending'&&$s['production']['state']==='active') $out['actions'][]=[
            'type'=>'production_video_review','id'=>$v['node_id'],'production_id'=>$v['production_id'],'revision'=>(int)$n['revision'],
            'review_token'=>vp3_desk_video_review_token_v1($pdo,$v,$n),'task_revision'=>$w['task_revision'],'can_schedule'=>$w['can_schedule'],
            'agent_id'=>0,'conversation_id'=>$cid,'message_id'=>$mid];
        return $out;
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException||!in_array((int)$e->getCode(),[403,404],true)) throw $e;
        return $out;
    }
}

function vp3_desk_video_review_chat_updates_v1(PDO $pdo,array $user,int $agent,int $conversation,bool $claim): array
{
    if ($agent!==0||!vp3_desk_video_review_work_ready_v1($pdo)) return [];
    $q=vp3_desk_q_v1($pdo,"SELECT t.* FROM vp3_desk_video_review_signals_v1 a
        JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=a.message_id AND t.owner_user_id=a.recipient_id
        AND t.agent_id=0 AND t.conversation_id=a.conversation_id AND t.map_link='video_review'
        JOIN chat_messages m ON m.id=t.assistant_message_id AND m.conversation_id=t.conversation_id AND m.role='assistant'
        JOIN vp3_desk_video_deliveries_v1 d ON d.node_id=a.delivery_node_id
        WHERE a.recipient_id=? AND a.conversation_id=? AND a.delivered=1".($claim?' AND a.announced=0':" AND d.review_state='pending'").
        ' ORDER BY t.assistant_message_id DESC LIMIT 8',[(int)$user['id'],$conversation]);
    $out=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $receipt) {
        $view=vp3_desk_video_review_chat_result_v1($pdo,$user,$receipt);
        if ($claim&&vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_signals_v1 SET announced=1 WHERE event_id=? AND message_id=? AND announced=0',
            [$receipt['map_device_id'],$receipt['assistant_message_id']])->rowCount()!==1) continue;
        if ($view&&$view['state']==='pending') $out[]=$view;
    }
    return $out;
}
