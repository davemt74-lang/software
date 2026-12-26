import assert from 'node:assert/strict';import fs from 'node:fs';import http from 'node:http';import path from 'node:path';import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');const root=fs.existsSync('agent-voice-guard.js')?'':'ui/';
const server=http.createServer((req,res)=>{const file=path.basename(req.url.split('?')[0]);if(file==='agent-voice-guard.js'||file==='voice-profile-core.js'){res.setHeader('Content-Type','text/javascript');res.end(fs.readFileSync(file==='voice-profile-core.js'?(root?'ui/tracky/src/voice-profile-core.js':file):root+file));return;}res.setHeader('Content-Type','text/html');res.end(`<!doctype html><meta charset="utf-8"><div class="vp3-eyes-content"></div><script>
window.people=[{id:'p1',name:'David',voiceEmbeddings:[],voiceRecognitionEnabled:false,voiceProfileReady:false}];window.saved=0;window.events=[];window.enrollmentCaptures=0;window.enrollmentEnds=0;
window.VP3_ORB_ADAPTER={ownerKey:'voice-test',voiceFeatureUrl:'/voice-profile-core.js',state:()=>({state:'listening'}),listen:()=>{},beginVoiceEnrollment:()=>{enrollmentCaptures++;return ()=>enrollmentEnds++;},loadVoiceProfiles:async()=>{if(window.waitProfiles)await new Promise(r=>window.releaseProfiles=r);return structuredClone(window.people);},saveVoiceSample:async({id,embedding,isCurrent})=>{if(!isCurrent())throw Error('stopped');const p=people.find(p=>p.id===id);p.voiceEmbeddings.push(embedding);p.voiceRecognitionEnabled=true;p.voiceProfileReady=p.voiceEmbeddings.length>=3;saved++;return structuredClone(p);},forgetVoice:async id=>{const p=people.find(p=>p.id===id);p.voiceEmbeddings=[];p.voiceRecognitionEnabled=false;p.voiceProfileReady=false;},recordEyes:async e=>events.push(e)};
window.audioContext={sampleRate:16000,destination:{},createMediaStreamSource:()=>({connect(){},disconnect(){}}),createBiquadFilter:()=>({frequency:{},connect(){},disconnect(){}}),createGain:()=>({gain:{},connect(){},disconnect(){}}),createScriptProcessor:()=>window.processor={connect(){},disconnect(){}}};
window.feed=(kind='voice')=>{for(let f=0;f<8;f++){const samples=Float32Array.from({length:2048},(_,i)=>{const t=(i+f*2048)/16000;return kind==='outsider'?.11*Math.sin(t*37000)*(.7+.3*Math.sin(t*13)):kind==='clipped'?(i%2?1:-1):kind==='noise'?.001*Math.sin(t*400):kind==='other'?.12*Math.sin(t*37000):(.08*Math.sin(t*1256)+.04*Math.sin(t*3140))*(.7+.3*Math.sin(t*13));});processor.onaudioprocess({inputBuffer:{getChannelData:()=>samples}});}};
</script><script src="/agent-voice-guard.js"></script>`);});await new Promise(r=>server.listen(0,'127.0.0.1',r));const browser=await chromium.launch({headless:true,args:['--no-sandbox']});let checks=0;const test=async(name,fn)=>{await fn();checks++;console.log('PASS '+name);};
try{const page=await browser.newPage();const errors=[];page.on('pageerror',e=>errors.push(e.message));await page.goto(`http://127.0.0.1:${server.address().port}`);await page.locator('.vp3-voice-filter summary').click();await page.waitForFunction(()=>document.querySelector('[data-voice-person]').options.length===1);
await test('hardware rate and gain do not change a speaker or authorize a different pitch',async()=>{
 const result=await page.evaluate(async()=>{
   const lib=await import('/voice-profile-core.js');
   const sample=(rate,hz,gain)=>lib.voiceEmbeddingFromPcm(Float32Array.from({length:rate*2},(_,i)=>{
     const t=i/rate,phase=2*Math.PI*hz*t+.3*Math.sin(t*21);
     return gain*(.7+.25*Math.sin(t*9))*(Math.sin(phase)+.45*Math.sin(2*phase)+.3*Math.sin(3*phase));
   }),rate);
   const refs=[.04,.08,.16].map(g=>sample(16000,123,g));
   const match=(v,voiceEmbeddings=refs)=>lib.bestVoiceParticipantMatch(v,[{id:'p1',voiceRecognitionEnabled:true,voiceProfileReady:true,voiceEmbeddings}]).matched;
   const current=sample(48000,123,.06),older=refs.map(v=>v.slice(0,32));
   return [refs[0].length,match(current),match(sample(44100,123,.115)),
     match(sample(48000,185,.06)),match(current,older),match(current,[refs[0],refs[1],older[0]])];
 });
 assert.deepEqual(result,[64,true,true,false,true,false]);
});
await test('voice enrollment requires participant consent',async()=>{await page.locator('[data-voice-learn]').click();assert.match(await page.locator('[data-voice-status]').innerText(),/allow/);assert.equal(await page.evaluate(()=>saved),0);});
await test('three clean phrases create a local profile and survive audio reattachment',async()=>{await page.locator('[data-voice-consent]').check();await page.waitForFunction(()=>VP3VoiceGuard.enrolling());for(let n=0;n<3;n++){await page.waitForTimeout(20);const decision=await page.evaluate(async()=>{VP3VoiceGuard.attach({},audioContext);feed();return await VP3VoiceGuard.check('a clean sample phrase');});assert.equal(decision.allowed,false,'Training phrases must not be submitted as Chat messages');assert.equal(decision.learning,true);}assert.equal(await page.evaluate(()=>saved),3);assert.equal(await page.evaluate(()=>people[0].voiceProfileReady),true);assert.equal(await page.locator('[data-voice-consent]').isChecked(),false);});
await test('recognized voice exposes only one-use conversation context and bounded history',async()=>{const result=await page.evaluate(async()=>{feed();const decision=await VP3VoiceGuard.check('Hello agent');return {decision,recognized:VP3VoiceGuard.hasRecognizedTurn('Hello agent'),wrong:VP3VoiceGuard.hasRecognizedTurn('different text'),context:VP3VoiceGuard.takeContext('Hello agent'),again:VP3VoiceGuard.takeContext('Hello agent'),event:events.at(-1)};});assert.equal(result.decision.participant.display_name,'David');assert.equal(result.recognized,true);assert.equal(result.wrong,false);assert.equal(result.context.authentication_authority,false);assert.equal(result.again,null);assert.equal(result.event.event_type,'voice_turn');assert.equal('embedding' in result.event,false);assert.equal('audio' in result.event,false);});
await test('delayed Chat only consumes the same fresh match, with current consent and conversation',async()=>{
 const results=await page.evaluate(async()=>{
   const original=Date.now;
   const results=[];
   const adapter=VP3_ORB_ADAPTER;
   adapter.isMainChat=()=>true;
   const scope={owner_user_id:1,agent_id:7,conversation_id:42};
   adapter.liveSensoryContext=()=>scope;
   try{
     for(const scenario of ['immediate','5300','20000','revoked','changed-chat']){
       feed();const decision=await VP3VoiceGuard.check('My request');
       const before=original();Date.now=()=>before+(Number(scenario)||0);
       if(scenario==='revoked')people[0].voiceRecognitionEnabled=false;
       if(scenario==='changed-chat')scope.conversation_id=43;
       const speaker=await VP3VoiceGuard.takeVerifiedContext('My request');
       results.push([scenario,decision.participant?.participant_id,speaker?.participant_id||null]);
       people[0].voiceRecognitionEnabled=true;Date.now=original;
     }
   }finally{adapter.isMainChat=()=>false;Date.now=original;}
   return results;
 });
 assert.deepEqual(results,[['immediate','p1','p1'],['5300','p1',null],['20000','p1',null],['revoked','p1',null],['changed-chat','p1',null]]);
});
await test('owner Chat voice history binds to its exact conversation instead of the System namespace',async()=>{
 const result=await page.evaluate(async()=>{window.voiceBinding={owner_user_id:1,agent_id:7,conversation_id:42};VP3_ORB_ADAPTER.isMainChat=()=>true;VP3_ORB_ADAPTER.liveSensoryContext=()=>voiceBinding;feed();const decision=await VP3VoiceGuard.check('A bound voice turn');return {decision,event:events.at(-1)};});
 assert.equal(result.decision.allowed,true);assert.equal(result.event.conversation_id,42);
});
await test('a conversation change during voice matching cannot publish stale identity or history',async()=>{
 await page.evaluate(()=>{feed();waitProfiles=true;window.pendingBoundCheck=VP3VoiceGuard.check('A pending bound voice');});await page.waitForFunction(()=>typeof releaseProfiles==='function');
 const count=await page.evaluate(()=>events.length);await page.evaluate(()=>{voiceBinding={owner_user_id:1,agent_id:7,conversation_id:43};waitProfiles=false;releaseProfiles();});
 assert.equal((await page.evaluate(()=>pendingBoundCheck)).allowed,false);assert.equal(await page.evaluate(()=>events.length),count);assert.equal(await page.evaluate(()=>VP3VoiceGuard.takeContext('A pending bound voice')),null);
 await page.evaluate(()=>{VP3_ORB_ADAPTER.isMainChat=()=>false;});
});
await test('background noise produces no chat turn',async()=>{const result=await page.evaluate(async()=>{VP3VoiceGuard.reset();feed('noise');return VP3VoiceGuard.check('hallucinated noise');});assert.equal(result.allowed,false);assert.equal(result.reason,'noise');});
await test('Auto uses a learned profile for both interruption and speech without sharing the match',async()=>{
 assert.equal(await page.locator('[data-voice-auto]').isChecked(),true);
 const result=await page.evaluate(async()=>{
   const before=events.length;feed();
   const interrupt=await VP3VoiceGuard.canInterrupt(),afterProbe=events.length;
   const accepted=await VP3VoiceGuard.check('current speaker');
   const reused=await VP3VoiceGuard.canInterrupt();
   return [VP3VoiceGuard.isKnownOnly(),interrupt,afterProbe-before,accepted.participant?.participant_id,reused];
 });
 assert.deepEqual(result,[true,true,0,'p1',false]);
});
await test('different voice, tone, clipping, mixed speakers and stale speaker do not interrupt, post or publish history',async()=>{
 for(const sequence of [['outsider'],['other'],['clipped'],['voice','outsider'],['voice','noise','outsider']]){
   const result=await page.evaluate(async kinds=>{
     const before=events.length;
     for(const kind of kinds)feed(kind);
     const interrupt=await VP3VoiceGuard.canInterrupt();
     const decision=await VP3VoiceGuard.check('untrusted audio');
     return [interrupt,decision.allowed,events.length-before,VP3VoiceGuard.takeContext('untrusted audio')];
   },sequence);
   assert.deepEqual(result,[false,false,0,null],sequence.join(' / '));
 }
});
await test('a first voice turn can use the current profile without publishing sensory history for an unsaved Chat',async()=>{
 const result=await page.evaluate(async()=>{
   const before=events.length,a=VP3_ORB_ADAPTER;
   a.isMainChat=()=>true;a.voiceTurnContext=()=>({owner_user_id:1,agent_id:7,conversation_id:0});
   try{
     feed();const accepted=await VP3VoiceGuard.check('my first request');
     const speaker=await VP3VoiceGuard.takeVerifiedContext('my first request');
     return [accepted.allowed,speaker?.participant_id,events.length-before];
   }finally{a.isMainChat=()=>false;delete a.voiceTurnContext;}
 });
 assert.deepEqual(result,[true,'p1',0]);
});
await test('open conversations are an explicit choice and Auto can be restored',async()=>{
 await page.locator('[data-voice-known]').uncheck();
 const result=await page.evaluate(async()=>{feed('outsider');const d=await VP3VoiceGuard.check('a guest');return [d.allowed,!!d.participant];});
 assert.deepEqual(result,[true,false]);
 await page.locator('[data-voice-auto]').check();
 await page.waitForFunction(()=>VP3VoiceGuard.isKnownOnly());
});
await test('known-only mode rejects unknown and ambiguous voices without inventing a participant',async()=>{await page.locator('[data-voice-known]').check();await page.waitForFunction(()=>VP3VoiceGuard.isKnownOnly());let result=await page.evaluate(async()=>{feed('other');return VP3VoiceGuard.check('another speaker');});assert.equal(result.allowed,false);await page.evaluate(()=>people.push({...structuredClone(people[0]),id:'p2',name:'Other'}));result=await page.evaluate(async()=>{feed();return VP3VoiceGuard.check('ambiguous speaker');});assert.equal(result.allowed,false);assert.equal(result.reason,'ambiguous');await page.evaluate(()=>people.pop());});
await test('Stop remains available with no speaker evidence',async()=>{assert.equal(await page.evaluate(async()=>{VP3VoiceGuard.reset();return (await VP3VoiceGuard.check('stop')).allowed;}),true);});
await test('Stop cancels a delayed speaker check and clears identity context',async()=>{await page.evaluate(()=>{feed();window.waitProfiles=true;window.pendingCheck=VP3VoiceGuard.check('delayed message');});await page.waitForFunction(()=>typeof window.releaseProfiles==='function');await page.evaluate(()=>{VP3VoiceGuard.detach();window.waitProfiles=false;window.releaseProfiles();});const result=await page.evaluate(()=>window.pendingCheck);assert.equal(result.allowed,false);assert.equal(await page.evaluate(()=>VP3VoiceGuard.takeContext('delayed message')),null);});
await test('known-only mode cannot silently accept speech without a current microphone',async()=>{assert.equal(await page.evaluate(async()=>(await VP3VoiceGuard.check('unverified message')).allowed),false);});
await test('forgetting a profile preserves its participant name',async()=>{await page.locator('[data-voice-forget]').click();await page.waitForFunction(()=>people[0].voiceEmbeddings.length===0);assert.equal(await page.evaluate(()=>people[0].name),'David');});
await test('the Learn button uses the same authorized capture and restores listening after three samples',async()=>{await page.locator('[data-voice-consent]').evaluate(n=>{n.checked=true;});await page.locator('[data-voice-learn]').click();await page.waitForFunction(()=>VP3VoiceGuard.enrolling());for(let n=0;n<3;n++){await page.evaluate(async()=>{VP3VoiceGuard.attach({},audioContext);feed();const result=await VP3VoiceGuard.check('a manual enrollment phrase');if(result.allowed)throw Error('Enrollment leaked into Chat');});}assert.equal(await page.evaluate(()=>enrollmentCaptures),2);assert.equal(await page.evaluate(()=>enrollmentEnds),2);});
await test('withdrawing consent fences a pending automatic enrollment',async()=>{await page.evaluate(()=>{window.waitProfiles=true;});await page.locator('[data-voice-consent]').check();await page.waitForFunction(()=>typeof window.releaseProfiles==='function');await page.locator('[data-voice-consent]').uncheck();await page.evaluate(()=>{window.waitProfiles=false;window.releaseProfiles();});await page.waitForTimeout(30);assert.equal(await page.evaluate(()=>VP3VoiceGuard.enrolling()),false);assert.equal(await page.evaluate(()=>enrollmentCaptures),2);});

await test('trained matching preserves pauses within one utterance and never reuses its audio',async()=>{
 const r=await page.evaluate(async()=>{
  window.extractions=[];window.VP3TrainedVoice={enabled:()=>true,clear:()=>{},readyProfile:()=>true,extract:async pcm=>{extractions.push(Array.from(pcm));return {embedding:[1],quality:{}};},match:async()=>({matched:false})};
  VP3VoiceGuard.attach({},audioContext);
  for(const level of [.06,0,.07]){const data=Float32Array.from({length:2048},(_,i)=>level*Math.sin(i*.3));processor.onaudioprocess({inputBuffer:{getChannelData:()=>data}});}
  const first=await VP3VoiceGuard.check('Hello Longfellow');const second=await VP3VoiceGuard.check('a new voice turn');
  return {lengths:extractions.map(x=>x.length),pause:extractions[0].slice(2048,4096).every(x=>x===0),first,second,context:VP3VoiceGuard.takeContext('Hello Longfellow')};
 });assert.deepEqual(r.lengths,[6144]);assert.equal(r.pause,true);assert.equal(r.first.reason,'unknown');assert.equal(r.second.reason,'unavailable');assert.equal(r.context,null);
});
await test('a too-short trained greeting asks for a longer phrase without assigning a speaker',async()=>{
 const r=await page.evaluate(async()=>{VP3TrainedVoice.extract=async()=>({embedding:null,quality:{reason:'too-short',message:'Short'}});feed();const decision=await VP3VoiceGuard.check('Hello Longfellow');return {decision,context:VP3VoiceGuard.takeContext('Hello Longfellow')};});
 assert.equal(r.decision.reason,'too-short');assert.equal(r.context,null);assert.match(await page.locator('[data-voice-status]').innerText(),/normal speaking voice/);
});
await test('disabling the filter disconnects the local audio processor',async()=>{
 await page.locator('[data-voice-filter]').uncheck();
 assert.equal(await page.evaluate(()=>processor.onaudioprocess==null),true);
});
assert.deepEqual(errors,[]);console.log('AGENT_VOICE_GUARD_BROWSER=PASS ('+checks+' cases)');}finally{await browser.close();await new Promise(r=>server.close(r));}
