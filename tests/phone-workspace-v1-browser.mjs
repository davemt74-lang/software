import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import path from 'node:path';
import {createRequire} from 'node:module';
import {createHash} from 'node:crypto';
const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const root=process.cwd(),source=await fs.readFile(path.join(root,'phone-workspace-v1.js'),'utf8'),css=await fs.readFile(path.join(root,'phone-workspace-v1.css'),'utf8');
const appSource=await fs.readFile(path.join(root,'specialist-app-shell-v1.js'),'utf8');
const appStyle=await fs.readFile(path.join(root,'specialist-app-shell-v1.css'),'utf8');
const captureSource=await fs.readFile(path.join(root,'phone-operator-capture-v1.js'),'utf8');
const mixerSource=await fs.readFile(path.join(root,'phone-operator-voice-mixer-v1.js'),'utf8');
const participationSource=await fs.readFile(path.join(root,'phone-operator-participation-v1.js'),'utf8');
const continuitySource=await fs.readFile(path.join(root,'phone-call-continuity-v1.js'),'utf8');
const shellStyles=new Map(await Promise.all(['chat.css','chat-header-ui.css','stonefellow-ui.css'].map(async file=>['/'+file,await fs.readFile(path.join(root,file),'utf8')])));
const fixtureHead='<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>*,*::before,*::after{box-sizing:border-box}body{margin:0}</style><link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/chat-header-ui.css"><link rel="stylesheet" href="/phone-workspace-v1.css">';
const headerShell=button=>'<header class="chat-topbar member-header"><div class="chat-topbar-title"><strong>Agent Chat</strong></div><div class="chat-topbar-actions member-header-actions"><div class="chat-top-menu">'+button+'</div></div></header>';
const actualState=process.env.PHONE_WORKSPACE_STATE_FIXTURE?JSON.parse(await fs.readFile(process.env.PHONE_WORKSPACE_STATE_FIXTURE,'utf8')):null;
const actualUi=process.env.PHONE_WORKSPACE_UI_FIXTURE?JSON.parse(await fs.readFile(process.env.PHONE_WORKSPACE_UI_FIXTURE,'utf8')):null;
const incomingId='a'.repeat(32),outgoingId='b'.repeat(32);
const fixture=()=>({numbers:[{id:1,phone_e164:'+16025550111',agent_id:2,agent_name:'Fixture agent',voice_enabled:true,browser_enabled:true,recording_enabled:true}],selected_number_id:1,readiness:{ready:true,reason:''},contacts:[{id:7,name:'Fixture contact <img src=x onerror=alert(1)>',phone_e164:'+16025550222',favorite:false}],favorites:[],calls:[],voicemails:[{id:'legacy-41',call_id:'legacy_41',peer_e164:'+16025550222',audio_url:'/api/fixture-audio',transcript:'Fixture transcript <script>unsafe()</script>',report_url:'/fixture-report',read:false,created_at:'2026-11-23T12:00:00Z'},{id:'job-42',call_id:'legacy_42',peer_e164:'+16025550333',audio_url:'javascript:unsafe()',transcript:'Other fixture voicemail',transcript_url:null,report_url:'https://untrusted.invalid/private',read:true,created_at:'2026-11-23T11:00:00Z'}],active_call:null,post_call_policy:{enabled:false,retain_audio:false,transcribe:false,analyze:false,model_route:'account_cloud',modules:['basic','qa','actions','decisions','followup']}});
const sdk=`(()=>{
 const m=window.phoneFixture={devices:[],calls:[],connects:[],accepts:0,rejects:0,stops:0,claims:0,releases:0,updates:0,denied:false,holdRegister:false,holdConnect:false};
 class Call{
 constructor(id,from='+16025550444',incoming=false){this.events={};this.customParameters=new Map([['phone_call_id',id]]);this.parameters={From:from};this.state=incoming?'pending':'open';this.muted=false;const track={readyState:'live',stop(){if(this.readyState!=='ended'){this.readyState='ended';m.stops++;}}};this.stream={getTracks:()=>[track]};m.calls.push(this);}
 on(n,f){(this.events[n]??=[]).push(f);return this;}emit(n,...args){for(const f of this.events[n]||[])f(...args);}status(){return this.state;}getLocalStream(){return this.stream;}isMuted(){return this.muted;}mute(v){this.muted=v;}
 accept(){m.accepts++;this.state='open';this.emit('accept',this);}reject(){m.rejects++;this.state='closed';this.emit('reject');}disconnect(){this.state='closed';this.emit('disconnect');}
 }
 class Device{
 constructor(token,options){this.events={};this.token=token;this.options=options;this.destroyed=false;this.audio={addProcessor:async(processor,remote)=>{if(remote||this.processor)throw Error('Wrong fixture processor');this.processor=processor;}};m.devices.push(this);}
 on(n,f){(this.events[n]??=[]).push(f);return this;}emit(n,...args){for(const f of this.events[n]||[])f(...args);}
 async register(){if(m.holdRegister)await new Promise(resolve=>m.releaseRegister=resolve);this.emit('registered');}
 async connect(options){m.connects.push(options);const call=new Call('${outgoingId}');if(this.processor){const ctx=this.processor.context,raw=ctx.createMediaStreamDestination(),remote=ctx.createMediaStreamDestination(),a=ctx.createOscillator(),b=ctx.createOscillator(),ga=ctx.createGain(),gb=ctx.createGain();a.frequency.value=220;b.frequency.value=440;ga.gain.value=.1;gb.gain.value=.05;a.connect(ga);ga.connect(raw);b.connect(gb);gb.connect(remote);a.start();b.start();call.stream=await this.processor.createProcessedStream(raw.stream);call.getRemoteStream=()=>remote.stream;m.voiceFixture={raw:raw.stream,remote:remote.stream,rawSink:raw,remoteSink:remote,output:call.stream,processor:this.processor,a,b};}if(m.holdConnect)await new Promise(resolve=>m.releaseConnect=()=>resolve());return call;}
 updateToken(token){this.token=token;m.updates++;}disconnectAll(){}destroy(){this.destroyed=true;}
 }
 window.Twilio={Device};m.incoming=()=>{const call=new Call('${incomingId}','+16025550444',true);m.devices.at(-1).emit('incoming',call);return call;};
 window.StonefellowVoiceLeaseV122={acquireCapture(){if(m.denied)return null;m.claims++;let live=true;const streams=new Set();return {isCurrent:()=>live,ownStream:s=>{if(!live){s.getTracks().forEach(t=>t.stop());return false;}streams.add(s);return true;},release(){if(!live)return;live=false;m.releases++;for(const s of streams)s.getTracks().forEach(t=>t.stop());}};}};
})();`;
const integrity='sha384-'+createHash('sha384').update(sdk).digest('base64');
const actualSdk=await fs.readFile(path.join(root,'assets/twilio-voice-2.18.5.min.js'));
const actualIntegrity='sha384-LUG7DmzDPWNKRYoqyGpV4d/IByMLiya/oUhMSc/4/6hi0wbzO/8PffM4lzeFEYS8';
assert.equal('sha384-'+createHash('sha384').update(actualSdk).digest('base64'),actualIntegrity,'The actual shipped SDK bytes match their pinned integrity');
const emptyOwnerPhone=()=>({phone_e164:'',phone_revision:0,revision:0,updates_requested:false,hello_requested:false,last_test:null,execution_enabled:false});
let ownerPhone=emptyOwnerPhone();
const lessonFixture=()=>({available:true,eligible:true,suggestions:['Which day?'],lesson:{revision:0,saved:false,goals:[],worked:'',change:'',used:''},
  totals:{achieved:2,partial:1,missed:0,unknown:1},calls:3,open:[{text:'Confirm the date',status:'partial',created_epoch:1751100000}],
  latest:{change:'Ask about the truck <img src=x>',worked:'Give two dates',created_epoch:1751100000},
  strategies:[{title:'Ask early',approach:'Ask before noon',strategy_id:'method',revision:1,version:'method:1',uses:3,rated:2,wins:2}],suggested_version:'method:1'});
const trialFixture=state=>({state,token:'token-'+state,goal:'Who will attend?',instruction:'Ask early <img src=x>',reason:'missed',
  before:{rated:3,achieved:1,missed:2,partial:0},after:{rated:2,achieved:1,missed:0,partial:1},version:'trial-a'});
