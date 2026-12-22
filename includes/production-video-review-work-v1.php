<?php
declare(strict_types=1);

/** Owner review is linked to an exact native delivery and a native production task.
 * These rows never copy video bytes, private notes, or another user's Chat. */
function vp3_desk_video_review_work_row_v1(PDO $pdo,string $id,bool $byTask=false): ?array
{
    if (!schema_metadata_table_exists($pdo,'vp3_desk_video_review_work_v1')) return null;
    return vp3_desk_q_v1($pdo,'SELECT * FROM vp3_desk_video_review_work_v1 WHERE '.($byTask?'task_id':'delivery_node_id').'=?',[$id])->fetch(PDO::FETCH_ASSOC)?:null;
}

function vp3_desk_video_review_work_need_v1(PDO $pdo): void
{
    if (!vp3_desk_video_review_work_ready_v1($pdo)) throw new RuntimeException('Run Database Upgrade for the Production Review Inbox.',503);
}

function vp3_desk_video_review_work_task_v1(PDO $pdo,array $w): ?array
{
    return $w['task_id']?vp3_desk_q_v1($pdo,'SELECT t.*,n.deleted,n.revision,n.production_id FROM vp3_desk_tasks_v1 t
        JOIN vp3_desk_nodes_v1 n ON n.id=t.node_id WHERE t.node_id=?',[$w['task_id']])->fetch(PDO::FETCH_ASSOC)?:null:null;
}

/** Called inside the production lock. A full desk does not discard the submitted cut. */
function vp3_desk_video_review_work_ensure_v1(PDO $pdo,array $s,array $v,bool $taskRequired=false,bool $makeTask=true): array
{
    vp3_desk_video_review_work_need_v1($pdo);
    $id=$v['node_id'];$owner=(int)$s['production']['owner_user_id'];
    $w=vp3_desk_video_review_work_row_v1($pdo,$id);
    if (!$w) {
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_video_review_work_v1(delivery_node_id) VALUES(?)',[$id]);
        $w=vp3_desk_video_review_work_row_v1($pdo,$id);
    }
    if (!$makeTask||$v['review_state']!=='pending'||$w['task_id']) return $w;
    if ((int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_nodes_v1 WHERE production_id=? AND deleted=0',[$v['production_id']])->fetchColumn()>=500) {
        if ($taskRequired) throw new RuntimeException('Remove a desk item before creating the owner review task.',409);
        return $w;
    }
    $task=bin2hex(random_bytes(16));$now=time();
    // The actual contributor initiated the event. The review task belongs solely to the owner.
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_nodes_v1(id,production_id,contributor_id,kind,source_id,source_owner_id,source_grant,title,note,payload_json,shared,folder_id,revision,deleted,created_epoch,updated_epoch)
        VALUES(?,?,?,?,?,?,?,?,?,?,1,?,1,0,?,?)',[$task,$v['production_id'],$owner,'production_task',$id,(int)$v['source_owner_id'],'','Review video · Version '.(int)$v['version_number'],'','{}',null,$now,$now]);
    vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_tasks_v1(node_id,assignee_id,due_epoch,timezone,reminder_epoch,reminded_epoch,completed_epoch)
        VALUES(?,?,0,?,0,0,0)',[$task,$owner,'UTC']);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_work_v1 SET task_id=? WHERE delivery_node_id=?',[$task,$id]);
    vp3_desk_event_v1($pdo,$s,'video_review_task_assigned',$task);
    return vp3_desk_video_review_work_row_v1($pdo,$id);
}

function vp3_desk_video_review_chat_where_v1(PDO $pdo,string $alias=''): string
{
    $prefix=$alias===''?'':$alias.'.';
    $sql=$prefix.'user_agent_id IS NULL';
    foreach (['team_workspace_id','artist_workspace_id','is_shared'] as $column) {
        if (schema_metadata_column_exists($pdo,'chat_conversations',$column)) $sql.=' AND COALESCE('.$prefix.$column.',0)=0';
    }
    return $sql;
}

function vp3_desk_video_review_chat_latest_v1(PDO $pdo,int $owner): int
{
    if (!schema_metadata_table_exists($pdo,'chat_conversations')) return 0;
    return (int)vp3_desk_q_v1($pdo,'SELECT id FROM chat_conversations WHERE user_id=? AND '.vp3_desk_video_review_chat_where_v1($pdo)
        .' ORDER BY updated_at DESC,id DESC LIMIT 1',[$owner])->fetchColumn();
}

function vp3_desk_video_review_work_signal_v1(PDO $pdo,array $s,array $v,string $event,string $kind,bool $notice=true): void
{
    $owner=(int)$s['production']['owner_user_id'];
    if (schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1')) {
        vp3_desk_q_v1($pdo,'INSERT INTO vp3_desk_video_review_signals_v1(event_id,delivery_node_id,recipient_id,conversation_id,signal_kind,created_epoch)
            VALUES(?,?,?,?,?,?)',[$event,$v['node_id'],$owner,vp3_desk_video_review_chat_latest_v1($pdo,$owner),$kind,time()]);
    }
    if ($notice&&schema_metadata_table_exists($pdo,'notifications')) {
        require_once __DIR__.'/notifications.php';
        notification_create_locked($owner,'production_video_review_'.$kind,$kind==='reminder'?'Video review reminder':'Finished video ready for review',
            'Open your production review inbox to review the current version.',
            url('/production-desk.php?production='.$v['production_id'].'&source='.$v['node_id']),'production_task');
    }
}

function vp3_desk_video_review_work_shared_v1(PDO $pdo,array $s,array $v): void
{
    if (!vp3_desk_video_review_work_ready_v1($pdo)||$v['review_state']!=='pending') return;
    // The contributor's write cannot choose the reviewer's identity or Chat.
    $w=vp3_desk_video_review_work_ensure_v1($pdo,$s,$v);
    $event=vp3_desk_event_v1($pdo,$s,'video_review_requested',$v['node_id']);
    $revision=vp3_desk_video_revision_open_v1($pdo,$v);
    vp3_desk_video_review_work_signal_v1($pdo,$s,$v,$event,'requested',($revision['submitted_node_id']??null)!==$v['node_id']);
}

function vp3_desk_video_review_work_withdrawn_v1(PDO $pdo,array $v): void
{
    if (!vp3_desk_video_review_work_ready_v1($pdo)||!($w=vp3_desk_video_review_work_row_v1($pdo,$v['node_id']))) return;
    // Permission loss never causes a previously queued announcement to be sent on re-share.
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_signals_v1 SET delivered=1,announced=1 WHERE delivery_node_id=? AND delivered=0',[$v['node_id']]);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_work_v1 SET repeat_days=0 WHERE delivery_node_id=?',[$v['node_id']]);
    if ($w['task_id']) {
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0,reminded_epoch=0 WHERE node_id=?',[$w['task_id']]);
        vp3_desk_video_revision_touch_v1($pdo,$w['task_id']);
    }
}

function vp3_desk_video_review_work_decided_v1(PDO $pdo,array $s,array $v,string $event): ?string
{
    if (!vp3_desk_video_review_work_ready_v1($pdo)) return null;
    $w=vp3_desk_video_review_work_ensure_v1($pdo,$s,$v,false,false);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_work_v1 SET decision_event_id=?,repeat_days=0 WHERE delivery_node_id=?',[$event,$v['node_id']]);
    if ($w['task_id']) {
        $changed=vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET completed_epoch=?,reminder_epoch=0,reminded_epoch=0 WHERE node_id=? AND completed_epoch=0',[time(),$w['task_id']]);
        if ($changed->rowCount()) {
            vp3_desk_video_revision_touch_v1($pdo,$w['task_id']);
            vp3_desk_event_v1($pdo,$s,'task_completed',$w['task_id']);
        }
    }
    return $w['task_id'];
}

function vp3_desk_video_review_work_view_v1(PDO $pdo,array $s,array $v): ?array
{
    if ($s['actor']!==(int)$s['production']['owner_user_id']||!vp3_desk_video_review_work_ready_v1($pdo)) return null;
    $w=vp3_desk_video_review_work_row_v1($pdo,$v['node_id'])??['task_id'=>null,'priority'=>5,'repeat_days'=>0];
    $t=vp3_desk_video_review_work_task_v1($pdo,$w);
    $available=vp3_desk_video_revision_source_v1($pdo,$s,$v['node_id'])!==null;
    $pending=$available&&$v['review_state']==='pending';
    $active=$s['production']['state']==='active';
    $inputWarning='';$audio=[];
    if($available&&$v['review_state']==='approved'){
        try{
            $plan=vp3_cut_require_current_v5($pdo,(int)$v['source_owner_id'],(int)$v['project_id'],$v['project_revision'],$v['export_id']);
            if($s['actor']===(int)$v['source_owner_id'])$audio=vp3_cut_audio_spans_v5($plan);
        }catch(RuntimeException $e){
            if($e->getCode()!==409)throw $e;
            $inputWarning=$e->getMessage();
        }
    }
    $deliveryCount=$available&&$v['review_state']==='approved'&&schema_metadata_table_exists($pdo,'vp3_desk_delivery_receipts_v1')
        ?(int)vp3_desk_q_v1($pdo,'SELECT COUNT(*) FROM vp3_desk_delivery_receipts_v1 WHERE delivery_node_id=?',[$v['node_id']])->fetchColumn():0;
    return ['available'=>$available,'delivery_count'=>$deliveryCount,'delivery_id'=>$v['node_id'],'state'=>$available?$v['review_state']:'unavailable',
        'task_id'=>$w['task_id'],'task_revision'=>(int)($t['revision']??0),'task_archived'=>(bool)($t['deleted']??false),
        'completed'=>(bool)($t['completed_epoch']??false),'priority'=>(int)$w['priority'],
        'due_epoch'=>$available?(int)($t['due_epoch']??0):0,'reminder_epoch'=>$pending?(int)($t['reminder_epoch']??0):0,
        'reminded_epoch'=>$pending?(int)($t['reminded_epoch']??0):0,'timezone'=>$t['timezone']??'UTC',
        'repeat_days'=>$pending?(int)$w['repeat_days']:0,
        'can_schedule'=>$pending&&$active&&!($t['deleted']??false),
        'checklist'=>($available&&$v['review_state']==='approved')?[
            'preview'=>(bool)($w['preview_checked']??false),'version'=>(bool)($w['version_checked']??false),
            'destination'=>(bool)($w['destination_checked']??false),'destination_note'=>$w['destination_note']??'',
            'input_warning'=>$inputWarning,'audio'=>$audio,
            'ready'=>$inputWarning===''&&(bool)($w['checklist_ready']??false),'saved_epoch'=>(int)($w['checklist_epoch']??0),
            'can_edit'=>$active&&$inputWarning==='']:null];
}

/** Settings use the delivery and task's independent versions. No task edit can act as approval. */
function vp3_desk_video_review_work_mutate_v1(PDO $pdo,array $s,string $action,array $in): array
{
    vp3_desk_video_review_work_need_v1($pdo);
    if ($s['role']!=='owner') throw new RuntimeException('Only the production owner manages the Review Inbox.',403);
    $id=vp3_desk_id_v1($in['id']??null);
    $n=vp3_desk_row_v1($pdo,$s,'nodes',$id);
    $v=vp3_desk_video_revision_source_v1($pdo,$s,$id);
    if (!$v) throw new RuntimeException('Shared finished video unavailable.',404);
    vp3_desk_revision_v1($n,$in['expected_revision']??null);
    if ($action==='video_release_checklist') {
        if ($v['review_state']!=='approved') throw new RuntimeException('Only the current approved cut can be marked ready for delivery.',409);
        $preview=vp3_desk_bool_v1($in['preview']??null);$version=vp3_desk_bool_v1($in['version']??null);
        $destination=vp3_desk_bool_v1($in['destination']??null);
        $note=vp3_production_text_v1($in['destination_note']??'',200);
        if ($destination&&$note==='') throw new RuntimeException('Record the intended delivery destination.',422);
        $ready=$preview&&$version&&$destination;
        if($ready)vp3_cut_require_current_v5($pdo,(int)$v['source_owner_id'],(int)$v['project_id'],$v['project_revision'],$v['export_id']);
        vp3_desk_video_review_work_ensure_v1($pdo,$s,$v,false,false);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_work_v1 SET preview_checked=?,version_checked=?,destination_checked=?,
            destination_note=?,checklist_ready=?,checklist_epoch=? WHERE delivery_node_id=?',[(int)$preview,(int)$version,(int)$destination,$note,(int)$ready,time(),$id]);
        vp3_desk_video_revision_touch_v1($pdo,$id);
        vp3_desk_event_v1($pdo,$s,'video_delivery_checklist_saved',$id);
        return ['id'=>$id,'revision'=>(int)$n['revision']+1,'ready'=>$ready];
    }
    if ($v['review_state']!=='pending') throw new RuntimeException('This cut is no longer awaiting review.',409);
    $w=vp3_desk_video_review_work_row_v1($pdo,$id);
    $t=$w?vp3_desk_video_review_work_task_v1($pdo,$w):null;
    vp3_desk_revision_v1($t??['revision'=>0],$in['expected_task_revision']??null);
    if ($t&&($t['deleted']||$t['completed_epoch'])) throw new RuntimeException('Restore this open review task before scheduling it.',409);
    $w=vp3_desk_video_review_work_ensure_v1($pdo,$s,$v,true);
    $t=vp3_desk_video_review_work_task_v1($pdo,$w);$tid=$w['task_id'];$now=time();
    require_once __DIR__.'/agent-reminders-v1.php';
    try {$zone=new DateTimeZone(reminder_zone_v1($in['timezone']??$t['timezone']));}
    catch (InvalidArgumentException $e) {throw new RuntimeException($e->getMessage(),422,$e);}
    if ($action==='video_review_remind') {
        $days=vp3_desk_int_v1($in['days']??null,1,30);
        $local=(new DateTimeImmutable('@'.$now))->setTimezone($zone)->modify('+'.$days.' days');
        $reminder=$local->setTime((int)$local->format('H'),(int)$local->format('i'))->getTimestamp();
        $due=(int)$t['due_epoch'];$repeat=(int)$w['repeat_days'];$priority=(int)$w['priority'];$reminded=0;
    } else {
        $priority=vp3_desk_int_v1($in['priority']??null,1,10);
        $repeat=vp3_desk_int_v1($in['repeat_days']??null,0,30);
        $due=vp3_desk_task_time_v1($in['due_local']??null,$zone,$now);
        $reminder=vp3_desk_task_time_v1($in['reminder_local']??null,$zone,$now);
        if (($reminder&&$reminder<=$now&&$reminder!==(int)$t['reminder_epoch'])||($repeat&&!$reminder))
            throw new RuntimeException('Choose a future reminder before adding recurrence.',422);
        $reminded=$reminder===(int)$t['reminder_epoch']?(int)$t['reminded_epoch']:0;
        if ($repeat&&$reminded) throw new RuntimeException('Choose the next reminder time before repeating a delivered reminder.',422);
    }
    if ($reminder&&!schema_metadata_table_exists($pdo,'notifications')) throw new RuntimeException('Run Database Upgrade for task notifications.',503);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET due_epoch=?,timezone=?,reminder_epoch=?,reminded_epoch=? WHERE node_id=?',
        [$due,$zone->getName(),$reminder,$reminded,$tid]);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_work_v1 SET priority=?,repeat_days=? WHERE delivery_node_id=?',[$priority,$repeat,$id]);
    vp3_desk_video_revision_touch_v1($pdo,$tid);
    vp3_desk_event_v1($pdo,$s,'video_review_task_settings',$tid);
    return ['id'=>$id,'revision'=>(int)$n['revision'],'task_id'=>$tid,'task_revision'=>(int)$t['revision']+1,'reminder_epoch'=>$reminder];
}

