<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/specialist-training-dashboard-v1.php';
header('Cache-Control: private, no-store');
$error=''; $session=null; $reminder=null; $zone='UTC'; $ready=false;
try {
    $pdo=db();
    $user=vp3_specialist_management_owner_v1($pdo,current_user()?:[]);
    $owner=(int)$user['id'];
    $lesson=$_GET['lesson']??null; $attempt=$_GET['attempt']??null;
    if (!is_string($lesson)||!is_string($attempt) || !preg_match('/^[a-z-]{1,40}$/D',$lesson)||!preg_match('/^[a-f0-9]{1,40}$/D',$attempt)) throw new RuntimeException('Lesson unavailable.',404);
    if (!table_exists('specialist_training_reminders_v1') || !user_calendar_schema_ready_v1300($pdo)) throw new RuntimeException('Run the Cloud database upgrade to enable calendar reminders.',503);
    $context=function() use ($pdo,$user,$owner,$lesson,$attempt) {
        $sessions=[];
        vp3_training_dashboard_v1($pdo,$user,$sessions);
        $row=vp3_training_rows_v1($pdo,'SELECT r.event_id,r.delivered,e.start_at_utc,e.timezone FROM specialist_training_reminders_v1 r
            JOIN user_calendar_events e ON e.id=r.event_id AND e.owner_user_id=r.owner_user_id WHERE r.owner_user_id=? AND r.lesson=? AND r.attempt=?',[$owner,$lesson,$attempt])[0]??null;
        return [$sessions[$lesson][$attempt]??null,$row];
    };
    [$session,$reminder]=$context();
    if (!$session && !$reminder) throw new RuntimeException('This session is complete or unavailable.',404);
    if ($_SERVER['REQUEST_METHOD']==='GET' && isset($_GET['open']) && $session) {
        header('Location: '.$session['url'],true,302);exit;
    }
    $zone=$reminder['timezone']??user_calendar_default_timezone_v1300($pdo,$user);
    $ready=true;
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!verify_csrf() || ($_POST['owner']??'')!==(string)$owner) throw new RuntimeException('Refresh the reminder before saving.',403);
        section12_owner_transaction($pdo,$owner,function() use ($pdo,$owner,$user,$lesson,$attempt,$context) {
            [$session,$reminder]=$context();
            if (($_POST['revision']??null)!==(string)($reminder['event_id']??0)) throw new RuntimeException('This reminder changed. Reopen it before saving.',409);
            $action=$_POST['action']??null;
            if ($action==='cancel' && $reminder) {
                vp3_training_clear_reminder_v1($pdo,$owner,$lesson,$attempt);return;
            }
            if ($action!=='save'||!$session) throw new RuntimeException('Choose an unfinished lesson.',409);
            $range=vp3_training_local_range_v1($_POST);
            if ($range['start_at_utc']<=gmdate('Y-m-d H:i:s')) throw new RuntimeException('Choose a future date and time.',422);
            vp3_training_clear_reminder_v1($pdo,$owner,$lesson,$attempt);
            $event=user_calendar_create_event_locked_v1300($pdo,$user,$range+['title'=>'Continue training · '.$session['name']],'user',null,'training-reminder:'.bin2hex(random_bytes(16)));
            $pdo->prepare('INSERT INTO specialist_training_reminders_v1(event_id,owner_user_id,lesson,attempt) VALUES(?,?,?,?)')
                ->execute([$event['id'],$owner,$lesson,$attempt]);
        });
        header('Location: '.url('/specialist-training-dashboard.php').'#continue-training',true,303);exit;
    }
    if ($_SERVER['REQUEST_METHOD']!=='GET') throw new RuntimeException('Use GET or POST.',405);
} catch (Throwable $ex) {
    $status=(int)$ex->getCode();
    $known=!($ex instanceof PDOException) && in_array($status,[403,404,405,409,422,503],true);
    http_response_code($known?$status:503);$error=$known?$ex->getMessage():'The reminder could not load. Refresh to retry.';
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Training reminder</title><link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>"></head><body><main>
<nav><a href="<?=e(url('/specialist-training-dashboard.php'))?>">Specialist Training</a></nav><h1>Training reminder</h1>
<?php if ($error): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if ($ready): ?>
<?php if ($session): ?><h2><?=e($session['name'])?></h2><p><a href="<?=e($session['url'])?>">Resume lesson</a> · <?=(int)$session['stage']?> of <?=$session['total']?> checkpoints</p><?php else: ?><p>This session is no longer available.</p><?php endif; ?>
<?php if ($reminder): ?><p><?= $reminder['delivered']?'Reminder delivered':'Reminder scheduled' ?> · <?=e((new DateTimeImmutable($reminder['start_at_utc'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone))->format('M j, Y H:i e'))?></p><?php endif; ?>
<form method="post"><?=csrf_field()?><input type="hidden" name="owner" value="<?=$owner?>"><input type="hidden" name="revision" value="<?=(int)($reminder['event_id']??0)?>">
<?php if ($session): ?><p>Choose when to add this lesson to your calendar and receive a VP3 notification.</p><?php vp3_training_time_fields_v1($zone); ?><button name="action" value="save"><?= $reminder?'Reschedule reminder':'Save reminder' ?></button><?php endif; ?>
<?php if ($reminder): ?><button name="action" value="cancel" formnovalidate>Cancel reminder</button><?php endif; ?></form><?php endif; ?></main></body></html>
