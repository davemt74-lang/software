<?php
declare(strict_types=1);
if(is_file(__DIR__.'/includes/cloud-process-debug-v1.php')){require_once __DIR__.'/includes/cloud-process-debug-v1.php';Vp3CloudProcessV1::begin();}

header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Permissions-Policy: geolocation=(self), camera=(self), microphone=(self)');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; img-src 'self' blob: https://tile.openstreetmap.org; media-src 'self' blob: mediastream:; frame-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
if (($_GET['shopping']??'')==='offline') { readfile(__DIR__.'/phone-offline-shopping.html'); exit; }
$shared=[];
if (($_GET['receive']??'')==='1' && ($_SERVER['REQUEST_METHOD']??'')==='POST') {
    foreach (['title','text','url'] as $key) {
        if (is_string($_POST[$key]??null)) $shared[$key]=mb_substr($_POST[$key],0,10000);
    }
    if (isset($_FILES['photo'])) {
        $file=$_FILES['photo'];
        if ($file['error']===UPLOAD_ERR_OK && $file['size']>0 && $file['size']<=8388608 && is_uploaded_file($file['tmp_name'])) {
            $info=@getimagesize($file['tmp_name']);
            if ($info && in_array($info['mime'],['image/jpeg','image/png','image/webp'],true)) {
                $shared['photo']=['mime'=>$info['mime'],'bytes'=>base64_encode(file_get_contents($file['tmp_name']))];
            }
        }
        if (!isset($shared['photo'])) $shared['error']='Choose a JPEG, PNG or WebP photo up to 8 MB.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover,interactive-widget=resizes-content">
  <meta name="referrer" content="no-referrer">
  <title>VP3 Phone</title>
  <meta name="theme-color" content="#111111">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="VP3 Phone">
  <link rel="manifest" href="phone-app.webmanifest">
  <link rel="apple-touch-icon" sizes="180x180" href="assets/phone-pwa/icon-180.png">
  <script src="page-navigation-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/page-navigation-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-pwa-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-pwa-v1.js'), 0, 12) ?>" defer></script>
  <link rel="stylesheet" href="assets/phone-map/leaflet.css">
  <script src="assets/phone-map/leaflet.js" defer></script>
  <link rel="stylesheet" href="phone-location-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-location-v1.css'), 0, 12) ?>">
  <link rel="stylesheet" href="phone-trip-status-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-trip-status-v1.css'), 0, 12) ?>">
  <script src="phone-drive-discovery-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-drive-discovery-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-trip-history-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-trip-history-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-trip-status-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-trip-status-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-owner-location-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-owner-location-v1.js'), 0, 12) ?>" defer></script>
  <link rel="stylesheet" href="phone-agent-workspace-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-agent-workspace-v1.css'), 0, 12) ?>">
  <link rel="stylesheet" href="agent-email-call-settings-v1.css?v=1">
  <link rel="stylesheet" href="phone-remote-dialer-v1.css?v=1">
  <link rel="stylesheet" href="phone-managed-call-ui-v1.css?v=3">
  <link rel="stylesheet" href="phone-camera-app-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-camera-app-v1.css'), 0, 12) ?>">
  <script src="phone-camera-ice-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-camera-ice-v1.js'), 0, 12) ?>" defer></script>
  <link rel="stylesheet" href="phone-recording-holder-v1.css?v=1">
  <link rel="stylesheet" href="phone-media-drafts-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-media-drafts-v1.css'), 0, 12) ?>">
  <script src="phone-media-drafts-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-media-drafts-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-video-scene-capture-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-video-scene-capture-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-chat-video-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-chat-video-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-recording-holder-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-recording-holder-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-camera-holder-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-camera-holder-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-meal-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-meal-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-media-submission-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-media-submission-v1.js'), 0, 12) ?>" defer></script>
  <link rel="stylesheet" href="phone-media-review-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-media-review-v1.css'), 0, 12) ?>">
  <script src="phone-production-tasks-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-production-tasks-v1.js'), 0, 12) ?>" defer></script>
  <script src="voice-lease-v122.js?v=<?= substr(hash_file('sha256', __DIR__ . '/voice-lease-v122.js'), 0, 12) ?>" defer></script>
  <script src="task-controls-voice-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/task-controls-voice-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-companion-shortcuts-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-companion-shortcuts-v1.js'), 0, 12) ?>" defer></script>
  <link rel="stylesheet" href="phone-share.css">
  <script src="phone-share.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-share.js'), 0, 12) ?>" defer></script>
  <script src="./phone-offline-shopping.js" defer></script>
  <script src="phone-task-lists-v3.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-task-lists-v3.js'), 0, 12) ?>" defer></script>
  <script src="phone-stem-master-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-stem-master-v1.js'),0,12) ?>" defer></script>
  <script src="phone-media-review-holder-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-media-review-holder-v1.js'), 0, 12) ?>" defer></script>
  <link rel="stylesheet" href="phone-editor-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-editor-v1.css'), 0, 12) ?>">
  <script src="phone-transcript-list.js?v=1" defer></script>
  <script src="phone-agent-chat-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-agent-chat-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-agent-workspace-media-v1.js?v=1" defer></script>
  <script src="agent-email-call-settings-v1.js?v=1" defer></script>
  <script src="phone-connection-health-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-connection-health-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-agent-workspace-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-agent-workspace-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-save-place-v1.js?v=2" defer></script>
  <script src="phone-reply-drafts-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-reply-drafts-v1.js'),0,12) ?>" defer></script>
  <script src="phone-information-ui-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-information-ui-v1.js'),0,12) ?>" defer></script>
  <script src="phone-remote-dialer-v1.js?v=1" defer></script>
  <script src="phone-managed-call-ui-v1.js?v=5" defer></script>
  <script src="phone-handoff-v1.js?v=1" defer></script>
  <script src="phone-push-history-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-push-history-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-push-subscriptions-v1.js?v=<?= rawurlencode(substr(hash_file('sha256',__DIR__.'/phone-push-subscriptions-v1.js'),0,12)) ?>" defer></script>
  <link rel="stylesheet" href="phone-home-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-home-v1.css'), 0, 12) ?>">
  <link rel="stylesheet" href="phone-files-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-files-v1.css'), 0, 12) ?>">
  <link rel="stylesheet" href="phone-studio-v1.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-studio-v1.css'), 0, 12) ?>">
  <script src="phone-files-store-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-files-store-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-files-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-files-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-studio-engine-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-studio-engine-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-studio-store-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-studio-store-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-studio-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-studio-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-local-home-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-local-home-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-home-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-home-v1.js'), 0, 12) ?>" defer></script>
  <script src="phone-shell-v1.js?v=<?= substr(hash_file('sha256',__DIR__.'/phone-shell-v1.js'),0,12) ?>" defer></script>
  <script src="phone-location-checkins-v1.js?v=1" defer></script>
  <link rel="stylesheet" href="phone-diagnostics-r7.css?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-diagnostics-r7.css'), 0, 12) ?>">
  <?php if (is_file(__DIR__ . '/phone-diagnostics-transport-r7.js')): ?>
  <script src="phone-diagnostics-transport-r7.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-diagnostics-transport-r7.js'), 0, 12) ?>" defer></script>
  <?php endif; ?>
  <script src="phone-diagnostics-r7.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-diagnostics-r7.js'), 0, 12) ?>" defer></script>
  <script src="phone-location-v1.js?v=<?= substr(hash_file('sha256', __DIR__ . '/phone-location-v1.js'), 0, 12) ?>" defer></script>
</head>
<body>
<main id="phone-location" data-endpoint="api/phone-location-v1.php" data-email-call-settings-api="api/phone-location-v1.php?workspace_calls=1">
  <header class="phone-header">
    <div class="phone-header-inner">
      <div class="phone-brand-line"><div><button type="button" class="brand" data-phone-open="home" aria-label="VP3 Home">VP3</button><span id="phone-current-app">Phone</span></div>
        <button type="button" id="phone-tab-connection" class="phone-settings-button" aria-label="Phone settings" aria-controls="phone-connection" aria-expanded="false" hidden><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m10 3-.6 2-2 .9-1.9-.5-2 3.4L5 10.3v2.4l-1.5 1.5 2 3.4 1.9-.5 2 .9.6 2h4l.6-2 2-.9 1.9.5 2-3.4-1.5-1.5v-2.4l1.5-1.5-2-3.4-1.9.5-2-.9L14 3Z"/><circle cx="12" cy="11.5" r="3"/></svg></button>
        <details id="phone-user-menu" class="phone-user-menu">
          <summary aria-label="User menu"><span id="phone-menu-label">Account</span><span aria-hidden="true">▾</span></summary>
          <div class="phone-user-dropdown"><p id="phone-menu-connection">This phone is not connected.</p>
            <a href="account.php">Your account</a><a href="chat.php">Open VP3</a>
            <button type="button" data-phone-open="connection">Phone settings</button>
            <button type="button" data-phone-open="health">Connection health</button>
            <button type="button" data-phone-open="notifications">Notifications</button>
            <a id="phone-open-remote" hidden>Now playing</a>
            <a id="phone-open-card-scan" href="companion-tools.php?mode=scan" hidden>Scan a business card</a>
            <a id="phone-open-contact-qr" href="my-contact-qr.php?phone=1" hidden>Show my contact QR</a>
            <button type="button" id="phone-tab-info">Help &amp; setup</button>
          </div>
        </details>
      </div>
      <!-- Private app registry. Only the Home tiles and dock are visible launchers. -->
      <div id="phone-tabs" role="tablist" aria-label="Connected phone" hidden>
        <button type="button" role="tab" id="phone-tab-home" aria-controls="phone-home" aria-selected="false" tabindex="-1">Home</button>
        <button type="button" role="tab" id="phone-tab-chat" aria-controls="phone-chat" aria-selected="false" tabindex="-1">Chat</button>
        <button type="button" role="tab" id="phone-tab-agent" aria-controls="phone-agent" aria-selected="false" tabindex="-1" hidden>Inbox<span id="phone-agent-unread" class="phone-agent-unread" hidden></span></button>
        <button type="button" role="tab" aria-label="Requests" id="phone-tab-requests" aria-controls="phone-requests" aria-selected="false" tabindex="-1">Requests<span id="phone-requests-count" class="phone-agent-unread" hidden></span></button>
        <button type="button" role="tab" id="phone-tab-lists" aria-controls="phone-lists" aria-selected="false" tabindex="-1">Lists</button>
        <button type="button" role="tab" id="phone-tab-transcriptions" aria-controls="phone-transcriptions" aria-selected="false" tabindex="-1">Transcriptions</button>
        <button type="button" role="tab" id="phone-tab-files" aria-controls="phone-files" aria-selected="false" tabindex="-1">Files</button>
        <button type="button" role="tab" id="phone-tab-studio" aria-controls="phone-studio" aria-selected="false" tabindex="-1">Studio</button>
        <button type="button" role="tab" id="phone-tab-location" aria-controls="phone-location-page" aria-selected="false" tabindex="-1">Location</button>
        <button type="button" role="tab" id="phone-tab-editor" aria-controls="phone-editor" aria-selected="false" tabindex="-1" hidden>Editor</button>
      </div>
      <?php require __DIR__.'/includes/phone-camera-app-view.php'; ?>
      <div id="phone-catchup" class="phone-command-row" role="status" aria-label="Activity since reconnecting" hidden></div>
      <div id="phone-dialer-alert-host"></div>
      <div id="phone-managed-alert-host"></div>
    </div>
  </header>
  <dialog id="phone-meal-help" aria-labelledby="phone-meal-title" aria-describedby="phone-meal-message">
    <h2 id="phone-meal-title">Meal Photo</h2>
    <p id="phone-meal-message" role="status"></p>
    <a id="phone-meal-connect" href="connections.php?app=fitness#connections-app-fitness">Check VP3 Fitness connection</a>
    <button type="button" id="phone-meal-close">Close</button>
  </dialog>
  <dialog id="phone-response-dialog" aria-label="Phone response"><section id="phone-response-receipt" tabindex="-1" hidden></section><form method="dialog"><button type="submit">Close response</button></form></dialog>
  <section id="phone-home" role="tabpanel" aria-labelledby="phone-tab-home" hidden>
    <div class="phone-home-inner">
      <div class="phone-home-heading">
        <div><h1>Home</h1><time id="phone-home-date"></time></div>
        <button type="button" id="phone-arrange" aria-pressed="false" aria-controls="phone-home-grid">Edit</button>
      </div>
      <p id="phone-home-instructions" role="status" hidden></p>
      <div id="phone-home-grid" role="group" aria-label="My apps"></div>
      <p id="phone-offline-entry" hidden><a href="?shopping=offline">Open offline shopping list</a></p>
      <nav id="phone-companion-shortcuts" aria-label="Continue on this phone" hidden></nav>
    </div>
  </section>
  <section id="phone-connection" aria-labelledby="phone-label">
    <div class="phone-card">
      <p class="state" id="phone-badge">Phone Tracking</p>
      <h1 id="phone-label">Connect this phone</h1>
      <p id="phone-status" role="status" aria-live="polite">Checking your connection…</p>
      <dl id="phone-details" hidden>
        <div><dt>Shares with</dt><dd id="phone-owner"></dd></div>
      </dl>

      <details id="phone-health" class="phone-health" hidden>
        <summary>Connection health <span id="phone-health-summary">Checking…</span></summary>
        <ul id="phone-health-rows" aria-label="Connection checks"></ul>
        <button type="button" id="phone-health-check" class="secondary">Check now</button>
        <button type="button" id="phone-diagnostics-open" aria-haspopup="dialog" aria-controls="phone-diagnostics" hidden>Test camera &amp; microphone</button>
        <p id="phone-health-note" role="status"></p>
        <p>While this app is open, the account owner can recheck services and see status codes. Connection checks share no messages, location or camera images. Only you can start a camera or microphone test.</p>
      </details>
      <section id="phone-agent-enrollment" class="phone-permission" aria-labelledby="phone-agent-enrollment-title" hidden></section>
      <form id="phone-pair-entry" hidden autocomplete="off">
        <label for="phone-pair-code">Pairing code</label>
        <input id="phone-pair-code" type="text" inputmode="text" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="43" pattern="[A-Za-z0-9_\-]{43}" placeholder="Paste the fresh code" required>
        <p class="phone-install-note">Use a new code from the account owner's Connect Phone dialog. The owner must approve this new connection.</p>
        <button id="phone-pair-continue" type="submit">Continue pairing</button>
      </form>
      <form id="phone-join" hidden>
        <label for="phone-name">Phone name</label>
        <input id="phone-name" name="name" maxlength="48" autocomplete="off" placeholder="My iPhone" required>
        <button id="phone-claim" type="submit">Request connection</button>
        <button id="phone-pair-cancel" class="secondary" type="button" hidden>Use a different pairing code</button>
      </form>
      <div id="phone-controls" hidden>
        <div id="phone-dialer-settings-host"></div>
        <section id="phone-communication" class="phone-permission" aria-labelledby="phone-communication-title" hidden>
          <h2 id="phone-communication-title">Communication preferences</h2>
          <p id="phone-communication-feedback" role="status"></p>
          <form id="phone-communication-form"></form>
        </section>
        <button type="button" class="secondary" id="phone-retry" hidden>Check connection</button>
        <button type="button" class="text-button" id="phone-disconnect" hidden>Disconnect phone</button>
      </div>
      <section id="phone-notifications" class="phone-guide-section" aria-labelledby="phone-guide-notifications-title">
        <h2 id="phone-guide-notifications-title">Notifications</h2>
        <p class="phone-guide-status" id="phone-guide-notification-state">Background notifications are not enabled yet.</p>
        <p><a id="phone-push-server-setup" href="admin/phone.php#phone-push" hidden>Open server notification setup</a></p>
        <div id="phone-push-controls" hidden>
          <label class="phone-profile-check"><input type="checkbox" role="switch" id="phone-notification-switch" aria-label="Notifications" checked disabled> Notifications <strong id="phone-notification-value">On</strong></label>
          <button id="phone-push-reconnect" type="button" class="secondary" hidden>Allow notifications</button>
          <button id="phone-push-test" type="button" class="secondary" hidden>Send test notification</button>
          <p id="phone-push-feedback" role="status"></p>
          <p id="phone-push-test-state" role="status"></p>
          <details><summary>View notification history</summary><div id="phone-push-history"></div></details>
        </div>
      </section>
      <div id="phone-media-drafts" hidden></div>
      <div id="phone-record-drafts" hidden></div>
      <section id="phone-record-retained" aria-labelledby="phone-record-retained-title" hidden>
        <h2 id="phone-record-retained-title">Recording on this phone</h2>
        <p>Camera sharing ended. Save a copy, or find completed takes in Saved camera takes on this phone.</p>
        <div id="phone-record-retained-list"></div>
      </section>
      <p id="phone-setup-help" class="phone-guide-footer">Need help getting started? <button id="phone-setup-guide" class="phone-guide-link" type="button" aria-label="Click here for iPhone setup and notifications">Click here</button></p>
      <noscript>Enable JavaScript to pair or manage this phone.</noscript>
    </div>
  </section>
  <section id="phone-location-page" role="tabpanel" aria-labelledby="phone-tab-location" hidden>
    <div class="phone-owner-map-card">
      <div class="phone-owner-map-heading"><h1>Location</h1><button id="phone-owner-follow" type="button" class="secondary" disabled>Fit trip</button><button id="phone-owner-street-view" type="button" class="secondary" hidden>Street view</button></div>
      <p id="phone-owner-status" role="status" aria-live="polite">Waiting for a shared location.</p>
      <p id="phone-owner-arrival" class="phone-owner-arrival" role="status" aria-live="polite" hidden></p>
      <p id="phone-owner-trip-state" class="phone-trip-badge" role="status" aria-live="polite" hidden></p>
      <p id="phone-owner-trip-delay" class="phone-trip-delay" role="status" hidden></p>
      <div id="phone-owner-trip-acknowledgment" class="phone-trip-acknowledgment" hidden>
        <button id="phone-owner-trip-acknowledge" type="button" class="secondary">Got it</button>
        <p id="phone-owner-trip-acknowledgment-status" role="status" tabindex="-1"></p>
      </div>
      <p id="phone-owner-trip-destination-change" class="phone-install-note" role="status" hidden></p>
      <p id="phone-owner-trip-stop" class="phone-install-note" role="status" hidden></p>
      <p id="phone-owner-trip-upcoming" class="phone-install-note" hidden></p>
      <p id="phone-owner-trip-here" class="phone-install-note" role="status" hidden></p>
      <button id="phone-owner-trip-reply" type="button" hidden>Coming out</button>
      <p id="phone-owner-trip-reply-status" class="phone-install-note" role="status" hidden></p>
      <div class="phone-trip-map">
        <div id="phone-owner-map" role="region" aria-label="Trip map with shared location and this phone"></div>
        <div class="phone-trip-stats" role="group" aria-label="Trip status">
          <div><span id="phone-owner-distance-label">Distance apart</span><strong id="phone-owner-distance">—</strong></div>
          <div><span>Sharing time</span><strong id="phone-owner-remaining">Not sharing</strong></div>
          <p id="phone-owner-distance-note">Waiting for a shared location</p>
          <div id="phone-owner-route" class="phone-trip-route" hidden>
            <div><span id="phone-owner-route-label">Driving ETA</span><strong id="phone-owner-route-value"></strong></div>
            <span id="phone-owner-route-note"></span>
          </div>
        </div>
        <div class="phone-trip-legend" aria-label="Map pins"><span id="phone-owner-owner-legend" class="phone-trip-owner">Shared location · off</span><span id="phone-owner-phone-legend" class="phone-trip-phone">This phone · not sharing</span><span id="phone-owner-stop-legend" class="phone-trip-stop" hidden></span><span id="phone-owner-destination-legend" class="phone-trip-destination" hidden></span><span id="phone-owner-road-legend" hidden>Planned route</span></div>
      </div>
      <p id="phone-owner-map-note" class="phone-install-note" hidden>Map imagery is unavailable. Shared coordinates and directions are shown below.</p>
      <p id="phone-owner-details" class="phone-install-note"></p>
      <p id="phone-owner-gps-health" class="phone-install-note" hidden></p>
      <a id="phone-owner-directions" class="phone-map-link" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer" hidden>Directions</a>
      <details id="phone-owner-trip-pickup" hidden>
        <summary id="phone-owner-pickup-title">Meet me here</summary>
        <div class="phone-trip-pickup-actions">
          <button id="phone-owner-pickup-gps" class="secondary" type="button">Use my location</button>
          <button id="phone-owner-pickup-map" class="secondary" type="button">Choose on map</button>
          <button id="phone-owner-pickup-send" type="button" hidden>Send pickup pin</button>
          <button id="phone-owner-pickup-withdraw" class="secondary" type="button" hidden>Withdraw pickup pin</button>
        </div>
        <p id="phone-owner-pickup-status" role="status" class="phone-install-note"></p>
      </details>
      <section id="phone-owner-trip-progress" aria-label="Trip status" hidden></section>
    </div>
    <section id="phone-drive-discovery" class="phone-card phone-drive-discovery" aria-label="On the Way" hidden></section>
    <details id="phone-trip-history" class="phone-card phone-trip-history" hidden><summary>Trip history</summary></details>
    <details id="phone-location-controls" class="phone-card">
      <summary>Your location &amp; check-ins</summary>
      <p id="phone-location-status" role="status" aria-live="polite"></p>
      <dl>
        <div><dt>Location</dt><dd id="phone-gps"></dd></div>
        <div id="phone-preference-row" hidden><dt>Updates</dt><dd id="phone-preferences"></dd></div>
      </dl>
        <p id="phone-consent"></p>
        <button type="button" id="phone-start" hidden>Start sharing</button>
        <button type="button" id="phone-stop" hidden>Stop sharing</button>
      <section id="phone-checkins" class="phone-guide-section" aria-labelledby="phone-checkin-title" hidden>
        <h2 id="phone-checkin-title">Location Specialist</h2>
        <p id="phone-checkin-status" role="status"></p>
        <label class="phone-checkin-choice"><input id="phone-checkin-learn" type="checkbox"> Let the Location Specialist learn from this check-in</label>
        <div class="phone-permission-buttons"><button id="phone-checkin-start" type="button">Check In Location</button><button id="phone-checkin-stop" type="button" class="secondary" hidden>Check Out Location</button></div>
        <p class="phone-install-note">Check-ins keep a location and visit times for 30 days. When accurate updates show you have left the 150 m area, VP3 checks you out and adds a notice here. A background alert also requires enabled notifications. Location updates can pause when the app is closed; checkout is confirmed when updates resume.</p>
        <button id="phone-save-current-place" type="button" class="secondary" hidden>Save this location</button>
        <div id="phone-checkin-patterns"></div>
        <ul id="phone-checkin-recent" aria-label="Recent location visits"></ul>
        <button id="phone-checkin-forget" type="button" class="text-button">Forget check-in learning</button>
      </section>
        <section id="phone-history" class="phone-permission" aria-labelledby="phone-history-title" hidden>
          <h2 id="phone-history-title">Location history</h2>
          <p id="phone-history-status" role="status"></p>
          <div class="phone-permission-buttons">
            <button type="button" id="phone-history-accept" hidden>Save history</button>
            <button type="button" id="phone-history-decline" class="secondary" hidden>Decline</button>
            <button type="button" id="phone-history-stop" class="secondary" hidden>Stop saving history</button>
          </div>
        </section>
        <section id="phone-places" class="phone-permission" aria-labelledby="phone-places-title" hidden>
          <h2 id="phone-places-title">Saved places</h2>
          <p id="phone-places-status" role="status"></p>
          <button type="button" id="phone-places-allow" class="secondary" hidden>Allow saved places</button>
          <button type="button" id="phone-places-stop" class="secondary" hidden>Stop allowing saved places</button>
        </section>
        <section id="phone-arrivals" class="phone-permission" aria-labelledby="phone-arrivals-title" hidden>
          <h2 id="phone-arrivals-title">Arrival alerts</h2>
          <ul id="phone-arrival-rules"></ul>
        </section>
    </details>
  </section>

  <section id="phone-transcriptions" role="tabpanel" aria-labelledby="phone-tab-transcriptions" hidden>
    <h2>Transcriptions</h2>
    <p data-status role="status"></p><div data-sessions></div>
    <button type="button" data-refresh>Refresh transcriptions</button>
  </section>
  <section id="phone-lists" role="tabpanel" aria-labelledby="phone-tab-lists" hidden>
    <div class="phone-card"><section id="phone-shared-task-lists" class="phone-shared-lists-v3" hidden></section></div>
  </section>
  <section id="phone-requests" role="tabpanel" aria-labelledby="phone-tab-requests" hidden>
    <div class="phone-card"><h1>Requests</h1><p id="phone-requests-status" role="status">Connect this phone to review information requests.</p>
        <button type="button" id="phone-open-shared-lists">Open shared lists</button>
        <section id="phone-mix-reviews" class="phone-media-review-list" hidden></section>
        <section id="phone-production-requests" class="phone-media-review-list" hidden></section>
        <section id="phone-media-retake-requests" class="phone-media-review-list" hidden></section>
        <details id="phone-information" class="phone-permission" open hidden>
          <summary id="phone-information-summary">Information exchange</summary>
          <div id="phone-information-host"></div>
        </details>
    </div>
  </section>
  <section id="phone-files" role="tabpanel" aria-labelledby="phone-tab-files" hidden></section>
  <section id="phone-studio" role="tabpanel" aria-labelledby="phone-tab-studio" hidden></section>
  <section id="phone-editor" role="tabpanel" aria-labelledby="phone-tab-editor" hidden>
    <div class="phone-card phone-editor-card">
      <h1>Editor</h1>
      <?php require __DIR__.'/includes/phone-editor-app-view.php'; ?>
      <section id="phone-production-tasks" class="phone-media-review-list" hidden></section>
      <section id="phone-media-reviews" class="phone-media-review-list" hidden></section>
    </div>
  </section>
  <section id="phone-agent" role="tabpanel" aria-labelledby="phone-tab-agent" tabindex="0" hidden>
    <div id="phone-agent-workspace" class="phone-agent-workspace"></div>
  </section>
  <section id="phone-chat" role="tabpanel" aria-labelledby="phone-tab-chat" hidden>
    <div class="phone-chat-history" id="phone-chat-history" tabindex="0" aria-label="Chat history" role="region">
      <h1 id="phone-chat-title">Chat</h1>
      <p id="phone-chat-empty">Send a message to the account owner.</p>
      <div id="phone-chat-turns" role="log" aria-label="Conversation" aria-live="polite" aria-relevant="additions text"></div>
    </div>
  </section>
  <section id="phone-info" role="region" aria-labelledby="phone-info-title" hidden>
    <div class="phone-guide">
      <h1 id="phone-info-title" tabindex="-1">Using VP3 Phone</h1>
      <p>Your connection, private messages and Agent requests, in one place.</p>
      <section id="phone-install-panel" class="phone-guide-section" aria-labelledby="phone-install-title">
        <h2 id="phone-install-title">Add to your iPhone</h2>
        <p id="phone-install-status" role="status">Checking installation…</p>
        <ol>
          <li>Open this page in Safari.</li>
          <li>Tap Share, or the page menu and then Share.</li>
          <li>Choose Add to Home Screen. If offered, turn on Open as Web App, then tap Add.</li>
          <li>Open VP3 Phone from your Home Screen.</li>
        </ol>
        <p id="phone-install-help">If the installed app is not connected, use an owner-approved pairing code.</p>
        <button id="phone-install-button" type="button" class="secondary" hidden>Install VP3 Phone</button>
      </section>

      <section class="phone-guide-section" aria-labelledby="phone-guide-requests-title">
        <h2 id="phone-guide-requests-title">Agent requests</h2>
        <dl class="phone-guide-requests">
          <div><dt>Agent</dt><dd>On your enrolled owner phone, review your Main Agent’s results and email drafts. Reading an item does not approve it.</dd></div>
          <div><dt>Chat</dt><dd>Send a private message and see replies.</dd></div>
          <div><dt>Calls</dt><dd>Review the destination and choose whether to approve. Carrier charges may apply.</dd></div>
          <div><dt>Meal Photo</dt><dd>On your personal Owner phone, choose Meal Photo on Home to photograph a meal for VP3 Fitness. Review the photo before you submit it.</dd></div>
          <div><dt>Location &amp; camera</dt><dd>You decide when to share or stop.</dd></div>
          <div><dt>Information</dt><dd>Review questions and requests for photos or files.</dd></div>
        </dl>
        <p>A request or notification is not permission to start a call, record, or turn on your camera or location. You can decline requests and disconnect.</p>
      </section>
      <details id="phone-handoff-panel" class="phone-guide-section" hidden>
        <summary>Move an existing connection</summary>
        <p id="phone-handoff-help"></p>
        <div id="phone-handoff-source" hidden>
          <button id="phone-handoff-offer" type="button" class="secondary">Create move code</button>
          <div id="phone-handoff-ticket" hidden>
            <label for="phone-handoff-code">One-time move code</label>
            <input id="phone-handoff-code" type="text" readonly autocomplete="off" spellcheck="false">
            <button id="phone-handoff-copy" type="button" class="secondary">Copy code</button>
          </div>
          <button id="phone-handoff-cancel" type="button" class="text-button" hidden>Cancel move</button>
        </div>
        <form id="phone-handoff-target" autocomplete="off" hidden>
          <label for="phone-handoff-entry">Move code from your old app</label>
          <input id="phone-handoff-entry" type="text" maxlength="43" autocomplete="off" autocapitalize="none" spellcheck="false" required>
          <button id="phone-handoff-claim" type="submit" class="secondary">Request move</button>
        </form>
        <div id="phone-handoff-review" hidden>
          <p>Tell the owner this verification code: <strong id="phone-handoff-compare"></strong></p>
          <button id="phone-handoff-check" type="button" class="secondary">Check approval</button>
          <button id="phone-handoff-finish" type="button" hidden>Finish move</button>
          <button id="phone-handoff-abandon" type="button" class="text-button">Clear this request</button>
        </div>
        <p id="phone-handoff-status" role="status"></p>
      </details>
      <button id="phone-info-back" type="button" class="secondary">Back to Home</button>
    </div>
  </section>
  <footer id="phone-app-dock" hidden><nav aria-label="App actions"></nav></footer>
  <dialog id="phone-app-settings" aria-labelledby="phone-app-settings-title">
    <form method="dialog">
      <header><h2 id="phone-app-settings-title"></h2><button type="submit">Done</button></header>
      <div id="phone-settings-options"></div>
      <div id="phone-camera-options">
        <label>Include microphone audio in live sharing and recordings<input id="clip-mic" type="checkbox"></label>
        <button type="button" id="phone-camera-editor" hidden>Open Editor uploads</button>
      </div>
      <p role="status" id="phone-settings-status"></p>
    </form>
  </dialog>
  <footer id="phone-dock" aria-label="Phone chat and apps" hidden>
    <div class="phone-dock-inner">
      <div id="phone-apps" class="phone-apps" role="group" aria-label="Phone apps" hidden>
        <h2>Phone apps</h2>
        <button type="button" id="phone-app-camera"><span aria-hidden="true" class="phone-app-icon camera-icon"></span>Camera</button>
        <button type="button" id="phone-app-meal" hidden><span aria-hidden="true" class="phone-app-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v5a4 4 0 0 0 8 0V3M7 3v18M20 21V3c-4 1-5 6-5 11h5"/></svg></span>Upload Meal</button>
        <p id="phone-app-meal-status" role="status"></p>
        <button type="button" id="phone-share-open" hidden><span aria-hidden="true" class="phone-app-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 3 10 14M21 3l-7 18-4-7-7-4Z"/></svg></span>Send this to my agent</button>
        <button type="button" id="phone-app-save-place" hidden><span aria-hidden="true" class="phone-app-icon place-icon"></span>Save location</button>
      </div>
      <div class="phone-chat-feedback">
        <p id="phone-chat-status" role="status" hidden></p>
        <button type="button" class="text-button" id="phone-chat-reload" hidden>Reload messages</button>
      </div>
      <form id="phone-chat-form">
        <button type="button" id="phone-apps-toggle" aria-label="Phone apps" aria-expanded="false" aria-controls="phone-apps"><span aria-hidden="true">+</span></button>
        <button type="button" id="clip-attach" aria-label="Attach video" title="Attach video" disabled><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="14" height="14" rx="3"/><path d="m16 10 6-3v10l-6-3z"/></svg></button>
        <input id="clip-file" type="file" accept="video/mp4,video/webm,video/quicktime,.mov,.mp4,.webm" hidden>
        <input id="phone-chat-input" type="text" aria-label="Message the account owner" placeholder="Message the owner…" maxlength="1000" enterkeyhint="send" autocomplete="off" required>
        <button type="submit" id="phone-chat-send" aria-label="Send message" disabled><span aria-hidden="true">↑</span></button>
        <button id="phone-chat-settings" type="button" aria-label="Chat settings" aria-haspopup="dialog"></button>
      </form>
    </div>
  </footer>
</main>
<?php require __DIR__.'/includes/phone-diagnostics-view-r7.php'; ?>
<?php require __DIR__.'/includes/phone-save-place-view.php'; ?>
<dialog id="clip-review" aria-labelledby="clip-heading">
  <h2 id="clip-heading">Review video</h2>
  <video id="clip-preview" controls playsinline preload="metadata" aria-label="Preview video"></video>
  <label for="clip-caption">Caption (optional)</label>
  <textarea id="clip-caption" rows="2" maxlength="500"></textarea>
  <p role="status" id="clip-status"></p>
  <div class="phone-record-actions">
    <a id="clip-save" download>Save to phone</a>
    <button type="button" id="clip-send">Send to Chat</button>
    <button type="button" id="clip-discard">Discard</button>
  </div>
</dialog>
<dialog id="phone-share-dialog" aria-labelledby="phone-share-heading">
  <h2 id="phone-share-heading">Send this to my agent</h2>
  <button type="button" id="share-close">Close</button>
  <label>Shared text or recipe link<textarea id="share-text" rows="4" maxlength="10000"></textarea></label>
  <button id="share-paste" type="button">Paste from clipboard</button>
  <label id="share-photo-label">Choose a photo<input id="share-photo" type="file" accept="image/jpeg,image/png,image/webp"></label>
  <p id="share-filename"></p>
  <div id="share-actions">
    <button id="share-chat" type="button">Review message in Chat</button>
    <button id="share-lists" type="button">Choose a shopping list</button>
    <button id="share-editor" type="button" hidden>Review photo in Editor</button>
  </div>
  <section id="share-review" hidden>
    <label>Destination list<select id="share-destination"></select></label>
    <button id="share-preview" type="button">Preview ingredients</button>
    <div id="share-items"></div>
    <button id="share-add" type="button" hidden>Add selected items</button>
  </section>
  <p id="share-status" role="status"></p>
  <details><summary>Share from an iPhone app</summary>
    <p>In Apple Shortcuts, create “Send to VP3” and turn on Show in Share Sheet for text, URLs and images. Add Copy to Clipboard using Shortcut Input, then Open URLs using the link below. Run the shortcut from Safari or Photos, then tap Paste from clipboard here.</p>
    <label>Shortcut URL<input id="share-address" readonly></label>
  </details>
</dialog>
<template id="share-incoming"><?= htmlspecialchars(json_encode($shared, JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?></template>
</body>
</html>
