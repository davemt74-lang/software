import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import assert from 'node:assert/strict';
const source=readFileSync(new URL('../chat-startup-requests-v1.js',import.meta.url),'utf8');
const timeouts=new Map(),calls=[];
let now=0;
const page=new EventTarget();
page.document={readyState:'interactive'};
page.STONEFELLOW_CHAT={userId:1,agentId:4,mainFeedConversationId:9,workingAttentionBinding:'binding'};
page.fetch=(path,options)=>new Promise((resolve,reject)=>{
  options?.signal?.addEventListener('abort',()=>reject(options.signal.reason));
  calls.push({path,reject,resolve:()=>resolve(Response.json({from:calls.length}))});
});
runInNewContext(source,{window:page,performance:{now:()=>now},location:new URL('https://example.test/chat.php'),
  setTimeout(fn,ms){timeouts.set(fn,ms);return fn;},clearTimeout(fn){timeouts.delete(fn);},
  URL,Headers,AbortController,AbortSignal,DOMException,requestAnimationFrame:fn=>fn()});
const snap=()=>page.VP3ChatStartupRequestsV1.snapshot();
const flush=()=>new Promise(resolve=>setImmediate(resolve));
const read='/api/chat-notifications-brain-v240.php?action=state';
const load=page.fetch(read),copy=page.fetch(read);
assert.equal(snap().queued,1);
page.dispatchEvent(new Event('vp3:chat-context-ready'));
await flush();
assert.equal(calls.length,0,'history can be visible before the tab finishes loading');
page.document.readyState='complete';
page.dispatchEvent(new Event('load'));
for(const [callback,ms] of [...timeouts])if(ms===500)callback();
await flush();
assert.equal(calls.length,1);
calls[0].resolve();
assert.deepEqual(await (await load).json(),await (await copy).json());
assert.equal(snap().joined,1);
// A second burst happens much later, after the old scheduler retired.
now=25*60*1000;
const burst=Array.from({length:12},(_,i)=>page.fetch('/api/agent-chat-read-v1.php?action=sidebar&conversation_ids='+i));
const stop=new AbortController();
const aborted=page.fetch(read,{signal:stop.signal});
stop.abort();
await assert.rejects(aborted,{name:'AbortError'});
await flush();
assert.equal(snap().active,3);assert.equal(snap().queued,9);
const send=page.fetch('/api/chat-v236.php',{method:'POST',body:'{"action":"send"}'});
assert.ok(calls[4].path.endsWith('/chat-v236.php'));
calls[4].resolve();await send;
for(let i=1;i<14;i++){if(i!==4){calls[i].resolve();await flush();}}
await Promise.all(burst);
assert.equal(snap().peak,3);assert.equal(snap().queued,0);
const before=calls.length;
const first=page.fetch(read);
const write=page.fetch('/api/chat-notifications-brain-v240.php',{method:'POST',body:'{"action":"mark_read"}'});
const next=page.fetch(read);
const separate=page.fetch(read,{headers:{'X-VP3-Working-Attention':'second'}});
await flush();
assert.equal(calls.length,before+4,'do not share a response across a write or a binding change');
for(const c of calls.slice(before))c.resolve();
await Promise.all([first,write,next,separate]);
const hung=page.fetch('/api/phone-workspace-v1.php?action=state');
await flush();
for(const [callback,ms] of timeouts)if(ms===12000)callback();
await assert.rejects(hung,{name:'AbortError'});
assert.equal(snap().lastTimeout,'phone-workspace-v1.php');assert.equal(snap().timedOut,1);assert.equal(snap().active,0);
const a=new AbortController(),b=new AbortController(),number=calls.length;
const p1=page.fetch(read,{signal:a.signal}),p2=page.fetch(read,{signal:b.signal});
await flush();assert.equal(calls.length,number+1);
a.abort();await assert.rejects(p1,{name:'AbortError'});
calls[number].resolve();assert.equal((await p2).status,200);
for(let n=0;n<2;n++){
  const stalled=page.fetch('/api/homeserver-status.php');
  await flush();for(const [cb,ms] of [...timeouts])if(ms===4000)cb();
  await assert.rejects(stalled,{name:'AbortError'});
}
await assert.rejects(page.fetch('/api/homeserver-status.php'),{vp3QueueDeferred:true});
assert.equal(snap().cooling,1);
now+=6500;
const resume=page.fetch('/api/homeserver-status.php');
await flush();calls.at(-1).resolve();await resume;
assert.equal(snap().active,0);
const startPolls=calls.length;
const waiting=[
  page.fetch('/api/profile-calls-pa3c.php?action=owner_state'),
  page.fetch('/api/profile-speech-pa4a.php?action=owner_state'),
  page.fetch('/api/agent-top-of-mind-v1.php?action=work'),
  page.fetch('/api/chat-notifications-brain-v240.php',{method:'POST',body:'{"action":"doorbell_list"}'}),
  page.fetch('/api/chat-v236.php',{method:'POST',body:'{"action":"activity"}'}),
  page.fetch('/api/agent-phone-shell-v1.php',{method:'POST',body:'{"action":"activity"}'})
];
await flush();
assert.equal(snap().active,3);assert.equal(snap().queued,3,'post-startup polling shares the concurrency limit');
const call=page.fetch('/api/profile-calls-pa3c.php',{method:'POST',body:'{"action":"join"}'});
calls.at(-1).resolve();await call;
for(let i=startPolls;i<calls.length;i++){calls[i].resolve();await flush();}
await Promise.all(waiting);
const teamAt=calls.length,teamPath='/api/team-chat-v109.php?action=poll&since=120';
const team=[page.fetch(teamPath),page.fetch(teamPath),page.fetch(teamPath+'1')];
await flush();
assert.equal(calls.length,teamAt+2,'only identical overlapping team reads can share a response');
assert.equal(snap().active,2,'later Team Chat reads also share the background budget');
for(const c of calls.slice(teamAt))c.resolve();
await Promise.all(team);
const passiveAt=calls.length;
const low=[1,2,3].map(i=>page.fetch(teamPath+'&s='+i));
await flush();
assert.equal(calls.length,passiveAt+2,'passive reads leave a slot for an active panel');
assert.equal(snap().queued,1);
const panelPath='/api/phone-workspace-v1.php?action=state';
const panel=page.fetch(panelPath);
await flush();
assert.equal(calls[passiveAt+2].path,panelPath,'a queued background read cannot block the open Phone panel');
calls[passiveAt].resolve();await flush();
assert.equal(calls.at(-1).path,teamPath+'&s=3','passive polls resume when a slot opens');
for(const c of calls.slice(passiveAt+1))c.resolve();
await Promise.all([...low,panel]);
const end=calls.length;
const results=Promise.allSettled(Array.from({length:32},(_,i)=>page.fetch('/api/agent-chat-read-v1.php?action=sidebar&id='+i)));
await flush();
assert.equal(snap().queued,12);assert.equal(snap().active,3);assert.equal(snap().overflow,17);
const urgent=page.fetch('/api/cognitive-presentation-v510.php?action=initiative_diagnostics',{priority:'high'});
assert.equal(calls.length,end+4,'DDD bypasses stalled background reads');
calls.at(-1).resolve();await urgent;
const settings=['coding-canvas-settings-v1.php','initiative-canvas-settings-v1.php','main-feed-push-v1.php?action=status'];
const setup=Promise.all(settings.map(path=>page.fetch('/api/'+path)));
assert.equal(snap().overflow,17,'initial settings survive a saturated poll queue');
const alertPath='/api/chat-notifications-brain-v240.php?action=attention';
const alertRead=page.fetch(alertPath);calls[end].resolve();await flush();
assert.equal(calls.at(-1).path,alertPath,'notification status takes the next available slot');
calls.at(-1).resolve();await alertRead;
now+=6000; // Hidden-tab timers can wake late. Do not send expired work.
for(const c of calls.slice(end+1,end+3))c.resolve();
await flush();
assert.deepEqual(calls.slice(end+5).map(c=>c.path),settings.map(path=>'/api/'+path));
for(const c of calls.slice(end+5))c.resolve();
await setup;
const settled=await results;
assert.equal(settled.filter(v=>v.status==='fulfilled').length,3);
assert.equal(snap().active,0);assert.equal(snap().queued,0);
// Single-worker hosting can age the entire startup queue. A passive
// Canvas resume must not take the reserved place for visible shortcuts.
const backlogStart=calls.length;
const sidebar='/api/agent-chat-read-v1.php?action=sidebar';
const backlog=Array.from({length:15},(_,i)=>page.fetch(sidebar+'&backlog='+i));
await flush();
const canvas=(action)=>page.fetch('/api/coding-canvas-v1.php',{method:'POST',body:JSON.stringify({action})});
await assert.rejects(canvas('resume'),{name:'AbortError',vp3QueueDeferred:true});
// Start with a full queue, then free one normal queue place. A second
// list refresh supersedes the first before the page gets a network slot.
calls[backlogStart].resolve();await flush();
const list=canvas('list');
const newest=page.fetch('/api/coding-canvas-v1.php?newest',{method:'POST',body:'{"action":"list"}'});
now+=1800;
calls[backlogStart+1].resolve();await flush();
assert.equal(calls[backlogStart+4].path,'/api/coding-canvas-v1.php?newest','latest shortcuts get the first available slot');
const refresh=canvas('list');
calls[backlogStart+4].resolve();await flush();
assert.equal(calls[backlogStart+5].path,sidebar+'&backlog=4','a second refresh cannot jump the old backlog');
assert.equal(snap().peak,3);
for(let i=backlogStart+1;i<calls.length;i++){calls[i].resolve();await flush();}
await Promise.all([...backlog,list,newest,refresh]);
assert.equal(snap().queued,0);
const revived=page.fetch(read);await flush();calls.at(-1).resolve();await revived;
for(const name of ['main-feed-push-v1.php','gmail-inbox-initial-v1.php']){
  const endpoint='/api/'+name,base=calls.length;
  const status=value=>({method:'POST',credentials:'same-origin',body:JSON.stringify({action:'status',csrf_token:value})});
  const group=[page.fetch(endpoint,status('PRIVATE_TOKEN')),page.fetch(endpoint,status('PRIVATE_TOKEN')),
    page.fetch(endpoint,status('other')),page.fetch(endpoint,{...status('PRIVATE_TOKEN'),redirect:'error'})];
  await flush();assert.equal(calls.length,base+3,'only matching status bodies and policies share the read');
  for(const c of calls.slice(base))c.resolve();
  const responses=await Promise.all(group);
  assert.deepEqual(await responses[0].json(),await responses[1].json());
  assert.ok(!JSON.stringify(snap()).includes('PRIVATE_TOKEN'));
  const writes=[1,2].map(()=>page.fetch(endpoint,{method:'POST',body:JSON.stringify({action:'test'})}));
  assert.equal(calls.length,base+5,'mutations cannot join');calls.slice(-2).forEach(c=>c.resolve());await Promise.all(writes);
}
for(const [file,action] of [['player-library-v76','recent_history'],['agent-phone-shell-v1','activity']]){
  const endpoint='/api/'+file+'.php',begin=calls.length,cancel=new AbortController();
  const request={method:'POST',body:JSON.stringify({action,csrf_token:'PRIVATE_TOKEN'})};
  const cancelOne=page.fetch(endpoint,{...request,signal:cancel.signal});
  const burst=Array.from({length:20},()=>page.fetch(endpoint,request));
  await flush();assert.equal(calls.length,begin+1);
  cancel.abort();await assert.rejects(cancelOne,{name:'AbortError'});
  calls.at(-1).resolve();
  assert.ok((await Promise.all(burst)).every(response=>response.ok));
  assert.ok(!JSON.stringify(snap()).includes('PRIVATE_TOKEN'));
}
console.log('PASS shared read-only Phone and music requests with independent cancellation');
const leavingRead=page.fetch('/api/cognitive-presentation-v510.php?action=state');
const leavingCopy=page.fetch('/api/cognitive-presentation-v510.php?action=state');
await flush();
page.dispatchEvent(new Event('visibilitychange'));
assert.equal(snap().active,1,'switching tabs preserves the active status check');
page.dispatchEvent(new Event('beforeunload'));
await Promise.all([leavingRead,leavingCopy].map(read=>assert.rejects(read,{name:'AbortError'})));
await flush();
assert.equal(snap().active,0,'page replacement cancels both subscriptions and frees the slot');
const oldCount=calls.length,restart=page.fetch(read);
await flush();assert.equal(calls.length,oldCount,'new navigation has priority over old polls');
for(const [callback,ms] of [...timeouts])if(ms===2500)callback();
await flush();assert.equal(calls.length,oldCount+1,'cancelled navigation resumes checks');
calls.at(-1).resolve();await restart;
console.log('PASS independent cancellation, bounded 32-read burst, DDD bypass, late timers and recovery');
// Native WebKit can reject a request before sending pagehide. No queued
// poll should enter the old document from a network rejection callback.
const beforeLeave=calls.length;
const cancelledQueue=Promise.allSettled(Array.from({length:6},(_,i)=>page.fetch(read+'&leaving='+i)));
await flush();
assert.equal(calls.length,beforeLeave+3);
for(const call of calls.slice(beforeLeave))call.reject(new TypeError('Load request cancelled'));
await flush();
assert.equal(calls.length,beforeLeave+3,'cancellations do not flush the queue in the departing document');
page.dispatchEvent(new Event('pagehide'));
for(const [callback,ms] of timeouts)if(ms===50)callback();
await flush();
assert.ok((await cancelledQueue).every(item=>item.status==='rejected'));
assert.equal(calls.length,beforeLeave+3);
assert.equal(snap().queued,0);
console.log('PASS duplicate reads, cloned bodies, burst at 25 minutes, Send bypass, abort, no sharing across writes or bindings, timeout and cleanup');

