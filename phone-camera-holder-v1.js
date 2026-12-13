'use strict';

// Camera authority belongs to this phone and one request. GPS has its own controls.
window.VP3PhoneCameraHolder = function (request, inScope = () => true, chatVideo = null) {
  const element = name => document.getElementById('phone-camera' + name);
  const card = element(''), status = element('-status'), video = element('-preview');
  const start = element('-start'), stop = element('-stop'), decline = element('-decline');
  // Signed-in Agent Chat uses the existing inline request controls. The paired page also hosts the Camera app.
  const app = card?.tagName === 'DIALOG' ? card : null;
  const recording = app && window.VP3PhoneRecording?.(request);
  const local = element('-local'), lens = element('-lens'), back = element('-close'), mode = element('-mode');
  let captureFailed = false;
  let expanded = false, preview = null, opening = null, preparing = null, facing = 'environment';
  let deviceId = null, owner = '', current = null, run = null, notice = '';
  let revision = 0, polling = false, pendingStop = null, stopping = false;
  const viewerSurfaces = ['map','chat'];
  const stopKey = 'vp3-phone-camera-stop:' + location.pathname;
  try { pendingStop = JSON.parse(sessionStorage.getItem(stopKey)); } catch {}
  const ready = () => deviceId && !document.hidden && navigator.onLine !== false && inScope();
  const supported = () => window.isSecureContext && navigator.mediaDevices?.getUserMedia && window.RTCPeerConnection && window.VP3PhoneCameraICE?.gather;
  const valid = camera => camera && inScope(camera) && camera.device_id === deviceId && typeof camera.session_id === 'string'
    && Number.isFinite(camera.expires_at) && camera.expires_at * 1000 > Date.now()
    && ['requested','sharing','answered'].includes(camera.state);
  const stillCurrent = r => run === r && ready() && valid(current) && current.session_id === r.id;

  function render() {
    const visible = !!deviceId && inScope() && (expanded || current || notice);
    card.hidden = !visible;
    if (app) {
      if (visible && !app.open) {
        if (expanded) app.showModal();
        else app.open = true; // Reveal the inline invitation without taking focus from the chat draft.
      } else if (!visible && app.open) app.close();
    }
    let message = notice;
    if (current && !message) {
      if (run) message = run.message;
      else if (current.state === 'requested') message = (owner || 'The account owner')
        + ' requested this phone’s camera for their private editor, Agent Chat, and tracking map.';
      else message = 'This phone is sharing with the owner’s private editor, Agent Chat, and tracking map. You can stop sharing here.';
      if (!run && current.state === 'requested' && !supported()) message = 'Camera sharing needs a secure browser with camera and WebRTC access.';
    }
    if (app && expanded && !message) message = preview ? 'Preview is visible only on this phone.' :
      'Preview the camera here or share video with the owner’s private editor, Agent Chat, and tracking map.';
    if (app && expanded && opening) message = 'Waiting for camera permission…';
    if (app && expanded && preparing) message = 'Connecting to the private editor…';
    if (app && expanded && !supported()) message = 'Open Camera in a secure browser with camera and WebRTC access.';
    if (app) {
      element('-title').textContent = current?.state === 'requested' && !run ? 'Camera request' : 'Camera';
      back.hidden = !expanded && (!!current || !notice);
      back.setAttribute('aria-label',expanded ? 'Close camera' : 'Dismiss camera message');
      lens.hidden = !expanded || !!run || !!opening || !!preparing || (!!current && current.state !== 'requested');
      lens.textContent = facing === 'environment' ? 'Rear camera' : 'Front camera';
      lens.setAttribute('aria-label',lens.textContent + '. Switch camera');
      lens.disabled = !ready() || !supported();
      local.hidden = !expanded || !!preview || !!run || !!preparing || (!!current && current.state !== 'requested');
      local.disabled = !ready() || !supported() || !!opening;
      mode.hidden = !expanded || video.hidden;
      mode.dataset.sharing = String(!!run?.granted);
      mode.textContent = run?.granted ? 'Shared privately' : 'Local preview';
    }
    chatVideo?.sync(current,run?.granted ? run.stream : null);
    recording?.sync(current,run?.granted ? run.stream : null);
    if (status.textContent !== message) status.textContent = message;
    start.hidden = (!current && !expanded) || (!!current && current.state !== 'requested') || !!run;
    start.disabled = !ready() || !supported() || !!preparing || !!opening || !!pendingStop;
    decline.hidden = !current || current.state !== 'requested' || !!run;
    stop.hidden = !run && (!current || current.state === 'requested');
  }

  function saveStop(item) {
    pendingStop = item;
    try {
      if (item) sessionStorage.setItem(stopKey,JSON.stringify(item));
      else sessionStorage.removeItem(stopKey);
    } catch {}
  }
  async function flushStop(keepalive = false) {
    const item = pendingStop;
    if (!item || stopping || navigator.onLine === false) return;
    stopping = true;
    try {
      await request('camera_stop',{session_id:item.sessionId,...(item.requestedOnly ? {requested_only:true} : {})},keepalive);
      if (pendingStop === item) saveStop(null);
    } catch (e) {
      if ([401,403,404,409,410].includes(e.status) && pendingStop === item) saveStop(null);
    } finally { stopping = false; }
  }
  function stopPreview() {
    opening = null;
    preparing = null;
    if (preview) preview.getTracks().forEach(track => track.stop());
    preview = null;
    if (!run) { video.srcObject = null; video.hidden = true; }
  }
  function showStream(stream) {
    video.srcObject = stream;
    video.hidden = false;
    void video.play().catch(() => {});
  }
  function open() {
    if (!app || !ready()) return;
    if (!expanded) {
      expanded = true;
      if (app.open) app.close();
      render();
      back.focus();
    }
  }
  function leave() {
    if (!app || !expanded) return;
    if (run) end('Camera sharing stopped.');
    stopPreview();
    expanded = false;
    notice = '';
    if (app.open) app.close();
    render();
    const returnTarget = ['phone-app-camera','phone-apps-toggle','phone-tab-connection']
      .map(id => document.getElementById(id)).find(button => button?.getClientRects().length);
    returnTarget?.focus();
  }
  async function localPreview() {
    if (!expanded || !ready() || run || opening || preparing || (!!current && current.state !== 'requested') || !supported()) return null;
    stopPreview();
    const attempt = {};
    opening = attempt;
    notice = '';
    render();
    try {
      const stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:facing}},audio:false});
      if (opening !== attempt || !ready() || !expanded) { stream.getTracks().forEach(t => t.stop()); return null; }
      const [track] = stream.getVideoTracks();
      if (!track || track.readyState !== 'live') { stream.getTracks().forEach(t => t.stop()); throw Error(); }
      preview = stream;captureFailed=false;
      track.addEventListener('ended',() => {
        if (preview === stream) { stopPreview(); notice = 'Camera disconnected. Tap Preview to try again.'; render(); }
      },{once:true});
      showStream(stream);
      return stream;
    } catch (error) {
      if (opening === attempt) captureFailed = true;
      if (opening === attempt) notice = error.name === 'NotAllowedError' ?
        'Camera permission was declined. Sharing is off.' : 'Camera unavailable. Tap Preview to try again.';
      return null;
    } finally { if (opening === attempt) opening = null; render(); }
  }
  function closeMedia() {
    chatVideo?.sync(null,null);
    try { recording?.end(); } catch { /* A recorder error must never leave the camera on. */ }
    stopPreview();
    const old = run;
    run = null;
    if (old) {
      clearTimeout(old.connectTimer);
      if (old.frameRequest != null) video.cancelVideoFrameCallback?.(old.frameRequest);
      for (const surface of viewerSurfaces) closeViewerPeer(old,surface);
      old.abort.abort();
      old.pc?.close();
      for (const track of old.stream?.getTracks() || []) track.stop();
    }
    video.pause();
    video.srcObject = null;
    video.hidden = true;
  }
  function end(text, notify = true, keepalive = false) {
    const id = current?.session_id || run?.id;
    const requestedOnly = current?.state === 'requested' && !run?.granted;
    revision++;
    closeMedia();
    current = null;
    notice = text;
    if (notify && id && deviceId) {
      saveStop({deviceId,sessionId:id,requestedOnly});
      void flushStop(keepalive);
    }
    render();
  }

  async function applyAnswer(r, camera) {
    if (!stillCurrent(r) || !r.offered || r.editorFailed || r.answering || r.pc.remoteDescription || !camera.answer_sdp) return;
    r.answering = true;
    try { await r.pc.setRemoteDescription({type:'answer',sdp:camera.answer_sdp}); }
    catch {
      if (run !== r) return;
      if (!hasOtherConsumer(r)) end('The editor could not connect. Camera sharing stopped.');
      else {
        r.editorFailed = true;
        r.pc.close();
        checkViewerTimeout(r);
      }
    }
    finally { r.answering = false; }
  }
  // Report motion from the approved camera track even before either owner preview is open.
  function sourceLive(r) {
    const track = r.stream?.getVideoTracks()[0];
    if (!track || track.readyState !== 'live' || track.muted || track.enabled === false ||
        video.srcObject !== r.stream || video.paused || video.readyState < 2 || !video.videoWidth) return false;
    function noteFrame(count) {
      if (Number.isFinite(count) && count > (r.frameCount || 0)) {
        r.frameCount = count;
        r.lastFrame = Date.now();
      }
    }
    if (typeof video.requestVideoFrameCallback === 'function') {
      if (r.frameRequest == null) r.frameRequest = video.requestVideoFrameCallback((time,metadata) => {
        r.frameRequest = null;
        if (stillCurrent(r)) noteFrame(metadata.presentedFrames);
      });
    } else {
      noteFrame(video.getVideoPlaybackQuality?.().totalVideoFrames ?? video.webkitDecodedFrameCount);
    }
    return r.frameCount >= 2 && Date.now() - r.lastFrame < 5000;
  }
  function connected(pc) {
    return ['connected','completed'].includes(pc?.connectionState || pc?.iceConnectionState);
  }
  function hasOtherConsumer(r) {
    return (recording?.isActive?.() || chatVideo?.isActive()) === true || viewerSurfaces.some(surface => r.viewers[surface] && !r.viewers[surface].failed);
  }
  function hasConnectedViewer(r) {
    return connected(r.pc) || viewerSurfaces.some(surface => connected(r.viewers[surface]?.pc));
  }
  function checkViewerTimeout(r) {
    if (!stillCurrent(r) || !r.offered) return;
    const viewing = hasConnectedViewer(r);
    if (viewing || recording?.isActive?.() || chatVideo?.isActive()) {
      r.message = viewing ? 'Sharing camera video with the owner’s private preview.' : 'Camera sharing is active.';
      clearTimeout(r.connectTimer);
      r.connectTimer = null;
    } else if (!r.connectTimer) {
      r.message = 'Camera ready. Waiting for the owner to open a private preview.';
      r.connectTimer = setTimeout(() => {
        r.connectTimer = null;
        if (run === r && !hasConnectedViewer(r) && !recording?.isActive?.() && !chatVideo?.isActive()) end('No private preview connected. Camera sharing stopped.');
      },60000);
    }
  }
  function closeViewerPeer(r,surface) {
    const peer = r.viewers[surface];
    delete r.viewers[surface];
    if (!peer) return;
    peer.abort.abort();
    peer.pc?.close();
  }
  function syncViewer(r,surface,viewer,iceServers) {
    const id = /^[0-9a-f]{32}$/.test(viewer?.viewer_id || '') ? viewer.viewer_id : null;
    if (id !== (r.viewers[surface]?.id || null)) {
      closeViewerPeer(r,surface);
      if (id) {
        const peer = {id,abort:new AbortController()};
        r.viewers[surface] = peer;
        void offerViewer(r,surface,peer,iceServers);
      }
    }
    const peer = r.viewers[surface];
    if (peer?.offered && !peer.failed && !peer.answering && !peer.pc.remoteDescription && viewer?.answer_sdp) {
      peer.answering = true;
      peer.pc.setRemoteDescription({type:'answer',sdp:viewer.answer_sdp}).catch(() => {
        peer.failed = true;
        peer.pc.close();
      }).finally(() => { peer.answering = false; });
    }
  }
  async function describe(peer,offer,signal) {
    const ice=window.VP3PhoneCameraICE;
    if(ice.describe)return ice.describe(peer,signal,offer);
    await peer.setLocalDescription(offer);
    return ice.gather(peer,signal);
  }
  async function offerViewer(r,surface,viewer,iceServers) {
    const active = () => stillCurrent(r) && r.viewers[surface] === viewer;
    try {
      const pc = new RTCPeerConnection({iceServers:iceServers || []});
      viewer.pc = pc;
      pc.addTransceiver(r.stream.getVideoTracks()[0],{direction:'sendonly',streams:[r.stream]});
      function changed() {
        if (!active()) return;
        if (pc.connectionState === 'failed') viewer.failed = true;
        checkViewerTimeout(r);
        render();
      }
      pc.addEventListener('connectionstatechange',changed);
      pc.addEventListener('iceconnectionstatechange',changed);
      const offer = await pc.createOffer();
      if (!active()) return;
      const sdp = await describe(pc,offer,viewer.abort.signal);
      if (!active()) return;
      await request('camera_'+surface+'_offer',{session_id:r.id,viewer_id:viewer.id,sdp});
      if (active()) viewer.offered = true;
    } catch {
      // Each preview owns its negotiation. The accepted camera track belongs to the holder.
      viewer.failed = true;
      viewer.pc?.close();
    }
  }
  function failureMessage(error) {
    if(error?.name==='NotAllowedError')return 'Camera permission was declined. Sharing is off.';
    if(error?.name==='NotReadableError')return 'The camera is busy. Close any other camera app and try again. Sharing is off.';
    if(error?.code==='camera_route_unavailable')return 'No video connection was available. Try Wi-Fi or ask the owner to check the VP3 camera relay. Sharing is off.';
    if(error?.code==='upgrade_required')return 'Camera sharing needs Database Upgrade. Sharing is off.';
    if(error?.code==='main_feed_required')return 'Ask the owner to create a private Chat using + in VP3. Sharing is off.';
    if([401,403,419].includes(error?.status))return 'VP3 could not authorize camera sharing. Check this phone in Phone Tracking. Sharing is off.';
    if([404,410].includes(error?.status))return 'The camera request expired. Start sharing again.';
    if(error?.status===503||error?.name==='AbortError')return 'VP3 could not confirm the video connection. Try again. Sharing is off.';
    if(error?.status===422)return 'VP3 could not use this video connection. Try starting the camera again. Sharing is off.';
    return 'The private video connection failed. Try again. Sharing is off.';
  }
  async function startCamera() {
    if (!ready() || !supported() || run || opening || preparing || pendingStop) return;
    if (app && (expanded || valid(current))) open();
    if (!current && expanded) {
      // Capture only after a holder tap, and disclose the destination before transmitting video.
      const stream = preview || await localPreview();
      if (!stream || stream !== preview || !ready() || !expanded || preparing) return;
      const attempt = {};
      preparing = attempt;
      revision++;
      notice = '';
      render();
      try {
        const {camera} = await request('camera_prepare',{device_id:deviceId});
        if (preparing !== attempt || !ready() || !expanded || preview !== stream) return;
        if (!valid(camera) || camera.state !== 'requested') throw Error();
        current = camera;
      } catch (error) {
        if (preparing === attempt) notice = error.status === 409 ?
          'Another camera request is open. Finish it before sharing.' : failureMessage(error)+' Your preview stays on this phone.';
        return;
      } finally { if (preparing === attempt) preparing = null; render(); }
    }
    if (!valid(current) || current.state !== 'requested') return;
    revision++;
    const r = {id:current.session_id,viewers:{},abort:new AbortController(),message:'Waiting for camera permission…'};
    run = r;
    notice = '';
    render();
    try {
      const stream = preview || await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:facing}},audio:false});
      if (preview === stream) preview = null;
      if (!stillCurrent(r)) { stream.getTracks().forEach(t => t.stop()); return; }
      r.stream = stream;
      const [track] = stream.getVideoTracks();
      if (!track || track.readyState !== 'live' || stream.getTracks().length !== 1) throw new Error('No usable camera');
      track.addEventListener('ended',() => { if (run === r) end('The camera disconnected. Sharing stopped.'); },{once:true});
      let grant;
      try { grant = await request('camera_start',{session_id:r.id}); }
      catch (error) {
        if (run === r && error.status === 409) {
          end('Another page already answered this camera request.',false);
          void poll();
          return;
        }
        throw error;
      }
      if (!stillCurrent(r)) {
        // This page stopped during authorization. Release its successful grant even if the earlier decline raced it.
        if (grant.camera?.session_id === r.id && grant.camera?.state === 'sharing') {
          void request('camera_stop',{session_id:r.id},true).catch(() => {});
        }
        return;
      }
      if (!valid(grant.camera) || grant.camera.session_id !== r.id || grant.camera.state !== 'sharing') throw new Error('Request expired');
      revision++;
      current = grant.camera;
      r.granted = true;
      const pc = new RTCPeerConnection({iceServers:grant.ice_servers || []});
      r.pc = pc;
      pc.addTransceiver(track,{direction:'sendonly',streams:[stream]});
      function connectionChanged() {
        if (run !== r) return;
        const state = pc.connectionState || pc.iceConnectionState;
        if (['failed','closed','disconnected'].includes(state)) {
          if (!hasOtherConsumer(r)) end('The editor disconnected. Camera sharing stopped.');
          else checkViewerTimeout(r);
        }
        else if (state === 'connected' || state === 'completed') {
          checkViewerTimeout(r);
          render();
        }
      }
      pc.addEventListener('connectionstatechange',connectionChanged);
      pc.addEventListener('iceconnectionstatechange',connectionChanged);
      showStream(stream);
      r.message = 'Camera ready. Waiting for the owner to open a private preview.';
      render();
      const offer = await pc.createOffer();
      if (!stillCurrent(r)) return;
      const sdp = await describe(pc,offer,r.abort.signal);
      if (!stillCurrent(r)) return;
      const response = await request('camera_offer',{session_id:r.id,sdp});
      if (!stillCurrent(r)) return;
      if (!valid(response.camera) || response.camera.session_id !== r.id) throw new Error('Request ended');
      r.offered = true;captureFailed=false;
      checkViewerTimeout(r);
      await applyAnswer(r,response.camera);
      void poll();
    } catch (error) {
      if (r === run) { captureFailed=true;end(failureMessage(error)); }
    }
  }

  async function poll() {
    if (run && !valid(current)) end('The camera request expired. Sharing stopped.');
    if (!ready() || polling || preparing) return;
    const stamp = revision;
    polling = true;
    try {
      if (pendingStop?.deviceId === deviceId) await flushStop();
      const heartbeat = run?.granted ? {session_id:run.id,heartbeat:true,map_source_live:sourceLive(run)} : {};
      const {camera,ice_servers} = await request('camera_status',heartbeat);
      if (stamp !== revision || !ready()) return;
      const next = valid(camera) && camera.session_id !== pendingStop?.sessionId ? camera : null;
      if (run && next?.session_id !== run.id) end('This camera session has ended.',false);
      if (next && next.session_id !== current?.session_id) notice = '';
      current = next;
      if (run?.granted && next) {
        for (const surface of viewerSurfaces) syncViewer(run,surface,next[surface+'_viewer'],ice_servers);
        checkViewerTimeout(run);
        await applyAnswer(run,next);
      }
    } catch (error) {
      if (stamp !== revision) return;
      if (run) end('Connection to VP3 was lost. Camera sharing stopped.');
      else {
        current = null;
        if([401,403,404,419].includes(error?.status))stopPreview();
      }
    } finally { polling = false; render(); }
  }
  function suspend() {
    if (run) end('Camera sharing stopped when this page became inactive.',true,true);
    else if (opening || preview || preparing) { stopPreview(); notice = 'Camera paused. Tap Preview to resume.'; render(); }
  }
  document.addEventListener('visibilitychange',() => { if (document.hidden) suspend(); else void poll(); });
  window.addEventListener('pagehide',suspend);
  window.addEventListener('offline',() => { if (run) end('Camera sharing stopped while this phone is offline.'); else suspend(); });
  window.addEventListener('online',() => void poll());
  if (app) {
    back.addEventListener('click',() => {
      if (expanded) leave();
      else if (!current) { notice = ''; render(); }
    });
    app.addEventListener('cancel',event => { event.preventDefault(); leave(); });
    local.addEventListener('click',localPreview);
    lens.addEventListener('click',() => {
      if (!ready() || run || opening || preparing) return;
      facing = facing === 'environment' ? 'user' : 'environment';
      if (preview) void localPreview();
      else render();
    });
  }
  start.addEventListener('click',startCamera);
  stop.addEventListener('click',() => { if (run || valid(current)) end('Camera sharing stopped.'); });
  decline.addEventListener('click',() => {
    if (!valid(current) || current.state !== 'requested' || run) return;
    if (!expanded || !preview && !opening) { end('Camera request declined.'); return; }
    // Declining the editor's request leaves a holder's independent local preview alone.
    revision++;
    saveStop({deviceId,sessionId:current.session_id,requestedOnly:true});
    current = null;
    notice = 'Camera request declined. Your preview stays on this phone.';
    render();
    void flushStop();
  });
  window.addEventListener('vp3:phone-recording-draft-restored',()=>{if(app){open();void poll();}});
  setInterval(poll,2000);
  function health() {
    if(!supported())return 'unsupported';
    if(run?.offered)return 'sharing';
    if(opening||preparing||run)return 'starting';
    if(preview)return 'preview';
    if(current?.state==='requested')return 'requested';
    return captureFailed?'error':'idle';
  }
  return {open,close:leave,health,prepareCapture() {
    if (recording?.isActive?.() || chatVideo?.isActive()) { notice='Stop the current recording before capturing new media.';render();return false; }
    if (run) end('Live sharing stopped for local capture.');
    else stopPreview();
    return true;
  },draftDevice(next,enabled){recording?.bindDevice?.(next,enabled);},bind(id,name) {
    owner = name;
    if (id === deviceId) return;
    expanded = false;
    if (app?.open) app.close();
    end('',!!run,true);
    deviceId = id;captureFailed=false;
    if (id && pendingStop && pendingStop.deviceId !== id) saveStop(null);
    render();
    if (id) void poll();
  }};
};
