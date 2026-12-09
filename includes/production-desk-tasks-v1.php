<?php
declare(strict_types=1);

function vp3_desk_task_member_v1(PDO $pdo, array $s, int $id): ?array
{
    if ($id<1) return null;
    if ($id!==(int)$s['production']['owner_user_id']) {
        $role=vp3_desk_q_v1($pdo,'SELECT role FROM vp3_production_members_v1 WHERE production_id=? AND user_id=?',[$s['production']['id'],$id])->fetchColumn();
        if (!in_array($role,['producer','editor','contributor'],true)) return null;
    }
    try {
        return vp3_desk_user_v1($pdo,$id);
    } catch (RuntimeException $error) {
        if ($error instanceof PDOException || $error->getCode()!==403) throw $error;
        return null;
    }
}

function vp3_desk_task_source_v1(PDO $pdo, array $s, ?string $id, string $kind): ?array
{
    if (!$id) return null;
    $node=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_nodes_v1 WHERE production_id=? AND id=? AND kind=?',[$s['production']['id'],$id,$kind])->fetch(PDO::FETCH_ASSOC);
    if (!$node || !vp3_desk_node_visible_v1($pdo,$s,$node)) return null;
    if ($kind==='story') return vp3_desk_source_row_v1($pdo,$node) ? $node : null;
    return (int)$node['shared'] && vp3_desk_source_safe_v1($pdo,$s,$node)['available'] ? $node : null;
}

function vp3_desk_task_view_v1(PDO $pdo, array $s, array $node): array
{
    $task=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$node['id']])->fetch(PDO::FETCH_ASSOC);
    if (!$task) return ['available'=>false,'reason'=>'source_unavailable'];
    $member=vp3_desk_task_member_v1($pdo,$s,(int)$task['assignee_id']);
    $complete=(int)$task['completed_epoch']>0;
    $active=$s['production']['state']==='active';
    $owner=$s['actor']===(int)$s['production']['owner_user_id'];
    $assignee=$member&&(int)$member['id']===$s['actor'];
    $canUpdate=$active&&($owner||$assignee);
    $progress=$complete?'completed':($task['progress_state']??'open');
    $stateLabel=match ($progress) {
        'completed'=>'Complete','in_progress'=>'In progress','blocked'=>'Blocked',default=>'Open',
    };
    $email=vp3_desk_task_source_v1($pdo,$s,$node['source_id'],'email');
    $story=vp3_desk_task_source_v1($pdo,$s,$node['folder_id'],'story');
    $name=$member ? ($member['display_name']?:'Team member') : '';
    $revision=vp3_desk_video_revision_row_v1($pdo,$node['id']);
    $video=$revision?vp3_desk_video_revision_view_v1($pdo,$s,$node,$task,$revision):null;
    $reviewWork=vp3_desk_video_review_work_row_v1($pdo,$node['id'],true);
    $review=$reviewWork&&($delivery=vp3_desk_video_row_v1($pdo,$reviewWork['delivery_node_id']))?vp3_desk_video_review_work_view_v1($pdo,$s,$delivery):null;
    if ($reviewWork&&(!$owner||!$review||!$review['available'])) return ['available'=>false,'reason'=>'source_unavailable'];
    return [
        'available'=>true,'title'=>$node['title'],'url'=>'',
        'summary'=>$stateLabel.' · '.($name!==''?$name:'Unassigned'),
        'task'=>[
            'priority'=>(int)($task['priority']??5),'repeat_days'=>(int)($task['repeat_days']??0),
            'assignee_id'=>(int)($member['id']??0),'assignee_name'=>$name,
            'due_epoch'=>(int)$task['due_epoch'],'timezone'=>$task['timezone'],
            'reminder_epoch'=>(int)$task['reminder_epoch'],'reminded_epoch'=>(int)$task['reminded_epoch'],
            'completed'=>$complete,'email_id'=>$email['id']??null,'story_id'=>$story['id']??null,
            'can_update'=>$canUpdate&&!$video&&!$reviewWork,'progress'=>$progress,
            'progress_note'=>($owner||$assignee)&&(!$video||$video['available'])?($task['progress_note']??''):null,
            'can_progress'=>$canUpdate&&!$complete&&!$reviewWork&&(!$video||$video['can_respond'])&&isset($task['progress_state'],$task['progress_note']),
            'can_view_history'=>($owner||$assignee)&&(!$video||$video['available'])&&vp3_desk_task_history_ready_v1($pdo),
            'video_revision'=>$video,'video_review'=>$review,
        ],
    ];
}

