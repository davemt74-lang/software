import assert from 'node:assert/strict';
import {workbenches as tools} from '../agent-discovery-tools-v1.js';

// Independent expected values. Include a boundary, rounding or invalid-input case per tool.
const cases={
  production:[['A 1\nB 2',5],'0:02 – 0:05  B',['A 1\nB 2',1]],
  tasks:[['First 15\nSecond 5',5],'This block · Second',['Invalid',1]],
  planning:[['09:00','15:00','08:30-09:30\n09:15-10:00\n12:00-12:30',45],'10:00 – 12:00 · 120 min',['08:00','09:00','25:00-26:00',15]],
  research:[['Who?','https://example.org/a\nhttps://example.org/a#b'],'1 duplicate',['Who?','bad scheme\nhttps://example.org']],
  brainstorm:[['One, 2, 4\nTwo, 5, 2'],'First to test · Two',['Three, 6, 1']],
  profile:[['A','abcdefghijklmnopqrstu',20],'abcdefghijklmnopqrs…'],
  media:[['Alpha\nBeta\nalpha','Reverse'],'1. Beta',['   ','Reverse']],
  gmail:[['Subject','2026-12-18',1],'Due 2026-12-21'],
  github:[['Cloud success\nLint failure\nA pending'],'1 pending',['Something unknown']],
  coding:[['{"a":null,"b":[1,2]}'],'b · array (2)',['{"x":bad}']],
  'app-suggestions':[['Labeling',3,10,1.25],'after 3 weeks'],
  transcripts:[['Approved topic\nDave will deliver\nWhen?'],'Question · When?',['']],
  video:[['Clip 10\nEnd 5',2],'0:08 – 0:13  End',['Clip 2\nEnd 2',2]],
  'image-generator':[['Desert','Story 9:16',10],'864 × 1536 px'],
  annotation:[['Tea\nNote\nTEA','tea'],'L3 · TEA'],
  canvas:[[420,12,12],'320 px · 1 × 296 px · shrink to fit'],
  mission:[['Mix',8,4,2,2],'50% complete · on pace',['Mix',8,12,2,2]],
  'connected-sites':[['https://example.org/?a=1','http://example.org/'],'Removed parameters · a',['https://example.org','file:///tmp']],
  advertising:[[10,12,3,2],'$2.00 over budget'],
  marketing:[['https://example.org/?key=7#p','list','email','big win'],'?key=7&utm_source=list&utm_medium=email&utm_campaign=big+win#p',['javascript:bad','a','b','c']],
  hardware:[['A voice assistant','Match my description','Self install',40],'Audio starter kit',['A box','Match my description','Self install',0]],
  commerce:[[10,7,3,.30],'$2.40 per sale · 24% margin',[0,1,2,3]],
  eyes:[[800,600,25,10],'400 × 480 px visible',[1,1,49,49]],
  location:[['Hotel','00:15',30,5],'23:40 (-1d)'],
  development:[['Save\nLoad\nSave','Desktop\nMobile'],'4 acceptance cases',['A','']]
};
const plan=(goal,mode='Match my description')=>tools.hardware.run([goal,mode,'Self install',60]).proposal;
assert.equal(plan('See and hear my kitchen').camera,true);
assert.equal(plan('Audio only without a camera').kit,'audio-starter-v1');
assert.equal(plan('Camera plus a display').lcd,true);
assert.equal(plan('Screen and camera','Voice and audio').camera,false);
assert.equal(plan('Voice '.repeat(30)).name.length,80);
const matGoal='Design a VP3 smart welcome mat that I can manufacture for under $75 and sell for $149.';
const mat=tools.hardware.run([matGoal,'Match my description','Self install',0,0]).proposal;
assert.deepEqual([mat.budget_cents,mat.retail_cents,mat.camera,mat.lcd],[7500,14900,false,false]);
assert.deepEqual(mat.components.map(p=>p.sdk_change_required),[true,false]);
assert.equal(plan(matGoal).budget_cents,6000);
assert.equal(plan('Temperature monitor with no camera').camera,false);
assert.equal(plan('Outdoor voice and motion alerts').components.length,2);
assert.equal(plan('Presence detector without a camera').components[0].category,'sensor');
assert.throws(()=>tools.hardware.run(['Audio','Match my description','Self install',20,-10]));
assert.equal(Object.keys(tools).length,25);
for(const [id,{fields,run}] of Object.entries(tools)){
  const [inputs,expected,invalid]=cases[id];
  const sample=run(fields.map(f=>f.example));
  assert.ok(sample.headline&&sample.lines.length&&sample.request,id);
  assert.ok(JSON.stringify(run(inputs)).includes(expected),id+' expected '+expected);
  if(invalid)assert.throws(()=>run(invalid),RangeError,id);
  console.log('PASS calculation',id);
}
