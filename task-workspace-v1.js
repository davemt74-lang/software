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
  function mount({host,scope,current,onChange = () => {}}) {
    let disposed = false, generation = 0, controller = null, dictation = null, busy = false, pending = null;
    let collection = 'tasks', filter = 'active', search = '', list = null, items = [], cursor = null, view = 'inventory', record = null;
    const root = el('section','','vp3-task-workspace'), status = el('p','','vp3-task-status'), body = el('div'), nav = el('nav','','vp3-task-toolbar');
    root.dataset.taskWorkspace = ''; status.setAttribute('role','status'); nav.setAttribute('aria-label','Tasks and lists controls');
    root.append(nav,status,body); host.replaceChildren(root);
    const live = () => !disposed && root.isConnected && current();
    function endVoice() { dictation?.cancel(); dictation = null; }
    function notice(text) { if (live()) status.textContent = text; }
    function toolbar() {
      nav.replaceChildren();
      if (view !== 'inventory') { nav.append(button('Back',() => { endVoice(); view = 'inventory'; void load(); })); return; }
      if (list) nav.append(button('All lists',() => { list = null; collection = 'lists'; void load(); }),el('strong',list.title));
      else for (const [key,label] of [['tasks','Tasks'],['lists','Lists'],['reminders','Reminders']]) { const b = button(label,() => { collection = key; void load(); }); b.setAttribute('aria-pressed',String(collection === key)); nav.append(b); }
      nav.append(button('+ Task',() => create('task')),button('+ List',() => create('list')));
    }
    async function command(target,payload,after) {
      if (!live() || busy) return; busy = true; notice('Saving…');
      const base = {...payload,...(target?.id ? {kind:target.kind,id:target.id,revision:target.revision} : {})};
      const signature = JSON.stringify(base); if (!pending || pending.signature !== signature) pending = {signature,payload:{...base,request_id:requestId()}};
      root.setAttribute('aria-busy','true'); root.querySelectorAll('input,select,textarea,button').forEach(b => b.disabled = true);
      try {
        const data = await request(scope,pending.payload); if (!live()) return;
        pending = null; notice(data.message); window.VP3TaskNotes?.refresh?.();
        if (payload.action === 'save' && data.record.kind === 'list') { collection = 'lists'; list = null; }
        if (payload.action === 'save' && data.record.kind === 'task') collection = 'tasks';
        window.dispatchEvent(new CustomEvent('vp3:task-record-changed',{detail:{kind:data.record.kind,id:data.record.id}})); onChange(data.record);
        if (after) after(data.record); else { view = 'inventory'; await load(false,true); notice(data.message); }
      } catch (error) {
        if (!live()) return; notice(error.message);
        if ([401,403,419].includes(error.status)) { endVoice(); body.replaceChildren(); }
        else if (error.status === 409 && record?.id && !body.querySelector('[data-task-reload]')) { const reload = button('Reload saved item',() => edit(record)); reload.dataset.taskReload = ''; body.append(reload); }
      } finally { busy = false; if (live()) { root.removeAttribute('aria-busy'); root.querySelectorAll('input,select,textarea,button').forEach(b => b.disabled = false); } }
    }
    function card(item) {
      const article = el('article','','vp3-task-entry'), actions = el('div','','vp3-task-toolbar'); article.dataset.taskRecord = item.kind + ':' + item.id;
      article.append(el('strong',item.title),el('small',(item.archived_at ? 'Archived · ' : '') + item.status.replaceAll('_',' ') + ' · Priority ' + item.priority_rating + (item.priority_rating === 10 ? ' — Urgent' : '')));
      if (item.due_at) article.append(el('small','Due: ' + item.due_at));
      if (item.reminder) { const r = item.reminder; article.append(el('small','Reminder: ' + r.status + (r.next_at ? ' · ' + new Date(r.next_at).toLocaleString(undefined,{timeZone:r.timezone}) : '') + ' · ' + r.timezone + ' · ' + r.recurrence)); }
      const act = payload => command(item,payload);
      if (item.archived_at) actions.append(button('Restore',() => act({action:'restore'})));
      else {
        if (item.kind === 'list') actions.append(button('Open list',() => { list = item; collection = 'tasks'; filter = 'active'; void load(); }),button('+ Add item',() => { list = item; create('task'); }));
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
      const controls = el('div','','vp3-task-toolbar'), select = el('select'); select.setAttribute('aria-label','Task visibility');
      for (const key of ['active','completed','archived','all']) { const option = el('option',key[0].toUpperCase()+key.slice(1)); option.value = key; option.selected = key === filter; select.append(option); }
      select.addEventListener('change',() => { filter = select.value; void load(); });
      const form = el('form','','vp3-task-search'), input = el('input'); input.type = 'search'; input.value = search; input.placeholder = 'Search saved items'; input.setAttribute('aria-label','Search tasks and lists');
      const submit = el('button','Search'); submit.type = 'submit'; form.append(input,submit); form.addEventListener('submit',event => { event.preventDefault(); search = input.value.trim(); void load(); });
      controls.append(select,form); body.append(controls);
      if (list) body.append(el('small',list.archived_at ? 'This list is archived. Restore it to add items. Its tasks keep their own state.' : 'List items use the same saved tasks as Chat.'));
      for (const item of items) body.append(card(item));
      if (!items.length) body.append(el('p','No matching saved items.'));
      if (cursor) body.append(button('Load more',() => load(true)));
    }
    async function load(more = false,keepStatus = false) {
      if (!live()) return; endVoice(); view = 'inventory'; record = null; controller?.abort(); controller = new AbortController(); const token = ++generation;
      toolbar(); if (!keepStatus) notice('Loading saved items…');
      try {
        const data = await request(scope,{action:'list',collection,filter,search,list_id:list?.id || 0,cursor:more ? cursor || '' : ''},controller.signal);
        if (!live() || token !== generation) return;
        items = more ? [...new Map([...items,...data.items].map(item => [item.kind+':'+item.id,item])).values()] : data.items; cursor = data.next_cursor; inventory(); if (!keepStatus) notice('');
      } catch (error) { if (live() && token === generation && error.name !== 'AbortError') { if ([401,403,419].includes(error.status)) body.replaceChildren(); notice(error.message); } }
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
      for (const [key,label] of [['none','Once'],['daily','Daily'],['weekdays','Weekdays'],['weekly','Weekly']]) { const option = el('option',label); option.value = key; option.selected = key === (saved?.recurrence || 'none'); recurrence.append(option); }
      const delivery = field(form,'Deliver to','select');
      for (const [key,label] of [['both','Chat and notifications'],['chat','Chat'],['notification','Notifications']]) { const option = el('option',label); option.value = key; option.selected = key === (saved?.delivery || 'both'); delivery.append(option); }
      const preview = el('small'); form.append(preview);
      const update = () => { preview.textContent = local.value ? recurrence.selectedOptions[0].textContent + ' · ' + local.value.replace('T',' ') + ' · ' + timezone.value : 'Choose a reminder date and time.'; };
      for (const input of [local,timezone,recurrence]) input.addEventListener('input',update); update();
      return () => ({start_local:local.value,timezone:timezone.value,recurrence:recurrence.value,delivery:delivery.value});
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
    void load();
    const changed = () => { if (live() && !busy && view === 'inventory') void load(); };
    window.addEventListener('vp3:task-record-changed',changed);
    return {create,dispose() { disposed = true; ++generation; controller?.abort(); endVoice(); window.removeEventListener('vp3:task-record-changed',changed); root.remove(); }};
  }
  window.VP3TaskWorkspaceV1 = Object.freeze({mount,request,daysControl});
})();
