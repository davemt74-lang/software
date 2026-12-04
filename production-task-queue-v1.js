(() => {
  'use strict';
  const cfg = window.VP3_PRODUCTION_EMAIL_V1;
  if (window.VP3ProductionTaskQueueV1 || !cfg || !cfg.csrf || !cfg.binding || !/^[1-9]\d*$/.test(cfg.ownerKey)) return;
  const endpoint = new URL(cfg.endpoint, location.href);
  const desk = new URL(cfg.deskUrl, location.href);
  if (endpoint.origin !== location.origin || desk.origin !== location.origin) return;

  const labels = {
    open: 'All open tasks', overdue: 'Overdue', today: 'Due today', upcoming: 'Upcoming',
    unscheduled: 'No due date', unassigned: 'Unassigned', completed: 'Completed'
  };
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
  function sourceLink(label, production, id, parameter, newTab) {
    const link = el('a',label);
    const href = new URL(desk);
    href.searchParams.set('production',production);
    href.searchParams.set(parameter,id);
    link.href = href.href;
    if (newTab) { link.target = '_blank'; link.rel = 'noopener noreferrer'; }
    return link;
  }
  function mount({host, productionId = '', current = () => true, edit = null, onChange = () => {}, newTab = false}) {
    const team = Boolean(productionId);
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    const date = new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:zone});
    const root = el('section','','vp3-production-task-queue');
    const controls = el('div','','vp3-production-task-actions');
    const filters = el('select');
    filters.setAttribute('aria-label','Production task filter');
    for (const [key,label] of Object.entries(labels)) {
      if (team || key !== 'unassigned') filters.append(new Option(label,key));
    }
    const status = el('p');
    status.setAttribute('role','status');
    const list = el('div','','vp3-production-task-results');
    let items = [], cursor = '', disposed = false, writing = false, loading = false, serial = 0, controller = null;
    const pending = new Map();
    const refresh = button('Refresh tasks',() => void load());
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
    async function request(action, payload, signal) {
      const response = await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal,
        headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.binding},
        body:JSON.stringify({action,csrf_token:cfg.csrf,...payload})});
      const data = await response.json();
      if (!response.ok || !data?.ok) throw Object.assign(Error(data?.error || 'This task request could not be verified.'),{status:response.status});
      return data;
    }
    function setBusy() {
      root.setAttribute('aria-busy',String(loading || writing));
      for (const control of root.querySelectorAll('button,select')) control.disabled = loading || writing;
    }
    function render() {
      list.replaceChildren();
      for (const item of items) {
        const card = el('article','','vp3-production-task-result');
        card.dataset.productionTaskId = item.id;
        card.append(el('h3',item.title));
        card.append(el('p',[item.production_title,labels[item.bucket],...(team?[item.assignee_name || 'Unassigned']:[])].join(' · ')));
        if (item.due_epoch) card.append(el('p','Due '+date.format(item.due_epoch*1000)));
        const actions = el('div','','vp3-production-task-actions');
        actions.append(sourceLink('Open task',item.production_id,item.id,'task',newTab));
        if (item.email_id) actions.append(sourceLink('Open email',item.production_id,item.email_id,'source',newTab));
        if (item.story_id) actions.append(sourceLink('Open story',item.production_id,item.story_id,'source',newTab));
        if (item.can_edit && edit) actions.append(button('Edit assignment',() => edit(item)));
        if (item.can_update) actions.append(button(item.bucket==='completed'?'Reopen task':'Mark complete',() => void update(item)));
        card.append(actions);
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
          scope:team?'team':'mine',...(team?{production_id:productionId}:{}),
          filter:filters.value,timezone:zone,cursor:more?cursor:''
        },active.signal);
        if (!live() || ticket !== serial) return;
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
    async function update(item) {
      if (!live() || writing || loading) return;
      const completed = item.bucket !== 'completed';
      const key = item.id+':'+item.revision+':'+completed;
      if (!pending.has(key)) pending.set(key,crypto.randomUUID().replaceAll('-',''));
      writing = true;
      status.textContent = 'Saving task…';
      setBusy();
      controller = new AbortController();
      const active = controller, timer = setTimeout(() => active.abort(),25000);
      try {
        await request('task_status',{
          production_id:item.production_id,id:item.id,expected_revision:item.revision,
          completed,operation_id:pending.get(key)
        },active.signal);
        if (!live()) return;
        pending.delete(key);
        writing = false;
        onChange();
        await load(false,completed?'Production task completed.':'Production task reopened.');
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
    void load();
    return {dispose};
  }
  window.VP3ProductionTaskQueueV1 = Object.freeze({mount});
})();
