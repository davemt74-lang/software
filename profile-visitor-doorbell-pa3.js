(() => {
  'use strict';
  const cfg=window.VP3_PROFILE_DOORBELL_PA3 || {};
  const thread=document.getElementById('chatThread');
  if(!thread || !cfg.endpoint || !cfg.ownerEndpoint || !cfg.csrf || !Number.isSafeInteger(cfg.userId) || cfg.userId<1)return;
  const contract='vp3.profile-handoff.v1';
  const chatContract='vp3.profile-chat-choice.v1';
  const liveStates=new Set(['none','waiting','accepted','declined','expired','unavailable','ended']);
  const states=new Set(['awaiting_delivery','awaiting_owner','owner_requested','agent_ready','agent_running','owner_claimed','replied','blocked','cancelled']);
  const storageKey='vp3:profile-doorbell:'+cfg.userId;
  const tabKey=storageKey+':tab';
  const cards=new Map(),projections=new Map();
  let stopped=false,epoch=0,contextKey='',availability=null,reachable=false,presenceAt=0;
  let pumping=false,queued=false,preferenceBusy=false,settingsPending=false,initializedBlank=false,listSequence=0,actionSequence=0;
  let errorText='',availabilityDraft=null,interval=0,countdownInterval=0;
  let reminderSummary=null,reminderSummaryKey='';
  const availabilityField=document.getElementById('chatSettingsVisitorAvailability');
  const availabilityNode=document.getElementById('profileDoorbellAvailability');
  const presenceText=document.getElementById('profileDoorbellAvailabilityStatus');
  const now=()=>typeof performance?.now==='function'?performance.now():Date.now();
  const positive=value=>Number.isSafeInteger(value)&&value>0;
  const nonnegative=value=>Number.isSafeInteger(value)&&value>=0;
  const token=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
  function randomToken(){const bytes=new Uint8Array(16);crypto.getRandomValues(bytes);return Array.from(bytes,n=>n.toString(16).padStart(2,'0')).join('');}
  function readStorage(key,fallback){try{return JSON.parse(sessionStorage.getItem(key)||'null')??fallback;}catch(_){return fallback;}}
  function saveStorage(key,value){try{sessionStorage.setItem(key,JSON.stringify(value));}catch(_){}}
  // Duplicated tabs inherit sessionStorage. Give every document its own
  // presence identity; the server-owned conversation deadline survives reload.
  const tab={id:randomToken(),sequence:0};
  saveStorage(tabKey,tab);
  let drafts=readStorage(storageKey+':drafts',{});
  if(!drafts||typeof drafts!=='object'||Array.isArray(drafts))drafts={};
  function saveDraft(record){
    const text=String(record.input?.value||'');
    if(text.length>4000){record.notice.textContent='Your reply is longer than 4,000 characters. Shorten it before sending.';return;}
    drafts[record.data.turn_id]={text,at:Date.now(),attempt:record.attempt||null};
    drafts=Object.fromEntries(Object.entries(drafts).filter(([id,row])=>/^\d+$/.test(id)&&typeof row?.text==='string'&&row.text.length<=4000&&Number.isFinite(row.at)&&row.at<=Date.now()&&Date.now()-row.at<86400000).sort((a,b)=>b[1].at-a[1].at).slice(0,20));
    saveStorage(storageKey+':drafts',drafts);
  }
  // The voice runtime owns the unversioned object. Identity and canvas methods
  // remain on Chat's canonical object even while voice is loaded or busy.
  const continuity=()=>window.STONEFELLOW_CHAT_CONTINUITY_V87 || {};
  const voiceBusy=()=>window.STONEFELLOW_CHAT_CONTINUITY?.isBusy?.()===true||window.STONEFELLOW_CHAT_CONTINUITY?.pendingVoiceSubmit?.()===true;
  function current(){const chat=continuity();return {chat_conversation_id:Number(chat.conversationId?.()||0),chat_agent_id:Number(chat.agentId?.()||0)};}
  function active(){const chat=continuity();return !stopped&&!document.hidden&&document.visibilityState!=='hidden'&&navigator.onLine!==false&&thread.dataset.view==='chat'&&chat.isReady?.()===true&&chat.isRestoring?.()===false;}
  function same(snapshot){const ctx=current();return !stopped&&snapshot.epoch===epoch&&ctx.chat_conversation_id===snapshot.chat_conversation_id&&ctx.chat_agent_id===snapshot.chat_agent_id;}
  function capture(){return {...current(),epoch};}
  function node(tag,className,text){const element=document.createElement(tag);if(className)element.className=className;if(text!==undefined)element.textContent=text;return element;}
  async function request(action,payload={},endpoint=cfg.endpoint,keepalive=false){
    const controller=new AbortController();let timer=0;
    const deadline=new Promise((_,reject)=>{timer=window.setTimeout(()=>{controller.abort();reject(new Error('Visitor request timed out.'));},12000);});
    const work=(async()=>{
      const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',keepalive,signal:controller.signal,headers:{'Content-Type':'application/json'},body:JSON.stringify({action,csrf_token:cfg.csrf,...payload})});
      const data=await response.json().catch(()=>null);
      if(!response.ok || !data || data.ok!==true){const error=new Error('Visitor handoff is temporarily unavailable.');error.status=response.status;error.code=typeof data?.code==='string'?data.code:'';throw error;}
      return data;
    })();
    try{return await Promise.race([work,deadline]);}finally{window.clearTimeout(timer);}
  }
  function knowledgeRequests(row,cid){
    if(row.knowledge_requests===undefined)return [];
    const values=row.knowledge_requests;
    if(row.sender_type!=='owner'||!Array.isArray(values)||values.some(value=>!value||!['id','conversation_id','visitor_message_id','reply_message_id','revision'].every(key=>positive(value[key]))||value.conversation_id!==cid||value.reply_message_id!==row.id||typeof value.question_excerpt!=='string'))return null;
    return values.map(value=>({id:value.id,conversation_id:value.conversation_id,visitor_message_id:value.visitor_message_id,reply_message_id:value.reply_message_id,revision:value.revision,question_excerpt:value.question_excerpt}));
  }
  function imageUseUrl(value,item,kind,referenceId,preview,binding=null){
    if(typeof value!=='string'||!value)return null;
    try{
      const url=new URL(value,location.href),endpoint=new URL(cfg.ownerEndpoint,location.href);
      const keys=[...url.searchParams.keys()],allowedKeys=['action','conversation_id','request_id','kind',...(kind==='reference'?['reference_id']:[]),...(preview?['preview']:[])];
      if(url.origin!==location.origin||url.pathname!==endpoint.pathname||url.hash||url.username||url.password
        ||keys.length!==allowedKeys.length||new Set(keys).size!==keys.length||keys.some(key=>!allowedKeys.includes(key))
        ||url.searchParams.get('action')!=='owner_image_notice'||url.searchParams.get('conversation_id')!==String(item.public_conversation_id)
        ||url.searchParams.get('request_id')!==item.request_id||url.searchParams.get('kind')!==kind
        ||(kind==='reference'&&url.searchParams.get('reference_id')!==String(referenceId))||(preview&&url.searchParams.get('preview')!=='1'))return null;
      if(binding){
        if(!positive(binding.chat_conversation_id)||!nonnegative(binding.chat_agent_id))return null;
        url.searchParams.set('chat_conversation_id',String(binding.chat_conversation_id));url.searchParams.set('chat_agent_id',String(binding.chat_agent_id));
      }
      return url.pathname+url.search;
    }catch(_){return null;}
  }
  function imageUses(value,cid){
    if(value===undefined)return undefined;
    if(!value||value.contract!=='vp3.profile-image-owner-notices.v1'||typeof value.ready!=='boolean'||typeof value.truncated!=='boolean'
      ||!Array.isArray(value.items)||value.items.length>20||(!value.ready&&value.items.length))return null;
    const requests=new Set(),results=new Set();
    for(const item of value.items){
      if(!item||!token(item.request_id)||requests.has(item.request_id)||!positive(item.public_conversation_id)||item.public_conversation_id!==cid
        ||!['turn_id','visitor_message_id','result_message_id'].every(key=>positive(item[key]))||results.has(item.result_message_id)
        ||!['attention_id','notification_id','state_revision','wake_generation'].every(key=>nonnegative(item[key]))
        ||typeof item.source_hash!=='string'||!/^[a-f0-9]{64}$/.test(item.source_hash)||typeof item.is_revision!=='boolean'
        ||typeof item.read!=='boolean'||typeof item.delivery_needed!=='boolean'||typeof item.presentation_needed!=='boolean'||!['pending','seen','snoozed','handled','ignored','unavailable'].includes(item.disposition)
        ||typeof item.completed_at!=='string'||item.completed_at.length>64||typeof item.visitor_prompt!=='string'||item.visitor_prompt.length>16000
        ||typeof item.collection_name!=='string'||item.collection_name.length>2000||!item.result||typeof item.result.available!=='boolean'
        ||!Array.isArray(item.references)||item.references.length<1||item.references.length>3)return null;
      if(item.disposition==='unavailable'&&(['attention_id','notification_id','state_revision','wake_generation'].some(key=>item[key]!==0)||item.delivery_needed||item.presentation_needed))return null;
      if(item.disposition!=='unavailable'&&['attention_id','notification_id','state_revision','wake_generation'].some(key=>!positive(item[key])))return null;
      if((item.delivery_needed&&!item.presentation_needed)||(item.read&&item.presentation_needed))return null;
      if(item.result.available?(!imageUseUrl(item.result.preview_url,item,'result',0,true)||!imageUseUrl(item.result.download_url,item,'result',0,false))
        :(item.result.preview_url!==null||item.result.download_url!==null))return null;
      const references=new Set();
      for(const ref of item.references){
        if(!ref||!positive(ref.asset_id)||references.has(ref.asset_id)||typeof ref.title!=='string'||ref.title.length>2000||typeof ref.available!=='boolean'
          ||(ref.available?!imageUseUrl(ref.preview_url,item,'reference',ref.asset_id,true):ref.preview_url!==null))return null;
        references.add(ref.asset_id);
      }
      requests.add(item.request_id);results.add(item.result_message_id);
    }
    return value;
  }
  function normalize(value){
    if(!value||value.contract!==contract||!['turn_id','revision','conversation_id','profile_agent_id','visitor_message_id'].every(k=>positive(value[k]))||!states.has(value.state)||!['waiting','agent','owner','none'].includes(value.responder))return null;
    if(!['can_claim','can_reply','can_delegate','can_resolve'].every(k=>typeof value[k]==='boolean'))return null;
    if(['execution_paused','dispatch_execution_paused'].some(key=>value[key]!==undefined&&typeof value[key]!=='boolean'))return null;
    if(!nonnegative(value.server_now_ms)||!['acknowledged_at_ms','pickup_deadline_ms'].every(k=>value[k]===null||nonnegative(value[k])))return null;
    if(typeof value.visitor_label!=='string'||value.visitor_label.length>240||typeof value.agent_name!=='string'||value.agent_name.length>240||typeof value.visitor_message!=='string'||value.visitor_message.length>16000)return null;
    if(!Array.isArray(value.history)||value.history.length>20||value.history.some(row=>!row||!positive(row.id)||!['visitor','owner','agent','system'].includes(row.sender_type)||typeof row.message!=='string'||row.message.length>32000||typeof row.created_at!=='string'||row.created_at.length>40||knowledgeRequests(row,value.conversation_id)===null))return null;
    const chat=value.chat;
    if(chat!==undefined&&(!chat||chat.contract!==chatContract||typeof chat.owner_name!=='string'||chat.owner_name.length>240||!['auto','agent','live'].includes(chat.mode)||!liveStates.has(chat.live_status)||typeof chat.live_text_available!=='boolean'||typeof chat.can_end_live_chat!=='boolean'||(chat.media_call_active!==undefined&&typeof chat.media_call_active!=='boolean')))return null;
    const response=value.response,request=response?.request;
    if(response!==undefined&&(!response||response.contract!=='vp3.profile-response.v1'||!['user_responses','automated'].includes(response.mode)||typeof response.ready!=='boolean'
      ||(request!==null&&(!request||!['id','conversation_id','visitor_message_id','receipt_message_id','revision'].every(key=>positive(request[key]))
        ||request.conversation_id!==value.conversation_id||!nonnegative(request.reply_message_id)
        ||!['waiting','answered','resolved','delegated'].includes(request.status)
        ||!['user_responses','knowledge_gap','service_unavailable','quota_exhausted'].includes(request.reason)))))return null;
    if(value.response_followthrough!==undefined&&window.VP3ProfileOwnerFollowthroughV1&&!window.VP3ProfileOwnerFollowthroughV1.validEnvelope(value.response_followthrough,value.conversation_id))return null;
    if(imageUses(value.image_uses,value.conversation_id)===null)return null;
    return {...value,...(chat?{chat:{...chat}}:{}),execution_paused:value.execution_paused===true,dispatch_execution_paused:value.dispatch_execution_paused===true,history:value.history.map(row=>({id:row.id,sender_type:row.sender_type,message:row.message,created_at:row.created_at,attachment:row.attachment,...(row.sender_type==='owner'?{knowledge_requests:knowledgeRequests(row,value.conversation_id),...(row.reply_delivery===undefined?{}:{reply_delivery:window.VP3ProfileOwnerReplyStatusV1?.normalize(row.reply_delivery,value.conversation_id,row.id)||null})}:{})}))};
  }
  function updatePresence(){
    if(!availabilityField||!availabilityNode||!presenceText)return;
    availabilityField.hidden=availability===null;
    availabilityNode.disabled=preferenceBusy||stopped||availability===null;
    if(availability)availabilityNode.value=availabilityDraft??availability;
    const status=availabilityDraft!==null?'Select Save settings to apply.':availability==='away'?'You are away. Live visitor pickup is paused.':availability==='dnd'?'Do not disturb. Live visitor pickup and speech are paused.':reachable&&active()?'Available here. Visitors appear in this Chat.':'This Chat is not receiving live visitor handoffs right now.';
    presenceText.textContent=errorText || status+' Manage Main Feed alerts separately in Activity Center.';
  }
  function setupPresence(){
    availabilityNode?.addEventListener('change',()=>{
      availabilityDraft=availabilityNode.value===availability?null:availabilityNode.value;
      updatePresence();
    });
    updatePresence();
  }
  async function initializeBlank(){
    if(current().chat_conversation_id>0)return true;
    if(initializedBlank||!active()||continuity().isBusy?.()===true||voiceBusy()||typeof continuity().ensureConversation!=='function')return false;
    initializedBlank=true;
    try{await continuity().ensureConversation();}catch(_){errorText='Open or start a Chat to receive visitor cards.';}
    syncContext();return current().chat_conversation_id>0;
  }
  async function heartbeat(preference=null,hidden=false,keepalive=false){
    const snapshot=capture();
    const sequence=++tab.sequence;saveStorage(tabKey,tab);
    const payload={...current(),tab_id:tab.id,presence_sequence:sequence,visible:!hidden&&active()&&current().chat_conversation_id>0};
    if(preference!==null)payload.availability=preference;
    try{
      const data=await request('doorbell_presence',payload,cfg.endpoint,keepalive);
      if(!same(snapshot)||sequence!==tab.sequence||hidden){
        if(preference!==null)throw new Error('Visitor availability could not be confirmed.');
        return;
      }
      if(!['available','away','dnd'].includes(data.availability)||typeof data.reachable!=='boolean'||data.accepted===false)throw new Error('Invalid presence response.');
      availability=data.availability;reachable=data.reachable;presenceAt=now();errorText='';updatePresence();
    }catch(error){if(same(snapshot)&&!hidden){reachable=false;presenceAt=0;errorText='Visitor connection is unavailable. Your private Chat is unchanged.';updatePresence();}if(preference!==null)throw error;}
  }
  async function saveAvailability(){
    const value=availabilityDraft;
    if(value===null)return;
    if(preferenceBusy||stopped||!['available','away','dnd'].includes(value))throw new Error('Visitor availability could not be saved.');
    preferenceBusy=true;actionSequence++;updatePresence();
    try{
      if(value==='available')await initializeBlank();
      await heartbeat(value);
      if(availability!==value)throw new Error('Visitor availability could not be confirmed.');
      resetAvailability();
    }
    finally{preferenceBusy=false;actionSequence++;updatePresence();void pump();}
  }
  function resetAvailability(){availabilityDraft=null;updatePresence();}
  function syncContext(){
    const ctx=current(),key=ctx.chat_conversation_id+':'+ctx.chat_agent_id;
    if(key!==contextKey){if(ctx.chat_conversation_id===0&&contextKey&&!contextKey.startsWith('0:'))initializedBlank=false;contextKey=key;epoch++;projections.clear();presenceAt=0;reachable=false;errorText='';for(const record of cards.values())refreshControls(record);clearReminderSummary();}
    return ctx;
  }
  function invalidate(){
    if(stopped)return;
    for(const record of cards.values()){saveDraft(record);clearImageUses(record);}
    void heartbeat(null,true,true);
    epoch++;contextKey='';projections.clear();presenceAt=0;reachable=false;initializedBlank=false;
    for(const record of cards.values())refreshControls(record);clearReminderSummary();updatePresence();
  }
  function remaining(record){const deadline=record.data.pickup_deadline_ms;return deadline===null?null:Math.max(0,Math.ceil((deadline-record.clockServer-(now()-record.clockLocal))/1000));}
  function writable(record){return active()&&record.node.isConnected&&!record.blocked&&record.binding.chat_conversation_id===current().chat_conversation_id&&record.binding.chat_agent_id===current().chat_agent_id&&record.epoch===epoch&&!record.superseded;}
  function liveWaiting(record){return record.data.chat?.media_call_active!==true&&record.data.chat?.mode==='live'&&record.data.chat.live_status==='waiting';}
  function allowed(record,operation){
    const chat=record.data.chat,media=chat?.media_call_active===true,accepted=!media&&chat?.live_status==='accepted';
    if(!writable(record)||record.pending||record.data['can_'+operation]!==true)return false;
    if(operation==='delegate'&&record.data.response?.mode==='user_responses')return false;
    if(media&&['delegate','resolve'].includes(operation))return false;
    if(operation==='delegate'&&accepted&&!chat.can_end_live_chat)return false;
    if((liveWaiting(record)||accepted)&&(operation==='claim'||operation==='reply')&&(settingsPending||!chat.live_text_available))return false;
    return record.data.state!=='awaiting_owner'||remaining(record)!==0;
  }
  function refreshControls(record){
    const chat=record.data.chat,media=chat?.media_call_active===true,waiting=liveWaiting(record),accepted=!media&&chat?.live_status==='accepted';
    const requested=record.data.response?.request?record.data.response.request.status==='waiting':record.data.state==='owner_requested';
    record.node.dataset.chatMode=chat?.mode||'auto';record.node.dataset.liveStatus=chat?.live_status||'none';
    record.buttons.claim.textContent=waiting?'Accept live chat':accepted?(chat.live_text_available?'Live chat accepted':'Live chat unavailable'):"I'll reply";
    record.buttons.delegate.textContent=waiting?'Decline':accepted?'End live chat':'Let Agent reply';
    for(const [operation,button] of Object.entries(record.buttons))button.disabled=!allowed(record,operation);
    record.input.disabled=!allowed(record,'reply');
    if(record.imageReply)record.imageReply.disabled=!allowed(record,'reply');
    if(record.pending)record.status.textContent='Saving your visitor action…';
    else if(record.superseded)record.status.textContent='A newer message from this visitor is shown in this Chat.';
    else if(media)record.status.textContent='A direct call is handling this visitor. You can keep messaging here. Use the call controls to end the call or return to the Agent.';
    else if(requested)record.status.textContent='Awaiting your response. '+(record.data.response?.request?.reason==='user_responses'?'This visitor submitted a question to you.':'The Profile Agent needs your input for this visitor.');
    else if((waiting||accepted)&&settingsPending)record.status.textContent='Checking your updated Chat Settings…';
    else if(waiting)record.status.textContent=chat.live_text_available&&record.data.can_claim?'This visitor requested live text chat with you. Accept or decline this request.':'This visitor requested live text chat. Your current Chat Settings or availability prevent acceptance.';
    else if(accepted)record.status.textContent=chat.live_text_available&&record.data.can_reply?'Live text chat with this visitor is active. Your replies go directly to this visitor.':'Live text chat is unavailable. Check your current Chat Settings and availability before replying.';
    else{
      const liveOutcome=({declined:'Live chat was declined.',expired:'The live chat request expired.',unavailable:'Live chat is unavailable.',ended:'Live chat has ended.'})[chat?.live_status];
      const outcome=chat?.mode==='auto'&&record.data.responder==='owner'?'':liveOutcome||(chat?.mode==='agent'&&record.data.response?.mode!=='user_responses'?'The visitor chose Agent chat.':'');
      const replied=record.data.responder==='owner'?'Your reply was saved.':record.data.responder==='agent'?(liveOutcome?'Your Profile Agent handles new messages.':'Your Profile Agent replied.'):'A reply was saved.';
      const base=record.data.execution_paused||record.data.dispatch_execution_paused
        ?'Profile Agent is paused.'+(record.buttons.reply.disabled?'':' You can reply to this visitor.')
        :({awaiting_delivery:'Waiting for visible delivery.',awaiting_owner:'You can reply, or let your Profile Agent answer.',owner_requested:'Awaiting your response.',owner_claimed:'You are handling this visitor.',agent_ready:'Your Profile Agent is preparing a reply.',agent_running:'Your Profile Agent is replying.',replied,blocked:'This visitor request needs attention.',cancelled:'This visitor request is closed.'})[record.data.state];
      record.status.textContent=(outcome?outcome+' ':'')+base;
    }
    const seconds=remaining(record);
    record.countdown.hidden=requested||record.data.state!=='awaiting_owner';
    record.countdown.textContent=seconds>0?seconds+'s to pick up':seconds===0?'Checking the current responder…':'';
    for(const entry of record.historyItems?.values()||[])entry.knowledge?.refresh();
    record.followthrough?.refresh();
  }
  function attachmentLink(file,cid,mid){
    if(!file||typeof file.name!=='string'||!file.name||!positive(cid)||!positive(mid))return null;
    const url=new URL(cfg.ownerEndpoint,window.location.href);
    if(url.origin!==window.location.origin)return null;
    url.search=new URLSearchParams({action:'owner_attachment',conversation_id:cid,message_id:mid});
    const link=node('a','','Download '+file.name);link.href=url.href;link.download=file.name;return link;
  }
  function renderQuestion(record){
    const {data,question}=record;
    question.textContent=data.visitor_message;
    const link=attachmentLink(data.visitor_attachment,data.conversation_id,data.visitor_message_id);
    if(link)question.append(node('br'),link);
  }
  function clearImageUses(record){
    if(!record.imageUses)return;
    record.imageObserver?.disconnect();record.imageObserver=null;
    for(const controller of record.imageRequests||[])controller.abort();record.imageRequests=new Set();
    for(const url of record.imageObjectUrls||[])URL.revokeObjectURL(url);record.imageObjectUrls=new Set();
    for(const img of record.imageUses.querySelectorAll('img'))img.removeAttribute('src');
    record.imageUses.replaceChildren();record.imageUses.hidden=true;record.imageUsesSignature='';record.imageReply=null;
  }
  function renderImageUses(record){
    const envelope=record.data.image_uses;
    if(!envelope?.ready||!envelope.items.length){clearImageUses(record);return;}
    // Read/delivery receipts change during a poll; unchanged verified media
    // must not be downloaded again merely because its receipt advanced.
    const signature=JSON.stringify([envelope.items.map(item=>[item.request_id,item.source_hash,item.visitor_prompt,item.collection_name,item.is_revision,item.result,item.references]),envelope.truncated,record.binding.chat_conversation_id,record.binding.chat_agent_id]);
    if(record.imageUsesSignature===signature)return;
    clearImageUses(record);record.imageUsesSignature=signature;record.imageUses.hidden=false;
    record.imageUses.append(node('h4','','Images made with your references'));
    const media=(item,caption,source,kind,referenceId=0)=>{
      const figure=node('figure','profile-doorbell-image-preview'),label=node('figcaption','',caption);
      figure.append(label);
      const url=source.available?imageUseUrl(source.preview_url,item,kind,referenceId,true,record.binding):null;
      if(url){
        const img=node('img');img.alt=caption;img.loading='lazy';img.decoding='async';img.referrerPolicy='same-origin';
        const snapshot=capture(),current=()=>same(snapshot)&&record.imageUsesSignature===signature&&record.imageUses.contains(img)&&!record.superseded;
        const unavailable=()=>{if(current()){if(img.src.startsWith('blob:')){URL.revokeObjectURL(img.src);record.imageObjectUrls.delete(img.src);}img.removeAttribute('src');img.remove();for(const link of figure.querySelectorAll('a'))link.remove();figure.append(node('p','profile-doorbell-image-unavailable','Preview unavailable.'));}};
        img.addEventListener('error',unavailable,{once:true});figure.append(img);
        const load=async()=>{
          if(!current())return;const controller=new AbortController();record.imageRequests.add(controller);const timer=window.setTimeout(()=>controller.abort(),12000);
          try{
            // Bypass decoded same-URL browser image caches on each new mount.
            // The owner endpoint verifies the frozen pixels and current access.
            const response=await fetch(url,{method:'GET',credentials:'same-origin',cache:'no-store',redirect:'error',signal:controller.signal});
            const mime=(response.headers.get('Content-Type')||'').split(';')[0].trim().toLowerCase(),length=Number(response.headers.get('Content-Length')||0);
            if(!response.ok||!['image/png','image/jpeg','image/webp'].includes(mime)||length>25*1024*1024)throw new Error('Image preview unavailable.');
            const blob=await response.blob();if(!blob.size||blob.size>25*1024*1024)throw new Error('Image preview unavailable.');
            if(!current())return;const objectUrl=URL.createObjectURL(blob);record.imageObjectUrls.add(objectUrl);img.src=objectUrl;
          }catch(_){unavailable();}
          finally{window.clearTimeout(timer);record.imageRequests.delete(controller);}
        };
        if(typeof IntersectionObserver==='function'){
          record.imageLoads??=new WeakMap();record.imageLoads.set(img,load);
          record.imageObserver??=new IntersectionObserver(entries=>{for(const entry of entries)if(entry.isIntersecting){record.imageObserver?.unobserve(entry.target);const work=record.imageLoads.get(entry.target);if(work){record.imageLoads.delete(entry.target);void work();}}},{root:thread,rootMargin:'200px'});
          record.imageObserver.observe(img);
        }else void load();
      }else figure.append(node('p','profile-doorbell-image-unavailable','Preview unavailable.'));
      return figure;
    };
    for(const item of envelope.items){
      const group=node('section','profile-doorbell-image-use');group.dataset.profileImageUse=item.request_id;
      group.append(node('strong','',item.is_revision?'Image revision':'Created image'),node('p','profile-doorbell-image-collection',item.collection_name));
      group.append(node('blockquote','profile-doorbell-image-prompt',item.visitor_prompt));
      const previews=node('div','profile-doorbell-image-previews');
      for(const ref of item.references)previews.append(media(item,'Your reference: '+ref.title,ref,'reference',ref.asset_id));
      const result=media(item,'Visitor’s result',item.result,'result');
      if(item.result.available){const url=imageUseUrl(item.result.download_url,item,'result',0,false,record.binding);if(url){const link=node('a','','Download result');link.href=url;link.download='';result.append(link);}}
      previews.append(result);group.append(previews);record.imageUses.append(group);
    }
    if(envelope.truncated){
      const more=node('p','profile-doorbell-image-more','More saved image uses are available in this visitor conversation. '),link=node('a','','Open visitor conversation');
      link.href=new URL(cfg.ownerEndpoint,location.href).pathname.replace(/\/api\/profile-agent\.php$/,'/profile-agent.php')+'?tab=inbox&conversation='+record.data.conversation_id;
      more.append(link);record.imageUses.append(more);
    }
    const reply=node('button','','Reply to visitor');reply.type='button';reply.dataset.profileImageReply='';reply.addEventListener('click',()=>{if(allowed(record,'reply')){record.input.focus();record.input.scrollIntoView?.({block:'nearest'});}});
    record.imageReply=reply;record.imageUses.append(reply);
  }
  function renderHistory(record){
    const signature=JSON.stringify(record.data.history);
    if(signature===record.historySignature)return;
    record.historySignature=signature;record.historyItems??=new Map();const nodes=[],seen=new Set();
    for(const row of record.data.history){
      const content=JSON.stringify([row.sender_type,row.message,row.created_at,row.attachment]);let entry=record.historyItems.get(row.id);seen.add(row.id);
      if(entry?.content===content){nodes.push(entry.node);continue;}
      entry?.knowledge?.destroy();
      const item=node('li','profile-doorbell-history-'+row.sender_type),who=node('strong','',row.sender_type==='visitor'?'Visitor':row.sender_type==='owner'?'You':row.sender_type==='system'?'Status':record.data.agent_name||'Profile Agent');
      item.dataset.profileDoorbellMessage=String(row.id);
      item.append(who,node('p','',row.message));
      const link=attachmentLink(row.attachment,record.data.conversation_id,row.id);if(link)item.appendChild(link);
      entry={node:item,content,knowledge:null};record.historyItems.set(row.id,entry);nodes.push(item);
    }
    for(const [id,entry] of record.historyItems)if(!seen.has(id)){entry.knowledge?.destroy();record.historyItems.delete(id);}
    record.history.replaceChildren(...nodes);
    for(const row of record.data.history){
      const entry=record.historyItems.get(row.id);
      if(row.sender_type==='owner'&&window.VP3ProfileOwnerReplyStatusV1){
        if(!entry.replyStatus){entry.replyStatus=node('div');entry.node.append(entry.replyStatus);}
        window.VP3ProfileOwnerReplyStatusV1.render(entry.replyStatus,row.reply_delivery,record.data.conversation_id,row.id);
      }
      if(row.sender_type==='owner'&&!entry.knowledge&&window.VP3ProfileOwnerKnowledgeV1){
        const host=node('div');host.dataset.profileKnowledgeMessage=String(row.id);entry.node.append(host);
        entry.knowledge=window.VP3ProfileOwnerKnowledgeV1.attach(host,{endpoint:cfg.ownerEndpoint,csrf:cfg.csrf,sources:()=>{
          const currentRow=record.data.history.find(value=>value.id===row.id);
          return writable(record)&&!record.pending&&currentRow?(knowledgeRequests(currentRow,record.data.conversation_id)||[]).map(request=>({conversation_id:request.conversation_id,owner_request_id:request.id,question_excerpt:request.question_excerpt,context:record.binding.chat_conversation_id+':'+record.binding.chat_agent_id+':'+record.epoch})):[];
        }});
      }
      entry.knowledge?.refresh();
    }
  }
  function createCard(data,element,binding){
    const body=element.querySelector('.message-body')||element;
    const card=node('section','profile-doorbell-card');card.dataset.profileDoorbellTurn=String(data.turn_id);card.setAttribute('aria-label','Profile visitor: '+data.visitor_label);
    const header=node('header'),heading=node('h3','',data.visitor_label||'Profile visitor');
    header.append(node('span','profile-doorbell-eyebrow','Visitor on your Profile'),heading,node('p','profile-doorbell-agent','With '+(data.agent_name||'your Profile Agent')));
    const status=node('p','profile-doorbell-status'),countdown=node('span','profile-doorbell-countdown');status.setAttribute('role','status');
    const question=node('blockquote','profile-doorbell-question',data.visitor_message),imageUses=node('section','profile-doorbell-image-uses');imageUses.hidden=true;imageUses.setAttribute('aria-label','Visitor image use');
    const details=node('details','profile-doorbell-history'),summary=node('summary','','Visitor conversation'),history=node('ol');details.append(summary,history);
    const controls=node('div','profile-doorbell-controls'),buttons={};
    for(const [operation,title] of [['claim',"I'll reply"],['delegate','Let Agent reply'],['resolve','Resolve']]){const button=node('button','',title);button.type='button';button.dataset.doorbellAction=operation;buttons[operation]=button;controls.appendChild(button);}
    const form=node('form','profile-doorbell-reply'),label=node('label','','Reply to this visitor'),input=node('textarea');
    input.rows=2;input.maxLength=4000;input.id='profileDoorbellReply'+data.turn_id;label.setAttribute('for',input.id);input.setAttribute('aria-label','Reply to '+(data.visitor_label||'this visitor'));input.placeholder='Your reply goes only to this visitor';
    const send=node('button','','Send to visitor');send.type='submit';send.dataset.doorbellAction='reply';buttons.reply=send;form.append(label,input,send);
    const followthroughHost=node('div');followthroughHost.dataset.profileOwnerFollowthrough='';
    const notice=node('p','profile-doorbell-notice');notice.setAttribute('role','status');card.append(header,status,countdown,question,imageUses,details,followthroughHost,controls,form,notice);
    const record={data,node:card,element,binding,epoch,clockServer:data.server_now_ms,clockLocal:now(),status,countdown,question,imageUses,imageUsesSignature:'',imageReply:null,history,input,buttons,notice,controls,followthroughHost,followthrough:null,pending:false,attempt:null,ackBusy:false,ackRevision:0,historySignature:'',superseded:false};
    const saved=drafts[data.turn_id];if(saved&&typeof saved.text==='string'&&saved.text.length<=8000){input.value=saved.text;if(saved.text.length>4000)notice.textContent='Your saved reply is longer than 4,000 characters. Shorten it before sending.';if(saved.attempt&&token(saved.attempt.request_id))record.attempt=saved.attempt;}
    input.addEventListener('input',()=>{record.notice.textContent='';saveDraft(record);});
    for(const operation of ['claim','delegate','resolve'])buttons[operation].addEventListener('click',()=>void perform(record,operation));
    form.addEventListener('submit',event=>{event.preventDefault();event.stopPropagation();void perform(record,'reply');});
    body.appendChild(card);const placeholder=element.querySelector('.message-text');if(placeholder)placeholder.hidden=true;
    cards.set(data.turn_id,record);renderQuestion(record);renderImageUses(record);renderHistory(record);refreshControls(record);
    window.VP3ProfileCallsPa3c?.attachOwnerThread(controls,{binding:()=>writable(record)?{
      conversation_id:record.data.conversation_id,chat_conversation_id:record.binding.chat_conversation_id,chat_agent_id:record.binding.chat_agent_id
    }:null});
    attachSpeech(record);
    attachFollowthrough(record);
    return record;
  }
  function attachFollowthrough(record){
    if(record.followthrough||!window.VP3ProfileOwnerFollowthroughV1)return;
    record.followthrough=window.VP3ProfileOwnerFollowthroughV1.attach(record.followthroughHost,{endpoint:cfg.ownerEndpoint,csrf:cfg.csrf,
      source:()=>writable(record)&&!record.pending?{conversation_id:record.data.conversation_id,chat_conversation_id:record.binding.chat_conversation_id,chat_agent_id:record.binding.chat_agent_id,followthrough:record.data.response_followthrough}:null,
      onSaved:result=>{if(!writable(record))return;record.data.response_followthrough=result.followthrough;refreshControls(record);void pump();}});
  }
  function refreshReminderSummary(){
    if(!reminderSummary){reminderSummary=node('section','profile-doorbell-reminder-summary');reminderSummary.setAttribute('aria-label','Profile response reminders');reminderSummary.hidden=true;thread.parentNode?.insertBefore?.(reminderSummary,thread);}
    if(!active()){reminderSummary.hidden=true;reminderSummaryKey='';return;}
    const due=[];for(const record of cards.values())if(writable(record))for(const item of record.data.response_followthrough?.items||[]){
      if(item.reminder_due||item.reminder_fired)due.push({record,item});
    }
    const signature=JSON.stringify(due.map(({record,item})=>[record.data.turn_id,item.request_id,item.revision]));
    reminderSummary.hidden=due.length===0;if(signature===reminderSummaryKey)return;reminderSummaryKey=signature;reminderSummary.replaceChildren();
    if(!due.length)return;reminderSummary.append(node('strong','',due.length+' Profile question'+(due.length===1?' is':'s are')+' waiting for your response.'));
    for(const {record,item} of due.slice(0,5)){const button=node('button','','Review '+(item.question_excerpt||'submitted question').slice(0,70));button.type='button';button.addEventListener('click',()=>{if(!writable(record))return;record.node.scrollIntoView({block:'nearest'});const target=record.followthroughHost.querySelector('[data-owner-request="'+item.request_id+'"]');target?.querySelector('summary')?.focus();});reminderSummary.append(button);}
  }
  function clearReminderSummary(){if(reminderSummary){reminderSummary.hidden=true;reminderSummary.replaceChildren();}reminderSummaryKey='';}
  function speechTarget(id){
    const record=cards.get(id);
    if(!record||!visible(record)||!allowed(record,'reply')||record.attempt||record.data.chat?.media_call_active===true)return null;
    return Object.freeze({turn_id:record.data.turn_id,revision:record.data.revision,public_conversation_id:record.data.conversation_id,
      visitor_message_id:record.data.visitor_message_id,visitor_label:record.data.visitor_label,...record.binding,tab_id:tab.id,
      draft_empty:String(record.input.value||'').trim()===''});
  }
  function stageVoiceDraft(target,text){
    const currentTarget=speechTarget(target?.turn_id);
    if(!currentTarget||!currentTarget.draft_empty||!target?.draft_empty||typeof text!=='string'||!text.trim()||text.length>4000)return false;
    for(const key of ['turn_id','revision','public_conversation_id','visitor_message_id','chat_conversation_id','chat_agent_id','chat_message_id','delivery_id','tab_id'])if(currentTarget[key]!==target[key])return false;
    const record=cards.get(target.turn_id);record.input.value=text.trim();saveDraft(record);
    record.notice.textContent='Spoken reply drafted for this visitor. Review it, then choose Send to visitor.';record.input.focus();return true;
  }
  function attachSpeech(record){
    window.VP3ProfileSpeechPa4a?.attachOwnerCard(record.controls,{target:()=>speechTarget(record.data.turn_id),source:()=>writable(record)?{
      turn_id:record.data.turn_id,public_conversation_id:record.data.conversation_id,visitor_message_id:record.data.visitor_message_id}:null,
      notice:text=>{if(writable(record))record.notice.textContent=text;}});
  }
  function updateCard(record,data,binding){
    if(data.revision<record.data.revision)return record;
    if(data.conversation_id!==record.data.conversation_id||data.visitor_message_id!==record.data.visitor_message_id)return record;
    const placeholder=record.element.querySelector('.message-text');
    if(placeholder&&!record.superseded)placeholder.hidden=true;
    record.data=data;record.binding=binding;record.epoch=epoch;record.blocked=false;record.node.hidden=record.superseded;record.clockServer=data.server_now_ms;record.clockLocal=now();renderQuestion(record);
    renderImageUses(record);renderHistory(record);refreshControls(record);return record;
  }
  function applyProjection(value,binding=null,element=null){
    const data=normalize(value);if(!data)return null;
    const previous=projections.get(data.turn_id);if(previous&&previous.revision>data.revision)return null;
    projections.set(data.turn_id,data);
    let retainedDraft=false;
    const earlier=[...cards.values()].filter(record=>record.data.conversation_id===data.conversation_id&&record.data.turn_id<data.turn_id).sort((a,b)=>b.data.turn_id-a.data.turn_id);
    const prior=earlier[0],ctx=current();
    if(prior&&prior.epoch===epoch&&prior.binding.chat_conversation_id===ctx.chat_conversation_id&&prior.binding.chat_agent_id===ctx.chat_agent_id&&!prior.pending&&!prior.attempt&&!drafts[data.turn_id]?.text&&prior.input.value.trim()&&prior.input.value.length<=4000){
      drafts[data.turn_id]={text:prior.input.value,at:Date.now(),attempt:null};retainedDraft=true;
    }
    for(const record of earlier){saveDraft(record);record.superseded=true;clearImageUses(record);record.node.hidden=true;const text=record.element.querySelector('.message-text');if(text){text.hidden=false;text.textContent='An earlier message from this visitor. The current conversation card is below.';}refreshControls(record);}
    if(!element)element=thread.querySelector('[data-profile-handoff-turn="'+data.turn_id+'"]');
    if(!element||Number(element.dataset.chatConversationId)!==current().chat_conversation_id||
      Number(element.dataset.profileHandoffTurn)!==data.turn_id)return null;
    const identity=binding||{chat_conversation_id:Number(element.dataset.chatConversationId),chat_message_id:Number(element.dataset.chatMessageId),chat_agent_id:current().chat_agent_id,delivery_id:typeof data.delivery_id==='string'?data.delivery_id:''};
    if(!positive(identity.chat_message_id)||identity.chat_message_id!==Number(element.dataset.chatMessageId)||
      identity.chat_conversation_id!==current().chat_conversation_id||identity.chat_agent_id!==current().chat_agent_id||Number(element.dataset.profileHandoffConversation)!==data.conversation_id)return null;
    let record=cards.get(data.turn_id);
    if(record&&!record.node.isConnected){record.followthrough?.destroy();record=null;cards.delete(data.turn_id);}
    if(record&&record.element!==element){saveDraft(record);for(const entry of record.historyItems?.values()||[])entry.knowledge?.destroy();record.followthrough?.destroy();clearImageUses(record);record.node.remove();const old=record.element.querySelector('.message-text');if(old){old.hidden=false;old.textContent='The visitor conversation is shown in its current card.';}cards.delete(data.turn_id);record=null;}
    record=record?updateCard(record,data,identity):createCard(data,element,identity);
    if([...projections.values()].some(next=>next.conversation_id===data.conversation_id&&next.turn_id>data.turn_id)){record.superseded=true;clearImageUses(record);record.node.hidden=true;refreshControls(record);}
    if(retainedDraft){record.notice.textContent='Draft kept from the previous visitor message. Review it before sending.';saveDraft(record);}
    return record;
  }
  function visible(record,target=record.node){
    if(!writable(record)||record.node.closest('[hidden]'))return false;
    if(!target||!record.node.contains(target)||target.closest('[hidden]'))return false;
    const box=target.getBoundingClientRect(),canvas=thread.getBoundingClientRect();
    if(box.width<=0||box.height<=0||canvas.width<=0||canvas.height<=0)return false;
    const style=window.getComputedStyle?.(target);if(style&&(style.display==='none'||style.visibility==='hidden'))return false;
    const height=window.innerHeight||document.documentElement?.clientHeight||0,width=window.innerWidth||document.documentElement?.clientWidth||0;
    const top=Math.max(box.top,canvas.top,0),bottom=Math.min(box.bottom,canvas.bottom,height),left=Math.max(box.left,canvas.left,0),right=Math.min(box.right,canvas.right,width);
    if(bottom-top<Math.min(48,box.height)||right<=left)return false;
    if(typeof document.elementFromPoint==='function'){
      const hit=document.elementFromPoint((left+right)/2,(top+bottom)/2);
      if(!hit||!target.contains(hit))return false;
    }
    return true;
  }
  async function acknowledge(record){
    if(record.ackBusy||!token(record.binding.delivery_id)||!visible(record))return;
    const pickup=reachable&&availability==='available'&&record.data.state==='awaiting_delivery'&&record.ackRevision!==record.data.revision;
    const image_uses=(record.binding.turn_revision===record.data.revision?record.data.image_uses?.items||[]:[]).filter(item=>item.presentation_needed&&!item.delivery_needed&&visible(record,record.imageUses.querySelector('[data-profile-image-use="'+item.request_id+'"]')))
      .map(item=>({request_id:item.request_id,source_hash:item.source_hash,attention_id:item.attention_id,wake_generation:item.wake_generation}));
    if(!pickup&&!image_uses.length)return;
    const snapshot=capture(),revision=record.data.revision;
    record.ackBusy=true;
    try{
      const {delivery_id,chat_conversation_id,chat_agent_id,chat_message_id}=record.binding;
      const result=await request('doorbell_ack',{delivery_id,chat_conversation_id,chat_agent_id,chat_message_id,tab_id:tab.id,turn_id:record.data.turn_id,revision,...(image_uses.length?{image_uses}: {})});
      if(!same(snapshot)||!record.node.isConnected)return;
      const card=normalize(result.turn);if(!card||card.turn_id!==record.data.turn_id||card.conversation_id!==record.data.conversation_id||card.revision<revision)throw new Error('Invalid delivery acknowledgment.');
      record.ackRevision=revision;applyProjection(card,record.binding,record.element);
    }catch(_){if(same(snapshot))record.notice.textContent=pickup?'Checking visitor delivery. The response window starts only after confirmation.':'Checking image notice delivery. Your visitor reply is unchanged.';}
    finally{record.ackBusy=false;}
  }
  function scheduleAcks(){
    if(!active())return;
    window.requestAnimationFrame(()=>window.requestAnimationFrame(()=>{for(const record of cards.values())void acknowledge(record);}));
  }
  function retainAttemptRevision(record,operation,payload){
    if(!record.attempt)return true;
    let saved;try{saved=JSON.parse(record.attempt.key);}catch(_){}
    const prior=Array.isArray(saved)&&saved.length===2?saved[1]:null,priorOperation=saved?.[0];
    const fields=['turn_id','revision','conversation_id','chat_conversation_id','chat_agent_id'];
    const valid=token(record.attempt.request_id)&&['claim','reply','delegate','resolve'].includes(priorOperation)
      &&prior&&typeof prior==='object'&&!Array.isArray(prior)
      &&['turn_id','revision','conversation_id','chat_conversation_id'].every(key=>positive(prior[key]))&&nonnegative(prior.chat_agent_id)
      &&Object.keys(prior).length===fields.length+(priorOperation==='reply'?1:0)
      &&Object.keys(prior).every(key=>fields.includes(key)||(priorOperation==='reply'&&key==='message'))
      &&(priorOperation!=='reply'||(typeof prior.message==='string'&&prior.message.trim()&&prior.message.length<=4000));
    if(!valid){record.notice.textContent='The earlier request could not be verified. Check this visitor conversation before sending again.';return false;}
    if(priorOperation!==operation||prior.message!==payload.message)return true;
    if(['turn_id','conversation_id','chat_conversation_id','chat_agent_id'].some(key=>prior[key]!==payload[key])||prior.revision>payload.revision){
      record.notice.textContent='This earlier request belongs to a different Chat or visitor state. Open its original Chat to check the result. Your draft is kept.';return false;
    }
    // Polling can observe a committed reply before its lost ACK is retried.
    // Preserve the original operation hash so the server recovers its receipt
    // instead of treating the newer revision as another owner reply.
    payload.revision=prior.revision;return true;
  }
  async function perform(record,operation){
    if(!allowed(record,operation))return;
    const message=operation==='reply'?String(record.input.value||'').trim():'';
    if(operation==='reply'&&!message){record.notice.textContent='Write a reply for this visitor first.';record.input.focus();return;}
    if(operation==='reply'&&message.length>4000){record.notice.textContent='Your reply is longer than 4,000 characters. Shorten it before sending.';record.input.focus();return;}
    const payload={turn_id:record.data.turn_id,revision:record.data.revision,conversation_id:record.data.conversation_id,chat_conversation_id:record.binding.chat_conversation_id,chat_agent_id:record.binding.chat_agent_id};
    if(operation==='reply')payload.message=message;
    if(!retainAttemptRevision(record,operation,payload))return;
    const key=JSON.stringify([operation,payload]);
    if(!record.attempt||record.attempt.key!==key)record.attempt={key,request_id:randomToken()};
    payload.request_id=record.attempt.request_id;const attempt=record.attempt,snapshot=capture();
    record.pending=true;record.notice.textContent='';actionSequence++;saveDraft(record);refreshControls(record);
    try{
      const result=await request('doorbell_'+operation,payload,cfg.ownerEndpoint);
      if(!same(snapshot)||!record.node.isConnected||record.attempt!==attempt)return;
      const data=normalize(result.turn);
      if(result.turn_id!==payload.turn_id||result.conversation_id!==payload.conversation_id||result.request_id!==payload.request_id||!data||data.turn_id!==payload.turn_id||data.conversation_id!==payload.conversation_id||data.revision<payload.revision)throw new Error('Action identity was not confirmed.');
      if(operation==='reply'&&String(record.input.value||'').trim()===message)record.input.value='';
      record.attempt=null;
      record.notice.textContent=operation==='claim'&&data.chat?.live_status==='accepted'&&data.chat.live_text_available?'Live chat accepted. Your replies go directly to this visitor.':operation==='delegate'&&data.chat?.live_status==='declined'?'Live chat declined. Your Profile Agent will handle this visitor.':operation==='delegate'&&data.chat?.live_status==='ended'?'Live chat ended. Your Profile Agent will handle this visitor.':({claim:'You picked up this visitor.',reply:'Reply saved. Notification and viewing status appear with the reply.',delegate:'Your Profile Agent will handle this visitor.',resolve:'Visitor conversation resolved.'})[operation];
      applyProjection(data,record.binding,record.element);saveDraft(record);
    }catch(error){
      if(same(snapshot)&&record.node.isConnected&&record.attempt===attempt){
        if([400,403,404,409,419,422].includes(error.status)){record.attempt=null;record.notice.textContent='This visitor action is no longer available. Your draft is kept.';}
        else record.notice.textContent='The result could not be confirmed. Your draft is kept; retry uses the same request.';
        saveDraft(record);
      }
    }finally{
      record.pending=false;actionSequence++;refreshControls(record);if(same(snapshot))void pump();
    }
  }
  async function deliver(data,snapshot,isCurrent=()=>same(snapshot)){
    if(!isCurrent())return;
    const prior=cards.get(data.turn_id);
    const imageBindingChanged=data.image_uses?.items.some(item=>item.presentation_needed===true)&&prior?.binding.turn_revision!==data.revision;
    if(prior&&prior.node.isConnected&&prior.binding.delivery_id&&prior.binding.chat_conversation_id===snapshot.chat_conversation_id&&prior.binding.chat_agent_id===snapshot.chat_agent_id&&!data.response_followthrough?.items.some(item=>item.reminder_delivery_needed===true)&&!data.image_uses?.items.some(item=>item.delivery_needed===true)&&!imageBindingChanged){applyProjection(data,prior.binding,prior.element);return;}
    const result=await request('doorbell_delivery',{turn_id:data.turn_id,revision:data.revision,tab_id:tab.id,chat_conversation_id:snapshot.chat_conversation_id,chat_agent_id:snapshot.chat_agent_id});
    if(!isCurrent())return;
    const next=normalize(result.turn),messageId=Number(result.chat_message_id||result.message_id);
    if(!next||next.turn_id!==data.turn_id||next.conversation_id!==data.conversation_id||result.chat_conversation_id!==snapshot.chat_conversation_id||next.chat_agent_id!==snapshot.chat_agent_id||!positive(messageId)||!token(result.delivery_id))return;
    const element=continuity().mountProfileHandoff?.({...result,turn:next});
    if(!element)return;
    applyProjection(next,{delivery_id:result.delivery_id,chat_conversation_id:snapshot.chat_conversation_id,chat_agent_id:snapshot.chat_agent_id,chat_message_id:messageId,turn_revision:next.revision},element);
  }
  async function pump(){
    if(stopped)return;
    if(pumping||preferenceBusy){queued=true;return;}
    if(!active()){reachable=false;updatePresence();return;}
    pumping=true;queued=false;let snapshot=null;
    try{
      syncContext();snapshot=capture();
      const seq=++listSequence,actionsAtStart=actionSequence;
      const isCurrent=()=>same(snapshot)&&seq===listSequence&&actionsAtStart===actionSequence;
      const retained=[...cards.values()].filter(record=>writable(record)&&(record.data.response_followthrough?.items.some(item=>item.reminder_fired===true)||record.data.image_uses?.items.length)).slice(-20).map(record=>record.data.turn_id);
      const result=await request('doorbell_list',{...current(),tab_id:tab.id,retained_turn_ids:retained});
      if(!isCurrent())return;
      if(!['available','away','dnd'].includes(result.availability)||!Array.isArray(result.turns)||result.turns.length>50)throw new Error('Invalid visitor list.');
      availability=result.availability;
      if(snapshot.chat_conversation_id===0&&availability==='available'){if(await initializeBlank()){queued=true;return;}errorText='Open or start a Chat to receive visitor cards.';updatePresence();return;}
      if(!presenceAt||now()-presenceAt>=10000)await heartbeat();
      if(!isCurrent())return;
      const returned=new Set();
      for(const value of result.turns){const data=normalize(value);if(!data)continue;returned.add(data.turn_id);projections.set(data.turn_id,data);try{await deliver(data,snapshot,isCurrent);}catch(_){if(isCurrent())errorText='Visitor cards are reconnecting. Your drafts are kept.';}if(!isCurrent())return;}
      settingsPending=false;
      // A later saved-history marker must not revive an omitted visitor.
      for(const id of projections.keys())if(!returned.has(id))projections.delete(id);
      for(const record of cards.values())if(record.node.isConnected&&!returned.has(record.data.turn_id)){saveDraft(record);clearImageUses(record);record.blocked=true;record.node.hidden=true;const text=record.element.querySelector('.message-text');if(text){text.hidden=false;text.textContent='Review this visitor conversation in Profile Activity.';}}
      for(const record of cards.values())refreshControls(record);
      refreshReminderSummary();
      updatePresence();scheduleAcks();
    }catch(error){if(snapshot&&same(snapshot)){errorText='Visitor connection is unavailable. Your private Chat is unchanged.';reachable=false;if([401,403,404,419].includes(error.status)){projections.clear();for(const record of cards.values()){saveDraft(record);clearImageUses(record);record.blocked=true;record.node.hidden=true;refreshControls(record);}clearReminderSummary();}updatePresence();}}
    finally{pumping=false;if(queued&&!stopped){queued=false;window.setTimeout(()=>void pump(),0);}}
  }
  function restoreMarkers(){for(const [id,data] of projections){const record=cards.get(id);if(!record?.node.isConnected)applyProjection(data);}scheduleAcks();}
  window.addEventListener('vp3:profile-handoff-message',restoreMarkers);
  window.addEventListener('vp3:profile-handoff-refresh',()=>void pump());
  window.addEventListener('stonefellow:chat-settings-updated',()=>{settingsPending=true;actionSequence++;tab.sequence++;saveStorage(tabKey,tab);presenceAt=0;reachable=false;for(const record of cards.values())refreshControls(record);updatePresence();void pump();});
  window.addEventListener('vp3:chat-context-ready',()=>{syncContext();void pump();});
  window.addEventListener('stonefellow:chat-context-changing',invalidate);
  window.addEventListener('vp3:chat-canvas-view-changed',()=>{if(!active())invalidate();else void pump();});
  document.addEventListener('visibilitychange',()=>{if(document.hidden)invalidate();else void pump();});
  window.addEventListener('offline',invalidate);window.addEventListener('online',()=>void pump());
  thread.addEventListener('scroll',scheduleAcks,{passive:true});window.addEventListener('resize',scheduleAcks);
  window.addEventListener('pagehide',()=>{invalidate();stopped=true;window.clearInterval(interval);window.clearInterval(countdownInterval);}, {once:true});
  setupPresence();
  interval=window.setInterval(()=>void pump(),3000);
  countdownInterval=window.setInterval(()=>{for(const record of cards.values())refreshControls(record);if(!active()&&reminderSummary)reminderSummary.hidden=true;},500);
  window.VP3_PROFILE_DOORBELL_PA3_RUNTIME={refresh:()=>pump(),saveAvailability,resetAvailability,speechTarget,stageVoiceDraft,speechContext:()=>({...current(),tab_id:tab.id,availability,reachable,active:active()&&positive(current().chat_conversation_id)})};
  window.addEventListener('vp3:profile-speech-ready',()=>{for(const record of cards.values())attachSpeech(record);});
  window.addEventListener('vp3:profile-owner-followthrough-ready',()=>{for(const record of cards.values())attachFollowthrough(record);});
  void pump();
})();
