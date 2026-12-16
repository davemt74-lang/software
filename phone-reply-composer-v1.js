/* The personal footer can address one exact connected-phone message. */
(() => {
  'use strict';
  const cfg=window.VP3_AGENT_PHONE_SHELL_V1;
  if(!cfg?.reply_endpoint||cfg.admin_surface||window.VP3PhoneReplyComposer)return;
  const endpoint=new URL(cfg.reply_endpoint,location.href);if(endpoint.origin!==location.origin)return;
  const owner=Number(cfg.owner_id),binding=String(cfg.binding||'');let active=null;
  const drafts=new Map(),banner=document.createElement('section');banner.className='vp3-phone-reply-banner';banner.hidden=true;
  banner.setAttribute('aria-label','Reply to connected phone');banner.setAttribute('role','region');document.body.append(banner);
  const allowed=()=>Number(cfg.owner_id)===owner&&String(cfg.binding||'')===binding
    &&window.VP3_AGENT_PHONE_SHELL_V1===cfg&&!window.VP3ParticipantContinuity?.selectedContext?.()
    &&(!window.STONEFELLOW_CHAT||Number(window.STONEFELLOW_CHAT.userId)===owner&&String(window.STONEFELLOW_CHAT.workingAttentionBinding||'')===binding);
  const composer=()=>document.querySelector('.vp3-orb-bar.vp3-agent-composer')||document.getElementById('chatForm');
  function valid(action){return action?.type==='phone_owner_reply'&&/^[a-f0-9]{32}$/.test(action.device_id||'')
    &&/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(action.request_id||'')
    &&Number.isSafeInteger(action.agent_id)&&action.agent_id>=0&&Number.isSafeInteger(action.conversation_id)&&action.conversation_id>0
    &&Number.isSafeInteger(action.message_id)&&action.message_id>0;}
  const make=(tag,text)=>{const node=document.createElement(tag);if(text)node.textContent=text;return node;};
  function position(){if(!active||banner.hidden)return;const rect=active.form.getBoundingClientRect();
    banner.style.left=Math.max(12,rect.left)+'px';banner.style.width=Math.min(rect.width,innerWidth-24)+'px';
    banner.style.bottom=Math.max(12,innerHeight-rect.top+8)+'px';}
  function render(){
    banner.replaceChildren();if(!active){banner.hidden=true;return;}banner.hidden=false;
    banner.append(make('strong','Reply to '+active.name));
    if(active.preview)banner.append(make('p',active.preview.slice(0,220)));
    const cancel=make('button','Cancel reply');cancel.type='button';cancel.disabled=Boolean(active.controller);cancel.addEventListener('click',()=>close(true));
    const status=make('span',active.status||(active.original.value.trim()?'Your Agent draft is kept.':''));status.setAttribute('role','status');status.setAttribute('aria-live','polite');
    banner.append(cancel,status);position();
  }
  function close(focus=false){
    if(!active)return;const record=active;active=null;sizeObserver.disconnect();record.controller?.abort();drafts.set(record.key,record.input.value);
    record.input.value=record.original.value;record.input.placeholder=record.original.placeholder;
    record.input.maxLength=record.original.maxLength;record.input.readOnly=record.original.readOnly;
    if(record.original.label===null)record.input.removeAttribute('aria-label');else record.input.setAttribute('aria-label',record.original.label);
    record.input.dispatchEvent(new Event('input',{bubbles:true}));record.send.disabled=record.original.sendDisabled;
    banner.hidden=true;banner.replaceChildren();if(focus)record.input.focus({preventScroll:true});
  }
  function begin(action,name,preview=''){
    const form=composer(),input=form?.querySelector('textarea'),send=form?.querySelector('[type="submit"]');
    if(!allowed()||!valid(action)||!input||!send||input.readOnly||active?.controller)return false;
    if(window.STONEFELLOW_CHAT&&Number(window.STONEFELLOW_CHAT.agentId||0)!==action.agent_id)return false;
    const key=action.device_id+':'+action.message_id;
    if(active?.key===key){active.input.focus({preventScroll:true});return true;}
    if(active)close();
    active={key,form,input,send,action:{...action},name:String(name||'Connected phone #'+action.device_id.slice(0,8)).slice(0,120),
      preview:String(preview||''),controller:null,status:'',original:{value:input.value,placeholder:input.placeholder,maxLength:input.maxLength,
        label:input.getAttribute('aria-label'),readOnly:input.readOnly,sendDisabled:send.disabled}};
    input.value=drafts.get(key)||'';input.maxLength=1000;input.placeholder='Enter message to '+active.name+'…';
    input.setAttribute('aria-label','Message to '+active.name);send.disabled=!input.value.trim();sizeObserver.observe(form);render();input.focus({preventScroll:true});return true;
  }
  window.addEventListener('input',event=>{
    if(!active||event.target!==active.input)return;
    // A phone reply must not overwrite the ordinary Agent draft cache.
    event.stopImmediatePropagation();active.status='';drafts.set(active.key,active.input.value);
    active.send.disabled=Boolean(active.controller)||!active.input.value.trim();active.input.style.height='auto';
    active.input.style.height=Math.min(160,active.input.scrollHeight)+'px';render();
  },true);
  window.addEventListener('submit',async event=>{
    if(!active||event.target!==active.form)return;
    event.preventDefault();event.stopImmediatePropagation();const record=active;
    if(!allowed()){close();return;}if(record.controller)return;
    const message=record.input.value.trim();if(!message||new TextEncoder().encode(message).length>3000){record.status='Enter a shorter reply.';render();return;}
    const control=new AbortController();record.controller=control;record.input.readOnly=true;record.send.disabled=true;record.status='Sending to '+record.name+'…';render();
    const timer=setTimeout(()=>control.abort(),15000);
    try{
      const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',signal:control.signal,
        headers:{'Content-Type':'application/json','X-CSRF-Token':cfg.csrf,'X-VP3-Working-Attention':binding},
        body:JSON.stringify(record.action.followup===true ? window.VP3PhoneOwnerReply.followup(record.action,message)
          : {action:'reply',device_id:record.action.device_id,request_id:record.action.request_id,
          agent_id:record.action.agent_id,conversation_id:record.action.conversation_id,message})});
      if(active!==record||!allowed())return;
      if([401,403,404,419].includes(response.status)){record.status='This connection changed. Your reply is kept; reopen its message to check access.';return;}
      if(response.status===409){record.status='A reply is already saved for this message. Your typed text is kept.';return;}
      const data=await response.json();if(!response.ok||data.ok!==true||!Number.isSafeInteger(data.reply_message_id)||data.reply_message_id<1)throw Error('Unconfirmed reply');
      drafts.delete(record.key);record.input.value='';close(true);drafts.delete(record.key);
      window.VP3AgentOrb?.bubble?.('Reply sent to '+record.name+'.');
      window.dispatchEvent(new CustomEvent('vp3:phone-reply-sent',{detail:{message_id:record.action.message_id,reply_message_id:data.reply_message_id,
        conversation_id:record.action.conversation_id,agent_id:record.action.agent_id}}));
      void window.STONEFELLOW_CHAT_CONTINUITY?.syncConversation?.(record.action.conversation_id)?.catch(()=>{});
    }catch(_){if(active===record)record.status='Delivery could not be confirmed. Your reply is kept; Retry sends the same reply.';}
    finally{clearTimeout(timer);if(active===record){record.controller=null;record.input.readOnly=false;record.send.disabled=!record.input.value.trim();render();}}
  },true);
  for(const name of ['stonefellow:chat-context-changing','vp3:participant-selection-changed','stonefellow:session-expired','stonefellow:logout','pagehide'])window.addEventListener(name,()=>close());
  window.addEventListener('resize',position);window.addEventListener('scroll',position,{passive:true});
  const sizeObserver=new ResizeObserver(position);
  window.addEventListener('keydown',event=>{if(event.key==='Escape'&&active&&!active.controller){event.preventDefault();close(true);}});
  window.VP3PhoneReplyComposer=Object.freeze({begin,cancel:()=>close(true),available:()=>allowed()&&Boolean(composer()?.querySelector('textarea')),
    target:()=>active?{message_id:active.action.message_id,device_id:active.action.device_id,name:active.name}:null});
})();
