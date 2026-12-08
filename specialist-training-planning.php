<?php
declare(strict_types=1);
require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-specialist-management-v1.php';
require_once __DIR__.'/includes/specialist-training-calendar-v1.php';
header('Cache-Control: private, no-store');
$error=''; $ready=false; $event=null; $run=null;
try {
    $pdo=db();
    $user=vp3_specialist_management_owner_v1($pdo,current_user()?:[]);
    $owner=(int)$user['id'];
    if (!vp3_specialist_management_access_v1($pdo,$user,'planning')['allowed']) throw new RuntimeException('Enable Planning to practice.',403);
    if (!table_exists('specialist_training_planning_v1') || !user_calendar_schema_ready_v1300($pdo)) throw new RuntimeException('Run the Cloud database upgrade to enable this lesson.',503);
    $raw=$_GET['event']??'0';
    if (!is_string($raw)||!ctype_digit($raw)) throw new RuntimeException('Practice event unavailable.',404);
    $id=(int)$raw;
    $load=function() use ($pdo,$owner,$id) {
        if (!$id) return null;
        $row=vp3_training_rows_v1($pdo,'SELECT * FROM specialist_training_planning_v1 WHERE owner_user_id=? AND event_id=?',[$owner,$id])[0]??null;
        if (!$row) throw new RuntimeException('Practice event unavailable.',404);
        return $row;
    };
    $run=$load();
    $event=$id?user_calendar_event_v1300($pdo,$owner,$id):null;
    $zone=user_calendar_default_timezone_v1300($pdo,$user);
    $ready=true;
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!verify_csrf() || ($_POST['owner']??'')!==(string)$owner) throw new RuntimeException('Refresh the lesson before saving.',403);
        $next=section12_owner_transaction($pdo,$owner,function() use ($pdo,$user,$owner,$id,$load) {
            $live=vp3_specialist_management_owner_v1($pdo,$user,true);
            if (!vp3_specialist_management_access_v1($pdo,$live,'planning')['allowed']) throw new RuntimeException('Enable Planning to practice.',403);
            $run=$load();
            $stage=(int)($run['stage']??0);
            if (($_POST['stage']??'')!==(string)$stage || $stage===4) throw new RuntimeException('Progress changed. Reopen this lesson.',409);
            if (!$stage) {
                $key=$_POST['request_id']??'';
                if (!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)) throw new RuntimeException('Refresh the lesson before starting.',422);
                $input=vp3_training_local_range_v1($_POST);
                $event=user_calendar_create_event_locked_v1300($pdo,$live,$input+['title'=>'Specialist Training · Practice event'],'user',null,'training-practice:'.$key);
                $eventId=(int)$event['id'];
                if (!vp3_training_rows_v1($pdo,'SELECT event_id FROM specialist_training_planning_v1 WHERE owner_user_id=? AND event_id=?',[$owner,$eventId])) {
                    $pdo->prepare('INSERT INTO specialist_training_planning_v1(event_id,owner_user_id,stage,original_start) VALUES(?,?,1,?)')->execute([$eventId,$owner,$event['start_at_utc']]);
                }
                return $eventId;
            }
            $event=user_calendar_event_v1300($pdo,$owner,$id);
            if (!$event || $event['status']!=='active') throw new RuntimeException('This practice event was removed. Start a new practice event.',409);
            if ($stage===2 && $event['start_at_utc']===$run['original_start']) throw new RuntimeException('Move the start time in the calendar editor and save it first.',422);
            if ($stage===3 && (($_POST['confirmed']??'')!=='yes' || ($_POST['revision']??'')!==section12_revision($event)
                    || $event['start_at_utc']===$run['original_start'])) throw new RuntimeException('Reopen the event and confirm its current time and time zone.',409);
            $pdo->prepare('UPDATE specialist_training_planning_v1 SET stage=?,moved_start=?,moved_zone=? WHERE owner_user_id=? AND event_id=?')
                ->execute([$stage+1,$stage>=2?$event['start_at_utc']:null,$stage>=2?$event['timezone']:null,$owner,$id]);
            if ($stage===3) vp3_training_clear_reminder_v1($pdo,$owner,'reschedule',(string)$id);
            return $id;
        });
        header('Location: '.url('/specialist-training-planning.php').'?event='.$next,true,303);exit;
    }
    if ($_SERVER['REQUEST_METHOD']!=='GET') throw new RuntimeException('Use GET or POST.',405);
} catch (Throwable $ex) {
    $status=(int)$ex->getCode();
    $known=!($ex instanceof PDOException) && in_array($status,[403,404,405,409,422,503],true);
    http_response_code($known?$status:503);
    $error=$known?$ex->getMessage():'The lesson could not load. Refresh to retry.';
}
$stage=(int)($run['stage']??0);
$steps=['Create a practice event','Reopen the saved event','Move the event to a different time','Verify the new time and time zone','Lesson completed'];
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Reschedule a practice event · Specialist Training</title><link rel="stylesheet" href="<?=e(url('/specialist-training.css'))?>"></head><body><main>
<nav><a href="<?=e(url('/specialist-training-dashboard.php'))?>">Specialist Training</a></nav>
<header><div>Planning</div><h1>Reschedule a practice event</h1></header>
<?php if ($error): ?><p role="alert"><?=e($error)?></p><?php endif; ?>
<?php if ($ready): ?><section><p><?=$stage?> of 4 checkpoints</p><h2><?=e($steps[$stage])?></h2>
<?php if ($event && $event['status']==='active'):
$local=user_calendar_event_local_parts_v1300($event,$event['timezone']); ?>
<p><?=e($event['title'])?> · <?=e($local['date'].' '.$local['start_time'].' '.$local['timezone'])?></p>
<?php if ($stage===2): ?><p><a href="<?=e(url('/calendar-event.php').'?id='.$id)?>" target="_blank" rel="noopener">Edit practice event in Calendar (opens a new tab)</a>. Save a different start time, then return here.</p><?php endif; ?>
<?php elseif ($id): ?><p>This event is no longer on your calendar.</p><?php endif; ?>
<?php if (!$id || ($stage<4 && $event && $event['status']==='active')): ?>
<form method="post"><?=csrf_field()?><input type="hidden" name="owner" value="<?=$owner?>"><input type="hidden" name="stage" value="<?=$stage?>">
<?php if (!$stage): ?><p>Choose a time for a 15-minute event on your own calendar. You can leave after any checkpoint.</p>
<input type="hidden" name="request_id" value="<?=bin2hex(random_bytes(16))?>"><?php vp3_training_time_fields_v1($zone); ?>
<?php elseif ($stage===3): ?><input type="hidden" name="revision" value="<?=e(section12_revision($event))?>"><label><input type="checkbox" name="confirmed" value="yes" required> I verified the displayed date, time and time zone.</label><?php endif; ?>
<button><?=e(['Create practice event','Open saved event','Check saved change','Finish lesson'][$stage])?></button></form>
<?php endif; if ($id): ?><p><a href="<?=e(url('/specialist-training-planning.php'))?>">Start a new practice event</a></p><?php endif; ?></section><?php endif; ?></main></body></html>
