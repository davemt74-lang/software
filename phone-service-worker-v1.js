/* Notifications and a public offline shopping shell. Private API responses are never cached. */
'use strict';
const phoneAppURL=new URL('./phone-location.php',self.location.href);
const phoneReceiptURL=new URL('./api/phone-push-receipt-v1.php',self.location.href);
const phonePreviewURL=new URL('./api/phone-location-v1.php',self.location.href);
const phonePushRef=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
const phoneReceiptToken=value=>typeof value==='string'&&/^[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]$/.test(value);
const phonePushScope=()=>self.registration.scope===phoneAppURL.href&&phoneAppURL.origin===self.location.origin;
function phonePushPayload(event){
  try{
    const raw=event.data?.text();if(typeof raw!=='string'||raw.length>2048||!phonePushScope())return null;
    const value=JSON.parse(raw);
    if(!value||Array.isArray(value)||value.v!==1||Object.keys(value).some(key=>!['v','event_ref','receipt_token','display'].includes(key))||!phonePushRef(value.event_ref)||!phoneReceiptToken(value.receipt_token))return null;
    const display=value.display;
    if(display!==undefined && (!display || typeof display.title!=='string' || !display.title.trim()
      || Array.from(display.title).length>40 || Object.keys(display).some(key=>!['title','body'].includes(key))
      || typeof display.body!=='string'||!display.body.trim()||Array.from(display.body).length>160))return null;
    return {v:1,event_ref:value.event_ref,receipt_token:value.receipt_token,display};
  }catch(_error){return null;}
}
// A denial wins over any bundled text, sender alias or stale live caption.
// Ignore the two inert fields older servers supplied. Treat new scopes as
// unavailable until this Cloud-only protocol explicitly understands them.
function phonePreviewDenial(value){
  if(!value||value.ok!==true||Object.keys(value).some(k=>!['ok','already_seen','trip_delay_minutes',
      'trip_eta_arrival_epoch','sender_name','activity_preview','preview_result','url','name'].includes(k)))return {reason:'withdrawn'};
  if(value.already_seen===true)return {reason:'duplicate'};
  if(value.preview_result==='private')return {reason:'private'};
  if(value.preview_result!==undefined&&value.preview_result!=='no_template')return {reason:'withdrawn'};
  if(value.preview_result==='no_template'&&value.activity_preview)return {reason:'withdrawn'};
  if(value.activity_preview&&Object.keys(value.activity_preview).some(k=>!['title','body','url'].includes(k)))return {reason:'withdrawn'};
  return null;
}
// WebKit sends Origin: null for same-origin POSTs with no-referrer.
// Keep requests on this origin, without sending the app path or query string.
async function phonePushActivityPreview(payload){
  if(!payload)return {reason:'invalid'};
  const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),payload.display?750:8000);
  const read=()=>fetch(phonePreviewURL.href,{method:'POST',credentials:'same-origin',mode:'same-origin',cache:'no-store',redirect:'error',referrerPolicy:'strict-origin',signal:controller.signal,
      headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action:'push_preview',event_ref:payload.event_ref})});
  try{
    let response;
    try { response=await read(); }
    catch(error) { if(controller.signal.aborted)throw error; }
    if(!response||[502,503,504].includes(response.status))response=await read();
    if(!response.ok){
      if([403,404,409,410].includes(response.status))return {reason:'withdrawn'};
      return {reason:response.status===401?'access':'unavailable',useDispatch:response.status>=500||[408,429].includes(response.status)};
    }
    const value=await response.json(),denial=phonePreviewDenial(value);
    if(denial)return denial;
    const minutes=value.trip_delay_minutes,arrival=value.trip_eta_arrival_epoch,now=Math.floor(Date.now()/1000);
    const sender=typeof value.sender_name==='string'&&value.sender_name.trim()&&Array.from(value.sender_name).length<=40?value.sender_name:null;
    if([5,10,15].includes(minutes))return {title:sender??'Running late',body:'Running about '+minutes+' minutes late.'};
    if(Number.isSafeInteger(arrival)&&arrival>now&&arrival<=now+7*86400+1){
      const date=new Date(arrival*1000);
      const sameDay=date.toDateString()===new Date().toDateString();
      const format={hour:'numeric',minute:'2-digit',...(sameDay?{}:{weekday:'short',month:'short',day:'numeric'})};
      return {title:sender??'Arrival time changed',body:'New estimated arrival · '+date.toLocaleString([],format)+'.'};
    }
    const preview=value.activity_preview;
    if(typeof preview?.title==='string'&&preview.title.trim()&&Array.from(preview.title).length<=80
      &&typeof preview.body==='string'&&preview.body.trim()&&Array.from(preview.body).length<=160){
      return {title:preview.title,body:preview.body};
    }
    return {reason:value.preview_result==='no_template'?'no_template':'unavailable',title:sender};
  }catch(error){
    // A successful HTTP response with invalid JSON is not an offline grant.
    if(error?.name==='SyntaxError')return {reason:'withdrawn'};
    return {reason:controller.signal.aborted?'timeout':'network',useDispatch:true};
  }
  finally{clearTimeout(timer);}
}
// The push subscription stays available to an installed PWA when a background fetch lacks its holder cookie.
async function phonePushBackgroundAction(payload,primary){
  if(!payload||primary.body||!['access','network','timeout','unavailable'].includes(primary.reason))return primary;
  // A missing holder cookie isn't a revoked grant. The encrypted wire caption
  // honors the device mode and the verified owner grant at dispatch.
  const offline={...primary,useDispatch:primary.useDispatch||(!!payload.display&&primary.reason==='access')};
  if(!self.registration.pushManager||!self.crypto?.subtle||(primary.useDispatch&&payload.display))return offline;
  const controller=new AbortController();
  let timer;
  const timedOut=new Promise(resolve=>{timer=setTimeout(()=>{controller.abort();resolve(offline);},payload.display?500:3500);});
  const read=async()=>{
    const subscription=await self.registration.pushManager.getSubscription(),auth=subscription?.getKey('auth');
    if(!auth||controller.signal.aborted)return offline;
    const key=await self.crypto.subtle.importKey('raw',auth,{name:'HMAC',hash:'SHA-256'},false,['sign']);
    const signature=await self.crypto.subtle.sign('HMAC',key,new TextEncoder().encode('vp3-phone-action-preview-v1:'+payload.event_ref));
    const proof=btoa(String.fromCharCode(...new Uint8Array(signature))).replaceAll('+','-').replaceAll('/','_').replace(/=+$/,'');
    const url=new URL('./api/phone-push-action-preview-v1.php',self.location.href);
    const response=await fetch(url.href,{method:'POST',credentials:'omit',mode:'same-origin',redirect:'error',cache:'no-store',
      referrerPolicy:'strict-origin',signal:controller.signal,headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
      body:JSON.stringify({event_ref:payload.event_ref,proof})});
    if(!response.ok)return {...primary,useDispatch:response.status>=500||[408,429].includes(response.status)};
    const value=await response.json(),denial=phonePreviewDenial(value);
    if(denial)return denial;
    const caption=value.activity_preview;
    if(value.ok===true&&typeof caption?.title==='string'&&caption.title.trim()&&Array.from(caption.title).length<=80
      &&typeof caption.body==='string'&&caption.body.trim()&&Array.from(caption.body).length<=160)
      return {title:caption.title,body:caption.body,reason:'background_action'};
    const sender=value.sender_name;
    return value.ok===true && typeof sender==='string' && sender.trim() && Array.from(sender).length<=40
      ? {...primary,title:sender,useDispatch:false} : {...primary,useDispatch:false};
  };
  try{return await Promise.race([read(),timedOut]);}
  catch(error){return error?.name==='SyntaxError'?{reason:'withdrawn'}:offline;}
  finally{clearTimeout(timer);}
}
// Keep an outcome-specific proof, never the push capability, payload, phone
// credential or caption. A proof cannot change the outcome or resolve a tap.
async function phoneReceiptStore(work){
  let db;
  try{
    if(!self.indexedDB||!phonePushScope())return;
    db=await new Promise((resolve,reject)=>{
      const open=self.indexedDB.open('vp3-phone-receipts-v1:'+phoneAppURL.pathname,1);
      open.onupgradeneeded=()=>open.result.createObjectStore('pending',{keyPath:'event_ref'});
      open.onsuccess=()=>resolve(open.result);
      open.onerror=open.onblocked=()=>reject(Error('Receipt storage unavailable'));
    });
    return await new Promise((resolve,reject)=>{
      const tx=db.transaction('pending','readwrite'),store=tx.objectStore('pending');
      const read=store.getAll();
      let value;
      read.onsuccess=()=>{
        const rows=[];
        for(const row of read.result){
          if(!phonePushRef(row.event_ref)||!Number.isSafeInteger(row.observed_epoch)
              ||row.observed_epoch<=Date.now()/1000-86400||!/^[a-f0-9]{64}$/.test(row.receipt_proof)){
            store.delete(row.event_ref);
          }else rows.push(row);
        }
        value=work(store,rows.sort((a,b)=>a.observed_epoch-b.observed_epoch));
      };
      tx.oncomplete=()=>resolve(value);
      tx.onerror=tx.onabort=()=>reject(Error('Receipt storage unavailable'));
    });
  }catch{/* Private browsing or storage pressure must not suppress the live receipt. */}
  finally{db?.close();}
}
async function phoneSignedOutcome(payload,result,kind){
  try{
    if(!self.indexedDB||!self.crypto?.subtle)return null;
    const encode=value=>new TextEncoder().encode(value);
    const observed_epoch=Math.floor(Date.now()/1000);
    const key=await self.crypto.subtle.importKey('raw',await self.crypto.subtle.digest('SHA-256',encode(payload.receipt_token)),
      {name:'HMAC',hash:'SHA-256'},false,['sign']);
    const message=['vp3-receipt-v1',payload.event_ref,kind,result,observed_epoch].join(':');
    const sig=await self.crypto.subtle.sign('HMAC',key,encode(message));
    const receipt_proof=Array.from(new Uint8Array(sig),byte=>byte.toString(16).padStart(2,'0')).join('');
    const proof={event_ref:payload.event_ref,observed_epoch,kind,preview_result:result,receipt_proof};
    await phoneReceiptStore((store,rows)=>{
      if(rows.length>=64&&!rows.some(r=>r.event_ref===proof.event_ref))store.delete(rows[0].event_ref);
      store.put(proof);
    });
    return proof;
  }catch{return null;}
}
async function phonePostReceipt(body,immediate){
  const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),5000);
  try{
    const send=()=>fetch(phoneReceiptURL.href,{method:'POST',keepalive:true,credentials:'omit',mode:'same-origin',cache:'no-store',redirect:'error',referrerPolicy:'strict-origin',signal:controller.signal,
      headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify(body)});
    let response;
    try{response=await send();}catch(error){if(controller.signal.aborted)throw error;}
    if(immediate&&(!response||[502,503,504].includes(response.status)))response=await send();
    if(!response)return false;
    if(response.ok)return typeof response.json!=='function'||(await response.json()).ok===true;
    return [400,401,403,404,409,410,422].includes(response.status);
  }catch{return false;}
  finally{clearTimeout(timer);}
}
function phoneForgetOutcome(proof){
  return phoneReceiptStore((store,rows)=>{
    if(rows.some(row=>row.event_ref===proof.event_ref&&row.receipt_proof===proof.receipt_proof))store.delete(proof.event_ref);
  });
}
async function phonePushOutcome(payload,result,kind='displayed'){
  const proof=await phoneSignedOutcome(payload,result,kind);
  const done=await phonePostReceipt({event_ref:payload.event_ref,receipt_token:payload.receipt_token,kind,preview_result:result},true);
  if(done&&proof)await phoneForgetOutcome(proof);
}
let phoneReceiptFlush=null;
function phoneFlushReceipts(onPush=false){
  if(phoneReceiptFlush)return phoneReceiptFlush;
  phoneReceiptFlush=(async()=>{
    const muted=await caches.has(muteKey);
    const rows=await phoneReceiptStore((store,rows)=>{
      if(muted){store.clear();return [];}
      // Immediate transport already retried these. Fresh pushes should not
      // each replay them. App open and reconnect can retry immediately.
      return rows.filter(row=>!showing.has(row.event_ref)&&(!onPush||Date.now()/1000-row.observed_epoch>=15)).slice(0,8);
    });
    for(const row of rows||[]){
      if(await caches.has(muteKey))break;
      if(await phonePostReceipt(row,false))await phoneForgetOutcome(row);
      else break;
    }
  })().catch(()=>{}).finally(()=>{phoneReceiptFlush=null;});
  return phoneReceiptFlush;
}
function phonePushWindow(client){
  try{const url=new URL(client.url);return url.origin===phoneAppURL.origin&&url.pathname===phoneAppURL.pathname&&!url.username&&!url.password;}catch(_error){return false;}
}
async function phonePushOpen(reference){
  const target=new URL(phoneAppURL.href);target.searchParams.set('push_event',reference);
  let windows=[];try{windows=await self.clients.matchAll({type:'window',includeUncontrolled:true});}catch(_error){}
  const candidates=windows.filter(phonePushWindow).slice(0,30).sort((a,b)=>Number(Boolean(b.focused))-Number(Boolean(a.focused)));
  for(const client of candidates){
    try{
      // Reload this exact app route to let its normal HttpOnly device session
      // resolve the opaque event. No push field can supply a URL or an action.
      if(typeof client.navigate!=='function'||typeof client.focus!=='function')continue;
      const opened=await client.navigate(target.href);
      if(opened&&phonePushWindow(opened)&&typeof opened.focus==='function'){await opened.focus();return;}
    }catch(_error){/* The tab may have closed between lookup and navigation. */}
  }
  if(typeof self.clients.openWindow==='function')await self.clients.openWindow(target.href);
}
const shoppingAssets=['phone-offline-shopping.html','phone-offline-shopping.js','phone-offline-shopping.css'].map(name=>new URL(name,phoneAppURL).href);
const shellCache='vp3-shopping-v2:'+phoneAppURL.pathname;
self.addEventListener('fetch',event=>{
  const req=event.request,url=new URL(req.url);
  if(!phonePushScope()||req.method!=='GET'||url.origin!==phoneAppURL.origin)return;
  if(shoppingAssets.includes(url.href)){
    event.respondWith(caches.open(shellCache).then(async cache=>(await cache.match(req))||fetch(req)));return;
  }
  if(req.mode==='navigate'&&url.pathname===phoneAppURL.pathname&&(!url.search||url.search==='?shopping=offline')){
    event.respondWith(fetch(req).catch(async()=>(await (await caches.open(shellCache)).match(shoppingAssets[0]))||Response.error()));
  }
});
self.addEventListener('install',event=>{event.waitUntil(caches.open(shellCache).then(cache=>cache.addAll(shoppingAssets)).catch(()=>{}).then(()=>self.skipWaiting()));});
self.addEventListener('activate',event=>{event.waitUntil(caches.delete('vp3-shopping-v1:'+phoneAppURL.pathname).then(()=>self.clients.claim()));});
let namedBinding='',namedPending=null;
self.addEventListener('message',event=>{
  if(event.data?.type==='vp3-flush-receipts'&&phonePushScope()&&phonePushWindow(event.source)){
    event.waitUntil(phoneFlushReceipts());return;
  }
  if(event.data?.type!=='vp3-named-alerts'||!Number.isSafeInteger(event.data.revision)||!phonePushScope()||!phonePushWindow(event.source))return;
  if(namedPending){event.waitUntil(namedPending);return;}
  const announce=async()=>{
    const sub=await self.registration.pushManager.getSubscription();
    if(!sub)return;
    const binding=sub.endpoint+'#'+event.data.revision;
    if(binding===namedBinding)return;
    const digest=await self.crypto.subtle.digest('SHA-256',new TextEncoder().encode(sub.endpoint));
    const hash=Array.from(new Uint8Array(digest),byte=>byte.toString(16).padStart(2,'0')).join('');
    const response=await fetch(phonePreviewURL.href,{method:'POST',credentials:'same-origin',mode:'same-origin',cache:'no-store',
      signal:AbortSignal.timeout(5000),redirect:'error',referrerPolicy:'strict-origin',headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
      body:JSON.stringify({action:'push_named_alerts',endpoint_hash:hash})});
    if(response.ok && (await response.json()).named_alerts===true)namedBinding=binding;
  };
  namedPending=announce().catch(()=>{}).finally(()=>{namedPending=null;});
  event.waitUntil(namedPending);
});
// In-flight work and visible alerts are deduplicated independently of delivery receipts.
const showing=new Map(),recentlyShown=new Set();
const muteKey='vp3-phone-notifications-off:'+phoneAppURL.pathname;
async function phonePushVisible(tag){
  if(!self.registration.getNotifications)return false;
  try{return (await self.registration.getNotifications({tag})).some(item=>item.tag===tag);}
  catch{return false;}
}
async function phonePushShow(payload){
  const ref=payload.event_ref,tag='vp3-phone-'+ref;
  if(recentlyShown.has(ref)||await caches.has(muteKey)||await phonePushVisible(tag))return;
  if(await phoneReceiptStore((_store,rows)=>rows.some(r=>r.event_ref===ref&&r.kind==='displayed')))return;
  const preview=await phonePushBackgroundAction(payload,await phonePushActivityPreview(payload));
  if(['duplicate','withdrawn'].includes(preview.reason)||await caches.has(muteKey))return;
  // A definitive access or source denial always wins. Temporary transport
  // errors can use the encrypted, device-authorized caption from dispatch.
  const bundled=payload.display && !preview.body && (preview.useDispatch||preview.reason==='no_template');
  const display=preview.body?preview:bundled?payload.display:
    preview.reason==='private'?{title:'VP3 Phone',body:'Notification details are hidden by your privacy setting.'}:null;
  if(!display){
    if(preview.useDispatch||preview.reason==='no_template')await phonePushOutcome(payload,'preview_failed','not_displayed');
    return;
  }
  const options={body:display.body,icon:new URL('./assets/phone-pwa/icon-192.png',self.location.href).href,
    tag,renotify:false,silent:false,data:{v:1,event_ref:ref}};
  try{
    await self.registration.showNotification(preview.title||display.title,options);
  }catch(error){
    await phonePushOutcome(payload,'display_failed','not_displayed');
    throw error;
  }
  recentlyShown.add(ref);
  if(recentlyShown.size>128)recentlyShown.delete(recentlyShown.values().next().value);
  await phonePushOutcome(payload,bundled?'dispatch_action':preview.reason??'activity');
}
self.addEventListener('push',event=>{
  const payload=phonePushPayload(event);
  if(!payload)return;
  const ref=payload.event_ref;
  if(!showing.has(ref))showing.set(ref,phonePushShow(payload).finally(()=>showing.delete(ref)));
  event.waitUntil(Promise.all([showing.get(ref),phoneFlushReceipts(true)]));
});
self.addEventListener('notificationclick',event=>{
  event.notification.close();const data=event.notification.data;
  if(event.action||!phonePushScope()||data?.v!==1||!phonePushRef(data.event_ref)||Object.keys(data).some(key=>!['v','event_ref'].includes(key))||event.notification.tag!=='vp3-phone-'+data.event_ref)return;
  event.waitUntil(caches.has(muteKey).then(off=>off?undefined:phonePushOpen(data.event_ref)).catch(()=>{}));
});
