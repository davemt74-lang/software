<?php
declare(strict_types=1);

// Timers live on the owning exchange. Deletion, retention and removal
// of a pairing cannot leave a second copy of progress or a detached timer.
require_once __DIR__.'/phone-dispatch-v1.php';
const VP3_WORK_WAKE_V1=2000000000;
const VP3_WORK_COLUMNS_V1=[
    'work_watch'=>'BIGINT NOT NULL DEFAULT -1',
    'work_round'=>"CHAR(32) NOT NULL DEFAULT ''",'work_link'=>'BIGINT NOT NULL DEFAULT 0',
    'work_id'=>'BIGINT NOT NULL DEFAULT 0','work_agent'=>'BIGINT NOT NULL DEFAULT 0',
    'work_chat'=>'BIGINT NOT NULL DEFAULT 0','work_revision'=>'INT NOT NULL DEFAULT 0',
    'work_due'=>'BIGINT NOT NULL DEFAULT 0','work_next'=>'BIGINT NOT NULL DEFAULT 0',
    'work_stage'=>"VARCHAR(20) NOT NULL DEFAULT ''",'work_question'=>'SMALLINT NOT NULL DEFAULT 0',
    'work_log'=>'MEDIUMTEXT NULL','work_rating'=>'VARCHAR(100) NULL','work_evidence'=>'CHAR(32) NULL'
];

function vp3_work_log_v1(array $r):array
{
    return json_decode($r['work_log']??'[]',true,8,JSON_THROW_ON_ERROR);
}

function vp3_work_live_v1(array $r,int $now):bool
{
    return in_array($r['state'],['pending','accepted'],true)&&(int)$r['expires_epoch']>$now;
}

// A proposal belongs to this exchange and disappears with its permission or retention.
function vp3_work_extension_v1(array $r,int $now):?array
{
    if(!vp3_work_live_v1($r,$now)||$r['state']!=='accepted')return null;
    foreach(array_reverse(vp3_work_log_v1($r)) as $event){
        if(in_array($event['type'],['extended','refused','reschedule'],true))return null;
        if($event['type']==='extension')return ($event['until']??0)>max($now,(int)$r['work_due'])?$event:null;
    }
    return null;
}

function vp3_work_advice_v1(array $r,int $now):string
{
    if($r['work_question'])return 'Answer the phone holder’s question before requesting another update.';
    if($r['work_stage']==='review')return 'Check the submitted work and any photos, then approve or request changes.';
    if($r['work_stage']==='approved')return 'Approved and closed.';
    if($r['work_stage']==='changes')return 'Additional work requested. See the next request.';
    if(!$r['work_id'])return '';
    if($r['work_stage']==='offered')return $r['work_due']<=$now?'Unclaimed and overdue. Choose another phone.':'The first phone to claim this task will take it.';
    if($r['work_stage']==='blocked')return 'Ask what would unblock the work or adjust the deadline.';
    if($r['work_due']<=$now)return 'Overdue. Check what remains and agree on a new deadline.';
    if($r['state']==='pending')return 'Awaiting acceptance. Check in if the phone holder cannot take it.';
    if($r['work_due']-$now<=86400)return 'Due within a day. Confirm the expected finish time.';
    return 'On track. Wait for the next scheduled update.';
}

function vp3_work_view_v1(array $r,array $p,int $now):?array
{
    if(!isset($r['work_revision'])||$r['profile_id']!==$p['profile_id']||(int)$r['profile_revision']!==(int)$p['revision']
        ||!empty($r['work_evidence'])||!in_array($r['kind'],['question','availability','task','photo_request','file_request'],true)
        ||(!vp3_work_live_v1($r,$now)&&($r['state']!=='completed'||!$r['work_revision'])))return null;
    return ['revision'=>(int)$r['work_revision'],'task'=>(int)$r['work_id'],'stage'=>$r['work_stage'],
        'question'=>(bool)$r['work_question'],'events'=>vp3_work_log_v1($r),'due'=>(int)$r['work_due'],
        'extension'=>vp3_work_extension_v1($r,$now),'limit'=>(int)$r['created_epoch']+28*86400,
        'next'=>(int)$r['work_next'],'advice'=>vp3_work_advice_v1($r,$now)];
}

