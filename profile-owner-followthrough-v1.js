(() => {
  'use strict';
  const contract='vp3.profile-response-followthrough.v1';
  const positive=n=>Number.isSafeInteger(n)&&n>0;
  const nonnegative=n=>Number.isSafeInteger(n)&&n>=0;
  const nullable=n=>n===null||positive(n);
  const zone=()=>{try{return Intl.DateTimeFormat().resolvedOptions().timeZone||'your device timezone';}catch{return 'your device timezone';}};
  const date=ms=>new Intl.DateTimeFormat(undefined,{year:'numeric',month:'short',day:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'shortOffset'}).format(new Date(ms));
  const token=()=>{const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);return Array.from(bytes,n=>n.toString(16).padStart(2,'0')).join('');};
  function node(tag,text=''){const el=document.createElement(tag);el.textContent=text;return el;}
  function localInput(ms){const d=new Date(ms),pad=n=>String(n).padStart(2,'0');return d.getFullYear()+'-'+pad(d.getMonth()+1)+'-'+pad(d.getDate())+'T'+pad(d.getHours())+':'+pad(d.getMinutes());}
  function localEpoch(value){
    if(typeof value!=='string'||!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value))return null;
    const at=new Date(value).getTime();return positive(at)&&localInput(at)===value?at:null;
  }
  function validEnvelope(value,cid){
    if(!value||value.contract!==contract||typeof value.ready!=='boolean'||!positive(value.server_now_ms)||typeof value.truncated!=='boolean'||!Array.isArray(value.items)||value.items.length>20||(!value.ready&&value.items.length))return false;
    const ids=new Set();
    for(const item of value.items){
      if(!item||item.contract!==contract||item.conversation_id!==cid||!['request_id','request_revision','visitor_message_id'].every(k=>positive(item[k]))||!nonnegative(item.revision)
        ||item.status!=='waiting'||typeof item.editable!=='boolean'||typeof item.question_excerpt!=='string'||item.question_excerpt.length>1000
        ||![null,0].includes(item.target_seconds)&&(!Number.isSafeInteger(item.target_seconds)||item.target_seconds<60||item.target_seconds>604800)
        ||!['waiting_since_ms','due_at_ms','remind_at_ms','last_reminded_at_ms'].every(k=>nullable(item[k]))
        ||![true,false,null].includes(item.overdue)||typeof item.reminder_due!=='boolean'||['reminder_fired','reminder_delivery_needed'].some(k=>item[k]!==undefined&&typeof item[k]!=='boolean')||ids.has(item.request_id))return false;
      if(item.target_seconds===null&&item.due_at_ms!==null||item.target_seconds===0&&item.due_at_ms!==null
        ||item.target_seconds>0&&(!positive(item.waiting_since_ms)||item.due_at_ms!==item.waiting_since_ms+item.target_seconds*1000))return false;
      ids.add(item.request_id);
    }
    return true;
  }
  function attach(host,options){
    if(!host||typeof options?.source!=='function')return {refresh(){},destroy(){}};
    let endpoint;try{endpoint=new URL(options.endpoint,window.location.href);if(endpoint.origin!==window.location.origin)throw new Error();}catch{return {refresh(){},destroy(){}};}
    const rows=new Map();let stopped=false,key='',generation=0;
    const section=node('section');section.className='profile-owner-followthrough';section.setAttribute('aria-label','Owner response targets and reminders');
    const heading=node('h4','Response targets and reminders'),zoneText=node('p','Reminder times use '+zone()+'.'),list=node('div'),status=node('p');status.setAttribute('role','status');
    zoneText.className='profile-owner-followthrough-timezone';section.append(heading,zoneText,list,status);host.append(section);
    function source(){const value=options.source();if(!value||!positive(value.conversation_id)||!validEnvelope(value.followthrough,value.conversation_id))return null;return value;}
    function identity(value){return [value.conversation_id,value.chat_conversation_id||0,value.chat_agent_id||0].join(':');}
    function clear(){generation++;for(const row of rows.values()){row.controller?.abort();row.node.remove();}rows.clear();key='';section.hidden=true;status.textContent='';}
    function current(snapshot){const value=source();return !stopped&&snapshot.generation===generation&&value!==null&&identity(value)===snapshot.key&&rows.has(snapshot.requestId)&&value.followthrough.items.some(item=>item.request_id===snapshot.requestId&&item.request_revision===snapshot.requestRevision);}
    function render(row,item){
      row.item=item;row.question.textContent=item.question_excerpt;row.node.dataset.ownerRequest=String(item.request_id);
      row.target.textContent=item.target_seconds===null?'No response target was recorded for this submission.':item.target_seconds===0?'No response target for this submission.':(item.overdue?'Response target overdue · ':'Response target · ')+date(item.due_at_ms);
      row.target.dataset.overdue=String(item.overdue===true);
      row.timing.textContent=item.remind_at_ms!==null?(item.reminder_due?'Reminder is due · ':'Next reminder · ')+date(item.remind_at_ms)
        :item.last_reminded_at_ms!==null?'Reminder shown '+date(item.last_reminded_at_ms):'No reminder scheduled.';
      row.input.disabled=row.busy||!item.editable;row.save.disabled=row.busy||!item.editable;row.pause.disabled=row.busy||!item.editable||item.remind_at_ms===null;
    }
    async function save(row,at){
      const value=source();if(row.busy||!value||identity(value)!==key||!row.item.editable)return;
      const item=value.followthrough.items.find(x=>x.request_id===row.item.request_id);if(!item)return;
      if(at!==null&&(at<Date.now()+60000||at>Date.now()+30*86400000)){row.notice.textContent='Choose a reminder at least one minute ahead and within thirty days.';return;}
      const attemptKey=JSON.stringify([key,item.request_id,item.request_revision,at]);
      if(row.attempt?.key!==attemptKey)row.attempt={key:attemptKey,body:{action:'owner_response_reminder',csrf_token:options.csrf,
        conversation_id:value.conversation_id,owner_request_id:item.request_id,request_revision:item.request_revision,
        followthrough_revision:item.revision,remind_at_ms:at,request_id:token(),
        ...(positive(value.chat_conversation_id)?{chat_conversation_id:value.chat_conversation_id,chat_agent_id:value.chat_agent_id||0}:{})}};
      const attempt=row.attempt,snapshot={generation,key,requestId:item.request_id,requestRevision:item.request_revision};row.busy=true;row.notice.textContent='Saving reminder…';render(row,item);
      row.controller=new AbortController();const pending=row.controller;const timer=window.setTimeout(()=>pending.abort(),12000);
      try{
        const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',signal:pending.signal,headers:{'Content-Type':'application/json'},body:JSON.stringify(attempt.body)});
        const result=await response.json().catch(()=>null);
        if(!response.ok||!result||result.ok!==true||result.contract!==contract||!validEnvelope(result.followthrough,value.conversation_id))throw Object.assign(new Error('The reminder could not be confirmed.'),{status:response.status});
        if(!current(snapshot)||row.attempt!==attempt)return;
        const latest=source().followthrough;
        if(result.followthrough.server_now_ms<latest.server_now_ms||latest.items.some(item=>{const returned=result.followthrough.items.find(next=>next.request_id===item.request_id);return returned?returned.request_revision<item.request_revision||returned.revision<item.revision:result.followthrough.server_now_ms<=latest.server_now_ms;})){
          row.attempt=null;row.notice.textContent='The save was confirmed. Showing the newer reminder state from this conversation.';render(row,latest.items.find(item=>item.request_id===snapshot.requestId));return;
        }
        row.attempt=null;await options.onSaved?.(result);
        if(!current(snapshot))return;
        const updated=result.followthrough.items.find(x=>x.request_id===item.request_id);if(updated)render(row,updated);
        row.notice.textContent=at===null?'Reminders paused for this question. Its response target is unchanged.':'Reminder saved for '+date(at)+' · '+zone()+'.';
      }catch(error){
        if(current(snapshot)){
          if([400,401,403,404,409,419,422].includes(error.status)){row.attempt=null;row.notice.textContent='This question or reminder changed. Refresh the conversation before saving again.';}
          else row.notice.textContent='The reminder could not be confirmed. Retry keeps the same request.';
        }
      }finally{
        window.clearTimeout(timer);if(row.controller===pending)row.controller=null;row.busy=false;
        if(current(snapshot)){const latest=source().followthrough.items.find(item=>item.request_id===snapshot.requestId);render(row,latest&&latest.request_revision===row.item.request_revision&&latest.revision>=row.item.revision?latest:row.item);}
      }
    }
    function create(item){
      const wrap=node('article'),question=node('p'),target=node('p'),timing=node('p'),details=node('details'),summary=node('summary','Remind me at…');
      wrap.className='profile-owner-followthrough-question';question.className='profile-owner-followthrough-excerpt';target.className='profile-owner-followthrough-target';
      const form=node('form'),label=node('label','Reminder time · '+zone()),input=node('input');input.type='datetime-local';input.required=true;input.value=localInput(Date.now()+3600000);
      const id='profileResponseReminder'+token();input.id=id;label.setAttribute('for',id);
      const buttons=node('div'),saveButton=node('button','Save reminder'),pause=node('button','Pause reminders'),notice=node('p');saveButton.type='submit';pause.type='button';notice.setAttribute('role','status');
      buttons.className='profile-owner-followthrough-actions';buttons.append(saveButton,pause);form.append(label,input,buttons,notice);details.append(summary,form);wrap.append(question,target,timing,details);list.append(wrap);
      const row={node:wrap,question,target,timing,input,save:saveButton,pause,notice,item,busy:false,attempt:null};
      form.addEventListener('submit',event=>{event.preventDefault();event.stopPropagation();const at=localEpoch(input.value);if(at===null){notice.textContent='Choose a valid local time. That time may not exist when daylight saving time changes.';return;}void save(row,at);});
      pause.addEventListener('click',event=>{event.stopPropagation();void save(row,null);});render(row,item);return row;
    }
    function refresh(){
      if(stopped)return;const value=source();if(!value){clear();return;}const nextKey=identity(value);if(key&&key!==nextKey)clear();key=nextKey;
      section.hidden=!value.followthrough.ready||value.followthrough.items.length===0;
      const seen=new Set();for(const item of value.followthrough.items){seen.add(item.request_id);let row=rows.get(item.request_id);if(!row){row=create(item);rows.set(item.request_id,row);}else if(!row.busy)render(row,item);}
      for(const [id,row] of rows)if(!seen.has(id)){row.controller?.abort();row.node.remove();rows.delete(id);}
      status.textContent=value.followthrough.truncated?'Showing the first twenty waiting questions. Reply or resolve questions to reveal the rest.':'';
    }
    refresh();return {refresh,destroy(){stopped=true;clear();section.remove();}};
  }
  window.VP3ProfileOwnerFollowthroughV1=Object.freeze({attach,validEnvelope,localEpoch});
  window.dispatchEvent(new CustomEvent('vp3:profile-owner-followthrough-ready'));
})();
