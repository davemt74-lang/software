'use strict';
// Run the exact diagnostic read policy with a virtual clock. Browser checks
// separately exercise the timer, late responses and manual refresh.
const fs=require('node:fs'), assert=require('node:assert/strict'), vm=require('node:vm');
const source=fs.readFileSync(__dirname+'/../chat-cognitive-presentation-v510.js','utf8');
const code=source.slice(source.indexOf('  function debugOptionalRead('),source.indexOf('  async function refreshInitiativeDebug('));
const {read,reuse}=vm.runInNewContext(code+';({read:debugOptionalRead,reuse:debugReuseOptional})');
const iso=ms=>new Date(1800000000000+ms).toISOString();
const overview=ms=>({agent_id:17,conversation_id:170,report_scope:'f'.repeat(24),observed_at:iso(ms),release:'123abc123abc',
  initiative:{enabled:true,policy_revision:'a'.repeat(32)},remaining:'extras',engagement:{specialist_activity:{}}});
const full={...overview(0),gmail:{stages:[]},marketing:{coverage:'ready'},learning:{reviews:[]},
  engagement:{specialist_activity:{gmail:{active:true}}}};
const current={snapshot:full,optionalStarted:100};
assert.equal(read(current,true,12100),full);
assert.equal(read(current,false,12100),null);
for(const key of ['readFailed','inspectOptional'])assert.equal(read({...current,[key]:true},true,12200),null);
for(const t of [99,30100,33100])assert.equal(read(current,true,t),null);
for(const key of ['gmail','learning','marketing','release','report_scope'])assert.equal(read({...current,snapshot:{...full,[key]:null}},true,12100),null);
const one=overview(12000);
assert.equal(reuse(full,one,100,12100),true);
assert.equal(one.optional_observed_at,iso(0));
assert.equal(one.observed_at,iso(12000));
assert.equal(one.engagement.specialist_activity.gmail,undefined);
assert.equal(one.gmail,full.gmail);
assert.equal(one.remaining,undefined);
const two=overview(24000);
assert.equal(reuse(one,two,100,24100),true);
assert.equal(two.optional_observed_at,iso(0));
for(const patch of [{release:'987654abcdef'},{agent_id:19},{conversation_id:171},{report_scope:'b'.repeat(24)},
    {report_scope:null},{initiative:{enabled:false}},{initiative:{enabled:true,policy_revision:'b'.repeat(32)}},
    {observed_at:iso(30000)},{observed_at:iso(-1)},{observed_at:'invalid'},{remaining:undefined}]){
  const next={...overview(25000),...patch};
  assert.equal(reuse(two,next,100,25100),false);
  assert.equal(next.gmail,undefined);
}
assert.equal(reuse(two,overview(25000),100,30100),false);
console.log('PASS DDD optional reads, separate clocks, scope changes, fresh activity, inspection, retry and manual refresh');
