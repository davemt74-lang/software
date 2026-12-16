'use strict';
// This scope never fetches or caches Chat pages, mail, credentials or attachments.
const chat=new URL('./chat.php',self.location.href);
const endpoint=new URL('./api/main-feed-push-v1.php',self.location.href);
const ref=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
const route=data=>data?.v===1&&ref(data.event)&&ref(data.installation)&&Number.isSafeInteger(data.agent)&&data.agent>=0
  &&Number.isSafeInteger(data.conversation)&&data.conversation>0&&Number.isSafeInteger(data.message)&&data.message>=0;
const enabled=id=>caches.has('vp3-main-on:'+chat.pathname+':'+id);
const showing=new Set();
self.addEventListener('install',event=>event.waitUntil(self.skipWaiting()));
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));
async function display(value){
  const {installation,event,agent,conversation,message,title,body,proof}=value;
  if(!await enabled(installation))return;
  const tag='vp3-main-'+event;
  const data={v:1,installation,event,agent,conversation,message};
  await self.registration.showNotification(title,{body,tag,data,renotify:false,
    icon:new URL('./assets/phone-pwa/icon-192.png',self.location.href).href});
  // Transport acceptance does not confirm display. Report only after the OS call succeeds.
  const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),4000);
  try{
    await fetch(endpoint.href,{method:'POST',mode:'same-origin',credentials:'omit',cache:'no-store',redirect:'error',
      referrerPolicy:'strict-origin',signal:controller.signal,headers:{'Content-Type':'application/json','X-VP3-Main':'1'},
      body:JSON.stringify({action:'displayed',event,proof})});
  }catch{/* A missing acknowledgement must never cause a second alert. */}
  finally{clearTimeout(timer);}
}
self.addEventListener('push',event=>{
  if(self.registration.scope!==chat.href)return;
  let value;
  try{value=event.data.json();}catch{return;}
  if(!route(value)||typeof value.proof!=='string'||!/^[A-Za-z0-9_-]{43}$/.test(value.proof)
    ||typeof value.title!=='string'||!value.title.trim()||Array.from(value.title).length>40
    ||typeof value.body!=='string'||!value.body.trim()||Array.from(value.body).length>160||showing.has(value.event))return;
  showing.add(value.event);
  if(showing.size>128)showing.delete(showing.values().next().value);
  event.waitUntil(display(value).catch(error=>{showing.delete(value.event);throw error;}));
});
self.addEventListener('notificationclick',event=>{
  event.notification.close();
  const data=event.notification.data;
  if(event.action||self.registration.scope!==chat.href||!route(data)||event.notification.tag!=='vp3-main-'+data.event)return;
  const dest=new URL(chat.href);
  dest.searchParams.set('agent',String(data.agent||'system'));
  dest.searchParams.set('conversation_id',String(data.conversation));
  if(data.message)dest.searchParams.set('message_id',String(data.message));
  // Chat checks the signed-in owner and message. Never accept a route from the wire.
  event.waitUntil(self.clients.openWindow(dest.href));
});