function vp3_work_row_v1(PDO $pdo,array $scope):array
{
    $row=vp3_phone_sql_v1($pdo,'SELECT * FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?'.vp3_phone_lock_v1($pdo),$scope)->fetch(PDO::FETCH_ASSOC);
    vp3_phone_information_need_v1((bool)$row,404);
    return $row;
}

// A work update never changes the request version used by draft recovery,
// acceptance receipts and chunk retries. Serialize changes separately.
function vp3_work_write_v1(PDO $pdo,array $r,array $changes,string $event,int $now,string $text='',?int $until=null):array
{
    if(isset($r['work_watch'])){
        if(in_array($changes['work_stage']??'',['review','approved','changes','declined','canceled'],true)||$event==='stalled')
            $changes['work_watch']=0;
        elseif(in_array($event,['assigned','offered','started','claimed','in_progress','ask','answer','snooze','reschedule','extended','blocked','photo','file'],true))
            $changes['work_watch']=($changes['work_due']??$r['work_due'])>$now+86400?$now+86400:0;
    }
    if($event!==''){
        $log=vp3_work_log_v1($r);
        $log[]=['revision'=>1+(int)$r['work_revision'],'type'=>$event,'at'=>$now,'note'=>$text]+($until===null?[]:['until'=>$until]);
        $changes['work_log']=json_encode(array_slice($log,-100),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }
    $changes['work_revision']=1+(int)$r['work_revision'];
    $set=[];
    foreach($changes as $key=>$_){
        if(!isset(VP3_WORK_COLUMNS_V1[$key])&&!in_array($key,['expires_epoch','response_review'],true))throw new LogicException('Invalid work column.');
        $set[]=$key.'=?';
    }
    $q=vp3_phone_sql_v1($pdo,'UPDATE vp3_phone_information_v1 SET '.implode(',',$set).' WHERE owner_user_id=? AND device_id=? AND exchange_id=? AND work_revision=?',
        [...array_values($changes),...vp3_phone_file_scope_v1($r),(int)$r['work_revision']]);
    vp3_phone_information_need_v1($q->rowCount()===1,409);
    return $changes+$r;
}

function vp3_work_schedule_v1(array $input,int $now,int $created):array
{
    $due=$input['due']??null;$next=$input['next']??0;
    vp3_phone_information_need_v1(is_int($due)&&$due>$now&&$due<=$created+28*86400
        &&is_int($next)&&($next===0||($next>$now&&$next<$due)));
    return ['work_due'=>$due,'work_next'=>$next?:$due,'expires_epoch'=>$created+VP3_PHONE_INFO_RETENTION_V1];
}

// Use the same private Tasks & Lists authorization, idempotency, agent scope
// and status transitions as a manual save. A phone cannot invoke this method.
function vp3_work_task_v1(PDO $pdo,array $r,array $input,string $action):int
{
    require_once __DIR__.'/agent-task-controls-v1.php';
    if(!function_exists('knowledge_retrieval_v162_owner_session'))require_once __DIR__.'/knowledge-retrieval-v162.php';
    $uid=(int)$r['owner_user_id'];$aid=(int)$r['work_agent'];$cid=(int)$r['work_chat'];
    $scope=vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,true,true);
    $u=$scope['user'];
    $principal=function_exists('user_agent_principal_v236')?user_agent_principal_v236($u,$scope['agent']):
        ['kind'=>$aid?'user_agent':'system','owner_user_id'=>$aid?$uid:0,'agent_id'=>$aid,'viewer_user_id'=>$uid];
    $data=['kind'=>'task','action'=>$action,'request_id'=>'phone:'.$r['exchange_id'].':'.$r['work_revision'].':'.$action];
    if($action==='save'){
        $title=vp3_phone_information_text_v1($input['title']??'');
        vp3_phone_information_need_v1(mb_strlen($title)<=180&&!preg_match('/\R/u',$title));
        $data+=['title'=>$title,'notes'=>'Initially assigned to '.$r['device_name'].' · Phone request #'.substr($r['exchange_id'],0,8)];
    }else{
        vp3_task_controls_scope_v1($pdo,$u,$principal,$cid);
        $record=vp3_task_controls_record_v1($pdo,$u,$principal,'task',(int)$r['work_id']);
        if($action==='status'&&$record['status']==='completed'&&$record['archived_at']===null)return (int)$record['id'];
        vp3_phone_information_need_v1(!in_array($record['status'],['cancelled','completed'],true)&&$record['archived_at']===null,409);
        $data+=['id'=>$record['id'],'revision'=>$record['revision']];
    }
    if($action==='status')$data['status']='completed';
    else{
        $tz=$input['timezone']??'UTC';
        vp3_phone_information_need_v1(is_string($tz)&&in_array($tz,DateTimeZone::listIdentifiers(),true));
        $data['due_at']=(new DateTimeImmutable('@'.$r['work_due']))->setTimezone(new DateTimeZone($tz))->format('Y-m-d');
    }
    $out=vp3_task_controls_execute_v1($pdo,$u,$principal,$cid,$data);
    $record=$out['record']??[];
    vp3_phone_information_need_v1(!empty($record['id'])&&($action!=='status'||$record['status']==='completed'),409);
    return (int)$record['id'];
}

