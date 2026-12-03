<?php
declare(strict_types=1);
require_once __DIR__.'/task-reminder-followthrough-v2.php';

function vp3_task_daily_ref_v2(mixed $ref): string
{ if(!is_string($ref)||preg_match('/\A[a-f0-9]{32}\z/D',$ref)!==1)throw new InvalidArgumentException('Choose a saved delivery.');return $ref; }
function vp3_task_daily_event_record_v2(PDO $pdo,array $u,array $p,string $ref): array
{
    $e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE event_ref=? AND owner_user_id=? AND agent_scope_id=?',[$ref,(int)$u['id'],vp3_task_list_agent_v1($p)]);
    if(!$e)throw new RuntimeException('Delivery unavailable in this Agent.',404);
    vp3_task_controls_record_v1($pdo,$u,$p,'reminder',(int)$e['reminder_id']);return $e;
}
function vp3_task_daily_public_event_v2(PDO $pdo,array $e): array
{
    $o=(int)$e['occurrence_id']?vp3_task_daily_row_v2($pdo,'SELECT status,wake_at FROM agent_reminder_occurrences_v1 WHERE id=? AND owner_user_id=?',[(int)$e['occurrence_id'],(int)$e['owner_user_id']]):null;
    $stage=(int)$e['opened_epoch']?'opened':((int)$e['displayed_epoch']?'device_reported_display':((int)$e['push_accepted_epoch']?'push_accepted':$e['transport_state']));
    if((int)$e['acknowledged_epoch'])$stage='acknowledged';
    elseif($o&&in_array($o['status'],['done','dismissed'],true))$stage=$o['status']==='done'?'completed':'dismissed';
    elseif(!vp3_task_daily_event_current_v2($pdo,$e,false))$stage='source_changed';
    return ['event_ref'=>$e['event_ref'],'kind'=>$e['kind'],'sequence'=>(int)$e['sequence_number'],'created_epoch'=>(int)$e['created_epoch'],'stage'=>$stage,
        'chat_saved'=>$e['message_id']!==null,'notification_saved'=>$e['notification_id']!==null,'push_accepted_epoch'=>(int)$e['push_accepted_epoch'],'displayed_epoch'=>(int)$e['displayed_epoch'],'opened_epoch'=>(int)$e['opened_epoch'],'acknowledged_epoch'=>(int)$e['acknowledged_epoch'],'retry_count'=>(int)$e['retry_count']];
}
function vp3_task_daily_history_v2(PDO $pdo,array $u,array $p,array $record,array $input): array
{
    $r=$record['reminder']??null;if(!$r)throw new RuntimeException('Set a reminder before opening its delivery history.',409);
    $rid=(int)$r['id'];$owner=(int)$u['id'];$cursor=$input['cursor']??'';
    if(!is_string($cursor)||($cursor!==''&&!preg_match('/\A(?:[a-f0-9]{32}|legacy:(?:0|[1-9][0-9]{0,17}))\z/D',$cursor)))throw new InvalidArgumentException('Refresh delivery history.');
    $events=[];$next=null;
    if(!str_starts_with($cursor,'legacy:')){
        $args=[$owner,vp3_task_list_agent_v1($p),$rid];$sql='SELECT * FROM agent_reminder_delivery_events_v2 WHERE owner_user_id=? AND agent_scope_id=? AND reminder_id=?';
        if($cursor!==''){$previous=vp3_task_daily_event_record_v2($pdo,$u,$p,$cursor);if((int)$previous['reminder_id']!==$rid)throw new InvalidArgumentException('Refresh delivery history.');$sql.=' AND (created_epoch<? OR (created_epoch=? AND event_ref<?))';array_push($args,(int)$previous['created_epoch'],(int)$previous['created_epoch'],$cursor);}
        $q=$pdo->prepare($sql.' ORDER BY created_epoch DESC,event_ref DESC LIMIT 13');$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach(array_slice($rows,0,12) as $e)$events[]=vp3_task_daily_public_event_v2($pdo,$e);
        $next=count($rows)>12?$rows[11]['event_ref']:'legacy:0';
    }else{
        $last=(int)substr($cursor,7);$q=$pdo->prepare('SELECT * FROM agent_reminder_occurrences_v1 o WHERE owner_user_id=? AND reminder_id=?'.($last?' AND id<?':'').' AND NOT EXISTS(SELECT 1 FROM agent_reminder_delivery_events_v2 e WHERE e.owner_user_id=o.owner_user_id AND e.occurrence_id=o.id) ORDER BY id DESC LIMIT 13');$q->execute($last?[$owner,$rid,$last]:[$owner,$rid]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach(array_slice($rows,0,12) as $o)$events[]=['event_ref'=>null,'kind'=>'legacy','sequence'=>0,'created_epoch'=>(new DateTimeImmutable($o['wake_at']))->getTimestamp(),'stage'=>$o['status']==='done'?'completed':($o['status']==='dismissed'?'dismissed':($o['notified_at']!==null?'saved':'pending')),'chat_saved'=>$o['message_id']!==null,'notification_saved'=>$o['notification_id']!==null,'push_accepted_epoch'=>0,'displayed_epoch'=>0,'opened_epoch'=>0,'acknowledged_epoch'=>0,'retry_count'=>0];
        $next=count($rows)>12?'legacy:'.$rows[11]['id']:null;
    }
    $health=vp3_task_daily_row_v2($pdo,'SELECT observed_epoch,succeeded FROM agent_reminder_worker_health_v2 WHERE worker_key=?',['reminders']);
    return ['ok'=>true,'record'=>$record,'events'=>$events,'next_cursor'=>$next,'followup_rule'=>vp3_task_daily_rule_v2($pdo,$owner,$rid),'worker'=>$health?['observed_epoch'=>(int)$health['observed_epoch'],'succeeded'=>(bool)$health['succeeded']]:null];
}
function vp3_task_daily_bulk_v2(PDO $pdo,array $u,array $p,int $cid,array $input,DateTimeImmutable $now): array
{
    $items=$input['items']??null;$op=$input['operation']??'';
    if(!is_array($items)||!array_is_list($items)||count($items)<1||count($items)>20||!in_array($op,['complete','archive','remind','priority','add','move'],true))throw new InvalidArgumentException('Select 1–20 items and a valid bulk action.');
    $records=[];$seen=[];
    foreach($items as $selected){
        if(!is_array($selected)||array_diff(array_keys($selected),['kind','id','revision'])||!in_array($selected['kind']??'', ['task','list'],true))throw new InvalidArgumentException('Select saved tasks or lists.');
        $id=vp3_task_controls_id_v1($selected['id']??null);$r=vp3_task_controls_record_v1($pdo,$u,$p,$selected['kind'],$id);$identity=$r['kind'].':'.$id;
        if(isset($seen[$identity])||!is_string($selected['revision']??null)||!hash_equals($r['revision'],$selected['revision']))throw new RuntimeException('The selection changed. Refresh and select the items again.',409);
        if($op!=='archive'&&$r['archived_at']!==null)throw new RuntimeException('Restore selected items before changing them.',409);
        if(in_array($op,['complete','add','move'],true)&&$r['kind']!=='task')throw new InvalidArgumentException('This action needs tasks.');
        $seen[$identity]=true;$records[]=$r;
    }
    $destination=null;$source=null;
    if(in_array($op,['add','move'],true)){
        $destination=vp3_task_controls_record_v1($pdo,$u,$p,'list',vp3_task_controls_id_v1($input['destination_list_id']??null));
        if($destination['archived_at']!==null||!is_string($input['destination_revision']??null)||!hash_equals($destination['revision'],$input['destination_revision']))throw new RuntimeException('The destination list changed. Refresh the selection.',409);
        if($op==='move'){
            $source=vp3_task_controls_record_v1($pdo,$u,$p,'list',vp3_task_controls_id_v1($input['source_list_id']??null));
            if($source['id']===$destination['id']||$source['archived_at']!==null||!is_string($input['source_revision']??null)||!hash_equals($source['revision'],$input['source_revision']))throw new RuntimeException('The source list changed. Refresh the selection.',409);
            foreach($records as $r)if(!in_array($source['id'],array_map('intval',array_column($r['lists'],'id')),true))throw new RuntimeException('An item is no longer in the source list.',409);
        }
    }
    if($op==='priority'&&(!is_int($input['priority_rating']??null)||$input['priority_rating']<1||$input['priority_rating']>10))throw new InvalidArgumentException('Priority must be 1–10.');
    if($op==='remind')vp3_task_controls_schedule_v1(['days'=>$input['days']??null,'timezone'=>$input['timezone']??'UTC'],'Bulk reminder',$now);
    foreach($records as $i=>$r){
        if(in_array($op,['add','move'],true)){
            if(!in_array($destination['id'],array_map('intval',array_column($r['lists'],'id')),true))vp3_task_list_attach_task_v1($pdo,$u,$p,['id'=>$destination['id']],$r['id'],$r['title']);
            if($source)$pdo->prepare('DELETE FROM agent_task_list_items_v1 WHERE list_id=? AND task_id=?')->execute([$source['id'],$r['id']]);
        }elseif($op==='priority')vp3_task_controls_set_state_v1($pdo,(int)$u['id'],vp3_task_list_agent_v1($p),$r['kind'],$r['id'],['priority_rating'=>$input['priority_rating'],'archived_at'=>$r['archived_at']]);
        else{
            $action=match($op){'complete'=>['action'=>'status','status'=>'completed'],'archive'=>['action'=>'archive'],'remind'=>['action'=>'remind','schedule'=>['days'=>$input['days'],'timezone'=>$input['timezone']??'UTC']]};
            vp3_task_controls_execute_v1($pdo,$u,$p,$cid,$action+['kind'=>$r['kind'],'id'=>$r['id'],'revision'=>$r['revision'],'request_id'=>'bulk:'.substr(hash('sha256',$input['request_id']),0,40).':'.$i],$now);
        }
    }
    $verb=['complete'=>'Completed','archive'=>'Archived','remind'=>'Set reminders for','priority'=>'Updated priority for','add'=>'Added','move'=>'Moved'][$op];
    return ['ok'=>true,'message'=>$verb.' '.count($records).' selected items.','count'=>count($records)];
}
function vp3_task_daily_execute_v2(PDO $pdo,array $u,array $p,int $cid,array $input,DateTimeImmutable $now): array
{
    if(!vp3_task_daily_ready_v2())throw new RuntimeException('Run upgrade.php to enable daily task controls.',503);
    $action=$input['action'];
    if($action==='delivery_open'){
        $e=vp3_task_daily_event_record_v2($pdo,$u,$p,vp3_task_daily_ref_v2($input['event_ref']??null));
        return ['ok'=>true,'record'=>vp3_task_controls_record_v1($pdo,$u,$p,'reminder',(int)$e['reminder_id'])];
    }
    if($action==='history')return vp3_task_daily_history_v2($pdo,$u,$p,vp3_task_controls_record_v1($pdo,$u,$p,$input['kind']??'task',vp3_task_controls_id_v1($input['id']??null)),$input);
    $key=$input['request_id']??'';if(!is_string($key)||preg_match('/\A[A-Za-z0-9:_-]{8,80}\z/D',$key)!==1)throw new InvalidArgumentException('A unique save request is required.');
    $owner=(int)$u['id'];$agent=vp3_task_list_agent_v1($p);$hash=hash('sha256',json_encode([$cid,$input],JSON_THROW_ON_ERROR));$pdo->beginTransaction();
    try{
        if(!reminder_owner_lock_v1($pdo,$owner))throw new RuntimeException('Account unavailable.',403);vp3_task_controls_scope_v1($pdo,$u,$p,$cid);
        $prior=vp3_task_daily_row_v2($pdo,'SELECT payload_hash,result_json FROM agent_task_control_requests_v1 WHERE owner_user_id=? AND agent_scope_id=? AND request_key=?',[$owner,$agent,$key]);
        if($prior){
            if(!hash_equals($prior['payload_hash'],$hash))throw new RuntimeException('This save request changed. Refresh the selection.',409);$out=json_decode($prior['result_json'],true,32,JSON_THROW_ON_ERROR);
            if($action==='bulk')foreach($input['items'] as $selected)vp3_task_controls_record_v1($pdo,$u,$p,$selected['kind'],$selected['id']);
            elseif(!empty($out['record']))vp3_task_controls_record_v1($pdo,$u,$p,$out['record']['kind'],$out['record']['id']);
            $pdo->commit();return $out;
        }
        if($action==='bulk')$out=vp3_task_daily_bulk_v2($pdo,$u,$p,$cid,$input,$now);
        else{
            $record=vp3_task_controls_record_v1($pdo,$u,$p,$input['kind']??'task',vp3_task_controls_id_v1($input['id']??null));
            if(!is_string($input['revision']??null)||!hash_equals($record['revision'],$input['revision']))throw new RuntimeException('This item changed. Reload it before saving.',409);
            $r=$record['reminder']??null;$disabling=$action==='followup_rule'&&($input['followup_rule']['enabled']??null)===false;
            if(!$r||($disabling?vp3_task_daily_agent_v2($pdo,$r)!==$agent:!vp3_task_daily_source_v2($pdo,$r,$agent)))throw new RuntimeException('This reminder is paused, closed or unavailable.',409);
            if($action==='followup_rule'){
                $rule=$input['followup_rule']??null;
                if(!is_array($rule)||array_diff(array_keys($rule),['enabled','delay_minutes','max_attempts','quiet_start','quiet_end'])||!is_bool($rule['enabled']??null)||!is_int($rule['delay_minutes']??null)||$rule['delay_minutes']<15||$rule['delay_minutes']>10080||!is_int($rule['max_attempts']??null)||$rule['max_attempts']<1||$rule['max_attempts']>5)throw new InvalidArgumentException('Choose a delay of 15–10080 minutes and 1–5 follow-ups.');
                foreach(['quiet_start','quiet_end'] as $f)if(!is_string($rule[$f]??null)||preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D',$rule[$f])!==1)throw new InvalidArgumentException('Choose valid quiet-hour times.');
                $old=vp3_task_daily_rule_v2($pdo,$owner,(int)$r['id']);$values=[(int)$rule['enabled'],$rule['delay_minutes'],$rule['max_attempts'],$rule['quiet_start'],$rule['quiet_end']];
                if((int)$old['revision'])$pdo->prepare('UPDATE agent_reminder_followup_rules_v2 SET enabled=?,delay_minutes=?,max_attempts=?,quiet_start=?,quiet_end=?,revision=revision+1 WHERE reminder_id=? AND owner_user_id=?')->execute([...$values,(int)$r['id'],$owner]);
                else $pdo->prepare('INSERT INTO agent_reminder_followup_rules_v2(enabled,delay_minutes,max_attempts,quiet_start,quiet_end,reminder_id,owner_user_id) VALUES(?,?,?,?,?,?,?)')->execute([...$values,(int)$r['id'],$owner]);
                $o=vp3_task_daily_row_v2($pdo,"SELECT * FROM agent_reminder_occurrences_v1 WHERE reminder_id=? AND owner_user_id=? AND status='pending' AND notified_at IS NOT NULL ORDER BY scheduled_at DESC,id DESC LIMIT 1",[(int)$r['id'],$owner]);if($o)vp3_task_daily_seed_v2($pdo,$r,$o,$now);
                $message=$rule['enabled']?'Follow-ups enabled.':'Follow-ups disabled.';
            }elseif($action==='delivery_test'){
                $q=$pdo->prepare("SELECT COUNT(*) FROM agent_reminder_delivery_events_v2 WHERE owner_user_id=? AND kind='test' AND created_epoch>?");$q->execute([$owner,$now->getTimestamp()-600]);if((int)$q->fetchColumn()>=5)throw new RuntimeException('Wait before sending another test reminder.',429);
                $e=vp3_task_daily_emit_v2($pdo,$r,null,'test',0,$now,$key);$message='Test saved to the selected reminder channels. Device delivery is shown only when reported.';
            }elseif(in_array($action,['delivery_ack','delivery_retry'],true)){
                $e=vp3_task_daily_event_record_v2($pdo,$u,$p,vp3_task_daily_ref_v2($input['event_ref']??null));
                if((int)$e['reminder_id']!==(int)$r['id']||!vp3_task_daily_event_current_v2($pdo,$e,$action==='delivery_retry'))throw new RuntimeException('This reminder delivery changed. Refresh its history.',409);
                if($action==='delivery_ack'){
                    $pdo->prepare('UPDATE agent_reminder_delivery_events_v2 SET acknowledged_epoch=? WHERE owner_user_id=? AND event_ref=?')->execute([$now->getTimestamp(),$owner,$e['event_ref']]);$message='Acknowledged. Follow-ups for this occurrence have stopped; the task is unchanged.';
                }else{
                    if((int)$e['retry_count']>=3||(int)$e['push_accepted_epoch']||(int)$e['displayed_epoch']||(int)$e['opened_epoch'])throw new RuntimeException('This delivery cannot be safely retried. Use a separate test reminder.',409);
                    if(table_exists('vp3_phone_push_outbox_v1')){
                        $q=$pdo->prepare("SELECT COUNT(*) FROM vp3_phone_push_outbox_v1 WHERE owner_user_id=? AND source_type='task_reminder' AND source_id=? AND (state IN ('queued','retry','claimed','sending','accepted','uncertain') OR provider_accepted_epoch>0 OR client_observed_epoch>0 OR opened_epoch>0)");$q->execute([$owner,$e['event_ref']]);if($q->fetchColumn())throw new RuntimeException('A send is pending or its result is uncertain. A retry could duplicate it.',409);
                    }
                    $pdo->prepare('UPDATE agent_reminder_delivery_events_v2 SET dispatch_revision=dispatch_revision+1,retry_count=retry_count+1 WHERE event_ref=?')->execute([$e['event_ref']]);$e['dispatch_revision']=(int)$e['dispatch_revision']+1;vp3_task_daily_push_v2($pdo,$e,$now->getTimestamp());$message='Retry checked. Existing Chat and notification records were preserved; device setup and worker receipts appear in history.';
                }
            }else throw new InvalidArgumentException('Unknown daily task control.');
            $out=['ok'=>true,'message'=>$message,'record'=>vp3_task_controls_record_v1($pdo,$u,$p,$record['kind'],$record['id'])];
        }
        $pdo->prepare('INSERT INTO agent_task_control_requests_v1(owner_user_id,agent_scope_id,request_key,payload_hash,result_json,created_at) VALUES(?,?,?,?,?,?)')->execute([$owner,$agent,$key,$hash,json_encode($out,JSON_THROW_ON_ERROR),reminder_utc_v1($now)]);$pdo->commit();return $out;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($e instanceof PDOException&&preg_match('/unique|duplicate/i',$e->getMessage()))throw new RuntimeException('A selected list item already exists. Refresh the selection.',409);throw $e;}
}
