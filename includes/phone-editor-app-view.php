  <section id="phone-media-submit" class="phone-media-submit" aria-labelledby="phone-media-title" hidden>
    <h2 id="phone-media-title">Submit photos or video</h2>
    <p>Choose an existing photo or video, or capture a new one. Review it, then submit it to the owner’s private media library and Chat. Their editor can be closed.</p>
    <p id="phone-media-destination" class="phone-media-destination" aria-live="polite">Destination: media library.</p>
    <p id="phone-media-assignment" hidden></p>
    <button type="button" id="phone-media-assignment-clear" hidden>Leave assignment mode</button>
    <p id="phone-media-retake" hidden></p>
    <button type="button" id="phone-media-retake-clear" hidden>Leave retake mode</button>
    <div class="phone-media-actions">
      <button type="button" id="phone-media-photo">Take photo</button>
      <button type="button" id="phone-media-record">Record video</button>
      <button type="button" id="phone-media-choose">Choose media</button>
    </div>
    <input id="phone-media-photo-input" type="file" accept="image/*" capture="environment" hidden>
    <input id="phone-media-record-input" type="file" accept="video/*" capture="environment" hidden>
    <input id="phone-media-choose-input" type="file" accept="image/*,video/*" hidden>
    <p id="phone-media-status" role="status" aria-live="polite">Photos up to 25 MB; videos up to 32 MB. Nothing is sent until you tap Submit.</p>
    <div id="phone-media-review" hidden>
      <img id="phone-media-image" alt="Photo ready to submit" hidden>
      <video id="phone-media-video" aria-label="Review video before submitting" controls playsinline preload="metadata" hidden></video>
      <p id="phone-media-name"></p>
      <progress id="phone-media-progress" max="100" value="0" aria-label="Media upload progress" hidden></progress>
      <div class="phone-media-actions">
        <button type="button" id="phone-media-send">Submit to owner</button>
        <a id="phone-media-save" download>Save copy to device</a>
        <button type="button" id="phone-media-discard">Discard</button>
      </div>
    </div>
  </section>