function vp3_work_assign_v1(PDO $pdo,array $d,array $p,string $id,array $input,int $now,?array $previous=null):void
{
    $uid=(int)$d['owner_user_id'];
    $row=vp3_work_row_v1($pdo,[$uid,$d['id'],$id]);
    $feed=vp3_main_feed_v1($pdo,$uid);
    vp3_phone_information_need_v1($feed&&$feed['conversation_id']===(int)$input['conversation_id']&&$feed['agent_id']===(int)$input['agent_id'],403);
    $set=vp3_work_schedule_v1($input,$now,$now)+['work_stage'=>'assigned','work_agent'=>$feed['agent_id'],'work_chat'=>$feed['conversation_id']];
    if($previous){
        vp3_phone_information_need_v1((int)$previous['work_chat']===$feed['conversation_id']&&$previous['work_stage']==='review',409);
        $set['work_id']=vp3_work_task_v1($pdo,['work_due'=>$set['work_due']]+$previous,$input,'reschedule');
        vp3_work_write_v1($pdo,$previous,['work_stage'=>'changes','work_next'=>0],'changes',$now);
        $set['work_round']=bin2hex(random_bytes(16));
        vp3_dispatch_bind_v1($pdo,$previous,$set['work_round'],$now,false);
    }else{
        $set['work_id']=vp3_work_task_v1($pdo,$set+['device_name'=>$d['device_name']]+$row,$input,'save');
        $set['work_round']=bin2hex(random_bytes(16));
        vp3_dispatch_bind_v1($pdo,$set+$row,$set['work_round'],$now,true);
    }
    vp3_work_write_v1($pdo,$row,$set,'assigned',$now);
}

// Only owner-reviewed choices contribute. One vote per task, scoped to the
// current phone, permission generation and private feed. Never infer permission.
function vp3_work_learning_v1(PDO $pdo,array $source,int $cid,int $now):array
{
    $rows=vp3_phone_sql_v1($pdo,'SELECT work_id,work_rating FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=?
        AND profile_id=? AND profile_revision=? AND work_chat=? AND work_rating IS NOT NULL AND created_epoch>? ORDER BY created_epoch DESC LIMIT 20',
        [$source['owner_user_id'],$source['device_id'],$source['profile_id'],$source['profile_revision'],$cid,$now-VP3_PHONE_INFO_RETENTION_V1])->fetchAll(PDO::FETCH_ASSOC);
    $votes=[];$out=[];
    foreach($rows as $row)$votes[$row['work_id']]??=json_decode($row['work_rating'],true);
    foreach(['timing','detail','intervene'] as $key){
        $values=array_column($votes,$key);
        if(count($values)>=2&&$values[0]===$values[1])$out[$key]=$values[0];
    }
    return $out;
}

function vp3_work_rate_v1(PDO $pdo,array $r,array $input,int $now):void
{
    vp3_phone_information_need_v1($r['work_stage']==='approved'&&(int)$r['work_chat']===(int)$input['conversation_id'],403);
    $rating=null;
    if(empty($input['forget'])){
        $rating=[];
        foreach(['timing'=>['early','late'],'detail'=>['brief','detailed'],'intervene'=>['check','blocked']] as $k=>$options){
            vp3_phone_information_need_v1(in_array($input[$k]??null,$options,true));
            $rating[$k]=$input[$k];
        }
        if(isset($input['recommend'])&&$input['recommend']!==''){
            vp3_phone_information_need_v1(in_array($input['recommend'],['yes','no'],true));
            $rating['recommend']=$input['recommend'];
        }
        $rating=json_encode($rating,JSON_THROW_ON_ERROR);
    }
    vp3_work_write_v1($pdo,$r,['work_rating'=>$rating],'',$now);
}

