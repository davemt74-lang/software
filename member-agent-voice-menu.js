(() => {
  'use strict';
  if (window.__VP3_MEMBER_AGENT_VOICE_MENU__) return;
  window.__VP3_MEMBER_AGENT_VOICE_MENU__ = true;

  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;'
  }[char]));
  const clean = (value, limit = 190) => String(value ?? '').replace(/\s+/g, ' ').trim().slice(0, limit);
  const menu = document.getElementById('chatProfileDropdown');
  if (!menu) return;

  const source = document.querySelector('[data-agent-voice-menu-config]') || document.getElementById('chatSidebar');
  const cfg = {
    userId:Number(source?.dataset.userId || 0),
    agentEndpoint: source?.dataset.agentEndpoint || '/api/user-agent-system-v236.php',
    voiceEndpoint: source?.dataset.voiceEndpoint || '/api/studio-voice-profile.php',
    ttsEndpoint: source?.dataset.ttsEndpoint || '/api/agent-voice-v117.php',
    systemVoiceEndpoint: new URL('agent-voice-settings.php', new URL(source?.dataset.ttsEndpoint || '/api/agent-voice-v117.php',location.href)).href,
    chatSettingsEndpoint: source?.dataset.chatSettingsEndpoint || '/api/chat-settings-v237.php',
    csrf: source?.dataset.csrf || '',
    voiceProfileUrl: source?.dataset.voiceProfileUrl || '/voice-profile.php',
    profileAgentUrl: source?.dataset.profileAgentUrl || '/profile-agent.php',
    accountAgentsUrl: source?.dataset.accountAgentsUrl || '/account.php#agents-data',
    phoneEndpoint: source?.dataset.phoneEndpoint || '/api/phone-cloud-v100.php',
    cartEndpoint: source?.dataset.cartEndpoint || '/api/hardware-store-v1.php',
    storeCartUrl: source?.dataset.storeCartUrl || '/chat.php?hardware_store=1&hardware_store_tab=cart',
    phoneRegisterUrl: source?.dataset.phoneRegisterUrl || '/phone.php'
  };

  const agentVoiceSyncKey = `vp3:agent-voice-sync:${cfg.userId || 0}`;
  const autoGreetSyncKey = `vp3:auto-greet-sync:${cfg.userId || 0}`;
  const autoGreetHelp = 'Start Listen when private Agent Chat opens, with Agent Voice on and microphone access already granted.';

  let agentState = null;
  let voiceState = null;
  let ttsState = null;
  let agentVoiceAllowed = true;
  let agentVoiceEnabled = false;
  let autoGreetAllowed = false;
  let autoGreetEnabled = false;
  let autoGreetRequested = null;
  let selectedAgentId = 0;
  let busy = false;
  let catalogLoaded = false;
  let catalogBusy = false;

  function activeAgents() {
    const rows = Array.isArray(agentState?.agents) ? agentState.agents : [];
    return rows.filter(row => Number(row?.is_active) === 1);
  }

  function selectedAgent() {
    const rows = activeAgents();
    return rows.find(row => Number(row.id) === selectedAgentId)
      || rows.find(row => Number(row.is_default) === 1)
      || rows[0]
      || null;
  }

  function cloneReady() {
    const voice = voiceState?.voice || {};
    return Boolean(voice.has_clone_binding && voice.clone_enabled);
  }

  function cloneLabel() {
    const voice = voiceState?.voice || {};
    if (!cloneReady()) return 'No ElevenLabs clone';
    return voice.clone_verified ? 'ElevenLabs clone ready' : 'ElevenLabs clone pending verification';
  }

  function dashboardMarkup() {
    return `
      <section class="vp3-agent-voice-dashboard" data-vp3-agent-voice-dashboard aria-label="Agent and voice controls">

        <div class="vp3-agent-voice-status" data-vp3-agent-voice-status role="status" aria-live="polite">Loading agent and voice settings…</div>

        <div class="vp3-agent-voice-body" data-vp3-agent-voice-body hidden>
          <label class="vp3-agent-voice-field" data-vp3-agent-selector-wrap hidden>
            <span>Default agent</span>
            <select data-vp3-agent-selector aria-label="Choose agent"></select>
          </label>

          <label class="vp3-agent-voice-field" data-vp3-agent-name-wrap>
            <span>Agent name</span>
            <div class="vp3-agent-name-row">
              <input type="text" maxlength="190" data-vp3-agent-name autocomplete="off" aria-label="Agent name">
              <button type="button" data-vp3-save-agent-name>Save</button>
            </div>
          </label>

          <label class="vp3-agent-voice-field">
            <span>Voice source</span>
            <select data-vp3-agent-voice-source aria-label="Agent voice source">
              <option value="default">VP3 default voice</option>
              <option value="clone">My ElevenLabs voice clone</option>
            </select>
          </label>

          <label class="vp3-agent-voice-field"><span>ElevenLabs system voice</span><select data-vp3-system-voice aria-label="ElevenLabs system voice"><option value="">VP3 configured default</option></select><small data-vp3-system-voice-status role="status"></small></label>
          <div class="vp3-agent-voice-clone-card">
            <div><small>Voice clone</small><strong data-vp3-clone-state>Checking ElevenLabs…</strong><span data-vp3-clone-detail>Your existing Voice Profile remains the source of truth.</span></div>
            <a data-vp3-manage-voice href="${esc(cfg.voiceProfileUrl)}">Manage clone</a>
          </div>
          <div class="vp3-agent-menu-phone-card" data-vp3-agent-phone-card hidden>
            <div><small>Agent phone number</small><strong data-vp3-agent-phone-label></strong><span data-vp3-agent-phone-detail>Calls and texts are managed with your agent.</span></div>
            <a data-vp3-agent-phone-link href="${esc(cfg.phoneRegisterUrl)}">Open phone</a>
          </div>

          <div class="vp3-agent-voice-actions">
            <a href="${esc(cfg.profileAgentUrl)}">Open My Agent</a>
            <a href="${esc(cfg.accountAgentsUrl)}">Agent settings</a>
          </div>
        </div>
      </section>`;
  }

  function installDashboard() {
    menu.classList.add('vp3-agent-voice-menu');
    document.getElementById('chatProfileButton')?.setAttribute('aria-label','User menu');
    menu.querySelector('.chat-profile-links')?.remove();
    const summary = menu.querySelector('.chat-profile-summary');
    const controls = summary?.querySelector('.member-agent-voice-toggles');
    // Adopt legacy server markup or an early Chat control instead of adding a second owner.
    let toggle=summary?.querySelector('[data-agent-voice-toggle]')||menu.querySelector('[data-agent-voice-toggle]');
    if(summary&&!controls&&!toggle){
      summary.insertAdjacentHTML('beforeend','<label class="member-agent-voice-toggle"><span class="member-agent-voice-label">Agent Voice</span><input type="checkbox" data-agent-voice-toggle data-vp3-global-agent-voice aria-label="Agent Voice"><span class="member-agent-voice-switch" aria-hidden="true"><span></span></span></label>');
      toggle=summary.querySelector('[data-agent-voice-toggle]');
    }
    if(toggle){
      toggle.setAttribute('data-vp3-global-agent-voice','');
      const row=toggle.closest('.member-agent-voice-toggle');
      const target=controls||summary;
      if(target&&row&&row.parentNode!==target)target.prepend(row);
    }
    const removeExtras=()=>{
      menu.querySelectorAll('[data-agent-voice-toggle]').forEach(input=>{
        if(input===toggle)return;
        const row=input.closest('.member-agent-voice-toggle,.vp3-agent-voice-toggle-row,label');
        if(row&&row!==menu&&!row.contains(toggle))row.remove();else input.remove();
      });
      menu.querySelectorAll('.vp3-agent-voice-toggle-row').forEach(row=>{if(!row.contains(toggle))row.remove();});
    };
    removeExtras();
    const observer=new MutationObserver(removeExtras);observer.observe(menu,{childList:true,subtree:true});
    window.addEventListener('pagehide',()=>observer.disconnect(),{once:true});
    let dashboard = menu.querySelector('[data-vp3-agent-voice-dashboard]');
    if (!dashboard) {
      menu.insertAdjacentHTML('beforeend', dashboardMarkup());
      dashboard = menu.querySelector('[data-vp3-agent-voice-dashboard]');
    }
    if (!dashboard.querySelector('[data-vp3-agent-phone-card]')) {
      const clone=dashboard.querySelector('.vp3-agent-voice-clone-card');
      clone?.insertAdjacentHTML('afterend',`<div class="vp3-agent-menu-phone-card" data-vp3-agent-phone-card hidden><div><small>Agent phone number</small><strong data-vp3-agent-phone-label></strong><span data-vp3-agent-phone-detail>Calls and texts are managed with your agent.</span></div><a data-vp3-agent-phone-link href="${esc(cfg.phoneRegisterUrl)}">Open phone</a></div>`);
    }
    dashboard.querySelector('.vp3-agent-voice-head')?.remove();
    const phoneCard=dashboard.querySelector('[data-vp3-agent-phone-card]');
    phoneCard?.classList.remove('vp3-agent-phone-card');phoneCard?.classList.add('vp3-agent-menu-phone-card');
    return dashboard;
  }

  const dashboard = installDashboard();
  if (!dashboard) return;
  installMemberTabs(dashboard);

  function installMemberTabs(accountDashboard) {
    let tabs=menu.querySelector('[data-vp3-member-menu-tabs]');
    if(!tabs){
      tabs=document.createElement('div');tabs.className='vp3-member-menu-tabs';tabs.dataset.vp3MemberMenuTabs='';tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','User menu');
      tabs.innerHTML='<button type="button" id="vp3MemberMenuAccountTab" role="tab" aria-controls="vp3MemberMenuAccountPanel" data-vp3-menu-tab="account">Account</button><button type="button" id="vp3MemberMenuCartTab" role="tab" aria-controls="vp3MemberMenuCartPanel" data-vp3-menu-tab="cart">Shopping cart</button>';
      menu.insertBefore(tabs,accountDashboard);
    }
    const panels={};
    for(const [key,name] of [['account','Account'],['cart','Cart']]){
      let panel=menu.querySelector('[data-vp3-menu-panel="'+key+'"]');
      if(!panel){panel=document.createElement('section');panel.className='vp3-member-menu-panel';panel.id='vp3MemberMenu'+name+'Panel';panel.dataset.vp3MenuPanel=key;panel.setAttribute('role','tabpanel');panel.setAttribute('aria-labelledby','vp3MemberMenu'+name+'Tab');panel.tabIndex=0;menu.append(panel);if(key==='account')panel.append(accountDashboard);}
      panels[key]=panel;
    }
    panels.cart.innerHTML='<div class="vp3-member-menu-cart"><p data-vp3-cart-status role="status" aria-live="polite">Choose Shopping cart to load your items.</p><ul data-vp3-cart-items aria-label="Cart items"></ul><p data-vp3-cart-subtotal hidden></p><div class="vp3-member-menu-cart-actions"><button type="button" data-vp3-cart-refresh>Refresh cart</button><a data-vp3-cart-open>Open cart</a></div></div>';
    const status=panels.cart.querySelector('[data-vp3-cart-status]'),items=panels.cart.querySelector('[data-vp3-cart-items]'),subtotal=panels.cart.querySelector('[data-vp3-cart-subtotal]'),refresh=panels.cart.querySelector('[data-vp3-cart-refresh]'),open=panels.cart.querySelector('[data-vp3-cart-open]');
    open.href=cfg.storeCartUrl;
    let selected='account',sequence=0,controller=null,participant=0;
    const ownerCurrent=()=>cfg.userId>0&&Number(source?.dataset.userId||0)===cfg.userId&&(window.STONEFELLOW_CHAT?.userId==null||Number(window.STONEFELLOW_CHAT.userId)===cfg.userId)&&participant===0&&!window.VP3ParticipantContinuity?.selectedContext?.();
    function clearCart(message='Choose Shopping cart to load your items.'){
      sequence++;controller?.abort();controller=null;items.replaceChildren();subtotal.textContent='';subtotal.hidden=true;status.textContent=message;refresh.disabled=false;panels.cart.setAttribute('aria-busy','false');
    }
    async function loadCart(){
      clearCart('Loading your shopping cart…');
      if(menu.hidden||selected!=='cart')return;
      if(!ownerCurrent()){clearCart('Switch back to your own account to view your shopping cart.');return;}
      const request=sequence;controller=new AbortController();const pending=controller,timer=setTimeout(()=>pending.abort(),15000);refresh.disabled=true;panels.cart.setAttribute('aria-busy','true');
      try{
        const headers={'Content-Type':'application/json'};
        if(window.STONEFELLOW_CHAT?.workingAttentionBinding)headers['X-VP3-Working-Attention']=window.STONEFELLOW_CHAT.workingAttentionBinding;
        const data=await json(cfg.cartEndpoint,{method:'POST',headers,signal:controller.signal,body:JSON.stringify({action:'cart_summary',csrf_token:cfg.csrf,owner_id:cfg.userId})});
        if(request!==sequence||menu.hidden||selected!=='cart'||!ownerCurrent())return;
        if(data.owner_id!==cfg.userId||!Array.isArray(data.cart?.items)||data.cart.items.length>30)throw Error('Cart ownership could not be confirmed.');
        const fragment=document.createDocumentFragment();let count=0,total=0,priced=true;
        const money=cents=>new Intl.NumberFormat(undefined,{style:'currency',currency:'USD'}).format(cents/100);
        for(const item of data.cart.items){
          if(!Number.isSafeInteger(item.quantity)||item.quantity<1||item.quantity>99)throw Error('Cart quantity is unavailable.');
          const product=item.product,entry=document.createElement('li'),title=document.createElement('strong'),detail=document.createElement('span');
          title.textContent=typeof product?.title==='string'?product.title:'Item unavailable';count+=item.quantity;
          const valid=product?.currency==='usd'&&Number.isSafeInteger(product.price_cents)&&product.price_cents>0&&Number.isSafeInteger(product.price_cents*item.quantity);
          detail.textContent='Quantity '+item.quantity+' · '+(valid?money(product.price_cents*item.quantity):product?'Quote required':'Review in cart');
          if(valid)total+=product.price_cents*item.quantity;else priced=false;
          entry.append(title,detail);fragment.append(entry);
        }
        items.replaceChildren(fragment);status.textContent=count?count+' item'+(count===1?'':'s')+' in your shopping cart.':'Your shopping cart is empty.';
        open.textContent=count?'Open cart':'Browse VP3 Store';
        if(count&&priced&&Number.isSafeInteger(total)){subtotal.textContent='Items subtotal: '+money(total)+'. Shipping and tax are reviewed in checkout.';subtotal.hidden=false;}
      }catch(error){
        if(request===sequence&&!menu.hidden&&selected==='cart')clearCart(error.name==='AbortError'?'Shopping cart took too long to respond. Refresh to try again.':'Your shopping cart could not be loaded. Refresh or open VP3 Store to check it.');
      }finally{clearTimeout(timer);if(request===sequence){controller=null;refresh.disabled=false;panels.cart.setAttribute('aria-busy','false');}}
    }
    function selectTab(key,focus=false){
      if(!panels[key])return;selected=key;
      for(const button of tabs.querySelectorAll('[data-vp3-menu-tab]')){const active=button.dataset.vp3MenuTab===key;button.setAttribute('aria-selected',String(active));button.tabIndex=active?0:-1;if(active&&focus)button.focus();}
      for(const [name,panel] of Object.entries(panels))panel.hidden=name!==key;
      if(key==='cart')void loadCart();else clearCart();
    }
    tabs.addEventListener('click',event=>{const tab=event.target.closest('[data-vp3-menu-tab]');if(tab&&tabs.contains(tab))selectTab(tab.dataset.vp3MenuTab);});
    tabs.addEventListener('keydown',event=>{if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;event.preventDefault();selectTab(event.key==='Home'?'account':event.key==='End'?'cart':selected==='cart'?'account':'cart',true);});
    refresh.addEventListener('click',()=>void loadCart());open.addEventListener('click',()=>{menu.hidden=true;});
    const observer=new MutationObserver(()=>{if(menu.hidden)clearCart();else if(selected==='cart')void loadCart();});observer.observe(menu,{attributes:true,attributeFilter:['hidden']});
    const invalidate=()=>clearCart('Reopen Shopping cart to check your current account.');
    for(const event of ['stonefellow:logout','stonefellow:session-expired','vp3:participant-selection-changed'])window.addEventListener(event,invalidate);
    window.addEventListener('vp3:participant-task-context',event=>{participant=Number(event.detail?.participant_id)||0;invalidate();});
    document.addEventListener('visibilitychange',()=>{if(document.hidden)clearCart();else if(!menu.hidden&&selected==='cart')void loadCart();});
    window.addEventListener('pagehide',()=>{observer.disconnect();clearCart();},{once:true});selectTab('account');
  }

  const el = {
    status: dashboard.querySelector('[data-vp3-agent-voice-status]'),
    provider: dashboard.querySelector('[data-vp3-voice-provider]'),
    body: dashboard.querySelector('[data-vp3-agent-voice-body]'),
    selectorWrap: dashboard.querySelector('[data-vp3-agent-selector-wrap]'),
    selector: dashboard.querySelector('[data-vp3-agent-selector]'),
    nameWrap: dashboard.querySelector('[data-vp3-agent-name-wrap]'),
    name: dashboard.querySelector('[data-vp3-agent-name]'),
    saveName: dashboard.querySelector('[data-vp3-save-agent-name]'),
    voiceSource: dashboard.querySelector('[data-vp3-agent-voice-source]'),
    cloneState: dashboard.querySelector('[data-vp3-clone-state]'),
    cloneDetail: dashboard.querySelector('[data-vp3-clone-detail]'),
    systemVoice: dashboard.querySelector('[data-vp3-system-voice]'),
    systemVoiceStatus: dashboard.querySelector('[data-vp3-system-voice-status]'),
    agentVoice: menu.querySelector('[data-vp3-global-agent-voice]'),
    autoGreet: menu.querySelector('[data-vp3-agent-auto-greet]'),
    phoneCard: dashboard.querySelector('[data-vp3-agent-phone-card]'),
    phoneLabel: dashboard.querySelector('[data-vp3-agent-phone-label]'),
    phoneDetail: dashboard.querySelector('[data-vp3-agent-phone-detail]'),
    phoneLink: dashboard.querySelector('[data-vp3-agent-phone-link]')
  };
  if (el.autoGreet) el.autoGreet.disabled = true;
  let callingState=null,callingBusy=false,callingRevisionFloor=0;
  const callingRow=document.createElement('label');callingRow.className='vp3-agent-phone-calling';
  const callingToggle=document.createElement('input');callingToggle.type='checkbox';callingToggle.setAttribute('role','switch');callingToggle.setAttribute('aria-label','Browser calling');callingToggle.disabled=true;
  const callingLabel=document.createElement('span');callingLabel.textContent='Browser calling';
  const callingStatus=document.createElement('span');callingStatus.setAttribute('role','status');
  callingRow.append(callingToggle,callingLabel,callingStatus);el.phoneCard?.append(callingRow);
  const callingSyncKey='vp3:browser-calling-sync:'+cfg.userId;
  function broadcastCalling(value){
    const detail={owner_id:cfg.userId,enabled:value.enabled,revision:value.revision};
    try{localStorage.setItem(callingSyncKey,JSON.stringify({...detail,at:Date.now()}));}catch{}
    window.dispatchEvent(new CustomEvent('vp3:browser-calling-changed',{detail}));
  }
  function displayCalling(value){
    const valid=value?.owner_user_id===cfg.userId&&Number.isSafeInteger(value.revision)&&value.revision>=0&&typeof value.enabled==='boolean';
    if(valid&&value.revision<callingRevisionFloor)return;
    callingState=valid?value:null;
    if(callingState)callingRevisionFloor=Math.max(callingRevisionFloor,callingState.revision);
    callingToggle.checked=callingState?.enabled===true;callingToggle.disabled=callingBusy||callingState?.available!==true;
    callingStatus.textContent=callingState?.available===true?(callingState.enabled?'On':'Off'):'Run Database Upgrade';
  }
  callingToggle.addEventListener('change',async()=>{
    if(callingBusy||callingState?.available!==true)return;
    const desired=callingToggle.checked,saved=callingState;callingBusy=true;callingToggle.disabled=true;callingStatus.textContent='Saving…';
    try{
      const data=await json(cfg.phoneEndpoint,{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone-Owner':String(cfg.userId)},body:JSON.stringify({action:'set_browser_calling',csrf_token:cfg.csrf,enabled:desired,revision:saved.revision})});
      if(data.browser_calling?.owner_user_id!==cfg.userId||data.browser_calling.enabled!==desired||!Number.isSafeInteger(data.browser_calling.revision))throw Error('Browser calling could not be confirmed. Reload the menu.');
      callingBusy=false;displayCalling(data.browser_calling);broadcastCalling(data.browser_calling);
    }catch(error){callingBusy=false;displayCalling(saved);callingStatus.textContent=error.message||'Calling could not be saved. Reopen the menu to check.';void loadPhone();}
  });
  function refreshCalling(detail){
    if(Number(detail?.owner_id)!==cfg.userId||typeof detail.enabled!=='boolean'||!Number.isSafeInteger(detail.revision)||detail.revision<callingRevisionFloor)return;
    callingRevisionFloor=detail.revision;if(!callingBusy)void loadPhone();
  }
  window.addEventListener('vp3:browser-calling-changed',event=>refreshCalling(event.detail));
  window.addEventListener('storage',event=>{if(event.key===callingSyncKey)try{refreshCalling(JSON.parse(event.newValue));}catch{}});

  function setStatus(message = '', kind = '') {
    if (!el.status) return;
    el.status.textContent = message;
    el.status.className = `vp3-agent-voice-status${kind ? ` ${kind}` : ''}`;
    el.status.hidden = message === '';
  }

  async function loadPhone() {
    if (!el.phoneCard || !el.phoneLabel || !el.phoneLink) return;
    // Subscription entitlement and pending requests do not expose Phone UI.
    // Hide old server-rendered cards too, including while this request runs.
    el.phoneCard.hidden = true;
    el.phoneLabel.textContent = '';
    if (el.phoneDetail) el.phoneDetail.textContent = '';
    try {
      const data = await json(cfg.phoneEndpoint,{headers:{'X-VP3-Phone-Owner':String(cfg.userId)}});
      const number = data.state?.number;
      const numberId = Number(number?.id);
      if (!number || !Number.isSafeInteger(numberId) || numberId < 1 || !/^\+[1-9][0-9]{7,14}$/.test(String(number.phone_e164 || ''))) return;
      el.phoneLabel.textContent = String(number.phone_e164);
      if (el.phoneDetail) el.phoneDetail.textContent = `${number.agent_name || 'Your agent'} · Assigned phone line`;
      if(!callingBusy)displayCalling(data.state?.browser_calling);
      el.phoneLink.href = cfg.phoneRegisterUrl;
      el.phoneLink.textContent = 'Open phone';
      el.phoneCard.hidden = false;
    } catch (_error) {
      el.phoneCard.hidden = true;callingState=null;callingToggle.checked=false;callingToggle.disabled=true;
    }
  }

  el.phoneLink?.addEventListener('click', event => {
    const workspace = window.VP3PhoneWorkspaceV1;
    if (typeof workspace?.open !== 'function') return;
    event.preventDefault();
    void Promise.resolve().then(() => workspace.open()).catch(() => {
      location.href = cfg.phoneRegisterUrl;
    });
  });

  async function json(url, options = {}) {
    const response = await fetch(url, {credentials:'same-origin', cache:'no-store', ...options});
    const data = await response.json().catch(() => null);
    if (!response.ok || !data?.ok) throw new Error(data?.error || `Request failed (${response.status}).`);
    return data;
  }

  async function post(url, action, payload = {}) {
    if (!cfg.csrf) throw new Error('Your session needs to be refreshed.');
    return json(url, {
      method:'POST',
      headers:{'Content-Type':'application/json'},
      body:JSON.stringify({action, csrf_token:cfg.csrf, ...payload})
    });
  }

  function agentPayload(agent, changes = {}) {
    return {
      id:Number(agent.id || 0),
      display_name:String(changes.display_name ?? agent.display_name ?? ''),
      agent_role:String(agent.agent_role || 'personal'),
      instructions:String(agent.instructions || ''),
      is_default:Object.prototype.hasOwnProperty.call(changes,'is_default') ? Boolean(changes.is_default) : Number(agent.is_default) === 1,
      is_profile_agent:Number(agent.is_profile_agent) === 1,
      is_active:Number(agent.is_active) === 1,
      voice_enabled:Object.prototype.hasOwnProperty.call(changes, 'voice_enabled')
        ? Boolean(changes.voice_enabled)
        : Number(agent.voice_enabled) === 1
    };
  }

  function renderAgents() {
    const rows = activeAgents();
    if (!rows.length) {
      selectedAgentId = 0;
      el.selectorWrap.hidden = false;
      el.selector.innerHTML = '<option disabled selected value="">ob1</option>';
      el.selector.disabled = true;
      el.nameWrap.hidden = true;
      el.voiceSource.disabled = true;
      el.voiceSource.value = 'default';
      setStatus('Use Agent settings to name your agent.', 'info');
      return;
    }

    if (!rows.some(row => Number(row.id) === selectedAgentId)) {
      const preferred = rows.find(row => Number(row.is_default) === 1) || rows[0];
      selectedAgentId = Number(preferred.id || 0);
    }
    const agent = selectedAgent();
    const hasDefault = rows.some(row=>Number(row.is_default)===1);
    el.selector.innerHTML = (hasDefault?'':'<option value="">Choose your default agent</option>') + rows.map(row => `<option value="${Number(row.id)}"${hasDefault && Number(row.id) === selectedAgentId ? ' selected' : ''}>${esc(String(row.display_name || '').trim() || 'ob1')}</option>`).join('');
    el.selectorWrap.hidden = false;
    el.selector.disabled = false;
    if(!hasDefault)el.selector.value='';
    el.nameWrap.hidden = false;
    el.name.value = String(agent?.display_name || '');
    el.voiceSource.disabled = false;
    el.voiceSource.value = Number(agent?.voice_enabled) === 1 ? 'clone' : 'default';
    if (!cloneReady() && el.voiceSource.value === 'clone') el.voiceSource.value = 'default';
  }

  function renderVoice() {
    const ready = cloneReady();
    const runtimeReady = ttsState?.ready === true;
    const runtimeVerified = ttsState?.verified === true;
    const cloneOption = el.voiceSource?.querySelector('option[value="clone"]');
    if (cloneOption) cloneOption.disabled = !ready;
    if (el.provider) {
      el.provider.textContent = runtimeVerified ? 'ElevenLabs Ready' : (runtimeReady ? 'ElevenLabs Configured' : 'ElevenLabs Offline');
      el.provider.dataset.ready = runtimeReady ? '1' : '0';
    }
    if (el.cloneState) el.cloneState.textContent = cloneLabel();
    if (el.cloneDetail) {
      const source = String(ttsState?.voice_source || '');
      const voiceName = clean(ttsState?.voice_name || '', 90);
      if (runtimeReady) {
        el.cloneDetail.textContent = source === 'agent_clone'
          ? `Agent Chat is using your ElevenLabs clone${voiceName ? ` · ${voiceName}` : ''}.`
          : `Agent Chat is using the configured ElevenLabs default voice${voiceName ? ` · ${voiceName}` : ''}.`;
      } else {
        el.cloneDetail.textContent = ready
          ? 'Your clone exists, but Agent Chat cannot currently verify ElevenLabs playback.'
          : 'Record or upload a sample in Voice Profile to create your ElevenLabs clone.';
      }
    }
    if (!ready && el.voiceSource?.value === 'clone') el.voiceSource.value = 'default';
  }

  function renderAgentVoice(enabled) {
    agentVoiceEnabled = agentVoiceAllowed && enabled !== false;
    if (!el.agentVoice) return;
    el.agentVoice.disabled = !agentVoiceAllowed;
    el.agentVoice.checked = agentVoiceEnabled;
  }

  function publishAgentVoice(enabled) {
    if (cfg.userId < 1) return;
    try {
      localStorage.setItem(agentVoiceSyncKey, JSON.stringify({enabled:enabled !== false, at:Date.now()}));
    } catch (_error) {}
  }

  function renderAutoGreet(enabled) {
    autoGreetEnabled = autoGreetAllowed && enabled === true;
    if (!el.autoGreet) return;
    el.autoGreet.disabled = !autoGreetAllowed || autoGreetRequested !== null;
    el.autoGreet.checked = autoGreetRequested ?? autoGreetEnabled;
  }

  function applyAutoGreetSettings(data) {
    const ready = data.agent_auto_greet_ready === true;
    const allowed = data.agent_auto_greet_allowed === true;
    autoGreetAllowed = ready && allowed;
    renderAutoGreet(data.chat?.auto_greet_enabled);
    const label = el.autoGreet?.closest('label');
    if (label) label.title = !allowed ? 'Auto Greet is not available for this account'
      : (!ready ? 'Run Database Upgrade to use Auto Greet' : autoGreetHelp);
  }

  function publishAutoGreet(fromStorage = false) {
    if (!fromStorage && cfg.userId > 0) {
      try { localStorage.setItem(autoGreetSyncKey, JSON.stringify({enabled:autoGreetEnabled, at:Date.now()})); } catch (_error) {}
    }
    if (autoGreetAllowed) publishState();
    notifyAutoGreet(autoGreetEnabled, 'account-menu', fromStorage);
  }

  function notifyAutoGreet(enabled, source, fromStorage = false) {
    if (!enabled && window.STONEFELLOW_CHAT) window.STONEFELLOW_CHAT.autoGreetEnabled = false;
    window.dispatchEvent(new CustomEvent('vp3:agent-auto-greet', {detail:{enabled,source,fromStorage}}));
  }

  function render() {
    renderAgents();
    renderVoice();
    if (el.body) el.body.hidden = false;
    publishState();
    if (!activeAgents().length) return;
    if (!agentVoiceAllowed) {
      setStatus('Agent Voice is not available for this account.', 'info');
      return;
    }
    if (!agentVoiceEnabled) {
      setStatus('Agent Voice is off.', 'info');
      return;
    }
    if (ttsState && ttsState.ready === false) {
      setStatus(clean(ttsState.error || 'ElevenLabs is not ready for Agent Chat.', 240), 'error');
      return;
    }
    setStatus('');
  }

  async function refreshTtsState(showStatus = false) {
    if (!agentVoiceAllowed) {
      ttsState = {ready:false,verified:false,error:'Agent Voice is not available for this account.'};
      renderVoice();
      return false;
    }
    if (!agentVoiceEnabled) {
      ttsState = null;
      renderVoice();
      if (showStatus) setStatus('Agent Voice is off.', 'info');
      return false;
    }
    try {
      const data = await post(cfg.ttsEndpoint, 'warm', {agent:selectedAgentId});
      ttsState = data || {ready:false,verified:false};
      renderVoice();
      if (showStatus) {
        setStatus(ttsState.ready
          ? `ElevenLabs is ready${ttsState.voice_name ? ` · ${clean(ttsState.voice_name,90)}` : ''}.`
          : clean(ttsState.error || 'ElevenLabs is not ready.', 240), ttsState.ready ? 'success' : 'error');
      }
      return ttsState.ready === true;
    } catch (error) {
      ttsState = {ready:false,verified:false,error:error instanceof Error ? error.message : 'ElevenLabs readiness check failed.'};
      renderVoice();
      if (showStatus) setStatus(ttsState.error, 'error');
      return false;
    }
  }

  async function load() {
    const tasks = [
      json(cfg.agentEndpoint).then(data => { agentState = data.state || {}; }),
      json(`${cfg.voiceEndpoint}?action=state`).then(data => { voiceState = data.state || {}; }).catch(() => { voiceState = null; }),
      json(`${cfg.chatSettingsEndpoint}?action=state`).then(data => {
        agentVoiceAllowed=data.agent_voice_allowed!==false;
        const enabled=agentVoiceAllowed&&data.chat?.agent_voice_enabled!==false;
        renderAgentVoice(enabled);
        publishAgentVoice(enabled);
        applyAutoGreetSettings(data);
        if (autoGreetAllowed && data.chat?.auto_greet_enabled === false && window.STONEFELLOW_CHAT?.autoGreetEnabled === true) {
          notifyAutoGreet(false, 'settings-read');
        }
      }).catch(() => { agentVoiceAllowed=false; renderAgentVoice(false); publishAgentVoice(false); })
    ];
    try {
      await Promise.all(tasks);
      renderAgents();
      renderSystemVoice();
      await refreshTtsState(false);
      render();
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'Agent settings could not be loaded.', 'error');
      if (el.body) el.body.hidden = false;
    }
  }

  async function saveAgent(changes, successMessage) {
    const agent = selectedAgent();
    if (!agent || busy) return false;
    busy = true;
    dashboard.dataset.saving = 'true';
    try {
      const data = await post(cfg.agentEndpoint, 'update_agent', agentPayload(agent, changes));
      agentState = data.state || agentState;
      render();
      setStatus(successMessage, 'success');
      return true;
    } catch (error) {
      render();
      setStatus(error instanceof Error ? error.message : 'Agent settings could not be saved.', 'error');
      return false;
    } finally {
      busy = false;
      delete dashboard.dataset.saving;
    }
  }

  function publishState() {
    const agent=activeAgents().find(row=>Number(row.is_default)===1)||null;
    window.VP3_AGENT_PREFERENCE_STATE={ownerKey:String(cfg.userId),enabled:agentVoiceEnabled,allowed:agentVoiceAllowed,autoGreetEnabled,autoGreetAllowed,agent:agent?{id:Number(agent.id),name:String(agent.display_name),role:String(agent.agent_role || '')}:null};
    window.dispatchEvent(new CustomEvent('vp3:agent-preferences',{detail:window.VP3_AGENT_PREFERENCE_STATE}));
  }

  function renderSystemVoice(voices=null) {
    if(!el.systemVoice)return;
    const saved=agentState?.system_voice||{};
    if(voices)el.systemVoice.innerHTML='<option value="">VP3 configured default</option>'+voices.map(v=>`<option value="${esc(v.voice_id)}">${esc(v.name)}</option>`).join('');
    if(saved.voice_id&&!Array.from(el.systemVoice.options).some(o=>o.value===saved.voice_id))el.systemVoice.add(new Option(saved.voice_name||'Saved system voice',saved.voice_id));
    el.systemVoice.value=saved.voice_id||'';
    el.systemVoice.disabled=!agentVoiceAllowed;
  }
  async function loadCatalog(){
    if(catalogLoaded||catalogBusy||!agentVoiceAllowed)return;
    catalogBusy=true;el.systemVoiceStatus.textContent='Loading system voices…';
    try{const data=await json(cfg.systemVoiceEndpoint);agentState.system_voice=data.selected;renderSystemVoice(data.voices||[]);catalogLoaded=true;el.systemVoiceStatus.textContent='Used when Voice source is VP3 default voice.';}
    catch(error){el.systemVoiceStatus.textContent=error.message||'System voices could not be loaded.';}
    finally{catalogBusy=false;}
  }
  document.getElementById('chatProfileButton')?.addEventListener('click',()=>void loadCatalog());
  el.systemVoice?.addEventListener('focus',()=>void loadCatalog());
  el.systemVoice?.addEventListener('change',()=>{
    const id=el.systemVoice.value;el.systemVoice.disabled=true;
    void post(cfg.systemVoiceEndpoint,'save_system_voice',{voice_id:id}).then(async data=>{
      agentState.system_voice=data.selected;renderSystemVoice();
      window.dispatchEvent(new CustomEvent('vp3:system-voice-changed'));
      el.systemVoiceStatus.textContent='System voice saved for your account.';
      await refreshTtsState(false);
    }).catch(error=>{renderSystemVoice();el.systemVoiceStatus.textContent=error.message||'Voice could not be saved.';});
  });

  el.selector?.addEventListener('change', () => {
    const id=Number(el.selector.value||0);if(id<1||busy)return;
    busy=true;el.selector.disabled=true;
    void post(cfg.agentEndpoint,'set_default_agent',{agent_id:id}).then(data=>{
      agentState=data.state||agentState;selectedAgentId=id;render();
      setStatus('Default agent saved. New chats will use this agent.','success');
      return refreshTtsState(false);
    }).catch(error=>{render();setStatus(error.message||'Default agent could not be saved.','error');})
      .finally(()=>{busy=false;el.selector.disabled=false;});
  });

  el.saveName?.addEventListener('click', () => {
    const name = clean(el.name?.value || '');
    if (!name) {
      setStatus('Enter an agent name.', 'error');
      el.name?.focus();
      return;
    }
    void saveAgent({display_name:name}, 'Agent name saved.');
  });

  el.name?.addEventListener('keydown', event => {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    el.saveName?.click();
  });

  el.voiceSource?.addEventListener('change', () => {
    const useClone = el.voiceSource.value === 'clone';
    if (useClone && !cloneReady()) {
      el.voiceSource.value = 'default';
      setStatus('Create your ElevenLabs clone in Voice Profile first.', 'error');
      return;
    }
    void saveAgent({voice_enabled:useClone}, useClone ? 'ElevenLabs clone assigned to this agent.' : 'VP3 default voice selected.').then(() => refreshTtsState(true));
  });

  el.agentVoice?.addEventListener('change', event => {
    event.stopPropagation();
    if(!agentVoiceAllowed){renderAgentVoice(false);return;}
    const requested = Boolean(el.agentVoice.checked);
    el.agentVoice.disabled=true;
    void (async () => {
      try {
        const data = await post(cfg.chatSettingsEndpoint, 'save_agent_voice', {agent_voice_enabled:requested});
        renderAgentVoice(data.chat?.agent_voice_enabled !== false);
        publishState();
        publishAgentVoice(agentVoiceEnabled);
        window.dispatchEvent(new CustomEvent('stonefellow:agent-voice', {detail:{enabled:agentVoiceEnabled,source:'account-menu'}}));
        if (requested) await refreshTtsState(true);
        else { ttsState = null; renderVoice(); setStatus('Agent Voice is off.', 'success'); }
      } catch (error) {
        renderAgentVoice(!requested);
        setStatus(error instanceof Error ? error.message : 'Agent Voice could not be saved.', 'error');
      } finally { el.agentVoice.disabled=!agentVoiceAllowed; }
    })();
  });

  el.autoGreet?.addEventListener('change', async event => {
    event.stopPropagation();
    if (!autoGreetAllowed) { renderAutoGreet(false); return; }
    if (autoGreetRequested !== null) return;
    const requested = el.autoGreet.checked;
    autoGreetRequested = requested;
    renderAutoGreet(autoGreetEnabled);
    // Honor this page's opt-out immediately and broadcast only saved changes.
    if (!requested) notifyAutoGreet(false, 'account-menu');
    try {
      const data = await post(cfg.chatSettingsEndpoint, 'save_auto_greet', {auto_greet_enabled:requested});
      autoGreetRequested = null;
      applyAutoGreetSettings(data);
      publishAutoGreet();
      setStatus(autoGreetEnabled ? 'Auto Greet is on.' : 'Auto Greet is off.', 'success');
    } catch (error) {
      autoGreetRequested = null;
      renderAutoGreet(autoGreetEnabled);
      const message = error instanceof Error ? error.message : 'Auto Greet could not be saved.';
      setStatus(!requested && autoGreetEnabled ? `${message} Auto Greet is paused for this page.` : message, 'error');
    }
  });

  window.addEventListener('stonefellow:agent-voice', event => { const enabled=event.detail?.enabled !== false; renderAgentVoice(enabled); if(!event.detail?.fromStorage)publishAgentVoice(enabled); publishState(); });
  window.addEventListener('storage', event => {
    if (event.key === autoGreetSyncKey && event.newValue) {
      try {
        const enabled = JSON.parse(event.newValue)?.enabled;
        // A saved opt-out also cancels pending page-load capture before the settings read returns.
        if (enabled === false || (autoGreetAllowed && enabled === true)) {
          renderAutoGreet(enabled);
          publishAutoGreet(true);
        }
      } catch (_error) {}
      return;
    }
    if (event.key !== agentVoiceSyncKey || !event.newValue) return;
    try { const sync=JSON.parse(event.newValue); renderAgentVoice(sync?.enabled !== false); publishState(); if(sync?.enabled===false)window.dispatchEvent(new CustomEvent('stonefellow:agent-voice',{detail:{enabled:false,fromStorage:true}})); } catch (_error) {}
  });
  void load();
  void loadPhone();
})();
