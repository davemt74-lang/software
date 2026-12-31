<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_permission('ai.manage');
require_once dirname(__DIR__).'/includes/agent-image-provider-v1.php';
require_once dirname(__DIR__).'/includes/ai-credential-recovery.php';
require_once dirname(__DIR__).'/includes/ai-service-policy-v1.php';
require_once dirname(__DIR__).'/includes/ai-service-model-test-v1.php';
require_once dirname(__DIR__).'/includes/coding-canvas-model-v1.php';
require_once __DIR__.'/_ai-service-controls-v1.php';
header('Cache-Control: no-store');

$pdo = db();
if (!$pdo) {
    flash('error', 'Database unavailable.');
    redirect(url('/admin/index.php'));
}

seed_permission_catalog();
$credentialRecoveryRequired = ai_master_key_state() === 'missing_key' && ai_saved_encrypted_credentials_exist();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        flash('error', 'Session expired. Try again.');
        redirect(url('/admin/ai.php'));
    }

    $action = (string)($_POST['action'] ?? 'save');

    try {
        if ($action === 'restore_credentials') {
            $upload = $_FILES['original_key_file'] ?? [];
            if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || (int)($upload['size'] ?? 0) > 1024
                || !is_uploaded_file((string)($upload['tmp_name'] ?? ''))) {
                throw new RuntimeException('Select the original ai-key.php backup file (up to 1 KB).');
            }
            $contents = file_get_contents($upload['tmp_name'], false, null, 0, 1025);
            if (!is_string($contents)) throw new RuntimeException('Could not read the selected backup file.');
            ai_recovery_restore($pdo, $contents);
            flash('notice', 'Original encryption file restored. Saved credentials are readable again. Test Chat and voice.');
            redirect(url('/admin/ai.php'));
        }
        if ($action === 'reconnect_credentials') {
            ai_recovery_reconnect($pdo, (array)($_POST['recovery_keys'] ?? []), !empty($_POST['confirm_reconnection']));
            flash('notice', 'Saved services reconnected. Original encrypted database values were retained for recovery. Test Chat and voice.');
            redirect(url('/admin/ai.php'));
        }
        if ($credentialRecoveryRequired && in_array($action, ['save', 'save_provider_model', 'provider_model_command', 'save_service_route'], true)) {
            flash('error', 'Reconnect the saved services using the recovery form. Your credentials and settings have not been changed.');
            redirect(url('/admin/ai.php').'#credential-recovery');
        }
        if ($action === 'save_coding_models') {
            $models = $_POST['coding_models'] ?? [];
            if (!is_array($models)) throw new InvalidArgumentException('Select the models to offer for the Coding Agent.');
            $default = vp3_admin_ai_service_post_string_v1('default_coding_model');
            vp3_coding_canvas_model_admin_save_v1($pdo, $models, $default !== '' ? $default : null);
            flash('notice', 'Coding Agent models saved.');
            redirect(url('/admin/ai.php').'#coding-models');
        }
        if ($action === 'save_provider_model') {
            $provider = vp3_admin_ai_service_post_string_v1('provider');
            $services = $_POST['services'] ?? [];
            if (!is_array($services)) throw new InvalidArgumentException('Select the services this model supports.');
            vp3_ai_service_save_model_v1(
                $pdo,
                $provider,
                vp3_admin_ai_service_post_string_v1('model'),
                vp3_admin_ai_service_post_string_v1('label'),
                $services
            );
            flash('notice', 'Provider model saved.');
            redirect(url('/admin/ai.php?models='.$provider).'#provider-models-'.$provider);
        }
        if ($action === 'provider_model_command') {
            $provider = vp3_admin_ai_service_post_string_v1('provider');
            if (!in_array($provider, ['openai', 'anthropic'], true)) throw new InvalidArgumentException('Select a valid provider.');
            $testModel = vp3_admin_ai_service_post_string_v1('test_model');
            $removeModel = vp3_admin_ai_service_post_string_v1('remove_model');
            if (($testModel === '') === ($removeModel === '')) throw new InvalidArgumentException('Select a model action.');
            if ($removeModel !== '') {
                vp3_ai_service_remove_model_v1($pdo, $provider, $removeModel);
                flash('notice', 'Model registration removed.');
            } else {
                $result = vp3_ai_service_test_model_v1($pdo, current_user(), $provider, $testModel);
                if ($result['ok']) {
                    $resolvedModel = $result['resolved_model'] ?? $testModel;
                    $detail = $resolvedModel === $testModel ? '' : ' The provider returned '.$resolvedModel.'.';
                    flash('notice', 'The installation key can retrieve '.$testModel.'.'.$detail);
                } else {
                    $status = empty($result['status']) ? '' : ' (HTTP '.(int)$result['status'].')';
                    flash('error', $result['error'].$status);
                }
            }
            redirect(url('/admin/ai.php?models='.$provider).'#provider-models-'.$provider);
        }
        if ($action === 'save_service_route') {
            $service = vp3_admin_ai_service_post_string_v1('service');
            if (empty(vp3_ai_service_catalog_v1()[$service]['wired'])) throw new InvalidArgumentException('Select an available service.');
            vp3_ai_service_save_route_v1($pdo, $service, vp3_admin_ai_service_route_choice_v1('primary'), vp3_admin_ai_service_route_choice_v1('fallback'));
            flash('notice', 'AI service route saved.');
            redirect(url('/admin/ai.php?route='.$service).'#ai-service-route-'.$service);
        }
        if ($action === 'save') {
            $systemAgentName = trim(preg_replace('/\s+/u', ' ', (string)($_POST['system_agent_name'] ?? '')) ?? '');
            if ($systemAgentName === '') {
                throw new RuntimeException('Enter a system agent name.');
            }
            if (mb_strlen($systemAgentName) > 80) {
                throw new RuntimeException('System agent name must be 80 characters or fewer.');
            }

            $activeProvider = trim((string)($_POST['active_provider'] ?? 'local'));
            if (!ai_valid_provider($activeProvider)) {
                throw new RuntimeException('Select a valid active chat provider.');
            }

            $openaiModel = trim((string)($_POST['openai_model'] ?? 'gpt-5.6-luna'));
            $anthropicModel = trim((string)($_POST['anthropic_model'] ?? 'claude-haiku-5-5'));

            if (!ai_valid_model('openai', $openaiModel)) {
                throw new RuntimeException('Select a valid OpenAI model.');
            }
            if (!ai_valid_model('anthropic', $anthropicModel)) {
                throw new RuntimeException('Select a valid Claude model.');
            }

            $imageModel=(string)($_POST['image_model']??vp3_image_settings_v1()['model']);
            if(!isset(vp3_image_models_v1()[$imageModel]))throw new RuntimeException('Select a supported image model.');
            save_setting('ai_image_enabled',isset($_POST['image_enabled'])?'1':'0');
            save_setting('ai_image_model',$imageModel);

            save_setting('system_agent_name', $systemAgentName);
            save_setting('ai_active_provider', $activeProvider);
            save_setting('ai_openai_enabled', isset($_POST['openai_enabled']) ? '1' : '0');
            save_setting('ai_openai_model', $openaiModel);
            save_setting('ai_anthropic_enabled', isset($_POST['anthropic_enabled']) ? '1' : '0');
            save_setting('ai_anthropic_model', $anthropicModel);

            $openaiKey = trim((string)($_POST['openai_api_key'] ?? ''));
            $anthropicKey = trim((string)($_POST['anthropic_api_key'] ?? ''));

            // Prevent a recent background receipt from certifying a replacement key.
            if ($openaiKey !== '' || !empty($_POST['remove_openai_key'])) save_setting('ai_openai_changed_epoch', (string)time());
            if ($anthropicKey !== '' || !empty($_POST['remove_anthropic_key'])) save_setting('ai_anthropic_changed_epoch', (string)time());
            if (!empty($_POST['remove_openai_key'])) {
                save_setting('ai_openai_api_key', '');
            } elseif ($openaiKey !== '') {
                save_setting('ai_openai_api_key', ai_encrypt_secret($openaiKey));
            }

            if (!empty($_POST['remove_anthropic_key'])) {
                save_setting('ai_anthropic_api_key', '');
            } elseif ($anthropicKey !== '') {
                save_setting('ai_anthropic_api_key', ai_encrypt_secret($anthropicKey));
            }

            $cpanelServer = vp3_cloud_hosting_normalize_cpanel_server_v100((string)($_POST['cpanel_server'] ?? ''));
            $cpanelUsername = trim((string)($_POST['cpanel_username'] ?? ''));
            if (mb_strlen($cpanelUsername) > 64 || ($cpanelUsername !== '' && !preg_match('/^[A-Za-z0-9._-]+$/', $cpanelUsername))) {
                throw new RuntimeException('Enter a valid cPanel username.');
            }
            save_setting('hosting_cpanel_server', $cpanelServer);
            save_setting('hosting_cpanel_username', $cpanelUsername);

            $cpanelZone = trim((string)($_POST['cpanel_zone_domain'] ?? ''));
            $hostingIngress = trim((string)($_POST['hosting_public_ingress_hostname'] ?? ''));
            if ($cpanelZone !== '') {
                $cpanelZone = vp3_cloud_hosting_v110_normalize_domain($cpanelZone, 'cPanel DNS zone domain');
            }
            if ($hostingIngress !== '') {
                $hostingIngress = vp3_cloud_hosting_v110_normalize_domain($hostingIngress, 'Cloud Hosting ingress hostname');
            }
            save_setting('hosting_cpanel_zone_domain', $cpanelZone);
            save_setting('hosting_public_ingress_hostname', $hostingIngress);

            $cpanelToken = trim((string)($_POST['cpanel_api_token'] ?? ''));
            if ($cpanelToken !== '' && ($cpanelServer === '' || $cpanelUsername === '')) {
                throw new RuntimeException('Enter the cPanel API server and username before saving a cPanel API token.');
            }
            if (!empty($_POST['remove_cpanel_token'])) {
                save_setting('hosting_cpanel_api_token', '');
            } elseif ($cpanelToken !== '') {
                save_setting('hosting_cpanel_api_token', ai_encrypt_secret($cpanelToken));
            }

            flash('notice', 'AI, API, and system agent settings saved.');
            redirect(url('/admin/ai.php?provider_settings=1').'#provider-api-settings');
        }

        if ($action === 'test_cpanel') {
            $result = vp3_cloud_hosting_v110_cpanel_call('uapi', 'DomainInfo', 'list_domains');
            flash('notice', 'cPanel connected successfully over secure UAPI.');
            redirect(url('/admin/ai.php'));
        }

        if ($action === 'test') {
            $provider = trim((string)($_POST['provider'] ?? ''));
            $chatTest = $provider === 'chat';
            $voiceTest = $provider === 'elevenlabs';
            $result = $chatTest ? ai_test_chat_connection(current_user()) : ($voiceTest ? ai_test_elevenlabs_connection() : ai_test_provider($provider));
            $label = $chatTest ? 'Cloud Chat' : ($voiceTest ? 'ElevenLabs' : ($provider === 'openai' ? 'OpenAI' : 'Claude'));

            if ($result['ok'] ?? false) {
                flash(
                    'notice',
                    $label .
                    ' connected successfully using ' .
                    (string)($result['model'] ?? ai_provider_model($provider)) .
                    ($chatTest ? '. Fresh text and streaming AI replies verified with the ' . ($result['credential_source'] === 'account' ? 'account' : 'saved system') . ' key.' : ($voiceTest ? '. Audio received for voice ' . (string)$result['voice_id'] . '.' : '.'))
                );
            } else {
                $detail = (string)($result['error'] ?? 'Unknown provider error.');
                if (!empty($result['failure_code'])) $detail .= ' [' . (string)$result['failure_code'] . ']';
                if (!empty($result['status'])) $detail .= ' (HTTP ' . (int)$result['status'] . ')';
                flash(
                    'error',
                    $label . ' test failed' . ($chatTest ? ' at ' . (string)($result['stage'] ?? 'connection') : '') . ': ' . $detail
                );
            }

            redirect(url('/admin/ai.php').'#connection-tests');
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        redirect(match ($action) {
            'save_coding_models' => url('/admin/ai.php').'#coding-models',
            'save' => url('/admin/ai.php?provider_settings=1').'#provider-api-settings',
            default => url('/admin/ai.php'),
        });
    }
}

