import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {spawnSync} from 'node:child_process';
import {createECDH,createHash,webcrypto} from 'node:crypto';
const source=fs.readFileSync(new URL('../phone-push-subscriptions-v1.js',import.meta.url),'utf8');
const ecdh=createECDH('prime256v1');ecdh.generateKeys();const publicKey=ecdh.getPublicKey().toString('base64url'),keyId=createHash('sha256').update(publicKey).digest('hex');
const endpoint='https://web.push.apple.com/Qphone-ui-fixture',endpointHash=createHash('sha256').update(endpoint).digest('hex'),eventRef='a'.repeat(32),requestId='11111111-2222-4333-8444-555555555555';
const defer=()=>{let resolve,reject;const promise=new Promise((a,b)=>{resolve=a;reject=b;});return {promise,resolve,reject};};
const flush=async()=>{for(let i=0;i<8;i++)await new Promise(resolve=>setImmediate(resolve));};
class Events{
 constructor(){this.handlers={};}addEventListener(name,fn){(this.handlers[name]??=[]).push(fn);}emit(name,event={}){return Promise.all((this.handlers[name]||[]).map(fn=>fn(event)));}
}
class Element extends Events{constructor(id){super();this.id=id;this.hidden=false;this.disabled=false;this.textContent='';}}
function fixture(){return {id:'d'.repeat(32),status:'approved',generation:8,push:{default_enabled:true,single_switch:true,state:'registered',revision:4,enrollment_enabled:true,delivery_ready:true,key_id:keyId,application_server_key:publicKey,endpoint_hash:endpointHash,delivery:{enabled:true,ready:true,worker:{state:'observed',last_observed_epoch:Math.floor(Date.now()/1000),transport_ready:true},last_test:null}}};}
function receipt(device,overrides={}){const now=Math.floor(Date.now()/1000);return {event_ref:eventRef,device_id:device.id,subscription_revision:device.push.revision,state:'queued',attempts:0,created_epoch:now-5,expires_epoch:now+300,provider_accepted_epoch:0,client_observed_epoch:0,opened_epoch:0,retry_at:0,last_code:'',...overrides};}
function setup(options={}){
 const location=new URL(options.url||'https://phone.test/vp3/phone-location.php'),window=new Events(),document=new Events(),elements=new Map(),calls=[],resolved=[],unavailable=[],historyCalls=[],observers=[];
 for(const id of ['phone-location','phone-info','phone-lock-screen-mode','phone-lock-screen-control','phone-push-controls','phone-guide-notification-state','phone-notification-switch','phone-notification-value','phone-push-feedback','phone-push-reconnect','phone-push-test','phone-push-test-state'])elements.set(id,new Element(id));
 if(options.noTestElements){elements.delete('phone-push-test');elements.delete('phone-push-test-state');}
 document.getElementById=id=>elements.get(id)||null;document.hidden=Boolean(options.hidden);elements.get('phone-info').hidden=Boolean(options.infoHidden);
 const facts={subscriptions:0,unsubscribed:0,permissionPrompts:0,inspections:0,gesture:false,order:[]};let permission=options.permission||'granted',device=fixture(),handler=options.request||null,registrationError=false,controller;
 const makeSub=()=>({endpoint,options:{userVisibleOnly:true,applicationServerKey:Uint8Array.from(Buffer.from(options.wrongKey?'B'.repeat(87):publicKey,'base64url')).buffer},toJSON:()=>({endpoint,expirationTime:null,keys:{p256dh:publicKey,auth:Buffer.alloc(16,7).toString('base64url')}}),unsubscribe:async()=>{facts.unsubscribed++;facts.order.push('unsubscribe');sub=null;return true;}});
 let sub=options.local===false?null:makeSub();
 const app=new URL('./phone-location.php',location),script=new URL('./phone-service-worker-v1.js',location);
 const registration={scope:options.wrongScope?new URL('./',location).href:app.href,active:{scriptURL:options.wrongScript?new URL('./other-worker.js',location).href:script.href},pushManager:{getSubscription:async()=>{facts.inspections++;if(options.inspectGate)await options.inspectGate.promise;return sub;},subscribe:settings=>{assert.equal(options.automatic===true||facts.gesture,true,'subscription requires granted automatic consent or the original trusted gesture');assert.equal(settings.userVisibleOnly,true);assert.deepEqual(Buffer.from(settings.applicationServerKey),Buffer.from(publicKey,'base64url'));facts.subscriptions++;permission='granted';sub=makeSub();return options.subscribeGate?options.subscribeGate.promise.then(()=>sub):Promise.resolve(sub);}}};
 const navigator={standalone:options.installed!==false,onLine:options.online!==false,serviceWorker:{getRegistration:async url=>{assert.equal(url,app.href);if(registrationError)throw Error('Registration lookup failed');return registration;}}};
 const Notification={get permission(){return permission;},requestPermission(){assert.equal(facts.gesture,true,'permission prompt starts in the trusted gesture');facts.permissionPrompts++;permission='granted';return Promise.resolve('granted');}};
 window.isSecureContext=options.secure!==false;window.matchMedia=()=>({matches:options.installed!==false});window.Notification=Notification;window.PushManager=function(){};
 if(options.unsupported)delete window.PushManager;
 const history={replaceState:(_state,_title,url)=>{historyCalls.push(url);location.href=new URL(url,location).href;}};
 const bind=(next=device,available=true)=>{device=structuredClone(next);controller.bind(device,available);};
 const request=async(action,body)=>{
  calls.push({action,...structuredClone(body)});facts.order.push(action);
  if(handler)return handler(action,body,{device,bind,receipt:overrides=>receipt(device,overrides)});
  if(action==='push_switch'){
   const next=structuredClone(device);next.push.single_switch=true;next.push.default_enabled=body.enabled??next.push.default_enabled;
   if(body.enabled===false){next.push.state='off';next.push.revision++;delete next.push.endpoint_hash;}
   bind(next);return {push:structuredClone(next.push),device:next};
  }
  if(action==='push_register'){const next=structuredClone(device);next.push={...next.push,state:'registered',revision:next.push.revision+1,endpoint_hash:endpointHash};bind(next);return {push:structuredClone(device.push),device:structuredClone(device)};}
  if(action==='push_disable'){const next=structuredClone(device);next.push={...next.push,state:'off',revision:next.push.revision+1};delete next.push.endpoint_hash;bind(next);return {push:structuredClone(device.push),device:structuredClone(device)};}
  if(action==='push_test')return receipt(device);
  if(action==='push_resolve')return receipt(device,{opened_epoch:Math.floor(Date.now()/1000),target:{tab:'info'}});
  throw Error('Unexpected action');
 };
 const crypto={getRandomValues:value=>webcrypto.getRandomValues(value),subtle:{digest:async(algorithm,value)=>{assert.equal(algorithm,'SHA-256');return Uint8Array.from(createHash('sha256').update(Buffer.from(value)).digest()).buffer;}}};
 let clockOffset=0;const ClockDate=class extends Date{static now(){return Date.now()+clockOffset;}};
 const sandbox={window,document,navigator,location,history,Notification,crypto,performance:{now:()=>1000},TextEncoder,Uint8Array,ArrayBuffer,Date:ClockDate,Number,String,Boolean,Promise,Object,Array,Map,Set,RegExp,JSON,URL,
  atob:value=>Buffer.from(value,'base64').toString('binary'),MutationObserver:class{constructor(fn){observers.push(fn);}observe(){}},console};
 for(const name of ['localStorage','sessionStorage','indexedDB'])Object.defineProperty(sandbox,name,{get(){throw Error('Private push state must not be persisted in '+name);}});
 if(options.caches)window.caches=options.caches;
 sandbox.setTimeout=options.setTimeout||setTimeout;sandbox.clearTimeout=clearTimeout;
 vm.runInNewContext(fs.readFileSync(new URL('../phone-connection-health-v1.js',import.meta.url),'utf8'),sandbox);
 vm.runInNewContext(source,sandbox);controller=window.VP3PhonePushSubscriptionsV1({request,onResolved:value=>resolved.push(structuredClone(value)),onUnavailable:()=>unavailable.push(elements.get('phone-push-test-state')?.textContent)});
 const toggle=(enabled,trusted=true)=>{facts.gesture=trusted;const input=elements.get('phone-notification-switch');input.checked=enabled;const pending=input.emit('change',{isTrusted:trusted});facts.gesture=false;return pending;};
 const click=(id,trusted=true)=>{facts.gesture=trusted;const pending=elements.get(id).emit('click',{isTrusted:trusted});facts.gesture=false;return pending;};
 return {window,document,elements,calls,resolved,unavailable,historyCalls,facts,location,registration,controller,bind,click,toggle,get device(){return device;},advanceClock:milliseconds=>{clockOffset+=milliseconds;},setHandler:fn=>handler=fn,setRegistrationError:value=>registrationError=value,setPermission:value=>permission=value,setOnline:value=>navigator.onLine=value,setInfoHidden:value=>{elements.get('phone-info').hidden=value;observers.forEach(fn=>fn());},wake:()=>window.emit('pageshow'),dispose:()=>window.emit('pagehide')};
}
let checks=0;async function test(name,fn){await fn();checks++;console.log('PASS '+name);}
await test('actual PHP delivery projections preserve current blockers alongside historical tests',async()=>{
 const result=spawnSync(process.env.PHP_BINARY||'php',[new URL('./fixtures/phone-notification-status-v1.php',import.meta.url).pathname],{encoding:'utf8'});
 assert.equal(result.status,0,result.stderr||result.stdout);
 const cases=JSON.parse(result.stdout),expected={missing_upgrade:/Database Upgrade/,ready:/Send a test/,credentials:/credentials are unavailable/,stale_worker:/worker has not run recently/,runtime:/PHP 8\.2 or newer/};
 for(const item of cases){
  assert.equal(item.device.push.delivery.state,item.state);
  const b=setup({local:false});b.bind(item.device);await flush();
  const label=b.elements.get('phone-push-test-state').textContent;assert.match(label,expected[item.name]);
  if(['stale_worker','runtime'].includes(item.name))assert.match(label,/Last test:.*was opened/,'past success cannot replace current health');
  await b.dispose();
 }
});
async function ready(options={}){const b=setup(options);b.bind(options.device||fixture(),options.available!==false);await flush();return b;}
await test('a one-off notification worker is distinct from a working schedule',async()=>{
 const device=fixture();device.push.delivery.worker.code='temporary_run';
 const b=await ready({device});
 assert.equal(b.controller.health()[1],'Temporary worker');
 assert.equal(b.elements.get('phone-push-test').disabled,false);
 device.push.delivery.state='worker_unavailable';device.push.delivery.ready=false;
 b.bind(device);await flush();
 assert.equal(b.controller.health()[1],'Worker overdue');
 assert.match(b.controller.health()[2],/Last check-in/);
 assert.equal(b.elements.get('phone-push-test').disabled,true);
 await b.dispose();
});
await test('an On phone can grant permission and reconnect directly without toggling Off',async()=>{
 const b=await ready({permission:'default',local:false,automatic:true});
 const button=b.elements.get('phone-push-reconnect');
 assert.equal(button.hidden,false);assert.equal(button.disabled,false);
 await b.click('phone-push-reconnect',false);assert.equal(b.facts.permissionPrompts,0);
 await b.click('phone-push-reconnect');await flush();
 assert.equal(b.facts.permissionPrompts,1);assert.equal(b.facts.subscriptions,1);
 assert.deepEqual(b.calls.map(row=>row.action),['push_register']);
 assert.equal(button.hidden,true);assert.equal(b.elements.get('phone-push-test').disabled,false);
 await b.dispose();
 const d=fixture();d.push.default_enabled=false;
 const off=await ready({device:d,permission:'default',local:false,automatic:true});
 await off.click('phone-push-reconnect');assert.equal(off.facts.permissionPrompts,0);assert.equal(off.calls.length,0);await off.dispose();
});
await test('the only notification preference starts On and persists Off',async()=>{
 const b=await ready();const toggle=b.elements.get('phone-notification-switch');
 assert.equal(toggle.checked,true);await b.toggle(false);assert.equal(toggle.checked,false);
 assert.equal(b.device.push.default_enabled,false);await b.wake();assert.equal(toggle.checked,false);
});
await test('opening Info only inspects a subscription and never requests permission or sends a test',async()=>{
 const b=await ready();assert.equal(b.facts.subscriptions,0);assert.equal(b.facts.permissionPrompts,0);assert.equal(b.calls.length,0);assert.equal(b.elements.get('phone-push-test').disabled,false);assert.match(b.elements.get('phone-push-test-state').textContent,/saved subscription does not confirm delivery/);await b.dispose();
});
await test('test notification requires the trusted gesture and exact local subscribed installation',async()=>{
 const b=await ready();await b.click('phone-push-test',false);assert.equal(b.calls.length,0);await b.click('phone-push-test');assert.equal(b.calls.length,1);const call=b.calls[0];assert.equal(call.action,'push_test');assert.equal(call.device_id,b.device.id);assert.equal(call.subscription_revision,4);assert.equal(call.confirmed,true);assert.match(call.request_id,/^[a-f0-9]{32}$/);assert.equal(Object.hasOwn(call,'generation'),false,'GPS generation is independent');assert.match(b.elements.get('phone-push-test-state').textContent,/queued/);assert.equal(b.facts.subscriptions,0);await b.dispose();
});
await test('permission install ownership and worker gates block test calls even through direct stale events',async()=>{
 const scenarios=[{permission:'denied'},{permission:'default'},{installed:false},{unsupported:true},{secure:false},{online:false},{hidden:true},{infoHidden:true},{available:false},{wrongKey:true},{wrongScope:true},{wrongScript:true},{local:false}];
 for(const options of scenarios){const b=await ready(options);assert.equal(b.elements.get('phone-push-test').disabled,true,JSON.stringify(options));await b.click('phone-push-test');assert.equal(b.calls.length,0);assert.equal(b.facts.subscriptions,0);await b.dispose();}
 for(const change of [d=>d.status='pending',d=>{d.push.state='off';d.push.default_enabled=false;},d=>d.push.delivery.ready=false,d=>d.push.delivery.enabled=false]){const d=fixture();change(d);const b=await ready({device:d});assert.equal(b.elements.get('phone-push-test').disabled,true);await b.click('phone-push-test');assert.equal(b.calls.length,0);await b.dispose();}
});
await test('a lost or changed registration invalidates previously observed test readiness',async()=>{
 for(const change of ['script','lookup']){const b=await ready();assert.equal(b.elements.get('phone-push-test').disabled,false);if(change==='script'){b.registration.active.scriptURL='https://phone.test/vp3/other-worker.js';await b.click('phone-push-test');assert.equal(b.calls.length,0,'Direct stale event cannot use a changed active script');}else b.setRegistrationError(true);await b.wake();await flush();assert.equal(b.elements.get('phone-push-test').disabled,true);await b.click('phone-push-test');assert.equal(b.calls.length,0);await b.dispose();}
});
await test('fresh worker availability and provider acceptance never claim device delivery',async()=>{
 const b=await ready();let d=structuredClone(b.device);d.push.delivery.ready=false;d.push.delivery.worker.state='never_seen';b.bind(d);assert.match(b.elements.get('phone-push-test-state').textContent,/once-per-minute.*cron/);assert.equal(b.elements.get('phone-push-test').disabled,true);
 d.push.delivery.ready=true;d.push.delivery.worker.state='observed';d.push.delivery.last_test=receipt(d,{state:'accepted',provider_accepted_epoch:Math.floor(Date.now()/1000)});b.bind(d);assert.match(b.elements.get('phone-push-test-state').textContent,/push service accepted.*Display on this device is not confirmed/);assert.doesNotMatch(b.elements.get('phone-push-test-state').textContent,/delivered|showing|opened/);await b.dispose();
});
await test('client display reports and authenticated opens have distinct truthful labels',async()=>{
 const b=await ready();let d=structuredClone(b.device);d.push.delivery.last_test=receipt(d,{state:'accepted',client_observed_epoch:Math.floor(Date.now()/1000)});b.bind(d);assert.match(b.elements.get('phone-push-test-state').textContent,/browser accepted the test notification\. Display on the phone is unconfirmed/);assert.equal(b.resolved.length,0,'Status alone does not open private content');d.push.delivery.last_test.opened_epoch=Math.floor(Date.now()/1000);b.bind(d);assert.match(b.elements.get('phone-push-test-state').textContent,/opened in VP3 Phone/);assert.equal(b.resolved.length,0);await b.dispose();
});
await test('duplicate clicks share one in-flight test and explicit retry reuses its idempotency key',async()=>{
 const gate=defer(),b=await ready({request:()=>gate.promise});const first=b.click('phone-push-test');await flush();await b.click('phone-push-test');assert.equal(b.calls.length,1);gate.reject(Error('uncertain private endpoint'));await first;assert.doesNotMatch(b.elements.get('phone-push-test-state').textContent,/private endpoint/);assert.match(b.elements.get('phone-push-test-state').textContent,/could not be confirmed/);
 b.setHandler((_action,_body,{receipt})=>receipt());await b.click('phone-push-test');assert.equal(b.calls.length,2);assert.equal(b.calls[0].request_id,b.calls[1].request_id);await b.click('phone-push-test');assert.equal(b.calls[2].request_id,b.calls[0].request_id);await b.dispose();
});
await test('a polled display or terminal receipt allows a fresh test on the next trusted click',async()=>{
 for(const settled of [{client_observed_epoch:Math.floor(Date.now()/1000)},{opened_epoch:Math.floor(Date.now()/1000)},{state:'failed'},{state:'cancelled'},{state:'expired'}]){const b=await ready();await b.click('phone-push-test');const previous=b.calls[0].request_id,d=structuredClone(b.device);d.push.delivery.last_test=receipt(d,settled);b.bind(d);b.setHandler((_action,_body,{receipt})=>receipt({event_ref:'c'.repeat(32)}));await b.click('phone-push-test');assert.equal(b.calls.length,2);assert.notEqual(b.calls[1].request_id,previous);assert.match(b.elements.get('phone-push-test-state').textContent,/queued/);await b.dispose();}
});
await test('accepted and uncertain tests allow a fresh request after the delivery window expires',async()=>{
 for(const state of ['accepted','uncertain'])for(const polled of [false,true]){
  const b=await ready({request:(_action,_body,{receipt})=>receipt({state})});await b.click('phone-push-test');const previous=b.calls[0].request_id;
  if(polled){const d=structuredClone(b.device);d.push.delivery.last_test=receipt(d,{state});b.bind(d);}
  b.advanceClock(301000);await b.wake();assert.match(b.elements.get('phone-push-test-state').textContent,/window expired without a browser receipt/);
  b.setHandler((_action,_body,{receipt})=>receipt({event_ref:'c'.repeat(32),expires_epoch:Math.floor(Date.now()/1000)+900}));await b.click('phone-push-test');
  assert.notEqual(b.calls[1].request_id,previous);assert.match(b.elements.get('phone-push-test-state').textContent,/queued/);await b.dispose();
 }
});
await test('accepted and uncertain receipts retain the same request while their delivery window is active',async()=>{
 for(const state of ['accepted','uncertain']){
  const b=await ready({request:(_action,_body,{receipt})=>receipt({state})});await b.click('phone-push-test');const d=structuredClone(b.device);d.push.delivery.last_test=receipt(d,{state});b.bind(d);b.advanceClock(60000);
  await b.click('phone-push-test');assert.equal(b.calls[1].request_id,b.calls[0].request_id);assert.doesNotMatch(b.elements.get('phone-push-test-state').textContent,/expired/);await b.dispose();
 }
});
await test('malformed foreign and stale-revision test receipts cannot claim success',async()=>{
 for(const overrides of [{event_ref:'not-a-reference'},{device_id:'e'.repeat(32)},{subscription_revision:3},{state:'delivered'},{client_observed_epoch:'1'},{opened_epoch:Math.floor(Date.now()/1000)+3600},{expires_epoch:0}]){const b=await ready({request:(_action,_body,{receipt})=>receipt(overrides)});await b.click('phone-push-test');assert.match(b.elements.get('phone-push-test-state').textContent,/could not be confirmed/);assert.doesNotMatch(b.elements.get('phone-push-test-state').textContent,/reported showing|was opened|queued/);await b.dispose();}
});
await test('device revision and page changes fence late test callbacks',async()=>{
 for(const change of ['device','revision','revoked','pagehide']){const gate=defer(),b=await ready({request:()=>gate.promise}),old=structuredClone(b.device),pending=b.click('phone-push-test');await flush();const next=structuredClone(b.device);if(change==='device')next.id='e'.repeat(32);if(change==='revision')next.push.revision++;if(change==='revoked')next.status='revoked';if(change==='pagehide')await b.dispose();else b.bind(next);gate.resolve(receipt(old,{client_observed_epoch:Math.floor(Date.now()/1000)}));await pending;await flush();assert.doesNotMatch(b.elements.get('phone-push-test-state').textContent,/reported showing/);if(change==='device')assert.equal(b.elements.get('phone-push-test').disabled,false,'Old completion cannot leave the new device permanently busy');await b.dispose();}
});
await test('GPS-only generation changes do not change push consent or reject a matching receipt',async()=>{
 const gate=defer(),b=await ready({request:()=>gate.promise}),original=structuredClone(b.device),pending=b.click('phone-push-test');await flush();const changed=structuredClone(b.device);changed.generation+=10;b.bind(changed);gate.resolve(receipt(original));await pending;assert.match(b.elements.get('phone-push-test-state').textContent,/queued/);await b.dispose();
});
await test('one tap turns a saved Off back On and asks for OS permission in the gesture',async()=>{
 const d=fixture();d.push.state='off';d.push.default_enabled=false;delete d.push.endpoint_hash;
 const b=await ready({device:d,automatic:true,local:false,permission:'default'});
 await b.toggle(true,false);assert.equal(b.calls.length,0);
 await b.toggle(true);await flush();assert.equal(b.facts.permissionPrompts,1);
 assert.deepEqual(b.calls.map(c=>c.action),['push_switch','push_register']);
 assert.equal(b.device.push.default_enabled,true);await b.dispose();
});
await test('Off removes server authority before unsubscribing only the matching installation',async()=>{
 const b=await ready();await b.toggle(false);await flush();assert.deepEqual(b.facts.order,['push_switch','unsubscribe']);
 assert.equal(b.elements.get('phone-push-test').disabled,true);
 const foreign=await ready({wrongKey:true});await foreign.toggle(false);assert.equal(foreign.facts.unsubscribed,0);
});
await test('late switch replies cannot overwrite a new pairing',async()=>{
 const gate=defer(),b=await ready({request:()=>gate.promise}),pending=b.toggle(false);
 const next=structuredClone(b.device);next.id='e'.repeat(32);b.bind(next);
 gate.resolve({push:{single_switch:true,default_enabled:false}});await pending;
 assert.equal(b.elements.get('phone-notification-switch').checked,true);await b.dispose();
});
await test('opaque tap reference is removed from the URL and waits for authenticated foreground device binding',async()=>{
 const b=setup({url:'https://phone.test/vp3/phone-location.php?keep=1&push_event='+eventRef+'#review',infoHidden:true});assert.equal(b.location.search,'?keep=1');assert.equal(b.location.hash,'#review');assert.equal(b.historyCalls.length,1);assert.equal(b.calls.length,0);b.bind(fixture(),false);await flush();assert.equal(b.calls.length,0);b.bind(fixture(),true);await flush();assert.equal(b.calls.length,1);assert.deepEqual(b.calls[0],{action:'push_resolve',device_id:'d'.repeat(32),event_ref:eventRef});assert.equal(b.resolved.length,1);assert.deepEqual(b.resolved[0].target,{tab:'info'});assert.equal(b.facts.subscriptions,0);await b.dispose();
});
await test('authenticated tap resolves fixed Chat, request and reminder targets without private data from the push',async()=>{
 for(const target of [{tab:'reminder',reminder_ref:'b'.repeat(32)},{tab:'chat',request_id:requestId},{tab:'requests',exchange_id:'b'.repeat(32)},{tab:'requests',shared_list_ref:'c'.repeat(32)},{tab:'requests',shared_list_ref:'c'.repeat(32),shared_task_id:12},{tab:'info'},{tab:'phone'}]){const b=setup({url:'https://phone.test/vp3/phone-location.php?push_event='+eventRef,request:(_action,_body,{receipt})=>receipt({state:'uncertain',opened_epoch:Math.floor(Date.now()/1000),target,private_text:'never copied from this envelope'})});b.bind(fixture());await flush();assert.equal(b.resolved.length,1);assert.deepEqual(b.resolved[0].target,target);assert.equal(b.resolved[0].state,'uncertain');assert.equal(JSON.stringify(b.resolved).includes('private_text'),false);assert.equal([...b.elements.values()].some(element=>element.textContent.includes('never copied')),false);await b.dispose();}
});
await test('unknown URLs malformed targets and unconfirmed opens never hydrate private source',async()=>{
 const invalid=[{target:{tab:'admin',url:'/admin'}},{target:{tab:'chat',request_id:'../private'}},{target:{tab:'requests',exchange_id:'b'.repeat(32),url:'/private'}},{target:{tab:'info',message_id:4}},{target:{tab:'chat'}},{target:{tab:'requests',exchange_id:'B'.repeat(32)}},{opened_epoch:0},{event_ref:'c'.repeat(32)},{device_id:'e'.repeat(32)},{subscription_revision:3}];
 for(const overrides of invalid){const b=setup({url:'https://phone.test/vp3/phone-location.php?push_event='+eventRef,infoHidden:true,request:(_action,_body,{receipt})=>receipt({opened_epoch:Math.floor(Date.now()/1000),target:{tab:'info'},...overrides})});b.bind(fixture());await flush();assert.equal(b.resolved.length,0);assert.match(b.elements.get('phone-push-test-state').textContent,/no longer available/);assert.equal(b.unavailable.length,1,'Current-scope failure asks the host to show Info');assert.equal(b.unavailable[0],b.elements.get('phone-push-test-state').textContent,'Safe notice is rendered before the host callback');assert.equal(b.calls.length,1);await b.dispose();}
});
await test('malformed duplicate and oversized URL references are removed without an API action',async()=>{
 for(const query of ['push_event=../../admin','push_event='+eventRef+'&push_event='+eventRef,'push_event='+'a'.repeat(3000),'push_event=']){const b=setup({url:'https://phone.test/vp3/phone-location.php?'+query});b.bind(fixture());await flush();assert.equal(b.location.search,'');assert.equal(b.calls.length,0);assert.equal(b.resolved.length,0);await b.dispose();}
});
await test('a tap response from an old pairing or subscription cannot open a panel in the new scope',async()=>{
 for(const change of ['device','revision','revoked','pagehide']){const gate=defer(),b=setup({url:'https://phone.test/vp3/phone-location.php?push_event='+eventRef,request:()=>gate.promise}),original=fixture();b.bind(original);await flush();const changed=structuredClone(original);if(change==='device')changed.id='e'.repeat(32);if(change==='revision')changed.push.revision++;if(change==='revoked')changed.status='revoked';if(change==='pagehide')await b.dispose();else b.bind(changed);gate.resolve(receipt(original,{opened_epoch:Math.floor(Date.now()/1000),target:{tab:'chat',request_id:requestId}}));await flush();assert.equal(b.resolved.length,0,change);assert.equal(b.unavailable.length,0,'Stale response cannot switch the new scope to Info');await b.dispose();}
});
await test('HTTP auth errors and raw upstream failures produce no private source or technical disclosure',async()=>{
 const b=setup({url:'https://phone.test/vp3/phone-location.php?push_event='+eventRef,infoHidden:true,request:()=>Promise.reject(Object.assign(Error('SQLSTATE secret provider URL'),{status:403}))});b.bind(fixture());await flush();assert.equal(b.resolved.length,0);assert.match(b.elements.get('phone-push-test-state').textContent,/no longer available/);assert.equal(b.unavailable.length,1);assert.equal([...b.elements.values()].some(element=>element.textContent.includes('SQLSTATE')),false);await b.dispose();
});
await test('a phone can turn Off before it has OS permission or a registered subscription',async()=>{
 const d=fixture();d.push.state='off';d.push.enrollment_enabled=false;delete d.push.endpoint_hash;
 const b=await ready({device:d,local:false,permission:'default'});
 await b.toggle(false);assert.equal(b.facts.permissionPrompts,0);assert.equal(b.device.push.default_enabled,false);
});
await test('Connect requests OS permission synchronously from one trusted tap and polling never prompts',async()=>{
 const b=setup({permission:'default',automatic:true,local:false,infoHidden:true});
 const d=fixture();d.status='pending';d.push={...d.push,state:'off',revision:0,default_enabled:true};delete d.push.endpoint_hash;
 b.bind(d);await flush();assert.equal(b.facts.permissionPrompts,0);
 b.facts.gesture=true;b.controller.connectGesture({isTrusted:true});b.facts.gesture=false;
 assert.equal(b.facts.permissionPrompts,1);await flush();assert.equal(b.calls.length,1);assert.equal(b.calls[0].action,'push_register');assert.equal(b.calls[0].automatic,true);
 assert.equal(b.elements.get('phone-push-test').hidden,true,'pending enrollment cannot run a delivery test');await b.dispose();
});
await test('granted default-on connection reconciles without Info or a second VP3 enable tap',async()=>{
 const b=setup({automatic:true,local:false,infoHidden:true});const d=fixture();d.push={...d.push,state:'off',revision:0,default_enabled:true};delete d.push.endpoint_hash;
 b.bind(d);await flush();assert.equal(b.facts.permissionPrompts,0);assert.equal(b.facts.subscriptions,1);assert.equal(b.calls.length,1);assert.equal(b.calls[0].automatic,true);
 b.bind(b.device);await flush();assert.equal(b.calls.length,1,'saved exact subscription is not re-enrolled');await b.dispose();
});
await test('saved Off and denied OS permission block automatic enrollment without another prompt',async()=>{
 for(const permission of ['default','granted','denied'])for(const enabled of [false,true]){
  if(permission==='granted'&&enabled)continue;
  const b=setup({automatic:true,local:false,permission,infoHidden:true}),d=fixture();d.push={...d.push,state:'off',revision:0,default_enabled:enabled};delete d.push.endpoint_hash;
  b.bind(d);await flush();assert.equal(b.calls.length,0);assert.equal(b.facts.permissionPrompts,0);await b.dispose();
 }
});
await test('automatic subscription completion is fenced when connection changes during platform setup',async()=>{
 const gate=defer(),b=setup({automatic:true,local:false,subscribeGate:gate}),d=fixture();d.push={...d.push,state:'off',revision:0,default_enabled:true};delete d.push.endpoint_hash;
 b.bind(d);await flush();const changed=structuredClone(d);changed.id='f'.repeat(32);changed.status='revoked';b.bind(changed);gate.resolve();await flush();assert.equal(b.calls.length,0);await b.dispose();
});
await test('automatic setup failure does not loop on repeated state polls',async()=>{
 const b=setup({automatic:true,local:false,request:()=>Promise.reject(Error('fixture unavailable'))}),d=fixture();d.push={...d.push,state:'off',revision:0,default_enabled:true};delete d.push.endpoint_hash;
 b.bind(d);await flush();b.bind(d);await flush();await b.wake();await flush();assert.equal(b.calls.length,1);assert.match(b.elements.get('phone-push-feedback').textContent,/could not be confirmed/);await b.dispose();
});
await test('a fresh binding repairs a missed mute write in either direction and respects the installed path',async()=>{
 const calls=[],caches={delete:async key=>calls.push(['unmute',key]),open:async key=>calls.push(['mute',key])};
 const b=await ready({caches});b.bind();await flush();await b.toggle(false);await flush();
 const marker='vp3-phone-notifications-off:/vp3/phone-location.php';
 assert.deepEqual(calls,[['unmute',marker],['mute',marker]]);
 const reopened=await ready({caches,device:b.device});assert.equal(reopened.calls.length,0);
 assert.deepEqual(calls.at(-1),['mute',marker]);assert.equal(calls.length,3);
});
await test('provider expiration replaces only the matching subscription once, without prompting again',async()=>{
 const device=fixture();device.push.state='off';delete device.push.endpoint_hash;
 let requests=0;
 const b=await ready({device,automatic:true,request:(action,body,ctx)=>{
   assert.equal(action,'push_register');assert.equal(body.automatic,true);
   if(++requests===1)return {renew_subscription:true,push:device.push};
   const enrolled=structuredClone(device);
   Object.assign(enrolled.push,{revision:5,state:'registered',endpoint_hash:endpointHash});
   ctx.bind(enrolled);return {push:enrolled.push};
 }});
 assert.equal(requests,2);assert.equal(b.facts.unsubscribed,1);assert.equal(b.facts.subscriptions,1);
 assert.equal(b.facts.permissionPrompts,0);assert.equal(b.device.push.state,'registered');
 await b.wake();await flush();assert.equal(requests,2);await b.dispose();
});
await test('a late provider expiration cannot replace an updated binding or a saved Off',async()=>{
 for(const off of [false,true]){
   const d=fixture();d.push.state='off';delete d.push.endpoint_hash;const gate=defer();
   const b=await ready({device:d,automatic:true,request:()=>gate.promise});
   const changed=fixture();changed.push.revision++;changed.push.default_enabled=!off;
   if(off)changed.push.state='off';b.bind(changed);
   gate.resolve({renew_subscription:true,push:d.push});await flush();
   assert.equal(b.facts.unsubscribed,0);assert.equal(b.facts.subscriptions,0);
   assert.equal(b.elements.get('phone-notification-switch').checked,!off);await b.dispose();
 }
});
await test('a transient tap failure gets two bounded retries for the same reference and no new send',async()=>{
 const url='https://phone.test/vp3/phone-location.php?push_event='+eventRef;
 for(const recover of [true,false]){
   const delays=[],timers=[];let attempts=0;
   const b=await ready({url,setTimeout:(fn,ms)=>{delays.push(ms);return timers.push(fn);},
     request:async(action,body,{receipt})=>{
       if(++attempts===3&&recover)return receipt({opened_epoch:Math.floor(Date.now()/1000),target:{tab:'chat',request_id:requestId}});
       throw Object.assign(Error('private'),{status:503});
     }});
   for(let i=0;i<2;i++){assert.equal(timers.length,1);timers.shift()();await flush();}
   assert.equal(timers.length,0);
   assert.equal(delays.length,2);assert.ok(delays[0]>=1000&&delays[1]>=2000);
   assert.equal(b.calls.length,3);assert.ok(b.calls.every(call=>call.action==='push_resolve'&&call.event_ref===eventRef));
   assert.equal(b.resolved.length,recover?1:0);assert.equal(b.unavailable.length,recover?0:1);
   if(!recover)assert.match(b.unavailable[0],/notification history/);await b.dispose();
 }
});
await test('a replacement pairing cancels a pending tap retry and long Retry-After is honored',async()=>{
 const url='https://phone.test/vp3/phone-location.php?push_event='+eventRef;
 for(const delay of [0,15000]){
   let timer=null;
   const b=await ready({url,setTimeout:fn=>{timer=fn;return 1;},request:async()=>{throw Object.assign(Error(),{status:429,retryAfter:delay});}});
   if(delay)assert.equal(timer,null);
   else{assert.ok(timer);b.bind({...fixture(),id:'e'.repeat(32)});timer();await flush();}
   assert.equal(b.calls.length,1);assert.equal(b.resolved.length,0);await b.dispose();
 }
});
await test('owner alerts resolve only an opaque owner notice target, not supplied URLs',async()=>{
 const b=setup({url:'https://phone.test/vp3/phone-location.php?push_event='+eventRef,request:(_action,_body,{receipt})=>receipt({opened_epoch:Math.floor(Date.now()/1000),target:{tab:'owner',notice_ref:'b'.repeat(32)}})});
 b.bind(fixture());await flush();assert.equal(b.resolved.length,1);assert.equal(b.resolved[0].target.tab,'owner');await b.dispose();
 const bad=setup({url:'https://phone.test/vp3/phone-location.php?push_event='+eventRef,request:(_action,_body,{receipt})=>receipt({opened_epoch:Math.floor(Date.now()/1000),target:{tab:'owner',notice_ref:'b'.repeat(32),url:'https://evil.test'}})});
 bad.bind(fixture());await flush();assert.equal(bad.resolved.length,0);assert.equal(bad.unavailable.length,1);await bad.dispose();
});
console.log('PHONE_PUSH_DELIVERY_UI_V1=PASS ('+checks+' cases; actual subscription UI, consent, stale results and authenticated tap targets)');
