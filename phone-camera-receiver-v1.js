(() => {
  'use strict';

  async function post(endpoint, headers, payload, signal, keepalive = false) {
    const controller = new AbortController();
    const abort = () => controller.abort();
    if (signal?.aborted) throw new DOMException('Session closed', 'AbortError');
    signal?.addEventListener('abort', abort, {once: true});
    const timeout = setTimeout(abort, 5000);
    try {
      const response = await fetch(endpoint, {method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', keepalive,
        referrerPolicy: 'no-referrer', headers, signal: controller.signal, body: JSON.stringify(payload)});
      if (!response.ok) {
        const error = new Error('Camera request failed.');
        error.status = response.status;
        throw error;
      }
      const data = await response.json();
      if (data.ok !== true) throw new Error('Invalid camera response.');
      return data;
    } finally {
      clearTimeout(timeout);
      signal?.removeEventListener('abort', abort);
    }
  }

  function receive({video, soundBefore, sessionId, deviceId, request, display, onName, onEnd, initial}) {
    const lifetime=new AbortController();
    const ice=window.VP3PhoneCameraICE;
    const key=ice?.pageKey?.();
    let ended=false, accepted=false, current=null, authorizedAt=performance.now();
    let pollTimer, healthTimer, lastLabel='', interruption=0, renewals=[];
    let viewerId=initial?.camera?.viewer_id, sourceDevice=deviceId;
    function matches(camera) {
      return camera?.session_id===sessionId && (!sourceDevice||camera.device_id===sourceDevice)
        && (!viewerId||camera.viewer_id===viewerId);
    }
    function show(state,text) {
      // All renderers, including the floating player, must hide the last frozen frame.
      if (video.style) video.style.opacity=state==='live'?'':'0';
      const label=state+' '+text;
      if (label!==lastLabel) display(state,text);
      lastLabel=label;
    }
    let wantsSound=true;
    function soundLabel(peer) {
      if (peer.sound) peer.sound.textContent=video.muted?'Unmute stream':'Mute stream';
    }
    function play(peer) {
      if (peer!==current) return;
      video.muted=!peer.audio||!wantsSound;
      soundLabel(peer);
      void video.play().catch(()=>{
        // A delayed WebRTC answer may arrive after the user gesture has
        // expired. Keep the moving picture and expose a one-tap sound control.
        if (peer!==current || video.muted) return;
        video.muted=true;
        soundLabel(peer);
        void video.play().catch(()=>{});
      });
    }
    function attach(peer,tracks) {
      const [picture,audio]=tracks;
      peer.audio=audio;
      if (audio && soundBefore) {
        const button=peer.sound=document.createElement('button');
        button.type='button';
        button.addEventListener('click',()=>{
          if (current!==peer) return;
          wantsSound=video.muted;
          play(peer);
        });
        soundBefore.before(button);
      } else if (audio) video.controls=true;
      // Attach both tracks together, independent of ontrack dispatch order.
      // One player also means one mute control and no duplicate playback.
      video.srcObject=new MediaStream(tracks);
      window.VP3_ORB_ADAPTER?.registerRemoteViewer?.(video.srcObject);
      play(peer);
      if (video.requestVideoFrameCallback) {
        const tick=(_,info)=>{
          if (current!==peer) return;
          frame(peer,info.presentedFrames);
          peer.handle=video.requestVideoFrameCallback(tick);
        };
        peer.handle=video.requestVideoFrameCallback(tick);
      }
      picture.addEventListener('ended',()=>{if(current===peer)health();},{once:true});
    }
    function detach() {
      const old=current;
      current=null;
      if (!old) return;
      if (old.handle!=null) video.cancelVideoFrameCallback?.(old.handle);
      old.pc.ontrack=old.pc.onconnectionstatechange=old.pc.oniceconnectionstatechange=null;
      old.sound?.remove();
      if (old.audio && !soundBefore) video.controls=false;
      video.muted=true;
      old.pc.close();
      video.pause();
      video.srcObject=null;
    }
    function finish(state,text) {
      if (ended) return;
      ended=true;
      lifetime.abort();
      clearTimeout(pollTimer);
      clearInterval(healthTimer);
      detach();
      show(state,text);
      onEnd?.();
    }
    function frame(peer,count) {
      if (current!==peer || !Number.isFinite(count)) return;
      if (peer.frames==null || count>peer.frames) {
        peer.advanced=peer.frames!=null;
        peer.frames=count;
        peer.frameTime=performance.now();
      }
    }
    function health() {
      const peer=current;
      if (ended || !peer?.accepted) return;
      const now=performance.now(), pc=peer.pc;
      if (!video.requestVideoFrameCallback) {
        const count=video.getVideoPlaybackQuality?.().totalVideoFrames??video.webkitDecodedFrameCount;
        if (Number.isFinite(count)) frame(peer,count);
        else if (!peer.reading && pc.getStats) {
          peer.reading=true;
          pc.getStats().then(report=>report.forEach(row=>{
            if (row.type==='inbound-rtp' && (row.kind||row.mediaType)==='video') frame(peer,row.framesDecoded);
          })).catch(()=>{}).finally(()=>{peer.reading=false;});
        }
      }
      void peer.quality?.sample();
      const down=[pc.connectionState,pc.iceConnectionState].some(s=>['disconnected','failed','closed'].includes(s));
      const age=now-peer.frameTime;
      const playable=!video.paused && video.readyState>=2 && video.srcObject?.getVideoTracks().some(t=>t.readyState==='live'&&!t.muted);
      if (now-authorizedAt>=7000) {
        show('stalled','Checking camera access…');
      } else if (!down && peer.advanced && age<4000 && playable) {
        interruption=0;
        if (!peer.requested) peer.stallSince=0;
        const label=peer.quality?.result.label;
        show('live','Receiving video · Off air'+(label?' · '+label:''));
      } else if (down || age>=4000 || (!playable && peer.advanced)) {
        if (!peer.stallSince) peer.stallSince=now;
        if (!interruption) interruption=now;
        const reason=down?'Connection interrupted':'Video stalled';
        show('stalled',reason+(peer.recoverable?' · Reconnecting…':' · Waiting for fresh frames'));
      }
      if (interruption && now-interruption>24000) {
        finish('unavailable','No fresh video. Check the network, then stop and restart sharing on the phone.');
      }
    }

    async function answer(camera,iceServers) {
      detach();
      const pc=new RTCPeerConnection({iceServers:iceServers||[]});
      const peer=current={pc,attempts:0,id:camera.offer_id,quality:ice.monitor?.(pc)};
      show('connecting',accepted?'Restoring private video…':'Connecting to the phone…');
      pc.onconnectionstatechange=pc.oniceconnectionstatechange=health;
      await pc.setRemoteDescription({type:'offer',sdp:camera.offer_sdp});
      if (current!==peer) return;
      const transceivers=pc.getTransceivers();
      const tracks=transceivers.map(tx=>tx.receiver.track);
      if (tracks[0]?.kind!=='video' || tracks.length>2 || (tracks[1] && tracks[1].kind!=='audio'))
        throw Error('Invalid camera stream.');
      for (const tx of transceivers) tx.direction='recvonly';
      attach(peer,tracks);
      const description=await pc.createAnswer();
      if (current!==peer) return;
      if (!ice.describe) await pc.setLocalDescription(description);
      if (current!==peer) return;
      const sdp=ice.describe ? await ice.describe(pc,lifetime.signal,description) : await ice.gather(pc,lifetime.signal);
      if (current!==peer) return;
      peer.reply={sdp,...(key&&peer.id?{offer_id:peer.id,receiver_key:key}:{})};
      await confirm(peer);
    }

    async function confirm(peer) {
      // On a lost HTTP response retry the identical answer. Keep the original peer.
      const data=await request('answer',peer.reply,lifetime.signal);
      if (current!==peer) return;
      if (!matches(data.camera)||data.camera.state!=='answered'||peer.id!==data.camera.offer_id) {
        finish('stopped','Camera preview ended.');
        return;
      }
      peer.reply=null;
      peer.recoverable=!!(key && peer.id && data.camera.recoverable);
      peer.accepted=accepted=true;
      peer.frameTime=authorizedAt=performance.now();
      health();
    }

    async function poll(first) {
      const peer=current;
      let refresh=false;
      try {
        const now=performance.now();
        renewals=renewals.filter(t=>now-t<60000);
        refresh=!!(peer?.recoverable && !peer.requested && peer.stallSince && now-peer.stallSince>=1200 && renewals.length<3);
        const fields=refresh?{refresh_offer:peer.id,receiver_key:key}:{};
        const data=first||await request('status',fields,lifetime.signal);
        if (ended) return;
        const camera=data.camera;
        if (!matches(camera)||camera.state==='stopped') {
          finish('stopped','Camera preview ended.');
          return;
        }
        sourceDevice ??= camera.device_id;
        viewerId ??= camera.viewer_id;
        authorizedAt=performance.now();
        if (refresh) peer.requested=true;
        if (camera.device_name) onName?.(camera.device_name);
        if (camera.state==='requested') show('waiting','Waiting for the phone holder to start sharing…');
        else if (camera.state==='sharing' || camera.state==='answered') {
          if (peer && peer.id!==camera.offer_id) {
            // Only the established receiver may claim a replacement on the same slot.
            if (!peer.recoverable || !camera.awaiting_answer || !camera.offer_sdp || renewals.length>=3) {
              finish('unavailable','Camera connection changed. Reopen the private preview.');
              return;
            }
            renewals.push(authorizedAt);
            if (!interruption) interruption=authorizedAt;
            await answer(camera,data.ice_servers);
          } else if (peer?.reply) await confirm(peer);
          else if (!peer && (camera.state==='answered'||camera.awaiting_answer)) {
            finish('unavailable','This camera is already open in another preview.');
          } else if (!peer && camera.offer_sdp) await answer(camera,data.ice_servers);
          else if (!peer) show('connecting','Waiting for the camera…');
        } else finish('unavailable','Camera preview unavailable.');
      } catch (error) {
        if (ended) return;
        // A sender may have already replaced this offer while the refresh was in flight.
        if (refresh && error.status===409) { peer.requested=true; return; }
        if (current && !current.accepted && !current.reply) {
          finish('unavailable',error.code==='camera_route_unavailable'
            ? 'No video route found. Check the VP3 camera relay or try another network.'
            : 'Could not connect. Reopen the private camera preview.');
        } else if ([400,401,403,404,409,410,419,422].includes(error.status)) {
          finish('unavailable','Camera access changed. Check pairing and start a new preview.');
        } else if (performance.now()-authorizedAt>12000 || (current?.reply && ++current.attempts>2)) {
          finish('unavailable','Connection lost. Check your network and reopen the preview.');
        } else show('stalled','Reconnecting to the private preview…');
      } finally {
        if (!ended) pollTimer=setTimeout(()=>void poll(),1500);
      }
    }
    if (typeof RTCPeerConnection!=='function' || !ice) {
      finish('unavailable','This browser cannot open a live camera preview.');
    } else {
      healthTimer=setInterval(health,500);
      void poll(initial);
    }
    return {finish,get answered(){return accepted;},get ended(){return ended;}};
  }

  window.VP3PhoneCameraPreview = {post, receive};
})();