$catalog = ai_model_catalog();
$activeProvider = ai_active_provider();
$credentialKeyState = ai_master_key_state();
$encryptedCredentialsExist = ai_saved_encrypted_credentials_exist();
$openaiCredentialState = ai_encrypted_secret_state((string)setting('ai_openai_api_key', ''));
$anthropicCredentialState = ai_encrypted_secret_state((string)setting('ai_anthropic_api_key', ''));
$cpanelCredentialState = ai_encrypted_secret_state((string)setting('hosting_cpanel_api_token', ''));
$cpanelPublicState = vp3_cloud_hosting_cpanel_public_state_v100();
$credentialRecoveryMessage = $encryptedCredentialsExist && $credentialKeyState !== 'ready'
    ? ai_credential_state_message($credentialKeyState, 'API')
    : '';

$adminTitle = 'AI / API Settings';
$adminActive = 'ai';
require __DIR__ . '/_header.php';
?>
<div class="ai-admin-page">
<?php if ($credentialRecoveryMessage !== ''): ?>
<div class="vp3-alert error" role="alert">
  <strong>API credential recovery required.</strong>
  <?php if ($credentialRecoveryRequired): ?>
  Your saved keys are locked. Reconnect the services using the form below. Their existing database values will be kept as recovery data.
  <?php else: ?>
  <?= e($credentialRecoveryMessage) ?>
  The deploy process must preserve <code>/private/ai-key.php</code>; do not create a replacement key unless the original cannot be recovered.
  <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($credentialKeyState === 'missing_key' && $encryptedCredentialsExist): ?>
