<dialog id="phone-diagnostics" aria-labelledby="phone-diagnostics-title">
  <header>
    <div class="diag-line">
      <h2 id="phone-diagnostics-title">Phone diagnostics</h2>
      <button id="phone-diagnostics-close" type="button" class="text-button">Close</button>
    </div>
    <div class="diag-line">
      <span id="phone-diagnostics-lights">Camera off · Mic off</span>
      <button id="phone-diagnostics-stop" type="button" disabled>Stop all</button>
    </div>
    <p id="phone-diagnostics-status" role="status"></p>
  </header>
  <section aria-labelledby="phone-diagnostics-local">
    <h3 id="phone-diagnostics-local">On this phone</h3>
    <p>Choose each input separately. Nothing is recorded or posted to Chat. Hiding this screen ends the check.</p>
    <div class="diag-line">
      <select id="phone-diagnostics-lens" aria-label="Camera">
        <option value="environment">Rear camera</option>
        <option value="user">Front camera</option>
      </select>
      <button type="button" id="phone-diagnostics-video" disabled>Preview</button>
    </div>
    <video id="phone-diagnostics-preview" aria-label="Local camera preview" hidden muted playsinline disablepictureinpicture disableremoteplayback></video>
    <p id="phone-diagnostics-picture">Video untested</p>
    <div class="diag-line">
      <meter aria-label="Microphone level" min="0" max="1" value="0" id="phone-diagnostics-level"></meter>
      <button type="button" id="phone-diagnostics-audio" disabled>Test mic</button>
    </div>
    <p id="phone-diagnostics-signal">Microphone untested</p>
  </section>
  <section aria-labelledby="phone-diagnostics-target">
    <h3 id="phone-diagnostics-target">Send a test to HomeServer</h3>
    <p id="phone-diagnostics-remote" role="status">Local only. Review the destination before sharing.</p>
    <div id="phone-diagnostics-invite">
      <label for="phone-diagnostics-key">Test key from HomeServer</label>
      <input type="text" id="phone-diagnostics-key" inputmode="text" autocapitalize="characters" spellcheck="false" autocomplete="off" autocorrect="off" maxlength="48" placeholder="26 characters">
      <button type="button" class="secondary" id="phone-diagnostics-review" disabled>Review test</button>
    </div>
    <div id="phone-diagnostics-approval" hidden>
      <label id="phone-diagnostics-audio-choice"><input type="checkbox" id="phone-diagnostics-sound" autocomplete="off">Include microphone in this test</label>
      <button type="button" id="phone-diagnostics-share" disabled>Share for test</button>
    </div>
  </section>
</dialog>
