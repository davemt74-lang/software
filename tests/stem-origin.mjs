import {createRequire} from 'node:module';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
const require=createRequire(import.meta.url);
const detector=require('../admin/stem-origin-v1.js');
const coefficients=Buffer.from(require('../admin/stem-origin-weights-v1.js'),'base64');
assert.equal(coefficients.length,3586*4);
assert.equal(createHash('sha256').update(coefficients).digest('hex'),'cd5855c3485410b1d5f02dc9d220cff71d6b56011fdb5cf84719eff051252b1d');

export function probe(strength,seconds=15,vary=true){
  // Artificial periodic impulses over seeded noise exercise the detector without
  // redistributing music. Deliberately non-AI, they also illustrate ambiguity.
  let state=7349;
  return Float32Array.from({length:48000*seconds},(_,i)=>{
    state=(Math.imul(1664525,state)+1013904223)>>>0;
    const envelope=vary ? .7+.3*Math.cos(i*Math.PI/48000):1;
    return Math.round(32767*envelope*((state/4294967296-.5)*.12+(i%240===0?strength:0)))/32768;
  });
}
function run(channels,chunk=240000){
  const n=channels[0].length,d=detector.create(n);
  for(let i=0;i<n;i+=chunk)d.push(channels.map(c=>c.subarray(i,i+chunk)));
  return d.finish();
}
export function verifyOrigin(){
  const blank=new Float32Array(480000);
  assert.deepEqual(run([blank.subarray(0,470400)]),{model:'vp3-fp1',score:null,reason:'short',sections:[]});
  assert.equal(run([blank]).reason,'quiet');
  const tone=blank.map((_,i)=>.2*Math.sin(i*Math.PI/24));
  assert.equal(run([tone]).reason,'narrow');
  assert.equal(run([probe(.12,15,false)]).reason,'steady');
  const noisy=probe(0);
  assert.equal(run([noisy,noisy.map(x=>-x)]).reason,'quiet');
  assert.equal(run([noisy.slice().fill(0,96000)]).reason,'sparse');
  assert.equal(run([noisy]).score,0);
  const stimulus=probe(.05);
  // Independently computed with a SciPy FIR, centered NumPy FFT and a SciPy
  // minimum filter applied to the upstream weights. Sigmoid output 0.293753.
  assert.equal(run([stimulus]).score,294);
  assert.deepEqual(run([stimulus,stimulus],16783),run([stimulus]));
  const mixed=new Float32Array(2*noisy.length+7);
  mixed.set(probe(.12));mixed.set(noisy,noisy.length);
  const result=run([mixed]);
  assert.deepEqual(result.sections,[
    {from:0,to:15000,score:1000,reason:'ok'},
    {from:15000,to:30001,score:0,reason:'ok'}
  ]);
  assert.deepEqual(result,run([mixed],96000));
  assert.throws(()=>detector.create(480000).finish(),/Incomplete/);
  assert.throws(()=>detector.create(480000).push([Float32Array.of(NaN)]),/Invalid/);
  console.log('STEM_ORIGIN=PASS model pin, reference inference, mixed sections, block continuity and low-information inputs');
}
if(process.argv[1]?.endsWith('/stem-origin.mjs'))verifyOrigin();