<section class="panel" id="credential-recovery" aria-labelledby="credential-recovery-heading">
  <h2 id="credential-recovery-heading">Restore Chat and voice access</h2>
  <p>Your provider keys are still saved in the database. This installation is missing the file needed to unlock them. Choose a recovery method below.</p>
  <?php if (is_file(ai_private_dir().'/.ai-credential-recovery.json')): ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="reconnect_credentials">
    <input type="hidden" name="confirm_reconnection" value="1">
    <p>A reconnection was interrupted. Resume it using the saved recovery data.</p>
    <button class="btn" type="submit">Finish interrupted reconnection</button>
  </form>
  <?php else: ?>
  <details>
    <summary>Restore the original encryption file from a backup</summary>
    <p>This validates the backup against saved site, personal account and hosted-domain credentials before restoring it. Database values stay unchanged.</p>
    <form method="post" enctype="multipart/form-data" class="grid-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="restore_credentials">
      <label class="field full">Original ai-key.php file<input type="file" name="original_key_file" accept=".php" required></label>
      <button class="btn" type="submit">Validate and restore original file</button>
    </form>
  </details>
  <div>
    <h3>Reconnect saved services</h3>
    <p>Enter the API keys for the services below, then select Reconnect saved services. Your provider, model and voice selections will be kept.</p>
    <?php if (ai_recovery_dependent_secrets($pdo)): ?>
    <p role="alert">Personal account or hosted-domain credentials also depend on the original file. Restore that file to preserve those credentials; site reconnection is unavailable.</p>
    <?php else: ?>
    <form method="post" class="grid-form" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reconnect_credentials">
      <?php foreach (ai_recovery_saved($pdo) as $name => $unused): ?>
      <label class="field full"><?= e(ai_recovery_labels()[$name]) ?> API key
        <input type="password" name="recovery_keys[<?= e($name) ?>]" autocomplete="new-password" maxlength="4000" required>
      </label>
      <?php endforeach; ?>
      <label class="field full"><span><input type="checkbox" name="confirm_reconnection" value="1" required> I do not have the original backup file. Reconnect these services and keep the old encrypted values as recovery data.</span></label>
      <button class="btn" type="submit">Reconnect saved services</button>
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php vp3_admin_coding_models_v1($pdo); ?>

