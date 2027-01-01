<?php
declare(strict_types=1);
if (!isset($db,$owner,$user,$access)||!vp3_fitness_private_v2($user)) return;
$ns=vp3_nutrition_settings_v29($db,$owner);
$nutritionActive=$access==='available' && !empty($ns['approval']);
$nutritionFields=static function()use($owner,$ns):void { ?>
    <?=csrf_field()?>
    <input type="hidden" name="fitness_owner" value="<?=$owner?>">
    <input type="hidden" name="nutrition_revision" value="<?=e($ns['revision']??'')?>">
<?php }; ?>
<section class="account-panel" id="nutrition">
<h2>Nutrition sharing</h2>
<small><?=$nutritionActive?'Allowed · choose each day in Fitness':'Off'?></small>
<p>Share daily nutrient estimates, coverage, water and drink totals, date, reporting time zone and revision with your private Fitness Specialist. Photos, ingredients, exact meal times, notes and body measurements stay in Fitness.</p>
<p class="muted">Choose a date in Fitness → Food &amp; Diet and confirm its preview. Later changes on approved dates update those totals. Deleting the last meal withdraws that day. Workouts, photo analysis and daily delivery have separate controls.</p>
<?php if ($access!=='available'): ?>
<p>Link your account and activate Fitness Specialist in <a href="<?=e(url('/connections.php?app=fitness#connections-app-fitness'))?>">Connections</a> to allow nutrition sharing.</p>
<?php elseif ($nutritionActive): ?>
<p>Try “Compare my meals” in private Chat. <a href="https://fitness.vp3.me/#food">Open Food &amp; Diet →</a></p>
<?php endif ?>
<?php if ($ns): ?>
<p class="muted">Pause hides the shared copies and stops delivery. Starting again removes the hidden copies and requires new previews. Clearing, disconnecting or disabling the Specialist removes shared nutrition. Your diary stays in Fitness.</p>
<?php endif ?>
<form method="post">
<?php $nutritionFields(); ?>
<?php if ($access==='available' && !$nutritionActive): ?>
<button class="main" name="choice" value="nutrition-allow"><?=$ns?'Start fresh and allow nutrition':'Allow nutrition summaries'?></button>
<?php endif ?>
<?php if (!empty($ns['approval'])): ?><button name="choice" value="nutrition-pause">Pause nutrition</button><?php endif ?>
<?php if ($ns): ?><button name="choice" value="nutrition-clear" onclick="return confirm('Delete all nutrition summaries in VP3 and stop daily reviews?')">Clear nutrition summaries</button><?php endif ?>
</form>
<?php if ($nutritionActive):
$nutritionDays=vp3_nutrition_days_v29($db,$user,$ns['approval']);
if ($nutritionDays): ?>
<div class="review"><h3>Latest shared week</h3>
<?php foreach(vp3_nutrition_lines_v29($nutritionDays) as $line):?><p><?=e($line)?></p><?php endforeach ?>
</div>
<?php else: ?><p>No nutrition summaries shared yet.</p><?php endif ?>
<details><summary>Daily nutrition review in Main Feed</summary>
<?php
try {$nutritionScope=vp3_fit_follow_scope_v28($db,$user,time(),true);}
catch(Throwable $e) {$nutritionScope=null;}
$delivering=$nutritionScope && $nutritionScope['stamp']===$ns['policy_stamp'] && $ns['digest_start'];
?>
<?php if (!$nutritionScope): ?>
<p>Choose Proactive for Fitness Specialist and turn on Initiative in your private Main Feed to schedule delivery.</p>
<?php else: ?>
<p>Review the previous diary date once at the selected local time. Quiet hours delay delivery. Unshared dates are skipped. Changing delivery settings hides prior nutrition reviews.</p>
<?php endif ?>
<?php if ($nutritionScope || $ns['digest_start']): ?>
<form method="post"><?php $nutritionFields(); ?>
<?php if ($nutritionScope): ?>
<input type="hidden" name="policy_stamp" value="<?=e($nutritionScope['stamp'])?>">
<fieldset><label><input type="checkbox" name="digest" value="1" <?=$delivering?'checked':''?>> Send a daily private review of yesterday’s shared nutrition</label></fieldset>
<label>Time zone<select name="zone" required>
<?php foreach(DateTimeZone::listIdentifiers() as $tz):?><option <?=$tz===$ns['zone_name']?'selected':''?>><?=e($tz)?></option><?php endforeach ?>
</select></label>
<label>Local time<input type="time" name="clock" value="<?=e($ns['clock_time'])?>" required></label>
<?php endif ?>
<button class="main" name="choice" value="nutrition-schedule"><?=$nutritionScope?'Save nutrition delivery':'Stop nutrition delivery'?></button>
</form>
<?php endif ?></details>
<?php endif ?></section>
