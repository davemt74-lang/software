<?php
declare(strict_types=1);

require_once __DIR__.'/fitness-chat-v28.php';
require_once __DIR__.'/agent-specialist-runtime-v1.php';

// Settings installs only. Incoming reports and scheduled reads must not run DDL.
// A grant rotation also removes the subscription. Keep workout data exclusively
// in the existing report store, even after a follow-up has reached Main Feed.
function vp3_fit_follow_install_v28(PDO $db):void
{
    if ($db->inTransaction()) throw new LogicException('Install follow-ups outside transactions.');
    vp3_nutrition_install_v29($db);
    if (schema_metadata_table_exists($db,'vp3_fit_follow_v28') && schema_metadata_table_exists($db,'vp3_fit_post_v28')) return;
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $index=$mysql?', INDEX idx_fit_follow_due_v28(next_check,owner_id)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_fit_follow_v28 (
        owner_id INT UNSIGNED PRIMARY KEY, policy_stamp CHAR(64) NOT NULL, revision CHAR(32) NOT NULL,
        after_start BIGINT NOT NULL, weekly_start BIGINT NOT NULL, zone_name VARCHAR(80) NOT NULL,
        weekday_no INT NOT NULL, clock_time CHAR(5) NOT NULL, next_check BIGINT NOT NULL,
        FOREIGN KEY(owner_id) REFERENCES vp3_fit_consent_v1(owner_id) ON DELETE CASCADE".$index.")".$suffix);
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_fit_post_v28 (
        owner_id INT UNSIGNED NOT NULL, post_key VARCHAR(75) NOT NULL, policy_stamp CHAR(64) NOT NULL,
        message_id BIGINT NOT NULL, posted_at BIGINT NOT NULL, week_end VARCHAR(10) NOT NULL,
        zone_name VARCHAR(80) NOT NULL, PRIMARY KEY(owner_id,post_key), UNIQUE(owner_id,message_id),
        FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)".$suffix);
}

function vp3_fit_follow_settings_v28(PDO $db,int $owner,bool $lock=false):array
{
    $q=$db->prepare('SELECT * FROM vp3_fit_follow_v28 WHERE owner_id=?'.($lock?vp3_specialist_management_lock_v1($db):''));
    $q->execute([$owner]);
    return $q->fetch(PDO::FETCH_ASSOC)?:[];
}

// A posting requires all four choices: reports, proactive specialist review,
// Initiative on this owner's private Main Feed and the explicit subscription.
function vp3_fit_follow_scope_v28(PDO $db,array $user,int $now,bool $nutrition=false):?array
{
    if (!vp3_fitness_private_v2($user)||vp3_fit_access_v1($db,$user)!=='available') return null;
    $owner=(int)$user['id'];
    $grant=$nutrition?vp3_nutrition_grant_v29($db,$owner,$db->inTransaction()):vp3_fit_approval_v1($db,$owner,$db->inTransaction());
    if (!$grant) return null;
    $state=vp3_specialist_runtime_access_v1($db,$user,'fitness',true);
    if (empty($state['allowed'])||empty($state['ready'])) return null;
    $feed=vp3_main_feed_v1($db,$owner,false);
    if (!$feed || !vp3_fit_private_chat_v28($db,$user,$feed['agent_id'],$feed['conversation_id'],$db->inTransaction())) return null;
    require_once __DIR__.'/agent-initiative-v1.php';
    require_once __DIR__.'/agent-owner-decisions-v6.php';
    $policy=vp3_initiative_policy_v1($user,$feed['agent_id']);
    if (empty($policy['enabled'])||($policy['conversation_id']??null)!==$feed['conversation_id']) return null;
    vp3_initiative_checked_access_v1($db,$user,$policy);
    $quiet=schema_metadata_table_exists($db,'vp3_owner_quiet_v6') &&
        vp3_owner_quiet_v6($db,vp3_role_scope_v3($user,$policy),$now)['active'];
    $stamp=hash('sha256',json_encode([$owner,$grant,vp3_specialist_runtime_stamp_v1($state),$feed,$policy['revision']],JSON_THROW_ON_ERROR));
    return $feed+['grant'=>$grant,'stamp'=>$stamp,'quiet'=>$quiet];
}

