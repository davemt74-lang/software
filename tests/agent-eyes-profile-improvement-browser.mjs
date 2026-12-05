import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {chromium} from 'playwright';
import {readyHumanFixture} from './helpers/human-ready-fixture-v1.mjs';
import {createRequire} from 'node:module';
const guide=createRequire(import.meta.url)('../agent-eyes-profile-guide.js');
const requests=[];
const person={id:7,display_name:'David',local_visual_consent:false,local_visual_consent_revision:'',local_voice_consent:false,local_voice_consent_revision:''};
const assets=new Set(['agent-eyes-core.js','agent-eyes-profile-guide.js','agent-orb-adapter.js','agent-eyes.js','agent-voice-guard.js','agent-trained-voice.js','chat-voice-enrollment-v1.js','agent-orb.css','chat-voice-enrollment-v1.css','voice-profile-core.js','voice-trained-core.js']);
const server=http.createServer(async(req,res)=>{
  const route=new URL(req.url,'http://fixture').pathname;
  if(route==='/participants'){
    const chunks=[];for await(const part of req)chunks.push(part);
    const data=chunks.length?JSON.parse(Buffer.concat(chunks)):null;
    let revision;
    if(data){
      requests.push(data);
      const kind=data.action==='allow_local_visual_recognition'?'visual':data.action==='allow_local_voice_recognition'?'voice':'';
      if(kind){person['local_'+kind+'_consent']=true;revision=kind==='visual'?'a'.repeat(32):'b'.repeat(32);person['local_'+kind+'_consent_revision']=revision;}
    }
    res.writeHead(200,{'Content-Type':'application/json'});res.end(JSON.stringify({ok:true,profiles:[person],consent_revision:revision}));return;
  }
  if(route==='/eyes'){
    for await(const part of req){void part;}
    res.writeHead(200,{'Content-Type':'application/json'});res.end('{"ok":true}');return;
  }
  if(route==='/fixture-trained-client.js'){
    res.writeHead(200,{'Content-Type':'text/javascript; charset=utf-8'});
    res.end("export {cleanProfile,profileMatch,MIN_SAMPLES} from '/voice-trained-core.js'; import {assessPcm} from '/voice-trained-core.js'; export function createTrainedVoiceClient(){return {install:async()=>true,cancel(){},cancelInference(){},extract:async(pcm,rate,options)=>({quality:assessPcm(pcm,rate,options),embedding:[1,...Array(511).fill(0)]})};}");return;
  }
  const file=route.slice(1);
  if(assets.has(file)){res.writeHead(200,{'Content-Type':file.endsWith('.css')?'text/css; charset=utf-8':'text/javascript; charset=utf-8'});res.end(fs.readFileSync(file));return;}
  if(route!=='/'){res.writeHead(404);res.end();return;}
  res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'});
  res.end(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
    <link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/chat-voice-enrollment-v1.css">
    <script>
    window.VP3_ORB_CONFIG={ownerKey:'901',participantsEndpoint:'/participants',eyesEndpoint:'/eyes',voiceFeatureUrl:'/voice-profile-core.js',trainedVoiceUrl:'/fixture-trained-client.js',chatUrl:'/',csrf:'test'};
    window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};
    window.faces=[{box:[128,128,150,150],embedding:[1,...Array(31).fill(0)]}];
    window.tone='normal';window.microphones=0;window.microphoneEnds=0;window.silent=false;window.detections=[];
    Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async()=>{
      const c=document.createElement('canvas');c.width=640;c.height=480;const ctx=c.getContext('2d');
      const paint=()=>{if(tone==='dark'){ctx.fillStyle='#101010';ctx.fillRect(0,0,640,480);return;}
        for(let i=0;i<640;i+=16){ctx.fillStyle=i%32?'#535353':'#b8b8b8';ctx.fillRect(i,0,16,480);}};
      paint();const stream=c.captureStream(24);window.cameraStream=stream;
      const timer=setInterval(()=>{if(!stream.active)return clearInterval(timer);paint();},40);return stream;
    }}});
    window.fakeAudio={sampleRate:16000,destination:{},createMediaStreamSource:()=>({connect(){},disconnect(){}}),
      createBiquadFilter:()=>({frequency:{},connect(){},disconnect(){}}),createGain:()=>({gain:{},connect(){},disconnect(){}}),
      createScriptProcessor:()=>window.processor={connect(){},disconnect(){}}};
    const createURL=URL.createObjectURL.bind(URL),revokeURL=URL.revokeObjectURL.bind(URL);
    window.previewURLs=[];window.revokedURLs=[];
    URL.createObjectURL=blob=>{const url=createURL(blob);previewURLs.push(url);return url;};
    URL.revokeObjectURL=url=>{revokedURLs.push(url);revokeURL(url);};
    </script><script src="/agent-eyes-core.js"></script><script src="/agent-orb-adapter.js"></script>
    <script>VP3_ORB_ADAPTER.isMainChat=()=>false;VP3_ORB_ADAPTER.busy=()=>false;VP3_ORB_ADAPTER.greet=()=>false;</script>
    <script src="/agent-eyes-profile-guide.js"></script><script src="/agent-eyes.js"></script><script src="/agent-trained-voice.js"></script>
    <script src="/agent-voice-guard.js"></script><script src="/chat-voice-enrollment-v1.js"></script><script>
    VP3_ORB_ADAPTER.beginVoiceEnrollment=async({signal}={})=>{
      microphones++;VP3VoiceGuard.attach({},fakeAudio);
      const timer=setInterval(()=>{
        const data=Float32Array.from({length:2048},(_,i)=>silent?0:(.08*Math.sin(i*.4)+.02*Math.sin(i*.15))*(.6+.4*Math.sin(i*.003)));
        processor?.onaudioprocess?.({inputBuffer:{getChannelData:()=>data}});
      },128);
      let done=false;const finish=()=>{if(done)return;done=true;microphoneEnds++;clearInterval(timer);signal?.removeEventListener('abort',finish);VP3VoiceGuard.detach();};
      signal?.addEventListener('abort',finish,{once:true});return finish;
    };
    </script>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const browser=await chromium.launch({headless:true,args:['--no-sandbox']});
