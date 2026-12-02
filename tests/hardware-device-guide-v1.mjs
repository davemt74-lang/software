import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const context={window:{},URL};vm.runInNewContext(fs.readFileSync(new URL('../hardware-device-guide-v1.js',import.meta.url),'utf8'),context);
const {project,supportReport,readerCommand}=context.window.VP3KitGuideV1;
const now=Date.parse('2026-12-02T20:00:00Z'),copy=value=>JSON.parse(JSON.stringify(value));
const profiles={a:{components:['controller','microphone','speaker','power']}};
const scope={unitId:'unit-a',deviceId:'device-a',profiles,agentId:0,conversationId:42,now};
const row={id:'device-a',owned_unit_id:'unit-a',installation_id:'installation-a',profile:'a',name:'Office kit',kind:'physical',state:'connected',
  last_contact:new Date(now).toISOString(),last_report:new Date(now).toISOString(),report_source:'usb_driver',board_link:'connected',firmware_reported:'0.1.0',sdk_reported:'reader-1',
  permissions:{'device.connect':true,'device.state.report':true,'announcement.receive':true,'announcement.acknowledge':true},
  connection_test:{state:'acknowledged',current_session:true,agent_id:0,conversation_id:42},
  components:profiles.a.components.map(id=>({id,state:id==='power'?'unknown':'ready',fresh:true,measurements:{}}))};
