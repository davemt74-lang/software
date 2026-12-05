import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
const source=readFileSync(new URL('../phone-owner-location-share-v1.js',import.meta.url),'utf8');
const device={id:'d'.repeat(32),name:'Phone',generation:2};
const position={timestamp:Date.now(),coords:{latitude:33.45,longitude:-112.07,accuracy:8}};
const point={share_ref:'a'.repeat(32)};
const flush=async()=>{for(let i=0;i<25;i++)await Promise.resolve();};
function fixture(){
  const calls=[],sensors=[],timers=[],changes=[],statuses=[];let handler=async action=>({owner_location:{point:['owner_location_stop','owner_trip_end'].includes(action)?null:point,notification:{state:'queued'}}});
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
{
  const f=fixture(),start=f.api.start(device,{durationMinutes:30,trip:true});f.sensors.shift().ok(position);await start;
  assert.equal(f.calls[0].action,'owner_trip_start');assert.equal(f.calls[0].body.duration_minutes,30);
  f.timers[0]();await f.api.endTrip(device);f.sensors.shift().ok(position);await flush();
  assert.equal(f.calls.at(-1).action,'owner_trip_end');assert.equal(f.api.active(device.id),false);
  assert.equal(f.calls.filter(c=>c.action==='owner_location_fix').length,0,'late sensor after End trip cannot publish another location');
}
{
  const f=fixture();f.setHandler(async()=>{throw Error('Lost trip acknowledgement');});
  const first=f.api.start(device,{durationMinutes:15,trip:true});f.sensors.shift().ok(position);await first;
  assert.equal(f.api.pendingTrip(device.id),true,'lost trip acknowledgement remains explicitly retryable after state polling');
  await f.api.start(device,{durationMinutes:15,trip:true});assert.deepEqual(f.calls[0].body,f.calls[1].body,'trip retry preserves its exact intent');
  const plain=f.api.start(device,{durationMinutes:15});f.sensors.shift().ok(position);await plain;
  assert.equal(f.api.pendingTrip(device.id),false,'changing intent removes the trip retry action');
  assert.equal(f.calls[2].action,'push_location');assert.notEqual(f.calls[2].body.request_id,f.calls[1].body.request_id,'switching between trip and plain sharing starts a new explicit intent');
}
{
  const f=fixture();let acknowledge;
  f.setHandler(action=>action==='owner_trip_resume'
    ?new Promise(resolve=>{acknowledge=resolve;})
    :Promise.resolve({owner_location:{point:{...point,paused:true}}}));
  const resume=f.api.resumeTrip({...device,owner_location:{point:{...point,paused:true}}});
  f.sensors.shift().ok(position);await flush();
  const publisher=f.calls[0].body.publisher_ref;
  f.api.clear();
  acknowledge({owner_location:{point}});
  await resume;await flush();
  assert.equal(f.api.active(device.id),false,'late resume acknowledgement cannot restart browser GPS');
  assert.equal(f.calls.at(-1).action,'owner_trip_pause');
  assert.equal(f.calls.at(-1).body.publisher_ref,publisher,'late cleanup can pause only its own resumed publisher');
  assert.equal(f.calls.at(-1).keepalive,true);
}
const tripRef='b'.repeat(32);
const activeLocation={point:{...point,expires_epoch:Math.floor(Date.now()/1000)+300},
  trip:{current:{trip_ref:tripRef,state:'on_my_way'}}};
async function activeTrip(){
  const f=fixture();
  f.setHandler(async()=>({owner_location:activeLocation}));
  const start=f.api.start(device,{trip:true});f.sensors.shift().ok(position);await start;
  return f;
}
const state=location=>[{...device,status:'approved',owner_location:location}];
{
  const f=await activeTrip();
  f.timers[0]();
  f.scope.document.hidden=true;
  f.api.clear(true);
  f.sensors.shift().ok(position);await flush();
  f.scope.document.hidden=false;
  f.timers[0]();
  assert.equal(f.sensors.length,0,'returning to the tab waits for current server authority');
  assert.deepEqual(f.calls.map(c=>c.action),['owner_trip_start'],'a hidden tab sends no late fix or explicit pause');
  f.api.reconcile(state(activeLocation));f.timers[0]();
  f.sensors.shift().ok({...position,timestamp:Date.now()-10000});await flush();
  assert.equal(f.calls.length,1,'a cached fix predating recovery cannot resume a trip');
  f.timers[0]();f.sensors.shift().ok({...position,timestamp:Date.now()});await flush();
  assert.equal(f.calls.at(-1).action,'owner_location_fix');
  assert.equal(f.calls.at(-1).body.share_ref,point.share_ref,'the existing share continues without a new start or resume claim');
}
{
  const f=await activeTrip();
  f.timers[0]();const frozen=f.sensors.shift();
  f.api.clear(true);f.api.reconcile(state(activeLocation));f.timers[0]();
  const fresh=f.sensors.shift();assert.ok(fresh,'a frozen GPS callback cannot block the returning page');
  frozen.ok(position);await flush();f.timers[0]();
  assert.equal(f.sensors.length,0,'a late callback cannot unlock a newer in-flight sample');
  fresh.ok({...position,timestamp:Date.now()});await flush();
  assert.equal(f.calls.filter(c=>c.action==='owner_location_fix').length,1);
}
for(const location of [
  {...activeLocation,point:{...activeLocation.point,paused:true}},
  {...activeLocation,point:{...activeLocation.point,publisher_changed:true}},
  {...activeLocation,point:{...activeLocation.point,expires_epoch:1}},
  {...activeLocation,point:{...activeLocation.point,share_ref:'other'}},
  {...activeLocation,trip:{current:{state:'ended',trip_ref:tripRef}}},
  {...activeLocation,trip:{current:{state:'on_my_way',trip_ref:'replacement'}}},
  {point:null,trip:{current:null}}
]){
  const f=await activeTrip();f.api.clear(true);f.api.reconcile(state(location));
  f.timers[0]();await flush();
  assert.equal(f.sensors.length,0,'a paused, changed, revoked or expired trip cannot restart the sensor');
  assert.equal(f.api.active(device.id),false);
}
{
  const f=await activeTrip();f.timers[0]();f.sensors.shift().fail({code:1});await flush();
  f.api.reconcile(state(activeLocation));f.timers[0]();
  assert.equal(f.calls.at(-1).action,'owner_trip_pause');
  assert.equal(f.sensors.length,0,'denied permission requires an explicit restart');
}
console.log('PASS Owner location and trips: lifecycle races, exact intent retry, recovery, End trip and sensor cutoff at expiry.');
