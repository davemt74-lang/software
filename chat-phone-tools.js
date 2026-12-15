(() => {
  'use strict';
  const cfg = window.STONEFELLOW_CHAT;
  const panel = document.getElementById('chatToolsPanel');
  const quick = document.getElementById('chatToolsQuickActions');
  const connections = document.getElementById('chatConnectionTools');
  if (!panel || !quick || !connections || !cfg?.workingAttentionBinding) return;
  const assets = document.currentScript.dataset;
  const el = (tag, text) => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
  };
  const button = text => Object.assign(el('button', text), {type:'button'});
  const newPhone = button('+ New phone');
  quick.append(newPhone);
  const pairing = el('section');
  pairing.hidden = true;
  const pairingStatus = el('p');
  pairingStatus.setAttribute('role','status');
  quick.after(pairing, pairingStatus);
  let frame;
  function endPairing(message = '') {
    frame?.remove();
    frame = null;
    pairing.hidden = true;
    pairingStatus.textContent = message;
    newPhone.setAttribute('aria-expanded','false');
  }
  endPairing();
  newPhone.addEventListener('click', () => {
    if (frame) { endPairing(); return; }
    const url = new URL('phone-tracking.php', location.href);
    url.searchParams.set('chat_pairing','1');
    url.searchParams.set('connect','1');
    const cid = window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.();
    if (cid > 0) {
      url.searchParams.set('conversation_id', String(cid));
      url.searchParams.set('agent', String(cfg.agentId || 0));
    }
    frame = el('iframe');
    frame.title = 'Connect and approve a phone';
    frame.allow = "clipboard-write 'self'";
    frame.className = 'chat-phone-pairing-frame';
    frame.src = url.href;
    pairingStatus.textContent = '';
    pairing.hidden = false;
    pairing.append(frame);
    newPhone.setAttribute('aria-expanded','true');
    frame.focus();
    frame.scrollIntoView({block:'nearest'});
  });
  window.addEventListener('message', event => {
    if (!frame || event.origin !== location.origin || event.source !== frame.contentWindow || event.data?.type !== 'vp3:phone-pairing-closed') return;
    endPairing(typeof event.data.message === 'string' ? event.data.message : '');
    newPhone.focus();
  });

  const notifications = el('details');
  notifications.className = 'vp3-chat-phone-notifications';
  const phones = el('select');
  phones.setAttribute('aria-label','Phone for notifications');
  const refresh = button('Reload phones');
  const feedback = el('p');
  feedback.setAttribute('role','status');
  const settings = el('div'), health = el('div');
  const listOptions = el('details'), listBody = el('div');
  listOptions.append(el('summary','Shared list alerts and quiet hours'),listBody);
  notifications.append(el('summary','Phone notifications'), phones, refresh, feedback, settings, health, listOptions);
  connections.append(notifications);
  let devices = [], revision = 0, healthPanel;
  const active = () => notifications.open && !panel.hidden && !document.hidden;
  async function request(action, fields = {}) {
    const url = new URL('api/phone-tracking-v1.php',location.href);
    const opts = {credentials:'same-origin',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(action==='phone_response'&&fields.operation==='analyze'?120000:15000),
      headers:{'X-VP3-Working-Attention':cfg.workingAttentionBinding}};
    if (action === 'state' || action === 'push_status') {
      url.search = new URLSearchParams({action,...fields});
    } else {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify({action,csrf_token:cfg.csrf,request_id:crypto.randomUUID(),...fields});
    }
    const response = await fetch(url,opts);
    const data = await response.json();
    if (!response.ok || !data.ok) throw Object.assign(Error(data.error || 'Phone settings are unavailable.'),{status:response.status});
    return data;
  }
  // Only buttons from an authenticated private phone turn can run an inline
  // check. A pasted URL, new tab or page load simply opens Phone Tracking.
  const thread=document.getElementById('chatThread');
  const inFlight=new Set();
  thread?.addEventListener('click',async event=>{
    if(!event.isTrusted||event.defaultPrevented||event.button!==0||event.ctrlKey||event.shiftKey||event.metaKey||event.altKey)return;
    const link=event.target.closest?.('.chat-agent-actions > a.chat-agent-action');
    if(link)void runInline(link,false,event);
  });
  async function runInline(link,resume,event){
    const post=link?.closest('[data-chat-message-role="assistant"]');
    if(!post)return;
    const url=new URL(link.href),action=url.searchParams.get('assist'),id=url.searchParams.get('device_id');
    if(url.origin!==location.origin||url.pathname!==new URL('phone-tracking.php',location.href).pathname
       ||!/^[a-f0-9]{32}$/.test(id||''))return;
    const reply=url.searchParams.get('response');
    const op=url.searchParams.get('follow'),exchange=url.searchParams.get('exchange_id'),version=Number(url.searchParams.get('version'));
    if(reply){
      const labels={view:['View photo','Download file'],again:['Request another'],analyze:['Analyze photo']};
      if(op||resume||url.hash!=='#phone-communication-profile'||!Object.hasOwn(labels,reply)||!labels[reply].includes(link.textContent)
        ||!/^[a-f0-9]{32}$/.test(exchange||'')||!Number.isSafeInteger(version)||version<1)return;
    }else if(op){
      if(resume||url.hash!=='#phone-communication-profile'||!['remind','cancel'].includes(op)
        ||link.textContent!==(op==='remind'?'Send reminder':'Cancel request')||!/^[a-f0-9]{32}$/.test(exchange||'')
        ||!Number.isSafeInteger(version)||version<1)return;
    }else if(url.hash!=='#phone-push-owner'||!({test:['Send test notification'],check:['Check worker','Check again'],history:['Incident history']})[action]?.includes?.(link.textContent))return;
    const page=()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.();
    const initial=page(),cid=Number(post.dataset.chatConversationId),mid=Number(post.dataset.chatMessageId);
    if(!initial||cid!==initial.conversation||!Number.isSafeInteger(mid)||mid<1)return;
    event?.preventDefault();
    const key=id+'/'+(op||reply?exchange:action);
    const slot='vp3-phone-check-v1/'+[initial.owner,initial.agent,cid,mid,key].join('/');
    const remember=value=>{
      try{if(value)localStorage.setItem(slot,JSON.stringify(value));else localStorage.removeItem(slot);}catch{}
    };
    let saved;
    if(!op&&!reply&&action!=='history'){
      try{saved=JSON.parse(localStorage.getItem(slot));}catch{}
      if(saved&&!(saved.until>Date.now()&&saved.until<=Date.now()+600000)){remember(null);saved=null;}
    }
    if(resume&&(!saved||document.hidden||navigator.onLine===false))return;
    if(inFlight.has(key))return;
    const binding=cfg.workingAttentionBinding,csrf=cfg.csrf;
    const current=()=>{
      const now=page();
      return post.isConnected&&link.isConnected&&Number(post.dataset.chatMessageId)===mid&&now?.owner===initial.owner
        &&now?.agent===initial.agent&&now?.conversation===cid&&cfg.csrf===csrf&&cfg.workingAttentionBinding===binding;
    };
    const group=link.parentNode;
    let host=group.nextElementSibling;
    if(!host?.classList.contains('phone-check-result')){
      host=el('div');host.className='phone-check-result';group.after(host);
    }
    inFlight.add(key);link.setAttribute('aria-busy','true');
    try{
      if(reply){
        if(!current()||document.hidden)return;
        const confirmation=reply==='again'?'Send the same request to this phone again?':
          reply==='analyze'?'Send this photo to your configured AI provider for analysis? This may use account credits.':'';
        if(confirmation&&(!window.confirm(confirmation)||!current()))return;
        host.setAttribute('role','status');
        host.textContent=reply==='analyze'?'Analyzing this photo…':reply==='view'?'Opening the submission…':'Sending a new request…';
        const value=await request('phone_response',{message_id:mid,agent_id:initial.agent,conversation_id:cid,
          device_id:id,exchange_id:exchange,version,operation:reply,confirmed:!!confirmation});
        if(!current()||document.hidden||value.device_id!==id||value.exchange_id!==exchange)return;
        if(reply==='view'){
          await displayFile(value,host,exchange,current);
        }else if(reply==='again'&&/^[a-f0-9]{32}$/.test(value.new_id)){
          const target=new URL(link.href);
          target.searchParams.delete('response');target.searchParams.delete('version');
          target.searchParams.set('exchange_id',value.new_id);
          link.href=target.href;link.textContent='View new request';
          host.textContent='Request #'+value.new_id.slice(0,8)+' sent. The original response is still available.';
        }else if(reply==='analyze'&&value.analysis){
          host.replaceChildren(el('strong','Photo analysis'),el('p',value.analysis));
          link.remove();
        }else throw Error('Incomplete response');
        return;
      }
      if(op){
        const label=op==='remind'?'Send one reminder for':'Cancel';
        if(!current()||!window.confirm(label+' request #'+exchange.slice(0,8)+'?')||!current())return;
        const value=await request('phone_followup',{message_id:mid,agent_id:initial.agent,conversation_id:cid,
          device_id:id,exchange_id:exchange,version,operation:op,confirmed:true});
        if(!current()||value.device_id!==id||value.exchange_id!==exchange)return;
        host.textContent=value.answer;
        for(const item of group.querySelectorAll('a[href*="follow="]')){
          const target=new URL(item.href);
          if(op==='remind'&&target.searchParams.get('follow')==='cancel'){
            target.searchParams.set('version',String(value.version));item.href=target.href;
          }else item.remove();
        }
        return;
      }
      await import(assets.health);
      if(!current()||document.hidden)return;
      await window.VP3PhoneAssistanceV1({host,request,id,action,current,resume,saved,remember,
        scope:{message_id:mid,agent_id:initial.agent,conversation_id:cid}});
    }catch(_error){if(current())host.textContent=reply?
      (_error.status===403||_error.status===404?'This response or permission is no longer available.':
       reply==='analyze'?'Analysis is unavailable or still in progress. Reopen the response to check.':
       reply==='again'?'Could not confirm a new request. Reopen the original response to check.':'This attachment could not be verified. Open the request to check.'):op?'Refresh the request to confirm its current status.':'Open Phone Tracking to check this connection.';}
    finally{inFlight.delete(key);link.removeAttribute('aria-busy');}
  }
  async function displayFile(value,host,exchange,current){
    const f=value.file,extensions={'image/jpeg':'jpg','image/png':'png','application/pdf':'pdf','text/plain':'txt'};
    if(!f||!Object.hasOwn(extensions,f.mime)||f.filename!=='vp3-'+exchange.slice(0,12)+'.'+extensions[f.mime]
      ||typeof f.base64!=='string'||f.base64.length>2796204||!Number.isSafeInteger(f.bytes)||f.bytes<1||f.bytes>2097152)
      throw Error('Invalid file');
    const bytes=Uint8Array.from(atob(f.base64),ch=>ch.charCodeAt(0));
    const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),v=>v.toString(16).padStart(2,'0')).join('');
    if(bytes.length!==f.bytes||digest!==f.sha256)throw Error('File mismatch');
    if(!current()||document.hidden)return;
    const photo=value.photo===true&&['image/jpeg','image/png'].includes(f.mime);
    const url=URL.createObjectURL(new Blob([bytes],{type:photo?f.mime:'application/octet-stream'}));
    try{
      if(!photo){
        const download=el('a');download.href=url;download.download=f.filename;
        document.body.append(download);download.click();download.remove();
        host.textContent='Download requested. Open only files you trust.';
        return;
      }
      const image=el('img');image.src=url;image.alt='Submitted photo for request #'+exchange.slice(0,8);
      await image.decode();
      if(!current()||document.hidden)return;
      const close=button('Close photo');
      host.replaceChildren(image,close);
      const hide=()=>{image.removeAttribute('src');image.remove();close.remove();document.removeEventListener('visibilitychange',hide);};
      close.addEventListener('click',hide,{once:true});
      document.addEventListener('visibilitychange',hide,{once:true});
    }finally{setTimeout(()=>URL.revokeObjectURL(url),1000);}
  }
  // Resume read-only checks when the original private turn is restored.
  // No test send or request action may be initiated by a page load.
  if(thread){
    let timer;
    const scan=()=>{
      clearTimeout(timer);
      timer=setTimeout(()=>{
        for(const link of thread.querySelectorAll('.chat-agent-actions > a.chat-agent-action[href*="assist="]')){
          if(!link.parentNode.nextElementSibling?.classList.contains('phone-check-result'))void runInline(link,true);
        }
      },120);
    };
    const reconnect=()=>{
      if(!document.hidden)for(const link of thread.querySelectorAll('.chat-agent-actions > a.chat-agent-action[href*="assist="]'))void runInline(link,true);
    };
    new MutationObserver(scan).observe(thread,{childList:true,subtree:true});
    for(const name of ['pageshow','online'])window.addEventListener(name,reconnect);
    document.addEventListener('visibilitychange',reconnect);
    scan();
  }
  function displayDevice() {
    const version = ++revision;
    const device = devices.find(row => row.id === phones.value);
    settings.replaceChildren();
    healthPanel?.bind(device, !!device);
    if (!device) return;
    const access = device.agent_access, trip = device.owner_location?.trip?.current;
    async function save(action, fields) {
      phones.disabled = refresh.disabled = true;
      settings.querySelectorAll('input').forEach(input => input.disabled = true);
      feedback.textContent = 'Saving…';
      let message;
      try { await request(action,{device_id:device.id,...fields}); message = 'Settings saved for '+device.name+'.'; }
      catch(error) { message = error.message; }
      if (active() && version === revision) await loadPhones(message);
    }
    function preference(label, checked, disabled, change) {
      const field = el('label'), input = el('input');
      input.type = 'checkbox';input.checked = !!checked;input.disabled = disabled;
      field.append(input,document.createTextNode(label));settings.append(field);
      input.addEventListener('change',()=>void change(input.checked));
    }
    if (!access?.notification_eligible) settings.append(el('p','Approve Agent access for this phone to receive private Agent updates.'));
    const alerts = trip?.route_sharing?.eta_alerts;
    if (alerts?.enabled || alerts?.can_enable) preference('Notify this phone about ETA changes on this trip', alerts.enabled, false,
      enabled => save('owner_trip_eta_alerts_set',{trip_ref:trip.trip_ref,route_revision:trip.route_sharing.revision,enabled}));
    settings.append(el('p','Use Account → Notifications on the paired phone to turn push alerts on or off.'));
    const holderLink = el('a','Open notification settings on this device');
    holderLink.href = 'phone-location.php?notification_settings=1';
    holderLink.target = '_blank';
    holderLink.rel = 'noopener';
    settings.append(holderLink);
  }
  async function loadPhones(message = '') {
    const version = ++revision, previous = phones.value;
    phones.disabled = refresh.disabled = true;
    settings.replaceChildren();
    healthPanel?.bind(null,false);
    feedback.textContent = 'Loading phones…';
    try {
      const [result] = await Promise.all([request('state'),import(assets.history),import(assets.health)]);
      if (version !== revision || !active()) return;
      healthPanel ||= window.VP3PhonePushOwnerV1({host:health,request});
      devices = result.devices.filter(d => d.status === 'approved');
      phones.replaceChildren(...devices.map(d => new Option(d.name,d.id)));
      if (devices.some(d => d.id === previous)) phones.value = previous;
      phones.disabled = !devices.length;
      refresh.disabled = false;
      feedback.textContent = message || (devices.length ? '' : 'No approved phones yet. Choose + New phone to connect one.');
      displayDevice();
    } catch(error) {
      if (version !== revision || !active()) return;
      devices = [];
      phones.replaceChildren();
      refresh.disabled = false;
      feedback.textContent = error.message || 'Phone settings could not be loaded. Reload phones to retry.';
    }
  }
  phones.addEventListener('change',()=>{feedback.textContent='';displayDevice();});
  refresh.addEventListener('click',()=>void loadPhones());

  // Use the same list editor and revision checks as Tasks & Lists.
  let listWorkspace;
  listOptions.addEventListener('toggle',() => {
    listWorkspace?.dispose();
    listWorkspace = null;
    if (!listOptions.open || !active()) return;
    const tool = window.VP3TaskWorkspaceV1;
    if (!tool) { listBody.textContent = 'Open Tasks & Lists to change shared-list alerts and quiet hours.'; return; }
    listWorkspace = tool.mount({host:listBody,scope:{owner:String(cfg.userId),agent:Number(cfg.agentId || 0),
      cid:Number(window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.() || 0)},current:()=>active() && listOptions.open,
      listAlertsOnly:true});
  });
  function clear() {
    revision++;
    healthPanel?.bind(null,false);
    listWorkspace?.dispose();listWorkspace=null;listOptions.open=false;
    devices=[];phones.replaceChildren();settings.replaceChildren();feedback.textContent='';
  }
  notifications.addEventListener('toggle',()=>{if (active()) void loadPhones(); else clear();});
  function close() { endPairing();notifications.open=false;clear(); }
  panel.addEventListener('vp3:chat-tools-close',close);
  window.addEventListener('stonefellow:chat-context-changing',close);
  window.addEventListener('vp3:participant-selection-changed',close);
  window.addEventListener('pagehide',close);
  document.addEventListener('visibilitychange',()=>{if(document.hidden) close();});
})();
