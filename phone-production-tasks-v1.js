(() => {
  'use strict';
  window.VP3PhoneProductionTasksV1=({request,submission,openEditor})=>{
    const hosts=['phone-production-tasks','phone-production-requests'].map(id=>document.getElementById(id)).filter(Boolean);if(!hosts.length)return null;
    const make=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    const labels={assigned:'Assigned',accepted:'Accepted',submitted:'Submitted · awaiting approval',completed:'Completed · approved',declined:'Declined',cancelled:'Cancelled',retake_requested:'Retake requested',retake_expired:'Retake expired',media_unavailable:'Submitted media unavailable'};
    let device=null,enabled=false,scope='',serial=0,busy=false,last=0,rows=[],key='',focus='',cursor='',next='';const notes=new Map(),intents=new Map();
    const visible=()=>enabled&&!document.hidden&&navigator.onLine!==false;
    const available=()=>visible()&&hosts.some(h=>!h.closest('[role="tabpanel"]')?.hidden);
    const fields=()=>({device_id:device.id,generation:device.generation});
    async function refresh(force=false){if(!available()||busy||!force&&Date.now()-last<15000)return;const s=serial,d=fields();busy=true;last=Date.now();
      try{const data=await request('production_tasks',{...d,...(cursor?{before:cursor}:{})});if(s!==serial||!visible())return;rows=data.tasks||[];next=data.next||'';
        if(focus&&!rows.some(t=>t.id===focus)){const exact=await request('production_task_read',{...d,task_id:focus});if(s!==serial||!visible())return;rows=[exact.task,...rows];}
        const fingerprint=JSON.stringify(rows);if(fingerprint!==key){key=fingerprint;render();}
        if(focus){const card=hosts[0].querySelector('[data-production-task="'+focus+'"]');if(card){card.tabIndex=-1;card.focus();card.scrollIntoView({block:'nearest'});focus='';}}
      }catch(e){if(s===serial){key='';rows=[];for(const h of hosts){h.replaceChildren(make('p',e.message||'Could not read capture assignments.'));const b=make('button','Refresh assignments');b.type='button';b.onclick=()=>void refresh(true);h.append(b);}}}finally{if(s===serial)busy=false;}}
    async function respond(row,action,note,status){const s=serial,signature=JSON.stringify([row.id,row.revision,action,note]);if(!intents.has(signature))intents.set(signature,crypto.randomUUID().replaceAll('-',''));
      try{await request(action,{...fields(),task_id:row.id,expected_revision:row.revision,note,operation_id:intents.get(signature)});if(s!==serial)return;intents.delete(signature);notes.delete(row.id);await refresh(true);}
      catch(e){if(s===serial)status.textContent=e.message||'Response unconfirmed. Retry this same response.';}}
    function render(){hosts.forEach((host,index)=>{host.replaceChildren(make('h2','Production assignments'));const items=index===0?rows:rows.filter(t=>!['completed','cancelled'].includes(t.state));const refreshButton=make('button','Refresh assignments');refreshButton.type='button';refreshButton.onclick=()=>void refresh(true);host.append(refreshButton);if(cursor){const recent=make('button','Recent assignments');recent.type='button';recent.onclick=()=>{cursor='';key='';void refresh(true);};host.append(recent);}if(next){const older=make('button','Older assignments');older.type='button';older.onclick=()=>{cursor=next;key='';void refresh(true);};host.append(older);}
      if(!items.length)host.append(make('p',index===0?'No capture assignments for this phone.':'No unfinished capture assignments.'));
      for(const row of items){if(!/^[a-f0-9]{32}$/.test(row.id))continue;const card=make('article');card.dataset.productionTask=row.id;card.append(make('strong',row.title),make('small',row.production_title+(row.story_title?' · '+row.story_title:'')),make('p',row.instructions),make('p',labels[row.state]||row.state));if(row.due_epoch)card.append(make('p',(row.overdue?'Overdue · ':'Due · ')+new Date(row.due_epoch*1000).toLocaleString()));
        if(row.owner_reply)card.append(make('p','Owner reply: '+row.owner_reply));
        const status=make('p');status.role='status';card.append(status);if(!row.available&&!['completed','cancelled','declined'].includes(row.state))card.append(make('p','This assignment is no longer available for capture. Ask the owner for a new assignment.'));
        const controls=make('div');controls.className='phone-media-review-actions';card.append(controls);
        if(row.available&&['assigned','accepted'].includes(row.state)){const label=make('label','Question or reason for declining'),note=make('textarea');note.maxLength=1000;note.value=notes.get(row.id)||'';note.addEventListener('input',()=>{notes.set(row.id,note.value);for(const other of hosts){if(other===host)continue;const n=other.querySelector('[data-production-task="'+row.id+'"] textarea');if(n)n.value=note.value;}});label.append(note);card.append(label);
          for(const [text,action] of [['Accept assignment','production_accept'],['Ask a question','production_question'],['Decline assignment','production_decline']]){if(action==='production_accept'&&row.state!=='assigned')continue;const b=make('button',text);b.type='button';b.onclick=async()=>{if(!visible())return;const text=action==='production_accept'?'':note.value.trim();if(action!=='production_accept'&&!text){status.textContent='Enter your question or reason first.';note.focus();return;}b.disabled=true;await respond(row,action,text,status);b.disabled=false;};controls.append(b);}
        }
        if(row.available&&row.state==='accepted'){const b=make('button','Capture / choose assigned media');b.type='button';b.onclick=async()=>{if(!visible())return;const s=serial;b.disabled=true;try{const data=await request('production_task_read',{...fields(),task_id:row.id});if(s!==serial||!visible())return;if(!submission?.setAssignment(data.task))throw Error('Finish or discard the current take before opening this assignment.');await openEditor?.();document.getElementById('phone-media-submit')?.scrollIntoView({block:'nearest'});}catch(e){if(s===serial)status.textContent=e.message;}finally{b.disabled=false;}};controls.append(b);}
        if(row.state==='retake_requested')card.append(make('p','Open the existing Media retake requests below for the owner’s new instructions.'));host.append(card);}
    });}
    function clear(){serial++;busy=false;last=0;key='';rows=[];focus=cursor=next='';notes.clear();intents.clear();for(const h of hosts)h.replaceChildren();}
    const timer=setInterval(()=>void refresh(),15000);for(const id of ['phone-tab-editor','phone-tab-requests'])document.getElementById(id)?.addEventListener('click',()=>setTimeout(()=>void refresh(true),0));window.addEventListener('vp3:phone-media-submitted',()=>void refresh(true));
    document.addEventListener('visibilitychange',()=>{if(document.hidden){serial++;busy=false;}else void refresh(true);});window.addEventListener('pagehide',()=>{clearInterval(timer);clear();});
    return {bind(d,active){const next=d?.status==='approved'&&d.editor_access?.enabled?d:null;const value=next?[next.id,next.generation,next.local_media_scope,next.editor_access.revision].join(':'):'';if(value!==scope||enabled!==!!active)clear();scope=value;device=next;enabled=!!active&&!!next;hosts.forEach(h=>h.hidden=!enabled);if(enabled)void refresh();},async openNotification(ref){if(!/^[a-f0-9]{32}$/.test(ref)||!visible())return;cursor='';focus=ref;await openEditor?.();await refresh(true);}};
  };
})();