<?php if (!$credentialRecoveryRequired): ?>
<details class="panel ai-overview-panel ai-admin-disclosure" id="provider-api-settings" <?= ($_GET['provider_settings'] ?? '') === '1' ? 'open' : '' ?>>
  <summary>Provider and API settings</summary>
  <div class="ai-settings-heading">
    <div>
      <p class="muted">Manage the system agent, shared provider credentials, image generation, and Cloud Hosting.</p>
    </div>
    <div class="ai-provider-status">
      <span>Default Chat provider</span>
      <strong><?= e(ai_provider_labels()[$activeProvider] ?? 'Local Retrieval Only') ?></strong>
    </div>
  </div>

  <form class="grid-form" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">

    <div class="field full">
      <label for="system_agent_name">System Agent Name</label>
      <input id="system_agent_name" name="system_agent_name" maxlength="80" required value="<?= e(system_agent_name()) ?>">
      <small>This is the universal AI name shown to users who have not created a named personal agent. User-owned agents are powered by this system but keep their own names.</small>
    </div>

    <div class="field full">
      <label for="active_provider">Default VP3 Cloud Chat Provider</label>
      <select id="active_provider" name="active_provider">
        <?php foreach (ai_provider_labels() as $value => $label): ?>
          <option value="<?= e($value) ?>" <?= $activeProvider === $value ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
      <small>Used for VP3 Cloud Conversation when its service route inherits the default setup.</small>
    </div>

    <section class="ai-provider-card field full">
      <div class="ai-provider-card-head">
        <div>
          <span class="ai-provider-mark">O</span>
          <div>
            <h3>OpenAI</h3>
            <p>Chat, coding, and image generation</p>
          </div>
        </div>

        <label class="ai-toggle">
          <input type="checkbox" name="openai_enabled" value="1" <?= ai_provider_enabled('openai') ? 'checked' : '' ?>>
          <span></span>
          <strong>Enabled</strong>
        </label>
      </div>

      <div class="ai-provider-fields">
        <div class="field">
          <label for="openai_model">Default chat model</label>
          <select id="openai_model" name="openai_model">
            <?php foreach ($catalog['openai'] as $model => $label): ?>
              <option value="<?= e($model) ?>" <?= ai_provider_model('openai') === $model ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field">
          <label for="openai_api_key">OpenAI API Key</label>
          <input id="openai_api_key" name="openai_api_key" type="password" autocomplete="new-password" placeholder="<?= ai_provider_has_saved_key('openai') ? 'Saved encrypted key' . ($openaiCredentialState === 'ready' ? ' ••••••' . e(ai_key_suffix('openai')) : '') : 'sk-…' ?>">
          <small><?= ai_provider_has_saved_key('openai') ? e($openaiCredentialState === 'ready' ? 'An encrypted API key is saved. Leave blank to keep it.' : ai_credential_state_message($openaiCredentialState, 'OpenAI')) : 'No OpenAI API key is saved.' ?></small>
        </div>
      </div>

      <div class="ai-provider-fields">
        <label class="admin-inline-check"><input type="checkbox" name="image_enabled" value="1" <?= vp3_image_settings_v1()['enabled'] ? 'checked' : '' ?>> Enable image generation in Chat</label>
        <label class="field">Default image model<select name="image_model"><?php foreach(vp3_image_models_v1() as $key=>$label): ?><option value="<?= e($key) ?>" <?= vp3_image_settings_v1()['model']===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
        <p>VP3 Cloud image generation uses the saved installation OpenAI key and the account's AI allowance. Image requests appear on the private Chat canvas.</p>
      </div>

      <?php if (ai_provider_has_saved_key('openai')): ?>
        <label class="admin-inline-check ai-remove-key"><input type="checkbox" name="remove_openai_key" value="1"> Remove saved OpenAI key</label>
      <?php endif; ?>

      <div class="ai-provider-actions">
        <span class="ai-ready-state <?= ai_provider_ready('openai') ? 'ready' : '' ?>">
          <?= ai_provider_ready('openai') ? 'Ready' : 'Not ready' ?>
        </span>
      </div>
    </section>

    <section class="ai-provider-card field full">
      <div class="ai-provider-card-head">
        <div>
          <span class="ai-provider-mark">C</span>
          <div>
            <h3>Claude / Anthropic</h3>
            <p>Messages API · Claude Code-compatible Anthropic API credential</p>
          </div>
        </div>

        <label class="ai-toggle">
          <input type="checkbox" name="anthropic_enabled" value="1" <?= ai_provider_enabled('anthropic') ? 'checked' : '' ?>>
          <span></span>
          <strong>Enabled</strong>
        </label>
      </div>

      <div class="ai-provider-fields">
        <div class="field">
          <label for="anthropic_model">Default chat model</label>
          <select id="anthropic_model" name="anthropic_model">
            <?php foreach ($catalog['anthropic'] as $model => $label): ?>
              <option value="<?= e($model) ?>" <?= ai_provider_model('anthropic') === $model ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="field">
          <label for="anthropic_api_key">Anthropic API Key</label>
          <input id="anthropic_api_key" name="anthropic_api_key" type="password" autocomplete="new-password" placeholder="<?= ai_provider_has_saved_key('anthropic') ? 'Saved encrypted key' . ($anthropicCredentialState === 'ready' ? ' ••••••' . e(ai_key_suffix('anthropic')) : '') : 'sk-ant-…' ?>">
          <small><?= ai_provider_has_saved_key('anthropic') ? e($anthropicCredentialState === 'ready' ? 'An encrypted API key is saved. Leave blank to keep it.' : ai_credential_state_message($anthropicCredentialState, 'Anthropic')) : 'No Anthropic API key is saved.' ?></small>
        </div>
      </div>

      <?php if (ai_provider_has_saved_key('anthropic')): ?>
        <label class="admin-inline-check ai-remove-key"><input type="checkbox" name="remove_anthropic_key" value="1"> Remove saved Claude / Anthropic key</label>
      <?php endif; ?>

      <div class="ai-provider-actions">
        <span class="ai-ready-state <?= ai_provider_ready('anthropic') ? 'ready' : '' ?>">
          <?= ai_provider_ready('anthropic') ? 'Ready' : 'Not ready' ?>
        </span>
      </div>
    </section>

    <section class="ai-provider-card field full">
      <div class="ai-provider-card-head">
        <div>
          <span class="ai-provider-mark">H</span>
          <div>
            <h3>Hosting / cPanel API</h3>
            <p>Cloud Hosting provisioning · cPanel API token over HTTPS</p>
          </div>
        </div>
        <span class="ai-ready-state <?= !empty($cpanelPublicState['configured']) ? 'ready' : '' ?>">
          <?= !empty($cpanelPublicState['configured']) ? 'Ready' : 'Not ready' ?>
        </span>
      </div>

      <div class="ai-provider-fields">
        <div class="field">
          <label for="cpanel_server">cPanel API Server</label>
          <input id="cpanel_server" name="cpanel_server" autocomplete="off" value="<?= e((string)setting('hosting_cpanel_server', '')) ?>" placeholder="https://server.example.com:2083">
          <small>Secure cPanel UAPI endpoint. Port 2083 is required.</small>
        </div>

        <div class="field">
          <label for="cpanel_username">cPanel Username</label>
          <input id="cpanel_username" name="cpanel_username" maxlength="64" autocomplete="off" value="<?= e((string)setting('hosting_cpanel_username', '')) ?>">
          <small>The cPanel account username used in API authentication.</small>
        </div>

        <div class="field">
          <label for="cpanel_api_token">cPanel API Token</label>
          <input id="cpanel_api_token" name="cpanel_api_token" type="password" autocomplete="new-password" placeholder="<?= trim((string)setting('hosting_cpanel_api_token', '')) !== '' ? 'Saved encrypted token' . ($cpanelCredentialState === 'ready' ? ' ••••••' . e((string)($cpanelPublicState['token_suffix'] ?? '')) : '') : 'Paste cPanel API token' ?>">
          <small><?= trim((string)setting('hosting_cpanel_api_token', '')) !== '' ? e($cpanelCredentialState === 'ready' ? 'An encrypted cPanel API token is saved. Leave blank to keep it.' : ai_credential_state_message($cpanelCredentialState, 'cPanel')) : 'No cPanel API token is saved.' ?></small>
        </div>

        <div class="field">
          <label for="cpanel_zone_domain">Managed DNS Zone</label>
          <input id="cpanel_zone_domain" name="cpanel_zone_domain" autocomplete="off" value="<?= e((string)setting('hosting_cpanel_zone_domain', '')) ?>" placeholder="vp3.example.com">
          <small>Hosted customer subdomains must be children of this cPanel-managed DNS zone.</small>
        </div>

        <div class="field">
          <label for="hosting_public_ingress_hostname">Cloud Hosting Ingress</label>
          <input id="hosting_public_ingress_hostname" name="hosting_public_ingress_hostname" autocomplete="off" value="<?= e((string)setting('hosting_public_ingress_hostname', '')) ?>" placeholder="hosting-edge.example.net">
          <small>cPanel creates CNAME records to this Cloud edge. TLS remains Cloud-edge authority.</small>
        </div>
      </div>

      <?php if (trim((string)setting('hosting_cpanel_api_token', '')) !== ''): ?>
        <label class="admin-inline-check ai-remove-key"><input type="checkbox" name="remove_cpanel_token" value="1"> Remove saved cPanel API token</label>
      <?php endif; ?>

      <div class="ai-provider-actions">
        <small>Cloud Hosting uses the account-level cPanel API token for UAPI health checks and cPanel DNS provisioning. The token is encrypted with the same private credential key as the AI provider keys.</small>
      </div>
    </section>

    <div class="field full actions">
      <button class="btn primary" type="submit">Save AI / API Settings</button>
    </div>
  </form>