function vp3_desk_video_review_work_replay_v1(PDO $pdo,array $s,string $action,array $saved): array
{
    vp3_desk_video_review_work_need_v1($pdo);
    if ($s['role']!=='owner'||$s['production']['state']!=='active') throw new RuntimeException('Review Inbox unavailable.',403);
    $v=vp3_desk_video_revision_source_v1($pdo,$s,$saved['id']);
    if (!$v) throw new RuntimeException('Shared finished video unavailable.',404);
    $n=vp3_desk_row_v1($pdo,$s,'nodes',$v['node_id']);
    if ((int)$n['revision']!==(int)$saved['revision']) throw new RuntimeException('The review changed. Open its current version.',409);
    if ($action==='video_release_checklist') {
        if ($v['review_state']!=='approved') throw new RuntimeException('This cut is no longer the current approved version.',409);
        if(!empty($saved['ready']))vp3_cut_require_current_v5($pdo,(int)$v['source_owner_id'],(int)$v['project_id'],$v['project_revision'],$v['export_id']);
    } else {
        $w=vp3_desk_video_review_work_view_v1($pdo,$s,$v);
        if (!$w['can_schedule']||$w['task_revision']!==$saved['task_revision']) throw new RuntimeException('The review schedule changed. Refresh the review.',409);
    }
    return $saved;
}

