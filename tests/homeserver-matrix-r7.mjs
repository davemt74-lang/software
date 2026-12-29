// Exercise the selected phone snapshot in memory. No real notifications or browser storage.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import vm from 'node:vm';

const [cloud, phone]=process.argv.slice(2);
const {ids,caption}=JSON.parse(readFileSync(0,'utf8'));
const base='https://fixture.invalid/';
const callbacks={}, shown=[], requests=[], cached=[];
const self={
  location:new URL('phone-service-worker-v1.js',base),
  addEventListener:(name,fn)=>{callbacks[name]=fn;},
  registration:{scope:base+'phone-location.php',showNotification:async(title,opts)=>shown.push([title,opts.body])},
  clients:{claim:async()=>{},matchAll:async()=>[]},skipWaiting:async()=>{}
};
const caches={has:async()=>false,delete:async()=>true,
  open:async()=>({addAll:async entries=>cached.push(...entries)})};
const fetch=async(url,opts)=>{
  requests.push(url);
  assert.equal(opts.cache,'no-store');
  return {ok:true,status:200,json:async()=>({ok:true,activity_preview:caption})};
};
const read=(root,file)=>readFileSync(join(root,file),'utf8');
vm.runInNewContext(read(phone,'phone-service-worker-v1.js'),
  {self,caches,fetch,URL,TextEncoder,btoa,AbortController,setTimeout,clearTimeout});
const fire=(name,data={})=>{
  const pending=[];
  callbacks[name]({...data,waitUntil:p=>pending.push(p)});
  return Promise.all(pending);
};
await fire('install');
await fire('activate');
assert.equal(cached.length,3);
assert.ok(cached.every(url=>/^https:\/\/fixture\.invalid\/phone-offline-shopping\.(css|html|js)$/.test(url)));
for(const path of ['api/phone-location-v1.php','api/homeserver-connection-v1200.php','chat.php','phone-location.php?private=1']){
  await fire('fetch',{request:{method:'GET',url:base+path,mode:'navigate'},respondWith:()=>assert.fail('private cache')});
}
const packet={v:1,event_ref:ids[0].replaceAll('-',''),receipt_token:'A'.repeat(43)};
const push=item=>fire('push',{data:{text:()=>JSON.stringify(item)}});
await push({...packet,reaction_cue:'private'});
assert.deepEqual([shown,requests],[[],[]]);
await push(packet);
await push(packet);
assert.deepEqual(shown,[['Test','Ready']]);

const client={window:{}};
vm.runInNewContext(read(phone,'phone-connection-health-v1.js'),client);
const {read:retry}=client.window.VP3PhoneReadsV1;
const Feed=vm.runInNewContext(read(cloud,'chat-home-r7.js')+'\nPrivateMainFeed');
const feed=new Feed({owner:'1',agent:'0',thread:'7'});
const grant={source:'phone',actor:'limited',origin:'phone-thread',revision:1,enabled:true,authors:['phone','agent']};
assert.ok(feed.channel(grant));
for(const id of ids){
  const turn={...grant,owner:'1',agent:'0',destination:'7',author:'agent',version:1,id,text:caption.body};
  assert.ok(await retry('chat_status',()=>feed.project(turn),()=>true));
  assert.equal(feed.project(turn),false);
}
assert.equal(feed.visible().length,ids.length);
assert.ok(feed.channel({...grant,revision:2,enabled:false}));
assert.equal(feed.visible().length,0);
let sends=0;
await assert.rejects(retry('chat_send',()=>{sends++;throw Object.assign(Error('timeout'),{code:'network'});},()=>true));
assert.equal(sends,1);
console.log(JSON.stringify({cache_entries:cached.length,private_cached:0,synthetic_notifications:shown.length,
  projected_once:ids.length,after_revocation:feed.visible().length,send_attempts:sends}));
