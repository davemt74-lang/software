'use strict';

// Camera authority belongs to this phone and one request. GPS has its own controls.
window.VP3PhoneCameraHolder = function (request, inScope = () => true, chatVideo = null, meals = null) {
  const element = name => document.getElementById('phone-camera' + name);
  const card = element(''), status = element('-status'), video = element('-preview');
  const start = element('-start'), stop = element('-stop'), decline = element('-decline');
  // Signed-in Agent Chat uses the existing inline request controls. The paired page also hosts the Camera app.
  const app = card?.tagName === 'DIALOG' ? card : null;
  const recording = app && window.VP3PhoneRecording?.(request);
  const local = element('-local'), lens = element('-lens'), back = element('-close'), mode = element('-mode');
  // Only the paired camera app has a holder-controlled microphone choice.
  const mic = app && chatVideo && document.getElementById('clip-mic');
  const audioStatus = mic && element('-audio-status');
  let captureFailed = false, cameraChecked = false;
  let expanded = false, preview = null, opening = null, preparing = null, facing = 'environment';
  let deviceId = null, owner = '', current = null, run = null, notice = '';
  let revision = 0, polling = false, pendingStop = null, stopping = false;
  const viewerSurfaces = ['map','chat'];
  const stopKey = 'vp3-phone-camera-stop:' + location.pathname;
  try { pendingStop = JSON.parse(sessionStorage.getItem(stopKey)); } catch {}
  const ready = () => deviceId && !document.hidden && navigator.onLine !== false && inScope();
  const localSupported = () => window.isSecureContext && !!navigator.mediaDevices?.getUserMedia;
  const supported = () => localSupported() && window.RTCPeerConnection && window.VP3PhoneCameraICE?.gather;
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
    if (app && expanded && !localSupported()) message = 'Open Camera in a secure browser with camera access.';
    else if (app && expanded && !supported() && !preview && !opening && !notice) message = 'Local preview is available. Sharing requires WebRTC.';
    if (app) {
      element('-title').textContent = current?.state === 'requested' && !run ? 'Camera request' : 'Camera';
      back.hidden = !expanded && (!!current || !notice);
      back.setAttribute('aria-label',expanded ? 'Close camera' : 'Dismiss camera message');
      lens.hidden = !expanded || !!run || !!opening || !!preparing || (!!current && current.state !== 'requested');
      lens.textContent = facing === 'environment' ? 'Rear camera' : 'Front camera';
      lens.setAttribute('aria-label',lens.textContent + '. Switch camera');
      lens.disabled = !ready() || !localSupported();
      local.hidden = !expanded || !!preview || !!run || !!preparing || (!!current && current.state !== 'requested');
      local.disabled = !ready() || !localSupported() || !!opening;
      mode.hidden = !expanded || video.hidden;
      mode.dataset.sharing = String(!!run?.granted);
      video.dataset.previewOnly = String(!!preview || !!run && !run.granted);
      video.dataset.frontMirror = String(!!preview && facing === 'user');
      mode.textContent = run?.granted ? (run.mic ? 'Shared privately · Mic on' : 'Shared privately') : 'Local preview';
      if (audioStatus) {
        const message = run?.askingMic ? 'Waiting for microphone permission…' : (run?.micError || '');
        if (audioStatus.textContent !== message) audioStatus.textContent = message;
      }
    }
    chatVideo?.sync(current,run?.granted ? run.stream : null,run?.granted ? run.mic : null,!!run?.askingMic);
    recording?.sync(current,run?.granted ? run.stream : null);
    recording?.connectionLost?.(!!run?.interrupted);
    meals?.camera(expanded, cameraChecked && !!deviceId && !current && !run && !opening && !preparing && !pendingStop
      && !recording?.isActive?.() && !chatVideo?.isActive?.() && document.getElementById('phone-recording')?.hidden, cameraChecked);
    if (status.textContent !== message) status.textContent = message;
    start.hidden = (!current && !expanded) || (!!current && current.state !== 'requested') || !!run;
    start.disabled = !ready() || !supported() || !!preparing || !!opening || !!pendingStop;
    decline.hidden = !current || current.state !== 'requested' || !!run;
    const localOnly=app && !run && !!(opening || preview || preparing);
    stop.hidden = !localOnly && !run && (!current || current.state === 'requested');
    if (app) stop.textContent=localOnly?'Stop preview':'Stop Sharing';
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
    if (preview) {
      if (mic) mic.checked=false;
      preview.getTracks().forEach(track => track.stop());
    }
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
    if (mic) mic.checked=false;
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
    if (!expanded || !ready() || run || opening || preparing || (!!current && current.state !== 'requested') || !localSupported()) return null;
    stopPreview();
    const attempt = {};
    opening = attempt;
    notice = '';
    render();
    try {
      const stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:facing}},audio:false});
      if (opening !== attempt || !ready() || !expanded) { stream.getTracks().forEach(t => t.stop()); return null; }
      const [track] = stream.getVideoTracks();
      if (!track || track.readyState !== 'live' || track.getSettings?.().displaySurface || stream.getTracks().length!==1) { stream.getTracks().forEach(t => t.stop()); throw Error(); }
      const actual=track.getSettings?.().facingMode;
      if (actual==='user'||actual==='environment') facing=actual;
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
  // The local preview and Agent Eyes still use the original video-only
  // stream. One microphone feeds the private peers and the local recorder.
  function releaseMic(r) {
    r.askingMic = null;
    if (!r.mic) return;
    r.mic.enabled = false;
    r.mic.stop();
    r.mic = null;
    for (const peer of Object.values(r.peers)) {
      if (peer.audioSender) void peer.audioSender.replaceTrack(null).catch(()=>{});
    }
  }
  async function applyMic(r) {
    if (!mic || run!==r) return;
    r.micError = '';
    if (!mic.checked) { releaseMic(r); render(); return; }
    if (!stillCurrent(r) || r.mic || r.askingMic) return;
    const pending = r.askingMic = {};
    render();
    let stream;
    try {
      stream = await navigator.mediaDevices.getUserMedia({audio:true,video:false});
      if (!stillCurrent(r) || pending!==r.askingMic || !mic.checked) {
        stream.getTracks().forEach(t=>t.stop());
        return;
      }
      const [track] = stream.getAudioTracks();
      if (stream.getTracks().length!==1 || track?.readyState!=='live') throw Error('No usable microphone');
      r.mic = track;
      track.addEventListener('ended',()=>{
        if (run!==r || r.mic!==track) return;
        mic.checked=false;
        releaseMic(r);
        r.micError='Microphone disconnected. Video only.';
        render();
      },{once:true});
      // Re-enable an already negotiated microphone without reconnecting video.
      for (const peer of Object.values(r.peers)) {
        if (!peer.audioSender || peer.failed) continue;
        void peer.audioSender.replaceTrack(track).catch(()=>{
          if (run===r && r.mic===track && r.peers[peer.surface]===peer) {
            peer.audioSender=null;
            void poll();
          }
        });
      }
    } catch (error) {
      stream?.getTracks().forEach(t=>t.stop());
      if (run!==r || r.askingMic!==pending) return;
      mic.checked=false;
      r.mic=null;
      r.micError=error.name==='NotAllowedError'?'Microphone permission denied. Video only.':'Microphone unavailable. Video only.';
    } finally {
      if (run===r && r.askingMic===pending) {
        r.askingMic=null;
        render();
        if (r.granted) void poll();
      }
    }
  }
  if (mic) mic.addEventListener('change',()=>{
    if (run?.stream || (run && !mic.checked)) void applyMic(run);
  });

  function closeMedia() {
    chatVideo?.sync(null,null);
    try { recording?.end(); } catch { /* A recorder error must never leave the camera on. */ }
    stopPreview();
    const old = run;
    run = null;
    if (old) {
      releaseMic(old);
      if (mic) mic.checked=false;
      clearTimeout(old.connectTimer);
      clearTimeout(old.deadline);
      if (old.frameRequest != null) video.cancelVideoFrameCallback?.(old.frameRequest);
      for (const surface of Object.keys(old.peers)) closePeer(old,surface);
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
      if (r.frameRequest == null) r.frameRequest = video.requestVideoFrameCallback(function observe(time,metadata) {
        r.frameRequest = null;
        if (run!==r || document.hidden || !valid(current)) return;
        noteFrame(metadata.presentedFrames);
        r.frameRequest=video.requestVideoFrameCallback(observe);
      });
    } else {
      noteFrame(video.getVideoPlaybackQuality?.().totalVideoFrames ?? video.webkitDecodedFrameCount);
    }
    return r.frameCount >= 2 && Date.now() - r.lastFrame < 5000;
  }
  function connected(pc) {
    if (!pc || ['failed','disconnected','closed'].includes(pc.iceConnectionState)) return false;
    return ['connected','completed'].includes(pc.connectionState||pc.iceConnectionState);
  }
  const peers = r => Object.values(r.peers);
  const activePeer = (r,peer) => stillCurrent(r) && !r.interrupted && r.peers[peer.surface]===peer;
  const viewing = r => peers(r).some(peer=>connected(peer.pc) && !peer.paused);
  const recordingActive = () => recording?.isActive?.() || chatVideo?.isActive?.();
  const recovering = r => r.interrupted || peers(r).some(peer=>peer.replacing || peer.disconnected || peer.paused);

  function checkViewerTimeout(r) {
    if (run!==r || !r.offered) return;
    const live=viewing(r);
    if (live || recordingActive()) {
      clearTimeout(r.connectTimer);
      r.connectTimer=null;
    } else if (!r.connectTimer) {
      r.connectTimer=setTimeout(()=>{
        r.connectTimer=null;
        if (run===r && !viewing(r) && !recordingActive()) end('No private preview connected. Camera sharing stopped.');
      },60000);
    }
    const quality=peers(r).filter(peer=>connected(peer.pc)).map(peer=>peer.quality?.result).filter(Boolean);
    const worst=quality.find(item=>item.weak||item.adjusting)||quality[0];
    if (r.interrupted) r.message='Connection interrupted. Checking camera access…';
    else if (r.frozen) r.message='Camera paused. Check the local preview. If it stays frozen, stop and start sharing again.';
    else if (recovering(r)) r.message='Reconnecting private video…';
    else if (peers(r).some(peer=>peer.failed)) r.message='A preview could not reconnect. Check the network and reopen the preview.';
    else if (live) r.message='Sharing privately'+(worst?.label?' · '+worst.label:' · Connected');
    else if (recordingActive()) r.message='Camera sharing is active.';
    else r.message='Camera ready. Waiting for the owner to open a private preview.';
  }
  function closePeer(r,surface) {
    const peer=r.peers[surface];
    delete r.peers[surface];
    if (!peer) return;
    peer.abort.abort();
    peer.pc?.close();
  }
  async function describe(peer,offer,signal) {
    const ice=window.VP3PhoneCameraICE;
    if (ice.describe) return ice.describe(peer,signal,offer);
    await peer.setLocalDescription(offer);
    return ice.gather(peer,signal);
  }
  function temporary(error) {
    if (error?.code==='upgrade_required') return false;
    return ['timeout','network'].includes(error?.code) || error?.name==='AbortError' || error instanceof TypeError
      || [408,425,429,500,502,503,504].includes(error?.status);
  }
  function failedPeer(r,peer,error) {
    if (r.peers[peer.surface]!==peer || run!==r) return;
    peer.failed=true;
    peer.paused=peer.disconnected=peer.replacing=false;
    peer.abort.abort();
    peer.pc?.close();
    if (peer.surface==='editor' && !recordingActive() && !peers(r).some(p=>p!==peer && !p.failed)) {
      captureFailed=true;
      end(failureMessage(error));
    } else {
      checkViewerTimeout(r);
      render();
    }
  }
  async function openPeer(r,surface,id,servers,replace=null) {
    const old=r.peers[surface];
    const history=(old?.history||[]).filter(time=>Date.now()-time<60000);
    if (replace) {
      if (history.length>=3) { failedPeer(r,old,Error('Recovery limit'));return; }
      history.push(Date.now());
    }
    closePeer(r,surface);
    const peer={surface,id,history,abort:new AbortController(),replacing:!!replace,replacedId:replace,started:Date.now(),opening:true};
    r.peers[surface]=peer;
    const active=()=>activePeer(r,peer) && !peer.abort.signal.aborted;
    try {
      const pc=peer.pc=new RTCPeerConnection({iceServers:servers||[]});
      const tx=pc.addTransceiver(r.stream.getVideoTracks()[0],{direction:'sendonly',streams:[r.stream]});
      if (tx?.sender) peer.quality=window.VP3PhoneCameraICE.monitor?.(pc,tx.sender);
      if (r.mic?.readyState==='live') {
        peer.audioSender=pc.addTransceiver(r.mic,{direction:'sendonly',streams:[r.stream]}).sender;
        peer.audioOffered=true;
      }
      function changed() {
        if (!active()) return;
        if (connected(pc)) {
          peer.disconnected=0;
          peer.replacing=false;
          peer.established=true;
        } else if ([pc.connectionState,pc.iceConnectionState].some(s=>['failed','closed','disconnected'].includes(s))) {
          peer.disconnected ||= Date.now();
        }
        checkViewerTimeout(r);
        render();
      }
      pc.addEventListener('connectionstatechange',changed);
      pc.addEventListener('iceconnectionstatechange',changed);
      const offer=await pc.createOffer();
      if (!active()) return;
      const sdp=await describe(pc,offer,peer.abort.signal);
      if (!active()) return;
      const action=surface==='editor'?'camera_offer':'camera_'+surface+'_offer';
      const fields={session_id:r.id,sdp,...(peer.audioOffered?{audio_enabled:true}:{}),...(id?{viewer_id:id}:{}),...(r.key?{source_key:r.key}:{}),
        ...(replace?{replace_offer:replace}:{})};
      let response;
      // A dropped acknowledgement may replay only the identical offer on this page.
      try { response=await request(action,fields); }
      catch(error) {
        if (!active()||!r.key||!temporary(error)||error.retryAfter>0) throw error;
        response=await request(action,fields);
      }
      if (!active()) return;
      if (!valid(response.camera) || response.camera.session_id!==r.id || response.camera.state==='requested') {
        end('Camera access ended. Start sharing again to reconnect.',false);
        return;
      }
      peer.opening=false;
      if (surface==='editor') {
        r.offered=true;
        captureFailed=false;
        await syncPeer(r,peer,response.camera,response.ice_servers);
      }
    } catch (error) {
      if (!peer.abort.signal.aborted) failedPeer(r,peer,error);
    }
  }
  async function syncPeer(r,peer,data,servers) {
    if (!activePeer(r,peer) || peer.opening || peer.failed || peer.answering) return;
    // A poll already in flight at replacement can still carry the old answer.
    if ((peer.replacedId && peer.replacedId===data.offer_id) || (peer.offerId && peer.offerId!==data.offer_id)) return;
    peer.offerId=data.offer_id;
    peer.recoverable=!!(r.key && data.recoverable && data.offer_id);
    if (!peer.paused && data.answer_sdp && !peer.pc.remoteDescription) {
      peer.answering=true;
      try { await peer.pc.setRemoteDescription({type:'answer',sdp:data.answer_sdp}); }
      catch (error) { if(!peer.abort.signal.aborted) failedPeer(r,peer,error);return; }
      finally { peer.answering=false; }
    }
    if (!activePeer(r,peer)) return;
    if (connected(peer.pc)) {
      peer.established=true;
      void peer.quality?.sample();
    }
    const lost=peer.disconnected && Date.now()-peer.disconnected>=1500;
    if (peer.replacing && Date.now()-peer.started>20000) {
      failedPeer(r,peer,Error('Preview timeout'));
      return;
    }
    // A viewer already connected to a silent feed needs a fresh offer the
    // first time audio is enabled. Keep its owner, viewer and page bindings.
    const addAudio = r.mic && !peer.audioSender && peer.recoverable && data.answer_sdp;
    if ((addAudio || peer.paused || lost || data.refresh_requested) && !peer.replacing) {
      if (!peer.recoverable || !data.answer_sdp) {
        if (peer.paused || lost) failedPeer(r,peer,Error('Connection lost'));
        return;
      }
      void openPeer(r,peer.surface,peer.id,servers,peer.offerId);
    }
  }
  function syncViewer(r,surface,viewer,servers) {
    const id=/^[0-9a-f]{32}$/.test(viewer?.viewer_id||'')?viewer.viewer_id:null;
    const peer=r.peers[surface];
    if (id!==(peer?.id||null)) {
      closePeer(r,surface);
      if (id) void openPeer(r,surface,id,servers);
    } else if (peer) void syncPeer(r,peer,viewer,servers);
  }
  function armDeadline(r) {
    clearTimeout(r.deadline);
    const limit=Math.min(15000,current.expires_at*1000-Date.now());
    r.deadline=setTimeout(()=>{
      if (run===r) end('Camera sharing stopped. Check the connection and tap Start Sharing again.');
    },Math.max(0,limit));
  }
  function interrupt(r) {
    if (run!==r || r.interrupted) return;
    if (!r.offered || !valid(current) || document.hidden ||
        !(recordingActive()||peers(r).some(p=>p.established && p.recoverable))) {
      end('Connection to VP3 was lost. Camera sharing stopped.');
      return;
    }
    r.interrupted=true;
    revision++;
    // Stop transmission immediately. Keep the approved local recording track
    // and wait for a fresh authenticated heartbeat before rebuilding peers.
    for (const peer of peers(r)) {
      if (peer.failed) continue;
      peer.paused=true;
      peer.opening=peer.replacing=false;
      peer.abort.abort();
      peer.pc?.close();
    }
    checkViewerTimeout(r);
    render();
  }
  function changedNetwork() {
    if (!run?.offered || !ready()) return;
    for (const peer of peers(run)) {
      if (peer.established && peer.recoverable && !peer.replacing) peer.paused=true;
    }
    void poll();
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
    if(window.VP3AgentEyes?.isLocalPreview?.()){
      notice='Stop the mirror or pose camera before sharing.';render();return;
    }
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
    const r = {id:current.session_id,peers:{},key:window.VP3PhoneCameraICE.pageKey?.(),message:'Waiting for camera permission…'};
    run = r;
    notice = '';
    render();
    try {
      const stream = preview || await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:facing}},audio:false});
      if (preview === stream) preview = null;
      if (!stillCurrent(r)) { stream.getTracks().forEach(t => t.stop()); return; }
      r.stream = stream;
      const [track] = stream.getVideoTracks();
      if (!track || track.readyState !== 'live' || track.getSettings?.().displaySurface || stream.getTracks().length !== 1) throw new Error('No usable camera');
      track.addEventListener('ended',() => { if (run === r) end('The camera disconnected. Sharing stopped.'); },{once:true});
      if (mic?.checked) await applyMic(r);
      if (!stillCurrent(r)) return;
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
      r.captureTime=Date.now();
      armDeadline(r);
      showStream(stream);
      r.message='Camera ready. Waiting for the owner to open a private preview.';
      render();
      await openPeer(r,'editor',null,grant.ice_servers);
      if (!stillCurrent(r)) return;
      checkViewerTimeout(r);
      void poll();
    } catch (error) {
      if (r === run) { captureFailed=true;end(failureMessage(error)); }
    }
  }

  async function poll() {
    if (!ready() && (run || opening || preview || preparing)) suspend();
    if (run && !valid(current)) end('The camera request expired. Sharing stopped.');
    if (!ready() || polling || preparing) return;
    const stamp = revision;
    polling = true;
    try {
      if (pendingStop?.deviceId === deviceId) await flushStop();
      if (window.VP3PageLeavingV1?.()) return;
      const live=run?.granted && sourceLive(run);
      const heartbeat=run?.granted ? {session_id:run.id,heartbeat:true,map_source_live:live} : {};
      const {camera,ice_servers} = await request('camera_status',heartbeat);
      if (stamp !== revision || !ready()) return;
      cameraChecked = true;
      const next = valid(camera) && camera.session_id !== pendingStop?.sessionId ? camera : null;
      if (run && next?.session_id !== run.id) end('This camera session has ended.',false);
      if (next && next.session_id !== current?.session_id) notice = '';
      current = next;
      if (run?.granted && next) {
        const r=run;
        if (!['sharing','answered'].includes(next.state)) { end('Camera sharing ended.',false);return; }
        armDeadline(r);
        r.interrupted=false;
        r.frozen=!!(!live && Date.now()-(r.lastFrame||r.captureTime)>5000);
        if (r.frozen && video.paused) void video.play().catch(()=>{});
        for (const surface of viewerSurfaces) syncViewer(r,surface,next[surface+'_viewer'],ice_servers);
        if (r.peers.editor) await syncPeer(r,r.peers.editor,next,ice_servers);
        checkViewerTimeout(r);
      }
    } catch (error) {
      if (stamp !== revision) return;
      cameraChecked = false;
      if (run && temporary(error)) interrupt(run);
      else if (run) end(failureMessage(error));
      else {
        current = null;
        if([401,403,404,419].includes(error?.status))stopPreview();
      }
    } finally { polling = false; render(); }
  }
  function suspend() {
    cameraChecked = false;
    meals?.camera(expanded,false,false);
    if (run) end('Camera sharing stopped when this page became inactive.',true,true);
    else if (opening || preview || preparing) { stopPreview(); notice = 'Camera paused. Tap Preview to resume.'; render(); }
  }
  document.addEventListener('visibilitychange',() => { if (document.hidden) suspend(); else void poll(); });
  window.addEventListener('pagehide',suspend);
  window.addEventListener('vp3:camera-stop-all',()=>{
    if (run) end('Camera sharing stopped.');
    else if (opening || preview || preparing) { stopPreview();notice='Preview stopped.';render(); }
    if (mic) mic.checked=false;
  });
  window.addEventListener('offline',()=>{ if (run) interrupt(run); else suspend(); });
  let networkType=navigator.connection?.type;
  navigator.connection?.addEventListener?.('change',()=>{
    const next=navigator.connection.type;
    if (!next || next==='none' || next===networkType) return;
    networkType=next;
    changedNetwork();
  });
  window.addEventListener('online',() => void poll());
  if (app) {
    back.addEventListener('click',() => {
      if (expanded) leave();
      else if (!current) { notice = ''; render(); }
    });
    app.addEventListener('cancel',event => { event.preventDefault(); if (!meals?.dismiss()) leave(); });
    local.addEventListener('click',localPreview);
    lens.addEventListener('click',() => {
      if (!ready() || run || opening || preparing) return;
      facing = facing === 'environment' ? 'user' : 'environment';
      if (preview) void localPreview();
      else render();
    });
  }
  start.addEventListener('click',startCamera);
  stop.addEventListener('click',() => {
    if (!run && (preview || opening || preparing)) {
      stopPreview();notice='Preview stopped.';render();return;
    }
    if (run || valid(current)) end('Camera sharing stopped.');
  });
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
    if(preview&&!run)return 'preview';
    if(!supported())return 'unsupported';
    if(run?.offered) {
      if(run.frozen)return 'frozen';
      if(recovering(run))return 'reconnecting';
      if(peers(run).some(p=>p.failed))return 'partial';
      if(peers(run).some(p=>p.quality?.result.weak||p.quality?.result.adjusting))return 'reduced';
      return viewing(run)?'sharing':'waiting';
    }
    if(opening||preparing||run)return 'starting';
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
    cameraChecked = false;
    if (app?.open) app.close();
    end('',!!run,true);
    deviceId = id;captureFailed=false;
    if (id && pendingStop && pendingStop.deviceId !== id) saveStop(null);
    render();
    if (id) void poll();
  }};
};