let learning;
let contactDetail=null,contactSchedules=[],contactHistory=[],briefGate=null,briefAgenda=null;
let heldState=null;
let state=fixture(),authorized=true,apiCalls=[],apiMethods=[],stateFailure=null,tokenGate=null,tokenStarted=false,contactGate=null,contactStarted=false,scriptLoads=0,captionCalls=[],captionStartGate=null;
const wav=Buffer.alloc(44+16000*2*4);wav.write('RIFF',0);wav.writeUInt32LE(wav.length-8,4);wav.write('WAVEfmt ',8);wav.writeUInt32LE(16,16);wav.writeUInt16LE(1,20);wav.writeUInt16LE(1,22);wav.writeUInt32LE(16000,24);wav.writeUInt32LE(32000,28);wav.writeUInt16LE(2,32);wav.writeUInt16LE(16,34);wav.write('data',36);wav.writeUInt32LE(wav.length-44,40);
const server=http.createServer((req,res)=>{
 const url=new URL(req.url,'http://fixture');
 if(url.pathname==='/phone-call-continuity-v1.js'){res.setHeader('Content-Type','text/javascript');return res.end(continuitySource);}
 if(url.pathname==='/phone-operator-voice-mixer-v1.js'){res.setHeader('Content-Type','text/javascript');return res.end(mixerSource);}
 if(url.pathname==='/phone-operator-participation-v1.js'){res.setHeader('Content-Type','text/javascript');return res.end(participationSource);}
 if(url.pathname==='/phone-operator-capture-v1.js'){res.setHeader('Content-Type','text/javascript');return res.end(captureSource);}
 if(url.pathname==='/specialist-app-shell-v1.js'){res.setHeader('Content-Type','text/javascript');return res.end(appSource);}
 if(url.pathname==='/specialist-app-shell-v1.css'){res.setHeader('Content-Type','text/css');return res.end(appStyle);}
 if(url.pathname==='/phone-workspace-v1.js'){res.setHeader('Content-Type','text/javascript');return res.end(source);}
 if(url.pathname==='/phone-workspace-v1.css'){res.setHeader('Content-Type','text/css');return res.end(css);}
 if(shellStyles.has(url.pathname)){res.setHeader('Content-Type','text/css');return res.end(shellStyles.get(url.pathname));}
 if(url.pathname==='/assets/twilio-voice-2.18.5.min.js'){res.setHeader('Content-Type','text/javascript');if(url.searchParams.has('actual'))return res.end(actualSdk);scriptLoads++;return res.end(sdk);}
 if(url.pathname==='/sdk-smoke'){res.setHeader('Content-Type','text/html');return res.end('<!doctype html><meta charset="utf-8"><script src="/assets/twilio-voice-2.18.5.min.js?actual=1" integrity="'+actualIntegrity+'" crossorigin="anonymous"></script>');}
 if(url.pathname==='/api/fixture-audio'){res.setHeader('Content-Type','audio/wav');return res.end(wav);}
 if(url.pathname==='/api/phone-operator-live-v1.php'){
  let body='';req.on('data',chunk=>body+=chunk);req.on('end',async()=>{
   const input=JSON.parse(body);res.setHeader('Content-Type','application/json');
   assert.equal(req.method,'POST');assert.equal(input.csrf_token,'fixture-csrf');assert.equal(input.call_id,outgoingId);
   assert.equal(input.agent_id,2);assert.equal(input.conversation_id,10);
   captionCalls.push({action:input.action,agent_id:input.agent_id,conversation_id:input.conversation_id,seq:input.seq,consent_attested:input.consent_attested,capture_mode:input.capture_mode,suggestions_attested:input.suggestions_attested,bytes:input.pcm?Buffer.from(input.pcm,'base64').length:0,localBytes:input.local_pcm?Buffer.from(input.local_pcm,'base64').length:0,receiptCount:input.receipts?.length||0,voice_consent_attested:input.voice_consent_attested,source_seq:input.source_seq,session_seconds:input.session_seconds,max_decisions:input.max_decisions,max_responses:input.max_responses,enabled:input.enabled,send_to_phone:input.send_to_phone,visual_suggestions:input.visual_suggestions,apps_enabled:input.apps_enabled,app_phone_enabled:input.app_phone_enabled});
   const token='f'.repeat(64);let result={};
   if(input.action==='start'){
    if(captionStartGate){captionStartGate.seen=true;await captionStartGate.promise;}
    assert.equal(input.consent_attested,true);state.operator_live.state='authorized';state.operator_live.fixtureMode=input.capture_mode||'remote';state.operator_live.fixtureAssist=input.suggestions_attested===true;
    const seconds=input.session_seconds??(state.operator_live.fixtureMode==='both'?60:120);state.operator_live.fixtureExpires=Math.floor(Date.now()/1000)+seconds;
    result={call_id:outgoingId,token,expires_epoch:state.operator_live.fixtureExpires,chunk_seconds:4,execution:'captions_only'};
    if(state.operator_live.fixtureMode==='both'||state.operator_live.fixtureAssist)Object.assign(result,{capture_mode:state.operator_live.fixtureMode,suggestions_enabled:state.operator_live.fixtureAssist});
    if(state.operator_live.controls_available)Object.assign(result,{session_seconds:seconds,audio_limit_seconds:seconds*(state.operator_live.fixtureMode==='both'?2:1),max_sequences:Math.floor(seconds/4),audio_seconds_remaining:seconds*(state.operator_live.fixtureMode==='both'?2:1)});
   }
   else if(input.action==='chunk'){
    assert.equal(input.token,token);assert.equal(Buffer.from(input.pcm,'base64').length,128000);
    result={call_id:outgoingId,seq:input.seq,speaker:'remote_audio',text:state.operator_live.fixtureConversation?'Agent, which day works?':'Fixture caller <script>words</script> I will send $50 tomorrow.'};
    if(state.operator_live.fixtureCoach)result.text=input.seq===1?'I can deliver next week.':'Have a great day.';
    if(state.operator_live.controls_available)result.audio_seconds_remaining=120*(state.operator_live.fixtureMode==='both'?2:1)-input.seq*(state.operator_live.fixtureMode==='both'?8:4);
    if(state.operator_live.fixtureMode==='both'){assert.equal(Buffer.from(input.local_pcm,'base64').length,128000);result.local_text='Fixture owner words';}
    else assert.equal(input.local_pcm,undefined);
    if(state.operator_live.fixtureAssist)result.receipts=[{seq:input.seq,speaker:'remote_audio',text:result.text,proof:'a'.repeat(64)},...(result.local_text?[{seq:input.seq,speaker:'local_audio',text:result.local_text,proof:'b'.repeat(64)}]:[])];
   }
   else if(input.action==='suggest'){
    assert.equal(input.token,token);assert.equal(state.operator_live.fixtureAssist,true);
    if(input.coach){
      assert.deepEqual(input.coach,{token:'bound',goal:'delivery',method:'trial-v1'});
      assert.equal(input.receipts[0].speaker,'remote_audio');
      const seq=input.receipts.at(-1).seq;
      result={call_id:outgoingId,based_on_seq:seq,prior_call_count:1,speech_enabled:false,suggestion:'What day can we expect delivery?',coaching:{seq,goal:'delivery',proof:'f'.repeat(64)}};
    }else{
    assert.ok(input.receipts.some(r=>r.speaker==='remote_audio')&&input.receipts.some(r=>r.speaker==='local_audio'));
    result={call_id:outgoingId,based_on_seq:input.receipts.at(-1).seq,suggestion:'Ask which detail matters most.',prior_call_count:2,speech_enabled:false,speech_proof:'d'.repeat(64)};
    }
   }
   else if(input.action==='voice_prepare'){
    assert.equal(input.token,token);assert.equal(input.proof,'d'.repeat(64));
    const automatic=Boolean(input.participation_token);
    assert.equal(input.voice_consent_attested,!automatic);assert.equal(input.suggestion,automatic?'Which day works for you?':'Ask which detail matters most.');
    const samples=96000,pcm=Buffer.alloc(samples*2);for(let i=0;i<samples;i++)pcm.writeInt16LE(Math.round(10000*Math.sin(i*2*Math.PI*1000/16000)),i*2);
    result={call_id:outgoingId,source_seq:input.source_seq,turn_token:'e'.repeat(64),script:(automatic?'This is the VP3 AI assistant. ':"This is the VP3 AI assistant, relaying the owner's approved response. ")+input.suggestion,pcm:pcm.toString('base64'),samples,sample_rate:16000,expires_epoch:Math.floor(Date.now()/1000)+15,state:'ready'};
   }
   else if(input.action==='voice_claim'){assert.equal(input.token,token);assert.equal(input.turn_token,'e'.repeat(64));result={call_id:outgoingId,source_seq:input.source_seq,state:'playing',samples:96000,start_by_epoch:Math.floor(Date.now()/1000)+2,expires_epoch:Math.floor(Date.now()/1000)+9};}
   else if(input.action==='voice_finish'){result={call_id:outgoingId,source_seq:input.source_seq,state:'closed'};}
   else if(input.action==='participation_start'){
    assert.equal(input.token,token);assert.equal(input.consent_attested,true);state.operator_live.fixtureConversation=true;state.operator_live.participation_state='active';
    state.operator_live.fixtureDecisions=input.max_decisions??4;state.operator_live.fixtureResponses=input.max_responses??2;state.operator_live.fixtureRevision=0;
    result={call_id:outgoingId,participation_token:'1'.repeat(64),mode:input.mode,state:'listening',max_decisions:state.operator_live.fixtureDecisions,max_responses:state.operator_live.fixtureResponses,decisions_used:0,responses_used:0,minimum_gap:8,expires_epoch:state.operator_live.fixtureExpires};
    if(state.operator_live.controls_available)Object.assign(result,{control_revision:0,hour_decisions_remaining:8,hour_responses_remaining:8});
   }
   else if(input.action==='image_notice'){result={call_id:outgoingId,state:'wait'};}
   else if(['images_status','images_save'].includes(input.action)){
    assert.equal(input.token,token);assert.equal(input.participation_token,'1'.repeat(64));
    state.operator_live.fixtureImages??={revision:0,enabled:false,send_to_phone:false,phone_available:true,visuals_available:true,visual_suggestions:false,apps_enabled:false,app_phone_enabled:false};
    const images=state.operator_live.fixtureImages;
    if(input.action==='images_save'){assert.equal(input.expected_revision,images.revision);assert.equal(typeof input.enabled,'boolean');assert.equal(typeof input.send_to_phone,'boolean');images.revision++;images.enabled=input.enabled;images.send_to_phone=input.send_to_phone;for(const key of ['visual_suggestions','apps_enabled','app_phone_enabled']){assert.equal(typeof input[key],'boolean');images[key]=input[key];}}
    result={call_id:outgoingId,...images};
   }
   else if(input.action==='participation_decide'){
    assert.equal(input.token,token);assert.equal(input.participation_token,'1'.repeat(64));
    result={call_id:outgoingId,based_on_seq:input.receipts.at(-1).seq,state:'speak',text:'Which day works for you?',proof:'d'.repeat(64)};
   }
   else if(input.action==='participation_stop'){
    assert.equal(input.token,token);assert.equal(input.participation_token,'1'.repeat(64));state.operator_live.participation_state='closed';result={call_id:outgoingId,stopped:true};
   }
   else if(['participation_pause','participation_resume'].includes(input.action)){
    assert.equal(input.participation_token,'1'.repeat(64));assert.equal(input.expected_revision,state.operator_live.fixtureRevision);
    const paused=input.action==='participation_pause';state.operator_live.participation_state=paused?'paused':'active';
    const decisions=captionCalls.filter(c=>c.action==='participation_decide').length,responses=captionCalls.filter(c=>c.action==='voice_prepare').length;
    result={call_id:outgoingId,state:paused?'paused':'listening',control_revision:++state.operator_live.fixtureRevision,expires_epoch:state.operator_live.fixtureExpires,
      max_decisions:state.operator_live.fixtureDecisions,max_responses:state.operator_live.fixtureResponses,decisions_used:decisions,responses_used:responses,
      hour_decisions_remaining:8-decisions,hour_responses_remaining:8-responses,resume_seq:Math.max(0,...captionCalls.map(c=>c.seq||0))};
   }
   else if(input.action==='stop'){assert.equal(input.token,token);state.operator_live.state='closed';state.operator_live.eligible=false;result={call_id:outgoingId,stopped:true};}
   else{res.statusCode=422;return res.end(JSON.stringify({ok:false}));}
   res.end(JSON.stringify({ok:true,...result}));
  });return;
 }
 if(url.pathname==='/api/phone-workspace-v1.php'){
  let body='';req.on('data',c=>body+=c);req.on('end',async()=>{
   const values=req.method==='POST'?JSON.parse(body):Object.fromEntries(url.searchParams);apiCalls.push(values);apiMethods.push({action:values.action,method:req.method});res.setHeader('Content-Type','application/json');
   if(!authorized){res.statusCode=403;return res.end(JSON.stringify({ok:false,error:'Phone access unavailable'}));}
   if(req.method==='POST'&&values.csrf_token!=='fixture-csrf'){res.statusCode=419;return res.end(JSON.stringify({ok:false}));}
   let result={};
   if(values.action==='state'&&stateFailure){res.statusCode=stateFailure.status;return res.end(JSON.stringify({ok:false,error:stateFailure.code,message:stateFailure.message}));}
   if(values.action==='select_number')state.selected_number_id=Number(values.number_id);
   if(values.action==='state'){
    result={state:structuredClone(state)};
    if(heldState){const gate=heldState;heldState=null;gate.started();await gate.wait;}
   }
   if(values.action==='set_browser_calling'){
    assert.equal(typeof values.enabled,'boolean');assert.equal(values.revision,state.browser_calling.revision);
    state.browser_calling={...state.browser_calling,enabled:values.enabled,revision:values.revision+1};
    for(const number of state.numbers)number.browser_enabled=values.enabled;
    state.readiness={ready:values.enabled,reason:values.enabled?'':'Browser calling is off. Turn it on in your user menu.'};
    result={browser_calling:structuredClone(state.browser_calling)};
   }
   if(values.action==='managed_review'){
     assert.equal(req.method,'GET');assert.equal(values.call_id,'6'.repeat(32));
     assert.equal(Number(values.conversation_id),10);assert.equal(Number(values.agent_id),2);
     result={review:{call_id:values.call_id,coverage:'ready',execution_enabled:false,outcome:'completed',duration_seconds:35,
       transcript_url:'/artist-listening.php?session=772',
       report:{text:'Key findings\nFixture report <img src=x onerror=alert(1)>\nActions & follow-ups\nConfirm timing.',review_state:'unreviewed',historical:true},
       followups:[{text:'Confirm timing.',next_step:'Review the source.',review_state:'unreviewed',source_url:'/artist-listening-evidence.php?session=772&plugin=actions&section=items&item=fixture'},
         {text:'Untrusted link',review_state:'accepted',source_url:'https://untrusted.invalid/secret'}],
       continuity:{state:'permission_required',calls:[]}}};
   }
   if(values.action==='operator_objectives_review'){
     assert.equal(req.method,'GET');assert.equal(values.call_id,'7'.repeat(32));assert.equal(Number(values.conversation_id),10);assert.equal(Number(values.agent_id),2);
     result={review:{view:'call_agenda',call_id:values.call_id,coverage:'ready',execution_enabled:false,topics:'Review the launch <img src=x>',transcript_url:'/artist-listening.php?session=773',questions:[
       {key:'a'.repeat(64),question:'Which day works? <img src=x>',state:'answer_suggested',answer:'Friday <script>literal</script>',source_url:'/artist-listening-evidence.php?session=773&plugin=qa&section=answered&item=qa1&page=1'},
       {key:'b'.repeat(64),question:'Who will attend?',state:'open',answer:'',source_url:'/artist-listening-evidence.php?session=773&plugin=qa&section=unanswered&item=qa2&page=1'},
       {key:'c'.repeat(64),question:'Which delivery date?',state:'unverified',answer:'',source_url:'https://untrusted.invalid/private'}],
       continuity:{state:'available',questions:[{question:'Who will attend?',source_url:'/artist-listening-evidence.php?session=770&plugin=qa&section=unanswered&item=old-qa&page=1'}]}}};
   }
   if(values.action==='owner_phone_settings')result={owner_phone:structuredClone(ownerPhone)};
   if(values.action==='save_owner_phone'){
     assert.equal(Number(values.expected_revision),ownerPhone.revision);
     ownerPhone={...emptyOwnerPhone(),phone_e164:values.phone_e164,phone_revision:ownerPhone.phone_revision+1,revision:ownerPhone.revision+1};
     result={owner_phone:structuredClone(ownerPhone)};
   }
   if(values.action==='save_owner_call_preferences'){
     assert.equal(Number(values.expected_revision),ownerPhone.revision);
     Object.assign(ownerPhone,{updates_requested:values.updates_requested,hello_requested:values.hello_requested,revision:ownerPhone.revision+1});
     result={owner_phone:structuredClone(ownerPhone)};
   }
   if(values.action==='prepare_owner_test'){
     assert.equal(values.confirmed,true);assert.equal(values.phone_revision,ownerPhone.phone_revision);assert.equal(Object.hasOwn(values,'to_number'),false);assert.equal(Object.hasOwn(values,'recording_enabled'),false);
     ownerPhone.last_test={call_id:outgoingId,state:'prepared',received:false,can_confirm:false};
     result={call:{id:9,public_id:outgoingId,owner_test:true,peer_e164:ownerPhone.phone_e164,conversation_id:Number(values.conversation_id),agent_id:Number(values.agent_id),state:'prepared'},connect_params:{call_intent:'c'.repeat(64)}};
   }
   if(values.action==='prepare_connected_call'){
     assert.equal(values.confirmed,true);assert.equal(values.device_id,'4'.repeat(32));assert.equal(values.profile_id,'5'.repeat(32));
     assert.equal(values.profile_revision,3);assert.equal(values.phone_revision,1);assert.equal(Number(values.conversation_id),10);
     assert.equal(Object.hasOwn(values,'to_number'),false);assert.equal(Object.hasOwn(values,'recording_enabled'),false);
     result={call:{id:9,public_id:outgoingId,connected_phone:true,peer_e164:'',peer_masked:'Ending in 0135',conversation_id:10,agent_id:2,state:'prepared'},connect_params:{call_intent:'c'.repeat(64)}};
   }
   if(values.action==='confirm_owner_test'){
     assert.equal(values.call_id,outgoingId);assert.equal(values.received,true);ownerPhone.last_test.received=true;ownerPhone.last_test.can_confirm=false;result={owner_phone:structuredClone(ownerPhone)};
   }
   if(values.action==='token'){tokenStarted=true;if(tokenGate)await tokenGate;result={token:'fixture-token-'+String(apiCalls.length).padStart(20,'0'),identity:'fixture-number-1',expires_at:Math.floor(Date.now()/1000)+3600};}
   if(values.action==='operator_decision'){result={decision:values.choice};state.pending_decisions=[];}
   if(values.action==='operator_review'){
     const contact=state.contacts[0],review={summary:'',notes:'',next_step:'',outcome:'unreviewed',revision:0};
     result={contact,contact_id:contact.id,peer:contact.phone_e164,binding:'a'.repeat(64),preference:{style:'warm',guidance:'Morning',revision:1},history:[{summary:'Review the quote',created_epoch:1751100000}],tasks:[],review};
     if(values.mode==='coach')Object.assign(result,{call_id:outgoingId,token:'bound',
       goals:[{key:'delivery',text:'Confirm delivery date'},{key:'price',text:'Confirm price'}],
       methods:[{version:'trial-v1',title:'Approved trial',goal:'delivery',approach:'Ask for a specific day.'}]});
     if(values.mode==='guidance'){
       const g=learning.guidance;
       assert.equal(values.revision,g.revision);
       if(values.decision==='stop')Object.assign(g,{state:'off',method_key:'',revision:g.revision+1});
       else Object.assign(g,{state:'active',revision:g.revision+1,method_key:values.method_key,call_kind:values.call_kind,
         call_limit:values.call_limit,remaining:values.call_limit,pause_phrase:values.pause_phrase});
     }
     if(values.mode==='improvement'){
       const t=learning.improvement,decision=values.decision;
       assert.equal(values.token,t.token);
       if(decision==='skip'||decision==='stop')learning.improvement={state:'idle',has_hidden:true};
       if(decision==='restore')learning.improvement=trialFixture('proposed');
       if(decision==='start')learning.improvement={...t,state:'trying',instruction:values.instruction};
       if(decision==='keep')learning.improvement={...t,state:'kept'};
       learning.improvement.token='token-'+decision;
     }
     if(values.mode==='learn'){
       if(values.improvement_used)Object.assign(learning.improvement,{token:'results',state:'review',can_use:false,confirmed:true,delta:33,after:{rated:3,achieved:2,missed:0,partial:1}});
       learning.lesson={...values,saved:true,revision:values.revision+1};learning.latest.change=values.change;
     }
     if(values.mode==='forget'){learning.lesson={...lessonFixture().lesson,revision:values.revision+1};learning.latest.change='';learning.suggestions=[];}
     if(values.mode==='strategy')learning.strategies.push({title:values.title,approach:values.approach,strategy_id:'new',version:'new:1',revision:1,uses:0,rated:0,wins:0});
     if(values.mode==='remove_strategy')learning.strategies=learning.strategies.filter(s=>s.strategy_id!==values.strategy_id);
     result.learning=values.mode==='load'&&state.calls[0]?.state==='answered'?{...learning,eligible:false}:learning;
     if(values.mode==='save')result={review:{...review,...values,revision:1}};
     if(values.mode==='task')result={receipt:{kind:'task',id:72,repeat:false}};
   }
   if(values.action==='prepare_call')result={call:{id:9,public_id:outgoingId,peer_e164:values.to_number,conversation_id:Number(values.conversation_id),agent_id:Number(values.agent_id),state:'preparing'},connect_params:{call_intent:'c'.repeat(64)}};
   if(values.action==='bind_call')result={call:{id:8,public_id:values.call_id,peer_e164:'+16025550444',conversation_id:Number(values.conversation_id),agent_id:Number(values.agent_id),state:'ringing'}};
   if(values.action==='route_incoming'){
    assert.equal(req.method,'POST');assert.equal(values.call_id,incomingId);
    assert.equal(values.conversation_id,10);assert.equal(values.agent_id,2);assert.equal(values.csrf_token,'fixture-csrf');
    result={call_id:incomingId,destination:values.destination};
   }
   if(values.action==='favorite'){state.contacts[0].favorite=values.favorite;state.favorites=values.favorite?[state.contacts[0]]:[];}
   if(values.action==='save_recording_policy'){state.post_call_policy={enabled:values.enabled,retain_audio:values.retain_audio,transcribe:values.transcribe,analyze:values.analyze,model_route:'account_cloud',modules:values.modules};result={policy:state.post_call_policy};}
   if(['operator_admission_preview','save_operator_consent'].includes(values.action)){
    const p=state.auto_call?.policies.find(item=>item.contact_id===Number(values.contact_id)&&item.number_id===Number(values.number_id));
    assert.ok(p);assert.equal(p.revision,Number(values.expected_revision));
    if(!state.fixtureConsent)state.fixtureConsent={revision:0,state:'not_recorded',purpose:''};
    const consent=state.fixtureConsent;
    if(values.action==='save_operator_consent'){
      assert.equal(values.expected_consent_revision,consent.revision);assert.equal(values.expected_destination,p.destination_e164);assert.equal(values.expected_line,p.line_e164);
      if(values.decision==='attest'){assert.equal(values.recipient_agreement_attested,true);consent.state='owner_attested';consent.purpose=values.purpose;}
      else if(values.decision==='withdraw')consent.state='withdrawn';
      else if(values.decision==='clear')consent.state='cleared';
      consent.revision++;
    }
    const gates=['owner_policy','recipient_review','calling_window','daily_limit','minimum_gap','phone_idle','cloud_calendar','recipient_verification','spend_and_dispatch'].map(id=>({id,status:id==='spend_and_dispatch'?'off':id==='recipient_verification'?'unverified':id==='recipient_review'&&consent.state==='withdrawn'?'blocked':'pass',detail:'Fixture readiness check.'}));
    result={readiness:{contact_id:p.contact_id,number_id:p.number_id,policy_revision:p.revision,consent_revision:consent.revision,
      consent_state:consent.state,purpose:consent.purpose,expires_at:consent.state==='owner_attested'?new Date(Date.now()+604800000).toISOString():null,
      destination_e164:p.destination_e164,line_e164:p.line_e164,can_attest:consent.state!=='withdrawn',can_clear:consent.state==='owner_attested',
      can_withdraw:consent.state!=='withdrawn',local_checks_pass:consent.state!=='withdrawn',checked_at:new Date().toISOString(),execution_enabled:false,gates}};
   }
   if(values.action==='operator_calendar_preview'){
    const p=state.auto_call?.policies.find(item=>item.contact_id===Number(values.contact_id)&&item.number_id===Number(values.number_id));
    if(!p||!p.enabled||p.revision!==Number(values.expected_revision)){res.statusCode=409;return res.end(JSON.stringify({ok:false,error:'operator_policy_changed',message:'Review current permission.'}));}
    const start=Math.ceil((Date.now()/1000+3600)/900)*900;
    result={plan:{contact_id:p.contact_id,number_id:p.number_id,revision:p.revision,coverage:'cloud_calendar_only',execution_enabled:false,existing:null,slots:[
      {start_epoch:start,duration_seconds:600,timezone:p.settings.timezone,label:'Tomorrow at 10 AM'},
      {start_epoch:start+86400,duration_seconds:600,timezone:p.settings.timezone,label:'Following day at 10 AM'}]}};
   }
   if(values.action==='save_operator_calendar'){
    result={created:true,appointment:{event_id:81,title:'Planned phone call — Fixture contact',label:'Following day at 10 AM',
      start_at:new Date(values.start_epoch*1000).toISOString(),end_at:new Date((values.start_epoch+values.duration_seconds)*1000).toISOString(),
      url:'/calendar-event.php?id=81',execution_enabled:false}};
   }
   if(values.action==='save_auto_call_policy'){
    const p=state.auto_call?.policies.find(item=>item.contact_id===values.contact_id&&item.number_id===values.number_id);
    if(!p||p.revision!==values.expected_revision||values.expected_destination!==p.destination_e164||values.expected_line!==p.line_e164){res.statusCode=409;return res.end(JSON.stringify({ok:false,error:'operator_policy_changed',message:'Review the current authorization.'}));}
    Object.assign(p,{enabled:values.enabled,revision:p.revision+1,state:values.enabled?'saved':'off',settings:values.settings,
      authorized_line_e164:values.enabled?p.line_e164:'',authorized_destination_e164:values.enabled?p.destination_e164:''});
    result={policy:structuredClone(p)};
   }
   if(values.action==='mark_voicemail_read')state.voicemails.find(v=>v.id===String(values.voicemail_id)).read=true;
   if(values.action==='save_caller_contact'){
    contactStarted=true;if(contactGate)await contactGate;
    const call=state.calls.find(call=>(call.public_id||call.call_id)===values.call_id);
    if(!call){res.statusCode=404;return res.end(JSON.stringify({ok:false}));}
    const contact=state.contacts.find(contact=>contact.phone_e164===call.peer_e164)||{id:8,phone_e164:call.peer_e164,favorite:false};contact.name=values.name;
    if(!state.contacts.includes(contact))state.contacts.push(contact);
    for(const row of [...state.calls,...state.voicemails,...(state.active_call?[state.active_call]:[])])if(row.peer_e164===contact.phone_e164){row.contact_id=contact.id;row.contact_name=contact.name;}
    result={contact};
   }
   if(values.action==='phone_contact_detail'){
    assert.equal(req.method,'GET');assert.equal(Number(values.contact_id),contactDetail.id);
    result={contact:structuredClone(contactDetail),editable:true,agenda:briefAgenda,schedules:{available:true,items:structuredClone(contactSchedules),history:structuredClone(contactHistory),execution_enabled:false}};
    if(briefGate){briefGate.seen=true;await briefGate.promise;}
   }
   if(values.action==='save_phone_contact'){
    contactDetail={id:values.contact_id||18,name:values.name,phone_e164:values.phone,relationship:values.relationship,notes:values.notes,revision:'b'.repeat(64)};
    state.contacts=[{id:contactDetail.id,name:contactDetail.name,phone_e164:contactDetail.phone_e164,relationship:contactDetail.relationship,favorite:false}];
    result={contact:structuredClone(contactDetail),created:values.contact_id===0};
   }
   if(values.action==='phone_contact_schedule_preview'){
    assert.equal(req.method,'GET');
    result={preview:{execution_enabled:false,timezone:values.timezone,recurrence:values.recurrence,items:Array.from({length:values.recurrence==='none'?1:3},(_,i)=>({start_at:'2026-12-0'+(3+i)+'T17:15:00Z',label:'Preview '+values.date+' '+values.time+' '+values.timezone+' '+i}))}};
   }
   if(values.action==='save_phone_contact_schedule'){
    assert.equal(values.contact_id,contactDetail.id);assert.equal(values.contact_revision,contactDetail.revision);assert.equal(values.confirmed,true);
    const schedule={event_id:values.event_id||91,revision:'c'.repeat(64),date:values.date,time:values.time,timezone:values.timezone,recurrence:values.recurrence,duration_minutes:values.duration_minutes,editable:true,objectives:values.objectives,next_label:'Thu, Dec 3, 5:15 PM UTC',url:'/calendar-event.php?id=91',execution_enabled:false,operator_assignment:values.operator_call?'assigned':'off',assignment_revision:(values.assignment_revision||0)+1};
    contactSchedules=[schedule];result={schedule,created:values.event_id===0,execution_enabled:false};
   }
   if(values.action==='recover_phone_contact_schedule'){
    assert.equal(req.method,'POST');assert.equal(values.confirmed,true);assert.equal(values.source_event_id,90);assert.equal(values.source_revision,'d'.repeat(64));
    assert.equal(Object.hasOwn(values,'mutation_id'),false);assert.equal(Object.hasOwn(values,'recurrence'),false);
    const schedule={event_id:92,revision:'e'.repeat(64),date:values.date,time:values.time,timezone:values.timezone,recurrence:'none',duration_minutes:values.duration_minutes,editable:true,objectives:values.objectives,next_label:'Reviewed replacement',url:'/calendar-event.php?id=92',execution_enabled:false,operator_assignment:'assigned',assignment_revision:1};
    contactSchedules=[schedule];contactHistory[0].recovery={state:'scheduled',event_id:92,message:'A replacement call is already saved.'};result={schedule,created:true,execution_enabled:false};
   }
   if(values.action==='cancel_phone_contact_schedule'){
    assert.equal(values.contact_id,contactDetail.id);assert.equal(values.event_id,91);assert.equal(values.expected_revision,'c'.repeat(64));assert.equal(values.confirmed,true);
    contactSchedules=[];result={event_id:91,cancelled:true,execution_enabled:false};
   }
   res.end(JSON.stringify({ok:true,...result}));
  });return;
 }
 const cid=url.searchParams.get('new')==='1'?0:10;
 const inlineOptions=url.searchParams.has('inline')?{continuity_role:'inline',continuity_url:'/phone-call-window-v1.php?owner=1',attention_binding:'f'.repeat(64)}:{};
 res.setHeader('Content-Type','text/html');res.end(`${fixtureHead}${headerShell('<button class="chat-icon-button vp3-phone-header-button" data-phone-workspace-toggle aria-label="Phone"><svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 3H4a1 1 0 0 0-1 1c0 9.4 7.6 17 17 17a1 1 0 0 0 1-1v-3l-5-2-2 2a13 13 0 0 1-7-7l2-2-2-5Z"/></svg></button>')}<div id="chatThread" class="chat-thread"></div><script>window.VP3_PHONE_WORKSPACE_V1=${JSON.stringify({...inlineOptions,endpoint:'/api/phone-workspace-v1.php',operator_live_endpoint:'/api/phone-operator-live-v1.php',operator_capture_url:'/phone-operator-capture-v1.js',greeting_endpoint:'/api/phone-voicemail-greeting-v1.php',greeting_capture_url:'/phone-voicemail-capture-v1.js',urlbase:'/',csrf:'fixture-csrf',owner_id:1,agent_id:2,conversation_id:cid,sdk_url:'/assets/twilio-voice-2.18.5.min.js',sdk_integrity:integrity})};window.currentConversation=${cid};window.STONEFELLOW_CHAT_CONTINUITY={conversationId:()=>window.currentConversation,isReady:()=>true,isRestoring:()=>false,isBusy:()=>false,ensureConversation:async()=>{window.currentConversation=12;window.VP3PhoneWorkspaceV1.contextChanged({conversation_id:12,agent_id:2,ready:true});return 12;}};</script><script src="/phone-operator-voice-mixer-v1.js"></script><script src="/phone-operator-participation-v1.js"></script>${inlineOptions.continuity_role?'<script src="/phone-call-continuity-v1.js"></script>':''}<link rel="stylesheet" href="/specialist-app-shell-v1.css"><script src="/specialist-app-shell-v1.js"></script><script src="/phone-workspace-v1.js"></script>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const base='http://127.0.0.1:'+server.address().port,browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
let checks=0;const errors=[];let page,succeeded=false;
async function fresh(suffix='',options={}){
 state=fixture();learning=lessonFixture();ownerPhone=emptyOwnerPhone();contactDetail=null;contactSchedules=[];contactHistory=[];authorized=true;tokenGate=null;tokenStarted=false;contactGate=null;contactStarted=false;apiCalls=[];apiMethods=[];stateFailure=options.stateFailure||null;
 if(options.initialState)Object.assign(state,options.initialState);
 if(options.browserCalling)state.browser_calling={owner_user_id:1,available:true,enabled:true,revision:0};
 if(page)await page.close();page=await browser.newPage({viewport:options.viewport||{width:1360,height:900}});page.on('pageerror',e=>errors.push(e.message));
 await page.addInitScript(()=>{window.fixtureCaptureRequests=0;const capture=navigator.mediaDevices?.getUserMedia?.bind(navigator.mediaDevices);if(capture)navigator.mediaDevices.getUserMedia=(...args)=>{window.fixtureCaptureRequests++;return capture(...args);};});
 await page.goto(base+'/'+suffix);await page.waitForFunction(()=>window.VP3PhoneWorkspaceV1);await page.getByRole('button',{name:'Phone',exact:true}).click();await page.getByRole(options.stateFailure?'button':'combobox',{name:options.stateFailure?'Retry':'Selected phone number',exact:true}).waitFor();if(options.stateFailure)await page.waitForFunction(()=>[...document.querySelectorAll('button')].some(button=>button.textContent==='Retry'&&!button.disabled&&!button.closest('[hidden]')));return page;
}
async function check(name,run){
 try{await run();}catch(error){
  captionStartGate?.resolve();
  if(name.includes('automatically approved conversation'))console.error('Conversation fixture failure:',JSON.stringify({
   captions:await page.locator('.vp3-phone-live-caption').innerText().catch(()=>''),actions:captionCalls.map(row=>row.action),pageErrors:errors}));
  throw error;
 }
 checks++;console.log('PASS '+name);
}
async function enable(){await page.getByRole('button',{name:'Enable calls in this browser',exact:true}).click();await page.waitForFunction(()=>window.phoneFixture?.devices.length&&document.querySelector('.vp3-phone-notice')?.textContent==='Ready for incoming calls.');}
async function showDrawer(){if(!await page.locator('.vp3-phone-panel').isVisible())await page.getByRole('button',{name:'Phone',exact:true}).click();await page.getByRole('tab',{name:'Connections',exact:true}).click();}
async function closeDrawer(){if(await page.locator('.vp3-phone-panel').isVisible())await page.locator('.vp3-phone-header').getByRole('button',{name:'Close phone workspace',exact:true}).click();}
async function call(){await page.getByLabel('Phone number to call',{exact:true}).fill('+16025550555');await page.locator('.vp3-phone-dial button').click();await page.getByRole('button',{name:'Hang up',exact:true}).waitFor();}
async function canonicalCall(id,callId){
 await page.evaluate(({id,callId})=>{
  const card=document.createElement('article');card.className='message assistant';card.id=id;
  card.innerHTML='<div class="message-avatar">S</div><div class="message-body"><div class="message-role">Agent</div><div class="message-text">Phone call.</div></div>';
  document.getElementById('chatThread').append(card);VP3PhoneWorkspaceV1.bindMessage(card,{kind:'call',call_id:callId});
 },{id,callId});return page.locator('#'+id);
}
const historyCall=(id,extra={})=>({id:90,public_id:id,call_id:id,direction:'inbound',peer_e164:'+16025550222',phone_e164:'+16025550111',number_id:1,agent_id:2,state:'completed',duration_seconds:125,created_at:'2026-11-23T14:00:00Z',source_kind:'browser',browser_control:true,recording_enabled:false,...extra});
async function waitForContactRequest(){for(let i=0;!contactStarted;i++){if(i>100)throw Error('Contact save was not requested');await new Promise(resolve=>setTimeout(resolve,10));}}
try{
 await check('the actual bundled Twilio SDK loads with pinned integrity and no device registration or capture',async()=>{
  page=await browser.newPage();page.on('pageerror',e=>errors.push(e.message));await page.addInitScript(()=>{window.sdkSmokeCapture=0;const get=navigator.mediaDevices?.getUserMedia?.bind(navigator.mediaDevices);if(get)navigator.mediaDevices.getUserMedia=(...args)=>{window.sdkSmokeCapture++;return get(...args);};});
  await page.goto(base+'/sdk-smoke');await page.waitForFunction(()=>typeof window.Twilio?.Device==='function');assert.equal(await page.evaluate(()=>window.sdkSmokeCapture),0);assert.equal(apiCalls.length,0);
 });
 await check('failed Phone loading has actionable recovery on desktop and mobile without enabling calls',async()=>{
  for(const scenario of [
   {viewport:{width:1360,height:900},code:'phone_upgrade_required'},
   {viewport:{width:320,height:740},code:'phone_unavailable'},
  ]){
   await fresh('',{viewport:scenario.viewport,stateFailure:{status:503,code:scenario.code,message:'SQLSTATE private service <img src=x onerror=alert(1)> https://private.invalid/token'}});
   const panel=page.locator('.vp3-phone-panel'),retry=panel.getByRole('button',{name:'Retry',exact:true});
   assert.equal(await retry.count(),1);assert.equal(await retry.isEnabled(),true);
   const text=await panel.innerText();assert.doesNotMatch(text,/Loading assigned phone connections|Loading contacts|Loading recent calls|Loading voicemail/);assert.doesNotMatch(text,/SQLSTATE|private service|private\.invalid/);
   if(scenario.code==='phone_upgrade_required'){assert.match(text,/Cloud database upgrade/);assert.match(text,/upgrade\.php/);}
   assert.equal(await panel.locator('img,script,a[href^="https://private.invalid"]').count(),0);
   const layout=await panel.evaluate(node=>({width:node.clientWidth,scroll:node.scrollWidth}));assert.ok(layout.scroll<=layout.width+1,'Recovery fits the '+scenario.viewport.width+'px drawer');
   const hit=await retry.evaluate(button=>{const box=button.getBoundingClientRect(),at=document.elementFromPoint(box.x+box.width/2,box.y+box.height/2);return (at===button||button.contains(at))&&box.height>=38&&box.width>60;});assert.equal(hit,true,'Retry is visible and receives pointer input');
   if(scenario.viewport.width===320){await fs.mkdir(path.join(root,'tests/artifacts'),{recursive:true});await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-recovery-mobile.png')});}
   const originalUrl=page.url(),requestCount=apiCalls.length;stateFailure=null;await retry.click();await page.getByLabel('Selected phone number',{exact:true}).waitFor();
   assert.equal(page.url(),originalUrl);assert.equal(await page.getByLabel('Selected phone number',{exact:true}).inputValue(),'1');assert.equal(await retry.isVisible(),false);
   assert.ok(apiCalls.length>requestCount);assert.ok(apiCalls.every(call=>call.action==='state'));assert.ok(apiMethods.every(call=>call.method==='GET'));
   assert.equal(await page.evaluate(()=>window.phoneFixture?.connects.length||0),0);assert.equal(scriptLoads,0,'Loading and retrying never load the voice SDK');
  }
 });
 await check('a temporary refresh failure labels retained data and disables calling until Retry succeeds',async()=>{
  await fresh();await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  stateFailure={status:503,code:'phone_unavailable'};await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const panel=page.locator('.vp3-phone-panel');assert.match(await panel.innerText(),/cached|previously loaded|last (?:confirmed|loaded|saved)|may be out of date/i);
  assert.equal(await page.getByLabel('Selected phone number',{exact:true}).inputValue(),'1');assert.equal(await page.locator('.vp3-phone-dial button').isEnabled(),false);assert.equal(await page.getByRole('button',{name:'Enable calls in this browser',exact:true}).isEnabled(),false);
  stateFailure=null;await panel.getByRole('button',{name:'Retry',exact:true}).click();await page.waitForFunction(()=>!document.querySelector('.vp3-phone-dial button').disabled);
  assert.equal(await page.getByRole('button',{name:'Enable calls in this browser',exact:true}).isEnabled(),true);assert.ok(apiMethods.every(call=>call.action==='state'&&call.method==='GET'));
 });
 await fresh();
 await check('assigned workspace has no token or SDK activity until the owner enables calls',async()=>{assert.equal(scriptLoads,0);assert.equal(apiCalls.some(c=>c.action==='token'),false);assert.equal(await page.locator('.vp3-phone-panel').isVisible(),true);assert.equal(await page.getByText(/purchase|subscribe|sign up/i).count(),0);});
 await check('Phone covers the production header and Close remains clickable on desktop and mobile',async()=>{
  for(const viewport of [{width:1360,height:900},{width:390,height:844},{width:320,height:740}]){
   await page.setViewportSize(viewport);
   await page.waitForFunction(()=>document.querySelector('.vp3-phone-panel').getAnimations().every(animation=>animation.playState==='finished'));
   const hits=await page.evaluate(()=>{
    const close=document.querySelector('.vp3-phone-close'),box=close.getBoundingClientRect(),header=document.querySelector('.chat-topbar').getBoundingClientRect();
    const closeHit=document.elementFromPoint(box.x+box.width/2,box.y+box.height/2);
    const covered=[header.x+20,header.right-20].every(x=>document.elementFromPoint(x,header.y+header.height/2)?.closest('.vp3-phone-workspace'));
    return {close:closeHit===close||close.contains(closeHit),covered};
   });
   assert.equal(hits.close,true,'The Phone Close button receives pointer input at '+viewport.width+'px');
   assert.equal(hits.covered,true,'The Phone backdrop/panel covers both sides of the application header at '+viewport.width+'px');
   await page.locator('.vp3-phone-close').click();
   assert.equal(await page.locator('.vp3-phone-panel').isVisible(),false);
   assert.equal(await page.getByRole('button',{name:'Phone',exact:true}).evaluate(node=>node===document.activeElement),true);
   await showDrawer();
   if(viewport.width>500){
    await page.locator('.vp3-phone-backdrop').click({position:{x:20,y:20}});
    assert.equal(await page.locator('.vp3-phone-panel').isVisible(),false,'Clicking the backdrop above the application header closes Phone');
    assert.equal(await page.getByRole('button',{name:'Phone',exact:true}).evaluate(node=>node===document.activeElement),true);
    await showDrawer();
   }
  }
  await page.setViewportSize({width:1360,height:900});
 });
 await check('favorites and contact text are safe, scoped and saved through CSRF actions',async()=>{await page.getByRole('tab',{name:'Contacts',exact:true}).click();assert.equal(await page.locator('.vp3-phone-panel img').count(),0);await page.getByRole('button',{name:/^Favorite Fixture contact/}).click();await page.getByRole('button',{name:/^Remove favorite Fixture contact/}).waitFor();const saved=apiCalls.find(c=>c.action==='favorite');assert.equal(saved.contact_id,7);assert.equal(saved.conversation_id,10);assert.equal(saved.agent_id,2);assert.equal(saved.csrf_token,'fixture-csrf');});
 await check('contact Auto Call permission remains default-off, explicit and revocable without dialing',async()=>{
  state.auto_call={available:true,execution_enabled:false,policies:[{contact_id:7,agent_id:2,number_id:1,line_e164:'+16025550111',destination_e164:'+16025550222',revision:0,enabled:false,state:'off',can_enable:true,reason:'',authorized_line_e164:'',authorized_destination_e164:'',recording_required:true,transcription_required:true,execution_enabled:false,settings:{timezone:'UTC',window_start:'09:00',window_end:'17:00',max_calls_per_day:1,min_gap_minutes:1440,max_duration_seconds:600}}]};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const launcher=page.getByRole('button',{name:/^Agent Auto Call for Fixture contact/});
  assert.match(await launcher.innerText(),/Off/);
  await launcher.click();
  const editor=page.locator('.vp3-phone-auto-call-form');
  assert.equal(await editor.getByLabel('Allow Agent Auto Call',{exact:true}).isChecked(),false);
  assert.match(await editor.innerText(),/Calling hours and limits for Operator schedules/);
  assert.match(await editor.innerText(),/requests recording and transcription consent/);
  await editor.getByLabel('Allow Agent Auto Call',{exact:true}).check();
  await editor.getByLabel('Calling time zone',{exact:true}).fill('America/Phoenix');
  await editor.getByLabel('Maximum calls per day',{exact:true}).fill('2');
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await editor.getByLabel('Maximum calls per day',{exact:true}).inputValue(),'2');
  assert.equal(await editor.getByLabel('Allow Agent Auto Call',{exact:true}).isChecked(),true);
  assert.equal(apiCalls.filter(c=>c.action==='save_auto_call_policy').length,0,'Drafting does not save permission');
  await page.setViewportSize({width:320,height:700});
  assert.equal(await editor.evaluate(n=>n.scrollWidth<=n.clientWidth+1),true,'Compact policy editor fits the drawer');
  await editor.getByRole('button',{name:'Save Auto Call permissions',exact:true}).click();
  await editor.waitFor({state:'detached'});
  assert.match(await launcher.innerText(),/Permission saved/);
  const saved=apiCalls.find(c=>c.action==='save_auto_call_policy');
  assert.equal(saved.contact_id,7);assert.equal(saved.number_id,1);assert.equal(saved.expected_revision,0);assert.equal(saved.expected_destination,'+16025550222');assert.equal(saved.expected_line,'+16025550111');
  assert.equal(saved.settings.timezone,'America/Phoenix');assert.equal(saved.settings.max_calls_per_day,2);assert.equal(saved.csrf_token,'fixture-csrf');
  const planButton=page.getByRole('button',{name:/^Plan a call with Fixture contact/});
  await planButton.click();
  const planEditor=page.getByRole('region',{name:'Plan a phone call'});
  await planEditor.getByRole('radio',{name:'Following day at 10 AM',exact:true}).check();
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await planEditor.getByRole('radio',{name:'Following day at 10 AM',exact:true}).isChecked(),true,'Polling preserves reviewed slot selection');
  assert.equal(apiCalls.filter(c=>c.action==='save_operator_calendar').length,0,'Reading suggested times never creates an event');
  await planEditor.getByRole('button',{name:'Save Calendar appointment',exact:true}).click();
  await planEditor.getByRole('link',{name:'Open Calendar appointment',exact:true}).waitFor();
  assert.match(await planEditor.getByRole('link',{name:'Open Calendar appointment',exact:true}).getAttribute('href'),/\/calendar-event\.php\?id=81$/);
  const appointment=apiCalls.find(c=>c.action==='save_operator_calendar');
  assert.equal(appointment.contact_id,7);assert.equal(appointment.expected_revision,1);assert.equal(appointment.duration_seconds,600);
  assert.equal(appointment.csrf_token,'fixture-csrf');
  await planEditor.getByRole('button',{name:'Close plan',exact:true}).click();
  state.operator_admission_available=true;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await page.getByRole('button',{name:/^Auto Call readiness for Fixture contact/}).click();
  const readiness=page.getByRole('region',{name:'Autonomous call readiness',exact:true});
  await readiness.getByText('Optional agreement note: Not recorded',{exact:true}).waitFor();
  assert.match(await readiness.innerText(),/A connected phone is not required/);
  assert.doesNotMatch(await readiness.innerText(),/No matching phone holder permission/);
  assert.equal(await readiness.getByRole('button',{name:'Save recipient agreement review',exact:true}).isDisabled(),true);
  assert.equal(apiCalls.filter(c=>c.action==='save_operator_consent').length,0,'Readiness preview never writes consent');
  await readiness.getByLabel('Agreed purpose',{exact:true}).selectOption('appointment');
  await readiness.getByLabel(/The recipient affirmatively agreed/).check();
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await readiness.getByLabel('Agreed purpose',{exact:true}).inputValue(),'appointment');
  assert.equal(await readiness.getByLabel(/The recipient affirmatively agreed/).isChecked(),true);
  await readiness.getByRole('button',{name:'Save recipient agreement review',exact:true}).click();
  await readiness.getByText('Optional agreement note: Owner attested',{exact:true}).waitFor();
  assert.equal(await readiness.getByText('Autonomous execution',{exact:true}).count(),1);
  const agreement=apiCalls.find(c=>c.action==='save_operator_consent');
  assert.equal(agreement.expected_revision,1);assert.equal(agreement.expected_consent_revision,0);assert.equal(agreement.purpose,'appointment');assert.equal(agreement.csrf_token,'fixture-csrf');
  assert.equal(await readiness.getByRole('button',{name:'Save recipient opt-out',exact:true}).isDisabled(),true);
  await readiness.getByLabel(/The recipient withdrew permission/).check();
  await readiness.getByRole('button',{name:'Save recipient opt-out',exact:true}).click();
  await readiness.getByText('Optional agreement note: Recipient opted out',{exact:true}).waitFor();
  assert.equal(await readiness.getByRole('button',{name:'Save recipient agreement review',exact:true}).count(),0);
  assert.equal(apiCalls.filter(c=>c.action==='save_operator_consent').at(-1).decision,'withdraw');
  assert.equal(await readiness.evaluate(n=>n.scrollWidth<=n.clientWidth+1),true,'Readiness fits compact drawer');
  await readiness.getByRole('button',{name:'Close readiness',exact:true}).click();
  state.auto_call.policies[0].can_enable=false;state.auto_call.policies[0].state='blocked';state.auto_call.policies[0].reason='Recording approval changed.';
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await launcher.click();await editor.getByLabel('Allow Agent Auto Call',{exact:true}).uncheck();
  await editor.getByRole('button',{name:'Save Auto Call permissions',exact:true}).click();
  await editor.waitFor({state:'detached'});
  assert.match(await launcher.innerText(),/Off/);
  assert.equal(apiCalls.filter(c=>c.action==='save_auto_call_policy').at(-1).enabled,false);
  assert.equal(apiCalls.some(c=>['prepare_call','token'].includes(c.action)),false,'Contact authorization never starts a carrier session');
  await page.setViewportSize({width:1360,height:900});
 });
 await check('saved voicemail uses authenticated audio and safe transcript/report links',async()=>{await page.getByRole('tab',{name:'Voicemail',exact:true}).click();assert.equal(await page.locator('.vp3-phone-voicemail audio').count(),1);assert.equal(await page.locator('.vp3-phone-voicemail a').count(),1);assert.equal(await page.locator('.vp3-phone-voicemail script').count(),0);assert.equal(await page.locator('.vp3-phone-voicemail .vp3-phone-transcript').first().isVisible(),true);assert.match(await page.locator('.vp3-phone-voicemail').first().innerText(),/<script>unsafe/);await page.locator('audio').evaluate(async audio=>{audio.muted=true;audio.loop=true;window.savedVoicemailAudio=audio;await audio.play();});await page.evaluate(()=>window.VP3PhoneWorkspaceV1.refresh());assert.equal(await page.locator('audio').evaluate(audio=>audio===window.savedVoicemailAudio&&!audio.paused),true,'Polling preserves active playback');});
 await check('absent, null and blank media/transcript/report URLs never become same-page links',async()=>{await page.locator('audio').evaluateAll(nodes=>nodes.forEach(audio=>audio.pause()));const previous=structuredClone(state.voicemails);state.voicemails=[undefined,null,'','   '].map((missing,index)=>({id:'job-'+(70+index),call_id:'fixture_call_'+index,peer_e164:'+16025550222',transcript:'Fixture without media URL',audio_url:missing,transcript_url:missing,report_url:missing}));await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await page.locator('.vp3-phone-voicemail audio').count(),0);assert.equal(await page.locator('.vp3-phone-voicemail a').count(),0);state.voicemails=previous;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());});
 await check('drawer focus and Escape restore the header button',async()=>{await page.keyboard.press('Escape');assert.equal(await page.locator('.vp3-phone-panel').isVisible(),false);assert.equal(await page.getByRole('button',{name:'Phone',exact:true}).evaluate(n=>n===document.activeElement),true);await page.getByRole('button',{name:'Phone',exact:true}).click();await page.getByRole('tab',{name:'Connections',exact:true}).click();});
 await check('after-call settings are explicit, persisted and keep unsaved edits across polling',async()=>{assert.equal(await page.getByLabel('Enable Cloud transcription and analysis for recorded calls',{exact:true}).isChecked(),false);await page.getByLabel('Enable Cloud transcription and analysis for recorded calls',{exact:true}).check();await page.getByLabel('Create transcripts',{exact:true}).check();await page.getByLabel('Create a call report',{exact:true}).check();await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await page.getByLabel('Enable Cloud transcription and analysis for recorded calls',{exact:true}).isChecked(),true);await page.getByRole('button',{name:'Save after-call settings',exact:true}).click();await page.waitForFunction(()=>document.querySelector('.vp3-phone-notice').textContent==='After-call settings saved.');const saved=apiCalls.find(c=>c.action==='save_recording_policy');assert.equal(saved.number_id,1);assert.equal(saved.enabled,true);assert.deepEqual(saved.modules,['basic','qa','actions','decisions','followup']);});
 await check('polling preserves focused dial text and caret',async()=>{const field=page.getByLabel('Phone number to call',{exact:true});await field.fill('+16025550555');await field.evaluate(n=>n.setSelectionRange(4,4));await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await field.evaluate(n=>n===document.activeElement&&n.selectionStart===4),true);assert.equal(await field.inputValue(),'+16025550555');});
 await check('browser registration loads the pinned client without taking the microphone',async()=>{await enable();assert.equal(scriptLoads,1);assert.equal(await page.evaluate(()=>phoneFixture.claims),0);assert.equal(await page.locator('script[src*="twilio-voice-2.18.5"]').getAttribute('integrity'),integrity);});
 await check('incoming calls announce in Chat; Decline takes no microphone or bind action',async()=>{await closeDrawer();await page.evaluate(()=>phoneFixture.incoming());await page.locator('#chatThread').getByRole('button',{name:'Answer',exact:true}).waitFor();await page.locator('#chatThread').getByRole('button',{name:'Decline',exact:true}).click();assert.equal(await page.evaluate(()=>phoneFixture.rejects),1);assert.equal(await page.evaluate(()=>phoneFixture.claims),0);assert.equal(apiCalls.some(c=>c.action==='bind_call'),false);});
 await check('Accept binds the exact current conversation and releases microphone on remote end',async()=>{await closeDrawer();await page.evaluate(()=>{
   window.addEventListener('vp3:phone-attention-changed',e=>window.lastCallAttention=e.detail);
   phoneFixture.incoming();
 });
 await page.waitForFunction(()=>window.lastCallAttention?.incoming===true);
 assert.equal(await page.locator('.vp3-phone-sidebar-button').count(),0);
 await page.locator('#chatThread').getByRole('button',{name:'Answer',exact:true}).click();await page.locator('#chatThread').getByRole('button',{name:'Hang up',exact:true}).waitFor();assert.equal(await page.evaluate(()=>window.lastCallAttention?.incoming),false);assert.equal(await page.evaluate(()=>phoneFixture.accepts),1);assert.equal(apiCalls.find(c=>c.action==='bind_call').call_id,incomingId);await page.evaluate(()=>phoneFixture.calls.at(-1).emit('disconnect'));await page.waitForFunction(()=>phoneFixture.releases===1);assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).stream.getTracks().every(t=>t.readyState==='ended')),true);});
 await check('outgoing calls send only an opaque server intent to the SDK and explicit recording choice',async()=>{await showDrawer();await page.getByLabel('Record this call',{exact:true}).check();await call();assert.equal(apiCalls.filter(c=>c.action==='prepare_call').at(-1).recording_enabled,true);assert.deepEqual(await page.evaluate(()=>phoneFixture.connects.at(-1)),{params:{call_intent:'c'.repeat(64)}});await page.locator('.vp3-phone-section:not([hidden])').getByRole('button',{name:'Hang up',exact:true}).click();assert.equal(await page.evaluate(()=>phoneFixture.claims===phoneFixture.releases),true);});
 await check('microphone ownership conflict prevents call preparation',async()=>{const before=apiCalls.filter(c=>c.action==='prepare_call').length;await page.evaluate(()=>phoneFixture.denied=true);await page.getByLabel('Phone number to call',{exact:true}).fill('+16025550555');await page.locator('.vp3-phone-dial button').click();await page.waitForFunction(()=>document.querySelector('.vp3-phone-notice').textContent.includes('Another browser surface'));assert.equal(apiCalls.filter(c=>c.action==='prepare_call').length,before);assert.match(await page.locator('.vp3-phone-notice').innerText(),/Another browser surface/);await page.evaluate(()=>phoneFixture.denied=false);});
 await fresh();await enable();
 await check('late outgoing connection cannot survive a Chat context change',async()=>{await page.evaluate(()=>phoneFixture.holdConnect=true);await call();await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:11,agent_id:2,ready:true}));await page.evaluate(()=>phoneFixture.releaseConnect());await page.waitForFunction(()=>phoneFixture.calls.at(-1).stream.getTracks().every(t=>t.readyState==='ended'));assert.equal(await page.evaluate(()=>phoneFixture.claims===phoneFixture.releases),true);assert.equal(await page.locator('.vp3-phone-panel').getByRole('button',{name:'Hang up',exact:true}).count(),0);});
 await fresh();await enable();
 await check('late token refresh cannot reauthorize a disposed browser connection',async()=>{let release;tokenGate=new Promise(r=>release=r);tokenStarted=false;await page.evaluate(()=>phoneFixture.devices.at(-1).emit('tokenWillExpire'));for(let i=0;!tokenStarted;i++){if(i>100)throw Error('Token refresh not requested');await new Promise(r=>setTimeout(r,10));}await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:11,agent_id:2,ready:true}));release();await page.waitForTimeout(60);assert.equal(await page.evaluate(()=>phoneFixture.updates),0);tokenGate=null;});
 await fresh();await enable();await call();
 await check('assignment loss destroys the SDK, ends owned media and clears private cards',async()=>{authorized=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await page.getByRole('button',{name:'Phone',exact:true}).isVisible(),false);assert.equal(await page.evaluate(()=>phoneFixture.devices.every(d=>d.destroyed)),true);assert.equal(await page.evaluate(()=>phoneFixture.calls.every(c=>c.stream.getTracks().every(t=>t.readyState==='ended'))),true);assert.equal(await page.locator('.vp3-phone-section').allTextContents().then(x=>x.join('')),'');});
 await fresh();await enable();await call();
 await check('an explicit permission refresh after an in-flight authorized response checks the assignment again',async()=>{
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  let release,started;
  const seen=new Promise(resolve=>{started=resolve;});
  heldState={started,wait:new Promise(resolve=>{release=resolve;})};
  await page.evaluate(()=>{window.oldRead=VP3PhoneWorkspaceV1.refresh();});
  try{
   await Promise.race([seen,new Promise((_,reject)=>{const timer=setTimeout(()=>reject(Error('No Phone state read')),5000);timer.unref();})]);
   authorized=false;
   await page.evaluate(()=>{window.afterChange=VP3PhoneWorkspaceV1.refresh();});
  }finally{release();heldState=null;}
  await page.evaluate(()=>Promise.all([window.oldRead,window.afterChange]));
  assert.equal(await page.getByRole('button',{name:'Phone',exact:true}).isVisible(),false);
  assert.equal(await page.evaluate(()=>phoneFixture.devices.every(d=>d.destroyed)),true);
  assert.equal(await page.evaluate(()=>phoneFixture.calls.every(c=>c.stream.getTracks().every(t=>t.readyState==='ended'))),true);
  assert.equal((await page.locator('.vp3-phone-section').allTextContents()).join(''),'');
 });
 await fresh('?new=1');
 await check('a new Chat initializes through its canonical conversation before phone credentials',async()=>{await enable();assert.equal(apiCalls.find(c=>c.action==='token').conversation_id,12);});
 await check('mobile drawer has one body scroll and unclipped controls',async()=>{await page.setViewportSize({width:320,height:740});const bounds=await page.locator('.vp3-phone-panel').boundingBox();assert.ok(bounds.x>=0&&bounds.x+bounds.width<=321);const layout=await page.locator('.vp3-phone-panel').evaluate(panel=>({width:panel.clientWidth,scroll:panel.scrollWidth,body:getComputedStyle(panel.querySelector('.vp3-phone-body')).overflowY}));assert.ok(layout.scroll<=layout.width+1);assert.equal(layout.body,'auto');const labels=await page.locator('.vp3-phone-tabs button').evaluateAll(buttons=>buttons.map(button=>{const range=document.createRange();range.selectNodeContents(button);return {width:range.getBoundingClientRect().width,available:button.clientWidth-4,lines:range.getClientRects().length,height:button.clientHeight};}));assert.ok(labels.every(label=>label.lines===1&&label.width<=label.available+1&&label.height>=44),'Mobile tab labels fit on one line with touch-sized buttons');await fs.mkdir(path.join(root,'tests/artifacts'),{recursive:true});await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-mobile.png')});await page.setViewportSize({width:1360,height:900});await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-desktop.png')});});
 await fresh();await enable();
 await check('owner delivery timeline keeps exact Chat and voicemail destinations through polling',async()=>{
  const id='legacy-81';state.calls=[historyCall(id,{source_kind:'legacy',state:'voicemail_ready'})];
  state.voicemails=[{id:'job-82',kind:'voicemail',call_id:id,state:'ready',peer_e164:'+16025550777'}];
  state.delivery_timelines={[id]:{chat:{conversation_id:10,agent_id:2,message_id:83,posted_at:'2026-11-23 14:00:00'},voice:'deferred',announced_at:null,voicemail_id:'job-82'}};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await page.getByRole('tab',{name:'Recent calls',exact:true}).click();
  const details=page.locator('[data-delivery-call="legacy-81"]');
  await details.locator('summary').click();assert.match(await details.innerText(),/Announcement deferred/);
  assert.match(await details.getByRole('link',{name:'Open Chat message'}).getAttribute('href'),/chat\.php\?agent=2&conversation_id=10&message_id=83$/);
  state.delivery_timelines[id].voice='spoken';state.delivery_timelines[id].announced_at='2026-11-23T14:00:03Z';
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await details.evaluate(el=>el.open),true);
  assert.match(await details.innerText(),/Browser reported announcement played/);
  await details.getByRole('button',{name:'View voicemail'}).click();
  assert.equal(await page.evaluate(()=>document.activeElement.dataset.deliveryVoicemail),'job-82');
  state.delivery_timelines={};await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await page.locator('[data-delivery-call]').count(),0);
 });
 await fresh();await enable();
 await check('brief callback opens the original line for review without dialing automatically',async()=>{
   state.numbers.push({...state.numbers[0],id:5,phone_e164:'+16025550555'});
   const result=await page.evaluate(()=>VP3PhoneWorkspaceV1.openBriefCallback(
     {peer:'+16025550888',number_id:5,phone_e164:'+16025550555',agent_id:2},'Caller',document.body,
     {owner_id:1,agent_id:2,conversation_id:10}));
   assert.equal(result,true);assert.equal(state.selected_number_id,5);
   assert.equal(await page.getByLabel('Phone number to call').inputValue(),'+16025550888');
   assert.equal(await page.getByLabel('Phone number to call').evaluate(input=>input.readOnly),true);
   assert.equal(apiCalls.some(c=>c.action==='prepare_call'),false);
 });
 await fresh();await enable();
 await check('Recent calls combines browser and legacy history; legacy Chat callback starts a new authorized call',async()=>{
  state.calls=[{id:90,public_id:'d'.repeat(32),call_id:'d'.repeat(32),direction:'outbound',peer_e164:'+16025550666',phone_e164:'+16025550111',state:'completed',source_kind:'browser',browser_control:true,created_at:'2026-11-23T12:00:00Z'},{id:91,public_id:'legacy-91',call_id:'legacy-91',number_id:1,direction:'inbound',peer_e164:'+16025550777',phone_e164:'+16025550111',state:'voicemail_ready',source_kind:'legacy',browser_control:false,created_at:'2026-11-23T11:00:00Z'}];
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await page.getByRole('tab',{name:'Recent calls',exact:true}).click();assert.equal(await page.locator('.vp3-phone-section:not([hidden]) .vp3-phone-row').count(),2);
  await closeDrawer();await page.evaluate(()=>{const card=document.createElement('div');card.id='legacyFixtureCard';document.getElementById('chatThread').append(card);VP3PhoneWorkspaceV1.bindMessage(card,{kind:'call',call_id:'legacy-91'});});
  const legacy=page.locator('#legacyFixtureCard');assert.match(await legacy.innerText(),/voicemail ready/);assert.equal(await legacy.getByRole('button',{name:/Accept|Decline|Hang up/}).count(),0);
  await legacy.getByRole('button',{name:'Call back',exact:true}).click();await page.locator('.vp3-phone-dial button[type=submit]').click();await page.waitForFunction(()=>phoneFixture.connects.length===1);assert.equal(apiCalls.filter(c=>c.action==='prepare_call').at(-1).to_number,'+16025550777');assert.equal(apiCalls.some(c=>c.action==='bind_call'),false);assert.deepEqual(await page.evaluate(()=>phoneFixture.connects[0]),{params:{call_intent:'c'.repeat(64)}});
  await showDrawer();await page.locator('.vp3-phone-section:not([hidden])').getByRole('button',{name:'Hang up',exact:true}).click();
 });
 await fresh();
 await check('canonical Chat call cards use the production content column, readable metadata and touch-sized controls',async()=>{
  const id='e'.repeat(32),name=state.contacts[0].name;state.calls=[historyCall(id)];
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await closeDrawer();const message=await canonicalCall('canonicalCallCard',id),card=message.locator('.vp3-phone-call');
  assert.equal(await message.locator(':scope > .message-body > .vp3-phone-chat-card').count(),1,'The call card belongs inside the message content column');
  assert.equal(await message.evaluate(article=>article.children.length),2,'The avatar/content grid has no third child in its avatar column');
  for(const value of ['Incoming phone call',name,'+16025550222','Saved contact','Call duration','2:05','Call time','Your line','+16025550111','Agent','Fixture agent'])assert.ok((await card.innerText()).includes(value),'Call metadata includes '+value);
  assert.equal(await card.locator('img,script').count(),0,'Contact names are rendered as literal text');
  assert.ok(await card.locator('.vp3-phone-call-details > div').filter({has:page.locator('dt',{hasText:'Call time'})}).locator('dd').innerText(),'Verified call time has a readable value');
  assert.equal(await card.locator('audio,a').count(),0,'Unrelated voicemail never becomes this call’s recording or report');
  for(const viewport of [{width:1360,height:900},{width:320,height:740}]){
   await page.setViewportSize(viewport);const bounds=await card.boundingBox();
   assert.ok(bounds.width>=(viewport.width===320?200:400),'A canonical call card retains a useful width at '+viewport.width+'px');
   assert.ok(bounds.x>=0&&bounds.x+bounds.width<=viewport.width+1,'The call card fits the viewport');
   const controls=await card.getByRole('button').evaluateAll(buttons=>buttons.map(button=>{const box=button.getBoundingClientRect();return {width:box.width,height:box.height};}));
   assert.ok(controls.length>0&&controls.every(box=>box.width>=80&&box.height>=40),'Call actions retain readable touch targets at '+viewport.width+'px');
   assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true,'The Chat call does not create horizontal page overflow');
   await fs.mkdir(path.join(root,'tests/artifacts'),{recursive:true});await page.screenshot({path:path.join(root,'tests/artifacts/phone-chat-call-'+(viewport.width===320?'mobile':'desktop')+'.png')});
  }
  await page.setViewportSize({width:1360,height:900});state.contacts=[];Object.assign(state.calls[0],{contact_id:7,contact_name:name});
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.ok((await card.innerText()).includes(name),'Projected contacts remain named beyond the bounded Contacts list');
  assert.equal(await card.getByRole('button',{name:'Add to contacts',exact:true}).count(),0);
  state.voicemails=[{id:'job-43',call_id:id,peer_e164:'+16025550222',audio_url:'/api/fixture-audio',transcript:'Verified call transcript <script>unsafe()</script>',report_url:'/fixture-report',read:true}];
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await card.locator('audio').count(),1);assert.equal(await card.getByRole('link',{name:'Open call report',exact:true}).count(),1);assert.equal(await card.locator('script').count(),0);
  assert.ok((await card.innerText()).includes('Recording'));assert.ok((await card.innerText()).includes('Available'));
  state.calls[0].agent_id=99;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await card.locator('dt').allTextContents().then(labels=>labels.includes('Agent')),false,'A historical call is not attributed to the line’s newly assigned Agent');
  state.calls=[historyCall('legacy-90',{source_kind:'legacy',browser_control:false,duration_seconds:12})];state.voicemails=[];await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await message.evaluate(article=>VP3PhoneWorkspaceV1.bindMessage(article,{kind:'call',call_id:'legacy-90'}));
  assert.ok((await card.innerText()).includes('Recording duration'));assert.ok((await card.innerText()).includes('0:12'));assert.equal(await card.locator('dt').allTextContents().then(labels=>labels.includes('Call duration')),false,'Historical voicemail duration is not presented as a certified full-call duration');
 });
 await fresh();await enable();
 await check('active calls share safe caller details and one contact draft across Chat and the Phone drawer',async()=>{
  const peer='+16025550444',name='Mint caller <script>safe</script>';
  state.calls=[historyCall(incomingId,{peer_e164:peer,state:'ringing',duration_seconds:0}),historyCall('f'.repeat(32),{id:89,peer_e164:peer,created_at:'2026-11-23T13:00:00Z'})];state.active_call=state.calls[0];
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await closeDrawer();await page.evaluate(()=>phoneFixture.incoming());const message=await canonicalCall('activeCallerCard',incomingId),card=message.locator('.vp3-phone-call');
  assert.ok((await card.innerText()).includes('Seen in recent calls'));assert.equal(await card.locator('.vp3-phone-peer-name').innerText(),peer,'Prior calls do not invent a person’s name');
  await card.getByRole('button',{name:'Answer',exact:true}).click();await card.getByRole('button',{name:'Hang up',exact:true}).waitFor();
  assert.equal(await card.locator('dt').allTextContents().then(labels=>labels.includes('Call duration')),false,'A ringing or browser-connected call does not claim a completed duration');
  await card.getByRole('button',{name:'Add to contacts',exact:true}).click();const field=card.getByLabel('Contact name',{exact:true});
  assert.equal(await field.getAttribute('maxlength'),'120');await field.fill(name);await field.evaluate(input=>input.setSelectionRange(4,4));
  const phone=card.getByLabel('Caller phone number',{exact:true});assert.equal(await phone.inputValue(),peer);assert.equal(await phone.evaluate(input=>input.readOnly),true);
  const duplicate=await canonicalCall('activeCallerDuplicate',incomingId);await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await field.inputValue(),name);assert.equal(await field.evaluate(input=>input===document.activeElement&&input.selectionStart===4&&input.selectionEnd===4),true,'Polling and another persisted post preserve the caller draft and caret');
  assert.equal(await duplicate.getByLabel('Contact name',{exact:true}).inputValue(),name);
  await showDrawer();const drawer=page.locator('#vp3PhoneSection-connections .vp3-phone-call');
  for(const value of ['Incoming phone call',peer,'Seen in recent calls','Call time','Your line','+16025550111','Fixture agent'])assert.ok((await drawer.innerText()).includes(value),'The active drawer includes '+value);
  assert.equal(await drawer.getByLabel('Contact name',{exact:true}).inputValue(),name);await drawer.getByLabel('Contact name',{exact:true}).evaluate(input=>{input.focus();input.setSelectionRange(5,5);});
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await drawer.getByLabel('Contact name',{exact:true}).evaluate(input=>input===document.activeElement&&input.selectionStart===5),true,'The active drawer also preserves contact input focus');
  await closeDrawer();let release;contactStarted=false;contactGate=new Promise(resolve=>release=resolve);
  try{
   await card.getByRole('button',{name:'Save contact',exact:true}).click();await waitForContactRequest();
   assert.equal(await card.locator('button[type="submit"]').isDisabled(),true);assert.equal(await duplicate.locator('button[type="submit"]').isDisabled(),true,'Duplicate posts share the in-flight save guard');
   await duplicate.locator('.vp3-phone-contact-form').evaluate(form=>form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true})));await page.waitForTimeout(40);
   const saves=apiCalls.filter(row=>row.action==='save_caller_contact');assert.equal(saves.length,1,'Submitting another view cannot duplicate the contact save');
   assert.equal(saves[0].call_id,incomingId);assert.equal(saves[0].name,name);assert.equal(saves[0].csrf_token,'fixture-csrf');assert.equal(saves[0].conversation_id,10);assert.equal(saves[0].agent_id,2);
   for(const key of ['phone','phone_e164','phone_number','to_number'])assert.equal(Object.hasOwn(saves[0],key),false,'The server derives the caller phone rather than trusting '+key);
   release();contactGate=null;await page.waitForFunction(()=>document.querySelector('#activeCallerCard .vp3-phone-peer-name')?.textContent==='Mint caller <script>safe</script>');
  }finally{release?.();contactGate=null;}
  assert.equal(await card.locator('.vp3-phone-contact-form,script').count(),0);assert.equal(await card.locator('.vp3-phone-peer-number').innerText(),peer);assert.equal(await duplicate.locator('.vp3-phone-peer-name').innerText(),name);
  await showDrawer();assert.equal(await drawer.locator('.vp3-phone-peer-name').innerText(),name);assert.equal(await drawer.locator('.vp3-phone-peer-number').innerText(),peer);assert.equal(await drawer.getByRole('button',{name:'Add to contacts',exact:true}).count(),0);
  await drawer.getByRole('button',{name:'Mute',exact:true}).click();assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).isMuted()),true);await drawer.getByRole('button',{name:'Unmute',exact:true}).waitFor();
  await drawer.getByRole('button',{name:'Hang up',exact:true}).click();assert.equal(await page.evaluate(()=>phoneFixture.claims===phoneFixture.releases&&phoneFixture.calls.at(-1).stream.getTracks().every(track=>track.readyState==='ended')),true,'Saving a caller preserves the active SDK controls and capture cleanup');
  await page.getByRole('tab',{name:'Contacts',exact:true}).click();assert.ok((await page.locator('#vp3PhoneSection-contacts').innerText()).includes(name));assert.ok((await page.locator('#vp3PhoneSection-contacts').innerText()).includes(peer));
  await page.getByRole('tab',{name:'Recent calls',exact:true}).click();assert.ok((await page.locator('#vp3PhoneSection-calls').innerText()).includes(name),'The saved caller name updates call history');
 });
 await fresh();
 await check('saving an unknown caller updates a playing recorded call without replacing its audio element',async()=>{
  const id='c'.repeat(32),peer='+16025550999',name='Recorded caller';state.calls=[historyCall(id,{peer_e164:peer})];
  state.voicemails=[{id:'job-44',call_id:id,peer_e164:peer,audio_url:'/api/fixture-audio',transcript:'Verified recorded call',read:true}];
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await closeDrawer();const message=await canonicalCall('playingCallerCard',id),card=message.locator('.vp3-phone-call');
  await card.locator('audio').evaluate(async audio=>{audio.muted=true;audio.loop=true;window.savedPlayingCallerRecording=audio;await audio.play();});
  await card.getByRole('button',{name:'Add to contacts',exact:true}).click();
  assert.equal(await card.locator('audio').evaluate(audio=>audio===window.savedPlayingCallerRecording&&!audio.paused),true,'Opening the contact form preserves the exact playing recording');
  await card.getByLabel('Contact name',{exact:true}).fill(name);await card.getByRole('button',{name:'Save contact',exact:true}).click();
  await page.waitForFunction(()=>document.querySelector('#playingCallerCard .vp3-phone-peer-name')?.textContent==='Recorded caller');await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await card.locator('.vp3-phone-peer-number').innerText(),peer);assert.equal(await card.locator('.vp3-phone-contact-form').count(),0);
  assert.equal(await card.locator('audio').evaluate(audio=>audio===window.savedPlayingCallerRecording&&!audio.paused),true,'Saving and refreshing caller metadata preserve the same playing audio node');
  await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:11,agent_id:2,ready:true}));
  assert.equal(await page.evaluate(()=>window.savedPlayingCallerRecording.paused&&window.savedPlayingCallerRecording.getAttribute('src')===null),true,'Context teardown stops and clears the retained private recording');
  assert.equal(await message.locator('audio').count(),0);
 });
 await fresh();
 await check('a late caller-contact save cannot restore a form or private post from an earlier Chat context',async()=>{
  const id='9'.repeat(32);state.calls=[historyCall(id,{peer_e164:'+16025550888'})];state.contact_write_ready=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await closeDrawer();const message=await canonicalCall('staleCallerCard',id);
  assert.equal(await message.getByRole('button',{name:'Add to contacts',exact:true}).isDisabled(),true);assert.ok((await message.innerText()).includes('An administrator needs to update Contacts'));assert.equal(await message.locator('.vp3-phone-contact-form').count(),0);
  state.contact_write_ready=true;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await message.getByRole('button',{name:'Add to contacts',exact:true}).click();await message.getByLabel('Contact name',{exact:true}).fill('Previous context caller');let release;contactStarted=false;contactGate=new Promise(resolve=>release=resolve);
  try{
   await message.getByRole('button',{name:'Save contact',exact:true}).click();await waitForContactRequest();
   await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:11,agent_id:2,ready:true}));await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
   release();contactGate=null;await page.waitForTimeout(80);
   assert.equal(await message.locator('.vp3-phone-contact-form,.vp3-phone-call').count(),0);assert.equal(await message.getByRole('button',{name:'Open current Phone workspace',exact:true}).count(),1);
   assert.equal((await message.innerText()).includes('Previous context caller'),false,'A stale save response does not rewrite an earlier private message');
   assert.equal((await page.locator('.vp3-phone-notice').innerText()).includes('Contact saved.'),false,'A stale response cannot announce a save in the new context');
  }finally{release?.();contactGate=null;}
 });


 await check('owner chooses a bounded discussion after a verified scheduled call hold',async()=>{
  await fresh();state.review_available=state.training_private=true;
  state.pending_decisions=[{public_id:'d'.repeat(32),expires_epoch:Math.ceil(Date.now()/1000)+40,name:'Alex',speech_text:'Can you approve this order?'}];
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await page.getByRole('button',{name:'Continue gathering information'}).click();
  await page.locator('.vp3-phone-decision').waitFor({state:'hidden',timeout:4000});
  assert.equal(apiCalls.find(a=>a.action==='operator_decision').choice,'discuss');
  assert.equal(apiCalls.some(a=>a.action==='prepare_call'),false);
 });
 await check('review, approve, attribute and undo a scoped improvement at 320px',async()=>{
  await fresh('',{viewport:{width:320,height:740}});
  learning.improvement=trialFixture('proposed');
  Object.assign(state,{training_private:true,review_available:true,calls:[historyCall(incomingId,{conversation_id:10,agent_id:2})]});
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await page.getByRole('tab',{name:'Recent calls',exact:true}).click();
  await page.getByRole('button',{name:'Review call',exact:true}).click();
  const post=page.locator('.vp3-post-call'),card=post.locator('.vp3-improvement');
  const act=async name=>card.getByRole('button',{name,exact:true}).click({timeout:3500});
  const instruction=card.getByLabel('Change to try');await instruction.waitFor({timeout:3500});
  assert.equal(await instruction.inputValue(),'Ask early <img src=x>');
  assert.equal(await post.locator('img,script').count(),0);
  assert.equal(await post.getByLabel('I used this change').count(),0);
  assert.equal(apiCalls.some(c=>c.mode==='improvement'),false);
  await act('Dismiss suggestion');await act('Restore dismissed suggestions');
  await instruction.fill('Check the names before closing');
  await post.getByLabel('Private notes',{exact:true}).fill('Do not share');
  await act('Try on 3 calls');await card.getByText('Trial in progress').waitFor({timeout:3500});
  const approved=apiCalls.find(c=>c.decision==='start');
  assert.equal(approved.instruction,'Check the names before closing');assert.equal(approved.notes,undefined);
  assert.equal(approved.token,'token-restore');assert.equal(approved.binding,'a'.repeat(64));
  assert.equal(await post.getByLabel('Private notes',{exact:true}).inputValue(),'Do not share');
  assert.equal(await post.getByLabel('I used this change').count(),0,'approval is not evidence of use on this past call');
  await post.getByRole('button',{name:'Back to Phone'}).click();
  state.calls=[historyCall(outgoingId,{conversation_id:10,agent_id:2})];learning.improvement.can_use=true;
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await page.getByRole('button',{name:'Review call',exact:true}).click();
  const used=post.getByLabel('I used this change');await used.waitFor({timeout:3500});
  assert.equal(await used.isChecked(),false);await used.check();
  assert.equal(await post.getByLabel('Objective 2',{exact:true}).inputValue(),'Who will attend?');
  await post.getByLabel('Result 2',{exact:true}).selectOption('achieved');
  await post.getByRole('button',{name:'Save call feedback'}).click();await post.getByRole('button',{name:'See trial results'}).click({timeout:3500});
  assert.equal(apiCalls.find(c=>c.mode==='learn').improvement_used,'trial-a');
  assert.match(await card.innerText(),/33 percentage points higher/);
  assert.doesNotMatch(await post.innerText(),/Approved trial/);
  assert.ok(await post.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  await act('Keep in briefings');await post.getByText('Approved guidance').waitFor({timeout:3500});
  page.once('dialog',dialog=>dialog.accept());await act('Remove from briefings');
  await post.getByText(/Change removed/).waitFor({timeout:3500});
  assert.doesNotMatch(await post.innerText(),/Check the names before closing|Approved guidance/);
  assert.deepEqual(apiCalls.filter(c=>c.mode==='improvement').map(c=>c.decision),['skip','restore','start','keep','stop']);
  assert.equal(apiCalls.some(c=>['prepare_call','assign_scheduled_operator','save_phone_contact_schedule','save_operator_consent'].includes(c.action)),false);
 });
 for(const keep of [true,false])await check('post-call review and private briefing at mobile width · carry notes '+keep,async()=>{
  await fresh('',{viewport:{width:320,height:740}});await enable();await call();
  const peer='+16025550555';
  const contact={id:18,name:'Alex',phone_e164:peer,email:'alex@example.test',revision:'c'.repeat(64)};
  Object.assign(state,{training_private:true,review_available:true,contacts:[contact],calls:[{public_id:outgoingId,peer_e164:peer,number_id:1,agent_id:2,conversation_id:10,state:'answered',direction:'outbound'}]});
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const drawer=page.locator('.vp3-phone-panel'),post=drawer.locator('.vp3-post-call');
  await drawer.getByRole('button',{name:'Open live call canvas'}).click();
  await drawer.getByLabel('Private call notes').fill('Private quote');
  if(keep)await drawer.getByLabel('Keep these notes').check();
  if(keep)await drawer.locator('.vp3-call-tools').getByRole('button',{name:'Hang up'}).click();
  else await page.evaluate(()=>phoneFixture.calls.at(-1).emit('disconnect'));
  const notes=post.getByLabel('Private notes',{exact:true});
  await notes.waitFor({timeout:4000});assert.equal(await notes.inputValue(),keep?'Private quote':'');
  assert.deepEqual(apiCalls.filter(a=>a.action==='operator_review').map(a=>a.mode),['load']);
  await post.getByLabel('Call summary').fill('Unsent draft');
  state.calls[0].state='completed';state.calls[0].saved_report='Recorded follow-up <img src=x>';
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await post.getByRole('button',{name:'Check call result'}).click();
  const goal=post.getByLabel('Objective 1',{exact:true});await goal.waitFor({timeout:3000});assert.equal(await goal.inputValue(),'Which day?');
  assert.equal(await post.getByLabel('Result 1',{exact:true}).inputValue(),'unknown');
  assert.equal(await post.getByLabel('Call summary').inputValue(),'Unsent draft');
  assert.equal(await post.locator('img').count(),0);
  assert.equal(await post.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true);
  await post.getByRole('button',{name:'Save review'}).click();
  await post.getByText('Review saved.',{exact:false}).waitFor({timeout:3000});
  await post.getByLabel('Follow-up title').fill('Confirm delivery');
  await post.getByRole('button',{name:'Create task'}).click();
  await post.getByText(/#72/).waitFor({timeout:3000});
  assert.equal(apiCalls.find(a=>a.mode==='task').notes,undefined);
  if(keep){
   await post.getByLabel('Result 1',{exact:true}).selectOption('partial');
   await post.getByLabel('Carry forward an open objective').selectOption('0');
   await post.getByLabel('What worked').fill('Two dates');await post.getByLabel('What to try next').fill('Get names first');
   await post.getByLabel('Strategy used on this call').selectOption('method:1');
   assert.equal(apiCalls.some(a=>a.mode==='learn'),false);
   await post.getByRole('button',{name:'Save call feedback'}).click();
   await post.getByText(/Feedback saved/).waitFor({timeout:3000});
   const sent=apiCalls.find(a=>a.mode==='learn');
   assert.deepEqual(sent.goals,[{text:'Which day?',status:'partial'},{text:'Confirm the date',status:'unknown'}]);
   assert.equal(sent.used,'method:1');assert.doesNotMatch(JSON.stringify(sent),/Private quote|Unsent draft/);
   await post.getByLabel('Result 1',{exact:true}).selectOption('achieved');
   await post.getByRole('button',{name:'Save call feedback'}).click();
   await post.getByRole('button',{name:'Save call feedback'}).waitFor();
   await post.getByText(/Feedback saved/).waitFor({timeout:3000});
   assert.deepEqual(apiCalls.filter(a=>a.mode==='learn').map(a=>[a.revision,a.goals[0].status]),[[0,'partial'],[1,'achieved']]);
   await post.getByRole('button',{name:'Draft strategy from feedback'}).click();
   assert.equal(await post.getByLabel('Approach',{exact:true}).inputValue(),'Two dates\nGet names first');
   assert.equal(apiCalls.some(a=>a.mode==='strategy'),false);
   await post.getByLabel('Strategy name').fill('Dates first');await post.getByRole('button',{name:'Save strategy'}).click();
   await post.getByText(/Strategy saved/).waitFor({timeout:3000});
   page.once('dialog',d=>d.accept());await post.getByRole('button',{name:'Delete strategy'}).click();
   await post.getByText(/Strategy deleted/).waitFor({timeout:3000});
   page.once('dialog',d=>d.accept());await post.getByRole('button',{name:'Forget call feedback'}).click();
   await post.getByText(/Feedback erased/).waitFor({timeout:3000});
   assert.equal(apiCalls.find(a=>a.mode==='forget').revision,2);
   assert.equal(await notes.inputValue(),'Private quote');assert.equal(await post.getByLabel('What worked').inputValue(),'');
  }
  await post.getByRole('button',{name:'Back to Phone'}).click();
  await drawer.getByRole('tab',{name:'Contacts'}).click();
  await drawer.getByRole('button',{name:'Prepare call'}).first().click();
  await post.getByText('Review the quote').waitFor({timeout:3000});
  assert.match(await post.innerText(),/2 achieved · 1 partial · 0 missed · 1 not assessed/);
  assert.match(await post.innerText(),/Consider Ask early/);assert.equal(await post.locator('img').count(),0);
  assert.equal((await post.innerText()).includes('Private quote'),false);
  assert.equal(apiCalls.filter(a=>a.action==='prepare_call').length,1);
  state.training_private=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await post.innerText(),'');
 });
 for(const choice of ['agent','voicemail','answer','cancel'])await check('incoming review before '+choice+' owns no microphone and addresses only this ringing call',async()=>{
  await fresh('',{viewport:{width:320,height:740}});await enable();await closeDrawer();
  const peer='+16025550444';
  state.calls=[historyCall(incomingId,{peer_e164:peer,conversation_id:10,state:'ringing',incoming_routing_available:true})];
  state.training_private=true;
  state.calls_to_return=[{public_id:'8'.repeat(32),number_id:8,peer_e164:peer,attempts:99,anchor:1},{public_id:'7'.repeat(32),number_id:1,peer_e164:peer,attempts:2,anchor:5}];
  await page.evaluate(async()=>{await VP3PhoneWorkspaceV1.refresh();phoneFixture.ringing=phoneFixture.incoming();});
  await page.locator('.vp3-phone-callbar').getByRole('button',{name:'Review caller'}).click({timeout:3500});
  const drawer=page.locator('.vp3-phone-panel'),live=drawer.locator('.vp3-call-canvas'),tools=drawer.locator('.vp3-call-tools');
  assert.match(await live.innerText(),/2 missed calls/);assert.doesNotMatch(await live.innerText(),/99 missed calls/);
  assert.equal(await page.evaluate(()=>phoneFixture.claims),0);assert.equal(apiCalls.some(c=>['bind_call','route_incoming'].includes(c.action)),false);
  assert.ok(await tools.evaluate(n=>n.scrollWidth<=n.clientWidth+1));
  if(choice==='answer'){
   await tools.getByRole('button',{name:'Answer',exact:true}).click();
   await live.getByLabel('Private call notes').waitFor({timeout:3500});
   assert.equal(await page.evaluate(()=>phoneFixture.claims),1);
   await tools.getByRole('button',{name:'Hang up'}).click();
  }else if(choice==='cancel'){
   await page.evaluate(()=>phoneFixture.ringing.emit('cancel'));
  }else{
   await drawer.screenshot({path:path.join(root,'tests/artifacts/operator-incoming.png')});
   await tools.getByRole('button',{name:choice==='agent'?'Send to Agent':'Send to voicemail',exact:true}).click();
  }
  await live.waitFor({state:'hidden',timeout:3500});
  assert.equal(await page.evaluate(()=>phoneFixture.claims===phoneFixture.releases),true);
  assert.equal(await page.evaluate(()=>phoneFixture.claims),choice==='answer'?1:0);
  assert.deepEqual(apiCalls.filter(c=>c.action==='route_incoming').map(c=>c.destination),['answer','cancel'].includes(choice)?[]:[choice]);
 });
 await check('private briefing uses only verified line and Chat evidence, Calendar and agenda, even across late reads',async()=>{
  await fresh('',{viewport:{width:320,height:740}});await enable();await call();
  learning.improvement=trialFixture('trying');
  const peer='+16025550555',scope={peer_e164:peer,agent_id:2,conversation_id:10};
  const prior={...scope,public_id:'d'.repeat(32),number_id:1,created_at:'2026-12-11T00:00:00Z',direction:'inbound',state:'completed',saved_report:'Pickup confirmed <img src=x>'};
  const vm={...scope,kind:'voicemail',id:'job-77',call_id:prior.public_id,phone_number_id:1,created_at:prior.created_at,transcript:'Meet at the front desk.',state:'ready'};
  contactDetail={id:18,name:'Alex',phone_e164:peer,relationship:'Supplier',notes:'Do not include private notes',revision:'b'.repeat(64)};
  briefAgenda={topics:'Delivery window',questions:'Which entrance?'};
  contactSchedules=[{event_id:90,revision:'d'.repeat(64),recurrence:'none',date:'2026-12-16',time:'11:20',duration_minutes:5,editable:true,timezone:'America/Phoenix',objectives:'Confirm counts',next_label:'Wed 11:20',url:'/calendar-event.php?id=90',execution_enabled:false}];
  const wrong=(row,overrides)=>overrides.map((patch,i)=>({...row,id:'job-'+(81+i),public_id:String(i+1).repeat(32),saved_report:'Unrelated report',transcript:'Unrelated voicemail',...patch}));
  Object.assign(state,{training_private:true,review_available:true,contact_details_ready:true,contacts:[contactDetail],
   calls:[{...scope,public_id:outgoingId,number_id:1,created_at:'2026-12-12T00:00:00Z',state:'answered',direction:'outbound'},
    ...wrong(prior,[{number_id:2},{conversation_id:11},{agent_id:3},{peer_e164:'+16025550666'},{owner_test:true},{connected_phone:true}]),prior],
   voicemails:[...wrong(vm,[{phone_number_id:2},{conversation_id:11},{agent_id:3},{error_code:'recording_unavailable'}]),vm],
   calls_to_return:[{...scope,public_id:prior.public_id,number_id:1,attempts:2,anchor:50,scheduled_at:'2026-12-16T17:00:00Z'}]});
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const panel=page.locator('.vp3-phone-panel'),live=panel.locator('.vp3-call-canvas');
  const open=panel.getByRole('button',{name:'Open live call canvas',exact:true}),show=live.getByRole('button',{name:'Show private briefing'});
  await open.click();assert.equal(apiCalls.filter(c=>c.action==='phone_contact_detail').length,0);
  const before=apiCalls.length;await show.click();
  const brief=live.getByLabel('Private call briefing');await brief.getByText('Confirm counts',{exact:true}).waitFor({timeout:4000});
  const text=await brief.innerText();
  for(const phrase of ['Pickup confirmed <img src=x>','Meet at the front desk.','2 missed calls','Delivery window','Which entrance?','Wed 11:20'])assert.ok(text.includes(phrase),phrase);
  assert.doesNotMatch(text,/Unrelated|Do not include/);assert.equal(await brief.locator('img,script').count(),0);
  assert.match(text,/Approved trial/);assert.match(text,/Ask early <img src=x>/);
  assert.match(text,/Ask about the truck/);assert.match(text,/Consider Ask early/);
  assert.deepEqual(apiCalls.slice(before).filter(c=>!['phone_contact_detail','state'].includes(c.action)).map(c=>[c.action,c.mode]),[['operator_review','brief']]);
  assert.ok(await panel.evaluate(p=>p.scrollWidth<=p.clientWidth+1));await panel.screenshot({path:path.join(root,'tests/artifacts/operator-brief.png')});
  await brief.getByRole('button',{name:'View original voicemail'}).click();
  assert.ok(await page.locator('[data-delivery-voicemail="job-77"]').evaluate(el=>el===document.activeElement));
  await open.click();state.training_private=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await show.count(),0);
  state.training_private=true;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  contactDetail.phone_e164='+16025550888';await show.click();await brief.getByText(/Could not verify/).waitFor({timeout:4000});
  assert.doesNotMatch(await brief.innerText(),/Delivery window|Confirm counts/);await live.getByRole('button',{name:'Hide private briefing'}).click();
  contactDetail.phone_e164=peer;
  let release;briefGate={seen:false,promise:new Promise(resolve=>release=resolve)};
  try{
   await show.click();for(let i=0;!briefGate.seen;i++){if(i>100)throw Error('Brief read never started');await page.waitForTimeout(10);}
   const response=page.waitForResponse(r=>r.url().includes('phone_contact_detail'));
   await panel.locator('.vp3-call-tools').getByRole('button',{name:'Hang up'}).click();release();await response;
   assert.equal(await brief.count(),0);assert.equal(await live.innerText(),'');
  }finally{release();briefGate=null;briefAgenda=null;}
 });
 await check('live call canvas uses the same line and media, guards private drafts and clears notes on hangup',async()=>{
  await fresh();await enable();await call();
  await page.evaluate(()=>{
   window.canvasDrafts=[];window.testScope={owner:1,agent:2,conversation:10};
   window.STONEFELLOW_CHAT_CONTINUITY={phoneCameraScope:()=>testScope,stageSpecialistPrompt:(message,cid)=>{canvasDrafts.push({message,cid});return true;}};
   phoneFixture.calls.at(-1).sendDigits=digit=>phoneFixture.digit=digit;
  });
  state.operator_live={available:true,eligible:true,call_id:outgoingId,state:'off',reason:''};captionCalls=[];
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const panel=page.locator('.vp3-phone-panel'),open=panel.getByRole('button',{name:'Open live call canvas',exact:true});
  const live=panel.locator('.vp3-call-canvas'),tools=panel.locator('.vp3-call-tools');
  const media=()=>page.evaluate(()=>[phoneFixture.connects.length,phoneFixture.claims,phoneFixture.devices.length,fixtureCaptureRequests]);
  const before=await media();
  await open.click();await live.waitFor();assert.equal(captionCalls.length,0);
  const field=live.getByLabel('Private call notes');
  await field.fill('Confirm the revised pickup time.');
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await field.inputValue(),'Confirm the revised pickup time.');
  assert.ok(await field.evaluate(el=>el===document.activeElement));
  await fs.mkdir(path.join(root,'tests/artifacts'),{recursive:true});
  for(const width of [1280,390,320]){
   await page.setViewportSize({width,height:812});
   assert.ok(await panel.evaluate(p=>[p,...p.querySelectorAll('.vp3-phone-body,.vp3-call-tools,.vp3-call-canvas,.vp3-call-sheet')].every(n=>n.scrollWidth<=n.clientWidth+1)));
   await panel.screenshot({path:path.join(root,'tests/artifacts/operator-canvas-'+width+'.png')});
  }
  await tools.getByRole('button',{name:'Mute',exact:true}).click();
  assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).isMuted()),true);
  await tools.getByRole('button',{name:'Unmute'}).click();
  await tools.getByRole('button',{name:'Keypad'}).click();
  await live.getByRole('button',{name:'Send tone 5'}).click();
  assert.equal(await page.evaluate(()=>phoneFixture.digit),'5');
  await page.keyboard.press('Escape');assert.equal(await live.isVisible(),false);
  await open.click();assert.equal(await field.inputValue(),'Confirm the revised pickup time.');
  await page.evaluate(()=>testScope.conversation=11);
  await live.getByRole('button',{name:'Draft in Agent Chat'}).click();
  assert.equal(await page.evaluate(()=>canvasDrafts.length),0);
  await page.evaluate(()=>testScope.conversation=10);
  await live.getByRole('button',{name:'Draft in Agent Chat'}).click();
  assert.equal(await page.evaluate(()=>canvasDrafts.length),1);
  assert.equal(await page.evaluate(()=>canvasDrafts[0].cid),10);
  await page.locator('.vp3-phone-callbar').getByRole('button',{name:'Live call',exact:true}).click();
  assert.deepEqual(await media(),before);assert.deepEqual(captionCalls,[]);
  await tools.getByRole('button',{name:'Hang up'}).click();
  assert.equal(await live.isVisible(),false);assert.equal(await field.count(),0);
  assert.equal(await page.evaluate(()=>phoneFixture.claims===phoneFixture.releases),true);
  await page.setViewportSize({width:1360,height:900});await call();await open.click();
  assert.equal(await field.inputValue(),'');
  await field.fill('Do not keep after revocation');authorized=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await field.count(),0);assert.equal(await tools.isVisible(),false);
 });
 await fresh();await enable();
 await check('live caller captions require explicit consent, use the existing remote stream and stop without ending the human call',async()=>{
  captionCalls=[];await call();await page.waitForFunction(()=>phoneFixture.calls.at(-1)?.status()==='open');
  await page.evaluate(()=>{
   const remoteAudio=new AudioContext({sampleRate:48000}),destination=remoteAudio.createMediaStreamDestination(),tone=remoteAudio.createOscillator();
   tone.frequency.value=440;const gain=remoteAudio.createGain();gain.gain.value=.05;tone.connect(gain);gain.connect(destination);tone.start();
   phoneFixture.remoteAudio=remoteAudio;phoneFixture.remoteTone=tone;phoneFixture.remoteTrack=destination.stream.getAudioTracks()[0];
   phoneFixture.calls.at(-1).getRemoteStream=()=>destination.stream;
   void remoteAudio.resume();
  });
  state.operator_live={available:true,eligible:true,call_id:outgoingId,state:'off',reason:''};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const drawer=page.locator('.vp3-phone-panel'),caption=drawer.locator('.vp3-phone-live-caption');
  await caption.getByRole('button',{name:'Live transcription',exact:true}).click();
  assert.equal(await caption.getByRole('button',{name:'Start live captions',exact:true}).isDisabled(),true);
  assert.equal(captionCalls.length,0,'Opening consent UI must not authorize capture');
  await caption.getByLabel('Everyone on this call has agreed to live Cloud AI transcription.',{exact:true}).check();
  await caption.getByRole('button',{name:'Start live captions',exact:true}).click();
  await caption.getByText('Live captions on · human call remains in control',{exact:true}).waitFor({timeout:15000});
  await caption.getByText('Fixture caller <script>words</script> I will send $50 tomorrow.',{exact:true}).waitFor({timeout:20000});
  const firstChunk=captionCalls.find(row=>row.action==='chunk');assert.equal(firstChunk.bytes,128000);assert.equal(firstChunk.seq,1);
  assert.equal(captionCalls[0].consent_attested,true);
  assert.equal(await caption.locator('script').count(),0,'Caption content is inert text');
  await drawer.getByRole('button',{name:'Open live call canvas'}).click();
  const canvas=drawer.locator('.vp3-call-canvas');
  await canvas.getByText('Fixture caller <script>words</script> I will send $50 tomorrow.',{exact:true}).first().waitFor();
  assert.equal(await canvas.locator('script').count(),0);
  await canvas.getByText('Confirm who will follow up · Verify the date and time · Confirm the amount').first().waitFor({timeout:3000});
  await canvas.getByRole('button',{name:'Add to private notes'}).first().click();
  assert.match(await canvas.getByLabel('Private call notes').inputValue(),/send \$50 tomorrow/);
  assert.match(await canvas.locator('.vp3-phone-caption-turn time').first().innerText(),/^\d+:\d\d$/);
  assert.match(await drawer.locator('.vp3-call-time-left').innerText(),/\d+:\d\d left/);
  assert.equal(captionCalls.filter(c=>c.action==='start').length,1);
  await drawer.getByRole('button',{name:'Back to Phone'}).click();
  const chatCard=await canonicalCall('liveCaptionCard',outgoingId);
  assert.equal(await chatCard.getByText('Fixture caller <script>words</script> I will send $50 tomorrow.',{exact:true}).count(),1);
  const claims=await page.evaluate(()=>phoneFixture.claims);
  await drawer.getByRole('button',{name:'Open live call canvas'}).click();
  await drawer.getByRole('button',{name:'Stop captions and Agent assistance'}).click();
  assert.equal(await canvas.locator('.vp3-phone-caption-turn').count(),0);
  await drawer.getByRole('button',{name:'Back to Phone'}).click();
  await caption.getByText('Live captions stopped.',{exact:true}).waitFor();
  assert.equal(await drawer.getByRole('button',{name:'Hang up',exact:true}).count(),1);
  assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).status()),'open');
  assert.equal(await page.evaluate(()=>phoneFixture.remoteTrack.readyState),'live','Stop must not end the underlying carrier track');
  assert.equal(await page.evaluate(()=>phoneFixture.claims),claims,'Caption capture cannot acquire another microphone lease');
  assert.equal(await chatCard.getByText('Fixture caller <script>words</script> I will send $50 tomorrow.',{exact:true}).count(),0);
  await drawer.getByRole('button',{name:'Hang up',exact:true}).click();
  await page.evaluate(()=>{phoneFixture.remoteTone.stop();phoneFixture.remoteTrack.stop();void phoneFixture.remoteAudio.close();});
  assert.ok(captionCalls.some(row=>row.action==='stop'));
 });
 await check('private Chat phone setup saves settings and only explicitly starts a bounded owner test',async()=>{
   await fresh();await page.getByRole('button',{name:'My phone in Chat',exact:true}).click();
   const card=page.locator('[data-owner-phone-setup]');await card.getByLabel('Your personal phone number',{exact:true}).waitFor();
   assert.equal(apiCalls.some(c=>['token','prepare_owner_test'].includes(c.action)),false);
   await card.getByLabel('Your personal phone number',{exact:true}).fill('+16025550100');await card.getByRole('button',{name:'Save number',exact:true}).click();
   await card.getByText('Private phone settings saved.',{exact:true}).waitFor();
   await card.getByLabel('Call me with Chat Canvas updates',{exact:true}).check();
   await card.getByRole('button',{name:'Save calling preferences',exact:true}).click();
   await page.waitForFunction(()=>document.querySelector('[data-owner-phone-setup]')?.innerText.includes('Private phone settings saved.'));
   assert.equal(ownerPhone.updates_requested,true);assert.equal(ownerPhone.execution_enabled,false);
   const test=card.getByRole('button',{name:'Test call',exact:true});
   assert.equal(await test.isDisabled(),true);
   await card.getByLabel('This is my phone number. I want one test call (voice charges may apply).',{exact:true}).check();
   await test.evaluate(el=>el.click());assert.equal(apiCalls.some(c=>c.action==='prepare_owner_test'),false);
   // The real Chat page installs the microphone lease before the Twilio SDK.
   // With no lease, the new shortcut must fail closed without requesting a call.
   await test.click();
   await page.locator('.vp3-phone-panel .vp3-phone-notice').getByText('Microphone ownership is unavailable.',{exact:true}).waitFor();
   assert.equal(apiCalls.some(c=>['token','prepare_owner_test'].includes(c.action)),false);
   await closeDrawer();
   await page.evaluate(()=>{
     window.StonefellowVoiceLeaseV122={acquireCapture(){
       let live=true;const streams=new Set();
       return {isCurrent:()=>live,ownStream:s=>{if(!live){s.getTracks().forEach(t=>t.stop());return false;}streams.add(s);return true;},
         release(){if(!live)return;live=false;for(const s of streams)s.getTracks().forEach(t=>t.stop());}};
     }};
   });
   await card.getByLabel('This is my phone number. I want one test call (voice charges may apply).',{exact:true}).check();
   await test.click();
   try{await page.waitForFunction(()=>window.phoneFixture?.connects.length===1);}
   catch(e){console.error('Owner test diagnostic:',JSON.stringify({actions:apiCalls.map(c=>c.action),notice:await page.locator('.vp3-phone-panel .vp3-phone-notice').innerText(),errors}));throw e;}
   assert.equal(apiCalls.filter(c=>c.action==='prepare_owner_test').length,1);
   assert.equal(apiCalls.some(c=>c.action==='prepare_call'),false);
   await page.getByRole('button',{name:'Hang up',exact:true}).click();await closeDrawer();
   ownerPhone.last_test={call_id:outgoingId,state:'completed',received:false,can_confirm:true};
   await card.getByRole('button',{name:'Refresh test status',exact:true}).click();
   await card.getByRole('button',{name:'I received it',exact:true}).click();
   await card.getByText('You confirmed receiving the test call.',{exact:true}).waitFor();
   await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:11,agent_id:2,ready:true}));
   assert.equal(await card.count(),0,'context change removes private form');
 });
 await check('connected profile opens the same Phone drawer and calls only after explicit confirmation',async()=>{
   await fresh();await enable();await closeDrawer();
   await page.evaluate(()=>{
     const map=document.createElement('div');map.id='phone-workspace';document.body.append(map);
     const device={id:'4'.repeat(32),name:'Field phone',status:'approved',agent_chat:{conversation_id:10,agent_id:2},
       communication:{call_permission_saved:true,profile_id:'5'.repeat(32),revision:3,phone_revision:1,phone_masked:'Ending in 0135'}};
     if(!VP3PhoneWorkspaceV1.openConnectedPhone(device))throw Error('Connected phone drawer unavailable');
   });
   const setup=page.locator('[data-connected-phone-call]');
   await setup.getByText('Call Field phone',{exact:true}).waitFor();
   assert.equal(apiCalls.some(c=>c.action==='prepare_connected_call'),false);
   assert.equal(await setup.getByRole('button',{name:'Call connected phone',exact:true}).isDisabled(),true);
   await setup.getByLabel('Place one call to this connected phone',{exact:true}).check();
   await setup.getByRole('button',{name:'Call connected phone',exact:true}).evaluate(el=>el.click());
   assert.equal(apiCalls.some(c=>c.action==='prepare_connected_call'),false);
   await setup.getByRole('button',{name:'Call connected phone',exact:true}).click();
   await page.waitForFunction(()=>window.phoneFixture?.connects.length===1);
   assert.equal(apiCalls.filter(c=>c.action==='prepare_connected_call').length,1);
   assert.equal(apiCalls.some(c=>c.action==='prepare_call'),false);
   await page.getByRole('button',{name:'Hang up',exact:true}).click();
   assert.equal(await setup.getByRole('button',{name:'Call connected phone',exact:true}).isDisabled(),true);
   await setup.getByRole('button',{name:'Close connected phone setup',exact:true}).click();
   assert.equal(await setup.count(),0);
 });
 await check('a restaurant call prefills the existing drawer and requires a fresh user confirmation',async()=>{
   await fresh();await enable();await closeDrawer();
   assert.equal(await page.evaluate(()=>VP3PhoneWorkspaceV1.openPlaceDialer('tel:+16025550137','Northside Tacos')),false);
   assert.equal(await page.evaluate(()=>VP3PhoneWorkspaceV1.openPlaceDialer('+16025550137','Northside Tacos')),true);
   const panel=page.locator('#vp3PhoneWorkspace');
   const name=panel.getByText('Northside Tacos',{exact:true});
   await name.waitFor();
   const input=panel.getByRole('textbox',{name:'Phone number to call'}),form=input.locator('xpath=ancestor::form');
   const call=form.getByRole('button',{name:'Call',exact:true});
   assert.equal(await input.inputValue(),'+16025550137');
   assert.equal(apiCalls.some(c=>c.action==='prepare_call'),false);
   await call.evaluate(button=>button.click());
   await form.evaluate(form=>form.requestSubmit());
   assert.equal(apiCalls.some(c=>c.action==='prepare_call'),false);
   await input.fill('+16025550138');
   assert.equal(await name.isVisible(),false,'editing the number removes the restaurant name');
   await input.fill('+16025550137');
   await input.press('Enter');
   await page.waitForFunction(()=>window.phoneFixture?.connects.length===1);
   const requests=apiCalls.filter(c=>c.action==='prepare_call');
   assert.equal(requests.length,1);
   assert.equal(requests[0].to_number,'+16025550137');
   assert.equal(requests[0].recording_enabled,false);
   assert.equal(await page.evaluate(()=>VP3PhoneWorkspaceV1.openPlaceDialer('+16025550139','Another place')),false);
   await page.getByRole('button',{name:'Hang up',exact:true}).click();
   await closeDrawer();
   await showDrawer();
   assert.equal(await input.inputValue(),'','reopening Phone cannot reuse a dismissed place draft');
   await closeDrawer();
 });
 await check('managed call review is read-only, literal text, source-linked and cleared on Chat switch',async()=>{
   await fresh();
   const id='6'.repeat(32);
   state.calls=[historyCall(id,{transport_kind:'managed_callback',direction:'outbound',connected_phone:true,peer_e164:'',peer_masked:'Ending in 0156',conversation_id:10,browser_control:false})];
   await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
   await page.getByRole('tab',{name:'Recent calls',exact:true}).click();
   const row=page.locator('#vp3PhoneSection-calls .vp3-phone-call');
   await row.getByRole('button',{name:'Review conversation',exact:true}).click();
   const review=row.locator('[data-managed-conversation-review]');
   await review.getByText('Conversation intelligence',{exact:true}).waitFor();
   await review.getByText('Confirm timing.',{exact:true}).waitFor();
   assert.ok((await review.innerText()).includes('Fixture report <img src=x onerror=alert(1)>'));
   assert.equal(await review.locator('img,script').count(),0);
   assert.equal(await review.getByRole('link',{name:'Review original finding',exact:true}).count(),1);
   assert.equal(await review.locator('a[href^="https://untrusted.invalid"]').count(),0);
   assert.equal(apiCalls.filter(c=>c.action==='managed_review').length,1);
   assert.equal(apiCalls.some(c=>['prepare_call','managed_dispatch','save_auto_call_policy'].includes(c.action)),false);
   await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:12,agent_id:2,ready:true}));
   assert.equal(await page.locator('[data-managed-conversation-review]').count(),0);
 });
 await check('call agenda review is private, read-only, source-linked and usable at desktop and narrow phone widths',async()=>{
  for(const viewport of [{width:1360,height:900},{width:320,height:740}]){
   await fresh('',{viewport});await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
   const id='7'.repeat(32);state.operator_objectives_available=true;
   const receipt={kind:'operator_question_preparation_v1',reason:'open_question',pending_count:1,reviewed_count:1,fingerprint:'a'.repeat(64),source_url:'/artist-listening-evidence.php?session=1&item=qa-open',prepared_epoch:1795737600,answer:'PRIVATE RECEIPT ANSWER <img src=x>'};
   state.calls=[historyCall(id,{transport_kind:'browser',direction:'outbound',conversation_id:10,recording_enabled:true,question_preparation:receipt})];state.question_preparation_review=receipt;
   await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await page.getByRole('tab',{name:'Recent calls',exact:true}).click();
   const row=page.locator('#vp3PhoneSection-calls .vp3-phone-call');await row.getByRole('button',{name:'Review call agenda',exact:true}).click();
   const preparation=row.getByRole('region',{name:'Call question preparation',exact:true});await preparation.getByText(/Reviewed answers omitted: 1/).waitFor();
   assert.equal(await preparation.getByRole('link',{name:'Review earlier call finding',exact:true}).count(),1);assert.ok(!(await preparation.innerText()).includes('PRIVATE RECEIPT ANSWER'));
   const diagnostic=await page.evaluate(()=>JSON.stringify(VP3PhoneWorkspaceV1.operatorDiagnostics(10,2)));assert.ok(diagnostic.includes('Last call question preparation'));assert.ok(!diagnostic.includes('PRIVATE RECEIPT ANSWER'));
   const review=row.locator('[data-managed-conversation-review]');await review.getByText('Call agenda review',{exact:true}).waitFor();
   await review.getByText('Answer suggestion · review needed',{exact:true}).waitFor();await review.getByText('Still open',{exact:true}).waitFor();
   await review.getByText('No verified matching answer',{exact:true}).waitFor();
   assert.ok((await review.innerText()).includes('Friday <script>literal</script>'));assert.equal(await review.locator('img,script').count(),0);
   assert.equal(await review.getByRole('link',{name:'Review original Q&A item',exact:true}).count(),2);
   assert.equal(await review.locator('a[href^="https://untrusted.invalid"]').count(),0);
   assert.equal(apiCalls.filter(c=>c.action==='operator_objectives_review').length,1);
   assert.equal(apiMethods.find(c=>c.action==='operator_objectives_review').method,'GET');
   assert.equal(apiCalls.some(c=>['prepare_call','managed_dispatch','save_auto_call_policy','save_operator_agenda'].includes(c.action)),false);
   const bounds=await page.locator('.vp3-phone-panel').evaluate(panel=>({width:panel.clientWidth,scroll:panel.scrollWidth}));assert.ok(bounds.scroll<=bounds.width+1);
   await review.getByText('Call agenda review',{exact:true}).scrollIntoViewIfNeeded();await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-objectives-'+viewport.width+'.png')});
   await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:12,agent_id:2,ready:true}));assert.equal(await page.locator('[data-managed-conversation-review]').count(),0);
  }
 });
 await check('contact editor and daily call reminders fit desktop and phone widths and preserve private details',async()=>{
  for(const viewport of [{width:1360,height:900},{width:390,height:844},{width:320,height:740}]){
   await fresh('',{viewport});state.contact_details_ready=true;state.training_private=state.review_available=true;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
   await page.getByRole('tab',{name:'Contacts',exact:true}).click();await page.getByRole('button',{name:'+ Contact',exact:true}).click();
   const editor=page.getByRole('form',{name:'Add phone contact',exact:true});
   await editor.getByLabel('Name',{exact:true}).fill('Ada <img src=x>');await editor.getByLabel('Phone number',{exact:true}).fill('+16025550812');
   await editor.getByLabel('Relationship',{exact:true}).fill('Friend');await editor.getByLabel('Private notes',{exact:true}).fill('Private project note <script>\nDiscuss next steps.');
   await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await editor.getByLabel('Private notes',{exact:true}).inputValue(),'Private project note <script>\nDiscuss next steps.');
   const layout=await page.locator('.vp3-phone-panel').evaluate(node=>({width:node.clientWidth,scroll:node.scrollWidth,background:getComputedStyle(node).backgroundColor}));assert.ok(layout.scroll<=layout.width+1);assert.equal(layout.background,'rgb(255, 255, 255)');
   await editor.getByRole('button',{name:'Save contact',exact:true}).click();await page.getByRole('button',{name:'+ Scheduled call',exact:true}).waitFor();
   assert.equal(apiCalls.filter(call=>call.action==='save_phone_contact').length,1);assert.equal(apiCalls.find(call=>call.action==='save_phone_contact').relationship,'Friend');
   await page.getByRole('button',{name:'+ Scheduled call',exact:true}).click();const schedule=page.getByRole('form',{name:'Scheduled call',exact:true});
   assert.equal(await schedule.getByRole('checkbox',{name:'Operator makes this call',exact:true}).isChecked(),true);
   await page.clock.setFixedTime(new Date('2026-11-30T17:00:37Z'));
   await schedule.getByLabel('Time zone',{exact:true}).fill('America/Phoenix');await schedule.getByRole('button',{name:'In one minute',exact:true}).click();
   assert.equal(await schedule.getByLabel('First call date',{exact:true}).inputValue(),'2026-11-30');assert.equal(await schedule.getByLabel('Call time',{exact:true}).inputValue(),'10:02','Minute precision rounds up rather than accepting less than sixty seconds');
   await schedule.getByLabel('Time zone',{exact:true}).fill('Pacific/Kiritimati');await schedule.getByRole('button',{name:'In one minute',exact:true}).click();
   assert.equal(await schedule.getByLabel('First call date',{exact:true}).inputValue(),'2026-12-01');assert.equal(await schedule.getByLabel('Call time',{exact:true}).inputValue(),'07:02','The selected timezone controls the local calendar day');
   assert.equal(apiCalls.some(call=>call.action==='save_phone_contact_schedule'),false,'The time preset cannot schedule or dial by itself');
   await schedule.getByLabel('First call date',{exact:true}).fill('2026-12-03');await schedule.getByLabel('Call time',{exact:true}).fill('17:15');await schedule.getByLabel('Time zone',{exact:true}).fill('UTC');
   await schedule.getByLabel('Success means',{exact:true}).fill('Get a quote');
   await schedule.getByLabel('Discussion limits',{exact:true}).fill('Do not book');
   if(viewport.width===320){
    await schedule.getByRole('button',{name:'Review contact preferences'}).click();
    const select=schedule.getByLabel('Open objectives and strategies');
    await select.waitFor({timeout:4000});await select.selectOption('1');
    const draft=schedule.getByLabel('Call notes and objectives',{exact:true}),apply=schedule.getByRole('button',{name:'Add selection to call plan'});
    assert.doesNotMatch(await draft.inputValue(),/Ask before noon/);
    const saved=learning.strategies;learning.strategies=[];
    await apply.click();await schedule.getByText(/suggestion changed/).waitFor({timeout:3000});
    assert.doesNotMatch(await draft.inputValue(),/Ask before noon/);
    learning.strategies=saved;await apply.click();
    await page.waitForFunction(()=>document.querySelector('[data-phone-focus-key="contact-schedule-objectives"]')?.value.includes('Ask before noon'));
    await select.selectOption('1');await apply.click();await schedule.getByText(/Already in your call plan/).waitFor({timeout:3000});
    assert.equal((await draft.inputValue()).split('Ask before noon').length,2);
    learning.improvement=trialFixture('trying');
    await schedule.getByRole('button',{name:'Review contact preferences'}).click();
    await select.selectOption({label:'Approved change · Who will attend?'},{timeout:3500});
    assert.doesNotMatch(await draft.inputValue(),/Ask early/);
    learning.improvement.state='review';await apply.click();
    await schedule.getByText(/suggestion changed/).waitFor({timeout:3500});
    assert.doesNotMatch(await draft.inputValue(),/Ask early/);
    learning.improvement.state='trying';await apply.click();
    await page.waitForFunction(()=>document.querySelector('[data-phone-focus-key="contact-schedule-objectives"]')?.value.startsWith('Who will attend?'));
    assert.match(await draft.inputValue(),/Ask early/);assert.equal(await schedule.locator('img').count(),0);
    assert.equal(apiCalls.some(a=>['save_phone_contact_schedule','prepare_call','assign_scheduled_operator'].includes(a.action)),false);
   }
   await schedule.getByLabel('Repeat',{exact:true}).selectOption('daily');await schedule.getByLabel('Call notes and objectives',{exact:true}).fill('Review progress\nAgree the next step.');
   await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await schedule.getByLabel('Repeat',{exact:true}).inputValue(),'daily');
   assert.match(await page.locator('.vp3-phone-panel').innerText(),/Choose when Operator should call/);assert.equal(apiCalls.some(call=>call.action==='save_phone_contact_schedule'),false);
   await schedule.getByLabel('Repeat',{exact:true}).scrollIntoViewIfNeeded();await fs.mkdir(path.join(root,'tests/artifacts'),{recursive:true});await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-contact-schedule-'+viewport.width+'.png')});
   assert.equal(await page.locator('.vp3-phone-panel').evaluate(node=>node.scrollWidth<=node.clientWidth+1),true);
   await schedule.getByRole('button',{name:'Save scheduled call',exact:true}).click();await page.getByText('Every day',{exact:true}).waitFor();
   assert.match(apiCalls.find(a=>a.action==='save_phone_contact_schedule').objectives,/Discussion limits — Do not book\nSuccess means — Get a quote/);
   contactHistory=[{event_id:91,start_epoch:1796155920,state:'missed',reason:'calling_window'}];
   await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
   await page.locator('.vp3-phone-scheduled-history summary').waitFor();
   if(!await page.locator('.vp3-phone-scheduled-history').evaluate(node=>node.open))await page.locator('.vp3-phone-scheduled-history summary').click();
   assert.match(await page.locator('.vp3-phone-scheduled-history').innerText(),/Call window ended\. Last dialing check: Outside the owner’s saved calling hours/);
   for(let poll=0;poll<10;poll++)await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
   assert.equal(await page.locator('.vp3-phone-contact-schedules').count(),1,'Repeated refreshes retain one Scheduled calls section');
   assert.equal(await page.locator('.vp3-phone-scheduled-call').count(),1,'Repeated refreshes retain one copy of the saved schedule');
   assert.equal(await page.getByRole('button',{name:'+ Scheduled call',exact:true}).count(),1,'The contact drawer has one schedule launcher');
   const saved=apiCalls.find(call=>call.action==='save_phone_contact_schedule');assert.equal(saved.time,'17:15');assert.equal(saved.recurrence,'daily');assert.equal(saved.confirmed,true);assert.equal(saved.contact_revision,'b'.repeat(64));
   assert.equal(await page.locator('.vp3-phone-panel img,.vp3-phone-panel script').count(),0);assert.equal(await page.locator('#chatThread').innerText(),'');
   await page.getByRole('button',{name:'Cancel schedule',exact:true}).click();assert.equal(apiCalls.some(call=>call.action==='cancel_phone_contact_schedule'),false);await page.getByRole('button',{name:'Confirm cancellation',exact:true}).click();await page.getByText('No scheduled calls.',{exact:true}).waitFor();
   await page.getByRole('button',{name:'Back to contacts',exact:true}).click();assert.doesNotMatch(await page.locator('.vp3-phone-panel').innerText(),/Private project note/);assert.ok(apiCalls.every(call=>!['token','prepare_call','save_auto_call_policy'].includes(call.action)));
  }
 });
 await check('missed call recovery previews one replacement and retains results at desktop and narrow phone widths',async()=>{
  for(const viewport of [{width:1360,height:900},{width:320,height:740}]){
   await fresh('',{viewport});state.contact_details_ready=true;state.contacts=[{id:18,name:'Ada',phone_e164:'+16025550812',relationship:'Friend',favorite:false}];
   contactDetail={id:18,name:'Ada',phone_e164:'+16025550812',relationship:'Friend',notes:'Private note',revision:'b'.repeat(64)};
   contactHistory=[{event_id:90,start_epoch:1796155920,state:'missed',reason:'calling_window',description:'The call was outside the saved calling hours.',recovery:{state:'ready',event_id:90,start_epoch:1796155920,revision:'d'.repeat(64),number_id:1,timezone:'America/Phoenix',duration_minutes:3,objectives:'Ask about the project',message:'Save one replacement call; the repeating schedule stays unchanged.'}},
    {event_id:89,start_epoch:1796155320,state:'uncertain',reason:'carrier_uncertain',recovery:{state:'blocked',message:'Carrier acceptance is active or uncertain. Wait for a confirmed call result before retrying.'}}];
   await page.evaluate(async()=>{
    await VP3PhoneWorkspaceV1.refresh();
    VP3PhoneWorkspaceV1.close();
    const message=document.createElement('article');document.getElementById('chatThread').append(message);
    VP3PhoneWorkspaceV1.bindMessage(message,{kind:'scheduled_outcome',call_id:'scheduled:90:1796155920',conversation_id:10,contact_id:18});
   });
   await page.getByRole('button',{name:'View scheduled call result',exact:true}).click();
   await page.getByRole('button',{name:'Retry call',exact:true}).waitFor();assert.equal(await page.getByRole('button',{name:'Retry call',exact:true}).count(),1,'The uncertain call has no retry action');
   await page.getByRole('button',{name:'Reschedule call',exact:true}).click();const form=page.getByRole('form',{name:'Scheduled call',exact:true});
   assert.equal(await form.getByRole('checkbox',{name:'Operator makes this call',exact:true}).isDisabled(),true);assert.equal(await form.getByLabel('Repeat',{exact:true}).inputValue(),'none');assert.equal(await form.getByLabel('Repeat',{exact:true}).isDisabled(),true);
   await form.getByLabel('First call date',{exact:true}).fill('2026-12-03');await form.getByLabel('Call time',{exact:true}).fill('16:15');
   await form.getByRole('button',{name:'Preview call times',exact:true}).click();await form.locator('.vp3-phone-schedule-preview li').waitFor();
   assert.match(await form.locator('.vp3-phone-schedule-preview').innerText(),/2026-12-03 16:15 America\/Phoenix/);assert.equal(await form.locator('.vp3-phone-schedule-preview li').count(),1);
   assert.match(await form.innerText(),/repeating schedule stays unchanged/);assert.equal(apiCalls.some(call=>call.action==='recover_phone_contact_schedule'),false);
   await form.getByRole('button',{name:'Save scheduled call',exact:true}).scrollIntoViewIfNeeded();await page.screenshot({path:path.join(root,'tests/artifacts/phone-recovery-preview-'+viewport.width+'.png')});
   assert.equal(await page.locator('.vp3-phone-panel').evaluate(panel=>panel.scrollWidth<=panel.clientWidth+1),true);
   await form.getByRole('button',{name:'Save scheduled call',exact:true}).click();await page.getByText('Reviewed replacement',{exact:true}).waitFor();
   const history=page.locator('.vp3-phone-scheduled-history');assert.match(await history.innerText(),/outside the saved calling hours/);assert.match(await history.innerText(),/replacement call is already saved/);
   assert.equal(await page.getByRole('button',{name:'Retry call',exact:true}).count(),0);assert.equal(apiCalls.filter(call=>call.action==='recover_phone_contact_schedule').length,1);
   assert.equal(apiCalls.some(call=>['prepare_call','token','save_auto_call_policy'].includes(call.action)),false);assert.equal(await page.evaluate(()=>window.fixtureCaptureRequests),0);
   await page.getByRole('button',{name:'Back to contacts',exact:true}).click();assert.doesNotMatch(await page.locator('.vp3-phone-panel').innerText(),/Ask about the project|Carrier acceptance is active/);
  }
 });
 await check('voicemail settings and trusted greeting capture fit desktop and narrow mobile drawers',async()=>{
  for(const viewport of [{width:1360,height:900},{width:320,height:740}]){
   await fresh('',{viewport});state.voicemail_settings={available:true,number_id:1,revision:0,rings:4,ring_seconds:24,transcribe:false,announce:true,greeting:{present:false,duration_seconds:0,preview_url:''}};
   await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());await page.getByRole('tab',{name:'Voicemail',exact:true}).click();
   const settings=page.locator('.vp3-phone-voicemail-settings');await settings.getByRole('combobox',{name:'Approximate rings before voicemail',exact:true}).waitFor();
   assert.match(await settings.innerText(),/Rings are approximate/);assert.match(await settings.innerText(),/waiting for the server worker/);
   await page.evaluate(()=>{
    const stats=window.vmCapture={claims:0,releases:0,microphones:0,closed:0,tracks:[],node:null};
    window.StonefellowVoiceLeaseV122={acquireCapture(){stats.claims++;let live=true;return {isCurrent:()=>live,ownStream:()=>live,release(){if(live){live=false;stats.releases++;}}};}};
    window.AudioContext=class{constructor(){this.destination={};this.audioWorklet={addModule:async()=>{}};}resume(){return Promise.resolve();}close(){stats.closed++;return Promise.resolve();}createMediaStreamSource(){return {connect(){},disconnect(){}};}};
    window.AudioWorkletNode=class{constructor(){this.port={onmessage:null};stats.node=this;}connect(){}disconnect(){}};
    Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{getUserMedia:async()=>{stats.microphones++;const track={readyState:'live',stop(){this.readyState='ended';}};stats.tracks.push(track);return {getTracks:()=>[track]};}}});
   });
   const record=settings.getByRole('button',{name:'Record greeting',exact:true});await record.evaluate(button=>button.click());assert.equal(await page.evaluate(()=>vmCapture.claims),0,'Scripted clicks cannot start the microphone');
   await record.click();await settings.getByRole('button',{name:'Stop recording greeting',exact:true}).waitFor();await page.waitForFunction(()=>window.vmCapture.node?.port.onmessage&&window.vmCapture.microphones===1);
   await page.evaluate(()=>{for(let i=0;i<10;i++)vmCapture.node.port.onmessage({data:new ArrayBuffer(3200)});});
   await settings.getByRole('button',{name:'Stop recording greeting',exact:true}).click();await settings.getByRole('button',{name:'Save greeting',exact:true}).waitFor();
   assert.deepEqual(await page.evaluate(()=>({claims:vmCapture.claims,releases:vmCapture.releases,microphones:vmCapture.microphones,closed:vmCapture.closed,ended:vmCapture.tracks.every(track=>track.readyState==='ended')})),{claims:1,releases:1,microphones:1,closed:1,ended:true});
   assert.ok((await settings.locator('audio').getAttribute('src')).startsWith('blob:'));
   let uploads=0;await page.route('**/api/phone-voicemail-greeting-v1.php',async route=>{
    uploads++;assert.equal(route.request().method(),'POST');assert.match(route.request().headers()['content-type'],/^multipart\/form-data; boundary=/);assert.ok(route.request().postDataBuffer().includes(Buffer.from('RIFF')));
    state.voicemail_settings={...state.voicemail_settings,revision:1,greeting:{present:true,duration_seconds:1,preview_url:'/api/fixture-audio'}};
    return route.fulfill({json:{ok:true,voicemail_settings:state.voicemail_settings}});
   });
   assert.equal(uploads,0);await settings.getByRole('button',{name:'Save greeting',exact:true}).click();await settings.getByText('Your recorded greeting is active.',{exact:true}).waitFor();assert.equal(uploads,1);
   await settings.getByRole('button',{name:'Record greeting',exact:true}).click();await settings.getByRole('button',{name:'Cancel greeting',exact:true}).click();
   assert.equal(await page.evaluate(()=>vmCapture.claims===vmCapture.releases&&vmCapture.tracks.every(track=>track.readyState==='ended')),true,'Cancel releases the current recording');
   const bounds=await page.locator('.vp3-phone-panel').evaluate(node=>({width:node.clientWidth,scroll:node.scrollWidth}));assert.ok(bounds.scroll<=bounds.width+1,'Voicemail controls fit '+viewport.width+'px');
   const buttons=await settings.locator('button').evaluateAll(nodes=>nodes.map(node=>({width:node.getBoundingClientRect().width,height:node.getBoundingClientRect().height})));assert.ok(buttons.every(button=>button.height>=44&&button.width<=viewport.width),'Greeting actions retain mobile touch targets');
   await settings.scrollIntoViewIfNeeded();await fs.mkdir(path.join(root,'tests/artifacts'),{recursive:true});await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-voicemail-'+(viewport.width===320?'mobile':'desktop')+'.png')});
   assert.equal(apiCalls.some(call=>['prepare_call','save_recording_policy','transcribe_voicemail'].includes(call.action)),false,'Greeting capture cannot create calls or paid transcripts');
  }
 });
 await fresh();await enable();
 await check('both-sided captions and private suggestions use separate consent and never inject Agent speech',async()=>{
  captionCalls=[];await call();await page.waitForFunction(()=>phoneFixture.calls.at(-1)?.status()==='open');
  await page.evaluate(()=>{
   const ctx=new AudioContext({sampleRate:48000}),remote=ctx.createMediaStreamDestination(),local=ctx.createMediaStreamDestination();
   const a=ctx.createOscillator(),b=ctx.createOscillator(),ga=ctx.createGain(),gb=ctx.createGain();ga.gain.value=.05;gb.gain.value=.04;
   a.frequency.value=440;b.frequency.value=880;a.connect(ga);ga.connect(remote);b.connect(gb);gb.connect(local);a.start();b.start();
   const call=phoneFixture.calls.at(-1);call.getRemoteStream=()=>remote.stream;call.getLocalStream=()=>local.stream;
   phoneFixture.dualAudio={ctx,a,b,remote:remote.stream.getAudioTracks()[0],local:local.stream.getAudioTracks()[0]};void ctx.resume();
  });
  state.operator_live={available:true,assist_available:true,eligible:true,call_id:outgoingId,state:'off',reason:''};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const drawer=page.locator('.vp3-phone-panel'),caption=drawer.locator('.vp3-phone-live-caption');
  await caption.getByRole('button',{name:'Live transcription',exact:true}).click();
  assert.equal(await caption.getByLabel(/Include both audio sides/).isChecked(),false);
  assert.equal(await caption.getByLabel(/Everyone agrees that recent captions/).isChecked(),false);
  await caption.getByLabel(/Include both audio sides/).check();
  await caption.getByLabel(/Everyone agrees that recent captions/).check();
  assert.equal(await caption.getByRole('button',{name:'Start live captions',exact:true}).isDisabled(),true,'Both options do not replace base consent');
  await caption.getByLabel('Everyone on this call has agreed to live Cloud AI transcription.',{exact:true}).check();
  await caption.getByRole('button',{name:'Start live captions',exact:true}).click();
  await caption.getByText('Fixture owner words',{exact:true}).first().waitFor({timeout:20000});
  assert.ok(captionCalls.some(row=>row.capture_mode==='both'&&row.suggestions_attested===true));
  assert.ok(captionCalls.some(row=>row.bytes===128000&&row.localBytes===128000));
  assert.equal(captionCalls.filter(row=>row.action==='suggest').length,0,'Captions do not automatically dispatch model requests');
  const originalConnects=await page.evaluate(()=>phoneFixture.connects.length),claims=await page.evaluate(()=>phoneFixture.claims);
  await caption.getByRole('button',{name:'Suggest a response',exact:true}).click();
  await caption.getByText('Ask which detail matters most.',{exact:true}).waitFor({timeout:15000});
  assert.ok(captionCalls.some(row=>row.action==='suggest'&&row.receiptCount>=2));
  assert.equal(await page.evaluate(()=>phoneFixture.connects.length),originalConnects,'Suggestion never creates a carrier session');
  assert.equal(await page.evaluate(()=>phoneFixture.claims),claims,'Dual capture never opens an extra microphone lease');
  const history=caption.getByRole('button',{name:'Show earlier captions',exact:true});
  await history.waitFor({timeout:40000});
  const turns=caption.locator('.vp3-phone-caption-turn');
  assert.equal(await turns.count(),8);
  await history.click();
  assert.ok(await turns.count()>=10,'Earlier pairs are available during this consented call');
  assert.deepEqual(await turns.locator('strong').allTextContents().then(labels=>labels.slice(0,2)),['Caller audio','Your audio']);
  await caption.getByRole('button',{name:'Show recent captions',exact:true}).click();
  assert.equal(await turns.count(),8);
  await page.evaluate(()=>{
   const active=phoneFixture.calls.at(-1);
   active.mute(true);active.emit('mute',true);active.mute(false);active.emit('mute',false);
  });
  await caption.getByText('Both-sided captions stopped when you muted your audio.',{exact:true}).waitFor();
  assert.equal(await turns.count(),0,'A quick SDK mute clears even the earlier transcript');
  assert.equal(await caption.getByText('Ask which detail matters most.',{exact:true}).count(),0);
  assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).status()),'open');
  assert.equal(await page.evaluate(()=>phoneFixture.dualAudio.local.readyState),'live','Stopping derived capture does not stop the existing phone track');
  await drawer.getByRole('button',{name:'Hang up',exact:true}).click();
  await page.evaluate(()=>{const d=phoneFixture.dualAudio;d.a.stop();d.b.stop();d.remote.stop();d.local.stop();void d.ctx.close();});
  assert.ok(captionCalls.some(row=>row.action==='stop'));
 });
 for(const alongsideHumans of [false,true])await check(alongsideHumans?'the Agent remains available across the call until removed while both humans stay connected':'owner-approved synthetic voice requires review and a separate play click; takeover restores the live human track',async()=>{
  await fresh();
  captionCalls=[];state.operator_live={available:true,assist_available:true,voice_available:true,eligible:false,call_id:'',state:'off',reason:''};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await page.getByRole('button',{name:'Prepare Agent voice for browser calls',exact:true}).click();
  await page.getByRole('button',{name:'Disable prepared Agent voice',exact:true}).waitFor();
  await enable();await call();
  await page.waitForFunction(()=>phoneFixture.voiceFixture?.processor.matches(phoneFixture.calls.at(-1).getLocalStream()));
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.processor.graph.mic.gain.value),1,'Human audio is the initial passthrough');
  assert.equal(await page.evaluate(()=>Boolean(phoneFixture.voiceFixture.processor.speaking)),false);
  state.operator_live={available:true,assist_available:true,voice_available:true,eligible:true,call_id:outgoingId,state:'off',reason:''};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const drawer=page.locator('.vp3-phone-panel'),caption=drawer.locator('.vp3-phone-live-caption');
  await caption.getByRole('button',{name:'Live transcription',exact:true}).click();
  await caption.getByLabel(/Include both audio sides/).check();
  await caption.getByLabel(/Everyone agrees that recent captions/).check();
  await caption.getByLabel('Everyone on this call has agreed to live Cloud AI transcription.',{exact:true}).check();
  await caption.getByRole('button',{name:'Start live captions',exact:true}).click();
  await caption.getByText('Fixture owner words',{exact:true}).first().waitFor({timeout:20000});
  await caption.getByRole('button',{name:'Suggest a response',exact:true}).click();
  await caption.getByRole('button',{name:'Review Agent voice response',exact:true}).click();
  assert.equal(await caption.getByRole('button',{name:'Prepare approved voice',exact:true}).isDisabled(),true);
  assert.equal(captionCalls.filter(c=>c.action==='voice_prepare').length,0);
  await caption.getByLabel('Everyone agrees to hear this AI assistant, and I approve the exact script.',{exact:true}).check();
  await caption.getByRole('button',{name:'Prepare approved voice',exact:true}).click();
  await caption.getByRole('button',{name:'Speak approved response',exact:true}).waitFor({timeout:15000});
  assert.equal(captionCalls.filter(c=>c.action==='voice_claim').length,0,'Preparation alone never plays audio');
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.processor.graph.mic.gain.value),1);
  const claims=await page.evaluate(()=>phoneFixture.claims);
  await caption.getByRole('button',{name:alongsideHumans?'Add Agent to call':'Speak approved response',exact:true}).click();
  await caption.getByText('Operator voice · AI speaking',{exact:true}).waitFor();
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.processor.graph.mic.gain.value),alongsideHumans?1:0,'The selected playback mode controls human microphone gain');
  assert.equal(await page.evaluate(()=>Boolean(phoneFixture.voiceFixture.processor.speaking)),true);
  if(alongsideHumans){
   await page.evaluate(()=>phoneFixture.voiceFixture.processor.speaking.source.onended());
   await caption.getByText('Agent response finished. The Agent remains in this call for another approved response.',{exact:true}).waitFor();
   await caption.getByText('Operator voice · In this call',{exact:true}).waitFor();
   assert.equal(await caption.getByRole('button',{name:'Remove Agent from call',exact:true}).count(),1);
   await caption.getByRole('button',{name:'Remove Agent from call',exact:true}).click();
   await caption.getByText('Agent removed. The human call and captions continue.',{exact:true}).waitFor();
  }else{
   await caption.getByRole('button',{name:'Take over now',exact:true}).click();
   await caption.getByText('You took over. AI speech and live assistance stopped.',{exact:true}).waitFor();
  }
  assert.equal(await page.evaluate(()=>Boolean(phoneFixture.voiceFixture.processor.speaking)),false,'Takeover clears the synthetic source immediately');
  await page.waitForFunction(()=>phoneFixture.voiceFixture.processor.graph.mic.gain.value===1,{},{timeout:1500});
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.processor.graph.mic.gain.value),1,'Human microphone returns after the audio render quantum');
  assert.equal(await page.evaluate(()=>Boolean(phoneFixture.voiceFixture.processor.speaking)),false);
  assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).status()),'open');
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.raw.getAudioTracks()[0].readyState),'live');
  assert.equal(await page.evaluate(()=>phoneFixture.claims),claims,'No additional microphone lease');
  assert.equal(captionCalls.filter(c=>c.action==='voice_claim').length,1);
  await drawer.getByRole('button',{name:'Hang up',exact:true}).click();
  await page.evaluate(()=>{const d=phoneFixture.voiceFixture;try{d.a.stop();d.b.stop();}catch(_){}for(const track of d.remote.getTracks())track.stop();});
 });
 for(const speaker of ['caller','owner'])await check(speaker+' interrupts an automatically approved conversation without another microphone or playback click',async()=>{
  await fresh('?inline=1',{viewport:speaker==='owner'?{width:320,height:740}:{width:1360,height:900}});captionCalls=[];
  state.operator_live={available:true,assist_available:true,voice_available:true,participation_available:true,controls_available:true,eligible:false,call_id:'',state:'off',reason:''};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await page.getByRole('button',{name:'Prepare Agent voice for browser calls',exact:true}).click();
  await page.getByRole('button',{name:'Disable prepared Agent voice',exact:true}).waitFor();await enable();await call();
  await page.waitForFunction(()=>phoneFixture.voiceFixture?.processor.matches(phoneFixture.calls.at(-1).getLocalStream()));
  await page.evaluate(()=>{phoneFixture.voiceFixture.a.stop();phoneFixture.voiceFixture.b.stop();});
  const claims=await page.evaluate(()=>phoneFixture.claims);
  state.operator_live={available:true,assist_available:true,voice_available:true,participation_available:true,controls_available:true,eligible:true,call_id:outgoingId,state:'off',reason:''};
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const drawer=page.locator('.vp3-phone-panel'),caption=drawer.locator('.vp3-phone-live-caption');
  await caption.getByRole('button',{name:'Live transcription',exact:true}).click();
  await caption.getByLabel('Caption session limit',{exact:true}).selectOption('240');
  await caption.getByLabel(/Include both audio sides/).check();await caption.getByLabel(/Everyone agrees that recent captions/).check();
  assert.equal(await caption.getByLabel('Caption session limit',{exact:true}).inputValue(),'120');
  await caption.getByLabel('Caption session limit',{exact:true}).selectOption('120');
  assert.equal(await caption.getByRole('button',{name:'Start live captions',exact:true}).isDisabled(),true,'Changing limits requires the consent confirmation again');
  await caption.getByLabel('Everyone on this call has agreed to live Cloud AI transcription.',{exact:true}).check();
  await caption.getByRole('button',{name:'Start live captions',exact:true}).scrollIntoViewIfNeeded();
  await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-caption-limits-'+speaker+'.png')});
  let releaseStart;captionStartGate={seen:false,promise:new Promise(resolve=>releaseStart=resolve),resolve:()=>releaseStart()};
  await caption.getByRole('button',{name:'Start live captions',exact:true}).click();
  for(let i=0;!captionStartGate.seen;i++){if(i>100)throw Error('Caption grant request did not start');await new Promise(resolve=>setTimeout(resolve,10));}
  assert.equal(await caption.getByRole('button',{name:'Conversation mode',exact:true}).count(),0,'Conversation setup cannot appear before its caption grant is ready');
  captionStartGate.resolve();captionStartGate=null;
  await caption.getByRole('button',{name:'Conversation mode',exact:true}).click();
  assert.equal(await caption.getByRole('button',{name:'Let Agent join conversation',exact:true}).isDisabled(),true);
  await caption.getByLabel('AI checks for this call',{exact:true}).selectOption('8');
  await caption.getByLabel('Speech reservations for this call',{exact:true}).selectOption('4');
  await caption.getByRole('button',{name:'Let Agent join conversation',exact:true}).scrollIntoViewIfNeeded();
  await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-conversation-limits-'+speaker+'.png')});
  await caption.getByLabel('Everyone agrees to automatic AI replies and Cloud processing for this conversation.',{exact:true}).check();
  await caption.getByRole('button',{name:'Let Agent join conversation',exact:true}).click();
  await caption.getByText('Agent is speaking. Either person can interrupt.',{exact:true}).waitFor({timeout:20000});
  assert.equal(captionCalls.filter(row=>row.action==='voice_claim').length,1,'Session consent reaches playback without a per-response click');
  assert.equal(captionCalls.filter(row=>row.action==='suggest').length,0,'The manual suggestion path is not used for automatic participation');
  assert.equal(captionCalls.find(c=>c.action==='start').session_seconds,120);
  assert.equal(captionCalls.find(c=>c.action==='participation_start').max_decisions,8);
  assert.equal(captionCalls.find(c=>c.action==='participation_start').max_responses,4);
  assert.match(await caption.locator('[data-operator-balance]').innerText(),/7 AI checks left · 3 speech reservations left/);
  await caption.getByText('Caption processing left: up to 116 seconds for both audio sides.',{exact:true}).waitFor();
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.processor.graph.mic.gain.value),1);
  if(speaker==='caller'){
   await caption.getByRole('button',{name:'Remove Agent from conversation',exact:true}).scrollIntoViewIfNeeded();
   await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-conversation-desktop.png')});
  }
  await page.evaluate(side=>{
   const f=phoneFixture.voiceFixture,ctx=f.processor.context,tone=ctx.createOscillator(),gain=ctx.createGain();
   gain.gain.value=.15;tone.frequency.value=330;tone.connect(gain);gain.connect(side==='owner'?f.rawSink:f.remoteSink);tone.start();f.interruptionTone=tone;
  },speaker);
  await page.waitForFunction(()=>!phoneFixture.voiceFixture.processor.speaking,{},{timeout:2000});
  await caption.getByText('Agent paused for you and is listening.',{exact:true}).waitFor();
  await page.evaluate(()=>phoneFixture.voiceFixture.interruptionTone.stop());
  await caption.getByRole('button',{name:'Images during this call',exact:true}).click();
  assert.equal(await caption.getByLabel('Offer one relevant visual idea during this call',{exact:true}).isChecked(),false);
  assert.equal(await caption.getByLabel('Allow one private app draft during this call',{exact:true}).isChecked(),false);
  await caption.getByLabel('Allow image requests for this call',{exact:true}).check();
  await caption.getByLabel('Send completed images to the caller’s phone Inbox',{exact:true}).check();
  await caption.getByLabel('Offer one relevant visual idea during this call',{exact:true}).check();
  await caption.getByLabel('Allow one private app draft during this call',{exact:true}).check();
  await caption.getByLabel('Send the app draft preview to the caller’s approved phone',{exact:true}).check();
  await caption.getByRole('button',{name:'Save call image settings',exact:true}).click();
  await caption.getByText('Saved. Say: Agent, create an image of…',{exact:true}).waitFor();
  const imageSave=captionCalls.filter(c=>c.action==='images_save').at(-1);assert.equal(imageSave.enabled,true);assert.equal(imageSave.send_to_phone,true);assert.equal(imageSave.visual_suggestions,true);assert.equal(imageSave.apps_enabled,true);assert.equal(imageSave.app_phone_enabled,true);
  assert.equal(await page.evaluate(()=>VP3PhoneContinuityV1.isOwner()),true,'PR1000 call-image grants work with the actual inline calling coordinator');
  await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:77,agent_id:2,ready:true}));
  assert.equal(await page.evaluate(()=>VP3PhoneWorkspaceV1.continuitySnapshot().scope.conversation_id),10,'An active image-capable call retains its original Chat');
  await caption.getByRole('button',{name:'Close image settings',exact:true}).click();await caption.getByRole('button',{name:'Images during this call',exact:true}).click();
  assert.equal(captionCalls.filter(c=>c.action==='images_status').at(-1).conversation_id,10,'Image settings continue to address the original call rather than the newly selected Chat');
  await caption.getByText('Checking image permissions…',{exact:true}).waitFor({state:'hidden'});
  const stopsBeforeClose=captionCalls.filter(c=>c.action==='participation_stop'||c.action==='stop').length;
  await drawer.getByRole('button',{name:'Close phone workspace',exact:true}).click();
  await page.locator('.vp3-phone-callbar').getByRole('button',{name:'Open Phone',exact:true}).click();
  assert.equal(captionCalls.filter(c=>c.action==='participation_stop'||c.action==='stop').length,stopsBeforeClose,'Closing Phone preserves the consented Agent session and call-image grant');
  assert.equal(await caption.getByLabel('Allow image requests for this call',{exact:true}).isChecked(),true);
  for(const label of ['Offer one relevant visual idea during this call','Allow one private app draft during this call','Send the app draft preview to the caller’s approved phone'])assert.equal(await caption.getByLabel(label,{exact:true}).isChecked(),true,'The exact call retains its saved '+label);
  assert.equal(captionCalls.filter(c=>c.action==='voice_prepare').length,1,'Image settings cannot create another speech reservation');

  assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).status()),'open');
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.raw.getAudioTracks()[0].readyState),'live');
  assert.equal(await page.evaluate(()=>phoneFixture.voiceFixture.remote.getAudioTracks()[0].readyState),'live');
  assert.equal(await page.evaluate(()=>phoneFixture.claims),claims);
  await caption.getByRole('button',{name:'Pause Agent',exact:true}).click();
  await caption.getByText('Agent paused. Captions and the session clock continue.',{exact:true}).waitFor();
  const usedWhilePaused=captionCalls.filter(row=>row.action==='voice_prepare').length;
  const pausedAudio=await page.evaluate(()=>{const f=phoneFixture.voiceFixture;return {speaking:Boolean(f.processor.speaking),microphoneGain:f.processor.graph.mic.gain.value,
   owner:f.raw.getAudioTracks()[0].readyState,caller:f.remote.getAudioTracks()[0].readyState,call:phoneFixture.calls.at(-1).status()};});
  assert.deepEqual(pausedAudio,{speaking:false,microphoneGain:1,owner:'live',caller:'live',call:'open'});
  assert.match(await caption.locator('[data-operator-balance]').innerText(),/7 AI checks left · 3 speech reservations left/);
  if(speaker==='owner'){
   await page.setViewportSize({width:320,height:740});await caption.getByRole('button',{name:'Remove Agent from conversation',exact:true}).scrollIntoViewIfNeeded();
   await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-conversation-mobile.png')});
   const layout=await drawer.evaluate(panel=>({width:panel.clientWidth,scroll:panel.scrollWidth}));assert.ok(layout.scroll<=layout.width+1,'Session controls fit the phone drawer');
  }
  await caption.getByRole('button',{name:'Resume Agent',exact:true}).click();
  await caption.getByText('Agent resumed. Ask a new question as Agent or VP3.',{exact:true}).waitFor();
  assert.equal(captionCalls.filter(row=>row.action==='voice_prepare').length,usedWhilePaused,'Resume cannot replay an earlier caption');
  if(speaker==='owner'){
   await drawer.getByRole('button',{name:'Open live call canvas',exact:true}).click();
   const liveTools=drawer.locator('.vp3-call-tools');
   assert.ok(await liveTools.evaluate(n=>n.scrollWidth<=n.clientWidth+1));
   await liveTools.getByRole('button',{name:'Take over',exact:true}).click();
   await drawer.locator('.vp3-call-canvas').getByText('Agent removed. The human call and captions continue.',{exact:true}).waitFor();
   await drawer.getByRole('button',{name:'Back to Phone'}).click();
  }else await caption.getByRole('button',{name:'Remove Agent from conversation',exact:true}).click();
  await caption.getByText('Agent removed. The human call and captions continue.',{exact:true}).waitFor();
  const paid=captionCalls.filter(row=>row.action==='voice_prepare').length;await page.waitForTimeout(300);
  assert.equal(captionCalls.filter(row=>row.action==='voice_prepare').length,paid);
  assert.equal(await page.evaluate(()=>phoneFixture.calls.at(-1).status()),'open');
  await page.evaluate(()=>VP3PhoneWorkspaceV1.contextChanged({conversation_id:10,agent_id:2,ready:true}));
  await drawer.getByRole('button',{name:'Hang up',exact:true}).click();
  assert.equal(await page.evaluate(()=>VP3PhoneWorkspaceV1.continuitySnapshot().scope.conversation_id),10,'Returning to the original Chat clears the obsolete deferred context after hangup');
  await page.evaluate(()=>{for(const track of phoneFixture.voiceFixture.remote.getTracks())track.stop();});
 });
 await check('assigned account registers automatically, saved Off survives navigation and On follows Chat changes without capture',async()=>{
  await fresh('',{browserCalling:true});await page.waitForFunction(()=>window.phoneFixture?.devices.length===1);
  assert.deepEqual(await page.evaluate(()=>({capture:fixtureCaptureRequests,claims:phoneFixture.claims,dials:phoneFixture.connects.length})),{capture:0,claims:0,dials:0});
  await page.getByRole('button',{name:'Turn off browser calls',exact:true}).click();
  await page.getByRole('button',{name:'Turn on browser calls',exact:true}).waitFor();assert.equal(state.browser_calling.enabled,false);
  assert.equal(await page.evaluate(()=>phoneFixture.devices[0].destroyed),true);assert.equal(apiCalls.filter(row=>row.action==='set_browser_calling').length,1);
  await page.reload();await page.getByRole('button',{name:'Phone',exact:true}).click();await page.getByRole('button',{name:'Turn on browser calls',exact:true}).waitFor();
  assert.equal(await page.evaluate(()=>window.phoneFixture?.devices.length||0),0);
  await page.getByRole('button',{name:'Turn on browser calls',exact:true}).click();await page.waitForFunction(()=>window.phoneFixture?.devices.length===1);
  await page.evaluate(()=>{window.currentConversation=11;window.VP3PhoneWorkspaceV1.contextChanged({conversation_id:11,agent_id:2,ready:true});});
  await page.waitForFunction(()=>window.phoneFixture?.devices.length===2&&window.phoneFixture.devices[0].destroyed);
  assert.equal(state.browser_calling.enabled,true);assert.equal(apiCalls.filter(row=>row.action==='set_browser_calling').length,2);
  assert.deepEqual(await page.evaluate(()=>({capture:fixtureCaptureRequests,claims:phoneFixture.claims,dials:phoneFixture.connects.length})),{capture:0,claims:0,dials:0});
 });
 if(actualState)await check('the unmodified PHP projection renders both voicemail namespaces and saved processing policy',async()=>{
  assert.ok(actualUi?.button&&actualUi?.config,'The actual PHP header and runtime configuration are mandatory with the real projection');
  assert.ok(actualState.numbers.length>0);assert.ok(actualState.voicemails.some(row=>/^job-/.test(row.id)));assert.ok(actualState.voicemails.some(row=>/^legacy-/.test(row.id)));
  await page.close();page=await browser.newPage({viewport:{width:1360,height:900}});page.on('pageerror',e=>errors.push(e.message));
  const origin=new URL(actualUi.config.endpoint).origin;
  await page.route(origin+'/**',async route=>{
   const url=new URL(route.request().url());
   if(url.pathname==='/phone-workspace-v1.js')return route.fulfill({contentType:'text/javascript',body:source});
   if(url.pathname==='/phone-workspace-v1.css')return route.fulfill({contentType:'text/css',body:css});
   if(shellStyles.has(url.pathname))return route.fulfill({contentType:'text/css',body:shellStyles.get(url.pathname)});
   if(url.pathname===new URL(actualUi.config.endpoint).pathname){
    if(route.request().method()==='POST'){assert.equal(route.request().postDataJSON().action,'token');return route.fulfill({status:503,json:{ok:false,error:'phone_browser_not_ready'}});}
    return route.fulfill({json:{ok:true,state:actualState}});
   }
   if(url.pathname===new URL(actualUi.config.sdk_url).pathname)return route.fulfill({contentType:'text/javascript',body:actualSdk});
   return route.fulfill({contentType:'text/html',body:fixtureHead+headerShell(actualUi.button)+'<section id="chatThread" class="chat-thread"></section><script>window.VP3_PHONE_WORKSPACE_V1='+JSON.stringify(actualUi.config)+';</script><script src="/phone-workspace-v1.js"></script>'});
  });
  await page.goto(origin+'/phone-fixture');await page.getByRole('button',{name:'Phone',exact:true}).click();await page.getByLabel('Selected phone number',{exact:true}).waitFor();
  const actualIcon=page.locator('[data-phone-workspace-toggle] svg');assert.equal(await actualIcon.getAttribute('width'),'18');assert.equal(await actualIcon.getAttribute('height'),'18');assert.equal(await page.locator('[data-phone-workspace-toggle]').getAttribute('aria-controls'),await page.locator('.vp3-phone-workspace').getAttribute('id'));
  assert.equal(await page.getByLabel('Selected phone number',{exact:true}).inputValue(),String(actualState.selected_number_id));
  assert.ok(actualState.calls.some(row=>/^legacy-/.test(row.public_id||row.call_id)),'The actual ledger includes historical calls');await page.getByRole('tab',{name:'Recent calls',exact:true}).click();assert.equal(await page.locator('#vp3PhoneSection-calls > article').count(),actualState.calls.length,'Every canonical call renders once, including private review cards');await page.getByRole('tab',{name:'Connections',exact:true}).click();
  const trainingLink=page.getByRole('link',{name:'Specialist Training',exact:true});
  assert.equal(new URL(await trainingLink.getAttribute('href')).searchParams.get('number_id'),String(actualState.selected_number_id));
  assert.equal(await trainingLink.getAttribute('target'),'_blank');
  assert.equal(await page.getByLabel('Enable Cloud transcription and analysis for recorded calls',{exact:true}).isChecked(),actualState.post_call_policy.enabled);
  for(const voicemail of actualState.voicemails)await page.evaluate(row=>{const host=document.createElement('article');host.className='message assistant';host.innerHTML='<div class="message-avatar">S</div><div class="message-body"><div class="message-role">Agent</div><div class="message-text">Saved voicemail.</div></div>';document.getElementById('chatThread').append(host);window.VP3PhoneWorkspaceV1.bindMessage(host,{kind:'voicemail',call_id:row.call_id,voicemail_id:row.id});},voicemail);
  await page.getByRole('tab',{name:'Voicemail',exact:true}).click();
  assert.equal(await page.locator('.vp3-phone-section:not([hidden]) .vp3-phone-voicemail').count(),actualState.voicemails.length);
  assert.equal(await page.locator('#chatThread .vp3-phone-voicemail').count(),actualState.voicemails.length);
  const expectedAudio=actualState.voicemails.filter(row=>{try{return new URL(row.audio_url,origin).origin===origin&&Boolean(row.audio_url);}catch(_){return false;}});
  assert.equal(await page.locator('#chatThread .vp3-phone-voicemail audio').count(),expectedAudio.length,'Actual authenticated audio URLs are preserved as usable same-origin sources');
  assert.deepEqual((await page.locator('#chatThread .vp3-phone-voicemail audio').evaluateAll(nodes=>nodes.map(n=>n.src))).sort(),expectedAudio.map(row=>new URL(row.audio_url,origin).href).sort());
  for(const row of actualState.voicemails){if(row.transcript_url)assert.ok((await page.locator('#chatThread .vp3-phone-report').evaluateAll(nodes=>nodes.map(n=>n.href))).includes(row.transcript_url));}
  for(const row of actualState.voicemails){if(row.transcript)assert.ok((await page.locator('#chatThread').innerText()).includes(row.transcript));}
  assert.equal(await page.locator('.vp3-phone-voicemail a[href^="javascript:"],.vp3-phone-voicemail audio[src^="javascript:"]').count(),0);
  await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-real-projection.png')});
 });
 await check('desktop coaching is private, manual and reversible without captions or extra model access',async()=>{
  await fresh();captionCalls=[];await enable();await call();
  // Drain the SDK accept refresh before the fixture publishes the signed answered state.
  // Concurrent refreshes deliberately share the same previous snapshot.
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const peer='+16025550555',contact={id:18,name:'Alex',phone_e164:peer,revision:'c'.repeat(64)};
  Object.assign(state,{training_private:true,review_available:true,contacts:[contact],calls:[{public_id:outgoingId,peer_e164:peer,number_id:1,agent_id:2,conversation_id:10,state:'answered',direction:'outbound'}]});
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const drawer=page.locator('.vp3-phone-panel'),coach=drawer.locator('.vp3-call-coach');
  const press=(where,name)=>where.getByRole('button',{name,exact:true}).click({timeout:5000});
  await press(drawer,'Open live call canvas');await press(drawer,'Start private coaching');
  await coach.getByText('0 of 2 achieved').waitFor({timeout:4000});
  assert.equal(await coach.getByRole('button',{name:'Suggest for this objective'}).count(),0);
  await coach.getByLabel('Progress for Confirm delivery date').selectOption('achieved');
  await coach.getByText('1 of 2 achieved').waitFor({timeout:3000});
  await press(drawer,'1 open');
  await press(coach,'Refresh objectives');
  await coach.getByText('1 of 2 achieved').waitFor({timeout:3000});
  assert.equal(await coach.getByLabel('Progress for Confirm delivery date').inputValue(),'achieved');
  await press(coach,'Stop coaching');
  assert.equal(await coach.count(),0);
  await press(drawer,'Start private coaching');
  await coach.getByText('0 of 2 achieved').waitFor({timeout:4000});
  state.training_private=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await coach.count(),0);
  assert.equal(captionCalls.length,0);
  assert.equal(apiCalls.filter(a=>a.mode==='learn').length,0);
  await page.evaluate(()=>phoneFixture.calls.at(-1).emit('disconnect'));
 });
 await check('private coaching at 320px follows caller topics and keeps suggested words out of speech and saved grades',async()=>{
  await fresh('',{viewport:{width:320,height:740}});captionCalls=[];await enable();await call();await page.waitForFunction(()=>phoneFixture.calls.at(-1)?.status()==='open');
  await page.evaluate(()=>{
    const ctx=new AudioContext({sampleRate:48000}),remote=ctx.createMediaStreamDestination();
    const a=ctx.createOscillator(),gain=ctx.createGain();gain.gain.value=.05;a.connect(gain);gain.connect(remote);a.start();
    phoneFixture.calls.at(-1).getRemoteStream=()=>remote.stream;phoneFixture.coachAudio=ctx;void ctx.resume();
  });
  // Drain the SDK accept refresh before the fixture publishes the signed answered state.
  // Concurrent refreshes deliberately share the same previous snapshot.
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const peer='+16025550555',contact={id:18,name:'Alex',phone_e164:peer,revision:'c'.repeat(64)};
  Object.assign(state,{training_private:true,review_available:true,contacts:[contact],calls:[{public_id:outgoingId,peer_e164:peer,number_id:1,agent_id:2,conversation_id:10,state:'answered',direction:'outbound'}],
    operator_live:{available:true,assist_available:true,eligible:true,call_id:outgoingId,state:'off',reason:'',fixtureCoach:true}});
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  const drawer=page.locator('.vp3-phone-panel'),live=drawer.locator('.vp3-call-canvas'),post=drawer.locator('.vp3-post-call');
  const coach=live.locator('.vp3-call-coach'),captions=live.locator('.vp3-phone-live-caption');
  const press=(where,name)=>where.getByRole('button',{name,exact:true}).click({timeout:6000});
  await press(drawer,'Open live call canvas');await press(live,'Start private coaching');
  await coach.getByText('0 of 2 achieved').waitFor({timeout:5000});
  assert.equal(captionCalls.length,0);
  await coach.getByLabel('Progress for Confirm price').selectOption('achieved');
  await coach.getByText('1 of 2 achieved').waitFor({timeout:2500});
  assert.match(await coach.innerText(),/Ask for a specific day/);
  await press(captions,'Live transcription');
  await captions.getByLabel(/Everyone agrees that recent captions/).check();
  await captions.getByLabel('Everyone on this call has agreed to live Cloud AI transcription.',{exact:true}).check();
  await press(captions,'Start live captions');
  await coach.getByText('Possible topic match').waitFor({timeout:19000});
  assert.equal(captionCalls.filter(row=>row.action==='suggest').length,0);
  await press(coach,'Suggest for this objective');
  await coach.getByText('What day can we expect delivery?').waitFor({timeout:8000});
  assert.equal(await coach.locator('img').count(),0);assert.equal(await live.getByText('Exact synthetic voice script').count(),0);
  await press(coach,'Improve suggestion');
  const edit=coach.getByLabel('Improve the wording');
  await edit.fill('Please confirm Friday delivery.');
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  await coach.getByText(/Before you wrap up · 1 open/).waitFor({timeout:16000});
  assert.equal(await edit.inputValue(),'Please confirm Friday delivery.');
  await press(drawer,'Wrap up · 1 open');
  assert.equal(await edit.inputValue(),'Please confirm Friday delivery.');
  assert.ok(await drawer.locator('.vp3-call-tools').evaluate(e=>e.scrollWidth<=e.clientWidth+1));
  assert.ok(await coach.evaluate(e=>e.scrollWidth<=e.clientWidth+1));
  await press(coach,'Use revised suggestion');
  await coach.getByText('Please confirm Friday delivery.').waitFor({timeout:3000});
  await coach.getByLabel('Progress for Confirm delivery date').selectOption('partial');
  assert.equal(captionCalls.filter(row=>row.action==='suggest').length,1);
  assert.equal(captionCalls.filter(row=>row.action.startsWith('voice_')).length,0);
  await press(drawer.locator('.vp3-call-tools'),'Hang up');
  await post.getByRole('button',{name:'Check call result'}).waitFor({timeout:5000});
  state.calls[0].state='completed';await press(post,'Check call result');
  await post.getByLabel('Result 1',{exact:true}).waitFor({timeout:3500});
  assert.equal(await post.getByLabel('Result 1',{exact:true}).inputValue(),'partial');
  assert.equal(await post.getByLabel('Result 2',{exact:true}).inputValue(),'achieved');
  assert.equal(apiCalls.filter(a=>a.mode==='learn').length,0);
  await post.getByLabel(/Suggestion 1 · segment/).selectOption('helped');
  await press(post,'Save call feedback');
  await post.getByText(/Feedback saved/).waitFor({timeout:4000});
  const grade=apiCalls.find(a=>a.mode==='learn');
  assert.equal(grade.coaching[0].rating,'helped');
  assert.doesNotMatch(JSON.stringify(grade),/Please confirm Friday|What day can we|I can deliver/);
  await page.evaluate(()=>phoneFixture.coachAudio.close());
 });
 for(const width of [320,1360])await check('approve and stop Agent call guidance at '+width+'px',async()=>{
  // Set up the review before opening the drawer, including on slow initial state reads.
  await fresh('',{viewport:{width,height:width===320?740:900},initialState:{training_private:true,review_available:true,
    calls:[historyCall(incomingId,{conversation_id:10,agent_id:2,transport_kind:'operator_scheduled',browser_control:false})]}});
  const method={key:'f'.repeat(64),version:'method:1',title:'Ask early',approach:'Ask before noon <img src=x>'};
  learning.guidance={state:'off',revision:0,method_key:'',methods:[method],stats:{}};
  const post=page.locator('.vp3-post-call'),card=post.locator('.vp3-agent-guidance');
  const click=async(root,name)=>root.getByRole('button',{name,exact:true}).first().click({timeout:4000});
  await page.getByRole('tab',{name:'Contacts'}).click();await click(page,'Prepare call');
  await card.waitFor({timeout:4000});assert.equal(await card.getByText('Approve guidance').isVisible(),false);
  await card.getByLabel('Approach for Agent calls').selectOption(method.key);
  assert.equal(await card.getByLabel('Apply to').inputValue(),'scheduled');assert.equal(await card.getByLabel('Use for').inputValue(),'1');
  assert.match(await card.innerText(),/Ask before noon <img src=x>/);assert.equal(await card.locator('img').count(),0);
  await card.getByLabel('Apply to').selectOption('both');
  await card.getByLabel('Use for').selectOption('3');
  await card.getByLabel(/Pause if/).fill('delivery fee');
  assert.ok(await post.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  assert.equal(apiCalls.filter(a=>a.mode==='guidance').length,0);
  await click(card,'Approve guidance');
  await card.getByText(/3 of 3 remaining/).waitFor({timeout:4000});
  const approval=apiCalls.find(a=>a.mode==='guidance');
  assert.equal(approval.method_key,method.key);assert.equal(approval.call_kind,'both');assert.equal(approval.call_limit,3);
  assert.equal(approval.approach,undefined);assert.equal(approval.pause_phrase,'delivery fee');
  await click(post,'Back to Phone');
  learning.guidance.receipt={title:'Ask early',kind:'scheduled',version:'method:1',replies:2,pauses:1};
  learning.guidance.stats={scheduled:{calls:1,assessed:2,achieved:1,pauses:1}};
  await page.getByRole('tab',{name:'Recent calls',exact:true}).click();await click(page,'Review call');
  await post.getByText('Scheduled call guidance').waitFor({timeout:4000});
  assert.match(await post.innerText(),/2 guided replies · 1 pause/);
  assert.match(await card.innerText(),/1 of 2 assessed objectives achieved/);
  const used=post.getByLabel('Strategy used on this call');
  assert.equal(await used.inputValue(),'');await click(post,'Confirm Agent used this strategy');
  assert.equal(await used.inputValue(),method.version);
  await click(card,'Stop guidance');await post.getByText(/Guidance stopped/).waitFor({timeout:4000});
  assert.equal(apiCalls.filter(a=>a.mode==='guidance').at(-1).revision,1);
  assert.equal(await used.inputValue(),method.version);
  assert.ok(await post.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  assert.equal(apiCalls.some(a=>a.mode==='learn'||a.action==='prepare_call'||a.action==='save_operator_agenda'),false);
  assert.equal(await page.evaluate(()=>window.fixtureCaptureRequests),0);
  state.training_private=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());assert.equal(await post.innerText(),'');
 });
 for(const width of [320,1360])await check('private Operator insights, rehearsal and original reviews at '+width+'px',async()=>{
  const numbers=fixture().numbers;numbers[0].status='ready';
  await fresh('',{viewport:{width,height:width===320?740:900},initialState:{numbers,training_private:true,review_available:true}});
  const panel=page.locator('.vp3-post-call'),practice=panel.locator('.vp3-insight-practice');
  const tab=name=>page.getByRole('tab',{name,exact:true}).click();
  const click=(root,name)=>root.getByRole('button',{name,exact:true}).first().click({timeout:4000});
  const person={name:'Morgan Lee',peer:state.contacts[0].phone_e164,binding:'a'.repeat(64),call_id:outgoingId,calls:6,recurring:1,assessed:5,achieved:3,created_epoch:1751100000};
  const overview={totals:{achieved:3,partial:1,missed:1,unknown:1},calls:6,contacts:[person],recurring:1};
  const history=Array.from({length:6},(_,i)=>({call_id:i===0?outgoingId:i===5?incomingId:String(i).repeat(32),agent:i===0,
    created_epoch:1751100000-i*86400,strategy:'Two options',goals:[{text:'Confirm a delivery day',status:['unknown','missed','partial','achieved','achieved','achieved'][i]}]}));
  const detail={...overview,...person,patterns:[{goal:'Confirm a delivery day',unmet:2,rated:3,partial:1,missed:1}],
    trial:{state:'proposed',before:{rated:3,achieved:1,missed:1,partial:1},goal:'Confirm a delivery day',instruction:'Confirm the day before discussing the delivery time.'},
    strategies:[{title:'Two options <img src=x>',uses:3,rated:2,wins:2,suggested:true,approach:'Offer two dates and wait for a choice.'}],
    history,coaching:{rated:3,helped:2},guided:{automatic:{calls:2,assessed:2,achieved:1,pauses:1}}};
  let stage=0,revision=0;
  const requests=[];
  const step=()=>({stage,revision,attempts:revision,status:'missed',token:'exercise',goal:'Confirm a delivery day',updated:1751100000,
    question:['How would you open the call?','What would you ask next?','How would you rate it?'][stage],
    choices:stage<3?['Start with a clear question.','Assume it is settled.']:[]});
  await page.route('**/api/phone-workspace-v1.php*',async route=>{
    const request=route.request(),v=request.method()==='POST'?request.postDataJSON():{};
    if(v.action!=='operator_review'||!['insights','practice'].includes(v.mode))return route.continue();
    requests.push(v);let result=v.call_id?{...detail,practice:step()}:overview;
    if(v.mode==='practice'){
      const correct=v.answer===0;revision++;if(correct)stage++;
      result={practice:{...step(),correct,feedback:'Ask directly.'}};
    }
    await route.fulfill({json:{ok:true,...result}});
  });
  await tab('Recent calls');assert.equal(requests.length,0);
  await click(page,'Operator insights');await click(panel,'View insights for Morgan Lee');
  await panel.getByText('Worth repeating').waitFor({timeout:4000});
  assert.match(await panel.innerText(),/2 of 3 still needed work/);
  assert.doesNotMatch(await panel.innerText(),/undefined|1 pauses|Round/);
  await click(panel,'History');assert.ok(await panel.getByText('Learning history',{exact:true}).evaluate(el=>el.getBoundingClientRect().top<innerHeight));
  await click(panel,'Strategies');await click(panel,'Practice');
  assert.equal(await panel.locator('img').count(),0);
  assert.ok(await panel.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  assert.equal(requests[1].call_id,outgoingId);assert.equal(requests[1].binding,person.binding);
  await click(practice,'Start practice');await click(practice,'Assume it is settled.');
  await practice.getByText(/Try again/).waitFor({timeout:3000});
  await click(practice,'Start with a clear question.');await practice.getByText('Step 2 of 3').waitFor({timeout:3000});
  await click(panel,'All contacts');await click(panel,'Back to Phone');await tab('Contacts');
  await click(page,'Operator insights');await click(panel,'View insights for Morgan Lee');await click(practice,'Resume practice');
  await click(practice,'Start with a clear question.');await practice.getByText('Step 3 of 3').waitFor({timeout:3000});
  await click(practice,'Start with a clear question.');await practice.getByText('Practice complete').waitFor({timeout:3000});
  assert.deepEqual(requests.filter(r=>r.mode==='practice').map(r=>[r.stage,r.revision]),[[0,0],[0,1],[1,2],[2,3]]);
  assert.ok(requests.every(r=>r.number_id===1&&r.conversation_id===10&&r.csrf_token==='fixture-csrf'));
  assert.equal(await panel.getByRole('button',{name:'Open review'}).count(),5);
  await click(panel,'Show earlier reviews');
  learning.lesson.saved=true;learning.improvement=trialFixture('proposed');
  await panel.getByRole('button',{name:'Open review',exact:true}).last().click();
  await panel.getByRole('button',{name:'Save call feedback'}).waitFor({timeout:3000});
  const original=apiCalls.filter(a=>a.mode==='load').at(-1);
  assert.equal(original.call_id,incomingId);assert.equal(original.expected_binding,person.binding);
  await click(panel,'Back to insights');await click(panel,'Open improvement review');
  await panel.locator('.vp3-improvement').waitFor({timeout:3000});
  assert.equal(apiCalls.filter(a=>a.mode==='load').at(-1).call_id,outgoingId);
  await click(panel,'Back to insights');await practice.getByText('Practice complete').waitFor({timeout:3000});
  assert.equal(apiCalls.some(a=>['learn','improvement','guidance'].includes(a.mode)||a.action==='prepare_call'),false);
  assert.equal(await page.evaluate(()=>window.fixtureCaptureRequests),0);
  state.training_private=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await panel.innerText(),'');assert.equal(await page.getByRole('button',{name:'Operator insights'}).count(),0);
 });
 await check('Operator explains missing Chat, setup and line requirements without requesting private data',async()=>{
  const numbers=fixture().numbers;
  Object.assign(numbers[0],{status:'ready',operator_review_ready:false});
  const initialState={numbers,training_private:true,review_available:true};
  await fresh('?new=1',{initialState});
  const launch=()=>page.getByRole('button',{name:'Operator',exact:true}).click({timeout:3000});
  await launch();
  assert.equal(await page.locator('.vp3-operator-help a').getAttribute('href'),base+'/chat.php');
  assert.equal(await page.evaluate(()=>window.currentConversation),0);
  assert.equal(apiCalls.some(v=>v.action==='operator_review'),false);
  await fresh('',{initialState});
  await launch();
  const help=page.locator('.vp3-operator-help');
  assert.match(await help.innerText(),/voice setup/);
  state.review_available=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.match(await help.innerText(),/Database Upgrade/);
  assert.equal(apiCalls.some(v=>v.action==='operator_review'),false);
  state.review_available=true;state.numbers[0].operator_review_ready=true;
  await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  assert.equal(await help.isVisible(),false);
 });
 for(const width of [320,414,1360])await check('Operator app preview, device conflict, training and privacy at '+width+'px',async()=>{
  const numbers=fixture().numbers;
  Object.assign(numbers[0],width===1360?{status:'ready'}:{status:'unconfigured',voice_enabled:true,operator_review_ready:true});
  await fresh('',{viewport:{width,height:width===320?680:896},initialState:{numbers,training_private:true,review_available:true}});
  const header=page.locator('.vp3-phone-header');
  await header.evaluate(h=>{
    const test=document.createElement('button');test.textContent='TEST MODE';test.dataset.phoneTestMode='';
    h.insertBefore(test,h.querySelector('button'));
  });
  assert.deepEqual(await header.getByRole('button').allTextContents(),['TEST MODE','Operator','Close']);
  assert.ok(await header.evaluate(h=>h.scrollWidth<=h.clientWidth));
  const click=(name,root=page)=>root.getByRole('button',{name,exact:true}).first().click({timeout:4000});
  const app=page.locator('.vsa-root'),home=app.locator('.vsa-dashboard'),editor=app.locator('.vsa-editor');
  const defaults={cards:['insights','practice','calls','voicemail','contacts','schedules'],compact:false,pinned:true};
  const person={name:'Morgan Lee',peer:state.contacts[0].phone_e164,binding:'a'.repeat(64),call_id:outgoingId,calls:4,recurring:1,assessed:3,achieved:1,created_epoch:1751100000};
  const overview={totals:{achieved:1,partial:1,missed:1,unknown:1},calls:4,contacts:[person],recurring:1};
  const detail={...overview,...person,patterns:[],trial:{state:'idle'},strategies:[],history:[],guided:{},coaching:{rated:0,helped:0},
    practice:{stage:0,revision:0,attempts:0,status:'missed',token:'exercise',goal:'Confirm delivery',question:'How would you open?',choices:['Ask','Assume']}};
  let data={revision:0,layout:defaults,previous:null,defaults,history:[],writable:true};
  const writes=[];let delayed=null;
  await page.route('**/api/phone-workspace-v1.php*',async route=>{
    const req=route.request(),v=req.method()==='POST'?req.postDataJSON():{};
    if(v.action!=='operator_review')return route.continue();
    assert.equal(v.conversation_id,10);assert.equal(v.number_id,1);assert.equal(v.csrf_token,'fixture-csrf');
    if(v.mode==='insights')return route.fulfill({json:{ok:true,...(v.call_id?detail:overview)}});
    assert.equal(v.mode,'app_layout');assert.equal(v.line_agent,2);
    if(v.operation!=='load'){
      writes.push(v);
      if(v.revision!==data.revision)return route.fulfill({status:409,json:{ok:false,error:'operator_layout_changed'}});
      const layout=v.operation==='reset'?defaults:v.operation==='undo'?data.previous:v.layout;
      data={...data,layout,previous:data.layout,revision:data.revision+1,history:[{event:v.operation,at:1751100000,revision:data.revision+1}]};
    }else if(delayed){delayed.started=true;await delayed.promise;}
    return route.fulfill({json:{ok:true,app:data}});
  });
  const fits=async()=>{
    await app.evaluate(n=>Promise.all(n.closest('.vp3-phone-workspace').getAnimations({subtree:true})
      .filter(a=>a.effect.getTiming().iterations!==Infinity).map(a=>a.finished.catch(()=>{}))));
    const overflow=await app.evaluate(n=>[n,...n.querySelectorAll('button,input,a')].some(b=>{
      const r=b.getBoundingClientRect();return r.width>0&&(r.left<0||r.right>innerWidth+1||b.scrollWidth>b.clientWidth+2);
    }));
    assert.equal(overflow,false,'all controls fit the viewport');
  };
  const navigate=async name=>{
    if(!await app.locator('nav').isVisible())await click('Operator menu',app);
    await click(name,app.locator('nav'));
  };
  const first=root=>root.locator('[data-panel]').first().getAttribute('data-panel',{timeout:3000});
  await click('Operator');await home.waitFor({timeout:4000});await fits();
  assert.equal(await first(home),'insights');assert.match(await app.innerText(),/Practice with Morgan Lee/);
  await click('View diagnostics',app);await fits();
  const health=app.locator('.vpo');
  await health.waitFor({timeout:3000});
  assert.match(await health.innerText(),/Connection speed[\s\S]*One-minute worker[\s\S]*Notification receipts/);
  assert.doesNotMatch(await health.innerText(),/Morgan Lee|fixture-csrf|\+1602/);
  assert.ok(await health.locator('.vpo-bar').count()>0);
  assert.equal(await health.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true);
  assert.equal(await page.evaluate(()=>window.fixtureCaptureRequests),0);
  await click('Check speed',health);
  await health.getByText('Connection checked',{exact:true}).waitFor({timeout:3000});
  const volume=health.getByRole('slider',{name:'Playback volume'});
  await volume.fill('32');await click('Play tone',health);
  assert.equal(await page.evaluate(()=>window.fixtureCaptureRequests),0);
  assert.match(await health.innerText(),/32%/);
  if(process.env.OPERATOR_SHOTS)await page.screenshot({path:process.env.OPERATOR_SHOTS+'/operator-'+width+'.png'});
  await page.evaluate(()=>{
    window.oldCapture=navigator.mediaDevices.getUserMedia;
    navigator.mediaDevices.getUserMedia=async()=>{
      const ctx=window.healthContext=new AudioContext(),src=ctx.createOscillator(),dest=ctx.createMediaStreamDestination();
      src.connect(dest);src.start();window.healthTrack=dest.stream.getTracks()[0];return dest.stream;
    };
  });
  await click('Test microphone',health);
  await page.waitForFunction(()=>document.querySelector('.vpo-meter')?.value>-55,null,{timeout:3000});
  if(process.env.OPERATOR_SHOTS)await page.screenshot({path:process.env.OPERATOR_SHOTS+'/input-'+width+'.png'});
  await navigate('Home');
  assert.equal(await page.evaluate(()=>healthTrack.readyState),'ended');
  await page.evaluate(async()=>{await healthContext.close();navigator.mediaDevices.getUserMedia=window.oldCapture;});
  assert.equal(writes.length,0);
  await click('Customize',app.locator('.vsa-top'));await fits();
  const command=editor.getByLabel('Layout request'),sample=editor.locator('.vsa-sample');
  const request=async value=>{await command.fill(value);await click('Preview',editor);};
  await request('Call Morgan <img src=x>');assert.equal(await first(sample),'insights');
  assert.equal(await app.locator('img').count(),0);assert.equal(writes.length,0);
  await request('Move voicemail first');assert.equal(await first(sample),'voicemail');
  await click('Move Voicemail down',editor);assert.equal(await first(sample),'insights');
  await click('Cancel',editor);assert.equal(await first(home),'insights');assert.equal(writes.length,0);
  await click('Customize',app.locator('.vsa-top'));await request('Hide contacts');
  await request('Put training first');await editor.getByLabel('Compact panels').check();
  await editor.getByLabel('Pin menu on desktop').uncheck();await fits();
  await click('Save layout',editor);await home.waitFor({timeout:4000});
  assert.equal(await first(home),'practice');assert.equal(await home.locator('[data-panel=contacts]').count(),0);
  assert.deepEqual(data.layout,{cards:['practice','insights','calls','voicemail','schedules'],compact:true,pinned:false});
  assert.equal(writes.length,1);assert.equal(JSON.stringify(writes).includes('Morgan'),false);
  await closeDrawer();await page.evaluate(()=>window.VP3PhoneWorkspaceV1.openOperator());
  await home.waitFor({timeout:4000});assert.equal(await first(home),'practice');await fits();
  await navigate('Tools');await fits();assert.ok(await app.getByRole('button',{name:'Contacts',exact:true}).isVisible());
  await navigate('Training');await click('Practice with Morgan Lee');
  await page.getByText('Confirm delivery',{exact:true}).first().waitFor({timeout:4000});
  assert.equal(await page.locator('.vp3-insight-practice').evaluate(n=>n.getBoundingClientRect().top<innerHeight),true);
  await click('Back to Operator');await app.locator('[aria-label="Practice with Morgan Lee"]').waitFor({timeout:4000});
  await navigate('Activity');assert.match(await app.innerText(),/Version 1/);
  await navigate('Developer');assert.doesNotMatch(await app.locator('pre').innerText(),/Morgan|1602|binding/);
  await navigate('Customize');await click('Reset to defaults',editor);assert.equal(data.revision,1);
  await click('Save defaults',editor);await home.waitFor({timeout:4000});assert.equal(await first(home),'insights');
  await navigate('Customize');await click('Undo last save',editor);await click('Restore layout',editor);
  await home.waitFor({timeout:4000});assert.equal(await first(home),'practice');
  await navigate('Customize');await request('Move voicemail first');
  data={...data,revision:4,layout:defaults};
  await click('Save layout',editor);await app.getByRole('button',{name:'Reload latest'}).waitFor({timeout:3000});
  assert.equal(await first(sample),'voicemail');assert.equal(data.revision,4);
  await click('Reload latest');assert.equal(await first(home),'insights');await fits();
  await navigate('Knowledge');assert.match(await app.locator('a').getAttribute('href'),/\/knowledge\.php$/);
  await navigate('Automations');await click('Manage schedules');
  assert.equal(await page.getByRole('tab',{name:'Contacts'}).getAttribute('aria-selected'),'true');
  assert.equal(apiCalls.some(v=>/prepare_call|save_auto_call_policy|save_phone_contact_schedule/.test(v.action)),false);
  assert.equal(await page.evaluate(()=>window.fixtureCaptureRequests),0);
  delayed={started:false};delayed.promise=new Promise(resolve=>{delayed.release=resolve;});
  await click('Operator');
  for(let i=0;i<80&&!delayed.started;i++)await page.waitForTimeout(10);
  assert.equal(delayed.started,true);
  state.training_private=false;await page.evaluate(()=>VP3PhoneWorkspaceV1.refresh());
  delayed.release();await page.waitForTimeout(70);
  assert.equal(await app.count(),0);assert.equal(await page.locator('.vp3-post-call').innerText(),'');
  assert.equal(await page.getByRole('button',{name:'Operator',exact:true}).count(),0);
 });
 assert.deepEqual(errors,[]);succeeded=true;console.log('PHONE_WORKSPACE_BROWSER=PASS ('+checks+' cases)');
}finally{if(!succeeded&&page&&!page.isClosed()){await fs.mkdir(path.join(root,'tests/artifacts'),{recursive:true});await page.screenshot({path:path.join(root,'tests/artifacts/phone-workspace-failure.png'),fullPage:true,timeout:5000}).catch(()=>{});}await browser.close();await new Promise(resolve=>server.close(resolve));}
