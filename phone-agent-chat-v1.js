'use strict';

window.VP3PhoneAgentChat = function (request, apps) {
  const get = id => document.getElementById('phone-' + id);
  const dock = get('dock'), chat = get('chat'), transcript = get('chat-turns');
  const form = get('chat-form'), input = get('chat-input'), send = get('chat-send');
  const toggle = get('apps-toggle'), menu = get('apps'), notice = get('chat-status');
  const main = get('location');
  const history = get('chat-history'), empty = get('chat-empty'), tabs = get('tabs');
  const connection = get('connection'), info = get('info'), connectionTab = get('tab-connection'), chatTab = get('tab-chat'), infoTab = get('tab-info');
  const agent = get('agent'), agentTab = get('tab-agent'), agentUnread = get('agent-unread');
  const home=get('home'),requests=get('requests');
  const editor=get('editor'),editorTab=get('tab-editor'),cameraEditor=get('camera-editor');
  const locationPanel=get('location-page'),locationTab=get('tab-location');
  const tabItems = [['home',get('tab-home'),home],['chat',chatTab,chat],['agent',agentTab,agent],['requests',get('tab-requests'),requests],['lists',get('tab-lists'),get('lists')],['transcriptions',get('tab-transcriptions'),get('transcriptions')],['files',get('tab-files'),get('files')],['studio',get('tab-studio'),get('studio')],['location',locationTab,locationPanel],['editor',editorTab,editor],['connection',connectionTab,connection],
    ...(!home&&infoTab?.getAttribute('role')==='tab'?[['info',infoTab,info]]:[])].filter(([,tab,panel])=>tab&&panel);
  let selectedTab = 'connection';
  const launchParams = new URL(location.href).searchParams;
  let pushLandingPending = ['push_event','notification_settings','receive'].some(key=>launchParams.has(key));
  let agentEnabled = false, navigated = false, navigationVersion = 0;
  let editorEnabled = false;
  let deviceId = null, online = false, generation = 0, nextPoll = 0, polling = false;
  let phoneName = 'You', ownerName = 'Owner';
  let turns = [], outgoing = null, sending = false, lastTranscript = '';
  let followReplies = true;
  let notificationRequest = null, focusNotification = false;

  function sizeViewport() {
    const viewport = window.visualViewport;
    if (deviceId && viewport?.scale === 1 && viewport.height > 0) {
      main.style.setProperty('--phone-viewport-height',viewport.height + 'px');
    } else {
      main.style.removeProperty('--phone-viewport-height');
    }
  }
  function selectTab(view) {
    if(!tabItems.some(([key])=>key===view)&&view!=='info')view='connection';
    if(['home','requests','lists','transcriptions','location','files','studio'].includes(view)&&!deviceId)view='connection';
    if(view==='chat'&&!deviceId)view='connection';
    if(view==='agent'&&!deviceId)view='connection';
    if(view==='editor'&&(!deviceId||!editorEnabled))view=deviceId?'chat':'connection';
    if(view!=='chat'){notificationRequest=null;focusNotification=false;}
    selectedTab=view;
    for(const [key,tab,panel] of tabItems){
      const active=key===view;panel.hidden=!active;
      if(tab.getAttribute('role')==='tab'){tab.setAttribute('aria-selected',String(active));tab.tabIndex=active?0:-1;}
      else tab.setAttribute('aria-expanded',String(active));
    }
    if(home&&!tabs.hidden&&!tabs.querySelector('[aria-selected="true"]'))get('tab-home').tabIndex=0;
    info.hidden=view!=='info';
    if(deviceId)main.dataset.tab=view;
    else delete main.dataset.tab;
    form.hidden=view!=='chat';
    dock.hidden=!deviceId||view!=='chat';
    closeApps();
    sizeViewport();
    if(view==='chat'){
      if(followReplies)history.scrollTop=history.scrollHeight;
      nextPoll=0;void refresh();
    }else if(view==='connection')connection.scrollTop=0;
    else if(view==='location'&&locationPanel)locationPanel.scrollTop=0;
    else if(view==='info')info.scrollTop=0;
    apps.onTabChange?.(view);
  }
  async function navigateTab(view,{focus=false}={}){
    const version=++navigationVersion;
    if(selectedTab==='agent'&&view!=='agent'&&(await apps.leaveAgent?.())===false)return false;
    if(version!==navigationVersion||view==='agent'&&!deviceId)return false;
    navigated=true;selectTab(view);
    if(focus)tabItems.find(([key])=>key===selectedTab)?.[1].focus({preventScroll:true});
    return true;
  }
  for(const [key,tab] of tabItems)tab.addEventListener('click',()=>void navigateTab(key));
  async function openGuide(){if(await navigateTab('info'))get('info-title').focus({preventScroll:true});}
  if(infoTab&&!tabItems.some(([key])=>key==='info'))infoTab.addEventListener('click',openGuide);
  get('setup-guide').addEventListener('click',openGuide);
  get('info-back').addEventListener('click',async()=>{
    if(await navigateTab(deviceId&&home?'home':'connection'))(deviceId?get('tab-home')||connectionTab:get('setup-guide')).focus({preventScroll:true});
  });
  tabs.addEventListener('keydown',event=>{
    if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
    event.preventDefault();
    const visible=Array.from(tabs.querySelectorAll('[role="tab"]:not([hidden])'),button=>tabItems.find(([,tab])=>tab===button)).filter(Boolean);
    if(!visible.length)return;
    let index=visible.findIndex(([,tab])=>tab===event.target);
    if(index<0)index=visible.findIndex(([key])=>key===selectedTab);
    const next=event.key==='Home'?0:event.key==='End'?visible.length-1:(index+(event.key==='ArrowRight'?1:-1)+visible.length)%visible.length;
    void navigateTab(visible[next][0],{focus:true});
  });
  history.addEventListener('scroll', () => {
    if (!chat.hidden) followReplies = history.scrollHeight - history.clientHeight - history.scrollTop < 96;
  });
  window.visualViewport?.addEventListener('resize',sizeViewport);

  const reload=get('chat-reload');
  let loaded=false;
  reload?.addEventListener('click',()=>{nextPoll=0;void refresh();});
  function status(message,retry=false) {
    if(reload)reload.hidden=!retry;
    if (notice.textContent !== message) notice.textContent = message;
    notice.hidden = !message;
  }
  function chatFailure(error) {
    if (error?.status === 503 && error.code === 'upgrade_required') {
      return 'Chat needs a VP3 database upgrade. Ask the account owner to run upgrade.php, then retry.';
    }
    if(error?.code==='main_feed_required')return 'The owner needs to create a private Chat using + in VP3 before this phone can send messages.';
    if(error?.code==='chat_unavailable')return 'The original conversation is unavailable. Ask the owner to check Main Feed in VP3.';
    if(error?.code==='connection_changed')return 'Phone approval has changed. Check this phone in Phone Tracking.';
    if(error?.code==='unexpected_response')return 'The server did not return a VP3 Chat response (HTTP '+error.status+'). Try reloading messages.';
    switch (error?.status) {
      case 401: case 419: return 'Your phone session changed. Check the connection before retrying.';
      case 403: case 404: return 'Chat access is unavailable. Ask the account owner to check this phone and its conversation.';
      case 409: return 'The phone message or connection changed. Check the connection before retrying.';
      case 400: case 413: case 415: case 422: return 'The server rejected the message request. Check the connection and message.';
      case 429: return 'Chat is temporarily rate limited. Try again shortly.';
      case 503: return 'Chat is temporarily unavailable. Ask the account owner to check the VP3 server and database.';
      default: return '';
    }
  }
  function controls() {
    send.disabled = !deviceId || !online || sending || !!outgoing || !input.value.trim();
  }
  function closeApps(restoreFocus = false) {
    menu.hidden = true;
    apps.meals?.sync();
    toggle.setAttribute('aria-expanded','false');
    if (restoreFocus) toggle.focus();
  }
  toggle.addEventListener('click', () => {
    if (!menu.hidden) { closeApps(true); return; }
    menu.hidden = false;
    toggle.setAttribute('aria-expanded','true');
    apps.meals?.sync();
    get('app-camera').focus();
  });
  for (const [id,open] of [['app-camera',apps.camera],['app-save-place',apps.savePlace]]) {
    get(id).addEventListener('click', () => { closeApps(true); open(); });
  }
  get('share-open')?.addEventListener('click', () => closeApps(true));
  document.addEventListener('pointerdown', event => {
    if (!menu.hidden && !menu.contains(event.target) && !toggle.contains(event.target)) closeApps();
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !menu.hidden) { event.preventDefault(); closeApps(true); }
  });
  dock.addEventListener('focusout', event => {
    if (event.relatedTarget && !dock.contains(event.relatedTarget)) closeApps();
  });

  function bubble(author,text,mine) {
    const container = document.createElement('div');
    container.className = mine ? 'phone-bubble mine' : 'phone-bubble';
    const name = document.createElement('small'), body = document.createElement('p');
    name.textContent = author;
    body.dir = 'auto';
    body.textContent = text;
    container.append(name,body);
    return container;
  }
  function render() {
    const visible = turns.slice();
    if (outgoing && !visible.some(t => t.request_id === outgoing.request_id)) visible.push(outgoing);
    const signature = JSON.stringify([loaded,visible,online,sending,phoneName,ownerName]);
    if (signature === lastTranscript) return;
    lastTranscript = signature;
    const keepBottom = !chat.hidden && followReplies;
    const retained = new Set();
    const existing = new Map(Array.from(transcript.children, n => [n.dataset.request,n]));
    let previous = null;
    for (const turn of visible) {
      const id = turn.request_id;
      retained.add(id);
      const retryable = turn.state === 'failed' || turn.state === 'unconfirmed';
      const key = JSON.stringify([turn,phoneName,ownerName,retryable && (sending || !online || !!outgoing && outgoing.request_id !== id)]);
      let row = existing.get(id);
      if (!row) {
        row = document.createElement('div');
        row.className = 'phone-turn';
        row.dataset.request = id;
      }
      const next = previous ? previous.nextElementSibling : transcript.firstElementChild;
      if (next !== row) transcript.insertBefore(row,next);
      previous = row;
      if (row.dataset.render === key) continue;
      row.dataset.render = key;
      const user = bubble(phoneName,turn.message,true);
      const replied = turn.state === 'replied';
      const text = replied ? turn.reply :
        turn.state === 'awaiting_owner' ? 'Sent. Waiting for the owner to reply.' :
        turn.state === 'failed' ? (turn.failure_message || 'The agent could not reply.') :
        turn.state === 'unconfirmed' ? (turn.failure_message || 'Delivery could not be confirmed.') :
        outgoing?.request_id === id ? 'Sending…' : 'Waiting for a reply…';
      const reply = bubble(replied ? (turn.reply_author === 'owner' ? ownerName : 'Agent') : 'Message status',text,false);
      if (retryable) {
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'phone-chat-retry';
        retry.textContent = turn.state === 'failed' ? 'Retry reply' : 'Retry delivery';
        retry.disabled = sending || !online || (!!outgoing && outgoing.request_id !== id);
        retry.addEventListener('click', () => sendTurn(turn));
        reply.append(retry);
      }
      if (turn.owner_only === true) row.replaceChildren(reply);
      else row.replaceChildren(user,reply);
      if (replied && turn.reply_author !== 'owner' && turn.owner_reply) {
        row.append(bubble(ownerName,turn.owner_reply,false));
      }
    }
    for (const [id,row] of existing) if (!retained.has(id)) row.remove();
    empty.hidden = !loaded || visible.length > 0;
    if (keepBottom) history.scrollTop = history.scrollHeight;
    if(focusNotification&&notificationRequest&&!chat.hidden){
      const target=Array.from(transcript.children).find(row=>row.dataset.request===notificationRequest);
      if(target){target.tabIndex=-1;target.focus({preventScroll:true});target.scrollIntoView({block:'center'});focusNotification=false;followReplies=false;}
    }
  }
  function accept(result) {
    if (!Array.isArray(result.turns)) throw new Error('Missing chat response');
    loaded=true;
    turns = result.turns;
    if(!chat.hidden&&!document.hidden&&deviceId)apps.onMessages?.(deviceId,turns);
    if (outgoing && turns.some(t => t.request_id === outgoing.request_id)) outgoing = null;
    controls();
    render();
  }
  async function refresh() {
    if (!deviceId || !online || chat.hidden || document.hidden || polling || sending || Date.now() < nextPoll) return;
    const version = generation;
    polling = true;
    if(!loaded&&!outgoing)status('Loading messages…');
    if(reload)reload.disabled=true;
    nextPoll = Date.now() + (outgoing || turns.some(t => t.state === 'pending' || t.state === 'awaiting_owner') ? 3000 : 12000);
    try {
      const result = await request('chat_status',{device_id:deviceId,...(notificationRequest?{focus_request_id:notificationRequest}:{})});
      if (generation !== version) return;
      accept(result);
      if (online) status('');
    } catch (error) {
      if (generation === version && online) {
        if(error.name==='AbortError'){nextPoll=0;return;}
        if([401,403,404,419].includes(error.status)&&error.code!=='unexpected_response'){
          turns=[];loaded=false;render();
        }
        status(chatFailure(error) || 'Could not refresh Chat. Check your connection.',true);
      }
    } finally {
      if (generation === version) { polling = false;if(reload)reload.disabled=false; }
    }
  }
  async function sendTurn(turn) {
    if (!deviceId || !online || sending || (outgoing && outgoing.request_id !== turn.request_id)) return;
    const version = ++generation;
    polling = false;
    sending = true;
    outgoing = {request_id:turn.request_id,message:turn.message,state:'pending',reply:null};
    turns = turns.filter(t => t.request_id !== turn.request_id);
    status('');
    controls();
    render();
    followReplies = true;
    history.scrollTop = history.scrollHeight;
    try {
      const result = await request('chat_send',{device_id:deviceId,request_id:turn.request_id,message:turn.message});
      if (generation !== version) return;
      accept(result);
      if (outgoing) outgoing.state = 'unconfirmed';
    } catch (error) {
      if (generation !== version) return;
      if (outgoing) {
        outgoing.state = 'unconfirmed';
        outgoing.failure_message = chatFailure(error) || 'Delivery could not be confirmed. Check your connection and retry.';
      }
    } finally {
      if (generation === version) {
        sending = false;
        nextPoll = 0;
        controls();
        render();
        if (outgoing) void refresh();
      }
    }
  }
  input.addEventListener('input', controls);
  form.addEventListener('submit', event => {
    event.preventDefault();
    const message = input.value.trim();
    if (!message || send.disabled) return;
    if (new TextEncoder().encode(message).length > 3000) {
      status('Shorten your message and try again.');
      return;
    }
    // Use an opaque request ID to make a retry safe after an interrupted response.
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, value => value.toString(16).padStart(2,'0')).join('');
    const id = [hex.slice(0,8),hex.slice(8,12),hex.slice(12,16),hex.slice(16,20),hex.slice(20)].join('-');
    input.value = '';
    void sendTurn({request_id:id,message});
    if (chat.hidden) selectTab('chat');
    else closeApps();
  });
  function bind(id,reachable,registeredName,accountName) {
    phoneName = id && registeredName?.trim() || 'You';
    ownerName = id && accountName?.trim() || 'Owner';
    const changed = id !== deviceId;
    const reconnected = reachable && !online;
    if (changed) {
      generation++;
      navigationVersion++;navigated=false;agentEnabled=false;editorEnabled=false;
      if(editorTab)editorTab.hidden=true;
      if(cameraEditor)cameraEditor.hidden=true;
      if(agentTab)agentTab.hidden=true;
      if(agentUnread){agentUnread.hidden=true;agentUnread.textContent='';}
      delete main.dataset.agentReady;
      deviceId = id;
      notificationRequest=null;focusNotification=false;
      loaded=false;
      turns = [];
      outgoing = null;
      sending = polling = false;
      followReplies = true;
      input.value = '';
      transcript.replaceChildren();
      empty.hidden = false;
      tabs.hidden = !id;
      if(agentTab)agentTab.hidden=!id;
      if(connectionTab.getAttribute('role')!=='tab')connectionTab.hidden=!id;
      dock.hidden = !id;
      if (id) connection.setAttribute('role','tabpanel');
      else connection.removeAttribute('role');
      connection.setAttribute('aria-labelledby',id ? connectionTab.id : 'phone-label');
      info.setAttribute('role',home?'region':id?'tabpanel':'region');info.setAttribute('aria-labelledby',home?'phone-info-title':id?infoTab.id:'phone-info-title');
      get('setup-help').hidden=Boolean(id);
      // Resolve notification targets before Chat landing can load a transcript.
      const launchChat = !pushLandingPending && apps.launchChat?.();
      selectTab(id?(launchChat?'chat':home?'home':'connection'):'connection');
      if(id)pushLandingPending=false;
      lastTranscript = '';
      status('');
    }
    online = reachable;
    if (!id) return;
    get('app-camera').disabled = !online;
    if (!online) status(navigator.onLine===false?'Offline. Reconnect to send a message.':'Reconnecting to VP3…');
    else if (reconnected) status('');
    if (changed || reconnected) nextPoll = 0;
    controls();
    render();
    void refresh();
  }
  window.addEventListener('pagehide', () => bind(null,false));
  function openNotification(requestId){
    if(!deviceId||!online||typeof requestId!=='string'||!/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/.test(requestId))return;
    notificationRequest=requestId;focusNotification=true;lastTranscript='';followReplies=false;
    void navigateTab('chat').then(opened=>{if(opened)render();});
  }
  function setAgent({enabled=false,unread=0,countsComplete=true,defaultView=false}={}){
    agentEnabled=enabled===true&&Boolean(deviceId)&&Boolean(agentTab);
    if(agentTab){agentTab.hidden=!deviceId;agentTab.setAttribute('aria-label',unread>0?'Inbox, '+(countsComplete?'':'at least ')+unread+' new '+(unread===1?'canvas':'canvases'):'Inbox');}
    if(agentUnread){agentUnread.hidden=!agentEnabled||!Number.isSafeInteger(unread)||unread<1;agentUnread.textContent=unread>99?'99+':String(unread)+(countsComplete?'':'+');}
    if(agentEnabled)main.dataset.agentReady='true';else delete main.dataset.agentReady;
    if(!deviceId&&selectedTab==='agent'){navigationVersion++;selectTab('connection');}
    else if(!home&&agentEnabled&&defaultView&&!navigated&&['home','connection'].includes(selectedTab))selectTab('agent');
  }
  function setEditor({enabled=false}={}){
    editorEnabled=enabled===true&&Boolean(deviceId)&&Boolean(editorTab);
    if(editorTab)editorTab.hidden=!editorEnabled;
    if(cameraEditor)cameraEditor.hidden=!editorEnabled;
    if(!editorEnabled&&selectedTab==='editor'){navigationVersion++;selectTab(deviceId?'chat':'connection');}
  }
  return {bind,setAgent,setEditor,selectedTab:()=>selectedTab,openEditor:()=>navigateTab('editor'),openAgent:()=>navigateTab('agent'),openInfo:openGuide,
    openHome:()=>navigateTab(home?'home':'connection'),openLists:()=>navigateTab('lists'),openRequests:()=>navigateTab(requests?'requests':'connection'),
    openLocation:()=>navigateTab(locationPanel?'location':'connection'),openChat:()=>navigateTab('chat'),openConnection:()=>navigateTab('connection'),openNotification};
};
