<?php
declare(strict_types=1);

/** Owner-request timing extends the canonical request and attention ledgers. */
const VP3_PROFILE_RESPONSE_FOLLOWTHROUGH_V1='vp3.profile-response-followthrough.v1';
const VP3_PROFILE_RESPONSE_TARGET_V1='vp3.profile-response-target.v1';
const VP3_PROFILE_OWNER_RESOLUTION_V1='vp3.profile-owner-resolution.v1';

function vp3_profile_response_followthrough_now_v1(): int{return (int)floor(microtime(true)*1000);}

function vp3_profile_response_followthrough_ready_v1(PDO $pdo): bool
{
    try{
        $pdo->query('SELECT target_seconds FROM profile_agent_response_settings_v1 WHERE 1=0');
        $pdo->query('SELECT response_target_seconds,response_target_due_at_ms,response_wait_started_at_ms,response_remind_at_ms,response_followthrough_revision,response_reminder_fired_revision,response_reminder_last_at_ms,response_reminder_delivered_revision,response_reminder_delivery_id FROM profile_agent_owner_requests_v1 WHERE 1=0');
        return true;
    }catch(PDOException){return false;}
}

/** Setup/upgrade only; existing requests deliberately retain unknown target evidence. */
function vp3_profile_response_followthrough_install_v1(PDO $pdo): void
{
    if($pdo->inTransaction())throw new RuntimeException('Install Profile response targets outside transactions.');
    $columns=[
        'profile_agent_response_settings_v1'=>['target_seconds'=>'INTEGER NOT NULL DEFAULT 0'],
        'profile_agent_owner_requests_v1'=>[
            'response_target_seconds'=>'INTEGER NULL','response_target_due_at_ms'=>'BIGINT NULL',
            'response_wait_started_at_ms'=>'BIGINT NULL','response_remind_at_ms'=>'BIGINT NULL',
            'response_followthrough_revision'=>'BIGINT NOT NULL DEFAULT 0','response_reminder_fired_revision'=>'BIGINT NOT NULL DEFAULT 0',
            'response_reminder_last_at_ms'=>'BIGINT NULL',
            'response_reminder_delivered_revision'=>'BIGINT NOT NULL DEFAULT 0','response_reminder_delivery_id'=>'CHAR(32) NULL',
        ],
    ];
    foreach($columns as $table=>$fields)foreach($fields as $column=>$definition){
        try{$pdo->query('SELECT '.$column.' FROM '.$table.' WHERE 1=0');}
        catch(PDOException){$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition);}
    }
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $q=$pdo->prepare($mysql?'SHOW INDEX FROM profile_agent_owner_requests_v1 WHERE Key_name=?':"SELECT name FROM sqlite_master WHERE type='index' AND name=?");
    $q->execute(['idx_profile_response_reminder_v1']);
    if(!$q->fetch())$pdo->exec('CREATE INDEX idx_profile_response_reminder_v1 ON profile_agent_owner_requests_v1(status,response_remind_at_ms,owner_user_id,id)');
}

function vp3_profile_response_target_seconds_v1(mixed $value): int
{
    if(!is_int($value)||($value!==0&&($value<60||$value>604800)))throw new VP3ProfileResponseException('PROFILE_RESPONSE_TARGET_INVALID','Choose a response target from one minute to seven days, or turn it off.',422);
    return $value;
}

function vp3_profile_response_target_settings_v1(PDO $pdo,int $owner,bool $lock=false): array
{
    if(!vp3_profile_response_followthrough_ready_v1($pdo))return ['ready'=>false,'target_seconds'=>0];
    $q=$pdo->prepare('SELECT target_seconds FROM profile_agent_response_settings_v1 WHERE owner_user_id=?'.($lock?vp3_profile_responses_lock_v1($pdo):''));$q->execute([$owner]);$value=$q->fetchColumn();
    if($value===false)return ['ready'=>true,'target_seconds'=>0];
    return ['ready'=>true,'target_seconds'=>vp3_profile_response_target_seconds_v1((int)$value)];
}

