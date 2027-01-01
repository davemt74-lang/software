<?php
declare(strict_types=1);

if (!isset($db,$owner,$user,$grant)||!$grant||!vp3_fitness_private_v2($user)) return;
$follow=vp3_fit_follow_settings_v28($db,$owner);
try {$scope=vp3_fit_follow_scope_v28($db,$user,time());}
catch(Throwable $e) {$scope=null;}
$current=$scope&&$scope['stamp']===($follow['policy_stamp']??'');
$zone=$follow['zone_name']??'UTC';
if (!$follow && function_exists('user_calendar_default_timezone_v1300')) {
    try {$zone=user_calendar_default_timezone_v1300($db,$user);}catch(Throwable $e) {}
}
$fields=static function()use($db,$user,$owner,$grant,$scope,$zone):void { ?>
    <?=csrf_field()?>
    <input type="hidden" name="fitness_owner" value="<?=$owner?>">
    <input type="hidden" name="fitness_revision" value="<?=e(vp3_fit_revision_v1($owner,$grant))?>">
    <input type="hidden" name="policy_stamp" value="<?=e($scope['stamp']??'')?>">
    <label>Time zone<select name="zone" required>
    <?php foreach(DateTimeZone::listIdentifiers() as $tz):?><option <?=$zone===$tz?'selected':''?>><?=e($tz)?></option><?php endforeach ?>
    </select></label>
<?php }; ?>
<section class="account-panel">
<details><summary>OB1 · Private Main Feed updates</summary>
<?php if (!$scope):?>
<p>Choose Proactive for Fitness Specialist, then enable Initiative in your private Main Feed. These options stay off until you save your delivery choices here.</p>
<p><a href="<?=e(url('/chat.php'))?>">Open Agent Chat →</a></p>
<?php else:?>
<p>OB1 can review newly shared camera workouts and send a weekly comparison in Main Feed. You choose which updates to receive. Quiet hours delay delivery. Weeks with no reports are skipped.</p>
<p class="muted">Changing report permissions or turning off proactive access stops these updates. Sharing settings and notifications stay separate.</p>
<?php endif ?>
<?php if ($scope||$follow):?>
<form method="post">
<input type="hidden" name="follow_revision" value="<?=e($follow['revision']??'')?>">
<?php if ($scope):?>
<fieldset>
<label><input type="checkbox" name="after_workout" value="1" <?=$current&&!empty($follow['after_start'])?'checked':''?>> After each new workout shared within 48 hours</label>
<label><input type="checkbox" name="weekly" value="1" <?=$current&&!empty($follow['weekly_start'])?'checked':''?>> Weekly review of the previous seven full days</label>
</fieldset>
<label>Weekly review day<select name="day">
<?php foreach([1=>'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'] as $day=>$label):?>
<option value="<?=$day?>" <?=$day===(int)($follow['weekday_no']??1)?'selected':''?>><?=$label?></option><?php endforeach?>
</select></label>
<label>Local time<input type="time" name="clock" value="<?=e($follow['clock_time']??'09:00')?>" required></label>
<?php endif ?>
<?php $fields(); ?>
<button class="main" name="choice" value="followups"><?=$scope?'Save Main Feed choices':'Turn off updates'?></button>
</form>
<?php endif ?>
</details>
<?php if ($scope&&schema_metadata_table_exists($db,'agent_reminders_v1')): ?>
<details><summary>Schedule a personal workout reminder</summary>
<p>Review your <a href="https://fitness.vp3.me/#appointments">coach appointments</a> before choosing a time. This creates a personal Chat reminder only. Coach bookings stay in Fitness.</p>
<p class="muted">Manage or cancel this reminder in Chat. It remains active if you stop sharing workouts.</p>
<form method="post">
<label>First reminder<input type="datetime-local" name="when" required></label>
<label>Repeat<select name="repeat">
<option value="none">Once</option><option value="weekly">Weekly</option>
<option value="weekdays">Weekdays</option><option value="daily">Daily</option>
</select></label>
<?php $fields(); ?>
<fieldset><label><input type="checkbox" required name="reviewed" value="1"> I checked the time, repeats and time zone for my private Chat reminder.</label></fieldset>
<button class="main" name="choice" value="reminder">Save workout reminder</button>
</form></details>
<?php endif ?>
</section>