function vp3_work_notify_v1(PDO $pdo,array $d,array $r,int $now):void
{
    vp3_phone_push_event_enqueue_v1($pdo,$d,['type'=>'agent_request','id'=>$r['exchange_id'],
        'revision'=>(int)$r['profile_revision'],'wake_revision'=>VP3_WORK_WAKE_V1+(int)$r['work_revision'],
        'expires_epoch'=>min($now+VP3_PHONE_INFO_TTL_V1,(int)$r['expires_epoch'])],$now);
}

function vp3_work_change_v1(PDO $pdo,array $d,array $p,array $r,array $input,int $now,bool $holder,bool $mainFeed=false):?string
{
    $action=$input['work_action']??'';
    $valid=$holder?['ask','started','in_progress','blocked','snooze','photo','file','extension']:['answer','reschedule','approve','extended','refused'];
    vp3_phone_information_need_v1(in_array($action,$valid,true),403);
    vp3_phone_information_need_v1(vp3_dispatch_current_v1($pdo,$r),409);
    if(($r['work_stage']??'')==='offered')vp3_phone_information_need_v1(in_array($action,['ask','answer'],true),409);
    $view=vp3_work_view_v1($r,$p,$now);
    vp3_phone_information_need_v1($view&&$view['revision']===($input['work_revision']??null)&&($input['version']??null)===(int)$r['version']
        &&$r['created_epoch']>$now-VP3_PHONE_INFO_RETENTION_V1,409);
    if(schema_metadata_table_exists($pdo,'phone_call_shares_v1'))
        vp3_phone_information_need_v1(!vp3_phone_sql_v1($pdo,'SELECT 1 FROM phone_call_shares_v1 WHERE owner_user_id=? AND device_id=? AND exchange_id=?',vp3_phone_file_scope_v1($r))->fetchColumn(),403);
    require_once __DIR__.'/phone-information-chat-v1.php';
    vp3_phone_information_need_v1(vp3_phone_information_test_origin_v1($pdo,(int)$d['owner_user_id'],$r['exchange_id'])===null,403);
    $note='';$changes=[];
    if($action==='approve'){
        vp3_phone_information_need_v1($view['task']&&$r['state']==='completed'&&$view['stage']==='review',409);
        $step=vp3_project_step_v1($pdo,$r);
        if($step){
            vp3_phone_information_need_v1($mainFeed&&($input['confirmed']??null)===true,403);
            $check=vp3_project_check_v1($pdo,$r,$p,$now,$step['requirement'],true);
            vp3_phone_information_need_v1($check['valid'],409);
        }
        vp3_work_task_v1($pdo,$r,$input,'status');
        $changes=['work_stage'=>'approved','work_next'=>0,'response_review'=>2];
        $action='approved';
    }else{
        vp3_phone_information_need_v1(vp3_work_live_v1($r,$now),409);
        if(in_array($action,['ask','answer'],true)){
            vp3_phone_information_need_v1($view['question']===($action==='answer'),409);
            $note=vp3_phone_information_text_v1($input['note']??null);
            $changes=['work_question'=>$holder?1:0];
        }else{
            vp3_phone_information_need_v1($view['task']>0,409);
            if(in_array($action,['extension','extended','refused'],true)){
                vp3_phone_information_need_v1($r['state']==='accepted'&&vp3_work_task_open_v1($pdo,$r),409);
                $pending=vp3_work_extension_v1($r,$now);
                if($holder){
                    vp3_phone_information_need_v1(!$pending,409);
                    $until=vp3_work_schedule_v1(['due'=>$input['due']??null],$now,(int)$r['created_epoch'])['work_due'];
                    vp3_phone_information_need_v1($until>$view['due']);
                    if(($input['note']??'')!=='')$note=vp3_phone_information_text_v1($input['note']);
                }else{
                    vp3_phone_information_need_v1($mainFeed&&($input['confirmed']??null)===true,403);
                    vp3_phone_information_need_v1($pending&&$pending['revision']===($input['proposal']??null),409);
                    $until=$pending['until'];
                    if($action==='extended'){
                        // Keep any earlier explicit check-in. Never trust a client-supplied deadline.
                        $next=$view['next']>$now&&$view['next']<$view['due']?$view['next']:0;
                        $changes=vp3_work_schedule_v1(['due'=>$until,'next'=>$next],$now,(int)$r['created_epoch']);
                        vp3_work_task_v1($pdo,$changes+$r,$input,'reschedule');
                    }
                }
            }elseif($action==='reschedule'){
                $changes=vp3_work_schedule_v1($input,$now,(int)$r['created_epoch']);
                vp3_work_task_v1($pdo,$changes+$r,$input,'reschedule');
            }elseif($action==='snooze'){
                $until=$input['next']??null;
                vp3_phone_information_need_v1(is_int($until)&&$until>$now&&$until<=$view['due']);
                $changes=['work_next'=>$until];
            }else{
                vp3_phone_information_need_v1($r['state']==='accepted',409);
                if(in_array($action,['photo','file'],true))return vp3_work_photo_v1($pdo,$d,$p,$r,$now,$action);
                vp3_phone_information_need_v1($action!=='started'||$view['stage']==='assigned',409);
                if(($input['note']??'')!=='')$note=vp3_phone_information_text_v1($input['note']);
                $changes=['work_stage'=>$action];
            }
        }
    }
    $row=vp3_work_write_v1($pdo,$r,$changes,$action,$now,$note,in_array($action,['extension','extended','refused'],true)?$until:null);
    if($holder)vp3_work_publish_v1($pdo,$d,$row,$now);
    else vp3_work_notify_v1($pdo,$d,$row,$now);
    if($action==='approved'&&$step)vp3_project_approved_v1($pdo,$step,$check['outcome'],$now);
    return null;
}

