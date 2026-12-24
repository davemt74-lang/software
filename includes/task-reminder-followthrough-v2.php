<?php
declare(strict_types=1);

/** Additive receipts, never a second task or scheduling store. DDL is upgrade-only. */
function vp3_task_daily_schema_v2(PDO $pdo): void
{
    $tail=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_reminder_followup_rules_v2(reminder_id BIGINT UNSIGNED PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,enabled INT NOT NULL DEFAULT 0,delay_minutes INT NOT NULL DEFAULT 60,max_attempts INT NOT NULL DEFAULT 2,quiet_start VARCHAR(5) NOT NULL DEFAULT '22:00',quiet_end VARCHAR(5) NOT NULL DEFAULT '08:00',revision INT NOT NULL DEFAULT 1,FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(reminder_id) REFERENCES agent_reminders_v1(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_reminder_delivery_events_v2(event_ref VARCHAR(32) PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,agent_scope_id BIGINT NOT NULL,reminder_id BIGINT UNSIGNED NOT NULL,occurrence_id BIGINT NOT NULL,wake_at VARCHAR(20) NOT NULL,kind VARCHAR(12) NOT NULL,sequence_number INT NOT NULL,dedupe_key VARCHAR(64) NOT NULL UNIQUE,reminder_revision INT NOT NULL,dispatch_revision INT NOT NULL DEFAULT 1,retry_count INT NOT NULL DEFAULT 0,created_epoch BIGINT NOT NULL,message_id BIGINT NULL,notification_id BIGINT NULL,acknowledged_epoch BIGINT NOT NULL DEFAULT 0,push_accepted_epoch BIGINT NOT NULL DEFAULT 0,displayed_epoch BIGINT NOT NULL DEFAULT 0,opened_epoch BIGINT NOT NULL DEFAULT 0,push_attempts INT NOT NULL DEFAULT 0,transport_state VARCHAR(24) NOT NULL DEFAULT 'not_configured',last_push_code VARCHAR(80) NOT NULL DEFAULT '',FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(reminder_id) REFERENCES agent_reminders_v1(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_reminder_followup_state_v2(occurrence_id BIGINT PRIMARY KEY,owner_user_id INT UNSIGNED NOT NULL,reminder_id BIGINT UNSIGNED NOT NULL,wake_at VARCHAR(20) NOT NULL,next_epoch BIGINT NOT NULL,attempts INT NOT NULL DEFAULT 0,FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE,FOREIGN KEY(reminder_id) REFERENCES agent_reminders_v1(id) ON DELETE CASCADE)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_reminder_worker_health_v2(worker_key VARCHAR(40) PRIMARY KEY,observed_epoch BIGINT NOT NULL,succeeded INT NOT NULL)$tail");
    foreach(['agent_reminder_delivery_events_v2'=>['owner_history'=>'owner_user_id,reminder_id,created_epoch,event_ref'],'agent_reminder_followup_state_v2'=>['due'=>'next_epoch,occurrence_id']] as $table=>$indexes)foreach($indexes as $suffix=>$columns){
        $name=$table.'_'.$suffix;
        if($tail==='')$pdo->exec("CREATE INDEX IF NOT EXISTS $name ON $table($columns)");
        else{ $q=$pdo->query("SHOW INDEX FROM $table WHERE Key_name='$name'");if(!$q->fetch())$pdo->exec("CREATE INDEX $name ON $table($columns)"); }
    }
}
function vp3_task_daily_ready_v2(): bool
{
    foreach(['agent_reminder_followup_rules_v2','agent_reminder_delivery_events_v2','agent_reminder_followup_state_v2','agent_reminder_worker_health_v2'] as $t)if(!table_exists($t))return false;
    return true;
}
function vp3_task_daily_row_v2(PDO $pdo,string $sql,array $args): ?array
{ $q=$pdo->prepare($sql);$q->execute($args);return $q->fetch(PDO::FETCH_ASSOC)?:null; }
function vp3_task_daily_rule_v2(PDO $pdo,int $owner,int $rid): array
{
    $r=vp3_task_daily_ready_v2()?vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_followup_rules_v2 WHERE owner_user_id=? AND reminder_id=?',[$owner,$rid]):null;
    return $r?:['enabled'=>0,'delay_minutes'=>60,'max_attempts'=>2,'quiet_start'=>'22:00','quiet_end'=>'08:00','revision'=>0];
}
/** Date-only deadlines are local dates. Timestamps are converted, never sliced. */
function vp3_task_daily_day_v2(mixed $value,string $zone): ?string
{
    if(!is_string($value)||$value==='')return null;
    if(!preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:$|T)/D',$value,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return null;
    if(strlen($value)===10)return $value;
    if(!preg_match('/\AT(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/D',substr($value,10)))return null;
    try{$d=new DateTimeImmutable($value);return $d->setTimezone(new DateTimeZone($zone))->format('Y-m-d');}catch(Exception){return null;}
}
function vp3_task_daily_matches_v2(PDO $pdo,array $r,string $view,string $zone,DateTimeImmutable $now): bool
{
    if($view==='all')return true;
    if($r['archived_at']!==null||in_array($r['status'],['completed','cancelled','finished'],true))return false;
    $today=$now->setTimezone(new DateTimeZone($zone))->format('Y-m-d');$days=[];
    if($r['kind']==='task'&&($day=vp3_task_daily_day_v2($r['due_at'],$zone)))$days[]=$day;
    $reminder=$r['reminder']??null;
    if($reminder&&$reminder['status']==='active'){
        if($day=vp3_task_daily_day_v2($reminder['next_at']??null,$zone))$days[]=$day;
        $q=$pdo->prepare("SELECT wake_at FROM agent_reminder_occurrences_v1 WHERE reminder_id=? AND owner_user_id=? AND status='pending'".reminder_current_alert_sql_v1('agent_reminder_occurrences_v1')." ORDER BY wake_at LIMIT 1" );$q->execute([(int)$reminder['id'],(int)$reminder['owner_user_id']]);
        if($day=vp3_task_daily_day_v2($q->fetchColumn(),$zone))$days[]=$day;
    }
    sort($days);$day=$days[0]??null;
    return match($view){'today'=>$day===$today||($day===null&&$r['kind']==='task'&&$r['priority_rating']===10),'overdue'=>$day!==null&&$day<$today,'upcoming'=>$day!==null&&$day>$today,default=>false};
}
function vp3_task_daily_agent_v2(PDO $pdo,array $r): int
{
    $link=vp3_task_daily_row_v2($pdo,'SELECT agent_scope_id FROM agent_task_reminder_links_v1 WHERE owner_user_id=? AND reminder_id=?',[(int)$r['owner_user_id'],(int)$r['id']]);
    if($link)return (int)$link['agent_scope_id'];
    $c=vp3_task_daily_row_v2($pdo,'SELECT user_agent_id FROM chat_conversations WHERE user_id=? AND id=?',[(int)$r['owner_user_id'],(int)$r['conversation_id']]);return (int)($c['user_agent_id']??0);
}
/** Used by the worker as well as the UI; recheck current account and source policy. */
function vp3_task_daily_source_v2(PDO $pdo,array $r,int $agent): bool
{
    if($r['status']!=='active'||!empty($r['followup_action_id'])||!empty($r['research_origin_json'])||!vp3_task_controls_reminder_current_v1($pdo,$r))return false;
    $u=vp3_task_daily_row_v2($pdo,'SELECT * FROM users WHERE id=?',[(int)$r['owner_user_id']]);if(!$u||!$u['is_active'])return false;
    $p=$agent?['kind'=>'user_agent','owner_user_id'=>(int)$u['id'],'agent_id'=>$agent]:['kind'=>'system','agent_id'=>0];
    if($agent&&function_exists('user_agent_get_v236')){ $a=user_agent_get_v236($pdo,(int)$u['id'],$agent);if(!$a||empty($a['is_active']))return false; }
    if(!has_permission('account.access',$u)||!has_permission('chat.access',$u)||!personal_capability_has_v242('agent_brain.access',$u))return false;
    if(!reminder_initiative_agent_visible_v1($pdo,$r,$p))return false;
    return vp3_task_daily_agent_v2($pdo,$r)===$agent;
}
function vp3_task_daily_event_current_v2(PDO $pdo,array $e,bool $strict=true,?int $epoch=null): bool
{
    $r=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminders_v1 WHERE owner_user_id=? AND id=?',[(int)$e['owner_user_id'],(int)$e['reminder_id']]);
    if(!$r||!vp3_task_daily_source_v2($pdo,$r,(int)$e['agent_scope_id'])||($strict&&(int)$r['revision']!==(int)$e['reminder_revision']))return false;
    if((int)$e['acknowledged_epoch']>0)return false;
    if((int)$e['occurrence_id']>0){
        $o=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_occurrences_v1 WHERE owner_user_id=? AND reminder_id=? AND id=?'.reminder_current_alert_sql_v1('agent_reminder_occurrences_v1'),[(int)$e['owner_user_id'],(int)$e['reminder_id'],(int)$e['occurrence_id']]);
        if(!$o||$o['status']!=='pending'||$o['wake_at']!==$e['wake_at'])return false;
        $q=$pdo->prepare('SELECT 1 FROM agent_reminder_delivery_events_v2 WHERE owner_user_id=? AND occurrence_id=? AND wake_at=? AND acknowledged_epoch>0 LIMIT 1');$q->execute([(int)$e['owner_user_id'],(int)$e['occurrence_id'],$e['wake_at']]);if($q->fetchColumn())return false;
    }
    if($strict&&$e['kind']==='followup'){$epoch??=time();$rule=vp3_task_daily_rule_v2($pdo,(int)$e['owner_user_id'],(int)$e['reminder_id']);if(!(int)$rule['enabled']||(int)$e['sequence_number']>(int)$rule['max_attempts']||vp3_task_daily_quiet_until_v2($rule,$r['timezone'],new DateTimeImmutable('@'.$epoch))>$epoch)return false;}
    return true;
}
function vp3_task_daily_quiet_until_v2(array $rule,string $zone,DateTimeImmutable $now): int
{
    $start=$rule['quiet_start'];$end=$rule['quiet_end'];if($start===$end)return $now->getTimestamp();
    $local=$now->setTimezone(new DateTimeZone($zone));$clock=$local->format('H:i');
    $quiet=$start<$end?($clock>=$start&&$clock<$end):($clock>=$start||$clock<$end);if(!$quiet)return $now->getTimestamp();
    $date=$local->format('Y-m-d');if($start>$end&&$clock>=$start)$date=$local->modify('+1 day')->format('Y-m-d');
    return (new DateTimeImmutable($date.'T'.$end.':00',new DateTimeZone($zone)))->getTimestamp();
}
function vp3_task_daily_event_v2(PDO $pdo,array $r,array $o,string $kind,int $sequence,DateTimeImmutable $now,?int $mid,?int $nid,string $unique=''): array
{
    $owner=(int)$r['owner_user_id'];$wake=(string)($o['wake_at']??'');$oid=(int)($o['id']??0);
    $key=hash('sha256',json_encode([$owner,(int)$r['id'],$oid,$wake,$kind,$sequence,$unique],JSON_THROW_ON_ERROR));
    if($old=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE dedupe_key=?',[$key]))return $old;
    $ref=bin2hex(random_bytes(16));$agent=vp3_task_daily_agent_v2($pdo,$r);
    $pdo->prepare('INSERT INTO agent_reminder_delivery_events_v2(event_ref,owner_user_id,agent_scope_id,reminder_id,occurrence_id,wake_at,kind,sequence_number,dedupe_key,reminder_revision,created_epoch,message_id,notification_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$ref,$owner,$agent,(int)$r['id'],$oid,$wake,$kind,$sequence,$key,(int)$r['revision'],$now->getTimestamp(),$mid,$nid]);
    $e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE event_ref=?',[$ref]);
    // Chat-only and test reminders stay on their selected surfaces.
    if($nid&&in_array($kind,['due','followup'],true)&&table_exists('vp3_main_pending_v2')){
        require_once __DIR__.'/main-feed-push-sources-v2.php';
        vp3_main_queue_v2($pdo,$owner,'reminder',$ref,$now->getTimestamp());
    }
    vp3_task_daily_push_v2($pdo,$e,$now->getTimestamp());
    return $e;
}
/** Retire only outstanding destinations. Accepted and uncertain attempts keep their receipts. */
function vp3_task_daily_retire_v2(PDO $pdo,int $owner,int $reminder,?int $occurrence,int $at): void
{
    $args=[$owner,$reminder];
    $where='owner_user_id=? AND reminder_id=?';
    if($occurrence!==null)$args[]=$occurrence;
    $ids="SELECT id FROM agent_reminder_occurrences_v1 WHERE $where".($occurrence===null?'':' AND id=?');
    $pdo->prepare("UPDATE notifications SET is_read=1 WHERE user_id=? AND source_type='personal_reminder' AND source_id IN ($ids)")
        ->execute([$owner,...$args]);
    if(!vp3_task_daily_ready_v2())return;
    $where.=$occurrence===null?' AND occurrence_id>0':' AND occurrence_id=?';
    $pdo->prepare("DELETE FROM agent_reminder_followup_state_v2 WHERE $where")->execute($args);
    $refs="SELECT event_ref FROM agent_reminder_delivery_events_v2 WHERE $where";
    if(table_exists('vp3_main_pending_v2')){
        $pdo->prepare("DELETE FROM vp3_main_pending_v2 WHERE kind='reminder' AND source_ref IN ($refs)")->execute($args);
    }
    if(table_exists('vp3_phone_push_outbox_v1')){
        require_once __DIR__.'/phone-push-delivery-v1.php';
        vp3_phone_push_delivery_cancel_where_v1($pdo,
            "owner_user_id=? AND source_type='task_reminder' AND source_id IN ($refs) AND state IN ('queued','retry','claimed')",
            [$owner,...$args],$at,'source_unavailable');
    }
}
function vp3_task_daily_seed_v2(PDO $pdo,array $r,array $o,DateTimeImmutable $now): void
{
    $old=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_followup_state_v2 WHERE occurrence_id=?',[(int)$o['id']]);$rule=vp3_task_daily_rule_v2($pdo,(int)$r['owner_user_id'],(int)$r['id']);
    $next=$now->getTimestamp()+60*(int)$rule['delay_minutes'];
    if(!$old)$pdo->prepare('INSERT INTO agent_reminder_followup_state_v2(occurrence_id,owner_user_id,reminder_id,wake_at,next_epoch) VALUES(?,?,?,?,?)')->execute([(int)$o['id'],(int)$r['owner_user_id'],(int)$r['id'],$o['wake_at'],$next]);
    elseif($old['wake_at']!==$o['wake_at'])$pdo->prepare('UPDATE agent_reminder_followup_state_v2 SET wake_at=?,next_epoch=?,attempts=0 WHERE occurrence_id=?')->execute([$o['wake_at'],$next,(int)$o['id']]);
}
/** Save to the established Chat and notification ledgers in the source transaction. */
function vp3_task_daily_emit_v2(PDO $pdo,array $r,?array $o,string $kind,int $sequence,DateTimeImmutable $now,string $unique=''): array
{
    $text=($kind==='test'?'Test reminder: ':($kind==='followup'?'Follow-up: ':'Reminder: ')).$r['title'];$mid=null;$nid=null;
    if($o)$text.=' · '.reminder_date_label_v1($o['scheduled_at'],$r['timezone']);
    if(in_array($r['delivery'],['notification','both'],true)){
        $pdo->prepare('INSERT INTO notifications(user_id,type,title,body,target_url,source_type,source_id,created_at) VALUES(?,?,?,?,?,?,?,?)')->execute([(int)$r['owner_user_id'],'personal_reminder',mb_substr($text,0,180),mb_substr($text,0,500),url('/chat.php'),$kind==='test'?'personal_reminder_test':'personal_reminder',(int)($o['id']??0),$now->format('Y-m-d H:i:s')]);$nid=(int)$pdo->lastInsertId();
    }
    if(in_array($r['delivery'],['chat','both'],true)&&(int)$r['conversation_id']>0){
        $q=$pdo->prepare('SELECT 1 FROM chat_conversations WHERE id=? AND user_id=?');$q->execute([(int)$r['conversation_id'],(int)$r['owner_user_id']]);
        if($q->fetchColumn()){
            $ctx=$o?['reminder'=>['id'=>(int)$r['id'],'occurrence_id'=>(int)$o['id'],'scheduled_at'=>$o['scheduled_at']]]:['task_reminder_test_v2'=>true];
            $pdo->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json) VALUES(?,NULL,'assistant',?,?)")->execute([(int)$r['conversation_id'],$text,json_encode($ctx,JSON_THROW_ON_ERROR)]);$mid=(int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=?')->execute([$now->format('Y-m-d H:i:s'),(int)$r['conversation_id']]);
        }
    }
    if(!$mid&&!$nid)throw new RuntimeException('No reminder delivery destination is available.',409);
    $e=vp3_task_daily_event_v2($pdo,$r,$o??[],$kind,$sequence,$now,$mid,$nid,$unique);
    if($o)$pdo->prepare('UPDATE agent_reminder_occurrences_v1 SET message_id=COALESCE(?,message_id),notification_id=COALESCE(?,notification_id) WHERE id=?')->execute([$mid,$nid,(int)$o['id']]);
    return $e;
}
function vp3_task_daily_followup_tick_v2(PDO $pdo,?int $owner,DateTimeImmutable $now,int $limit): int
{
    if(!vp3_task_daily_ready_v2())return 0;$epoch=$now->getTimestamp();$count=0;
    $sql='SELECT s.* FROM agent_reminder_followup_state_v2 s JOIN agent_reminder_followup_rules_v2 f ON f.reminder_id=s.reminder_id AND f.owner_user_id=s.owner_user_id WHERE f.enabled=1 AND s.attempts<f.max_attempts AND s.next_epoch<=?'.($owner!==null?' AND s.owner_user_id=?':'').' ORDER BY s.next_epoch,s.occurrence_id LIMIT '.max(1,min(200,$limit));
    $q=$pdo->prepare($sql);$q->execute($owner!==null?[$epoch,$owner]:[$epoch]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $candidate){$pdo->beginTransaction();try{
        if(!reminder_owner_lock_v1($pdo,(int)$candidate['owner_user_id'])){$pdo->commit();continue;}
        $s=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_followup_state_v2 WHERE occurrence_id=?',[(int)$candidate['occurrence_id']]);
        if(!$s){$pdo->commit();continue;}
        $r=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminders_v1 WHERE id=? AND owner_user_id=?',[(int)$s['reminder_id'],(int)$s['owner_user_id']]);$rule=vp3_task_daily_rule_v2($pdo,(int)$s['owner_user_id'],(int)$s['reminder_id']);
        if(!(int)$rule['enabled']||(int)$s['attempts']>=(int)$rule['max_attempts']||(int)$s['next_epoch']>$epoch){$pdo->commit();continue;}
        $o=vp3_task_daily_row_v2($pdo,"SELECT * FROM agent_reminder_occurrences_v1 WHERE reminder_id=? AND owner_user_id=? AND status='pending'".reminder_current_alert_sql_v1('agent_reminder_occurrences_v1')." ORDER BY scheduled_at DESC,id DESC LIMIT 1" ,[(int)$s['reminder_id'],(int)$s['owner_user_id']]);
        $e=$r?['owner_user_id'=>$s['owner_user_id'],'agent_scope_id'=>vp3_task_daily_agent_v2($pdo,$r),'reminder_id'=>$s['reminder_id'],'reminder_revision'=>$r['revision'],'occurrence_id'=>$s['occurrence_id'],'wake_at'=>$s['wake_at'],'acknowledged_epoch'=>0,'kind'=>'due']:null;
        if(!$r||!$o||(int)$o['id']!==(int)$s['occurrence_id']||$o['notified_at']===null||!vp3_task_daily_event_current_v2($pdo,$e,false)){$pdo->prepare('DELETE FROM agent_reminder_followup_state_v2 WHERE occurrence_id=?')->execute([(int)$s['occurrence_id']]);$pdo->commit();continue;}
        $quiet=vp3_task_daily_quiet_until_v2($rule,$r['timezone'],$now);
        if($quiet>$epoch){$pdo->prepare('UPDATE agent_reminder_followup_state_v2 SET next_epoch=? WHERE occurrence_id=?')->execute([$quiet,(int)$s['occurrence_id']]);$pdo->commit();continue;}
        vp3_task_daily_emit_v2($pdo,$r,$o,'followup',(int)$s['attempts']+1,$now);
        $pdo->prepare('UPDATE agent_reminder_followup_state_v2 SET attempts=attempts+1,next_epoch=? WHERE occurrence_id=?')->execute([$epoch+60*(int)$rule['delay_minutes'],(int)$s['occurrence_id']]);$pdo->commit();$count++;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}}
    return $count;
}
function vp3_task_daily_heartbeat_v2(PDO $pdo,int $epoch,bool $ok): void
{
    if(PHP_SAPI!=='cli'||!vp3_task_daily_ready_v2())return;
    $r=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_worker_health_v2 WHERE worker_key=?',['reminders']);
    if(!$r)$pdo->prepare('INSERT INTO agent_reminder_worker_health_v2(worker_key,observed_epoch,succeeded) VALUES(?,?,?)')->execute(['reminders',$epoch,(int)$ok]);
    elseif((int)$r['observed_epoch']<=$epoch)$pdo->prepare('UPDATE agent_reminder_worker_health_v2 SET observed_epoch=?,succeeded=? WHERE worker_key=?')->execute([$epoch,(int)$ok,'reminders']);
}
/** Source hook for the existing encrypted phone outbox. Pairing alone grants nothing. */
function vp3_task_daily_push_target_v2(PDO $pdo,array $d,array $source,int $now): ?array
{
    if(!vp3_task_daily_ready_v2()||($source['type']??'')!=='task_reminder')return null;
    $e=vp3_task_daily_row_v2($pdo,'SELECT * FROM agent_reminder_delivery_events_v2 WHERE owner_user_id=? AND event_ref=?',[(int)$d['owner_user_id'],(string)($source['id']??'')]);
    if(!$e||(int)$e['dispatch_revision']!==($source['revision']??0)||!vp3_task_daily_event_current_v2($pdo,$e,true,$now))return null;
    require_once __DIR__.'/phone-agent-workspace-v1.php';
    if(!vp3_phone_agent_workspace_ready_v1($pdo))return null;
    try{
        $owner=(int)$d['owner_user_id'];$u=vp3_phone_agent_workspace_user_v1($pdo,$owner);$g=vp3_phone_agent_workspace_enrollment_v1($pdo,$owner,$d['id']);
        $live=vp3_task_daily_row_v2($pdo,'SELECT * FROM vp3_phone_devices_v1 WHERE owner_user_id=? AND id=?',[$owner,$d['id']]);
        if(!$g||!$live||$live['device_status']!=='approved'||(int)$live['expires_at']<=$now||!hash_equals($live['token_hash'],$d['token_hash'])||!(int)$g['enabled']||!(int)$g['notifications_enabled']
            ||!hash_equals($g['credential_hash'],$live['token_hash'])||!hash_equals($g['owner_fingerprint'],hash('sha256',$owner.':'.(string)($u['password_hash']??'')))
            ||(int)$g['selected_agent_id']!==(int)$e['agent_scope_id']||(int)$g['notifications_since_epoch']>(int)$e['created_epoch']||($source['grant_id']??'')!==$g['grant_id'])return null;
        $agent=vp3_phone_agent_workspace_agent_v1($pdo,$owner,(int)$g['selected_agent_id']);vp3_phone_agent_workspace_chat_v1($pdo,$owner,$agent['id'],(int)$g['conversation_id']);
        return ['tab'=>'reminder','reminder_ref'=>$e['event_ref']];
    }catch(RuntimeException|DomainException $error){if($error instanceof PDOException)throw $error;return null;}
}
function vp3_task_daily_push_v2(PDO $pdo,array $e,int $now): void
{
    if(!function_exists('vp3_phone_push_event_enqueue_v1')||!table_exists('vp3_phone_agent_enrollments_v1')||!function_exists('vp3_phone_push_delivery_ready_v1')||!vp3_phone_push_delivery_ready_v1($pdo))return;
    $q=$pdo->prepare('SELECT d.*,g.grant_id FROM vp3_phone_devices_v1 d JOIN vp3_phone_agent_enrollments_v1 g ON g.owner_user_id=d.owner_user_id AND g.device_id=d.id WHERE d.owner_user_id=? AND g.selected_agent_id=? AND g.enabled=1 AND g.notifications_enabled=1 ORDER BY d.id LIMIT 20');$q->execute([(int)$e['owner_user_id'],(int)$e['agent_scope_id']]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $d){$source=['type'=>'task_reminder','id'=>$e['event_ref'],'revision'=>(int)$e['dispatch_revision'],'grant_id'=>$d['grant_id'],'expires_epoch'=>$now+3600];
        if(!vp3_task_daily_push_target_v2($pdo,$d,$source,$now))continue;
        $out=vp3_phone_push_event_enqueue_v1($pdo,$d,$source,$now);if(!empty($out['state']))$pdo->prepare('UPDATE agent_reminder_delivery_events_v2 SET transport_state=? WHERE event_ref=?')->execute([$out['state'],$e['event_ref']]);
    }
}
/** Persist only observed transport facts before bounded outbox housekeeping. */
function vp3_task_daily_observe_push_v2(PDO $pdo,array $e): void
{
    if(($e['source_type']??'')!=='task_reminder'||!vp3_task_daily_ready_v2())return;
    $pdo->prepare('UPDATE agent_reminder_delivery_events_v2 SET push_accepted_epoch=CASE WHEN push_accepted_epoch<? THEN ? ELSE push_accepted_epoch END,displayed_epoch=CASE WHEN displayed_epoch<? THEN ? ELSE displayed_epoch END,opened_epoch=CASE WHEN opened_epoch<? THEN ? ELSE opened_epoch END,push_attempts=CASE WHEN push_attempts<? THEN ? ELSE push_attempts END,transport_state=CASE WHEN dispatch_revision=? THEN ? ELSE transport_state END,last_push_code=CASE WHEN dispatch_revision=? THEN ? ELSE last_push_code END WHERE owner_user_id=? AND event_ref=?')->execute([(int)$e['provider_accepted_epoch'],(int)$e['provider_accepted_epoch'],(int)$e['client_observed_epoch'],(int)$e['client_observed_epoch'],(int)$e['opened_epoch'],(int)$e['opened_epoch'],(int)$e['attempts'],(int)$e['attempts'],(int)$e['source_revision'],$e['state'],(int)$e['source_revision'],$e['last_code'],(int)$e['owner_user_id'],$e['source_id']]);
}
