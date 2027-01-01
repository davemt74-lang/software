<?php
declare(strict_types=1);
if (!isset($fitness, $user) || !$showFitness) return;
$fitnessHelp = match (true) {
    $fitness['pending'] => 'Finish signing in to Fitness with the same VP3 account.',
    !$fitness['linked'] && !$fitnessConfigured => 'An administrator needs to set up VP3 sign-in in Fitness.',
    !$fitness['linked'] => 'Link your Fitness account. Choose whether to activate the specialist when you approve the connection.',
    $fitness['active'] => $fitness['consent'] ? 'Workout sharing is on. Choose individual workouts in Fitness. Nutrition has its own permission.' : 'Workout sharing is off. Manage nutrition separately in Reports & consent.',
    $fitness['can_enable'] => 'Activation uses one specialist slot. Workout and nutrition reports require separate permissions.',
    default => match ($fitness['reason']) {
        'slots_exceeded' => 'All your specialist slots are in use. Free a slot to use Fitness.',
        'package_unavailable','no_extra_slots','slot_limit_required' => 'Your plan needs Fitness access and an Extra Value slot.',
        'platform_disabled','account_disabled' => 'An administrator has disabled this specialist.',
        'upgrade_required' => 'An administrator needs to run the VP3 database upgrade.',
        default => 'Specialist access is unavailable. Check your account settings and try again.',
    }
};
?>
<?php if (($_GET['fitness_result']??'')==='failed'): ?>
<p class="connections-notice connections-error" role="alert">Could not save the change. Refresh Connections and check your access.</p>
<?php endif ?>
<p class="connections-muted"><?=e($fitnessHelp)?></p>
<form method="post" class="connections-actions">
  <?=csrf_field()?><?=$settingsField?>
  <input type="hidden" name="action" value="fitness_connection">
  <input type="hidden" name="fitness_owner" value="<?=(int)$user['id']?>">
  <input type="hidden" name="fitness_revision" value="<?=e($fitness['revision'])?>">
  <input type="hidden" name="fitness_id" value="<?=(int)$fitness['id']?>">
  <?php if (!$fitness['linked'] && $fitnessConfigured): ?>
    <a class="connections-button" href="https://fitness.vp3.me/#connect-vp3"<?=$appLinkTarget?>><?=$fitness['pending']?'Finish linking':'Connect VP3 Fitness'?></a>
  <?php endif ?>
  <?php if ($fitness['can_enable']): ?>
    <button class="connections-button" name="choice" value="enable">Activate Fitness Specialist</button>
  <?php endif ?>
  <?php if ($fitness['active'] || $fitness['linked']): ?>
    <a class="connections-button connections-secondary" href="<?=e(url('/fitness-specialist.php'))?>"<?=$appLinkTarget?>>Reports &amp; consent</a>
  <?php endif ?>
  <?php if ($fitness['enabled']): ?>
    <button class="connections-button connections-secondary" name="choice" value="disable">Deactivate specialist</button>
  <?php endif ?>
  <?php if ($fitness['id']): ?>
    <button class="connections-button connections-secondary" name="choice" value="disconnect" onclick="return confirm('Disconnect Fitness, disable the specialist and delete shared nutrition summaries?')">Disconnect</button>
  <?php endif ?>
</form>
