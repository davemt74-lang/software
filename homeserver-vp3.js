(function(){
  'use strict';
  const button=document.getElementById('vp3HomeServerStatus');
  const modal=document.getElementById('vp3HomeServerModal');
  if(!button||!modal)return;
  const api=String(button.dataset.statusUrl||'');
  const healthApi=String(button.dataset.healthUrl||'');
  const owner=String(button.dataset.healthOwner||'');
  const healthRefresh=document.getElementById('vp3HealthRefresh');
  const detailFields=modal.querySelectorAll('[data-home-detail]');
  const csrf=String(button.dataset.csrf||'');
  const closeButton=document.getElementById('vp3HomeServerClose');
  const backdrop=modal.querySelector('[data-homeserver-close]');
  const refreshButton=document.getElementById('vp3HomeServerRefresh');
  const disconnectButton=document.getElementById('vp3HomeServerDisconnect');
  const updateButton=document.getElementById('vp3HomeServerDownload');
  const policySummary=document.getElementById('vp3HomeServerPolicySummary');
  const policyList=document.getElementById('vp3HomeServerPolicies');
  let status=null;
  let busy=false;
  let activeRead=null;
  let lastCheck=0;
  const sameOwner=()=>owner!==''&&String(globalThis.STONEFELLOW_CHAT?.userId??owner)===owner;
  let previousOverflow='';
  let previousFocus=null;

  const policyLabels={
    read_only:'Read only',
    safe_automatic:'Safe automatic',
    approval_required:'Approval required',
    sensitive_high_impact:'Sensitive / high-impact'
  };
  const policyReasons={
    unpaired:'Pair HomeServer to view this VP3 app’s effective tool permissions.',
    offline:'Waiting for recent HomeServer contact.',
    unsupported:'Update HomeServer to a build with Agent action-policy support.',
    credentials_unavailable:'HomeServer policy credentials are unavailable.',
    remote_unavailable:'HomeServer policy could not be read through the VP3 HTTPS connection.',
    invalid_response:'HomeServer returned an unsupported policy response.'
  };

  const text=(id,value)=>{const el=document.getElementById(id);if(el)el.textContent=value==null||value===''?'—':String(value)};
  const show=(id,visible)=>{const el=document.getElementById(id);if(el)el.hidden=!visible};
  const fmtDate=value=>{if(!value)return 'Never';const raw=String(value);const normalized=raw.includes('T')?raw:(raw.replace(' ','T')+'Z');const d=new Date(normalized);return Number.isNaN(d.getTime())?raw:d.toLocaleString()};
  const focusable=()=>[...modal.querySelectorAll('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])')].filter(el=>!el.hidden&&el.offsetParent!==null);
  const setBusy=value=>{busy=Boolean(value);[refreshButton,disconnectButton,healthRefresh].filter(Boolean).forEach(el=>{el.disabled=busy;el.setAttribute('aria-busy',busy?'true':'false')})};

  function policyBadge(mode){
    const badge=document.createElement('span');
    badge.className='agent-policy-badge';
    badge.dataset.policy=String(mode||'');
    badge.textContent=policyLabels[mode]||'Policy unavailable';
    return badge;
  }

  function renderPolicy(policy){
    if(!policySummary||!policyList)return;
    policySummary.replaceChildren();
    policyList.replaceChildren();
    if(!policy||policy.available!==true){
      const summary=document.createElement('span');
      summary.textContent='Policy unavailable';
      policySummary.appendChild(summary);
      const empty=document.createElement('div');
      empty.className='agent-policy-empty';
      empty.textContent=policyReasons[String(policy&&policy.reason||'')]||'Effective HomeServer tool policy is not available.';
      policyList.appendChild(empty);
      return;
    }

    const counts=policy.counts&&typeof policy.counts==='object'?policy.counts:{};
    [
      ['safe_automatic','Automatic'],
      ['approval_required','Approval'],
      ['read_only','Read only'],
      ['sensitive_high_impact','Local-only']
    ].forEach(([key,label])=>{
      const chip=document.createElement('span');
      const strong=document.createElement('strong');
      strong.textContent=Number(counts[key]||0).toLocaleString();
      chip.append(strong,document.createTextNode(` ${label}`));
      policySummary.appendChild(chip);
    });

    const tools=Array.isArray(policy.tools)?policy.tools:[];
    tools.forEach(tool=>{
      const row=document.createElement('div');
      row.className='agent-policy-tool';
      const copy=document.createElement('div');
      copy.className='agent-policy-tool-copy';
      const name=document.createElement('strong');
      name.textContent=String(tool.name||tool.key||'HomeServer tool');
      const meta=document.createElement('small');
      meta.textContent=String(tool.key||'');
      if(tool.inherited){
        const inherited=document.createElement('span');
        inherited.className='agent-policy-inherited';
        inherited.textContent=' · default';
        meta.appendChild(inherited);
      }
      copy.append(name,meta);
      row.append(copy,policyBadge(String(tool.policy_mode||'')));
      policyList.appendChild(row);
    });
    if(!tools.length){
      const empty=document.createElement('div');
      empty.className='agent-policy-empty';
      empty.textContent='HomeServer reported policy support but no tools are currently available to VP3.';
      policyList.appendChild(empty);
    }
    const note=document.createElement('div');
    note.className='agent-policy-note';
    note.textContent='Changes to these rules are made in the local HomeServer Control Center. VP3 cannot elevate its own authority.';
    policyList.appendChild(note);
  }

  function clearDetails(clearDownload=true){
    detailFields.forEach(field=>{field.hidden=true;});
    ['vp3HomeServerCompute','vp3HomeServerProvider','vp3HomeServerModel'].forEach(id=>text(id,'—'));
    document.getElementById('vp3HomeServerCapabilities')?.replaceChildren();
    document.getElementById('vp3HomeServerPolicies')?.replaceChildren();
    policySummary?.replaceChildren();
    if(clearDownload&&updateButton){updateButton.hidden=true;updateButton.href='#';}
  }

  const model=globalThis.VP3HomeServerStatusR7;
  const observation=model?.watch(view=>{
    const online=view.online;
    text('vp3HealthContact',online?'Recent HomeServer contact. This check covers the connection only.':
      view.saved===true?'Contact is uncertain. A missed heartbeat cannot identify a drive failure.':
      view.saved===false?'No active HomeServer connection.':'Contact could not be verified.');
    const update=online&&status?.update_available;
    const state=update?'update':online?'connected':view.saved?'uncertain':view.saved===false?'unpaired':'error';
    const summary=[view.identity,view.state,update?'Update available':''].filter(Boolean).join(' · ');
    button.dataset.state=state;
    button.title='HomeServer · '+summary;
    button.setAttribute('aria-label',button.title);
    text('vp3HomeServerSummaryTitle',summary);
    text('vp3HomeServerSummaryDetail',view.blocker==='None reported'?'Recent HomeServer contact confirmed.':view.blocker);
    const card=document.getElementById('vp3HomeServerSummary');
    if(card)card.dataset.state=state;
    text('vp3HomeServerSaved',view.identity);
    text('vp3HomeServerAvailability',view.state);
    text('vp3HomeServerReadiness',view.capabilities);
    text('vp3HomeServerVerified',view.verified);
    text('vp3HomeServerBlocker',view.blocker);
    text('vp3HomeServerRelay',status?.transport==='vp3_https'?'VP3 HTTPS Relay':status?.relay_configured?'Custom relay':'Unknown');
    text('vp3HomeServerLastSeen',view.contact==='Unverified'?view.contact:fmtDate(status?.last_seen_at));
    text('vp3HomeServerInstalled',view.installed);
    text('vp3HomeServerUpdate',view.update);
    text('vp3HomeServerBrain',online&&status?.agent_brain_ready?view.capabilities:'Unverified');
    show('vp3HomeServerConnectPanel',view.saved===false&&view.state==='Not paired');
    if(disconnectButton)disconnectButton.hidden=view.saved!==true;
    if(!online)clearDetails(!view.saved);
    // Only display fields leave this component. Keep raw status and policy local.
    button.dispatchEvent(new CustomEvent('vp3:home-contact-r7',{detail:view}));
  });

  function render(data,failed=false,contactOnly=false){
    status=data||{};
    const view=observation?.observe(failed?null:status,failed);
    const connected=view?.online===true;
    const update=Boolean(status.update_available);
    const latest=status.latest_release||null;
    text('vp3HomeServerLatest',latest&&latest.version?'v'+latest.version:contactOnly?'Unverified':'No published release');
    if(contactOnly){
      show('vp3HomeServerError',failed);
      text('vp3HomeServerError',failed?'Cloud contact check unavailable. Try again.':'');
      return connected;
    }
    const inference=status.inference||{};
    text('vp3HomeServerCompute',inference.compute_source||(connected&&status.paired?'vp3_cloud':'—'));
    text('vp3HomeServerProvider',inference.selected_provider||(connected&&status.paired?'VP3 Cloud':'—'));
    text('vp3HomeServerModel',inference.model||'—');
    const caps=document.getElementById('vp3HomeServerCapabilities');
    if(caps){caps.replaceChildren();(Array.isArray(status.capabilities)?status.capabilities:[]).slice(0,40).forEach(cap=>{const span=document.createElement('span');span.className='vp3-homeserver-capability';span.textContent=String(cap);caps.appendChild(span)});if(!caps.children.length){const span=document.createElement('span');span.className='vp3-homeserver-capability';span.textContent='No capabilities reported';caps.appendChild(span)}}
    const message=failed?'Status check failed. Refresh to try again.':view?.saved&&!connected?'':status.error;
    show('vp3HomeServerError',Boolean(message));text('vp3HomeServerError',message||'');
    if(updateButton){const file=latest&&(latest.installer||latest.portable);updateButton.hidden=!file;updateButton.href=file&&file.url?file.url:'#';updateButton.textContent=update?'Download Update':'Download HomeServer'}
    return connected;
  }

  async function parse(response){let data={};try{data=await response.json()}catch(_){throw new Error('VP3 returned an invalid HomeServer response.')}if(!response.ok||data.ok===false)throw Object.assign(new Error(data.error||`HomeServer request failed (${response.status})`),{data});return data}
  function statusUrl(force,includePolicy){
    const params=new URLSearchParams();
    if(force)params.set('refresh','1');
    if(includePolicy)params.set('policy','1');
    const query=params.toString();
    return api+(query?`?${query}`:'');
  }
  function resetHealth(){
    activeRead?.abort();
    lastCheck=0;
    observation?.stop();
    text('vp3HealthChecked','Unknown');
    text('vp3HealthResponse','Unknown');
    render(null,true,true);
  }
  // Poll only recorded Cloud contact, including while the modal is open.
  // A missing health route must never fall back to live reconciliation.
  async function load(force,includePolicy,automatic=false){
    if(busy||(automatic&&activeRead))return;
    if(!sameOwner()||!healthApi){resetHealth();return;}
    // Let an explicit check overtake a background request waiting for a
    // Chat startup slot. Its eventual rejection cannot clear the new result.
    activeRead?.abort();
    if(!automatic)setBusy(true);
    const request=activeRead=new AbortController();
    const timer=setTimeout(()=>request.abort(),includePolicy?30000:8500);
    const headers={Accept:'application/json'};
    if(!includePolicy)headers['X-VP3-Health-Owner']=owner;
    const start=performance.now();
    try{
      const response=await fetch(includePolicy?statusUrl(Boolean(force),true):healthApi,
        {signal:request.signal,credentials:'same-origin',cache:'no-store',redirect:'error',headers,priority:automatic?'low':'high'});
      if(activeRead!==request)return;
      if([401,403,419].includes(response.status)){resetHealth();return;}
      const data=await parse(response);
      if(activeRead!==request)return;
      if(!sameOwner()||request.signal.aborted){resetHealth();return;}
      if(data.ok!==true||typeof data.status?.paired!=='boolean')throw new Error('Unknown connection status');
      if(!includePolicy){
        const stamp=Date.parse(data.checked);
        const age=Date.now()-stamp;
        if(String(data.owner)!==owner||!Number.isFinite(stamp)||age<0||age>=20000||stamp<lastCheck){
          resetHealth();return;
        }
        lastCheck=stamp;
        text('vp3HealthChecked',new Date(stamp).toLocaleString());
        text('vp3HealthResponse',Math.round(performance.now()-start)+' ms');
        render(data.status,false,true);
      }else{
        const live=render(data.status);
        if(live&&!modal.hidden){
          detailFields.forEach(field=>{field.hidden=false;});
          renderPolicy(data.policy||{available:false,reason:'unavailable'});
        }else clearDetails(modal.hidden);
      }
    }catch(error){
      if(activeRead!==request)return;
      if(!sameOwner()||request.signal.aborted){resetHealth();return;}
      // Local backoff says nothing about the server. The existing contact
      // still expires independently even when no poll is dispatched.
      if(automatic&&(error?.vp3QueueDeferred||error?.vp3PassiveDeferred))return;
      const message=error&&error.message?error.message:'HomeServer status unavailable';
      const fallback=status||{state:'error',connected:false,paired:false,error:message,capabilities:[]};
      text('vp3HealthResponse','Unknown');
      render(fallback,true,true);
    }finally{
      clearTimeout(timer);
      if(activeRead===request){activeRead=null;if(!automatic)setBusy(false);}
    }
  }
  async function action(name,extra){
    if(busy)return;activeRead?.abort();activeRead=null;setBusy(true);
    try{const body=new URLSearchParams({action:name,csrf_token:csrf,...(extra||{})});const response=await fetch(api,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body});const data=await parse(response);render(data.status);return data}catch(error){if(error&&error.data&&error.data.status)render(error.data.status);const el=document.getElementById('vp3HomeServerError');if(el){el.hidden=false;el.textContent=error&&error.message?error.message:'HomeServer request failed.'}throw error}finally{setBusy(false)}
  }
  function open(){previousFocus=document.activeElement;previousOverflow=document.documentElement.style.overflow;modal.hidden=false;document.documentElement.style.overflow='hidden';closeButton&&closeButton.focus();load(false,false)}
  function close(){modal.hidden=true;clearDetails();document.documentElement.style.overflow=previousOverflow;if(previousFocus&&typeof previousFocus.focus==='function')previousFocus.focus();else button.focus()}
  button.addEventListener('click',open);closeButton&&closeButton.addEventListener('click',close);backdrop&&backdrop.addEventListener('click',close);
  document.addEventListener('keydown',event=>{
    if(modal.hidden)return;
    if(event.key==='Escape'){event.preventDefault();close();return}
    if(event.key!=='Tab')return;
    const items=focusable();if(!items.length){event.preventDefault();return}
    const first=items[0],last=items[items.length-1];
    if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus()}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus()}
  });
  healthRefresh?.addEventListener('click',()=>load(false,false));
  refreshButton&&refreshButton.addEventListener('click',()=>load(true,true));
  disconnectButton&&disconnectButton.addEventListener('click',async()=>{if(!confirm('Disconnect this HomeServer from VP3 on this account? The VP3 app permission can also be revoked from HomeServer.'))return;try{await action('disconnect');renderPolicy({available:false,reason:'unpaired'})}catch(_){}});
  // A delayed or failed history load must not compete with an optional status
  // request. An explicit user action can still open and refresh the modal.
  const canPoll=()=>button.dataset.waitForChat!=='1'||model?.chatReady()===true;
  function passive(){
    if(canPoll()&&document.visibilityState==='visible'&&!busy)void load(false,false,true);
  }
  if(canPoll())passive();
  else window.addEventListener('vp3:chat-context-ready',passive,{once:true});
  document.addEventListener('visibilitychange',()=>document.hidden?resetHealth():passive());
  window.addEventListener('pagehide',resetHealth);
  window.addEventListener('pageshow',event=>{if(event.persisted)passive();});
  window.setInterval(()=>{passive();},10000);
})();
