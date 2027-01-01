'use strict';
// No Chat pages, addresses or private content in storage. The separate Phone
// worker has its own scope, consent and receipt protocol.
const chat=new URL('./chat.php',self.location.href);
const endpoint=new URL('./api/main-feed-push-v1.php',self.location.href);
const ref=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
const validProof=value=>typeof value==='string'&&/^[A-Za-z0-9_-]{43}$/.test(value);
// HomeServer deliveries have no v1 representation. Keep legacy url input
// inert and refuse unknown fields on both a push and a later tap.
const fields=new Set(['v','event','installation','agent','conversation','message','phone','reminder','notice','proof','open','tap','title','body','url']);
const route=data=>data?.v===1&&Object.keys(data).every(k=>fields.has(k)&&['string','number'].includes(typeof data[k]))
  &&ref(data.event)&&ref(data.installation)&&Number.isSafeInteger(data.agent)&&data.agent>=0
  &&Number.isSafeInteger(data.conversation)&&data.conversation>0&&Number.isSafeInteger(data.message)&&data.message>=0
  &&(data.phone===undefined||ref(data.phone))&&(data.reminder===undefined||ref(data.reminder))
  &&(data.notice===undefined||(Number.isSafeInteger(data.notice)&&data.notice>0))
  &&[data.phone,data.reminder,data.notice,data.message].filter(Boolean).length<=1;
const marker=id=>'vp3-main-on:'+chat.pathname+':'+id;
const muted=id=>caches.has('vp3-main-off:'+chat.pathname+':'+id);
const enabled=async id=>await caches.has(marker(id))&&!await muted(id);
const receiptStore=id=>'vp3-main-receipts:'+chat.pathname+':'+id;
const receiptKey=(event,action)=>endpoint.href+(['test_opened','opened'].includes(action)?'?opened=':'?receipt=')+event;
const showing=new Set(),drains=new Map(),sending=new Set();
self.addEventListener('install',event=>event.waitUntil(self.skipWaiting()));
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));

async function report(record){
  const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),4000);
  try{
    const response=await fetch(endpoint.href,{method:'POST',mode:'same-origin',credentials:'omit',cache:'no-store',redirect:'error',
      referrerPolicy:'strict-origin',signal:controller.signal,headers:{'Content-Type':'application/json','X-VP3-Main':'1'},
      body:JSON.stringify({action:record.action,event:record.event,proof:record.proof,
        ...(record.reason?{reason:record.reason}:{})})});
    return response.ok;
  }catch{return false;}
  finally{clearTimeout(timer);}
}

async function confirm(id,store,record){
  if(!await enabled(id))return;
  const key=receiptKey(record.event,record.action);
  if(sending.has(key))return;
  sending.add(key);
  try{
    if(store)try{await store.put(key,Response.json(record));}catch{}
    if(await report(record)){
      // Keep only a short-lived, content-free duplicate marker after success.
      if(store)try{await store.put(key,Response.json({at:record.at}));}catch{}
    }else if(store){
      try{await self.registration.sync?.register('main-receipts-'+id);}catch{}
    }
  }finally{sending.delete(key);}
}

// One drain per installation. If a reconnect arrives during an opportunistic
// pass, let it include fresh receipts as soon as that pass has finished.
function flush(id,exclude){
  const active=drains.get(id);
  if(active&&(exclude||!active.automatic))return active.promise;
  const next={automatic:!!exclude};
  next.promise=Promise.resolve(active?.promise).catch(()=>{}).then(()=>drain(id,exclude)).finally(()=>{
    if(drains.get(id)===next)drains.delete(id);
  });
  drains.set(id,next);
  return next.promise;
}
async function drain(id,exclude){
  if(!ref(id)||!await enabled(id)||!caches.open)return;
  const store=await caches.open(receiptStore(id)),keys=await store.keys();
  let retries=0;
  for(const [i,key] of keys.entries()){
    const record=await (await store.match(key))?.json();
    if(!record||!Number.isFinite(record.at)||record.at<Date.now()-86400000||keys.length-i>128){
      await store.delete(key);continue;
    }
    // Neighboring pushes in a burst must not retry a just-attempted
    // confirmation. Reconnection, taps and background sync bypass the delay.
    if(exclude&&Date.now()-record.at<15000)continue;
    if(!ref(record.event)||record.event===exclude||key.url!==receiptKey(record.event,record.action)||!validProof(record.proof)
        ||!['displayed','not_displayed','test_opened','opened'].includes(record.action)||retries>=(exclude?4:8))continue;
    retries++;
    await confirm(id,store,record);
  }
}
self.addEventListener('sync',event=>{
  if(event.tag.startsWith('main-receipts-'))event.waitUntil(flush(event.tag.slice('main-receipts-'.length)));
});
self.addEventListener('message',event=>{
  if(event.data?.action==='flush_receipts'&&ref(event.data.installation))event.waitUntil(flush(event.data.installation).catch(()=>{}));
});

