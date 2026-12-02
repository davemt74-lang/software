import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source=fs.readFileSync('tracky-federation-fleet-health-v280.js','utf8');
const fields=new Map();
function element(key){if(!fields.has(key))fields.set(key,{innerHTML:'',textContent:'',addEventListener(type,fn){this[type]=fn;}});return fields.get(key);}
const root={dataset:{},querySelector:element};
const events={};const intervals=[];const requests=[];
const document={hidden:false,getElementById:()=>root,addEventListener:(type,fn)=>events[type]=fn};
vm.runInNewContext(source,{document,AbortController,setTimeout:()=>1,clearTimeout:()=>{},setInterval:fn=>intervals.push(fn),
 fetch:(url,options)=>new Promise((resolve,reject)=>requests.push({url,options,resolve,reject}))});
const flush=()=>new Promise(resolve=>setImmediate(resolve));
function answer(index,{fresh=true,available=true,state='healthy',label='Private device'}={}){
 requests[index].resolve({ok:true,json:async()=>({ok:true,federation_fleet_health:{available,snapshots:[{fresh}],preferred_fleet_health:{
 overall_state:state,counts:{sites:1,devices:1,degraded:state==='stale'?1:0,critical:0},sites:[{site_id:'test',state,label:'Home',
 diagnostics_current:fresh,federation_state:fresh?'current':'last_known',devices:[{device_id:'one',label,state,runtime_status:fresh?'online':'last_known'}]}]}}})});
}
assert.equal(requests.length,1);answer(0,{label:'<script>Private device</script>'});await flush();
assert.match(element('[data-cffh280-overall]').innerHTML,/healthy/);
assert.match(element('[data-cffh280-list]').innerHTML,/&lt;script&gt;/);
assert.doesNotMatch(element('[data-cffh280-list]').innerHTML,/<script>/);
assert.equal(element('[data-cffh280-status]').textContent,'Current HomeServer report');
intervals[0]();answer(1,{fresh:false,state:'stale'});await flush();
assert.match(element('[data-cffh280-overall]').innerHTML,/stale/);
assert.equal(element('[data-cffh280-status]').textContent,'Last-known HomeServer report');
intervals[0]();requests[2].reject(new Error('Unavailable'));await flush();
assert.doesNotMatch(element('[data-cffh280-list]').innerHTML,/Private device/);
assert.doesNotMatch(element('[data-cffh280-overall]').innerHTML,/healthy/);
// A late successful response cannot overwrite a newer revocation/error.
const refresh=element('[data-cffh280-refresh]').click;
void refresh();void refresh();
requests[4].resolve({ok:false,json:async()=>({ok:false,error:'Permission revoked'})});await flush();
answer(3);await flush();
assert.equal(element('[data-cffh280-status]').textContent,'Permission revoked');
assert.doesNotMatch(element('[data-cffh280-list]').innerHTML,/Private device/);
assert.equal(requests[3].options.signal.aborted,true);
document.hidden=true;intervals[0]();assert.equal(requests.length,5);
document.hidden=false;events.visibilitychange();assert.equal(requests.length,6);
answer(5,{available:false});await flush();
assert.equal(element('[data-cffh280-status]').textContent,'No current fleet report available.');
console.log('TRACKY_FLEET_READ_UI_CURRENT_REVOKED_STALE_RACES=PASS');
