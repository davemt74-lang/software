<?php
declare(strict_types=1);

/** Revision assignments are native desk tasks, not a second task store. */
function vp3_desk_video_revision_row_v1(PDO $pdo,string $id): ?array
{
    if (!schema_metadata_table_exists($pdo,'vp3_desk_video_revision_tasks_v1')) return null;
    return vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_revision_tasks_v1 WHERE task_id=?',[$id])->fetch(PDO::FETCH_ASSOC)?:null;
}

/** The production lock serializes the one active assignment in each delivery lineage. */
function vp3_desk_video_revision_open_v1(PDO $pdo,array $v): ?array
{
    if (!schema_metadata_table_exists($pdo,'vp3_desk_video_revision_tasks_v1')||!vp3_desk_video_ready_v1($pdo)) return null;
    return vp3_desk_q_v1($pdo,"SELECT r.* FROM vp3_desk_video_revision_tasks_v1 r
        JOIN vp3_desk_video_deliveries_v1 d ON d.node_id=r.request_node_id
        JOIN vp3_desk_tasks_v1 t ON t.node_id=r.task_id
        JOIN vp3_desk_nodes_v1 n ON n.id=t.node_id
        WHERE d.production_id=? AND d.source_owner_id=? AND d.project_id=? AND d.story_id=?
        AND n.deleted=0 AND t.completed_epoch=0 ORDER BY n.created_epoch,n.id LIMIT 1",
        vp3_desk_video_group_args_v1($v))->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_desk_video_revision_restore_guard_v1(PDO $pdo,array $s,array $r): void
{
    $task=vp3_desk_q_v1($pdo,'SELECT completed_epoch FROM vp3_desk_tasks_v1 WHERE node_id=?',[$r['task_id']])->fetchColumn();
    if ((int)$task>0) return;
    $v=vp3_desk_video_row_v1($pdo,$r['request_node_id']);
    if (!$v||vp3_desk_video_revision_open_v1($pdo,$v)) throw new RuntimeException('A current revision assignment already exists or its source is unavailable.',409);
    $event=vp3_desk_q_v1($pdo,'SELECT event_number FROM vp3_desk_activity_v1 WHERE id=?',[$r['request_event_id']])->fetchColumn();
    $later=vp3_desk_q_v1($pdo,"SELECT 1 FROM vp3_desk_video_revision_tasks_v1 r
        JOIN vp3_desk_video_deliveries_v1 d ON d.node_id=r.request_node_id
        JOIN vp3_desk_activity_v1 a ON a.id=r.request_event_id
        WHERE d.production_id=? AND d.source_owner_id=? AND d.project_id=? AND d.story_id=? AND a.event_number>? LIMIT 1",
        [...vp3_desk_video_group_args_v1($v),(int)$event])->fetchColumn();
    $submitted=$r['submitted_node_id']?vp3_desk_video_revision_source_v1($pdo,$s,$r['submitted_node_id']):null;
    $approved=(int)vp3_desk_q_v1($pdo,"SELECT MAX(version_number) FROM vp3_desk_video_deliveries_v1
        WHERE production_id=? AND source_owner_id=? AND project_id=? AND story_id=? AND review_state IN ('approved','previously_approved')",
        vp3_desk_video_group_args_v1($v))->fetchColumn();
    if ($later||$approved>=(int)($submitted['version_number']??$v['version_number']))
        throw new RuntimeException('This archived revision was superseded or approved. Open the current video review.',409);
}

function vp3_desk_video_revision_source_v1(PDO $pdo,array $s,?string $id): ?array
{
    if (!$id||!vp3_desk_video_ready_v1($pdo)) return null;
    $n=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_nodes_v1 WHERE production_id=? AND id=?',
        [$s['production']['id'],$id])->fetch(PDO::FETCH_ASSOC);
    $v=$n?vp3_desk_video_row_v1($pdo,$id):null;
    if (!$v || !$n['shared'] || !vp3_desk_node_visible_v1($pdo,$s,$n)
        || !vp3_desk_task_member_v1($pdo,$s,(int)$v['source_owner_id'])
        || !vp3_desk_source_safe_v1($pdo,$s,$n)['available']) return null;
    return $v;
}

