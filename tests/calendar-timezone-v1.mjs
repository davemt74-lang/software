import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source=fs.readFileSync('calendar-timezone-v1.js','utf8');
function run({zone='America/Chicago',browser='America/Phoenix',explicit=false,stored='',href='https://vp3.test/calendar.php?month=2026-12',blocked=false}={}){
 const storage=new Map(stored?[['vp3-calendar-timezone.1',stored]]:[]),redirects=[];
 const context={window:{VP3_CALENDAR_TIMEZONE_V1:{owner_id:1,timezone:zone,explicit}},URL,
  location:{href,replace:value=>redirects.push(value)},localStorage:{getItem:key=>{if(blocked)throw Error('storage unavailable');return storage.get(key)||null;},setItem:(key,value)=>{if(blocked)throw Error('storage unavailable');storage.set(key,value);}},
  Intl:{DateTimeFormat:function(locale,options){return new Intl.DateTimeFormat(locale,{...options,timeZone:options?.timeZone??browser});}}};
 vm.runInNewContext(source,context);return {storage,redirects};
}
let result=run();let target=new URL(result.redirects[0]);
assert.equal(target.searchParams.get('timezone'),'America/Phoenix');assert.equal(target.searchParams.get('month'),'2026-12');
result=run({zone:'America/Chicago',explicit:true});assert.deepEqual(result.redirects,[]);assert.equal(result.storage.get('vp3-calendar-timezone.1'),'America/Chicago');
result=run({stored:'America/Los_Angeles'});assert.equal(new URL(result.redirects[0]).searchParams.get('timezone'),'America/Los_Angeles');
result=run({stored:'invalid timezone'});assert.equal(new URL(result.redirects[0]).searchParams.get('timezone'),'America/Phoenix');
result=run({blocked:true});assert.equal(new URL(result.redirects[0]).searchParams.get('timezone'),'America/Phoenix');
result=run({zone:'America/Phoenix'});assert.deepEqual(result.redirects,[]);
result=run({explicit:true,blocked:true});assert.deepEqual(result.redirects,[]);
console.log('PASS Calendar display timezone selection, shared preference, navigation and redirect fencing');
