(() => {
  'use strict';
  window.VP3PhoneTaskListsV3 = ({request}) => {
    const host=document.getElementById('phone-shared-task-lists');if(!host)return null;
    const el=(tag,text='')=>{const n=document.createElement(tag);n.textContent=text;return n;};
    const button=(text,fn)=>{const n=el('button',text);n.type='button';n.addEventListener('click',fn);return n;};
    let device=null,enabled=false,identity='',serial=0,loading=false,saving=false,selected='',lists=[],listData=null,next=null,voice=null,last=0;
    const intents=new Map(),drafts=new Map();
    const panel=document.getElementById('phone-lists')||document.getElementById('phone-requests');
    let view='all',photoPicker=null,dialog=null;
    const openGroups=new Set();
    function showView(key){
      if(saving)return;
      stopVoice();++serial;loading=false;view=key;listData=null;frame();void refresh(true);
    }
    // Persist only an opaque selection. Each read still validates the active pairing and list grant.
    function remember(ref){
      try{const key='vp3:last-list:'+location.pathname+':'+identity;if(ref)localStorage.setItem(key,ref);else localStorage.removeItem(key);}catch{}
    }
    function lastList(){
      try{const ref=localStorage.getItem('vp3:last-list:'+location.pathname+':'+identity);return /^[a-f0-9]{32}$/.test(ref)?ref:'';}catch{return '';}
    }
    const visible=()=>enabled&&device?.status==='approved'&&!document.hidden&&!panel?.hidden;
    const fields=()=>({device_id:device.id,generation:device.generation});
    function stopVoice(){voice?.cancel();voice=null;}
    function status(text){
      const n=dialog?.querySelector('[data-dialog-status]')||host.querySelector('[role=status]');
      if(n)n.textContent=text;
    }
    function closeDialog(){
      if(!dialog)return;
      const old=dialog;dialog=null;stopVoice();photoPicker=null;
      if(old.open)old.close();old.remove();
    }
    function showDialog(parent,title,build){
      if(saving||!visible()||!listData)return;
      closeDialog();
      // Do not let an earlier list read replace the form underneath a tap.
      if(loading){++serial;loading=false;status('');}
      const d=el('dialog'),head=el('header'),label=el('h2',title),notice=el('p');
      d.className='phone-list-dialog';label.id='phone-list-dialog-title';d.setAttribute('aria-labelledby',label.id);
      const close=button('×',closeDialog);close.setAttribute('aria-label','Close dialog');close.className='list-close';
      head.append(label,close);notice.role='status';notice.dataset.dialogStatus='';
      d.append(head,notice);parent.append(d);dialog=d;
      d.addEventListener('cancel',e=>{e.preventDefault();if(!saving)closeDialog();});
      d.addEventListener('click',e=>{if(e.target===d&&!saving){const box=d.getBoundingClientRect();if(e.clientX<box.left||e.clientX>box.right||e.clientY<box.top||e.clientY>box.bottom)closeDialog();}});
      build(d);d.showModal();
    }
    function listSettings(d){
      const controls=el('div');controls.className='list-options';d.append(controls);
      const option=(name,fn)=>controls.append(button(name,()=>{closeDialog();fn();}));
      option('All shared lists',()=>{
        ++serial;loading=false;view='all';selected='';listData=null;remember('');frame();void refresh(true);
      });
      option('Refresh shared lists',()=>refresh(true));
      if(window.VP3OfflineShopping)option('Keep for offline shopping',async()=>{
        const ref=selected,held=identity;
        try{
          await window.VP3OfflineShopping.save(device,ref);
          if(ref===selected&&held===identity)location.assign('?shopping=offline');
        }catch(error){if(ref===selected&&held===identity)status(error.message);}
      });
      option('Review before checkout',()=>{openGroups.clear();showView('checkout');});
      d.append(el('p',listData.can_check?(listData.can_add?'You can check off and add items.':'You can check off items.'):(listData.can_add?'You can add items.':'View only.')));
      if(listData.followthrough){
        const pref=listData.followthrough.preferences,label=el('label'),input=el('input');
        input.type='checkbox';input.checked=!!Number(pref.enabled);input.setAttribute('aria-label','Notify me about this shared list');
        label.append(input,el('span','Notify me about this shared list'));
        d.append(label,el('small',listData.followthrough.alerts_allowed?'List alerts require notifications on this phone.':'The owner has not enabled alerts for this list. Your preference can be saved for later.'),
          button('Save list alert preference',()=>mutate('task_list_preferences',{enabled:input.checked,preference_revision:Number(pref.revision)})));
      }
    }
    function footer(){
      const bar=el('footer'),gear=button('',()=>showDialog(host,'List settings',listSettings));
      bar.className='list-footer';gear.className='list-gear';gear.setAttribute('aria-label','List settings');gear.setAttribute('aria-haspopup','dialog');
      gear.innerHTML='<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round" aria-hidden="true"><path d="M10 2h4l.7 2.3 2.1 1.2 2.4-.5 2 3.5-1.6 1.9v3.2l1.6 1.9-2 3.5-2.4-.5-2.1 1.2L14 22h-4l-.7-2.3-2.1-1.2-2.4.5-2-3.5 1.6-1.9v-3.2L2.8 8.5l2-3.5 2.4.5 2.1-1.2z"/><circle cx="12" cy="12" r="3.5"/></svg>';
      bar.append(gear,el('strong',listData.name));
      if(listData.can_add){
        const add=button('+',()=>showDialog(host,'Add item',addForm));
        add.className='list-add';add.setAttribute('aria-label','Add item');add.setAttribute('aria-haspopup','dialog');bar.append(add);
      }
      host.append(bar);
    }
    function clear(){closeDialog();openGroups.clear();photoPicker=null;view='all';++serial;loading=false;stopVoice();selected='';lists=[];listData=null;next=null;last=0;intents.clear();drafts.clear();host.removeAttribute('aria-busy');host.replaceChildren();}
    function frame(){
      closeDialog();host.removeAttribute('aria-busy');host.classList.toggle('list-open',!!selected&&!!listData&&view!=='checkout');
      host.replaceChildren(el('h2',selected&&listData?listData.name:'Shared lists'));
      const p=el('p');p.role='status';host.append(p);
    }
    function errorMessage(error,writing=false){return [401,403,404,419].includes(error.status)?'List access changed. Refresh this phone to check its current shares.':error.status===409?'This list or its permissions changed. Refresh before trying again.':writing?'The change could not be confirmed. Retry the same action or refresh to read the saved list.':'Shared lists could not be read. Use Refresh shared lists to try again.';}
    async function refresh(force=false,more=false,target=0){
      if(dialog)return;
      if(force)stopVoice();
      if(!visible()||loading||saving||voice||photoPicker?.isConnected||(!force&&Date.now()-last<14000))return;
      loading=true;last=Date.now();const token=++serial,ref=selected;status('Refreshing shared lists…');
      try{
        const loadedCount=more?0:listData?.items.length||0;
        const data=await request(ref?'task_list_read':'task_lists',{...fields(),...(ref?{share_ref:ref,...(view==='all'?{}:{view}),cursor:more?(listData?.next_cursor||0):0}:{cursor:more?(next||''):''})});
        if(token!==serial||!visible())return;
        if(ref&&!more){
          while(data.list.next_cursor&&(data.list.items.length<loadedCount||target&&!data.list.items.some(item=>item.id===target))){
            const page=await request('task_list_read',{...fields(),share_ref:ref,...(view==='all'?{}:{view}),cursor:data.list.next_cursor});
            if(token!==serial||!visible())return;
            data.list.items.push(...page.list.items);data.list.next_cursor=page.list.next_cursor;
          }
        }
        if(ref){remember(ref);if(more&&listData)data.list.items=[...new Map([...listData.items,...data.list.items].map(i=>[i.id,i])).values()];listData=data.list;}
        else{lists=more?[...new Map([...lists,...data.lists].map(i=>[i.ref,i])).values()]:data.lists;next=data.next_cursor;}
        render();status('');return true;
      }catch(error){if(token!==serial||!visible())return;stopVoice();if([401,403,404,419].includes(error.status)){remember('');view='all';selected='';lists=[];listData=null;drafts.clear();intents.clear();}frame();host.append(button('Refresh shared lists',()=>refresh(true)));status(errorMessage(error));}
      finally{if(token===serial)loading=false;}
    }
    async function mutate(action,payload){
      if(!visible()||saving||!listData)return;
      loading=false; // The serial below fences a refresh that was already in progress.
      saving=true;stopVoice();const token=++serial,ref=selected;
      const base={...fields(),share_ref:ref,share_revision:listData.share_revision,...payload},signature=JSON.stringify([action,base]);
      if(!intents.has(signature))intents.set(signature,crypto.randomUUID());status('Saving…');host.setAttribute('aria-busy','true');
      const disabled=[...host.querySelectorAll('button,input,select,textarea')].map(n=>[n,n.disabled]);disabled.forEach(([n])=>n.disabled=true);
      try{
        const data=await request(action,{...base,request_id:intents.get(signature)});if(token!==serial||!visible())return;
        if(action==='task_list_finish'){
          remember('');clear();saving=false;
          if(await refresh(true))status(data.message);
          return;
        }
        closeDialog();
        if(action==='task_list_add')view='all';
        intents.delete(signature);if(payload.choice==='replacement')drafts.delete(ref+':replacement:'+payload.task_id+':photo');if(action==='task_list_add')drafts.delete(ref);if(action==='task_list_reply')drafts.delete(ref+(payload.choice==='replacement'?':replacement:':':reply:')+payload.task_id);if(view!=='all'||data.list.next_cursor&&(listData.items.length>data.list.items.length||action==='task_list_add')){
          saving=false;if(!await refresh(true,false,action==='task_list_add'?data.added_task_id:0))return;
        }else{listData=data.list;render();}
        if(action==='task_list_add'&&data.added_task_id){
          const added=host.querySelector('[data-shared-task="'+Number(data.added_task_id)+'"]');
          if(added){added.classList.add('just-added');added.scrollIntoView({block:'nearest'});}
        }
        status(data.message||'Saved.');
      }catch(error){if(token!==serial||!visible())return;
        if((action==='task_list_check'||action==='task_list_remove'||action==='task_list_reply'&&['claim','release','done','replacement','pickup','pickup_decision'].includes(payload.choice))&&[403,404,409].includes(error.status)){
          closeDialog();intents.delete(signature);saving=false;const updated=await refresh(true);
          if(updated&&selected===ref)status('The item changed. Showing the current list.');
          return;
        }
        if([401,403,404,419].includes(error.status)){remember('');view='all';selected='';lists=[];listData=null;drafts.clear();intents.clear();frame();host.append(button('Refresh shared lists',()=>refresh(true)));}status(errorMessage(error,true));}
      finally{saving=false;if(token===serial){host.removeAttribute('aria-busy');disabled.forEach(([n,was])=>{if(n.isConnected)n.disabled=was;});}}
    }
    function render(){
      stopVoice();frame();
      if(!selected){
        const refreshButton=button('Refresh shared lists',()=>refresh(true));refreshButton.className='secondary';host.append(refreshButton);
        if(!lists.length)host.append(el('p','No lists have been shared with this phone.'));
        for(const r of [...lists].sort((a,b)=>(b.ready_epoch||0)-(a.ready_epoch||0))){const row=el('article');if(r.ready_epoch)row.append(el('p','Ready for this trip'));row.append(el('strong',r.name),el('p',r.can_check?(r.can_add?'Can check off and add items':'Can check off items'):(r.can_add?'Can add items':'View only')),button('Open '+r.name,()=>{if(saving)return;++serial;loading=false;selected=r.ref;view='all';listData=null;void refresh(true);}));host.append(row);}
        if(next)host.append(button('Load more shared lists',()=>refresh(true,true)));return;
      }
      if(!listData)return;
      if(view==='checkout'){renderCheckout();return;}
      if(listData.practice){
        const lesson=listData.practice,section=el('section');
        section.append(el('h4','Practice a shared shopping trip'),el('p',lesson.completed+' of 3 checkpoints · Resume anytime'),el('p',lesson.next));
        host.append(section);
      }
      const filters=el('div');filters.className='phone-shared-list-actions';filters.setAttribute('role','group');filters.setAttribute('aria-label','Show items');
      for(const [key,label] of [['mine','My items'],['available','Available'],['all','All items']]){
        const tab=button(label,()=>{if(view===key||saving)return;stopVoice();++serial;loading=false;view=key;listData=null;frame();void refresh(true);});
        tab.setAttribute('aria-pressed',String(view===key));filters.append(tab);
      }
      host.append(filters);
      if(!listData.items.length)host.append(el('p',view==='mine'?'You have no open items on this list.':view==='available'?'No open items are available.':'No visible items on this page.'));
      for(const item of listData.items){
        const row=el('article'),label=el('label'),input=el('input');row.dataset.sharedTask=String(item.id);
        if(listData.practice?.target===item.id)row.append(el('strong','Current practice item'));
        input.type='checkbox';input.setAttribute('aria-label','Complete '+item.title);input.checked=['completed','cancelled'].includes(item.status);input.disabled=!listData.can_check||item.followthrough&&!item.followthrough.can_respond;
        input.addEventListener('change',()=>{const done=input.checked;input.checked=['completed','cancelled'].includes(item.status);void mutate('task_list_check',{task_id:item.id,task_revision:item.revision,done});});
        label.append(input,el('span',item.title));
        const more=button('•••',()=>showDialog(row,item.title,d=>{
          d.append(el('small',(item.status.charAt(0).toUpperCase()+item.status.slice(1)).replaceAll('_',' ')+' · Priority '+item.priority_rating+(item.due_at?' · Due '+item.due_at:'')));
          if(item.followthrough)renderFollowthrough(d,item);
          if(item.remove_ref&&listData.can_add){
            const remove=button('Remove my item',()=>{
              if(window.confirm('Remove “'+item.title+'” from this shared list for everyone?'))
                void mutate('task_list_remove',{task_id:item.id,task_revision:item.revision,remove_ref:item.remove_ref});
            });remove.className='list-remove';d.append(remove);
          }
        }));
        more.className='list-options-button';more.setAttribute('aria-label','Options for '+item.title);more.setAttribute('aria-haspopup','dialog');
        row.append(label,more);host.append(row);
        const ft=item.followthrough;
        const facts=[];
        if(item.matches_arrival)facts.push('For this stop');
        if(item.status!=='open')facts.push(item.status.replaceAll('_',' '));
        if(item.due_at)facts.push('Due '+item.due_at);
        if(ft?.claimed_by)facts.push(ft.assignment==='this_phone'?'Claimed by you':'Claimed by '+ft.claimed_by);
        else if(ft?.assignment==='another_phone')facts.push('Assigned to another phone');
        if(ft?.response==='blocked')facts.push('Blocked');
        if(ft?.reminder&&!['cancelled'].includes(ft.reminder.state))facts.push(ft.reminder.state==='fired'?'Reminder due':'Reminder set');
        if(ft?.picked_up)facts.push('Picked up: '+ft.picked_up);
        else if(ft?.approved_replacement)facts.push('Approved replacement: '+ft.approved_replacement.name);
        const proposal=ft?.replacement;
        if(proposal)facts.push(({pending:'Waiting for owner · '+proposal.suggestion,use:'Replacement approved for '+proposal.original,look:'Keep looking for '+proposal.original,skip:'Owner skipped this item'})[proposal.decision]);
        if(facts.length){const meta=el('small');for(const fact of facts)if(fact)meta.append(el('span',fact));row.append(meta);}
      }
      if(listData.next_cursor)host.append(button('Load more list items',()=>refresh(true,true)));
      footer();
    }
    function addForm(d){
      d.append(el('small','Adding to '+listData.name));
        const form=el('form'),label=el('label','New shared item'),input=el('input');input.type='text';input.autofocus=true;input.required=true;input.maxLength=180;input.setAttribute('aria-label','New shared item');input.value=drafts.get(selected)||'';input.addEventListener('input',()=>drafts.set(selected,input.value));label.append(input);form.append(label);
        const dictate=button('🎤 Dictate item',()=>{
          if(voice){stopVoice();return;}const prefix=input.value.trim();dictate.textContent='Stop dictation';
          voice=window.VP3TaskDictationV1?.capture({current:()=>visible()&&form.isConnected,onText:text=>{input.value=(prefix?prefix+' ':'')+text;drafts.set(selected,input.value);},onStatus:status,onEnd:()=>{voice=null;dictate.textContent='🎤 Dictate item';}});
          if(voice&&!voice.active)voice=null;
        });dictate.className='secondary';form.append(dictate);const add=el('button','Add shared item');add.type='submit';form.append(add);form.addEventListener('submit',e=>{e.preventDefault();void mutate('task_list_add',{title:input.value,list_revision:listData.revision});});d.append(form);
    }
    function checkoutGroup(item){
      const ft=item.followthrough;
      if(item.status==='completed')return 'Picked up';
      if(item.status==='cancelled')return 'Skipped';
      if(ft?.replacement?.decision==='pending')return 'Waiting for an answer';
      if(ft?.replacement?.pickup_message)return 'Ready for pickup';
      if(ft?.assignment==='another_phone')return 'With another shopper';
      if(!ft||ft.assignment==='unassigned')return 'Unclaimed';
      if(ft.assignment==='unavailable'||ft.response==='blocked')return 'Needs attention';
      return 'On this phone';
    }
    function renderCheckout(){
      host.append(el('h3','Review before checkout'));
      const groups=new Map();
      for(const item of listData.items){
        const key=checkoutGroup(item);
        if(!groups.has(key))groups.set(key,[]);
        groups.get(key).push(item);
      }
      if(!groups.size)host.append(el('p','This list is empty.'));
      for(const key of ['Waiting for an answer','Ready for pickup','On this phone','Needs attention','Unclaimed','With another shopper','Picked up','Skipped']){
        const items=groups.get(key);
        if(!items)continue;
        const section=el('details'),summary=el('summary',key+' ('+items.length+')');
        section.className='phone-checkout-group';section.open=openGroups.has(key);
        section.append(summary);
        section.addEventListener('toggle',()=>{
          if(section.isConnected){if(section.open)openGroups.add(key);else openGroups.delete(key);}
        });
        for(const item of items){
          const row=el('article'),ft=item.followthrough,proposal=ft?.replacement;
          row.append(el('strong',ft?.picked_up||item.title));
          if(ft?.claimed_by)row.append(el('p',ft.assignment==='this_phone'?'Claimed by you':'Claimed by '+ft.claimed_by));
          if(proposal?.decision==='pending')row.append(el('p','Asked about '+proposal.suggestion));
          if(proposal?.decision==='look')row.append(el('p','Keep looking for '+proposal.original));
          if(proposal?.decision==='use')row.append(el('p','Approved for '+proposal.original));
          if(['Ready for pickup','On this phone'].includes(key)&&ft.can_respond&&ft.response==='accepted'){
            const base={task_id:item.id,task_revision:item.revision,assignment_revision:ft.assignment_revision};
            const confirm=(label,fields)=>row.append(button(label,()=>mutate('task_list_reply',{...base,...fields})));
            if(proposal?.pickup_message)confirm('Mark picked up',{choice:'pickup_decision',decision_message:proposal.pickup_message});
            else {
              confirm('Mark picked up',{choice:'done'});
              if(ft.approved_replacement)confirm('Picked up '+ft.approved_replacement.name,{choice:'pickup',preference_version:ft.approved_replacement.version});
            }
          }else if(!['Picked up','Skipped'].includes(key))row.append(button('View item',()=>openNotification(selected,item.id)));
          section.append(row);
        }
        host.append(section);
      }
      host.append(el('p','Finishing your stop leaves unfinished items and claims on the shared list.'),button('Back to list',()=>showView('all')),button('Finish my stop',async()=>{
        if(saving)return;
        if(listData.can_check){
          if(typeof listData.after_stop!=='string'){status('Run Database Upgrade to enable shopping trip recaps.');return;}
          return mutate('task_list_finish',{after_stop:listData.after_stop});
        }
        remember('');clear();
        if(await refresh(true))status('Stop finished on this phone. Unfinished items stay on the shared list.');
      }));
    }
    function photoImage(src,alt){
      const img=el('img');img.alt=alt;img.src=src;img.style.maxWidth='100%';img.style.maxHeight='22rem';return img;
    }
    function photoControls(form,key,send){
      const preview=el('div'),hint=el('span');hint.role='status';
      const show=()=>{
        const value=drafts.get(key);preview.replaceChildren();
        if(value)preview.append(photoImage('data:image/jpeg;base64,'+value,'Replacement photo preview'),
          button('Remove photo',()=>{drafts.delete(key);show();}));
      };
      for(const capture of [true,false]){
        const input=el('input');input.type='file';input.accept='image/*';input.hidden=true;
        if(capture)input.setAttribute('capture','environment');
        const pick=button(capture?'Take photo':'Choose photo',()=>{photoPicker=input;input.click();});
        input.addEventListener('cancel',()=>{if(photoPicker===input)photoPicker=null;});
        input.addEventListener('change',async()=>{
          const file=input.files[0];input.value='';if(!file){photoPicker=null;return;}
          photoPicker=input;send.disabled=true;hint.textContent='Preparing photo…';
          const url=URL.createObjectURL(file);
          try{
            const img=new Image();img.src=url;await img.decode();
            const scale=Math.min(1,1280/Math.max(img.naturalWidth,img.naturalHeight));
            const canvas=document.createElement('canvas');canvas.width=Math.max(1,Math.round(img.naturalWidth*scale));canvas.height=Math.max(1,Math.round(img.naturalHeight*scale));
            let encoded;
            for(;;){
              const ctx=canvas.getContext('2d');ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(img,0,0,canvas.width,canvas.height);
              encoded=canvas.toDataURL('image/jpeg',0.82).split(',')[1];
              if(encoded&&encoded.length<=262144)break;
              if(Math.max(canvas.width,canvas.height)<=320)throw Error();
              canvas.width=Math.max(1,Math.round(canvas.width*0.75));canvas.height=Math.max(1,Math.round(canvas.height*0.75));
            }
            if(form.isConnected&&photoPicker===input){drafts.set(key,encoded);show();hint.textContent='';}
          }catch{if(form.isConnected)hint.textContent='Could not read this image. Choose another photo.';}
          finally{URL.revokeObjectURL(url);if(photoPicker===input)photoPicker=null;send.disabled=false;}
        });
        form.append(pick,input);
      }
      form.append(preview,hint);show();
    }
    function renderFollowthrough(row,item){
      const ft=item.followthrough,closed=['completed','cancelled'].includes(item.status),base={task_id:item.id,task_revision:item.revision,assignment_revision:ft.assignment_revision};
      const names={unassigned:'Available to claim',this_phone:'Assigned to this phone',another_phone:'Assigned to another phone',unavailable:'Assigned phone unavailable — ask the owner to reassign'};
      const claimLabel=ft.claimed_by&&(ft.assignment==='this_phone'?'Claimed by you':'Claimed by '+ft.claimed_by);
      const response=['unassigned','assigned'].includes(ft.response)?'':' · '+ft.response.replaceAll('_',' ');
      row.append(el('p',claimLabel||names[ft.assignment]+response));
      if(!closed&&ft.reminder&&ft.reminder.state!=='cancelled')row.append(el('p',(ft.reminder.state==='fired'?'Reminder due: ':'Your phone reminder: ')+new Date(ft.reminder.wake_epoch*1000).toLocaleString(undefined,{timeZone:ft.reminder.timezone})+' · '+ft.reminder.timezone));
      if(ft.picked_up)row.append(el('p','Picked up: '+ft.picked_up));
      else if(!closed&&ft.approved_replacement)row.append(el('p','Approved replacement: '+ft.approved_replacement.name));
      const proposal=ft.replacement;
      if(proposal){
        const labels={pending:'Waiting for owner · '+proposal.suggestion,use:'Replacement approved for '+proposal.original,look:'Keep looking for '+proposal.original,skip:'Owner skipped this item'};
        row.append(el('p',labels[proposal.decision]));
        if(proposal.photo_message){
          const sharedRef=selected;
          const viewPhoto=button('View your photo',async()=>{
            viewPhoto.disabled=true;
            try{
              const data=await request('task_list_read',{...fields(),share_ref:sharedRef,photo_message:proposal.photo_message});
              if(visible()&&row.isConnected&&selected===sharedRef)viewPhoto.replaceWith(photoImage(data.photo,'Submitted replacement photo'));
            }catch{if(row.isConnected){status('Photo unavailable.');viewPhoto.disabled=false;}}
          });row.append(viewPhoto);
        }
      }
      if(!ft.can_respond||closed)return;
      const actions=el('div');actions.className='phone-shared-list-actions';
      const reply=(choice,text='')=>mutate('task_list_reply',{...base,choice,text});
      if(ft.response!=='accepted'||ft.assignment!=='this_phone')actions.append(button('I’ll get this',()=>reply('claim')));
      else {
        if(proposal?.pickup_message)actions.append(button('Mark picked up',()=>mutate('task_list_reply',{
          ...base,choice:'pickup_decision',decision_message:proposal.pickup_message
        })));
        if(ft.approved_replacement)actions.append(button('Got the replacement',()=>mutate('task_list_reply',{
          ...base,choice:'pickup',preference_version:ft.approved_replacement.version
        })));
        actions.append(button('Release claim',()=>reply('release')));
        if(listData.replacements_enabled&&proposal?.decision!=='pending'){
          const details=el('details'),summary=el('summary','Can’t find it'),form=el('form');
          const label=el('label','Suggest a replacement'),field=el('textarea'),key=selected+':replacement:'+item.id;
          field.required=true;field.maxLength=180;field.value=drafts.get(key)||'';details.open=drafts.has(key)||drafts.has(key+':photo');
          field.addEventListener('input',()=>drafts.set(key,field.value));label.append(field);
          const mic=button('Dictate replacement',()=>{
            if(voice){stopVoice();return;}
            voice=window.VP3TaskDictationV1?.capture({current:()=>visible()&&form.isConnected,
              onText:value=>{field.value=value;drafts.set(key,value);},onStatus:status});
            if(voice&&!voice.active)voice=null;
          });
          const send=el('button','Ask owner');send.type='submit';form.append(label,mic);if(listData.photo_enabled)photoControls(form,key+':photo',send);form.append(send);
          form.addEventListener('submit',event=>{event.preventDefault();if(!send.disabled&&field.value.trim()){
            const photo=drafts.get(key+':photo');void mutate('task_list_reply',{...base,choice:'replacement',text:field.value.trim(),...(photo?{photo}:{})});
          }});
          details.append(summary,form);row.append(details);
        }
      }
      actions.append(button('Done',()=>reply('done')),button('Blocked',()=>reply('blocked')));row.append(actions);
      const reminder=el('div'),days=el('select');days.setAttribute('aria-label','Days until phone reminder for '+item.title);
      for(let d=1;d<=30;d++){const o=el('option',String(d));o.value=String(d);days.append(o);}
      reminder.className='phone-shared-list-actions';const unit=el('span','day');
      days.addEventListener('change',()=>{unit.textContent=days.value==='1'?'day':'days';});
      reminder.append(button('Remind me in',()=>mutate('task_list_remind',{...base,days:Number(days.value),timezone:Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC'})),days,unit);
      if(ft.reminder&&ft.reminder.state!=='cancelled')reminder.append(button('Cancel my reminder',()=>mutate('task_list_reminder_cancel',base)));row.append(reminder);
      const form=el('form'),label=el('label','Reply about '+item.title),text=el('textarea'),key=selected+':reply:'+item.id;text.maxLength=500;text.required=true;text.setAttribute('aria-label','Reply about '+item.title);text.value=drafts.get(key)||'';text.addEventListener('input',()=>drafts.set(key,text.value));label.append(text);form.append(label);
      const mic=button('🎤 Voice reply',()=>{
        if(voice){stopVoice();return;}mic.textContent='Stop voice reply';
        voice=window.VP3TaskDictationV1?.capture({current:()=>visible()&&form.isConnected,onText:(value,final)=>{
          text.value=value;drafts.set(key,value);if(!final)return;
          const command=value.trim().toLowerCase().replace(/[.!?]+$/,'');
          if(/^(?:i[’']?ll (?:handle it|get this)|i will (?:handle it|get this)|claim|i[’']?ve got it)$/.test(command))void reply('claim');
          else if(command==='release claim'&&ft.assignment==='this_phone'&&ft.response==='accepted')void reply('release');
          else if(/^(?:done|complete|completed)$/.test(command))void reply('done');
          else if(/^blocked(?: because .+)?$/.test(command))void reply('blocked',value.replace(/^blocked(?: because)?\s*/i,''));
          else {const match=command.match(/^remind me(?: in)? ([0-9]{1,2}) days?$/);if(match&&Number(match[1])>=1&&Number(match[1])<=30)void mutate('task_list_remind',{...base,days:Number(match[1]),timezone:Intl.DateTimeFormat().resolvedOptions().timeZone||'UTC'});else status('Voice reply is ready. Review it and choose Send reply.');}
        },onStatus:status,onEnd:()=>{voice=null;mic.textContent='🎤 Voice reply';}});if(voice&&!voice.active)voice=null;
      });
      mic.className='secondary';
      form.append(mic,el('small','Say “I’ll get this”, “Release claim”, “Done”, “Blocked”, or “Remind me in 3 days” to save that response. Other speech stays here for review.'));
      const send=el('button','Send reply');send.type='submit';form.append(send);form.addEventListener('submit',event=>{event.preventDefault();void reply('reply',text.value);});row.append(form);
    }
    const timer=setInterval(()=>{if(!dialog&&!host.querySelector('input:focus,textarea:focus,select:focus')&&(selected||lists.length<=20))void refresh(view==='checkout');},15000);
    const tab=document.getElementById('phone-lists')?null:document.getElementById('phone-tab-requests');const open=()=>{if(enabled&&!saving){stopVoice();if(!selected)selected=lastList();frame();status('Checking current list access…');void refresh(true);}};tab?.addEventListener('click',open);
    const navigation=event=>{if(event.target.closest?.('[role="tab"]'))queueMicrotask(()=>{if(!visible()){closeDialog();stopVoice();}});};
    document.addEventListener('click',navigation);document.addEventListener('keydown',navigation);
    const visibility=()=>{if(photoPicker?.isConnected)return;if(document.hidden){++serial;loading=false;stopVoice();frame();}else void refresh(true);};document.addEventListener('visibilitychange',visibility);
    const focus=()=>{if(view==='checkout')void refresh(true);};window.addEventListener('focus',focus);
    const dispose=event=>{if(event.persisted)return;clearInterval(timer);window.removeEventListener('focus',focus);tab?.removeEventListener('click',open);document.removeEventListener('visibilitychange',visibility);document.removeEventListener('click',navigation);document.removeEventListener('keydown',navigation);clear();};window.addEventListener('pagehide',dispose);
    async function openNotification(ref,taskId=0){
      if(!visible()||typeof ref!=='string'||!/^[a-f0-9]{32}$/.test(ref))return false;
      if(saving){status('Finish the current save before opening another item.');return false;}
      stopVoice();++serial;loading=false;selected=ref;view='all';listData=null;frame();
      if(!await refresh(true,false,Number(taskId)))return false;
      if(!taskId)return true;
      const row=host.querySelector('[data-shared-task="'+Number(taskId)+'"]');
      if(!row){status('This item is no longer on the shared list.');return false;}
      row.tabIndex=-1;row.focus({preventScroll:true});row.scrollIntoView({block:'nearest'});return true;
    }
    return {open,openNotification,lastList,bind(d,active){const nextIdentity=d?.status==='approved'?[d.id,d.generation].join(':'):'';const nextEnabled=!!active&&!!nextIdentity;const changed=identity!==nextIdentity||enabled!==nextEnabled;if(changed)clear();identity=nextIdentity;if(changed&&nextEnabled)selected=lastList();device=d;enabled=nextEnabled;host.hidden=!enabled;if(enabled){if(!host.children.length){frame();status('Open Lists to read shared lists.');}void refresh();}}};
  };
})();
