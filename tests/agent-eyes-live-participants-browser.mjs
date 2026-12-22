import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
import {readyHumanFixture} from './helpers/human-ready-fixture-v1.mjs';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const assets=['agent-orb.css','agent-eyes-core.js','agent-eyes-creative-photos.js','agent-participant-continuity.js','agent-eyes-live-participants.js','agent-eyes.js'];
const server=http.createServer((req,res)=>{
  const path=req.url.slice(1);
  if(assets.includes(path)){res.setHeader('Content-Type',path.endsWith('css')?'text/css; charset=utf-8':'text/javascript; charset=utf-8');res.end(fs.readFileSync(path));return;}
  if(path){res.writeHead(404);res.end();return;}
  res.setHeader('Content-Type','text/html; charset=utf-8');
  res.end(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/agent-orb.css">
    <main id="chatThread" class="chat-thread" data-view="chat"></main>
    <div id="chatComposerShell"><form id="chatForm"><textarea id="chatInput"></textarea></form></div>
    <script>
    window.reads=[];window.writes=[];window.events=[];window.presence=[];window.acquired=0;window.offline=false;
    const canvas=document.createElement('canvas');canvas.width=640;canvas.height=480;
    canvas.getContext('2d').fillRect(0,0,640,480);
    const vec=i=>Array.from({length:32},(_,n)=>n===i?1:0);
    window.makeFace=(x,i)=>({box:[x,120,105,150],embedding:i===null?null:vec(i)});
    const photo={image:canvas.toDataURL('image/jpeg'),captured_at:new Date().toISOString()};
    window.people=[{id:'7',name:'David',consentRevision:'current',recognitionEnabled:true,embeddings:[vec(0),vec(0),vec(0)],portraits:[photo]},
      {id:'8',name:'Alex',recognitionEnabled:true,embeddings:[vec(1),vec(1),vec(1)],portraits:[]},
      {id:'9',name:'Jamie',recognitionEnabled:false,embeddings:[],portraits:[]}];
    window.faces=[makeFace(100,0),makeFace(410,1)];
    window.STONEFELLOW_CHAT={userId:1,agentId:2};
    window.threadId=3;window.STONEFELLOW_CHAT_CONTINUITY={isReady:()=>true,isRestoring:()=>false,agentId:()=>2,conversationId:()=>threadId};
    window.VP3_ORB_ADAPTER={ownerKey:'1',isMainChat:()=>true,busy:()=>true,cameraAllowed:async()=>true,
      liveSensoryContext:()=>({owner_user_id:1,agent_id:2,conversation_id:threadId}),
      loadEyesProfiles:async()=>{if(offline)throw Error('offline');return structuredClone(people);},
      loadVoiceProfiles:async()=>[{id:'7',voiceConsent:true,voiceEmbeddings:[vec(0),vec(0),vec(0)]}],
      enrollEyes:async({isCurrent,signal})=>{await new Promise(r=>window.finishPhotoSave=r);
        if(!isCurrent()||signal.aborted)throw Error('Capture cancelled.');
        window.unexpectedPhotoSave=true;return {id:'7',saved:true,portraitsSaved:3};},
      recordEyes:async(e,signal)=>{
        if(!(signal instanceof AbortSignal))throw Error('missing deadline');
        events.push(structuredClone(e));
        if(window.holdSample&&!e.capture_ended){
          window.holdSample=false;await new Promise(resolve=>window.finishSample=resolve);
          throw Error('Delayed sample failed');
        }
        if(events.length===1)throw Object.assign(Error('busy'),{status:409});
        return {};
      },
      creativePhoto:async(id,data)=>{
        window.photoCalls??=[];photoCalls.push({id,data});
        if(!('allow' in data))return window.photoGrant||{enabled:false,revision:'',style:'surprise'};
        return window.photoGrant={enabled:data.allow,revision:'next',style:data.style||'surprise',conversation_id:threadId};},
      participantDetails:async id=>{reads.push(id);if(window.hold===id)await new Promise(r=>window.release=r);
        return {id,name:people.find(p=>p.id===id).name,note:'Note for '+id};},
      saveParticipantDetails:async({id,name,note,isCurrent})=>{if(!isCurrent())throw Error('stale');writes.push({id,name,note});people.find(p=>p.id===id).name=name;return {id,name,note};}};
    window.addEventListener('vp3:participant-presence',e=>presence.push(e.detail));
    Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async()=>{acquired++;const stream=canvas.captureStream(25);
      const timer=setInterval(()=>{if(!stream.active)return clearInterval(timer);canvas.getContext('2d').fillRect(0,0,640,480);},40);return stream;}}});
    </script>${assets.filter(f=>f.endsWith('.js')).map(f=>'<script src="/'+f+'"></script>').join('')}`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const browser=await chromium.launch({headless:true,args:['--no-sandbox']});
const page=await browser.newPage({viewport:{width:390,height:844}});
page.setDefaultTimeout(12000);
const errors=[];page.on('pageerror',error=>errors.push(error.message));
let checks=0;
const test=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
try{
  await page.route('https://cdn.jsdelivr.net/**',route=>route.fulfill({contentType:'text/javascript',
    body:readyHumanFixture('export class Human {async load(){} async detect(){if(window.stall)await new Promise(r=>window.nextFrame=r);return {face:structuredClone(faces),object:[]};}}')}));
  await page.goto('http://127.0.0.1:'+server.address().port);
  await page.waitForFunction(()=>window.VP3AgentEyes);
  const rail=page.locator('.vp3-live-rail'),card=page.getByRole('region',{name:'Live participant card',includeHidden:true});
  const detail=card.locator('.vp3-live-detail');
  const avatar=name=>rail.getByRole('button',{name:new RegExp('^'+name+' ·')});
  const people=()=>rail.getByRole('button');
  const waitText=(node,re)=>node.getByText(re).first().waitFor();
  await test('camera off shows no participant surface or unsolicited profile reads',async()=>{
    assert.equal(await rail.isVisible(),false);assert.equal(await card.isVisible(),false);assert.deepEqual(await page.evaluate(()=>reads),[]);
  });
  await page.evaluate(()=>VP3AgentEyes.start());
  await avatar('David').waitFor();await avatar('Alex').waitFor();
  await test('a busy visit retries exactly the same event before later events and keeps both faces live',async()=>{
    await page.waitForFunction(()=>VP3AgentEyes.diagnostics().history.recovered===1);
    const [history,rows]=await page.evaluate(()=>[VP3AgentEyes.diagnostics().history,events]);
    assert.equal(history.busy,1);assert.equal(history.delayed,1);assert.equal(history.discarded,0);
    assert.ok(rows[0].event_id&&rows[0].observed_at);assert.deepEqual(rows[0],rows[1]);
    assert.ok(rows.length>=3);assert.notEqual(rows[2].event_id,rows[0].event_id);
    assert.equal(await people().count(),2);
  });
  await test('owner Chat renders one live canvas card and two circular, keyboard-accessible composer avatars',async()=>{
    assert.equal(await card.count(),1);assert.equal(await people().count(),2);
    assert.equal(await rail.locator('[role=status]').textContent(),'Tracking 2 participants');
    assert.equal(await avatar('David').locator('img').isVisible(),true);assert.equal(await avatar('Alex').locator('img').isVisible(),false);
    assert.equal(await rail.evaluate(n=>n.nextElementSibling.id),'chatForm');
    const shape=await avatar('David').locator('.vp3-live-picture').evaluate(n=>[n.clientWidth,n.clientHeight,getComputedStyle(n).borderRadius]);
    assert.equal(shape[0],shape[1]);assert.equal(shape[2],'50%');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    assert.equal(await page.evaluate(()=>reads.length),0);
  });
  await test('presence alone never selects a speaker or supplies typed Chat context',async()=>{
    assert.equal(await rail.locator('[data-speaking=true]').count(),0);assert.equal(await page.evaluate(()=>VP3ParticipantContinuity.selectedContext()),null);
    await waitText(card,/Waiting for a speaker match/);
  });
  await test('only the current matched speaker is highlighted and the highlight expires',async()=>{
    await page.evaluate(()=>VP3ParticipantContinuity.assessVoice({participant_id:'8',display_name:'Alex'}));
    assert.equal(await avatar('Alex').getAttribute('data-speaking'),'true');assert.equal(await avatar('David').getAttribute('data-speaking'),'false');
    await waitText(card,/Recent speaker · Alex/);
    await page.waitForFunction(()=>!document.querySelector('.vp3-live-rail [data-speaking=true]'));
    assert.equal(await page.evaluate(()=>VP3ParticipantContinuity.assessVoice({participant_id:'9',display_name:'Jamie'}).accepted),false);
  });
  await test('keyboard opens the exact profile, saves only the intended text, and leaves recognition samples intact',async()=>{
    await avatar('David').focus();await page.keyboard.press('Enter');await detail.getByLabel('Conversation note').waitFor();
    await page.waitForFunction(()=>document.querySelector('.vp3-live-edit textarea')?.value==='Note for 7');
    await waitText(detail,/1 saved photo · 3 saved voice samples/);
    await detail.getByLabel('Participant name').fill('David Evans');await detail.getByLabel('Conversation note').fill('Prefers morning shoots.');
    await detail.getByRole('button',{name:'Save changes'}).click();await waitText(detail,/Participant details saved/);
    assert.deepEqual(await page.evaluate(()=>writes),[{id:'7',name:'David Evans',note:'Prefers morning shoots.'}]);
    assert.equal(await page.evaluate(()=>people[0].embeddings.length),3);await avatar('David Evans').waitFor();
  });
  await test('the participant card opens the exact reviewed portrait with separate, unchecked creative permission',async()=>{
    await detail.getByRole('button',{name:'Creative images'}).click();
    const area=page.locator('[data-creative-content]'),agree=area.getByRole('checkbox');
    await area.getByText('Creative images are off for this participant.').waitFor();
    assert.equal(await area.getByRole('heading').innerText(),'Creative images for David Evans');
    assert.equal(await agree.isChecked(),false);
    assert.equal(await area.getByRole('button',{name:'Allow creative images'}).isEnabled(),false);
    assert.ok((await area.locator('img').getAttribute('src')).startsWith('data:image/jpeg;base64,'));
    assert.ok(await page.evaluate(()=>photoCalls.every(call=>!('photo' in call.data))));
    await area.getByRole('combobox').selectOption('funny');await agree.check();
    await area.getByRole('button',{name:'Allow creative images'}).click();await area.getByText('Enabled for Chat #3.').waitFor();
    const payload=await page.evaluate(()=>photoCalls.at(-1));
    assert.equal(payload.id,'7');assert.equal(payload.data.style,'funny');assert.equal(payload.data.conversation_id,3);
    assert.equal(payload.data.participant_agrees,true);assert.equal(payload.data.photo,await area.locator('img').getAttribute('src'));
    assert.equal(await agree.isChecked(),false);
    await area.getByRole('button',{name:'Turn off creative images'}).click();await area.getByText('Creative images are off for this participant.').waitFor();
    assert.deepEqual(await page.evaluate(()=>photoCalls.at(-1).data),{allow:false,revision:'next'});
    await page.locator('[data-eyes-profile]').selectOption('8');assert.equal(await area.isVisible(),false);
    await page.locator('[data-creative-open]').click();
    await area.getByText(/A saved face photo on this device is needed/).waitFor();
    assert.equal(await area.locator('img').isVisible(),false);await agree.check();assert.equal(await area.getByRole('button',{name:'Allow creative images'}).isEnabled(),false);
    await page.getByRole('button',{name:'Close Agent Eyes'}).click();
  });
  await test('switching people ignores a late response from the previous profile',async()=>{
    await detail.getByRole('button',{name:'Close details'}).click();
    await page.evaluate(()=>window.hold='7');await avatar('David Evans').click();await page.waitForFunction(()=>typeof release==='function');
    await avatar('Alex').click();await page.waitForFunction(()=>document.querySelector('.vp3-live-edit textarea')?.value==='Note for 8');
    await page.evaluate(()=>{hold='';release();});assert.equal(await detail.getByLabel('Participant name').inputValue(),'Alex');
  });
  await test('the owner can correct one group member for this visit without assigning a speaker or retraining',async()=>{
    await detail.getByText('Correct identity',{exact:true}).click();const choice=detail.getByLabel('Identity for this camera visit');
    assert.equal(await choice.locator('option[value="7"]').count(),0);
    await choice.selectOption('9');await detail.getByRole('button',{name:'Apply to this visit'}).click();
    await avatar('Jamie').waitFor();await waitText(detail,/Identity selected for this visit/);
    assert.deepEqual(await page.evaluate(()=>[writes.length,people[2].embeddings.length,people[2].recognitionEnabled]),[1,0,false]);
    assert.equal(await page.evaluate(()=>VP3ParticipantContinuity.selectedContext()),null);
    assert.equal(await avatar('Jamie').getAttribute('data-speaking'),'false');
  });
  await test('lost or replaced tracks clear the editor and show a numbered unknown with the reason',async()=>{
    await page.evaluate(()=>{faces=[makeFace(100,0)];});await avatar('Jamie').waitFor({state:'detached'});
    assert.equal(await detail.count(),0);
    await page.evaluate(()=>{faces.push(makeFace(410,null));});await avatar('Participant \\d+').click();
    await waitText(detail,/Move into clearer light/);assert.equal(await detail.getByRole('textbox').count(),0);
    assert.equal(await detail.locator('img[src]').count(),0);
  });
  await test('lookup outage withdraws names and photos while the camera and anonymous tracking continue',async()=>{
    await page.evaluate(async()=>{offline=true;await VP3AgentEyes.refreshProfiles().catch(()=>{});});
    assert.equal(await rail.locator('img[src]').count(),0);assert.equal(await people().count(),2);
    assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),true);
    await people().first().click();await waitText(detail,/profiles are unavailable/);
    await page.evaluate(async()=>{offline=false;await VP3AgentEyes.refreshProfiles();});await avatar('David Evans').waitFor();
  });
  await test('visual revocation removes the portrait and edit target on the next verified roster read',async()=>{
    await avatar('David Evans').click();await detail.getByLabel('Participant name').waitFor();
    await page.evaluate(async()=>{people[0].recognitionEnabled=false;await VP3AgentEyes.refreshProfiles();});
    assert.equal(await rail.locator('img[src]').count(),0);assert.equal(await detail.count(),0);
    assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),true);
    await page.evaluate(async()=>{people[0].recognitionEnabled=true;await VP3AgentEyes.refreshProfiles();});await avatar('David Evans').waitFor();
  });
  await test('a stalled detector removes stale participants and a fresh frame restores the notice',async()=>{
    await page.evaluate(()=>window.stall=true);await page.waitForFunction(()=>typeof nextFrame==='function');
    await waitText(rail,/Waiting for a fresh frame/);assert.equal(await people().count(),0);assert.equal(await detail.count(),0);
    await page.evaluate(()=>{stall=false;nextFrame();});await avatar('David Evans').waitFor();
  });
  await test('correcting a live identity cancels a pending photo write for the previous profile',async()=>{
    await page.evaluate(()=>{faces=[makeFace(100,0)];VP3AgentEyes.open('participants');});
    await page.waitForFunction(()=>document.querySelectorAll('.vp3-live-rail button').length===1);
    await page.locator('[data-eyes-profile]').selectOption('7');await page.locator('[data-eyes-consent]').check();
    await page.waitForFunction(()=>typeof finishPhotoSave==='function');await page.locator('[data-eyes-close]').click();
    await avatar('David Evans').click();await detail.getByText('Correct identity',{exact:true}).click();
    await detail.getByLabel('Identity for this camera visit').selectOption('9');await detail.getByRole('button',{name:'Apply to this visit'}).click();
    await avatar('Jamie').waitFor();await page.evaluate(()=>finishPhotoSave());
    await page.waitForFunction(()=>!document.querySelector('[data-eyes-enroll]').disabled);
    assert.equal(await page.evaluate(()=>window.unexpectedPhotoSave===true),false);
    assert.equal(await page.locator('[data-eyes-consent]').isChecked(),false);
  });
  await test('changing conversations removes local cards, profiles and media with no transcript entry',async()=>{
    await page.evaluate(()=>{threadId++;window.dispatchEvent(new Event('stonefellow:chat-context-changing'));});
    await rail.waitFor({state:'hidden'});assert.equal(await card.isVisible(),false);
    assert.equal(await page.locator('.vp3-live-person img[src]').count(),0);
    assert.equal(await page.locator('#chatThread .message').count(),0);assert.equal(await page.evaluate(()=>acquired),1);
    const data=await page.evaluate(()=>JSON.stringify([events,presence]));
    for(const forbidden of ['data:image','embeddings','Prefers morning shoots.','Note for'])assert.ok(!data.includes(forbidden));
  });
  await test('Stop passes a stalled sample and its late failure cannot replay a capture',async()=>{
    await page.reload();await page.waitForFunction(()=>window.VP3AgentEyes);
    await page.evaluate(()=>{window.holdSample=true;return VP3AgentEyes.start();});
    await page.waitForFunction(()=>window.finishSample&&presence.some(p=>p.active&&p.capture_id&&p.capture_generation>0));
    await page.evaluate(()=>document.querySelector('[data-eyes-stop]').click());
    await page.waitForFunction(()=>events.some(e=>e.capture_ended&&e.capture_id===events[0].capture_id));
    const sent=await page.evaluate(()=>{finishSample();return events.filter(e=>!e.capture_ended).length;});
    assert.equal(sent,1);
    // Cross the existing five-second retry interval with the camera off.
    await page.waitForTimeout(5200);
    assert.deepEqual(await page.evaluate(()=>[events.filter(e=>!e.capture_ended).length,presence.at(-1).active,acquired]),[1,false,1]);
  });
  assert.deepEqual(errors,[]);console.log('AGENT_EYES_LIVE_PARTICIPANTS_BROWSER=PASS ('+checks+' cases)');
}catch(error){
  console.error(await page.evaluate(()=>({status:document.querySelector('[data-eyes-status]')?.textContent,
    tracks:document.querySelector('[data-eyes-people]')?.textContent,chat:document.querySelector('.vp3-live-rail')?.textContent,
    focused:document.hasFocus(),startup:window.VP3AgentEyes?.diagnostics?.().startup,people:window.people.map(p=>p.name)})),errors);
  throw error;
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