</details>

<details class="panel ai-admin-disclosure" id="advanced-model-settings" <?= isset($_GET['models']) || isset($_GET['route']) ? 'open' : '' ?>>
  <summary>Advanced model settings</summary>
<?php foreach (['openai', 'anthropic'] as $provider): ?>
  <form id="ai-model-save-<?= e($provider) ?>" method="post" hidden>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_provider_model">
    <input type="hidden" name="provider" value="<?= e($provider) ?>">
  </form>
  <form id="ai-model-command-<?= e($provider) ?>" method="post" hidden>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="provider_model_command">
    <input type="hidden" name="provider" value="<?= e($provider) ?>">
  </form>
  <section class="ai-provider-card">
    <h3><?= e(ai_provider_labels()[$provider]) ?></h3>
    <?php vp3_admin_ai_service_provider_registry_v1($pdo, $provider); ?>
  </section>
<?php endforeach; ?>
<?php vp3_admin_ai_service_routes_v1($pdo); ?>
</details>

<?php endif; ?>
<div class="panel" id="connection-tests">
  <h2>Connection Tests</h2>
  <p class="muted">Save edits before testing. Cloud Chat checks fresh text and conversational AI responses. ElevenLabs checks audio generation with the configured voice.</p>

  <div class="actions">
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="test">
      <input type="hidden" name="provider" value="chat">
      <button class="btn primary" type="submit">Test Cloud Chat</button>
    </form>
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="test">
      <input type="hidden" name="provider" value="openai">
      <button class="btn" type="submit">Test OpenAI</button>
    </form>

    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="test">
      <input type="hidden" name="provider" value="anthropic">
      <button class="btn" type="submit">Test Claude</button>
    </form>

    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="test_cpanel">
      <button class="btn" type="submit" <?= empty($cpanelPublicState['configured']) ? 'disabled' : '' ?>>Test cPanel</button>
    </form>
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="test">
      <input type="hidden" name="provider" value="elevenlabs">
      <button class="btn" type="submit">Test ElevenLabs</button>
    </form>
  </div>
</div>

<div class="panel">
  <h2>Credential Security</h2>
  <p class="muted">API keys are encrypted before being stored in the database. The local encryption key is created at <code>/private/ai-key.php</code> the first time a credential is saved. Back up that file with your private site configuration. Production deploy packages must never replace the <code>/private</code> runtime directory; without the original key, existing saved API credentials cannot be decrypted.</p>
</div>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