let checks=0;
let page;
const test=async(name,fn)=>{
  try{await fn();checks++;console.log('PASS '+name);}
  catch(error){if(page)console.error('Failed case:',name,await page.locator('.vp3-eyes-panel').innerText(),await page.evaluate(()=>({visibility:document.visibilityState,tracks:cameraStream?.getVideoTracks().map(t=>({state:t.readyState,muted:t.muted})),detections:detections.length})).catch(()=>null));throw error;}
};
try{
  await test('light checks reject dark, bright and low-detail crops',()=>{
    const pixels=(fn)=>Uint8ClampedArray.from({length:400},(_,i)=>i%4===3?255:fn(Math.floor(i/4)));
    assert.equal(guide.assessLighting(pixels(()=>10)).ok,false);
    assert.equal(guide.assessLighting(pixels(()=>248)).ok,false);
    assert.equal(guide.assessLighting(pixels(()=>128)).ok,false);
    assert.equal(guide.assessLighting(pixels(i=>i%8<4?80:185)).ok,true);
  });
  page=await browser.newPage({viewport:{width:390,height:844}});
  const errors=[];page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://cdn.jsdelivr.net/**',route=>route.fulfill({contentType:'text/javascript',body:readyHumanFixture('export class Human {async load(){} async detect(input){detections.push(input.tagName);return {face:structuredClone(faces),object:[]};}}')}));
  await page.goto('http://127.0.0.1:'+server.address().port);
  await page.waitForFunction(()=>window.VP3AgentEyes&&window.VP3VoiceEnrollment&&window.VP3VoiceGuard);
  await page.evaluate(async()=>{
    const c=document.createElement('canvas');c.width=c.height=160;const ctx=c.getContext('2d');ctx.fillRect(0,0,160,160);
    const old=[0,1,...Array(30).fill(0)];
    const pictures=Array.from({length:3},(_,i)=>({image:c.toDataURL('image/jpeg'),captured_at:new Date(Date.now()-10000+i).toISOString()}));
    await VP3_ORB_ADAPTER.enrollEyes({id:'7',embeddings:[old,old,old],portraits:pictures,portraitRefreshEnabled:false});
    VP3AgentEyes.open('participants');
  });
  await page.locator('[data-eyes-profile]').selectOption('7');
  const click=name=>page.getByRole('button',{name,exact:true}).click();
  const faceProfile=()=>page.evaluate(async()=>(await VP3_ORB_ADAPTER.loadEyesProfiles())[0]);
  const voiceProfile=()=>page.evaluate(async()=>(await VP3_ORB_ADAPTER.loadVoiceProfiles())[0]);
  const guideRoot=page.getByRole('region',{name:'Improve face recognition'});
  const startFaceGuide=async()=>{
    await click('Test recognition');
    await click('Improve face recognition');
    await guideRoot.waitFor();
  };
  const oldFace=await faceProfile();
  await test('guided face capture starts with the selected participant and requires consent',async()=>{
    await startFaceGuide();
    assert.match(await guideRoot.textContent(),/David/);
    assert.equal(await guideRoot.getByRole('button',{name:'Capture photo'}).isDisabled(),true);
    assert.deepEqual(await faceProfile(),oldFace);
    await page.locator('[data-guided-photo-consent]').check();
    await click('Capture photo');
    assert.match(await guideRoot.textContent(),/Start the camera above/);
    await page.locator('[data-eyes-start]').click();
    await page.waitForFunction(()=>document.querySelector('[data-eyes-people]').textContent.includes('Unidentified participant'));
  });
  await test('dark frames can be retried and cancelled previews never update an existing profile',async()=>{
    await page.evaluate(()=>tone='dark');await page.waitForTimeout(350);
    await click('Capture photo');
    await page.waitForFunction(()=>document.querySelector('.vp3-eyes-photo-guide [role=status]').textContent.includes('too dark'));
    await page.evaluate(()=>tone='normal');await page.waitForTimeout(350);
    await click('Capture photo');
    await guideRoot.getByRole('button',{name:'Use this photo'}).waitFor();
    assert.equal(await guideRoot.locator('img').count(),1);
    await click('Retake photo');assert.equal(await guideRoot.locator('img').count(),0);
    await click('Capture photo');await click('Use this photo');
    assert.match(await guideRoot.locator('[data-guided-photo-prompt]').textContent(),/left/);
    assert.deepEqual(await faceProfile(),oldFace);
    await page.getByRole('tab',{name:'Screen sharing'}).click();
    assert.equal(await guideRoot.count(),0);
    assert.deepEqual(await faceProfile(),oldFace);
    await page.getByRole('tab',{name:'Participants'}).click();
  });
  await test('front, left and right reviews commit one updated gallery and automatically check new live frames',async()=>{
    await startFaceGuide();await page.locator('[data-guided-photo-consent]').check();
    for(let step=0;step<3;step++){
      assert.match(await guideRoot.locator('[data-guided-photo-prompt]').textContent(),new RegExp(['straight','left','right'][step]));
      await page.evaluate(step=>{faces[0].embedding[2]=step*.05;},step);
      await click('Capture photo');await click('Use this photo');
    }
    assert.equal(await guideRoot.locator('img').count(),3);
    await page.setViewportSize({width:320,height:640});
    assert.ok(await guideRoot.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
    assert.deepEqual(await faceProfile(),oldFace);
    await click('Save and retest face');
    await page.waitForFunction(()=>document.querySelector('[data-eyes-test-profile]').textContent.includes('Updated profile'));
    await page.waitForFunction(()=>document.querySelector('[data-eyes-test-face]').textContent==='Face · Matched David.');
    const result=await faceProfile();
    assert.equal(result.portraits.length,6);assert.equal(result.embeddings.length,3);
    assert.deepEqual(result.embeddings.map(v=>v[2]),[0,.05,.1]);assert.equal(result.portraitRefreshEnabled,false);
    assert.ok(await page.evaluate(()=>detections.filter(t=>t==='CANVAS').length>=5));
    assert.equal((await voiceProfile()).voiceConsent,false);
  });
  await test('recognition updates and voice controls fit a small mobile viewport',async()=>{
    await page.setViewportSize({width:320,height:640});
    assert.ok(await page.locator('.vp3-eyes-panel').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
    await page.evaluate(()=>VP3AgentEyes.stop());
    await page.clock.install();
  });
  const voiceGuide=page.getByRole('region',{name:'Improve voice recognition'});
  const openVoice=async()=>{
    await click('Test recognition');await click('Improve voice recognition');
    await voiceGuide.waitFor();await voiceGuide.getByRole('button',{name:'Prepare voice samples'}).waitFor();
    await voiceGuide.locator('input[type=checkbox]').check();
    await click('Prepare voice samples');await voiceGuide.getByRole('button',{name:'Record sample',exact:true}).waitFor();
  };
  const record=async()=>{
    await click('Record sample');
    await page.waitForFunction(()=>document.querySelector('.vp3-voice-learning [role=status]').textContent.includes('Recording sample'));
    await page.clock.runFor(5500);
    await voiceGuide.getByRole('button',{name:'Use this sample',exact:true}).waitFor();
  };
  await test('a selected voice guide uses the active lightweight matcher and saves only after review',async()=>{
    await openVoice();
    assert.match(await voiceGuide.textContent(),/lightweight/);
    assert.equal(await voiceGuide.locator('select').isVisible(),false);
    const before=await voiceProfile();
    for(let n=0;n<3;n++){await record();await click('Use this sample');assert.deepEqual(await voiceProfile(),before);}
    await click('Save and retest voice');
    await page.waitForFunction(()=>document.querySelector('[data-eyes-test-voice]').textContent.includes('Say a short phrase aloud'));
    await page.clock.runFor(6000);
    await page.waitForFunction(()=>document.querySelector('[data-eyes-test-voice]').textContent==='Voice · Matched David.');
    const result=await voiceProfile();assert.equal(result.voiceEmbeddings.length,3);assert.equal(result.voiceProfileReady,true);
    assert.equal(result.voiceConsent,true);assert.equal(await page.locator('.vp3-voice-learning audio').count(),0);
    assert.equal(await page.evaluate(()=>revokedURLs.length),3);
    assert.equal(await page.evaluate(()=>microphones===microphoneEnds),true);
    assert.equal((await faceProfile()).portraits.length,6);
  });
  await test('leaving the tab during voice capture cancels the guide and keeps the previous voice profile',async()=>{
    const before=await voiceProfile();
    await openVoice();
    await click('Record sample');
    await page.waitForFunction(()=>document.querySelector('.vp3-voice-learning [role=status]').textContent.includes('Recording sample'));
    await page.clock.runFor(1000);
    await page.getByRole('tab',{name:'Screen sharing'}).click();
    await page.clock.runFor(6000);
    assert.equal(await voiceGuide.count(),0);
    assert.deepEqual(await voiceProfile(),before);
    assert.equal(await page.evaluate(()=>microphones===microphoneEnds),true);
    await page.getByRole('tab',{name:'Participants'}).click();
  });
  await test('a quiet sample is rejected and a stalled microphone releases the guide for retry',async()=>{
    const before=await voiceProfile();
    await openVoice();await page.evaluate(()=>silent=true);
    await click('Record sample');
    await page.waitForFunction(()=>document.querySelector('.vp3-voice-learning [role=status]').textContent.includes('Recording sample'));
    await page.clock.runFor(5500);
    await voiceGuide.getByRole('button',{name:'Try sample again'}).waitFor();
    assert.match(await voiceGuide.textContent(),/quiet/);
    await page.evaluate(()=>{
      silent=false;window.savedEnrollment=VP3_ORB_ADAPTER.beginVoiceEnrollment;
      VP3_ORB_ADAPTER.beginVoiceEnrollment=()=>new Promise(resolve=>window.resolveEnrollment=()=>resolve(()=>{window.lateEnrollmentReleased=true;}));
    });
    await click('Try sample again');
    await page.waitForFunction(()=>typeof resolveEnrollment==='function');
    await page.clock.runFor(20500);
    await voiceGuide.getByRole('button',{name:'Try sample again'}).waitFor();
    assert.match(await voiceGuide.textContent(),/timed out/);
    await page.evaluate(()=>{resolveEnrollment();VP3_ORB_ADAPTER.beginVoiceEnrollment=savedEnrollment;});
    await page.waitForFunction(()=>window.lateEnrollmentReleased===true);
    await click('Cancel setup');
    assert.deepEqual(await voiceProfile(),before);
    assert.equal(await page.evaluate(()=>microphones===microphoneEnds),true);
  });
  await test('cancelling a reviewed save while its consent response is pending preserves the previous samples',async()=>{
    const before=await voiceProfile();
    await openVoice();
    for(let n=0;n<3;n++){await record();await click('Use this sample');}
    let release,arrived;
    const blocked=new Promise(resolve=>{arrived=resolve;});
    const hold=new Promise(resolve=>{release=resolve;});
    const handler=async route=>{
      if(route.request().method()==='POST'&&route.request().postDataJSON()?.action==='allow_local_voice_recognition'){
        arrived();await hold;
      }
      await route.continue().catch(()=>{});
    };
    await page.route('**/participants?*',handler);
    try{
      await click('Save and retest voice');
      await Promise.race([blocked,new Promise((_,reject)=>setTimeout(()=>reject(Error('Save consent request not reached')),5000))]);
      await click('Cancel setup');release();
      await page.clock.runFor(1000);
      assert.equal(await voiceGuide.count(),0);
      assert.deepEqual(await voiceProfile(),before);
      assert.equal(await page.evaluate(()=>microphones===microphoneEnds),true);
    }finally{release();await page.unroute('**/participants?*',handler);}
  });
  await test('voice improvement keeps a bounded sample bank and the active trained or lightweight engine',async()=>{
    const lightweight=await voiceProfile();
    await page.evaluate(async()=>{
      const vectors=(await VP3_ORB_ADAPTER.loadVoiceProfiles())[0].voiceEmbeddings;
      const saved=await VP3_ORB_ADAPTER.saveLightweightVoiceProfile({id:'7',embeddings:vectors.slice(-3),append:true});
      if(saved.samples!==5)throw Error('Expected five bounded lightweight samples');
      await VP3TrainedVoice.enable();
      const vector=[1,...Array(511).fill(0)];
      await VP3_ORB_ADAPTER.saveTrainedVoiceProfile({id:'7',embeddings:[vector,vector,vector]});
    });
    const boundedLightweight=(await voiceProfile()).voiceEmbeddings;
    assert.equal(boundedLightweight.length,5);
    assert.deepEqual(boundedLightweight.slice(0,2),lightweight.voiceEmbeddings.slice(-2));
    await openVoice();assert.match(await voiceGuide.textContent(),/current trained voice matcher/);
    for(let n=0;n<3;n++){await record();await click('Use this sample');}
    await click('Save and retest voice');
    await page.waitForFunction(()=>document.querySelector('[data-eyes-test-voice]').textContent.includes('Say a short phrase aloud'));
    await page.clock.runFor(6000);
    await page.waitForFunction(()=>document.querySelector('[data-eyes-test-voice]').textContent==='Voice · Matched David.');
    const updated=await voiceProfile();
    assert.equal(updated.voiceTrainedProfile.embeddings.length,5);
    assert.equal(updated.voiceTrainedProfile.rawAudioStored,false);
    assert.deepEqual(updated.voiceEmbeddings,boundedLightweight);
    assert.equal(await page.evaluate(()=>microphones===microphoneEnds),true);
  });
  await test('recognition requests contain no saved images, raw audio or biometric vectors',()=>{
    assert.ok(requests.some(row=>row.action==='allow_local_visual_recognition'));
    assert.ok(requests.some(row=>row.action==='allow_local_voice_recognition'));
    assert.equal(requests.some(row=>/data:image|data:audio|"embeddings"|"portraits"|"pcm"/.test(JSON.stringify(row))),false);
  });
  assert.deepEqual(errors,[]);
  console.log('AGENT_EYES_PROFILE_IMPROVEMENT_BROWSER=PASS ('+checks+' cases)');
}finally{
  await browser.close();await new Promise(resolve=>server.close(resolve));
}
