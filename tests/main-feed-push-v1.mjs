import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const base='https://server.test/vp3/',listeners={},calls=[];
let enabled=true;
const self={
  location:{href:base+'main-feed-worker-v1.js'},
  registration:{scope:base+'chat.php',async showNotification(title,options){calls.push({title,options});}},
  clients:{async openWindow(url){calls.push(url);}},
  addEventListener(type,fn){listeners[type]=fn;}
};
const env={self,URL,AbortController,setTimeout,clearTimeout,caches:{has:async name=>enabled&&name==='vp3-main-on:/vp3/chat.php:'+payload.installation},
  fetch:async(url,options)=>{assert.equal(options.credentials,'omit');calls.push({url,body:JSON.parse(options.body)});}};
vm.runInNewContext(readFileSync(new URL('../main-feed-worker-v1.js',import.meta.url),'utf8'),env);
async function emit(type,fields){
  let completion;
  listeners[type]({...fields,waitUntil(value){completion=value;}});
  await completion;
}
const payload={v:1,agent:7,conversation:11,message:21,title:'Agent',body:'New email in Gmail.',
  event:'a'.repeat(32),installation:'b'.repeat(32),proof:'c'.repeat(43),url:'https://elsewhere.test/'};
const deliver=(overrides={})=>emit('push',{data:{json:()=>({...payload,...overrides})}});
await deliver();await deliver();
assert.equal(calls.length,2);
assert.equal(calls[0].title,'Agent');
assert.equal(calls[0].options.body,payload.body);
assert.equal('proof' in calls[0].options.data,false);
assert.deepEqual(calls[1],{url:base+'api/main-feed-push-v1.php',body:{action:'displayed',event:payload.event,proof:payload.proof}});
await emit('notificationclick',{notification:{...calls[0].options,close(){}}});
assert.equal(calls[2],base+'chat.php?agent=7&conversation_id=11&message_id=21');
enabled=false;
await deliver({event:'d'.repeat(32)});
enabled=true;
await deliver({event:'e'.repeat(32),conversation:0});
self.registration.scope=base+'phone-location.php';
await deliver({event:'f'.repeat(32)});
assert.equal(calls.length,3);
console.log('PASS Main Feed display, anonymous receipt, duplicate, Off, scope and exact Chat link');

// Persist only the receipt, never replay an alert after a network failure or cold start.
const records=new Map(),attempts=[],opened=[],views=[];
let offline=true,reject=false;
const cache={
  match:async key=>records.get(key.url||key)?.clone(),put:async(key,value)=>records.set(key,value.clone()),
  delete:async key=>records.delete(key.url||key),keys:async()=>Array.from(records.keys(),url=>({url}))
};
env.Response=Response;
env.caches.open=async()=>cache;
self.registration.scope=base+'chat.php';
self.registration.showNotification=async(title,options)=>{if(reject)throw new Error('display rejected');views.push(options);};
self.clients.openWindow=async url=>opened.push(url);
env.fetch=async(url,opt)=>{
  attempts.push(JSON.parse(opt.body));
  assert.equal(opt.credentials,'omit');
  if(offline)throw new Error('offline');
  return {ok:true};
};
const restart=()=>vm.runInNewContext(readFileSync(new URL('../main-feed-worker-v1.js',import.meta.url),'utf8'),{...env});
restart();
const event='1'.repeat(32),phone='2'.repeat(32);
await deliver({event,phone,message:0,body:'Private preview'});
assert.equal(attempts.length,1);
assert.equal(views.length,1);
assert.doesNotMatch(await [...records.values()][0].clone().text(),/Private preview/);
offline=false;restart();
await emit('message',{data:{action:'flush_receipts',installation:payload.installation}});
assert.equal(attempts.length,2);
assert.deepEqual(attempts[1],attempts[0]);
assert.doesNotMatch(await [...records.values()][0].clone().text(),/proof/);
await deliver({event,phone,message:0});
assert.equal(views.length,1);
const tap=async options=>emit('notificationclick',{notification:{...options,close(){}}});
await tap(views[0]);
assert.equal(opened.pop(),base+'phone-tracking.php?notice='+phone);
await deliver({event:'3'.repeat(32),reminder:phone,message:0});
await tap(views.at(-1));
assert.equal(opened.pop(),base+'task-reminder-open-v2.php?event='+phone);
await deliver({event:'4'.repeat(32),notice:42,message:0});
await tap(views.at(-1));
assert.equal(opened.pop(),base+'notifications.php?open=42');
enabled=false;
await tap(views.at(-1));assert.equal(opened.length,0);
enabled=true;
await deliver({event:'5'.repeat(32),phone,notice:42,message:0});
await deliver({event:'6'.repeat(32),phone:'https://bad.test/',message:0});
assert.equal(views.length,3);
reject=true;
await deliver({event:'7'.repeat(32)});
assert.equal(attempts.at(-1).action,'not_displayed');
assert.equal(attempts.at(-1).event,'7'.repeat(32));
assert.equal(views.length,3);
reject=false;
const openToken='R'.repeat(43);
await deliver({event:'9'.repeat(32),message:0,phone,open:openToken});
await tap(views.at(-1));
assert.deepEqual(attempts.at(-1),{action:'opened',event:'9'.repeat(32),proof:openToken});
assert.equal(opened.pop(),base+'phone-tracking.php?notice='+phone);
const testToken='T'.repeat(43),testEvent='8'.repeat(32);
await deliver({event:testEvent,message:0,tap:testToken});
assert.equal(attempts.at(-1).action,'displayed');
offline=true;
await tap(views.at(-1));
assert.deepEqual(attempts.at(-1),{action:'test_opened',proof:testToken,event:testEvent});
assert.ok(!opened.pop().includes(testToken));
offline=false;restart();
await emit('message',{data:{action:'flush_receipts',installation:payload.installation}});
assert.equal(attempts.at(-1).action,'test_opened');
assert.equal(views.length,5);
assert.ok(![...records.keys()].some(key=>String(key).includes(testToken)));
console.log('PASS Main Feed cold start, receipt-only retry, redaction, native taps, revocation and display rejection');

// A burst of pushes must never use its neighbors as a reason to retry a
// confirmation still in flight. A real reconnect can retry immediately.
records.clear();attempts.length=views.length=0;offline=true;restart();
const burst=Array.from({length:8},(_,i)=>({event:(100+i).toString(16).padStart(32,'0'),message:300+i}));
await Promise.all(burst.map(deliver));
assert.equal(views.length,8);
assert.equal(attempts.length,8,'one initial receipt per event during a burst');
await Promise.all(burst.map(deliver));
assert.equal(views.length,8);
offline=false;
const wake=()=>emit('message',{data:{action:'flush_receipts',installation:payload.installation}});
await Promise.all([wake(),wake()]);
assert.equal(attempts.length,16);
assert.equal(new Set(attempts.slice(8).map(r=>r.event)).size,8);
restart();await Promise.all(burst.map(deliver));await wake();
assert.equal(attempts.length,16);assert.equal(views.length,8);
console.log('PASS eight receipts, one reconnect, no repeat on redelivery or restart');