// The first activity check cannot spend seconds behind optional startup work.
for(const delay of [0,1600]){
  const tab=new EventTarget(), issued=[], timers=new Map();
  let elapsed=0;
  tab.document={readyState:'complete'};
  tab.STONEFELLOW_CHAT={userId:3,agentId:4,mainFeedConversationId:9,workingAttentionBinding:'session'};
  tab.fetch=async(url,options)=>{issued.push([url,options.priority]);return Response.json({ok:true});};
  runInNewContext(source,{window:tab,performance:{now:()=>elapsed},location:new URL('https://example.test/chat.php'),
    setTimeout(fn,ms){timers.set(fn,ms);return fn;},clearTimeout(fn){timers.delete(fn);},
    URL,Headers,AbortController,AbortSignal,DOMException,requestAnimationFrame:fn=>fn()});
  const icons='/api/coding-canvas-v1.php?action=list', beat='/api/agent-activity-v94.php?action=heartbeat';
  const jobs=[tab.fetch(read),tab.fetch(beat),tab.fetch(icons)];
  const arrival='/api/chat-v236.php';
  if(delay){
    const poll=()=>tab.fetch(arrival,{method:'POST',body:'{"action":"activity","conversation_id":9}'});
    elapsed=delay;
    jobs.push(poll(),poll());
  }
  tab.dispatchEvent(new Event('vp3:chat-context-ready'));
  for(const [fn,ms] of timers)if(ms===500)fn();
  await Promise.all(jobs);
  assert.deepEqual(issued,[[icons,'low'],[beat,'auto'],...(delay?[[arrival,'low'],[read,'low'],[arrival,'low']]:[[read,'low']])]);
  assert.equal(tab.VP3ChatStartupRequestsV1.snapshot().peak,1);
  tab.dispatchEvent(new Event('pagehide'));
  console.log(delay?'PASS only the first Chat arrival check goes ahead of delayed setup work':'PASS first Chat heartbeat follows visible shortcuts before the optional queue');
}
