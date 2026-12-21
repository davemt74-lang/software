import assert from 'node:assert/strict';
import fs from 'node:fs';
import {chromium} from 'playwright';

const origin='https://operator-signals.test',claim='a'.repeat(32),call='b'.repeat(32);
const source=fs.readFileSync('phone-workspace-v1.js','utf8'),css=fs.readFileSync('phone-workspace-v1.css','utf8');
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined,args:['--no-sandbox']});
let checks=0;const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
async function fixture(width,options={}){
 const context=await browser.newContext({viewport:{width,height:900}}),page=await context.newPage(),requests=[],errors=[],external=[];
 let announced=false,hold=false,latestCid=10,readScope=10;
 const signal={message_id:42,claim,priority:'high',specialist:'operator',kind:'voicemail',owner_user_id:1,agent_id:2,conversation_id:10,speech:'Operator: You have a new voicemail. Would you like me to read it? Reply YES in Chat.'};
 const state={numbers:[{id:1,phone_e164:'+16025550111',agent_id:2,voice_enabled:true,browser_enabled:true,recording_enabled:false}],selected_number_id:1,readiness:{ready:true},contacts:[],favorites:[],calls:[],voicemails:[{id:'job-4',call_id:call,kind:'voicemail',state:'ready',audio_url:'/api/phone-recording-audio-v1.php?id=job-4',transcript:'Call me tomorrow.',created_at:'2026-12-01T21:00:00Z'}],active_call:null,post_call_policy:{enabled:false,modules:[]}};
 await context.route('**/*',async route=>{
  const request=route.request(),url=new URL(request.url());
  if(url.origin!==origin){external.push(request.url());return route.abort();}
  if(url.pathname==='/phone-workspace-v1.js')return route.fulfill({contentType:'text/javascript',body:source});
  if(url.pathname==='/phone-workspace-v1.css')return route.fulfill({contentType:'text/css',body:css});
  if(url.pathname==='/api/phone-workspace-v1.php'){
   const body=request.method()==='POST'?request.postDataJSON():Object.fromEntries(url.searchParams);requests.push(body);
   if(body.action==='state')return route.fulfill({json:{ok:true,state}});
   if(body.action==='operator_signal_claim')return route.fulfill({json:{ok:true,signal:announced||hold||Number(body.conversation_id)!==10?null:(hold=true,signal)}});
   if(body.action==='operator_signal_ack'){assert.equal(body.claim,claim);if(body.spoken)announced=true;hold=false;return route.fulfill({json:{ok:true,acknowledged:true}});}
   if(body.action==='mark_voicemail_read')return route.fulfill({json:{ok:true,read:true}});
   throw Error('Unexpected Operator action: '+body.action);
  }
  if(url.pathname==='/favicon.ico')return route.fulfill({status:204,body:''});
  return route.fulfill({contentType:'text/html',body:'<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/phone-workspace-v1.css"></head><body><button data-phone-workspace-toggle>Phone</button><section id="chatThread" data-view="chat"></section><script src="/phone-workspace-v1.js"></script></body></html>'});
 });
 await page.addInitScript(({voiceEnabled,holdSpeech})=>{
  window.operatorEvidence={speech:[],microphones:0,playbacks:0,pauses:0,spoken:false};
  window.STONEFELLOW_CHAT={userId:1,agentId:2,agentVoiceEnabled:voiceEnabled};window.operatorCid=10;
  window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>window.operatorCid,isReady:()=>true,agentId:()=>2};
  window.VP3_PHONE_WORKSPACE_V1={endpoint:'/api/phone-workspace-v1.php',urlbase:'/',owner_id:1,csrf:'fixture',attention_binding:'fixture-binding',agent_id:2,conversation_id:10,operator_signals:true,operator_voice_enabled:voiceEnabled,sdk_url:'/assets/twilio-voice-2.18.5.min.js'};
  window.STONEFELLOW_NOTIFICATION_CENTER={announceWhen:async(text,allowed,options={})=>{
   operatorEvidence.speech.push({text,allowed:allowed()});
   if(holdSpeech)await new Promise(resolve=>{window.releaseOperatorSpeech=resolve;options.signal?.addEventListener('abort',resolve,{once:true});});
   return !options.signal?.aborted&&allowed();
  }};
  if(navigator.mediaDevices)navigator.mediaDevices.getUserMedia=async()=>{operatorEvidence.microphones++;throw Error('No automatic microphone allowed');};
  const AudioClass=window.Audio;window.Audio=function(url){const audio=new AudioClass(url);audio.play=async()=>{operatorEvidence.playbacks++;};audio.pause=()=>{operatorEvidence.pauses++;};audio.load=()=>{};return audio;};
 },{voiceEnabled:options.voiceEnabled!==false,holdSpeech:options.holdSpeech===true});
 page.on('pageerror',e=>errors.push(e.message));
 await page.goto(origin+'/chat.php');await page.bringToFront();await page.waitForFunction(()=>Boolean(window.VP3PhoneWorkspaceV1));
 return {page,context,requests,errors,external,refresh:()=>page.evaluate(()=>VP3PhoneWorkspaceV1.refresh()),async close(){check(errors.length===0,'production Operator browser has no runtime errors: '+errors.join(';'));check(external.length===0,'Operator fixture makes no carrier or paid external requests');await context.close();}};
}
try{
 for(const width of [1440,768,390,320]){
  const f=await fixture(width);await f.refresh();await f.page.waitForFunction(()=>operatorEvidence.speech.length===1);
  await f.page.waitForFunction(()=>!document.querySelector('.vp3-phone-message-error'));
  check(f.requests.filter(r=>r.action==='operator_signal_claim').length>=1,'Operator claims an exact native high-priority receipt at '+width);
  for(let i=0;i<3;i++)await f.refresh();
  check(await f.page.evaluate(()=>operatorEvidence.speech.length===1),'refresh does not repeat a completed announcement at '+width);
  const report=await f.page.evaluate(()=>JSON.stringify(VP3PhoneWorkspaceV1.operatorHealth(10,2)));
  assert.match(report,/playback recorded/);assert.match(report,/operator_signal_ack/);
  assert.doesNotMatch(report,/\+1602|Call me tomorrow|aaaaaaa|bbbbbbb|csrf/i);
  assert.equal(await f.page.evaluate(()=>VP3PhoneWorkspaceV1.operatorHealth(11,2)),null);
  check(f.requests.some(r=>r.action==='operator_signal_ack'&&r.message_id===42&&r.spoken===true),'only confirmed completed playback acknowledges the source at '+width);
  check(await f.page.evaluate(()=>operatorEvidence.microphones===0),'announcing an incoming signal starts no microphone or call at '+width);
  await f.page.evaluate(call=>{
   const row=document.createElement('article');row.className='message assistant';const body=document.createElement('div');body.className='message-body';row.append(body);document.getElementById('chatThread').append(row);
   VP3PhoneWorkspaceV1.bindMessage(row,{kind:'voicemail',call_id:call,voicemail_id:'job-4'});
  },call);
  const chatVoicemail=f.page.locator('#chatThread .vp3-phone-voicemail');await chatVoicemail.waitFor();
  check(await chatVoicemail.locator('audio').count()===1,'native voicemail card reaches Chat at '+width);
  check(await chatVoicemail.evaluate(el=>el.getBoundingClientRect().right<=innerWidth),'native voicemail Chat card fits '+width);
  const read={conversation_id:10,user_message_id:61,assistant_message_id:62,answer:'Here is the voicemail transcript: Call me tomorrow.',phone_tracking_context:{owner_user_id:1,agent_id:2,conversation_id:10},operator_voicemail_readout:{voicemail_id:'job-4',source_message_id:42,read_aloud:true,audio_url:''}};
  await f.page.evaluate(data=>VP3PhoneWorkspaceV1.presentVoicemailReadout(data),read);
  check(await f.page.evaluate(()=>operatorEvidence.speech.length===2&&operatorEvidence.speech[1].text.includes('Call me tomorrow')),'explicit native YES readout uses the exact transcript at '+width);
  await f.page.evaluate(data=>VP3PhoneWorkspaceV1.presentVoicemailReadout({...data,phone_tracking_context:{...data.phone_tracking_context,owner_user_id:2}}),read);
  check(await f.page.evaluate(()=>operatorEvidence.speech.length===2),'foreign owner readout cannot speak at '+width);
  await f.page.evaluate(data=>VP3PhoneWorkspaceV1.presentVoicemailReadout({...data,operator_voicemail_readout:{...data.operator_voicemail_readout,read_aloud:false,audio_url:'/api/phone-recording-audio-v1.php?id=job-4'}}),read);
  check(await f.page.evaluate(()=>operatorEvidence.playbacks===1),'YES without a transcript plays only the exact same-origin voicemail recording at '+width);
  await f.page.evaluate(data=>VP3PhoneWorkspaceV1.presentVoicemailReadout({...data,operator_voicemail_readout:{...data.operator_voicemail_readout,read_aloud:false,audio_url:'https://untrusted.test/recording'}}),read);
  check(await f.page.evaluate(()=>operatorEvidence.playbacks===1),'an arbitrary recording URL cannot be played at '+width);
  await f.page.evaluate(()=>{window.operatorCid=11;VP3PhoneWorkspaceV1.contextChanged({agent_id:2,conversation_id:11,ready:true});});
  check(await f.page.evaluate(()=>operatorEvidence.pauses>0),'changing Chat stops private voicemail playback at '+width);
  await f.close();
 }
 {
  const f=await fixture(390,{voiceEnabled:false});await f.refresh();
  check(f.requests.every(r=>r.action!=='operator_signal_claim')&&await f.page.evaluate(()=>operatorEvidence.speech.length===0),'Agent Voice off leaves cards available without claiming a spoken announcement');await f.close();
 }
 {
  const f=await fixture(390,{holdSpeech:true});await f.refresh();await f.page.waitForFunction(()=>operatorEvidence.speech.length===1);
  await f.page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-voice',{detail:{enabled:false}})));
  await f.page.waitForFunction(()=>operatorEvidence.speech.length===1);
  for(let i=0;i<3;i++)await f.refresh();
  check(f.requests.some(r=>r.action==='operator_signal_ack'&&r.spoken===false),'interrupted speech is acknowledged as deferred rather than completed');
  check(await f.page.evaluate(()=>operatorEvidence.microphones===0),'voice interruption never starts listening or a phone call');await f.close();
 }
 console.log('OPERATOR_PHONE_SIGNALS_BROWSER_V1=PASS '+checks+' checks');
}finally{await browser.close();}
