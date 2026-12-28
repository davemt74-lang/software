(() => {
  'use strict';
  if (window.VP3TaskChatActionsV1) return;
  const bindings = new WeakMap();
  // A saved reminder and a live card can represent the same occurrence.
  // Remove stale controls in either direction, keeping the historical message.
  window.addEventListener('vp3:task-record-changed', ({detail}) => {
    if (!detail?.choice || detail.choice === 'still_active') return;
    const id = detail.kind === 'reminder' ? detail.id : detail.closed_reminder_id;
    const series = detail.choice === 'stop_repeating' || detail.choice === 'complete_task';
    if (!id || (!series && !detail.occurrence_id)) return;
    for (const box of document.querySelectorAll('.vp3-task-chat-actions[data-reminder-id]')) {
      if (box.dataset.reminderId !== String(id)) continue;
      if (!series && box.dataset.occurrenceId !== String(detail.occurrence_id)) continue;
      box.dataset.retired = 'true';
      box.querySelectorAll('button,select,details,.vp3-task-days,.vp3-task-followup').forEach(control => control.remove());
    }
  });
  function shopAgainPanel(host, hooks) {
    let version = 0;
    const current = ticket => ticket === version && host.isConnected && hooks.current();
    const request = (action, fields = {}) => window.VP3TaskWorkspaceV1.request(hooks.scope, {
      action, message_id: hooks.messageId, ...fields
    });
    function button(text, click) {
      const control = document.createElement('button');
      control.type = 'button';
      control.textContent = text;
      control.addEventListener('click', () => { if (hooks.current()) click(); });
      return control;
    }
    function reset() {
      version++;
      host.replaceChildren();
    }
    function show() {
      if (!host.hasChildNodes()) host.append(button('Shop again', open));
    }
    function close() {
      reset();
      show();
      host.firstChild.focus();
    }
    async function open() {
      reset();
      const ticket = version;
      const status = document.createElement('div');
      status.setAttribute('role', 'status');
      status.textContent = 'Loading items…';
      const cancel = button('Cancel', close);
      host.append(status, cancel);
      try {
        const preview = await request('shopping_again_preview');
        if (!current(ticket)) return;
        if (!preview.items.length) {
          status.textContent = 'This recap has no items to copy.';
          return;
        }
        const form = document.createElement('form');
        form.className = 'vp3-shop-again';
        const label = document.createElement('label'), name = document.createElement('input');
        label.append('New list name', name);
        name.value = preview.name;
        name.maxLength = 120;
        const picks = document.createElement('fieldset'), legend = document.createElement('legend');
        legend.textContent = 'Choose items for the next trip';
        picks.append(legend);
        const options = preview.items.map(item => {
          const row = document.createElement('div'), label = document.createElement('label');
          const check = document.createElement('input');
          check.type = 'checkbox';
          label.append(check, ' ' + item.original);
          row.append(label);
          let select;
          if (item.substitute) {
            const last = document.createElement('small');
            last.textContent = 'Picked up ' + item.substitute + ' last time';
            select = document.createElement('select');
            select.setAttribute('aria-label', 'Use for ' + item.original);
            select.add(new Option('Choose original or substitute', ''));
            select.add(new Option(item.original + ' (original)', 'original'));
            select.add(new Option(item.substitute + ' (last pickup)', 'substitute'));
            select.disabled = true;
            check.addEventListener('change', () => { select.disabled = !check.checked; });
            row.append(last, select);
          }
          picks.append(row);
          return {id:item.id, check, select};
        });
        const create = document.createElement('button');
        create.type = 'submit';
        create.textContent = 'Create list';
        const selection = () => options.filter(o => o.check.checked).map(o => [o.id, o.select ? o.select.value : 'original']);
        let pending, saving = false;
        const validate = () => {
          const items = selection();
          create.disabled = saving || !name.value.trim() || !items.length || items.some(([, choice]) => !choice);
        };
        form.addEventListener('input', validate);
        form.addEventListener('change', validate);
        form.append(label, picks, create, cancel);
        host.replaceChildren(form, status);
        status.textContent = '';
        validate();
        form.addEventListener('submit', async event => {
          event.preventDefault();
          if (saving || create.disabled || !current(ticket)) return;
          const fields = {name:name.value.trim(), items:selection(), revision:preview.revision};
          const signature = JSON.stringify(fields);
          if (pending?.signature !== signature) pending = {signature, id:crypto.randomUUID()};
          saving = true;
          name.disabled = picks.disabled = cancel.disabled = create.disabled = true;
          status.textContent = 'Creating list…';
          try {
            const result = await request('shopping_again_create', {...fields, request_id:pending.id});
            if (!current(ticket)) return;
            status.textContent = 'Created ' + result.name + ' with ' + result.count + (result.count === 1 ? ' item.' : ' items.');
            host.replaceChildren(status, button('Open list', () => {
              if (!window.VP3AgentActivityHub?.openTaskList(result.list_id)) status.textContent = 'Open ' + result.name + ' in Tasks & Lists.';
            }), button('Shop again', open));
            window.dispatchEvent(new CustomEvent('vp3:task-record-changed'));
          } catch (error) {
            if (!current(ticket)) return;
            if ([401,403,404,419].includes(error.status)) {
              reset();
              status.textContent = error.message;
              host.append(status);
              return;
            }
            saving = false;
            name.disabled = picks.disabled = cancel.disabled = false;
            status.textContent = error.message;
            validate();
          }
        });
        name.focus();
      } catch (error) {
        if (!current(ticket)) return;
        status.textContent = error.message;
        host.append(button('Retry', open));
      }
    }
    return {show, reset};
  }
  function followUpControls(make, execute, doneLabel = 'Done', doneChoice = 'done') {
    const row = document.createElement('div');
    row.className = 'vp3-task-followup';
    const select = document.createElement('select');
    select.setAttribute('aria-label','Remind me in');
    select.add(new Option('Remind me in…',''));
    for (const [minutes,label] of [[10,'10 minutes'],[30,'30 minutes'],[60,'1 hour'],[180,'3 hours'],[1440,'24 hours'],[4320,'3 days'],[10080,'7 days']]) {
      select.add(new Option(label,String(minutes)));
    }
    const save = make('Set reminder', () => {
      if (select.value) execute('remind_in',{minutes:Number(select.value),
        timezone:window.VP3_ORB_CONFIG?.taskControlsTimezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'});
    });
    save.hidden = true;
    select.addEventListener('change', () => { save.hidden = !select.value; });
    const active = make('Still active', () => execute('still_active'));
    active.title = 'Keep this open and hold this Top of Mind update for 24 hours. Scheduled reminders stay on.';
    row.append(make(doneLabel, () => execute(doneChoice)),active,select,save);
    return row;
  }

  function bindAttention(host, {scope, key, current, saved}) {
    if (!host || bindings.has(host) || !window.VP3TaskWorkspaceV1) return;
    let busy = false, pending;
    const status = document.createElement('span');
    status.setAttribute('role','status');
    const live = () => host.isConnected && current();
    const make = (text, fn) => {
      const b = document.createElement('button');
      b.type = 'button'; b.textContent = text;
      b.addEventListener('click', event => { if (event.isTrusted && live() && !busy) fn(); });
      return b;
    };
    const controls = followUpControls(make, async (choice, extra = {}) => {
      const fields = {action:'attention_execute',source_key:key,choice,...extra};
      const signature = JSON.stringify(fields);
      if (signature !== pending?.signature) pending = {signature,payload:{...fields,request_id:crypto.randomUUID()}};
      busy = true;
      status.textContent = 'Saving…';
      controls.querySelectorAll('button,select').forEach(b => b.disabled = true);
      try {
        const data = await window.VP3TaskWorkspaceV1.request(scope,pending.payload);
        if (!live()) return;
        controls.remove();
        status.textContent = data.message;
        saved(data);
        window.VP3TaskNotes?.refresh?.();
        window.dispatchEvent(new CustomEvent('vp3:task-record-changed',{detail:data.feedback}));
      } catch (error) {
        if (!live()) return;
        if ([401,403,404,409,419].includes(error.status)) controls.remove();
        status.textContent = error.message;
      } finally {
        busy = false;
        controls.querySelectorAll('button,select').forEach(b => b.disabled = false);
      }
    });
    bindings.set(host,{dispose:() => host.replaceChildren()});
    host.append(controls,status);
  }

  function bind(element,context,hooks) {
    if (!element || !hooks || bindings.has(element) || !window.VP3TaskWorkspaceV1) return;
    if(context.task_context?.route_errands && hooks.current() && window.VP3RouteErrandsV1){
      const host=document.createElement('div');host.className='vp3-task-chat-actions';
      (element.querySelector('.message-body')||element).append(host);
      const review=window.VP3RouteErrandsV1({host,current:hooks.current,initial:context.task_context.route_errands});
      bindings.set(element,{dispose(){review.reset();host.remove();}});
      return;
    }
    const receipt = context.tool_receipt;
    if (!context.task_context?.shopping_trip_recap && !context.task_context?.replacement_request && !context.task_context?.trip_checklist_recap && !context.task_context?.trip_list_offer && !context.task_context?.place_list && !context.reminder && !context.task_context?.pending_token && !context.sticky_notes?.some(r => r.kind === 'task_list')
      && !['tasks.lists','tasks.manage'].includes(receipt?.capability)) return;
    if (!hooks.current()) return;
    const box = document.createElement('div'); box.className = 'vp3-task-chat-actions';
    const status = document.createElement('span'); status.setAttribute('role','status'); box.append(status);
    (element.querySelector('.message-body') || element).append(box);
    if (context.reminder?.occurrence_id) {
      box.dataset.reminderId = String(context.reminder.id);
      box.dataset.occurrenceId = String(context.reminder.occurrence_id);
    }
    let busy = false, pending = null, model = null;
    const state = {dispose() { box.remove(); }}; bindings.set(element,state);
    const notice = text => { if (hooks.current()) status.textContent = text; };
    const make = (label,fn) => { const b = document.createElement('button'); b.type = 'button'; b.textContent = label; b.addEventListener('click',event => { if (event.isTrusted && !busy && hooks.current()) fn(); }); return b; };
    if(context.task_context?.shopping_trip_recap){
      box.dataset.shoppingRecap = '';
      const details=document.createElement('details'),summary=document.createElement('summary'),rows=document.createElement('div');
      const repeatHost=document.createElement('div'),repeat=shopAgainPanel(repeatHost,hooks);
      summary.textContent='View shopping trip recap';details.append(summary,rows,repeatHost);box.prepend(details);
      let signature='',disposed=false,poll,loading=false,epoch=0;
      function render(data){
        const key=JSON.stringify(data);
        if(key===signature)return;
        signature=key;rows.replaceChildren();repeat.show();
        const count=kind=>data.rows.filter(item=>item.state===kind).length;
        const substitutions=data.rows.filter(item=>item.state==='picked'&&item.picked).length;
        summary.textContent=data.list+' · '+count('picked')+' picked up, '+substitutions+' substitution'+(substitutions===1?'':'s')+', '+(count('needed')+count('other'))+' still needed';
        const owner=document.createElement('p');owner.textContent=data.shopper+' finished this stop.';rows.append(owner);
        for(const item of data.rows){
          const row=document.createElement('p'),label=document.createElement('strong');label.textContent=item.title;
          const detail=item.state==='other'?'With '+item.shopper:item.state==='picked'?(item.picked?'Picked up '+item.picked+' instead':'Picked up'):item.state==='skipped'?'Skipped this time':item.state==='earlier'?'Picked up on an earlier stop':item.state==='removed'?'Removed from list':item.decision==='keep'?'Kept on list':'Still needed';
          row.append(label,document.createTextNode(' · '+detail+' '));
          if(item.can_decide)for(const [choice,title] of [['keep','Keep on list'],['skip','Skip this time']]){
            row.append(make(title,()=>update({action:'shopping_recap_decide',task_id:item.id,task_revision:item.task_revision,assignment_revision:item.assignment_revision,choice})));
          }
          rows.append(row);
        }
      }
      async function update(fields={action:'shopping_recap_read'}){
        const writing=Boolean(fields.choice);
        if(busy||(!writing&&loading)||disposed||!hooks.current()||document.hidden)return;
        const ticket=++epoch;
        busy=writing;loading=true;
        try{
          const data=await window.VP3TaskWorkspaceV1.request(hooks.scope,{message_id:hooks.messageId,...fields});
          if(ticket===epoch&&!disposed&&hooks.current()){render(data);notice('');if(fields.choice)window.dispatchEvent(new CustomEvent('vp3:task-record-changed'));}
        }catch(error){
          if(ticket===epoch&&!disposed&&hooks.current()){
            if([401,403,404,409,419].includes(error.status)){signature='';rows.replaceChildren();repeat.reset();summary.textContent='View shopping trip recap';}
            notice(error.message);
            if(fields.choice)queueMicrotask(()=>update());
          }
        }finally{if(ticket===epoch){busy=false;loading=false;}}
      }
      const wake=()=>{if(!box.isConnected){dispose();return;}if(!hooks.current()){repeat.reset();rows.replaceChildren();summary.textContent='View shopping trip recap';signature='';return;}if(!observer||onscreen)void update();};
      let onscreen=false;
      const observer=typeof IntersectionObserver==='undefined'?null:new IntersectionObserver(entries=>{onscreen=entries[0].isIntersecting;if(onscreen)wake();});
      observer?.observe(box);
      function dispose(){disposed=true;repeat.reset();clearInterval(poll);observer?.disconnect();window.removeEventListener('focus',wake);document.removeEventListener('visibilitychange',wake);box.remove();}
      state.dispose=dispose;poll=setInterval(wake,15000);window.addEventListener('focus',wake);document.addEventListener('visibilitychange',wake);
      details.addEventListener('toggle',()=>{if(details.open)void update();});if(!observer)void update();return;
    }
    if(context.task_context?.replacement_request){
      box.dataset.shoppingReplacement = '';
      const card=document.createElement('div');box.prepend(card);
      const request=(action,choice)=>window.VP3TaskWorkspaceV1.request(hooks.scope,{action,message_id:hooks.messageId,...(choice?{choice}:{})});
      function render(data){
        if(!hooks.current()||!box.isConnected)return;
        card.replaceChildren();
        const title=document.createElement('strong'),proposal=document.createElement('p');
        title.textContent=data.list+' · '+data.original;proposal.textContent='Suggested replacement: '+data.suggestion;
        card.append(title,proposal);
        if(data.photo){
          const img=document.createElement('img');img.src=data.photo;img.alt='Shopper’s replacement photo';
          img.style.maxWidth='100%';img.style.maxHeight='24rem';card.append(img);
        }
        if(data.decision==='pending'){
          notice('');
          const use=make('Use '+data.suggestion,()=>{
            if(!data.can_remember){void update('use');return;}
            card.replaceChildren(title,proposal);
            card.append(make('Use once',()=>update('use')),make('Remember for this list',()=>update('remember')),make('Back',()=>render(data)));
            card.querySelector('button').focus();
          });
          card.append(use);
          for(const [choice,label] of [['look','Keep looking'],['skip','Skip this time']])
            card.append(make(label,()=>update(choice)));
        }else notice(({use:'Replacement approved.',remember:'Replacement approved and remembered for this list.',look:'Keep looking for the original item.',skip:'Item skipped.',expired:'The item or claim changed. This request has expired.'})[data.decision]);
      }
      async function update(choice){
        if(busy||!hooks.current())return;busy=true;
        try{
          render(await request(choice?'replacement_decide':'replacement_read',choice));
          if(choice&&hooks.current())window.dispatchEvent(new CustomEvent('vp3:task-record-changed'));
        }catch(error){
          if(!hooks.current())return;card.replaceChildren();
          if(choice&&error.status===409){try{render(await request('replacement_read'));}catch{}}
          notice(error.message);
          if(!card.childElementCount)card.append(make('Refresh request',()=>update()));
        }finally{busy=false;}
      }
      void update();return;
    }
    const sharedListId=receipt?.record_id;
    if(receipt?.capability==='tasks.lists'&&receipt.status==='read_complete'&&['remaining','claim_status'].includes(receipt.operation)&&Number.isSafeInteger(sharedListId)&&sharedListId>0){
      box.append(make('Open list',()=>{ if (!window.VP3AgentActivityHub?.openTaskList(sharedListId)) notice('The list workspace is unavailable.'); }));
      return;
    }
    async function execute(choice,extra = {}) {
      if (busy || !hooks.current()) return; busy = true; notice('Saving response…');
      const base = {action:'post_execute',message_id:hooks.messageId,choice,...(model?.record ? {revision:model.record.revision} : {}),...extra};
      const signature = JSON.stringify(base); if (!pending || pending.signature !== signature) pending = {signature,payload:{...base,request_id:crypto.randomUUID()}};
      box.querySelectorAll('button').forEach(b => b.disabled = true);
      try {
        const data = await window.VP3TaskWorkspaceV1.request(hooks.scope,pending.payload);
        if (!hooks.current()) return; pending = null; notice(data.message); hooks.result(data);
        box.querySelectorAll('button,select,details,.vp3-task-days,.vp3-task-followup').forEach(b => b.remove()); window.VP3TaskNotes?.refresh?.();
        window.dispatchEvent(new CustomEvent('vp3:task-record-changed',{detail:data.feedback}));
      } catch (error) {
        if (!hooks.current()) return; notice(error.message);
        if ([401,403,404,409,419].includes(error.status)) box.querySelectorAll('button,select').forEach(b => b.remove());
      } finally { busy = false; if (hooks.current()) box.querySelectorAll('button').forEach(b => b.disabled = false); }
    }
    if(context.task_context?.trip_checklist_recap){
      const items=document.createElement('div');box.prepend(items);
      const request=fields=>window.VP3TaskWorkspaceV1.request(hooks.scope,{message_id:hooks.messageId,...fields});
      function render(rows){
        if(!hooks.current())return;
        items.replaceChildren();
        for(const item of rows){
          const group=document.createElement('fieldset'),title=document.createElement('legend');
          title.textContent=item.title+(item.done?' · Done':'');group.append(title);items.append(group);
          if(item.done)continue;
          const question=document.createElement('input');question.type='text';question.maxLength=240;
          question.setAttribute('aria-label','Research question for '+item.title);question.placeholder='Research question (optional)';
          const save=async choice=>{
            busy=true;group.disabled=true;
            try{
              const result=await request({action:'recap_item',choice,task_id:item.id,task_revision:item.revision,
                request_id:crypto.randomUUID(),...(choice==='research'?{notes:question.value}:{})});
              if(!hooks.current())return;
              if(choice==='done'){render(result.items);window.dispatchEvent(new CustomEvent('vp3:task-record-changed'));}
              notice(result.message);
            }catch(error){notice(error.message);}
            finally{busy=false;group.disabled=false;}
          };
          group.append(make('Remind me next visit',()=>save('remind')),make('Mark done',()=>save('done')),question,make('Request research',()=>save('research')));
        }
        if(!rows.length)notice('No remaining items on this list.');
      }
      void request({action:'recap_read'}).then(r=>render(r.items)).catch(error=>notice(error.message));
      return;
    }
    if(context.task_context?.trip_list_offer){
      for(const [choice,label] of Object.entries({now:'Show now',arrival:'Show on arrival',always:'Always show here',skip:'Skip'})){
        box.append(make(label,async()=>{
          busy=true;const buttons=[...box.querySelectorAll('button')];buttons.forEach(b=>b.disabled=true);
          try{
            const out=await window.VP3TaskWorkspaceV1.request(hooks.scope,{action:'trip_list_choice',message_id:hooks.messageId,choice});
            if(hooks.current()){
              buttons.forEach(b=>b.remove());notice(out.message);
              if(out.checklist_url){const link=document.createElement('a');link.href=out.checklist_url;link.textContent='Open checklist';box.append(link);}
            }
          }catch(e){if(hooks.current()){buttons.forEach(b=>b.disabled=[403,404,409].includes(e.status));notice(e.message);}}
          finally{busy=false;}
        }));
      }
      return;
    }
    if(context.task_context?.place_list){
      const checklist=document.createElement('div');box.prepend(checklist);
      const whole=make('Request list research',async()=>{
        whole.disabled=true;
        try{const out=await window.VP3TaskWorkspaceV1.request(hooks.scope,{action:'research_interest',kind:'list',id:context.task_context.list_id});notice(out.message);}
        catch(e){notice(e.message);whole.disabled=false;}
      });
      if(context.task_context.list_id)box.append(whole);
      const read=()=>window.VP3TaskWorkspaceV1.request(hooks.scope,{action:'place_list_items',message_id:hooks.messageId});
      function render(items){
        if(!hooks.current())return;
        checklist.replaceChildren();
        for(const item of items){
          const label=document.createElement('label'),check=document.createElement('input');
          check.type='checkbox';check.checked=item.done;check.disabled=item.done;
          label.append(check,document.createTextNode(' '+item.title));checklist.append(label);
          const research=make('Request item research',async()=>{
            research.disabled=true;
            try{const out=await window.VP3TaskWorkspaceV1.request(hooks.scope,{action:'research_interest',kind:'task',id:item.id});notice(out.message);}
            catch(e){notice(e.message);research.disabled=false;}
          });
          research.setAttribute('aria-label','Request research for '+item.title);
          checklist.append(research,document.createElement('br'));
          check.addEventListener('change',async event=>{
            if(!event.isTrusted||busy||!hooks.current())return;
            busy=true;checklist.querySelectorAll('input').forEach(node=>node.disabled=true);
            try{
              const data=await window.VP3TaskWorkspaceV1.request(hooks.scope,{action:'place_list_check',message_id:hooks.messageId,task_id:item.id,task_revision:item.revision,request_id:crypto.randomUUID()});
              if(!hooks.current())return;render(data.items);notice('Checked off '+item.title+'.');
              window.VP3TaskNotes?.refresh?.();window.dispatchEvent(new CustomEvent('vp3:task-record-changed'));
            }catch(e){
              if(hooks.current()){
                notice(e.message);
                try{render((await read()).items);}catch{checklist.replaceChildren();}
              }
            }finally{busy=false;}
          });
        }
        if(!items.length)notice('No items remain on this checklist.');
      }
      void read().then(data=>render(data.items)).catch(e=>notice(e.message));
      return;
    }
    void (async () => {
      try {
        model = await window.VP3TaskWorkspaceV1.request(hooks.scope,{action:'post_read',message_id:hooks.messageId});
        if (!hooks.current() || box.dataset.retired) { box.remove(); return; }
        if (model.mode === 'list_confirmation') box.prepend(make('Create list',() => execute('confirm_list')),make('Cancel',() => execute('cancel_list')));
        else if (model.mode === 'reminder') {
          const repeats = !['none','once'].includes(model.record.reminder.recurrence);
          box.prepend(followUpControls(make,execute,repeats ? 'Done today' : 'Done','done_today'));
          const more = document.createElement('details'), summary = document.createElement('summary');
          summary.textContent = 'More';
          more.append(summary,make('Snooze 10 min',() => execute('snooze')),make('Dismiss',() => execute('dismiss')));
          if (repeats) more.append(make('Stop repeating',() => execute('stop_repeating')));
          box.append(more);
        } else if (!model.record.archived_at) {
          if (model.record.kind === 'task' && !['completed','cancelled'].includes(model.record.status)) box.prepend(followUpControls(make,execute,'Complete task','complete_task'));
          if (model.record.kind !== 'task' || !['completed','cancelled'].includes(model.record.status)) {
            const days = window.VP3TaskWorkspaceV1.daysControl(model.record,payload => execute('remind_days',{days:payload.schedule.days,timezone:payload.schedule.timezone}));
            if (model.record.kind === 'task') {
              const more = document.createElement('details'), summary = document.createElement('summary');
              summary.textContent = 'Choose days'; more.append(summary,days); box.append(more);
            } else box.prepend(days);
          }
        }
        if (hooks.voice && !element.querySelector('[data-initiative-reply]')) {
          const reply=make('🎤 Reply',() => hooks.voice(notice,model.record));
          reply.dataset.taskVoiceReply='';box.append(reply);
        }
      } catch (error) { if (hooks.current() && ![403,404,409].includes(error.status)) notice(error.message); else box.remove(); }
    })();
  }
  window.VP3TaskChatActionsV1 = Object.freeze({bind,bindAttention});
  window.dispatchEvent(new Event('vp3:task-actions-ready'));
  // Chat may restore before the deferred specialist assets finish loading.
  for (const element of document.querySelectorAll('[data-chat-message-id]')) if (element._vp3TaskControlsBinding) bind(element,...element._vp3TaskControlsBinding);
})();
