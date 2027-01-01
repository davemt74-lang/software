// Real browser WebRTC, DTLS, media tracks and encrypted offer/answer. Only the
// two HTTP mailboxes and the receiver's presentation layer are simulated.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFileSync} from 'node:fs';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const transport=readFileSync(new URL('../phone-diagnostics-transport-r7.js',import.meta.url),'utf8');
const browser=await chromium.launch({
  executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined,
  args:['--allow-loopback-in-peer-connection','--use-fake-device-for-media-stream','--use-fake-ui-for-media-stream']
});
const scope={home:'hs-'+'5'.repeat(24),device:'3'.repeat(32),revision:'7'.repeat(64)};
const errors=[],wire=[];
const mail={};
const corrupt=box=>(box[0]==='A'?'B':'A')+box.slice(1);
let failure='';
async function open(holder){
  const origin='http://127.0.0.1:'+(holder?'42452':'42451');
  const context=await browser.newContext();
  await context.grantPermissions(['camera','microphone'],{origin});
  const page=await context.newPage();
  page.setDefaultTimeout(12000);
  page.on('pageerror',e=>errors.push(e.message));
  const path=holder?'/phone-location.php':'/api/v1/control/protection-r7/health';
  const endpoint=holder?'/api/phone-location-v1.php?diagnostics_r7=2':'/api/v1/control/phone-test-r7';
  await page.route('**/*',route=>{
    const request=route.request();
    if(request.url()===origin+path) return route.fulfill({contentType:'text/html',body:'<!doctype html><title>Private diagnostic test</title>'});
    if(request.url()!==origin+endpoint || request.method()!=='POST'){
      errors.push('Unexpected request');
      return route.abort();
    }
    const body=request.postDataJSON(),reply={ok:true,remaining:100};
    wire.push(body);
    if(!holder && body.action==='open'){
      Object.assign(mail,{sid:body.sid,offer:body.box,answer:null,closed:new Set()});
    }else if(holder && body.action==='review'){
      Object.assign(reply,scope,{sid:mail.sid,box:mail.offer});
      if(failure==='offer')reply.box=corrupt(reply.box);
      if(failure==='scope')reply.sid='d'.repeat(32);
      if(failure==='expired')reply.remaining=0;
    }else if(body.sid!==mail.sid){
      reply.ok=false;
    }else if(holder && body.action==='answer'){
      mail.answer=body.box;
    }else if(body.action==='poll'){
      if(!holder && mail.answer) reply.box=failure==='answer'?corrupt(mail.answer):mail.answer;
      reply.closed=mail.closed.size>0 || failure==='revoked';
    }else if(body.action==='close'){
      mail.closed.add(holder);
      reply.confirmed=mail.closed.size===2;
    }else{
      errors.push('Unexpected action');
      reply.ok=false;
    }
    return route.fulfill({json:reply});
  });
  await page.goto(origin+path);
  await page.addScriptTag({content:transport});
  return page;
}
async function invite(page){
  return page.evaluate(async scope=>{
    const s=window.test={events:[],removed:[],tracks:[],controller:new AbortController()};
    s.conn=await VP3PhonePeerR7.receive({...scope,camera:'environment',microphone:true,
      signal:s.controller.signal,onKey:key=>s.key=key,onStop:proof=>{s.ended=true;s.proof=proof;},
      onStart:answer=>s.accepted=answer.video&&answer.audio,onUpdate:()=>{},
      createEvidence:(pc,sid,guard,update)=>{
        s.pc=pc;
        return {
          attach:event=>{
            s.tracks.push(event.track);
            update({audio:{delivered:false},video:{delivered:false}});
            return true;
          },
          disable:kind=>s.removed.push(kind),close:()=>s.closed=true
        };
      }
    });
    return s.key;
  },scope);
}
async function review(page,key){
  return page.evaluate(async({key,scope})=>{
    const s=window.test={events:[],controller:new AbortController()};
    try {
      s.grant=await VP3PhoneDiagnosticsTransport.review({key,device_id:scope.device,revision:scope.revision,signal:s.controller.signal});
      return true;
    }catch{return false;}
  },{key,scope});
}
async function start(page){
  return page.evaluate(async()=>{
    const s=window.test;
    const stream=await navigator.mediaDevices.getUserMedia({video:true,audio:true});
    s.tracks=stream.getTracks();
    const [video]=stream.getVideoTracks(),[audio]=stream.getAudioTracks();
    const native=video.getSettings.bind(video);
    video.getSettings=()=>({...native(),facingMode:'environment'});
    const options={video,audio,signal:s.controller.signal,onStatus:x=>s.events.push(x),
      onStop:proof=>{s.tracks.forEach(t=>t.stop());s.ended=true;s.proof=proof;}};
    s.conn=await s.grant.start(options);
    try{await s.grant.start(options);return false;}catch{return true;}
  });
}
const stopped=page=>page.evaluate(()=>test.tracks.every(t=>t.readyState==='ended'));
try{
  const home=await open(false),phone=await open(true);
  const key=await invite(home);
  assert.equal(key.length,26);
  assert.equal(await review(phone,(key[0]==='A'?'B':'A')+key.slice(1)),false);
  for(const cause of ['scope','offer','expired']){
    failure=cause;
    assert.equal(await review(phone,key),false);
  }
  failure='';
  assert.ok(await review(phone,key));
  assert.ok(await start(phone),'grant must be single use');
  await home.waitForFunction(async()=>{
    const s=window.test;
    if(s.pc.connectionState!=='connected'||!s.accepted||s.tracks.length!==2) return false;
    const stats=[...(await s.pc.getStats()).values()];
    return ['audio','video'].every(k=>stats.some(row=>row.type==='inbound-rtp'&&row.kind===k&&row.packetsReceived>0)) &&
      stats.some(row=>row.type==='transport'&&row.dtlsState==='connected');
  });
  await phone.waitForFunction(()=>test.events.some(text=>text.includes('delivery unverified')));
  assert.ok(!JSON.stringify(wire).includes(key));
  assert.doesNotMatch(JSON.stringify(wire),/candidate:|fingerprint:|a=ice-|m=video|m=audio/);
  assert.ok(await home.evaluate(()=>test.pc.getConfiguration().iceServers.length===0));
  await phone.evaluate(()=>test.conn.remove('audio'));
  await home.waitForFunction(()=>test.removed.includes('audio'));
  assert.deepEqual(await phone.evaluate(()=>Object.fromEntries(test.tracks.map(t=>[t.kind,t.readyState]))),{video:'live',audio:'ended'});
  assert.equal(await phone.evaluate(()=>test.conn.stop()),true);
  await home.waitForFunction(()=>test.closed && test.ended);
  assert.ok(await stopped(home) && await stopped(phone));
  console.log('PASS direct browser DTLS audio and video, opaque signaling, scoped one-use review, independent mic stop, bilateral release');
  for(const cause of ['answer','revoked']){
    const secret=await invite(home);
    assert.ok(await review(phone,secret));
    failure=cause;
    assert.ok(await start(phone));
    await home.waitForFunction(()=>test.ended && test.closed);
    await phone.waitForFunction(()=>test.ended);
    assert.ok(await stopped(home) && await stopped(phone));
    assert.ok(await home.evaluate(()=>!test.accepted));
    failure='';
  }
  assert.deepEqual(errors,[]);
  console.log('PASS wrong test key, altered offer or answer, wrong session, expired invitation and revoked transport lease');
}finally{await browser.close();}
