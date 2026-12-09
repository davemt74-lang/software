(() => {
  'use strict';
  if (window.VP3Soundcheck) { window.VP3Soundcheck.mountChat(); return; }
  const make = (tag, text) => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
  };
  function mountChat() {
    const tools = document.getElementById('chatToolsContent');
    if (!tools || tools.querySelector('[data-soundcheck]')) return;
    const launcher = make('button', 'Soundcheck');
    launcher.type = 'button';
    launcher.dataset.soundcheck = '';
    tools.prepend(launcher);
    launcher.onclick = () => {
      document.querySelector('#chatToolsPanel .chat-tools-header button')?.click();
      open({restore:document.getElementById('chatToolsButton')});
    };
  }
  function open({onUse,restore,signal} = {}) {
    if (signal?.aborted) return;
    const dialog = make('dialog');
    dialog.className = 'vp3-soundcheck';
    dialog.setAttribute('aria-label', 'Soundcheck');
    const title = make('h3', 'Soundcheck');
    const prompt = make('p', 'Speak normally for five seconds. Your sample stays on this device until you close Soundcheck.');
    const label = make('label', 'Microphone');
    const select = make('select');
    select.add(new Option('Browser default', ''));
    label.append(select);
    const record = make('button', 'Record five seconds');
    const close = make('button', 'Close');
    record.type = close.type = 'button';
    const status = make('p');
    status.setAttribute('role', 'status');
    const actual = make('p');
    const audio = make('audio');
    audio.controls = true;
    audio.hidden = true;
    dialog.append(title, prompt, label, actual, record, status, audio, close);
    const use = make('button', 'Use this microphone');
    use.type = 'button';
    use.disabled = true;
    if (onUse) dialog.insertBefore(use,close);
    document.body.append(dialog);
    let session = null, url = '', alive = true;
    let checked = null;
    const devices = navigator.mediaDevices;
    function dropChecked() {
      checked?.release();
      checked = null;
      use.disabled = true;
    }
    function clearSample() {
      audio.pause();
      audio.removeAttribute('src');
      audio.load();
      audio.hidden = true;
      if (url) URL.revokeObjectURL(url);
      url = '';
    }
    function stop(s, keepMic = false) {
      if (session !== s) return;
      session = null;
      clearTimeout(s.timer);
      clearInterval(s.meter);
      if (s.recorder && s.recorder.state !== 'inactive') s.recorder.stop();
      if (!keepMic) {
        s.stream?.getTracks().forEach(track => track.stop());
        s.lease?.release();
      }
      if (s.context && s.context.state !== 'closed') s.context.close().catch(() => {});
      select.disabled = record.disabled = false;
    }
    function interrupt(message) {
      if (session) { stop(session); status.textContent = message; }
    }
    function dismiss() {
      if (!alive) return;
      alive = false;
      if (session) stop(session);
      dropChecked();
      signal?.removeEventListener('abort',dismiss);
      clearSample();
      window.removeEventListener('pagehide', dismiss);
      window.removeEventListener('stonefellow:chat-context-changing', dismiss);
      window.removeEventListener('stonefellow:voice-lease-lost', lost);
      document.removeEventListener('visibilitychange', visibility);
      if (dialog.open) dialog.close();
      dialog.remove();
      restore?.focus();
    }
    function visibility() { if (document.hidden) interrupt('Recording interrupted. Start again when ready.'); }
    function lost() { dropChecked(); interrupt('Microphone access changed. Start again when ready.'); }
    async function choices() {
      try {
        const list = await devices.enumerateDevices();
        if (!alive) return;
        const wanted = select.value;
        select.replaceChildren(new Option('Browser default', ''));
        for (const device of list.filter(d => d.kind === 'audioinput' && d.deviceId && d.deviceId !== 'default')) {
          select.add(new Option(device.label || 'Microphone ' + select.length, device.deviceId));
        }
        if ([...select.options].some(o => o.value === wanted)) select.value = wanted;
      } catch { /* The default input remains available when enumeration is restricted. */ }
    }
    async function run() {
      if (session) return;
      dropChecked();
      clearSample();
      actual.textContent = '';
      const s = {};
      session = s;
      select.disabled = record.disabled = true;
      status.textContent = 'Waiting for the microphone…';
      try {
        const manager = window.StonefellowVoiceLeaseV122;
        if (manager) {
          s.lease = manager.acquireCapture('soundcheck');
          if (!s.lease) throw Error('The microphone is in use. Finish the other recording and try again.');
        }
        const Audio = window.AudioContext || window.webkitAudioContext;
        if (!devices?.getUserMedia || !window.MediaRecorder || !Audio) throw Error('Open this page over HTTPS in a browser that supports microphone recording.');
        s.context = new Audio();
        const resumed = s.context.resume().then(() => true, () => false);
        const input = {autoGainControl:false, noiseSuppression:false, echoCancellation:false};
        if (select.value) input.deviceId = {exact:select.value};
        const stream = await devices.getUserMedia({audio:input, video:false});
        if (session !== s) { stream.getTracks().forEach(t => t.stop()); return; }
        s.stream = stream;
        if (s.lease && !s.lease.ownStream(stream)) throw Error('Microphone access changed. Try again.');
        if (!await resumed) throw Error('Audio analysis could not start. Try again.');
        if (session !== s) return;
        const track = stream.getAudioTracks()[0];
        actual.textContent = 'Recording input · ' + (track.label || 'Browser did not report a microphone name');
        track.onended = () => { if (session === s) interrupt('Microphone disconnected. Choose an input and try again.'); };
        void choices();
        const analyser = s.context.createAnalyser();
        analyser.fftSize = 2048;
        s.context.createMediaStreamSource(stream).connect(analyser);
        const samples = new Float32Array(analyser.fftSize);
        let loudest = 0, clipped = false, lastSecond = -1;
        const chunks = [];
        s.recorder = new MediaRecorder(stream);
        s.recorder.ondataavailable = e => { if (session === s && e.data.size) chunks.push(e.data); };
        s.recorder.onerror = () => { if (session === s) interrupt('Recording failed. Check the microphone and try again.'); };
        s.recorder.onstop = () => {
          if (session !== s) return;
          const keep = !!onUse && chunks.length > 0 && track.readyState === 'live';
          stop(s,keep);
          if (keep) {
            checked = {track, current:()=>track.readyState==='live' && !track.muted && (!s.lease || s.lease.isCurrent()),
              release:()=>{ track.onended=null; s.stream.getTracks().forEach(t=>t.stop()); s.lease?.release(); }};
            track.onended = () => { dropChecked(); status.textContent = 'Microphone disconnected. Run Soundcheck again.'; };
            use.disabled = false;
          }
          if (!chunks.length) { status.textContent = 'No sample was recorded. Try again.'; return; }
          url = URL.createObjectURL(new Blob(chunks, {type:s.recorder.mimeType || chunks[0].type}));
          audio.src = url;
          audio.hidden = false;
          status.textContent = clipped ? 'Clipping detected. Lower the input gain and record again.'
            : loudest < 0.025 ? 'Weak signal. Move closer or raise the input gain and record again.'
            : 'Level looks good. Play the sample to hear how you sound.';
          record.textContent = 'Record again';
        };
        s.recorder.start();
        const started = performance.now();
        function measure() {
          analyser.getFloatTimeDomainData(samples);
          let energy = 0;
          for (const sample of samples) {
            energy += sample * sample;
            if (Math.abs(sample) >= 0.985) clipped = true;
          }
          loudest = Math.max(loudest, Math.sqrt(energy / samples.length));
          const left = Math.max(1, Math.ceil(5 - (performance.now() - started) / 1000));
          if (left !== lastSecond) status.textContent = 'Recording · ' + left + ' s';
          lastSecond = left;
        }
        measure();
        s.meter = setInterval(measure, 20);
        s.timer = setTimeout(() => { if (session === s && s.recorder.state === 'recording') s.recorder.stop(); }, 5000);
      } catch (error) {
        if (session !== s) return;
        stop(s);
        status.textContent = error.name === 'NotAllowedError' ? 'Microphone access was declined. Allow it in browser settings and try again.'
          : ['NotFoundError','OverconstrainedError','NotReadableError'].includes(error.name) ? 'Microphone unavailable. Reconnect it or choose another input.'
          : error.message;
      }
    }
    select.onchange = dropChecked;
    use.onclick = () => {
      if (!checked?.current()) { dropChecked(); status.textContent='Microphone changed. Run Soundcheck again.'; return; }
      const mic=checked;
      checked=null;
      dismiss();
      onUse(mic);
    };
    signal?.addEventListener('abort',dismiss,{once:true});
    close.onclick = dismiss;
    record.onclick = run;
    dialog.onclose = dismiss;
    dialog.oncancel = e => { e.preventDefault(); dismiss(); };
    window.addEventListener('pagehide', dismiss);
    window.addEventListener('stonefellow:chat-context-changing', dismiss);
    window.addEventListener('stonefellow:voice-lease-lost', lost);
    document.addEventListener('visibilitychange', visibility);
    dialog.showModal();
    void choices();
  }
  window.VP3Soundcheck=Object.freeze({open,mountChat});
  mountChat();
})();