/** Capture a new waiting cycle once. Changing a reminder never changes this evidence. */
function vp3_profile_response_followthrough_start_v1(PDO $pdo,int $owner,int $requestId,int $now): ?array
{
    if(!vp3_profile_response_followthrough_ready_v1($pdo))return null;
    if(!$pdo->inTransaction())throw new RuntimeException('Profile response target capture requires the request transaction.');
    $target=vp3_profile_response_target_settings_v1($pdo,$owner,true)['target_seconds'];$due=$target>0?$now+$target*1000:null;
    $q=$pdo->prepare("UPDATE profile_agent_owner_requests_v1 SET response_target_seconds=?,response_target_due_at_ms=?,response_wait_started_at_ms=?,response_remind_at_ms=?,response_followthrough_revision=response_followthrough_revision+1,response_reminder_fired_revision=0,response_reminder_last_at_ms=NULL WHERE id=? AND owner_user_id=? AND status='waiting'");
    $q->execute([$target,$due,$now,$due,$requestId,$owner]);
    if($q->rowCount()!==1)throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_CHANGED','This submitted question changed. Reload the conversation.',409);
    return ['contract'=>VP3_PROFILE_RESPONSE_TARGET_V1,'seconds'=>$target,'started_at_ms'=>$now,'due_at_ms'=>$due];
}

/** Pure projection; callers authorize the owner and exact saved request first. */
function vp3_profile_response_followthrough_projection_row_v1(array $row,int $now): array
{
    $integer=static fn(string $key):?int=>isset($row[$key])&&is_numeric($row[$key])?(int)$row[$key]:null;
    $seconds=$integer('response_target_seconds');$start=$integer('response_wait_started_at_ms');$due=$integer('response_target_due_at_ms');
    $valid=$seconds!==null&&($seconds===0||($seconds>=60&&$seconds<=604800))&&$start!==null&&$start>0&&$start<=$now
        &&($seconds===0?$due===null:$due===$start+$seconds*1000);
    if(!$valid){$seconds=null;$due=null;}
    $revision=max(0,(int)($row['response_followthrough_revision']??0));$fired=max(0,(int)($row['response_reminder_fired_revision']??0));
    $waiting=($row['status']??null)==='waiting';$scheduled=$integer('response_remind_at_ms');
    if(!$waiting||$fired>=$revision||$revision<1)$scheduled=null;
    return ['contract'=>VP3_PROFILE_RESPONSE_FOLLOWTHROUGH_V1,'request_id'=>(int)$row['id'],
        'conversation_id'=>(int)$row['conversation_id'],'visitor_message_id'=>(int)$row['visitor_message_id'],
        'request_revision'=>(int)$row['revision'],'revision'=>$revision,'status'=>(string)$row['status'],
        'target_seconds'=>$seconds,'waiting_since_ms'=>$start,'due_at_ms'=>$due,'remind_at_ms'=>$scheduled,
        'last_reminded_at_ms'=>$integer('response_reminder_last_at_ms'),'overdue'=>$valid?($waiting&&$seconds>0&&$due<=$now):null,
        'reminder_due'=>$scheduled!==null&&$scheduled<=$now,'reminder_fired'=>$waiting&&$revision>0&&$fired===$revision&&$integer('response_reminder_last_at_ms')!==null,
        'reminder_delivery_needed'=>$waiting&&$revision>0&&$fired===$revision&&(int)($row['response_reminder_delivered_revision']??0)<$revision,
        'editable'=>$waiting,'server_now_ms'=>$now];
}