const snapshot={available:true,units:[{id:'unit-a',name:'Purchased kit',profile:'a'},{id:'unit-b',name:'Identical purchased kit',profile:'a'}],devices:[row,{...copy(row),id:'device-b',installation_id:'installation-b',owned_unit_id:'unit-b'}]};
let checks=0;const check=(value,label)=>{assert.ok(value,label);checks++;};
const derive=(change,selected=scope)=>{const data=copy(snapshot);change?.(data.devices[0],data);return project(data,selected);};
let view=derive();check(view.passed&&view.board&&view.steps.every(s=>s.state==='complete'),'Five software steps require fresh independent evidence; unmeasured power is not a fabricated reading');
check(derive(null,{...scope,deviceId:'device-b'}).row===null,'A second identical kit cannot lend its installation to this unit');
check(derive(null,{...scope,unitId:'missing'}).unit===null,'Missing purchase record cannot be inferred from a matching model');
check(derive((r,d)=>d.available=false).available===false,'Unavailable inventory clears all claimed progress');
for(const state of ['revoked','suspended','disabled','offline']){
 view=derive(r=>r.state=state);check(!view.passed&&!view.canTest&&view.parts.every(p=>p.state==='unknown'),state+' withdraws current progress and component readings');
}
view=derive(r=>r.last_report=new Date(now-91000).toISOString());check(view.online&&!view.report&&view.passed&&view.parts.every(p=>p.state==='unknown'),'Fresh gateway receipt cannot make old components current');
view=derive(r=>r.last_contact=new Date(now-91000).toISOString());check(!view.online&&!view.canTest,'Gateway contact expires independently');
view=derive(r=>r.last_report=new Date(now+1000).toISOString());check(!view.report,'Future timestamps cannot extend readiness');
view=derive(r=>r.last_contact=[r.last_contact]);check(!view.online,'A list cannot masquerade as a typed timestamp');
view=derive(r=>r.board_link='disconnected');check(view.online&&!view.board&&view.summary.includes('USB board unavailable'),'Online gateway and disconnected board remain separate');
view=derive(r=>r.report_source='device_report');check(!view.board,'A generic device claim cannot prove a responding USB board');
view=derive(r=>r.components[2].state='error');check(view.steps.find(s=>s.id==='parts').state==='attention','Component fault blocks successful component qualification');
view=derive(r=>r.components[0].fresh='false');check(view.parts[0].state==='unknown','Text false cannot make a component fresh');
view=derive(r=>r.components[0].state=true);check(view.parts[0].state==='unknown','Boolean component state cannot become a ready claim');
view=derive(r=>r.components={controller:'ready'});check(view.parts.every(p=>p.state==='unknown'),'Malformed component arrays fail closed');
for(const field of ['current_session','agent_id','conversation_id']){
 view=derive(r=>r.connection_test[field]=field==='current_session'?'false':false);check(!view.passed,field+' rejects ambiguous JSON types');
}
view=derive(r=>r.connection_test.conversation_id=99);check(!view.passed,'Another private conversation cannot satisfy the current round trip');
view=derive(r=>r.connection_test.agent_id=7);check(!view.passed,'Another Agent cannot satisfy the current round trip');
view=derive(r=>r.connection_test.current_session=false);check(!view.passed,'Previous-session acknowledgement cannot verify reconnect');
view=derive(r=>{r.connection_test.current_session=false;r.connection_test.id='old-command';},{...scope,testIntent:{state:'waiting',commandId:'old-command'}});check(view.canTest&&!view.passed,'Reconnected session can start a fresh test after an older confirmed receipt');
view=derive(null,{...scope,testIntent:{state:'unknown',commandId:null}});check(!view.passed&&view.canTest&&view.summary.includes('unconfirmed'),'An uncertain new request cannot inherit an older passing receipt');
view=derive(r=>r.connection_test.id='new-command',{...scope,testIntent:{state:'waiting',commandId:'new-command'}});check(view.passed,'Only a matching saved receipt confirms the pending request');
view=derive(r=>r.connection_test.id='another-command',{...scope,testIntent:{state:'waiting',commandId:'new-command'}});check(!view.passed,'Another command receipt cannot satisfy the active request');
view=derive(r=>r.connection_test={state:'queued',expires_at:now/1000+60});check(!view.canTest,'An outstanding test prevents duplicate dispatch');
view=derive(r=>r.connection_test={state:'queued',expires_at:now/1000-1});check(view.canTest,'Expired pending display permits an explicit fresh test');
view=derive(r=>r.connection_test={id:'old-command',state:'expired',expires_at:now/1000-1},{...scope,testIntent:{state:'waiting',commandId:'old-command'}});check(view.canTest,'An expired confirmed request cannot deadlock retry');
view=derive(r=>r.permissions['announcement.receive']='true');check(!view.canTest,'Only a JSON boolean grants test receipt permission');
view=derive(r=>r.permissions['device.connect']='false');check(!view.online&&!view.passed,'Ambiguous connect permission cannot preserve live connection progress');
view=derive(r=>r.permissions['device.state.report']=false);check(!view.report&&view.parts.every(p=>p.state==='unknown'),'Withdrawn report permission clears current component readings');
view=derive(r=>r.components[0].measurements={battery_percent:50});check(Object.keys(view.parts[0].measurements).length===0,'Power measurements cannot be attributed to a controller component');
view=derive(r=>{r.kind='simulated';r.report_source='simulation';r.board_link='unverified';});check(view.simulated&&view.summary.startsWith('Simulation')&&view.passed,'Simulation can qualify software without a physical board claim');
const dirty=copy(snapshot);dirty.devices[0].credential='vp3kit_'+'a'.repeat(64);dirty.devices[0].session_token='vp3sess_'+'b'.repeat(64);dirty.private_chat_text='private-chat-must-not-leak';dirty.pairing={verifier:'c'.repeat(64),code:'ABCD-EFGH-JKLM'};
dirty.devices[0].name='vp3kit_'+'d'.repeat(64);dirty.devices[0].components[0].measurements={uptime_seconds:30,free_heap_bytes:1234,battery_percent:-1,password:999};
const exported=supportReport(dirty,scope,[{event_type:'device.state.report',summary:'Bearer abc123 '+ 'e'.repeat(64),received_at:false,raw_payload:{credential:'secret'}}]);
const text=JSON.stringify(exported);check(!/vp3kit_|vp3sess_|ABCD-EFGH|private-chat-must|abc123|eeeeeeee|raw_payload|password/.test(text),'Support report whitelists fields and redacts token-shaped strings');
check(exported.physical_acceptance==='pending'&&exported.connection.components[0].measurements.uptime_seconds===30,'Support report preserves bounded metrics and physical-pending scope');
check(exported.recent_events[0].received_at===null,'Boolean event timestamp cannot become a numeric observation');
view=derive(r=>{r.components[0].measurements={uptime_seconds:-1,free_heap_bytes:Infinity};});check(Object.keys(view.parts[0].measurements).length===0,'Invalid and nonfinite metrics cannot enter the report');
assert.throws(()=>supportReport({...snapshot,available:false},scope,[]));checks++;
check(supportReport(snapshot,scope,new Array(40).fill({event_type:'device.heartbeat'})).recent_events.length===25,'Diagnostic history is bounded');
for(const endpoint of ['http://vp3.me/api/device-link-v1.php','https://a:b@vp3.me/api/device-link-v1.php','https://vp3.me/api/device-link-v1.php?secret=x','https://vp3.me/api/device-link-v1.php#secret','https://vp3.me/another.php'])check(readerCommand(endpoint,'audio-starter-v1','COM7')===null,'Unsafe reader endpoint rejected');
for(const port of ['', 'socket://host:23','COM0','COM7;start-danger','/dev/../secret'])check(readerCommand('https://vp3.me/api/device-link-v1.php','audio-starter-v1',port)===null,'No implicit or nonlocal serial port in command');
check(readerCommand('https://vp3.me/api/device-link-v1.php','audio-starter-v1','COM7')?.endsWith("--port 'COM7'"),'Reader command quotes the explicit local port');
console.log('HARDWARE_DEVICE_GUIDE_V1=PASS checks='+checks);
