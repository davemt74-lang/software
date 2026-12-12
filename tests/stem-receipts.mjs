import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const read=name=>fs.readFileSync('admin/'+name+'.js','utf8');
const core=read('stem-editor'),agent=read('stem-agent-v131');
const source=core.slice(core.indexOf('function v90DiffStates'),core.indexOf('async function v90FlushManualLedger'))+
 agent.slice(agent.indexOf('function overallStatus'),agent.indexOf('async function sendMessage('));
const context={v90LedgerEndpoint:'fixture',trackId:1,cfg:{},v90LedgerSessionKey:'fixture',setSaveStatus(){},VALID_STATUS:new Set(['success','no_change','failed'])};
vm.runInNewContext(source,context);
const result=[{status:'success',verified:true,result:'Muted'}];
for(const value of [419,500,'bad',null,{ok:true,recorded:false},{ok:true,recorded:true,event_id:0},{ok:true,recorded:true,event_id:17}]){
 context.fetch=async()=>{
   if(value===null)throw new Error('offline');
   return {ok:typeof value!=='number',json:async()=>value==='bad'?JSON.parse('bad'):value};
 };
 const ledger=await context.v90PostLedger({mute:false},{mute:true});
 const reply=context.finalReply('',result,ledger);
 assert.equal(ledger.recorded,value?.event_id===17);
 assert.equal(reply.includes('logged 1 exact change'),ledger.recorded);
 assert.equal(reply.includes("couldn't confirm"),!ledger.recorded);
}
assert.equal(context.overallStatus([{status:'success',verified:false}]),'failed');
assert.equal(context.overallStatus([{status:'unknown'}]),'failed');
assert.equal(context.overallStatus([{status:'no_change'}]),'no_change');
console.log('STEM_RECEIPTS=PASS');
