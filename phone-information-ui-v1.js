(() => {
  'use strict';
  const fileLimit=2097152;
  window.VP3SavePhoneAttachment=async function(result,m,isCurrent){
    const f=result?.information?.download;
    if(!f||f.filename!==m.filename||f.mime!==m.mime||f.bytes!==m.bytes||typeof f.base64!=='string'||f.base64.length>4*Math.ceil(fileLimit/3)||!/^[a-f0-9]{64}$/.test(f.sha256))throw Error('Invalid attachment.');
    const binary=atob(f.base64),bytes=Uint8Array.from(binary,c=>c.charCodeAt(0));
    const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),n=>n.toString(16).padStart(2,'0')).join('');
    if(bytes.length!==m.bytes||digest!==f.sha256||!isCurrent()||document.hidden)throw Error('Attachment changed.');
    // Always a download, never embed active or untrusted content in the app.
    const url=URL.createObjectURL(new Blob([bytes],{type:'application/octet-stream'}));
    const a=document.createElement('a');a.href=url;a.download=m.filename;document.body.append(a);a.click();a.remove();
    setTimeout(()=>URL.revokeObjectURL(url),1000);
  };
  window.VP3ShowPhoneReceipt=function(receiptHost,r,retrieve,isCurrent){
    const make=(tag,text)=>{const node=document.createElement(tag);node.textContent=text;return node;};
    receiptHost.replaceChildren(make('h2',r.phone+' '+r.description),make('p','Request #'+r.exchange_id.slice(0,8)+' · '+r.request));
    if(r.answer)receiptHost.append(make('p',r.answer));
    if(r.attachment){
      const download=make('button',r.kind==='photo_request'?'Download submitted photo':'Download submitted file');
      download.type='button';
      download.addEventListener('click',async()=>{
        download.disabled=true;
        try{
          const result=await retrieve();
          await window.VP3SavePhoneAttachment(result,r.attachment,isCurrent);
        }catch{if(isCurrent())download.textContent='Download unavailable. Try again';}
        finally{if(isCurrent())download.disabled=false;}
      });
      receiptHost.append(download);
    }else if(r.state==='completed'&&['photo_request','file_request'].includes(r.kind)){
      receiptHost.append(make('p','The submitted attachment is no longer available.'));
    }
    receiptHost.hidden=false;receiptHost.focus();
  };
  // Sharing always requires a foreground gesture. Only holder reply drafts can persist.
  window.VP3PhoneInformationV1=function({holder=false,request,onChanged=()=>{}}){
    const make=(tag,text,cls)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;if(cls)e.className=cls;return e;};
    const root=make('section',undefined,'phone-information-panel');
    const title=make('h3',holder?'Information inbox':'Information exchange');
    const notice=make('p',undefined,'phone-information-status');notice.setAttribute('role','status');
    const controls=make('div',undefined,'phone-information-controls');
    const refresh=make('button','Refresh exchange');refresh.type='button';controls.append(refresh);
    const list=make('div',undefined,'phone-information-items');
    const form=make('form',undefined,'phone-information-compose');
    const kindLabel=make('label','What to share'),kind=make('select');kind.setAttribute('aria-label','Information type');
    const kinds={update:'Send update',question:'Ask a question',availability:'Request availability',task:'Request a task',photo_request:'Request a photo',file_request:'Request a file or document',file_share:'Send a file'};
    for(const [value,label] of Object.entries(kinds))kind.add(new Option(label,value));
    kindLabel.append(kind);
    const messageLabel=make('label','Message or request'),message=make('textarea');message.maxLength=1000;message.rows=3;message.required=true;
    message.setAttribute('aria-label','Information message');messageLabel.append(message);
    const extensions={'image/jpeg':'jpg','image/png':'png','application/pdf':'pdf','text/plain':'txt'};
    const accepted='image/jpeg,image/png,application/pdf,text/plain,.jpg,.jpeg,.png,.pdf,.txt';
    const isFileKind=k=>['photo_request','file_request','file_share'].includes(k);
    function fileControls(photoOnly=false){
      const box=make('div',undefined,'phone-information-file'),label=make('label','Choose attachment'),input=make('input');
      input.type='file';input.accept=photoOnly?'image/jpeg,image/png,.jpg,.jpeg,.png':accepted;input.setAttribute('aria-label','Choose attachment');label.append(input);
      const agreement=make('label',undefined,'phone-information-confirm'),check=make('input');check.type='checkbox';
      check.setAttribute('aria-label','Share this selected file with the other party.');
      input.addEventListener('change',()=>{check.checked=false;});
      agreement.append(check,make('span','Share this selected file with the other party.'));
      box.append(label,agreement,make('small','JPEG, PNG, PDF or plain text, up to 2 MiB. Photos can contain location metadata. Files are not malware-scanned.'));
      return {box,input,check};
    }
    const attachment=fileControls();
    const send=make('button','Send to phone');send.type='submit';send.className='phone-primary';form.append(kindLabel,messageLabel,attachment.box,send);
    root.append(title,notice,controls);if(!holder)root.append(form);root.append(list);
    const labels={pending:'Pending',accepted:'Accepted',declined:'Declined',completed:'Completed',acknowledged:'Acknowledged',canceled:'Canceled',expired:'Expired'};
    let focusedRequest=null;
    const workNotes=new Map();
    let device=null,scopeKey='',epoch=0,writing=false,reading=false,nextRead=0,items=[],signature='',draftId='',draftHash='',filesReady=false,deleteReady=false,replies=new Map();
    let notificationExchange=null;
    const hex=v=>typeof v==='string'&&/^[a-f0-9]{32}$/.test(v);
    const randomId=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
    const goodText=s=>typeof s==='string'&&s.trim()&&new TextEncoder().encode(s.trim()).length<=1000;
    const key=d=>hex(d?.id)&&hex(d?.communication?.profile_id)&&Number.isSafeInteger(d.communication.revision)?d.id+'/'+d.communication.profile_id+'/'+d.communication.revision+'/'+(d.local_media_scope||'')+'/'+d.generation:'';
    const current=(version,expected)=>epoch===version&&scopeKey===expected&&!!device;
    function clear(){
      epoch++;device=null;scopeKey='';writing=reading=false;nextRead=0;items=[];signature='';draftId=draftHash='';replies.clear();workNotes.clear();
      filesReady=deleteReady=false;message.value='';kind.value='update';attachment.input.value='';attachment.check.checked=false;notice.textContent='';list.replaceChildren();
      notificationExchange=focusedRequest=null;
    }
    function setStatus(s){notice.textContent=s;}
    function setControls(){
      refresh.disabled=!device||reading||writing;
      const share=kind.value==='file_share';
      attachment.box.hidden=!share;
      for(const option of kind.options)option.disabled=isFileKind(option.value)&&!filesReady;
      send.disabled=!device||writing||!goodText(message.value)||(isFileKind(kind.value)&&!filesReady)||(share&&(!attachment.check.checked||!attachment.input.files?.[0]||attachment.input.files[0].size>fileLimit));
      kind.disabled=message.disabled=attachment.input.disabled=attachment.check.disabled=writing||!device;
      for(const input of list.querySelectorAll('button,textarea,input,select'))input.disabled=writing||!device||input.dataset.replyLocked==='1';
    }
    function bound(d){return {device_id:d.id,generation:d.generation,profile_id:d.communication.profile_id,profile_revision:d.communication.revision};}
    function decode(result,d){
      const data=result?.information,p=d.communication;
      if(data?.profile_id!==p.profile_id||data.profile_revision!==p.revision||!Array.isArray(data.items)||data.items.length>20)throw Error('Exchange scope changed.');
      const seen=new Set();
      for(const item of data.items){
        if(!hex(item?.exchange_id)||seen.has(item.exchange_id)||!Number.isSafeInteger(item.version)||item.version<1
          ||!Object.hasOwn(kinds,item.kind)||!Object.hasOwn(labels,item.state)||typeof item.message!=='string'||typeof item.response!=='string'
          ||!Number.isSafeInteger(item.created_epoch)||!Number.isSafeInteger(item.expires_epoch))throw Error('Exchange unavailable.');
        if(item.attachment!=null){
          const f=item.attachment,ext=extensions[f.mime];
          if(!ext||f.filename!=='vp3-'+item.exchange_id.slice(0,12)+'.'+ext||!Number.isSafeInteger(f.bytes)||f.bytes<1||f.bytes>fileLimit||!Number.isSafeInteger(f.expires_epoch))throw Error('Attachment unavailable.');
        }
        seen.add(item.exchange_id);
      }
      return data.items;
    }
    function accept(result,d){
      items=decode(result,d);filesReady=result.information.files_ready===true;deleteReady=result.information.delete_ready===true;
      for(const id of replies.keys())if(!items.some(i=>i.exchange_id===id&&i.state==='accepted'))replies.delete(id);
      renderItems();
    }
    function button(label,action,item){
      const b=make('button',label);b.type='button';
      b.addEventListener('click',event=>{if(event.isTrusted)void mutate(action,{exchange_id:item.exchange_id,version:item.version});});
      return b;
    }
    async function encodeFile(file){
      if(!file||file.size<1||file.size>fileLimit)throw Error('Choose a file up to 2 MiB.');
      const bytes=new Uint8Array(await file.arrayBuffer());
      if(bytes.length!==file.size||bytes.length>fileLimit)throw Error('File changed.');
      let binary='';for(let i=0;i<bytes.length;i+=16384)binary+=String.fromCharCode(...bytes.subarray(i,i+16384));
      const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),v=>v.toString(16).padStart(2,'0')).join('');
      return {base64:btoa(binary),digest};
    }
    async function download(item){
      if(!device||writing||document.hidden||!item.attachment)return;
      const d=device,v=++epoch,k=scopeKey;writing=true;reading=false;setControls();setStatus('Retrieving private file…');
      try{
        const result=await request('information_download',{...bound(d),exchange_id:item.exchange_id,version:item.version});
        if(!current(v,k)||document.hidden)return;
        await window.VP3SavePhoneAttachment(result,item.attachment,()=>current(v,k));
        setStatus('Download requested. Open only files you trust.');
      }catch{if(current(v,k)){setStatus('File could not be retrieved. Refresh the exchange.');onChanged();}}
      finally{if(current(v,k)){writing=false;nextRead=0;setControls();}}
    }
    function showWork(card,i){
      const w=i.work,live=['pending','accepted'].includes(i.state);
      const labels={extension:'More time requested',extended:'New deadline approved',refused:'Deadline request declined',check:'Owner asked for an update',claimed:'Task claimed',offered:'Shared offer',assigned:'Assigned',started:'Started',in_progress:'In progress',blocked:'Blocked',review:'Awaiting approval',
        approved:'Approved',changes:'Changes requested',ask:'Phone asked',answer:'Owner answered',snooze:'Reminder snoozed',
        reminder:'Check-in due',overdue:'Overdue',reschedule:'Schedule updated'};
      const date=t=>new Date(t*1000).toLocaleString();
      const panel=make('section',undefined,'phone-work-panel');
      if(w.task){
        panel.append(make('strong','Task #'+w.task+' · '+labels[w.stage]));
        if(w.project){
          panel.append(make('small','Project step '+w.project.number));
          if(live)panel.append(make('p',w.project.hint));
        }
        if(w.stage==='offered')panel.append(make('small','The first person to claim this task gets it. Declining leaves it available to others.'));
        if(live){
          panel.append(make('small',(w.due*1000<=Date.now()?'Overdue since ':'Due ')+date(w.due)));
          if(w.next&&w.next!==w.due)panel.append(make('small','Next check-in '+date(w.next)));
        }
        if(!holder&&w.advice)panel.append(make('p',w.advice));
      }
      const log=w.events.filter(e=>labels[e.type]&&e.type!=='assigned');
      if(log.length){
        const entry=e=>{
          const row=make('div');
          row.append(make('small',labels[e.type]+' · '+date(e.at)));
          if(e.until&&['extension','extended','refused'].includes(e.type))row.append(make('small','Proposed deadline · '+date(e.until)));
          if(e.note)row.append(make('p',e.note,'phone-information-text'));
          return row;
        };
        if(log.length>2){
          const history=make('details');
          history.append(make('summary','Earlier updates · '+(log.length-2)),...log.slice(0,-2).map(entry));
          panel.append(history);
        }
        panel.append(...log.slice(-2).map(entry));
      }
      if(!live){if(panel.childElementCount)card.append(panel);return;}
      const edit=make('div'),note=make('textarea'),actions=make('div',undefined,'phone-information-controls');
      const canReport=holder&&w.task&&i.state==='accepted';
      const canAsk=holder&&!w.question,canAnswer=!holder&&w.question;
      const prompt=canReport?'Report progress or ask a question':canAnswer?'Answer question':'Ask a question';
      const toggle=make('button',prompt);toggle.type='button';
      edit.id='work-note-'+i.exchange_id;
      toggle.setAttribute('aria-controls',edit.id);
      const expand=open=>{edit.hidden=!open;toggle.setAttribute('aria-expanded',String(open));};
      toggle.addEventListener('click',()=>{expand(edit.hidden);if(!edit.hidden)note.focus();});
      note.rows=2;note.maxLength=1000;note.placeholder=canReport?'Optional progress note or question':canAnswer?'Your answer':'What do you need to know?';
      note.setAttribute('aria-label',canAnswer?'Answer for phone':'Progress note or question');
      note.value=workNotes.get(i.exchange_id)||'';
      note.addEventListener('input',()=>workNotes.set(i.exchange_id,note.value));
      expand(!!note.value||canAnswer);
      const submit=(label,work_action,fields=()=>({note:note.value.trim()}),parent=actions)=>{
        const b=make('button',label);b.type='button';parent.append(b);
        b.addEventListener('click',e=>{
          if(!e.isTrusted||!card.isConnected||writing)return;
          const payload=fields();
          if(!payload)return;
          if((payload.note||['ask','answer'].includes(work_action))&&!goodText(payload.note)){
            note.setCustomValidity('Enter text up to 1,000 bytes.');note.reportValidity();note.setCustomValidity('');return;
          }
          void mutate('information_work',{exchange_id:i.exchange_id,version:i.version,work_revision:w.revision,work_action,...payload});
        });
      };
      if(holder&&w.question)panel.append(make('small','Waiting for an answer. You can still respond.'));
      if(canAsk)submit('Send question','ask');
      if(canAnswer)submit('Send answer','answer');
      if(canReport){
        if(w.stage==='assigned')submit('Started','started');
        submit('In progress','in_progress');submit('Blocked','blocked');
        if(filesReady&&['photo','file'].includes(w.project?.need)){
          if(!w.project.attached)submit('Add required '+w.project.need,w.project.need,()=>({}),panel);
        }else if(filesReady)submit('Add progress photo','photo',()=>({}));
      }
      if(canReport&&w.extension)panel.append(make('small','Waiting for approval to extend to '+date(w.extension.until)+'. Your current deadline still applies.'));
      else if(canReport&&w.limit>Math.max(w.due,Date.now()/1000)+60){
        const more=make('details'),label=make('label','Requested deadline'),time=make('input');
        const local=t=>{const d=new Date(t*1000);return new Date(+d-d.getTimezoneOffset()*60000).toISOString().slice(0,16);};
        const start=Math.max(w.due,Date.now()/1000);
        time.type='datetime-local';time.required=true;time.min=local(start+60);time.max=local(w.limit);
        time.value=local(Math.min(start+3600,w.limit));time.setAttribute('aria-label','Requested deadline');
        label.append(time);more.append(make('summary','Request more time'),label,make('small','Your deadline stays the same until the owner approves. Any progress note above goes with the request.'));
        submit('Send deadline request','extension',()=>{
          if(!time.reportValidity())return;
          const due=Math.floor(+new Date(time.value)/1000);
          if(!Number.isFinite(due)||!window.confirm('Request until '+date(due)+'?'))return;
          return {due,note:note.value.trim()};
        },more);
        panel.append(more);
      }
      if(canAsk||canAnswer||canReport){edit.append(note,actions);panel.append(toggle,edit);}
      const afterCheck=w.next===w.due&&w.events.at(-1)?.type==='reminder';
      if(holder&&w.stage!=='offered'&&w.task&&w.next&&(w.next<w.due||afterCheck)){
        const from=afterCheck?Math.floor(Date.now()/1000):w.next;
        const options=make('div',undefined,'phone-information-controls');
        for(const [label,seconds] of [['Snooze 1 hour',3600],['Snooze 1 day',86400]]){
          if(from+seconds>=w.due)continue;
          submit(label,'snooze',()=>({next:from+seconds}),options);
        }
        if(options.childElementCount)panel.append(options);
      }
      if(canReport){
        const open=items.some(x=>x.evidence_for===i.exchange_id&&x.state==='accepted');
        if(open)panel.append(make('small','Share or decline the open attachment before submitting.'));
        else if(!w.project)panel.append(make('small','Finished? Send a completion note for owner approval.'));
      }
      if(panel.childElementCount)card.append(panel);
    }
    function projectValid(rule,text){
      if(!rule)return true;
      if(rule.need==='confirm')return /^(yes|no)(?=[.!,:]?(?:\s|$))/i.test(text.trim());
      if(rule.need==='estimate')return /^\$?(?:\d{1,7}|\d{1,3}(?:,\d{3}){1,2})(?:\.\d{1,2})?(?:\s|$)/.test(text.trim());
      return !['photo','file'].includes(rule.need)||rule.attached;
    }
    function renderItems(){
      const next=JSON.stringify([items,deleteReady]);
      if(next===signature){setControls();return;}
      signature=next;list.replaceChildren();
      if(!items.length)list.append(make('p','No information exchanged yet.','phone-information-empty'));
      for(const i of items){
        const card=make('article',undefined,'phone-information-item');
        card.dataset.exchangeId=i.exchange_id;
        card.append(make('strong',(i.call_companion===true?'Call companion':kinds[i.kind])+' · '+(i.work?.stage==='review'?'Awaiting approval':i.work?.stage==='changes'?'Changes requested':labels[i.state])));
        if(i.thread_step){
          const history=make('details');
          history.append(make('summary','Follow-up · Request #'+i.thread_root.slice(0,8)));
          const previous=items.filter(x=>x.thread_root===i.thread_root&&x.thread_step<i.thread_step&&x.message)
            .sort((a,b)=>a.thread_step-b.thread_step);
          if(!previous.length)history.append(make('small','Earlier messages are unavailable.'));
          for(const row of previous){
            history.append(make('p',row.message,'phone-information-text'));
            if(row.response)history.append(make('p','You replied · '+row.response,'phone-information-text'));
            else if(row.attachment)history.append(make('small','Attachment shared'));
          }
          card.append(history);
        }
        if(i.message){
          const message=make('p',i.message,'phone-information-text');
          if(i.call_companion===true){
            message.replaceChildren();
            i.message.split('\n').forEach((line,index)=>{
              if(index)message.append(document.createElement('br'));
              try{
                if(!/^https?:\/\/[^\s]+$/i.test(line))throw Error();
                const url=new URL(line);
                if(url.username||url.password)throw Error();
                const link=make('a',line);link.href=url.href;link.target='_blank';link.rel='noopener noreferrer';message.append(link);
              }catch{message.append(document.createTextNode(line));}
            });
          }
          card.append(message);
        }
        if(i.work)showWork(card,i);
        if(i.response)card.append(make('p',(['photo_request','file_request'].includes(i.kind)?'Caption: ':'Response: ')+i.response,'phone-information-text'));
        if(i.review)card.append(make('strong',i.review===2?'Resolved':'Receipt confirmed'));
        if(i.attachment){const f=i.attachment;card.append(make('p',f.filename+' · '+Math.ceil(f.bytes/1024)+' KiB · Unscanned file','phone-information-text'));const get=make('button','Download file');get.type='button';get.addEventListener('click',event=>{if(event.isTrusted)void download(i);});card.append(get);}
        card.append(make('small',new Date(i.created_epoch*1000).toLocaleString()));
        const actions=make('div',undefined,'phone-information-controls');
        if(!holder&&i.progress){
          const p=i.progress;
          const timeline=make('ol',undefined,'phone-request-progress');
          timeline.setAttribute('aria-label','Request #'+i.exchange_id.slice(0,8)+' delivery history');
          const stages={sent:'Sent',displayed:'Displayed',opened:'Alert opened',accepted:'Accepted',
            reminded:'Reminder requested',responded:'Responded',completed:'Completed'};
          for(const name of Object.keys(stages).filter(k=>p[k]>0).sort((a,b)=>p[a]-p[b]))
            timeline.append(make('li',stages[name]+' · '+new Date(p[name]*1000).toLocaleString()));
          card.append(make('small','Request #'+i.exchange_id.slice(0,8)),timeline);
          if(!p.displayed&&i.state==='pending')card.append(make('small',({
            no_push:'No alert recorded',queued:'Alert queued',accepted:'Push service accepted · Display unconfirmed',
            retry:'Delivery retry pending',scheduled:'Reminder scheduled',display:'Could not display',rejected:'Push rejected',
            subscription:'Subscription expired',failed:'Delivery failed',cancelled:'Alert canceled'
          })[p.delivery]||'Display unconfirmed'));
          if(p.can_remind){
            const remind=make('button','Send reminder');remind.type='button';
            remind.addEventListener('click',e=>{
              if(e.isTrusted&&window.confirm('Send one reminder for request #'+i.exchange_id.slice(0,8)+'?'))
                void mutate('information_remind',{exchange_id:i.exchange_id,version:i.version,confirmed:true});
            });
            actions.append(remind);
          }
        }
        if(holder&&i.state==='pending'){
          actions.append(['update','file_share'].includes(i.kind)?button(i.kind==='file_share'?'Acknowledge file':'Acknowledge update','information_ack',i):button(i.work?.stage==='offered'?'Claim task':'Accept request','information_accept',i),button('Decline','information_decline',i));
        }
        if(holder&&!i.work?.task&&i.state==='pending'&&device?.push?.state==='registered'){
          if(i.remind_epoch>Date.now()/1000)actions.append(make('p','Reminder set for '+new Date(i.remind_epoch*1000).toLocaleString()));
          const tomorrow=()=>{const morning=new Date();morning.setDate(morning.getDate()+1);morning.setHours(9,0,0,0);return Math.floor(+morning/1000);};
          for(const [label,time] of [['In 30 minutes',()=>Math.floor(Date.now()/1000)+1800],['Tomorrow at 9 AM',tomorrow]]){
            if(time()>=i.expires_epoch)continue;
            const later=make('button','Remind me · '+label);later.type='button';
            later.addEventListener('click',event=>{if(event.isTrusted)void mutate('information_remind',{exchange_id:i.exchange_id,version:i.version,remind_epoch:time()});});
            actions.append(later);
          }
        }
        if(holder&&window.VP3PhoneReplyDraftsV1&&device.local_media_scope){
          const k=scopeKey;
          window.VP3PhoneReplyDraftsV1.mount({card,item:i,device,request,bound,projectValid,
            picker:i.state==='accepted'&&['photo_request','file_request'].includes(i.kind)?fileControls(i.kind==='photo_request'):null,
            valid:()=>k===scopeKey&&!!device&&list.contains(card),
            send:async work=>{
              if(writing||!device||k!==scopeKey||document.hidden)return;
              const op=++epoch;
              writing=true;reading=false;setControls();
              let finished=false;
              try{finished=await work(()=>current(op,k));}
              finally{
                if(current(op,k)){
                  writing=false;setControls();
                  if(finished){
                    nextRead=0;await read();
                    if(current(op,k))setStatus('Submission verified. Your response was received.');
                  }
                  onChanged();
                }
              }
            }
          });
          if(i.state==='accepted')actions.append(button('Decline','information_decline',i));
        }else if(holder&&i.state==='accepted'&&['photo_request','file_request'].includes(i.kind)){
          const upload=make('form'),picker=fileControls(i.kind==='photo_request'),submit=make('button','Share selected file');submit.type='submit';
          upload.append(picker.box,submit);
          upload.addEventListener('submit',event=>{
            event.preventDefault();if(!event.isTrusted||!device||writing||!picker.check.checked||!picker.input.files?.[0])return;
            void uploadFile('information_attach_file',{exchange_id:i.exchange_id,version:i.version,share_confirmed:true},picker.input.files[0]);
          });
          card.append(upload);actions.append(button('Decline','information_decline',i));
        }else if(holder&&i.state==='accepted'){
          const responseForm=make('form'),label=make('label','Your response'),input=make('textarea');input.rows=2;input.maxLength=1000;input.required=true;
          input.value=replies.get(i.exchange_id)||'';input.setAttribute('aria-label','Your response');
          input.addEventListener('input',()=>replies.set(i.exchange_id,input.value));label.append(input);
          const reply=make('button',i.work?.task?'Submit for review':'Send response');reply.type='submit';responseForm.append(label,reply);
          responseForm.addEventListener('submit',event=>{event.preventDefault();if(i.work?.project&&!projectValid(i.work.project,input.value)){
            input.setCustomValidity(i.work.project.hint);input.reportValidity();input.setCustomValidity('');return;
          }
          if(event.isTrusted&&goodText(input.value))void mutate('information_reply',{exchange_id:i.exchange_id,version:i.version,response:input.value.trim()});});
          card.append(responseForm);actions.append(button('Decline','information_decline',i));
        }
        if(!holder&&['pending','accepted'].includes(i.state))actions.append(button('Cancel request','information_cancel',i));
        if(!holder&&deleteReady){
          const remove=make('button','Delete request');remove.type='button';
          remove.addEventListener('click',event=>{
            if(!event.isTrusted||writing)return;
            const confirmation=make('div');confirmation.setAttribute('role','group');confirmation.setAttribute('aria-label','Confirm permanent deletion');
            const yes=make('button','Permanently delete'),no=make('button','Keep request');yes.type=no.type='button';
            confirmation.append(make('p','Permanently delete this request, its response and its shared file?'),yes,no);
            yes.addEventListener('click',e=>{if(e.isTrusted)void mutate('information_delete',{exchange_id:i.exchange_id,version:i.version,confirmed:true});});
            no.addEventListener('click',e=>{if(e.isTrusted){confirmation.remove();remove.hidden=false;remove.focus();}});
            remove.hidden=true;actions.append(confirmation);yes.focus();
          });actions.append(remove);
        }
        card.append(actions);list.append(card);
      }
      setControls();
      focusNotification();
    }
    function focusNotification(){
      if(!notificationExchange||root.hidden)return;
      const card=Array.from(list.children).find(item=>item.dataset.exchangeId===notificationExchange);
      if(card){card.tabIndex=-1;card.focus({preventScroll:true});card.scrollIntoView({block:'center'});notificationExchange=null;}
    }
    function openNotification(exchangeId){
      if(!device||!holder||!hex(exchangeId))return;
      notificationExchange=focusedRequest=exchangeId;
      items=[];signature='';list.replaceChildren();setStatus('Loading request…');
      nextRead=0;void read();
    }
    async function read(){
      if(!device||reading||writing||document.hidden)return;
      const d=device,v=epoch,k=scopeKey;reading=true;setControls();
      nextRead=Date.now()+12000;
      const focus=focusedRequest;
      try{
        const result=await request('information_list',{device_id:d.id,...(focus?{focus_exchange_id:focus}:{})});
        if(current(v,k)){
          accept(result,d);
          setStatus(focus&&notificationExchange?'This request is no longer available on this phone.':'');
        }
      }catch(error){
        if(current(v,k)){
          items=[];signature='';list.replaceChildren();
          setStatus(error?.code==='upgrade_required'?'Requests need Database Upgrade.':
            [401,403,419].includes(error?.status)?'Access to Requests changed. Check the permissions in Phone settings.':
            'Requests could not load. Use Refresh exchange to try again.');
          onChanged();
        }
      }finally{
        if(current(v,k)){
          reading=false;setControls();
          if(focusedRequest!==focus&&notificationExchange)void read();
        }
      }
    }
    async function mutate(action,fields){
      if(!device||writing||document.hidden)return;
      const d=device,v=epoch,k=scopeKey;writing=true;reading=false;setControls();setStatus('Saving…');
      // Fence a read that started before the mutation.
      const op=++epoch;
      try{
        const result=await request(action,{...bound(d),...fields});
        if(current(op,k)){
          if(action==='information_work'){
            if(['ask','answer','started','in_progress','blocked','extension'].includes(fields.work_action))workNotes.delete(fields.exchange_id);
            const photo=result.information.items.find(x=>x.evidence_for===fields.exchange_id&&x.state==='accepted');
            notificationExchange=['photo','file'].includes(fields.work_action)&&photo?photo.exchange_id:fields.exchange_id;
          }
          accept(result,d);setStatus(action==='information_delete'?'Request permanently deleted.':'Saved.');
          if(action==='information_create'||action==='information_create_file'){message.value='';attachment.input.value='';attachment.check.checked=false;draftId=draftHash='';}
          onChanged();
        }
      }catch(error){
        if(current(op,k)){
          if(action==='information_accept'&&error.status===409){
            writing=false;nextRead=0;await read();
            if(k===scopeKey)setStatus('This request changed or another phone claimed the task. Check the latest status.');
            return;
          }
          setStatus(error.status===429?'Request limit reached. Try again later.':error.status===409?
            'This request changed. Refresh the exchange and finish or decline any open progress photo.':'Delivery is unconfirmed. Refresh before retrying.');
          onChanged();
        }
      }finally{if(current(op,k)){writing=false;nextRead=Date.now()+12000;setControls();}}
    }
    async function uploadFile(action,fields,file){
      if(!device||writing||document.hidden||!filesReady)return;
      const d=device,k=scopeKey,op=++epoch;writing=true;reading=false;setControls();setStatus('Preparing selected file…');
      try{
        const encoded=await encodeFile(file);
        if(!current(op,k)||document.hidden)return;
        if(action==='information_create_file'){
          const hash=JSON.stringify(['file_share',fields.message,encoded.digest]);
          if(!draftId||draftHash!==hash){draftId=randomId();draftHash=hash;}
          fields.exchange_id=draftId;
        }
        const result=await request(action,{...bound(d),...fields,file_base64:encoded.base64});
        if(current(op,k)){
          accept(result,d);setStatus('File shared.');
          if(action==='information_create_file'){message.value='';attachment.input.value='';attachment.check.checked=false;draftId=draftHash='';}
          onChanged();
        }
      }catch{if(current(op,k)){setStatus('File sharing could not be confirmed. Refresh before retrying.');onChanged();}}
      finally{if(current(op,k)){writing=false;nextRead=Date.now()+12000;setControls();}}
    }
    refresh.addEventListener('click',event=>{if(event.isTrusted)void read();});
    message.addEventListener('input',setControls);
    kind.addEventListener('change',setControls);attachment.input.addEventListener('change',()=>{attachment.check.checked=false;setControls();});attachment.check.addEventListener('change',setControls);
    form.addEventListener('submit',event=>{
      event.preventDefault();
      if(!event.isTrusted||holder||!device||writing||!goodText(message.value))return;
      const text=message.value.trim();
      if(kind.value==='file_share'){
        if(filesReady&&attachment.check.checked&&attachment.input.files?.[0])void uploadFile('information_create_file',{kind:'file_share',message:text,share_confirmed:true},attachment.input.files[0]);
        return;
      }
      if(isFileKind(kind.value)&&!filesReady)return;
      const hash=JSON.stringify([kind.value,text]);
      if(!draftId||draftHash!==hash){draftId=randomId();draftHash=hash;}
      void mutate('information_create',{exchange_id:draftId,kind:kind.value,message:text});
    });
    function bind(d,available,show){
      if(!show||!available||document.hidden){
        if(scopeKey)clear();
        root.hidden=!show;
        if(show){form.hidden=true;refresh.hidden=true;setStatus('Reconnect to view information exchange.');}
        return;
      }
      root.hidden=false;
      const p=d?.communication;
      const allowed=d?.status==='approved'&&p?.request_permission_saved===true&&Number.isSafeInteger(p.information_pending)&&!!key(d);
      if(!allowed){
        if(scopeKey)clear();
        form.hidden=true;refresh.hidden=true;setStatus(p?.information_pending==null?'Information exchange requires the latest database upgrade.':'Both the account owner and phone holder must allow information exchange.');return;
      }
      const k=key(d);
      if(k!==scopeKey){
        clear();scopeKey=k;signature='';setStatus('Loading…');
        if(!holder){
          const params=new URLSearchParams(location.search),id=params.get('exchange_id');
          if(params.get('device_id')===d.id&&/^[a-f0-9]{32}$/.test(id||''))notificationExchange=focusedRequest=id;
        }
      }
      device=d;form.hidden=holder;refresh.hidden=false;setControls();
      if(!reading&&!writing&&Date.now()>=nextRead)void read();
    }
    return {root,bind,clear,openNotification};
  };
})();
