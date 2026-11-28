/* Chat retains scoped catalog references. Reading them never reruns a catalog scan. */
(() => {
  'use strict';
  if (window.VP3MusicCatalogCheckV1) return;
  const config = window.VP3_MUSIC_CATALOG_CHECK_V1, thread = document.getElementById('chatThread');
  const ownerKey = config?.ownerKey, owner = Number(ownerKey), agent = config?.agentId;
  const csrf = config?.csrfToken, binding = config?.workingAttentionBinding, configuredEndpoint = config?.endpoint;
  const protocol = 'vp3_music_catalog_check_v1';
  const positive = value => Number.isSafeInteger(value) && value > 0;
  const count = value => Number.isSafeInteger(value) && value >= 0;
  const string = (value,max,empty=false) => typeof value === 'string' && (empty || value.trim() !== '') && Array.from(value).length <= max && !value.includes('\0');
  const hex = (value,size) => typeof value === 'string' && new RegExp('^[a-f0-9]{' + size + '}$').test(value);
  const uuid = value => typeof value === 'string' && /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/.test(value);
  const stamp = value => string(value,40) && /^\d{4}-\d{2}-\d{2}T/.test(value) && Number.isFinite(Date.parse(value));
  const copy = value => JSON.parse(JSON.stringify(value));
  if (!thread || !positive(owner) || !count(agent) || !string(csrf,500) || !string(binding,500)) return;
  let endpoint;
  try {endpoint = new URL(configuredEndpoint,location.href); if (endpoint.origin !== location.origin || !endpoint.pathname.endsWith('/api/music-catalog-check-v1.php') || endpoint.username || endpoint.password || endpoint.search || endpoint.hash) return;} catch (_) {return;}
  const base = endpoint.pathname.slice(0,-'/api/music-catalog-check-v1.php'.length);
  const continuity = () => window.STONEFELLOW_CHAT_CONTINUITY_V87 || window.STONEFELLOW_CHAT_CONTINUITY;
  const records = new Set(), messages = new WeakMap(), workspaceAccess = new Map();
  const accessChangedMessage = 'Workspace access changed. Reopen this check after confirming your access.';
  let epoch = 0, authorityVersion = 0, suspended = false, recent = null;
  function allowed() {
    const current = window.VP3_MUSIC_CATALOG_CHECK_V1, live = window.STONEFELLOW_CHAT, chat = continuity();
    return !suspended && current?.ownerKey === ownerKey && current.agentId === agent && current.csrfToken === csrf && current.workingAttentionBinding === binding && current.endpoint === configuredEndpoint
      && Number(live?.userId) === owner && Number(live?.agentId || 0) === agent && live?.csrf === csrf && live?.workingAttentionBinding === binding
      && chat?.agentId?.() === agent && chat?.isReady?.() === true && !chat?.isRestoring?.() && positive(chat?.conversationId?.()) && !window.VP3ParticipantContinuity?.selectedContext?.();
  }
  function current(record) {return records.has(record) && record.epoch === epoch && allowed() && continuity().conversationId() === record.cid && record.root.isConnected;}
  function marker(value,cid) {
    if (value?.protocol !== protocol || value.owner_user_id !== owner || value.agent_id !== agent || value.conversation_id !== cid
      || value.reference?.kind !== 'check' || !hex(value.reference.id,32) || !hex(value.result_hash,64)) return null;
    return {protocol,owner_user_id:owner,agent_id:agent,conversation_id:cid,reference:{kind:'check',id:value.reference.id},result_hash:value.result_hash};
  }
  const sameRef = (left,right) => left?.reference?.id === right?.reference?.id && left?.result_hash === right?.result_hash;
  function filters(value) {
    if (!value || Array.isArray(value) || Object.keys(value).some(key=>!['state','review','query','album_id','work_id','party_id'].includes(key))
      || !['active','draft','published','archived','all'].includes(value.state) || !['all','credits','identifiers','artwork','audio','duplicates','integrity'].includes(value.review)
      || !string(value.query,120,true) || value.query !== value.query.trim().replace(/\s+/gu,' ')
      || !count(value.album_id) || value.work_id !== '' && !uuid(value.work_id) || value.party_id !== '' && !uuid(value.party_id)) return null;
    return {state:value.state,review:value.review,query:value.query,album_id:value.album_id,work_id:value.work_id,party_id:value.party_id};
  }
  function reviewUrl(value,workspace,selected) {
    let url; try {url = new URL(value,location.href);} catch (_) {return null;}
    if (!string(value,3000) || value.includes('\\') || url.origin !== location.origin || url.username || url.password || url.pathname !== base + '/music-catalog-review.php' || url.hash) return null;
    const expected = {workspace:String(workspace)};
    for (const [key,item] of Object.entries(selected)) if (item !== '' && item !== 0 && !(key === 'state' && item === 'active') && !(key === 'review' && item === 'all')) expected[key] = String(item);
    if ([...url.searchParams].length !== Object.keys(expected).length || Object.entries(expected).some(([key,item])=>url.searchParams.getAll(key).length !== 1 || url.searchParams.get(key) !== item)) return null;
    return url.href;
  }
  function action(value,workspace) {
    let url; try {url = new URL(value?.url,location.href);} catch (_) {return null;}
    if (!string(value?.label,120) || !string(value.url,3000) || value.url.includes('\\') || url.origin !== location.origin || url.username || url.password
      || url.searchParams.getAll('workspace').length !== 1 || url.searchParams.get('workspace') !== String(workspace)) return null;
    const target = value.target;
    if (!target || !['catalog','album','work','party','workspace'].includes(target.kind) || (['work','party'].includes(target.kind) ? !uuid(target.id) : !positive(target.id))) return null;
    const expected = {workspace:String(workspace)}; let path, hash = '';
    if (value.type === 'open_song' && target.kind === 'catalog') {path='/music-library.php'; Object.assign(expected,{tab:'tracks',edit:String(target.id)}); hash='#editor'; if(url.searchParams.has('archived'))expected.archived='1';}
    else if (value.type === 'open_album' && target.kind === 'album') {path='/music-library.php';Object.assign(expected,{tab:'albums',edit:String(target.id)});hash='#editor';}
    else if (value.type === 'repair_audio' && target.kind === 'catalog') {path='/music-file-repair.php';Object.assign(expected,{kind:'catalog',id:String(target.id)});}
    else if (['open_studio','import_project'].includes(value.type) && target.kind === 'catalog') {path=value.type==='open_studio'?'/music-studio.php':'/music-project-import.php';expected.track=String(target.id);}
    else if (value.type === 'open_review') {
      const selected = filters({state:url.searchParams.get('state') || 'active',review:url.searchParams.get('review') || 'all',query:url.searchParams.get('query') || '',album_id:Number(url.searchParams.get('album_id') || 0),work_id:url.searchParams.get('work_id') || '',party_id:url.searchParams.get('party_id') || ''});
      const href = selected && reviewUrl(value.url,workspace,selected);
      if (!href || target.kind === 'work' && selected.work_id !== target.id || target.kind === 'party' && selected.party_id !== target.id || target.kind === 'album' && selected.album_id !== target.id || target.kind === 'workspace' && target.id !== workspace || target.kind === 'catalog') return null;
      return {label:value.label,url:href};
    } else return null;
    if (url.pathname !== base + path || url.hash !== hash || [...url.searchParams].length !== Object.keys(expected).length || Object.entries(expected).some(([key,item])=>url.searchParams.getAll(key).length !== 1 || url.searchParams.get(key) !== item)) return null;
    return {label:value.label,url:url.href};
  }
  function safeActions(value,workspace,max) {if (!Array.isArray(value) || value.length > max) return null; const result=value.map(item=>action(item,workspace));return result.every(Boolean)?result:null;}
  function projection(value,cid) {
    const ref=marker(value,cid), selected=filters(value?.filters), workspace=value?.workspace;
    if (!ref || !selected || !positive(workspace?.id) || !string(workspace.name,190) || !stamp(value.checked_at) || !stamp(value.revalidated_at)
      || !positive(value.origin?.conversation_id) || value.origin.message_id !== null && !positive(value.origin.message_id)
      || !Array.isArray(value.items) || value.items.length > 25 || typeof value.stale !== 'boolean' || !count(value.stale_count) || value.stale_count > value.items.length
      || value.revalidation?.full_catalog_scan !== false || value.revalidation?.duplicate_check !== 'not_rechecked') return null;
    const coverage=value.coverage;
    if (coverage?.candidate_limit !== 1000 || !count(coverage.checked_candidates) || coverage.checked_candidates > 1000
      || coverage.eligible_catalog_total !== null && !count(coverage.eligible_catalog_total) || coverage.matching_total !== null && !count(coverage.matching_total)
      || typeof coverage.scan_complete !== 'boolean' || !count(coverage.unavailable_candidates) || !['workspace','unavailable'].includes(coverage.duplicate_check)) return null;
    const open=value.actions?.open_review, refresh=value.actions?.refresh, href=reviewUrl(open?.url,workspace.id,selected), refreshFilters=filters(refresh?.filters);
    if (!href || !string(open?.label,120) || refresh?.action !== 'check' || refresh.workspace_id !== workspace.id || !refreshFilters || JSON.stringify(refreshFilters)!==JSON.stringify(selected)) return null;
    const items=[];
    for (const row of value.items) {
      if (!positive(row?.catalog_track_id) || !['current','stale','unavailable'].includes(row.state)) return null;
      if (row.state !== 'current') {
        if (!Array.isArray(row.findings) || row.findings.length || !Array.isArray(row.actions) || row.actions.length) return null;
        items.push({catalog_track_id:row.catalog_track_id,state:row.state});continue;
      }
      const links=safeActions(row.actions,workspace.id,8);
      if (!links || row.recording_id !== null && !uuid(row.recording_id) || row.work_id !== null && !uuid(row.work_id) || !string(row.title,190,true)
        || row.album_title !== null && !string(row.album_title,190,true) || !string(row.version_label,190,true)
        || typeof row.archived !== 'boolean' || typeof row.published !== 'boolean' || !Array.isArray(row.findings) || row.findings.length > 40) return null;
      const findings=[];
      for (const finding of row.findings) {
        const actions=safeActions(finding?.actions,workspace.id,3);
        if (!actions || !string(finding.code,80) || !['credits','identifiers','artwork','audio','duplicates','integrity'].includes(finding.category) || !string(finding.message,400)) return null;
        if (finding.category === 'duplicates') return null;
        findings.push({code:finding.code,category:finding.category,message:finding.message,actions});
      }
      items.push({catalog_track_id:row.catalog_track_id,state:'current',title:row.title,version_label:row.version_label,album_title:row.album_title,archived:row.archived,published:row.published,findings,actions:links});
    }
    if (new Set(items.map(row=>row.catalog_track_id)).size !== items.length) return null;
    return {...ref,origin:copy(value.origin),workspace:{id:workspace.id,name:workspace.name},checked_at:value.checked_at,revalidated_at:value.revalidated_at,
      filters:selected,coverage:{checked_candidates:coverage.checked_candidates,eligible_catalog_total:coverage.eligible_catalog_total,matching_total:coverage.matching_total,scan_complete:coverage.scan_complete,unavailable_candidates:coverage.unavailable_candidates,duplicate_check:coverage.duplicate_check},
      items,stale:value.stale,stale_count:value.stale_count,href};
  }
  const node=(tag,text,className)=>{const element=document.createElement(tag);if(text!==undefined&&text!==null)element.textContent=String(text);if(className)element.className=className;return element;};
  const date=value=>new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:'UTC'}).format(new Date(value))+' UTC';
  function button(label,handler,key) {const element=node('button',label);element.type='button';element.dataset.catalogCheckFocus=key;element.setAttribute('data-catalog-check-'+key,'');element.addEventListener('click',handler);return element;}
  function clearAnswer(record,unavailable=false) {const summary=record.message?.querySelector('.message-text');if(summary)summary.textContent=typeof unavailable==='string'?unavailable:unavailable?'This catalog check is unavailable in the current private Chat.':'A private Music Workspace catalog check is available in this Chat.';}
  function dispose(record,retainMarker=false) {
    record.controller?.abort();record.operation++;record.pending=null;record.data=null;record.hold=null;clearAnswer(record,true);record.root.remove();
    if(record.message){messages.delete(record.message);if(retainMarker&&record.marker)record.message._vp3MusicCatalogCheckV1=copy(record.marker);else delete record.message._vp3MusicCatalogCheckV1;}
    records.delete(record);if(recent===record)recent=null;
  }
  function clear(retainMarkers=false){epoch++;workspaceAccess.clear();authorityVersion=0;for(const record of [...records])dispose(record,retainMarkers===true&&record.source==='chat');}
  function active(record,operation){if(current(record)&&(operation===undefined||record.operation===operation))return true;if(records.has(record)&&(!allowed()||continuity()?.conversationId?.()!==record.cid))dispose(record);return false;}
  function links(values){const host=node('div',null,'vp3-catalog-check-actions');for(const item of values){const link=node('a',item.label);link.href=item.url;host.append(link);}return host;}
  function render(record){
    const previous=document.activeElement, focusKey=record.root.contains(previous)?previous.dataset.catalogCheckFocus:record.focus;
    const root=record.root,data=record.data;root.replaceChildren();root.setAttribute('aria-busy',record.busy?'true':'false');
    root.append(node('p','Recent catalog check','vp3-catalog-check-kicker'));
    if(data){
      root.append(node('h3',data.workspace.name),node('p','Checked '+date(data.checked_at)+' · Current rows verified '+date(data.revalidated_at),'vp3-catalog-check-meta'));
      if(data.origin.conversation_id!==record.cid)root.append(node('p','Saved in an earlier private Chat with this Agent.','vp3-catalog-check-meta'));
      const filterNames={all:'All review areas',credits:'Credits',identifiers:'Identifiers',artwork:'Artwork',audio:'Listening audio',duplicates:'Possible duplicates',integrity:'Catalog integrity'};
      root.append(node('p',filterNames[data.filters.review]+' · '+({active:'Active songs',draft:'Drafts',published:'Published songs',archived:'Archived songs',all:'Active and archived'})[data.filters.state]+(data.filters.query?' · Search: '+data.filters.query:''),'vp3-catalog-check-meta'));
      root.append(node('p','The original check examined '+data.coverage.checked_candidates+' candidate songs'+(data.coverage.scan_complete?'; no more candidates remained after its window.':'; more candidates remained after its window.'),'vp3-catalog-check-meta'));
      if(data.stale||data.items.some(item=>item.state!=='current'))root.append(node('p','Some saved rows changed or became unavailable. Refresh to run the catalog check again.','vp3-catalog-check-stale'));
      const list=node('ul',null,'vp3-catalog-check-items');list.dataset.catalogCheckItems='';
      for(const row of data.items.slice(0,record.expanded?25:3)){
        const li=node('li');li.dataset.catalogCheckRow=String(row.catalog_track_id);
        if(row.state!=='current'){li.append(node('h4','Catalog song #'+row.catalog_track_id),node('p',row.state==='stale'?'This song changed since the saved check. Refresh to check its current findings.':'This saved song is no longer available.','vp3-catalog-check-meta'));}
        else{
          li.append(node('h4',row.title||'Untitled song'),node('p',[row.version_label,row.album_title,row.archived?'Archived':row.published?'Published':'Draft'].filter(Boolean).join(' · '),'vp3-catalog-check-meta'));
          const findings=node('ul',null,'vp3-catalog-check-findings');for(const item of row.findings){const finding=node('li');finding.append(node('span',item.message));if(item.actions.length)finding.append(links(item.actions));findings.append(finding);}
          if(row.findings.length)li.append(findings);else li.append(node('p','No findings from the row-local checks completed now.','vp3-catalog-check-meta'));
          if(row.actions.length)li.append(links(row.actions));
        }
        list.append(li);
      }
      root.append(list);if(!data.items.length)root.append(node('p','This saved window contained no matching rows. Open review to continue checking, or Refresh to start a new check.','vp3-catalog-check-meta'));
      if(data.items.length>3)root.append(button(record.expanded?'Show fewer':'Show all '+data.items.length+' rows',()=>{record.expanded=!record.expanded;record.focus='more';render(record);},'more'));
      const scope=node('details');scope.open=record.coverageOpen;scope.append(node('summary','What is current in this check'),node('p','Reopening checks only these saved rows and their current metadata, audio and artwork. Duplicate checks and catalog-wide matching update only when you choose Refresh or Open review.','vp3-catalog-check-meta'));
      if(data.coverage.unavailable_candidates)scope.append(node('p',data.coverage.unavailable_candidates+' candidates could not be fully checked in the original scan.','vp3-catalog-check-meta'));
      scope.addEventListener('toggle',()=>{record.coverageOpen=scope.open;});root.append(scope);
      const controls=node('div',null,'vp3-catalog-check-actions'), open=node('a','Open review');open.href=data.href;open.dataset.catalogCheckOpenReview='';open.dataset.catalogCheckFocus='open-review';
      const refresh=button('Refresh',()=>refreshCheck(record),'refresh');refresh.disabled=record.busy||!!record.pending;controls.append(open,refresh);root.append(controls);
    }
    const status=node('p',record.status,'vp3-catalog-check-status');status.dataset.catalogCheckStatus='';status.setAttribute('role','status');status.setAttribute('aria-live','polite');root.append(status);
    if(record.retryable&&record.pending){const retry=button('Retry',()=>void sendPending(record),'retry');retry.disabled=record.busy;root.append(retry);}
    if(focusKey&&current(record)){const control=[...root.querySelectorAll('[data-catalog-check-focus]')].find(item=>item.dataset.catalogCheckFocus===focusKey&&!item.disabled);control?.focus({preventScroll:true});record.focus='';}
  }
  function create(container,cid,source,message=null){const root=node('section',null,'vp3-catalog-check');root.dataset.musicCatalogCheck='';root.dataset.catalogCheckSource=source;root.setAttribute('aria-label','Recent catalog check');container.append(root);const record={root,message,cid,source,epoch,operation:0,controller:null,pending:null,data:null,marker:null,workspaceId:0,busy:false,retryable:false,status:'',expanded:false,coverageOpen:false,focus:'',hold:null,denied:false};records.add(record);return record;}
  function redactWorkspaceRecord(record){
    record.controller?.abort();record.controller=null;record.operation++;record.pending=null;record.hold=null;record.data=null;
    record.busy=false;record.retryable=false;record.denied=true;record.status=accessChangedMessage;record.focus='';
    clearAnswer(record,accessChangedMessage);render(record);
  }
  function invalidateWorkspace(workspaceId){
    workspaceAccess.set(workspaceId,{generation:++authorityVersion,blocked:true});
    for(const record of records)if(record.workspaceId===workspaceId||record.pending?.action==='check'&&record.pending.workspace_id===workspaceId)redactWorkspaceRecord(record);
  }
  function begin(record,fields){if(!current(record))return;record.controller?.abort();record.operation++;record.pending={protocol,csrf_token:csrf,agent_id:agent,conversation_id:record.cid,...fields};record.retryable=false;void sendPending(record);}
  function refreshCheck(record){if(!current(record)||record.busy||record.pending||!record.data)return;const id=globalThis.crypto?.randomUUID?.();if(!uuid(id)){record.status='A secure request could not be created. Reload and try again.';render(record);return;}record.focus='refresh';record.expanded=false;begin(record,{action:'check',request_id:id,workspace_id:record.data.workspace.id,filters:copy(record.data.filters)});}
  async function sendPending(record){
    if(!current(record)||record.busy||!record.pending)return;
    const payload=record.pending,mine=++record.operation,startedAuthority=authorityVersion,controller=new AbortController();record.controller=controller;record.busy=true;record.retryable=false;
    record.status=payload.action==='check'?'Running a fresh bounded catalog check…':'Checking the current saved rows…';render(record);
    const timeout=setTimeout(()=>controller.abort(),30000);let response;
    try{
      response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal,headers:{'Content-Type':'application/json','Accept':'application/json','X-VP3-Working-Attention':binding},body:JSON.stringify(payload)});
      const data=await response.json();if(!active(record,mine))return;if(controller.signal.aborted)throw new Error('request_expired');
      if(!response.ok||data?.ok!==true)throw Object.assign(new Error('check_failed'),{status:response.status});
      const check=projection(data.check,record.cid);
      if(!check||payload.action==='read'&&!sameRef(check,payload)||payload.action==='check'&&(check.workspace.id!==payload.workspace_id||JSON.stringify(check.filters)!==JSON.stringify(payload.filters)||typeof data.replayed!=='boolean'))throw new Error('invalid_check');
      record.workspaceId=check.workspace.id;
      const access=workspaceAccess.get(record.workspaceId);
      // A request that began before a known loss of access cannot restore the
      // workspace, even when a newer deliberate request has since succeeded.
      if(access&&access.generation>startedAuthority){redactWorkspaceRecord(record);return;}
      if(access)access.blocked=false;
      record.data=check;record.marker=marker(check,record.cid);record.pending=null;record.denied=false;record.status='';clearAnswer(record);
      if(record.message)record.message._vp3MusicCatalogCheckV1=copy(record.marker);
      if(payload.action==='check'){
        if(record.source==='top-of-mind')record.hold=copy(record.marker);
        window.dispatchEvent(new CustomEvent('vp3:music-catalog-check-refreshed',{detail:copy(record.marker)}));
      }
    }catch(error){
      if(!active(record,mine))return;
      const status=error.status||response?.status,denied=[401,403,404,419].includes(status);
      const workspaceId=record.workspaceId||payload.workspace_id;
      if(status===403&&positive(workspaceId)){invalidateWorkspace(workspaceId);return;}
      record.data=null;clearAnswer(record,true);record.retryable=!denied&&(!status||status>=500||status===429||response?.ok);
      if(denied){record.pending=null;record.hold=null;record.denied=true;record.status='This catalog check is unavailable in your current private Chat. Check your workspace access before requesting another check.';}
      else{record.status=record.retryable?'The check could not be confirmed. Retry the same request.':'The catalog check could not be verified. Open a new check with the current workspace and filters.';if(!record.retryable)record.pending=null;}
    }finally{clearTimeout(timeout);if(record.controller===controller)record.controller=null;if(active(record,mine)){record.busy=false;render(record);}}
  }
  function attachMessage(element,value){
    if(!element?.isConnected||!allowed())return false;const cid=continuity().conversationId(),ref=marker(value,cid),previous=messages.get(element);
    if(!ref){if(previous)dispose(previous);const summary=element.querySelector('.message-text');if(summary)summary.textContent='This catalog check could not be verified for the current private Chat.';return false;}
    if(previous&&current(previous)&&sameRef(previous.marker,ref))return true;if(previous)dispose(previous);
    const record=create(element.querySelector('.message-body')||element,cid,'chat',element);record.marker=ref;messages.set(element,record);clearAnswer(record);
    begin(record,{action:'read',reference:copy(ref.reference),result_hash:ref.result_hash});return true;
  }
  function attachRecentCheck(host,value,options={}){
    if(!host?.isConnected||!allowed()){if(recent)dispose(recent);return false;}
    const cid=continuity().conversationId(),data=projection(value,cid);if(!data){if(recent)dispose(recent);host.replaceChildren();return false;}
    if(recent&&(recent.cid!==cid||recent.epoch!==epoch))dispose(recent);if(!recent)recent=create(host,cid,'top-of-mind');else host.replaceChildren(recent.root);
    const record=recent;
    if(workspaceAccess.get(data.workspace.id)?.blocked){record.workspaceId=data.workspace.id;record.marker=marker(data,cid);redactWorkspaceRecord(record);return true;}
    if(record.denied&&sameRef(record.marker,data))return true;
    if(record.busy||record.pending||record.hold&&!sameRef(record.hold,data)&&!sameRef(record.hold,options.afterRefresh))return true;
    if(record.hold&&(sameRef(record.hold,data)||sameRef(record.hold,options.afterRefresh)))record.hold=null;
    if(JSON.stringify(record.data)!==JSON.stringify(data)){const changed=!sameRef(record.data,data);record.data=data;record.marker=marker(data,cid);record.workspaceId=data.workspace.id;record.denied=false;record.status='';if(changed){record.expanded=false;record.coverageOpen=false;}render(record);}return true;
  }
  function clearRecentCheck(){if(recent)dispose(recent);}
  function scan(){if(!allowed())return;for(const element of thread.querySelectorAll('.message.assistant'))if(element._vp3MusicCatalogCheckV1)attachMessage(element,element._vp3MusicCatalogCheckV1);}
  window.VP3MusicCatalogCheckV1=Object.freeze({attachMessage,attachRecentCheck,clearRecentCheck,clear});
  window.addEventListener('stonefellow:chat-context-changing',()=>{suspended=true;clear();});
  window.addEventListener('vp3:chat-context-ready',()=>{suspended=false;scan();});
  window.addEventListener('vp3:participant-selection-changed',()=>{clear();suspended=!!window.VP3ParticipantContinuity?.selectedContext?.();});
  window.addEventListener('pagehide',()=>{suspended=true;clear(true);});
  window.addEventListener('pageshow',()=>{suspended=false;scan();});
  scan();window.dispatchEvent(new CustomEvent('vp3:music-catalog-check-ready'));
})();