function vp3_fit_follow_save_v28(PDO $db,array $user,array $input,int $now):bool
{
    if (!vp3_fitness_private_v2($user)) return false;
    $owner=(int)$user['id'];
    $after=($input['after_workout']??null)==='1';
    $weekly=($input['weekly']??null)==='1';
    $zone=$input['zone']??'UTC';
    $day=$input['day']??'1';
    $clock=$input['clock']??'09:00';
    if (($after||$weekly) && (!is_string($zone)||!in_array($zone,DateTimeZone::listIdentifiers(),true)
        || !is_string($day)||!preg_match('/^[1-7]$/D',$day)||!is_string($clock)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$clock))) return false;
    $db->beginTransaction();
    try {
        $scope=($after||$weekly)?vp3_fit_follow_scope_v28($db,$user,$now):null;
        $grant=vp3_fit_approval_v1($db,$owner,true);
        $old=vp3_fit_follow_settings_v28($db,$owner,true);
        if (!($grant && vp3_fit_revision_v1($owner,$grant)===($input['fitness_revision']??null)
            && ($old['revision']??'')===($input['follow_revision']??null)
            && (!($after||$weekly)||($scope && $scope['stamp']===($input['policy_stamp']??null))))) {
            $db->rollBack();
            return false;
        }
        $db->prepare('DELETE FROM vp3_fit_follow_v28 WHERE owner_id=?')->execute([$owner]);
        if ($scope) {
            if (($old['policy_stamp']??null)!==$scope['stamp']) $old=[];
            $db->prepare('INSERT INTO vp3_fit_follow_v28(owner_id,policy_stamp,revision,after_start,weekly_start,zone_name,weekday_no,clock_time,next_check)
                VALUES(?,?,?,?,?,?,?,?,?)')->execute([$owner,$scope['stamp'],bin2hex(random_bytes(16)),
                $after?((int)($old['after_start']??0)?:$now):0, $weekly?$now:0,$zone,(int)$day,$clock,$now]);
        }
        $db->commit();
        return true;
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// Weekly delivery uses a full local seven-day interval, excluding today's
// partial day. A late worker may catch up, but never for a pre-opt-in period.
function vp3_fit_week_v28(array $s,int $now):?DateTimeImmutable
{
    if (!(int)$s['weekly_start']) return null;
    $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($s['zone_name']));
    $days=((int)$today->format('N')-(int)$s['weekday_no']+7)%7;
    $due=$today->modify("-$days days")->setTime((int)substr($s['clock_time'],0,2),(int)substr($s['clock_time'],3));
    if ($due>$today) $due=$due->modify('-7 days');
    if ($due->getTimestamp()<(int)$s['weekly_start']) return null;
    return $due->setTime(0,0);
}

function vp3_fit_post_text_v28(PDO $db,array $user,array $scope,array $post):string
{
    if (!hash_equals($scope['stamp'],$post['policy_stamp'])) return '';
    if (str_starts_with($post['post_key'],'diet-')) {
        if (empty($scope['nutrition'])) return '';
        $days=vp3_nutrition_days_v29($db,$user,$scope['grant'],$post['week_end'],1);
        return $days?"Fitness Specialist · Daily nutrition\n\n".implode("\n\n",vp3_nutrition_lines_v29($days,1)):'';
    }
    if ($post['week_end']!=='') {
        $until=new DateTimeImmutable($post['week_end'],new DateTimeZone($post['zone_name']));
        $p=vp3_fit_progress_v1($db,$user,$until);
        if (!$p) return '';
        return "Fitness Specialist · Weekly review\n\n".implode("\n\n",vp3_fit_review_lines_v28($p))
            ."\n\nPreview your next routine in Fitness ".VP3_FIT_PLAN_REVIEW_V28;
    }
    $q=$db->prepare('SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=? AND session_ref=?');
    $q->execute([(int)$user['id'],$post['post_key']]);
    $report=vp3_fit_visible23((string)$q->fetchColumn(),$scope['grant']);
    if (!$report) return '';
    $when=(new DateTimeImmutable('@'.$report['started']))->setTimezone(new DateTimeZone($post['zone_name']));
    $lines=['Fitness Specialist · '.$when->format('M j, Y H:i T'),
        "You shared {$report['seconds']} tracked seconds."];
    $moves=array_column($report['moves'],1,0);
    if (($moves['Unclassified']??0)>0) $lines[]=$moves['Unclassified'].' seconds were unclassified. Check visibility before your next workout.';
    unset($moves['Unclassified'],$moves['Other']);
    arsort($moves);$lead=array_key_first($moves);
    if ($lead && $moves[$lead]>0) $lines[]="$lead accounted for {$moves[$lead]} seconds.";
    if (isset($report['details'])) $lines=array_merge($lines,vp3_fit_compare23($db,$user,$report));
    $lines[]='Preview a routine in Fitness '.VP3_FIT_PLAN_REVIEW_V28;
    return implode("\n\n",$lines);
}

