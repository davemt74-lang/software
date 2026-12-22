(() => {
  'use strict';
  if (window.VP3ProductionReviewInboxV1) return;
  const el=(tag,text='',cls='')=>{const n=document.createElement(tag);if(text)n.textContent=text;if(cls)n.className=cls;return n;};
  const button=(label,run)=>{const b=el('button',label);b.type='button';b.addEventListener('click',event=>{if(event.isTrusted)run(event);});return b;};
  const ref=id=>typeof id==='string'&&/^[a-f0-9]{32}$/.test(id);
  const zone=()=>Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC';
  const local=(epoch,tz)=>{
    if(!epoch)return '';
    const p=Object.fromEntries(new Intl.DateTimeFormat('en-CA',{timeZone:tz,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(epoch*1000).map(x=>[x.type,x.value]));
    return p.year+'-'+p.month+'-'+p.day+'T'+p.hour+':'+p.minute;
  };
  const format=(epoch,tz=zone())=>new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short',timeZone:tz}).format(epoch*1000);
  const paused=[401,403,404,409,419];
  const idempotency=()=>crypto.randomUUID().replaceAll('-','');
  function endpoint(value){
    const api=new URL(value,location.href);
    if(api.origin!==location.origin||!api.pathname.endsWith('/api/production-desk-v1.php'))throw Error('Production review is unavailable.');
    return api;
  }
  async function request(cfg,payload,signal){
    const res=await fetch(endpoint(cfg.endpoint),{method:'POST',credentials:'same-origin',cache:'no-store',signal,
      headers:{'Content-Type':'application/json','X-VP3-Working-Attention':cfg.binding},
      body:JSON.stringify({...payload,csrf_token:cfg.csrf})});
    const d=await res.json();
    if(!res.ok||d.ok!==true)throw Object.assign(Error(d.error||'The saved review could not be verified.'),{status:res.status});
    return d;
  }
  function href(value,path){
    try{const u=new URL(value,location.href);return u.origin===location.origin&&u.pathname.endsWith(path)?u:null;}catch{return null;}
  }
  function link(label,value,path,newTab){
    const u=href(value,path);if(!u)return el('span','Source unavailable');
    const a=el('a',label);a.href=u.href;if(newTab){a.target='_blank';a.rel='noopener noreferrer';}return a;
  }
  function deskLink(cfg,label,item,id,key,newTab){
    const url=href(cfg.deskUrl,'/production-desk.php');
    if(!url||!ref(id)||!ref(item.production_id))return el('span','Source unavailable');
    url.searchParams.set('production',item.production_id);url.searchParams.set(key,id);
    return link(label,url.href,'/production-desk.php',newTab);
  }
  function field(host,label,input){const l=el('label',label);input.setAttribute('aria-label',label);l.append(input);host.append(l);return input;}
  // Compare one change with all audible inserts of the selected source. End frames are exclusive.
  function audioReview(audio){
    const details=el('details'),sources=Object.keys(audio.sources);
    details.append(el('summary','Compare a soundtrack change'),el('p','Use a change time from the original recording. This compares the saved edit only. Verify the master and the actual MP4 separately.'));
    const select=field(details,'Source in this export',el('select'));
    for(const key of sources){
      const option=el('option',key.replace('track:','Track ').replace('asset:','Audio asset '));
      option.value=key;select.append(option);
    }
    const second=field(details,'Change at source second',el('input'));
    second.type='number';second.step='0.001';second.min='0';second.max='86400';second.required=true;
    const exact=field(details,'Brief requires the exact master',el('input'));exact.type='checkbox';
    const result=el('p');result.setAttribute('role','status');details.append(result);
    const compare=()=>{
      if(!second.checkValidity()){result.textContent='Enter a source time in seconds.';return;}
      const at=Math.round(second.valueAsNumber*1000),hits=[];
      for(const clip of audio.sources[select.value]){
        const frames=(at-clip.trim_ms)*audio.fps;
        if(frames>=0&&frames<(clip.to-clip.from)*1000)hits.push((clip.from*1000+frames)/(audio.fps*1000));
      }
      const positions=hits.sort((a,b)=>a-b).map(time=>Number(time.toFixed(3))+' s');
      const overlap=positions.length?'Review the export at '+positions.join(', ')+'.':'This change falls outside the selected excerpts.';
      result.textContent=overlap+(exact.checked?' Verify the exact master even for changes outside the excerpts. Hold delivery until the version matches.':' Confirm the approved scope before delivery.');
    };
    details.addEventListener('input',compare);compare();
    return details;
  }
  function daysOptions(select,zero=false){
    if(zero)select.append(new Option('Once','0'));
    for(let i=1;i<=30;i++)select.append(new Option(zero?(i===1?'Daily':'Every '+i+' days'):String(i),String(i)));
    return select;
  }
  function responseFields(item,decision,note=''){
    return {action:'video_review',production_id:item.production_id,id:item.id,expected_revision:item.revision,review_token:item.review_token,decision,note};
  }
  function remindFields(item,days){
    return {action:'video_review_remind',production_id:item.production_id,id:item.id,expected_revision:item.revision,
      expected_task_revision:item.review_work.task_revision,days,timezone:zone()};
  }
  function exactVoice(text){
    const cmd=text.trim().toLowerCase().replace(/[.!?]+$/,'');
    if(['approve this cut','approve this video','approve video','approve cut'].includes(cmd))return {decision:'approve'};
    const m=cmd.match(/^(?:remind me|remind) in (\d+|[a-z -]+) days?$/);
    if(m){
      const words=['zero','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen','twenty','twenty one','twenty two','twenty three','twenty four','twenty five','twenty six','twenty seven','twenty eight','twenty nine','thirty'];
      const days=/^\d+$/.test(m[1])?Number(m[1]):words.indexOf(m[1].replaceAll('-',' '));
      if(days>=1&&days<=30)return {days};
    }
    return null;
  }
  function voice({current,status,note,reveal,submit,mayApprove,mayRemind}){
    if(!window.VP3TaskDictationV1){reveal();status('Voice input is unavailable. Type your revision instructions here.');return null;}
    return window.VP3TaskDictationV1.capture({current,onStatus:status,onText:(text,final)=>{
      if(!final||!current())return;
      const cmd=exactVoice(text);
      if((cmd?.decision&&mayApprove)||(cmd?.days&&mayRemind)){submit(cmd);return;}
      reveal();note.value=text.slice(0,1000);status('Review your dictated instructions, then request revisions.');
    }});
  }
  function mount({host,current=()=>true,newTab=true,onChange=()=>{},initialFilter='pending',productionId='',deliveryId=''}){
    const cfg=window.VP3_PRODUCTION_EMAIL_V1;
    const root=el('section','','vp3-production-review-inbox'),nav=el('nav','','vp3-review-actions'),status=el('p'),list=el('div','','vp3-review-results');
    status.setAttribute('role','status');nav.setAttribute('aria-label','Production review filters');
    root.dataset.productionReviewInbox='';root.append(el('h2','Production Review Inbox'),el('p',productionId?'Review finished videos in this production.':'Review shared finished videos across your productions. Approval never publishes or sends a file.'),nav,status,list);host.replaceChildren(root);
    let disposed=false,filter=['pending','revisions','ready'].includes(initialFilter)?initialFilter:'pending',controller=null,serial=0,busy=false,writing=false,stale=false,items=[],cursor='',retry=null,capture=null;
    const live=()=>!disposed&&root.isConnected&&current()&&cfg===window.VP3_PRODUCTION_EMAIL_V1&&!window.VP3ParticipantContinuity?.selectedContext?.()&&
      (window.STONEFELLOW_CHAT?.userId===undefined||String(window.STONEFELLOW_CHAT.userId)===cfg?.ownerKey)&&
      (window.STONEFELLOW_CHAT?.workingAttentionBinding===undefined||window.STONEFELLOW_CHAT.workingAttentionBinding===cfg?.binding);
    const notice=text=>{if(live())status.textContent=text;};
    const stopVoice=()=>{capture?.cancel();capture=null;};
    const stop=()=>{stopVoice();controller?.abort();};
    const sync=()=>{root.setAttribute('aria-busy',String(busy||writing));root.querySelectorAll('button,input,select,textarea').forEach(n=>n.disabled=busy||writing);};
    function toolbar(){
      nav.replaceChildren();
      for(const [key,label] of [['pending','Awaiting review'],['revisions','Revisions requested'],['ready','Approved delivery']]){
        const b=button(label,()=>{if(!writing){filter=key;stopVoice();void load();}});b.setAttribute('aria-pressed',String(key===filter));nav.append(b);
      }
      nav.append(button('Refresh reviews',()=>void load()));
    }
    function card(item){
      const w=item.review_work,article=el('article','','vp3-review-card');article.dataset.reviewDelivery=item.id;
      article.append(el('h3',item.title),el('p',item.production_title+(item.story?' · '+item.story.title:'')),el('strong','Version '+item.version+' · Priority '+w.priority+'/10'+(w.priority===10?' — Urgent':'')));
      if(w.priority===10)article.dataset.urgent='true';
      const actions=el('div','','vp3-review-actions');
      actions.append(link('Preview exact video',item.preview_url,'/production-desk-media-v1.php',true),deskLink(cfg,'Open production',item,item.id,'source',newTab));
      if(w.task_id&&!w.task_archived)actions.append(deskLink(cfg,'Open review task',item,w.task_id,'task',newTab));
      if(item.revision_task_id)actions.append(deskLink(cfg,'Open revision task',item,item.revision_task_id,'task',newTab));
      article.append(actions);
      if(w.due_epoch)article.append(el('p','Review deadline: '+format(w.due_epoch)));
      if(w.reminder_epoch)article.append(el('p',(w.reminded_epoch?'Reminder delivered: ':'Reminder: ')+format(w.reminder_epoch)+(w.repeat_days?' · Every '+w.repeat_days+' day(s)':'')));
      if(item.state==='changes_requested')article.append(el('p','Waiting for contributor revisions. Use the linked task to follow progress.'));
      if(item.review_token){
        const row=el('div','','vp3-review-actions'),reply=el('div','','vp3-review-reply'),note=field(reply,'Revision instructions',el('textarea'));
        note.maxLength=1000;note.rows=3;reply.hidden=true;note.placeholder='What needs to change in this exact cut?';
        const reveal=()=>{reply.hidden=false;note.focus();};
        const submit=cmd=>{
          if(cmd.decision==='approve')void save(item,responseFields(item,'approve'),'Approved. Open Approved delivery to prepare the checklist.');
          else if(cmd.days&&w.can_schedule)void save(item,remindFields(item,cmd.days),'Review reminder saved.');
        };
        row.append(button('Approve this cut',()=>submit({decision:'approve'})),button('Request revisions',reveal),
          button('🎤 Review by voice',()=>{if(capture?.active){stopVoice();notice('Voice input stopped.');return;}
            notice('Say "Approve this cut", "Remind me in 3 days", or dictate changes.');
            capture=voice({current:()=>live()&&article.isConnected&&!busy&&!writing,status:notice,note,reveal,submit,mayApprove:true,mayRemind:w.can_schedule});}));
        reply.append(button('Send revision request',()=>{if(!note.value.trim()){notice('Enter revision instructions before sending.');note.focus();return;}
          void save(item,responseFields(item,'request_revisions',note.value.trim()),'Revisions requested. Contributor follow-through is linked to the exact cut.');}));
        article.append(row,reply);
      }
      if(item.state==='pending'&&w.task_archived){
        article.append(el('p','Review task archived. You may still decide this exact video.'));
        article.append(button('Restore review task',()=>void save(item,{action:'node_restore',production_id:item.production_id,id:w.task_id,expected_revision:w.task_revision},'Review task restored.')));
      }else if(w.can_schedule){
        const row=el('div','','vp3-review-actions'),days=daysOptions(el('select'));days.setAttribute('aria-label','Remind in days');
        row.append(button('Remind in',()=>void save(item,remindFields(item,Number(days.value)),'Review reminder saved.')),days,el('span','days'));article.append(row);
        const details=el('details');details.append(el('summary','Review priority and reminders'));
        const form=el('form'),fields=el('div','','vp3-review-fields'),priority=field(fields,'Priority (10 is urgent)',el('select'));
        for(let i=1;i<=10;i++)priority.append(new Option(i===10?'10 — Urgent':String(i),String(i)));priority.value=String(w.priority);
        const due=field(fields,'Review deadline',el('input'));due.type='datetime-local';due.value=local(w.due_epoch,zone());
        const reminder=field(fields,'Reminder date and time',el('input'));reminder.type='datetime-local';reminder.value=local(w.reminder_epoch,zone());
        const repeat=field(fields,'Recurring reminder',daysOptions(el('select'),true));repeat.value=String(w.repeat_days);
        const send=el('button','Save review settings');send.type='submit';
        form.append(fields,el('p','Times use '+zone()+'. Reminders stop when this cut is reviewed or withdrawn.'),send);
        form.addEventListener('submit',event=>{event.preventDefault();if(!event.isTrusted||!form.reportValidity())return;
          void save(item,{action:'video_review_settings',production_id:item.production_id,id:item.id,expected_revision:item.revision,
            expected_task_revision:w.task_revision,priority:Number(priority.value),due_local:due.value,reminder_local:reminder.value,repeat_days:Number(repeat.value),timezone:zone()},'Review settings saved.');
        });
        details.append(form);article.append(details);
        if(w.task_id)article.append(button('Archive review task',()=>void save(item,{action:'node_delete',production_id:item.production_id,id:w.task_id,expected_revision:w.task_revision},'Review task archived. The video is still available for review.')));
      }
      if(w.checklist){
        const c=w.checklist;article.append(el('strong',w.delivery_count?w.delivery_count+(w.delivery_count===1?' delivery recorded':' deliveries recorded'):c.ready?'Ready for delivery — not published':'Approved — delivery preparation needed'));
        if(c.input_warning){
          article.append(el('p',c.input_warning));
          if(window.VP3ProductionSpecialistV1)article.append(window.VP3ProductionSpecialistV1.receipts(item.production_id,item.id,live));
          return article;
        }
        if(c.audio?.sources)article.append(audioReview(c.audio));
        const form=el('form','','vp3-review-checklist');
        const check=(text,value)=>{const l=el('label'),n=el('input');n.type='checkbox';n.checked=value;l.append(n,document.createTextNode(text));form.append(l);return n;};
        const preview=check('I previewed this exact MP4',c.preview),version=check('Correct approved version confirmed',c.version),destination=check('Delivery destination confirmed',c.destination);
        const note=field(form,'Intended destination',el('input'));note.maxLength=200;note.value=c.destination_note;note.placeholder='e.g. Client review portal';
        const send=el('button','Save delivery checklist');send.type='submit';form.append(send,el('small','This checklist does not upload, publish or share externally.'));
        form.addEventListener('submit',event=>{event.preventDefault();if(!event.isTrusted)return;
          if(destination.checked&&!note.value.trim()){notice('Record the intended delivery destination.');note.focus();return;}
          void save(item,{action:'video_release_checklist',production_id:item.production_id,id:item.id,expected_revision:item.revision,
            preview:preview.checked,version:version.checked,destination:destination.checked,destination_note:note.value.trim()},'Delivery checklist saved. No file was sent.');
        });article.append(form);
        if(c.can_edit){
          const delivery=el('details');delivery.append(el('summary','Record delivery'));
          const record=el('form'),target=field(record,'Delivered to',el('input')),when=field(record,'Delivered date and time',el('input')),receipt=field(record,'Receipt link (optional)',el('input'));
          target.required=true;target.maxLength=200;target.value=c.destination_note||'';
          when.type='datetime-local';when.required=true;when.value=local(Math.floor(Date.now()/1000),zone());
          receipt.type='url';receipt.maxLength=1000;
          const confirmed=field(record,'I delivered this exact cut',el('input'));confirmed.type='checkbox';confirmed.required=true;
          const submit=el('button','Save delivery record');submit.type='submit';
          record.append(el('small','Records a completed delivery. Enter one destination per record.'),submit);
          record.addEventListener('submit',event=>{
            event.preventDefault();if(!event.isTrusted||!record.reportValidity())return;
            void save(item,{action:'video_record_delivery',production_id:item.production_id,id:item.id,expected_revision:item.revision,
              destination:target.value.trim(),delivered_epoch:Math.floor(new Date(when.value).getTime()/1000),receipt_url:receipt.value.trim(),confirmed:confirmed.checked},'Delivery recorded.');
          });
          delivery.append(record);article.append(delivery);
        }
        if(window.VP3ProductionSpecialistV1)article.append(window.VP3ProductionSpecialistV1.receipts(item.production_id,item.id,live));
      }
      return article;
    }
    function render(){
      list.replaceChildren();for(const item of items)if(ref(item.id)&&ref(item.production_id)&&item.review_work)list.append(card(item));
      if(!items.length)list.append(el('p',cursor?'No available reviews on this page.':'No matching video reviews.'));
      if(cursor)list.append(button('Load more reviews',()=>void load(true)));sync();
    }
    async function load(more=false,confirmation=''){
      if(!live()||writing)return;
      stop();stale=false;const ticket=++serial,active=new AbortController();controller=active;const timer=setTimeout(()=>active.abort(),25000);
      busy=true;toolbar();if(!more){items=[];cursor='';list.replaceChildren();}notice('Loading production reviews…');sync();
      try{
        if(!cfg?.binding||!cfg.csrf)throw Error('Review Inbox is unavailable in this session.');
        const d=await request(cfg,{action:'video_review_queue',filter,...(productionId?{production_id:productionId}:{}),...(deliveryId?{delivery_id:deliveryId}:{}),...(more&&cursor?{after:cursor}:{})},active.signal);
        if(!live()||ticket!==serial)return;
        const seen=new Set(items.map(x=>x.id));items=items.concat((d.items||[]).filter(x=>!seen.has(x.id)));cursor=d.next||'';
        notice(confirmation||'');
      }catch(e){
        if(!live()||ticket!==serial)return;
        if(paused.includes(e.status)){items=[];cursor='';retry=null;}notice(e.name==='AbortError'?'Review request timed out. Refresh reviews to retry.':e.message);
      }finally{
        clearTimeout(timer);if(live()&&ticket===serial){busy=false;render();}
      }
    }
    async function save(item,payload,confirmation){
      if(!live()||busy||writing||stale)return;
      stopVoice();controller?.abort();const active=new AbortController();controller=active;const timer=setTimeout(()=>active.abort(),25000);
      const key=JSON.stringify(payload);if(retry?.key!==key)retry={key,id:idempotency()};
      writing=true;sync();notice('Saving review…');
      let saved=false;
      try{
        const d=await request(cfg,{...payload,operation_id:retry.id},active.signal);
        if(!live())return;
        if(d.id!==payload.id)throw Error('The saved review could not be verified.');
        if(payload.action==='video_review'&&d.state!==(payload.decision==='approve'?'approved':'changes_requested'))throw Error('The review decision could not be confirmed.');
        retry=null;saved=true;notice(confirmation);onChange(d);
        window.dispatchEvent(new CustomEvent('vp3:production-review-changed',{detail:{production_id:item.production_id,delivery_id:item.id}}));
      }catch(e){
        if(!live())return;
        if(paused.includes(e.status)){stale=true;items=[];cursor='';list.replaceChildren();retry=null;}
        notice(e.name==='AbortError'?'Save timed out. Retry the same action to confirm it.':e.message);
      }finally{
        clearTimeout(timer);writing=false;
        if(live()){sync();if(saved)void load(false,confirmation);}
      }
    }
    const cancel=()=>{disposed=true;++serial;stop();root.remove();window.removeEventListener('stonefellow:chat-context-changing',cancel);window.removeEventListener('vp3:participant-selection-changed',cancel);};
    window.addEventListener('stonefellow:chat-context-changing',cancel);window.addEventListener('vp3:participant-selection-changed',cancel);
    toolbar();void load();return {dispose:cancel};
  }

  // Chat inline decisions use the same native API and exact review token. No
  // free-form transcript can issue a decision other than an explicit command.
  const chatStates=new WeakMap();
  function respond({panel,control,endpoint:api,csrf,binding,current}){
    const dataset=panel.dataset,id=dataset.productionVideoReview,pid=dataset.productionId;
    if(!current()||control.disabled||!ref(id)||!ref(pid)||!/^[a-f0-9]{64}$/.test(dataset.reviewToken))return;
    const state=chatStates.get(panel)||{busy:false,stale:false,retry:null,capture:null};chatStates.set(panel,state);
    if(state.busy||state.stale)return;
    const status=panel.querySelector('[data-review-status]'),reply=panel.querySelector('[data-review-reply]'),note=reply?.querySelector('textarea');
    if(!status||!note)return;
    const notice=text=>{if(current())status.textContent=text;},reveal=()=>{reply.hidden=false;note.focus();};
    const item=()=>({id,production_id:pid,revision:Number(dataset.revision),review_token:dataset.reviewToken,
      review_work:{task_revision:Number(dataset.taskRevision)}});
    async function submit(cmd){
      if(!current()||state.busy||state.stale)return;
      if(cmd.days&&dataset.canSchedule!=='true')return;
      const value=item();if(!Number.isSafeInteger(value.revision)||value.revision<1||!Number.isSafeInteger(value.review_work.task_revision)||value.review_work.task_revision<0)return;
      const payload=cmd.days?remindFields(value,cmd.days):responseFields(value,cmd.decision,cmd.note||'');
      state.capture?.cancel();state.capture=null;
      const key=JSON.stringify(payload);if(state.retry?.key!==key)state.retry={key,id:idempotency()};
      const controls=[...panel.querySelectorAll('button,select,textarea')];
      const active=new AbortController(),timer=setTimeout(()=>active.abort(),20000),cancel=()=>active.abort();
      window.addEventListener('stonefellow:chat-context-changing',cancel);window.addEventListener('vp3:participant-selection-changed',cancel);
      state.busy=true;controls.forEach(n=>n.disabled=true);notice('Saving video review…');
      try{
        const d=await request({endpoint:api,binding,csrf},{...payload,operation_id:state.retry.id},active.signal);
        if(!current())return;
        if(d.id!==id)throw Error('The saved review could not be verified.');
        if(cmd.days){
          if(!Number.isSafeInteger(d.task_revision)||d.task_revision<1||!d.reminder_epoch)throw Error('The saved reminder could not be verified.');
          dataset.taskRevision=String(d.task_revision);notice('Review reminder saved for '+cmd.days+' day(s) from now.');
        }else{
          if(d.state!==(cmd.decision==='approve'?'approved':'changes_requested'))throw Error('The review decision could not be verified.');
          state.stale=true;reply.hidden=true;note.value='';
          notice(d.state==='approved'?'Approved. Prepare the delivery checklist in Review Inbox.':'Revisions requested. Contributor follow-through is linked.');
        }
        state.retry=null;
        window.dispatchEvent(new CustomEvent('vp3:production-review-changed',{detail:{production_id:pid,delivery_id:id}}));
      }catch(e){
        if(!current())return;
        if(paused.includes(e.status)){state.stale=true;state.retry=null;reply.hidden=true;note.value='';}
        notice(e.name==='AbortError'?'Save timed out. Retry the same action to confirm it.':e.message+(state.stale?' Open the current review to continue.':''));
      }finally{
        clearTimeout(timer);window.removeEventListener('stonefellow:chat-context-changing',cancel);window.removeEventListener('vp3:participant-selection-changed',cancel);state.busy=false;
        if(current()&&!state.stale)controls.forEach(n=>n.disabled=false);
      }
    }
    switch(control.dataset.videoReviewCommand){
      case 'approve':void submit({decision:'approve'});break;
      case 'text':reveal();break;
      case 'request':if(note.value.trim())void submit({decision:'request_revisions',note:note.value.trim()});else notice('Enter revision instructions before sending.');break;
      case 'remind':{const days=Number(panel.querySelector('select')?.value);if(Number.isInteger(days)&&days>=1&&days<=30)void submit({days});break;}
      case 'voice':
        if(state.capture?.active){state.capture.cancel();state.capture=null;notice('Voice input stopped.');break;}
        state.capture=voice({current:()=>current()&&!state.busy&&!state.stale,status:notice,note,reveal,submit,mayApprove:true,mayRemind:dataset.canSchedule==='true'});break;
    }
  }
  window.VP3ProductionReviewInboxV1=Object.freeze({mount,respond});
})();