const VP3_DESK_PROGRESS_EVENTS_V1 = "'task_progress_open','task_progress_in_progress','task_progress_blocked','task_progress_note_updated','task_resumed'";

function vp3_desk_task_last_progress_v1(PDO $pdo, array $s, string $id): array|false
{
    return vp3_desk_q_v1($pdo,'SELECT a.id,h.note FROM vp3_desk_activity_v1 a
        LEFT JOIN vp3_desk_task_history_v1 h ON h.event_id=a.id
        WHERE a.production_id=? AND a.target_id=? AND a.label IN ('.VP3_DESK_PROGRESS_EVENTS_V1.')
        ORDER BY a.event_number DESC LIMIT 1',[$s['production']['id'],$id])->fetch(PDO::FETCH_ASSOC);
}

function vp3_desk_task_history_note_v1(PDO $pdo, string $eventId, string $note): void
{
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_task_history_v1(event_id,note) VALUES(?,?)',[$eventId,$note]);
}

function vp3_desk_task_history_v1(PDO $pdo, array $s, array $in): array
{
    if (!vp3_desk_task_history_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for task history.',503);
    $id=vp3_desk_id_v1($in['id']??null);
    $before=vp3_desk_int_v1($in['before']??0);
    $node=vp3_desk_row_v1($pdo,$s,'nodes',$id);
    if ($node['kind']!=='production_task'||!vp3_desk_node_visible_v1($pdo,$s,$node)) throw new RuntimeException('Production task unavailable.',404);
    $task=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    if (!$task) throw new RuntimeException('Production task unavailable.',404);
    $owner=$s['actor']===(int)$s['production']['owner_user_id'];
    $assignee=(int)$task['assignee_id']===$s['actor']&&vp3_desk_task_member_v1($pdo,$s,$s['actor'])!==null;
    if (!$owner&&!$assignee) throw new RuntimeException('Task history is available to the owner and current assignee.',403);
    if (($r=vp3_desk_video_revision_row_v1($pdo,$id))&&!vp3_desk_video_revision_view_v1($pdo,$s,$node,$task,$r)['available'])
        throw new RuntimeException('The source video is unavailable.',404);
    if (($w=vp3_desk_video_review_work_row_v1($pdo,$id,true))&&(!($v=vp3_desk_video_revision_source_v1($pdo,$s,$w['delivery_node_id']))||!$owner))
        throw new RuntimeException('The source video is unavailable.',404);
    $activeBlocker=!$w&&$s['production']['state']==='active'&&!(int)$task['completed_epoch']&&($task['progress_state']??null)==='blocked';
    $savedNote=$task['progress_note']??'';
    $legacy=$savedNote!==''?vp3_desk_task_last_progress_v1($pdo,$s,$id):false;
    $history=vp3_desk_q_v1($pdo,"SELECT a.id,a.label,a.event_number,a.created_epoch,
        COALESCE(NULLIF(u.display_name,''),'Team member') AS author,h.note FROM vp3_desk_activity_v1 a
        LEFT JOIN users u ON u.id=a.user_id LEFT JOIN vp3_desk_task_history_v1 h ON h.event_id=a.id
        WHERE a.production_id=? AND a.target_id=? AND a.label IN (".VP3_DESK_PROGRESS_EVENTS_V1.",
        'contribution_added','task_reply','task_completed','task_reopened','video_revision_task_requested',
        'video_revision_task_submitted','video_revision_task_acknowledged','video_revision_task_reply',
        'video_revision_task_settings','video_revision_task_reminder','video_review_task_assigned','video_review_task_settings','video_review_task_reminder')".
        ($before?' AND a.event_number<?':'').' ORDER BY a.event_number DESC LIMIT 21',
        [$s['production']['id'],$id,...($before?[$before]:[])])->fetchAll(PDO::FETCH_ASSOC);
    $more=count($history)>20;
    $history=array_slice($history,0,20);
    $items=array_map(static fn(array $row):array=>[
        'event'=>$row['label'],'author'=>$row['author'],'at'=>(int)$row['created_epoch'],
        'note'=>$row['note']??($legacy&&$legacy['id']===$row['id']?$savedNote:''),
    ],$history);
    return ['ok'=>true,'items'=>$items,'before'=>$more?(int)end($history)['event_number']:0,
        'revision'=>(int)$node['revision'],'can_reply'=>$activeBlocker,'can_resume'=>$activeBlocker&&$assignee];
}

function vp3_desk_task_time_v1(mixed $value, DateTimeZone $zone, int $now): int
{
    if ($value==='') return 0;
    if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/D',$value)) {
        throw new RuntimeException('Choose a valid date and time.',422);
    }
    $at=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,$zone);
    $latest=(new DateTimeImmutable('@'.$now))->modify('+5 years');
    if (!$at || $at->format('Y-m-d\TH:i')!==$value || $at->getTimestamp()<=0 || $at>$latest) {
        throw new RuntimeException('Choose a valid date and time within the next five years.',422);
    }
    return $at->getTimestamp();
}

