<?php
declare(strict_types=1);
require_once __DIR__.'/agent-task-lists-v1.php';
require_once __DIR__.'/agent-task-controls-state-v1.php';
require_once __DIR__.'/agent-reminders-v1.php';
require_once __DIR__.'/task-daily-controls-v2.php';
require_once __DIR__.'/task-routines-v3.php';
require_once __DIR__.'/task-list-phone-shares-v3.php';
require_once __DIR__.'/task-list-followthrough-v4.php';
require_once __DIR__.'/task-list-replacements-v1.php';
require_once __DIR__.'/task-shopping-training-v1.php';

/** A Chat button is bound to a saved assistant post and its exact source. */
function vp3_task_controls_post_v1(PDO $pdo,array $u,array $p,int $cid,int $mid,bool $current=true): array
{
    $q=$pdo->prepare("SELECT context_json FROM chat_messages WHERE id=? AND conversation_id=? AND role='assistant'");$q->execute([$mid,$cid]);$raw=$q->fetchColumn();if($raw===false)throw new RuntimeException('Chat post unavailable.',404);
    $context=json_decode((string)$raw,true,32,JSON_THROW_ON_ERROR);
    if(!empty($context['task_context']['pending_token'])){
        if($current){$pending=vp3_task_list_pending_v1($pdo,$u,$p,['conversation_id'=>$cid]);if(!$pending||!hash_equals($pending['token'],(string)$context['task_context']['pending_token']))throw new RuntimeException('This list question changed. Use the current Chat post.',409);}
        return ['mode'=>'list_confirmation','token'=>$context['task_context']['pending_token']];
    }
    if(!empty($context['reminder']['occurrence_id'])){
        $q=$pdo->prepare('SELECT * FROM agent_reminder_occurrences_v1 WHERE id=? AND reminder_id=? AND owner_user_id=?'.($current?reminder_current_alert_sql_v1('agent_reminder_occurrences_v1') : ''));$q->execute([(int)$context['reminder']['occurrence_id'],(int)$context['reminder']['id'],(int)$u['id']]);$o=$q->fetch(PDO::FETCH_ASSOC);
        if(!$o||($current&&($o['status']!=='pending'||$o['notified_at']===null||(int)$o['message_id']!==$mid||$o['scheduled_at']!==($context['reminder']['scheduled_at']??''))))throw new RuntimeException('This reminder occurrence changed. Use its latest post.',409);
        return ['mode'=>'reminder','occurrence_id'=>(int)$o['id'],'scheduled_at'=>$o['scheduled_at'],'wake_at'=>$o['wake_at'],'record'=>vp3_task_controls_record_v1($pdo,$u,$p,'reminder',(int)$context['reminder']['id'])];
    }
    $receipt=$context['tool_receipt']??[];
    if(($receipt['capability']??'')==='tasks.manage'||(($receipt['capability']??'')==='tasks.lists'&&($receipt['operation']??'')==='create_task')){
        return ['mode'=>'task','record'=>vp3_task_controls_record_v1($pdo,$u,$p,'task',(int)($receipt['record_id']??0))];
    }
    foreach($context['sticky_notes']??[] as $ref)if(($ref['kind']??'')==='task_list')return ['mode'=>'list','record'=>vp3_task_controls_record_v1($pdo,$u,$p,'list',(int)$ref['id'])];
    throw new RuntimeException('This post has no current task controls.',409);
}

function vp3_task_controls_post_request_v1(PDO $pdo,array $u,array $p,int $cid,array $input,?DateTimeImmutable $now): array
{
    $mid=vp3_task_controls_id_v1($input['message_id']??0);
    $target=vp3_task_controls_post_v1($pdo,$u,$p,$cid,$mid,$input['action']==='post_read');
    if($input['action']==='post_read')return ['ok'=>true,...array_diff_key($target,['token'=>true])];
    $choice=$input['choice']??'';$base=['request_id'=>$input['request_id']??'','_source_message'=>$mid,'_choice'=>$choice];
    if($target['mode']==='list_confirmation'){
        if(!in_array($choice,['confirm_list','cancel_list'],true))throw new InvalidArgumentException('Choose Create list or Cancel.');
        return vp3_task_controls_execute_v1($pdo,$u,$p,$cid,$base+['action'=>$choice,'kind'=>'list','id'=>0],$now);
    }
    // Resolve relative times inside the transaction, after checking for a replay.
    return vp3_task_controls_execute_v1($pdo,$u,$p,$cid,[
        'action'=>'quick_response','request_id'=>$base['request_id'],'_source_message'=>$mid,
        'revision'=>$input['revision']??'','choice'=>$choice,'minutes'=>$input['minutes']??null,
        'days'=>$input['days']??null,'timezone'=>$input['timezone']??'UTC',
    ],$now);
}

