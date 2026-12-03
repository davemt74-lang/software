import assert from 'node:assert/strict';
import {taskControlsServer} from './fixtures/task-controls-http-v1.mjs';
const server=await taskControlsServer({phone:true});let checks=0;
const ck=(ok,why)=>{assert.ok(ok,why);checks++;console.log('PASS '+why);};
const common={csrf_token:'fixture',owner_key:'1',agent_id:7,conversation_id:10};
async function owner(data,expected=200,headers={}){const r=await fetch(server.base+'/api/agent-task-controls-v1.php',{method:'POST',headers:{'Content-Type':'application/json',...headers},body:JSON.stringify({...common,...data})});const j=await r.json();assert.equal(r.status,expected,JSON.stringify(j));return j;}
async function phone(letter,action,data={},expected=200,headers={}){const r=await fetch(server.base+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Origin:server.base,Cookie:'vp3_phone_device_v1='+letter.repeat(43),...headers},body:JSON.stringify({action,device_id:letter.repeat(32),generation:1,...data})});const j=await r.json();assert.equal(r.status,expected,JSON.stringify(j));return j;}
try{
 const list=(await owner({action:'save',kind:'list',title:'Shared prep',priority_rating:9,request_id:'api-list-v3'})).record;
 const task=(await owner({action:'save',kind:'task',title:'Wash hands',notes:'Private owner note',list_id:list.id,request_id:'api-task-v3'})).record;
 const preview=await owner({action:'template_preview',source_list_id:list.id,timezone:'America/Phoenix'});ck(preview.snapshot.items.length===1,'preview reads canonical list items over HTTP');
 const input={action:'template_save',source_list_id:list.id,source_revision:preview.source_revision,timezone:'America/Phoenix',name:'Prep template',request_id:'api-template-save'};
 const t=(await owner(input)).template;ck((await owner(input)).template.id===t.id,'template save retries keep one identity');
 await owner({...input,name:'Changed'},409);ck(true,'changed save payload cannot reuse a request key');
 for(const [extra,status,headers] of [[{csrf_token:'bad'},419,{}],[{owner_key:'2'},409,{}],[{},401,{'X-Fixture-Anonymous':'1'}],[{},403,{'X-Fixture-Participant':'1'}],[{},403,{'X-Fixture-Denied':'1'}]]){await owner({action:'template_catalog',...extra},status,headers);ck(true,'template catalog retains owner/CSRF/participant/permission boundary '+status);}
 await owner({action:'template_catalog',unsafe:'data'},422);ck(true,'unknown control fields are rejected');
 await owner({action:'template_instantiate',template_id:t.id,expected_revision:t.revision,name:'Fresh prep',request_id:'api-instance-save'});ck(true,'template instance saves through the real owner endpoint');
 await owner({action:'routine_save',template_id:t.id,expected_revision:t.revision,start_local:'2020-01-01T08:00',timezone:'UTC',cadence:'daily',request_id:'api-past-routine'},422);ck(true,'past routine start time is rejected');
 const routine=(await owner({action:'routine_save',template_id:t.id,expected_revision:t.revision,start_local:new Date(Date.now()+86400000).toISOString().slice(0,19),timezone:'UTC',cadence:'monthly',request_id:'api-monthly-routine'})).routine;
 ck(routine.cadence==='monthly'&&(await owner({action:'routine_history',routine_id:routine.id})).cycles.length===0,'scheduled routine starts with truthful empty history');
 ck((await phone('a','task_lists')).lists.length===0,'pairing alone exposes no owner lists');
 const before=await owner({action:'share_read',id:list.id});ck(before.devices.length===2&&!JSON.stringify(before).includes('token_hash'),'sharing picker includes owned phones without credentials');
 const changes=before.devices.map(d=>({device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled:true,can_check:d.id==='b'.repeat(32),can_add:d.id==='b'.repeat(32)}));
 const sharing={action:'share_save',id:list.id,revision:before.record.revision,shares:changes,request_id:'api-share-phones'};await owner(sharing);await owner(sharing);ck(true,'reviewed sharing batch saves and replays');
 const ar=(await phone('a','task_lists')).lists[0],br=(await phone('b','task_lists')).lists[0];const a=(await phone('a','task_list_read',{share_ref:ar.ref})).list,b=(await phone('b','task_list_read',{share_ref:br.ref})).list;
 ck(a.items[0].id===task.id&&!JSON.stringify(a).includes('Private owner note'),'holder endpoint returns only the shared projection');
 const op={share_ref:br.ref,share_revision:b.share_revision,task_id:b.items[0].id,task_revision:b.items[0].revision,done:true,request_id:'api-phone-check'};
 await phone('a','task_list_check',{...op,share_ref:ar.ref,share_revision:a.share_revision},403);ck(true,'view-only phone cannot check off an item');
 await phone('b','task_list_check',op);ck((await owner({action:'read',kind:'task',id:task.id})).record.status==='completed','phone completion persists to owner storage');
 ck((await phone('b','task_list_check',op)).replayed,'holder write replay does not duplicate a completion');
 await phone('b','task_list_check',{...op,done:false},409);ck(true,'changed holder replay is rejected');
 await phone('c','task_list_read',{share_ref:br.ref},404);ck(true,'foreign account holder cannot guess a share');
 await phone('b','task_lists',{},403,{Origin:'https://other.example'});ck(true,'same-site sibling origin is denied');
 await phone('b','task_lists',{},403,{'X-VP3-Phone':'0'});ck(true,'custom phone header remains required');
 await phone('b','task_lists',{},401,{Cookie:''});ck(true,'missing holder credential is denied');
 await phone('b','task_lists',{generation:2},409);ck(true,'stale device generation is denied');
 await phone('b','task_list_read',{share_ref:br.ref,private_owner_id:2},422);ck(true,'holder request cannot add owner authority fields');
 await phone('b','task_list_read',{share_ref:'bad'},422);ck(true,'malformed share reference returns a validation error');
 const fresh=(await phone('b','task_list_read',{share_ref:br.ref})).list;
 const add={share_ref:br.ref,share_revision:fresh.share_revision,list_revision:fresh.revision,title:'Bring towel',request_id:'api-phone-add'};await phone('b','task_list_add',add);
 ck((await phone('b','task_list_add',add)).replayed,'phone item add is durable after a lost acknowledgement');
 const update=await owner({action:'share_read',id:list.id}),d=update.devices.find(d=>d.id==='b'.repeat(32));await owner({action:'share_save',id:list.id,revision:update.record.revision,shares:[{device_id:d.id,fingerprint:d.fingerprint,expected_revision:d.revision,enabled:false,can_check:false,can_add:false}],request_id:'api-revoke-phone'});
 await phone('b','task_list_read',{share_ref:br.ref},404);ck((await phone('a','task_lists')).lists.length===1,'revocation affects only its selected phone');
 ck((await owner({action:'share_read',id:list.id})).activity.length===2,'owner sees only two real persisted phone changes');
 console.log(`TASK_ROUTINES_API=PASS (${checks} cases)`);
}finally{await server.stop();}
