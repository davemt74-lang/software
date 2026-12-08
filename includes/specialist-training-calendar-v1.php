<?php
declare(strict_types=1);
require_once __DIR__.'/user-calendar-v1300.php';

function vp3_training_calendar_install_v1(PDO $pdo): void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $pdo->exec("CREATE TABLE IF NOT EXISTS specialist_training_planning_v1 (
        event_id BIGINT UNSIGNED PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, stage INTEGER NOT NULL,
        original_start DATETIME NOT NULL, moved_start DATETIME NULL, moved_zone VARCHAR(80) NULL,
        FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$suffix);
    $pdo->exec("CREATE TABLE IF NOT EXISTS specialist_training_reminders_v1 (
        event_id BIGINT UNSIGNED PRIMARY KEY, owner_user_id INT UNSIGNED NOT NULL, lesson VARCHAR(40) NOT NULL,
        attempt VARCHAR(40) NOT NULL, delivered INTEGER NOT NULL DEFAULT 0,
        UNIQUE(owner_user_id,lesson,attempt), FOREIGN KEY(owner_user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$suffix);
}

function vp3_training_rows_v1(PDO $pdo,string $sql,array $args): array
{
    $q=$pdo->prepare($sql);
    $q->execute($args);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_training_forget_reminder_v1(PDO $pdo,int $owner,int $event): void
{
    if (table_exists('notifications')) $pdo->prepare("DELETE FROM notifications WHERE user_id=? AND source_type='training_reminder' AND source_id=?")->execute([$owner,$event]);
    $pdo->prepare('DELETE FROM specialist_training_reminders_v1 WHERE owner_user_id=? AND event_id=?')->execute([$owner,$event]);
}

function vp3_training_clear_reminder_v1(PDO $pdo,int $owner,string $lesson,string $attempt): void
{
    if (!table_exists('specialist_training_reminders_v1')) return;
    $rows=vp3_training_rows_v1($pdo,'SELECT event_id FROM specialist_training_reminders_v1 WHERE owner_user_id=? AND lesson=? AND attempt=?',[$owner,$lesson,$attempt]);
    if (!$rows) return;
    $id=(int)$rows[0]['event_id'];
    if (!user_calendar_cancel_event_locked_v1300($pdo,['id'=>$owner],$id)) vp3_training_forget_reminder_v1($pdo,$owner,$id);
}

function vp3_training_local_range_v1(array $form): array
{
    $zone=$form['timezone']??null;
    $wall=$form['when']??null;
    if (!is_string($zone)||!in_array($zone,DateTimeZone::listIdentifiers(),true)) throw new RuntimeException('Choose a valid time zone.',422);
    if (!is_string($wall)||!preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/D',$wall,$m)) throw new RuntimeException('Choose a date and time.',422);
    try { $range=user_calendar_local_range_v1300(['date'=>$m[1],'start_time'=>$m[2],'timezone'=>$zone,'duration_minutes'=>15]); }
    catch (RuntimeException $e) { throw new RuntimeException($e->getMessage(),422,$e); }
    $epoch=strtotime($range['start_at_utc'].' UTC');
    $tz=new DateTimeZone($zone);
    $matches=0;
    foreach (array_unique(array_column($tz->getTransitions($epoch-86400,$epoch+86400),'offset')) as $offset) {
        $candidate=strtotime(str_replace('T',' ',$wall).' UTC')-$offset;
        if ((new DateTimeImmutable('@'.$candidate))->setTimezone($tz)->format('Y-m-d\TH:i')===$wall) ++$matches;
    }
    if ($matches>1) throw new RuntimeException('That local time occurs twice. Choose a different time or UTC.',422);
    return $range;
}

function vp3_training_time_fields_v1(string $zone): void
{
    ?><label>Date and time<input type="datetime-local" name="when" required></label>
    <label>Time zone<select aria-label="Time zone" name="timezone"><?php foreach(DateTimeZone::listIdentifiers() as $name): ?>
    <option <?= $name===$zone?'selected':'' ?>><?=e($name)?></option><?php endforeach; ?></select></label><?php
}

function vp3_training_reminder_link_v1(string $lesson,string $attempt,bool $resume=false): string
{
    $params=['lesson'=>$lesson,'attempt'=>$attempt];
    if ($resume) $params['open']=1;
    return url('/specialist-training-reminder.php').'?'.http_build_query($params);
}

function vp3_training_reminder_tick_v1(PDO $pdo): int
{
    if (!table_exists('specialist_training_reminders_v1')||!table_exists('notifications')) return 0;
    $now=gmdate('Y-m-d H:i:s');
    $due=" FROM specialist_training_reminders_v1 r JOIN user_calendar_events e ON e.id=r.event_id AND e.owner_user_id=r.owner_user_id
        JOIN users u ON u.id=r.owner_user_id WHERE u.is_active=1 AND e.status='active' AND r.delivered=0 AND e.start_at_utc<=?";
    $batch=vp3_training_rows_v1($pdo,'SELECT r.event_id,r.owner_user_id'.$due.' ORDER BY e.start_at_utc,r.event_id LIMIT 200',[$now]);
    $sent=0;
    foreach ($batch as $row) {
        $owner=(int)$row['owner_user_id'];
        $sent+=section12_owner_transaction($pdo,$owner,function() use ($pdo,$owner,$row,$due,$now) {
            $r=vp3_training_rows_v1($pdo,'SELECT r.*'.$due.' AND r.owner_user_id=? AND r.event_id=?',[$now,$owner,$row['event_id']])[0]??null;
            if (!$r) return 0;
            notification_create_locked($owner,'training_reminder','Continue Specialist Training','Resume your saved lesson.',
                vp3_training_reminder_link_v1($r['lesson'],$r['attempt'],true),'training_reminder',(int)$r['event_id']);
            $pdo->prepare('UPDATE specialist_training_reminders_v1 SET delivered=1 WHERE event_id=?')->execute([$r['event_id']]);
            return 1;
        });
    }
    return $sent;
}
