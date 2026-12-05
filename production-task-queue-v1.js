(() => {
  'use strict';
  const cfg = window.VP3_PRODUCTION_EMAIL_V1;
  if (window.VP3ProductionTaskQueueV1 || !cfg || !cfg.csrf || !cfg.binding || !/^[1-9]\d*$/.test(cfg.ownerKey)) return;
  const endpoint = new URL(cfg.endpoint, location.href);
  const desk = new URL(cfg.deskUrl, location.href);
  if (endpoint.origin !== location.origin || desk.origin !== location.origin) return;

  const labels = {
    open: 'All open tasks', overdue: 'Overdue', today: 'Due today', upcoming: 'Upcoming',
    unscheduled: 'No due date', unassigned: 'Unassigned', blocked: 'Blocked', completed: 'Completed'
  };
  const progressLabels = {open:'Open',in_progress:'In progress',blocked:'Blocked'};
  const eventLabels = {
    contribution_added:'Task created',task_progress_open:'Marked open',task_progress_in_progress:'In progress',
    task_progress_blocked:'Blocked',task_progress_note_updated:'Progress note updated',task_reply:'Reply',
    task_resumed:'Work resumed',task_completed:'Completed',task_reopened:'Reopened',
    video_revision_task_requested:'Revision requested',video_revision_task_submitted:'Replacement submitted',
    video_revision_task_acknowledged:'Acknowledged',video_revision_task_reply:'Revision reply',
    video_revision_task_settings:'Reminder or priority updated',video_revision_task_reminder:'Reminder delivered',
    video_review_task_assigned:'Owner review assigned',video_review_task_settings:'Review priority or reminder updated',video_review_task_reminder:'Review reminder delivered'
  };
  let progressFormCount = 0;
  const el = (tag, text = '', cls = '') => {
    const node = document.createElement(tag);
    node.textContent = text;
    if (cls) node.className = cls;
    return node;
  };
  function button(text, handler) {
    const control = el('button',text);
    control.type = 'button';
    control.addEventListener('click',handler);
    return control;
  }
  async function request(action, payload, signal) {
    const response = await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.binding},
      body:JSON.stringify({action,csrf_token:cfg.csrf,...payload})});
    const data = await response.json();
    if (!response.ok || !data?.ok) throw Object.assign(Error(data?.error || 'This task request could not be verified.'),{status:response.status});
    return data;
  }
  function sourceLink(label, production, id, parameter, newTab) {
    const link = el('a',label);
    const href = new URL(desk);
    href.searchParams.set('production',production);
    href.searchParams.set(parameter,id);
    link.href = href.href;
    if (newTab) { link.target = '_blank'; link.rel = 'noopener noreferrer'; }
    return link;
  }
  const revisionLabels={open:'Revisions requested',acknowledged:'Acknowledged',in_progress:'Revisions in progress',blocked:'Blocked',
    awaiting_review:'Awaiting video approval',approved:'Approved and completed',unavailable:'Source or assignment unavailable'};
  function revisionPanel(item,{save,current=()=>true,newTab=false}) {
    const v=item.video_revision,section=el('section','','vp3-production-revision');
    section.setAttribute('aria-label','Video revision');
    section.append(el('strong',revisionLabels[v.state]||'Video revision'),el('p','Priority '+v.priority+'/10'+(v.priority===10?' · Urgent':'')));
    if(!v.available){section.append(el('p','The source or assignment changed. Open the task to review its current availability.'));return section;}
    const actions=el('div','','vp3-production-task-actions');
    if(v.request_node_id)actions.append(sourceLink('Open reviewed cut (version '+v.requested_version+')',item.production_id,v.request_node_id,'source',newTab));
    if(v.submitted_node_id)actions.append(sourceLink('Open submitted cut (version '+v.submitted_version+')',item.production_id,v.submitted_node_id,'source',newTab));
    if(v.approved_node_id)actions.append(sourceLink('Open approved cut',item.production_id,v.approved_node_id,'source',newTab));
    if(v.editor_url){
      const href=new URL(v.editor_url,location.href);
      if(href.origin===location.origin&&href.pathname.endsWith('/video-editor.php')){
        const link=el('a','Open editor');link.href=href.href;if(newTab){link.target='_blank';link.rel='noopener noreferrer';}actions.append(link);
      }
    }
    if(v.instructions)section.append(el('p',v.instructions,'vp3-production-task-note'));
    section.append(actions);
    const zone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
    const format=new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:zone});
    if(v.reminder_epoch) section.append(el('p','Reminder '+format.format(v.reminder_epoch*1000)+(v.repeat_days?' · Every '+v.repeat_days+' day(s)':'')));
    if(v.can_respond){
      if(!v.acknowledged)actions.append(button('Acknowledge',()=>save('video_revision_response',{command:'acknowledge'},'Revision acknowledged.')));
      if(v.state!=='in_progress')actions.append(button('Start revisions',()=>save('video_revision_response',{command:'start'},'Revision work started.')));
      const remind=el('div','','vp3-production-task-actions'),label=el('label','Remind in (days)'),days=el('select');
      days.setAttribute('aria-label','Remind in days');
      for(let i=1;i<=30;i++)days.append(new Option(String(i),String(i)));
      label.append(days);remind.append(label,button('Remind me',()=>save('video_revision_response',{command:'remind',days:Number(days.value),timezone:zone},'Reminder saved.')));section.append(remind);
      const reply=el('details');reply.append(el('summary','Reply to revision request'));
      const form=el('form'),note=el('textarea'),status=el('p');note.maxLength=1000;note.rows=3;note.required=true;
      note.setAttribute('aria-label','Revision reply');status.setAttribute('role','status');
      const send=el('button','Send reply');send.type='submit';
      form.append(note);
      if(window.VP3TaskDictationV1)form.append(button('🎤 Dictate reply',()=>{
        window.VP3TaskDictationV1.capture({current:()=>current()&&section.isConnected,onStatus:text=>status.textContent=text,
          onText:(text,final)=>{if(final&&current()&&section.isConnected)note.value=text.slice(0,1000);}});
      }));
      form.append(send,status);form.addEventListener('submit',event=>{
        event.preventDefault();if(current()&&note.value.trim())void save('video_revision_response',{command:'reply',note:note.value.trim()},'Reply saved.');
      });reply.append(form);section.append(reply);
    }
    if(v.can_settings){
      const details=el('details');details.append(el('summary','Revision priority and reminders'));
      const form=el('form'),fields=el('div','','vp3-production-revision-fields');
      const field=(label,control)=>{const wrapped=el('label',label);control.setAttribute('aria-label',label);wrapped.append(control);fields.append(wrapped);return control;};
      const priority=field('Priority (10 is urgent)',el('select'));for(let i=1;i<=10;i++)priority.append(new Option(i===10?'10 — Urgent':String(i),String(i)));priority.value=String(v.priority);
      const local=epoch=>{
        if(!epoch)return '';
        const parts=Object.fromEntries(new Intl.DateTimeFormat('en-CA',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',
          hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(epoch*1000).map(x=>[x.type,x.value]));
        return parts.year+'-'+parts.month+'-'+parts.day+'T'+parts.hour+':'+parts.minute;
      };
      let due=null,reminder=null,repeat=null;
      if(v.can_due){due=field('Due date and time',el('input'));due.type='datetime-local';due.value=local(v.due_epoch);}
      if(v.can_remind){
        reminder=field('Reminder date and time',el('input'));reminder.type='datetime-local';reminder.value=local(v.reminder_epoch);
        repeat=field('Recurring reminder',el('select'));repeat.append(new Option('Once','0'));
        for(let i=1;i<=30;i++)repeat.append(new Option(i===1?'Daily':'Every '+i+' days',String(i)));
        repeat.value=String(v.repeat_days);
      }
      const submit=el('button','Save revision settings');submit.type='submit';
      form.append(fields,el('small','Times use '+zone+'. Reminders stop when a replacement is shared for approval.'),submit);
      form.addEventListener('submit',event=>{
        event.preventDefault();if(!current())return;
        void save('video_revision_settings',{priority:Number(priority.value),timezone:zone,...(due?{due_local:due.value}:{}),
          reminder_local:reminder?.value||'',repeat_days:Number(repeat?.value||0)},'Revision settings saved.');
      });
      details.append(form);section.append(details);
    }
    return section;
  }
  function progressForm(task, save) {
    const details = el('details','','vp3-production-task-progress');
    details.append(el('summary','Update progress'));
    const form = el('form');
    const fieldPrefix = 'vp3-production-task-progress-'+(++progressFormCount);
    const stateLabel = el('label','Progress');
    const state = el('select');
    state.id = fieldPrefix+'-state';
    stateLabel.htmlFor = state.id;
    for (const [value,label] of Object.entries(progressLabels)) state.append(new Option(label,value));
    state.value = task.progress;
    const noteLabel = el('label','Progress note (optional)');
    const note = el('textarea');
    note.id = fieldPrefix+'-note';
    noteLabel.htmlFor = note.id;
    note.maxLength = 1000;
    note.rows = 3;
    note.value = task.progress_note || '';
    const submit = el('button','Save progress');
    submit.type = 'submit';
    const feedback = el('p');
    feedback.dataset.formStatus = '';
    feedback.setAttribute('role','status');
    form.append(stateLabel,state,noteLabel,note,submit,feedback);
    form.addEventListener('submit',event => {
      event.preventDefault();
      void save({progress:state.value,note:note.value});
    });
    details.append(form);
    return details;
  }

  function taskHistory(task, {current, resume, expanded = false}) {
    const details = el('details','','vp3-production-task-history');
    const history = el('ol');
    const status = el('p');
    status.setAttribute('role','status');
    const controls = el('div','','vp3-production-task-actions');
    const form = el('form');
    const label = el('label','Reply');
    const reply = el('textarea');
    reply.id = 'vp3-production-task-reply-'+(++progressFormCount);
    label.htmlFor = reply.id;
    reply.required = true;
    reply.maxLength = 1000;
    reply.rows = 3;
    const send = el('button','Send reply');
    send.type = 'submit';
    const refresh = button('Refresh history',() => void loadHistory());
    const older = button('Older updates',() => void loadHistory(true));
    const resumeWork = button('Resume work',() => {
      if (live() && !busy && page?.can_resume) void resume(page.revision);
    });
    controls.append(refresh,older,resumeWork);
    form.append(label,reply,send);
    details.append(el('summary','Task history'),status,history,controls,form);
    const date = new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short'});
    const live = () => details.isConnected && current() && cfg === window.VP3_PRODUCTION_EMAIL_V1;
    const target = {production_id:task.production_id,id:task.id};
    let page = null, busy = false, retry = null;

    function sync() {
      form.hidden = !page?.can_reply;
      older.hidden = !page?.before;
      resumeWork.hidden = !resume || !page?.can_resume;
      details.setAttribute('aria-busy',String(busy));
      for (const control of [refresh,older,resumeWork,reply,send]) control.disabled = busy;
    }
    async function historyRequest(action, fields) {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(),25000);
      try {
        return await request(action,{...target,...fields},controller.signal);
      } finally {
        clearTimeout(timer);
      }
    }
    function errorText(error, fallback) {
      if ([401,403,404,419].includes(error.status)) {
        page = null;
        retry = null;
        reply.value = '';
        history.replaceChildren();
      }
      return error.status ? error.message : fallback;
    }
    async function loadHistory(more = false, confirmation = '') {
      if (!live() || busy) return;
      busy = true;
      sync();
      status.textContent = 'Loading task history…';
      try {
        const result = await historyRequest('task_history',{before:more?page.before:0});
        if (!live()) return;
        page = result;
        if (!more) history.replaceChildren();
        for (const item of result.items) {
          const row = el('li');
          const timestamp = el('time',date.format(item.at*1000));
          timestamp.dateTime = new Date(item.at*1000).toISOString();
          const caption = el('p',eventLabels[item.event]+' · '+item.author+' · ');
          caption.append(timestamp);
          row.append(caption);
          if (item.note) row.append(el('p',item.note,'vp3-production-task-note'));
          history.append(row);
        }
        status.textContent = confirmation || (history.childElementCount ? '' : 'No task updates yet.');
      } catch (error) {
        if (live()) status.textContent = errorText(error,'Could not load task history. Refresh to try again.');
      } finally {
        busy = false;
        if (live()) sync();
      }
    }
    form.addEventListener('submit',async event => {
      event.preventDefault();
      const note = reply.value.trim();
      if (!live() || busy || !page?.can_reply || !note) return;
      const values = {expected_revision:page.revision,note};
      const key = JSON.stringify(values);
      if (retry?.key !== key) retry = {key,id:crypto.randomUUID().replaceAll('-','')};
      busy = true;
      sync();
      status.textContent = 'Sending reply…';
      let refreshText = '';
      try {
        await historyRequest('task_reply',{...values,operation_id:retry.id});
        if (!live()) return;
        retry = null;
        reply.value = '';
        refreshText = 'Reply sent.';
      } catch (error) {
        if (!live()) return;
        if (error.status === 409) {
          retry = null;
          refreshText = error.message;
        } else {
          status.textContent = errorText(error,'The reply could not be confirmed. Send it again to check.');
        }
      } finally {
        busy = false;
        if (live()) sync();
      }
      if (refreshText) await loadHistory(false,refreshText);
    });
    details.addEventListener('toggle',() => { if (details.open) void loadHistory(); });
    details.open = expanded;
    sync();
    return details;
  }

  function mount({host, productionId = '', current = () => true, edit = null, onChange = () => {}, newTab = false}) {
    const team = Boolean(productionId);
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    const date = new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:zone});
    const root = el('section','','vp3-production-task-queue');
    const controls = el('div','','vp3-production-task-actions');
    const filters = el('select');
    const scopeSelect=el('select');scopeSelect.setAttribute('aria-label','Production assignment view');
    scopeSelect.append(new Option('My assignments','mine'),new Option('Revision tasks I manage','managed_revisions'));
    filters.setAttribute('aria-label','Production task filter');
    for (const [key,label] of Object.entries(labels)) {
      if (key !== 'blocked' && (team || key !== 'unassigned')) filters.append(new Option(label,key));
    }
    const status = el('p');
    status.setAttribute('role','status');
    const list = el('div','','vp3-production-task-results');
    let items = [], cursor = '', disposed = false, writing = false, loading = false, serial = 0, controller = null;
    const pending = new Map();
    const refresh = button('Refresh tasks',() => void load());
    if(!team)controls.append(scopeSelect);
    controls.append(filters,refresh);
    root.append(controls,status,list);
    host.replaceChildren(root);
    const live = () => {
      const chat = window.STONEFELLOW_CHAT;
      return !disposed && root.isConnected && current() && cfg === window.VP3_PRODUCTION_EMAIL_V1 &&
        (chat?.userId === undefined || String(chat.userId) === cfg.ownerKey) &&
        (chat?.workingAttentionBinding === undefined || chat.workingAttentionBinding === cfg.binding) &&
        !window.VP3ParticipantContinuity?.selectedContext?.();
    };
    function setBusy() {
      root.setAttribute('aria-busy',String(loading || writing));
      for (const control of root.querySelectorAll('button,select,textarea,input')) control.disabled = loading || writing;
    }
    function render() {
      list.replaceChildren();
      for (const item of items) {
        const card = el('article','','vp3-production-task-result');
        card.dataset.productionTaskId = item.id;
        card.append(el('h3',item.title));
        const subtitle = [item.production_title,labels[item.bucket]];
        if(item.priority&&item.priority!==5)subtitle.push('Priority '+item.priority+'/10');
        if (item.progress === 'in_progress' || item.progress === 'blocked') subtitle.push(progressLabels[item.progress]);
        if (team||scopeSelect.value==='managed_revisions') subtitle.push(item.assignee_name || 'Unassigned');
        card.append(el('p',subtitle.join(' · ')));
        if (item.due_epoch) card.append(el('p','Due '+date.format(item.due_epoch*1000)));
        if (item.progress_note) card.append(el('p',item.progress_note,'vp3-production-task-note'));
        const actions = el('div','','vp3-production-task-actions');
        actions.append(sourceLink('Open task',item.production_id,item.id,'task',newTab));
        if (item.email_id) actions.append(sourceLink('Open email',item.production_id,item.email_id,'source',newTab));
        if (item.story_id) actions.append(sourceLink('Open story',item.production_id,item.story_id,'source',newTab));
        if (item.can_edit && edit) actions.append(button('Edit assignment',() => edit(item)));
        if (item.can_update) {
          const completed = item.bucket !== 'completed';
          actions.append(button(completed?'Mark complete':'Reopen task',() => void update(item,'task_status',{completed},
            completed?'Production task completed.':'Production task reopened.')));
        }
        card.append(actions);
        if(item.video_review){
          card.append(el('p','Video review · Priority '+item.video_review.priority+'/10'+(item.video_review.priority===10?' — Urgent':'')));
          actions.append(sourceLink('Open exact video',item.production_id,item.video_review.delivery_id,'source',newTab));
        }
        if(item.video_revision)card.append(revisionPanel(item,{current:live,newTab,
          save:(action,values,confirmation)=>update(item,action,values,confirmation)}));
        if (item.can_progress) card.append(progressForm(item, values => update(item,'task_progress',values,'Production task progress updated.')));
        if (item.can_view_history) card.append(taskHistory(item,{current:live,resume:revision=>
          update({...item,revision},'task_progress',{progress:'in_progress',note:''},'Production task resumed.')}));
        list.append(card);
      }
      if (!items.length) list.append(el('p',cursor?'No matching tasks on this page.':'No matching production tasks.'));
      if (cursor) list.append(button('Load more tasks',() => void load(true)));
      setBusy();
    }
    async function load(more = false, confirmation = '') {
      if (!live() || writing) return;
      controller?.abort();
      controller = new AbortController();
      const active = controller;
      const ticket = ++serial;
      const timer = setTimeout(() => active.abort(),25000);
      loading = true;
      status.textContent = 'Loading production tasks…';
      if (!more) list.replaceChildren();
      setBusy();
      try {
        const result = await request('task_queue',{
          scope:team?'team':scopeSelect.value,...(team?{production_id:productionId}:{}),
          filter:filters.value,timezone:zone,cursor:more?cursor:''
        },active.signal);
        if (!live() || ticket !== serial) return;
        if (team && result.supports_progress && !filters.querySelector('option[value=blocked]')) {
          filters.add(new Option(labels.blocked,'blocked'),filters.querySelector('option[value=completed]'));
        }
        items = more?[...new Map([...items,...result.items].map(item=>[item.id,item])).values()]:result.items;
        cursor = result.next_cursor;
        status.textContent = confirmation;
        render();
      } catch (error) {
        if (!live() || ticket !== serial) return;
        items = []; cursor = ''; render();
        status.textContent = error.name==='AbortError'?'Loading timed out. Refresh tasks to try again.':error.message;
      } finally {
        clearTimeout(timer);
        if (live() && ticket === serial) { loading = false; setBusy(); }
      }
    }
    async function update(item,action,values,confirmation) {
      if (!live() || writing || loading) return;
      const payload = {production_id:item.production_id,id:item.id,expected_revision:item.revision,...values};
      const key = JSON.stringify([action,payload]);
      if (!pending.has(key)) pending.set(key,crypto.randomUUID().replaceAll('-',''));
      writing = true;
      status.textContent = 'Saving task…';
      setBusy();
      controller = new AbortController();
      const active = controller, timer = setTimeout(() => active.abort(),25000);
      try {
        await request(action,{...payload,operation_id:pending.get(key)},active.signal);
        if (!live()) return;
        pending.delete(key);
        writing = false;
        onChange();
        await load(false,confirmation);
      } catch (error) {
        if (!live()) return;
        writing = false;
        if ([403,404,409].includes(error.status)) {
          pending.delete(key);
          await load(false,error.message);
        } else {
          if ([401,419].includes(error.status)) { items = []; cursor = ''; render(); }
          status.textContent = error.status?error.message:'The task response could not be confirmed. Retry the same action.';
        }
      } finally {
        clearTimeout(timer);
        writing = false;
        if (live()) setBusy();
      }
    }
    function dispose() {
      if (disposed) return;
      disposed = true;
      controller?.abort();
      window.removeEventListener('stonefellow:chat-context-changing',dispose);
      window.removeEventListener('pagehide',dispose);
      root.remove();
    }
    window.addEventListener('stonefellow:chat-context-changing',dispose);
    window.addEventListener('pagehide',dispose);
    filters.addEventListener('change',() => void load());
    scopeSelect.addEventListener('change',()=>void load());
    void load();
    return {dispose};
  }
  window.VP3ProductionTaskQueueV1 = Object.freeze({mount,progressForm,taskHistory,revisionPanel});
})();
