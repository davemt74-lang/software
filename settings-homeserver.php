<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require_permission('account.access');
$user = current_user();
if (!$user) redirect(url('/login.php'));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#f4f5f7">
<title><?= e(system_agent_name()) ?> | HomeServer</title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>">
<link rel="stylesheet" href="<?= e(url('/account.css?v=account-light-20260904')) ?>">
<link rel="stylesheet" href="<?= e(url('/homeserver-settings-v1200.css?v=continuity-permissions-20261007')) ?>">
<link rel="stylesheet" href="<?= e(url('/homeserver-device-code-v1.css?v=1')) ?>">
</head>
<body>
<div class="chat-app">
  <?php $workspaceSidebarUser=$user;$workspaceSidebarActive='homeserver';require __DIR__.'/includes/workspace-sidebar-v82.php'; ?>
  <div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
  <main class="chat-main account-chat-main">
    <header class="chat-topbar">
      <button class="chat-icon-button mobile-only" id="openChatSidebar" type="button" aria-label="Open settings menu">☰</button>
      <div class="chat-topbar-title"><strong>Settings</strong><span>HomeServer</span></div>
      <div class="chat-topbar-actions"><a class="account-shell-button" href="<?= e(url('/client-updates.php#homeserver')) ?>">Client Updates</a><a class="account-shell-button" href="<?= e(url('/account.php')) ?>">My Account</a></div>
    </header>

    <section class="hs-settings" data-homeserver-settings data-api="<?= e(url('/api/homeserver-connection-v1200.php')) ?>" data-acceptance-api="<?= e(url('/api/homeserver-acceptance-v247.php')) ?>" data-csrf="<?= e(csrf_token()) ?>">
      <div class="hs-settings-inner">
        <nav class="hs-breadcrumb" aria-label="Settings breadcrumb"><a href="<?= e(url('/account.php')) ?>">Settings</a><span>›</span><strong>HomeServer</strong></nav>
        <p style="margin:12px 0"><a href="<?= e(url('/settings-ai-providers.php')) ?>">Manage Cloud AI provider keys and compute source ↗</a></p>

        <header class="hs-hero">
          <div><span class="hs-eyebrow">Private AI connection</span><h1>HomeServer</h1><p>Keep private AI knowledge, tools, models, credentials and personal context on your own computer while VP3 connects through the secure outbound HTTPS channel.</p></div>
          <div class="hs-state-pill" id="hsStatePill" data-state="loading"><span></span><strong id="hsStateLabel">Checking…</strong></div>
        </header>

        <div class="hs-alert" id="hsAlert" hidden role="status" aria-live="polite"></div>

        <section class="hs-device-claim" data-hs-device-claim data-api="<?= e(url('/api/homeserver-device-code-v1.php')) ?>" data-csrf="<?= e(csrf_token()) ?>">
  <small class="hs-eyebrow">PAIR DIRECTLY FROM YOUR AGENT</small><h2>Enter the code shown by HomeServer</h2>
  <p>In HomeServer Agent Chat, select Connect VP3 Cloud. Enter the temporary 12-character device code below. HomeServer completes the secure connection automatically.</p>
  <form class="hs-device-code-row"><label for="hsDeviceCode">Device code</label>
  <input id="hsDeviceCode" type="text" autocomplete="off" spellcheck="false" maxlength="14" placeholder="XXXX-XXXX-XXXX" required>
  <button type="submit">Connect HomeServer</button></form>
  <p role="status" aria-live="polite">Codes expire after 15 minutes. You can also use the existing Cloud-generated token below.</p>
