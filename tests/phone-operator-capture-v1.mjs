import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source=fs.readFileSync(new URL('../phone-operator-capture-v1.js',import.meta.url),'utf8');
for(const rate of [16000,44100,48000,96000]){
  let Processor;const messages=[];
  class Base{constructor(){this.port={onmessage:null,postMessage:(data)=>messages.push(data)};}}
  vm.runInNewContext(source,{sampleRate:rate,AudioWorkletProcessor:Base,registerProcessor:(name,klass)=>{assert.equal(name,'vp3-operator-remote-capture-v1');Processor=klass;}});
  const capture=new Processor();
  const run=(count,value)=>{for(let offset=0;offset<count;offset+=128){
    const input=new Float32Array(Math.min(128,count-offset)).fill(value),output=new Float32Array(input.length).fill(1);
    assert.equal(capture.process([[input]],[[output]]),true);
    assert.ok(output.every(v=>v===0),'Capture must never inject or duplicate phone audio');
  }};
  run(rate,0.5);assert.equal(messages.length,0,'No audio before explicit start');
  capture.port.onmessage({data:'start'});run(rate*4,0.5);
  assert.equal(messages.length,1,'Exactly one four-second frame at '+rate);
  const frame=new DataView(messages[0]);assert.equal(frame.byteLength,128000);
  assert.ok(Math.abs(frame.getInt16(0,true)-16384)<=1);assert.ok(Math.abs(frame.getInt16(127998,true)-16384)<=1);
  run(rate,0.25);capture.port.onmessage({data:'stop'});run(rate*4,-0.5);
  assert.equal(messages.length,1,'Stop discards partial PCM and emits nothing');
  capture.port.onmessage({data:'start'});run(rate*4,-0.5);
  assert.equal(messages.length,2);assert.ok(Math.abs(new DataView(messages[1]).getInt16(0,true)+16384)<=1);
  messages.length=0;
  const dual=new Processor({processorOptions:{mode:'both'}});
  const runPair=(count,includeLocal=true)=>{for(let offset=0;offset<count;offset+=128){
    const length=Math.min(128,count-offset),a=new Float32Array(length).fill(.25),b=new Float32Array(length).fill(-.75),out=new Float32Array(length).fill(1);
    dual.process(includeLocal?[[a],[b]]:[[a],[]],[[out]]);
    assert.ok(out.every(v=>v===0));
  }};
  runPair(rate*4);assert.equal(messages.length,0,'dual mode remains consent gated');
  dual.port.onmessage({data:'start'});runPair(rate*2);runPair(128,false);runPair(rate*2);
  assert.equal(messages.length,0,'missing local side discards incomplete aligned frame');
  runPair(rate*2);assert.equal(messages.length,1);
  const remote=new DataView(messages[0].remote),local=new DataView(messages[0].local);
  assert.equal(remote.byteLength,128000);assert.equal(local.byteLength,128000);
  assert.ok(Math.abs(remote.getInt16(0,true)-8192)<=1);assert.ok(Math.abs(local.getInt16(0,true)+24576)<=1);
  dual.port.onmessage({data:'stop'});runPair(rate*4);assert.equal(messages.length,1);
  messages.length=0;
  const observer=new Processor({processorOptions:{mode:'both'}});
  const monitor=(seconds,r,l)=>{for(let remaining=Math.round(rate*seconds);remaining>0;){
    const size=Math.min(128,remaining),out=new Float32Array(size).fill(1);remaining-=size;
    observer.process([[new Float32Array(size).fill(r)],[new Float32Array(size).fill(l)]],[[out]]);
    assert.ok(out.every(value=>value===0),'Interruption monitoring is silent');
  }};
  observer.port.onmessage({data:'observe'});observer.port.onmessage({data:'watch'});
  monitor(4,0,0);assert.equal(messages.length,0,'Silence is not an interruption');
  for(let i=0;i<4;i++){monitor(.05,.2,0);monitor(.1,0,0);}
  assert.equal(messages.length,0,'Short isolated transients do not interrupt');
  monitor(.2,.1,0);assert.ok(messages.length>0&&messages.every(m=>m.activity===true),'Caller activity emits only local interruption metadata');
  messages.length=0;monitor(.2,0,-.1);assert.ok(messages.length>0&&messages.every(m=>m.activity===true),'Owner activity independently interrupts');
  for(const [r,l] of [[.2,0],[0,-.2]]){
    messages.length=0;observer.port.onmessage({data:'watch'});monitor(.15,r,l);
    assert.ok(messages.some(m=>m.activity===true));observer.port.onmessage({data:'interrupt'});
    monitor(3.86,0,0);const chunks=messages.filter(m=>m.remote);
    assert.equal(chunks.length,1,'Only the interrupted caption frame is resumed');
    assert.ok(Math.abs(new DataView(r?chunks[0].remote:chunks[0].local).getInt16(0,true))>6000,'first syllable is retained');
  }
  messages.length=0;observer.port.onmessage({data:'observe_off'});observer.port.onmessage({data:'start'});monitor(4,.2,-.2);
  assert.equal(messages.length,1);assert.equal(messages[0].remote.byteLength,128000);assert.equal(messages[0].local.byteLength,128000);
  observer.port.onmessage({data:'stop'});messages.length=0;monitor(4,.2,.2);assert.equal(messages.length,0,'Stop also disables interruption observation');
}
console.log('PHONE_OPERATOR_CAPTURE_V1=PASS (4 hardware sample rates; remote and dual consent, independent aligned PCM, silent output, stop/reset)');