// Reserve and post in one transaction. Main Feed stores no report text.
// A browser can only project a note while its exact private grant is current.
function vp3_fit_post_once_v28(PDO $db,array $user,array $scope,string $key,string $weekEnd,string $zone,int $now):int
{
    if (!$db->inTransaction()) throw new LogicException('Expected an owner transaction.');
    $owner=(int)$user['id'];
    $q=$db->prepare('SELECT 1 FROM vp3_fit_post_v28 WHERE owner_id=? AND post_key=?');
    $q->execute([$owner,$key]);
    if ($q->fetchColumn()) return 0;
    $post=['post_key'=>$key,'week_end'=>$weekEnd,'zone_name'=>$zone,'policy_stamp'=>$scope['stamp']];
    if (!vp3_fit_post_text_v28($db,$user,$scope,$post)) return 0;
    $context=json_encode(['source'=>'fitness_followup_v28','skip_brain_archive'=>true],JSON_THROW_ON_ERROR);
    $time=gmdate('Y-m-d H:i:s',$now);
    $db->prepare("INSERT INTO chat_messages(conversation_id,user_id,role,message,context_json,created_at)
        VALUES(?,NULL,'assistant',?,?,?)")->execute([$scope['conversation_id'],'Private review · Open Main Feed to check current access.',$context,$time]);
    $message=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO vp3_fit_post_v28(owner_id,post_key,policy_stamp,message_id,posted_at,week_end,zone_name)
        VALUES(?,?,?,?,?,?,?)')->execute([$owner,$key,$scope['stamp'],$message,$now,$weekEnd,$zone]);
    $db->prepare('UPDATE chat_conversations SET updated_at=? WHERE id=? AND user_id=?')->execute([$time,$scope['conversation_id'],$owner]);
    return 1;
}

function vp3_fit_follow_user_v28(PDO $db,int $owner,int $now):int
{
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT * FROM users WHERE id=? AND is_active=1'.vp3_specialist_management_lock_v1($db));
        $q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);
        if ($user && function_exists('user_account_types_for_user_id')) $user['roles']=user_account_types_for_user_id($owner,(string)($user['role']??''));
        $scope=$user?vp3_fit_follow_scope_v28($db,$user,$now):null;
        $s=vp3_fit_follow_settings_v28($db,$owner,true);
        $count=0;
        if ($s && (int)$s['next_check']<=$now) {
            if (!$scope||!hash_equals($s['policy_stamp'],$scope['stamp'])) {
                $db->prepare('DELETE FROM vp3_fit_follow_v28 WHERE owner_id=?')->execute([$owner]);
            } elseif (!$scope['quiet']) {
                // A missed after-workout alert should not resurface weeks later.
                if ((int)$s['after_start']) {
                    $q=$db->prepare('SELECT r.session_ref FROM vp3_fit_reports_v1 r WHERE r.owner_id=? AND r.started BETWEEN ? AND ?
                        AND NOT EXISTS (SELECT 1 FROM vp3_fit_post_v28 p WHERE p.owner_id=r.owner_id AND p.post_key=r.session_ref)
                        ORDER BY r.started,r.session_ref LIMIT 3');
                    $q->execute([$owner,max($now-172800,(int)$s['after_start']),$now]);
                    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $key) $count+=vp3_fit_post_once_v28($db,$user,$scope,$key,'',$s['zone_name'],$now);
                }
                if ($end=vp3_fit_week_v28($s,$now)) {
                    $count+=vp3_fit_post_once_v28($db,$user,$scope,'week-'.$end->format('o-W'),$end->format('Y-m-d'),$s['zone_name'],$now);
                }
            }
        }
        $db->commit();
        return $count;
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function vp3_fit_follow_tick_v28(PDO $db,int $limit,int $now):array
{
    $out=['processed'=>0,'failed'=>0];
    if ($db->inTransaction()||!schema_metadata_table_exists($db,'vp3_fit_follow_v28')) return $out;
    $q=$db->prepare('SELECT owner_id FROM vp3_fit_follow_v28 WHERE next_check<=? ORDER BY next_check,owner_id LIMIT '.min(50,max(1,$limit)));
    $q->execute([$now]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
        try {
            $out['processed']+=vp3_fit_follow_user_v28($db,(int)$id,$now);
        } catch(Throwable $e) {
            $out['failed']++;
        }
        // Rotate past a temporarily unavailable owner, without touching a
        // newer schedule. Errors and subsequent workers can safely retry.
        $db->prepare('UPDATE vp3_fit_follow_v28 SET next_check=? WHERE owner_id=? AND next_check<=?')->execute([$now+60,$id,$now]);
    }
    if (vp3_nutrition_ready_v29($db)) {
        $q=$db->prepare('SELECT owner_id FROM vp3_fit_nutrition_v29 WHERE next_check>0 AND next_check<=? ORDER BY next_check,owner_id LIMIT '.min(50,max(1,$limit)));
        $q->execute([$now]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $out['processed']+=vp3_nutrition_tick_v29($db,(int)$id,$now);
            } catch(Throwable $e) {
                $out['failed']++;
            }
            $db->prepare('UPDATE vp3_fit_nutrition_v29 SET next_check=? WHERE owner_id=? AND next_check>0 AND next_check<=?')->execute([$now+60,$id,$now]);
        }
    }
    return $out;
}

