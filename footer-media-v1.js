(() => {
  'use strict';
  const cfg = window.VP3_FOOTER_MEDIA_V1;
  if (window.VP3FooterMediaV1 || !Number.isSafeInteger(cfg?.owner_id) || cfg.owner_id < 1) return;
  const owner = cfg.owner_id, key = 'vp3-footer-media-v1:' + owner, cards = new Map(), assets = new Map();
  const maxAge = 30 * 60 * 1000;
  let root, footer, layoutPending = false, requestGeneration = 0, latestRequest = 0, releaseYouTube, lockPromise, locksUnavailable = false, stream, streamRelease = Promise.resolve();
  const external = () => {
    try { const p = window.parent; return p !== window && p.location.origin === location.origin
      && p.VP3FooterMediaV1?.ownerId === owner ? p.VP3FooterMediaV1 : null; } catch { return null; }
  };
  const privateContext = () => !window.VP3ParticipantContinuity?.selectedContext?.();
  const node = (tag, cls, text) => { const e = document.createElement(tag); e.className = cls || ''; if (text) e.textContent = text; return e; };
  function hint(type, value) {
    try {
      const saved = JSON.parse(sessionStorage.getItem(key) || '{}');
      if (value) saved[type] = {...value, at:Date.now(), owner}; else delete saved[type];
      sessionStorage.setItem(key, JSON.stringify(saved));
    } catch {} // Storage denial does not prevent explicit playback.
  }
  function readHint(type) {
    try { const v = JSON.parse(sessionStorage.getItem(key) || '{}')[type];
      return v?.owner === owner && v.at <= Date.now() && v.at > Date.now() - maxAge ? v : null;
    } catch { return null; }
  }
  function findFooter() {
    return [...document.querySelectorAll('#chatForm,.vp3-orb-bar,.vp3-admin-agent-composer')].find(el => {
      const r = el.getBoundingClientRect(); return !el.closest('[hidden]') && r.width > 120 && r.height > 20;
    });
  }
  function layout() {
    layoutPending = false;
    if (!root) return;
    const f = findFooter();
    if (f !== footer) { if (footer) resize?.unobserve(footer); footer = f; if (f) resize?.observe(f); }
    root.hidden = !f || !privateContext();
    if (!f) return;
    const r = f.getBoundingClientRect(), vv = window.visualViewport;
    const left = vv?.offsetLeft || 0, top = vv?.offsetTop || 0, right = left + (vv?.width || innerWidth);
    const width = Math.max(0, Math.min(390, r.width, right - left - 24));
    root.style.width = width + 'px';
    root.style.left = Math.max(left + 12, Math.min(r.right - width, right - width - 12)) + 'px';
    root.style.bottom = Math.max(12, innerHeight - r.top + 10) + 'px';
    root.style.setProperty('--vp3-media-height', Math.max(120, r.top - top - 24) + 'px');
    // Small displays keep one video expanded; call controls are never removed.
    if (root.getBoundingClientRect().top < top + 8) {
      const expanded = [...cards.values()].filter(c => c.type !== 'call' && !c.collapsed);
      for(const c of expanded){c.minimize();if(root.getBoundingClientRect().top>=top+8)break;}
    }
  }
  function scheduleLayout() { if (!layoutPending) { layoutPending = true; requestAnimationFrame(layout); } }
  const resize = typeof ResizeObserver === 'function' ? new ResizeObserver(scheduleLayout) : null;
  function ensureRoot() {
    if (root) return root;
    root = node('aside','vp3-footer-media'); root.setAttribute('aria-label','Active media'); root.hidden = true;
    document.body.append(root); resize?.observe(root); scheduleLayout(); return root;
  }
  async function ready() {
    for (let n = 0; n < 30; n++) {
      if (!privateContext()) return false;
      if (findFooter()) return true;
      await new Promise(resolve => setTimeout(resolve,100));
    }
    return false;
  }
  function mount(type, content, options = {}) {
    if (external() || !privateContext() || !['youtube','call','stream'].includes(type) || !content) return null;
    cards.get(type)?.remove();
    const card = node('section','vp3-footer-media-card'), header = node('header','vp3-footer-media-header');
    card.dataset.mediaType = type;
    const title = node('strong','vp3-footer-media-title',options.title || ({youtube:'YouTube',call:'Phone call',stream:'Phone live stream'}[type]));
    const toggle = node('button','vp3-footer-media-toggle','Minimize'); toggle.type = 'button'; toggle.setAttribute('aria-expanded','true');
    const compact = options.compactControl;
    const body = node('div','vp3-footer-media-body'); body.append(content); header.append(title);
    if(compact){compact.hidden=true;header.append(compact);}header.append(toggle);card.append(header,body);
    const handle = {type,card,content,collapsed:false,
      minimize() { if (this.collapsed) return; options.onMinimize?.(); this.collapsed = true; card.dataset.collapsed = 'true';
        body.hidden = true; if(compact)compact.hidden=false; toggle.textContent = 'Expand'; toggle.setAttribute('aria-expanded','false'); scheduleLayout(); },
      expand() { if (!this.collapsed) return; for (const c of cards.values()) if(c !== this && c.type !== 'call' && type !== 'call')c.minimize();
        this.collapsed = false; delete card.dataset.collapsed; body.hidden = false; if(compact)compact.hidden=true; toggle.textContent = 'Minimize'; toggle.setAttribute('aria-expanded','true'); options.onExpand?.(); scheduleLayout(); },
      remove() { if (cards.get(type) === this) cards.delete(type); card.remove(); scheduleLayout(); },
      title(text) { title.textContent = String(text).slice(0,160); }
    };
    toggle.addEventListener('click',() => handle.collapsed ? handle.expand() : handle.minimize());
    if(type !== 'call')for(const c of cards.values())if(c.type !== 'call')c.minimize();
    cards.set(type,handle); ensureRoot().append(card); scheduleLayout(); return handle;
  }
  function message(type, text, retry) {
    const content = node('div','vp3-footer-media-notice'), status = node('p','',text); status.setAttribute('role','status');content.append(status);
    if(retry){const b=node('button','','Resume here');b.type='button';b.addEventListener('click',retry);content.append(b);}
    const close=node('button','','Close');close.type='button';close.addEventListener('click',()=>{hint(type,null);cards.get(type)?.remove();});content.append(close);
    mount(type,content);
  }
  function script(url, test) {
    if(test())return Promise.resolve();if(assets.has(url))return assets.get(url);
    const promise=new Promise((resolve,reject)=>{const s=document.createElement('script'),timer=setTimeout(()=>done(Error('Media controls timed out.')),10000);
      function done(error){clearTimeout(timer);s.onload=s.onerror=null;if(error){s.remove();assets.delete(url);reject(error);}else resolve();}
      s.src=url;s.onload=()=>done(test()?null:Error('Media controls unavailable.'));s.onerror=()=>done(Error('Media controls unavailable.'));document.head.append(s);
    });assets.set(url,promise);return promise;
  }
  async function source(ref) {
    const fields={action:'dock_source',csrf_token:cfg.csrf,message_id:String(ref.message_id),video_id:ref.video_id};
    if(ref.playlist_id)fields.playlist_id=ref.playlist_id;if(ref.play_id)fields.play_id=ref.play_id;
    const r=await fetch(cfg.youtube_endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(8000),body:new URLSearchParams(fields)});
    const data=await r.json();if(!r.ok||!data.ok||data.source?.owner_user_id!==owner)throw Error('This video is no longer available. Open it again from Chat.');return data.source;
  }
  async function takeYouTubeLock() {
    if(releaseYouTube)return true;
    if(!navigator.locks?.request||locksUnavailable)return false;
    if(lockPromise)return lockPromise;
    lockPromise=new Promise(resolve=>navigator.locks.request('vp3-footer-media-youtube:'+owner,{ifAvailable:true},async lock=>{
      if(!lock){resolve(false);return;}
      await new Promise(release=>{releaseYouTube=()=>{releaseYouTube=null;release();};resolve(true);});
    }).catch(()=>{locksUnavailable=true;resolve(false);}));
    try{return await lockPromise;}finally{lockPromise=null;}
  }
  function releaseLock(){releaseYouTube?.();}
  function proxy(promise,generation) {
    let handle;promise.then(h=>{handle=h;}).catch(()=>{});
    return {ready:promise,receipt:()=>handle?.receipt?.()||null,pause:()=>handle?.pause?.(),resume:()=>handle?.resume?.(),stop:()=>{if(latestRequest===generation){latestRequest=0;requestGeneration++;if(!handle&&!window.VP3_CHAT_YOUTUBE_V1?.isOpen?.())releaseLock();}handle?.stop?.();}};
  }
  function validRef(r){return r&&Number.isSafeInteger(Number(r.message_id))&&Number(r.message_id)>0&&/^[A-Za-z0-9_-]{11}$/.test(r.video_id)
    &&(!r.playlist_id||/^[a-f0-9]{32}$/.test(r.playlist_id))&&(!r.play_id||/^[a-f0-9-]{36}$/.test(r.play_id));}
  function playYouTube(ref, options = {}) {
    const parent=external();if(parent)return parent.playYouTube(ref,options);
    if(!privateContext()||!validRef(ref))return null;
    const generation=++requestGeneration;latestRequest=generation;
    const promise=(async()=>{
      if(!await ready()||generation!==requestGeneration)return null;
      const locked=await takeYouTubeLock();
      // A fresh explicit Play is allowed on browsers without Web Locks; restoration needs another gesture.
      if(generation!==requestGeneration){if(!latestRequest&&!window.VP3_CHAT_YOUTUBE_V1?.isOpen?.())releaseLock();return null;}
      if((!locked&&navigator.locks?.request&&!locksUnavailable)||(!locked&&options.restore&&!options.gesture)){
        message('youtube',navigator.locks?.request&&!locksUnavailable?'This video is paused here. Resume when your other VP3 player is closed.':'Your video is ready to resume in this browser.',()=>playYouTube(ref,{...options,gesture:true}));return null;
      }
      let fresh;
      try{fresh=await source(ref);await script(cfg.youtube_script,()=>!!window.VP3_CHAT_YOUTUBE_V1?.playDockSource);}
      catch(error){if(generation===requestGeneration){window.VP3_CHAT_YOUTUBE_V1?.stopDock?.();releaseLock();hint('youtube',null);message('youtube',error.message);}return null;}
      if(generation!==requestGeneration||!privateContext()){if(generation===requestGeneration||!latestRequest)releaseLock();return null;}
      return window.VP3_CHAT_YOUTUBE_V1.playDockSource(fresh,{...options,position_ms:ref.position_ms||0,paused:ref.paused===true,
        continuation:fresh.continuation});
    })();return proxy(promise,generation);
  }
  function saveYouTube(snapshot){
    if(!privateContext()||!validRef(snapshot)||!Number.isSafeInteger(snapshot.position_ms)||snapshot.position_ms<0||snapshot.position_ms>604800000)return;
    // Deliberately no private title, arbitrary URL, capture key, callback or provider credential.
    hint('youtube',{message_id:Number(snapshot.message_id),video_id:snapshot.video_id,playlist_id:snapshot.playlist_id||'',
      play_id:snapshot.play_id||'',position_ms:snapshot.position_ms,paused:snapshot.paused===true});
  }
  function clearYouTube(release=true){hint('youtube',null);if(release)releaseLock();}
  function validStream(s){return s?.owner_user_id===owner&&Number.isSafeInteger(s.agent_id)&&s.agent_id>=0
    &&Number.isSafeInteger(s.conversation_id)&&s.conversation_id>0&&/^[a-f0-9]{32}$/.test(s.device_id)&&/^[a-f0-9]{32}$/.test(s.session_id)
    &&(s.viewer_surface===undefined||['chat','map'].includes(s.viewer_surface));}
  function closeStream(preserve=false){
    const view=stream;if(!view)return;stream=null;clearTimeout(view.timer);view.recordingCleanup?.();view.receiver?.finish('stopped','Preview closed.');
    streamRelease=(view.opened?Promise.resolve(view.sent&&view.request('close',{},undefined,true)):view.opening.catch(()=>{}).then(()=>view.sent&&view.request('close',{},undefined,true))).catch(()=>{});
    view.card.remove();if(!preserve)hint('stream',null);
  }
  function openStream(scope){
    const parent=external();if(parent)return parent.openStream(scope);
    if(!privateContext()||!validStream(scope))return false;
    closeStream();const content=node('div','vp3-footer-stream'),video=node('video'),status=node('p'),controls=node('div','vp3-footer-media-actions');
    content.dataset.agentEyesRegion='live';content.dataset.sceneSource=scope.session_id;
    video.dataset.agentEyesRegion='live';video.dataset.sceneSource=scope.session_id;
    video.muted=true;video.autoplay=true;video.playsInline=true;video.setAttribute('aria-label','Private connected phone camera');status.setAttribute('role','status');
    const close=node('button','','Close stream');close.type='button';close.addEventListener('click',()=>closeStream());
    const retry=node('button','','Retry');retry.type='button';retry.hidden=true;retry.addEventListener('click',()=>openStream(scope));controls.append(retry,close);
    const recording=node('div','phone-chat-live-recording');content.append(video,status,recording,controls);
    const view={scope,video,sent:false},display=(state,text)=>{if(stream!==view)return;status.textContent=text;content.dataset.state=state;retry.hidden=state!=='unavailable';if(state==='live')clearTimeout(view.timer);};
    const card=mount('stream',content,{onMinimize:()=>{view.receiver?.finish('stopped','Preview paused.');},onExpand:()=>openStream(scope)});if(!card)return false;
    view.card=card;stream=view;
    // Retain the native Chat/map slots so private viewers in different tabs do not evict one another.
    const surface=scope.viewer_surface==='chat'?'chat':'map';
    const viewer=crypto.randomUUID().replaceAll('-',''),headers={'Content-Type':'application/json','X-CSRF-Token':cfg.csrf,'X-VP3-Working-Attention':cfg.binding};
    view.request=async(action,fields={},signal,keepalive)=>{
      if(action!=='close'&&(stream!==view||!privateContext()||navigator.onLine===false))throw Error('Preview closed.');
      const {agent_id,conversation_id,device_id,session_id}=scope;
      const r=await window.VP3PhoneCameraPreview.post(cfg.camera_endpoint,headers,{agent_id,conversation_id,device_id,session_id,viewer_id:viewer,action:'camera_'+surface+'_'+action,...fields},signal,keepalive);
      if(r.camera&&(r.camera.viewer_id!==viewer||r.camera.device_id!==device_id||r.camera.session_id!==session_id))throw Error('Camera changed.');return r;
    };
    display('connecting','Reconnecting to the phone’s active stream…');
    hint('stream',{owner_user_id:owner,agent_id:scope.agent_id,conversation_id:scope.conversation_id,device_id:scope.device_id,session_id:scope.session_id,viewer_surface:surface});
    view.opening=(async()=>{
      if(!await ready())throw Error('Open a workspace with the Chat footer to view this stream.');
      await script(cfg.camera_ice,()=>!!window.VP3PhoneCameraICE);await script(cfg.camera_receiver,()=>!!window.VP3PhoneCameraPreview);await streamRelease;
      for(let attempt=0;attempt<24;attempt++){
        if(stream!==view) return;
        try{view.sent=true;const initial=await view.request('open');if(initial.camera_starting&&!initial.camera){await new Promise(r=>setTimeout(r,800));continue;}return initial;}
        catch(error){if(error.status!==409||attempt===23)throw error;await new Promise(r=>setTimeout(r,900));}
      }
      throw Error('The phone has not supplied a live frame yet.');
    })();
    view.opening.then(initial=>{
      if(stream!==view)return;view.opened=true;
      if(initial?.camera?.device_name)card.title(initial.camera.device_name+' · Live stream');
      view.timer=setTimeout(()=>view.receiver?.finish('unavailable','No live video arrived. Retry the preview.'),45000);
      view.receiver=window.VP3PhoneCameraPreview.receive({video,soundBefore:close,sessionId:scope.session_id,deviceId:scope.device_id,request:view.request,initial,display,
        onEnd:()=>{if(stream===view){hint('stream',null);void view.request('close',{},undefined,true).catch(()=>{});}}});
      // Existing recording consent and controls remain explicit; reconnect never starts recording.
      if(initial?.camera)void script(cfg.camera_recording,()=>!!window.VP3PhoneRecordingOwner).then(()=>{
        if(stream===view)view.recordingCleanup=window.VP3PhoneRecordingOwner.bind(content,{scope,endpoint:cfg.camera_endpoint,csrf:cfg.csrf,binding:cfg.binding});
      }).catch(()=>{});
    }).catch(error=>{if(stream===view){display('unavailable',error.status===409?'This stream is open elsewhere. Close that preview, then Retry.':'Stream unavailable. Retry or reopen the current phone stream.');hint('stream',null);}});
    return true;
  }
  function attachCall(){
    if(external())return;const bar=document.getElementById('vp3PhoneCallBar');if(!bar||bar.dataset.footerMedia)return;
    if(!findFooter())return;bar.dataset.footerMedia='1';const handle=mount('call',bar,{title:'Phone call'});if(!handle)return;
    let wasHidden=true;const sync=()=>{handle.card.hidden=bar.hidden;if(wasHidden&&!bar.hidden)handle.expand();wasHidden=bar.hidden;scheduleLayout();};new MutationObserver(sync).observe(bar,{attributes:true,attributeFilter:['hidden']});sync();
  }
  function clear(){latestRequest=0;requestGeneration++;window.VP3_CHAT_YOUTUBE_V1?.stopDock?.();clearYouTube();closeStream();hint('stream',null);for(const c of cards.values())if(c.type!=='call')c.remove();}
  window.VP3FooterMediaV1=Object.freeze({ownerId:owner,mount,playYouTube,external,saveYouTube,clearYouTube,openStream,clear,ready,isYouTubeOpen:()=>!!window.VP3_CHAT_YOUTUBE_V1?.isOpen?.(),isYouTubePlaying:()=>window.VP3_CHAT_YOUTUBE_V1?.isPlaying?.()||false,youtubeCommand:action=>window.VP3_CHAT_YOUTUBE_V1?.runCommand?.(action),youtubePause:()=>window.VP3_CHAT_YOUTUBE_V1?.pauseForMusic?.()});
  new MutationObserver(()=>{attachCall();scheduleLayout();}).observe(document.body,{childList:true,subtree:true});
  for(const event of ['resize','scroll'])window.addEventListener(event,scheduleLayout,{passive:true});
  window.visualViewport?.addEventListener('resize',scheduleLayout);window.visualViewport?.addEventListener('scroll',scheduleLayout);
  window.addEventListener('vp3:participant-selection-changed',clear);
  window.addEventListener('vp3:runtime-dispose',clear);
  window.addEventListener('stonefellow:session-expired',clear);window.addEventListener('stonefellow:logout',clear);
  // Native member/Admin Sign out links navigate directly; no custom logout event is required.
  function signingOut(value){try{const u=new URL(value,location.href);return u.origin===location.origin&&u.pathname.endsWith('/logout.php');}catch{return false;}}
  document.addEventListener('click',event=>{const link=event.target.closest?.('a[href]');if(link&&signingOut(link.href))clear();},true);
  document.addEventListener('submit',event=>{if(signingOut(event.submitter?.formAction||event.target.action))clear();},true);
  window.addEventListener('pagehide',()=>{closeStream(true);releaseLock();});
  window.addEventListener('offline',()=>{closeStream(true);});
  async function restore(){
    if(external()||!privateContext()||!await ready())return;
    const yt=readHint('youtube');if(yt)await playYouTube(yt,{restore:true})?.ready;
    const live=readHint('stream');if(live&&validStream(live))openStream(live);
    attachCall();
  }
  window.addEventListener('pageshow',event=>{if(event.persisted)void restore();});
  void restore();
})();
