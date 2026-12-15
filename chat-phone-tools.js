(() => {
  'use strict';
  const cfg = window.STONEFELLOW_CHAT;
  const panel = document.getElementById('chatToolsPanel');
  const quick = document.getElementById('chatToolsQuickActions');
  const connections = document.getElementById('chatConnectionTools');
  if (!panel || !quick || !connections || !cfg?.workingAttentionBinding) return;
  const assets = document.currentScript.dataset;
  const el = (tag, text) => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    return node;
  };
  const button = text => Object.assign(el('button', text), {type:'button'});
  const newPhone = button('+ New phone');
  quick.append(newPhone);
  const pairing = el('section');
  pairing.hidden = true;
  const pairingStatus = el('p');
  pairingStatus.setAttribute('role','status');
  quick.after(pairing, pairingStatus);
  let frame;
  function endPairing(message = '') {
    frame?.remove();
    frame = null;
    pairing.hidden = true;
    pairingStatus.textContent = message;
    newPhone.setAttribute('aria-expanded','false');
  }
  endPairing();
  newPhone.addEventListener('click', () => {
    if (frame) { endPairing(); return; }
    const url = new URL('phone-tracking.php', location.href);
    url.searchParams.set('chat_pairing','1');
    url.searchParams.set('connect','1');
    const cid = window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.();
    if (cid > 0) {
      url.searchParams.set('conversation_id', String(cid));
      url.searchParams.set('agent', String(cfg.agentId || 0));
    }
    frame = el('iframe');
    frame.title = 'Connect and approve a phone';
    frame.allow = "clipboard-write 'self'";
    frame.className = 'chat-phone-pairing-frame';
    frame.src = url.href;
    pairingStatus.textContent = '';
    pairing.hidden = false;
    pairing.append(frame);
    newPhone.setAttribute('aria-expanded','true');
    frame.focus();
    frame.scrollIntoView({block:'nearest'});
  });
  window.addEventListener('message', event => {
    if (!frame || event.origin !== location.origin || event.source !== frame.contentWindow || event.data?.type !== 'vp3:phone-pairing-closed') return;
    endPairing(typeof event.data.message === 'string' ? event.data.message : '');
    newPhone.focus();
  });

  const notifications = el('details');
  notifications.className = 'vp3-chat-phone-notifications';
  const phones = el('select');
  phones.setAttribute('aria-label','Phone for notifications');
  const refresh = button('Reload phones');
  const feedback = el('p');
  feedback.setAttribute('role','status');
  const settings = el('div'), health = el('div');
  const listOptions = el('details'), listBody = el('div');
  listOptions.append(el('summary','Shared list alerts and quiet hours'),listBody);
  notifications.append(el('summary','Phone notifications'), phones, refresh, feedback, settings, health, listOptions);
  connections.append(notifications);
  let devices = [], revision = 0, healthPanel;
  const active = () => notifications.open && !panel.hidden && !document.hidden;
  async function request(action, fields = {}) {
    const url = new URL('api/phone-tracking-v1.php',location.href);
    const opts = {credentials:'same-origin',cache:'no-store',redirect:'error',signal:AbortSignal.timeout(action==='phone_response'&&fields.operation==='analyze'?120000:15000),
      headers:{'X-VP3-Working-Attention':cfg.workingAttentionBinding}};
    if (action === 'state' || action === 'push_status') {
      url.search = new URLSearchParams({action,...fields});
    } else {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify({action,csrf_token:cfg.csrf,request_id:crypto.randomUUID(),...fields});
    }
    const response = await fetch(url,opts);
    const data = await response.json();
    if (!response.ok || !data.ok) throw Object.assign(Error(data.error || 'Phone settings are unavailable.'),{status:response.status});
    return data;
  }
  // Only buttons from an authenticated private phone turn can run an inline
  // check. A pasted URL, new tab or page load simply opens Phone Tracking.
  const thread=document.getElementById('chatThread');
  const inFlight=new Set();
  thread?.addEventListener('click',async event=>{
    if(!event.isTrusted||event.defaultPrevented||event.button!==0||event.ctrlKey||event.shiftKey||event.metaKey||event.altKey)return;
    const link=event.target.closest?.('.chat-agent-actions > a.chat-agent-action');
    if(link)void runInline(link,false,event);
  });
  async function runInline(link,resume,event){
    const post=link?.closest('[data-chat-message-role="assistant"]');
    if(!post)return;
    const url=new URL(link.href),action=url.searchParams.get('assist'),id=url.searchParams.get('device_id');
    if(url.origin!==location.origin||url.pathname!==new URL('phone-tracking.php',location.href).pathname
       ||!/^[a-f0-9]{32}$/.test(id||''))return;
    const reply=url.searchParams.get('response');
    const op=url.searchParams.get('follow'),exchange=url.searchParams.get('exchange_id'),version=Number(url.searchParams.get('version'));
    if(reply){
      const labels={thread:['Conversation','Answer question','View progress'],view:['View photo','Download file'],again:['Request another'],analyze:['Analyze photo']};
      if(op||resume||url.hash!=='#phone-communication-profile'||!Object.hasOwn(labels,reply)||!labels[reply].includes(link.textContent)
        ||!/^[a-f0-9]{32}$/.test(exchange||'')||!Number.isSafeInteger(version)||version<1)return;
    }else if(op){
      if(resume||url.hash!=='#phone-communication-profile'||!['remind','cancel'].includes(op)
        ||link.textContent!==(op==='remind'?'Send reminder':'Cancel request')||!/^[a-f0-9]{32}$/.test(exchange||'')
        ||!Number.isSafeInteger(version)||version<1)return;
    }else if(url.hash!=='#phone-push-owner'||!({test:['Send test notification'],check:['Check worker','Check again'],history:['Incident history']})[action]?.includes?.(link.textContent))return;
    const page=()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.();
    const initial=page(),cid=Number(post.dataset.chatConversationId),mid=Number(post.dataset.chatMessageId);
    if(!initial||cid!==initial.conversation||!Number.isSafeInteger(mid)||mid<1)return;
    event?.preventDefault();
    const key=id+'/'+(op||reply?exchange:action);
    const slot='vp3-phone-check-v1/'+[initial.owner,initial.agent,cid,mid,key].join('/');
    const remember=value=>{
      try{if(value)localStorage.setItem(slot,JSON.stringify(value));else localStorage.removeItem(slot);}catch{}
    };
    let saved;
    if(!op&&!reply&&action!=='history'){
      try{saved=JSON.parse(localStorage.getItem(slot));}catch{}
      if(saved&&!(saved.until>Date.now()&&saved.until<=Date.now()+600000)){remember(null);saved=null;}
    }
    if(resume&&(!saved||document.hidden||navigator.onLine===false))return;
    if(inFlight.has(key))return;
    const binding=cfg.workingAttentionBinding,csrf=cfg.csrf;
    const current=()=>{
      const now=page();
      return post.isConnected&&link.isConnected&&Number(post.dataset.chatMessageId)===mid&&now?.owner===initial.owner
        &&now?.agent===initial.agent&&now?.conversation===cid&&cfg.csrf===csrf&&cfg.workingAttentionBinding===binding;
    };
    const group=link.parentNode;
    let host=group.nextElementSibling;
    if(!host?.classList.contains('phone-check-result')){
      host=el('div');host.className='phone-check-result';group.after(host);
    }
    inFlight.add(key);link.setAttribute('aria-busy','true');
    try{
      if(reply){
        if(!current()||document.hidden)return;
        if(reply==='thread'){
          await conversation(host,{message_id:mid,agent_id:initial.agent,conversation_id:cid,
            device_id:id,exchange_id:exchange,version},current,group);
          return;
        }
        const confirmation=reply==='again'?'Send the same request to this phone again?':
          reply==='analyze'?'Send this photo to your configured AI provider for analysis? This may use account credits.':'';
        if(confirmation&&(!window.confirm(confirmation)||!current()))return;
        host.setAttribute('role','status');
        host.textContent=reply==='analyze'?'Analyzing this photo…':reply==='view'?'Opening the submission…':'Sending a new request…';
        const value=await request('phone_response',{message_id:mid,agent_id:initial.agent,conversation_id:cid,
          device_id:id,exchange_id:exchange,version,operation:reply,confirmed:!!confirmation});
        if(!current()||document.hidden||value.device_id!==id||value.exchange_id!==exchange)return;
        if(reply==='view'){
          await displayFile(value,host,exchange,current);
        }else if(reply==='again'&&/^[a-f0-9]{32}$/.test(value.new_id)){
          const target=new URL(link.href);
          target.searchParams.delete('response');target.searchParams.delete('version');
          target.searchParams.set('exchange_id',value.new_id);
          link.href=target.href;link.textContent='View new request';
          host.textContent='Request #'+value.new_id.slice(0,8)+' sent. The original response is still available.';
        }else if(reply==='analyze'&&value.analysis){
          host.replaceChildren(el('strong','Photo analysis'),el('p',value.analysis));
          link.remove();
        }else throw Error('Incomplete response');
        return;
      }
      if(op){
        const label=op==='remind'?'Send one reminder for':'Cancel';
        if(!current()||!window.confirm(label+' request #'+exchange.slice(0,8)+'?')||!current())return;
        const value=await request('phone_followup',{message_id:mid,agent_id:initial.agent,conversation_id:cid,
          device_id:id,exchange_id:exchange,version,operation:op,confirmed:true});
        if(!current()||value.device_id!==id||value.exchange_id!==exchange)return;
        host.textContent=value.answer;
        for(const item of group.querySelectorAll('a[href*="follow="]')){
          const target=new URL(item.href);
          if(op==='remind'&&target.searchParams.get('follow')==='cancel'){
            target.searchParams.set('version',String(value.version));item.href=target.href;
          }else item.remove();
        }
        return;
      }
      await import(assets.health);
      if(!current()||document.hidden)return;
      await window.VP3PhoneAssistanceV1({host,request,id,action,current,resume,saved,remember,
        scope:{message_id:mid,agent_id:initial.agent,conversation_id:cid}});
    }catch(_error){if(current())host.textContent=reply?
      (_error.status===403||_error.status===404?'This response or permission is no longer available.':
       reply==='thread'?'Could not load this conversation. Reopen the response to try again.':
       reply==='analyze'?'Analysis is unavailable or still in progress. Reopen the response to check.':
       reply==='again'?'Could not confirm a new request. Reopen the original response to check.':'This attachment could not be verified. Open the request to check.'):op?'Refresh the request to confirm its current status.':'Open Phone Tracking to check this connection.';}
    finally{inFlight.delete(key);link.removeAttribute('aria-busy');}
  }
  // Interpret a directed instruction only while the user has one explicit
  // request open. The editable preview still needs a separate confirmation.
  const previews=new WeakMap();
  window.VP3PhoneFollowupDraftV1=message=>{
    const match=/^\s*ask (?:him|her|them) (to|if|when|where|what|how|why)\s+(.+)$/i.exec(message);
    const open=thread?.querySelectorAll('.phone-request-thread');
    if(!match||open?.length!==1)return false;
    const preview=previews.get(open[0]);
    if(!preview)return false;
    const verb=match[1].toLowerCase(),body=match[2].trim();
    const kind=verb!=='to'?'question':/\b(?:image|photo|picture|snapshot|retake)\b/i.test(body)?'photo_request':
      /\b(?:document|file|pdf)\b/i.test(body)?'file_request':'task';
    const instruction=verb==='to'?'Please '+body:verb==='if'?'Can you confirm whether '+body:verb+' '+body;
    return preview(kind,instruction[0].toUpperCase()+instruction.slice(1));
  };
  // Main Feed and the inline conversation share the same private task record.
  const boardButton=button('Phone tasks');
  quick.append(boardButton);
  const scopeNow=()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.();
  const stateNames={recovery:'Needs reassignment',question:'Needs an answer',review:'Ready for review',blocked:'Blocked',
    overdue:'Overdue',stalled:'No recent progress',offered:'Open offer',waiting:'Awaiting acceptance',active:'In progress'};
  const localMinute=ms=>{
    const date=new Date(ms);
    return new Date(ms-date.getTimezoneOffset()*60000).toISOString().slice(0,16);
  };
  function routeForm(parent,people,task,send){
    const details=el('details'),form=el('form'),status=el('p');
    const fresh=!task;
    const heading=fresh?'Choose phones or make a shared offer':task.status==='recovery'?'Reassign task':'Hand off task';
    details.append(el('summary',heading),form);
    form.className='request-schedule dispatch-form';
    const list=el('fieldset');
    list.append(el('legend','Choose recipients'));
    const choices=people.map(person=>{
      const label=el('label'),box=el('input');
      box.type='checkbox';box.value=person.binding.device_id;
      const same=task?.phones.some(p=>p.device_id===box.value);
      const name=person.name+(people.filter(p=>p.name===person.name).length>1?' · '+box.value.slice(0,6):'');
      const detail=person.preference==='preferred'?'Recommended from two reviews':person.preference==='avoid'?'Two reviews suggest another phone':'';
      label.append(box,el('span',name));
      if(detail||same)label.append(el('small',[same?'Current recipient':'',detail].filter(Boolean).join(' · ')));
      list.append(label);
      return {person,name,box};
    });
    const explanation=el('small','Choose one phone to assign directly or several for a shared offer. The first person to claim it gets the task.');
    form.append(list,explanation);
    const addField=(label,element)=>{
      const row=el('label',label);element.setAttribute('aria-label',label);row.append(element);form.append(row);return element;
    };
    const title=fresh?addField('Private task title',el('input')):null;
    if(title){title.maxLength=180;title.required=true;}
    const text=addField('Instructions for selected phones',el('textarea'));
    text.required=true;text.rows=3;text.maxLength=1000;
    form.append(el('small','Only these instructions and the schedule go to the selected phones. Prior messages and files stay private.'));
    const due=addField('New deadline',el('input')),next=addField('Optional check-in',el('input'));
    const now=Date.now();
    due.type=next.type='datetime-local';due.required=true;due.min=next.min=localMinute(now+60000);
    due.max=localMinute(now+28*86400000);
    due.value=localMinute(task?.due*1000>now+60000?task.due*1000:now+86400000);
    next.max=due.value;due.addEventListener('change',()=>{next.max=due.value;});
    const timezone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
    const submit=button('Review and send');submit.type='submit';status.setAttribute('role','status');
    form.append(el('small',timezone+' · Up to 28 days'),submit,status);
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      if(!event.isTrusted||submit.disabled||!details.isConnected)return;
      const selected=choices.filter(item=>item.box.checked);
      if(!selected.length||selected.length>8){status.textContent='Choose between 1 and 8 phones.';return;}
      const fields={recipients:selected.map(item=>item.person.binding),timezone,message:text.value.trim(),
        due:Date.parse(due.value)/1000,next:next.value?Date.parse(next.value)/1000:0};
      if(title)fields.title=title.value.trim();
      if(!fields.message||new TextEncoder().encode(fields.message).length>1000||title&&!fields.title){
        status.textContent='Complete the fields. Instructions can use up to 1,000 bytes.';return;
      }
      if(fields.due*1000<=Date.now()||fields.next&&(fields.next*1000<=Date.now()||fields.next>=fields.due)){
        status.textContent='Use a future deadline and an earlier check-in.';return;
      }
      const prompt=(selected.length>1?'Offer this task to ':'Assign this task to ')+selected.map(item=>item.name).join(', ')+'?'+
        (task?.phones.length?'\nCurrent assignments and unfinished uploads will close.':'')+
        '\nDue '+new Date(fields.due*1000).toLocaleString()+(fields.next?'\nCheck-in '+new Date(fields.next*1000).toLocaleString():'')+'\n\n'+fields.message;
      if(!window.confirm(prompt))return;
      submit.disabled=true;status.textContent='Sending…';
      try{await send(fields);}
      catch(error){status.textContent=error.status===429?'Request limit reached. Try again later.':
        'Could not verify this assignment. Refresh and check the current recipients before retrying.';}
      finally{submit.disabled=false;}
    });
    parent.append(details);
  }
  function openBoard(focusId=0){
    const start=scopeNow(),token=cfg.workingAttentionBinding,csrf=cfg.csrf;
    if(!start||document.hidden)return;
    if(!panel.hidden)panel.querySelector('.chat-tools-header button')?.click();
    const dialog=el('dialog'),head=el('header'),title=el('h2','Phone tasks'),body=el('div');
    const close=button('Close'),refresh=button('Refresh'),back=button('All tasks');
    dialog.className='phone-task-board';dialog.setAttribute('aria-label','Phone tasks');
    head.append(title,back,refresh,close);dialog.append(head,body);document.body.append(dialog);
    let revision=0,busy=false,filter='',snapshot=[];
    const active=()=>{
      const s=scopeNow();
      return dialog.open&&!document.hidden&&s?.owner===start.owner&&s.agent===start.agent&&s.conversation===start.conversation
        &&cfg.workingAttentionBinding===token&&cfg.csrf===csrf;
    };
    const clean=()=>{if(!active())dialog.close();};
    const clear=()=>dialog.close();
    const guard=setInterval(clean,600);
    document.addEventListener('visibilitychange',clean);
    window.addEventListener('vp3:participant-task-context',clear);
    window.addEventListener('pagehide',clear);
    dialog.addEventListener('close',()=>{
      clearInterval(guard);document.removeEventListener('visibilitychange',clean);
      window.removeEventListener('vp3:participant-task-context',clear);window.removeEventListener('pagehide',clear);
      dialog.remove();
    },{once:true});
    close.addEventListener('click',clear);
    const binding={conversation_id:start.conversation,agent_id:start.agent};
    const command=async(operation,fields={})=>{
      if(!active())throw Error();
      const result=await request('phone_response',{...binding,operation,...fields});
      if(!active())throw Error();
      return result;
    };
    const fail=error=>{
      if(!active())return;
      body.replaceChildren(el('p',error.status===403?'Open Phone tasks from your private Main Feed.':
        'This assignment changed or is unavailable. Refresh to check its current status.'));
    };
    const detail=async(task,phone)=>{
      const id=++revision;
      back.hidden=false;refresh.hidden=true;
      body.replaceChildren();
      try{
        await conversation(body,{...binding,board_task:task.task,device_id:phone.device_id,
          exchange_id:phone.exchange_id,version:phone.version},()=>active()&&id===revision,body,()=>load());
      }catch(error){if(id===revision)fail(error);}
    };
    function render(people,more,message){
      const tabs=el('div'),list=el('div'),status=el('p',message);
      tabs.className='dispatch-filters';list.className='dispatch-list';status.setAttribute('role','status');
      const rank=Object.keys(stateNames);
      snapshot.sort((a,b)=>rank.indexOf(a.status)-rank.indexOf(b.status)||a.due-b.due);
      if(!snapshot.some(t=>t.status===filter))filter='';
      for(const type of ['',...rank]){
        const count=snapshot.filter(t=>!type||t.status===type).length;
        if(!count&&type)continue;
        const pill=button((stateNames[type]||'All')+' · '+count);pill.setAttribute('aria-pressed',String(type===filter));
        pill.addEventListener('click',()=>{if(!busy){filter=type;render(people,more,message);}});tabs.append(pill);
      }
      body.replaceChildren(status,tabs,list);
      if(!snapshot.length)list.append(el('p',more?'No active tasks in this group.':'No open phone tasks. Open a completed response in Main Feed and choose Conversation to get started.'));
      for(const t of snapshot){
        if(filter&&t.status!==filter)continue;
        const row=el('article'),heading=el('div'),tools=el('div'),slot=el('div');
        row.className='phone-request-thread dispatch-card';row.dataset.status=t.status;
        heading.className='dispatch-heading';tools.className='request-choices';
        heading.append(el('small','Task #'+t.task),el('b',stateNames[t.status]));
        row.append(heading,el('strong',t.title),el('span',[t.phones.map(p=>p.phone).join(', ')||'Unassigned',
          t.due?'Due '+new Date(t.due*1000).toLocaleString():''].filter(Boolean).join(' · ')),el('p',t.advice),tools,slot);
        if(t.history.length){
          const history=el('details');history.append(el('summary','Assignment history'));
          for(const item of t.history){
            const change={declined:'Declined',withdrawn:'Offer closed',changes:'Changes requested',expired:'Expired',canceled:'Canceled'}[item.state]||'Earlier assignment';
            history.append(el('p',item.phone+' · '+change+' · '+new Date(item.at*1000).toLocaleString()));
          }
          row.append(history);
        }
        const apply=async(operation,fields)=>{
          if(!active()||busy||!row.isConnected)throw Error();
          busy=true;refresh.disabled=true;
          try{
            const result=await command(operation,{task:t.task,stamp:t.stamp,confirmed:true,...fields});
            if(result.task!==t.task)throw Error();
            focusId=t.task;filter='';
            await load(operation==='handoff'?'Assignment sent. Task #'+t.task+' kept its history.':'Progress check sent.');
          }finally{busy=false;refresh.disabled=false;}
        };
        for(const phone of t.phones){
          const action=button((phone.question?'Answer question':t.status==='review'?'Review work':'View progress')+
            (t.phones.length>1?' · '+phone.phone:''));
          action.addEventListener('click',e=>{if(e.isTrusted&&!busy)void detail(t,phone);});tools.append(action);
        }
        if(t.can_check){
          const check=button('Ask for update');tools.append(check);
          check.addEventListener('click',e=>{
            if(!e.isTrusted||busy)return;
            const note=el('textarea');note.setAttribute('aria-label','Progress check');note.rows=2;note.maxLength=1000;
            note.value=t.status==='blocked'?'What would help you continue?':t.status==='overdue'?'What remains and when can you finish?':'How is the task going?';
            const send=button('Send check-in'),cancel=button('Cancel');
            slot.replaceChildren(note,send,cancel);note.focus();cancel.addEventListener('click',()=>slot.replaceChildren());
            send.addEventListener('click',async ev=>{
              if(!ev.isTrusted||busy||!note.value.trim()||!window.confirm('Send to '+t.phones[0].phone+'?\n\n'+note.value.trim()))return;
              try{await apply('check_progress',{note:note.value.trim()});}catch(error){fail(error);}
            });
          });
        }
        if(t.status!=='review'&&people.length)routeForm(row,people,t,fields=>apply('handoff',fields));
        else if(!people.length)row.append(el('small','Connect a phone and enable requests to reassign.'));
        list.append(row);
        if(t.task===focusId){row.tabIndex=-1;row.focus({preventScroll:true});row.scrollIntoView({block:'nearest'});focusId=0;}
      }
      if(more){
        const older=button('Load older tasks');
        older.addEventListener('click',()=>{if(!busy)void load('',more);});list.append(older);
      }
    }
    async function load(message='',before=null){
      const id=++revision;back.hidden=true;refresh.hidden=false;
      body.replaceChildren(el('p','Checking assignments…'));
      try{
        const result=await command('workboard',before?{before}:{});
        if(id!==revision)return;
        snapshot=before?snapshot.concat(result.tasks):result.tasks;
        render(result.people,result.before,message);
      }catch(error){if(id===revision)fail(error);}
    }
    back.addEventListener('click',()=>load());refresh.addEventListener('click',()=>load());
    dialog.showModal();void load();
  }
  boardButton.addEventListener('click',e=>{if(e.isTrusted)openBoard();});
  async function conversation(host,binding,current,group,returnToBoard=null){
    const box=el('section');
    box.className='phone-request-thread';
    box.setAttribute('aria-label','Request conversation');
    host.replaceChildren(box);
    const active=()=>box.isConnected&&current()&&!document.hidden;
    const call=async(operation,extra={})=>{
      if(!active())throw Error();
      const result=await request('phone_response',{...binding,operation,...extra});
      if(!active()||result.device_id!==binding.device_id||result.exchange_id!==binding.exchange_id)throw Error();
      return result;
    };
    let busy=false;
    async function render(feedback=''){
      previews.delete(box);
      const data=await call('thread');
      const latest=data.items.find(row=>row.exchange_id===data.latest);
      if(!latest)throw Error();
      const status=el('p',feedback),timeline=el('ol'),tools=el('div'),gallery=el('div');
      status.setAttribute('role','status');
      tools.className='request-choices';
      gallery.className='request-comparison';
      const add=(node,label,run)=>{
        const b=button(label);node.append(b);
        b.addEventListener('click',async e=>{
          if(!e.isTrusted||busy||!active())return;
          busy=true;b.disabled=true;
          try{await run();}
          catch(error){
            if(!active())return;
            if([403,404].includes(error.status)){box.textContent='Access to this request has changed.';return;}
            status.textContent=error.status===429?'Request limit reached. Try again later.':
              error.status===409?'This conversation changed. Refresh before continuing.':
              'Could not verify the result. Refresh the conversation before retrying.';
          }finally{busy=false;b.disabled=false;}
        });
        return b;
      };
      const head=el('div');head.className='request-choices';
      head.append(el('strong',data.phone+' · Request #'+data.root.slice(0,8)+(data.resolved?' · Resolved':'')));
      add(head,'Refresh',()=>render());
      if(!returnToBoard)add(head,'Close',()=>box.remove());
      box.replaceChildren(head,timeline,gallery,status,tools);
      const photos=[];
      const show=async(row,target)=>{
        const file=await call('thread_file',{target:row.exchange_id});
        if(file.target!==row.exchange_id||file.photo!==(row.kind==='photo_request'))throw Error();
        await displayFile(file,target,row.exchange_id,active);
      };
      const names={question:'Question',availability:'Availability',task:'Task',photo_request:'Photo',file_request:'File'};
      for(const row of data.items){
        const li=el('li'),view=el('div');
        const w=row.work;
        const label=w?.stage==='review'?'Awaiting approval':w?.stage==='changes'?'Changes requested':row.review===2?'Resolved':row.review===1?'Receipt confirmed':row.state;
        li.append(el('small',names[row.kind]+' · '+label+' · '+new Date(row.created_epoch*1000).toLocaleString()));
        if(row.message)li.append(el('p',row.message));
        if(row.response)li.append(el('p','Phone · '+row.response));
        if(w?.task){
          li.append(el('strong','Task #'+w.task+' · '+({offered:'Open offer',withdrawn:'Withdrawn',assigned:'Assigned',started:'Started',in_progress:'In progress',blocked:'Blocked',review:'Awaiting approval',approved:'Approved',changes:'Changes requested'}[w.stage]||w.stage)));
          li.append(el('p','Due '+new Date(w.due*1000).toLocaleString()+(w.next&&w.next<w.due?' · Check-in '+new Date(w.next*1000).toLocaleString():'')));
        }
        for(const event of w?.events||[]){
          const action={declined:'Declined',check:'You asked for progress',claimed:'Task claimed',ask:'Phone asked',answer:'You answered',started:'Started',in_progress:'In progress',blocked:'Blocked',approved:'Approved',changes:'Changes requested',
            snooze:'Reminder snoozed',reminder:'Check-in due',overdue:'Overdue',reschedule:'Schedule changed'}[event.type];
          if(action)li.append(el('p',action+' · '+new Date(event.at*1000).toLocaleString()+(event.note?' — '+event.note:'')));
        }
        const photo=row.kind==='photo_request';
        if(row.attachment){
          if(photo)photos.push(row);
          add(li,photo?'Open photo':'Download attachment',()=>show(row,view));
        }else if(row.state==='completed'&&(photo||row.kind==='file_request'))li.append(el('small','Attachment unavailable'));
        li.append(view);timeline.append(li);
      }
      if(photos.length>=2){
        const choose=index=>{
          const select=el('select');
          select.setAttribute('aria-label',index?'Right photo':'Left photo');
          photos.forEach((row,i)=>select.add(new Option('Photo '+(i+1)+' · '+(row.response||row.message).slice(0,42),String(i))));
          select.selectedIndex=photos.length-2+index;
          select.addEventListener('change',()=>gallery.replaceChildren());
          tools.append(select);return select;
        };
        const left=choose(0),right=choose(1);
        add(tools,'Compare photos',async()=>{
          if(left.value===right.value){status.textContent='Choose two different photos.';return;}
          const pair=[photos[left.value],photos[right.value]];
          gallery.replaceChildren();
          const figures=pair.map(row=>{
            const figure=el('figure'),image=el('div');
            figure.append(image,el('figcaption',row.response||row.message));
            return {figure,image};
          });
          try{
            await Promise.all(pair.map((row,i)=>show(row,figures[i].image)));
            if(active()&&photos[left.value]===pair[0]&&photos[right.value]===pair[1]){
              gallery.replaceChildren(...figures.map(x=>x.figure));
              gallery.scrollIntoView({block:'nearest'});
            }
          }catch(e){gallery.replaceChildren();throw e;}
        });
      }
      const change=async(operation,question,extra,success)=>{
        if(!window.confirm(question)||!active())return;
        status.textContent='Saving…';
        await call(operation,{stamp:data.stamp,confirmed:true,...extra});
        if(operation!=='receive')group.querySelector('a[href*="response=again"]')?.remove();
        await render(success);
      };
      const task=data.items.find(row=>row.exchange_id===data.active_task);
      const zone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
      const local=t=>{
        const d=new Date(t*1000);
        return new Date(+d-d.getTimezoneOffset()*60000).toISOString().slice(0,16);
      };
      const work=(row,op,question,extra,success)=>change('work',question,{
        work_action:op,work_revision:row.work.revision,target:row.exchange_id,...extra
      },success);
      const field=(parent,name,control)=>{
        const label=el('label',name);control.setAttribute('aria-label',name);label.append(control);parent.append(label);
        return control;
      };
      if(task?.work.stage==='approved'){
        const rating=el('details'),form=el('div'),values={};
        form.className='request-schedule';
        rating.append(el('summary',task.rating?'Review saved preferences':'Review this assignment'),form);
        form.append(el('small','Two matching reviews on this phone suggest settings for future assignments. Suggestions never send a request.'));
        for(const [key,name,choices] of [
          ['timing','Check-in timing',{early:'Early in the task',late:'Near the deadline'}],
          ['detail','Progress reports',{brief:'Short updates',detailed:'Details and next steps'}],
          ['intervene','When to intervene',{check:'Scheduled check-in',blocked:'Only if blocked or overdue'}]
        ]){
          const select=field(form,name,el('select'));values[key]=select;
          select.add(new Option('Choose…',''));
          for(const [id,text] of Object.entries(choices))select.add(new Option(text,id));
          select.value=task.rating?.[key]||'';
        }
        const recommend=field(form,'Recommend this phone for future tasks',el('select'));
        for(const [key,label] of [['','No preference'],['yes','Yes, suggest this phone'],['no','Suggest a different phone']])recommend.add(new Option(label,key));
        recommend.value=task.rating?.recommend||'';
        add(form,'Save review',()=>{
          const choices=Object.fromEntries(Object.entries(values).map(([k,v])=>[k,v.value]));
          if(Object.values(choices).some(v=>!v)){status.textContent='Choose all three preferences.';return;}
          return change('rate','Save your review for this phone?',{...choices,recommend:recommend.value},'Review saved.');
        });
        if(task.rating)add(form,'Forget review',()=>change('rate','Remove this review?',{forget:true},'Review removed.'));
        box.append(rating);
      }
      if(data.resolved)return;
      for(const row of data.items.filter(r=>r.work?.question&&['pending','accepted'].includes(r.state))){
        const panel=el('div'),answer=field(panel,'Answer for '+data.phone,el('textarea'));
        panel.className='request-schedule';answer.maxLength=1000;
        add(panel,'Send answer',()=>{
          const note=answer.value.trim();
          if(!note||new TextEncoder().encode(note).length>1000){status.textContent='Write an answer up to 1,000 bytes.';return;}
          return work(row,'answer','Send this answer to '+data.phone+'?\n\n'+note,{note},'Answer sent. The request remains open.');
        });
        box.append(panel);
      }
      const schedule=(op,row)=>{
        const creating=op==='assign',changing=op==='changes',editing=op==='reschedule';
        const panel=el('details'),form=el('div');
        const label=creating?'Assign linked task':changing?'Request changes':'Change schedule';
        panel.append(el('summary',label),form);form.className='request-schedule';
        const suggested=data.learning||{};
        let title,note;
        if(creating){
          form.append(el('small','Create a private Tasks & Lists entry. Only the instructions and schedule go to '+data.phone+'.'));
          title=field(form,'Task title',el('input'));title.maxLength=180;
          title.value=data.prompts.personal_task.slice(0,180);
        }
        if(!editing){
          note=field(form,changing?'Changes needed':'Instructions for '+data.phone,el('textarea'));
          note.rows=3;note.maxLength=1000;
          if(creating)note.value=data.prompts.task;
        }
        const now=Math.ceil(Date.now()/60000)*60;
        const due=field(form,'Deadline',el('input')),next=field(form,'Check-in (optional)',el('input'));
        due.type=next.type='datetime-local';due.min=next.min=local(now);
        due.max=local((editing?row.created_epoch:now-60)+28*86400);
        due.value=local(editing?row.work.due:now+86400);
        if(editing&&row.work.next&&row.work.next<row.work.due)next.value=local(row.work.next);
        next.max=due.value;
        due.addEventListener('change',()=>{next.max=due.value;});
        form.append(el('small',zone+' · Up to 28 days from assignment. Overdue alerts stop when work is submitted.'));
        if(creating&&Object.keys(suggested).length){
          const cues=[suggested.timing==='early'?'Early check-in':suggested.timing==='late'?'Late check-in':'',
            suggested.detail==='brief'?'Short reports':suggested.detail==='detailed'?'Detailed reports':'',
            suggested.intervene==='blocked'?'Intervene only if blocked or overdue':suggested.intervene==='check'?'Scheduled progress check':''].filter(Boolean);
          form.append(el('small','From reviewed assignments · '+cues.join(' · ')));
          add(form,'Apply suggestions',()=>{
            const end=Date.parse(due.value)/1000;
            if(!Number.isFinite(end)||end<=now){status.textContent='Choose a future deadline.';return;}
            if(suggested.intervene==='blocked')next.value='';
            else if(suggested.timing||suggested.intervene)next.value=local(now+(end-now)*(suggested.timing==='late'?0.8:0.25));
            const cue=suggested.detail==='brief'?'Keep progress updates short.':suggested.detail==='detailed'?'Include completed steps and what remains in progress reports.':'';
            const alert=suggested.intervene==='blocked'?'Please let me know if you get blocked.':'';
            for(const sentence of [cue,alert])if(sentence&&!note.value.includes(sentence))note.value+=' '+sentence;
            status.textContent='Review the suggested instructions and schedule before sending.';
          });
        }
        add(form,creating?'Create and assign':changing?'Send changes':'Save schedule',()=>{
          const end=Math.floor(Date.parse(due.value)/1000),check=next.value?Math.floor(Date.parse(next.value)/1000):0;
          if(!due.value||!due.checkValidity()||!(end>Date.now()/1000)||next.value&&(!(check>Date.now()/1000)||check>=end)){
            status.textContent='Choose a future deadline within 28 days and a check-in before it.';return;
          }
          const fields={due:end,next:check,timezone:zone};
          if(creating){
            if(!title.value.trim()){status.textContent='Add a private task title.';return;}
            fields.title=title.value.trim();
          }
          if(!editing){
            fields.message=note.value.trim();
            if(!fields.message||new TextEncoder().encode(fields.message).length>1000){status.textContent='Enter instructions up to 1,000 bytes.';return;}
          }
          const prompt=label+' for '+data.phone+'?\nDue '+new Date(end*1000).toLocaleString()+
            (check?'\nCheck-in '+new Date(check*1000).toLocaleString():'')+(fields.message?'\n\n'+fields.message:'');
          if(editing)return work(row,op,prompt,fields,'Schedule updated.');
          return change(op,prompt,fields,creating?'Task created and assigned.':'Changes requested. The same task remains open.');
        });
        box.append(panel);
      };
      if(data.main_feed&&data.linked_task&&!returnToBoard)add(tools,'Phone tasks',()=>openBoard(data.linked_task));
      if(task){
        const w=task.work;
        if(w.advice)box.append(el('p',w.advice));
        if(w.stage==='review'){
          add(tools,'Approve completion',()=>work(task,'approve','Approve this work, complete task #'+w.task+' and stop its reminders?',{},'Work approved. Task completed.'));
          schedule('changes',task);
        }else if(w.stage!=='offered')schedule('reschedule',task);
        return;
      }
      if(data.linked_task){
        box.append(el('p',data.coordination?.advice||'This task is no longer open.'));
        if(data.recover&&!data.work_marker&&data.people?.length)routeForm(box,data.people,data.coordination,async fields=>{
          await call('handoff',{confirmed:true,task:data.linked_task,stamp:data.coordination.stamp,...fields});
          await render('Reassigned. The same task remains open.');
        });
        return;
      }
      if(data.work_marker)return;
      if(!data.waiting&&data.main_feed){
        schedule('assign');
        if(data.people?.length>1)routeForm(box,data.people,null,async fields=>{
          await call('offer',{stamp:data.stamp,confirmed:true,...fields});
          group.querySelector('a[href*="response=again"]')?.remove();
          await render('Task sent. Track it in Phone tasks.');
        });
      }
      if(!latest.review)add(tools,'Confirm receipt',()=>change('receive','Confirm receipt of the latest response to this phone?',{},'Receipt confirmed.'));
      if(!data.waiting)add(tools,'Mark resolved',()=>change('resolve','Mark this request resolved and tell the phone holder?',{},'Request resolved.'));
      const prompts=data.prompts;
      const draft=message=>{
        const input=document.getElementById('chatInput');
        if(!input||input.value.trim()){status.textContent='Finish your current Chat draft first.';return;}
        input.value=message;input.dispatchEvent(new Event('input',{bubbles:true}));input.focus();
        status.textContent='Draft placed in Chat for review. Nothing has been sent.';
      };
      add(tools,'Draft my task',()=>draft('Create a task to '+prompts.personal_task));
      add(tools,'Draft reminder',()=>draft('Remind me tomorrow at 9 AM to follow up on phone request #'+data.root.slice(0,8)+' — '+latest.message));
      if(data.waiting){box.append(el('p','Waiting for the phone to respond.'));return;}
      const form=el('div'),type=el('select'),message=el('textarea');
      type.setAttribute('aria-label','Follow-up type');
      message.setAttribute('aria-label','Follow-up instructions');
      message.rows=3;message.maxLength=1000;
      const options={question:'Ask for clarification',photo_request:photos.length?'Request a retake':'Request a photo',file_request:'Request a file',task:'Request a task'};
      for(const [key,name] of Object.entries(options))type.add(new Option(name,key));
      let suggested='';
      const suggest=()=>{
        if(!message.value.trim()||message.value===suggested)message.value=prompts[type.value];
        suggested=prompts[type.value];
      };
      type.addEventListener('change',suggest);suggest();
      form.append(el('strong','Follow up on the latest response'),type,message);
      add(form,'Use suggestion',()=>{message.value=prompts[type.value];message.focus();});
      add(form,'Send follow-up',()=>{
        const text=message.value.trim();
        if(!text||new TextEncoder().encode(text).length>1000){status.textContent='Enter instructions up to 1,000 bytes.';return;}
        return change('follow',options[type.value]+' for '+data.phone+'?\n\n'+text,{kind:type.value,message:text},'Follow-up sent.');
      });
      box.append(form);
      previews.set(box,(kind,text)=>{
        if(!active()||busy||text.length>1000)return false;
        if(message.value!==suggested&&message.value.trim()&&!window.confirm('Replace your edited follow-up draft?'))return 'kept';
        type.value=kind;message.value=text;
        status.textContent='Review this follow-up for '+data.phone+' before sending.';
        message.focus();message.scrollIntoView({block:'center'});
        return 'prepared';
      });
    }
    await render();
  }
  async function displayFile(value,host,exchange,current){
    const f=value.file,extensions={'image/jpeg':'jpg','image/png':'png','application/pdf':'pdf','text/plain':'txt'};
    if(!f||!Object.hasOwn(extensions,f.mime)||f.filename!=='vp3-'+exchange.slice(0,12)+'.'+extensions[f.mime]
      ||typeof f.base64!=='string'||f.base64.length>2796204||!Number.isSafeInteger(f.bytes)||f.bytes<1||f.bytes>2097152)
      throw Error('Invalid file');
    const bytes=Uint8Array.from(atob(f.base64),ch=>ch.charCodeAt(0));
    const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),v=>v.toString(16).padStart(2,'0')).join('');
    if(bytes.length!==f.bytes||digest!==f.sha256)throw Error('File mismatch');
    if(!current()||document.hidden)return;
    const photo=value.photo===true&&['image/jpeg','image/png'].includes(f.mime);
    const url=URL.createObjectURL(new Blob([bytes],{type:photo?f.mime:'application/octet-stream'}));
    try{
      if(!photo){
        const download=el('a');download.href=url;download.download=f.filename;
        document.body.append(download);download.click();download.remove();
        host.textContent='Download requested. Open only files you trust.';
        return;
      }
      const image=el('img');image.src=url;image.alt='Submitted photo for request #'+exchange.slice(0,8);
      await image.decode();
      if(!current()||document.hidden)return;
      const close=button('Close photo');
      host.replaceChildren(image,close);
      const hide=()=>{image.removeAttribute('src');image.remove();close.remove();document.removeEventListener('visibilitychange',hide);};
      close.addEventListener('click',hide,{once:true});
      document.addEventListener('visibilitychange',hide,{once:true});
    }finally{setTimeout(()=>URL.revokeObjectURL(url),1000);}
  }
  // Resume read-only checks when the original private turn is restored.
  // No test send or request action may be initiated by a page load.
  if(thread){
    let timer;
    const scan=()=>{
      clearTimeout(timer);
      timer=setTimeout(()=>{
        for(const link of thread.querySelectorAll('.chat-agent-actions > a.chat-agent-action[href*="assist="]')){
          if(!link.parentNode.nextElementSibling?.classList.contains('phone-check-result'))void runInline(link,true);
        }
      },120);
    };
    const reconnect=()=>{
      if(!document.hidden)for(const link of thread.querySelectorAll('.chat-agent-actions > a.chat-agent-action[href*="assist="]'))void runInline(link,true);
    };
    new MutationObserver(scan).observe(thread,{childList:true,subtree:true});
    for(const name of ['pageshow','online'])window.addEventListener(name,reconnect);
    document.addEventListener('visibilitychange',reconnect);
    scan();
  }
  function displayDevice() {
    const version = ++revision;
    const device = devices.find(row => row.id === phones.value);
    settings.replaceChildren();
    healthPanel?.bind(device, !!device);
    if (!device) return;
    const access = device.agent_access, trip = device.owner_location?.trip?.current;
    async function save(action, fields) {
      phones.disabled = refresh.disabled = true;
      settings.querySelectorAll('input').forEach(input => input.disabled = true);
      feedback.textContent = 'Saving…';
      let message;
      try { await request(action,{device_id:device.id,...fields}); message = 'Settings saved for '+device.name+'.'; }
      catch(error) { message = error.message; }
      if (active() && version === revision) await loadPhones(message);
    }
    function preference(label, checked, disabled, change) {
      const field = el('label'), input = el('input');
      input.type = 'checkbox';input.checked = !!checked;input.disabled = disabled;
      field.append(input,document.createTextNode(label));settings.append(field);
      input.addEventListener('change',()=>void change(input.checked));
    }
    if (!access?.notification_eligible) settings.append(el('p','Approve Agent access for this phone to receive private Agent updates.'));
    const alerts = trip?.route_sharing?.eta_alerts;
    if (alerts?.enabled || alerts?.can_enable) preference('Notify this phone about ETA changes on this trip', alerts.enabled, false,
      enabled => save('owner_trip_eta_alerts_set',{trip_ref:trip.trip_ref,route_revision:trip.route_sharing.revision,enabled}));
    settings.append(el('p','Use Account → Notifications on the paired phone to turn push alerts on or off.'));
    const holderLink = el('a','Open notification settings on this device');
    holderLink.href = 'phone-location.php?notification_settings=1';
    holderLink.target = '_blank';
    holderLink.rel = 'noopener';
    settings.append(holderLink);
  }
  async function loadPhones(message = '') {
    const version = ++revision, previous = phones.value;
    phones.disabled = refresh.disabled = true;
    settings.replaceChildren();
    healthPanel?.bind(null,false);
    feedback.textContent = 'Loading phones…';
    try {
      const [result] = await Promise.all([request('state'),import(assets.history),import(assets.health)]);
      if (version !== revision || !active()) return;
      healthPanel ||= window.VP3PhonePushOwnerV1({host:health,request});
      devices = result.devices.filter(d => d.status === 'approved');
      phones.replaceChildren(...devices.map(d => new Option(d.name,d.id)));
      if (devices.some(d => d.id === previous)) phones.value = previous;
      phones.disabled = !devices.length;
      refresh.disabled = false;
      feedback.textContent = message || (devices.length ? '' : 'No approved phones yet. Choose + New phone to connect one.');
      displayDevice();
    } catch(error) {
      if (version !== revision || !active()) return;
      devices = [];
      phones.replaceChildren();
      refresh.disabled = false;
      feedback.textContent = error.message || 'Phone settings could not be loaded. Reload phones to retry.';
    }
  }
  phones.addEventListener('change',()=>{feedback.textContent='';displayDevice();});
  refresh.addEventListener('click',()=>void loadPhones());

  // Use the same list editor and revision checks as Tasks & Lists.
  let listWorkspace;
  listOptions.addEventListener('toggle',() => {
    listWorkspace?.dispose();
    listWorkspace = null;
    if (!listOptions.open || !active()) return;
    const tool = window.VP3TaskWorkspaceV1;
    if (!tool) { listBody.textContent = 'Open Tasks & Lists to change shared-list alerts and quiet hours.'; return; }
    listWorkspace = tool.mount({host:listBody,scope:{owner:String(cfg.userId),agent:Number(cfg.agentId || 0),
      cid:Number(window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.() || 0)},current:()=>active() && listOptions.open,
      listAlertsOnly:true});
  });
  function clear() {
    revision++;
    healthPanel?.bind(null,false);
    listWorkspace?.dispose();listWorkspace=null;listOptions.open=false;
    devices=[];phones.replaceChildren();settings.replaceChildren();feedback.textContent='';
  }
  notifications.addEventListener('toggle',()=>{if (active()) void loadPhones(); else clear();});
  function close() { endPairing();notifications.open=false;clear(); }
  panel.addEventListener('vp3:chat-tools-close',close);
  window.addEventListener('stonefellow:chat-context-changing',close);
  window.addEventListener('vp3:participant-selection-changed',close);
  window.addEventListener('pagehide',close);
  document.addEventListener('visibilitychange',()=>{if(document.hidden) close();});
})();
