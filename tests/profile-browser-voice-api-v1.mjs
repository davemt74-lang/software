import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import crypto from 'node:crypto';
import {spawn,spawnSync} from 'node:child_process';

const tmp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-profile-voice-api-'));
const root=process.cwd(),php=process.env.VP3_PHP_BINARY||'php',config=path.join(tmp,'fixture.json'),log=path.join(tmp,'inference.log');
const invoke=(action,...args)=>{const p=spawnSync(php,[path.resolve('tests/fixtures/profile-browser-phone-api-v1.php'),action,config,...args],{encoding:'utf8'});assert.equal(p.status,0,p.stderr||p.stdout);return p.stdout;};
const driver=invoke('init');invoke('voice_mode');
fs.mkdirSync(path.join(tmp,'includes'));fs.mkdirSync(path.join(tmp,'api'));
for(const name of fs.readdirSync('includes'))if(name!=='bootstrap.php')fs.symlinkSync(path.resolve('includes',name),path.join(tmp,'includes',name));
for(const name of ['profile-phone-browser-v1.php','phone-browser-voice-v1.php','phone-browser-status-v1.php','phone-voice-turn-v140.php'])fs.copyFileSync('api/'+name,path.join(tmp,'api',name));
fs.writeFileSync(path.join(tmp,'includes/bootstrap.php'),`<?php require ${JSON.stringify(path.resolve('tests/fixtures/profile-browser-voice-api-bootstrap-v1.php'))};`);
fs.writeFileSync(path.join(tmp,'boot.php'),`<?php require __DIR__.'/includes/bootstrap.php'; header('Content-Type: application/json'); $ctx=vp3_profile_agent_public_context_v110(db(),profile_by_username(db(),'fixture-owner'),current_user()); echo json_encode(['token'=>profile_chat_token(1),'namespace'=>hash('sha256','profile-widget-v1|'.$ctx['conversation_authority']['credential_hash'])],JSON_THROW_ON_ERROR);`);
const reservation=net.createServer();await new Promise(r=>reservation.listen(0,'127.0.0.1',r));const port=reservation.address().port;await new Promise(r=>reservation.close(r));
const child=spawn(php,['-d','display_errors=0','-S',`127.0.0.1:${port}`,'-t',tmp],{env:{...process.env,VP3_PA3_ROOT:root,VP3_PA3_CONFIG:config,VP3_PA3_INFERENCE_LOG:log},stdio:['ignore','ignore','pipe']});
const base=`http://127.0.0.1:${port}`,account='AC'+'a'.repeat(32);let logs='',checks=0;child.stderr.on('data',v=>logs+=v);
const check=(ok,label)=>{assert.ok(ok,label+'\n'+logs.slice(-1400));checks++;console.log('PASS '+label);};
const cookie=`PHPSESSID=voicefixture; sf_profile_visitor=${'b'.repeat(64)}; sf_profile_conversation=${'b'.repeat(64)}`;
const headers={'Content-Type':'application/json','X-Fixture-User':'2',Cookie:cookie};
const state=()=>JSON.parse(invoke('voice_state'));
const calls=()=>fs.existsSync(log)?fs.readFileSync(log,'utf8').trim().split('\n').filter(Boolean):[];
const sign=(url,form)=>{let text=url;for(const key of Object.keys(form).sort())text+=key+form[key];return crypto.createHmac('sha1','profile-phone-carrier-fixture').update(text).digest('base64');};
async function carrier(endpoint,form,options={}){
  const url='https://cloud.example/api/'+endpoint;
  const r=await fetch(base+'/api/'+endpoint,{method:options.method||'POST',headers:{'Content-Type':options.type||'application/x-www-form-urlencoded','X-Twilio-Signature':options.signature??sign(url,form),'X-Fixture-User':'3'},...((options.method||'POST')==='POST'?{body:options.body??new URLSearchParams(form)}:{})});
  return {status:r.status,text:await r.text(),headers:r.headers};
}
let boot;
async function start(seed){
  const fields={username:'fixture-owner',profile_token:boot.token,conversation_namespace:boot.namespace,client_request_id:crypto.createHash('md5').update(seed).digest('hex'),conversation_id:0,action:'prepare'};
  const response=await fetch(base+'/api/profile-phone-browser-v1.php',{method:'POST',headers,body:JSON.stringify(fields)});const prepared=await response.json();assert.equal(response.status,200,JSON.stringify(prepared));
  const claims=JSON.parse(Buffer.from(prepared.token.split('.')[1],'base64url'));
  const form={AccountSid:account,CallSid:'CA'+crypto.createHash('md5').update('sid-'+seed).digest('hex'),From:'client:'+claims.grants.identity,profile_call_intent:prepared.connect_params.profile_call_intent,CallStatus:'in-progress'};
  const routed=await carrier('phone-browser-voice-v1.php',form);check(routed.status===200&&routed.text.includes('Fixture Public Guide')&&!routed.text.includes('Other Guide'),'actual signed browser routing speaks the selected Profile identity');
  return {prepared,form,fields};
}
try{
  let ready=false;for(let i=0;i<80;i++){try{const r=await fetch(base+'/boot.php',{headers});if(r.status===200){boot=await r.json();ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,25));}assert.ok(ready,logs);
  const f=await start('answered');const question={AccountSid:account,CallSid:f.form.CallSid,SpeechResult:'What are the public hours?'};const endpoint='phone-voice-turn-v140.php?step=1';
  const before=JSON.stringify(state());
  for(const [patch,status,label] of [[{method:'GET'},405,'GET cannot admit a voice turn'],[{type:'application/json'},415,'JSON cannot impersonate a carrier form'],[{signature:'forged'},403,'forged carrier signatures cannot admit a question'],[{signature:sign('https://cloud.example/api/phone-voice-turn-v140.php?step=2',question)},403,'signature must cover the exact step URL'],[{body:'x'.repeat(12001)},413,'oversize carrier body is bounded before admission']]){const r=await carrier(endpoint,question,patch);check(r.status===status,label);}
  for(const step of ['0','9','01','1%20','1&step[]=2']){const r=await carrier('phone-voice-turn-v140.php?step='+step,question);check(r.status===422,'invalid step '+step+' cannot use an accepted call');}
  const foreign={...question,CallSid:'CA'+'f'.repeat(32)};let r=await carrier(endpoint,foreign);check(r.status===403,'signed unrelated call SID cannot borrow Profile authority');
  const accountChanged={...question,AccountSid:'AC'+'f'.repeat(32)};r=await carrier(endpoint,accountChanged);check(r.status===403,'signed wrong carrier account cannot borrow the receipt');
  check(before===JSON.stringify(state())&&calls().length===0,'all denied carrier inputs leave Profile turns, messages, requests and billing attempts unchanged');
  r=await carrier(endpoint,question);check(r.status===200&&r.text.includes('PA3 approved public answer')&&r.text.includes('?step=2')&&r.headers.get('cache-control').includes('no-store'),'actual speech endpoint returns the authorized answer and bounded next step');
  let saved=state();const map=saved.profile_browser_voice_turns_v1[0];
  check(map.state==='answered'&&saved.agent_workflow_receipts.length===1&&saved.profile_agent_messages.find(m=>Number(m.id)===Number(map.visitor_message_id))?.sender_user_id===2,'actual anonymous carrier request retains original member identity and canonical receipt');
  check(calls().length===1&&JSON.parse(calls()[0]).scope==='profile_agent','actual HTTP voice dispatch uses one Profile inference attempt');
  const repeated=await carrier(endpoint,question);check(repeated.status===200&&repeated.text===r.text&&calls().length===1&&state().profile_browser_voice_turns_v1.length===1,'actual duplicate HTTP callback never repeats inference or storage');
  r=await carrier(endpoint,{...question,SpeechResult:'Different replay'});check(r.status===403&&calls().length===1,'signed changed same-step retry is rejected');
  r=await carrier('phone-voice-turn-v140.php?step=3',{...question,SpeechResult:'Future step'});check(r.status===403&&calls().length===1,'signed future step is rejected');
  r=await carrier(endpoint,{...question,SpeechResult:''});check(r.status===403&&calls().length===1,'late timeout cannot reroute an already answered step to voicemail');
  invoke('knowledge_revoke');r=await carrier(endpoint,question);check(r.status===403&&!r.text.includes('PA3 approved public answer')&&calls().length===1,'current Knowledge permission revocation blocks a paid answer replay over HTTP');
  await carrier('phone-browser-status-v1.php',{AccountSid:account,CallSid:f.form.CallSid,CallStatus:'completed',CallDuration:'8'});
  invoke('response_mode','user_responses');const manual=await start('user-responses');
  r=await carrier(endpoint,{AccountSid:account,CallSid:manual.form.CallSid,SpeechResult:'Can you confirm a private appointment?'});
  saved=state();const request=saved.profile_agent_owner_requests_v1.find(x=>Number(x.conversation_id)===manual.prepared.conversation_id);
  check(r.status===200&&r.text.includes('Submitted to Fixture Owner. Waiting for a response.')&&request?.status==='waiting'&&request.reason==='user_responses'&&calls().length===1,'actual User responses callback saves its request and speaks the canonical waiting receipt with no inference');
  const waitingXml=r.text,waitingQuestion={AccountSid:account,CallSid:manual.form.CallSid,SpeechResult:'Can you confirm a private appointment?'};
  r=await carrier(endpoint,waitingQuestion);
  check(r.status===200&&r.text===waitingXml&&calls().length===1&&state().profile_agent_owner_requests_v1.length===1,'lost HTTP waiting-receipt acknowledgment recovers the identical spoken receipt without duplicate work');
  r=await carrier(endpoint,{...waitingQuestion,SpeechResult:'An altered closing question'});
  check(r.status===403&&calls().length===1&&state().profile_agent_owner_requests_v1.length===1,'altered final submitted speech cannot replay the receipt or create another owner request');
  r=await carrier('phone-voice-turn-v140.php?step=2',{...waitingQuestion,SpeechResult:'Another question'});
  check(r.status===403&&calls().length===1,'a submitted closing call accepts exact retry only and cannot bill a later question');
  const poll=await fetch(base+'/api/profile-phone-browser-v1.php?'+new URLSearchParams({...manual.fields,action:'state'}),{headers});const publicResult=await poll.text();
  check(poll.status===200&&!/provider_call_sid|credential_hash|session_fingerprint|transcript_url|report_url|recording_refs|PRIVATE_CHAT_SECRET/.test(publicResult),'public browser polling cannot expose carrier authority or private Phone artifacts');
  await carrier('phone-browser-status-v1.php',{AccountSid:account,CallSid:manual.form.CallSid,CallStatus:'completed',CallDuration:'5'});
  check(state().profile_browser_phone_events_v1.filter(e=>e.event_kind==='connected').length===2&&state().profile_browser_phone_events_v1.filter(e=>e.event_kind==='owner_answered').length===0,'HTTP reports record connected evidence without claiming the owner answered Agent-routed calls');
  r=await carrier(endpoint,waitingQuestion);check(r.status===403&&!r.text.includes('Waiting for a response.'),'verified parent termination rejects even the exact closing-receipt HTTP retry');
  invoke('response_mode','automated');const final=await start('final-answer');let lastXml='';
  for(let step=1;step<=8;step++){r=await carrier('phone-voice-turn-v140.php?step='+step,{AccountSid:account,CallSid:final.form.CallSid,SpeechResult:'Public greeting question '+step});assert.equal(r.status,200,r.text);lastXml=r.text;}
  check(lastXml.includes('PA3 approved public answer')&&lastXml.includes('<Hangup')&&!lastXml.includes('step=9')&&calls().length===9,'actual eighth voice answer emits Hangup after eight exact model attempts');
  const lastQuestion={AccountSid:account,CallSid:final.form.CallSid,SpeechResult:'Public greeting question 8'};
  r=await carrier('phone-voice-turn-v140.php?step=8',lastQuestion);
  check(r.status===200&&r.text===lastXml&&calls().length===9,'lost final-answer HTTP acknowledgment replays identical authorized TwiML without another model attempt');
  r=await carrier('phone-voice-turn-v140.php?step=8',{...lastQuestion,SpeechResult:'An altered final question'});
  check(r.status===403&&calls().length===9,'altered final-answer speech cannot borrow the saved eighth answer over HTTP');
  r=await carrier('phone-voice-turn-v140.php?step=9',{...lastQuestion,SpeechResult:'A ninth question'});
  check(r.status===422&&calls().length===9&&state().profile_browser_voice_turns_v1.filter(t=>t.call_id===final.prepared.call.id).length===8,'an actual closing call rejects step nine without another voice turn or model attempt');
  await carrier('phone-browser-status-v1.php',{AccountSid:account,CallSid:final.form.CallSid,CallStatus:'completed',CallDuration:'20'});
  r=await carrier('phone-voice-turn-v140.php?step=8',lastQuestion);check(r.status===403&&calls().length===9,'actual terminal event fences the final HTTP answer replay');
  check(!/PHP (Warning|Fatal)|Uncaught|Fatal error/.test(logs),'all actual Profile voice callback requests complete without runtime diagnostics');
  console.log(`PROFILE_BROWSER_VOICE_API_V1=PASS (${checks} checks; ${driver})`);
}finally{
  child.kill('SIGTERM');await new Promise(resolve=>child.once('exit',resolve));invoke('cleanup');fs.rmSync(tmp,{recursive:true,force:true});
}
