import assert from 'node:assert/strict';
import fs from 'node:fs';
import {createHmac,webcrypto} from 'node:crypto';
import vm from 'node:vm';
const source=fs.readFileSync(new URL('../phone-service-worker-v1.js',import.meta.url),'utf8');
const reference='a'.repeat(32),token=Buffer.alloc(32,17).toString('base64url');
const payload={v:1,event_ref:reference,receipt_token:token};
const defer=()=>{let resolve,reject;const promise=new Promise((a,b)=>{resolve=a;reject=b;});return {promise,resolve,reject};};
const flush=async()=>{for(let i=0;i<24;i++)await Promise.resolve();};
function setup(options={}){
 const base=options.base||'https://phone.test/vp3/',script=new URL('phone-service-worker-v1.js',base),app=new URL('phone-location.php',base);
 const handlers=new Map(),shown=[],requests=[],previews=[],opened=[],timers=new Map(),facts={skip:0,claim:0,matches:0};
 const self={location:script,registration:{scope:options.scope||app.href,showNotification:(title,data)=>{shown.push({title,...structuredClone(data)});return options.show?options.show(title,data):Promise.resolve();}},
  clients:{claim:async()=>{facts.claim++;},matchAll:async value=>{facts.matches++;assert.deepEqual(JSON.parse(JSON.stringify(value)),{type:'window',includeUncontrolled:true});return options.clients||[];},openWindow:async url=>{opened.push(url);return null;}},
  skipWaiting:async()=>{facts.skip++;},addEventListener:(name,fn)=>handlers.set(name,fn)};
 if(options.auth){self.crypto=webcrypto;self.registration.pushManager={getSubscription:async()=>({endpoint:'https://push.test/sub-one',getKey:name=>name==='auth'?options.auth:null})};}
 if(['subscription','auth'].includes(options.missing)){self.crypto=webcrypto;self.registration.pushManager={getSubscription:async()=>options.missing==='subscription'?null:{getKey:()=>null}};}
 if(options.visible)self.registration.getNotifications=async({tag})=>[{tag}];
 const sandbox={self,TextEncoder,btoa,URL,JSON,Object,Array,Number,String,RegExp,Promise,AbortController,AbortSignal,
  fetch:async(url,request)=>{
    if(new URL(url).pathname.endsWith('/phone-location-v1.php')){
      previews.push({url,request});return options.preview?options.preview(url,request):{ok:true,json:async()=>({ok:true,activity_preview:{title:"Juniper",body:"Dave asked for a photo."}})};
    }
    if(new URL(url).pathname.endsWith('/phone-push-action-preview-v1.php'))return options.background(url,request);
    requests.push({url,request});return options.fetch?options.fetch(url,request):{ok:true,status:200};
  },
  setTimeout:(fn,ms)=>{const id=Symbol('timeout');timers.set(id,{fn,ms});return id;},clearTimeout:id=>timers.delete(id)};
 sandbox.caches={has:async key=>Boolean(options.muted)&&key==='vp3-phone-notifications-off:'+app.pathname,delete:async key=>assert.equal(key,'vp3-shopping-v1:'+app.pathname),open:async name=>{assert.equal(name,'vp3-shopping-v2:'+app.pathname);return {addAll:async urls=>assert.deepEqual(Array.from(urls),['html','js','css'].map(ext=>new URL('phone-offline-shopping.'+ext,app).href))};}};
 for(const key of ['indexedDB','navigator','localStorage','sessionStorage'])Object.defineProperty(sandbox,key,{get(){throw Error('Forbidden background state or sensors: '+key);}});
 vm.runInNewContext(source,sandbox);
 const fire=(name,fields={})=>{const waits=[],event={...fields,waitUntil:promise=>waits.push(Promise.resolve(promise))};handlers.get(name)(event);return {event,promise:Promise.all(waits)};};
 const push=value=>fire('push',{data:value===undefined?undefined:{text:()=>typeof value==='string'?value:JSON.stringify(value)}});
 const click=(notification=shown.at(-1),action='')=>{let closed=0;const fired=fire('notificationclick',{action,notification:{...notification,close:()=>{closed++;}}});return {...fired,closed:()=>closed};};
 return {handlers,shown,requests,previews,opened,facts,timers,app,fire,push,click,expire:(ms=5000)=>{for(const [id,timer] of [...timers]){timers.delete(id);assert.equal(timer.ms,ms);timer.fn();}}};
}
let checks=0;async function test(name,fn){await fn();checks++;console.log('PASS '+name);}
await test('installation lifecycle keeps the exact existing scope and caches only the three public shopping shell assets',async()=>{
 const b=setup();await b.fire('install').promise;await b.fire('activate').promise;assert.equal(b.facts.skip,1);assert.equal(b.facts.claim,1);assert.deepEqual([...b.handlers.keys()],['fetch','install','activate','message','push','notificationclick']);assert.equal(b.requests.length,0);
 for(const [url,method] of [['/api/phone-location-v1.php','GET'],['/vp3/phone-location.php?receive=1','POST'],['/vp3/phone-location.php?push_event=a','GET'],['/vp3/phone-location.php/extra','GET']]){
   b.fire('fetch',{request:{url:new URL(url,b.app).href,method,mode:'navigate'},respondWith(){assert.fail('private request intercepted');}});
 }
});
await test('valid push shows the verified name and event and keeps receipt capability out of notification data',async()=>{
 const b=setup();await b.push(payload).promise;assert.equal(b.shown.length,1);const notification=b.shown[0];assert.equal(notification.title,'Juniper');assert.equal(notification.body,'Dave asked for a photo.');assert.equal(notification.silent,false);assert.equal(notification.renotify,false);assert.equal(notification.tag,'vp3-phone-'+reference);assert.deepEqual(notification.data,{v:1,event_ref:reference});assert.equal(notification.icon,'https://phone.test/vp3/assets/phone-pwa/icon-192.png');assert.equal(Object.hasOwn(notification,'actions'),false);assert.equal(JSON.stringify(notification).includes(token),false);
});
await test('authenticated preview gives a fixed preset title and preserves the existing tap',async()=>{
 const b=setup({preview:()=>({ok:true,json:async()=>({ok:true,trip_delay_minutes:10,name:'Private name',url:'/admin'})})});
 await b.push(payload).promise;
 assert.equal(b.previews.length,1);const {url,request}=b.previews[0];
 assert.equal(url,'https://phone.test/vp3/api/phone-location-v1.php');assert.equal(request.credentials,'same-origin');assert.equal(request.referrerPolicy,'strict-origin');
 assert.equal(request.redirect,'error');assert.equal(request.headers['X-VP3-Phone'],'1');
 assert.deepEqual(JSON.parse(request.body),{action:'push_preview',event_ref:reference});
 assert.equal(b.shown[0].title,'Running late');assert.equal(b.shown[0].body,'Running about 10 minutes late.');
 assert.deepEqual(b.shown[0].data,{v:1,event_ref:reference});assert.doesNotMatch(JSON.stringify(b.shown),/Private name|\/admin/);
 await b.click().promise;assert.deepEqual(b.opened,[b.app.href+'?push_event='+reference]);
});
await test('a temporary preview failure recovers before the single alert is displayed',async()=>{
 const caption={title:'Longfellow',body:'Dave has requested a photo. “Can you show me the new sign?”'};
 let attempts=0;
 const b=setup({preview:()=>++attempts===1?{ok:false,status:503}:{ok:true,json:async()=>({ok:true,activity_preview:caption})}});
 await b.push(payload).promise;
 assert.equal(b.previews.length,2);assert.equal(b.shown.length,1);assert.equal(b.shown[0].body,caption.body);
 assert.equal(b.shown[0].title,caption.title);assert.equal(b.timers.size,0);
});
await test('a current agent activity shows its title and summary with a fixed tap target',async()=>{
 const caption={title:'Image ready · Album cover',body:'3 generated images are ready.'};
 const b=setup({preview:()=>({ok:true,json:async()=>({ok:true,activity_preview:{...caption,url:'/admin'}})})});
 await b.push(payload).promise;assert.equal(b.shown[0].title,caption.title);assert.equal(b.shown[0].body,caption.body);
 assert.deepEqual(b.shown[0].data,{v:1,event_ref:reference});await b.click().promise;assert.deepEqual(b.opened,[b.app.href+'?push_event='+reference]);
});
await test('a current ETA appears in the authenticated preview without changing push data or navigation',async()=>{
 const arrival=Math.floor(Date.now()/1000)+600;
 const b=setup({preview:()=>({ok:true,json:async()=>({ok:true,trip_eta_arrival_epoch:arrival,sender_name:'Nova',name:'Private name',url:'/admin'})})});
 await b.push(payload).promise;
 assert.equal(b.shown[0].title,'Nova');
 assert.match(b.shown[0].body,/^New estimated arrival · \S/);
 assert.deepEqual(b.shown[0].data,{v:1,event_ref:reference});
 assert.doesNotMatch(JSON.stringify(b.shown),/Private name|\/admin/);
 await b.click().promise;assert.deepEqual(b.opened,[b.app.href+'?push_event='+reference]);
 for(const invalid of [String(arrival),arrival-1200,arrival+8*86400]){
  const rejected=setup({preview:()=>({ok:true,json:async()=>({ok:true,trip_eta_arrival_epoch:invalid})})});
  await rejected.push(payload).promise;assert.equal(rejected.shown.length,0);
 }
});
await test('preview timeout uses a verified dispatch action, unapproved details and missing sessions cannot invent alerts',async()=>{
 const hung=setup({preview:(_url,{signal})=>new Promise((resolve,reject)=>signal.addEventListener('abort',()=>reject(Error('aborted')),{once:true}))});
 const pending=hung.push({...payload,display:{title:'Juniper',body:'Dave sent a file.'}});await flush();hung.expire(750);await pending.promise;
 assert.equal(JSON.parse(hung.requests[0].request.body).preview_result,'dispatch_action');assert.equal(hung.shown[0].title,'Juniper');assert.equal(hung.shown[0].body,'Dave sent a file.');assert.deepEqual(hung.shown[0].data,{v:1,event_ref:reference});
 for(const preview of [()=>({ok:false,status:401}),()=>({ok:true,json:async()=>({ok:true,trip_delay_minutes:60})})]){
  const b=setup({preview});await b.push(payload).promise;assert.equal(b.shown.length,0);assert.equal(b.requests.length,0);
 }
});
await test('display receipt is a bounded credential-free POST to the fixed deployment-local endpoint',async()=>{
 const b=setup();await b.push(payload).promise;assert.equal(b.requests.length,1);const {url,request}=b.requests[0];assert.equal(url,'https://phone.test/vp3/api/phone-push-receipt-v1.php');assert.equal(request.method,'POST');assert.equal(request.credentials,'omit');assert.equal(request.mode,'same-origin');assert.equal(request.cache,'no-store');assert.equal(request.redirect,'error');assert.equal(request.referrerPolicy,'strict-origin');assert.equal(request.headers['X-VP3-Phone'],'1');assert.equal(request.headers['Content-Type'],'application/json');assert.deepEqual(JSON.parse(request.body),{event_ref:reference,receipt_token:token,kind:'displayed',preview_result:'activity'});assert.equal(b.timers.size,0);
});
await test('installed phone gets an action-specific alert when its background fetch lacks a pairing cookie',async()=>{
 const auth=Buffer.alloc(16,7);
 const b=setup({auth,preview:()=>({ok:false,status:401}),background:(_url,request)=>{
   assert.equal(request.credentials,'omit');assert.equal(request.referrerPolicy,'strict-origin');assert.deepEqual(JSON.parse(request.body),{event_ref:reference,
     proof:createHmac('sha256',auth).update('vp3-phone-action-preview-v1:'+reference).digest('base64url')});
   return {ok:true,json:async()=>({ok:true,activity_preview:{title:'My Agent',body:'My Agent prepared an email draft.'}})};
 }});
 await b.push(payload).promise;assert.equal(b.shown[0].title,'My Agent');assert.match(b.shown[0].body,/email draft/);
 assert.equal(JSON.parse(b.requests[0].request.body).preview_result,'background_action');
});
await test('only the paired app page advertises this worker for the active push subscription',async()=>{
 const b=setup({auth:Buffer.alloc(16,7),preview:()=>({ok:true,json:async()=>({named_alerts:true})})});
 const data={type:'vp3-named-alerts',revision:1};
 await b.fire('message',{data,source:{url:'https://other.test/phone-location.php'}}).promise;
 assert.equal(b.previews.length,0);
 for(let i=0;i<2;i++)await b.fire('message',{data,source:{url:b.app.href}}).promise;
 assert.equal(b.previews.length,1);
 const {request}=b.previews[0],body=JSON.parse(request.body);
 assert.equal(request.credentials,'same-origin');assert.equal(request.referrerPolicy,'strict-origin');assert.equal(body.action,'push_named_alerts');
 assert.match(body.endpoint_hash,/^[a-f0-9]{64}$/);assert.equal(request.body.includes('push.test'),false);
});
await test('the configured agent and action survive failed live previews with Chat closed',async()=>{
 const display={title:'Juniper',body:'Juniper prepared an email draft.'};
 const b=setup({auth:Buffer.alloc(16,4),preview:()=>({ok:false,status:401}),background:()=>{throw Error('offline');}});
 await b.push({...payload,display}).promise;
 assert.equal(b.shown[0].title,display.title);assert.equal(b.shown[0].body,display.body);
 assert.equal(JSON.parse(b.requests[0].request.body).preview_result,'dispatch_action');
 await b.click().promise;assert.deepEqual(b.opened,[b.app.href+'?push_event='+reference]);
});
await test('a sleeping installation without a holder cookie or readable PushManager still displays its encrypted action once',async()=>{
 const display={title:'Juniper',body:'New email in Gmail.'};
 for(const missing of ['manager','subscription','auth']){
   const b=setup({preview:()=>({ok:false,status:401}),missing});
   await b.push({...payload,display}).promise;
   await b.push({...payload,display}).promise;
   assert.equal(b.shown.length,1,missing);
   assert.equal(b.shown[0].body,display.body);
   assert.equal(JSON.parse(b.requests[0].request.body).preview_result,'dispatch_action');
   await b.click().promise;
   assert.deepEqual(b.opened,[b.app.href+'?push_event='+reference]);
 }
});
await test('live rename wins and private or withdrawn previews suppress the dispatch caption',async()=>{
 const display={title:'Old name',body:'Prepared an email draft.'};
 for(const [value,title] of [[{activity_preview:{title:'New name',body:'Draft ready.'}},'New name'],
   [{preview_result:'private'},'VP3 Phone'],[{preview_result:'unavailable'},null],
   [{sender_name:'New name',preview_result:'no_template'},'New name']]){
   const b=setup({preview:()=>({ok:true,json:async()=>({ok:true,...value})})});
   await b.push({...payload,display}).promise;
   if(title===null){assert.equal(b.shown.length,0);continue;}
   assert.equal(b.shown[0].title,title);
   if(value.preview_result==='no_template')assert.equal(b.shown[0].body,display.body);
   else assert.notEqual(b.shown[0].body,display.body);
 }
});
await test('Off suppresses an in-flight alert even with a valid agent caption',async()=>{
 const b=setup({muted:true,preview:()=>({ok:true,json:async()=>({ok:true,activity_preview:{title:'Juniper',body:'A draft is ready.'}})})});
 await b.push(payload).promise;assert.equal(b.shown.length,0);assert.equal(b.requests.length,0);
});
await test('a temporary receipt failure retries without displaying another notification',async()=>{
 let attempts=0;const b=setup({fetch:()=>({ok:++attempts===2,status:attempts===2?200:503})});
 await b.push(payload).promise;assert.equal(b.shown.length,1);assert.equal(attempts,2);
 assert.ok(b.requests.every(e=>e.request.keepalive===true));
});
await test('no displayed receipt is sent before notification rendering succeeds',async()=>{
 const gate=defer(),b=setup({show:()=>gate.promise}),pending=b.push(payload);await flush();assert.equal(b.shown.length,1);assert.equal(b.requests.length,0);gate.resolve();await pending.promise;assert.equal(b.requests.length,1);
});
await test('a rejected display reports only a fixed failure and a later confirmed display can recover',async()=>{
 let blocked=true;
 const b=setup({show:()=>blocked?Promise.reject(Error('OS denied display')):Promise.resolve()});
 await assert.rejects(b.push(payload).promise,/OS denied display/);assert.equal(b.shown.length,1);assert.equal(b.requests.length,1);
 assert.deepEqual(JSON.parse(b.requests[0].request.body),{event_ref:reference,receipt_token:token,kind:'not_displayed',preview_result:'display_failed'});
 blocked=false;await b.push(payload).promise;assert.equal(JSON.parse(b.requests[1].request.body).kind,'displayed');
});
await test('receipt transport failures allow one bounded retry and leave the visible notification intact',async()=>{
 for(const response of [()=>Promise.reject(Error('offline')),()=>({ok:false,status:503})]){const b=setup({fetch:response});await b.push(payload).promise;assert.equal(b.shown.length,1);assert.equal(b.requests.length,2);assert.equal(b.timers.size,0);}
});
await test('a hung receipt request aborts after its bounded lifetime',async()=>{
 const b=setup({fetch:(_url,{signal})=>new Promise((resolve,reject)=>signal.addEventListener('abort',()=>reject(new DOMException('aborted','AbortError')),{once:true}))}),pending=b.push(payload);await flush();assert.equal(b.shown.length,1);assert.equal(b.timers.size,1);b.expire();await pending.promise;assert.equal(b.requests[0].request.signal.aborted,true);assert.equal(b.requests.length,1);
});
await test('missing malformed oversized and unknown payloads never show a placeholder or create a navigation capability',async()=>{
 const invalid=[undefined,'{',null,[],{},'x'.repeat(1025),{...payload,v:2},{...payload,event_ref:'../../admin.php'},{...payload,event_ref:'A'.repeat(32)},{...payload,receipt_token:'x'.repeat(43)},{...payload,url:'https://private.invalid/secret'},{...payload,device_id:'d'.repeat(32)},{...payload,title:'Private Chat text',body:'private transcript',actions:[{action:'call'}]}];
 for(const value of invalid){const b=setup();const result=b.push(value);if(result.promise)await result.promise;
  assert.equal(b.shown.length,0);assert.equal(b.requests.length,0);assert.equal(b.previews.length,0);assert.equal(b.opened.length,0);}
});
await test('unexpected worker scope cannot show an alert, navigate or issue a receipt',async()=>{
 const b=setup({scope:'https://phone.test/'});const result=b.push(payload);if(result.promise)await result.promise;
 assert.equal(b.shown.length,0);assert.equal(b.opened.length,0);assert.equal(b.requests.length,0);
});
await test('concurrent and replayed pushes show once, distinct references remain independent',async()=>{
 const gate=defer(),b=setup({show:()=>gate.promise});
 const burst=Array.from({length:8},()=>b.push(payload).promise);
 await flush();assert.equal(b.shown.length,1);gate.resolve();await Promise.all(burst);
 await b.push(payload).promise;assert.equal(b.shown.length,1);assert.equal(b.requests.length,1);assert.equal(b.previews.length,1);
 assert.ok(b.shown[0].silent===false&&b.shown[0].renotify===false);
 await b.push({...payload,event_ref:'b'.repeat(32)}).promise;assert.equal(b.shown.length,2);assert.notEqual(b.shown[0].tag,b.shown[1].tag);
});
await test('a restarted worker respects a recorded display or a still-visible matching OS tag',async()=>{
 const display={title:'Juniper',body:'Dave requested a photo.'};
 for(const background of [false,true]){
   const seen=()=>({ok:true,json:async()=>({ok:true,already_seen:true,activity_preview:display})});
   const b=setup({auth:Buffer.alloc(16,4),preview:background?()=>({ok:false,status:401}):seen,background:seen});
   await b.push({...payload,display}).promise;assert.equal(b.shown.length,0);assert.equal(b.requests.length,0);
 }
 const b=setup({visible:true});await b.push(payload).promise;
 assert.equal(b.shown.length,0);assert.equal(b.previews.length,0);assert.equal(b.requests.length,0);
});
await test('live revocation always wins over the bundled caption and background fallback',async()=>{
 for(const preview of [()=>({ok:false,status:403}),()=>({ok:false,status:410}),()=>({ok:true,json:async()=>({ok:true,preview_result:'unavailable'})})]){
   let fallback=0;
   const b=setup({auth:Buffer.alloc(16,4),preview,background:()=>{fallback++;throw Error('offline');}});
   await b.push({...payload,display:{title:'Juniper',body:'Old action.'}}).promise;
   assert.equal(fallback,0);assert.equal(b.shown.length,0);assert.equal(b.requests.length,0);
 }
});
await test('a temporary preview outage reports missing text or uses the encrypted action when present',async()=>{
 const b=setup({preview:()=>({ok:false,status:429})});
 await b.push(payload).promise;assert.equal(b.shown.length,0);
 assert.equal(JSON.parse(b.requests[0].request.body).preview_result,'preview_failed');
 await b.push({...payload,display:{title:'Juniper',body:'Dave requested a photo.'}}).promise;
 assert.equal(b.shown[0].body,'Dave requested a photo.');assert.equal(JSON.parse(b.requests[1].request.body).preview_result,'dispatch_action');
});
await test('a valid tap opens only the exact app with a bounded opaque reference',async()=>{
 const b=setup();await b.push(payload).promise;const click=b.click();await click.promise;assert.equal(click.closed(),1);assert.deepEqual(b.opened,['https://phone.test/vp3/phone-location.php?push_event='+reference]);assert.equal(b.requests.length,1,'A tap does not send a capability-based opened receipt or fetch private source');
});
await test('an existing exact-app window navigates and focuses through the authenticated route',async()=>{
 const actions=[];const client={url:'https://phone.test/vp3/phone-location.php?old=1#fragment',focused:true,navigate:async url=>{actions.push(['navigate',url]);client.url=url;return client;},focus:async()=>{actions.push(['focus']);return client;}};
 const b=setup({clients:[client]});await b.push(payload).promise;await b.click().promise;assert.deepEqual(actions,[['navigate','https://phone.test/vp3/phone-location.php?push_event='+reference],['focus']]);assert.equal(b.opened.length,0);
});
await test('foreign origin sibling prefix credentialed and encoded paths are never selected as the Phone app',async()=>{
 let touched=0;const urls=['https://other.test/vp3/phone-location.php','https://phone.test/vp3/chat.php','https://phone.test/vp3/phone-location.php/extra','https://phone.test/vp3/phone-location.php.evil','https://user@phone.test/vp3/phone-location.php','https://phone.test/vp3/%70hone-location.php','javascript:alert(1)'];
 const clients=urls.map(url=>({url,navigate:async()=>{touched++;},focus:async()=>{touched++;}}));const b=setup({clients});await b.push(payload).promise;await b.click().promise;assert.equal(touched,0);assert.deepEqual(b.opened,[b.app.href+'?push_event='+reference]);
});
await test('a stale window or failed navigation falls back to opening the same fixed app route',async()=>{
 for(const navigate of [async()=>{throw Error('closed');},async()=>null,async()=>({url:'https://untrusted.invalid/',focus:()=>{throw Error('foreign focus');}})]){const b=setup({clients:[{url:'https://phone.test/vp3/phone-location.php',navigate,focus:async()=>{}}]});await b.push(payload).promise;await b.click().promise;assert.deepEqual(b.opened,[b.app.href+'?push_event='+reference]);}
});
await test('unsupported actions forged tags and injected notification data cannot navigate',async()=>{
 for(const entry of [{action:'call',data:{v:1,event_ref:reference},tag:'vp3-phone-'+reference},{action:'',data:{v:1,event_ref:reference,url:'/admin'},tag:'vp3-phone-'+reference},{action:'',data:{v:1,event_ref:reference},tag:'another-app'},{action:'',data:{v:1,event_ref:'%2f%2fevil'},tag:'vp3-phone-%2f%2fevil'}]){const b=setup();await b.click(entry,entry.action).promise;assert.equal(b.opened.length,0);assert.equal(b.facts.matches,0);assert.equal(b.requests.length,0);}
});
await test('root and nested deployments derive their own exact app and receipt paths',async()=>{
 for(const base of ['https://phone.test/','https://phone.test/apps/vp3/']){const b=setup({base});await b.push(payload).promise;await b.click().promise;assert.equal(b.requests[0].url,base+'api/phone-push-receipt-v1.php');assert.equal(b.opened[0],base+'phone-location.php?push_event='+reference);}
});
console.log('PHONE_PUSH_SERVICE_WORKER_V1=PASS ('+checks+' cases; actual shipped worker, visible alerts, fixed routes and bounded receipts)');