/** Bounded, owner-only cross-production queue. Revalidate each source before projection. */
function vp3_desk_video_review_queue_v1(PDO $pdo,int $actor,array $in): array
{
    vp3_desk_video_review_work_need_v1($pdo);
    $filter=$in['filter']??'pending';
    $state=match($filter) {'pending'=>'pending','revisions'=>'changes_requested','ready'=>'approved',default=>throw new RuntimeException('Choose a review queue.',422)};
    $after=$in['after']??'';$args=[$actor,$state];
    $priority='COALESCE(w.priority,5)';
    $due='CASE WHEN t.due_epoch>0 AND tn.deleted=0 THEN t.due_epoch ELSE 999999999999 END';
    $sql="SELECT d.*, $priority AS queue_priority, $due AS queue_due FROM vp3_desk_video_deliveries_v1 d
        JOIN vp3_desk_nodes_v1 n ON n.id=d.node_id JOIN vp3_productions_v1 p ON p.id=d.production_id
        LEFT JOIN vp3_desk_video_review_work_v1 w ON w.delivery_node_id=d.node_id
        LEFT JOIN vp3_desk_tasks_v1 t ON t.node_id=w.task_id LEFT JOIN vp3_desk_nodes_v1 tn ON tn.id=t.node_id
        WHERE p.owner_user_id=? AND p.state='active' AND d.review_state=? AND n.shared=1 AND n.deleted=0";
    if (isset($in['production_id'])) {
        $scope=vp3_desk_scope_v1($pdo,$actor,vp3_desk_id_v1($in['production_id']));
        if ($scope['role']!=='owner') throw new RuntimeException('Only the owner can open this Review Inbox.',403);
        $sql.=' AND d.production_id=?';$args[]=$scope['production']['id'];
    }
    if (isset($in['delivery_id'])) {$sql.=' AND d.node_id=?';$args[]=vp3_desk_id_v1($in['delivery_id']);}
    if ($after!=='') {
        if (!is_string($after)||!preg_match('/\A([1-9]|10):([0-9]{1,12}):([a-f0-9]{32})\z/D',$after,$m)) throw new RuntimeException('Choose a saved review page.',422);
        $pr=(int)$m[1];$at=(int)$m[2];
        $sql.=" AND ($priority<CAST(? AS DECIMAL(18,0)) OR ($priority=CAST(? AS DECIMAL(18,0)) AND ($due>CAST(? AS DECIMAL(18,0)) OR ($due=CAST(? AS DECIMAL(18,0)) AND d.node_id>?))))";
        array_push($args,$pr,$pr,$at,$at,$m[3]);
    }
    $rows=vp3_desk_q_v1($pdo,$sql.' ORDER BY queue_priority DESC,queue_due,d.node_id LIMIT 26',$args)->fetchAll(PDO::FETCH_ASSOC);
    $items=[];$page=array_slice($rows,0,25);
    foreach ($page as $r) {
        try {
            $s=vp3_desk_scope_v1($pdo,$actor,$r['production_id']);
            if ($s['role']!=='owner'||$s['production']['state']!=='active') continue;
            $v=vp3_desk_video_revision_source_v1($pdo,$s,$r['node_id']);
            if (!$v||$v['review_state']!==$state) continue;
            $n=vp3_desk_row_v1($pdo,$s,'nodes',$v['node_id']);
            $source=vp3_desk_source_safe_v1($pdo,$s,$n);if (!$source['available']) continue;
            $revision=vp3_desk_video_revision_open_v1($pdo,$v);
            // A newer submitted or requested version belongs in its own queue.
            if ($state==='changes_requested'&&$revision&&($revision['request_node_id']!==$v['node_id']||$revision['submitted_node_id'])) continue;
            if ($state==='changes_requested'&&!$revision) {
                $approved=vp3_desk_q_v1($pdo,"SELECT 1 FROM vp3_desk_video_deliveries_v1 WHERE production_id=? AND source_owner_id=? AND project_id=? AND story_id=? AND review_state='approved' AND version_number>? LIMIT 1",
                    [...vp3_desk_video_group_args_v1($v),(int)$v['version_number']])->fetchColumn();
                if ($approved) continue;
            }
            $view=vp3_desk_video_view_v1($pdo,$s,$n,$v);
            $items[]=['id'=>$n['id'],'revision'=>(int)$n['revision'],'production_id'=>$v['production_id'],'production_title'=>$s['production']['title'],
                'title'=>$n['title']?:$source['title'],'preview_url'=>$source['preview_url'],'version'=>(int)$v['version_number'],
                'story'=>$view['story'],'state'=>$state,'review_token'=>$view['can_review']?vp3_desk_video_review_token_v1($pdo,$v,$n):'',
                'revision_task_id'=>$view['revision_task_id'],'review_work'=>vp3_desk_video_review_work_view_v1($pdo,$s,$v)];
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException||!in_array((int)$e->getCode(),[403,404],true)) throw $e;
        }
    }
    $last=end($page);
    return ['ok'=>true,'items'=>$items,'next'=>count($rows)>25?$last['queue_priority'].':'.$last['queue_due'].':'.$last['node_id']:''];
}