/** Recheck source, membership, and task assignment on every read and action. */
function vp3_desk_video_revision_view_v1(PDO $pdo,array $s,array $n,array $task,array $r): array
{
    $owner=$s['actor']===(int)$s['production']['owner_user_id'];
    $assignee=$s['actor']===(int)$task['assignee_id']&&vp3_desk_task_member_v1($pdo,$s,$s['actor'])!==null;
    $request=($owner||$assignee)?vp3_desk_video_revision_source_v1($pdo,$s,$r['request_node_id']):null;
    $available=$request&&!(int)$n['deleted']&&(int)$task['assignee_id']===(int)$request['source_owner_id'];
    $complete=(int)$task['completed_epoch']>0;
    $submitted=$available?vp3_desk_video_revision_source_v1($pdo,$s,$r['submitted_node_id']):null;
    $approved=$available&&$complete?vp3_desk_video_revision_source_v1($pdo,$s,$r['approved_node_id']):null;
    $state=!$available?'unavailable':($complete?'approved':($submitted?'awaiting_review':
        (($task['progress_state']??'open')==='blocked'?'blocked':(($task['progress_state']??'open')==='in_progress'?'in_progress':
        ((int)$r['acknowledged_epoch']?'acknowledged':'open')))));
    $manage=$available&&!$complete&&$s['write']&&$s['production']['state']==='active'&&($owner||$assignee);
    $respond=$manage&&!$submitted&&($owner||$assignee);
    $instructions=$available?vp3_desk_q_v1($pdo,"SELECT note FROM vp3_desk_video_reviews_v1 WHERE event_id=? AND node_id=? AND decision='changes_requested'",
        [$r['request_event_id'],$r['request_node_id']])->fetchColumn():false;
    $editor=$available&&$assignee&&vp3_video_project_row_v1($pdo,$s['actor'],(int)$request['project_id'])
        ?url('/video-editor.php?project='.(int)$request['project_id']):'';
    return ['available'=>(bool)$available,'state'=>$state,'request_event_id'=>$available?$r['request_event_id']:'',
        'request_node_id'=>$available?$r['request_node_id']:null,'submitted_node_id'=>$submitted['node_id']??null,
        'approved_node_id'=>$approved['node_id']??null,
        'requested_version'=>$available?(int)$request['version_number']:null,'submitted_version'=>$submitted?(int)$submitted['version_number']:null,
        'instructions'=>$instructions===false?'':$instructions,'editor_url'=>$editor,
        'priority'=>(int)$r['priority'],'repeat_days'=>(int)$r['repeat_days'],
        'due_epoch'=>$available?(int)$task['due_epoch']:0,'reminder_epoch'=>$available?(int)$task['reminder_epoch']:0,
        'timezone'=>$task['timezone'],'can_respond'=>(bool)$respond,'can_settings'=>(bool)$manage,'can_due'=>(bool)($manage&&$owner),
        'can_remind'=>(bool)$respond,'acknowledged'=>(bool)$r['acknowledged_epoch']];
}

function vp3_desk_video_revision_touch_v1(PDO $pdo,string $id): void
{
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET revision=revision+1,updated_epoch=? WHERE id=?',[time(),$id]);
}

function vp3_desk_video_revision_notice_v1(PDO $pdo,array $s,int $recipient,string $task,string $kind): void
{
    if ($recipient<1||!schema_metadata_table_exists($pdo,'notifications')) return;
    require_once __DIR__.'/notifications.php';
    $title=match($kind) {
        'requested'=>'Video revisions requested','submitted'=>'Revised video ready for approval',
        'approved'=>'Video revision approved','reminder'=>'Video revision reminder',
    };
    // Persistent notifications carry no source title, instructions, or private media.
    notification_create_locked($recipient,'production_video_revision_'.$kind,$title,'Open the linked production task for its current details.',
        url('/production-desk.php?production='.$s['production']['id'].'&task='.$task),'production_task');
}

