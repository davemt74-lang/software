<?php
declare(strict_types=1);
if (!defined('STONEFELLOW_ROOT') || !user_has_role('admin')) { http_response_code(403); exit; }

$pushServer=(bool)array_filter(vp3_gmail_push_server_v1());
$pushConfig=vp3_gmail_push_config_v1();
$pushSaved=!$pushServer && (string)setting('connections_gmail_push_v1','')!=='';
$pushEndpoint=vp3_gmail_push_endpoint_v1($callback);
$pushReady=$pdo && vp3_gmail_push_storage_ready_v1($pdo);
$minute=vp3_minute_status_v1(time(),STONEFELLOW_ROOT.'/private/runtime-v125/workers');
$backup=vp3_minute_status_v1(time(),STONEFELLOW_ROOT.'/private/runtime-v125/workers',true);
$launch=vp3_minute_launch_v1(time(),STONEFELLOW_ROOT.'/private/runtime-v125/workers');
$period=match($launch['source']??''){
    'five_minutes'=>300,'quarter_hour'=>900,'arguments'=>60,default=>$minute['expected_seconds']??0,
};
$launchText=VP3_MINUTE_STAGES_V1[$launch['stage']]??($launch['stage']==='unreadable'?'Checkpoint unreadable':'No startup recorded');
$minuteText=match($minute['state']){
    'never_seen'=>'No short pass recorded', 'overdue'=>'Overdue', 'completed'=>'Completed',
    'busy'=>'Another agent run was active', 'limited'=>'Some checks need attention',
    'failed'=>'Last run failed', default=>'Could not verify',
};
$wakeReady=false;
try {
    require_once dirname(__DIR__).'/includes/phone-push-cron-v1.php';
    $cliInfo=vp3_phone_push_cron_v1();
    $minuteCommand=str_replace('phone-push-worker-v1.php','agent-worker-v1910.php',$cliInfo['command']).' --executor=minute';
    $fixedMinute=str_replace('phone-push-worker-v1.php','agent-scheduled-worker-v1.php',$cliInfo['command']);
    $wakeReady=vp3_cloud_alert_release_v1() && $cliInfo['can_run'];
} catch(Throwable) { $minuteCommand=''; }
?>
<section class="panel" id="background-delivery" aria-labelledby="delivery-heading">
  <div class="admin-section-heading"><div>
    <h2 id="delivery-heading">Background delivery</h2>
    <p>Check scheduled work, Gmail arrivals and Main Feed alerts while Chat is closed.</p>
  </div><span class="status"><?= e($minuteText) ?></span></div>
  <dl>
    <dt>Last short worker startup</dt><dd><?= e(isset($launch['age'])?$launch['age'].' seconds ago · '.$launchText:$launchText) ?></dd>
    <?php if(isset($minute['pending_seconds'])): ?>
    <dt>Awaiting result</dt><dd><?= (int)$minute['pending_seconds'] ?> seconds since launch.
    <?= !empty($minute['completion_overdue'])?'Check the last startup stage and cron output.':'' ?></dd>
    <?php endif ?>
    <dt>Last short worker check</dt><dd><?= isset($minute['age']) ? e($minute['age'].' seconds ago · '.$minute['duration_ms'].' ms') : 'Awaiting a scheduled run' ?></dd>
    <dt>Last complete pass</dt><dd><?= e($minute['last_success'] ?? 'No confirmed pass') ?></dd>
    <dt>Optional backup</dt><dd><?= isset($backup['age'])?e(ucfirst($backup['state']).' · '.$backup['age'].' seconds ago'):'No backup pass recorded' ?></dd>
    <dt>Immediate alerts</dt><dd><?= $wakeReady?'Server supports background startup after a response.':'Scheduled delivery only. Check PHP CLI access and FastCGI or LiteSpeed support.' ?> <a href="<?= e(url('/admin/phone.php#phone-push')) ?>">Check notification delivery</a></dd>
  </dl>
  <p><?= !empty($minute['cadence_verified'])?'Two recent completed passes, '.(int)$minute['interval_seconds'].' seconds apart.':'Two completed passes at the configured interval verify the schedule. Chat activity and full maintenance runs are tracked separately.' ?></p>
  <details<?= empty($minute['cadence_verified'])?' open':'' ?>><summary>Verify the scheduled Cloud worker</summary>
    <p>Open Chat requests work directly. This separate, bounded pass checks due jobs, retries and mailbox scans even when Chat is closed. It does not place calls. Keep the full maintenance and profile workers.</p>
    <?php if($minuteCommand!==''): ?>
      <?php if($period): ?><p>Worker expects a run every <?= (int)($period/60) ?> min.</p><?php endif; ?>
      <p>Use one short job. Choose an interval supported by your plan. If you already have a short worker, edit its schedule and command together. Keep Hour, Day, Month and Weekday set to <code>*</code>.</p>
      <p><strong>5 minutes</strong> · Set Minute to <code>*/5</code> or choose five-minute offsets that avoid the full worker.</p>
      <code style="overflow-wrap:anywhere"><?= e($fixedMinute) ?></code>
      <details><summary>Other intervals</summary>
        <p><strong>1 minute</strong> · Set Minute to <code>*</code>.</p>
        <code style="overflow-wrap:anywhere"><?= e($minuteCommand) ?></code>
        <p><strong>15 minutes</strong> · Set Minute to <code>*/15</code>.</p>
        <code style="overflow-wrap:anywhere"><?= e($fixedMinute.' --interval=15') ?></code>
      </details>
    <?php endif; ?>
    <p>Refresh after two runs. If no startup is recorded, check the job, PHP CLI path, deployed script path and cron output.</p>
  </details>
  <?php if($minuteCommand!==''): ?>
  <details><summary>Optional backup for missed Cloud runs</summary>
    <p>To let the existing phone cron cover missed runs, replace its command with this one. Delivery runs first. The backup checks for an absent, overdue or failed Cloud pass under the same lock. Its results are recorded separately.</p>
    <code style="overflow-wrap:anywhere"><?= e($cliInfo['command'].' --recover-minute') ?></code>
  </details>
  <?php endif; ?>
  <h3>Gmail push</h3>
  <p role="status"><?= e(match(true){
      !$pushReady=>'Run Database Upgrade to prepare the mailbox watches.',
      $pushServer && !$pushConfig=>'Complete the server settings for Gmail push.',
      (bool)$pushConfig=>'Configured. Verify the watch and last Google signal in Chat diagnostics.',
      $pushSaved=>'Review the saved configuration after your callback changed.',
      default=>'Scheduled scans only. Configure Google Pub/Sub to receive new mail sooner.',
  }) ?></p>
  <dl><dt>Push endpoint and audience</dt><dd><code style="overflow-wrap:anywhere"><?= e($pushEndpoint?:'Set your HTTPS Gmail callback first.') ?></code></dd></dl>
  <?php if($pushServer): ?>
    <p>Managed in server configuration. Verify that PHP web and CLI use the same values.</p>
  <?php else: ?>
    <details <?= !$pushConfig?'open':'' ?>><summary>Connect Google Pub/Sub</summary>
    <ol>
      <li>Use the Gmail OAuth project in <a href="https://console.cloud.google.com/cloudpubsub/topic/list" rel="noopener noreferrer" target="_blank">Google Cloud</a>. Enable Gmail and Pub/Sub, then create a topic.</li>
      <li>Grant Pub/Sub Publisher on this topic to <code style="overflow-wrap:anywhere">gmail-api-push@system.gserviceaccount.com</code>.</li>
      <li>Create an authenticated push subscription using a dedicated service account. Use the URL above for both endpoint and audience. Keep message wrapping on. Enter only the service account email here.</li>
    </ol>
    <form method="post" action="<?= e($adminPath) ?>" class="admin-form" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="action" value="save_gmail_push">
      <?php foreach (['topic'=>['Topic','projects/my-project/topics/gmail-inbox'],'subscription'=>['Subscription','projects/my-project/subscriptions/vp3-inbox'],'service_account'=>['Push service account','push@my-project.iam.gserviceaccount.com']] as $field=>[$label,$placeholder]): ?>
        <label><?= e($label) ?><input type="<?= $field==='service_account'?'email':'text' ?>" name="<?= e($field) ?>" value="<?= e($pushConfig[$field]??'') ?>" placeholder="<?= e($placeholder) ?>" maxlength="512" autocapitalize="off" spellcheck="false" required></label>
      <?php endforeach; ?>
      <div class="actions"><button type="submit" class="button primary" <?= $schemaReady&&$pushReady&&$pushEndpoint!==''?'':'disabled' ?>>Save Gmail push</button></div>
    </form>
    <p>Only opted-in inboxes register on their next eligible scan. Regular scans continue if Google misses a notification.</p>
    <?php if($pushSaved): ?>
      <form method="post" action="<?= e($adminPath) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="clear_gmail_push"><button type="submit" class="button">Remove local push settings</button></form>
    <?php endif; ?>
    </details>
  <?php endif; ?>
</section>