// An explicit Off always wins. Losing a cache marker is recoverable only
// with a second local consent record and an independent server-side check.
async function recover({installation:id,event,proof}){
  if(!self.registration.pushManager||await muted(id))return false;
  const fail=async reason=>{await report({action:'not_displayed',event,proof,reason});return false;};
  const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),4000);
  try{
    if(self.Notification?.permission!=='granted')return fail('permission_blocked');
    const sub=await self.registration.pushManager.getSubscription();
    if(!sub)return fail('endpoint_changed');
    const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(sub.endpoint));
    const hash=Array.from(new Uint8Array(digest),v=>v.toString(16).padStart(2,'0')).join('');
    if(!await caches.has('vp3-main-consent:'+chat.pathname+':'+id+':'+hash))return fail('missing_consent');
    const response=await fetch(endpoint.href,{method:'POST',mode:'same-origin',credentials:'omit',cache:'no-store',redirect:'error',
      signal:controller.signal,headers:{'Content-Type':'application/json','X-VP3-Main':'1'},
      body:JSON.stringify({action:'confirm_installation',event,proof,installation:id,endpoint_hash:hash})});
    if(!response.ok||(await response.json()).confirmed!==true||await muted(id))return fail('verification_failed');
    await caches.open(marker(id));
    return enabled(id);
  }catch{return fail('verification_failed');}
  finally{clearTimeout(timer);}
}
async function display(value){
  const {installation,event,agent,conversation,message,title,body,proof}=value;
  try{if(!await enabled(installation)&&!await recover(value))return;}
  catch{await report({action:'not_displayed',event,proof,reason:'storage_unavailable'});return;}
  let store;
  try{
    store=await caches.open(receiptStore(installation));
    const prior=await store.match(receiptKey(event));
    if(prior){await flush(installation).catch(()=>{});return;}
  }catch{store=null;}
  const data={v:1,installation,event,agent,conversation,message};
  for(const key of ['phone','reminder','notice'])if(value[key])data[key]=value[key];
  if(validProof(value.tap)&&!message&&!data.phone&&!data.reminder&&!data.notice)data.tap=value.tap;
  if(validProof(value.open))data.open=value.open;
  let action='displayed';
  if(!await enabled(installation))return;
  try{
    await self.registration.showNotification(title,{body,tag:'vp3-main-'+event,data,renotify:false,
      icon:new URL('./assets/phone-pwa/icon-192.png',self.location.href).href});
  }catch{action='not_displayed';}
  await confirm(installation,store,{event,proof,action,at:Date.now()});
  if(store)await flush(installation,event).catch(()=>{});
}
self.addEventListener('push',event=>{
  if(self.registration.scope!==chat.href)return;
  let value;
  try{value=event.data.json();}catch{return;}
  if(!route(value)||!validProof(value.proof)||typeof value.title!=='string'||!value.title.trim()||Array.from(value.title).length>40
    ||typeof value.body!=='string'||!value.body.trim()||Array.from(value.body).length>160||showing.has(value.event))return;
  showing.add(value.event);
  if(showing.size>128)showing.delete(showing.values().next().value);
  event.waitUntil(display(value));
});
self.addEventListener('notificationclick',event=>{
  event.notification.close();
  const data=event.notification.data;
  if(event.action||self.registration.scope!==chat.href||!route(data)||event.notification.tag!=='vp3-main-'+data.event)return;
  // Construct only local routes. The destination checks the current authenticated owner.
  const dest=new URL(chat.href);
  if(data.phone){
    dest.pathname=new URL('./phone-tracking.php',chat).pathname;dest.searchParams.set('notice',data.phone);
  }else if(data.reminder){
    dest.pathname=new URL('./task-reminder-open-v2.php',chat).pathname;dest.searchParams.set('event',data.reminder);
  }else if(data.notice){
    dest.pathname=new URL('./notifications.php',chat).pathname;dest.searchParams.set('open',String(data.notice));
  }else{
    dest.searchParams.set('agent',String(data.agent||'system'));
    dest.searchParams.set('conversation_id',String(data.conversation));
    if(data.message)dest.searchParams.set('message_id',String(data.message));
  }
  event.waitUntil(enabled(data.installation).then(async on=>{
    if(!on)return;
    const opened=self.clients.openWindow(dest.href);
    const activity=validProof(data.open);
    if(activity||(validProof(data.tap)&&!data.message&&!data.phone&&!data.reminder&&!data.notice)){
      // The tap never enters a URL, the Chat history or a page message.
      const ack=async()=>{
        let store=null;
        try{store=await caches.open(receiptStore(data.installation));}catch{}
        await confirm(data.installation,store,{action:activity?'opened':'test_opened',event:data.event,proof:activity?data.open:data.tap,at:Date.now()});
      };
      await Promise.all([opened,ack().catch(()=>{})]);
    }else await Promise.all([opened,flush(data.installation).catch(()=>{})]);
  }));
});
