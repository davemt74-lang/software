(() => {
  'use strict';
  if (window.VP3TaskWorkspaceV1) return;
  const cfg = window.VP3_ORB_CONFIG || {};
  const el = (tag, text = '', cls = '') => { const n = document.createElement(tag); n.textContent = text; n.className = cls; return n; };
  const button = (label, click) => { const n = el('button', label); n.type = 'button'; n.addEventListener('click', click); return n; };
  const zone = () => cfg.taskControlsTimezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
  const requestId = () => crypto.randomUUID();
  async function request(scope, payload, signal) {
    const endpoint = cfg.taskControlsEndpoint; if (!endpoint) throw Error('Task controls are unavailable. Refresh this page.');
    const url = new URL(endpoint, location.href); if (url.origin !== location.origin) throw Error('Invalid task controls address.');
    const response = await fetch(url, {method:'POST',credentials:'same-origin',cache:'no-store',signal,headers:{'Content-Type':'application/json'},
      body:JSON.stringify({...payload,csrf_token:cfg.csrf,owner_key:String(scope.owner),agent_id:scope.agent,conversation_id:scope.cid})});
    const data = await response.json(); if (!response.ok || data.ok !== true) { const error = Error(data.error || 'This change could not be verified.'); error.status = response.status; throw error; } return data;
  }
  function daysControl(record, act) {
    const row = el('div','','vp3-task-days'), select = el('select');
    select.setAttribute('aria-label','Days until reminder for ' + record.title);
    for (let day = 1; day <= 30; day++) { const option = el('option',String(day)); option.value = String(day); select.append(option); }
    row.append(button('Remind in',() => act({action:'remind',schedule:{days:Number(select.value),timezone:zone(),recurrence:'none',delivery:'both'}})),select,el('span','days'));
    return row;
  }
  function mount({host,scope,current,onChange = () => {},shoppingTraining=false,practiceListId=0,listAlertsOnly=false}) {
    let disposed = false, generation = 0, controller = null, dictation = null, busy = false, pending = null;
    let productionQueue = null, reviewInbox = null;
    let collection = listAlertsOnly ? 'lists' : 'tasks', filter = 'active', search = '', list = null, items = [], cursor = null, view = 'inventory', record = null, dayView = 'all';
    const selected = new Map();
    // Keep the visibility picker alive across the inventory read after a save.
    // Replacing a disabled picker can lose the next selection on Archive or Restore.
    const visibility = el('select');
    visibility.setAttribute('aria-label','Task visibility');
    for (const key of ['active','completed','archived','all']) {
      const option=el('option',key[0].toUpperCase()+key.slice(1));
      option.value=key;
      visibility.append(option);
    }
    visibility.addEventListener('change',()=>{filter=visibility.value;void load();});
    const root = el('section','','vp3-task-workspace'), status = el('p','','vp3-task-status'), body = el('div'), nav = el('nav','','vp3-task-toolbar');
    root.dataset.taskWorkspace = ''; status.setAttribute('role','status'); nav.setAttribute('aria-label','Tasks and lists controls');
    root.append(nav,status,body); host.replaceChildren(root);
    const live = () => !disposed && root.isConnected && current();
    function endVoice() { dictation?.cancel(); dictation = null; }
    function notice(text) { if (live()) status.textContent = text; }
    function toolbar() {
      if (view !== 'production') { productionQueue?.dispose(); productionQueue = null; }
      if (view !== 'review') { reviewInbox?.dispose(); reviewInbox=null; }
      nav.replaceChildren();
      if (view !== 'inventory') { nav.append(button('Back',() => { endVoice(); view = 'inventory'; void load(); })); return; }
      if (listAlertsOnly) return;
      nav.append(button('Specialist Training',()=>practiceView()));
      if (list) nav.append(button('All lists',() => { list = null; collection = 'lists'; void load(); }),el('strong',list.title));
      else for (const [key,label] of [['tasks','Tasks'],['lists','Lists'],['reminders','Reminders']]) { const b = button(label,() => { collection = key; void load(); }); b.setAttribute('aria-pressed',String(collection === key)); nav.append(b); }
      if (window.VP3ProductionTaskQueueV1) nav.append(button('My Production Tasks',showProductionTasks));
      if (window.VP3ProductionReviewInboxV1) nav.append(button('Review Inbox',showReviewInbox));
      nav.append(button('+ Task',() => create('task')),button('+ List',() => create('list')),button('Templates',() => catalogView('templates')),button('Routines',() => catalogView('routines')));
    }
    function showProductionTasks() {
      if (!live() || busy) return;
      endVoice();controller?.abort();++generation;notice('');
      view = 'production';record = null;toolbar();
      productionQueue = window.VP3ProductionTaskQueueV1.mount({host:body,newTab:true,current:()=>live()&&view==='production'});
    }
    function showReviewInbox() {
      if(!live()||busy)return;
      endVoice();controller?.abort();++generation;notice('');view='review';record=null;toolbar();
      reviewInbox=window.VP3ProductionReviewInboxV1.mount({host:body,newTab:true,current:()=>live()&&view==='review',onChange:()=>onChange()});
    }
    async function command(target,payload,after) {
      if (!live() || busy) return; busy = true; controller?.abort(); ++generation; endVoice(); notice('Saving…');
      const base = {...payload,...(target?.id ? {kind:target.kind,id:target.id,revision:target.revision} : {})};
      const signature = JSON.stringify(base); if (!pending || pending.signature !== signature) pending = {signature,payload:{...base,request_id:requestId()}};
      root.setAttribute('aria-busy','true'); const disabled = [...root.querySelectorAll('input,select,textarea,button')].map(n => [n,n.disabled]); disabled.forEach(([n]) => n.disabled = true);
      try {
        const data = await request(scope,pending.payload); if (!live()) return;
        pending = null; if(after)notice(data.message); window.VP3TaskNotes?.refresh?.();
        if (payload.action === 'save' && data.record?.kind === 'list') { collection = 'lists'; list = null; }
        if (payload.action === 'save' && data.record?.kind === 'task') collection = 'tasks';
        if (data.record) { window.dispatchEvent(new CustomEvent('vp3:task-record-changed',{detail:{kind:data.record.kind,id:data.record.id}})); onChange(data.record); }
        if (payload.action === 'bulk') selected.clear();
        if (after) await after(data.record,data); else { view = 'inventory'; await load(false,true); notice(data.message); }
      } catch (error) {
        if (!live()) return; notice(error.message);
        if ([401,403,419].includes(error.status)) { endVoice(); body.replaceChildren(); }
        else if (error.status === 409 && record?.id && !body.querySelector('[data-task-reload]')) { const reload = button('Reload saved item',() => edit(record)); reload.dataset.taskReload = ''; body.append(reload); }
      } finally { busy = false; if (live()) { root.removeAttribute('aria-busy'); disabled.forEach(([n,was]) => { if(n.isConnected || n===visibility)n.disabled = was; }); } }
    }
    function card(item) {
      const article = el('article','','vp3-task-entry'), actions = el('div','','vp3-task-toolbar'); article.dataset.taskRecord = item.kind + ':' + item.id;
      if (item.kind !== 'reminder') {
        const label = el('label','','vp3-task-selection'), checkbox = el('input'); checkbox.type = 'checkbox'; checkbox.setAttribute('aria-label','Select '+item.title); checkbox.checked = selected.has(item.kind+':'+item.id);
        checkbox.addEventListener('change',() => { const key=item.kind+':'+item.id; if (checkbox.checked) { if (selected.size>=20) { checkbox.checked=false; notice('Select up to 20 items.'); return; } selected.set(key,item); } else selected.delete(key); updateSelection(); }); label.append(checkbox,el('span','Select')); article.append(label);
      }
      article.append(el('strong',item.title),el('small',(item.archived_at ? 'Archived · ' : '') + item.status.replaceAll('_',' ') + ' · Priority ' + item.priority_rating + (item.priority_rating === 10 ? ' — Urgent' : '')));
      if (item.due_at) article.append(el('small','Due: ' + item.due_at));
      if (item.reminder) { const r = item.reminder; article.append(el('small','Reminder: ' + r.status + (r.next_at ? ' · ' + new Date(r.next_at).toLocaleString(undefined,{timeZone:r.timezone}) : '') + ' · ' + r.timezone + ' · ' + (r.repeat_label || r.recurrence))); }
      const act = payload => command(item,payload);
      if (item.kind==='task'&&!item.archived_at&&!['completed','cancelled'].includes(item.status)
          &&window.VP3PhoneDelegationV1&&!shoppingTraining&&!listAlertsOnly) {
        actions.append(button('Assign to phone',event=>{
          if(!event.isTrusted||!live())return;
          if(!window.VP3PhoneDelegationV1.saved(scope,item))status.textContent='Open Tasks & Lists from your private Main Feed to delegate this task.';
        }));
      }
      if (item.kind === 'list') actions.append(button('Share with phones',() => shareView(item)),button('Follow-through',() => followthroughView(item)));
      if (['task','list'].includes(item.kind)&&!item.archived_at&&Number(scope.agent)===0)
        actions.append(button(item.kind==='list'?'Request list research':'Request item research',()=>act({action:'research_interest'})));
      if (list&&!list.archived_at&&item.kind==='task'&&!item.archived_at)
        actions.append(button('Approved replacement',()=>replacementView(item)));
      if (list&&!list.archived_at&&item.kind==='task'&&!item.archived_at&&Number(scope.agent)===0)
        actions.append(button('Add places',()=>itemPlacesView(item)));
      if (item.kind==='list'&&!item.archived_at&&Number(scope.agent)===0) actions.append(button('Attach to a place',()=>placeView(item)));
      if (item.reminder) actions.append(button('History & follow-ups',() => historyView(item)));
      if (item.archived_at) actions.append(button('Restore',() => act({action:'restore'})));
      else {
        if (item.kind === 'list') actions.append(button('Open list',() => showList(item)),button('+ Add item',() => { list = item; create('task'); }),button('Save as template',() => templateView(item)));
        if (item.kind !== 'reminder') actions.append(button('Edit',() => edit(item)));
        if (item.kind === 'task') actions.append(button(['completed','cancelled'].includes(item.status) ? 'Reopen' : 'Complete task',() => act({action:'status',status:['completed','cancelled'].includes(item.status) ? 'open' : 'completed'})));
        if (item.kind !== 'task' || !['completed','cancelled'].includes(item.status)) {
          actions.append(button('Set reminder',() => schedule(item)));
          article.append(daysControl(item,act));
          if (item.reminder?.status === 'active') actions.append(button('Pause reminder',() => act({action:'pause'})));
          if (item.reminder?.status === 'paused' && item.reminder.recurrence !== 'none') actions.append(button('Resume reminder',() => act({action:'resume'})));
        }
        actions.append(button('Archive',() => act({action:'archive'})));
      }
      article.append(actions); return article;
    }
    function inventory() {
      toolbar(); body.replaceChildren();
      if (listAlertsOnly) {
        body.append(...items.map(item => button(item.title,() => followthroughView(item))));
        if (!items.length) body.append(el('p','No active lists for this Agent.'));
        if (cursor) body.append(button('Load more lists',() => load(true)));
        return;
      }
      const controls = el('div','','vp3-task-toolbar');
      visibility.value=filter;
      const form = el('form','','vp3-task-search'), input = el('input'); input.type = 'search'; input.value = search; input.placeholder = 'Search saved items'; input.setAttribute('aria-label','Search tasks and lists');
      const submit = el('button','Search'); submit.type = 'submit'; form.append(input,submit); form.addEventListener('submit',event => { event.preventDefault(); search = input.value.trim(); void load(); });
      controls.append(visibility,form); body.append(controls);
      const dates = el('nav','','vp3-task-toolbar'); dates.setAttribute('aria-label','Daily task views');
      for(const [key,label] of [['all','All dates'],['today','Today'],['overdue','Overdue'],['upcoming','Upcoming']]){const b=button(label,()=>{dayView=key;void load();});b.setAttribute('aria-pressed',String(dayView===key));dates.append(b);} body.append(dates,el('small','Dates shown in '+zone()));
      const selection=el('div','','vp3-task-toolbar');selection.dataset.taskSelection='';body.append(selection);updateSelection();
      if (list) body.append(el('small',list.archived_at ? 'This list is archived. Restore it to add items. Its tasks keep their own state.' : 'List items use the same saved tasks as Chat.'));
      for (const item of items) body.append(card(item));
      if (!items.length) body.append(el('p','No matching saved items.'));
      if (cursor) body.append(button('Load more',() => load(true)));
    }
    async function load(more = false,keepStatus = false) {
      if (!live()) return; endVoice(); view = 'inventory'; record = null; controller?.abort(); controller = new AbortController(); const token = ++generation;
      toolbar(); if (!keepStatus) notice('Loading saved items…');
      const finishRead=window.VP3ChatConnectionDiagnosticsV1?.beginReport?.('tasks-inventory',scope);
      try {
        if(!more)selected.clear();
        const data = await request(scope,{action:'list',collection,filter,search,list_id:list?.id || 0,cursor:more ? cursor || '' : '',day_view:dayView,timezone:zone()},controller.signal);
        if (!live() || token !== generation) return;
        items = more ? [...new Map([...items,...data.items].map(item => [item.kind+':'+item.id,item])).values()] : data.items; cursor = data.next_cursor; inventory(); if (!keepStatus) notice('');
        finishRead?.('loaded',null,data.items.length);
      } catch (error) {
        finishRead?.(error.name==='AbortError'?'cancelled':[401,403,419].includes(error.status)?'access denied':error.status?'HTTP error':error instanceof SyntaxError?'invalid response':'network error',error.status);
        if (live() && token === generation && error.name !== 'AbortError') { if ([401,403,419].includes(error.status)) body.replaceChildren(); notice(error.message); } }
      finally {finishRead?.('cancelled');}
    }
    function updateSelection(){
      const host=body.querySelector('[data-task-selection]');if(!host)return;host.replaceChildren(el('span',selected.size+' selected'));
      if(selected.size)host.append(button('Review selected',bulkView),button('Clear selection',()=>{selected.clear();inventory();}));
    }
    function bulkView(){
      if(busy||!live()||!selected.size)return;endVoice();controller?.abort();++generation;view='bulk';toolbar();body.replaceChildren();
      const rows=[...selected.values()],form=el('form','','vp3-task-editor');form.append(el('h3','Review '+rows.length+' selected items'));
      for(const row of rows)form.append(el('p',row.title));
      form.append(el('small','All selected changes are saved together. If an item changed, refresh the selection.'));
      const op=field(form,'Bulk action','select');for(const [key,label] of [['complete','Complete tasks'],['archive','Archive'],['remind','Remind in days'],['priority','Set priority'],['add','Add to list'],...(list?[['move','Move from this list']]:[])]){const o=el('option',label);o.value=key;op.append(o);}
      const days=field(form,'Days until reminders','select');for(let i=1;i<=30;i++){const o=el('option',String(i));o.value=String(i);days.append(o);}
      const rating=field(form,'Selected priority (10 is urgent)','select');for(let i=1;i<=10;i++){const o=el('option',String(i));o.value=String(i);rating.append(o);}rating.value='5';
      const destination=field(form,'Destination list','select'),lists=new Map();let next='',loading=false;
      const more=button('Load more destination lists',async()=>{if(loading)return;loading=true;try{const data=await request(scope,{action:'list',collection:'lists',filter:'active',cursor:next});if(!live()||!form.isConnected)return;for(const r of data.items)if(!lists.has(r.id)){lists.set(r.id,r);const o=el('option',r.title);o.value=String(r.id);destination.append(o);}next=data.next_cursor||'';more.hidden=!next;}catch(e){notice(e.message);}finally{loading=false;}});form.append(more);
      const update=()=>{days.parentElement.hidden=op.value!=='remind';rating.parentElement.hidden=op.value!=='priority';destination.parentElement.hidden=!['add','move'].includes(op.value);more.hidden=!['add','move'].includes(op.value)||(!next&&lists.size>0);if(['add','move'].includes(op.value)&&!lists.size)more.click();};op.addEventListener('change',update);update();
      const save=el('button','Apply to selected');save.type='submit';form.append(save);body.append(form);
      form.addEventListener('submit',event=>{event.preventDefault();const dest=lists.get(Number(destination.value));void command(null,{action:'bulk',operation:op.value,items:rows.map(r=>({kind:r.kind,id:r.id,revision:r.revision})),...(op.value==='remind'?{days:Number(days.value),timezone:zone()}:{}),...(op.value==='priority'?{priority_rating:Number(rating.value)}:{}),...(['add','move'].includes(op.value)?{destination_list_id:dest?.id||0,destination_revision:dest?.revision||''}:{}),...(op.value==='move'?{source_list_id:list.id,source_revision:list.revision}:{})});});
    }
    async function historyView(item,more=false,previous=null){
      if(!live()||busy)return;endVoice();controller?.abort();controller=new AbortController();const token=++generation;view='history';record=item;toolbar();notice('Loading reminder history…');
      try{
        const data=await request(scope,{action:'history',kind:item.kind,id:item.id,cursor:more?previous.next_cursor:''},controller.signal);if(!live()||token!==generation)return;
        record=data.record;data.events=more?[...previous.events,...data.events]:data.events;renderHistory(data);notice('');
      }catch(error){if(live()&&token===generation&&error.name!=='AbortError')notice(error.message);}
    }
    function renderHistory(data){
      body.replaceChildren(el('h3','Reminder history: '+record.title));
      body.append(el('p','Chat and in-app notification saves are recorded separately from push acceptance, device-reported display, and opening.'));
      const target=record;const controls=el('div','','vp3-task-toolbar');
      const refresh=updated=>{busy=false;void historyView(updated||target);};
      controls.append(button('Test reminder',()=>command(target,{action:'delivery_test'},refresh)),button('Refresh history',()=>historyView(target)));body.append(controls);
      if(!data.events.length)body.append(el('p','No delivery recorded yet. Saving a schedule does not confirm delivery.'));
      const labels={not_configured:'No device push reported',queued:'Push queued',retry:'Worker retry pending',push_accepted:'Push service accepted',device_reported_display:'Device reported display',opened:'Opened',acknowledged:'Acknowledged',completed:'Completed',dismissed:'Dismissed',source_changed:'Source changed',failed:'Push failed',expired:'Push expired',cancelled:'Push cancelled',uncertain:'Push outcome uncertain',saved:'Saved',pending:'Pending'};
      for(const event of data.events){
        const article=el('article','','vp3-task-entry');article.dataset.taskDelivery=event.event_ref||'legacy';article.append(el('strong',(event.kind==='test'?'Test':event.kind==='followup'?'Follow-up '+event.sequence:event.kind==='legacy'?'Earlier reminder':'Due reminder')+' · '+new Date(event.created_epoch*1000).toLocaleString()),el('p',labels[event.stage]||event.stage),el('small','Chat: '+(event.chat_saved?'saved':'not recorded')+' · In-app notification: '+(event.notification_saved?'saved':'not recorded')),el('small','Device display: '+(event.displayed_epoch?'reported':'not reported')+' · Opened: '+(event.opened_epoch?'reported':'not reported')));
        if(event.event_ref&&!['source_changed','acknowledged','completed','dismissed'].includes(event.stage)){
          const actions=el('div','','vp3-task-toolbar');actions.append(button('Acknowledge',()=>command(target,{action:'delivery_ack',event_ref:event.event_ref},refresh)));
          if(!event.push_accepted_epoch&&!event.displayed_epoch&&!event.opened_epoch&&event.retry_count<3&&!['queued','retry','uncertain'].includes(event.stage))actions.append(button('Retry delivery',()=>command(target,{action:'delivery_retry',event_ref:event.event_ref},refresh)));article.append(actions);
        }body.append(article);
      }
      if(data.next_cursor)body.append(button('Load more history',()=>historyView(target,true,data)));
      const form=el('form','','vp3-task-editor'),rule=data.followup_rule;form.append(el('h3','Optional follow-ups'));
      const enabled=field(form,'Follow up if unanswered','input','checkbox');enabled.checked=Boolean(Number(rule.enabled));
      const delay=field(form,'Follow-up delay in minutes','input','number');delay.min='15';delay.max='10080';delay.value=String(rule.delay_minutes);
      const attempts=field(form,'Maximum follow-ups','input','number');attempts.min='1';attempts.max='5';attempts.value=String(rule.max_attempts);
      const start=field(form,'Quiet hours start','input','time');start.value=rule.quiet_start;const end=field(form,'Quiet hours end','input','time');end.value=rule.quiet_end;
      form.append(el('small','Quiet hours use '+record.reminder.timezone+'. Equal start and end times disable quiet hours. Acknowledge, Done, or Dismiss stops follow-ups for this occurrence.'));
      const save=el('button','Save follow-ups');save.type='submit';form.append(save);form.addEventListener('submit',event=>{event.preventDefault();void command(target,{action:'followup_rule',followup_rule:enabled.checked?{enabled:true,delay_minutes:Number(delay.value),max_attempts:Number(attempts.value),quiet_start:start.value,quiet_end:end.value}:{enabled:false,delay_minutes:Number(rule.delay_minutes),max_attempts:Number(rule.max_attempts),quiet_start:rule.quiet_start,quiet_end:rule.quiet_end}},refresh);});body.append(form);
      const details=el('details'),summary=el('summary','Reminder worker status');details.append(summary,el('p',data.worker?'Last observed: '+new Date(data.worker.observed_epoch*1000).toLocaleString()+' · '+(data.worker.succeeded?'completed':'failed'):'Background reminder worker has not been observed. Configure the existing reminder cron.'));body.append(details);
    }
    function showList(item) {
      list = item; collection = 'tasks'; filter = 'active'; search = ''; dayView = 'all';
      return load();
    }
    async function openList(id) {
      if (!live() || busy) return;
      controller?.abort(); controller = new AbortController(); const token = ++generation;
      notice('Opening list…');
      try {
        const data = await request(scope,{action:'read',kind:'list',id},controller.signal);
        if (!live() || token !== generation) return;
        if (data.record.archived_at) { notice('This list has been archived.'); return; }
        await showList(data.record);
      } catch (error) { if (live() && token === generation && error.name !== 'AbortError') notice(error.message); }
    }
    async function openDelivery(ref){
      if(!live()||busy)return;const token=++generation;try{const data=await request(scope,{action:'delivery_open',event_ref:ref});if(live()&&token===generation)await historyView(data.record);}catch(error){if(live()&&token===generation)notice(error.message);}
    }
    function field(form,label,tag = 'input',type = 'text') {
      const wrap = el('label',label), input = el(tag); input.setAttribute('aria-label',label); if (tag === 'input') input.type = type; wrap.append(input); form.append(wrap); return input;
    }
    function voice(field,form) {
      const b = button('🎤 Dictate',() => {
        if (dictation) { endVoice(); return; }
        const prefix = field.value.trim(); b.textContent = 'Stop dictation';
        dictation = window.VP3TaskDictationV1?.capture({current:() => live() && form.isConnected,
          onText:text => { field.value = (prefix ? prefix + ' ' : '') + text; field.dispatchEvent(new Event('input',{bubbles:true})); },onStatus:notice,
          onEnd:() => { b.textContent = '🎤 Dictate'; dictation = null; }});
        if (dictation && !dictation.active) dictation = null;
      }); b.setAttribute('aria-label','Dictate '+field.getAttribute('aria-label')); form.append(b);
    }
    function scheduleFields(form,saved = null) {
      const local = field(form,'Reminder date and time','input','datetime-local'); local.step = '1'; local.value = saved?.start_local || '';
      const timezone = field(form,'Timezone'); timezone.value = saved?.timezone || zone();
      const recurrence = field(form,'Repeat','select');
      for (const [key,label] of [['none','Once'],['daily','Daily'],['weekdays','Weekdays'],['weekly','Weekly'],['monthly','Monthly']]) { const option = el('option',label); option.value = key; option.selected = key === (saved?.recurrence || 'none'); recurrence.append(option); }
      const dates=field(form,'Days of the month');
      dates.placeholder='Use the start date or enter comma-separated dates';
      dates.value=saved?.month_days?.join(', ') || '';
      if (dates.value) recurrence.value='monthly';
      const delivery = field(form,'Deliver to','select');
      for (const [key,label] of [['both','Chat and notifications'],['chat','Chat'],['notification','Notifications']]) { const option = el('option',label); option.value = key; option.selected = key === (saved?.delivery || 'both'); delivery.append(option); }
      const preview = el('small'); form.append(preview);
      const days=()=>[...new Set(dates.value.trim().split(/[ ,]+/).map(Number))].sort((a,b)=>a-b);
      const update = () => {
        const monthly=recurrence.value==='monthly';
        dates.parentElement.hidden=!monthly;
        dates.disabled=!monthly;
        const selected=monthly && dates.value.trim()?days():[];
        const invalid=selected.some(n=>!Number.isInteger(n)||n<1||n>31);
        const missing=selected.length && local.value && !selected.includes(Number(local.value.slice(8,10)));
        dates.setCustomValidity(invalid?'Enter days from 1 through 31.':missing?'Include the start date in the selected days.':'');
        const rule=monthly?'Monthly on '+(selected.join(', ')||Number(local.value.slice(8,10))):recurrence.selectedOptions[0].textContent;
        preview.textContent=dates.validationMessage || (local.value?rule+' · '+local.value.replace('T',' ')+' · '+timezone.value:'Choose a reminder date and time.')
          +(monthly?' Months without the selected date are skipped.':'');
      };
      for (const input of [local,timezone,recurrence,dates]) input.addEventListener('input',update); update();
      return () => ({start_local:local.value,timezone:timezone.value,recurrence:recurrence.value,delivery:delivery.value,
        ...(recurrence.value==='monthly'&&dates.value.trim()?{month_days:days()}:{})});
    }
    async function editor(item) {
      endVoice(); controller?.abort(); ++generation; view = 'editor'; record = item; toolbar(); body.replaceChildren();
      const form = el('form','','vp3-task-editor'); form.append(el('h3',item.id ? 'Edit '+item.kind : 'New '+item.kind));
      if (!item.id) { const types = el('div','','vp3-task-toolbar'); types.append(button('New task',() => create('task')),button('New list',() => create('list'))); form.append(types); }
      const title = field(form,item.kind === 'list' ? 'List name' : 'Task title'); title.value = item.title || ''; title.required = true; title.maxLength = item.kind === 'list' ? 120 : 180; title.setAttribute('aria-label',item.kind === 'list' ? 'List name' : 'Task title'); voice(title,form);
      const notes = item.kind === 'task' ? field(form,'Notes','textarea') : null; if (notes) { notes.maxLength = 4000; notes.value = item.notes || ''; notes.setAttribute('aria-label','Task notes'); voice(notes,form); }
      const priority = field(form,'Priority (10 is urgent)','select');
      for (let value = 1; value <= 10; value++) { const option = el('option',value + (value === 10 ? ' — Urgent' : '')); option.value = String(value); option.selected = value === item.priority_rating; priority.append(option); }
      let listSelect = null, due = null;
      if (item.kind === 'task') {
        due = field(form,'Due date (optional)','input','date'); due.value = (item.due_at || '').slice(0,10);
        listSelect = field(form,item.id ? 'Add to list (optional)' : 'List (optional)','select'); const blank = el('option','No additional list'); blank.value = '0'; listSelect.append(blank);
        const chosen = list || item.lists?.[0];
        if (chosen) { const option = el('option',chosen.title || chosen.name); option.value = String(chosen.id); listSelect.append(option); listSelect.value = option.value; }
        let next = '', loadingLists = false;
        const more = button('Load more lists',() => populateLists()); form.append(more);
        async function populateLists() {
          if (loadingLists) return; loadingLists = true;
          try { const data = await request(scope,{action:'list',collection:'lists',filter:'active',cursor:next}); if (!live() || !form.isConnected) return;
            for (const row of data.items) if (![...listSelect.options].some(o => Number(o.value) === row.id)) { const option = el('option',row.title); option.value = String(row.id); listSelect.append(option); }
            next = data.next_cursor || ''; more.hidden = !next;
          } catch (error) { notice(error.message); } finally { loadingLists = false; }
        }
        void populateLists();
      }
      const enabled = field(form,'Set a reminder','input','checkbox'); enabled.checked = false;
      const scheduleBox = el('fieldset'); scheduleBox.hidden = true; const readSchedule = scheduleFields(scheduleBox,item.reminder); form.append(scheduleBox);
      enabled.addEventListener('change',() => { scheduleBox.hidden = !enabled.checked; });
      const save = el('button','Save'); save.type = 'submit'; form.append(save); body.append(form); title.focus();
      form.addEventListener('submit',event => { event.preventDefault(); endVoice();
        void command(item.id ? item : null,{action:'save',kind:item.kind,id:item.id || 0,title:title.value,notes:notes?.value || '',priority_rating:Number(priority.value),due_at:due?.value || '',list_id:Number(listSelect?.value || 0),...(enabled.checked ? {schedule:readSchedule()} : {})});
      });
    }
    async function edit(item) {
      if (busy || !live()) return; const token = ++generation; notice('Loading saved item…');
      try { const data = await request(scope,{action:'read',kind:item.kind,id:item.id}); if (live() && token === generation) { notice(''); void editor(data.record); } } catch (error) { if (token === generation) notice(error.message); }
    }
    function create(kind = 'task') { if (busy || !live()) return; notice(''); void editor({kind,id:0,title:'',notes:'',priority_rating:list?.priority_rating || 5}); }
    async function schedule(item) {
      if (busy || !live()) return; const token = ++generation;
      try { const data = await request(scope,{action:'read',kind:item.kind,id:item.id}); if (!live() || token !== generation) return; endVoice(); controller?.abort(); ++generation; record = data.record; view = 'schedule'; toolbar(); body.replaceChildren();
        const form = el('form','','vp3-task-editor'); form.append(el('h3','Reminder: '+record.title)); const read = scheduleFields(form,record.reminder), save = el('button','Save reminder'); save.type = 'submit'; form.append(save); body.append(form);
        form.addEventListener('submit',event => { event.preventDefault(); void command(data.record,{action:'remind',schedule:read()}); });
      } catch (error) { notice(error.message); }
    }
    function extensionView(name) {
      endVoice(); controller?.abort(); controller = new AbortController(); const token = ++generation;
      view = name; record = null; toolbar(); body.replaceChildren(); notice('Loading…'); return token;
    }
    async function templateView(item) {
      if (!live() || busy) return; const token = extensionView('template');
      try {
        const data = await request(scope,{action:'template_preview',source_list_id:item.id,timezone:zone()},controller.signal);
        if (!live() || token !== generation) return; notice(''); body.replaceChildren();
        const form = el('form','','vp3-task-editor'); form.append(el('h3','Save list as template'));
        const name = field(form,'Template name'); name.value = item.title; name.required = true; name.maxLength = 120; voice(name,form);
        form.append(el('p','A fresh copy will start with open items. Earlier completed lists stay in history.'),el('small',data.snapshot.items.length+' items · Priority '+data.snapshot.priority_rating+' · '+data.snapshot.timezone));
        for (const row of data.snapshot.items) form.append(el('p',row.title+' · Priority '+row.priority_rating+(row.due_days === null ? '' : ' · Due after '+row.due_days+' days')+(row.reminder?.enabled ? ' · Reminder included' : '')));
        form.append(button('Review latest list',() => templateView(item)));
        const save = el('button','Save template'); save.type = 'submit'; form.append(save); body.append(form); name.focus();
        form.addEventListener('submit',event => { event.preventDefault(); void command(null,{action:'template_save',source_list_id:item.id,source_revision:data.source_revision,timezone:zone(),name:name.value},async () => { busy=false; await catalogView('templates'); notice('Saved reusable template.'); }); });
      } catch (e) { if (live() && token === generation && e.name !== 'AbortError') notice(e.message); }
    }
    async function catalogView(type,more=false,previous=null) {
      if (!live() || busy) return; const token = extensionView(type);
      try {
        const data = await request(scope,{action:type === 'templates' ? 'template_catalog' : 'routine_catalog',cursor:more ? previous.next_cursor : ''},controller.signal);
        if (!live() || token !== generation) return;
        if(more)data.items=[...previous.items,...data.items];notice('');body.replaceChildren(el('h3',type === 'templates' ? 'Reusable list templates' : 'Recurring task routines'));
        if(!data.items.length)body.append(el('p',type === 'templates' ? 'Open Lists and choose Save as template on an existing list.' : 'Choose Schedule routine on a saved template to repeat its checklist.'));
        for(const r of data.items){
          const card=el('article','','vp3-task-entry'),actions=el('div','','vp3-task-toolbar');card.dataset.taskTemplate=type+':'+r.id;card.append(el('strong',r.name));
          if(type === 'templates'){
            card.append(el('small',(r.enabled ? 'Available' : 'Archived')+' · '+r.item_count+' items · Priority '+r.priority_rating));
            if(r.enabled)actions.append(button('Use template',() => instantiateView(r)),button('Schedule routine',() => routineView(r)));
            actions.append(button(r.enabled ? 'Archive template' : 'Restore template',() => command(null,{action:'template_state',template_id:r.id,expected_revision:r.revision,enabled:!r.enabled},async()=>{busy=false;await catalogView(type);})));
          }else{
            card.append(el('small',(r.enabled ? 'Scheduled' : r.last_state === 'needs_review' ? 'Paused — review source access, then resume' : 'Paused')+' · '+(r.cadence === 'interval' ? 'Every '+r.interval_days+' days' : r.cadence)+' · '+r.timezone),el('small','Next cycle: '+new Date(r.next_epoch*1000).toLocaleString(undefined,{timeZone:r.timezone})+' · '+r.cycle_count+' saved cycles'));
            actions.append(button(r.enabled ? 'Pause routine' : 'Resume routine',() => command(null,{action:'routine_state',routine_id:r.id,expected_revision:r.revision,enabled:!r.enabled},async()=>{busy=false;await catalogView(type);})),button('Cycle history',() => routineHistory(r)));
          }card.append(actions);body.append(card);
        }
        if(data.next_cursor)body.append(button('Load more '+type,() => catalogView(type,true,data)));
      }catch(e){if(live()&&token===generation&&e.name!=='AbortError')notice(e.message);}
    }
    function instantiateView(t) {
      if(!live()||busy)return;extensionView('instantiate');notice('');body.replaceChildren();
      const form=el('form','','vp3-task-editor');form.append(el('h3','Create from '+t.name),el('p',t.item_count+' fresh items. Previous completions are preserved. Share the new list with phones after creating it.'));
      const name=field(form,'New list name');name.value=t.name+' · '+new Intl.DateTimeFormat('sv-SE',{timeZone:zone()}).format(new Date());name.required=true;name.maxLength=120;voice(name,form);
      const save=el('button','Create fresh list');save.type='submit';form.append(save);body.append(form);name.focus();
      form.addEventListener('submit',e=>{e.preventDefault();void command(null,{action:'template_instantiate',template_id:t.id,expected_revision:t.revision,name:name.value},async r=>{list=r;collection='tasks';filter='active';dayView='all';await load(false,true);notice('Created a fresh checklist.');});});
    }
    function routineView(t) {
      if(!live()||busy)return;extensionView('routine');notice('');body.replaceChildren();
      const form=el('form','','vp3-task-editor');form.append(el('h3','Repeat '+t.name),el('p','Each cycle creates a fresh checklist and preserves earlier cycles. Routine reminders run once per cycle.'));
      const first=field(form,'First routine date and time','input','datetime-local');first.step='1';first.required=true;first.value=new Intl.DateTimeFormat('sv-SE',{timeZone:zone(),year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).format(new Date(Date.now()+86400000)).replace(' ','T');
      const tz=field(form,'Routine timezone');tz.value=zone();tz.required=true;
      const repeat=field(form,'Routine repeat','select');for(const [key,label] of [['daily','Daily'],['weekly','Weekly'],['monthly','Monthly'],['interval','Every X days']]){const o=el('option',label);o.value=key;repeat.append(o);}
      const days=field(form,'Routine interval in days','input','number');days.min='1';days.max='365';days.value='1';days.parentElement.hidden=true;repeat.addEventListener('change',()=>{days.parentElement.hidden=repeat.value!=='interval';});
      form.append(el('small','Monthly routines keep their original day, using the last day in shorter months. Missed cycles create one current checklist when the reminder worker resumes.'));
      const save=el('button','Save routine');save.type='submit';form.append(save);body.append(form);
      form.addEventListener('submit',e=>{e.preventDefault();void command(null,{action:'routine_save',template_id:t.id,expected_revision:t.revision,start_local:first.value,timezone:tz.value,cadence:repeat.value,interval_days:Number(days.value)},async()=>{busy=false;await catalogView('routines');notice('Routine scheduled. Keep the existing reminder cron running.');});});
    }
    async function routineHistory(r,more=false,previous=null) {
      if(!live()||busy)return;const token=extensionView('routine-history');
      try{
        const data=await request(scope,{action:'routine_history',routine_id:r.id,cursor:more ? previous.next_cursor : ''},controller.signal);if(!live()||token!==generation)return;
        if(more)data.cycles=[...previous.cycles,...data.cycles];notice('');body.replaceChildren(el('h3','Cycle history: '+r.name));
        if(!data.cycles.length)body.append(el('p','No checklist cycle has been created yet. The existing reminder cron creates scheduled cycles.'));
        for(const c of data.cycles){const row=el('article','','vp3-task-entry');row.append(el('strong',c.record.title),el('small',new Date(c.created_epoch*1000).toLocaleString()+(c.record.archived_at ? ' · Archived' : '')),button('Open cycle',()=>{list=c.record;collection='tasks';filter='all';dayView='all';void load();}));body.append(row);}
        if(data.next_cursor)body.append(button('Load more cycles',()=>routineHistory(r,true,data)));
      }catch(e){if(live()&&token===generation&&e.name!=='AbortError')notice(e.message);}
    }
    async function followthroughView(item,more=false,previous=null) {
      if(!live()||busy)return;const token=extensionView('followthrough');
      try {
        const data=await request(scope,{action:'list_followthrough_read',id:item.id,cursor:more?previous.next_cursor:0},controller.signal);
        if(!live()||token!==generation)return;
        if(more)data.items=[...previous.items,...data.items];notice('');body.replaceChildren(el('h3','Shared-list follow-through: '+data.record.title));
        if (!listAlertsOnly) body.append(el('p','Assign shared items, review phone responses, and choose optional updates. Phones must have check-off permission to receive an assignment.'),button('Share with phones',()=>shareView(data.record)),button('Refresh follow-through',()=>followthroughView(data.record)));
        const settings=el('form','','vp3-task-editor'),s=data.settings;
        const updates=field(settings,'Post specialist updates in this Chat','input','checkbox');updates.checked=!!Number(s.owner_updates);
        const alerts=field(settings,'Allow phone alerts for this list','input','checkbox');alerts.checked=!!Number(s.alerts);
        const timezone=field(settings,'List alert timezone');timezone.value=s.revision?s.timezone:zone();timezone.required=true;
        const start=field(settings,'Quiet hours start','input','time'),end=field(settings,'Quiet hours end','input','time');start.value=s.quiet_start;end.value=s.quiet_end;
        settings.append(el('small','Each phone also chooses whether to receive this list’s alerts and must already have notifications set up. Equal quiet-hour times disable quiet hours. Updates are saved without an AI call.'));
        const save=el('button','Save follow-through settings');save.type='submit';settings.append(save);body.append(settings);
        settings.addEventListener('submit',event=>{event.preventDefault();void command(data.record,{action:'list_followthrough_settings',settings_revision:Number(s.revision),settings:{owner_updates:updates.checked,alerts:alerts.checked,timezone:timezone.value,quiet_start:start.value,quiet_end:end.value}},async()=>{busy=false;await followthroughView(data.record);notice('List follow-through settings saved.');});});
        if(listAlertsOnly)return;
        if(!data.items.length)body.append(el('p','No visible items in this list.'));
        for(const row of data.items){
          const t=row.record,entry=el('article','','vp3-task-entry');entry.dataset.taskAssignment=String(t.id);
          entry.append(el('strong',t.title),el('small',t.status.replaceAll('_',' ')+' · Priority '+t.priority_rating),el('p','Assigned: '+row.assignee+' · '+row.response.replaceAll('_',' ')));
          const form=el('form','','vp3-task-toolbar'),select=el('select');select.setAttribute('aria-label','Assign '+t.title);
          const unassigned=el('option','Unassigned — any shared phone can handle it');unassigned.value='';select.append(unassigned);
          for(const d of data.phones){const o=el('option',d.name);o.value=d.ref;select.append(o);}
          if(row.assignee_ref&&!data.phones.some(d=>d.ref===row.assignee_ref)){const o=el('option',row.assignee);o.value=row.assignee_ref;o.disabled=true;select.append(o);}
          select.value=row.assignee_ref||'';const assign=el('button','Save assignment');assign.type='submit';assign.disabled=['completed','cancelled'].includes(t.status);form.append(select,assign);entry.append(form);body.append(entry);
          form.addEventListener('submit',event=>{event.preventDefault();const d=data.phones.find(d=>d.ref===select.value);void command(data.record,{action:'list_assign',task_id:t.id,task_revision:t.revision,assignment_revision:row.assignment_revision,assignee_ref:select.value||null,share_revision:d?.revision||0},async()=>{busy=false;await followthroughView(data.record);notice('Assignment saved.');});});
        }
        if(data.next_cursor)body.append(button('Load more shared items',()=>followthroughView(data.record,true,data)));
        body.append(el('h3','Responses and delivery history'),el('small','Queued, push accepted, device-reported display and opened are separate observations.'));
        if(!data.events.length)body.append(el('p','No follow-through activity recorded yet.'));
        const states={off:'Alerts off',pending:'Waiting for reminder worker',queued:'Push queued',push_accepted:'Push service accepted',device_reported_display:'Device reported display',opened:'Opened',not_configured:'Phone notifications not configured',unavailable:'Phone delivery unavailable',cancelled:'No longer current',skipped:'Queue capacity reached',retry:'Push retry pending'};
        for(const e of data.events){const entry=el('article','','vp3-task-entry');entry.append(el('strong',e.title),el('p',e.phone+' · '+e.kind.replaceAll('_',' ')+(e.note?' · '+e.note:'')),el('small',new Date(e.created_epoch*1000).toLocaleString()+' · '+(states[e.notice_state]||e.notice_state.replaceAll('_',' '))+' · Chat '+e.owner_delivery));body.append(entry);}
      }catch(e){if(live()&&token===generation&&e.name!=='AbortError')notice(e.message);}
    }
    async function replacementView(item){
      if(!live()||busy||!list)return;
      const currentList=list,token=extensionView('replacement');
      try{
        const data=await request(scope,{action:'replacement_pref_read',id:item.id,list_id:currentList.id},controller.signal);
        if(!live()||token!==generation)return;
        notice('');const pref=data.preference;
        body.append(el('h3','Approved replacement for '+(pref?.original_title||item.title)));
        if(pref){
          const form=el('form','','vp3-task-editor'),name=field(form,'Replacement name');
          name.maxLength=180;name.required=true;name.value=pref.replacement;
          const save=el('button','Save replacement');save.type='submit';form.append(save);
          const change=title=>command(data.record,{action:'replacement_pref_save',list_id:currentList.id,title,expected_revision:pref.version},
            async(_,result)=>{busy=false;await replacementView(item);notice(result.message);});
          form.addEventListener('submit',event=>{event.preventDefault();if(name.value.trim())void change(name.value.trim());});
          body.append(form,button('Forget replacement',()=>change('')));
        }else body.append(el('p','No replacement saved for this item on this list.'));
        body.append(button('Back to list',()=>showList(currentList)));
      }catch(error){if(live()&&token===generation&&error.name!=='AbortError')notice(error.message);}
    }
    async function itemPlacesView(item){
      if(!live()||busy||!list)return;
      const token=extensionView('item-places'),listId=list.id;
      try{
        const data=await request(scope,{action:'item_places_read',id:item.id,list_id:listId},controller.signal);
        if(!live()||token!==generation)return;
        notice('');
        const form=el('form','','vp3-task-editor');form.append(el('h3','Places for '+item.title));
        const device=field(form,'Trip connection','select'),places=el('fieldset'),save=el('button','Save places');
        for(const d of data.devices)device.append(new Option(d.name,d.id));
        const first=data.devices.find(d=>data.selections[d.id]?.keys.length);
        if(first)device.value=first.id;
        function render(){
          places.replaceChildren(el('legend','Places where you can finish this item'));
          const selection=data.selections[device.value],sources=data.sources.filter(s=>!s.device||s.device===device.value);
          for(const s of sources){
            const label=el('label'),check=el('input');check.type='checkbox';check.value=s.key;
            check.checked=Boolean(selection?.keys.includes(s.key));label.append(check,el('span',s.label));places.append(label);
          }
          if(!sources.length)places.append(el('p','Save a place or confirm a trip stop to choose it here.'));
          if(!data.devices.length)places.append(el('p','Pair a trip companion to save item places.'));
          save.disabled=!selection;
        }
        device.onchange=render;save.type='submit';
        form.onsubmit=event=>{
          event.preventDefault();
          const keys=[...places.querySelectorAll('input:checked')].map(input=>input.value);
          if(data.selections[device.value])void command(null,{action:'item_places_save',id:item.id,list_id:listId,device_id:device.value,
            source_keys:keys,rule_version:data.selections[device.value].revision});
        };
        render();form.append(places,save);body.replaceChildren(form);
      }catch(e){if(live()&&token===generation&&e.name!=='AbortError')notice(e.message);}
    }
    async function placeView(item) {
      if(!live()||busy)return;
      const token=extensionView('place');
      try {
        const data=await request(scope,{action:'place_list_read',id:item.id},controller.signal);
        if(!live()||token!==generation)return;
        notice('');
        const form=el('form','','vp3-task-editor');
        const rule=data.rule;
        form.append(el('h3','Attach '+item.title+' to a place'));
        const source=field(form,'Place','select'), device=field(form,'Trip connection','select'), mode=field(form,'Notify on','select');
        const option=(host,value,label)=>{const o=el('option',label);o.value=value;host.append(o);};
        option(source,'','Choose a place');
        for(const [label,stops] of [['Saved places',false],['Confirmed past stops',true]]){
          const group=el('optgroup');group.label=label;
          for(const s of data.sources.filter(s=>Boolean(s.device)===stops))option(group,s.key,s.label);
          if(group.children.length)source.append(group);
        }
        if(rule&&data.sources.some(s=>s.key===rule.source_key))source.value=rule.source_key;
        option(mode,'next','Next visit');option(mode,'every','Every visit');
        mode.value=rule?.frequency||'next';
        const result=el('div');result.setAttribute('aria-live','polite');
        const fields=()=>({source_key:source.value,device_id:device.value,frequency:mode.value,rule_version:rule?.version||''});
        let previewVersion=0;
        const preview=button('Preview arrival',async()=>{
          const version=++previewVersion;
          try{
            const out=await request(scope,{action:'place_list_preview',id:item.id,source_key:source.value},controller.signal);
            if(token!==generation||!live()||version!==previewVersion)return;
            const ul=el('ul');for(const i of out.items)ul.append(el('li',i.title));
            result.replaceChildren(el('strong','Preview at '+out.place),out.items.length?ul:el('p','No unchecked items. This arrival would stay quiet.'));
          }catch(e){if(live()&&token===generation&&version===previewVersion)notice(e.message);}
        });
        const save=el('button','Save attachment');save.type='submit';
        function update(){
          ++previewVersion;result.replaceChildren();const prior=device.value||rule?.device_id;
          const fixed=data.sources.find(s=>s.key===source.value)?.device;
          device.replaceChildren();
          if(!fixed&&data.devices.length!==1)option(device,'','Choose a trip connection');
          for(const d of data.devices.filter(d=>!fixed||d.id===fixed))option(device,d.id,d.name);
          if([...device.options].some(o=>o.value===prior))device.value=prior;
          device.disabled=Boolean(fixed)||data.devices.length===1;
          preview.disabled=!source.value;save.disabled=!source.value||!device.value;
        }
        source.addEventListener('change',update);
        device.addEventListener('change',()=>{save.disabled=!source.value||!device.value;});
        update();form.append(preview,save);
        if(rule)form.append(button('Remove attachment',()=>void command(item,{action:'place_list_remove',rule_version:rule.version})));
        form.addEventListener('submit',event=>{event.preventDefault();void command(item,{action:'place_list_save',...fields()});});
        body.replaceChildren(form,result);
      }catch(e){if(live()&&token===generation&&e.name!=='AbortError')notice(e.message);}
    }
    async function practiceView(id=0,cursor=0,earlier=[]) {
      if(!live()||busy)return;
      const token=extensionView('shopping-practice');
      try{
        const data=await request(scope,{action:'shopping_practice_read',list_id:id,cursor},controller.signal);
        if(!live()||token!==generation)return;
        notice('');body.append(el('h3','Practice a shared shopping trip'),
          el('p','Optional Tasks & Lists training. Leave at any step and return whenever you like.'));
        const start=(previous=0)=>command(null,{action:'shopping_practice_start',list_id:previous},async r=>{
          busy=false;await practiceView(r.id);
        });
        if(!data.practice){
          body.append(el('p','Use a separate practice list to claim oat milk, suggest a replacement, and pick it up on the next shop. You choose which phone can participate.'),
            button('Start practice trip',()=>start()));return;
        }
        const r=data.record,practice=data.practice;
        body.append(el('strong',r.title),el('p',practice.completed+' of 3 checkpoints'));
        const steps=el('ol');
        for(const step of practice.steps)steps.append(el('li',step.label+' — '+(step.done?'Complete':'Pending')));
        body.append(steps);
        if(r.archived_at)body.append(el('p','This practice list is archived. Restore it in Tasks & Lists to continue.'));
        else{
          body.append(el('p',practice.next));
          if(practice.completed<3){
            body.append(button('Share practice list with a phone',()=>shareView(r,true)),button('Manage practice assignments',()=>followthroughView(r)));
            if(practice.completed===0)body.append(el('small','Enable check-off permission for the shopper. The practice list appears in their companion’s Lists tab.'));
          }
          if(data.request){
            const chat=el('a','Review replacement in Agent Chat');
            const url=new URL('../chat.php',new URL(cfg.taskControlsEndpoint,location.href));
            url.search=new URLSearchParams({agent:scope.agent||'system',conversation_id:data.request.conversation_id,message_id:data.request.message_id});
            chat.href=url.href;body.append(chat);
          }
          body.append(button('Open practice list',()=>showList(r)));
        }
        body.append(button('Refresh progress',()=>practiceView(r.id)));
        if(r.id===data.latest)body.append(button('Start a separate practice trip',()=>start(r.id)));
        const history=[...earlier,...data.history];
        if(history.length){
          const section=el('details'),summary=el('summary','Other practice trips');section.open=cursor>0;section.append(summary);
          for(const old of history)section.append(button(old.title+' · '+old.completed+'/3',()=>practiceView(old.id)));
          if(data.next_cursor)section.append(button('Earlier practice trips',()=>practiceView(r.id,data.next_cursor,history)));
          body.append(section);
        }
      }catch(e){if(live()&&token===generation&&e.name!=='AbortError')notice(e.message);}
    }
    async function shareView(item,practice=false) {
      if(!live()||busy)return;const token=extensionView('share');
      try{
        const data=await request(scope,{action:'share_read',id:item.id},controller.signal);if(!live()||token!==generation)return;notice('');body.replaceChildren();
        const form=el('form','','vp3-task-editor');form.append(el('h3','Share with phones: '+data.record.title),el('p','Choose connected phones. Shared phones see item titles, status, priority, due dates, and the name of a phone that claims an item. Checking lets a phone claim and release items. Adding lets it remove its own additions. Private notes and other lists stay private.'));
        const rows=[];for(const d of data.devices){const box=el('fieldset'),legend=el('legend',d.name+(d.available ? '' : ' · Unavailable'));box.append(legend);form.append(box);
          const enabled=field(box,'Share list with '+d.name,'input','checkbox');enabled.checked=d.enabled;enabled.disabled=!d.available&&!d.enabled;
          const check=field(box,'Allow '+d.name+' to check off items','input','checkbox');check.checked=d.can_check;
          const add=field(box,'Allow '+d.name+' to add items','input','checkbox');add.checked=d.can_add;
          const update=()=>{check.disabled=add.disabled=!enabled.checked;};enabled.addEventListener('change',update);update();rows.push({d,enabled,check,add});
        }
        if(!rows.length)form.append(el('p','Approve a connected phone first, then refresh this panel.'));
        if(data.more_devices)form.append(el('p','Showing the first 100 phones. Changes apply only to the phones reviewed here.'));
        form.append(button('Refresh phone permissions',()=>shareView(item,practice)));const save=el('button','Save phone sharing');save.type='submit';save.disabled=!rows.length;form.append(save);body.append(form);
        form.addEventListener('submit',e=>{e.preventDefault();const shares=rows.filter(({d,enabled,check,add})=>enabled.checked!==d.enabled||enabled.checked&&(check.checked!==d.can_check||add.checked!==d.can_add)).map(({d,enabled,check,add})=>({device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled:enabled.checked,can_check:enabled.checked&&check.checked,can_add:enabled.checked&&add.checked}));if(!shares.length){notice('No phone permissions changed.');return;}if(shares.length>20){notice('Save up to 20 phone permission changes at a time.');return;}
          void command(data.record,{action:'share_save',shares},async()=>{busy=false;await shareView(item,practice);notice('Phone permissions saved. Shared lists appear in the phone’s Lists tab.');});});
        if(practice)body.append(button('Return to practice trip',()=>practiceView(item.id)));
        body.append(el('h3','Recent phone updates'));if(!data.activity.length)body.append(el('p','No phone changes recorded yet.'));
        for(const e of data.activity)body.append(el('p',e.phone+' · '+e.operation+' · '+e.title+' · '+new Date(e.created_epoch*1000).toLocaleString()));
      }catch(e){if(live()&&token===generation&&e.name!=='AbortError')notice(e.message);}
    }
    if(shoppingTraining)void practiceView(practiceListId);else void load();
    const changed = () => { if (live() && !busy && view === 'inventory') void load(); };
    window.addEventListener('vp3:task-record-changed',changed);
    const refreshTimer=setInterval(()=>{if(live()&&view==='inventory'&&list&&!busy&&!pending&&!dictation&&!document.hidden&&!selected.size&&items.length<=12&&!root.querySelector('input:focus,textarea:focus,select:focus'))void load(false,true);},15000);
    return {create,openList,openDelivery,dispose() { disposed = true; ++generation; clearInterval(refreshTimer); controller?.abort(); productionQueue?.dispose(); reviewInbox?.dispose(); endVoice(); window.removeEventListener('vp3:task-record-changed',changed); root.remove(); }};
  }
  window.VP3TaskWorkspaceV1 = Object.freeze({mount,request,daysControl});
})();
