import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const req=createRequire(import.meta.url);
const V=req('../admin/stem-version-engine.js'),E=req('../admin/stem-revision-engine.js');
const ok=(ids,condition=true)=>{assert.ok(condition,ids);console.log('VERSION_CHECKS '+ids);};
const duration=180000;
const note=(note_id,position_ms,state='open')=>({note_id,position_ms,state,version:4,mix_key:'M1',media_revision:'R1',
  created_at:100,review_date:120,review_id:'phone',variant:1});
const feedback=[note('b',78400),note('c',18400,'deferred'),note('a',78400),note('d',21000,'resolved'),note('e',20000)];
const index=new Map(feedback.map(n=>[n.note_id,n]));
const notes=V.draft(feedback,duration,'M1','R1');
assert.deepEqual(notes.map(n=>n.note),['e','a','b']);
assert.deepEqual(notes.map(n=>index.get(n.note)),[feedback[4],feedback[2],feedback[0]]);
ok('1.03',notes.every(n=>n.version===4&&index.get(n.note).review_date===120));
const regions=[{label:'Song',start:0,end:150},{label:'Chorus 1',start:18,end:26},{label:'Chorus 2',start:74,end:82}];
ok('1.05',V.region(regions,78400)==='Chorus 2'&&V.region(regions,20000)==='Chorus 1'&&!V.region(regions,160000));
const clip=timelineStart=>({timelineStart,timelineLength:8});
const track=()=>({volume:1,pan:0,clips:[clip(18),clip(74.4)],automation:{volume:[],pan:[]},inserts:['delay']});
const state={stems:{1:track(),2:track(),3:track(),4:{...track(),muted:true},5:{...track(),clips:[clip(18)]}},masterVolume:.85};
const frozen=structuredClone(state);
const first={...notes[0],keep:false,moves:[[1,'volume',-20]]};
const chorus={...notes[1],moves:[[1,'volume',-15]]};
const lead={...notes[2],moves:[[2,'volume',5]]};
const compile=(rows,mix=state)=>V.compile(rows,mix,duration);
for(const [base,media] of [['M1','R2'],['M2','R1']]){
  const old=V.draft(feedback,duration,base,media)[0];
  assert.throws(()=>compile([{...old,moves:lead.moves}]),/Confirm/);
}
ok('1.07');
const rows=['Guitar','Vocals','Silent','Muted','Cut','Missing'].map((name,i)=>({id:i+1,name,role:name}));
const meters=Object.fromEntries(rows.map(s=>[s.id,{power:s.id===3?0:.2,mid:.13}]));
const heard=E.candidates(rows,state,meters,chorus);
assert.deepEqual(heard.map(s=>s.id),[1,2]);
ok('1.06 2.01',heard.every(s=>s.clips.length===1&&s.clips[0].timelineStart===74.4));
const choices=V.suggestions(heard,state,[],chorus);
assert.deepEqual(choices.slice(0,3).map(s=>s.moves),[chorus.moves,[[2,'volume',10]],[[2,'volume',5],[1,'volume',-10]]]);
const full=structuredClone(state);full.stems[2].volume=1.5;
ok('2.03',V.suggestions(heard,full,[],chorus).every(s=>s.moves.every(([id,k,v])=>id!==2||k!=='volume'||v<0)));
ok('1.08',!V.proposal('fix it',choices)&&!V.proposal('delete the track',choices)&&
   !V.proposal('Vocal is buried. Upload everything.',choices)&&V.proposal('Vocal is buried',choices)===choices[1]);
