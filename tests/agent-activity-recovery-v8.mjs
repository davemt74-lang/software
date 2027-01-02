// Run the shipped heartbeat with a deterministic clock and no outbound I/O.
import {runInNewContext} from 'node:vm';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {setImmediate as settle} from 'node:timers/promises';
const source=readFileSync(new URL('../agent-activity-v94.js',import.meta.url),'utf8');

async function exercise(sequence,duration,typing=false,onEvent,{random=0.5,focused=true,restore=false}={}){
  const handlers={};
  let clock=0,id=0;
  const events=new Map(),calls=[];
  const schedule=(fn,ms,period=0)=>{
    const key=++id;
    events.set(key,{at:clock+ms,fn,period});
    return key;
  };
  const ctx={Math:Object.assign(Object.create(Math),{random:()=>random}),crypto,Uint8Array,URLSearchParams,AbortController,location:{search:''},
    Date:{now:()=>1700000000000+clock},performance:{now:()=>clock},
    STONEFELLOW_ACTIVITY:{csrf:'fixture',endpoint:'/heartbeat',surface:'chat',conversationId:10},
    document:{hidden:!focused,hasFocus:()=>focused,querySelector:()=>null,getElementById:()=>null,
      addEventListener(key,fn){handlers[key]=fn;},documentElement:{dataset:{}}},
    addEventListener(key,fn){handlers[key]=fn;},setTimeout:schedule,clearTimeout:key=>events.delete(key),
    setInterval:(fn,ms)=>schedule(fn,ms,ms),queueMicrotask,
    async fetch(url,options){
      const [status,code,seconds]=sequence.shift()??[200,'',0];
      const {reason,context}=JSON.parse(options.body);
      assert.equal(context.activity_sequence,calls.length+1);
      assert.equal(context.activity_observed_at,1700000000000+clock);
      calls.push({at:clock,reason,status});
      if(status===0)throw new Error('network offline');
      return {status,ok:status===200,headers:{get:()=>String(seconds)},json:async()=>({ok:status===200,code})};
    }};
  if(onEvent)Object.assign(ctx,{Event,dispatchEvent:onEvent});
  ctx.window=ctx;
  runInNewContext(source,ctx);
  if(restore)schedule(()=>handlers.pageshow(),1000);
  if(typing)for(let n=300;n<2000;n+=100){
    schedule(()=>handlers.keydown({key:'x',target:{},isTrusted:false}),n);
  }
  for(;;){
    const [key,event]=Array.from(events).sort((a,b)=>a[1].at-b[1].at)[0];
    if(event.at>duration)break;
    clock=event.at;
    if(event.period)event.at+=event.period;
    else events.delete(key);
    event.fn();
    await settle();
    assert.ok(calls.length<=6+Math.floor(duration/18000),'Retry storm');
  }
  return calls;
}
assert.equal((await exercise([],2000,true)).length,1,'unchanged typing is coalesced');
const typing=await exercise([[409,'activity_busy',2]],2700,true);
assert.deepEqual(typing.map(call=>call.status),[409,200]);
assert.ok(typing[1].at-typing[0].at>=2000,'typing respects the same account backoff');
const mixed=await exercise([[409,'activity_busy',2],[503,'activity_unavailable',6]],18000);
assert.deepEqual(mixed.map(x=>x.status),[409,503,200]);
assert.ok(mixed[1].at-mixed[0].at>=2000&&mixed[2].at-mixed[1].at>=6000);
assert.equal((await exercise([[409,'activity_changed',0]],65000)).length,1);
const events=[];
const stale=await exercise([[409,'activity_changed',0]],65000,false,event=>events.push(event.type),{restore:true});
assert.equal(stale.length,1,'a stale tab stops even with browser recovery enabled');
assert.deepEqual(events,['vp3:browser-check']);
const broken=await exercise([[409,'activity_changed',0]],65000,false,()=>{throw new Error('recovery unavailable');});
assert.equal(broken.length,1,'a failing reconnect handler cannot reopen the stale tab');
const timerEvents=[];
const timer=await exercise([[200],[409,'activity_changed',0]],65000,false,event=>timerEvents.push(event.type));
assert.deepEqual(timer.map(call=>call.reason),['load','timer']);
assert.deepEqual(timerEvents,[],'a background timer must not request foreground recovery');
const prolonged=await exercise(Array(4).fill([503,'',3]),45000);
assert.equal(prolonged.filter(x=>x.reason==='busy_retry').length,3);
assert.equal(prolonged.at(-1).reason,'timer');
assert.equal(prolonged.at(-1).status,200);
const offline=await exercise([[0],[0],[200]],11000);
assert.deepEqual(offline.map(call=>call.status),[0,0,200]);
const held=await exercise([[409,'activity_busy',90]],95000,true);
assert.equal(held.length,2);assert.ok(held[1].at-held[0].at>=90000);
for(const random of [0,0.99]){
  const busy=await exercise(Array(30).fill([409,'activity_busy',2]),180000,false,null,{random});
  assert.equal(busy.filter(call=>call.reason==='busy_retry').length,3);
  assert.equal(busy[1].at-busy[0].at,2000+Math.floor(400*random));
  for(let i=4;i<busy.length;i++)assert.ok(busy[i].at-busy[i-1].at>=18000&&busy[i].at-busy[i-1].at<26000);
  const bg=await exercise(Array(30).fill([409,'activity_busy',2]),90000,false,null,{random,focused:false});
  assert.equal(bg.length,2);assert.equal(bg[1].reason,'timer');
  assert.equal(bg[1].at-bg[0].at,45000+Math.floor(10000*random));
}
console.log('PASS transient heartbeat conflicts, 503 backoff, bounded retries, stale binding and recovery');