</section>
        <section class="hs-card hs-connect-card" id="hsConnectCard">
          <div class="hs-card-head"><div><small>Connection</small><h2 id="hsConnectionTitle">Checking HomeServer</h2><p id="hsConnectionDetail">Loading connection state.</p></div></div>

          <div class="hs-stepper" id="hsStepper" hidden aria-label="Pairing steps">
            <div class="hs-step" data-step="1"><span>1</span><div><strong>Generate in VP3 Cloud</strong><small>Create an account-bound one-time pairing token below.</small></div></div>
            <div class="hs-step" data-step="2"><span>2</span><div><strong>Paste and pair</strong><small>Open HomeServer → VP3 Cloud Connection, paste the VP3 token, and click Pair. HomeServer connects automatically.</small></div></div>
          </div>

          <div class="hs-claim-form" id="hsTokenPanel" hidden>
            <label>VP3 account pairing token</label>
            <div><button class="hs-button primary" id="hsGenerateToken" type="button">Generate Pairing Token</button></div>
            <small>VP3 creates this token for your signed-in account. It expires after 15 minutes and can be redeemed only once by the HomeServer that submits its private device identity.</small>
          </div>

          <div class="hs-approval" id="hsTokenResult" hidden>
            <span>One-time VP3 pairing token</span>
            <strong id="hsPairingToken">—</strong>
            <p>Copy this token now. Open HomeServer → VP3 Cloud Connection, paste it, and click Pair. HomeServer configures the secure two-way VP3 HTTPS connection automatically. VP3 does not show this raw token again after you leave or refresh this page.</p>
            <div class="hs-actions"><button class="hs-button" id="hsCopyToken" type="button">Copy token</button><button class="hs-button quiet" id="hsRegenerateToken" type="button">Generate new token</button></div>
          </div>

          <div class="hs-actions" id="hsConnectedActions" hidden>
            <button class="hs-button primary" id="hsTestConnection" type="button">Test Connection</button>
            <button class="hs-button" id="hsReconnect" type="button">Reconnect</button>
            <button class="hs-button danger" id="hsDisconnect" type="button">Disconnect</button>
          </div>
          <div class="hs-actions" id="hsDisconnectedActions" hidden>
            <button class="hs-button danger-outline" id="hsRemove" type="button">Remove Cloud pairing</button>
          </div>
          <div class="hs-actions" id="hsRecoveryActions" hidden>
            <button class="hs-button primary" id="hsStartOver" type="button">Start new pairing</button>
            <span class="hs-action-note">Clears the stale Cloud pairing and generates a fresh 15-minute VP3 account token.</span>
          </div>
        </section>

        <section class="hs-card" id="hsProtectionR7" aria-labelledby="hsProtectionTitle">
          <div class="hs-card-head"><div>
            <small>Private records · View locked</small>
            <h2 id="hsProtectionTitle">Data Protection &amp; Recovery</h2>
            <p>A recent connection cannot verify a saved change. On your HomeServer, open <strong>Setup &amp; Diagnostics → System Health</strong> to check independent copies, backup age and the last verified restore.</p>
          </div></div>
          <dl class="hs-info-grid">
            <div><dt>Protection status</dt><dd>Unknown</dd></div>
            <div><dt>Backup coverage</dt><dd>Private</dd></div>
            <div><dt>Restore controls</dt><dd>Local owner only</dd></div>
          </dl>
        </section>

        <?php $eyesCardClass="hs-card";$eyesCardSite="";require __DIR__."/includes/tracky-agent-eyes-card-v1g4.php"; ?>
        <script src="<?= e(url("/tracky-agent-eyes-v1g4.js")) ?>" defer></script>

        <section class="hs-card" id="hsConnectionInfo" hidden>
          <div class="hs-card-head"><div><small>Connection details</small><h2>Your HomeServer</h2><p>Only connection and capability information needed by VP3 is shown here.</p></div><button class="hs-button quiet" id="hsRefresh" type="button">Refresh</button></div>
          <dl class="hs-info-grid">
            <div><dt>HomeServer</dt><dd id="hsDeviceName">—</dd></div>
            <div><dt>Connection record</dt><dd id="hsSaved">—</dd></div>
            <div><dt>Availability</dt><dd id="hsAvailability">—</dd></div>
            <div><dt>Update status</dt><dd id="hsUpdate">—</dd></div>
            <div><dt>Capability readiness</dt><dd id="hsReadiness">—</dd></div>
            <div><dt>Blocker</dt><dd id="hsBlocker">—</dd></div>
            <div><dt>Device</dt><dd id="hsDeviceId">—</dd></div>
            <div><dt>Transport</dt><dd id="hsRelayStatus">—</dd></div>
            <div><dt>Last successful contact</dt><dd id="hsLastSeen">—</dd></div>
            <div><dt>Version</dt><dd id="hsVersion">—</dd></div>
            <div><dt>Reconnect</dt><dd id="hsReconnectStatus">—</dd></div>
            <div><dt>Last verified round trip</dt><dd id="hsRoundTripStatus">Not tested</dd></div>
            <div><dt>Shared Agent sync</dt><dd id="hsSharedSync">Not yet</dd></div>
            <div><dt>Agent Brain</dt><dd id="hsBrainStatus">Checking…</dd></div>
          </dl>
        </section>

        <section class="hs-card" id="hsCapabilitiesCard" hidden>
          <div class="hs-card-head"><div><small>Authorized capabilities</small><h2>Available to VP3</h2><p>HomeServer remains the source of truth. VP3 receives only the scopes and capability projection authorized for this pairing.</p></div></div>
          <div class="hs-chips" id="hsCapabilities"><span>None reported</span></div>
        </section>
        <section class="hs-card" id="hsConnectorAccess" data-api="<?= e(url('/api/homeserver-status.php')) ?>" hidden>
          <div class="hs-card-head"><div><small>Optional access</small><h2>Scheduling and Commerce</h2>
            <p id="hsConnectorSummary"></p>
          </div></div>
          <div data-connector="scheduling" hidden>
            <div class="hs-actions"><strong>Scheduling</strong><span role="status"></span></div>
            <div class="hs-actions" data-controls></div>
          </div>
          <div data-connector="commerce_agent" hidden>
            <div class="hs-actions"><strong>Commerce</strong><span role="status"></span></div>
            <div class="hs-actions" data-controls></div>
          </div>
          <p class="hs-action-note" role="status" id="hsConnectorNotice" hidden></p>
        </section>

        <section class="hs-card" data-hs-model-inventory data-api="<?= e(url('/api/homeserver-model-inventory-v1.php')) ?>" data-csrf="<?= e(csrf_token()) ?>">
          <div class="hs-card-head">
            <div><small>Model management</small><h2>Model Inventory</h2><p>Discover models reported by your paired HomeServer. Discovery does not verify local execution or authorize specialist assignments.</p></div>
            <button class="hs-button quiet" type="button" data-inventory-refresh disabled>Refresh models</button>
          </div>
          <p class="hs-action-note" data-inventory-status role="status" aria-live="polite">Connect HomeServer to discover models.</p>
          <dl class="hs-info-grid" data-inventory-summary hidden>
            <div><dt>Configured Ollama model</dt><dd data-inventory-default>—</dd></div>
            <div><dt>Discovered models</dt><dd data-inventory-count>0</dd></div>
            <div><dt>Last checked</dt><dd data-inventory-time>—</dd></div>
          </dl>
          <div data-inventory-list hidden></div>
        </section>

        <section class="hs-card" id="hsReleaseAcceptanceCard" hidden>
          <div class="hs-card-head">
            <div><small>HomeServer 2.4</small><h2>Unified release acceptance</h2><p>Run a zero-token, read-only final v2.4 check across continuity, reconciliation, native authority, privacy, retained v2.3 execution safety, and Windows release packaging.</p></div>
            <button class="hs-button quiet" id="hsRunReleaseAcceptance" type="button">Run acceptance</button>
          </div>
          <div class="hs-info-grid">
            <div><dt>Release status</dt><dd id="hsReleaseAcceptanceStatus">Not tested</dd></div>
            <div><dt>Checks</dt><dd id="hsReleaseAcceptanceSummary">0 ready · 0 warnings · 0 blocked</dd></div>
          </div>
          <div class="hs-chips" id="hsReleaseAcceptanceChecks"><span>No release acceptance has been run.</span></div>
        </section>

        <details class="hs-card hs-advanced" id="hsAdvanced">
          <summary><span><small>Advanced</small><strong>Connection details</strong></span><span>＋</span></summary>
          <div class="hs-advanced-body"><dl class="hs-info-grid"><div><dt>Pairing protocol</dt><dd>account-token-v1</dd></div><div><dt>Transport</dt><dd>VP3 HTTPS Relay</dd></div><div><dt>Cloud build</dt><dd id="hsBuild">—</dd></div><div><dt>Paired scopes</dt><dd id="hsScopeCount">—</dd></div></dl></div>
        </details>
      </div>
    </section>
  </main>
</div>
<script src="<?= e(url('/member-shell-v77.js')) ?>"></script>
<script src="<?= e(url('/homeserver-settings-v1210.js?v=continuity-permissions-20261007-r7-3')) ?>" defer></script>
<script src="<?= e(url('/homeserver-device-code-v1.js?v=2')) ?>" defer></script>
<script src="<?= e(url('/homeserver-model-inventory-v1.js?v=1-r7-2')) ?>" defer></script>
</body>
</html>
