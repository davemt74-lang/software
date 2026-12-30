'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const script=fs.readFileSync(path.join(__dirname,'..','chat-cognitive-presentation-v510.js'),'utf8');
const time=value=>value;
function formatter(name){
  const form=script.match(new RegExp('^  function '+name+'\\(.*?^  \\}','ms'));
  assert.ok(form,name);
  return vm.runInNewContext('('+form[0]+')',{initiativeDebugTime:time,debugSpecialists:[['mission','Missions']]});
}
const provider=formatter('providerProofRows');
const decision=formatter('findingDecisionRows');
const routes=formatter('reviewDecisionLines');
const receipt={selected_route:'vp3_cloud',status:'verified',window_seconds:2700,receipt_count:1,
  failures:{credential:0,access:0,billing:0,model:0,quota:0,rate_limit:0,configuration:0,other:0},
  last_success_epoch:1798642651,saved:true,operation_ref:'a'.repeat(24),delivery:'posted',provider:'openai',
  debug:'SECRET',key:'SECRET',prompt:'SECRET'};
const render=changes=>JSON.stringify(provider({...receipt,...changes},time));
assert.match(render({}),/Recent background response verified/);
assert.match(render({}),/Private Chat post verified/);
assert.doesNotMatch(render({}),/SECRET/);
for(const change of [{saved:false},{provider:'SECRET'},{operation_ref:'SECRET'},{last_success_epoch:0},{selected_route:'homeserver'}]){
  assert.doesNotMatch(render(change),/SECRET|response verified|post verified/);
}
assert.match(render({status:'unverified',saved:false}),/No matching background receipt/);
assert.match(render({status:'failure',failures:{...receipt.failures,billing:1}}),/billing 1/);
assert.doesNotMatch(render({delivery:'SECRET'}),/SECRET/);
assert.match(render({status:'stale',saved:false}),/No recent background receipt/);
const holding=decision({reviewed:1,posted:0,private:0,held:1,rows:[{role:'mission',status:'held',reason:'composing',
  run_id:40,at:1798642651,next_eligible_at:1798642711,next_check_at:1798642711,pause:'composing',review_age_seconds:11,body:'SECRET'}]},time);
assert.match(JSON.stringify(holding),/Last checked 11s ago/);
assert.match(JSON.stringify(holding),/Worker recheck/);
assert.doesNotMatch(JSON.stringify(holding),/SECRET|Eligible after/);
const site=routes({authority:{'connected-sites':{review:'eligible',routes:{stoneward_activity:'watch',pos_attention:'ask'}}},
  trigger_routes:{'connected-sites':{stoneward_activity:{action:'watch'},pos_attention:{action:'ask'},private:{action:'SECRET'}}}},'connected-sites');
assert.match(site.join(),/stoneward activity · Watch privately/);
assert.match(site.join(),/pos attention · Ask if eligible/);
assert.doesNotMatch(site.join(),/SECRET/);
const media=routes({authority:{media:{review:'eligible',routes:{stoneward_repeat:'ask'}}},
  trigger_routes:{media:{stoneward_repeat:{action:'ask',pause:'offer_cooldown',next_eligible_at:1798643000}}}},'media');
assert.match(media.join(),/stoneward repeat · Ask if eligible · Offer cooldown until/);
assert.ok(script.includes('rows.push(...providerProofRows(engagement.provider_proof,time))'));
console.log('ENGAGEMENT_REPORT_V30=PASS');
