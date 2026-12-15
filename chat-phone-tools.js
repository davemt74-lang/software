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
    const project=url.searchParams.get('phone_project');
    if(projectsUI&&project&&url.origin===location.origin&&url.pathname===location.pathname&&['Open project','Review step','Review backup','Separate follow-up'].includes(link.textContent)
        &&/^[a-f0-9]{32}$/.test(project)&&scopeNow()?.conversation===Number(post.dataset.chatConversationId)){
      event.preventDefault();openBoard(0,{project,review:url.searchParams.get('phone_review'),step:Number(url.searchParams.get('phone_step'))});return;
    }
    if(url.origin!==location.origin||url.pathname!==new URL('phone-tracking.php',location.href).pathname
       ||!/^[a-f0-9]{32}$/.test(id||''))return;
    const reply=url.searchParams.get('response');
    const op=url.searchParams.get('follow'),exchange=url.searchParams.get('exchange_id'),version=Number(url.searchParams.get('version'));
    if(reply){
      const labels={thread:['Conversation','Answer question','View progress','Review deadline'],view:['View photo','Download file'],again:['Request another'],analyze:['Analyze photo']};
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
  const projectsUI=window.VP3PhoneProjectsV1;
  const boardButton=button('Phone tasks');
  quick.append(boardButton);
  const scopeNow=()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.();
  const stateNames={recovery:'Needs reassignment',question:'Needs an answer',review:'Ready for review',blocked:'Blocked',
    overdue:'Overdue',stalled:'No recent progress',offered:'Open offer',waiting:'Awaiting acceptance',active:'In progress'};
  const localMinute=ms=>{
    const date=new Date(ms);
    return new Date(ms-date.getTimezoneOffset()*60000).toISOString().slice(0,16);
  };
  // Both the typed and speech paths arrive here before Chat can send content.
  // A phrase may open a review. It can never invoke the send operation.
  const normalized=value=>String(value).normalize('NFKC').trim().toLocaleLowerCase().replace(/\s+/g,' ');
  function interpret(value){
    const line=value.trim().replace(/’/g,"'").replace(/[.?!]+$/,'').replace(/^please\s+/i,'');
    const project=projectsUI?.interpret(line);
    if(project)return project;
    if(/^(?:who (?:has|is doing) (?:the )?most (?:outstanding |open )?(?:work|tasks)|show (?:me )?(?:the )?(?:phone tasks|phone workload|phone assignments))$/i.test(line))
      return {workload:true};
    const status=/^(?:what is|what's) (.{1,60}?) working on$/i.exec(line);
    if(status)return {who:status[1]};
    const transfer=/^(?:give|hand off|transfer|reassign) (?:this |the )?(?:assignment|task)(?: #?(\d+))? to (.{1,60})$/i.exec(line);
    if(transfer)return {handoff:transfer[2],task:Number(transfer[1]||0)};
    let match=/^(?:ask|tell) (.{1,74}?) to (.+)$/i.exec(line);
    if(!match)match=/^have (.{1,74}?) ((?:check|take|send|call|book|pick up|inspect|review|finish|confirm|report|visit|arrange|bring|do|fix|collect|deliver|contact|clean|verify|look at|update)\b.+)$/i.exec(line);
    if(!match){
      const assign=/^(?:assign|delegate|offer) (?:the task )?(.+?) to (.{1,65}?)(?= (?:tomorrow|today|every|at|by|weekly|daily|monthly)\b|$)(.*)$/i.exec(line);
      if(assign)match=[line,assign[2],assign[1]+assign[3]];
    }
    if(!match||/^(?:him|her|them|me|my agent|the agent|yourself|us|you|someone)$/i.test(match[1]))return null;
    const draft={compose:true,names:match[1],original:value,repeat:'once'};
    let text=match[2],now=new Date();
    const weekdays=['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];
    const dayPattern=/\b(?:(every|next|on) (monday|tuesday|wednesday|thursday|friday|saturday|sunday)|today|tomorrow|every (?:day|week|month)|daily|weekly|monthly)\b/i;
    const day=dayPattern.exec(text);
    const clock=/\b(at|by) (\d{1,2})(?::([0-5]\d))?\s*(a\.?m\.?|p\.?m\.?)?(?=[\s,.!?]|$)/i.exec(text);
    let hour=9,minute=0;
    if(clock){
      hour=Number(clock[2]);minute=Number(clock[3]||0);
      const half=clock[4]?.toLowerCase()[0];
      if(hour>23||(half&&(hour<1||hour>12))||(!half&&!clock[3]&&hour<=12)){
        draft.warning='Choose the exact time before sending.';draft.requireTime=true;
      }else if(half)hour=hour%12+(half==='p'?12:0);
    }
    if(day||clock){
      const date=new Date(now),word=day?.[0].toLowerCase()||'';
      if(day?.[2]){
        const days=(weekdays.indexOf(day[2].toLowerCase())-now.getDay()+7)%7;
        date.setDate(date.getDate()+(days||(day[1].toLowerCase()==='next'?7:0)));
        if(day[1].toLowerCase()==='every')draft.repeat='weekly';
      }else if(word==='tomorrow')date.setDate(date.getDate()+1);
      else if(word.startsWith('every ')||/^(daily|weekly|monthly)$/.test(word))
        draft.repeat=word.includes('month')?'monthly':word.includes('week')?'weekly':'daily';
      date.setHours(hour,minute,0,0);
      if(date<=now&&draft.repeat!=='once'){
        if(day?.[2])date.setDate(date.getDate()+7);
        else date.setDate(date.getDate()+1);
      }
      if(date<=now||date.getHours()!==hour||draft.requireTime){
        draft.warning='Choose a future time before sending.';draft.requireTime=true;
      }else{
        if(clock?.[1].toLowerCase()==='by')draft.deadline=date.getTime();
        else draft.start=date.getTime();
        if(day)text=text.replace(day[0],'');
        if(clock)text=text.replace(clock[0],'');
      }
    }
    text=text.replace(/\s+([,.;])/g,'$1').replace(/\s+/g,' ').replace(/^[ ,]+|[ ,]+$/g,'');
    draft.message=text?text[0].toUpperCase()+text.slice(1):'';
    draft.title=Array.from(draft.message.split(/[,.;]/)[0]).slice(0,150).join('');
    if(/\b(this|that|it)\b/i.test(draft.message)&&draft.message.split(' ').length<=4){
      draft.warning='Describe the task so the phone holder knows what to do.';draft.message='';draft.title='';
    }
    return draft;
  }
  function chooseNames(people,names){
    const find=name=>people.filter(person=>normalized(person.name)===normalized(name));
    const targets=find(names).length?[names]:names.split(/, *|\s+(?:and|&)\s+/i);
    const hits=targets.map(find);
    return hits.every(matches=>matches.length===1)?new Set(hits.map(matches=>matches[0].binding.device_id)):null;
  }
  window.VP3PhoneDelegationV1=Object.freeze({
    projectTrial(scope,draft){
      const start=scopeNow(),feed=cfg.mainFeedDestination;
      if(!start||document.hidden||!feed||!projectsUI||!draft?.active?.receipt||!Array.isArray(draft.steps)
        ||Number(feed.conversation_id)!==start.conversation||Number(feed.agent_id)!==start.agent
        ||String(start.owner)!==String(scope.owner)||start.agent!==scope.agent||start.conversation!==scope.cid
        ||document.querySelector('.phone-task-board[open]'))return false;
      openBoard(0,{builder:draft});return true;
    },
    prepare(value){
      const plan=interpret(value);
      const start=scopeNow(),feed=cfg.mainFeedDestination;
      if(!plan||!start||document.hidden||!feed||Number(feed.conversation_id)!==start.conversation
        ||Number(feed.agent_id)!==start.agent||document.querySelector('.phone-task-board[open]'))return false;
      openBoard(plan.task||0,plan);
      return true;
    },
    saved(scope,item){
      const start=scopeNow();
      if(!start||Number(cfg.mainFeedDestination?.conversation_id)!==start.conversation||String(start.owner)!==String(scope.owner)||Number(scope.agent)!==start.agent||Number(scope.cid)!==start.conversation)return false;
      openBoard(item.id,{compose:true,saved:{id:item.id,title:item.title,revision:item.revision,due:item.due_at}});
      return true;
    }
  });

  function routeForm(parent,people,task,send,draft=null){
    const direct=draft?.compose===true;
    const picked=draft?.names||draft?.handoff;
    const selection=picked?chooseNames(people,picked):null;
    const details=el('details'),form=el('form'),status=el('p');
    const fresh=!task;
    const heading=direct?(draft.saved?'Assign saved task #'+draft.saved.id:'New assignment'):fresh?'Choose phones or make a shared offer':task.status==='recovery'?'Reassign task':'Hand off task';
    details.append(el('summary',heading),form);
    form.className='request-schedule dispatch-form';
    if(draft?.original)form.append(el('p',draft.original));
    if(draft?.warning)form.append(el('small',draft.warning));
    if(picked&&!selection)form.append(el('p','No unique match for “'+picked+'”. Choose the intended phone below.'));
    const list=el('fieldset');
    list.append(el('legend','Choose recipients'));
    const choices=people.map(person=>{
      const label=el('label'),box=el('input');
      box.type='checkbox';box.value=person.binding.device_id;
      box.checked=!!selection?.has(box.value);
      const same=task?.phones.some(p=>p.device_id===box.value);
      const name=person.name+(people.filter(p=>p.name===person.name).length>1?' · '+box.value.slice(0,6):'');
      box.setAttribute('aria-label',name);
      const detail=person.preference==='preferred'?'Recommended from two reviews':person.preference==='avoid'?'Two reviews suggest another phone':'';
      label.append(box,el('span',name));
      const load=person.load;
      const reasons=[same?'Current recipient':'',person.suggested?'Suggested':'',load?load.open+' open':'',
        load?.overdue?load.overdue+' overdue':'',load?.blocked?load.blocked+' blocked':'',load?.offers?load.offers+' available offers':'',detail];
      if(reasons.some(Boolean))label.append(el('small',reasons.filter(Boolean).join(' · ')));
      list.append(label);
      return {person,name,box};
    });
    const explanation=el('small','Choose one phone to assign directly or several for a shared offer. The first person to claim it gets the task.');
    form.append(list,explanation);
    const addField=(label,element)=>{
      const row=el('label',label);element.setAttribute('aria-label',label);row.append(element);form.append(row);return element;
    };
    const title=fresh?addField('Private task title',el('input')):null;
    if(title){
      title.maxLength=180;title.required=true;
      if(direct){title.value=draft.saved?.title||draft.title||'';title.readOnly=!!draft.saved;}
    }
    const text=addField('Instructions for selected phones',el('textarea'));
    text.required=true;text.rows=3;text.maxLength=1000;
    if(direct)text.value=draft.message||'';
    form.append(el('small','Only these instructions and the schedule go to the selected phones. Prior messages and files stay private.'));
    let start,repeat,times;
    const timezone=Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
    const due=addField('New deadline',el('input')),next=addField('Optional check-in',el('input'));
    const now=Date.now();
    due.type=next.type='datetime-local';due.required=true;
    let defaultDue=task?.due*1000;
    if(draft?.saved?.due)defaultDue=Date.parse(draft.saved.due.slice(0,10)+'T17:00');
    if(draft?.deadline)defaultDue=draft.deadline;
    if(direct){
      start=addField('Send at',el('input'));start.type='datetime-local';start.min=localMinute(now+60000);
      if(draft.start)start.value=localMinute(draft.start);
      if(draft.requireTime)start.required=true;
      form.insertBefore(start.parentElement,due.parentElement);
      form.insertBefore(el('small','Leave blank to send now · '+timezone),due.parentElement);
      repeat=addField('Repeat',el('select'));
      for(const value of ['once','daily','weekly','monthly']){
        const option=el('option',value==='once'?'Once':value[0].toUpperCase()+value.slice(1));
        option.value=value;repeat.append(option);
      }
      repeat.value=draft.repeat||'once';
      times=addField('Total occurrences',el('input'));times.type='number';times.min='2';times.max='52';times.value='4';
      const explain=el('small','Each repeat creates a new task after the last one closes. Open work skips that occurrence. Times follow '+timezone+'.');
      form.append(explain);
      const syncRepeat=()=>{
        times.parentElement.hidden=explain.hidden=times.disabled=repeat.value==='once';
        times.required=!times.disabled;
      };
      repeat.addEventListener('change',syncRepeat);syncRepeat();
    }
    const adjust=()=>{
      const base=start?.value?Date.parse(start.value):Date.now();
      if(!Number.isFinite(base))return;
      due.min=next.min=localMinute(base+60000);
      due.max=localMinute(base+28*86400000);
      const target=defaultDue>base&&defaultDue<=base+28*86400000?defaultDue:base+86400000;
      if(!due.value||Date.parse(due.value)<=base||Date.parse(due.value)>base+28*86400000)due.value=localMinute(target);
      next.max=due.value;
    };
    start?.addEventListener('change',()=>{due.value='';adjust();});
    adjust();due.addEventListener('change',()=>{next.max=due.value;});
    const submit=button('Review and send');submit.type='submit';status.setAttribute('role','status');
    form.append(el('small','Deadline within 28 days of sending · '+timezone),submit,status);
    const planId=crypto.randomUUID().replaceAll('-','');
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      if(!event.isTrusted||submit.disabled||!details.isConnected)return;
      const selected=choices.filter(item=>item.box.checked);
      if(!selected.length||selected.length>8){status.textContent='Choose between 1 and 8 phones.';return;}
      const fields={recipients:selected.map(item=>item.person.binding),timezone,message:text.value.trim(),
        due:Date.parse(due.value)/1000,next:next.value?Date.parse(next.value)/1000:0};
      if(title&&!draft?.saved)fields.title=title.value.trim();
      if(!fields.message||new TextEncoder().encode(fields.message).length>1000||title&&!title.value.trim()){
        status.textContent='Complete the fields. Instructions can use up to 1,000 bytes.';return;
      }
      if(direct){
        fields.plan_id=planId;
        fields.start=start.value?Date.parse(start.value)/1000:0;
        fields.repeat=repeat.value;fields.count=times.disabled?1:Number(times.value);
        if(draft.saved){fields.source=draft.saved.id;fields.source_revision=draft.saved.revision;}
        if(fields.start&&(fields.start*1000<=Date.now()||localMinute(fields.start*1000)!==start.value)){
          status.textContent='Choose a valid future send time.';return;
        }
      }
      const when=fields.start||Date.now()/1000;
      if(fields.due<=when||fields.next&&(fields.next<=when||fields.next>=fields.due)||localMinute(fields.due*1000)!==due.value){
        status.textContent='Set the deadline after sending and place any check-in between them.';return;
      }
      const prompt=(selected.length>1?'Offer this task to ':'Assign this task to ')+selected.map(item=>item.name).join(', ')+'?'+
        (task?.phones.length?'\nCurrent assignments and unfinished uploads will close.':'')+
        (fields.source?'\nUse saved task #'+fields.source+' and update its deadline.':'')+
        (direct?'\nSend '+(fields.start?new Date(fields.start*1000).toLocaleString():'now')+' · '+timezone:'')+
        (fields.count>1?'\nRepeat '+fields.repeat+' · '+fields.count+' occurrences in total. Skip if still open.':'')+
        '\nDue '+new Date(fields.due*1000).toLocaleString()+(fields.next?'\nCheck-in '+new Date(fields.next*1000).toLocaleString():'')+'\n\n'+fields.message;
      if(!window.confirm(prompt))return;
      submit.disabled=true;status.textContent='Saving…';
      try{await send(fields);}
      catch(error){status.textContent=error.status===429?'Request limit reached. Try again later.':
        error.status===409?'This assignment changed or already exists. Check Phone tasks before trying again.':
        'Could not verify this assignment. Refresh and check the current recipients before retrying.';}
      finally{submit.disabled=false;}
    });
    parent.append(details);
    if(direct||draft?.handoff)details.open=true;
  }
  function openBoard(focusId=0,intent=null){
    const start=scopeNow(),token=cfg.workingAttentionBinding,csrf=cfg.csrf;
    if(!start||document.hidden)return;
    if(!panel.hidden)panel.querySelector('.chat-tools-header button')?.click();
    const dialog=el('dialog'),head=el('header'),title=el('h2','Phone tasks'),body=el('div');
    const close=button('Close'),refresh=button('Refresh'),back=button('All tasks');
    dialog.className='phone-task-board';dialog.setAttribute('aria-label','Phone tasks');
    head.append(title,back,refresh,close);dialog.append(head,body);document.body.append(dialog);
    let revision=0,busy=false,filter='',snapshot=[],plans=[],lastData='',auto=false,projects=[],projectFocus=intent?.project;
    const expandedProjects=new Set();
    let pinnedProject=projectFocus,routines=[],stepFocus=intent?.step,showLibrary=intent?.library;
    const visit=id=>{pinnedProject=projectFocus=id;intent=null;showLibrary=false;void load();};
    const query=before=>({
      ...(before?{before}:{}),
      ...(pinnedProject?{project_focus:pinnedProject}:{})
    });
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
      clearInterval(guard);clearInterval(poll);document.removeEventListener('visibilitychange',clean);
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
    function compose(people,draft){
      const box=el('section');box.className='phone-request-thread dispatch-compose';
      back.hidden=false;refresh.hidden=true;
      body.replaceChildren(box);
      if(!people.length){box.append(el('p','Connect a phone and enable requests on both sides before assigning work.'));return;}
      routeForm(box,people,null,async fields=>{
        if(busy||!box.isConnected)throw Error();
        busy=true;
        try{
          const result=await command('delegate',{...fields,confirmed:true});
          focusId=result.task;filter='';intent=null;
          const what=result.task?'Assigned task #'+result.task+'.':'Assignment scheduled.';
          await load(result.replayed?'This request was already saved. Check the current status.':what+
            (result.task&&result.state==='scheduled'?' Repeats scheduled.':''));
        }finally{busy=false;}
      },draft);
    }
    const projectCommand=async(op,fields)=>{
      if(busy||!active())throw Error();
      busy=true;refresh.disabled=true;
      try{
        const result=await command(op,{...fields,confirmed:true});
        pinnedProject=projectFocus=result.project_id;intent=null;filter='';
        showLibrary=!!result.routine_id;
        const saved={project_separate:'Follow-up created. The original task and approval holds are intact.',
          project_backup:'Backup assigned. The original task number is unchanged.',project_retry:'Replacement scheduled.',
          project_retry_cancel:'Replacement cancelled.',project_start:'Project started.',project_stop:'Future steps stopped.',project_skip:'Step skipped.',project_release:'Step sent.',
          project_pause:'Project paused.',project_resume:'Project resumed.',project_edit:'Step updated.',project_schedule:'Schedule saved.',
          project_template:'Template saved.',project_suspend:'Schedule paused.',project_continue:'Schedule resumed.',project_remove:'Removed.'};
        await load(result.replayed?'This project was already saved.':saved[op]);
      }finally{busy=false;refresh.disabled=false;}
    };
    const lessonCommand=(decision,fields={})=>command('project_learn',{...fields,decision,confirmed:true});
    function showLearning(people){
      if(busy||!active())return;
      const box=el('section');
      ++revision;back.hidden=false;refresh.hidden=true;
      body.replaceChildren(box);dialog.scrollTop=0;
      projectsUI.learn(box,lessonCommand,draft=>buildProject(people,draft),prompt=>{
        if(!box.isConnected||!active()||window.STONEFELLOW_CHAT_CONTINUITY_V87?.stageSpecialistPrompt?.(prompt,start.conversation)!==true)return false;
        dialog.close();return true;
      });
    }
    function buildProject(people,draft){
      const box=el('section');
      back.hidden=false;refresh.hidden=true;
      body.replaceChildren(box);dialog.scrollTop=0;
      projectsUI.compose(box,people,draft,projectCommand,lessonCommand);
    }
    function schedules(people,plans){
      const section=el('details');
      section.className='dispatch-plans';
      const attention=plans.filter(plan=>plan.state==='attention').length;
      section.open=attention>0;
      section.append(el('summary','Schedules · '+plans.length+(attention?' · '+attention+' need review':'')));
      for(const plan of plans){
        const row=el('article');row.className='dispatch-card';
        const stopped=plan.state==='attention';
        row.append(el('strong',plan.title));
        if(stopped)row.append(el('p','Sending stopped. Check the deadline, task, permissions and request limits before creating a replacement.'));
        else{
          const names=plan.recipients.map(id=>people.find(p=>p.binding.device_id===id)?.name||'Unavailable phone');
          const when=new Date(plan.at*1000).toLocaleString(undefined,{timeZone:plan.timezone,dateStyle:'medium',timeStyle:'short'});
          row.append(el('span',names.join(', ')),el('small',when+' · '+plan.timezone),
            el('small',plan.repeat==='once'?'One time':plan.repeat+' · '+plan.remaining+' remaining'));
        }
        const stop=button(stopped?'Dismiss':'Stop schedule');
        stop.addEventListener('click',async event=>{
          if(!event.isTrusted||busy||!active()||!row.isConnected)return;
          if(!stopped&&!window.confirm('Stop future sends for “'+plan.title+'”? Current assignments will stay open.'))return;
          busy=true;stop.disabled=true;
          try{
            await command('stop_plan',{confirmed:true,plan_id:plan.id,plan_version:plan.version});
            await load(stopped?'Notice dismissed.':'Schedule stopped. Current assignments are unchanged.');
          }catch(error){fail(error);}finally{busy=false;}
        });
        row.append(stop);section.append(row);
      }
      return section;
    }
    function workload(people){
      const details=el('details');details.className='dispatch-load';
      details.append(el('summary','Workload by phone'));
      details.open=!!intent?.workload;
      for(const person of [...people].sort((a,b)=>b.load.open-a.load.open)){
        const row=el('div'),load=person.load;
        row.append(el('strong',person.name),el('span',load.open+' open · '+load.blocked+' blocked · '+load.overdue+' overdue'));
        details.append(row);
      }
      if(!people.length)details.append(el('p','No phones currently have two-way request permission.'));
      return details;
    }
    function render(people,more,message){
      const tabs=el('div'),list=el('div'),status=el('p',message);
      tabs.className='dispatch-filters';list.className='dispatch-list';status.setAttribute('role','status');
      const rank=Object.keys(stateNames);
      snapshot.sort((a,b)=>rank.indexOf(a.status)-rank.indexOf(b.status)||a.due-b.due);
      let shown=snapshot;
      if(intent?.who){
        const matches=people.filter(p=>normalized(p.name)===normalized(intent.who));
        if(matches.length===1){
          shown=snapshot.filter(t=>t.phones.some(p=>p.device_id===matches[0].binding.device_id));
          status.textContent=matches[0].name+' · '+matches[0].load.open+' open assignments';
        }else status.textContent='No unique phone named “'+intent.who+'”. Showing all assignments.';
      }
      if(!shown.some(t=>t.status===filter))filter='';
      for(const type of ['',...rank]){
        const count=shown.filter(t=>!type||t.status===type).length;
        if(!count&&type)continue;
        const pill=button((stateNames[type]||'All')+' · '+count);pill.setAttribute('aria-pressed',String(type===filter));
        pill.addEventListener('click',()=>{if(!busy){filter=type;render(people,more,message);}});tabs.append(pill);
      }
      const bar=el('div'),create=button('New assignment');
      bar.className='dispatch-start';
      create.addEventListener('click',event=>{if(event.isTrusted&&!busy)compose(people,{compose:true});});
      bar.append(create);
      if(projectsUI){
        const project=button('New project');
        project.addEventListener('click',e=>{if(e.isTrusted&&!busy)buildProject(people,{});});
        const learn=button('Project learning');
        learn.addEventListener('click',e=>{if(e.isTrusted)showLearning(people);});
        bar.append(project,learn);
      }
      bar.append(el('small','Live while open'));
      if(intent?.who||intent?.handoff){
        const clear=button('Show all tasks');
        clear.addEventListener('click',()=>{intent=null;filter='';render(people,more,'');});
        bar.append(clear);
      }
      if(intent?.handoff)status.textContent='Choose the task to hand off to '+intent.handoff+'. Enter fresh instructions before confirming.';
      body.replaceChildren(status,bar);
      if(projectsUI){
        body.append(projectsUI.render({projects,routines,people,focus:projectFocus,stepFocus,review:intent?.review,showLibrary,visit,
          open:expandedProjects,detail,submit:projectCommand,read:command,build:draft=>buildProject(people,draft)}));
        if(projectFocus){
          const target=[...body.querySelectorAll('[data-project]')].find(e=>e.dataset.project===projectFocus);
          const step=target?.querySelector('.project-target');
          (step||target)?.scrollIntoView({block:'start'});projectFocus=null;stepFocus=null;
        }
      }
      if(plans.length)body.append(schedules(people,plans));
      body.append(workload(people),tabs,list);
      if(!shown.length)list.append(el('p',more?'No active tasks in this group.':intent?.who?'No current tasks for this phone.':
        'No open phone tasks. Start a new assignment or assign a task from Tasks & Lists.'));
      for(const t of shown){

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
            focusId=t.task;filter='';intent=null;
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
        if(t.status!=='review'&&people.length)routeForm(row,people,t,fields=>apply('handoff',fields),
          intent?.handoff&&(intent.task?intent.task===t.task:shown.length===1)?intent:null);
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
      const id=++revision;lastData='';back.hidden=true;refresh.hidden=false;
      body.replaceChildren(el('p','Checking assignments…'));
      try{
        const result=await command('workboard',query(before));
        if(id!==revision)return;
        projects=result.projects||[];routines=result.routines||[];
        if(intent?.builder&&projectsUI){
          const draft=intent.builder;intent=null;buildProject(result.people,draft);return;
        }
        plans=result.plans||[];lastData=before?'':JSON.stringify(result);
        snapshot=before?snapshot.concat(result.tasks):result.tasks;
        if(intent?.compose){
          const draft=intent;intent=null;
          const exists=focusId&&snapshot.some(t=>t.task===focusId);
          const queued=draft.saved&&plans.some(plan=>plan.source===draft.saved.id&&plan.state==='scheduled');
          if(!exists&&!queued){compose(result.people,draft);return;}
          message=exists?'This task already has an assignment.':'This task is already scheduled.';
        }
        render(result.people,result.before,message);
      }catch(error){if(id===revision)fail(error);}
    }
    const idle=()=>active()&&!busy&&back.hidden&&!refresh.hidden&&lastData&&
      !body.querySelector('.project-gate:not(.recovery-options)[open],.recovery-options details[open],.project-library[open],.project-history[open],.dispatch-card details[open],.dispatch-compose,.dispatch-card textarea[aria-label="Progress check"]')&&!body.contains(document.activeElement);
    const poll=setInterval(async()=>{
      if(auto||window.VP3PageLeavingV1?.()||!idle())return;
      const before=revision;auto=true;
      try{
        const data=await command('workboard',query()),key=JSON.stringify(data);
        if(before!==revision||!idle()||key===lastData)return;
        const scroll=dialog.scrollTop;
        lastData=key;projects=data.projects||[];routines=data.routines||[];plans=data.plans||[];snapshot=data.tasks;
        render(data.people,data.before,'Updated just now.');dialog.scrollTop=scroll;
      }catch(error){
        if(before===revision&&active()&&[401,403,419].includes(error.status))clear();
      }finally{auto=false;}
    },15000);
    back.addEventListener('click',()=>{if(!busy)void load();});refresh.addEventListener('click',()=>{if(!busy)void load();});
    dialog.showModal();void load();
  }
  const incomingProject=new URL(location.href).searchParams.get('phone_project');
  const incomingLibrary=new URL(location.href).searchParams.get('phone_routines')==='1';
  if(projectsUI&&(incomingLibrary||/^[a-f0-9]{32}$/.test(incomingProject||''))){
    let attempts=0;
    const wait=setInterval(()=>{
      const scope=scopeNow();
      if(++attempts>40){clearInterval(wait);return;}
      if(scope&&scope.conversation===Number(cfg.mainFeedDestination?.conversation_id)&&!document.hidden){
        clearInterval(wait);
        if(!document.querySelector('.phone-task-board[open]'))openBoard(0,{project:incomingLibrary?null:incomingProject,library:incomingLibrary,review:new URL(location.href).searchParams.get('phone_review'),step:Number(new URL(location.href).searchParams.get('phone_step'))});
      }
    },250);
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
      if(task?.work.extension){
        const pending=task.work.extension,form=el('section'),date=t=>new Date(t*1000).toLocaleString();
        form.className='request-schedule';
        form.append(el('strong',data.phone+' requested more time'),el('p','Current deadline · '+date(task.work.due)),
          el('p','Requested deadline · '+date(pending.until)));
        if(pending.note)form.append(el('p',pending.note));
        const proposal={proposal:pending.revision,timezone:zone};
        add(form,'Approve extension',()=>work(task,'extended','Extend to '+date(pending.until)+' and notify '+data.phone+'?',proposal,'New deadline approved.'));
        add(form,'Decline extension',()=>work(task,'refused','Keep the original deadline and notify '+data.phone+'?',proposal,'Original deadline kept.'));
        box.append(form);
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
        if(w.project)box.append(el('p','Project step '+w.project.number+' · '+w.project.hint));
        if(w.advice)box.append(el('p',w.advice));
        if(w.stage==='review'){
          if(!w.project||w.project.valid)add(tools,'Approve completion',()=>work(task,'approve',w.project?
            'Approve this step and release eligible next steps as planned? Separately held steps still require permission.':
            'Approve this work, complete task #'+w.task+' and stop its reminders?',{},'Work approved. Task completed.'));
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