// Reuse the normal file request budget, explicit share step, resumable upload,
// file expiry and per-file AI grant. Nothing is uploaded by opening the form.
function vp3_work_photo_v1(PDO $pdo,array $d,array $p,array $r,int $now,string $kind='photo'):string
{
    $requirement=vp3_project_step_v1($pdo,$r)['requirement']??'';
    vp3_phone_information_need_v1($kind===($requirement==='file'?'file':'photo'),403);
    $rows=vp3_request_thread_rows_v1($pdo,$r,$now);
    foreach($rows as $child)
        if($child['work_evidence']===$r['exchange_id']&&vp3_work_live_v1($child,$now))return $child['exchange_id'];
    $id=bin2hex(random_bytes(16));$last=end($rows);
    $input=['device_id'=>$d['id'],'generation'=>(int)$d['generation'],'profile_id'=>$p['profile_id'],'profile_revision'=>(int)$p['revision'],
        'exchange_id'=>$id,'message'=>($requirement===$kind?'Required ':'Optional progress ').$kind.' for task #'.substr($r['exchange_id'],0,8),'kind'=>$kind.'_request'];
    vp3_phone_information_action_v1($pdo,$d,'information_create',$input,$now,false,true);
    vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_information_v1 SET thread_root=?,thread_parent=?,thread_step=?,work_evidence=?,
        state='accepted',version=2,announced=1,accepted_epoch=? WHERE owner_user_id=? AND device_id=? AND exchange_id=?",
        [$r['thread_root']??$r['exchange_id'],$r['exchange_id'],1+(int)$last['thread_step'],$r['exchange_id'],$now,$d['owner_user_id'],$d['id'],$id]);
    vp3_work_write_v1($pdo,$r,[],$kind,$now);
    return $id;
}

