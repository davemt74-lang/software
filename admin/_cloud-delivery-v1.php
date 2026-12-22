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
$preference=vp3_worker_interval_read_v1(STONEFELLOW_ROOT.'/private/runtime-v125/workers');
$selection=$preference['seconds']??($period?:300);
$hostGap=$minute['host_interval']??0;
$hostSlow=!empty($minute['host_overdue']);
$intervalStyle=$hostSlow||$preference===null?'warning':(!empty($minute['cadence_verified'])?'verified':'');
$launchText=VP3_MINUTE_STAGES_V1[$launch['stage']]??($launch['stage']==='unreadable'?'Checkpoint unreadable':'No startup recorded');
$minuteText=match($minute['state']){
    'never_seen'=>'No short pass recorded', 'overdue'=>'Overdue', 'completed'=>'Completed',
    'busy'=>'Another agent run was active', 'limited'=>'Some checks need attention',
    'failed'=>'Last run failed', default=>'Could not verify',
};
if($preference===null)$minuteText='Check interval settings';
elseif($hostSlow)$minuteText='Check host schedule';
elseif($preference&&empty($minute['setting_applied']))$minuteText='Awaiting worker';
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
  <form method="post" action="<?= e($adminPath) ?>" class="admin-form worker-interval">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_worker_interval">
    <input type="hidden" name="interval_revision" value="<?= e($preference['revision']??'') ?>">
    <label>Requested worker interval
      <select name="worker_minutes" aria-describedby="worker-interval-help" required>
        <?php foreach ([1,5,15] as $minutes): ?>
        <option value="<?= $minutes ?>" <?= $selection===$minutes*60?'selected':'' ?>><?= $minutes===1?'1 minute':$minutes.' minutes' ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button type="submit" class="button primary">Save interval</button>
  </form>
  <p id="worker-interval-help" class="worker-info">The short worker checks approved agent tasks, retries and alerts for all accounts. Use one cron job. For all three choices to work, your host must start it every minute. With a 15-minute cron, it can only run every 15 minutes. Open Chat, maintenance, profile and phone schedules stay the same.</p>
  <p role="status" class="worker-info worker-status <?= $intervalStyle ?>">
    <?php if($preference===null): ?>
      Saved settings are unreadable. Check private worker storage or save the interval again.
    <?php elseif(!$preference): ?>
      The current cron command controls the interval until you save a choice.
    <?php else: ?>
      <strong>Saved interval · <?= (int)($selection/60) ?> <?= $selection===60?'minute':'minutes' ?></strong>
      <?php if($hostSlow&&!isset($minute['host_age'])): ?>
        No host check detected. Review the cPanel setup below.
      <?php elseif($hostSlow): ?>
        The host is checking less often than requested. Check your cron schedule and the PHP command below.
      <?php elseif(empty($minute['setting_applied'])): ?>
        Waiting for the short worker to report this setting.
      <?php elseif(empty($minute['cadence_verified'])): ?>
        Waiting for two successful passes at this interval.
      <?php else: ?>
        Verified by two completed passes, <?= (int)$minute['interval_seconds'] ?> seconds apart.
      <?php endif; ?>
    <?php endif; ?>
  </p>
  <dl>
    <?php if(isset($minute['host_age'])): ?>
    <dt>Last host check</dt><dd><?= (int)$minute['host_age'] ?> seconds ago<?= $hostGap?' · last two checks '.$hostGap.' seconds apart':'' ?></dd>
    <?php endif; ?>
    <?php if(!empty($minute['interval_seconds'])): ?>
    <dt>Actual interval between the last two completed passes</dt><dd><?= (int)$minute['interval_seconds'] ?> seconds apart</dd>
    <?php endif; ?>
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
  <?php if(!$preference&&!empty($minute['cadence_verified'])): ?>
    <p>Two recent completed passes, <?= (int)$minute['interval_seconds'] ?> seconds apart.</p>
  <?php endif; ?>
  <details class="worker-info"<?= !$preference||empty($minute['setting_applied'])||$hostSlow?' open':'' ?>><summary>Set up the short worker in cPanel</summary>
    <p>Keep one short job. Edit it if present. Leave the full and profile jobs alone.</p>
    <p>Save the interval above. If your plan allows it, set all five cron fields to <code>*</code> so VP3 checks once a minute. It exits before opening the database when no pass is due.</p>
    <?php if($minuteCommand!==''): ?>
      <code style="overflow-wrap:anywhere"><?= e($fixedMinute) ?></code>
    <?php else: ?>
      <p>Check your PHP CLI path and the location of <code>agent-scheduled-worker-v1.php</code>.</p>
    <?php endif; ?>
    <p>Saving here leaves cPanel unchanged. If your host checks every 5 minutes, choose 5 or 15. If it checks every 15 minutes, choose 15.</p>
    <?php if($minuteCommand!==''): ?>
      <details><summary>Existing short worker commands</summary>
        <p>The minute command below also reads the saved interval. Use only one short worker.</p>
        <code style="overflow-wrap:anywhere"><?= e($minuteCommand) ?></code>
        <p>Before you save an interval, this command expects a one-minute schedule. The short script above expects five minutes, or 15 minutes with <code>--interval=15</code>. A saved choice overrides those defaults.</p>
        <?php if($period&&!$preference): ?><p>Worker expects a run every <?= (int)($period/60) ?> min.</p><?php endif; ?>
      </details>
    <?php endif; ?>
    <p>Refresh after two completed passes to verify the interval. This worker checks due work, retries and inbox activity. It does not place calls.</p>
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
