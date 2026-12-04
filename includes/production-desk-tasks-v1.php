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
    return [
        'available'=>true,'title'=>$node['title'],'url'=>'',
        'summary'=>$stateLabel.' · '.($name!==''?$name:'Unassigned'),
        'task'=>[
            'assignee_id'=>(int)($member['id']??0),'assignee_name'=>$name,
            'due_epoch'=>(int)$task['due_epoch'],'timezone'=>$task['timezone'],
            'reminder_epoch'=>(int)$task['reminder_epoch'],'reminded_epoch'=>(int)$task['reminded_epoch'],
            'completed'=>$complete,'email_id'=>$email['id']??null,'story_id'=>$story['id']??null,
            'can_update'=>$canUpdate,'progress'=>$progress,
            'progress_note'=>$owner||$assignee?($task['progress_note']??''):null,
            'can_progress'=>$canUpdate&&!$complete&&isset($task['progress_state'],$task['progress_note']),
        ],
    ];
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
    if ($recipient<1 || $recipient===$s['actor'] || !schema_metadata_table_exists($pdo,'notifications')) return;
    $title=match ($type) {
        'production_task_assigned'=>'Production task assigned',
        'production_task_due_changed'=>'Production task due date changed',
        'production_task_blocked'=>'Production task blocked',
    };
    require_once __DIR__.'/notifications.php';
    notification_create_locked($recipient,$type,$title,'Open the task to see its current details.',
        url('/production-desk.php?production='.$s['production']['id'].'&task='.$id),'production_task');
}

/** The desk transaction already holds the production lock and operation receipt. */
function vp3_desk_task_mutate_v1(PDO $pdo, array $s, string $action, array $in): array
{
    if (!vp3_desk_tasks_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for production tasks.',503);
    $owner=(int)$s['production']['owner_user_id'];
    $creating=$action==='task_create_from_email';
    $id=vp3_desk_id_v1($in['id']??null);
    $now=time();
    $old=null;
    if (!$creating) {
        $node=vp3_desk_row_v1($pdo,$s,'nodes',$id);
        if ($node['kind']!=='production_task' || !vp3_desk_node_visible_v1($pdo,$s,$node)) throw new RuntimeException('Production task unavailable.',404);
        vp3_desk_revision_v1($node,$in['expected_revision']??null);
        $old=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new RuntimeException('Production task unavailable.',404);
    }
    if (in_array($action,['task_status','task_progress'],true)) {
        if ($s['actor']!==$owner && ((int)$old['assignee_id']!==$s['actor'] || !vp3_desk_task_member_v1($pdo,$s,$s['actor']))) {
            throw new RuntimeException('Only the production owner or current assignee can update this task.',403);
        }
    }
    if ($action==='task_progress') {
        if (!isset($old['progress_state'],$old['progress_note'])) throw new RuntimeException('Run Database Upgrade for task progress.',503);
        if ((int)$old['completed_epoch']>0) throw new RuntimeException('Reopen this task before updating its progress.',409);
        $progress=$in['progress']??null;
        if (!in_array($progress,['open','in_progress','blocked'],true)) throw new RuntimeException('Choose a task progress status.',422);
        $note=vp3_production_text_v1($in['note']??null,1000);
        if ($progress===$old['progress_state'] && $note===$old['progress_note']) return ['id'=>$id,'revision'=>(int)$node['revision']];
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET progress_state=?,progress_note=? WHERE node_id=?',[$progress,$note,$id]);
        if ($progress==='blocked' && $old['progress_state']!=='blocked') {
            vp3_desk_task_notice_v1($pdo,$s,$owner,$id,'production_task_blocked');
        }
        $event=$progress===$old['progress_state']?'task_progress_note_updated':'task_progress_'.$progress;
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
        if ($creating) {
            $email=vp3_desk_task_source_v1($pdo,$s,vp3_desk_id_v1($in['email_id']??null),'email');
            if (!$email) throw new RuntimeException('Share an available incoming email before creating a task from it.',409);
            vp3_desk_revision_v1($email,$in['expected_revision']??null);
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
        $reminded=$sameReminder?(int)($old['reminded_epoch']??0):0;
        if ($creating) {
            $story=vp3_desk_task_source_v1($pdo,$s,$email['folder_id'],'story');
            vp3_desk_insert_node_v1($pdo,$s,[
                'id'=>$id,'kind'=>'production_task','source_id'=>$email['id'],'source_owner_id'=>$owner,'source_grant'=>'',
                'title'=>$title,'note'=>$note,'payload'=>[],'shared'=>true,'folder_id'=>$story['id']??null,
            ]);
            vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_tasks_v1(node_id,assignee_id,due_epoch,timezone,reminder_epoch,reminded_epoch,completed_epoch) VALUES(?,?,?,?,?,0,0)',
                [$id,$assignee?:null,$due,$zone->getName(),$reminder]);
            vp3_desk_task_notice_v1($pdo,$s,$assignee,$id,'production_task_assigned');
            return ['id'=>$id,'revision'=>1];
        }
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET assignee_id=?,due_epoch=?,timezone=?,reminder_epoch=?,reminded_epoch=? WHERE node_id=?',
            [$assignee?:null,$due,$zone->getName(),$reminder,$reminded,$id]);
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
    vp3_desk_event_v1($pdo,$s,$event,$id);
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
            notification_create_locked($uid,'production_task_reminder','Production task reminder','A production follow-up is ready to review.',
                url('/production-desk.php?production='.$p['id'].'&task='.$task['node_id']),'production_task',null,gmdate(DATE_ATOM,$now));
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminded_epoch=? WHERE node_id=?',[$now,$task['node_id']]);
            return ['sent'=>true];
        });
        $count+=(int)$sent['sent'];
    }
    return $count;
}