function vp3_work_transition_v1(PDO $pdo,array $r,string $next,int $now):void
{
    if(empty($r['work_revision'])||!in_array($next,['completed','declined','canceled'],true))return;
    $changes=['work_question'=>0,'work_next'=>0];
    if(!empty($r['work_id'])){
        $open=vp3_phone_sql_v1($pdo,"SELECT * FROM vp3_phone_information_v1 WHERE owner_user_id=? AND device_id=? AND work_evidence=?
            AND state IN ('pending','accepted') AND expires_epoch>?",[...vp3_phone_file_scope_v1($r),$now])->fetchAll(PDO::FETCH_ASSOC);
        vp3_phone_information_need_v1(!$open||$next!=='completed',409);
        foreach($open as $child){
            $scope=vp3_phone_file_scope_v1($child);
            vp3_reply_clear_v1($pdo,$scope);
            vp3_phone_sql_v1($pdo,"UPDATE vp3_phone_information_v1 SET state='canceled',message='',version=version+1,announced=1
                WHERE owner_user_id=? AND device_id=? AND exchange_id=?",$scope);
        }
        $changes['work_stage']=$next==='completed'?'review':$next;
    }
    if($next==='canceled')$changes['work_log']=null;
    vp3_work_write_v1($pdo,$r,$changes,$next==='declined'&&!empty($r['work_id'])?'declined':'',$now);
}

function vp3_work_event_label_v1(string $type):string
{
    return match($type){
        'extension'=>'requested more time','extended'=>'approved the new deadline','refused'=>'kept the original deadline',
        'stalled'=>'has no progress update after a day','assigned'=>'was assigned a task','offered'=>'was offered a shared task',
        'declined'=>'declined the task','check'=>'requested a progress update','claimed'=>'claimed the task',
        'ask'=>'asked a question','answer'=>'answered your question','started'=>'started work','in_progress'=>'reported progress',
        'blocked'=>'is blocked','snooze'=>'snoozed the reminder','reschedule'=>'changed the schedule','approved'=>'approved your work',
        'overdue'=>'has an overdue task','reminder'=>'has a scheduled check-in',default=>'updated the request'
    };
}

function vp3_work_target_v1(array $r):string
{
    return '/phone-tracking.php?device_id='.$r['device_id'].'&profile=information&exchange_id='.$r['exchange_id'].'#phone-communication-profile';
}

function vp3_work_publish_v1(PDO $pdo,array $d,array $r,int $now,bool $notify=true):void
{
    if(!schema_metadata_table_exists($pdo,'agent_main_feeds_v1')||!schema_metadata_table_exists($pdo,'vp3_phone_chat_turns_v1'))return;
    require_once __DIR__.'/phone-tracking-chat-v1.php';
    $uid=(int)$d['owner_user_id'];$feed=vp3_main_feed_v1($pdo,$uid);
    if(!$feed||($r['work_chat']&&(int)$r['work_chat']!==$feed['conversation_id']))return;
    $aid=$feed['agent_id'];$cid=$feed['conversation_id'];
    try{vp3_private_owner_chat_scope_v1($pdo,['id'=>$uid],$aid,$cid,true,true);}
    catch(Vp3PrivateOwnerChatExceptionV1){return;}
    $ref=$r['exchange_id'].':'.$r['work_revision'];
    $turn=vp3_phone_chat_store_v1($pdo,$uid,$aid,$cid,'','Private phone update.','phone_work',null,$ref,$d['id']);
    if(!$notify)return;
    $target='chat.php?agent='.($aid?:'system').'&conversation_id='.$cid.'&message_id='.$turn['assistant_message_id'];
    vp3_phone_owner_activity_notice_v1($pdo,$uid,$d['id'],'response','work:'.$ref,$target,$now);
}

// Markers and notices contain references only. Recheck the live grant and
// exact event on each read, including when opening an old alert.
function vp3_work_event_v1(PDO $pdo,int $uid,string $device,string $ref,int $now):?array
{
    if(!preg_match('/^([a-f0-9]{32}):([1-9][0-9]*)$/D',$ref,$m))return null;
    $r=vp3_phone_sql_v1($pdo,"SELECT i.*,d.device_name FROM vp3_phone_information_v1 i
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=i.owner_user_id AND d.id=i.device_id AND d.device_status='approved' AND d.expires_at>?
        JOIN vp3_phone_communication_profiles_v1 p ON p.owner_user_id=i.owner_user_id AND p.device_id=i.device_id
        AND p.profile_id=i.profile_id AND p.revision=i.profile_revision AND p.owner_requests=1 AND p.holder_requests=1
        WHERE i.owner_user_id=? AND i.device_id=? AND i.exchange_id=? AND i.created_epoch>?",
        [$now,$uid,$device,$m[1],$now-VP3_PHONE_INFO_RETENTION_V1])->fetch(PDO::FETCH_ASSOC);
    if(!$r)return null;
    if($r['state']==='declined'){
        if($r['work_stage']!=='declined'||(int)$r['work_revision']!==(int)$m[2]||!vp3_dispatch_current_v1($pdo,$r))return null;
    }elseif(!vp3_work_live_v1($r,$now)&&$r['state']!=='completed')return null;
    foreach(vp3_work_log_v1($r) as $event)if($event['revision']===(int)$m[2])return [$r,$event];
    return null;
}

function vp3_work_card_v1(PDO $pdo,array $record,int $now):array
{
    $none=['message'=>'This phone update is no longer available.','actions'=>[]];
    $uid=(int)$record['owner_user_id'];$feed=vp3_main_feed_v1($pdo,$uid);
    if(!$feed||$feed['conversation_id']!==(int)$record['conversation_id']||$feed['agent_id']!==(int)$record['agent_id'])return $none;
    $data=vp3_work_event_v1($pdo,$uid,$record['map_device_id'],$record['query_hash'],$now);
    if(!$data)return $none;
    [$r,$event]=$data;
    $text=$r['device_name'].' '.vp3_work_event_label_v1($event['type']).' · '.$r['message'];
    if($event['type']==='extension'){
        $open=vp3_work_extension_v1($r,$now);
        if(!$open||$open['revision']!==$event['revision'])return ['message'=>'This request for more time is closed.','actions'=>[]];
        $text.="\nRequested deadline · ".gmdate('M j, Y H:i',$open['until']).' UTC';
    }
    if($event['type']==='declined')$text.="\nCheck the remaining offers or reassign this task in Phone tasks.";
    if($event['type']==='stalled')$text.="\nOpen Phone tasks to check in or choose another phone.";
    if($event['note']!=='')$text.="\n".$event['note'];
    if($event['type']!=='stalled'&&$r['work_revision']==$event['revision']&&vp3_work_live_v1($r,$now))$text.="\n".vp3_work_advice_v1($r,$now);
    return ['message'=>$text,'actions'=>[['type'=>'open_url','label'=>$r['work_question']?'Answer question':($event['type']==='extension'?'Review deadline':'View progress'),'url'=>url(str_replace('#','&response=thread&version='.(int)$r['version'].'#',vp3_work_target_v1($r)))]]];
}

// A manual close, archive or removal in Tasks & Lists also stops reminders.
function vp3_work_task_open_v1(PDO $pdo,array $r):bool
{
    if(!$r['work_id'])return true;
    $agent=(int)$r['work_agent'];$owner=(int)$r['owner_user_id'];$id=(int)$r['work_id'];
    $q=$pdo->prepare("SELECT m.metadata_json FROM agent_memory_items m
        LEFT JOIN agent_task_controls_v1 c ON c.record_id=m.id AND c.owner_user_id=m.user_id AND c.kind='task' AND c.agent_scope_id=?
        WHERE m.id=? AND m.user_id=? AND m.is_active=1 AND m.memory_type IN ('task','commitment') AND c.archived_at IS NULL AND ".
        ($agent?'m.user_agent_id=?':'m.user_agent_id IS NULL'));
    $q->execute($agent?[$agent,$id,$owner,$agent]:[0,$id,$owner]);
    $metadata=json_decode((string)$q->fetchColumn(),true);
    return is_array($metadata)&&!in_array($metadata['task_status']??'open',['cancelled','completed'],true);
}

function vp3_work_sweep_v1(PDO $pdo,int $now):int
{
    if(!schema_metadata_column_exists($pdo,'vp3_phone_information_v1','work_next'))return 0;
    $q=vp3_phone_sql_v1($pdo,"SELECT i.owner_user_id,i.device_id,i.exchange_id FROM vp3_phone_information_v1 i
        JOIN vp3_phone_devices_v1 d ON d.owner_user_id=i.owner_user_id AND d.id=i.device_id AND d.device_status='approved' AND d.expires_at>?
        WHERE i.work_next>0 AND i.work_next<=? AND i.state IN ('pending','accepted') AND i.expires_epoch>?
        ORDER BY i.work_next,i.owner_user_id,i.exchange_id LIMIT 50",[$now,$now,$now]);
    $count=0;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $candidate){
        try{
            $result=vp3_phone_transaction_v1($pdo,static function()use($pdo,$candidate,$now){
                $uid=(int)$candidate['owner_user_id'];
                vp3_phone_account_v1($pdo,$uid,true);
                $d=vp3_phone_row_v1($pdo,$uid,$candidate['device_id']);$p=vp3_phone_communication_row_v1($pdo,$d,true);
                $r=vp3_work_row_v1($pdo,array_values($candidate));
                if(!$r['work_next']||$r['work_next']>$now||!vp3_work_live_v1($r,$now))return [];
                if(!vp3_phone_communication_active_v1($d,$now)||!vp3_phone_information_allowed_v1($p)||!vp3_work_view_v1($r,$p,$now)||!vp3_dispatch_current_v1($pdo,$r)){
                    vp3_work_write_v1($pdo,$r,['work_next'=>0],'',$now);
                    return [];
                }
                $late=$now>=(int)$r['work_due'];
                $row=vp3_work_write_v1($pdo,$r,['work_next'=>$late?0:(int)$r['work_due']],$late?'overdue':'reminder',$now);
                // Each offered phone gets its own wake. Publish one owner
                // reminder for this round, even when multiple workers run.
                $publish=true;
                if($row['work_stage']==='offered'){
                    foreach(vp3_dispatch_rows_v1($pdo,$row,$now) as $peer){
                        if(!vp3_work_live_v1($peer,$now))continue;
                        $publish=$peer['device_id']===$d['id'];break;
                    }
                }
                if($publish)vp3_work_publish_v1($pdo,$d,$row,$now);
                if(!$row['work_question'])vp3_work_notify_v1($pdo,$d,$row,$now);
                return ['sent'=>true];
            });
            if($result)$count++;
        }catch(Throwable $error){error_log('Phone task check deferred · '.get_class($error));}
    }
    return $count;
}

function vp3_work_brief_v1(PDO $pdo,int $owner,int $agent,int $cid,int $now):array
{
    if(!schema_metadata_table_exists($pdo,'vp3_phone_information_v1')||!schema_metadata_column_exists($pdo,'vp3_phone_information_v1','work_next'))return [];
    require_once __DIR__.'/main-feed-v1.php';
    $feed=vp3_main_feed_v1($pdo,$owner);
    if(!$feed||$feed['agent_id']!==$agent||$feed['conversation_id']!==$cid)return [];
    $q=$pdo->prepare("SELECT i.*,d.device_name FROM vp3_phone_information_v1 i
        JOIN vp3_phone_devices_v1 d ON d.id=i.device_id AND d.owner_user_id=i.owner_user_id AND d.device_status='approved' AND d.expires_at>?
        JOIN vp3_phone_communication_profiles_v1 p ON p.device_id=i.device_id AND p.owner_user_id=i.owner_user_id
        AND p.revision=i.profile_revision AND p.profile_id=i.profile_id AND p.owner_requests=1 AND p.holder_requests=1
        WHERE i.owner_user_id=? AND (i.work_chat=? OR (i.work_chat=0 AND i.work_question=1)) AND i.created_epoch>?
        AND ((i.state IN ('pending','accepted') AND i.expires_epoch>?) OR (i.state='completed' AND i.work_stage='review'))
        ORDER BY i.work_question DESC, CASE i.work_stage WHEN 'blocked' THEN 0 WHEN 'review' THEN 1 ELSE 2 END,i.work_due LIMIT 12");
    $q->execute([$now,$owner,$cid,$now-2592000,$now]);
    $out=vp3_routine_brief_v1($pdo,[$owner,$agent,$cid],$now);$seen=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
        if(count($out)>=12)break;
        if(!vp3_work_task_open_v1($pdo,$r))continue;
        if(!empty($r['work_id'])){
            if(isset($seen[$r['work_id']])&&!$r['work_question'])continue;
            $seen[$r['work_id']]=true;
        }
        $title=mb_substr($r['device_name'],0,48).' · '.mb_substr($r['message'],0,80);
        $out[$r['exchange_id']]=['title'=>$title,'url'=>url(vp3_work_target_v1($r)),'advice'=>vp3_work_advice_v1($r,$now)];
    }
    return $out;
}