function vp3_fit_replay_v28(PDO $db,array $user,int $agent,int $cid,int $message):string
{
    $hidden='This private review is no longer available.';
    try {
        $q=$db->prepare('SELECT * FROM vp3_fit_post_v28 WHERE owner_id=? AND message_id=?');
        $q->execute([(int)$user['id'],$message]);
        $post=$q->fetch(PDO::FETCH_ASSOC);
        if (!$post) return $hidden;
        $scope=str_starts_with($post['post_key'],'diet-')
            ?vp3_nutrition_digest_scope_v29($db,$user,time()):vp3_fit_follow_scope_v28($db,$user,time());
        if (!$scope||$scope['agent_id']!==$agent||$scope['conversation_id']!==$cid) return $hidden;
        return vp3_fit_post_text_v28($db,$user,$scope,$post)?:$hidden;
    } catch(Throwable $e) {return $hidden;}
}

// This explicit personal reminder never copies report data into the calendar,
// creates a coach appointment, or changes the member's notification settings.
function vp3_fit_reminder_v28(PDO $db,array $user,array $input):string
{
    require_once __DIR__.'/agent-reminders-v1.php';
    if (!reminder_ready_v1($db)||($input['reviewed']??null)!=='1' || !in_array($input['repeat']??null,['none','weekly','weekdays','daily'],true))
        throw new InvalidArgumentException('Check your reminder and confirm the time.');
    $owner=(int)$user['id'];
    $now=reminder_now_v1();
    $schedule=['title'=>'Time for your planned workout','delivery'=>'chat','start_local'=>$input['when']??'',
        'timezone'=>$input['zone']??'','recurrence'=>$input['repeat']];
    $checked=reminder_schedule_v1($schedule,$now);
    $due=(new DateTimeImmutable($checked['next_at']))->getTimestamp();
    $db->beginTransaction();
    try {
        if (!reminder_owner_lock_v1($db,$owner)) throw new RuntimeException('Account unavailable.');
        $scope=vp3_fit_follow_scope_v28($db,$user,$due);
        if (!$scope||$scope['stamp']!==($input['policy_stamp']??null)||
            vp3_fit_revision_v1($owner,$scope['grant'])!==($input['fitness_revision']??null)) throw new RuntimeException('Access changed.');
        if ($scope['quiet']) throw new InvalidArgumentException('The first reminder is during quiet hours. Pick another time.');
        if (schema_metadata_table_exists($db,'user_calendar_events')) {
            require_once __DIR__.'/user-calendar-v1300.php';
            $overlap=user_calendar_events_v1300($db,$user,gmdate('Y-m-d H:i:s',$due),gmdate('Y-m-d H:i:s',$due+60),false,true);
            if ($overlap) throw new InvalidArgumentException('A personal calendar event overlaps this start. Choose another time.');
        }
        $q=$db->prepare("SELECT id FROM agent_reminders_v1 WHERE owner_user_id=? AND status='active' AND title=? AND next_at=?");
        $q->execute([$owner,$checked['title'],$checked['next_at']]);
        if ($q->fetchColumn()) throw new InvalidArgumentException('You already have a workout reminder at this time.');
        $request=json_encode([$checked,$scope['stamp']],JSON_THROW_ON_ERROR);
        $result=reminder_execute_locked_v1($db,$owner,'fitness:'.$scope['conversation_id'],hash('sha256',$request),
            $request,['operation'=>'create','schedule'=>$schedule],[],$scope['conversation_id'],$now,$checked['timezone']);
        $db->commit();
        return $result['answer'];
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// Nutrition has its own opt-in and schedule even for members who never share
// workouts. Reuse the owner, private Main Feed, Initiative and quiet-hour gates.
function vp3_nutrition_schedule_v29(PDO $db,array $user,array $input,int $now):bool
{
    if (!vp3_fitness_private_v2($user)) return false;
    $owner=(int)$user['id'];
    $on=($input['digest']??null)==='1';
    $zone=$input['zone']??'UTC';
    $clock=$input['clock']??'09:00';
    if (!is_string($zone)||!in_array($zone,DateTimeZone::listIdentifiers(),true)
        ||!is_string($clock)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$clock)) return false;
    $db->beginTransaction();
    try {
        $scope=$on?vp3_fit_follow_scope_v28($db,$user,$now,true):null;
        $s=vp3_nutrition_settings_v29($db,$owner,true);
        if (empty($s['approval']) || $s['revision']!==($input['nutrition_revision']??null)
            || ($on && (!$scope || $scope['stamp']!==($input['policy_stamp']??null)))) {
            $db->rollBack();
            return false;
        }
        $db->prepare('UPDATE vp3_fit_nutrition_v29 SET policy_stamp=?,revision=?,digest_start=?,next_check=?,zone_name=?,clock_time=? WHERE owner_id=?')
            ->execute([$scope['stamp']??'',bin2hex(random_bytes(16)),$on?$now:0,$on?$now:0,$zone,$clock,$owner]);
        $db->commit();
        return true;
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function vp3_nutrition_digest_scope_v29(PDO $db,array $user,int $now):?array
{
    $scope=vp3_fit_follow_scope_v28($db,$user,$now,true);
    if (!$scope) return null;
    $s=vp3_nutrition_settings_v29($db,(int)$user['id'],$db->inTransaction());
    if (empty($s['digest_start']) || !hash_equals($scope['stamp'],$s['policy_stamp'])) return null;
    $scope['stamp']=hash('sha256','nutrition|'.$scope['stamp'].'|'.$s['revision']);
    return $scope+['nutrition'=>$s];
}

function vp3_nutrition_tick_v29(PDO $db,int $owner,int $now):int
{
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT * FROM users WHERE id=? AND is_active=1'.vp3_specialist_management_lock_v1($db));
        $q->execute([$owner]);
        $user=$q->fetch(PDO::FETCH_ASSOC);
        if ($user && function_exists('user_account_types_for_user_id')) $user['roles']=user_account_types_for_user_id($owner,(string)($user['role']??''));
        $scope=$user?vp3_nutrition_digest_scope_v29($db,$user,$now):null;
        $count=0;
        if (!$scope) {
            $db->prepare("UPDATE vp3_fit_nutrition_v29 SET digest_start=0,next_check=0,policy_stamp='' WHERE owner_id=?")->execute([$owner]);
        } elseif (!$scope['quiet']) {
            $s=$scope['nutrition'];
            $local=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($s['zone_name']));
            $due=$local->setTime((int)substr($s['clock_time'],0,2),(int)substr($s['clock_time'],3));
            if ($due>$local) $due=$due->modify('-1 day');
            if ($due->getTimestamp()>=(int)$s['digest_start'] && (int)$s['next_check']<=$now) {
                $day=$due->modify('-1 day')->format('Y-m-d');
                $count=vp3_fit_post_once_v28($db,$user,$scope,'diet-'.$day,$day,$s['zone_name'],$now);
            }
        }
        $db->commit();
        return $count;
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
