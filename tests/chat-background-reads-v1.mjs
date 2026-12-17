import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import assert from 'node:assert/strict';
const source=readFileSync(new URL('../chat-startup-requests-v1.js',import.meta.url),'utf8');
const timeouts=new Map(),calls=[];
let now=0;
const page=new EventTarget();
page.STONEFELLOW_CHAT={userId:1,agentId:4,mainFeedConversationId:9,workingAttentionBinding:'binding'};
page.fetch=(path,options)=>new Promise((resolve,reject)=>{
  options?.signal?.addEventListener('abort',()=>reject(options.signal.reason));
  calls.push({path,resolve:()=>resolve(Response.json({from:calls.length}))});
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
assert.equal(snap().timedOut,1);assert.equal(snap().active,0);
page.dispatchEvent(new Event('pagehide'));
console.log('PASS duplicate reads, cloned bodies, burst at 25 minutes, Send bypass, abort, no sharing across writes or bindings, timeout and cleanup');
