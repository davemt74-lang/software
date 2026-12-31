<div id="vp3-hardware-studio">
  <div class="studio-head"><h2>Configure your build</h2><button class="hw-btn" type="button" id="vhs-lab" aria-controls="vp3-hardware-lab">Prototype Lab</button><button class="hw-btn" type="button" id="vhs-cost" aria-controls="vhs-cost-panel" aria-expanded="false" hidden>Cost &amp; pricing</button><button class="hw-btn" type="button" id="vhs-production" aria-controls="vhs-production-panel" aria-expanded="false" hidden>Production</button><button class="hw-btn" type="button" id="vhs-owned">My hardware</button></div>
  <section id="vhs-production-panel" class="vpr" aria-label="Hardware production" hidden></section>
  <section id="vhs-cost-panel" aria-label="Build cost and pricing" hidden></section>
  <div class="studio-kit-choices studio-block" role="group" aria-label="Starter builds">
    <div class="studio-kit-choice" role="group" aria-label="Audio starter kit"><button class="hw-btn" type="button" data-preset="audio" aria-pressed="true">Audio starter</button><button class="hw-btn hw-kit-buy" type="button" data-hardware-kit-buy="audio-starter-v1">Check availability</button></div>
    <div class="studio-kit-choice" role="group" aria-label="Screen and camera starter kit"><button class="hw-btn" type="button" data-preset="screen" aria-pressed="false">Screen + camera starter</button><button class="hw-btn hw-kit-buy" type="button" data-hardware-kit-buy="screen-camera-starter-v1">Check availability</button></div>
  </div>
  <p class="hw-small hw-muted">Buy this kit opens the standard kit in the VP3 Store. For your changes, save the build and choose Review saved build.</p>
  <div class="studio-config">
    <label class="hw-label board-field">Board
      <select class="hw-select" id="vhs-board"><option value="lyrat">ESP32-LyraT-Mini V1.2</option><option value="s31">ESP32-S31-Korvo-1 V1.1</option><option value="custom">Other board · specs needed</option></select>
    </label>
    <label class="hw-label">Battery
      <select class="hw-select" id="vhs-battery"><option value="lipo">3.7 V LiPo · 2,000 mAh</option><option value="v25">Voltaic V25 · USB 5 V</option></select>
    </label>
    <label class="hw-label">Connection view
      <select class="hw-select" id="vhs-mode"><option value="battery">Battery use</option><option value="program">Programming</option><option value="charge">Battery charging</option></select>
    </label>
  </div>
  <div class="custom-fields" id="vhs-custom-fields" hidden>
    <label class="hw-label">Board model<input class="hw-input" id="vhs-custom-name" maxlength="70" value="My board"></label>
    <label class="hw-label">Width (mm)<input class="hw-input" id="vhs-custom-width" type="number" min="10" max="200" placeholder="Unknown"></label>
    <label class="hw-label">Depth (mm)<input class="hw-input" id="vhs-custom-depth" type="number" min="10" max="200" placeholder="Unknown"></label>
  </div>
  <div class="studio-row addon-row">
    <label class="hw-check"><input class="hw-check-input" id="vhs-speaker" type="checkbox" checked><span class="hw-check-label">4 Ω / 3 W speaker</span></label>
    <label class="hw-check"><input class="hw-check-input" id="vhs-lcd" type="checkbox" disabled><span class="hw-check-label">LCD subboard</span></label>
    <label class="hw-check"><input class="hw-check-input" id="vhs-camera" type="checkbox" disabled><span class="hw-check-label">Fitted camera module</span></label>
  </div>
  <div class="compatibility" aria-live="polite"><span class="status-word" id="vhs-fit">Check battery polarity</span><span class="hw-small hw-muted" id="vhs-fit-detail">Physical fit does not establish firmware support.</span></div>

  <details class="studio-block hw-live">
    <summary class="hw-label">.vp3 playback · hardware verification pending</summary>
    <p id="vhs-player-board" class="hw-small">Audio Starter can record a short mono clip in RAM. USB audio transport and full album playback are unverified.</p>
    <p class="hw-small hw-muted">Reader requirement · VP3M 1.0 with protected local unlock and MP3 decoding. Video editions require VP3M 1.1 and compatible video codecs. Board codec support, protected storage capacity, firmware and measured power budget are unverified. A fitted speaker or connected badge cannot qualify a player.</p>
    <a id="vhs-player-check" href="/vp3-hardware-check.php#starter" target="_blank" rel="noopener noreferrer">Open .vp3 hardware checks</a>
  </details>
  <section class="studio-block hw-live" aria-labelledby="vhs-live-heading">
    <h3 id="vhs-live-heading">Live kit diagnostics</h3>
    <p class="hw-small hw-muted">Select the purchased kit and installation to overlay its reports on this schematic. Driver readiness does not verify sound, image quality or wiring.</p>
    <div class="studio-config">
      <label class="hw-label">Purchased kit<select class="hw-select" id="vhs-live-unit"><option value="">Choose your kit…</option></select></label>
      <label class="hw-label">Installation<select class="hw-select" id="vhs-live-installation" disabled><option value="">Choose its installation…</option></select></label>
      <button class="hw-btn" id="vhs-live-refresh" type="button">Refresh diagnostics</button>
    </div>
    <p class="hw-small" id="vhs-live-status" role="status">No kit selected · planning view</p>
    <div class="hw-live-parts" id="vhs-live-parts" aria-label="Reported components"></div>
  </section>
  <div class="studio-workspace">
    <div class="studio-stage">
      <svg class="scene" id="vhs-scene" role="img" aria-label="Rotatable 3D schematic of the selected hardware build. Use the inspection menu for an accessible list of components and connections." viewbox="0 0 600 402"><title>VP3 hardware build</title></svg>
      <div class="studio-legend hw-small"><span><i class="legend-line selected"></i>Selected</span><span><i class="legend-line"></i>Physical cable</span><span><i class="legend-line wireless"></i>Software / wireless</span></div>
      <div class="hw-small hw-muted scene-note">Drag to rotate · tap a part or cable · port positions are schematic</div>
      <div class="studio-view">
        <label class="hw-label">View angle<select class="hw-select" id="vhs-angle"><option value="oblique">3D angle</option><option value="top">Top</option><option value="front">Front</option><option value="rear">Rear</option></select></label>
        <label class="hw-label">Zoom <span class="hw-tabular" id="vhs-zoom-value">100%</span><input class="hw-range" id="vhs-zoom" type="range" min="75" max="170" value="100"></label>
        <label class="hw-label" id="vhs-lift-field" hidden>Explode assembly <span class="hw-tabular" id="vhs-lift-value">50%</span><input class="hw-range" id="vhs-lift" type="range" min="0" max="100" value="50"></label>
        <div class="studio-row"><button class="hw-btn" type="button" id="vhs-turn-left" aria-label="Rotate left">Rotate left</button><button class="hw-btn" type="button" id="vhs-turn-right" aria-label="Rotate right">Rotate right</button></div>
      </div>
    </div>
    <aside class="inspector" aria-label="Component and connection inspector">
      <div class="inspect-label"><label class="hw-label" for="vhs-inspect">Inspect</label><button class="hw-btn hw-btn-ghost" type="button" id="vhs-units">Inches</button></div>
      <select class="hw-select" id="vhs-inspect" aria-label="Choose a component or connection"></select>
      <div class="hw-card studio-block"><div class="detail-body" aria-live="polite" id="vhs-detail"></div></div>
      <div class="inspect-form"><label class="hw-label" for="vhs-record-status" id="vhs-record-label">My component status</label><select class="hw-select" id="vhs-record-status"></select></div>
      <div class="hw-small hw-muted record-note">Manual record · no device telemetry</div>
    </aside>
  </div>

  <div class="studio-block"><h3>Connections</h3><div class="connection-choices" id="vhs-connections"></div></div>
  <div class="hw-small hw-muted studio-foot" id="vhs-cable-note"></div>
  <hr class="studio-block">
  <div class="studio-row"><h3>VP3 readiness</h3><span class="hw-small hw-muted">Hardware ≠ installed firmware ≠ permission</span></div>
  <div class="requirement-list">
    <div><span class="status-word">Firmware + pairing needed</span><span class="hw-small">Flash the board adapter, configure Wi-Fi, then pair an installation to its owner.</span></div>
    <div><span class="status-word">Audio, calls, chat + music</span><span class="hw-small">Require VP3 transport and feature integration. Phone calls and SMS need a phone or service bridge.</span></div>
    <div><span class="status-word" id="vhs-camera-ready">No camera in this starter</span><span class="hw-small" id="vhs-camera-readiness">Mic access remains off until the user grants permission.</span></div>
    <div><span class="status-word">Reported / verified state: unknown</span><span class="hw-small">Manual build notes do not certify a device or grant sensor access.</span></div>
  </div>
  <hr class="studio-block">
  <section class="sdk-section" aria-labelledby="vhs-sdk-heading">
    <h3 id="vhs-sdk-heading">Kit, SDK &amp; installation</h3>
    <div class="studio-config sdk-options">
      <label class="hw-label">Service preference<select class="hw-select" id="vhs-service"><option value="self_install">Kit + SDK · self install</option><option value="assisted_install">Kit + SDK install service</option><option value="custom_sdk">Custom build + SDK changes</option></select></label>
      <label class="hw-label">Custom SDK requirements<textarea class="hw-input" id="vhs-sdk-request" maxlength="2000" rows="3" placeholder="Drivers, sensors, audio routing or other changes needed for this build"></textarea></label>
    </div>
    <label class="hw-check"><input class="hw-check-input" id="vhs-homeserver-required" type="checkbox"><span>HomeServer integration required</span></label>
    <label class="hw-label" id="vhs-homeserver-note-field" hidden>HomeServer requirements<textarea class="hw-input" id="vhs-homeserver-notes" maxlength="1200" rows="2" placeholder="Local processing, USB/serial adapter, device gateway or offline requirements"></textarea></label>
    <p class="hw-small hw-muted">Service preferences record your requested setup. Kits and VP3 SDK packages require a released, tested board adapter before installation can be offered.</p>
    <dl class="sdk-summary" id="vhs-sdk-summary"></dl>
    <details class="studio-block"><summary>Record an SDK install or update</summary>
      <div class="studio-config">
        <label class="hw-label">Operation<select id="vhs-sdk-operation" class="hw-select"><option value="install">Install</option><option value="update">Update</option><option value="rollback">Rollback</option></select></label>
        <label class="hw-label">SDK version<input class="hw-input" id="vhs-sdk-version" maxlength="64" placeholder="e.g. 1.0.0"></label>
        <label class="hw-label">Reported result<select class="hw-select" id="vhs-sdk-outcome"><option value="planned">Planned</option><option value="started">Started</option><option value="succeeded">Succeeded · my report</option><option value="failed">Failed</option><option value="unknown">Outcome unknown</option></select></label>
      </div>
      <label class="hw-label">Result notes<textarea class="hw-input" id="vhs-sdk-note" maxlength="1000" rows="2"></textarea></label>
      <div class="studio-row studio-block"><button class="hw-btn" id="vhs-sdk-record" type="button" disabled>Record SDK result</button><span class="hw-small hw-muted" id="vhs-sdk-help">Save the current build first.</span></div>
    </details>
    <ol class="sdk-history" id="vhs-sdk-history" aria-label="SDK installation and update history"></ol>
  </section>
  <details class="studio-block"><summary>Additional components &amp; custom build requirements</summary>
    <ul id="vhs-custom-parts" class="custom-parts"></ul>
    <form id="vhs-part-form">
      <div class="studio-config">
        <label class="hw-label">Component name<input class="hw-input" name="part_name" maxlength="80" required></label>
        <label class="hw-label">Category<select class="hw-select" name="part_category"><option value="sensor">Sensor</option><option value="power">Power module</option><option value="camera">Camera</option><option value="speaker">Speaker</option><option value="battery">Battery</option><option value="board">Board</option><option value="other">Other</option></select></label>
        <label class="hw-label">Connector<input class="hw-input" name="part_connector" maxlength="160" placeholder="Unverified"></label>
        <label class="hw-label">Width (mm)<input class="hw-input" name="part_width" type="number" min="0.1" max="500" step=".01"></label>
        <label class="hw-label">Depth (mm)<input class="hw-input" name="part_depth" type="number" min="0.1" max="500" step=".01"></label>
        <label class="hw-label">Height (mm)<input class="hw-input" name="part_height" type="number" min="0.1" max="500" step=".01"></label>
      </div>
      <label class="hw-label">Specifications / connection requirements<textarea class="hw-input" name="part_notes" maxlength="600" rows="2"></textarea></label>
      <label class="hw-check"><input class="hw-check-input" name="part_sdk_change" type="checkbox"><span>May need custom SDK changes</span></label>
      <button class="hw-btn" type="submit">Add component</button>
    </form>
    <p class="hw-small hw-muted">Additional parts are unverified requirements until their power, interfaces, drivers and physical fit are checked.</p>
  </details>
  <hr class="studio-block">
  <div class="build-row">
    <label class="hw-label">Build name<input class="hw-input" id="vhs-build-name" maxlength="80" value="VP3 audio test"></label>
    <button class="hw-btn" type="button" id="vhs-save">Save to VP3</button>
    <button class="hw-btn" type="button" id="vhs-export">Export build record</button>
    <button class="hw-btn" type="button" id="vhs-order" disabled>Review saved build</button>
  </div>
  <div class="record-note hw-small hw-muted" id="vhs-save-note" aria-live="polite">New private build · save it to your VP3 account</div>
  <div class="studio-block"><button type="button" id="vhs-versions" class="hw-btn" disabled>Design history</button>
    <div id="vhs-history" hidden></div></div>
  <div class="storage-row studio-block"><label class="hw-label" for="vhs-saved">Your builds</label><label class="hw-check"><input id="vhs-show-archived" class="hw-check-input" type="checkbox"><span>Include archived</span></label><select class="hw-select" id="vhs-saved"><option value="">Choose a saved build…</option></select><button class="hw-btn" id="vhs-load" type="button">Load</button><button class="hw-btn" id="vhs-archive" type="button" disabled>Archive build</button><button class="hw-btn" id="vhs-discuss" type="button">Discuss with Agent</button></div>
  <div class="hw-small hw-muted studio-foot">Board, battery and speaker footprints use millimeters internally. Accessory geometry, populated heights and exploded spacing are illustrative; no enclosure fit is certified.</div>

  </div>

<?php require __DIR__.'/hardware-builds-lab-view-v1.php'; ?>
