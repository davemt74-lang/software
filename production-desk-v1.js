(() => {
  'use strict';
  const root = document.getElementById('production-desk');
  if (!root) return;
  const $ = id => document.getElementById(id), el = (tag, text, cls) => {
    const n = document.createElement(tag); if (text !== undefined) n.textContent = text; if (cls) n.className = cls; return n;
  };
  const base = root.dataset.base, uid = Number(root.dataset.user), makeId = () => crypto.randomUUID().replaceAll('-', '');
  const dialog = $('desk-dialog'), body = $('desk-dialog-body'), status = $('desk-status'), cards = $('desk-cards'), stage = $('desk-stage');
  const types = {series:'Series',story:'Story',knowledge_folder:'Knowledge folder',knowledge_item:'Knowledge item',media:'VP3 media',music:'VP3 music',playlist:'Music playlist',youtube:'YouTube',email:'Email',email_filter:'Email filter',canvas:'Canvas',task:'Task',task_list:'Task list',production_task:'Production task',contact:'Contact',scheduled_call:'Scheduled call'};
  let selected = root.dataset.production, data = null, busy = false, dirty = false, dead = false, serial = 0, openVersion = 0, positions = {}, layoutRevision = 0, drag = null, undo = null;
  let taskQueue = null, reviewInbox = null, productionView = null, polling = false;
  let historyRows = [], historyCursor = '', historyExpanded = false;
  const currentRead = (pid, ticket) => !dead && pid === selected && ticket === serial;
  const readinessLabels = {not_reviewed:'Not reviewed',ready:'Ready',needs_review:'Needs review'};
  const videoLabels = {draft:'Private draft',pending:'Awaiting review',approved:'Approved',changes_requested:'Revisions requested',
    previously_approved:'Previously approved',unavailable:'Video unavailable'};
  const videoLabel = v => 'Version '+v.version+' · '+(videoLabels[v.state]||'Unknown');
  const storyTaskLabels = {open:'Open',in_progress:'In progress',blocked:'Blocked',completed:'Completed'};
  const readinessCounts = r => [r.open_count+' open',r.overdue_count+' overdue',r.blocked_count+' blocked'].join(' · ');
  const storyDeadline = epoch => new Date(epoch*1000).toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
  const intents = new Map(), requests = new Set();
  const announce = (text, error = false) => { status.textContent = text; status.dataset.error = String(error); };
  function button(text, run, cls = '') { const b = el('button', text, cls); b.type = 'button'; b.onclick = () => void Promise.resolve().then(run).catch(e=>announce(e.message,true)); return b; }
  function link(text, path, external = false) {
    const a = el('a', text, 'desk-link'); a.href = path;
    if (external) { a.target = '_blank'; a.rel = 'noopener noreferrer'; } return a;
  }
  function field(f, label, name, value = '', type = 'text', max = 190) {
    const wrap = el('div'), l = el('label', label), n = el(type === 'textarea' ? 'textarea' : 'input');
    n.id = 'desk-field-' + makeId(); n.name = name; n.value = value; if (type !== 'textarea') n.type = type; n.maxLength = max; l.htmlFor = n.id;
    wrap.append(l, n); f.append(wrap); n.addEventListener('input', () => dirty = true); return n;
  }
  function select(f, label, name, options, value = '') {
    const wrap = el('div'), l = el('label', label), n = el('select'); n.id = 'desk-field-' + makeId(); n.name = name; l.htmlFor = n.id;
    for (const [v, text] of options) { const o = el('option', text); o.value = v; n.append(o); } n.value = String(value); wrap.append(l, n); f.append(wrap);
    n.addEventListener('change', () => dirty = true); return n;
  }
  function check(f, text, name, value = false) {
    const l = el('label'), n = el('input'); n.type = 'checkbox'; n.name = name; n.checked = value; l.append(n, document.createTextNode(text)); f.append(l);
    n.addEventListener('change', () => dirty = true); return n;
  }
  function open(title) {
    taskQueue?.dispose(); taskQueue = null;
    productionView?.dispose();productionView=null;
    reviewInbox?.dispose(); reviewInbox=null;
    openVersion++; body.querySelectorAll('video,audio').forEach(n=>n.pause()); delete dialog.dataset.nodeId; dirty = false;
    $('desk-dialog-title').textContent = title; body.replaceChildren(); if(!dialog.open)dialog.showModal(); return body;
  }
  dialog.addEventListener('close', () => {
    if(dialog.open)return;
    productionView?.dispose();productionView=null;
    taskQueue?.dispose(); taskQueue=null;
    reviewInbox?.dispose(); reviewInbox=null;
    body.querySelectorAll('video,audio').forEach(n => n.pause()); body.replaceChildren(); dirty = false;
  });
  async function request(action, fields = {}, endpoint = root.dataset.endpoint) {
    const pid=selected,ticket=serial;
    const controller = new AbortController(); requests.add(controller); const timeout = setTimeout(() => controller.abort(), action === 'email_check' ? 110000 : 35000);
    try {
      const r = await fetch(endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', headers:{'Content-Type':'application/json','X-VP3-Working-Attention':root.dataset.binding},
        body:JSON.stringify({action, csrf_token:root.dataset.csrf, ...fields}), signal:controller.signal});
      const d = await r.json(); if (!r.ok || !d.ok) { const e = new Error(d.error || 'The saved result could not be verified.'); e.status = r.status; throw e; } return d;
    } catch (e) {
      if ([401,403,404,419].includes(e.status) && ['read','list','activity_page'].includes(action) && currentRead(pid,ticket)) clearDesk();
      if (e.name === 'AbortError') throw new Error('The response timed out. Retry the same action to confirm its saved result.');
      if (action.startsWith('task_') && !e.status) throw new Error('The task response could not be confirmed. Retry the same action.');
      if (action === 'story_mark_ready' && !e.status) throw new Error('The story response could not be confirmed. Retry the same action.');
      throw e;
    } finally { clearTimeout(timeout); requests.delete(controller); }
  }
  function selectProduction(pid) {
    ++serial; selected=pid; undo=null; clearDesk();
    const u=new URL(location.href); for(const key of ['task','source'])u.searchParams.delete(key);
    if(pid)u.searchParams.set('production',pid);else u.searchParams.delete('production');
    history.replaceState(null,'',u);
  }
  function clearDesk() { data = null; historyRows=[];historyCursor='';historyExpanded=false;
    $('desk-title').textContent=selected?'Production Desk':'Production Home'; $('desk-toolbar').replaceChildren(); cards.replaceChildren(); $('desk-home').replaceChildren(); $('desk-tools').replaceChildren(); $('desk-bottom').replaceChildren(); stage.hidden = true; if (dialog.open) dialog.close(); }
  async function mutate(action, fields, options = {}) {
    if (busy || dead) return;
    const payload = {production_id:selected,...fields}, key = JSON.stringify([action,payload]);
    if (!intents.has(key)) intents.set(key, makeId());
    busy = true; root.setAttribute('aria-busy','true'); announce('Saving…');
    body.querySelectorAll('button[type=submit]').forEach(n => n.disabled = true);
    try {
      const d = await request(action, {...payload,operation_id:intents.get(key)});
      intents.delete(key); if (options.undo) undo = {...options.undo,expected_revision:d.revision};
      if (dialog.open && !options.keepDialog) dialog.close(); dirty = false;
      await refresh(); announce(options.message || 'Saved.'); return d;
    } catch (e) { announce(e.message,true); const p = body.querySelector('[data-form-status]'); if (p) p.textContent = e.message; }
    finally { busy = false; root.removeAttribute('aria-busy'); body.querySelectorAll('button[type=submit]').forEach(n => n.disabled = false); }
  }
  function submit(f, text, run) {
    const b = el('button',text,'desk-primary'); b.type = 'submit'; const p = el('p'); p.dataset.formStatus = ''; p.setAttribute('role','status'); f.append(b,p);
    f.onsubmit = e => { e.preventDefault(); if (!busy && f.reportValidity()) void run(new FormData(f)); };
  }
  async function refresh() {
    const pid=selected,ticket=++serial;
    if (!pid) return home();
    const d=await request('read',{production_id:pid});
    if(currentRead(pid,ticket)) applyDesk(d);
  }
  function applyDesk(d) {
    if(d.production.id!==selected)return;
    if(dialog.open) {
      const n=dialog.dataset.nodeId?d.nodes.find(n=>n.id===dialog.dataset.nodeId):null;
      if((data&&data.role!==d.role)||(data&&data.production.state!==d.production.state)||
        (dialog.dataset.nodeId&&(!n||n.restricted||(!n.source.available&&!(n.kind==='email_filter'&&n.mine))))) {
        dialog.close();announce('The source or your production access changed.');
      }
    }
    const search=$('desk-tools').querySelector('input[type=search]'), focused=document.activeElement;
    const searchFocus=search&&focused===search, query=search?.value||'', range=searchFocus?[search.selectionStart,search.selectionEnd]:null;
    const focusCard=focused?.closest('[data-node-id]')?.dataset.nodeId;
    const focusLabel=focused?.getAttribute('aria-label')||focused?.textContent;
    const restoreFocus=root.contains(focused)&&focused.matches('button,summary');
    const expanded=[...$('desk-bottom').querySelectorAll('details')].map(e=>e.open);
    if(!historyExpanded||!historyRows.length||!d.activity.some(r=>r.id===historyRows[0].id)){
      historyRows=d.activity; historyCursor=d.activity_next; historyExpanded=false;
    } else {
      const seen=new Set(d.activity.map(r=>r.id));historyRows=d.activity.concat(historyRows.filter(r=>!seen.has(r.id)));
    }
    data=d; positions=structuredClone(d.layout.positions);layoutRevision=d.layout.revision;render(query);
    $('desk-bottom').querySelectorAll('details').forEach((el,i)=>el.open=!!expanded[i]);
    if(searchFocus){const next=$('desk-tools').querySelector('input[type=search]');next.focus({preventScroll:true});next.setSelectionRange(...range);}
    else if(restoreFocus) {
      const area=focusCard?cards.querySelector('[data-node-id="'+focusCard+'"]'):root;
      [...(area?.querySelectorAll('button,summary')||[])].find(e=>(e.getAttribute('aria-label')||e.textContent)===focusLabel)?.focus({preventScroll:true});
    }
  }
  function storyReviewQueue() {
    const region=el('section',undefined,'desk-story-review-queue');
    const title='Story Review Queue';
    region.setAttribute('aria-label',title);region.hidden=true;
    const state=el('p');state.setAttribute('role','status');
    const list=el('ol',undefined,'desk-review-list'),shown=new Set();
    let next='',retryAt='',loading=false;
    const more=button('Load more stories',()=>load(next));more.hidden=true;
    const retry=button('Retry story reviews',()=>load(retryAt));retry.hidden=true;
    region.append(el('h2',title),state,list,more,retry);

    async function load(after='') {
      if(loading||selected||dead)return;
      loading=true;more.disabled=true;retry.hidden=true;
      state.textContent='Loading story reviews…';
      try {
        const page=await request('story_review_queue',after?{after}:{});
        if(!region.isConnected||selected||dead)return;
        region.hidden=!page.can_review;
        if(!after||!page.can_review){list.replaceChildren();shown.clear();}
        for(const item of page.items){
          if(shown.has(item.story_id))continue;
          shown.add(item.story_id);
          const row=el('li',undefined,'desk-review-item');row.dataset.storyId=item.story_id;
          const details=el('div'),actions=el('div',undefined,'desk-actions');
          const reason={blocked:'Task blocked',reopened:'Task reopened'}[item.reason];
          const trigger=reason?reason+' · '+(item.task_title||'Task unavailable'):'Review requested';
          const overdue=item.overdue_count?item.overdue_count+' overdue '+(item.overdue_count===1?'task':'tasks'):'';
          const deadline=item.next_due_epoch?'Next due '+storyDeadline(item.next_due_epoch):'No upcoming deadline';
          details.append(el('h3',item.story_title),el('p',item.production_title),
            el('p',trigger+' · '+storyDeadline(item.review_epoch),'desk-review-trigger'),el('p',[overdue,deadline].filter(Boolean).join(' · ')));
          const params=new URLSearchParams({production:item.production_id,source:item.story_id});
          actions.append(link('Open story',base+'production-desk.php?'+params));
          if(item.task_id){
            params.delete('source');params.set('task',item.task_id);
            actions.append(link('Open task',base+'production-desk.php?'+params));
          }
          row.append(details,actions);list.append(row);
        }
        next=page.next;more.hidden=!next;
        state.textContent=shown.size||next?'':'No stories need review.';
      }catch(e){
        if(!region.isConnected||selected||dead)return;
        if([401,403,419].includes(e.status)){list.replaceChildren();shown.clear();next='';}
        region.hidden=false;more.hidden=true;retry.hidden=false;retryAt=e.status===409?'':after;
        state.textContent=e.message;
      }finally{loading=false;more.disabled=false;}
    }
    void load();return region;
  }
  async function home(after = '') {
    const ticket=++serial;
    const d = await request('list',after ? {after} : {});
    if (!currentRead('',ticket)) return;
    $('desk-title').textContent = 'Production Home'; $('desk-layout-help').hidden = true; stage.hidden = true; $('desk-tools').replaceChildren(); $('desk-bottom').replaceChildren();
    const toolbar = $('desk-toolbar'); toolbar.replaceChildren(button('+ Production',createProduction,'desk-primary'),button('Refresh',async () => {try {await home();} catch(e) {announce(e.message,true);}}));
    if (window.VP3ProductionSpecialistV1) toolbar.append(button('Production Specialist',showProductionSpecialist));
    if (window.VP3ProductionTaskQueueV1) toolbar.append(button('My Production Tasks',()=>showTaskQueue()));
    if (window.VP3ProductionReviewInboxV1) toolbar.append(button('Review Inbox',()=>showReviewInbox()));
    const host = $('desk-home'); if (!after) host.replaceChildren(storyReviewQueue(),el('p','Open a production to work with its shared stories, media and team.'),el('div',undefined,'desk-home-grid'));
    host.querySelector('[data-more]')?.remove(); const grid = host.querySelector('.desk-home-grid');
    for (const p of d.productions) {
      const card = el('article',undefined,'desk-production'); card.append(el('h2',p.title),el('p',p.brief),el('p',p.state === 'archived' ? 'Archived' : Number(p.owner_user_id) === uid ? 'Your production' : 'Shared with you'));
      card.append(button('Open desk',async () => {selectProduction(p.id);try {await refresh();announce('Desk ready. Your layout is private.');}catch(e){announce(e.message,true);}},'desk-primary')); grid.append(card);
    }
    if (!d.productions.length && !after) grid.append(el('p','Create a production to begin.'));
    if (d.next) {const more = button('Load more productions',() => home(d.next));more.dataset.more='';host.append(more);}
    announce('Productions ready.');
  }
  function createProduction() {
    const f = el('form'); open('Create production').append(f); const id = makeId(), operation = makeId();field(f,'Production title','title').required = true;field(f,'Production brief','brief','','textarea',2000);
    submit(f,'Create production',async d => {
      if (busy) return; busy = true;
      try {const r = await request('production_save',{id,expected_revision:0,operation_id:operation,title:d.get('title'),brief:d.get('brief'),project_id:0},root.dataset.productionEndpoint);selectProduction(r.id);await refresh();announce('Production created.');}
      catch(e){announce(e.message,true);f.querySelector('[data-form-status]').textContent=e.message;}finally{busy=false;}
    });
  }
  function render(query = $('desk-tools').querySelector('input[type=search]')?.value || '') {
    $('desk-home').replaceChildren(); $('desk-title').textContent = data.production.title; stage.hidden = false; $('desk-layout-help').hidden = false;
    const toolbar = $('desk-toolbar');toolbar.replaceChildren(button('Production Home',async () => {selectProduction('');await home();}),button('Refresh',async()=>{try{await refresh();announce('Desk refreshed.');}catch(e){announce(e.message,true);}}));
    if (undo && data.production.state === 'active') toolbar.append(button('Undo removal',async()=>{const u=undo;const result=await mutate(u.action,{id:u.id,expected_revision:u.expected_revision});if(result){undo=null;render();}}));
    if (data.production.owner_id === uid) toolbar.append(link('Capture assignments',base+'productions.php?production='+selected));
    if (data.production.owner_id === uid && window.VP3ProductionTaskQueueV1) toolbar.append(button('Team Tasks',()=>showTaskQueue(selected)));
    if (window.VP3ProductionSpecialistV1) toolbar.append(button('Production Specialist',showProductionSpecialist));
    if (data.production.owner_id === uid && window.VP3ProductionReviewInboxV1) toolbar.append(button('Review Inbox',()=>showReviewInbox()));
    const reviews=data.nodes.filter(n=>n.video_delivery?.can_review&&n.video_delivery.state==='pending');
    if (reviews.length) toolbar.append(button('Review videos ('+reviews.length+')',()=>{
      const host=open('Finished videos awaiting review');
      for(const video of reviews)host.append(button(videoLabel(video.video_delivery)+' · '+video.title,()=>inspect(video)));
    }));
    const tools = $('desk-tools'), row = el('div',undefined,'desk-tools-row'), actions = el('div',undefined,'desk-actions'); tools.replaceChildren(row);
    if (data.can_add) actions.append(button('+ Add item',addItem,'desk-primary'),button('+ Knowledge folder',()=>createGroup('folder_create','Knowledge folder'),'desk-quick'),button('+ Story',()=>createGroup('story_create','Story'),'desk-quick'),button('+ Series',()=>createGroup('series_create','Series'),'desk-quick'),button('Connect items',connect,'desk-quick'));
    actions.append(button('Team',team),button('Tidy my layout',tidy));
    const view = el('div',undefined,'desk-view-options'), search = el('input');search.type='search';search.placeholder='Find on this desk';search.setAttribute('aria-label','Find on this desk');search.value=query;search.oninput=()=>renderCards(search.value);
    view.append(search);row.append(actions,view);renderCards(query);renderBottom();
  }
  function cardPosition(n,index,width) {
    const old = positions[n.id], w = Math.min(old?.w || 300, Math.max(240,width-24)), columns = Math.max(1,Math.floor((width-24)/324));
    return {x:Math.max(0,Math.min(old?.x ?? 12+(index%columns)*324,width-w-12)),y:old?.y ?? 12+Math.floor(index/columns)*314,w};
  }
  function renderCards(query = '') {
    if (!data) return; cards.replaceChildren(); const width = stage.clientWidth, mobile = matchMedia('(max-width:767px)').matches;
    const ordered = data.nodes.map((n,i)=>({n,p:cardPosition(n,i,width)})).sort((a,b)=>a.p.y-b.p.y || a.p.x-b.p.x);
    let max = 360;
    for (const {n,p} of ordered) {
      if (query && !(n.title+' '+n.note+' '+types[n.kind]).toLowerCase().includes(query.toLowerCase())) continue;
      const card = el('article',undefined,'desk-card');card.dataset.nodeId=n.id;card.dataset.kind=n.kind;card.dataset.restricted=String(n.restricted);card.style.left=p.x+'px';card.style.top=p.y+'px';card.style.width=p.w+'px';
      const head = el('div',undefined,'desk-card-head'), handle = button('Move',()=>{});handle.className='desk-drag';handle.setAttribute('aria-label','Move '+n.title);handle.title='Drag to arrange. Arrow keys move; Shift moves farther.';head.append(handle);
      if (n.can_delete && data.production.state==='active') {const x=button('×',()=>remove(n),'desk-remove');x.setAttribute('aria-label','Remove my contribution: '+n.title);head.append(x);}
      card.append(head,el('small',(n.video_delivery?'Finished video':types[n.kind])+' · '+(n.mine?'You':memberName(n.contributor_id))+' · '+(n.shared?'Shared':'Private')),el('h2',n.title));
      if(n.readiness){
        const meta=el('p','Editorial review · '+readinessLabels[n.readiness.state]+' · '+readinessCounts(n.readiness)+
          (n.readiness.next_due_epoch?'\nNext due '+storyDeadline(n.readiness.next_due_epoch):''),'desk-story-card-readiness');
        meta.dataset.readiness=n.readiness.state;
        card.append(meta);
      }
      if(n.video_delivery){
        const badge=el('p',videoLabel(n.video_delivery),'desk-video-status');badge.dataset.videoState=n.video_delivery.state;card.append(badge);
      }else card.append(el('p',n.source.summary || (n.source.available ? types[n.kind] : reason(n.source.reason))));
      if(n.folder_id) card.append(el('p','In '+(data.nodes.find(x=>x.id===n.folder_id)?.title || 'Unavailable folder'),'desk-folder-tag'));
      if(n.note)card.append(el('p',n.note));
      if(n.source.task?.due_epoch)card.append(el('p','Due '+taskTime(n.source.task.due_epoch,n.source.task.timezone)));
      if(n.source.progress)card.append(el('p',n.source.progress.required?n.source.progress.completed+' / '+n.source.progress.required+' required captures approved':'No captures requested'));
      if(n.source.review_state)card.append(el('p','Take review: '+n.source.review_state.replaceAll('_',' ')));
      const controls=el('div',undefined,'desk-card-actions');
      if(!n.restricted && (n.source.available||n.kind==='email_filter'&&n.mine))controls.append(button(n.kind==='email_filter'?'Filter & history':'Open',()=>inspect(n)));
      if(n.can_edit && data.can_add && !n.restricted) {
        controls.append(button('Edit',()=>editNode(n)));
        if(n.kind!=='production_task')controls.append(button('Add to folder',()=>groupNode(n)));
      }
      controls.append(button('Card size',()=>resizeCard(n)));
      card.append(controls);cards.append(card);max=Math.max(max,p.y+310);bindMove(handle,card,n,p,mobile);
    }
    if(!data.nodes.length)cards.append(el('p','Add a story, folder or source to begin.','desk-empty'));
    stage.style.height=mobile?'auto':max+'px';requestAnimationFrame(lines);
  }
  function memberName(id) {return id===data.production.owner_id?'Producer':data.members.find(m=>Number(m.user_id)===id)?.display_name || 'Contributor';}
  function reason(code) {return ({private_contribution:'This source is private to its contributor.',source_unavailable:'The original source was removed or access changed.',source_permission_changed:'The original source permission changed.',contributor_unavailable:'The contributor is no longer sharing this source.',music_permission_required:'This track requires its own music permission.',media_file_unavailable:'The original media file is unavailable.'})[code] || 'Source unavailable.';}
  function checkReason(code) {return ({gmail_provider_unavailable:'Gmail could not be reached.',gmail_access_denied:'Gmail read access is unavailable.',filter_or_permission_changed:'The filter or its permissions changed during this check.',desk_capacity_reached:'The desk is full; matches remain in this result.',check_interrupted:'The earlier check did not finish.'})[code] || (code?code.replaceAll('_',' '):'');}
  function lines() {
    const svg=$('desk-lines');svg.replaceChildren();if(!data || matchMedia('(max-width:767px)').matches)return;
    for(const edge of data.edges) {
      const a=cards.querySelector('[data-node-id="'+edge.from_id+'"]'),b=cards.querySelector('[data-node-id="'+edge.to_id+'"]');if(!a||!b)continue;
      const x1=a.offsetLeft+a.offsetWidth/2,y1=a.offsetTop+a.offsetHeight/2,x2=b.offsetLeft+b.offsetWidth/2,y2=b.offsetTop+b.offsetHeight/2;
      const p=document.createElementNS('http://www.w3.org/2000/svg','path');p.setAttribute('d','M '+x1+' '+y1+' C '+x1+' '+(y1+y2)/2+', '+x2+' '+(y1+y2)/2+', '+x2+' '+y2);svg.append(p);
    }
  }
  function allPositions() {const out={...positions};for(const [i,n] of data.nodes.entries())if(!out[n.id])out[n.id]=cardPosition(n,i,stage.clientWidth);return out;}
  async function savePosition(n,p,resizing=false) {
    const next=allPositions();next[n.id]={x:Math.round(p.x),y:Math.round(p.y),w:Math.round(resizing?p.w:positions[n.id]?.w||p.w)};
    const result=await mutate('layout_save',{positions:next,expected_revision:layoutRevision},{message:'Your arrangement is saved. Shared content was preserved.'});
    if(!result) renderCards();
  }
  function tidy() {
    const columns=Math.max(1,Math.floor((stage.clientWidth-24)/324)),next={};
    for(const [i,n] of data.nodes.entries())next[n.id]={x:12+(i%columns)*324,y:12+Math.floor(i/columns)*314,w:300};
    return mutate('layout_save',{positions:next,expected_revision:layoutRevision},{message:'Your cards are arranged. Shared content was preserved.'});
  }
  function bindMove(handle,card,n,p,mobile) {
    handle.onkeydown=e=>{
      if(!['ArrowUp','ArrowDown','ArrowLeft','ArrowRight'].includes(e.key)||busy)return;e.preventDefault();const step=e.shiftKey?100:24;
      const next={...p,x:Math.max(0,Math.min(p.x+(e.key==='ArrowLeft'?-step:e.key==='ArrowRight'?step:0),stage.clientWidth-p.w-12)),y:Math.max(0,Math.min(200000,p.y+(e.key==='ArrowUp'?-step:e.key==='ArrowDown'?step:0)))};
      void savePosition(n,next).then(()=>cards.querySelector('[data-node-id="'+n.id+'"] .desk-drag')?.focus());
    };
    handle.onpointerdown=e=>{
      if(busy||e.button!==0)return;e.preventDefault();handle.setPointerCapture(e.pointerId);card.setAttribute('aria-grabbed','true');drag={pointer:e.pointerId,startX:e.clientX,startY:e.clientY,p:{...p},next:{...p},card,handle};
    };
    handle.onpointermove=e=>{
      if(!drag||drag.pointer!==e.pointerId)return;
      drag.next={...p,x:mobile?p.x:Math.max(0,Math.min(stage.clientWidth-p.w-12,p.x+e.clientX-drag.startX)),y:Math.max(0,Math.min(200000,p.y+e.clientY-drag.startY))};
      if(!mobile){card.style.left=drag.next.x+'px';card.style.top=drag.next.y+'px';stage.style.height=Math.max(stage.clientHeight,drag.next.y+310)+'px';lines();}
      else card.style.transform='translateY('+(e.clientY-drag.startY)+'px)';
    };
    handle.onpointerup=e=>{
      if(!drag||drag.pointer!==e.pointerId)return;const d=drag;drag=null;card.removeAttribute('aria-grabbed');card.style.transform='';
      if(Math.abs(e.clientX-d.startX)+Math.abs(e.clientY-d.startY)>4)void savePosition(n,d.next);else renderCards();
    };
    handle.onpointercancel=()=>{drag=null;renderCards();};
  }
  function resizeCard(n) {
    const f=el('form');open('Card width · your layout').append(f);const p=cardPosition(n,data.nodes.indexOf(n),stage.clientWidth);
    const preferred=positions[n.id]?.w||300,options=[['260','Compact'],['300','Standard'],['420','Wide'],['600','Large']];
    if(!options.some(([v])=>Number(v)===preferred))options.push([String(preferred),'Current width']);
    select(f,'Width','width',options,String(preferred));
    submit(f,'Save card width',d=>savePosition(n,{...p,w:Number(d.get('width')),x:Math.max(0,Math.min(p.x,stage.clientWidth-Number(d.get('width'))-12))},true));
  }
  function createGroup(action,label) {
    const f=el('form');open('Create '+label.toLowerCase()).append(f);const id=makeId();field(f,label+' title','title','', 'text',action==='folder_create'?80:190).required=true;field(f,'Notes','note','','textarea',2000);
    const shared=check(f,action==='folder_create'?'Share read-only access to this Knowledge folder and its current and future items.':'Share this item with production members.','shared',true);
    if(action==='folder_create')f.append(el('p','This folder will also be available in your main Knowledge library.','desk-form-note'));
    submit(f,'Create '+label.toLowerCase(),d=>mutate(action,{id,title:d.get('title'),note:d.get('note'),shared:shared.checked,folder_id:null}));
  }
  async function addItem() {
    const f=el('form');open('Add production item').append(f);
    const quick=el('div',undefined,'desk-actions');quick.append(button('Create Knowledge folder',()=>createGroup('folder_create','Knowledge folder')),button('Create story',()=>createGroup('story_create','Story')),button('Create series',()=>createGroup('series_create','Series')),button('Create relationship',connect));f.append(quick);
    const id=makeId(), kind=select(f,'Item type','kind',Object.entries(types).filter(([k])=>!['series','email_filter','email','production_task'].includes(k)), 'media');
    const sourceHost=el('div'),extra=el('div');f.append(sourceHost);field(f,'Display title (optional)','title');field(f,'Production notes','note','','textarea',2000);
    const shared=check(f,'Share this source’s read-only preview with production members. Knowledge folder sharing includes its current and future items. Email sharing includes message text.','shared',false);f.append(extra);
    if(data.can_route_email)f.append(button('Add incoming email',()=>emailPicker()),button('Create email filter',()=>filterForm()));let generation=0,sourceSelect=null,urlInput=null;
    const load=async()=>{
      const g=++generation,k=kind.value;sourceHost.replaceChildren();sourceSelect=urlInput=null;
      if(k==='youtube'){urlInput=field(sourceHost,'YouTube video or playlist URL','url','','url',500);urlInput.required=true;return;}
      const search=field(sourceHost,'Search your '+types[k].toLowerCase(),'search'),find=button('Search sources',()=>searchSources(false));sourceHost.append(find);
      sourceSelect=select(sourceHost,'Existing source','source',[['','Choose a source']]);let next='';
      const more=button('Load more sources',()=>searchSources(true));more.hidden=true;sourceHost.append(more);
      async function searchSources(append) {
        try {const d=await request('choices',{production_id:selected,kind:k,search:search.value,...(append?{after:next}:{})});if(g!==generation||!dialog.open)return;
          if(!append)sourceSelect.replaceChildren(el('option','Choose a source'));sourceSelect.firstChild.value='';
          for(const r of d.items){const o=el('option',r.title);o.value=String(r.id);sourceSelect.append(o);}next=d.next;more.hidden=!next;
          if(!d.items.length&&!append)announce('No matching '+types[k].toLowerCase()+' sources. Create one in its native workspace first.');
        } catch(e){announce(e.message,true);}
      }
      await searchSources(false);
    };
    kind.onchange=()=>void load();await load();
    submit(f,'Add to desk',d=>{
      if(kind.value!=='youtube'&&!sourceSelect?.value){announce('Choose an existing source.',true);return;}
      const source=sourceSelect?.value || '';
      return mutate('node_add',{id,kind:kind.value,source_id:source,title:d.get('title'),note:d.get('note'),shared:shared.checked,folder_id:null,...(kind.value==='youtube'?{url:urlInput.value}:{})});
    });
  }
  function remove(n) {
    const host=open('Remove your contribution');host.append(el('p','Remove “'+n.title+'” from this production? The original source and other contributors’ items stay saved.'));
    host.append(button('Remove from desk',()=>mutate('node_delete',{id:n.id,expected_revision:n.revision},{undo:{action:'node_restore',id:n.id}})),button('Keep item',()=>dialog.close()));
  }
  function editNode(n) {
    if(n.kind==='email_filter'&&n.mine)return filterForm(n);
    if(n.kind==='production_task')return taskForm(null,n);
    const f=el('form');open('Edit contribution').append(f);field(f,'Display title','title',n.title);field(f,'Production notes','note',n.note,'textarea',2000);
    const shared=check(f,'Share read-only source preview with this production. Folder sharing includes current and future Knowledge items.','shared',n.shared);shared.disabled=!n.mine;
    submit(f,'Save contribution',d=>mutate('node_edit',{id:n.id,expected_revision:n.revision,title:d.get('title'),note:d.get('note'),shared:shared.checked}));
  }
  function groupNode(n) {
    const f=el('form');open('Add to folder, series or story').append(f);select(f,'Shared destination','folder',[['','Desk top level'],...data.nodes.filter(x=>x.id!==n.id&&!x.restricted&&['knowledge_folder','series','story'].includes(x.kind)).map(x=>[x.id,x.title])],n.folder_id||'');
    f.append(el('p','This changes shared desk organization. Filing your own Knowledge item in your own Knowledge folder also updates your library. Other sources stay linked to their original libraries.','desk-form-note'));
    submit(f,'Save shared destination',d=>mutate('node_group',{id:n.id,expected_revision:n.revision,folder_id:d.get('folder')||null}));
  }
  function connect() {
    const f=el('form');open('Connect production items').append(f);const options=data.nodes.filter(n=>!n.restricted).map(n=>[n.id,n.title]),id=makeId();
    select(f,'From item','from',options);select(f,'To item','to',options);field(f,'Relationship','label','Related to','text',120).required=true;
    f.append(el('p','Relationships describe the production. They do not run calls, tasks or if/then automation.','desk-form-note'));
    submit(f,'Connect items',d=>mutate('edge_add',{id,from_id:d.get('from'),to_id:d.get('to'),label:d.get('label')}));
  }
  function taskTime(epoch,timezone) {
    return new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:timezone}).format(epoch*1000)+' '+timezone;
  }
  function taskLocal(epoch,timezone) {
    if(!epoch)return '';
    const formatter=new Intl.DateTimeFormat('en-US',{year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23',timeZone:timezone});
    const values=Object.fromEntries(formatter.formatToParts(epoch*1000).map(part=>[part.type,part.value]));
    return values.year+'-'+values.month+'-'+values.day+'T'+values.hour+':'+values.minute;
  }
  function showTaskQueue(productionId='') {
    const host=el('div');
    open(productionId?'Team Tasks':'My Production Tasks').append(host);
    const version=openVersion;
    const current=()=>dialog.open&&version===openVersion&&(!productionId||selected===productionId);
    taskQueue=window.VP3ProductionTaskQueueV1.mount({host,productionId,current,
      onChange:()=>{if(productionId)void refresh().catch(error=>announce(error.message,true));},
      edit:productionId?async item=>{
        try {
          const result=await request('node_read',{production_id:productionId,id:item.id});
          if(!current())return;
          if(!result.node?.can_edit||result.node.kind!=='production_task')throw Error('This task cannot be edited.');
          taskForm(null,result.node,()=>showTaskQueue(productionId));
        }catch(error){if(current())announce(error.message,true);}
      }:null
    });
  }
  function taskForm(email,task=null,returnToQueue=null) {
    const saved=task?.source.task;
    const timezone=saved?.timezone||Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
    const f=el('form'),id=task?.id||makeId();
    open(task?'Edit production task':'Create task from email').append(f);
    dialog.dataset.nodeId=(task||email).id;
    field(f,'Task title','title',task?.title||'').required=true;
    field(f,'Instructions (optional)','note',task?.note||'','textarea',2000);
    const options=[['0','Unassigned'],[String(uid),'You (owner)'],
      ...data.members.filter(member=>['producer','editor','contributor'].includes(member.role))
        .map(member=>[String(member.user_id),member.display_name||'Team member'])];
    const assignee=select(f,'Assignee','assignee_id',options,saved?.assignee_id??uid);
    field(f,'Due date and time (optional)','due_local',taskLocal(saved?.due_epoch,timezone),'datetime-local');
    const reminder=field(f,'Remind assignee at (optional)','reminder_local',taskLocal(saved?.reminder_epoch,timezone),'datetime-local');
    const setReminder=()=>{
      reminder.disabled=assignee.value==='0'||Boolean(saved?.completed);
      if(assignee.value==='0'||(saved?.completed&&Number(assignee.value)!==saved.assignee_id))reminder.value='';
    };
    assignee.addEventListener('change',setReminder);setReminder();
    f.append(el('p','Times use '+timezone+'. A reminder sends an in-app notification to the assignee.','desk-form-note'));
    if(!task)f.append(el('p','The team can see the task title and instructions. The source email keeps its own sharing settings.','desk-form-note'));
    if(returnToQueue)f.append(button('Back to Team Tasks',()=>{if(!busy)returnToQueue();}));
    submit(f,task?'Save task':'Create task',async d=>{
      const result=await mutate(task?'task_edit':'task_create_from_email',{
        id,expected_revision:(task||email).revision,...(email?{email_id:email.id}:{}),
        title:d.get('title'),note:d.get('note'),assignee_id:Number(assignee.value),due_local:d.get('due_local'),
        reminder_local:reminder.value,timezone
      },{message:task?'Production task updated.':'Production task created.'});
      if(result&&returnToQueue)returnToQueue();
    });
  }
  function showProductionSpecialist(initialStory='',initialView='shots') {
    const host=open('Production Specialist'),version=openVersion;
    productionView=window.VP3ProductionSpecialistV1.mount({host,productionId:selected,initialStory,initialView,
      current:()=>!dead&&dialog.open&&version===openVersion,onChange:()=>{if(selected)void refresh().catch(e=>announce(e.message,true));}});
  }
  function showReviewInbox(filter='pending') {
    const host=open('Production Review Inbox'),version=openVersion;
    reviewInbox=window.VP3ProductionReviewInboxV1?.mount({host,current:()=>!dead&&dialog.open&&openVersion===version,newTab:false,productionId:selected,initialFilter:filter,
      onChange:()=>{if(selected&&dialog.open&&openVersion===version)void refresh().catch(e=>announce(e.message,true));}});
  }
  function taskDetails(host,node) {
    const task=node.source.task;
    host.append(el('p',node.source.summary));
    if(node.note)host.append(el('p',node.note,'desk-preview-text'));
    if(task.due_epoch)host.append(el('p','Due '+taskTime(task.due_epoch,task.timezone)));
    if(task.reminded_epoch)host.append(el('p','Reminder sent '+taskTime(task.reminded_epoch,task.timezone)));
    else if(task.reminder_epoch)host.append(el('p','Reminder set for '+taskTime(task.reminder_epoch,task.timezone)));
    const actions=el('div',undefined,'desk-actions');
    const email=data.nodes.find(n=>n.id===task.email_id);
    const story=data.nodes.find(n=>n.id===task.story_id);
    if(email)actions.append(button('Open source email',()=>inspect(email)));
    else if(!task.video_revision&&!task.video_review)host.append(el('p','Source email unavailable.'));
    if(story)actions.append(button('Open story',()=>inspect(story)));
    if(node.can_edit)actions.append(button('Edit task',()=>taskForm(null,node)));
    if(task.can_update)actions.append(button(task.completed?'Reopen task':'Mark complete',()=>mutate('task_status',{
      id:node.id,expected_revision:node.revision,completed:!task.completed
    },{message:task.completed?'Production task reopened.':'Production task completed.'}),'desk-primary'));
    host.append(actions);
    const queue=window.VP3ProductionTaskQueueV1;
    if(task.video_review) {
      const review=task.video_review;
      host.append(el('p','Priority '+review.priority+'/10 · '+(review.completed?'Review decided':'Awaiting exact video review')));
      const delivery=data.nodes.find(n=>n.id===review.delivery_id);
      if(delivery)actions.append(button('Open exact video',()=>inspect(delivery)));
      actions.append(button('Review Inbox',()=>showReviewInbox(review.state==='approved'?'ready':review.state==='changes_requested'?'revisions':'pending')));
    }
    if(task.video_revision&&queue){
      const productionId=selected,version=openVersion;
      host.append(queue.revisionPanel({...task,id:node.id,production_id:productionId},{
        current:()=>dialog.open&&openVersion===version&&selected===productionId,
        save:async(action,values,message)=>{
          const saved=await mutate(action,{id:node.id,expected_revision:node.revision,...values},{keepDialog:true,message});
          if(saved&&dialog.open&&openVersion===version&&selected===productionId)await inspect(node);
        }
      }));
    }
    if(task.can_view_history&&queue){
      const productionId=selected,version=openVersion;
      host.append(queue.taskHistory({production_id:productionId,id:node.id},{
        expanded:true,current:()=>dialog.open&&openVersion===version&&selected===productionId,
        resume:revision=>mutate('task_progress',{id:node.id,expected_revision:revision,progress:'in_progress',note:''},{message:'Production task resumed.'})
      }));
    }else if(task.progress_note)host.append(el('p',task.progress_note,'vp3-production-task-note'));
    if(task.can_progress&&queue)host.append(queue.progressForm(task,values=>
      mutate('task_progress',{id:node.id,expected_revision:node.revision,...values},{message:'Production task progress updated.'})));
  }
  function storyReadiness(host,node) {
    const state=node.readiness,version=openVersion;
    const section=el('section',undefined,'desk-story-readiness');
    const heading=el('h3','Story readiness');
    section.setAttribute('aria-label','Story readiness');
    const label=el('strong',readinessLabels[state.state]);
    label.dataset.readiness=state.state;
    const actions=el('div',undefined,'desk-actions');
    if(data.role==='owner'&&window.VP3ProductionSpecialistV1){
      actions.append(button('Shot list',()=>showProductionSpecialist(node.id)));
      if(data.production.state==='active')actions.append(button('Draft rough cut from this story',()=>showProductionSpecialist(node.id,'cut')));
    }
    actions.append(button('Refresh readiness',async()=>{
      if(busy)return;
      await refresh();
      if(dialog.open&&openVersion===version)await inspect(node);
    }));
    section.append(heading,el('span','Editorial review · '),label,el('p',readinessCounts(state)));
    if(node.source?.progress){const p=node.source.progress;section.append(el('p',p.required?p.completed+' / '+p.required+' required captures approved':'No captures requested'));}
    if(state.next_due_epoch)section.append(el('p','Next due '+storyDeadline(state.next_due_epoch)));
    if(state.review_token&&state.state!=='ready'){
      const form=el('form');
      submit(form,'Mark Ready',async()=>{
        const saved=await mutate('story_mark_ready',{id:node.id,expected_revision:node.revision,review_token:state.review_token},
          {keepDialog:true,message:'Story marked Ready.'});
        if(saved&&dialog.open&&openVersion===version)await inspect(node);
      });
      actions.append(form);
    }
    section.append(actions);
    const active=el('ul',undefined,'desk-story-tasks');
    const finished=el('ul',undefined,'desk-story-tasks');
    for(const task of state.tasks){
      const row=el('li');
      row.append(button(task.title,()=>inspect({...task,kind:'production_task'})),el('p',
        [storyTaskLabels[task.progress],...(task.overdue?['Overdue']:[]),...(task.due_epoch?['Due '+taskTime(task.due_epoch,task.timezone)]:[])].join(' · ')));
      (task.progress==='completed'?finished:active).append(row);
    }
    section.append(active.childElementCount?active:el('p','No open production tasks.'));
    if(finished.childElementCount){
      const more=el('details');
      more.append(el('summary','Completed production tasks'),finished);
      section.append(more);
    }
    host.append(section);
  }
  function finishedVideo(host,n){
    const video=n.video_delivery,version=openVersion,pid=selected;
    const section=el('section',undefined,'desk-video-delivery');
    section.setAttribute('aria-label','Finished video review');
    section.append(el('h3','Finished video'),el('strong',videoLabel(video),'desk-video-status'));
    if(video.story?.title)section.append(el('p','Story · '+video.story.title));
    const actions=el('div',undefined,'desk-actions');
    const refreshReview=async()=>{if(dialog.open&&openVersion===version&&selected===pid)await inspect(n);};
    actions.append(button('Refresh review',refreshReview));
    const download=link('Download MP4',n.source.preview_url);
    download.download='Video-version-'+video.version+'.mp4';actions.append(download);
    if(video.editor_url)actions.append(link('Open video project',video.editor_url));
    if(video.revision_task_id){
      const assignment=data.nodes.find(x=>x.id===video.revision_task_id);
      if(assignment)actions.append(button('Open revision task',()=>inspect(assignment)));
    }
    if(video.can_share)actions.append(button('Share for review',async()=>{
      const saved=await mutate('video_submit',{id:n.id,expected_revision:n.revision},{keepDialog:true,message:'Video shared with the production team.'});
      if(saved)await refreshReview();
    },'desk-primary'));
    section.append(actions);
    if(video.can_review&&video.review_token){
      const review=el('form'),note=field(review,'Review notes','note','','textarea',1000);
      note.placeholder='Describe the changes needed, or leave blank to approve.';
      const status=el('p');status.dataset.formStatus='';status.setAttribute('role','status');
      const decide=async decision=>{
        if(busy)return;
        if(decision==='request_revisions'&&!note.value.trim()){status.textContent='Enter the revisions needed.';note.focus();return;}
        const saved=await mutate('video_review',{id:n.id,expected_revision:n.revision,review_token:video.review_token,decision,note:note.value},
          {keepDialog:true,message:decision==='approve'?'Finished video approved.':'Revision requested and assigned in Tasks & Lists.'});
        if(saved)await refreshReview();
      };
      review.append(button('Approve',()=>decide('approve'),'desk-primary'),button('Request revisions',()=>decide('request_revisions')),status);
      review.onsubmit=e=>e.preventDefault();
      section.append(review);
    }
    if(video.decisions?.length){
      section.append(el('h4','Recent review decisions'));
      const decisions=el('ol');
      for(const decision of video.decisions){
        const row=el('li');
        row.append(el('strong',videoLabels[decision.decision]||'Review'),el('small',storyDeadline(Number(decision.created_epoch))));
        if(decision.note)row.append(el('p',decision.note,'desk-preview-text'));
        decisions.append(row);
      }
      section.append(decisions);
    }
    if(data.role==='owner'&&n.shared&&window.VP3ProductionSpecialistV1) section.append(window.VP3ProductionSpecialistV1.receipts(pid,n.id,()=>dialog.open&&version===openVersion&&selected===pid));
    section.append(el('h4','Version history'));
    const versions=el('ol',undefined,'desk-video-versions');
    for(const item of video.versions||[]){
      const row=el('li');
      row.append(el('strong',videoLabel(item)),el('p',item.title));
      if(item.id!==n.id&&item.available)row.append(button('Open version '+item.version,()=>inspect({...item,kind:'media'})));
      else if(item.id===n.id)row.append(el('small','Viewing this version'));
      versions.append(row);
    }
    section.append(versions);host.append(section);
  }
  async function inspect(n) {
    if(n.kind==='email_filter')return filterHistory(n);
    const host=open(n.title),version=openVersion;dialog.dataset.nodeId=n.id;host.append(el('p','Loading source…'));
    try {
      const d=await request(n.kind==='email'?'email_read':'node_read',{production_id:selected,id:n.id});if(!dialog.open||version!==openVersion)return;
      host.replaceChildren();
      if(n.kind==='email'){
        host.append(el('h3',d.message.subject),el('p',d.message.from));
        const actions=el('div',undefined,'desk-actions');
        if(d.can_create_task)actions.append(button('Create task from email',()=>taskForm({...n,revision:d.revision}),'desk-primary'));
        if(n.source.url)actions.append(link('Open email in Gmail',n.source.url,true));
        for(const task of data.nodes.filter(x=>x.source.task?.email_id===n.id))actions.append(button(task.title,()=>inspect(task)));
        host.append(actions,el('p',d.message.body,'desk-preview-text'));
        if(d.attachments.length)host.append(el('p','Attachments: '+d.attachments.join(', ')));
        return;
      }
      if(n.kind==='production_task'){taskDetails(host,d.node);return;}
      n=d.node;
      if(n.kind==='media'){const tag=n.source.media_type==='photo'?'img':n.source.media_type==='video'?'video':'audio',media=el(tag);media.className='desk-preview-media';media.src=n.source.preview_url;if(tag==='img')media.alt=n.title;else{media.controls=true;media.preload='metadata';}host.append(media);}
      if(n.source.url)host.append(link(['music','playlist'].includes(n.kind)?'Open in VP3 Player':n.kind==='youtube'?'Open in YouTube':'Open original source',n.source.url,!!n.source.external));
      if(n.video_delivery)finishedVideo(host,n);
      const list=el('div');host.append(list);
      const append=(detail)=>{for(const item of detail.items){const section=el('section');section.append(el('h3',item.title),el('p',item.text||'','desk-preview-text'));if(item.url)section.append(link('Open track',item.url));list.append(section);}if(detail.next)list.append(button('Load more source items',async e=>{const next=await request('node_read',{production_id:selected,id:n.id,after:detail.next});list.lastChild.remove();append(next.detail);}));};
      append(d.detail);
      const shownTasks=new Set(d.node.readiness?.tasks.map(task=>task.id));
      if(d.node.readiness)storyReadiness(host,d.node);
      const videos=n.video_story_id?data.nodes.filter(x=>x.video_delivery?.story?.id===n.video_story_id&&!x.restricted):[];
      if(videos.length){host.append(el('h3','Finished videos'));for(const video of videos)host.append(button(videoLabel(video.video_delivery)+' · '+video.title,()=>inspect(video)));}
      const shownVideos=new Set(videos.map(video=>video.id));
      const children=data.nodes.filter(x=>x.folder_id===n.id&&!x.restricted&&!shownTasks.has(x.id)&&!shownVideos.has(x.id));if(children.length){host.append(el('h3','Attached on this desk'));for(const child of children)host.append(button(child.title,()=>inspect(child)));}
      const edges=data.edges.filter(e=>e.from_id===n.id||e.to_id===n.id);if(edges.length){host.append(el('h3','Relationships'));for(const e of edges){const p=el('p',e.label+' · '+(data.nodes.find(x=>x.id===(e.from_id===n.id?e.to_id:e.from_id))?.title||'Unavailable item'));if(e.can_delete&&data.can_add)p.append(button('Remove relationship',()=>mutate('edge_delete',{id:e.id,expected_revision:e.revision},{undo:{action:'edge_restore',id:e.id}})));host.append(p);}}
    }catch(e){if(dialog.open&&version===openVersion)host.replaceChildren(el('p',e.message));announce(e.message,true);}
  }
  function emailPicker(initialRef='') {
    if(!data?.can_route_email)return;
    const pid=selected,host=el('section');open('Add incoming email').append(host);const version=openVersion;
    window.VP3ProductionEmailV1?.picker(host,{productionId:pid,initialRef,isCurrent:()=>dialog.open&&selected===pid&&openVersion===version,
      onAdded:async(result,message)=>{dialog.close();await refresh();announce(message);}});
  }
  async function filterForm(n=null) {
    if(!data?.can_route_email){announce('Only the production owner can manage sender rules.',true);return;}
    const f=el('form');open(n?'Edit email filter':'Create email filter').append(f);const cfg=n?.filter?.config || {},id=n?.id||makeId();
    const connections=await request('choices',{production_id:selected,kind:'email_filter'});if(!dialog.open)return;
    field(f,'Filter title','title',n?.title||'Production email').required=true;
    const account=select(f,'Connected Gmail account','connection_id',connections.items.map(r=>[String(r.id),r.title]),n?.filter?.connection_id||connections.items[0]?.id||'');
    field(f,'Exact email addresses (one per line)','addresses',(cfg.addresses||[]).join('\n'),'textarea',5100).required=true;
    f.append(el('p','Only the production owner manages sender rules. Match incoming From addresses in your connected inbox. Sent mail, drafts, spam and trash are excluded.','desk-form-note'));
    field(f,'Subject contains (optional)','subject',cfg.subject||'','text',120);field(f,'Gmail label (optional)','label',cfg.label||'','text',80);
    field(f,'From date (UTC, inclusive)','after_date',cfg.after_date||'','date');field(f,'Before date (UTC, exclusive)','before_date',cfg.before_date||'','date');
    const watch=check(f,'Automatically check this saved filter every 5 minutes while the Cloud agent worker and Gmail permissions allow it.','watch',cfg.watch||false);
    const share=check(f,'Share matching emails with this production. Existing private assignments stay private. Members can read shared message text. Clearing this withdraws references created by this filter.','share',cfg.share_matches||false);
    f.append(el('p','Results stay private unless you enable sharing. Each check reads up to 25 provider results; use More results to continue. Gmail Inbox Review settings are preserved.','desk-form-note'));
    submit(f,'Save email filter',d=>{if(!account.value){announce('Connect Gmail with read permission before adding a filter.',true);return;}
      return mutate('filter_save',{id,expected_revision:n?.revision||0,title:d.get('title'),connection_id:Number(account.value),addresses:d.get('addresses').split(/[\n,;]+/).map(x=>x.trim()).filter(Boolean),direction:'from',subject:d.get('subject'),label:d.get('label'),after_date:d.get('after_date'),before_date:d.get('before_date'),watch:watch.checked,share_matches:share.checked});});
  }
  function filterHistory(n) {
    const host=open(n.title),f=n.filter;dialog.dataset.nodeId=n.id; if(!f){host.append(el('p','Only the filter owner can see its addresses and check history.'));return;}
    host.append(el('p',f.config.addresses.join(', ')),el('p',(f.config.watch?'Automatic checks on':'Manual checks only')+' · '+(f.config.share_matches?'New matching emails will be shared; existing private assignments stay private.':'Results are private')));
    const run=async previous=>{
      if(busy)return;busy=true;const key='email:'+n.id+':'+(previous||'');if(!intents.has(key))intents.set(key,makeId());announce('Checking saved email filter…');
      try{const result=await request('email_check',{production_id:selected,id:n.id,check_id:intents.get(key),...(previous?{previous_check:previous}:{})});intents.delete(key);dialog.close();await refresh();announce(result.state==='complete'?'Email check complete · '+result.count+(result.count===1?' match.':' matches.'):'Email check '+result.state+' · '+checkReason(result.reason),result.state!=='complete');}
      catch(e){announce(e.message,true);host.append(el('p',e.message));}finally{busy=false;}
    };
    if(n.source.available&&data.can_route_email&&!f.review_required)host.append(button('Check now',()=>run('')));
    if(data.can_route_email)host.append(button('Edit filter',()=>filterForm(n)));
    if(n.mine&&data.production.state==='active')host.append(button('Stop automatic checks',()=>mutate('filter_pause',{id:n.id,expected_revision:n.revision})));
    if(!n.email_owner_control)host.append(el('p','This earlier contributor rule is stopped. Only the production owner can route incoming email.'));
    else if(f.review_required)host.append(el('p','Review this earlier rule and save incoming From addresses before checking it.'));
    if(f.more&&n.source.available&&data.can_route_email&&!f.review_required)host.append(button('More results',()=>run(f.check_id)));
    for(const m of f.results){const item=el('section',undefined,'desk-email-match');item.append(el('h3',m.subject||'Email'),el('p',m.from),el('p',m.snippet));if(m.picker_ref&&data.can_route_email)item.append(button('Review and add email',()=>emailPicker(m.picker_ref)));host.append(item);}
    host.append(el('h3','Result history (latest 20)'));if(!f.history.length)host.append(el('p','No checks yet. Saving a filter does not read email.'));
    for(const r of f.history)host.append(el('p',new Date(r.created_epoch*1000).toLocaleString()+' · '+r.state+' · '+r.count+' matches'+(r.reason?' · '+checkReason(r.reason):'')+(r.current?'':' · Earlier filter revision')));
  }
  function team() {
    const host=open('Production team');host.append(el('p','Owner / Producer manages the team. Editors organize shared content. Contributors add content. Viewers can read and arrange their own desk. Only the original contributor can remove a contribution.'));
    host.append(el('p','Production owner · '+(data.production.owner_id===uid?'You':'Account '+data.production.owner_id)));
    for(const m of data.members){const p=el('p',m.display_name+' · '+m.role);if(data.can_manage&&Number(m.user_id)!==uid)p.append(button('Remove member',()=>mutate('member_remove',{user_id:Number(m.user_id),expected_revision:Number(m.revision)})),button('Change role',()=>memberForm(m)));host.append(p);}
    if(data.can_manage)host.append(button('Add member',()=>memberForm(null)));
  }
  function memberForm(member) {
    const f=el('form');open(member?'Change member role':'Add production member').append(f);field(f,'Exact VP3 account email','email','','email').required=true;
    select(f,'Role','role',[['contributor','Contributor'],['editor','Editor'],['viewer','Viewer'],...(data.role==='owner'?[['producer','Producer']]:[])],member?.role||'contributor');
    f.append(el('p','Adding an existing account grants access to shared production content. No email invitation is sent.','desk-form-note'));
    submit(f,'Save team member',d=>mutate('member_save',{email:d.get('email'),role:d.get('role'),expected_revision:Number(member?.revision||0)}));
  }
  function renderBottom() {
    const host=$('desk-bottom');host.replaceChildren();const removed=el('details');removed.append(el('summary','Your removed contributions'));if(!data.removed.length)removed.append(el('p','No removed contributions.'));
    for(const n of data.removed){const p=el('p',types[n.kind]+' · '+n.id.slice(0,8));if(data.can_add)p.append(button('Restore contribution',()=>mutate('node_restore',{id:n.id,expected_revision:Number(n.revision)})));removed.append(p);}host.append(removed);
    const activity=el('details'),list=el('ol',undefined,'desk-history');activity.append(el('summary','Production activity'),list);host.append(activity);appendHistory(list,historyRows,historyCursor);
  }
  function appendHistory(list,rows,next) {
    for(const r of rows)list.append(el('li',new Date(Number(r.created_epoch)*1000).toLocaleString()+' · '+memberName(Number(r.user_id))+' · '+r.label.replaceAll('_',' ')));
    if(next) {
      const more=button('Earlier activity',async()=>{
        more.disabled=true;const pid=selected,ticket=serial;
        try{
          const d=await request('activity_page',{production_id:pid,activity_after:next});
          if(!currentRead(pid,ticket)||!more.isConnected)return;
          const seen=new Set(historyRows.map(r=>r.id)), rows=d.activity.filter(r=>!seen.has(r.id));
          historyRows.push(...rows);historyCursor=d.activity_next;historyExpanded=true;
          more.remove();appendHistory(list,rows,historyCursor);
        }finally{more.disabled=false;}
      });
      list.append(more);
    }
  }
  let resizeTimer;window.addEventListener('resize',()=>{clearTimeout(resizeTimer);resizeTimer=setTimeout(()=>{if(!drag)renderCards($('desk-tools').querySelector('input[type=search]')?.value||'');},120);});
  const timer=setInterval(async()=>{
    if(dead||busy||polling||!selected||!data||document.hidden||navigator.onLine===false)return;
    const pid=selected,ticket=serial;polling=true;
    try{
      const d=await request('read',{production_id:pid,if_snapshot:data.snapshot});
      if(currentRead(pid,ticket)&&!busy&&!drag&&!d.unchanged)applyDesk(d);
    }catch(e){if(currentRead(pid,ticket))announce(e.message,true);}
    finally{polling=false;}
  },15000);
  window.addEventListener('pagehide',()=>{dead=true;clearInterval(timer);clearTimeout(resizeTimer);for(const c of requests)c.abort();clearDesk();},{once:true});
  window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
  void refresh().then(async()=>{
    if(!selected)return;
    announce('Desk ready. Your layout is private.');
    const current=new URL(location.href),task=current.searchParams.get('task'),source=current.searchParams.get('source');
    if(task||source){
      current.searchParams.delete('task');current.searchParams.delete('source');history.replaceState(null,'',current);
      const node=data.nodes.find(n=>n.id===(task||source) && (task?n.kind==='production_task':['email','story','media'].includes(n.kind)) && n.source.available && !n.restricted);
      if(node)await inspect(node);
      else announce(task?'Production task unavailable.':'Production source unavailable.',true);
    }
  }).catch(e=>announce(e.message,true));
})();
