(() => {
  'use strict';
  if (window.VP3CompanionRemoteHost) return;
  const cfg = window.VP3_FOOTER_MEDIA_V1 || window.STONEFELLOW_CHAT;
  const owner = Number(cfg?.owner_id || cfg?.userId);
  if (!owner || !cfg.csrf) return;
  const endpoint = new URL('api/companion-tools-v1.php', document.currentScript.src);
  const host = crypto.randomUUID(), buttons = new Set();
  let timer, enabled = false, busy = false, lastSource, lastTrack, media, ack = -1, generation = 0;
  function source() {
    if (window.VP3ParticipantContinuity?.selectedContext?.()) return null;
    const video = window.VP3_CHAT_YOUTUBE_V1?.remotePlayer?.();
    const audio = window.VP3RemoteAudio?.();
    if (audio && !audio.paused) return audio;
    return video || audio;
  }
  function updateButtons(text) {
    for (const b of buttons) {
      if (!b.isConnected) { buttons.delete(b); continue; }
      b.textContent = text || (enabled ? 'Turn off phone remote' : 'Enable phone remote');
      b.setAttribute('aria-pressed', String(enabled));
    }
  }
  let artworkSource, artwork = '', acknowledgedArt = null;
  function thumbnail(raw) {
    if (raw === artworkSource) return;
    artworkSource=raw;artwork='';acknowledgedArt=null;
    if (!raw) return;
    const u=new URL(raw,location.href);
    if (u.origin!==location.origin) {
      if (/^https:\/\/i\.ytimg\.com\/vi\/[\w-]{11}\/hqdefault\.jpg$/.test(u.href)) artwork=u.href;
      return;
    }
    const img=new Image();
    img.onload=()=>{
      if (artworkSource!==raw) return;
      const c=document.createElement('canvas'),scale=Math.min(1,160/Math.max(img.width,img.height));
      c.width=Math.max(1,Math.round(img.width*scale));c.height=Math.max(1,Math.round(img.height*scale));
      try{c.getContext('2d').drawImage(img,0,0,c.width,c.height);artwork=c.toDataURL('image/jpeg',.75);}catch{}
    };
    img.src=u.href;
  }
  let serializedTitles=null,queueRevision=null,acknowledgedQueue=null,queueNotice='';
  async function sync() {
    if (busy || !enabled) return;
    const s = source(); if (!s) return;
    if (s.key !== lastSource || s.track !== lastTrack) { lastSource = s.key; lastTrack = s.track; acknowledgedArt=null;acknowledgedQueue=null;queueNotice=''; media = crypto.randomUUID(); ack = -1; }
    const token = generation;
    busy = true;
    try {
      thumbnail(s.cover);
      const cover=acknowledgedArt===artwork?null:artwork;
      const titles=(s.upcoming||[]).slice(0,5000).map(title=>Array.from(String(title)).slice(0,240).join(''));
      const serialized=JSON.stringify(titles);
      if(serialized!==serializedTitles){serializedTitles=serialized;queueRevision=crypto.randomUUID();}
      const publishQueue=acknowledgedQueue!==queueRevision;
      const res = await fetch(endpoint, {method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'remote_publish',owner,csrf:cfg.csrf,host,media,ack,queue_revision:queueRevision,upcoming:publishQueue?titles:null,editable:!!s.editable,queue_notice:queueNotice,title:String(s.title).slice(0,240),cover,
          position:Number.isFinite(s.position)?s.position:0,duration:Number.isFinite(s.duration)?s.duration:0,paused:s.paused,next:s.next})});
      const data = await res.json();
      if (!enabled || token !== generation) return;
      if (!res.ok || !data.ok || data.occupied) {
        updateButtons(data.occupied ? 'Other desktop connected · Turn off' : 'Remote unavailable · Turn off'); return;
      }
      acknowledgedQueue=queueRevision;
      if(cover!==null)acknowledgedArt=cover;
      updateButtons();
      const fresh = source();
      if (data.instruction && fresh?.key === s.key && fresh.track === s.track && data.seq !== ack) {
        ack = data.seq;
        const result=await fresh.apply(data.instruction);
        if(data.instruction.command.startsWith('queue_'))queueNotice=typeof result==='string'?result:'The player changed. Check Up next.';
      }
    } catch { if (enabled) updateButtons('Remote disconnected · Turn off'); }
    finally { busy = false; }
  }
  function disconnect() {
    enabled=false;generation++;clearInterval(timer);updateButtons();
    void fetch(endpoint,{method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json'},
      body:JSON.stringify({action:'remote_close',owner,csrf:cfg.csrf,host})}).catch(()=>{});
  }
  function mount(container) {
    if (!container || container.querySelector('[data-phone-remote]')) return;
    const b = document.createElement('button'); b.type = 'button'; b.dataset.phoneRemote = '';
    container.append(b); buttons.add(b); updateButtons();
    b.addEventListener('click', () => {
      if(enabled){disconnect();return;}
      enabled = true;generation++;updateButtons();
      if (enabled) { void sync(); timer = setInterval(sync,1400); }
    });
  }
  window.VP3CompanionRemoteHost = {mount};
  mount(document.getElementById('chatToolsQuickActions'));
  window.addEventListener('pagehide', () => { if(enabled)disconnect(); });
})();
