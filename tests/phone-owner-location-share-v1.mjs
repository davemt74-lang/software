import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
const source=readFileSync(new URL('../phone-owner-location-share-v1.js',import.meta.url),'utf8');
const device={id:'d'.repeat(32),name:'Phone',generation:2};
const position={timestamp:Date.now(),coords:{latitude:33.45,longitude:-112.07,accuracy:8}};
const point={share_ref:'a'.repeat(32)};
const flush=async()=>{for(let i=0;i<25;i++)await Promise.resolve();};
function fixture(){
  const calls=[],sensors=[],timers=[],changes=[],statuses=[];let handler=async action=>({owner_location:{point:action==='owner_location_stop'?null:point,notification:{state:'queued'}}});
  let clock=Math.floor(Date.now()/1000);
  const scope={window:{isSecureContext:true},document:{hidden:false},navigator:{geolocation:{getCurrentPosition:(ok,fail)=>sensors.push({ok,fail})}},crypto:{randomUUID:()=>String(calls.length+1).padStart(32,'0')},setInterval:fn=>timers.push(fn),Date,Error,Number,Map,Promise};
  runInNewContext(source,scope);
  const api=scope.window.VP3PhoneOwnerLocationShareV1({request:async(action,body,keepalive)=>{calls.push({action,body,keepalive});return handler(action,body);},allowed:()=>!scope.document.hidden,onChange:(...args)=>changes.push(args),onStatus:text=>statuses.push(text),now:()=>clock});
  return {api,calls,sensors,timers,changes,statuses,scope,setHandler:fn=>{handler=fn;},setClock:value=>{clock=value;}};
}
{
  const f=fixture(),start=f.api.start(device);f.sensors.shift().fail({code:1});await start;
  assert.equal(f.calls.length,0,'denying browser GPS cannot start a share');assert.match(f.statuses.at(-1),/denied/);
}
{
  const f=fixture(),start=f.api.start(device);f.api.clear();f.sensors.shift().ok(position);await start;
  assert.equal(f.calls.length,0,'a sensor callback after page cleanup cannot send coordinates');
}
{
  const f=fixture();let finish;
  f.setHandler(()=>new Promise(resolve=>{finish=resolve;}));
  const start=f.api.start(device);f.sensors.shift().ok(position);await flush();f.api.clear();
  finish({owner_location:{point,notification:null}});await start;await flush();
  assert.equal(f.api.active(device.id),false);assert.equal(f.changes.length,0,'late start acknowledgement cannot reopen local sharing');
  assert.equal(f.calls[1].action,'owner_location_stop');assert.equal(f.calls[1].keepalive,true,'late acknowledgement is withdrawn from the phone');
}
{
  const f=fixture();f.setHandler(async()=>{throw Error('Lost acknowledgement');});
  const first=f.api.start(device);f.sensors.shift().ok(position);await first;
  f.setHandler(async()=>({owner_location:{point,notification:{state:'queued'}}}));await f.api.start(device);
  assert.equal(f.sensors.length,0,'retry reuses the original reviewed sample');assert.deepEqual(f.calls[0].body,f.calls[1].body,'lost response retry reuses its exact operation identifier');
  f.timers[0]();f.sensors.shift().ok({...position,timestamp:Date.now()+1000,coords:{...position.coords,latitude:33.46}});await flush();
  assert.equal(f.calls.at(-1).action,'owner_location_fix');assert.equal(f.calls.at(-1).body.latitude,33.46,'five-second sensor loop publishes movement');
  await f.api.stop(device);const count=f.calls.length;f.timers[0]();await flush();assert.equal(f.calls.length,count,'stopping prevents further sensor updates');assert.equal(f.api.active(device.id),false);
}
{
  const f=fixture(),end=Math.floor(Date.now()/1000)+900;
  f.setHandler(async action=>({owner_location:{point:action==='owner_location_stop'?null:{...point,ends_epoch:end}}}));
  const start=f.api.start(device,{durationMinutes:15});f.sensors.shift().ok(position);await start;
  assert.equal(f.calls[0].body.duration_minutes,15,'selected duration is included in the explicit share');
  f.setClock(end);f.timers[0]();await flush();
  assert.equal(f.sensors.length,0,'elapsed trip stops before taking another GPS sample');assert.equal(f.api.active(device.id),false);
  assert.equal(f.calls.at(-1).action,'owner_location_stop');assert.match(f.statuses.at(-1),/time ended/);
}
{
  const f=fixture(),end=Math.floor(Date.now()/1000)+900;
  f.setHandler(async()=>({owner_location:{point:{...point,ends_epoch:end}}}));
  const start=f.api.start(device,{durationMinutes:15});f.sensors.shift().ok(position);await start;
  f.timers[0]();f.setClock(end);f.sensors.shift().ok(position);await flush();
  assert.equal(f.calls.filter(c=>c.action==='owner_location_fix').length,0,'GPS callback delayed beyond time limit cannot publish a position');
  assert.equal(f.api.active(device.id),false);
}
{
  const f=fixture();f.setHandler(async()=>{throw Error('Lost acknowledgement');});
  const first=f.api.start(device,{durationMinutes:15});f.sensors.shift().ok(position);await first;
  await f.api.start(device,{durationMinutes:15});assert.deepEqual(f.calls[0].body,f.calls[1].body,'duration survives an exact retry');
  const changed=f.api.start(device,{durationMinutes:60});f.sensors.shift().ok(position);await changed;
  assert.notEqual(f.calls[2].body.request_id,f.calls[1].body.request_id,'changing duration creates a distinct explicit operation');
  assert.equal(f.calls[2].body.duration_minutes,60);
}
console.log('PASS Owner location: permission, lifecycle races, exact retry, cadence, duration intent and sensor cutoff at expiry.');