function vp3_profile_response_followthrough_projection_v1(PDO $pdo,int $owner,int $requestId,?int $now=null): ?array
{
    if(!vp3_profile_response_followthrough_ready_v1($pdo))return null;
    $q=$pdo->prepare('SELECT r.* FROM profile_agent_owner_requests_v1 r INNER JOIN profile_agent_conversations c ON c.id=r.conversation_id AND c.owner_user_id=r.owner_user_id AND c.profile_agent_id=r.profile_agent_id WHERE r.id=? AND r.owner_user_id=?');$q->execute([$requestId,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);
    return $row?vp3_profile_response_followthrough_projection_row_v1($row,$now??vp3_profile_response_followthrough_now_v1()):null;
}

function vp3_profile_response_followthrough_conversation_v1(PDO $pdo,int $owner,int $cid,?int $now=null): array
{
    $now??=vp3_profile_response_followthrough_now_v1();$ready=vp3_profile_response_followthrough_ready_v1($pdo);
    $out=['contract'=>VP3_PROFILE_RESPONSE_FOLLOWTHROUGH_V1,'ready'=>$ready,'items'=>[],'truncated'=>false,'server_now_ms'=>$now];
    if(!$ready)return $out;
    $q=$pdo->prepare("SELECT r.*,m.message FROM profile_agent_owner_requests_v1 r INNER JOIN profile_agent_conversations c ON c.id=r.conversation_id AND c.owner_user_id=r.owner_user_id AND c.profile_agent_id=r.profile_agent_id INNER JOIN profile_agent_messages m ON m.id=r.visitor_message_id AND m.conversation_id=r.conversation_id AND m.sender_type='visitor' WHERE r.owner_user_id=? AND r.conversation_id=? AND r.status='waiting' ORDER BY CASE WHEN r.response_remind_at_ms<=? THEN 0 ELSE 1 END,COALESCE(r.response_remind_at_ms,r.created_at_ms),r.id LIMIT 21");$q->execute([$owner,$cid,$now]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $out['truncated']=count($rows)>20;
    foreach(array_slice($rows,0,20) as $row){$item=vp3_profile_response_followthrough_projection_row_v1($row,$now);$item['question_excerpt']=mb_strimwidth(trim((string)$row['message']),0,240,'…');$out['items'][]=$item;}
    return $out;
}

/** Freeze the exact receipt/revision on the actual owner reply before committing it. */
function vp3_profile_response_followthrough_settle_v1(PDO $pdo,int $owner,int $cid,string $status,int $throughMessageId,int $replyMessageId,int $now): void
{
    if(!vp3_profile_response_followthrough_ready_v1($pdo))return;
    $filter=$throughMessageId>0?' AND visitor_message_id<=?':'';$args=[$owner,$cid];if($filter!=='')$args[]=$throughMessageId;
    $q=$pdo->prepare("SELECT id,receipt_message_id,revision FROM profile_agent_owner_requests_v1 WHERE owner_user_id=? AND conversation_id=? AND status='waiting'".$filter.vp3_profile_responses_lock_v1($pdo));$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$rows)return;
    if($status==='answered'){
        $q=$pdo->prepare("SELECT context_json FROM profile_agent_messages WHERE id=? AND conversation_id=? AND sender_type='owner' AND sender_user_id=?".vp3_profile_responses_lock_v1($pdo));$q->execute([$replyMessageId,$cid,$owner]);$raw=$q->fetchColumn();
        if($raw===false)throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','The owner reply could not be verified.',409);
        $context=$raw===null||$raw===''?[]:json_decode((string)$raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($context)||isset($context['profile_owner_request_resolution']))throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_CHANGED','The owner reply evidence changed. Reload the conversation.',409);
        $context['profile_owner_request_resolution']=['contract'=>VP3_PROFILE_OWNER_RESOLUTION_V1,'answered_at_ms'=>$now,
            'requests'=>array_map(static fn(array $row):array=>['request_id'=>(int)$row['id'],'receipt_message_id'=>(int)$row['receipt_message_id'],'submission_revision'=>(int)$row['revision']],$rows)];
        $pdo->prepare('UPDATE profile_agent_messages SET context_json=? WHERE id=? AND conversation_id=?')->execute([json_encode($context,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$replyMessageId,$cid]);
    }
    $pdo->prepare("UPDATE profile_agent_owner_requests_v1 SET response_remind_at_ms=NULL,response_followthrough_revision=response_followthrough_revision+1 WHERE owner_user_id=? AND conversation_id=? AND status='waiting'".$filter)->execute($args);
}

/** Resolve the native needs-owner source, including its immutable accepted-message proof. */
function vp3_profile_response_followthrough_source_v1(PDO $pdo,array $user,array $request,array $context=[],bool $lock=false): array
{
    require_once __DIR__.'/profile-attention-pa4b.php';vp3_profile_attention_dependencies_pa4b();
    $owner=(int)$user['id'];$mid=(int)$request['visitor_message_id'];$cid=(int)$request['conversation_id'];
    $q=$pdo->prepare("SELECT e.id FROM profile_events e WHERE e.owner_user_id=? AND e.dedupe_key=? AND e.event_type='needs_owner'".($lock?vp3_profile_responses_lock_v1($pdo):''));$q->execute([$owner,hash('sha256','needs_owner|'.$owner.'|message|'.$mid)]);$eventId=(int)$q->fetchColumn();
    if(!$eventId)throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','The submitted question is no longer available.',409);
    try{$source=vp3_profile_event_source_pa4b($pdo,$user,$eventId,$context,$lock);}
    catch(VP3ProfileAttentionException $error){throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','The submitted question is no longer available.',$error->httpStatus===403?403:409);}
    if($source['status']!=='verified'||(int)$source['public_conversation_id']!==$cid||(int)$source['public_message_id']!==$mid
        ||(int)$source['event']['profile_agent_id']!==(int)$request['profile_agent_id'])throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','The submitted question is no longer available.',409);
    return $source;
}

/** An explicit owner mutation. Its idempotency receipt shares the canonical handoff operation ledger. */
function vp3_profile_response_reminder_save_v1(PDO $pdo,array $user,array $input): array
{
    require_once __DIR__.'/profile-agent-handoff-pa3.php';vp3_profile_handoff_require_pa3($pdo);
    if(!vp3_profile_response_followthrough_ready_v1($pdo))throw new VP3ProfileResponseException('PROFILE_RESPONSE_TARGET_UPGRADE_REQUIRED','Run Database Upgrade to enable response targets and reminders.',503);
    require_once __DIR__.'/profile-attention-pa4b.php';
    if(!vp3_profile_attention_schema_ready_pa4b($pdo))throw new VP3ProfileResponseException('PROFILE_RESPONSE_REMINDER_UPGRADE_REQUIRED','Run Database Upgrade to enable owner attention reminders.',503);
    $id=vp3_profile_handoff_id_pa3($input['owner_request_id']??null);$cid=vp3_profile_handoff_id_pa3($input['conversation_id']??null);
    $revision=vp3_profile_handoff_id_pa3($input['request_revision']??null);$scheduleRevision=vp3_profile_handoff_id_pa3($input['followthrough_revision']??null,true);
    $token=vp3_profile_handoff_token_pa3($input['request_id']??null);$at=$input['remind_at_ms']??null;
    if(!array_key_exists('remind_at_ms',$input)||($at!==null&&(!is_int($at)||$at<1)))throw new VP3ProfileResponseException('PROFILE_RESPONSE_REMINDER_INVALID','Choose a valid reminder time.',422);
    $chat=vp3_profile_handoff_id_pa3($input['chat_conversation_id']??0,true);$agent=vp3_profile_handoff_id_pa3($input['chat_agent_id']??0,true);
    if($chat===0&&$agent!==0)throw new VP3ProfileResponseException('PROFILE_RESPONSE_REMINDER_INVALID','Reload the owner conversation before changing a reminder.',422);
    $live=vp3_profile_handoff_owner_pa3($pdo,$user,$chat,$agent,$chat===0);$owner=(int)$live['id'];
    $context=['conversation_id'=>$chat,'agent_id'=>$agent];$hash=hash('sha256',json_encode([$id,$cid,$revision,$scheduleRevision,$at,$chat,$agent],JSON_THROW_ON_ERROR));
    return vp3_profile_responses_atomic_v1($pdo,function()use($pdo,$live,$owner,$id,$cid,$revision,$scheduleRevision,$token,$at,$chat,$agent,$context,$hash):array{
        $conversation=vp3_profile_handoff_conversation_pa3($pdo,$owner,$cid,true);
        $q=$pdo->prepare('SELECT * FROM profile_agent_owner_requests_v1 WHERE id=? AND owner_user_id=? AND conversation_id=?'.vp3_profile_responses_lock_v1($pdo));$q->execute([$id,$owner,$cid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||(int)$row['profile_agent_id']!==(int)$conversation['profile_agent_id'])throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','The submitted question is no longer available.',404);
        $source=vp3_profile_response_followthrough_source_v1($pdo,$live,$row,$context,true);
        $q=$pdo->prepare('SELECT * FROM profile_agent_handoff_operations_pa3 WHERE owner_user_id=? AND request_id=?');$q->execute([$owner,$token]);$prior=$q->fetch(PDO::FETCH_ASSOC);
        if($prior){
            if($prior['operation']!=='remind'||!hash_equals($prior['request_hash'],$hash))throw new VP3ProfileResponseException('PROFILE_RESPONSE_REMINDER_CONFLICT','This reminder retry belongs to a different request.',409);
            vp3_profile_handoff_owner_pa3($pdo,$live,$chat,$agent,$chat===0);
            return ['contract'=>VP3_PROFILE_RESPONSE_FOLLOWTHROUGH_V1,'duplicate'=>true,'followthrough'=>vp3_profile_response_followthrough_conversation_v1($pdo,$owner,$cid)];
        }
        $now=vp3_profile_response_followthrough_now_v1();
        if($row['status']!=='waiting'||$conversation['status']==='resolved'||(int)$row['revision']!==$revision||(int)$row['response_followthrough_revision']!==$scheduleRevision)
            throw new VP3ProfileResponseException('PROFILE_RESPONSE_REMINDER_CHANGED','This submitted question or reminder changed. Reload it before saving.',409);
        if($at!==null&&($at<$now+60000||$at>$now+30*86400000))throw new VP3ProfileResponseException('PROFILE_RESPONSE_REMINDER_INVALID','Choose a reminder at least one minute ahead and within thirty days.',422);
        $q=$pdo->prepare('SELECT id FROM profile_agent_handoff_turns_pa3 WHERE owner_user_id=? AND conversation_id=? AND visitor_message_id=?'.vp3_profile_responses_lock_v1($pdo));$q->execute([$owner,$cid,(int)$row['visitor_message_id']]);$turnId=(int)$q->fetchColumn();
        if($turnId<1)throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','The submitted question is no longer available.',409);
        $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_remind_at_ms=?,response_followthrough_revision=response_followthrough_revision+1 WHERE id=? AND owner_user_id=?')->execute([$at,$id,$owner]);
        if($at!==null)$pdo->prepare("UPDATE agent_attention_items SET status='pending',snoozed_until=NULL,state_revision=state_revision+1 WHERE owner_user_id=? AND source_event_id=? AND source_conversation_id=? AND status IN ('snoozed','handled','ignored')")->execute([$owner,(int)$source['profile_event_id'],$cid]);
        $pdo->prepare('INSERT INTO profile_agent_handoff_operations_pa3(owner_user_id,request_id,turn_id,operation,request_hash,message_id,created_at_ms) VALUES(?,?,?,?,?,NULL,?)')->execute([$owner,$token,$turnId,'remind',$hash,$now]);
        $final=vp3_profile_response_followthrough_source_v1($pdo,$live,$row,$context,true);
        if(!hash_equals($source['source_hash'],$final['source_hash']))throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_CHANGED','The submitted question changed. Reload it before saving.',409);
        vp3_profile_handoff_owner_pa3($pdo,$live,$chat,$agent,$chat===0);
        return ['contract'=>VP3_PROFILE_RESPONSE_FOLLOWTHROUGH_V1,'duplicate'=>false,'followthrough'=>vp3_profile_response_followthrough_conversation_v1($pdo,$owner,$cid,$now)];
    });
}

/** Only native attention wakes; this worker never changes responders or queues inference. */
function vp3_profile_response_followthrough_maintenance_v1(PDO $pdo,int $limit=20,?int $owner=null,?int $now=null): array
{
    $out=['ready'=>vp3_profile_response_followthrough_ready_v1($pdo),'woken'=>0,'suppressed'=>0];if(!$out['ready'])return $out;
    require_once __DIR__.'/profile-attention-pa4b.php';vp3_profile_attention_dependencies_pa4b();
    if(!vp3_profile_attention_schema_ready_pa4b($pdo))return $out+['reason'=>'attention_upgrade_required'];
    $now??=vp3_profile_response_followthrough_now_v1();$limit=max(1,min(50,$limit));$args=[$now];if($owner!==null)$args[]=$owner;
    $q=$pdo->prepare("SELECT id,owner_user_id,conversation_id,response_followthrough_revision FROM profile_agent_owner_requests_v1 WHERE status='waiting' AND response_remind_at_ms<=? AND (response_reminder_fired_revision<response_followthrough_revision OR response_reminder_delivered_revision<response_followthrough_revision)".($owner!==null?' AND owner_user_id=?':'').' ORDER BY CASE WHEN response_reminder_fired_revision<response_followthrough_revision THEN 0 ELSE 1 END,response_remind_at_ms,id LIMIT '.$limit);$q->execute($args);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $candidate){
        $result=vp3_profile_responses_atomic_v1($pdo,function()use($pdo,$candidate,$now):string{
            $uid=(int)$candidate['owner_user_id'];$cid=(int)$candidate['conversation_id'];
            $conversation=null;$sourceError=false;
            try{$conversation=vp3_profile_handoff_conversation_pa3($pdo,$uid,$cid,true);}
            catch(VP3ProfileHandoffException){$sourceError=true;}
            $q=$pdo->prepare('SELECT * FROM profile_agent_owner_requests_v1 WHERE id=? AND owner_user_id=?'.vp3_profile_responses_lock_v1($pdo));$q->execute([(int)$candidate['id'],$uid]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||$row['status']!=='waiting'||$row['response_remind_at_ms']===null||(int)$row['response_remind_at_ms']>$now||(int)$row['response_reminder_delivered_revision']>=(int)$row['response_followthrough_revision'])return 'unchanged';
            $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$uid]);$user=$q->fetch(PDO::FETCH_ASSOC);
            try{
                if($sourceError||!$user||!$conversation||$conversation['status']==='resolved')throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','Request unavailable.',409);
                $user=vp3_profile_handoff_owner_pa3($pdo,$user,0,0,true);
                $source=vp3_profile_response_followthrough_source_v1($pdo,$user,$row,[],true);
                $q=$pdo->prepare('SELECT * FROM agent_attention_items WHERE owner_user_id=? AND source_event_id=? AND source_conversation_id=?'.vp3_profile_responses_lock_v1($pdo));$q->execute([$uid,(int)$source['profile_event_id'],$cid]);$attention=$q->fetch(PDO::FETCH_ASSOC);
                if(!$attention||in_array($attention['status'],['handled','ignored'],true))throw new VP3ProfileResponseException('PROFILE_OWNER_REQUEST_UNAVAILABLE','Attention unavailable.',409);
                // An explicit existing attention snooze keeps its promised later time.
                $snoozed=vp3_profile_attention_timestamp_pa4b($attention['snoozed_until']??null);
                if($attention['status']==='snoozed'&&$snoozed!==null&&$snoozed>$now){$pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_remind_at_ms=? WHERE id=? AND owner_user_id=?')->execute([$snoozed,(int)$row['id'],$uid]);return 'unchanged';}
                if((int)$row['response_reminder_fired_revision']===(int)$row['response_followthrough_revision'])return 'unchanged';
                vp3_profile_attention_request_wake_pa4b($pdo,$attention,$now);
                $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_reminder_fired_revision=response_followthrough_revision,response_reminder_last_at_ms=? WHERE id=? AND owner_user_id=?')->execute([$now,(int)$row['id'],$uid]);
                return 'woken';
            }catch(VP3ProfileResponseException|VP3ProfileHandoffException|VP3ProfileAttentionException){
                // Revoked or explicitly dismissed sources must not starve later due questions.
                $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_remind_at_ms=NULL,response_followthrough_revision=response_followthrough_revision+1 WHERE id=? AND owner_user_id=?')->execute([(int)$row['id'],$uid]);
                return 'suppressed';
            }
        });
        if(isset($out[$result]))++$out[$result];
    }
    return $out;
}

/** A bounded due-first supplement prevents twenty newer conversations from hiding a due question. */
function vp3_profile_response_followthrough_due_turns_v1(PDO $pdo,int $owner,?int $now=null): array
{
    if(!vp3_profile_response_followthrough_ready_v1($pdo))return [];$now??=vp3_profile_response_followthrough_now_v1();
    $q=$pdo->prepare("SELECT t.* FROM profile_agent_handoff_turns_pa3 t INNER JOIN profile_agent_conversations c ON c.id=t.conversation_id AND c.owner_user_id=t.owner_user_id AND c.profile_agent_id=t.profile_agent_id WHERE t.owner_user_id=? AND c.status IN ('open','owner_joined') AND EXISTS(SELECT 1 FROM profile_agent_owner_requests_v1 r WHERE r.owner_user_id=t.owner_user_id AND r.conversation_id=t.conversation_id AND r.profile_agent_id=t.profile_agent_id AND r.status='waiting' AND r.response_remind_at_ms<=? AND r.response_reminder_fired_revision=r.response_followthrough_revision AND r.response_reminder_delivered_revision<r.response_followthrough_revision) AND NOT EXISTS(SELECT 1 FROM profile_agent_handoff_turns_pa3 newer WHERE newer.owner_user_id=t.owner_user_id AND newer.conversation_id=t.conversation_id AND newer.id>t.id) ORDER BY (SELECT MIN(due.response_remind_at_ms) FROM profile_agent_owner_requests_v1 due WHERE due.owner_user_id=t.owner_user_id AND due.conversation_id=t.conversation_id AND due.status='waiting' AND due.response_reminder_delivered_revision<due.response_followthrough_revision),t.id LIMIT 10");$q->execute([$owner,$now]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Bind each fired generation to a verified existing native Chat card, never a second message. */
function vp3_profile_response_followthrough_delivered_v1(PDO $pdo,array $user,array $turn,array $delivery,int $chat,int $agent): void
{
    if(!vp3_profile_response_followthrough_ready_v1($pdo))return;
    if(!$pdo->inTransaction())throw new RuntimeException('Reminder delivery requires the native delivery transaction.');
    $owner=(int)$user['id'];$cid=(int)$turn['conversation_id'];$context=['conversation_id'=>$chat,'agent_id'=>$agent];
    $q=$pdo->prepare("SELECT * FROM profile_agent_owner_requests_v1 WHERE owner_user_id=? AND conversation_id=? AND profile_agent_id=? AND status='waiting' AND response_reminder_fired_revision=response_followthrough_revision AND response_reminder_delivered_revision<response_followthrough_revision".vp3_profile_responses_lock_v1($pdo));$q->execute([$owner,$cid,(int)$turn['profile_agent_id']]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        vp3_profile_response_followthrough_source_v1($pdo,$user,$row,$context,true);
        $pdo->prepare('UPDATE profile_agent_owner_requests_v1 SET response_reminder_delivered_revision=response_followthrough_revision,response_reminder_delivery_id=? WHERE id=? AND owner_user_id=?')->execute([(string)$delivery['delivery_id'],(int)$row['id'],$owner]);
    }
}
