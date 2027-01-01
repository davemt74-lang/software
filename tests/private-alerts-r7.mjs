/* Synthetic push, preview and click replay. Optional read-only pre-upgrade worker directory. */
import {strict as assert} from 'node:assert';
import {webcrypto} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import vm from 'node:vm';

const server='https://example.invalid/vp3/',ref='a'.repeat(32),token='A'.repeat(43),installation='b'.repeat(32);
const display={title:'Ordinary agent',body:'A reminder is due.'};
const phone={v:1,event_ref:ref,receipt_token:token,display};
const main={v:1,event:ref,installation,agent:7,conversation:5,message:32,proof:token,...display};
const privateData={title:'PRIVATE_TITLE',body:'PRIVATE_ALBUM',portrait:'PRIVATE_FACE',reaction_cue:'PRIVATE_EXPRESSION'};
const wire={v:7,incident:'0'.repeat(32),delivery:'1'.repeat(32),state:'attention',revision:4};
const reply=data=>({ok:true,status:200,json:async()=>({ok:true,...data})});

function worker(dir,kind,{preview,background}={}){
  const script=kind==='main'?'main-feed-worker-v1.js':'phone-service-worker-v1.js';
  const app=kind==='main'?'chat.php':'phone-location.php';
  const callbacks={},shown=[],opened=[],requests=[];
  const state={off:false};
  const self={
    location:new URL(script,server),
    addEventListener:(name,callback)=>{callbacks[name]=callback;},
    registration:{scope:server+app,showNotification:async(title,opts)=>shown.push({title,...structuredClone(opts)})},
    clients:{matchAll:async()=>[],openWindow:async url=>opened.push(url)}
  };
  if(background){
    self.crypto=webcrypto;
    self.registration.pushManager={getSubscription:async()=>({getKey:()=>new Uint8Array(16)})};
  }
  const caches={has:async key=>key.startsWith('vp3-main-on:')||state.off,
    open:async()=>{throw Error('No persistent store in fixture');}};
  const fetch=async(url,request)=>{
    requests.push([url,request.body]);
    if(url.endsWith('/phone-location-v1.php'))return preview?preview():reply({activity_preview:display});
    if(url.endsWith('/phone-push-action-preview-v1.php'))return background();
    return reply({});
  };
  vm.runInNewContext(readFileSync(join(dir,script),'utf8'),
    {self,caches,fetch,URL,TextEncoder,btoa,AbortController,setTimeout,clearTimeout});
  const fire=(name,event)=>{
    const tasks=[];
    callbacks[name]({...event,waitUntil:task=>tasks.push(task)});
    return Promise.all(tasks);
  };
  const push=packet=>fire('push',{data:{json:()=>packet,text:()=>JSON.stringify(packet)}});
  const click=data=>fire('notificationclick',{notification:{close(){},tag:'vp3-'+kind+'-'+ref,data}});
  return {state,push,click,shown,opened,requests};
}

async function replay(dir,legacy){
  for(const [kind,ordinary] of [['main',main],['phone',phone]]){
    // Trusted deliveries are never emitted to a browser. Even if misrouted,
    // neither installed worker can interpret one as an alert or click.
    for(const action of ['locked','signed_out','offline','account_changed','denied']){
      const w=worker(dir,kind,{preview:()=>{throw Error('preview should never run');}});
      const packet={...ordinary,...wire,...privateData,action};
      const {v,...unwrapped}=wire;
      await w.push(unwrapped);
      await w.click(unwrapped);
      await w.push(packet);
      await w.click(packet);
      assert.deepEqual([w.shown,w.opened,w.requests],[[],[],[]]);
    }
    if(!legacy){
      const rejected=worker(dir,kind);
      const mixed={...ordinary,private_home:true,...privateData};
      await rejected.push(mixed);
      await rejected.click(mixed);
      assert.deepEqual([rejected.shown,rejected.requests,rejected.opened],[[],[],[]]);
    }
    const active=worker(dir,kind);
    await Promise.all([active.push(ordinary),active.push(ordinary)]);
    await active.push(ordinary);
    assert.equal(active.shown.length,1);
    await active.click(active.shown[0].data);
    assert.equal(active.opened.length,1);
    assert.doesNotMatch(JSON.stringify(active),/PRIVATE_|Ordinary agent.*\?title=/);
    if(!legacy){
      active.state.off=true;
      await active.click(active.shown[0].data);
      assert.equal(active.opened.length,1);
    }
  }
  for(const status of [403,404,409,410]){
    const w=worker(dir,'phone',{preview:async()=>({ok:false,status})});
    await w.push(phone);
    assert.equal(w.shown.length,0);
  }
  for(const reason of ['private','unavailable','access']){
    const w=worker(dir,'phone',{preview:async()=>{
      await new Promise(done=>setImmediate(done));
      return reply({preview_result:reason});
    }});
    await w.push(phone);
    assert.equal(w.shown.length,reason==='private'?1:0);
    assert.doesNotMatch(JSON.stringify(w),/PRIVATE_|Ordinary agent|reminder is due/);
  }
  for(const preview of [()=>{throw Error('offline');},()=>reply({preview_result:'no_template'})]){
    const w=worker(dir,'phone',{preview});
    await w.push(phone);
    assert.equal(w.shown[0].body,display.body);
    assert.doesNotMatch(JSON.stringify(w),/PRIVATE_/);
  }
  console.log('PASS '+(legacy?'legacy':'current')+' workers reject misrouted alerts and clicks, preserve ordinary offline fallback and deny withdrawn captions');
}

const current=fileURLToPath(new URL('../',import.meta.url));
if(process.env.VP3_R7_LEGACY_WORKERS)await replay(process.env.VP3_R7_LEGACY_WORKERS,true);
await replay(current,false);
for(const mode of ['foreground','background']){
  for(const invalid of [
    ()=>reply({items:[wire],activity_preview:display}),
    ()=>reply({activity_preview:{...display,incident:wire}}),
    ()=>({ok:true,status:200,json:async()=>{throw new SyntaxError('malformed JSON');}}),
    ()=>reply({already_seen:true,activity_preview:display})
  ]){
    const options=mode==='foreground'?{preview:invalid}:{preview:()=>({ok:false,status:401}),background:invalid};
    const w=worker(current,'phone',options);
    await w.push(phone);
    assert.equal(w.shown.length,0);
  }
  for(const denial of ['access','denied','revoked','unavailable','locked','account_changed','private']){
    const blocked=()=>reply({preview_result:denial,sender_name:privateData.title,
      trip_delay_minutes:5,activity_preview:privateData});
    const options=mode==='foreground'?{preview:blocked}:{preview:()=>({ok:false,status:401}),background:blocked};
    const w=worker(current,'phone',options);
    await w.push(phone);
    assert.equal(w.shown.length,denial==='private'?1:0);
    if(w.shown.length)assert.equal(w.shown[0].title,'VP3 Phone');
    assert.doesNotMatch(JSON.stringify(w),/PRIVATE_|Ordinary agent/);
  }
}
let resolve;
const wait=new Promise(done=>{resolve=done;});
const delayed=worker(current,'phone',{preview:()=>wait});
const pending=delayed.push(phone);
for(let i=0;i<20&&!delayed.requests.length;i++)await new Promise(done=>setImmediate(done));
assert.equal(delayed.requests.length,1);
delayed.state.off=true;
resolve(reply({activity_preview:display}));
await pending;
assert.equal(delayed.shown.length,0);
console.log('PASS access denial wins over aliases, live and bundled captions, delayed consent withdrawal and background retry');
