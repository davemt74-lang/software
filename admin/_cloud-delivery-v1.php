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
$launchText=VP3_MINUTE_STAGES_V1[$launch['stage']]??($launch['stage']==='unreadable'?'Checkpoint unreadable':'No startup recorded');
$minuteText=match($minute['state']){
    'never_seen'=>'No minute run recorded', 'overdue'=>'Overdue', 'completed'=>'Completed',
    'busy'=>'Another agent run was active', 'limited'=>'Some checks need attention',
    'failed'=>'Last run failed', default=>'Could not verify',
};
$wakeReady=false;
try {
    require_once dirname(__DIR__).'/includes/phone-push-cron-v1.php';
    $cliInfo=vp3_phone_push_cron_v1();
    $minuteCommand=str_replace('phone-push-worker-v1.php','agent-worker-v1910.php',$cliInfo['command']).' --executor=minute';
    $fixedMinute=str_replace('phone-push-worker-v1.php','agent-minute-worker-v1.php',$cliInfo['command']);
    $wakeReady=vp3_cloud_alert_release_v1() && $cliInfo['can_run'];
} catch(Throwable) { $minuteCommand=''; }
?>
<section class="panel" id="background-delivery" aria-labelledby="delivery-heading">
  <div class="admin-section-heading"><div>
    <h2 id="delivery-heading">Background delivery</h2>
    <p>Check scheduled work, Gmail arrivals and Main Feed alerts while Chat is closed.</p>
  </div><span class="status"><?= e($minuteText) ?></span></div>
  <dl>
    <dt>Last minute command startup</dt><dd><?= e(isset($launch['age'])?$launch['age'].' seconds ago · '.$launchText:$launchText) ?></dd>
    <?php if(isset($minute['pending_seconds'])): ?>
    <dt>Awaiting result</dt><dd><?= (int)$minute['pending_seconds'] ?> seconds since launch.
    <?= !empty($minute['completion_overdue'])?'Check the last startup stage and cron output.':'' ?></dd>
    <?php endif ?>
    <dt>Last minute check</dt><dd><?= isset($minute['age']) ? e($minute['age'].' seconds ago · '.$minute['duration_ms'].' ms') : 'Awaiting a scheduled run' ?></dd>
    <dt>Last complete pass</dt><dd><?= e($minute['last_success'] ?? 'No confirmed pass') ?></dd>
    <dt>Optional backup</dt><dd><?= isset($backup['age'])?e(ucfirst($backup['state']).' · '.$backup['age'].' seconds ago'):'No backup pass recorded' ?></dd>
    <dt>Immediate alerts</dt><dd><?= $wakeReady?'Server supports background startup after a response.':'Scheduled delivery only. Check PHP CLI access and FastCGI or LiteSpeed support.' ?> <a href="<?= e(url('/admin/phone.php#phone-push')) ?>">Check notification delivery</a></dd>
  </dl>
  <p><?= !empty($minute['cadence_verified'])?'Two recent completed passes, '.(int)$minute['interval_seconds'].' seconds apart.':'Waiting for two completed passes about one minute apart. Chat activity does not confirm the schedule.' ?></p>
  <details<?= empty($minute['cadence_verified'])?' open':'' ?>><summary>Verify the one-minute Cloud worker</summary>
    <p>Compare your existing job with the command below. Use <code>*</code> for all five time fields if your host allows it. Keep one copy of this job. If no startup is recorded, check the PHP CLI path, the deployed script path and the last cron output. Keep the existing maintenance and phone jobs.</p>
    <?php if($minuteCommand!==''): ?><code style="overflow-wrap:anywhere"><?= e($minuteCommand) ?></code><?php endif; ?>
    <?php if(($launch['source']??'')==='dedicated'): ?>
      <p>The last minute startup used the dedicated script. Keep that single job.</p>
    <?php elseif($minuteCommand!==''&&empty($minute['cadence_verified'])): ?>
      <p>If the minute command never starts or PHP drops its arguments, replace the command in the <strong>existing</strong> minute job with the following. Keep the five schedule fields. Do not add a second job.</p>
      <code style="overflow-wrap:anywhere"><?= e($fixedMinute) ?></code>
    <?php endif; ?>
    <p>The worker checks due work, retries and mailbox scans. It does not place calls. Refresh this page after two runs to confirm the schedule.</p>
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
