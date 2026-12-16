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
