(() => {
  'use strict';
  window.VP3PhoneTaskListsV3 = ({request}) => {
    const host=document.getElementById('phone-shared-task-lists');if(!host)return null;
    const el=(tag,text='')=>{const n=document.createElement(tag);n.textContent=text;return n;};
    const button=(text,fn)=>{const n=el('button',text);n.type='button';n.addEventListener('click',fn);return n;};
    let device=null,enabled=false,identity='',serial=0,loading=false,saving=false,selected='',lists=[],listData=null,next=null,voice=null,last=0;
    const intents=new Map(),drafts=new Map();
    const visible=()=>enabled&&device?.status==='approved'&&!document.hidden&&!document.getElementById('phone-requests')?.hidden;
    const fields=()=>({device_id:device.id,generation:device.generation});
    function stopVoice(){voice?.cancel();voice=null;}
    function status(text){const n=host.querySelector('[role=status]');if(n)n.textContent=text;}
    function clear(){++serial;loading=false;stopVoice();selected='';lists=[];listData=null;next=null;last=0;intents.clear();drafts.clear();host.removeAttribute('aria-busy');host.replaceChildren();}
    function frame(){host.removeAttribute('aria-busy');host.replaceChildren(el('h2','Shared lists'));const p=el('p');p.role='status';host.append(p);}
    function errorMessage(error,writing=false){return [401,403,404,419].includes(error.status)?'List access changed. Refresh this phone to check its current shares.':error.status===409?'This list or its permissions changed. Refresh before trying again.':writing?'The change could not be confirmed. Retry the same action or refresh to read the saved list.':'Shared lists could not be read. Use Refresh shared lists to try again.';}
    async function refresh(force=false,more=false){
      if(force)stopVoice();
      if(!visible()||loading||saving||voice||(!force&&Date.now()-last<14000))return;
      loading=true;last=Date.now();const token=++serial,ref=selected;status('Refreshing shared lists…');
      try{
        const data=await request(ref?'task_list_read':'task_lists',{...fields(),...(ref?{share_ref:ref,cursor:more?(listData?.next_cursor||0):0}:{cursor:more?(next||''):''})});
        if(token!==serial||!visible())return;
        if(ref){if(more&&listData)data.list.items=[...new Map([...listData.items,...data.list.items].map(i=>[i.id,i])).values()];listData=data.list;}
        else{lists=more?[...new Map([...lists,...data.lists].map(i=>[i.ref,i])).values()]:data.lists;next=data.next_cursor;}
        render();status('');
      }catch(error){if(token!==serial||!visible())return;stopVoice();if([401,403,404,419].includes(error.status)){selected='';lists=[];listData=null;drafts.clear();intents.clear();}frame();host.append(button('Refresh shared lists',()=>refresh(true)));status(errorMessage(error));}
      finally{if(token===serial)loading=false;}
    }
    async function mutate(action,payload){
      if(!visible()||saving||loading||!listData)return;
      saving=true;stopVoice();const token=++serial,ref=selected;
      const base={...fields(),share_ref:ref,share_revision:listData.share_revision,...payload},signature=JSON.stringify([action,base]);
      if(!intents.has(signature))intents.set(signature,crypto.randomUUID());status('Saving…');host.setAttribute('aria-busy','true');
      const disabled=[...host.querySelectorAll('button,input')].map(n=>[n,n.disabled]);disabled.forEach(([n])=>n.disabled=true);
      try{
        const data=await request(action,{...base,request_id:intents.get(signature)});if(token!==serial||!visible())return;
        intents.delete(signature);if(action==='task_list_add')drafts.delete(ref);listData=data.list;render();status(data.message||'Saved.');
      }catch(error){if(token!==serial||!visible())return;if([401,403,404,419].includes(error.status)){selected='';lists=[];listData=null;drafts.clear();intents.clear();frame();host.append(button('Refresh shared lists',()=>refresh(true)));}status(errorMessage(error,true));}
      finally{saving=false;if(token===serial){host.removeAttribute('aria-busy');disabled.forEach(([n,was])=>{if(n.isConnected)n.disabled=was;});}}
    }
    function render(){
      stopVoice();frame();const controls=el('div');controls.className='phone-shared-list-actions';host.append(controls);
      if(selected)controls.append(button('All shared lists',()=>{stopVoice();selected='';listData=null;void refresh(true);}));
      controls.append(button('Refresh shared lists',()=>refresh(true)));
      if(!selected){
        if(!lists.length)host.append(el('p','No lists have been shared with this phone.'));
        for(const r of lists){const row=el('article');row.append(el('strong',r.name),el('p',r.can_check?(r.can_add?'Can check off and add items':'Can check off items'):(r.can_add?'Can add items':'View only')),button('Open '+r.name,()=>{selected=r.ref;listData=null;void refresh(true);}));host.append(row);}
        if(next)host.append(button('Load more shared lists',()=>refresh(true,true)));return;
      }
      if(!listData)return;host.append(el('h3',listData.name),el('p',listData.can_check?(listData.can_add?'You can check off and add items.':'You can check off items.'):(listData.can_add?'You can add items.':'View only.')));
      if(!listData.items.length)host.append(el('p','No visible items on this page.'));
      for(const item of listData.items){
        const row=el('article'),label=el('label'),input=el('input');input.type='checkbox';input.setAttribute('aria-label','Complete '+item.title);input.checked=['completed','cancelled'].includes(item.status);input.disabled=!listData.can_check;
        input.addEventListener('change',()=>{const done=input.checked;input.checked=['completed','cancelled'].includes(item.status);void mutate('task_list_check',{task_id:item.id,task_revision:item.revision,done});});
        label.append(input,el('span',item.title));row.append(label,el('small',item.status.replaceAll('_',' ')+' · Priority '+item.priority_rating+(item.due_at?' · Due '+item.due_at:'')));host.append(row);
      }
      if(listData.next_cursor)host.append(button('Load more list items',()=>refresh(true,true)));
      if(listData.can_add){
        const form=el('form'),label=el('label','New shared item'),input=el('input');input.type='text';input.required=true;input.maxLength=180;input.setAttribute('aria-label','New shared item');input.value=drafts.get(selected)||'';input.addEventListener('input',()=>drafts.set(selected,input.value));label.append(input);form.append(label);
        const dictate=button('🎤 Dictate item',()=>{
          if(voice){stopVoice();return;}const prefix=input.value.trim();dictate.textContent='Stop dictation';
          voice=window.VP3TaskDictationV1?.capture({current:()=>visible()&&form.isConnected,onText:text=>{input.value=(prefix?prefix+' ':'')+text;drafts.set(selected,input.value);},onStatus:status,onEnd:()=>{voice=null;dictate.textContent='🎤 Dictate item';}});
          if(voice&&!voice.active)voice=null;
        });form.append(dictate);const add=el('button','Add shared item');add.type='submit';form.append(add);form.addEventListener('submit',e=>{e.preventDefault();void mutate('task_list_add',{title:input.value,list_revision:listData.revision});});host.append(form);
      }
    }
    const timer=setInterval(()=>{if(!host.querySelector('input:focus')&&(selected?(listData?.items.length||0)<=50:lists.length<=20))void refresh();},15000);
    const tab=document.getElementById('phone-tab-requests');const open=()=>{if(enabled){stopVoice();frame();status('Checking current list access…');setTimeout(()=>void refresh(true),0);}};tab?.addEventListener('click',open);
    const navigation=event=>{if(event.target.closest?.('[role="tab"]'))queueMicrotask(()=>{if(!visible())stopVoice();});};
    document.addEventListener('click',navigation);document.addEventListener('keydown',navigation);
    const visibility=()=>{if(document.hidden){++serial;loading=false;stopVoice();frame();}else void refresh(true);};document.addEventListener('visibilitychange',visibility);
    const dispose=()=>{clearInterval(timer);tab?.removeEventListener('click',open);document.removeEventListener('visibilitychange',visibility);document.removeEventListener('click',navigation);document.removeEventListener('keydown',navigation);clear();};window.addEventListener('pagehide',dispose,{once:true});
    return {bind(d,active){const nextIdentity=d?.status==='approved'?[d.id,d.generation].join(':'):'';const nextEnabled=!!active&&!!nextIdentity;if(identity!==nextIdentity||enabled!==nextEnabled)clear();identity=nextIdentity;device=d;enabled=nextEnabled;host.hidden=!enabled;if(enabled){if(!host.children.length){frame();status('Open Requests to read shared lists.');}void refresh();}}};
  };
})();