/** Save the signal alongside the decision; delivery is retried separately. */
function vp3_desk_video_revision_signal_v1(PDO $pdo,array $r,array $v,string $event,string $kind): void
{
    if (!schema_metadata_table_exists($pdo,'vp3_video_export_chat_v1')) return;
    $origin=vp3_desk_q_v1($pdo,'SELECT agent_id,conversation_id FROM vp3_video_export_chat_v1 WHERE export_id=?',[$v['export_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$origin) return;
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_video_revision_signals_v1
        (event_id,task_id,request_event_id,recipient_id,agent_id,conversation_id,signal_kind,created_epoch)
        VALUES(?,?,?,?,?,?,?,?)',[$event,$r['task_id'],$r['request_event_id'],(int)$v['source_owner_id'],
            (int)$origin['agent_id'],(int)$origin['conversation_id'],$kind,time()]);
}

function vp3_desk_video_revision_request_v1(PDO $pdo,array $s,array $n,array $v,string $event): string
{
    if (!vp3_desk_video_revisions_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for video revision assignments.',503);
    $recipient=(int)$v['source_owner_id'];
    if (!vp3_desk_task_member_v1($pdo,$s,$recipient)) throw new RuntimeException('The video contributor is no longer available for revisions.',409);
    $r=vp3_desk_video_revision_open_v1($pdo,$v);
    $story=$v['story_id']!==''?vp3_desk_video_story_v1($pdo,$s,$v['story_id']):null;
    $title='Video revision · Version '.(int)$v['version_number'];
    if ($r) {
        $requested=vp3_desk_video_row_v1($pdo,$r['request_node_id']);
        $submitted=$r['submitted_node_id']?vp3_desk_video_revision_source_v1($pdo,$s,$r['submitted_node_id']):null;
        if ((int)$v['version_number']<max((int)$requested['version_number'],(int)($submitted['version_number']??0))) {
            throw new RuntimeException('Request revisions on the latest submitted version.',409);
        }
        $id=$r['task_id'];
        vp3_desk_q_v1($pdo,"UPDATE vp3_desk_video_revision_tasks_v1 SET request_node_id=?,request_event_id=?,submitted_node_id=NULL,
            approved_node_id=NULL,acknowledged_epoch=0,repeat_days=0 WHERE task_id=?",[$n['id'],$event,$id]);
        vp3_desk_q_v1($pdo,"UPDATE vp3_desk_tasks_v1 SET assignee_id=?,reminder_epoch=0,reminded_epoch=0,
            progress_state='open',progress_note='' WHERE node_id=?",[$recipient,$id]);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_nodes_v1 SET source_id=?,title=?,folder_id=? WHERE id=?',[$n['id'],$title,$story['node_id']??null,$id]);
        vp3_desk_video_revision_touch_v1($pdo,$id);
    } else {
        $id=bin2hex(random_bytes(16));
        vp3_desk_insert_node_v1($pdo,$s,['id'=>$id,'kind'=>'production_task','source_id'=>$n['id'],'source_owner_id'=>$recipient,
            'source_grant'=>'','title'=>$title,'note'=>'','payload'=>[],'shared'=>true,'folder_id'=>$story['node_id']??null]);
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_tasks_v1(node_id,assignee_id,due_epoch,timezone,reminder_epoch,reminded_epoch,completed_epoch)
            VALUES(?,?,0,?,0,0,0)',[$id,$recipient,'UTC']);
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_video_revision_tasks_v1(task_id,request_node_id,request_event_id) VALUES(?,?,?)',[$id,$n['id'],$event]);
    }
    $taskEvent=vp3_desk_event_v1($pdo,$s,'video_revision_task_requested',$id);
    vp3_desk_story_needs_review_v1($pdo,$s,$story['node_id']??null);
    vp3_desk_video_revision_signal_v1($pdo,vp3_desk_video_revision_row_v1($pdo,$id),$v,$taskEvent,'requested');
    vp3_desk_video_revision_notice_v1($pdo,$s,$recipient,$id,'requested');
    return $id;
}

/** Only an actual shared later export in the same lineage is a resubmission. */
function vp3_desk_video_revision_submitted_v1(PDO $pdo,array $s,array $v): void
{
    $r=vp3_desk_video_revision_open_v1($pdo,$v);
    if (!$r||!vp3_desk_video_revision_source_v1($pdo,$s,$v['node_id'])) return;
    $request=vp3_desk_video_revision_source_v1($pdo,$s,$r['request_node_id']);
    $previous=$r['submitted_node_id']?vp3_desk_video_row_v1($pdo,$r['submitted_node_id']):null;
    if (!$request||(int)$v['version_number']<=(int)$request['version_number']
        || ($previous&&(int)$v['version_number']<=(int)$previous['version_number'])) return;
    $id=$r['task_id'];
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_tasks_v1 SET submitted_node_id=?,repeat_days=0 WHERE task_id=?',[$v['node_id'],$id]);
    vp3_desk_q_v1($pdo,"UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0,reminded_epoch=0,progress_state='in_progress',progress_note='' WHERE node_id=?",[$id]);
    vp3_desk_video_revision_touch_v1($pdo,$id);
    vp3_desk_event_v1($pdo,$s,'video_revision_task_submitted',$id);
    vp3_desk_video_revision_notice_v1($pdo,$s,(int)$s['production']['owner_user_id'],$id,'submitted');
}

/** Approval is the sole completion path; an older or unrelated cut cannot close current work. */
function vp3_desk_video_revision_approved_v1(PDO $pdo,array $s,array $v): ?string
{
    $r=vp3_desk_video_revision_open_v1($pdo,$v);
    if (!$r) return null;
    $submitted=vp3_desk_video_revision_source_v1($pdo,$s,$r['submitted_node_id']);
    if ($v['node_id']!==($submitted['node_id']??$r['request_node_id'])) return null;
    $id=$r['task_id'];
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_tasks_v1 SET approved_node_id=?,repeat_days=0 WHERE task_id=?',[$v['node_id'],$id]);
    vp3_desk_q_v1($pdo,"UPDATE vp3_desk_tasks_v1 SET completed_epoch=?,reminder_epoch=0,reminded_epoch=0,progress_note='' WHERE node_id=?",[time(),$id]);
    vp3_desk_video_revision_touch_v1($pdo,$id);
    vp3_desk_event_v1($pdo,$s,'task_completed',$id);
    vp3_desk_video_revision_notice_v1($pdo,$s,(int)$v['source_owner_id'],$id,'approved');
    return $id;
}

/** Withdrawal invalidates the old assignment controls without disclosing removed content. */
function vp3_desk_video_revision_withdrawn_v1(PDO $pdo,array $s,array $v): void
{
    $r=vp3_desk_video_revision_open_v1($pdo,$v);
    if (!$r||!in_array($v['node_id'],[$r['request_node_id'],$r['submitted_node_id']],true)) return;
    if ($v['node_id']===$r['submitted_node_id']) vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_tasks_v1 SET submitted_node_id=NULL WHERE task_id=?',[$r['task_id']]);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0,reminded_epoch=0 WHERE node_id=?',[$r['task_id']]);
    vp3_desk_video_revision_touch_v1($pdo,$r['task_id']);
}

function vp3_desk_video_revision_mutate_v1(PDO $pdo,array $s,string $action,array $in): array
{
    if (!vp3_desk_video_revisions_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for video revision assignments.',503);
    $id=vp3_desk_id_v1($in['id']??null);
    $n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
    $r=vp3_desk_video_revision_row_v1($pdo,$id);
    $task=$r?vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC):null;
    if (!$r||!$task||!vp3_desk_node_visible_v1($pdo,$s,$n)) throw new RuntimeException('Video revision task unavailable.',404);
    vp3_desk_revision_v1($n,$in['expected_revision']??null);
    $view=vp3_desk_video_revision_view_v1($pdo,$s,$n,$task,$r);
    $now=time();$history='';
    if ($action==='video_revision_settings') {
        if (!$view['can_settings']) throw new RuntimeException('This revision assignment is no longer editable.',403);
        $priority=vp3_desk_int_v1($in['priority']??null,1,10);
        $repeat=vp3_desk_int_v1($in['repeat_days']??null,0,30);
        require_once __DIR__.'/agent-reminders-v1.php';
        try {$zone=new DateTimeZone(reminder_zone_v1($in['timezone']??null));}
        catch (InvalidArgumentException $e) {throw new RuntimeException($e->getMessage(),422,$e);}
        $due=(int)$task['due_epoch'];
        if (array_key_exists('due_local',$in)) {
            if (!$view['can_due']) throw new RuntimeException('Only the production owner can change the deadline.',403);
            $due=vp3_desk_task_time_v1($in['due_local'],$zone,$now);
        }
        $reminder=vp3_desk_task_time_v1($in['reminder_local']??null,$zone,$now);
        if (($reminder&&(!$view['can_remind']||($reminder<=$now&&$reminder!==(int)$task['reminder_epoch'])))
            ||($repeat&&!$reminder)) throw new RuntimeException('Choose a future reminder before adding recurrence.',422);
        $reminded=$reminder===(int)$task['reminder_epoch']?(int)$task['reminded_epoch']:0;
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET due_epoch=?,timezone=?,reminder_epoch=?,reminded_epoch=? WHERE node_id=?',
            [$due,$zone->getName(),$reminder,$reminded,$id]);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_tasks_v1 SET priority=?,repeat_days=? WHERE task_id=?',[$priority,$repeat,$id]);
        $event='video_revision_task_settings';
    } else {
        if (!$view['can_respond']) throw new RuntimeException('This video revision is no longer awaiting your work.',403);
        $command=$in['command']??'';
        if ($command==='acknowledge') {
            if ($r['acknowledged_epoch']) return ['id'=>$id,'revision'=>(int)$n['revision'],'video_revision'=>$view];
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_tasks_v1 SET acknowledged_epoch=? WHERE task_id=?',[$now,$id]);
            $event='video_revision_task_acknowledged';
        } elseif ($command==='start'||$command==='reply') {
            $history=$command==='reply'?vp3_production_text_v1($in['note']??null,1000,true):'';
            $progress=$command==='start'?'in_progress':$task['progress_state'];
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_revision_tasks_v1 SET acknowledged_epoch=? WHERE task_id=?',[$r['acknowledged_epoch']?:$now,$id]);
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET progress_state=?,progress_note=? WHERE node_id=?',
                [$progress,$command==='reply'?$history:$task['progress_note'],$id]);
            $event=$command==='start'?'task_progress_in_progress':'video_revision_task_reply';
            if ($command==='reply'&&$s['actor']!==(int)$s['production']['owner_user_id'])
                vp3_desk_task_notice_v1($pdo,$s,(int)$s['production']['owner_user_id'],$id,'production_task_reply');
        } elseif ($command==='remind') {
            $days=vp3_desk_int_v1($in['days']??null,1,30);
            require_once __DIR__.'/agent-reminders-v1.php';
            try {$zone=new DateTimeZone(reminder_zone_v1($in['timezone']??$task['timezone']));}
            catch (InvalidArgumentException $e) {throw new RuntimeException($e->getMessage(),422,$e);}
            $local=(new DateTimeImmutable('@'.$now))->setTimezone($zone)->modify('+'.$days.' days');
            $next=$local->setTime((int)$local->format('H'),(int)$local->format('i'))->getTimestamp();
            vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=?,timezone=?,reminded_epoch=0 WHERE node_id=?',[$next,$zone->getName(),$id]);
            $event='video_revision_task_settings';
        } else throw new RuntimeException('Choose a supported revision response.',422);
    }
    vp3_desk_video_revision_touch_v1($pdo,$id);
    $eventId=vp3_desk_event_v1($pdo,$s,$event,$id);
    if ($history!==''&&vp3_desk_task_history_ready_v1($pdo)) vp3_desk_task_history_note_v1($pdo,$eventId,$history);
    $fresh=vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    return ['id'=>$id,'revision'=>(int)$n['revision']+1,'video_revision'=>vp3_desk_video_revision_view_v1($pdo,$s,$n,$fresh,vp3_desk_video_revision_row_v1($pdo,$id))];
}

/** Operation receipts confirm an earlier write, but never replay private source content. */
function vp3_desk_video_revision_replay_v1(PDO $pdo,array $s,array $saved): array
{
    $n=vp3_desk_row_v1($pdo,$s,'nodes',$saved['id']);
    $r=vp3_desk_video_revision_row_v1($pdo,$n['id']);
    $task=$r?vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_tasks_v1 WHERE node_id=?',[$r['task_id']])->fetch(PDO::FETCH_ASSOC):null;
    if (!$task||!$s['write']||$s['production']['state']!=='active') throw new RuntimeException('Video revision task unavailable.',404);
    $view=vp3_desk_video_revision_view_v1($pdo,$s,$n,$task,$r);
    if (!$view['available']) throw new RuntimeException('Video revision task unavailable.',404);
    if ($view['request_event_id']!==($saved['video_revision']['request_event_id']??null)) throw new RuntimeException('The revision request changed. Open the current task.',409);
    return ['id'=>$n['id'],'revision'=>(int)$n['revision'],'video_revision'=>$view];
}

/** Advance a recurring reminder in local calendar days, skipping missed occurrences. */
function vp3_desk_video_revision_next_v1(int $at,int $now,string $timezone,int $days): int
{
    if ($days<1||$days>30) return 0;
    $zone=new DateTimeZone($timezone);$start=(new DateTimeImmutable('@'.$at))->setTimezone($zone);
    $current=(new DateTimeImmutable('@'.$now))->setTimezone($zone);
    $interval=max(1,intdiv((int)$start->diff($current)->days,$days));
    $next=$start->modify('+'.($interval*$days).' days');
    if ($next->getTimestamp()<=$now) $next=$next->modify('+'.$days.' days');
    return $next->getTimestamp();
}

function vp3_desk_video_revision_remind_v1(PDO $pdo,array $s,array $task,array $r,int $now): bool
{
    $n=vp3_desk_row_v1($pdo,$s,'nodes',$task['node_id']);
    $view=vp3_desk_video_revision_view_v1($pdo,$s,$n,$task,$r);
    if (!$view['can_remind']) {
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0,reminded_epoch=0 WHERE node_id=?',[$r['task_id']]);
        return false;
    }
    $event=vp3_desk_event_v1($pdo,$s,'video_revision_task_reminder',$r['task_id']);
    $v=vp3_desk_video_row_v1($pdo,$r['request_node_id']);
    vp3_desk_video_revision_signal_v1($pdo,$r,$v,$event,'reminder');
    vp3_desk_video_revision_notice_v1($pdo,$s,(int)$task['assignee_id'],$r['task_id'],'reminder');
    $next=vp3_desk_video_revision_next_v1((int)$task['reminder_epoch'],$now,$task['timezone'],(int)$r['repeat_days']);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=?,reminded_epoch=? WHERE node_id=?',
        [$next?:$task['reminder_epoch'],$next?0:$now,$r['task_id']]);
    vp3_desk_video_revision_touch_v1($pdo,$r['task_id']);
    return true;
}
