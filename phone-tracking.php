<?php
declare(strict_types=1);

require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/agent-catch-up-v1.php';
require_login();
require_permission('chat.access');
require_permission('account.access');
$user = current_user();
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(self), geolocation=(self)');

$chatPairing = ($_GET['chat_pairing'] ?? '') === '1';
if ($chatPairing) {
    require_once __DIR__.'/includes/participant-updates-v1.php';
    header('X-Frame-Options: SAMEORIGIN');
    if (vp3_participant_scope_v1() !== null) { http_response_code(403); exit('Open private Agent Chat to connect a phone.'); }
}
$phoneChatParams = [];
foreach (['agent' => '/^(?:system|0|[1-9][0-9]{0,18})$/D', 'conversation_id' => '/^[1-9][0-9]{0,18}$/D'] as $key => $pattern) {
    if (is_string($_GET[$key] ?? null) && preg_match($pattern, $_GET[$key])) $phoneChatParams[$key] = $_GET[$key];
}
if (($phoneChatParams['agent'] ?? '') === '0') $phoneChatParams['agent'] = 'system';
$phoneChatUrl = url('/chat.php'.($phoneChatParams ? '?'.http_build_query($phoneChatParams) : ''));
$asset = static function (string $path): string {
    return url('/'.$path.'?v='.substr(hash_file('sha256', __DIR__.'/'.$path), 0, 12));
};
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Phone Tracking | <?= e(system_agent_name()) ?></title>
<link rel="stylesheet" href="<?= e(url('/chat.css?v=82')) ?>">
<link rel="stylesheet" href="<?= e($asset('assets/phone-map/leaflet.css')) ?>">
<link rel="stylesheet" href="<?= e($asset('phone-tracking-v1.css')) ?>">
<link rel="stylesheet" href="<?= e($asset('phone-dashboard-v1.css')) ?>">
<?php if (!$chatPairing): ?><script defer src="<?= e($asset('assets/phone-map/leaflet.js')) ?>"></script><?php endif; ?>
<script defer src="<?= e($asset('assets/phone-map/qr.js')) ?>"></script>
<script defer src="<?= e($asset('phone-tracking-archive-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-camera-ice-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-camera-receiver-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-map-camera-v1.js')) ?>"></script>
<script defer data-voice-capture-scope="<?= (int)$user['id'] ?>" src="<?= e($asset('voice-lease-v122.js')) ?>"></script>
<script defer src="<?= e($asset('task-controls-voice-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-information-ui-v1.js')) ?>"></script>
<link rel="stylesheet" href="<?= e($asset('phone-remote-dialer-v1.css')) ?>">
<script defer src="<?= e($asset('phone-remote-dialer-v1.js')) ?>"></script>
<link rel="stylesheet" href="<?= e($asset('phone-managed-call-ui-v1.css')) ?>">
<script defer src="<?= e($asset('phone-managed-call-ui-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-owner-location-share-v1.js')) ?>"></script>
<link rel="stylesheet" href="<?= e($asset('phone-trip-status-v1.css')) ?>">
<script defer src="<?= e($asset('phone-trip-status-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-trip-history-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-location-memory-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-stop-voice-review-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-route-errands-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-drive-discovery-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-push-history-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-push-owner-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-transcript-settings.js')) ?>"></script>
<script defer src="<?= e($asset('phone-dashboard-v1.js')) ?>"></script>
<script defer src="<?= e($asset('phone-tracking-v1.js')) ?>"></script>
</head>
<body class="phone-tracking-page<?= $chatPairing ? ' phone-chat-pairing' : '' ?>"<?= !$chatPairing && ($_GET['layout'] ?? '') !== 'classic' ? ' data-orb-docked="true"' : '' ?>>
<div class="chat-app">
<?php $mainSidebarUser=$user; $mainSidebarActive='phone_tracking'; if (!$chatPairing) require __DIR__.'/includes/main-sidebar.php'; ?>
<div class="chat-sidebar-backdrop" id="chatSidebarBackdrop"></div>
<main class="chat-main phone-tracking-main">
<?php
$memberHeaderUser=$user;
$memberHeaderTitle='Phone Tracking';
if (!$chatPairing) require __DIR__.'/includes/member-header.php';
?>
<div class="phone-workspace" id="phone-workspace" data-chat-pairing="<?= $chatPairing ? 1 : 0 ?>" data-endpoint="<?= e(url('/api/phone-tracking-v1.php')) ?>"
     data-task-api="<?= e(url('/api/agent-task-controls-v1.php')) ?>" data-list-owner="<?= (int)$user['id'] ?>"
     data-basemap="<?= e($asset('assets/phone-map/world.json')) ?>" data-csrf="<?= e(csrf_token()) ?>"
     data-binding="<?= e(vp3_catch_up_page_binding_v1($user)) ?>"
     <?php if (isset($phoneChatParams['agent'], $phoneChatParams['conversation_id'])): ?>
     data-chat-agent="<?= (int)$phoneChatParams['agent'] ?>" data-chat-conversation="<?= e($phoneChatParams['conversation_id']) ?>"
     <?php endif; ?> data-connect="<?= ($_GET['connect'] ?? '') === '1' ? '1' : '0' ?>">
  <header class="phone-heading">
    <div><a class="phone-back" href="<?= e($phoneChatUrl) ?>"><span aria-hidden="true">←</span> Back to chat</a><h1>Phone Tracking</h1></div>
  </header>
  <p class="phone-message" id="phone-status" role="status"></p>
  <section id="phone-response-receipt" class="phone-notification-panel" tabindex="-1" aria-label="Phone response" hidden></section>
  <section class="phone-map-card" aria-label="Location map">
    <button type="button" class="phone-primary" id="phone-connect" aria-haspopup="dialog">+ Connect Phone</button>
    <div id="phone-map" aria-label="Phone location map. Use arrow keys to pan and plus or minus to zoom."></div>
    <div class="phone-map-tools"><span id="phone-map-count">Loading phones…</span><button type="button" id="phone-fit" disabled>Fit phones</button><button type="button" id="phone-streets" aria-haspopup="dialog">Street detail</button></div>
  </section>
  <div class="phone-panel-tabs" role="tablist" aria-label="Tracking views">
    <button type="button" role="tab" id="phone-tab-devices" aria-controls="phone-panel-devices" aria-selected="true">Connected phones</button>
    <button type="button" role="tab" id="phone-tab-history" aria-controls="phone-panel-history" aria-selected="false" tabindex="-1">History</button>
    <button type="button" role="tab" id="phone-tab-places" aria-controls="phone-panel-places" aria-selected="false" tabindex="-1">Saved places</button>
  </div>
  <section class="phone-devices-section" role="tabpanel" id="phone-panel-devices" aria-labelledby="phone-tab-devices">
    <div class="phone-list-title"><h2 id="phone-devices-title">Connected phones</h2><button type="button" id="phone-review" hidden>Review requests</button></div>
    <details id="phone-location-memory" class="phone-notification-panel" aria-label="Location memory"><summary>Location memory</summary></details>
    <div class="phone-devices-layout">
      <div id="phone-devices"></div>
      <article id="phone-detail" aria-label="Phone details" hidden>
        <div id="phone-detail-summary"></div>
        <?php if (!$chatPairing && has_permission('artist_listening.access',$user)): ?>
        <details id="phone-transcript-settings" class="phone-notification-panel">
          <summary>Transcriptions</summary>
          <p>Choose which transcripts this phone can contribute to. Research plugins apply to everyone’s contributions to the selected transcript.</p>
          <a href="<?= e(url('/artist-listening.php')) ?>">Open transcription library</a>
          <div data-controls></div><p data-status role="status"></p>
        </details>
        <?php endif; ?>
        <section id="phone-owner-trip-controls" class="phone-notification-panel" aria-label="Trip controls" hidden>
          <label for="phone-owner-share-duration">Sharing duration</label>
          <select id="phone-owner-share-duration">
            <option value="15">15 minutes</option>
            <option value="30" selected>30 minutes</option>
            <option value="60">1 hour</option>
            <option value="0">Until stopped</option>
          </select>
          <label for="phone-trip-destination">Trip destination</label>
          <select id="phone-trip-destination">
            <option value="">Connected phone’s location</option>
          </select>
          <button type="button" data-action="change_trip_destination" id="phone-trip-change-destination" hidden>Change destination</button>
          <button type="button" data-action="save_trip_shortcut" id="phone-trip-save-shortcut" hidden>Save trip shortcut</button>
          <button type="button" id="phone-trip-manage-places">Manage saved places</button>
          <p id="phone-trip-destination-feedback" class="phone-detail-meta" role="status"></p>
          <div id="phone-trip-eta-option" hidden>
            <label><input type="checkbox" id="phone-trip-eta" aria-describedby="phone-trip-eta-privacy"> Share live route and driving ETA</label>
            <p class="phone-detail-meta" id="phone-trip-eta-privacy">The routing service receives your current location and saved destination to draw the route and estimate arrival on the paired phone.</p>
          </div>
          <div id="phone-trip-route-controls" hidden>
            <button id="phone-trip-route-toggle" type="button" data-action="set_trip_route" aria-describedby="phone-trip-route-control-help">Share route and ETA</button>
            <p id="phone-trip-route-control-help" class="phone-detail-meta"></p>
            <div id="phone-trip-eta-alerts" hidden>
              <button id="phone-trip-eta-alerts-toggle" type="button" data-action="set_trip_eta_alerts" aria-describedby="phone-trip-eta-alerts-help">Notify this phone about ETA changes</button>
              <p id="phone-trip-eta-alerts-help" class="phone-detail-meta">Sends a notification after two estimates confirm an arrival change of at least five minutes.</p>
            </div>
          </div>
          <section id="phone-trip-list-offer" class="phone-notification-panel" aria-label="Suggested list" hidden>
            <p data-list-offer-heading></p>
            <button type="button" data-list-choice="now">Show now</button>
            <button type="button" data-list-choice="arrival">Show on arrival</button>
            <button type="button" data-list-choice="always">Always show here</button>
            <button type="button" data-list-choice="skip">Skip</button>
            <a data-list-offer-chat>Open in Agent Chat</a>
            <p role="status"></p>
          </section>
          <section id="phone-trip-guest-controls" class="phone-notification-panel" aria-label="Temporary trip link" hidden>
            <h3>Temporary trip link</h3>
            <label for="phone-trip-guest-mode">Share with guests</label>
            <select id="phone-trip-guest-mode"><option value="eta">ETA only</option><option value="map">ETA + live map</option></select>
            <label><input id="phone-trip-guest-replies" type="checkbox"> Allow pickup replies</label>
            <button type="button" id="phone-trip-guest-create">Create link</button>
            <button type="button" id="phone-trip-guest-copy" hidden>Copy link</button>
            <button type="button" id="phone-trip-guest-revoke" hidden>End link access</button>
            <input type="url" id="phone-trip-guest-url" aria-label="Trip link to copy" readonly hidden>
            <p class="phone-detail-meta" id="phone-trip-guest-note"></p>
            <p id="phone-trip-guest-last-reply" hidden></p>
            <a id="phone-trip-guest-chat" hidden>Open in Agent Chat</a>
            <p id="phone-trip-guest-feedback" role="status"></p>
          </section>
          <section id="phone-trip-stop" class="phone-notification-panel" aria-label="Optional trip stop" hidden>
            <h3>Trip stops</h3>
            <p id="phone-trip-stop-current" hidden></p>
            <ol id="phone-trip-stop-upcoming" aria-label="Upcoming stops" hidden></ol>
            <div id="phone-trip-stop-suggestion" hidden>
              <strong>Suggested by this phone</strong>
              <p id="phone-trip-stop-suggestion-detail"></p>
              <button type="button" id="phone-trip-stop-suggestion-refresh">Refresh estimate</button>
              <button type="button" id="phone-trip-stop-suggestion-add">Add stop</button>
              <button type="button" id="phone-trip-stop-suggestion-dismiss">Dismiss</button>
            </div>
            <div id="phone-trip-stop-favorites" hidden>
              <label for="phone-trip-stop-favorite">Favorite destination for the stop</label>
              <select id="phone-trip-stop-favorite"><option value="">Choose a favorite</option></select>
              <button type="button" id="phone-trip-stop-compare">Preview favorite stop</button>
              <button type="button" id="phone-trip-stop-share-favorite" hidden>Share selected favorite with this phone</button>
              <p id="phone-trip-stop-shared-favorite" hidden></p>
              <button type="button" id="phone-trip-stop-remove-favorite" hidden>Stop sharing favorite</button>
            </div>
            <p id="phone-trip-stop-status" class="phone-detail-meta" role="status"></p>
            <button type="button" id="phone-trip-stop-add" hidden>Add stop</button>
            <button type="button" id="phone-trip-stop-remove" hidden>Skip stop</button>
          </section>
          <div id="phone-trip-auto-end-option" hidden>
            <label for="phone-trip-auto-end">After confirmed arrival</label>
            <select id="phone-trip-auto-end">
              <option value="0">Keep current sharing limit</option>
              <option value="2">End sharing after 2 minutes</option>
              <option value="5">End sharing after 5 minutes</option>
              <option value="10">End sharing after 10 minutes</option>
            </select>
          </div>
          <p id="phone-owner-trip-remaining" class="phone-detail-meta"></p>
          <p class="phone-detail-meta">Choose a destination for On my way. Keep this page active for live updates.</p>
        </section>
        <section id="phone-trip-pickup-request" class="phone-notification-panel" aria-label="Pickup pin" hidden>
          <p>Pickup pin suggested by this phone.</p>
          <a id="phone-trip-pickup-preview" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">View pickup pin</a>
          <button type="button" data-action="accept_trip_pickup">Use pickup pin</button>
          <button type="button" data-action="dismiss_trip_pickup">Dismiss</button>
        </section>
        <section id="phone-pickup-request" class="phone-notification-panel" aria-label="Pickup request" hidden>
          <h3>Pickup requested</h3>
          <p id="phone-pickup-request-time" class="phone-detail-meta"></p>
          <a id="phone-pickup-request-preview" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">View requested pickup pin</a>
          <button type="button" data-action="start_pickup_request">On my way to pickup</button>
          <button type="button" data-action="dismiss_pickup_request">Dismiss request</button>
        </section>
        <section id="phone-trip-shortcuts" class="phone-notification-panel" aria-label="Favorite trips" hidden>
          <h3>Favorite trips</h3><ul id="phone-trip-shortcut-list"></ul>
        </section>
        <section id="phone-owner-trip-progress" aria-label="Trip status" hidden></section>
        <details id="phone-owner-trip-delay" class="phone-notification-panel" hidden>
          <summary>Running late</summary>
          <form id="phone-owner-trip-delay-form">
            <fieldset class="phone-trip-delay-options">
              <legend>Send an estimated delay</legend>
              <button type="submit" name="delay_minutes" value="5">5 minutes</button>
              <button type="submit" name="delay_minutes" value="10">10 minutes</button>
              <button type="submit" name="delay_minutes" value="15">15 minutes</button>
            </fieldset>
            <p id="phone-owner-trip-delay-feedback" class="phone-detail-meta" role="status"></p>
          </form>
        </details>
        <section id="phone-drive-discovery" class="phone-notification-panel phone-drive-discovery" aria-label="On the Way" hidden></section>
        <details id="phone-trip-history" class="phone-notification-panel phone-trip-history" hidden><summary>Trip history</summary></details>
        <section id="phone-push-owner" class="phone-notification-panel" hidden></section>
        <section id="phone-communication-profile" class="phone-connected-profile" aria-label="Connected user communication and activity" hidden></section>
        <div id="phone-dialer-owner-host"></div>
        <form id="phone-preferences" hidden>
          <fieldset>
            <legend>Location settings</legend>
            <div class="phone-preference-controls">
              <label>Update interval
                <select name="update_interval_seconds">
                  <option value="5">5 seconds</option>
                  <option value="15">15 seconds</option>
                  <option value="30">30 seconds</option>
                </select>
              </label>
              <label>GPS accuracy
                <select name="accuracy_mode">
                  <option value="high">High accuracy</option>
                  <option value="balanced">Balanced</option>
                </select>
              </label>
              <button type="submit" disabled>Save settings</button>
            </div>
          </fieldset>
          <p class="phone-preferences-status" role="status"></p>
        </form>
      </article>
    </div>
  </section>
  <section class="phone-archive-panel" role="tabpanel" id="phone-panel-history" aria-labelledby="phone-tab-history" hidden>
    <div class="phone-archive-heading"><h2>Location history</h2><label>Phone <select id="phone-history-device"></select></label></div>
    <p id="phone-history-status"></p>
    <form id="phone-history-form" class="phone-archive-actions">
      <label>Keep points for <select id="phone-history-retention"><option value="1">1 day</option><option value="7">7 days</option><option value="30">30 days</option></select></label>
      <button type="submit" id="phone-history-request">Request history</button>
      <button type="button" id="phone-history-stop" hidden>Stop history</button>
    </form>
    <div class="phone-trail-heading"><h3>Recorded trail</h3><span id="phone-history-count"></span></div>
    <p id="phone-history-range"></p>
    <ul id="phone-history-points" aria-label="Recent points on this page"></ul>
    <div class="phone-archive-actions">
      <button type="button" id="phone-history-fit" hidden>Fit trail</button>
      <button type="button" id="phone-history-earlier" hidden>Earlier points</button>
      <button type="button" id="phone-history-latest" hidden>Latest points</button>
      <button type="button" class="phone-destructive" id="phone-history-delete" hidden>Delete history</button>
    </div>
    <p id="phone-history-feedback" role="status"></p>
  </section>
  <section class="phone-archive-panel" role="tabpanel" id="phone-panel-places" aria-labelledby="phone-tab-places" hidden>
    <h2>Saved places</h2>
    <form id="phone-place-form" class="phone-archive-actions">
      <label>Phone <select id="phone-place-device"></select></label>
      <label>Place name <input id="phone-place-name" type="text" required maxlength="80" placeholder="Studio" autocomplete="off"></label>
      <button type="submit" id="phone-place-save">Save current location</button>
    </form>
    <p id="phone-place-source"></p>
    <form id="phone-destination-form" class="phone-archive-actions" hidden>
      <label>Destination name <input name="name" type="text" required maxlength="80" autocomplete="off"></label>
      <label>Latitude <input name="latitude" type="number" min="-90" max="90" step="any" required></label>
      <label>Longitude <input name="longitude" type="number" min="-180" max="180" step="any" required></label>
      <label><input name="favorite" type="checkbox"> Favorite</label>
      <button type="button" id="phone-destination-map-center">Use map center</button>
      <button type="submit">Save destination</button>
    </form>
    <ul id="phone-places-list" aria-label="Saved places"></ul>
    <p id="phone-place-feedback" role="status"></p>
  </section>
  <dialog id="phone-stream-dialog" class="phone-dialog phone-stream-dialog" aria-labelledby="phone-stream-name"
          data-endpoint="<?= e(url('/api/phone-camera-v1.php')) ?>">
    <header><h2 id="phone-stream-name">Phone camera</h2><button type="button" class="phone-close" id="phone-stream-close" aria-label="Close camera preview" autofocus>×</button></header>
    <div id="phone-stream-preview" data-state="connecting">
      <video id="phone-stream-video" autoplay playsinline muted disablepictureinpicture aria-label="Private live phone camera"></video>
      <span id="phone-stream-status" role="status"></span>
    </div>
    <button type="button" id="phone-stream-retry" hidden>Retry camera preview</button>
  </dialog>
  <dialog id="phone-archive-dialog" class="phone-dialog" aria-labelledby="phone-archive-dialog-title" aria-describedby="phone-archive-dialog-message">
    <header><h2 id="phone-archive-dialog-title"></h2></header><p id="phone-archive-dialog-message"></p>
    <div class="phone-dialog-actions"><button type="button" id="phone-archive-cancel" autofocus>Cancel</button><button type="button" class="phone-destructive" id="phone-archive-confirm">Delete</button></div>
  </dialog>
  <noscript><p>Enable JavaScript to pair phones and display their locations.</p></noscript>
  <dialog id="phone-pairing" aria-labelledby="phone-pair-title" class="phone-dialog">
    <header><h2 id="phone-pair-title">Connect phone</h2><button type="button" class="phone-close" id="phone-pair-close" aria-label="Close pairing">×</button></header>
    <div id="phone-invite-box" hidden>
      <p>Scan with the phone you want to connect. You’ll review its name and access here.</p>
      <div id="phone-qr"></div><p class="phone-expiry" id="phone-expiry"></p>
      <div class="phone-invite-actions"><a id="phone-join" target="_blank" rel="noopener noreferrer" hidden>Open pairing link</a><button type="button" id="phone-copy-invite" hidden>Copy pairing link</button><input id="phone-copy-invite-field" aria-label="Pairing link" readonly hidden><button type="button" id="phone-refresh-invite" hidden>Create new code</button></div>
      <details id="phone-install-code-box" hidden>
        <summary>Pair an installed VP3 Phone app instead</summary>
        <p>Open VP3 Phone from the Home Screen and enter this fresh one-use code. Share only with the intended phone holder. You still approve the resulting connection.</p>
        <label for="phone-install-code">Pairing code</label>
        <input id="phone-install-code" type="text" readonly autocomplete="off" spellcheck="false" autocapitalize="none">
        <button type="button" id="phone-copy-install-code">Copy pairing code</button>
        <p id="phone-copy-install-status" role="status"></p>
      </details>
    </div>
    <p id="phone-pair-status" role="status"></p>
    <div id="phone-handoff-pending"></div>
    <div id="phone-pending"></div>
  </dialog>
  <dialog id="phone-street-consent" class="phone-dialog" aria-labelledby="phone-street-title">
    <header><h2 id="phone-street-title">Load street detail?</h2><button type="button" class="phone-close" id="phone-street-close" aria-label="Close street detail">×</button></header>
    <p>OpenStreetMap will receive your IP address and the map areas you view, including areas around visible phones, trails and saved places. This applies while street detail is on.</p>
    <div class="phone-dialog-actions"><button type="button" id="phone-street-cancel">Keep local map</button><button type="button" class="phone-primary" id="phone-street-accept">Load street detail</button></div>
  </dialog>
  <dialog id="phone-revoke-confirm" class="phone-dialog" aria-labelledby="phone-revoke-title">
    <header><h2 id="phone-revoke-title">Disconnect phone?</h2></header><p id="phone-revoke-message"></p>
    <div class="phone-dialog-actions"><button type="button" id="phone-revoke-cancel" autofocus>Keep connected</button><button type="button" class="phone-primary" id="phone-revoke-accept">Disconnect phone</button></div>
  </dialog>
</div>
</main>
</div>
</body>
</html>
