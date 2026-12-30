import vm from 'node:vm';
import fs from 'node:fs';
import {webcrypto as crypto} from 'node:crypto';
import assert from 'node:assert/strict';

const script = fs.readFileSync(new URL('../browser-usage-v1.js',import.meta.url),'utf8');
const events = {}, timers = new Map(), sent = [];
let time=0, counter=0, focus=true, code=204;
function listen(name,fn) { (events[name]??=[]).push(fn); }
function fire(name,overrides={}) {
  for(const fn of events[name] || []) fn({type:name,isTrusted:true,...overrides});
}
function advance(ms) {
  const target=time+ms;
  for(;;) {
    const next=[...timers.entries()].sort((a,b)=>a[1].at-b[1].at)[0];
    if(!next || next[1].at>target) break;
    time=next[1].at;
    timers.delete(next[0]);
    next[1].fn();
  }
  time=target;
}
const window={};
window.self=window.top=window;
const env={
  window,crypto,URLSearchParams,URL,location:new URL('https://vp3.test/chat.php'),
  navigator:{onLine:true},
  document:{
    currentScript:{dataset:{usageApi:'/api/browser-usage-v1.php',usageScope:'scope',usageIssued:'12345',usageCsrf:'nonce'}},
    querySelector:()=>null,hidden:false,hasFocus:()=>focus,addEventListener:listen
  },
  Date:{now:()=>time},performance:{now:()=>time},addEventListener:listen,
  setTimeout(fn,ms) {timers.set(++counter,{fn,at:time+ms});return counter;},
  clearTimeout(id){timers.delete(id);},
  async fetch(path,req) {
    assert.equal(path,'/api/browser-usage-v1.php');
    assert.equal(req.headers['X-VP3-Usage'],'scope');
    assert.equal(req.credentials,'same-origin');
    assert.equal(req.redirect,'error');
    const payload=Object.fromEntries(req.body);
    assert.deepEqual(Object.keys(payload).sort(),['active','at','csrf_token','gap','seconds','seq','tab']);
    sent.push(payload);
    return {status:code,ok:code===204};
  }
};
vm.runInNewContext(script,env);
vm.runInNewContext(script,env);
assert.equal(events.pointerdown.length,1);
fire('focus');
fire('keydown',{isTrusted:false});
advance(300000);
assert.equal(sent.length,0,'no credit for passive loads and script input');
fire('pointerdown');
for(let i=0;i<299;i++) {advance(100);fire('keydown');}
assert.equal(sent.length,0,'coalesce high frequency input');
advance(100);
assert.equal(sent.length,1);
assert.equal(sent[0].seconds,'30');
advance(5300);
focus=false;
fire('blur');
env.document.hidden=true;
fire('visibilitychange');
fire('pagehide');
assert.equal(sent.length,2);
assert.equal(sent[1].seconds,'5');
assert.equal(sent[1].active,'0');
fire('keydown');
advance(600000);
assert.equal(sent.length,2,'hidden time');
env.document.hidden=false;
focus=true;
fire('wheel');
advance(600000);
assert.equal(sent.length,6,'only two minutes of idle reading allowed');
assert.equal(sent[5].active,'0');
fire('touchstart');
time+=180000;
fire('blur');
assert.equal(sent.length,6,'suspension is not active time');
fire('touchmove');
advance(30000);
assert.equal(sent[6].gap,'1','signal loss is labeled');
env.navigator.onLine=false;
fire('offline');
fire('keydown');
advance(30000);
env.navigator.onLine=true;
fire('pointerdown');
code=403;
advance(30000);
await new Promise(resolve=>setImmediate(resolve));
assert.equal(sent[7].gap,'1');
fire('keydown');
advance(60000);
assert.equal(sent.length,8,'old tab stops after session change');
assert.equal(new Set(sent.map(r=>r.tab)).size,1);
assert.deepEqual(sent.map(r=>r.seq),Array.from({length:8},(_,i)=>String(i+1)));
console.log('Browser activity cadence, focus, idle, offline, revocation and payload checks passed');
