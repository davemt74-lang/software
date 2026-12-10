import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {chromium} from 'playwright';
const server=http.createServer((req,res)=>{
 const requestUrl=new URL(req.url,'http://fixture');const name=requestUrl.pathname.slice(1);
 if(['chat-voice.js','voice-lease-v122.js','agent-response-window.js','agent-eyes-core.js','agent-orb.js','agent-voice-guard.js','voice-profile-core.js'].includes(name)){
  res.setHeader('Content-Type','text/javascript');res.end(fs.readFileSync(name==='chat-voice.js'&&process.env.VP3_VOICE_SOURCE?process.env.VP3_VOICE_SOURCE:name));return;
 }
 res.setHeader('Content-Type','text/html');res.end(`<!doctype html><form id="chatForm"><textarea id="chatInput"></textarea><button id="sendChatButton">Send</button><button type="button" id="chatVoiceButton">Listen</button></form><div id="chatVoiceStatus"></div><div id="chatThread"></div><script>
 window.STONEFELLOW_CHAT={userId:1,csrf:'test',endpoint:'/api/chat.php'};
 window.STONEFELLOW_AGENT_IDENTITY_V236={agentVoiceEnabled:true};
 window.STONEFELLOW_CHAT_VOICE_BOOT={intro:null};
 window.VP3_AGENT_PREFERENCE_STATE={enabled:true,allowed:true,agent:{id:7,name:'Longfellow'}};
 window.micAcquisitions=0;window.micDelay=${Number(requestUrl.searchParams.get('micDelay')||60)};window.submitted=[];window.nativeRecognizers=[];window.nativeLive=new Set();window.preparingMic=false;window.captureRaces=0;window.nativeOverlaps=0;
 window.microphonePermission='granted';
 Object.defineProperty(navigator,'permissions',{value:{query:async()=>({state:window.microphonePermission})}});
 Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async()=>{window.micAcquisitions++;window.preparingMic=true;await new Promise(r=>setTimeout(r,window.micDelay));window.preparingMic=false;const track={readyState:'live',stop(){this.readyState='ended';},addEventListener(){}};window.latestTrack=track;return {getTracks:()=>[track],getAudioTracks:()=>[track]};}}});
 window.SpeechRecognition=class {
  constructor(){nativeRecognizers.push(this);this.ending=false;}
  start(){
   if(preparingMic||nativeLive.size){if(preparingMic)captureRaces++;if(nativeLive.size)nativeOverlaps++;queueMicrotask(()=>{this.onerror?.({error:'aborted'});this.onend?.();});return;}
   nativeLive.add(this);queueMicrotask(()=>this.onstart?.());
  }
  stop(){this.finish(false);}
  abort(){this.finish(true);}
  finish(aborted){if(this.ending||!nativeLive.has(this))return;this.ending=true;if(aborted)queueMicrotask(()=>this.onerror?.({error:'aborted'}));setTimeout(()=>{nativeLive.delete(this);this.onend?.();},aborted?900:20);}
 };
 document.getElementById('chatForm').addEventListener('submit',e=>{e.preventDefault();submitted.push(document.getElementById('chatInput').value);});
 </script><script src="/voice-lease-v122.js"></script><script src="/chat-voice.js"></script><script>window.VP3_ORB_ADAPTER={responseWindow:()=>VP3ConversationControls.responseWindow(),cancelResponseWindow:()=>VP3ConversationControls.cancelResponseWindow()};</script><script src="/agent-response-window.js"></script>${requestUrl.searchParams.has('guided')?`<script>
 Object.assign(VP3_ORB_ADAPTER,{ownerKey:'guided-mic',voiceFeatureUrl:'/voice-profile-core.js',loadVoiceProfiles:async()=>[],beginVoiceEnrollment:options=>VP3ConversationControls.beginEnrollmentCapture(options)});
 window.AudioContext=class {constructor(){this.sampleRate=16000;this.destination={};this.state='running';}createMediaStreamSource(){return {connect(){},disconnect(){}};}createBiquadFilter(){return {frequency:{},connect(){},disconnect(){}};}createGain(){return {gain:{},connect(){},disconnect(){}};}createScriptProcessor(){return window.guidedProcessor={connect(){},disconnect(){}};}createAnalyser(){return {fftSize:512,smoothingTimeConstant:0,getFloatTimeDomainData:data=>data.fill(.02)};}close(){}resume(){return Promise.resolve();}};
 window.VP3TrainedVoice={enabled:()=>true,clear(){},extract:async(pcm,rate)=>({embedding:Array.from({length:512},(_,i)=>i===0?1:0),quality:{ok:true,seconds:pcm.length/rate}})};
 window.startGuidedFeed=()=>window.guidedFeed=setInterval(()=>window.guidedProcessor?.onaudioprocess?.({inputBuffer:{getChannelData:()=>Float32Array.from({length:2048},(_,i)=>.05*Math.sin(i*.2))}}),128);
 </script><script src="/agent-voice-guard.js"></script>`:''}${requestUrl.searchParams.has('photo')?`<script>
 Object.assign(VP3_ORB_ADAPTER,{ownerKey:'photo-voice',chatUrl:'/',state:()=>VP3ConversationControls.state(),isMainChat:()=>true,busy:()=>false});
 window.VP3VoiceGuard={check:async()=>({allowed:true}),wasVoiceTurn:()=>true,hasRecognizedTurn:()=>false,reset(){}};
 window.VP3AgentEyes={acceptsPhotoReply:text=>text==='yes',hear:async()=>{window.photoReplyStarted=true;await new Promise(r=>window.finishPhotoReply=r);}};
 </script><script src="/agent-eyes-core.js"></script><script src="/agent-orb.js"></script>`:''}`);
});
await new Promise(r=>server.listen(0,'127.0.0.1',r));const base=`http://127.0.0.1:${server.address().port}`;
const browser=await chromium.launch({headless:true,args:['--no-sandbox']});
try{
 const page=await browser.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto(base);await page.waitForFunction(()=>window.VP3ConversationControls);
 await page.evaluate(()=>localStorage.setItem('stonefellow:voice-mode:1','0'));
 await page.clock.install();
 await page.evaluate(()=>window.dispatchEvent(new Event('vp3:agent-eyes-started')));
 await page.waitForFunction(()=>document.body.dataset.stonefellowAgentState==='listening');
 assert.equal(await page.evaluate(()=>captureRaces),0,'Recognition must never start during an existing microphone monitor acquisition');
 console.log('PASS Eyes starts native listening before preparing the optional monitor');
 for(let i=0;i<4;i++){
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'start',text:'What should I call you?'}})));
  await page.waitForTimeout(80);
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'end',text:'What should I call you?',completed:true}})));
  await page.waitForTimeout(1400);
  await page.waitForFunction(()=>document.body.dataset.stonefellowAgentState==='listening');
 }
 assert.equal(await page.evaluate(()=>nativeOverlaps),0,'New recognition must wait for the aborted native recognizer to end');
 assert.equal(await page.evaluate(()=>nativeLive.size),1);
 assert.equal(await page.evaluate(()=>localStorage.getItem('stonefellow:voice-mode:1')),'0');
 assert.doesNotMatch(await page.locator('#chatVoiceStatus').innerText(),/failed|retry/i);
 console.log('PASS repeated spoken Eyes questions wait for native abort completion without failure or overlapping capture');
 await page.clock.runFor(16000);
 assert.equal(await page.evaluate(()=>VP3ConversationControls.isEnabled()),false);
 await page.clock.runFor(1000);assert.equal(await page.evaluate(()=>nativeLive.size),0);
 console.log('PASS response timeout releases capture without a late restart');
 await page.evaluate(()=>VP3ConversationControls.responseWindow());await page.clock.runFor(1000);
 await page.evaluate(()=>{const r=[...nativeLive][0];r.onerror?.({error:'not-allowed'});r.abort();});
 await page.clock.runFor(2000);
 assert.equal(await page.evaluate(()=>VP3ConversationControls.isEnabled()),false);
 assert.equal(await page.locator('#chatVoiceStatus').innerText(),'Microphone permission is granted. The browser could not start speech recognition.');
 assert.equal(await page.evaluate(()=>nativeLive.size),0);
 assert.deepEqual(errors,[]);
 console.log('PASS a speech recognition failure stops listening and reports the existing microphone grant');
 // Keep these pages isolated: each test owns its capture lease and timers.
 const race=await browser.newPage();await race.goto(base+'/?micDelay=1800');await race.clock.install();
 await race.evaluate(()=>{VP3ConversationControls.listen();window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'start',text:'What should I call you?'}}));});
 await race.clock.runFor(100);await race.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'end',text:'What should I call you?',completed:true}})));
 await race.clock.runFor(4000);
 assert.equal(await race.evaluate(()=>captureRaces),0,'Barge capture must also wait for a pending monitor');
 assert.equal(await race.evaluate(()=>VP3ConversationControls.state().state),'listening','Speech during acquisition must not leave stale connecting flags');
 assert.equal(await race.evaluate(()=>nativeLive.size),1);
 await race.close();console.log('PASS proactive speech during slow microphone acquisition recovers one listener');
 const stable=await browser.newPage();await stable.goto(base);await stable.clock.install();
 await stable.evaluate(()=>VP3ConversationControls.listen());await stable.clock.runFor(200);
 await stable.evaluate(()=>{VP3ConversationControls.listen();VP3ConversationControls.listen();VP3ConversationControls.listen();});
 assert.equal(await stable.evaluate(()=>VP3ConversationControls.state().state),'listening');
 assert.equal(await stable.evaluate(()=>nativeRecognizers.length),1,'Repeated listen is idempotent');
 await stable.evaluate(()=>{const r=[...nativeLive][0];window.firstCapture=r;r.onresult({resultIndex:0,results:[{0:{transcript:'My name is',confidence:.99},isFinal:true}]});});
 await stable.clock.runFor(600);
 assert.equal(await stable.evaluate(()=>nativeLive.has(firstCapture)),true,'A final segment must not disconnect capture during a speech pause');
 await stable.evaluate(()=>firstCapture.onresult({resultIndex:1,results:[{0:{transcript:'My name is',confidence:.99},isFinal:true},{0:{transcript:'David Evans',confidence:.99},isFinal:true}]}));
 await stable.clock.runFor(1800);
 assert.deepEqual(await stable.evaluate(()=>submitted),['My name is David Evans']);
 await stable.close();console.log('PASS repeated start requests preserve one capture and multi-part names submit once');
 const retry=await browser.newPage();await retry.goto(base);await retry.clock.install();
 await retry.evaluate(()=>VP3ConversationControls.listen());await retry.clock.runFor(200);
 for(let i=0;i<2;i++){
  const before=await retry.evaluate(()=>nativeRecognizers.length);
  await retry.evaluate(()=>{const r=[...nativeLive][0];r.onerror({error:'aborted'});r.finish(false);});
  await retry.clock.runFor(300);
  assert.equal(await retry.evaluate(()=>nativeRecognizers.length),before,'Unexpected abort must back off instead of churning native capture');
  await retry.clock.runFor(1500);assert.equal(await retry.evaluate(()=>VP3ConversationControls.state().state),'listening');
 }
 await retry.evaluate(()=>VP3ConversationControls.stop());await retry.clock.runFor(2000);assert.equal(await retry.evaluate(()=>nativeLive.size),0);
 await retry.close();console.log('PASS unexpected abort retries are paced and Stop cancels pending retries');
 const longSpeech=await browser.newPage();await longSpeech.goto(base+'/?micDelay=1800');await longSpeech.clock.install();
 await longSpeech.evaluate(()=>{VP3ConversationControls.listen();window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'start',text:'What should I call you?'}}));});
 await longSpeech.clock.runFor(2500);assert.equal(await longSpeech.evaluate(()=>captureRaces),0);assert.equal(await longSpeech.evaluate(()=>nativeLive.size),1);
 await longSpeech.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'end',text:'What should I call you?',completed:true}})));
 await longSpeech.clock.runFor(2000);assert.equal(await longSpeech.evaluate(()=>VP3ConversationControls.state().state),'listening');await longSpeech.close();
 console.log('PASS a longer greeting waits for monitor acquisition before barge capture');
 const blocked=await browser.newPage();await blocked.goto(base);await blocked.clock.install();
 await blocked.evaluate(()=>VP3ConversationControls.listen());await blocked.clock.runFor(200);
 await blocked.evaluate(()=>{const r=[...nativeLive][0];r.finish=()=>{};r.onerror({error:'aborted'});});
 await blocked.clock.runFor(6000);assert.equal(await blocked.evaluate(()=>VP3ConversationControls.isEnabled()),false);
 assert.match(await blocked.locator('#chatVoiceStatus').innerText(),/Reload this page/);
 await blocked.evaluate(()=>VP3ConversationControls.listen());await blocked.clock.runFor(2000);
 assert.equal(await blocked.evaluate(()=>nativeRecognizers.length),1,'A missing native end must not spawn overlapping capture');await blocked.close();
 console.log('PASS missing native release stops with a recoverable message instead of endless connecting');
 const bargeDenied=await browser.newPage();await bargeDenied.goto(base);await bargeDenied.clock.install();
 await bargeDenied.evaluate(()=>VP3ConversationControls.listen());await bargeDenied.clock.runFor(200);
 await bargeDenied.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'start',text:'Can you hear me?'}})));
 await bargeDenied.clock.runFor(1300);
 await bargeDenied.evaluate(()=>{window.microphonePermission='denied';const r=[...nativeLive][0];r.onerror({error:'not-allowed'});r.finish(false);});await bargeDenied.clock.runFor(3000);
 assert.equal(await bargeDenied.evaluate(()=>VP3ConversationControls.isEnabled()),false);assert.equal(await bargeDenied.evaluate(()=>nativeLive.size),0);
 assert.equal(await bargeDenied.locator('#chatVoiceStatus').innerText(),'Microphone permission is denied for this site.');await bargeDenied.close();
 console.log('PASS microphone denial during barge-in stops without reconnect loops');
 const photo=await browser.newPage();await photo.goto(base+'/?photo=1');await photo.waitForFunction(()=>window.VP3AgentOrb);await photo.clock.install();
 await photo.evaluate(()=>VP3ConversationControls.listen());await photo.clock.runFor(200);
 await photo.evaluate(()=>{const r=[...nativeLive][0];r.onresult({resultIndex:0,results:[{0:{transcript:'yes',confidence:.99},isFinal:true}]});});
 await photo.clock.runFor(1800);assert.equal(await photo.evaluate(()=>photoReplyStarted),true);assert.deepEqual(await photo.evaluate(()=>submitted),[]);
 await photo.clock.runFor(3000);assert.equal(await photo.evaluate(()=>VP3ConversationControls.state().state),'thinking');assert.doesNotMatch(await photo.locator('#chatVoiceStatus').innerText(),/not submitted/);
 await photo.evaluate(()=>finishPhotoReply());await photo.clock.runFor(1500);assert.equal(await photo.evaluate(()=>VP3ConversationControls.state().state),'listening');assert.equal(await photo.evaluate(()=>nativeLive.size),1);await photo.close();
 console.log('PASS local photo capture owns voice dispatch until completion and resumes one listener without the Chat watchdog');
 const guided=await browser.newPage();await guided.goto(base+'/?guided=1');await guided.waitForFunction(()=>window.VP3VoiceGuard);await guided.clock.install();
 await guided.evaluate(()=>{startGuidedFeed();VP3VoiceGuard.beginGuidedSession('test-session');window.guidedResult=VP3VoiceGuard.captureGuidedSample({session:'test-session'});});await guided.clock.runFor(6500);
 const sample=await guided.evaluate(async()=>{const s=await guidedResult;return {dimensions:s.embedding.length,seconds:s.quality.seconds};});assert.equal(sample.dimensions,512);assert.ok(sample.seconds>=4.5);assert.deepEqual(await guided.evaluate(()=>submitted),[]);assert.equal(await guided.evaluate(()=>VP3ConversationControls.isEnabled()),false);assert.equal(await guided.evaluate(()=>micAcquisitions),1);assert.equal(await guided.evaluate(()=>nativeRecognizers.length),0,'Training recordings must not start the browser transcription service');assert.equal(await guided.evaluate(()=>captureRaces),0);assert.equal(await guided.evaluate(()=>nativeOverlaps),0);
 await guided.evaluate(()=>{VP3VoiceGuard.endGuidedSession('test-session');VP3ConversationControls.listen();});await guided.clock.runFor(1500);assert.equal(await guided.evaluate(()=>nativeLive.size),1);
 await guided.evaluate(()=>{VP3VoiceGuard.beginGuidedSession('already-listening');window.secondGuided=VP3VoiceGuard.captureGuidedSample({session:'already-listening'});});await guided.clock.runFor(1500);assert.equal(await guided.evaluate(()=>nativeLive.size),0,'Browser transcription stays paused while recording a training sample');await guided.clock.runFor(5000);await guided.evaluate(()=>secondGuided);assert.equal(await guided.evaluate(()=>nativeLive.size),0);await guided.evaluate(()=>VP3VoiceGuard.endGuidedSession('already-listening'));await guided.clock.runFor(1300);assert.equal(await guided.evaluate(()=>nativeLive.size),1);assert.equal(await guided.evaluate(()=>micAcquisitions),2,'Guided capture reuses the already active PCM microphone');assert.equal(await guided.evaluate(()=>nativeOverlaps),0);await guided.evaluate(()=>VP3VoiceGuard.endGuidedSession('already-listening'));await guided.close();console.log('PASS guided PCM sampling uses the actual native microphone owner, pauses transcription and restores the prior listening state');
 const cancelledGuided=await browser.newPage();await cancelledGuided.goto(base+'/?guided=1&micDelay=1800');await cancelledGuided.waitForFunction(()=>window.VP3VoiceGuard);await cancelledGuided.clock.install();
 await cancelledGuided.evaluate(()=>{VP3VoiceGuard.beginGuidedSession('cancel-pending');window.cancelledSample=VP3VoiceGuard.captureGuidedSample({session:'cancel-pending'}).then(()=>false,()=>true);});await cancelledGuided.clock.runFor(200);await cancelledGuided.evaluate(()=>VP3VoiceGuard.endGuidedSession('cancel-pending'));await cancelledGuided.clock.runFor(3000);assert.equal(await cancelledGuided.evaluate(()=>cancelledSample),true);assert.equal(await cancelledGuided.evaluate(()=>VP3ConversationControls.isEnabled()),false);assert.equal(await cancelledGuided.evaluate(()=>latestTrack.readyState),'ended');assert.equal(await cancelledGuided.evaluate(()=>nativeRecognizers.length),0);await cancelledGuided.close();console.log('PASS cancel during a pending guided microphone acquisition releases the late track without starting transcription');
 console.log('AGENT_EYES_LISTENING_HANDOFF_BROWSER=PASS (13 cases)');


}finally{await browser.close();await new Promise(r=>server.close(r));}