/** The action receipt, task revision and in-app notice commit together. */
function vp3_desk_task_notice_v1(PDO $pdo, array $s, int $recipient, string $id, string $type): void
{
    if ($recipient<1 || $recipient===$s['actor']) return;
    $title=match ($type) {
        'production_task_assigned'=>'Production task assigned',
        'production_task_due_changed'=>'Production task due date changed',
        'production_task_blocked'=>'Production task blocked',
        'production_task_reply'=>'Reply on production task',
    };
    if($type==='production_task_assigned'){
        require_once __DIR__.'/specialist-events-v1.php';
        $source=$s['production']['id'].'/'.$id;
        $node=vp3_desk_row_v1($pdo,$s,'nodes',$id);
        vp3_specialist_event_record_v1($pdo,$recipient,'production','assignment',$source,$source.':'.$node['revision']);
    }
    if(!schema_metadata_table_exists($pdo,'notifications'))return;
    require_once __DIR__.'/notifications.php';
    notification_create_locked($recipient,$type,$title,'Open the task to see its current details.',
        url('/production-desk.php?production='.$s['production']['id'].'&task='.$id),'production_task');
}

/** The desk transaction already holds the production lock and operation receipt. */
function vp3_desk_task_mutate_v1(PDO $pdo, array $s, string $action, array $in): array
{
    if (!vp3_desk_tasks_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for production tasks.',503);
    $owner=(int)$s['production']['owner_user_id'];
    $creating=in_array($action,['task_create','task_create_from_email'],true);
    $id=vp3_desk_id_v1($in['id']??null);
    $now=time();
    $old=null;
    if (!$creating) {
        $node=vp3_desk_row_v1($pdo,$s,'nodes',$id);
        if ($node['kind']!=='production_task' || !vp3_desk_node_visible_v1($pdo,$s,$node)) throw new RuntimeException('Production task unavailable.',404);
        vp3_desk_revision_v1($node,$in['expected_revision']??null);
        $old=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new RuntimeException('Production task unavailable.',404);
        if (vp3_desk_video_review_work_row_v1($pdo,$id,true)) throw new RuntimeException('Use the Review Inbox. Only a video review decision completes this task.',409);
        if ($r=vp3_desk_video_revision_row_v1($pdo,$id)) {
            if (in_array($action,['task_status','task_edit'],true)) throw new RuntimeException('Use the linked video revision controls. Only video approval completes this task.',409);
            if (!vp3_desk_video_revision_view_v1($pdo,$s,$node,$old,$r)['can_respond'])
                throw new RuntimeException('This video revision is no longer awaiting work.',403);
        }
    }
    if (in_array($action,['task_status','task_progress','task_reply'],true)) {
        if ($s['actor']!==$owner && ((int)$old['assignee_id']!==$s['actor'] || !vp3_desk_task_member_v1($pdo,$s,$s['actor']))) {
            throw new RuntimeException('Only the production owner or current assignee can update this task.',403);
        }
    }
    if ($action==='task_reply') {
        if (!vp3_desk_task_history_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for task replies.',503);
        if ((int)$old['completed_epoch']>0||($old['progress_state']??null)!=='blocked') {
            throw new RuntimeException('This task is no longer blocked.',409);
        }
        $reply=vp3_production_text_v1($in['note']??null,1000,true);
        $eventId=vp3_desk_event_v1($pdo,$s,'task_reply',$id);
        vp3_desk_task_history_note_v1($pdo,$eventId,$reply);
        $recipient=$s['actor']===$owner?(int)(vp3_desk_task_member_v1($pdo,$s,(int)$old['assignee_id'])['id']??0):$owner;
        vp3_desk_task_notice_v1($pdo,$s,$recipient,$id,'production_task_reply');
        return ['id'=>$id,'revision'=>(int)$node['revision']];
    }
    $historyNote=null;
    if ($action==='task_progress') {
        if (!isset($old['progress_state'],$old['progress_note'])) throw new RuntimeException('Run Database Upgrade for task progress.',503);
        if ((int)$old['completed_epoch']>0) throw new RuntimeException('Reopen this task before updating its progress.',409);
        $progress=$in['progress']??null;
        if (!in_array($progress,['open','in_progress','blocked'],true)) throw new RuntimeException('Choose a task progress status.',422);
        $note=vp3_production_text_v1($in['note']??null,1000);
        if ($progress===$old['progress_state'] && $note===$old['progress_note']) return ['id'=>$id,'revision'=>(int)$node['revision']];
        if (vp3_desk_task_history_ready_v1($pdo)) {
            // Before replies shipped, only the latest progress note was stored.
            $previous=$old['progress_note']!==''?vp3_desk_task_last_progress_v1($pdo,$s,$id):false;
            if ($previous&&$previous['note']===null) vp3_desk_task_history_note_v1($pdo,$previous['id'],$old['progress_note']);
            $historyNote=$note;
        }
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET progress_state=?,progress_note=? WHERE node_id=?',[$progress,$note,$id]);
        if ($progress==='blocked' && $old['progress_state']!=='blocked') {
            vp3_desk_task_notice_v1($pdo,$s,$owner,$id,'production_task_blocked');
        }
        $event=$progress==='in_progress'&&$old['progress_state']==='blocked'?'task_resumed':
            ($progress===$old['progress_state']?'task_progress_note_updated':'task_progress_'.$progress);
    } elseif ($action==='task_status') {
        $complete=$in['completed']??null;
        if (!is_bool($complete)) throw new RuntimeException('Choose a task status.',422);
        if ($complete===((int)$old['completed_epoch']>0)) return ['id'=>$id,'revision'=>(int)$node['revision']];
        $reset=isset($old['progress_state'])?",progress_state='open'":'';
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET completed_epoch=?,reminder_epoch=?'.$reset.' WHERE node_id=?',[
            $complete?$now:0,(int)$old['reminded_epoch']>0?(int)$old['reminder_epoch']:0,$id,
        ]);
        $event=$complete?'task_completed':'task_reopened';
    } else {
        if ($s['actor']!==$owner) throw new RuntimeException('Only the production owner can create or assign these tasks.',403);
        $email=null;
        if ($action==='task_create_from_email') {
            $email=vp3_desk_task_source_v1($pdo,$s,vp3_desk_id_v1($in['email_id']??null),'email');
            if (!$email) throw new RuntimeException('Share an available incoming email before creating a task from it.',409);
            vp3_desk_revision_v1($email,$in['expected_revision']??null);
        }
        if ($creating) {
            if (vp3_desk_q_v1($pdo,'SELECT 1 FROM vp3_desk_nodes_v1 WHERE id=?',[$id])->fetchColumn()) {
                throw new RuntimeException('This task already exists.',409);
            }
        }
        $title=vp3_production_text_v1($in['title']??null,190,true);
        $note=vp3_production_text_v1($in['note']??null,2000);
        $assignee=vp3_desk_int_v1($in['assignee_id']??null);
        if ($assignee && !vp3_desk_task_member_v1($pdo,$s,$assignee)) throw new RuntimeException('Choose an active production contributor or the owner.',422);
        require_once __DIR__.'/agent-reminders-v1.php';
        try {
            $zone=new DateTimeZone(reminder_zone_v1($in['timezone']??null));
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException($error->getMessage(),422,$error);
        }
        $due=vp3_desk_task_time_v1($in['due_local']??null,$zone,$now);
        $reminder=vp3_desk_task_time_v1($in['reminder_local']??null,$zone,$now);
        $sameReminder=$reminder===(int)($old['reminder_epoch']??0)&&$assignee===(int)($old['assignee_id']??0);
        if ($reminder && (!$assignee || ($due && $reminder>$due) || (!$sameReminder && ($reminder<=$now || (int)($old['completed_epoch']??0)>0)))) {
            throw new RuntimeException('Choose a future reminder for an assigned, open task at or before its due time.',422);
        }
        if ($reminder && !schema_metadata_table_exists($pdo,'notifications')) {
            throw new RuntimeException('Run Database Upgrade for task notifications.',503);
        }
        $priority=vp3_desk_int_v1($in['priority']??(int)($old['priority']??5),1,10);
        $repeat=vp3_desk_int_v1($in['repeat_days']??($reminder?(int)($old['repeat_days']??0):0),0,30);
        if ($repeat&&!$reminder) throw new RuntimeException('Choose a reminder time before adding recurrence.',422);
        $settings=$action==='task_create'||isset($in['priority'])||isset($in['repeat_days'])||!empty($old['repeat_days']);
        if ($settings&&!schema_metadata_column_exists($pdo,'vp3_desk_tasks_v1','repeat_days')) throw new RuntimeException('Run Database Upgrade for manual production tasks.',503);
        $reminded=$sameReminder?(int)($old['reminded_epoch']??0):0;
        if ($creating) {
            $storyId=$email['folder_id']??($in['story_id']??null);
            $story=vp3_desk_task_source_v1($pdo,$s,$storyId===null?null:vp3_desk_id_v1($storyId),'story');
            if ($action==='task_create'&&$storyId!==null&&!$story) throw new RuntimeException('Choose a current story in this production.',422);
            vp3_desk_insert_node_v1($pdo,$s,[
                'id'=>$id,'kind'=>'production_task','source_id'=>$email['id']??'','source_owner_id'=>$owner,'source_grant'=>'',
                'title'=>$title,'note'=>$note,'payload'=>[],'shared'=>true,'folder_id'=>$story['id']??null,
            ]);
            vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_tasks_v1(node_id,assignee_id,due_epoch,timezone,reminder_epoch,reminded_epoch,completed_epoch) VALUES(?,?,?,?,?,0,0)',
                [$id,$assignee?:null,$due,$zone->getName(),$reminder]);
            if ($action==='task_create') vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET priority=?,repeat_days=? WHERE node_id=?',[$priority,$repeat,$id]);
            vp3_desk_task_notice_v1($pdo,$s,$assignee,$id,'production_task_assigned');
            return ['id'=>$id,'revision'=>1];
        }
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET assignee_id=?,due_epoch=?,timezone=?,reminder_epoch=?,reminded_epoch=? WHERE node_id=?',
            [$assignee?:null,$due,$zone->getName(),$reminder,$reminded,$id]);
        if ($settings) vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET priority=?,repeat_days=? WHERE node_id=?',[$priority,$repeat,$id]);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET title=?,note=? WHERE id=?',[$title,$note,$id]);
        if (!(int)$old['completed_epoch']) {
            if ($assignee!==(int)$old['assignee_id']) {
                vp3_desk_task_notice_v1($pdo,$s,$assignee,$id,'production_task_assigned');
            } elseif ($due!==(int)$old['due_epoch']) {
                vp3_desk_task_notice_v1($pdo,$s,$assignee,$id,'production_task_due_changed');
            }
        }
        $event='task_updated';
    }
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET revision=revision+1,updated_epoch=? WHERE id=?',[$now,$id]);
    $eventId=vp3_desk_event_v1($pdo,$s,$event,$id);
    // Keep the review flag immediately after its triggering task event under the production lock.
    if (in_array($event,['task_progress_blocked','task_reopened'],true)) {
        vp3_desk_story_needs_review_v1($pdo,$s,$node['folder_id']);
    }
    if ($historyNote!==null) vp3_desk_task_history_note_v1($pdo,$eventId,$historyNote);
    return ['id'=>$id,'revision'=>(int)$node['revision']+1];
}

