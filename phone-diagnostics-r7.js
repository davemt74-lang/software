'use strict';

// No ordinary camera, map, chat, recording, or device-control route is used here.
window.VP3PhoneDiagnosticsR7 = function ({busy}) {
  const by = name => document.getElementById('phone-diagnostics' + (name ? '-' + name : ''));
  const dialog = by(), trigger = by('open'), lens = by('lens'), preview = by('preview');
  const sound = by('sound'), status = by('status'), remote = by('remote');
  const level = by('level'), picture = by('picture'), mic = by('signal');
  if (!dialog?.showModal || !trigger) return null;
  let identity = '', device, life = null, generation = 0;
  const calls = new Set();
  const local = 'Local only. Review the destination before sharing.';
  const blocked = 'A camera, recording or call is already in use. Finish it first.';
  const lost = 'Phone access changed or could not be verified. Close and retry.';
  const active = s => life === s && dialog.open && device && !document.hidden && navigator.onLine !== false;
  const conflict = () => busy() || calls.size > 0 || !!document.querySelector('.phone-dialer-alert:not([hidden])');
  const deadline = ms => ({wall:Date.now() + ms, mono:performance.now() + ms});
  const left = limit => Math.min(limit.wall - Date.now(), limit.mono - performance.now());
  const current = s => active(s) && s.revision && !conflict() && left(s.fresh) > 0 &&
    (!s.limit || left(s.limit) > 0) && (!s.request || s.request.expiresAt > Date.now());
  const lensName = mode => mode === 'user' ? 'Front' : 'Rear';
  const mark = entry => entry ? entry.track ? 'on' : 'pending' : 'off';

  function render() {
    const s = life, ready = s && current(s);
    const v = s?.video, a = s?.audio, req = s?.request;
    const running = !!s?.sharing;
    const leftSecs = s?.limit ? Math.max(0, Math.ceil(left(s.limit)/1000)) : null;
    const lights = 'Camera ' + mark(v) + ' · Mic ' + mark(a) + (leftSecs === null ? '' : ' · ' + leftSecs + 's');
    if (by('lights').textContent !== lights) by('lights').textContent = lights;
    for (const kind of ['video','audio']) {
      const button = by(kind), on = !!s?.[kind];
      button.toggleAttribute('data-live',on);
      const label = kind === 'video' ? (on ? 'Stop camera' : 'Preview') : (on ? 'Stop mic' : 'Test mic');
      if (button.textContent !== label) button.textContent = label;
      button.disabled = !on && (!ready || running || !!req && !(kind === 'video' ? req.camera : req.microphone));
    }
    lens.disabled = !ready || !!req;
    by('stop').disabled = !s || !(v || a || req || s.reviewing);
    by('approval').hidden = !req || running;
    by('invite').hidden = !!req;
    by('review').disabled = !ready || s.reviewing || !window.VP3PhoneDiagnosticsTransport?.review;
    by('key').disabled = by('review').disabled;
    by('audio-choice').hidden = !req?.microphone;
    sound.disabled = !req?.microphone || !a?.track || running;
    by('share').disabled = !ready || !req || running ||
      (req.camera ? !v?.track || req.camera !== lens.value : !sound.checked) ||
      (sound.checked && (!a?.track || !req.microphone)) || !!a !== sound.checked;
  }

  function release(s,kind) {
    const e = s[kind];
    if (!e) return;
    s[kind] = null;
    clearInterval(e.timer);
    e.track?.stop();
    if (kind === 'video') {
      if (e.callback != null) preview.cancelVideoFrameCallback?.(e.callback);
      preview.pause();
      preview.srcObject = null;
      preview.hidden = true;
      picture.textContent = 'Camera off';
    } else {
      sound.checked = false;
      e.source?.disconnect();
      e.analyser?.disconnect();
      e.samples?.fill(0);
      e.context?.close().catch(() => {});
      level.value = 0;
      mic.textContent = 'Microphone off';
    }
  }
  function finish(message = 'Check ended.') {
    const s = life;
    if (!s) return;
    life = null;
    clearInterval(s.tick);
    clearTimeout(s.check);
    release(s,'audio');
    release(s,'video');
    by('key').value = '';
    sound.checked = false;
    status.textContent = message + ' Close to start again.';
    remote.textContent = s.sharing ? 'Phone stopped. HomeServer release unconfirmed.' : 'No test is being shared.';
    s.controller.abort();
    if (s.connection) {
      try {
        Promise.resolve(s.connection.stop()).then(confirmed => {
          if (confirmed === true && s.generation === generation && !life && dialog.open) remote.textContent = 'Phone and HomeServer stopped.';
        }).catch(() => {});
      } catch {}
    }
    render();
  }
  function stopOne(s,kind) {
    if (!s[kind]) return;
    release(s,kind);
    if (s.sharing) {
      if (!s.connection || !s.video && !s.audio) return finish();
      const fail = () => { if (life === s) finish('Test route closed.'); };
      try { Promise.resolve(s.connection.remove(kind)).catch(fail); } catch { fail(); }
    }
    render();
  }

  // The six-second freshness limit includes time spent waiting for the reply.
  async function check(s) {
    if (life !== s || s.checking) return;
    s.checking = true;
    const fresh = deadline(6000);
    try {
      const reply = await fetch('api/phone-location-v1.php?diagnostics_r7=1',{
        method:'POST', credentials:'same-origin', mode:'same-origin', cache:'no-store', redirect:'error',
        signal:s.controller.signal, referrerPolicy:'strict-origin',
        headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
        body:JSON.stringify({action:'check',device_id:device.id,generation:device.generation})
      });
      const facts = await reply.json();
      if (life !== s) return;
      if (!active(s) || !reply.ok || facts?.ok !== true || facts.device_id !== device.id ||
          facts.generation !== device.generation || !Number.isSafeInteger(facts.expires_at) ||
          !/^[0-9a-f]{64}$/.test(facts.revision) || (s.revision && s.revision !== facts.revision) ||
          left(fresh) <= 0 || left(s.fresh) <= 0 || facts.expires_at * 1000 <= Date.now()) return finish(lost);
      if (facts.busy !== false || conflict()) return finish(blocked);
      fresh.wall = Math.min(fresh.wall, facts.expires_at * 1000);
      if (!s.revision) status.textContent = 'Local preview ends after 60 seconds. Move, then speak and pause to check sound.';
      s.fresh = fresh;
      s.revision = facts.revision;
      render();
    } catch { if (life === s) finish(lost); }
    finally {
      s.checking = false;
      // A slow first response must not consume the next renewal slot.
      if (life === s) s.check = setTimeout(() => check(s),Math.max(250,left(s.fresh) - 3500));
    }
  }
  function open() {
    if (!device || dialog.open || document.hidden || !window.isSecureContext) return;
    const s = life = {generation:++generation,controller:new AbortController(),fresh:deadline(6000)};
    status.textContent = 'Checking this phone…';
    picture.textContent = 'Video untested';
    mic.textContent = 'Microphone untested';
    lens.value = 'environment';
    by('key').value = '';
    sound.checked = false;
    remote.textContent = window.VP3PhoneDiagnosticsTransport?.review ? local : 'Local only. Private transport is unavailable.';
    dialog.showModal();
    render();
    if (!navigator.mediaDevices?.getUserMedia) return finish('Sensor access is unavailable in this browser.');
    if (conflict()) return finish(blocked);
    function begin() {
      if (life !== s) return;
      void check(s);
      s.tick = setInterval(() => {
        if (!active(s) || left(s.fresh) <= 0) return finish(lost);
        if (conflict()) return finish(blocked);
        if (s.limit && left(s.limit) <= 0 || s.request && Date.now() >= s.request.expiresAt) return finish('Test time ended.');
        for (const entry of [s.video,s.audio]) {
          if (!entry?.track) continue;
          const settings = entry.track.getSettings();
          if (entry.track.readyState !== 'live' || !entry.track.enabled ||
              entry.deviceId !== settings.deviceId || entry === s.video &&
              (entry.lens !== lens.value || entry.lens !== settings.facingMode)) return finish('Input changed.');
        }
        render();
      },200);
    }
    if (navigator.locks?.request) {
      navigator.locks.request('vp3-phone-diagnostics-r7',{ifAvailable:true},lock => {
        if (life !== s) return;
        if (!lock) return finish('Another phone test is open.');
        begin();
        return new Promise(resolve => s.controller.signal.addEventListener('abort',resolve,{once:true}));
      }).catch(() => { if (life === s) finish(lost); });
    } else begin();
  }

  function measureVideo(s,e,stream) {
    preview.toggleAttribute('data-front',e.lens === 'user');
    preview.muted = true;
    preview.srcObject = stream;
    preview.hidden = false;
    preview.play().catch(() => { if (s.video === e) finish('The camera preview could not start.'); });
    let count = 0, last = 0, maxGap = 0, previous = -1, start = performance.now();
    const frame = (now,info) => {
      if (s.video !== e) return;
      if (info.mediaTime > previous) {
        if (last) maxGap = Math.max(maxGap,now-last);
        previous = info.mediaTime;
        last = now;
        count++;
      }
      e.callback = preview.requestVideoFrameCallback(frame);
    };
    e.callback = preview.requestVideoFrameCallback?.(frame);
    picture.textContent = 'Waiting for moving frames…';
    e.timer = setInterval(() => {
      const now = performance.now();
      const frames = preview.getVideoPlaybackQuality?.();
      const state = !preview.requestVideoFrameCallback ? 'Frame rate unknown' :
        !last || now - last >= 1000 ? 'No fresh frames' : (1000 * count / (now - start)).toFixed(1) + ' fps';
      picture.textContent = lensName(e.lens) + ' · ' + preview.videoWidth + ' × ' + preview.videoHeight +
        ' · ' + state + ' · Drops ' + (frames?.droppedVideoFrames ?? 'unknown') +
        ' · Max gap ' + (maxGap ? Math.round(Math.max(maxGap,now-last)) + ' ms' : 'unknown');
      count = 0;
      start = now;
    },1000);
  }
  function measureAudio(e,stream) {
    const context = e.context;
    e.source = context.createMediaStreamSource(stream);
    e.analyser = context.createAnalyser();
    e.source.connect(e.analyser); // No destination, recorder or replay buffer.
    e.samples = new Float32Array(e.analyser.fftSize);
    let loudest = 0, quiet = 0, clipped = false;
    e.timer = setInterval(() => {
      if (context.state !== 'running') {
        level.value = 0;
        mic.textContent = 'Microphone level unavailable';
        return;
      }
      e.analyser.getFloatTimeDomainData(e.samples);
      let peak = 0;
      for (const value of e.samples) peak = Math.max(peak,Math.abs(value));
      e.samples.fill(0);
      level.value = peak;
      loudest = Math.max(loudest,peak);
      clipped ||= peak >= .99;
      quiet = peak < .008 ? quiet + 1 : 0;
      const state = quiet >= 7 ? 'Quiet' : peak < .008 ? 'Listening' : 'Signal detected';
      mic.textContent = state + ' · Peak ' + Math.round(loudest * 100) + '%' + (clipped ? ' · Possible clipping' : '');
    },100);
  }

  async function toggle(kind) {
    const s = life;
    if (!s) return;
    if (s[kind]) return stopOne(s,kind);
    if (!current(s) || by(kind).disabled || s.sharing) return;
    const isVideo = kind === 'video', label = isVideo ? picture : mic;
    const e = s[kind] = {lens:lens.value};
    if (!s.limit) s.limit = deadline(60000);
    label.textContent = 'Waiting for permission…';
    render();
    let stream;
    try {
      if (!isVideo) {
        const Audio = window.AudioContext || window.webkitAudioContext;
        e.context = new Audio();
        e.context.resume().catch(() => {});
      }
      stream = await navigator.mediaDevices.getUserMedia(isVideo ?
        {audio:false,video:{facingMode:{exact:e.lens},width:{ideal:640},frameRate:{ideal:24,max:30}}} :
        {audio:true,video:false});
      if (s[kind] !== e || !current(s)) {
        stream.getTracks().forEach(t => t.stop());
        if (s[kind] === e) finish(lost);
        return;
      }
      const [track] = stream.getTracks();
      if (stream.getTracks().length !== 1 || track?.kind !== kind || track.readyState !== 'live' ||
          !track.enabled || isVideo && (track.getSettings().facingMode !== e.lens || lens.value !== e.lens)) throw Error();
      if (!s.previewStarted) { s.previewStarted = true; s.limit = deadline(60000); }
      e.track = track;
      e.deviceId = track.getSettings().deviceId;
      const interrupted = () => {
        if (s[kind] === e) finish((isVideo ? 'Camera' : 'Microphone') + ' muted or interrupted.');
      };
      track.addEventListener('ended',interrupted,{once:true});
      track.addEventListener('mute',interrupted,{once:true});
      if (isVideo) measureVideo(s,e,stream);
      else measureAudio(e,stream);
      render();
    } catch (error) {
      stream?.getTracks().forEach(t => t.stop());
      if (s[kind] !== e) return;
      release(s,kind);
      label.textContent = error.name === 'NotAllowedError' ? 'Permission declined' :
        isVideo ? 'Selected camera unavailable or lens unverified' : 'Microphone unavailable';
      render();
    }
  }

  async function review() {
    const s = life;
    if (!s || !current(s) || by('review').disabled) return;
    const key = by('key').value.toUpperCase().replace(/[\s-]/g,'');
    by('key').value = '';
    if (!/^[A-Z0-9]{26}$/.test(key)) {
      remote.textContent = 'Enter the 26-character test key shown on HomeServer.';
      return;
    }
    s.reviewing = true;
    render();
    remote.textContent = 'Verifying HomeServer…';
    try {
      const request = await window.VP3PhoneDiagnosticsTransport.review({
        key, signal:s.controller.signal, device_id:device.id, generation:device.generation, revision:s.revision,
        onWithdraw:() => { if (life === s) finish('HomeServer request ended.'); }
      });
      if (life !== s) return;
      if (!current(s) || !request || typeof request.start !== 'function' || !request.label ||
          ![null,'environment','user'].includes(request.camera) || typeof request.microphone !== 'boolean' ||
          !(request.camera || request.microphone) || !Number.isSafeInteger(request.expiresAt) ||
          request.expiresAt <= Date.now()) throw Error();
      if (s.video && s.video.lens !== request.camera || s.audio && !request.microphone) {
        return finish('The requested inputs differ. Review this key before previewing.');
      }
      s.request = request;
      if (request.camera) lens.value = request.camera;
      const inputs = [request.camera && lensName(request.camera) + ' camera',request.microphone && 'microphone'].filter(Boolean).join(' and ');
      sound.checked = false;
      const approval = request.microphone && request.camera ? ' To send video alone, leave the mic off.' : '';
      remote.textContent = request.label + ' requests ' + inputs + '.' + approval + ' Test each input here first. Sharing lasts up to 60 seconds and ends by ' +
        new Date(request.expiresAt).toLocaleTimeString() + '.';
    } catch {
      if (life === s) remote.textContent = 'Local only. Unable to verify this test key and destination.';
    } finally {
      s.reviewing = false;
      if (life === s) render();
    }
  }
  async function share() {
    const s = life;
    if (!s || !current(s) || !s.request || s.sharing || by('share').disabled) return;
    const video = s.video?.track || null, audio = sound.checked && s.audio?.track || null;
    if (s.request.camera && (!video || video.getSettings().facingMode !== s.request.camera) ||
        !video && !audio || audio && !s.request.microphone || !!s.audio !== !!audio ||
        [video,audio].some(t => t && (!t.enabled || t.muted || t.readyState !== 'live'))) return;
    s.sharing = true;
    s.limit = deadline(Math.min(60000,s.request.expiresAt - Date.now()));
    const onStatus = text => {
      if (life === s) remote.textContent = s.request.label + ' · ' + text;
    };
    onStatus('Connecting… Delivery unverified.');
    status.textContent = 'Test route to ' + s.request.label + '. Stop an input or stop all at any time.';
    render();
    try {
      const connection = await s.request.start({
        video,audio,signal:s.controller.signal,onStatus,
        onStop:() => { if (life === s) finish('HomeServer test ended.'); }
      });
      if (life !== s) { await connection?.stop(); return; }
      s.connection = connection;
      if (!current(s) || !connection) finish('HomeServer test ended.');
    } catch { if (life === s) finish('Could not start the private test.'); }
  }

  trigger.addEventListener('click',e => { if (e.isTrusted) open(); });
  by('close').addEventListener('click',() => { finish(); dialog.close(); });
  dialog.addEventListener('close',() => { if (!dialog.open) finish(); });
  dialog.addEventListener('cancel',() => finish());
  by('stop').addEventListener('click',() => finish());
  for (const kind of ['audio','video']) by(kind).addEventListener('click',e => {
    if (e.isTrusted) void toggle(kind);
  });
  by('review').addEventListener('click',e => { if (e.isTrusted) void review(); });
  by('share').addEventListener('click',e => { if (e.isTrusted) void share(); });
  sound.addEventListener('change',render);
  lens.addEventListener('change',() => { if (life?.video || life?.request) finish('Camera changed.'); });
  for (const event of ['pagehide','offline','vp3:camera-stop-all','vp3:phone-agent-access-changed']) {
    window.addEventListener(event,() => finish('Test interrupted.'));
  }
  document.addEventListener('visibilitychange',() => { if (document.hidden) finish('Test interrupted.'); });
  navigator.mediaDevices?.addEventListener?.('devicechange',() => finish('Device changed.'));
  window.addEventListener('vp3:phone-call-state',event => {
    const source = event.detail?.source || 'call';
    if (event.detail?.busy) { calls.add(source); finish(blocked); }
    else calls.delete(source);
  });
  return {bind(next,available) {
    const key = available && next?.status === 'approved' && next.role === 'owner' ?
      [next.id,next.generation,next.communication?.profile_id,next.communication?.revision].join('/') : '';
    if (identity !== key) {
      finish(lost);
      if (dialog.open) dialog.close();
      identity = key;
    }
    device = key ? next : null;
    trigger.hidden = !device;
  }};
};