/** Rebuild the foreground card under the account lock. Never infer an ID from a title. */
function vp3_task_attention_target_v1(PDO $pdo,array $u,array $p,int $cid,mixed $key,DateTimeImmutable $now): array
{
    if($cid<1||!is_string($key)||!preg_match('/\A[a-f0-9]{64}\z/D',$key))throw new InvalidArgumentException('Select a current Chat update.');
    require_once __DIR__.'/agent-working-context-v1.php';
    require_once __DIR__.'/agent-capability-chat-v1.php';
    $agent=vp3_task_list_agent_v1($p);
    $dates=[];
    $top=vp3_catch_up_candidates_v1($pdo,$u,'all',$agent,true,$now,reminderDates:$dates)['items'][0]??null;
    if(!$top||!hash_equals(vp3_working_context_key_v1((int)$u['id'],$agent,$cid,$top),$key)
        ||!preg_match('/\A(task|reminder):([1-9][0-9]*)\z/D',$top['id'],$match))
        throw new RuntimeException('This update changed. Check the latest card.',409);
    $record=vp3_task_controls_record_v1($pdo,$u,$p,$match[1],(int)$match[2]);
    if($record['archived_at']!==null)throw new RuntimeException('This item was archived.',409);
    if($match[1]==='task')return ['mode'=>'task','record'=>$record];

    $id=$record['id'];$owner=(int)$u['id'];
    $q=$pdo->prepare('SELECT * FROM agent_reminders_v1 WHERE id=? AND owner_user_id=?'.reminder_lock_v1($pdo));
    $q->execute([$id,$owner]);$r=$q->fetch(PDO::FETCH_ASSOC);
    if(!$r||$r['status']!=='active'||$r['revision']!=$record['reminder']['revision']||!vp3_task_controls_reminder_current_v1($pdo,$r)
        ||!empty($r['followup_action_id']))throw new RuntimeException('Review the latest reminder in Tasks & Lists.',409);
    // Match reminder_list_rows_v1, including older reminders which have no Chat post yet.
    $q=$pdo->prepare("SELECT id,scheduled_at,wake_at FROM agent_reminder_occurrences_v1 WHERE owner_user_id=? AND reminder_id=?
        AND status='pending' AND wake_at<=?".reminder_current_alert_sql_v1('agent_reminder_occurrences_v1')
        ." ORDER BY wake_at DESC,id DESC LIMIT 1".reminder_lock_v1($pdo));
    $stamp=reminder_utc_v1($now);
    $q->execute([$owner,$id,$stamp]);$o=$q->fetch(PDO::FETCH_ASSOC);
    if(!$o||($r['next_at']!==null&&$r['next_at']<=$stamp&&$r['next_at']>$o['wake_at'])){
        $oid=reminder_materialize_due_locked_v1($pdo,$r,$now);
        $o=['id'=>$oid,'scheduled_at'=>$r['next_at'],'wake_at'=>$r['next_at']];
        $record=vp3_task_controls_record_v1($pdo,$u,$p,'reminder',$id);
    }
    if((int)$o['id']<1||$o['scheduled_at']!==($dates[$top['id']]??null)||$o['wake_at']>reminder_utc_v1($now))throw new RuntimeException('This reminder is no longer due.',409);
    return ['mode'=>'reminder','record'=>$record,'occurrence_id'=>(int)$o['id'],'scheduled_at'=>$o['scheduled_at'],'wake_at'=>$o['wake_at']];
}

/** One set of responses for saved messages and the live Top of Mind card. */
function vp3_task_quick_change_v1(array $target,array $input,DateTimeImmutable $now): array
{
    $record=$target['record'];$kind=$record['kind'];$choice=$input['choice']??'';
    if($choice==='done')$choice=$kind==='reminder'?'done_today':'complete_task';
    $base=['_choice'=>$choice,'kind'=>$kind,'id'=>$record['id']];
    if($kind==='reminder')$base+=['_occurrence'=>$target['occurrence_id'],'_scheduled'=>$target['scheduled_at']];
    if($choice==='remind_in'){
        $minutes=$input['minutes']??0;
        if(!is_int($minutes)||$minutes<1||$minutes>10080)throw new InvalidArgumentException('Choose a time from 1 minute to 7 days.');
        if($kind==='reminder')return $base+['action'=>'occurrence','operation'=>'snooze','minutes'=>$minutes];
        if($kind!=='task')throw new InvalidArgumentException('Choose a task or reminder.');
        $zone=reminder_zone_v1($input['timezone']??'UTC');
        $start=$now->modify('+'.$minutes.' minutes')->setTimezone(new DateTimeZone($zone));
        return $base+['action'=>'remind','minutes'=>$minutes,'schedule'=>['timezone'=>$zone,'start_local'=>$start->format('Y-m-d\TH:i:s')]];
    }
    if($choice==='still_active'&&$kind==='reminder')return $base+['action'=>'acknowledge'];
    if((in_array($choice,['complete_task','still_active'],true)&&$kind!=='task')
        ||(in_array($choice,['done_today','snooze','dismiss','stop_repeating'],true)&&$kind!=='reminder')
        ||($choice==='remind_days'&&$kind==='reminder'))throw new InvalidArgumentException('That response is unavailable for this post.');
    return $base+match($choice){
        'complete_task'=>['action'=>'status','status'=>'completed'],
        'still_active'=>['action'=>'status','status'=>'in_progress'],
        'done_today'=>['action'=>'occurrence','operation'=>'complete'],
        'snooze'=>['action'=>'occurrence','operation'=>'snooze','minutes'=>10],
        'dismiss'=>['action'=>'occurrence','operation'=>'dismiss'],
        'stop_repeating'=>['action'=>'occurrence','operation'=>'cancel'],
        'remind_days'=>['action'=>'remind','schedule'=>['days'=>$input['days']??null,'timezone'=>$input['timezone']??'UTC','recurrence'=>'none','delivery'=>'both']],
        default=>throw new InvalidArgumentException('Unsupported quick response.')};
}