function vp3_desk_video_review_work_remind_v1(PDO $pdo,array $s,array $task,array $w,int $now): bool
{
    $v=vp3_desk_video_revision_source_v1($pdo,$s,$w['delivery_node_id']);
    if (!$v||$v['review_state']!=='pending'||$s['role']!=='owner'||!vp3_desk_video_review_work_ready_v1($pdo)) {
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=0,reminded_epoch=0 WHERE node_id=?',[$w['task_id']]);
        vp3_desk_q_v1($pdo,'UPDATE vp3_desk_video_review_work_v1 SET repeat_days=0 WHERE delivery_node_id=?',[$w['delivery_node_id']]);
        vp3_desk_video_revision_touch_v1($pdo,$w['task_id']);
        return false;
    }
    $event=vp3_desk_event_v1($pdo,$s,'video_review_task_reminder',$w['task_id']);
    vp3_desk_video_review_work_signal_v1($pdo,$s,$v,$event,'reminder');
    $next=vp3_desk_video_revision_next_v1((int)$task['reminder_epoch'],$now,$task['timezone'],(int)$w['repeat_days']);
    vp3_desk_q_v1($pdo,'UPDATE vp3_desk_tasks_v1 SET reminder_epoch=?,reminded_epoch=? WHERE node_id=?',[$next?:$task['reminder_epoch'],$next?0:$now,$w['task_id']]);
    vp3_desk_video_revision_touch_v1($pdo,$w['task_id']);
    return true;
}
