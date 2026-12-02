<?php
declare(strict_types=1);
require dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/agent-connection-github-v1.php';
require_once dirname(__DIR__).'/includes/agent-github-webhooks-v1.php';
require_login();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$pdo=db();$actor=current_user();
try{$actor=vp3_dev_pr_authorize_v1($pdo,$actor);}catch(Throwable){http_response_code(403);exit('Platform administrator access required.');}
require_once dirname(__DIR__).'/includes/github-cron-setup-v1.php';
$cronSetup=null;
try{$cronSetup=vp3_github_cron_setup_v1(dirname(__DIR__));}catch(Throwable){}
$githubError='';$githubNotice='';$registration=null;$manifest=[];$callback='';$publicOrigin='';
try{
    if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
        if(!verify_csrf()||($_POST['owner_key']??null)!==(string)$actor['id'])throw new Vp3DevelopmentGitHubErrorV1('Your session changed. Reload first.',419);
        $action=$_POST['action']??'';
        if($action==='public_url'){
            vp3_github_public_origin_save_v2($pdo,$actor,$_POST['public_origin']??null,(string)($_POST['revision']??''));
            unset($_SESSION['github_app_registration_v1']);
            $githubNotice='GitHub site address saved. Use the callback shown below in your GitHub App.';
        }elseif($action==='register'){
            unset($_SESSION['github_app_registration_v1']);$state=bin2hex(random_bytes(32));
            // Publish a registration only after every callback and the manifest are valid.
            $manifest=vp3_github_manifest_v1($state);
            $registration=['state'=>$state,'expires'=>time()+600,'owner'=>(int)$actor['id'],
                'revision'=>vp3_github_app_state_v1()['revision'],'callback'=>vp3_github_callback_v1('/admin/github-app.php')];
            $_SESSION['github_app_registration_v1']=$registration;
        }elseif($action==='webhook'){
            vp3_github_webhook_save_v1($pdo,$actor,$_POST['webhook_secret']??null,(string)($_POST['revision']??''),(string)($_POST['app_revision']??''));
            $githubNotice='Webhook secret saved. Use the same secret and webhook address in the GitHub App settings.';
        }elseif($action==='save'){
            vp3_github_callback_v1();vp3_github_app_save_v1($pdo,$actor,$_POST,(string)($_POST['revision']??''));
            $githubNotice='GitHub App settings saved. Connect your account to choose repositories.';
        }else throw new Vp3DevelopmentGitHubErrorV1('Choose an App setup action.',422);
    }elseif(isset($_GET['code'])||isset($_GET['state'])){
        $pending=$_SESSION['github_app_registration_v1']??[];unset($_SESSION['github_app_registration_v1']);
        if(!is_string($_GET['state']??null)||!hash_equals((string)($pending['state']??''),$_GET['state'])
            ||($pending['expires']??0)<time()||($pending['owner']??null)!==(int)$actor['id']
            ||($pending['callback']??'')!==vp3_github_callback_v1('/admin/github-app.php')
            ||!is_string($_GET['code']??null)||!preg_match('/\A[A-Za-z0-9_-]{10,200}\z/D',$_GET['code']))
            throw new Vp3DevelopmentGitHubErrorV1('GitHub registration expired or changed. Start again.',409);
        if(!hash_equals((string)($pending['revision']??''),vp3_github_app_state_v1()['revision']))
            throw new Vp3DevelopmentGitHubErrorV1('GitHub App settings changed. Reload before registering.',409);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $result=vp3_github_post_v1('https://api.github.com/app-manifests/'.$_GET['code'].'/conversions',[]);
        vp3_github_app_save_v1($pdo,$actor,['client_id'=>$result['client_id']??null,'client_secret'=>$result['client_secret']??null,
            'slug'=>$result['slug']??null,'name'=>$result['name']??'VP3 GitHub','webhook_secret'=>$result['webhook_secret']??null],$pending['revision']);
        unset($result);$githubNotice='GitHub App registered. Connect your account and choose repositories.';
    }
}catch(Throwable $e){$registration=null;$manifest=[];$githubError=$e instanceof Vp3DevelopmentGitHubErrorV1?$e->getMessage():'GitHub App setup could not be completed.';}
try{$publicOrigin=vp3_github_public_origin_v2();$callback=vp3_github_callback_v1();}catch(Throwable $e){if($githubError==='')$githubError=$e->getMessage();}
$app=vp3_github_app_state_v1();$connection=vp3_github_state_v1($pdo,$actor);
$webhook=vp3_github_webhook_state_v1($pdo);
$originOverride=(string)setting('connections_github_public_origin_v2','');
$originValue=$originOverride!==''?$originOverride:(string)site_config('base_url','');
$schemaReady=vp3_github_ready_v1($pdo);$canConnect=$app['ready']&&$callback!==''&&$schemaReady;
$adminTitle='GitHub';$adminActive='connections';require __DIR__.'/_header.php';
?>
<link rel="stylesheet" href="<?= e(url('/github-connect-v2.css?v='.substr(hash_file('sha256',dirname(__DIR__).'/github-connect-v2.css'),0,12))) ?>">
<div class="github-admin" data-github-admin data-owner-key="<?= (int)$actor['id'] ?>" data-csrf="<?= e(csrf_token()) ?>" data-state-endpoint="<?= e(url('/api/agent-github-v1.php')) ?>">
  <a class="github-back" href="<?= e(url('/admin/connections.php')) ?>">← Connections</a>
  <section class="github-admin-hero">
    <div class="github-brand-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="7" cy="5" r="3"/><circle cx="17" cy="5" r="3"/><circle cx="7" cy="19" r="3"/><path d="M7 8v8M17 8a9 9 0 0 1-10 8"/></svg></div>
    <div><span class="github-eyebrow">Platform connection</span><h2>GitHub</h2><p>Connect repositories to your Agent, follow pull requests and link code to your Canvases.</p></div>
    <button class="button primary" type="button" data-github-connect data-github-connect-url="<?= e(url('/connection-github.php')) ?>" data-owner-key="<?= (int)$actor['id'] ?>" <?= $canConnect?'':'disabled' ?>><?= $connection['connected']?'Manage GitHub':'Connect GitHub' ?></button>
  </section>
  <noscript><p class="github-help"><a href="<?= e(url('/connection-github.php')) ?>">Open GitHub account settings</a></p></noscript>
  <?php if($githubError): ?><div class="github-alert" role="alert"><?= e($githubError) ?></div><?php endif; ?>
  <?php if($githubNotice): ?><div class="github-success" role="status"><?= e($githubNotice) ?></div><?php endif; ?>
  <?php if(!$schemaReady): ?><div class="github-alert" role="alert">Run <a href="<?= e(url('/upgrade.php')) ?>">Database Upgrade</a> to finish installing GitHub connections.</div><?php endif; ?>
  <div class="github-overview" aria-label="GitHub connection status">
    <div><span>Site address</span><strong><?= $callback!==''?'Ready':'Needs setup' ?></strong></div>
    <div><span>Platform App</span><strong><?= $app['ready']?'Registered':'Not registered' ?></strong></div>
    <div><span>Your account</span><strong data-github-account><?= $connection['connected']?e('@'.$connection['login']):'Not connected' ?></strong></div>
    <div><span>Selected repositories</span><strong data-github-repo-count><?= count($connection['repositories']) ?></strong></div>
  </div>
  <div class="github-admin-grid">
    <section class="panel github-admin-card" aria-labelledby="github-app-title">
      <div class="github-card-heading"><span class="github-step">1</span><div><h3 id="github-app-title">Platform App</h3><p>One setup for this VP3 installation.</p></div><span class="github-status <?= $app['ready']?'is-ready':'' ?>"><?= $app['ready']?'Registered':'Setup required' ?></span></div>
      <form method="post" class="github-origin-form"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="action" value="public_url"><input type="hidden" name="revision" value="<?= e(hash('sha256',$originOverride)) ?>">
        <label for="github-public-origin">Public HTTPS site address</label><div class="github-field-action"><input id="github-public-origin" type="url" name="public_origin" maxlength="500" value="<?= e($originValue) ?>" placeholder="https://your-domain.com" aria-describedby="github-origin-note"><button class="button" type="submit">Save address</button></div><p class="github-help" id="github-origin-note">The address people use to open VP3. Used for GitHub callbacks; leave blank to use the site's configured address.</p>
      </form>
      <div class="github-callback"><span>Authorization callback</span><?php if($callback!==''): ?><code><?= e($callback) ?></code><?php else: ?><p>Save your public HTTPS address to generate the callback.</p><?php endif; ?></div>
      <?php if($app['ready']): ?><p class="github-configured">Registered as <strong><?= e($app['name']) ?></strong></p><?php endif; ?>
      <?php if($registration): ?><form method="post" action="https://github.com/settings/apps/new?state=<?= e($registration['state']) ?>"><input type="hidden" name="manifest" value="<?= e(json_encode($manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)) ?>"><button class="button primary" type="submit">Continue registration on GitHub</button></form>
      <?php else: ?><form method="post"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="action" value="register"><button class="button <?= $app['ready']?'':'primary' ?>" type="submit" <?= $callback!==''?'':'disabled' ?>><?= $app['ready']?'Register replacement App':'Register GitHub App' ?></button></form><?php endif; ?>
      <details class="github-existing-app"><summary>Use an existing GitHub App</summary><p>Use the callback above, enable expiring user access tokens and select read-only repository permissions. Replacing the App requires members to reconnect.</p><form method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="revision" value="<?= e($app['revision']) ?>"><label>Client ID<input type="text" name="client_id" maxlength="100" required></label><label>Client secret<input name="client_secret" type="password" autocomplete="new-password" maxlength="500" required></label><label>App slug<input type="text" name="slug" maxlength="100" required></label><button class="button" type="submit" <?= $callback!==''?'':'disabled' ?>>Save App credentials</button></form></details>
    </section>
    <div class="github-admin-secondary">
      <section class="panel github-admin-card" aria-labelledby="github-account-title"><div class="github-card-heading"><span class="github-step">2</span><div><h3 id="github-account-title">Your GitHub account</h3><p>Each member connects their own account.</p></div></div><ol class="github-connect-steps"><li>Sign in and approve access in the GitHub window.</li><li>Install the App on the repositories you choose.</li><li>Choose what VP3 and your Agent may read.</li></ol><p class="github-help"><?= $canConnect?'Use Connect GitHub above to manage your account without leaving Admin.':'Complete platform setup to enable Connect GitHub.' ?></p><p data-github-admin-status role="status" aria-live="polite"></p></section>
      <section class="panel github-admin-card" aria-labelledby="github-access-title"><h3 id="github-access-title">What this connection enables</h3><ul class="github-feature-list"><li><strong>Pull-request tracking</strong><span>Current checks, reviews and merge status.</span></li><li><strong>Canvas repository links</strong><span>Attach a branch and pinned commit to an app.</span></li><li><strong>Optional Agent access</strong><span>Separate controls for findings and source previews.</span></li></ul><p class="github-help">New App permissions are read-only: Metadata, Pull requests, Checks, Actions, Commit statuses and Contents. Reviewed workflow retries additionally require changing Actions to read and write in the GitHub App permissions, accepting that update for the installation, and separately enabling reviewed retries in each member’s GitHub connection. Saved watches continue with the browser closed when the background worker is running.</p><a href="<?= e(url('/github-workspace.php')) ?>">Open GitHub watches →</a></section>
      <section class="panel github-admin-card" aria-labelledby="github-background-title"><h3 id="github-background-title">Background monitoring</h3>
        <p>Run the GitHub worker every minute using your hosting account's cron settings. Saved watches show the last successful check and warn when the worker has stopped.</p>
        <?php if($cronSetup): ?>
        <ol class="github-connect-steps github-cron-steps"><li>Open cPanel → Cron Jobs.</li><li>Select <strong>Once Per Minute</strong> (<code>* * * * *</code>).</li><li>Paste the command below into <strong>Command</strong>, then choose <strong>Add New Cron Job</strong>.</li></ol>
        <div class="github-callback github-cron"><span id="github-cron-label">Cron command for this installation</span><code id="github-cron-command" data-github-cron-command aria-labelledby="github-cron-label" tabindex="0"><?= e($cronSetup['command']) ?></code><button class="button" type="button" data-github-copy-cron aria-describedby="github-cron-copy-status">Copy command</button><p id="github-cron-copy-status" data-github-cron-copy-status role="status" aria-live="polite"></p></div>
        <p class="github-help">PHP <?= e($cronSetup['php_version']) ?> · Installation: <code><?= e($cronSetup['app_root']) ?></code>. This command updates automatically when the installation path or PHP version changes.</p>
        <?php if(!$cronSetup['binary_detected']): ?><p class="github-help">The PHP CLI location uses cPanel's standard path for this PHP version. This host does not expose that executable to web PHP; confirm the worker appears after saving the cron job.</p><?php endif; ?>
        <?php if(!$cronSetup['worker_present']): ?><p class="github-alert" role="alert">The GitHub worker file is missing. Upload the complete VP3 package before adding this cron job.</p><?php endif; ?>
        <?php else: ?><p class="github-alert" role="alert">The cron command could not be generated from this server's installation path. Check Runtime Status or ask your host for the PHP CLI command.</p><?php endif; ?>
        <p class="github-help">Run <a href="<?= e(url('/upgrade.php')) ?>">Database Upgrade</a> first. After saving the cron job, wait 1–2 minutes and <a href="<?= e(url('/github-workspace.php')) ?>">open saved watches</a> to confirm the server worker was observed. Connect your GitHub account and choose Watch PR to start monitoring. Creating the cron job does not create watches. Keep one GitHub worker cron entry for this installation.</p>
        <h4>Webhook updates</h4><p><?= $webhook['ready']?'Webhook secret configured.':'Configure a webhook secret to receive prompt GitHub updates.' ?> Scheduled checks also recover changes when a webhook is missed.</p>
        <?php if($callback!==''): ?><div class="github-callback"><span>Webhook address</span><code><?= e(vp3_github_callback_v1('/api/github-webhook-v1.php')) ?></code></div><?php endif; ?>
        <p class="github-help">New App registrations configure the webhook automatically. For an existing App, enable webhooks, use this address, and subscribe to Pull request, Pull request review, Check run, Check suite, Workflow run and Status. Keep read permissions unless enabling separately reviewed workflow retries, which additionally require Actions write.</p>
        <?php if(!$webhook['storage_ready']): ?><p class="github-help">Run Database Upgrade before GitHub delivers events.</p><?php endif; ?>
        <details class="github-existing-app"><summary>Set or replace webhook secret</summary><form method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="owner_key" value="<?= (int)$actor['id'] ?>"><input type="hidden" name="action" value="webhook"><input type="hidden" name="revision" value="<?= e($webhook['revision']) ?>"><input type="hidden" name="app_revision" value="<?= e($app['revision']) ?>"><label>Webhook secret<input name="webhook_secret" type="password" autocomplete="new-password" minlength="32" maxlength="500" required></label><p class="github-help">Use the same random secret here and in the GitHub App. A replacement rejects deliveries signed with the old secret.</p><button class="button" type="submit" <?= $app['ready']?'':'disabled' ?>>Save webhook secret</button></form></details>
      </section>
    </div>
  </div>
</div>
<script src="<?= e(url('/github-connect-v2.js?v='.substr(hash_file('sha256',dirname(__DIR__).'/github-connect-v2.js'),0,12))) ?>" defer></script>
<?php require __DIR__.'/_footer.php'; ?>