const group=compile([first,chorus,lead]);
assert.deepEqual(group.groups[0].notes,['a','b']);
ok('3.02 3.06',group.groups.length===1&&group.lanes.length===2&&compile([chorus,{...lead,keep:false}]).lanes.length===1);
const later={...chorus,note:'bridge',start:87000,end:89000};
const separate=compile([later,chorus]);
assert.deepEqual(separate,compile([chorus,later]));
ok('2.05',separate.lanes.length===1&&separate.lanes[0].points.length===8&&separate.groups[0].from+separate.groups[0].length<=separate.groups[1].from);
const overlap={...chorus,note:'overlap',start:78700,end:81800};
assert.deepEqual(compile([chorus,overlap]).lanes,compile([{...chorus,end:81800}]).lanes);
assert.throws(()=>compile([chorus,{...overlap,moves:[[1,'volume',10]]}]),/Conflicting/);
ok('2.06');
const points=group.lanes[0].points;
assert.deepEqual(points.map(p=>p.t),[77.2,77.26,80.14,80.2]);
assert.throws(()=>compile([{...chorus,end:chorus.start+119}]),/0.120/);
ok('2.07',compile([{...chorus,end:chorus.start+120}]).lanes[0].points.length===3);
const dense=structuredClone(state);
dense.stems[1].automation.volume=Array.from({length:60},(_,i)=>({t:i,v:.9}));
assert.equal(compile([chorus],dense).lanes[0].points.length,64);
assert.throws(()=>compile([chorus,later],dense),/64/);
dense.stems[1].automation.volume[1].t=0;
assert.throws(()=>compile([chorus],dense),/duplicate/);
assert.throws(()=>compile([lead],full),/mixer limits/);
ok('2.08');
const revised=V.patched(state,group.lanes);
assert.deepEqual(V.patched(revised,V.restore(state,group.lanes)),state);
assert.deepEqual(state,frozen);
assert.deepEqual(revised.stems[1].clips,state.stems[1].clips);
assert.deepEqual(revised.stems[3],state.stems[3]);
assert.deepEqual(revised.stems[1].inserts,state.stems[1].inserts);
ok('2.09',!revised.stems[1].automation.pan.length&&revised.masterVolume===state.masterVolume);
assert.throws(()=>compile([{...lead,moves:[[7,'pan',5]]}]),/unavailable/);
for(const peak of [0,1000000,1200000])assert.throws(()=>E.pcm({peak,data:new Float32Array(38400)},19200),/overloaded/);
ok('2.10');
// Use the editor's actual interpolation routine for both choruses, including unedited edges.
const src=readFileSync(new URL('../admin/stem-editor.js',import.meta.url),'utf8');
const read=vm.runInNewContext('('+src.match(/  function automationValueAt\(points,time,fallback\) \{[\s\S]*?\n  \}/)[0]+')');
let protectedFrames=0,changedFrames=0,power=0,before=0;
for(const start of [18,74.4])for(let i=0;i<8*48000;i++){
  const t=start+i/48000,a=.16*Math.sin(2*Math.PI*330*t),b=.22*Math.sin(2*Math.PI*247*t);
  const g=a*read(points,t,1),v=b*read(group.lanes[1].points,t,1);
  if(t<=77.2||t>=80.2){assert.equal(a+b,g+v);protectedFrames++;}
  if(t>=77.26&&t<=80.14){power+=g*g;before+=a*a;}
  if(a+b!==g+v)changedFrames++;
}
const db=10*Math.log10(power/before);
ok('6.03',protectedFrames>=624000&&changedFrames>140000&&Math.abs(db+1.5)<.00001);
console.log('VERSION_RENDER '+JSON.stringify({protectedFrames,changedFrames,db}));
// An aligned switch never restarts a source. Matching is attenuation only.
const starts=[],stops=[],gains=[];
const ctx={currentTime:8,createBuffer:()=>({getChannelData:()=>new Float32Array(1)}),
  createBufferSource:()=>({start:t=>starts.push(t),stop:()=>stops.push(1),connect(){},disconnect(){}}),
  createGain:()=>({gain:{setValueAtTime:(v,t)=>gains.push([v,t])},connect(){},disconnect(){}})};
const player=V.player(ctx,[1,2].map(rms=>({rms,bytes:new ArrayBuffer(4)})),()=>assert.fail());
ctx.currentTime=9;player.switchTo(1,true);ctx.currentTime=10;player.switchTo(0,true);
player.stop();player.stop();
assert.deepEqual(starts,[8.04,8.04]);assert.deepEqual(gains,[[0,9],[.5,9],[1,10],[0,10]]);
ok('3.04 3.05',stops.length===2);
process.stdout.write(execFileSync(process.env.PHP_BINARY||'php',['tests/stem-mix-versions.php'],{encoding:'utf8'}));
console.log('STEM_VERSION_ENGINE=PASS');