/** Removal and read-only role changes end the assignment before the production lock is released. */
function vp3_desk_task_unassign_member_v1(PDO $pdo, string $production, int $user): void
{
    if (!vp3_desk_tasks_ready_v1($pdo)) return;
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET revision=revision+1,updated_epoch=? WHERE production_id=? AND id IN (SELECT node_id FROM vp3_desk_tasks_v1 WHERE assignee_id=?)',[time(),$production,$user]);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET assignee_id=NULL,reminder_epoch=0,reminded_epoch=0 WHERE assignee_id=? AND node_id IN (SELECT id FROM vp3_desk_nodes_v1 WHERE production_id=?)',[$user,$production]);
}

/** Deliver once through the same notification feed the personal reminder clock uses. */
function vp3_desk_task_reminders_v1(PDO $pdo, ?int $owner, int $now, int $limit): int
{
    if (!vp3_desk_tasks_ready_v1($pdo) || !schema_metadata_table_exists($pdo,'notifications')) return 0;
    require_once __DIR__.'/notifications.php';
    $sql="SELECT t.node_id,t.assignee_id,n.production_id FROM vp3_desk_tasks_v1 t JOIN vp3_desk_nodes_v1 n ON n.id=t.node_id
        JOIN vp3_productions_v1 p ON p.id=n.production_id JOIN users u ON u.id=t.assignee_id
        JOIN users producer ON producer.id=p.owner_user_id
        WHERE t.reminded_epoch=0 AND t.reminder_epoch>0 AND t.reminder_epoch<=? AND t.completed_epoch=0
        AND n.deleted=0 AND n.shared=1 AND p.state='active' AND u.is_active=1 AND producer.is_active=1";
    $args=[$now];
    if ($owner!==null) { $sql.=' AND t.assignee_id=?'; $args[]=$owner; }
    $candidates=vp3_desk_q_v1($pdo,$sql.' ORDER BY t.reminder_epoch,t.node_id LIMIT '.max(1,min(200,$limit)),$args)->fetchAll(PDO::FETCH_ASSOC);
    $count=0;
    foreach ($candidates as $candidate) {
        $sent=vp3_desk_transaction_v1($pdo,static function() use($pdo,$candidate,$now): array {
            $uid=(int)$candidate['assignee_id'];
            $user=vp3_desk_q_v1($pdo,'SELECT is_active FROM users WHERE id=?'.vp3_phone_lock_v1($pdo),[$uid])->fetchColumn();
            if ((int)$user!==1) return ['sent'=>false];
            try {
                $scope=vp3_desk_scope_v1($pdo,$uid,$candidate['production_id'],true);
            } catch (RuntimeException $error) {
                if ($error instanceof PDOException || !in_array($error->getCode(),[403,404],true)) throw $error;
                return ['sent'=>false];
            }
            $p=$scope['production'];
            if (!$scope['write'] || $p['state']!=='active') return ['sent'=>false];
            $task=vp3_desk_q_v1($pdo,'SELECT t.*,n.deleted,n.shared,n.kind,n.contributor_id FROM vp3_desk_tasks_v1 t JOIN vp3_desk_nodes_v1 n ON n.id=t.node_id WHERE n.id=? AND n.production_id=?',[$candidate['node_id'],$p['id']])->fetch(PDO::FETCH_ASSOC);
            if (!$task || $task['kind']!=='production_task' || (int)$task['deleted'] || !(int)$task['shared'] ||
                (int)$task['contributor_id']!==(int)$p['owner_user_id'] ||
                (int)$task['assignee_id']!==$uid || (int)$task['reminded_epoch'] || (int)$task['completed_epoch'] ||
                (int)$task['reminder_epoch']<=0 || (int)$task['reminder_epoch']>$now) return ['sent'=>false];
            if ($w=vp3_desk_video_review_work_row_v1($pdo,$task['node_id'],true))
                return ['sent'=>vp3_desk_video_review_work_remind_v1($pdo,$scope,$task,$w,$now)];
            if ($revision=vp3_desk_video_revision_row_v1($pdo,$task['node_id']))
                return ['sent'=>vp3_desk_video_revision_remind_v1($pdo,$scope,$task,$revision,$now)];
            notification_create_locked($uid,'production_task_reminder','Production task reminder','A production follow-up is ready to review.',
                url('/production-desk.php?production='.$p['id'].'&task='.$task['node_id']),'production_task',null,gmdate(DATE_ATOM,$now));
            $next=vp3_desk_video_revision_next_v1((int)$task['reminder_epoch'],$now,$task['timezone'],(int)($task['repeat_days']??0));
            if ($next&&(empty($task['due_epoch'])||$next<=(int)$task['due_epoch'])) {
                vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminded_epoch=0,reminder_epoch=? WHERE node_id=?',[$next,$task['node_id']]);
            } else vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminded_epoch=? WHERE node_id=?',[$now,$task['node_id']]);
            return ['sent'=>true];
        });
        $count+=(int)$sent['sent'];
    }
    return $count;
}
