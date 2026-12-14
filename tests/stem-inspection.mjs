import {verifyOrigin} from './stem-origin.mjs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const require=createRequire(import.meta.url);
const analyze=require('../admin/stem-analysis-worker.js');
const {placements}=require('../admin/stem-inspection-audio.js');
const tone=(seconds,gain=.32)=>Float32Array.from({length:48000*seconds},(_,i)=>gain*Math.sin(i*Math.PI/24));
function inspect(planes,block=48000){
  const n=planes[0].length,scan=analyze.createInspector(n,planes.length);
  for(let i=0;i<n;i+=block)scan.push(planes.map(p=>p.slice(i,i+block)));
  return scan.finish();
}
const x=tone(6),y=tone(6);
x.fill(1,239997,240004);y.fill(-1,239997,240004);
const result=inspect([x,y],240000);
assert.deepEqual({...result,bands:null},{...inspect([x,y],4800),bands:null},'block boundaries do not alter markers');
assert.ok(result.bands[2]>98);
assert.equal(result.duration,6000);
assert.equal(result.fullScale,14);
assert.equal(result.events.filter(e=>e.code==='clip').length,1);
assert.equal(result.events[0].from,5000);
assert.equal(result.events[0].value,14);
assert.equal(result.wave.length,96);
const a=tone(2),b=tone(2,-.32);
const mono=inspect([a]),original=analyze([a]);
assert.equal(mono.lufs,original.lufs);assert.equal(mono.peak,original.peak);
assert.deepEqual(mono.events.map(e=>e.code),['peak']);
assert.equal(mono.correlation,null);
assert.equal(inspect([a,b]).correlation,-1);
assert.equal(inspect([a,b]).events.find(e=>e.code==='phase').to,2000);
assert.equal(inspect([a,a]).events.some(e=>e.code==='phase'),false);
assert.equal(inspect([a,tone(2,.005)]).events.find(e=>e.code==='balance').value>30,true);
assert.ok(inspect([a.map(v=>v+.04)]).events.some(e=>e.code==='dc'));
const quiet=inspect([tone(5).fill(0,0,96000).fill(0,120000,144000)]);
assert.equal(quiet.quietMs,2000);
assert.deepEqual(quiet.events.find(e=>e.code==='gap'),{code:'gap',from:2500,to:3000,value:.5});
assert.ok(quiet.events.some(e=>e.code==='silence'));
assert.equal(inspect([new Float32Array(24000)]).events[0].code,'silent');
assert.throws(()=>inspect([new Float32Array([NaN])]),/Invalid/);
assert.throws(()=>analyze.createInspector(10,2).finish(),/Incomplete/);
assert.throws(()=>analyze.createInspector(10,2).push([a,b]),/Invalid/);
const clip={sourceStart:2,sourceEnd:4,timelineLength:3,timelineStart:5};
const stem={timelineRatio:1.5,clips:[clip,{...clip,timelineStart:12},{...clip,muted:true},{...clip,timelineStart:20}]};
assert.deepEqual(placements({from:2500,to:3000},stem,14),[{time:5.75,end:6.5},{time:12.75,end:13.5}]);
assert.deepEqual(placements({from:1000,to:2500},stem,5.5),[{time:5,end:5.5}]);
assert.deepEqual(placements({from:4000,to:5000},stem,12),[]);
assert.deepEqual(placements({from:4000,to:5000},null,4.8),[{time:4,end:4.8}]);
assert.deepEqual(placements({from:6000,to:7000},null,4.8),[]);
const fourMinutes=analyze.createInspector(48000*240,2),block=tone(5);
for(let i=0;i<48;i++){
  const left=block.slice();
  if(i===47)left[left.length-1]=1;
  fourMinutes.push([left,block]);
}
const long=fourMinutes.finish();
assert.equal(long.duration,240000);
assert.equal(long.peakAt,239999);
assert.equal(long.events[0].from,239999);
assert.equal(long.fullScale,1);
assert.ok(long.events.every(e=>e.to<=long.duration&&e.from<e.to),'last sample is in range');
console.log('STEM_INSPECTION=PASS full-duration PCM, loudness, ranges, stereo, silence, clipping, chunk boundaries and repeated clip placement');
verifyOrigin();

{
  const corrections=require('../admin/stem-corrections.js');
  const fake=(n,len)=>{
    const channels=Array.from({length:n},()=>new Float32Array(len));
    return {numberOfChannels:n,length:len,getChannelData:i=>channels[i]};
  };
  const b=fake(2,144000);
  b.getChannelData(0).fill(.75);b.getChannelData(1).fill(.25);
  const ctx={createBuffer:fake},e={code:'balance',value:15},span={from:1000,to:2000};
  const pass=a=>corrections.masterPass(ctx,b,e,span,a);
  const A=corrections.measure(pass(0)),B=corrections.measure(pass(30));
  assert.ok(B.rms<A.rms&&B.peak===A.peak&&B.right>A.right);
  const wav=new DataView(corrections.wav(b,e,span,30));
  assert.equal(wav.getUint16(20,true),3);
  assert.equal(wav.getUint32(24,true),48000);
  assert.equal(wav.byteLength,44+8*b.length);
  const passB=pass(30).getChannelData(0);
  for(let i=0;i<b.length;i++){
    const inside=i>=48000&&i<96000;
    assert.equal(wav.getFloat32(44+8*i,true),inside?passB[i-48000]:.75);
    assert.equal(wav.getFloat32(48+8*i,true),.25);
  }
  assert.equal(b.getChannelData(0)[72000],.75);
  const mix={volume:1,pan:0,automation:{volume:[{t:0,v:1},{t:3,v:.4}]}};
  const lane=corrections.changeLane(1,mix,{code:'clip'},span,30);
  assert.equal(lane.points.length,6);
  assert.deepEqual(lane.points[0],mix.automation.volume[0]);
  assert.deepEqual(lane.points.at(-1),mix.automation.volume[1]);
  assert.ok(lane.points[2].v<.6);
  assert.equal(corrections.changeLane(1,mix,e,span,20).points[1].v,.2);
  assert.equal(corrections.supported({key:'mix',channels:2},e),false);
  assert.equal(corrections.supported({key:'master'},{code:'origin'}),false);
  assert.throws(()=>corrections.changeLane(1,{...mix,automation:{volume:Array.from({length:64},(_,t)=>({t:t/10,v:1}))}},{code:'peak'},span,15));
  assert.deepEqual(corrections.range(50,55,1296),{from:0,to:1296});
  console.log('STEM_CORRECTION_AUDIO=PASS full float WAV, A/B samples, channel energy, fades and automation limits');
}
await import('./stem-adaptive.mjs');
await import('./stem-master-engine.mjs');
await import('./stem-revisions.mjs');
await import('./stem-versions.mjs');