function vp3_task_controls_ready_v1(): bool
{
    foreach(['agent_task_controls_v1','agent_task_reminder_links_v1','agent_task_control_requests_v1'] as $t)if(!table_exists($t))return false;
    return true;
}
function vp3_task_controls_id_v1(mixed $v,bool $zero=false): int
{
    if(!is_int($v)||$v<($zero?0:1))throw new InvalidArgumentException('Choose a valid saved item.');return $v;
}
function vp3_task_controls_scope_v1(PDO $pdo,array $u,array $p,int $cid): void
{
    vp3_task_list_authorize_v1($pdo,$u,$p,$cid);
    if(function_exists('vp3_participant_scope_v1')&&vp3_participant_scope_v1()!==null)throw new RuntimeException('Use the shared participant task controls for this conversation.',403);
    if(!vp3_task_controls_ready_v1())throw new RuntimeException('Run upgrade.php to enable manual task controls.',503);
}
function vp3_task_controls_record_v1(PDO $pdo,array $u,array $p,string $kind,int $id): array
{
    $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    if($kind==='task'){
        vp3_task_list_existing_task_v1($pdo,$u,$p,$id);
        $q=$pdo->prepare('SELECT * FROM agent_memory_items WHERE id=? AND user_id=?');$q->execute([$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
        $meta=json_decode((string)$row['metadata_json'],true,32,JSON_THROW_ON_ERROR);
        $r=['kind'=>'task','id'=>$id,'title'=>(string)$row['subject'],'notes'=>(string)$row['memory_text'],'status'=>$meta['task_status']??'open','due_at'=>$meta['due_at']??$meta['due_date']??''];
        $q=$pdo->prepare('SELECT l.id,l.name FROM agent_task_lists_v1 l JOIN agent_task_list_items_v1 i ON l.id=i.list_id WHERE i.task_id=? AND l.owner_user_id=? AND l.agent_scope_id=? ORDER BY l.id');$q->execute([$id,$owner,$agent]);$r['lists']=$q->fetchAll(PDO::FETCH_ASSOC);
    }elseif($kind==='list'){
        $q=$pdo->prepare('SELECT * FROM agent_task_lists_v1 WHERE id=? AND owner_user_id=? AND agent_scope_id=?');$q->execute([$id,$owner,$agent]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||(function_exists('vp3_participant_resource_v1')&&!vp3_participant_resource_v1($pdo,$u,$p,'task_list',$id)))throw new RuntimeException('List unavailable in this Agent.',404);
        $r=['kind'=>'list','id'=>$id,'title'=>$row['name'],'notes'=>'','status'=>'open','due_at'=>''];
    }elseif($kind==='reminder'){
        $q=$pdo->prepare('SELECT * FROM agent_reminders_v1 WHERE id=? AND owner_user_id=?');$q->execute([$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||!reminder_initiative_agent_visible_v1($pdo,$row,$p)||(function_exists('vp3_participant_resource_v1')&&!vp3_participant_resource_v1($pdo,$u,$p,'reminder',$id)))throw new RuntimeException('Reminder unavailable in this Agent.',404);
        if(!empty($row['followup_action_id'])||!empty($row['research_origin_json']))throw new RuntimeException('Manage this specialist revisit from its original Chat review.',409);
        $r=['kind'=>'reminder','id'=>$id,'title'=>$row['title'],'notes'=>'','status'=>$row['status'],'due_at'=>$row['next_at']??'','reminder'=>$row];
    }else throw new InvalidArgumentException('Choose a task, list or reminder.');
    $state=vp3_task_controls_state_v1($pdo,$owner,$agent,$kind,$id);$r+=$state;
    $link=null;
    if($kind!=='reminder'){
        $q=$pdo->prepare('SELECT r.*,l.pause_reason FROM agent_task_reminder_links_v1 l JOIN agent_reminders_v1 r ON l.reminder_id=r.id AND l.owner_user_id=r.owner_user_id WHERE l.owner_user_id=? AND l.agent_scope_id=? AND l.kind=? AND l.record_id=?');$q->execute([$owner,$agent,$kind,$id]);$link=$q->fetch(PDO::FETCH_ASSOC)?:null;$r['reminder']=$link;
    }
    if($r['reminder']&&($days=vp3_calendar_month_days_v1($r['reminder']))){
        $r['reminder']['month_days']=$days;
        $r['reminder']['repeat_label']=vp3_calendar_repeat_label_v1($r['reminder']);
    }
    $r['followup_rule']=$r['reminder']?vp3_task_daily_rule_v2($pdo,$owner,(int)$r['reminder']['id']):null;
    $r['revision']=hash('sha256',json_encode([$row,$state,$r['lists']??[],$link,$r['followup_rule']],JSON_THROW_ON_ERROR));
    return $r;
}
function vp3_task_controls_inventory_v1(PDO $pdo,array $u,array $p,array $input,?DateTimeImmutable $now=null): array
{
    $now??=reminder_now_v1();$dayView=$input['day_view']??'all';$zone=reminder_zone_v1($input['timezone']??'UTC');
    if(!in_array($dayView,['all','today','overdue','upcoming'],true))throw new InvalidArgumentException('Choose a daily task view.');
    $collection=$input['collection']??'tasks';$filter=$input['filter']??'active';$search=$input['search']??'';$cursor=$input['cursor']??'';$list=vp3_task_controls_id_v1($input['list_id']??0,true);
    if(!in_array($collection,['tasks','lists','reminders'],true)||!in_array($filter,['active','completed','archived','all'],true)||!is_string($search)||mb_strlen($search)>100||!is_string($cursor))throw new InvalidArgumentException('Invalid task view.');
    $kind=['tasks'=>'task','lists'=>'list','reminders'=>'reminder'][$collection];$owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);
    if($list)vp3_task_controls_record_v1($pdo,$u,$p,'list',$list);
    $table=['task'=>'agent_memory_items','list'=>'agent_task_lists_v1','reminder'=>'agent_reminders_v1'][$kind];
    $sql="SELECT r.id,COALESCE(c.priority_rating,5) AS rating,c.archived_at FROM $table r LEFT JOIN agent_task_controls_v1 c ON c.record_id=r.id AND c.kind=? AND c.owner_user_id=? AND c.agent_scope_id=?";
    $args=[$kind,$owner,$agent];
    if($kind==='task'){$sql.=' WHERE r.user_id=? AND '.($agent?'r.user_agent_id=?':'r.user_agent_id IS NULL')." AND r.is_active=1 AND r.memory_type IN ('task','commitment')";$args[]=$owner;if($agent)$args[]=$agent;if($list){$sql.=' AND EXISTS(SELECT 1 FROM agent_task_list_items_v1 i WHERE i.task_id=r.id AND i.list_id=?)';$args[]=$list;}}
    elseif($kind==='list'){$sql.=' WHERE r.owner_user_id=? AND r.agent_scope_id=?';$args[]=$owner;$args[]=$agent;}
    else{$sql.=' WHERE r.owner_user_id=?';$args[]=$owner;}
    if($filter==='archived')$sql.=' AND c.archived_at IS NOT NULL';elseif($filter!=='all')$sql.=' AND c.archived_at IS NULL';
    if($cursor!==''){
        if(!preg_match('/\A(10|[1-9]):([1-9][0-9]{0,17})\z/D',$cursor,$m))throw new InvalidArgumentException('Refresh this task view.');
        $sql.=' AND (COALESCE(c.priority_rating,5)<? OR (COALESCE(c.priority_rating,5)=? AND r.id<?))';$args[]=(int)$m[1];$args[]=(int)$m[1];$args[]=(int)$m[2];
    }
    $q=$pdo->prepare($sql.' ORDER BY rating DESC,r.id DESC LIMIT 97');foreach($args as $i=>$value)$q->bindValue($i+1,$value,is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR);$q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);$items=[];$last=null;$scanned=0;
    foreach(array_slice($rows,0,96) as $row){
        if(count($items)===12)break;$scanned++;$last=$row['rating'].':'.$row['id'];
        try{$r=vp3_task_controls_record_v1($pdo,$u,$p,$kind,(int)$row['id']);}catch(RuntimeException $e){if(in_array($e->getCode(),[403,404,409],true))continue;throw $e;}
        $closed=$kind==='task'?in_array($r['status'],['completed','cancelled'],true):($kind==='reminder'&&in_array($r['status'],['finished','cancelled'],true));
        if(($filter==='active'&&$closed)||($filter==='completed'&&!$closed))continue;
        if(!vp3_task_daily_matches_v2($pdo,$r,$dayView,$zone,$now))continue;
        if($search!==''&&mb_stripos($r['title'].' '.$r['notes'],$search)===false)continue;
        unset($r['notes']);$items[]=$r;
    }
    return ['items'=>$items,'next_cursor'=>$scanned<count($rows)?$last:null];
}
function vp3_task_controls_set_state_v1(PDO $pdo,int $owner,int $agent,string $kind,int $id,array $state): void
{
    $old=vp3_task_controls_state_v1($pdo,$owner,$agent,$kind,$id);$stamp=gmdate('Y-m-d\TH:i:s\Z');
    if($old['revision']===0)$pdo->prepare('INSERT INTO agent_task_controls_v1(owner_user_id,agent_scope_id,kind,record_id,priority_rating,archived_at,revision,updated_at) VALUES(?,?,?,?,?,?,1,?)')->execute([$owner,$agent,$kind,$id,$state['priority_rating'],$state['archived_at'],$stamp]);
    else $pdo->prepare('UPDATE agent_task_controls_v1 SET priority_rating=?,archived_at=?,revision=revision+1,updated_at=? WHERE owner_user_id=? AND agent_scope_id=? AND kind=? AND record_id=?')->execute([$state['priority_rating'],$state['archived_at'],$stamp,$owner,$agent,$kind,$id]);
}
function vp3_task_controls_schedule_v1(array $input,string $title,DateTimeImmutable $now): array
{
    $zone=reminder_zone_v1($input['timezone']??'UTC');
    if(array_key_exists('days',$input)){
        $days=$input['days'];if(!is_int($days)||$days<1||$days>30)throw new InvalidArgumentException('Choose 1–30 days.');
        $start=$now->setTimezone(new DateTimeZone($zone))->modify('+'.$days.' days')->format('Y-m-d\TH:i:s');
    }else $start=$input['start_local']??'';
    return reminder_schedule_v1(['title'=>$title,'timezone'=>$zone,'start_local'=>$start,'recurrence'=>$input['recurrence']??'none','delivery'=>$input['delivery']??'both']+array_intersect_key($input,['month_days'=>true]),$now);
}
function vp3_task_controls_link_schedule_v1(PDO $pdo,array $u,array $p,array $record,array $schedule,int $cid,string $key,DateTimeImmutable $now): array
{
    $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);$kind=$record['kind'];$id=$record['id'];
    if($record['archived_at']!==null||($kind==='task'&&in_array($record['status'],['completed','cancelled'],true)))throw new RuntimeException('Restore or reopen this item before scheduling a reminder.',409);
    $old=$record['reminder']??null;$plan=['operation'=>$old?'update':'create','schedule'=>array_intersect_key($schedule,array_flip(['title','timezone','start_local','recurrence','delivery']))];
    if($cid<1&&in_array($schedule['delivery'],['chat','both'],true)){
        $q=$pdo->prepare('SELECT id FROM chat_conversations WHERE user_id=? AND '.($agent?'user_agent_id=?':'user_agent_id IS NULL').' ORDER BY id DESC LIMIT 1');$q->execute($agent?[$owner,$agent]:[$owner]);$cid=(int)$q->fetchColumn();
        if(!$cid&&function_exists('vp3_agent_chat_existing_conversation_v1')){$a=$agent?vp3_agent_chat_resolve_agent_v380($pdo,$u,$agent):null;$cid=(int)vp3_agent_chat_existing_conversation_v1($pdo,$u,$a)['id'];}
        if(!$cid)throw new RuntimeException('Open a private Chat before scheduling Chat delivery.',409);
    }
    if($old)$plan['id']=(int)$old['id'];
    $out=reminder_execute_locked_v1($pdo,$owner,'controls:'.$agent,$key,json_encode($plan,JSON_THROW_ON_ERROR),$plan,$old?[$old]:[],$cid,$now,$schedule['timezone']);
    $rid=(int)$out['tool_receipt']['record_id'];
    if($kind!=='reminder'){
        if($old)$pdo->prepare("UPDATE agent_task_reminder_links_v1 SET pause_reason='' WHERE owner_user_id=? AND agent_scope_id=? AND kind=? AND record_id=?")->execute([$owner,$agent,$kind,$id]);
        else $pdo->prepare('INSERT INTO agent_task_reminder_links_v1(owner_user_id,agent_scope_id,kind,record_id,reminder_id) VALUES(?,?,?,?,?)')->execute([$owner,$agent,$kind,$id,$rid]);
    }
    return $out;
}
/** Every manual save is explicit, structured, idempotent, and owner-locked. */
function vp3_task_controls_execute_v1(PDO $pdo,array $u,array $p,int $cid,array $input,?DateTimeImmutable $now=null): array
{
    vp3_task_controls_scope_v1($pdo,$u,$p,$cid);$now??=reminder_now_v1();$action=$input['action']??'';
    if(in_array($action,['recap_read','recap_item'],true)){
        if(!schema_metadata_table_exists($pdo,'agent_trip_checklist_visits_v1'))throw new RuntimeException('Run Database Upgrade for trip recaps.',503);
        require_once __DIR__.'/trip-checklist-recap-v1.php';
        require_once __DIR__.'/trip-list-suggestions-v1.php';
        return vp3_checklist_recap_request_v1($pdo,$u,$p,$cid,$input);
    }
    if(in_array($action,['trip_list_choice','research_interest'],true)){
        require_once __DIR__.'/trip-list-suggestions-v1.php';
        return vp3_trip_list_request_v1($pdo,$u,$p,$cid,$input);
    }
    if(in_array($action,['item_places_read','item_places_save'],true)){
        require_once __DIR__.'/task-item-places-v1.php';
        return vp3_item_places_request_v1($pdo,$u,$p,$cid,$input);
    }
    if(in_array($action,['place_list_read','place_list_preview','place_list_save','place_list_remove','place_list_items','place_list_check'],true)){
        require_once __DIR__.'/task-place-lists-v1.php';
        return vp3_place_lists_request_v1($pdo,$u,$p,$cid,$input);
    }
    if(in_array($action,['shopping_practice_read','shopping_practice_start'],true))return vp3_shopping_owner_v1($pdo,$u,$p,$cid,$input);
    if(in_array($action,['replacement_pref_read','replacement_pref_save'],true))return vp3_replacement_pref_edit_v1($pdo,$u,$p,$input);
    if(in_array($action,['shopping_recap_read','shopping_recap_decide','shopping_again_preview','shopping_again_create'],true)){
        require_once __DIR__.'/shopping-trip-recap-v1.php';
        return vp3_shopping_recap_owner_v1($pdo,$u,$p,$cid,$input,$now);
    }
    if($action==='replacement_pending')return vp3_replacement_pending_v1($pdo,$u,$p,$cid,$now);
    if(in_array($action,['replacement_read','replacement_decide'],true))return vp3_replacement_owner_v1($pdo,$u,$p,$cid,$input,$now);
    if(in_array($action,['post_read','post_execute'],true))return vp3_task_controls_post_request_v1($pdo,$u,$p,$cid,$input,$now);
    if($action==='list')return ['ok'=>true,...vp3_task_controls_inventory_v1($pdo,$u,$p,$input,$now)];
    if(in_array($action,['template_preview','template_catalog','template_save','template_state','template_instantiate','routine_catalog','routine_save','routine_state','routine_history'],true))return vp3_task_routines_execute_v3($pdo,$u,$p,$cid,$input,$now);
    if(in_array($action,['share_read','share_save'],true))return vp3_task_phone_owner_execute_v3($pdo,$u,$p,$cid,$input,$now);
    if(in_array($action,['list_followthrough_read','list_followthrough_settings','list_assign'],true))return vp3_task_ft_owner_v4($pdo,$u,$p,$cid,$input,$now);
    if(in_array($action,['history','delivery_open','delivery_test','delivery_retry','delivery_ack','followup_rule','bulk'],true))return vp3_task_daily_execute_v2($pdo,$u,$p,$cid,$input,$now);
    $kind=$input['kind']??'task';$id=vp3_task_controls_id_v1($input['id']??0,true);
    if(!in_array($kind,['task','list','reminder'],true))throw new InvalidArgumentException('Invalid item type.');
    if($action==='read')return ['ok'=>true,'record'=>vp3_task_controls_record_v1($pdo,$u,$p,$kind,$id)];
    $quick=$action==='attention_execute'||($action==='quick_response'&&isset($input['_source_message']));
    if(!$quick&&!in_array($action,['save','archive','restore','status','reschedule','remind','pause','resume','occurrence','confirm_list','cancel_list'],true))throw new InvalidArgumentException('Unknown task control.');
    $key=$input['request_id']??'';if(!is_string($key)||!preg_match('/\A[A-Za-z0-9:_-]{8,80}\z/D',$key))throw new InvalidArgumentException('A unique save request is required.');
    $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);$hash=hash('sha256',json_encode([$cid,$input],JSON_THROW_ON_ERROR));
    if($quick)$key='feed:'.hash('sha256',$key);
    $ownTransaction=!$pdo->inTransaction()&&!(function_exists('vp3_phone_transaction_active_v1')&&vp3_phone_transaction_active_v1($pdo));if($ownTransaction)$pdo->beginTransaction();
    try{
        if(!reminder_owner_lock_v1($pdo,$owner))throw new RuntimeException('Account unavailable.',403);
        vp3_task_controls_scope_v1($pdo,$u,$p,$cid);
        $q=$pdo->prepare('SELECT payload_hash,result_json FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?');$q->execute([$owner,$agent,$key]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){if(!hash_equals($prior['payload_hash'],$hash))throw new RuntimeException('This save request changed. Refresh the item.',409);$out=json_decode($prior['result_json'],true,32,JSON_THROW_ON_ERROR);if(!empty($out['record']))vp3_task_controls_record_v1($pdo,$u,$p,$out['record']['kind'],$out['record']['id']);if($ownTransaction)$pdo->commit();return $out;}
        if($quick){
            $live=$action==='attention_execute';
            if($live&&!in_array($input['choice']??'',['done','still_active','remind_in'],true))throw new InvalidArgumentException('Choose a response on this update.');
            $target=$live?vp3_task_attention_target_v1($pdo,$u,$p,$cid,$input['source_key']??null,$now)
                :vp3_task_controls_post_v1($pdo,$u,$p,$cid,(int)$input['_source_message']);
            if(empty($target['record']))throw new RuntimeException('Review the current Chat post.',409);
            $input=vp3_task_quick_change_v1($target,$input,$now)+[
                'revision'=>$live?$target['record']['revision']:$input['revision'],
                '_source_message'=>$live?0:$input['_source_message'],
            ];
            $kind=$input['kind'];$id=$input['id'];$action=$input['action'];
        }elseif(isset($input['_source_message']))vp3_task_controls_post_v1($pdo,$u,$p,$cid,(int)$input['_source_message']);
        $record=$id?vp3_task_controls_record_v1($pdo,$u,$p,$kind,$id):null;
        if($record&&(!is_string($input['revision']??null)||!hash_equals($record['revision'],$input['revision'])))throw new RuntimeException('This item changed. Reload it before saving.',409);
        if($quick&&($record['archived_at']!==null||($kind==='task'&&in_array($record['status'],['completed','cancelled'],true))
            ||($kind==='reminder'&&($record['status']!=='active'||!vp3_task_controls_reminder_current_v1($pdo,$record['reminder'])))))
            throw new RuntimeException('This item is no longer active.',409);
        if(!$record&&!in_array($action,['save','confirm_list','cancel_list'],true))throw new InvalidArgumentException('Choose a saved item.');
        if(in_array($action,['confirm_list','cancel_list'],true)){
            $pending=vp3_task_list_pending_v1($pdo,$u,$p,['conversation_id'=>$cid]);if(!$pending)throw new RuntimeException('This list question changed.',409);
            if($action==='confirm_list'){
                $plan=$pending['action'];$list=vp3_task_list_find_v1($pdo,$u,$p,$plan['list_name'])??vp3_task_list_create_v1($pdo,$u,$p,$plan['list_name']);$id=(int)$list['id'];
                if(!empty($plan['task_id'])){$task=vp3_task_list_existing_task_v1($pdo,$u,$p,(int)$plan['task_id']);vp3_task_list_attach_task_v1($pdo,$u,$p,$list,(int)$task['id'],$task['subject']);}
                elseif(($plan['title']??'')!=='')vp3_task_list_save_task_v1($pdo,$u,$p,$plan['title'],$list,$key,$cid);
                $message='Created “'.$list['name'].'”.';
            }else $message='Cancelled. No list or task was created.';
            $pdo->prepare('UPDATE agent_task_list_actions_v1 SET status=? WHERE token=? AND owner_user_id=?')->execute([$action==='confirm_list'?'consumed':'cancelled',$pending['token'],$owner]);
        }elseif($action==='save'){
            if($record&&$record['archived_at']!==null)throw new RuntimeException('Restore this item before editing it.',409);
            $title=vp3_task_list_text_v1($input['title']??'', $kind==='list'?120:180);if($title==='')throw new InvalidArgumentException('Enter a title.');
            $rating=$input['priority_rating']??5;if(!is_int($rating)||$rating<1||$rating>10)throw new InvalidArgumentException('Priority must be 1–10.');
            if($kind==='list'){
                $found=vp3_task_list_find_v1($pdo,$u,$p,$title);
                if($found&&(int)$found['id']!==$id)throw new RuntimeException('A list with that name already exists. Open it to add items.',409);
                if(!$id){$list=vp3_task_list_create_v1($pdo,$u,$p,$title);$id=(int)$list['id'];}
                else $pdo->prepare('UPDATE agent_task_lists_v1 SET name=?,name_key=? WHERE id=? AND owner_user_id=? AND agent_scope_id=?')->execute([$title,vp3_task_list_key_v1($title),$id,$owner,$agent]);
            }elseif($kind==='task'){
                $lid=vp3_task_controls_id_v1($input['list_id']??0,true);$list=null;
                if($lid){$lr=vp3_task_controls_record_v1($pdo,$u,$p,'list',$lid);if($lr['archived_at']!==null)throw new RuntimeException('Restore this list before adding items.',409);$list=['id'=>$lid];}
                if($lid&&!array_key_exists('priority_rating',$input))$rating=$lr['priority_rating'];
                if(!$id&&$list){$q=$pdo->prepare('SELECT task_id FROM agent_task_list_items_v1 WHERE list_id=? AND item_key=?');$q->execute([$lid,vp3_task_list_key_v1($title)]);if($q->fetchColumn())throw new RuntimeException('That item is already in this list.',409);}
                if(!$id)$id=vp3_task_list_save_task_v1($pdo,$u,$p,$title,$list,$key,$cid);
                $notes=reminder_text_v1($input['notes']??'',4000);$due=$input['due_at']??'';
                if(!is_string($due)||($due!==''&&(!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',$due)||!checkdate((int)substr($due,5,2),(int)substr($due,8,2),(int)substr($due,0,4)))))throw new InvalidArgumentException('Choose a valid due date.');
                $q=$pdo->prepare('SELECT metadata_json FROM agent_memory_items WHERE id=? AND user_id=?');$q->execute([$id,$owner]);$meta=json_decode((string)$q->fetchColumn(),true,32,JSON_THROW_ON_ERROR);$meta['due_at']=$due;$meta['task_title']=$title;
                $pdo->prepare('UPDATE agent_memory_items SET subject=?,memory_text=?,metadata_json=? WHERE id=? AND user_id=?')->execute([$title,$notes!==''?$notes:$title,json_encode($meta,JSON_THROW_ON_ERROR),$id,$owner]);
                // Renaming a canonical task updates every membership key atomically.
                $pdo->prepare('UPDATE agent_task_list_items_v1 SET item_key=? WHERE task_id=?')->execute([vp3_task_list_key_v1($title),$id]);
                if($record&&$list&&!in_array($lid,array_map('intval',array_column($record['lists'],'id')),true))vp3_task_list_attach_task_v1($pdo,$u,$p,$list,$id,$title);
            }else throw new InvalidArgumentException('Use the reminder schedule controls to edit a reminder.');
            vp3_task_controls_set_state_v1($pdo,$owner,$agent,$kind,$id,['priority_rating'=>$rating,'archived_at'=>null]);
            $record=vp3_task_controls_record_v1($pdo,$u,$p,$kind,$id);
            if(isset($input['schedule'])&&is_array($input['schedule']))vp3_task_controls_link_schedule_v1($pdo,$u,$p,$record,vp3_task_controls_schedule_v1($input['schedule'],$title,$now),$cid,$key,$now);
            $message='Saved “'.$title.'”.';
        }elseif(in_array($action,['archive','restore'],true)){
            $state=['priority_rating'=>$record['priority_rating'],'archived_at'=>$action==='archive'?reminder_utc_v1($now):null];vp3_task_controls_set_state_v1($pdo,$owner,$agent,$kind,$id,$state);
            if($action==='archive'){
                if($kind==='list'&&$agent===0&&table_exists('agent_place_lists_v1'))
                    $pdo->prepare('DELETE FROM agent_place_lists_v1 WHERE owner_user_id=? AND list_id=?')->execute([$owner,$id]);
                if($kind==='reminder'){$pdo->prepare("UPDATE agent_reminders_v1 SET status='paused',revision=revision+1 WHERE id=? AND owner_user_id=?")->execute([$id,$owner]);reminder_close_occurrences_v1($pdo,$owner,$id);}
                else vp3_task_controls_pause_v1($pdo,$owner,$agent,$kind,$id,'archived');
            }
            $message=$action==='archive'?'Archived “'.$record['title'].'”. Linked reminders are paused.':'Restored “'.$record['title'].'”. Resume its reminder when ready.';
        }elseif($action==='reschedule'){
            if($kind!=='task'||$record['archived_at']!==null||in_array($record['status'],['completed','cancelled'],true))
                throw new RuntimeException('Choose a current task.',409);
            $due=$input['due_at']??null;
            if(!is_string($due)||!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D',$due,$parts)
                ||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))throw new InvalidArgumentException('Choose a valid due date.');
            // Change only the due date, without resubmitting task notes, lists or reminder settings.
            $q=$pdo->prepare('SELECT metadata_json FROM agent_memory_items WHERE id=? AND user_id=?');
            $q->execute([$id,$owner]);
            $meta=json_decode((string)$q->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
            $meta['due_at']=$due;
            $pdo->prepare('UPDATE agent_memory_items SET metadata_json=? WHERE id=? AND user_id=?')
                ->execute([json_encode($meta,JSON_THROW_ON_ERROR),$id,$owner]);
            $message='Due date changed to '.$due.'.';
        }elseif($action==='acknowledge'){
            $message='Reminder still active. Its schedule is unchanged.';
        }elseif($action==='status'){
            if($kind!=='task'||$record['archived_at']!==null)throw new RuntimeException('Restore the task before updating its status.',409);
            $status=$input['status']??'';if(!in_array($status,agent_task_v123_statuses(),true))throw new InvalidArgumentException('Choose a valid task status.');
            $old=$GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']??null;vp3_agent_memory_scope_set_current_v410($owner,$agent);
            try{if(!agent_task_v123_update($u,$id,$status))throw new RuntimeException('Task status could not be verified.',409);}finally{if($old===null)unset($GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']);else $GLOBALS['VP3_AGENT_MEMORY_SCOPE_V410']=$old;}
            if(in_array($status,['completed','cancelled'],true))vp3_task_controls_pause_v1($pdo,$owner,$agent,$kind,$id,'closed');
            $message='Task marked '.str_replace('_',' ',$status).'.';
        }elseif(in_array($action,['remind','resume'],true)){
            if($quick&&($record['reminder']['status']??null)==='active'
                &&!in_array($record['reminder']['recurrence'],['none','once'],true))
                throw new RuntimeException('This task repeats. Snooze its reminder or edit the schedule in Tasks & Lists.',409);
            $schedule=$input['schedule']??null;
            if($action==='resume'){
                $r=$record['reminder'];if(!$r)throw new RuntimeException('This item has no saved reminder.',409);
                if($r['recurrence']==='none')throw new RuntimeException('Choose a new date or use Remind in to resume this one-time reminder.',409);
                $next=reminder_next_v1($r,$now);$schedule=['timezone'=>$r['timezone'],'start_local'=>(new DateTimeImmutable($next))->setTimezone(new DateTimeZone($r['timezone']))->format('Y-m-d\TH:i:s'),'recurrence'=>$r['recurrence'],'delivery'=>$r['delivery']];
            }
            if(!is_array($schedule))throw new InvalidArgumentException('Choose a reminder time.');
            $out=vp3_task_controls_link_schedule_v1($pdo,$u,$p,$record,vp3_task_controls_schedule_v1($schedule,$record['title'],$now),$cid,$key,$now);$message=$out['answer'];
        }elseif($action==='pause'){
            $r=$record['reminder'];if(!$r)throw new RuntimeException('This item has no reminder.',409);
            if($kind==='reminder'){$pdo->prepare("UPDATE agent_reminders_v1 SET status='paused',revision=revision+1 WHERE id=? AND owner_user_id=?")->execute([$id,$owner]);reminder_close_occurrences_v1($pdo,$owner,$id);}
            else vp3_task_controls_pause_v1($pdo,$owner,$agent,$kind,$id,'manual');$message='Reminder paused.';
        }else{
            $r=$record['reminder'];$op=$input['operation']??'';
            if(!$r||!in_array($op,['complete','snooze','dismiss','cancel'],true))throw new InvalidArgumentException('Choose a valid reminder response.');
            if($op==='snooze'&&isset($input['expected_revision'])){
                $q=$pdo->prepare("SELECT id,scheduled_at,wake_at FROM agent_reminder_occurrences_v1 WHERE owner_user_id=? AND reminder_id=?
                    AND status='pending'".reminder_current_alert_sql_v1('agent_reminder_occurrences_v1')." ORDER BY scheduled_at DESC,id DESC LIMIT 1".reminder_lock_v1($pdo));
                $q->execute([$owner,$r['id']]);
                $occurrence=$q->fetch(PDO::FETCH_ASSOC);
                if(!$occurrence||(int)$occurrence['id']!==$input['expected_revision']||$occurrence['wake_at']>reminder_utc_v1($now))
                    throw new RuntimeException('This reminder changed. Review the current task.',409);
            }
            $plan=['operation'=>$op,'id'=>(int)$r['id']];if($op==='snooze')$plan['minutes']=$input['minutes']??10;
            $out=reminder_execute_locked_v1($pdo,$owner,'controls:'.$agent,$key,json_encode($plan,JSON_THROW_ON_ERROR),$plan,[$r],$cid,$now,$r['timezone'],occurrenceId:$input['_occurrence']??null);$message=$out['answer'];
            // A legacy reminder can predate its Chat destination. Only an explicit snooze can attach
            // it to the verified current private conversation. A valid earlier destination always wins.
            if($quick&&$op==='snooze'&&$cid>0&&in_array($r['delivery'],['chat','both'],true)){
                $pdo->prepare('UPDATE agent_reminders_v1 SET conversation_id=? WHERE owner_user_id=? AND id=?
                    AND NOT EXISTS (SELECT 1 FROM chat_conversations WHERE user_id=? AND id=?)')
                    ->execute([$cid,$owner,$r['id'],$owner,(int)$r['conversation_id']]);
            }
        }
        $out=['ok'=>true,'message'=>$message,'record'=>$id?vp3_task_controls_record_v1($pdo,$u,$p,$kind,$id):null];
        if($quick){
            $r=$out['record'];$choice=$input['_choice'];
            $out['feedback']=['kind'=>$kind,'id'=>$id,'choice'=>$choice,'status'=>$r['status']];
            if($choice==='still_active'||($kind==='task'&&$action==='remind')){
                $after=$choice==='still_active'?$now->modify('+24 hours'):new DateTimeImmutable($r['reminder']['next_at']);
                $out['review']=['after'=>$after->getTimestamp(),'key'=>vp3_task_review_key_v1($kind,$id,$r['title'],
                    $input['_scheduled']??$r['due_at'],$kind==='task'?$r['status']:$r['reminder']['recurrence'],$kind==='task'?$r['priority_rating']:0)];
                if($choice==='still_active')$message='“'.$r['title'].'” is still active. I’ll hold this Top of Mind update for 24 hours. Scheduled reminders stay on.';
            }
            if($choice==='remind_in'){
                $zone=reminder_zone_v1($record['reminder']['timezone']??$input['schedule']['timezone']??'UTC');
                $wake=$now->modify('+'.$input['minutes'].' minutes')->setTimezone(new DateTimeZone($zone));
                $out['feedback']['wake_at']=reminder_utc_v1($wake);
                $message='I’ll remind you about “'.$r['title'].'” on '.$wake->format('D, M j \a\t g:i A T').'.';
            }
            if($choice==='complete_task'){
                $message='Marked “'.$r['title'].'” done.';
                if(!empty($r['reminder']['id']))$out['feedback']['closed_reminder_id']=(int)$r['reminder']['id'];
            }
            if($kind==='reminder'){
                $out['feedback']+=['occurrence_id'=>$input['_occurrence'],'scheduled_at'=>$input['_scheduled'],'timezone'=>$r['reminder']['timezone']];
                if($choice==='done_today'){
                    $when=reminder_date_label_v1($input['_scheduled'],$r['reminder']['timezone']);
                    $message='Marked “'.$r['title'].'” done for '.$when.'.';
                    if(!in_array($r['reminder']['recurrence'],['none','once'],true))$message.=' Future repeats remain scheduled.';
                }
            }
            $out['message']=$message;
        }
        if(isset($input['_source_message'])){
            $labels=['still_active'=>'Still active','remind_in'=>'Remind me in '.(int)($input['minutes']??0).' minutes','complete_task'=>'Complete task','done_today'=>'Done today','snooze'=>'Snooze 10 minutes','dismiss'=>'Dismiss','stop_repeating'=>'Stop repeating','confirm_list'=>'Create list','cancel_list'=>'Cancel list creation','remind_days'=>'Remind in '.(int)($input['schedule']['days']??0).' days'];
            $context=['skip_brain_archive'=>true,'task_control_reply_v1'=>['message_id'=>(int)$input['_source_message'],'choice'=>$input['_choice']]+($out['feedback']??[])];
            $q=$pdo->prepare('INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,?,?,?,?)');$json=json_encode($context,JSON_THROW_ON_ERROR);
            $out['reply_text']=$labels[$input['_choice']]??'Task response';$q->execute([$cid,$owner,'user',$out['reply_text'],$json]);$out['user_message_id']=(int)$pdo->lastInsertId();
            $q->execute([$cid,null,'assistant',$message,$json]);$out['message_id']=(int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$now->format('Y-m-d H:i:s'),$cid,$owner]);
        }
        $pdo->prepare('INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$owner,$agent,$key,$hash,json_encode($out,JSON_THROW_ON_ERROR),reminder_utc_v1($now)]);
        if($ownTransaction)$pdo->commit();return $out;
    }catch(Throwable $e){if($ownTransaction&&$pdo->inTransaction())$pdo->rollBack();if($e instanceof PDOException&&preg_match('/unique|duplicate/i',$e->getMessage()))throw new RuntimeException('That name is already in use. Reload the list.',409);throw $e;}
}
