import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const src=fs.readFileSync('browser-companion/on-page-orb-worker-v1.js','utf8');
const event={addListener(){}};
let received,opened,owner='7',doc='chat-doc',valid=true,redirect=false;
const pending={request_id:'review',capture:{selected_text:'Round green glasses',title:'Glasses'},region:{data_url:'data:image/jpeg;base64,AA=='}};
const chrome={runtime:{onInstalled:event,onStartup:event},tabs:{onUpdated:event,onRemoved:event,onCreated:event,onActivated:event,
  create:async opts=>{opened=opts.url;return {id:8};},get:async()=>({url:redirect?'https://other.test/':opened,status:'complete'})},
  permissions:{onRemoved:event,onAdded:event},storage:{onChanged:event},alarms:{onAlarm:event},scripting:{executeScript:async spec=>{
    if(spec.args){assert.deepEqual([...spec.target.documentIds],[doc]);received=spec.args[0];return [{result:true}];}
    return [{documentId:doc,result:{owner,agent:2,chat:3,ready:true}}];
  }}};
const context=vm.createContext({chrome,URL,setTimeout:fn=>fn(),connectionContext:async()=>({base_url:'https://vp3.test/store'}),
  connectionStillCurrent:async()=>valid,currentAccount:async()=>({user:{id:7}}),pending});
vm.runInContext(src,context);
vm.runInContext('vp3OrbConsumeV1=async()=>pending;vp3OrbPendingClearV1=async()=>true;',context);
const request={request_id:'review',agent_id:2,conversation_id:3};
await context.vp3OrbTryOnV1(request);
assert.equal(opened,'https://vp3.test/store/chat.php?agent=2&conversation_id=3');
assert.equal(received.details,'Round green glasses');assert.equal(received.image,pending.region.data_url);
received=null;owner='8';await assert.rejects(context.vp3OrbTryOnV1(request));assert.equal(received,null);
owner='7';redirect=true;await assert.rejects(context.vp3OrbTryOnV1(request));assert.equal(received,null);
redirect=false;valid=false;await assert.rejects(context.vp3OrbTryOnV1(request));assert.equal(received,null);
valid=true;await assert.rejects(context.vp3OrbTryOnV1({...request,request_id:'stale'}));assert.equal(received,null);
console.log('Passed Chrome extension handoff, scoped destination, reviewed selection and account-change checks.');
