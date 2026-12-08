(() => {
  'use strict';
  const name='vp3-offline-shopping:'+new URL('phone-location.php',location.href).pathname;
  let database,sessionEpoch=0;
  function open(){
    if(!database)database=new Promise((resolve,reject)=>{
      const req=indexedDB.open(name,1);
      req.onupgradeneeded=()=>req.result.createObjectStore('shopping');
      req.onsuccess=()=>resolve(req.result);
      req.onerror=()=>reject(req.error);
    }).catch(error=>{database=null;throw error;});
    return database;
  }
  // Read, compare and update in one transaction so two open tabs keep the same pickup receipt.
  async function state(change){
    const db=await open();
    return new Promise((resolve,reject)=>{
      const tx=db.transaction('shopping',change?'readwrite':'readonly');
      const store=tx.objectStore('shopping'),read=store.get('list');let value,error;
      read.onsuccess=()=>{
        try{
          value=read.result;
          if(change){value=change(value);if(value)store.put(value,'list');else store.delete('list');}
        }catch(e){error=e;tx.abort();}
      };
      tx.oncomplete=()=>resolve(value);
      tx.onabort=()=>reject(error||tx.error||Error('Shopping changes could not be saved on this phone.'));
    });
  }
  const root=()=>new URL('phone-location.php',location.href);
  const same=(a,b)=>a&&b&&a.id===b.id&&a.generation===b.generation;
  const matches=(a,b)=>same(a,b)&&a.ref===b.ref;
  async function api(action,data){
    const response=await fetch(new URL('api/phone-location-v1.php',root()),{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
      headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action,...data})});
    const result=await response.json();
    if(!response.ok||!result.ok)throw Object.assign(Error(result.error||'Reconnect and try again.'),{status:response.status});
    return result;
  }
  function project(d,list){
    return {id:d.id,generation:d.generation,ref:list.ref,name:list.name,items:list.items.map(i=>{
      const ft=i.followthrough,closed=['completed','cancelled'].includes(i.status);
      const action=!closed&&list.can_check&&ft?.can_respond&&ft.assignment==='this_phone'&&ft.response==='accepted'&&ft.replacement?.decision!=='pending'
        ? {...(typeof list.after_stop==='string'?{after_stop:list.after_stop}:{}),device_id:d.id,generation:d.generation,share_ref:list.ref,share_revision:list.share_revision,task_id:i.id,task_revision:i.revision,
            assignment_revision:ft.assignment_revision,...(ft.replacement?.pickup_message?{choice:'pickup_decision',decision_message:ft.replacement.pickup_message}:{choice:'done'})}:null;
      const substitute=action&&ft.approved_replacement&&!ft.replacement?.pickup_message?{title:ft.approved_replacement.name,body:{...action,choice:'pickup',preference_version:ft.approved_replacement.version}}:null;
      const label=closed?(i.status==='completed'?'Picked up':'Skipped'):ft?.assignment==='another_phone'?(ft.claimed_by?'Claimed by '+ft.claimed_by:'Assigned to another phone'):
        ft?.replacement?.decision==='pending'?'Waiting for owner':action?'Claimed by you':'Open';
      return {id:i.id,title:i.title,label,action,substitute};
    })};
  }
  const fields=s=>({device_id:s.id,generation:s.generation,share_ref:s.ref,view:'checkout'});
  async function save(d,ref){
    const epoch=sessionEpoch;
    const registration=await navigator.serviceWorker?.getRegistration(root().href);
    if(!registration?.active)throw Error('Offline setup is still loading. Reopen the companion and try again.');
    const data=await api('task_list_read',fields({...d,ref})),snapshot=project(d,data.list);
    await state(old=>{
      if(epoch!==sessionEpoch)throw Error('The phone connection changed. Reopen the list.');
      if(old&&!matches(old,snapshot)&&old.pending.length)throw Error('Sync the pending pickups on your saved list first.');
      return {...snapshot,pending:matches(old,snapshot)?old.pending:[],notes:matches(old,snapshot)?old.notes:[]};
    });
  }
  const invalid=error=>[401,403,404,419].includes(error.status);
  let syncing;
  async function reconcile(){
    const start=await state();
    if(!start)return;
    const update=fn=>state(current=>matches(current,start)?fn(current):current);
    const refresh=async()=>{
      const result=await api('task_list_read',fields(start));
      const fresh=project(start,result.list);
      await update(s=>({...s,...fresh}));return fresh;
    };
    try{
      const {device}=await api('status',{});
      if(!same(start,device)||device.status!=='approved'){await update(()=>null);return;}
      await refresh();
      for(const entry of start.pending){
        if(!(await state())?.pending.some(e=>e.body.request_id===entry.body.request_id))continue;
        let note;
        try{
          await api('task_list_reply',entry.body);
          note=entry.title+' · Pickup confirmed.';
        }catch(error){
          if(![403,404,409].includes(error.status))throw error;
          const current=(await refresh()).items.find(i=>i.id===entry.body.task_id);
          note=entry.title+' · '+(current?current.label==='Assigned to another phone'?'Reassigned to another phone.':current.label+'. Review the current item.':'Item removed from this list.');
        }
        await update(s=>!s.pending.some(e=>e.body.request_id===entry.body.request_id)?s:({...s,pending:s.pending.filter(e=>e.body.request_id!==entry.body.request_id),notes:[...s.notes,note].slice(-20)}));
      }
      if(start.pending.length)await refresh();
    }catch(error){
      if(invalid(error)){await update(()=>null);return;}
      throw error;
    }
  }
  function sync(){return syncing||=reconcile().finally(()=>{syncing=null;});}
  const clear=()=>{sessionEpoch++;return state(()=>null);};
  window.VP3OfflineShopping={save,clear,sync,state};
  const panel=document.getElementById('offline-shopping');
  if(!panel)return;
  const items=document.getElementById('offline-items'),feedback=document.getElementById('offline-status');
  const el=(tag,text)=>Object.assign(document.createElement(tag),{textContent:text});
  const rendered=new Map(),notes=el('div','');
  items.before(notes);
  let renderVersion=0;
  async function display(){
    const version=++renderVersion,s=await state();
    if(version!==renderVersion)return;
    document.getElementById('offline-name').textContent=s?.name||'Offline shopping';
    if(!s){feedback.textContent='No shopping list is saved on this phone.';rendered.clear();items.replaceChildren();notes.replaceChildren();return;}
    feedback.textContent=(navigator.onLine?'':'Offline · ')+s.pending.length+' waiting to sync';
    notes.replaceChildren(...s.notes.map(note=>el('p',note)));
    const visible=new Set(s.items.map(item=>item.id));
    for(const [id,existing] of rendered){
      if(!visible.has(id)){existing.row.remove();rendered.delete(id);}
    }
    for(const [index,item] of s.items.entries()){
      const queued=s.pending.find(q=>q.body.task_id===item.id);
      const signature=JSON.stringify([s.id,s.ref,s.generation,item,queued?.body.request_id]);
      const old=rendered.get(item.id);
      // Keep other pickup buttons mounted while the previous IndexedDB write is acknowledged.
      if(old?.signature===signature){
        if(items.children[index]!==old.row)items.insertBefore(old.row,items.children[index]||null);
        continue;
      }
      const row=el('article','');
      row.append(el('strong',item.title),el('span',queued?'Waiting to sync':item.label));
      function control(text,body,title){
        const button=el('button',text);button.onclick=async()=>{
          button.disabled=true;
          try{
            await state(current=>{
              if(!matches(current,s))throw Error('The saved list changed. Reopen it.');
              if(current.pending.some(e=>e.body.task_id===item.id))return current;
              const live=current.items.find(i=>i.id===item.id);
              if(!live||![live.action,live.substitute?.body].some(v=>JSON.stringify(v)===JSON.stringify(body)))throw Error('This item changed. Review it again.');
              return {...current,pending:[...current.pending,{title,body:{...body,request_id:crypto.randomUUID()}}]};
            });
            await display();if(navigator.onLine)await check();
          }catch(e){feedback.textContent=e.message;button.disabled=false;}
        };row.append(button);
      }
      if(item.action&&!queued){control('Mark picked up',item.action,item.title);if(item.substitute)control('Picked up '+item.substitute.title,item.substitute.body,item.substitute.title);}
      old?.row.remove();
      items.insertBefore(row,items.children[index]||null);
      rendered.set(item.id,{row,signature});
    }
  }
  async function check(){
    try{if(navigator.onLine)await sync();await display();}
    catch{try{await display();}catch{feedback.textContent='Storage is unavailable on this phone.';return;}feedback.textContent+=' · Could not confirm with VP3. Retry when connected.';}
  }
  document.getElementById('offline-refresh').onclick=check;
  document.getElementById('offline-forget').onclick=async()=>{
    if(confirm('Remove the saved list and any unsynced pickups from this phone?')){await clear();await display();}
  };
  window.addEventListener('online',check);window.addEventListener('offline',display);
  window.addEventListener('pageshow',check);document.addEventListener('visibilitychange',()=>{if(!document.hidden)void check();});
})();
