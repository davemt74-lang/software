(() => {
  'use strict';
  let active = null;
  const element = (tag, text) => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
  };

  function open({title, editable, signal, current, read, save, pickup}) {
    active?.();
    if (signal.aborted || !current()) return;
    const dialog = element('dialog');
    dialog.className = 'vp3-shot-match';
    const heading = element('h3', 'Match this shot · ' + title);
    dialog.setAttribute('aria-label', heading.textContent);
    const close = element('button', 'Close');
    close.type = 'button';
    const header = element('header');
    header.append(heading, close);
    const stage = element('div');
    stage.className = 'vp3-shot-stage';
    const live = element('video');
    live.muted = true;
    live.playsInline = true;
    live.setAttribute('aria-label', 'Live camera');
    stage.append(live);
    const status = element('p', 'Opening the approved take…');
    status.setAttribute('role', 'status');
    const controls = element('div');
    const camera = element('button', 'Start camera');
    camera.type = 'button';
    camera.disabled = true;
    dialog.append(header, stage, controls, camera, status);
    document.body.append(dialog);
    let reference, stream, pickupPanel, activeAsset, cameraRequest = 0;
    const lifetime = new AbortController();
    const valid = () => dialog.open && !signal.aborted && current();
    function stopCamera() {
      ++cameraRequest;
      stream?.getTracks().forEach(track => track.stop());
      stream = null;
      live.srcObject = null;
      pickupPanel?.cameraStopped();
      if (reference) reference.style.opacity = '1';
      camera.textContent = 'Start camera';
    }
    function dismiss() {
      lifetime.abort();
      stopCamera();
      if (reference) {
        reference.removeAttribute('src');
        if (reference.tagName === 'VIDEO') reference.load();
      }
      signal.removeEventListener('abort', dismiss);
      document.removeEventListener('visibilitychange', visibility);
      window.removeEventListener('pagehide', dismiss);
      if (dialog.open) dialog.close();
      dialog.remove();
      if (active === dismiss) active = null;
    }
    function visibility() { if (document.hidden) dismiss(); }
    active = dismiss;
    close.onclick = dismiss;
    dialog.onclose = () => { if (dialog.isConnected) dismiss(); };
    dialog.oncancel = event => { event.preventDefault(); dismiss(); };
    signal.addEventListener('abort', dismiss, {once:true});
    window.addEventListener('pagehide', dismiss);
    document.addEventListener('visibilitychange', visibility);
    const reopen = () => { dismiss(); open({title,editable,signal,current,read,save,pickup}); };
    if (pickup) {
      const history=element('button','Take history');
      history.type='button';
      history.onclick=()=>{
        if (pickupPanel?.busy()) { status.textContent='Save or discard the local pickup before opening take history.';return; }
        window.VP3TakeHistory.open({request:pickup,signal:lifetime.signal,editable,onClose:approved=>{
          if (!valid()) return;
          if (approved && approved!==activeAsset) reopen();
          else history.focus();
        }});
      };
      header.insertBefore(history,close);
    }
    dialog.showModal();

    function slider(label, max, value, step) {
      const host = element('label', label);
      const input = element('input');
      input.type = 'range';
      Object.assign(input, {min:'0', max:String(max), value:String(value), step:String(step)});
      host.append(input);
      controls.append(host);
      return input;
    }
    async function load() {
      const take = await read();
      if (!valid()) return;
      activeAsset = take.asset_id;
      const url = new URL(take.media_url, location.href);
      if (url.origin !== location.origin) throw Error('The approved take is unavailable.');
      const video = take.media_type === 'video';
      reference = element(video ? 'video' : 'img');
      reference.setAttribute('aria-label', 'Approved take reference');
      if (video) { reference.muted = true; reference.playsInline = true; reference.preload = 'auto'; }
      else reference.alt = 'Approved take for ' + title;
      const opacity = slider('Reference opacity', 100, 50, 1);
      opacity.oninput = () => { if (stream) reference.style.opacity = String(Number(opacity.value) / 100); };
      let ready = false;
      async function startCamera() {
        if (stream) { stopCamera(); status.textContent = 'Camera stopped.'; return; }
        const request = ++cameraRequest;
        camera.disabled = true;
        try {
          if (!navigator.mediaDevices?.getUserMedia) throw Error('Camera access requires a secure browser connection.');
          status.textContent = 'Allow camera access to line up the shot.';
          const opened = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}}, audio:false});
          if (!valid() || request !== cameraRequest) { opened.getTracks().forEach(track => track.stop()); return; }
          stream = opened;
          live.srcObject = stream;
          await live.play();
          if (!valid() || request !== cameraRequest) return;
          stream.getVideoTracks()[0].onended = () => { stopCamera(); status.textContent = 'Camera disconnected. Reconnect and start it again.'; };
          pickupPanel?.cameraReady();
          opacity.oninput();
          camera.textContent = 'Stop camera';
          status.textContent = 'Line up the camera with the approved frame.';
        } catch (error) {
          if (valid() && request === cameraRequest) {
            stopCamera();
            status.textContent = error.name === 'NotAllowedError' ? 'Camera access was declined. Allow it in browser settings and try again.' : 'Camera unavailable. Check the camera and try again.';
          }
        } finally { if (valid()) camera.disabled = false; }
      }
      camera.onclick = startCamera;
      function onReady() {
        if (ready || !valid()) return;
        ready = true;
        const duration = Number.isFinite(reference.duration) && reference.duration > 0
          ? Math.floor(reference.duration * 1000) : take.duration_ms;
        if (video && duration > 0) {
          const end = Math.max(0, Math.min(duration, take.duration_ms || duration) - 1);
          let saved = take.frame_ms;
          const seek = slider('Reference frame', end, Math.min(saved, end), 1);
          const time = element('output');
          const update = () => {
            reference.currentTime = Number(seek.value) / 1000;
            time.textContent = reference.currentTime.toFixed(2) + ' s';
          };
          seek.oninput = update;
          controls.append(time);
          update();
          if (editable) {
            const remember = element('button', 'Save reference frame');
            remember.type = 'button';
            remember.onclick = async () => {
              const frame = Number(seek.value);
              remember.disabled = true;
              try {
                const result = await save({asset_id:take.asset_id, expected_ms:saved, frame_ms:frame});
                saved = result.frame_ms;
                if (valid()) status.textContent = 'Reference frame saved to this shot.';
              } catch (error) { if (valid()) status.textContent = error.message; }
              finally { remember.disabled = false; }
            };
            controls.append(remember);
          }
        } else if (video && take.frame_ms) reference.currentTime = take.frame_ms / 1000;
        if (editable && take.pickups_enabled && pickup) {
          pickupPanel=window.VP3ProductionPickup.mount({dialog,take,title,signal:lifetime.signal,
            camera:()=>stream?.getVideoTracks()[0],pickup,
            reopen});
        }
        camera.disabled = false;
        void startCamera();
      }
      reference.addEventListener(video ? 'loadeddata' : 'load', onReady, {once:true});
      reference.onerror = () => {
        if (!valid()) return;
        stopCamera(); camera.disabled = true;
        status.textContent = 'This browser could not open the approved take.';
      };
      stage.append(reference);
      reference.src = url.href;
    }
    load().catch(error => { if (valid()) status.textContent = error.message; });
  }
  window.VP3ShotMatch = Object.freeze({open});
})();
