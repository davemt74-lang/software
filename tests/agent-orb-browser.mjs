import {readyHumanFixture} from './helpers/human-ready-fixture-v1.mjs';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const source=fs.existsSync('agent-orb.js')?'':'ui/';
const fixture=(main=false)=>`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-composer-v1.css"><link rel="stylesheet" href="/agent-orb-particles.css"><style>body{margin:0;font:15px system-ui;background:#e9edf2}main{padding:35px}#chatForm{display:flex;gap:10px;padding:12px}#chatInput{flex:1;min-width:0}#chatThread{height:220px;background:white}.chat-panel{background:white;height:100%;display:flex;flex-direction:column}</style></head><body><main><h1>Calendar workspace</h1><p>Your existing page stays open while chatting.</p>${main?'<article class="chat-panel"><div id="chatThread"></div><form id="chatForm"><textarea id="chatInput"></textarea><button id="sendChatButton">Send</button></form><button id="chatVoiceButton">Listen</button></article>':''}</main><script>
window.testState={state:'idle',recording:false};window.events=[];window.greetings=[];window.stops=0;window.captureRequests=0;window.mockFaces=[];window.profiles=[];window.saved=[];
window.VP3_ORB_ADAPTER={ownerKey:'fixture-owner',chatUrl:'/chat.php',state:()=>window.testState,isMainChat:()=>false,busy:()=>false,stop:()=>window.stops++,listen:()=>window.listened=true,greet:text=>{window.greetings.push(text);return true},cameraAllowed:async({allowHidden=false}={})=>window.cameraAllowed!==false&&(allowHidden||!document.hidden),
loadEyesProfiles:async()=>window.profiles,introduceEyes:async({name,isCurrent})=>{if(window.deferIntroduction)await new Promise(r=>window.releaseIntroduction=r);if(!isCurrent())throw Error('stopped');const p=window.profiles.find(p=>p.name===name)||{id:'introduced-1',name,embeddings:[],recognitionEnabled:false};if(!window.profiles.includes(p))window.profiles.push(p);return p;},enrollEyes:async data=>{window.saved.push(data);let p=window.profiles.find(p=>p.id===data.id);if(!p){p={id:'saved-1',name:data.name};window.profiles.push(p);}p.embeddings=data.embeddings;p.portraits=data.portraits;p.portraitRefreshEnabled=data.portraitRefreshEnabled;p.recognitionEnabled=true;return {id:p.id};},forgetEyes:async id=>{window.profiles=[]},recordEyes:async event=>{if(window.failHistory)throw Error('offline');window.events.push(event)}};
if(document.getElementById('chatForm'))document.getElementById('chatForm').addEventListener('submit',event=>{event.preventDefault();window.submissions=(window.submissions||[]).concat(document.getElementById('chatInput').value);});
Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async()=>{window.captureRequests++;const canvas=document.createElement('canvas');canvas.width=640;canvas.height=480;canvas.getContext('2d').fillRect(0,0,640,480);const stream=canvas.captureStream(2);window.testStream=stream;return stream;}}});
</script><script src="/agent-eyes-core.js"></script><script src="/participant-recovery-v1.js"></script><script src="/agent-orb.js"></script><script src="/agent-orb-particles.js"></script><script src="/agent-eyes.js"></script></body></html>`;
const server=http.createServer((req,res)=>{
  const url=new URL(req.url,'http://localhost');
  if(url.pathname==='/chat.php'){res.setHeader('Content-Type','text/html');res.end(fixture(true));return;}
  const file=path.basename(url.pathname);if(['participant-recovery-v1.js','agent-orb.js','agent-orb-particles.js','agent-eyes-core.js','agent-orb.css','agent-composer-v1.css','agent-orb-particles.css','agent-eyes.js'].includes(file)){res.setHeader('Content-Type',file.endsWith('.css')?'text/css; charset=utf-8':'text/javascript; charset=utf-8');res.end(fs.readFileSync(source+file));return;}
  res.setHeader('Content-Type','text/html');res.end(fixture());
});await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const url=`http://127.0.0.1:${server.address().port}`;
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});let checks=0;
async function check(name,fn){await fn();checks++;console.log('PASS '+name);}
try{
  const context=await browser.newContext({viewport:{width:1280,height:850}});const page=await context.newPage();const errors=[];page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://cdn.jsdelivr.net/**',route=>route.fulfill({contentType:'text/javascript',body:readyHumanFixture('export class Human {async load(){if(window.deferModel)await new Promise(r=>window.releaseModel=r)} async detect(){return {face:window.mockFaces}}}')}));
  await page.goto(url);await page.waitForSelector('.vp3-orb-ball');
  await check('page load does not open camera or popup',async()=>{assert.equal(await page.evaluate(()=>captureRequests),0);assert.equal(await page.locator('#vp3AgentChatPopup').isVisible(),false);});
  await check('public Stoneward orb animates its particles and three rings and suspends painting when hidden',async()=>{
    const orb=page.locator('.vp3-orb-ball .vp3-public-orb');
    const rings=orb.locator('[data-orb-ring]');
    await orb.locator('.vp3-public-orb-points').waitFor();
    assert.deepEqual(await rings.evaluateAll(nodes=>nodes.map(node=>node.dataset.orbRing)),['pulse','primary','secondary']);
    assert.ok(await rings.evaluateAll(nodes=>nodes.every(node=>getComputedStyle(node).display!=='none')));
    assert.deepEqual(await rings.evaluateAll(nodes=>nodes.map(node=>getComputedStyle(node).animationName)),
      ['vp3-public-orb-pulse','vp3-public-orb-orbit','vp3-public-orb-reverse']);
    const pixels=()=>Array.from(document.querySelectorAll('.vp3-orb-ball canvas'),canvas=>canvas.toDataURL());
    assert.equal(await orb.locator('.vp3-public-orb-cloud').count(),1);
    const first=await page.evaluate(pixels);
    assert.equal(first.length,2);
    await page.waitForFunction(previous=>Array.from(document.querySelectorAll('.vp3-orb-ball canvas')).every((canvas,index)=>canvas.toDataURL()!==previous[index]),first);
    await page.evaluate(()=>{
      Object.defineProperty(document,'hidden',{configurable:true,value:true});
      document.dispatchEvent(new Event('visibilitychange'));
    });
    const hidden=await page.evaluate(pixels);
    await page.waitForTimeout(120);
    assert.deepEqual(await page.evaluate(pixels),hidden);
    await page.evaluate(()=>{delete document.hidden;document.dispatchEvent(new Event('visibilitychange'));});
    await page.waitForFunction(previous=>Array.from(document.querySelectorAll('.vp3-orb-ball canvas')).every((canvas,index)=>canvas.toDataURL()!==previous[index]),hidden);
  });
  await check('orb opens the existing canvas lazily without a duplicate footer launcher',async()=>{assert.equal(await page.locator('iframe').count(),0);await page.locator('.vp3-orb-ball').press('Enter');await page.frameLocator('iframe').locator('#chatInput').waitFor();assert.equal(await page.locator('iframe').count(),1);});
  await check('chatbar message enters canonical form once',async()=>{await page.locator('.vp3-orb-bar textarea').fill('Calendar question');await page.locator('.vp3-orb-bar button[type=submit]').click();await page.waitForFunction(()=>document.querySelector('iframe').contentWindow.submissions?.length===1);assert.deepEqual(await page.evaluate(()=>document.querySelector('iframe').contentWindow.submissions),['Calendar question']);assert.equal(await page.locator('.vp3-orb-bar textarea').inputValue(),'');});
  await check('shared tools and voice controls route once to the canonical popup controls',async()=>{
    await page.frameLocator('iframe').locator('#chatForm').evaluate(form=>{const tools=document.createElement('button');tools.type='button';tools.id='chatToolsButton';tools.addEventListener('click',()=>window.toolsOpened=(window.toolsOpened||0)+1);form.prepend(tools);
      document.getElementById('chatVoiceButton').addEventListener('click',()=>{window.voiceToggles=(window.voiceToggles||0)+1;window.testState={state:'idle',voiceEnabled:window.voiceToggles%2===1};});});
    await page.locator('.vp3-orb-bar [data-orb-tools]').click();await page.waitForFunction(()=>document.querySelector('iframe').contentWindow.toolsOpened===1);
    await page.locator('.vp3-orb-bar [data-orb-voice]').click();await page.waitForFunction(()=>document.querySelector('.vp3-orb-bar [data-orb-voice]').getAttribute('aria-pressed')==='true');
    await page.locator('.vp3-orb-bar [data-orb-voice]').click();await page.waitForFunction(()=>document.querySelector('iframe').contentWindow.voiceToggles===2);
    assert.equal(await page.evaluate(()=>captureRequests),0);
  });
  await check('existing popup draft blocks replacement and preserves new text',async()=>{await page.frameLocator('iframe').locator('#chatInput').fill('Existing draft');await page.locator('.vp3-orb-bar textarea').fill('New message');await page.locator('.vp3-orb-bar button[type=submit]').click();await page.waitForFunction(()=>document.querySelector('.vp3-orb-bubble').textContent.includes('existing draft'));assert.equal(await page.frameLocator('iframe').locator('#chatInput').inputValue(),'Existing draft');assert.equal(await page.locator('.vp3-orb-bar textarea').inputValue(),'New message');});
  await check('closing popup keeps conversation and does not reopen for replies',async()=>{await page.locator('#vp3AgentChatPopup header button').click();await page.evaluate(()=>{const child=document.querySelector('iframe').contentWindow;child.testState={state:'speaking',recording:true};});await page.waitForFunction(()=>document.querySelector('.vp3-orb-root').dataset.state==='speaking');assert.equal(await page.locator('#vp3AgentChatPopup').isVisible(),false);assert.equal(await page.locator('.vp3-orb-root').getAttribute('data-recording'),'true');});
  await check('forged state messages from other windows are ignored',async()=>{await page.evaluate(()=>window.dispatchEvent(new MessageEvent('message',{origin:location.origin,source:window,data:{channel:'vp3-orb',kind:'state',state:{state:'error'}}})));assert.equal(await page.locator('.vp3-orb-root').getAttribute('data-state'),'speaking');});
  await check('Stop reaches the existing child voice owner',async()=>{await page.locator('.vp3-orb-root').hover();await page.locator('[data-orb-stop]').click();await page.waitForFunction(()=>document.querySelector('iframe').contentWindow.stops===1);});
  await check('a hidden popup keeps one embedded conversation',async()=>{await page.locator('.vp3-orb-ball').press('Enter');assert.equal(await page.locator('iframe').count(),1);await page.locator('#vp3AgentChatPopup header button').click();});
  await check('voice enrollment waits for the existing popup guard and cancellation cannot replay it',async()=>{await page.evaluate(()=>{VP3AgentOrb.startVoiceEnrollment('cancelled');VP3AgentOrb.cancelVoiceEnrollment();});await page.waitForTimeout(50);await page.frameLocator('iframe').locator('body').evaluate(()=>{window.VP3VoiceGuard={beginEnrollment:id=>window.enrolledVoice=id,cancelEnrollment:()=>window.enrolledVoice='',inviteIntroduction:()=>{}};window.dispatchEvent(new Event('vp3:voice-guard-ready'));});assert.equal(await page.evaluate(()=>document.querySelector('iframe').contentWindow.enrolledVoice||''),'');await page.evaluate(()=>VP3AgentOrb.startVoiceEnrollment('participant-7'));await page.waitForFunction(()=>document.querySelector('iframe').contentWindow.enrolledVoice==='participant-7');assert.equal(await page.locator('iframe').count(),1);await page.locator('#vp3AgentChatPopup header button').click();});
  await check('dragging keeps Chat closed and docked Chat restores the saved floating position',async()=>{
    const orb = page.locator('.vp3-orb-ball');
    const root = page.locator('.vp3-orb-root');
    const popup = page.locator('#vp3AgentChatPopup');
    const initial = await orb.boundingBox();
    await page.mouse.move(initial.x + 30, initial.y + 30);
    await page.mouse.down();
    await page.mouse.move(initial.x - 170, initial.y - 90, {steps:8});
    await page.mouse.up();
    assert.equal(await popup.isVisible(), false);
    assert.ok((await orb.boundingBox()).x < initial.x - 100);
    const saved = await root.boundingBox();
    await page.locator('.vp3-orb-ball').press('Enter');
    await popup.waitFor();
    assert.equal(await orb.getAttribute('aria-expanded'), 'true');
    await orb.focus();
    await page.keyboard.press('Enter');
    await popup.waitFor({state:'hidden'});
    assert.equal(await orb.getAttribute('aria-expanded'), 'false');
    const restored = await root.boundingBox();
    assert.deepEqual([restored.x, restored.y], [saved.x, saved.y]);
  });
  // Use a fresh page for camera lifecycle so the popup cannot obscure the controls.
  await page.goto(url+'/camera');await page.locator('.vp3-orb-root').hover();await page.locator('[data-orb-eyes]').click();
  const face={box:[128,144,128,144],embedding:Array(32).fill(0).map((_,i)=>i===0?1:0)};
  await page.evaluate(face=>window.mockFaces=[face],face);
  await check('camera needs explicit Start and requests no audio',async()=>{assert.equal(await page.evaluate(()=>captureRequests),0);await page.locator('[data-eyes-start]').click();await page.waitForFunction(()=>window.captureRequests===1);});
  await check('unknown stable arrival gets one automatic introduction',async()=>{await page.waitForFunction(()=>window.greetings.length===1,{},{timeout:15000});assert.match(await page.evaluate(()=>greetings[0]),/What’s your name/);assert.equal(await page.locator('.vp3-eyes-box').count(),1);assert.ok((await page.evaluate(()=>events)).every(e=>!('embedding' in e)&&e.authentication_authority===false));});
  await check('enrollment requires participant consent',async()=>{await page.locator('[data-eyes-name]').fill('David');await page.locator('[data-eyes-enroll]').click();assert.equal(await page.evaluate(()=>saved.length),0);assert.match(await page.locator('[data-eyes-status]').textContent(),/agree/);});
  await check('consented enrollment collects three local samples',async()=>{await page.locator('[data-eyes-consent]').check();await page.waitForFunction(()=>window.saved.length===1);assert.equal(await page.evaluate(()=>saved[0].embeddings.length),3);assert.equal(await page.evaluate(()=>saved[0].portraits.length),3);assert.equal(await page.locator('.vp3-eyes-portraits img').count(),3);assert.equal(await page.locator('[data-eyes-consent]').isChecked(),false);});
  await check('the visual capture button saves three portraits when already authorized',async()=>{await page.locator('[data-eyes-name]').fill('David');await page.locator('[data-eyes-consent]').evaluate(n=>{n.checked=true;});await page.locator('[data-eyes-enroll]').click();await page.waitForFunction(()=>saved.length===2);assert.equal(await page.evaluate(()=>saved[1].portraits.length),3);assert.equal(await page.locator('.vp3-eyes-portraits img').count(),3);});
  await check('camera Stop releases track and clears labels',async()=>{await page.locator('[data-eyes-stop]').click();await page.waitForFunction(()=>window.testStream.getTracks().every(t=>t.readyState==='ended'));assert.equal(await page.locator('.vp3-eyes-box').count(),0);assert.ok((await page.evaluate(()=>events)).some(e=>e.event_type==='departure'));});
  await check('camera pauses on hidden pages by default',async()=>{
    assert.equal(await page.locator('[data-eyes-pause-hidden]').isChecked(),true);
    await page.locator('[data-eyes-start]').click();await page.waitForFunction(()=>VP3AgentEyes.isActive());
    await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true});document.dispatchEvent(new Event('visibilitychange'));});
    await page.waitForFunction(()=>!VP3AgentEyes.isActive());assert.equal(await page.evaluate(()=>testStream.getTracks().every(t=>t.readyState==='ended')),true);
    await page.evaluate(()=>Object.defineProperty(document,'hidden',{configurable:true,value:false}));
  });
  await check('turning hidden-page pause off retains the camera through scans and persists',async()=>{
    await page.locator('[data-eyes-camera-settings] summary').click();await page.locator('[data-eyes-pause-hidden]').uncheck();await page.locator('[data-eyes-start]').click();await page.waitForFunction(()=>VP3AgentEyes.isActive());
    await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true});document.dispatchEvent(new Event('visibilitychange'));});
    await page.waitForTimeout(2100);assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()&&testStream.getTracks().every(t=>t.readyState==='live')),true);
    await page.evaluate(()=>{window.cameraAllowed=false;});await page.waitForFunction(()=>!VP3AgentEyes.isActive());
    assert.equal(await page.evaluate(()=>testStream.getTracks().every(t=>t.readyState==='ended')),true,'Other camera restrictions still stop capture');
    await page.reload();await page.waitForFunction(()=>window.VP3AgentEyes);assert.equal(await page.locator('[data-eyes-pause-hidden]').isChecked(),false);
    await page.evaluate(()=>VP3AgentEyes.toggle());await page.locator('[data-eyes-camera-settings] summary').click();await page.locator('[data-eyes-pause-hidden]').check();
  });
  await check('stopped model startup cannot open camera later',async()=>{await page.reload();await page.locator('.vp3-orb-root').hover();await page.locator('[data-orb-eyes]').click();await page.evaluate(()=>window.deferModel=true);await page.locator('[data-eyes-start]').click();await page.waitForFunction(()=>typeof window.releaseModel==='function');await page.locator('[data-eyes-stop]').click();await page.evaluate(()=>window.releaseModel());await page.waitForTimeout(80);assert.equal(await page.evaluate(()=>captureRequests),0);});
  await check('mobile orb and popup stay inside viewport',async()=>{await page.setViewportSize({width:390,height:740});await page.locator('[data-eyes-close]').click();await page.locator('.vp3-orb-ball').press('Enter');const r=await page.locator('#vp3AgentChatPopup').boundingBox();assert.ok(r.x>=0&&r.x+r.width<=391&&r.y>=0&&r.y+r.height<=741);});
  await check('reduced motion keeps the orbit static and the personal orb can switch shapes',async()=>{
    const motionPage=await context.newPage();
    motionPage.on('pageerror',error=>errors.push(error.message));
    await motionPage.emulateMedia({reducedMotion:'reduce'});
    await motionPage.goto(url+'/orb-appearance');
    const orb=motionPage.locator('.vp3-orb-ball .vp3-public-orb-rendered');
    await orb.waitFor();
    const rings=orb.locator('[data-orb-ring]');
    const points=orb.locator('.vp3-public-orb-points');
    const cloud=orb.locator('.vp3-public-orb-cloud');
    await motionPage.evaluate(()=>window.testState={state:'speaking',recording:false});
    await motionPage.waitForFunction(()=>document.querySelector('.vp3-orb-root').dataset.state==='speaking');
    assert.equal(await motionPage.locator('.vp3-orb-ball').evaluate(node=>getComputedStyle(node).animationName),'none');
    assert.deepEqual(await rings.evaluateAll(nodes=>nodes.map(node=>getComputedStyle(node).animationName)),['none','none','none']);
    const setShape=shape=>motionPage.evaluate(shape=>window.dispatchEvent(new CustomEvent('vp3:agent-orb-shape',{detail:{shape}})),shape);
    const pixels=canvas=>canvas.evaluate(node=>node.toDataURL());
    const orbitImage=await pixels(points);
    const ambientImage=await pixels(cloud);
    await motionPage.waitForTimeout(120);
    assert.ok(await pixels(points)===orbitImage,'Reduced-motion sphere stays static');
    assert.ok(await pixels(cloud)===ambientImage,'Reduced-motion ambient particles stay static');

    await setShape('particle_face');
    const pulse=orb.locator('[data-orb-ring="pulse"]');
    const primary=orb.locator('[data-orb-ring="primary"]');
    const secondary=orb.locator('[data-orb-ring="secondary"]');
    await primary.waitFor({state:'hidden'});
    assert.equal(await secondary.isVisible(),false);
    assert.equal(await pulse.isVisible(),true);
    assert.equal(await cloud.isVisible(),false);
    const faceImage=await pixels(points);
    assert.ok(faceImage!==orbitImage,'The face uses a different particle drawing');
    await motionPage.waitForTimeout(120);
    assert.ok(await pixels(points)===faceImage,'Reduced-motion face stays static');

    await setShape('orbit');
    await primary.waitFor({state:'visible'});
    assert.equal(await secondary.isVisible(),true);
    assert.equal(await cloud.isVisible(),true);
    assert.ok(await pixels(points)===orbitImage,'Returning to the orbit restores the sphere');
    assert.ok(await pixels(cloud)===ambientImage,'Returning to the orbit restores the ambient particles');
    await motionPage.close();
  });
  await page.setViewportSize({width:1280,height:850});await page.goto(url+'/engagement');await page.locator('.vp3-orb-root').hover();await page.locator('[data-orb-eyes]').click();await page.evaluate(face=>window.mockFaces=[face],face);await page.locator('[data-eyes-start]').click();await page.waitForFunction(()=>window.greetings.length===1);
  await check('popup chat introduction saves a canonical name and labels the current participant without silent visual consent',async()=>{
    await page.locator('[data-eyes-close]').click();await page.locator('.vp3-orb-ball').press('Enter');const child=page.frameLocator('iframe');await child.locator('#chatInput').fill('Are you listening?');await child.locator('#sendChatButton').click();await page.waitForTimeout(80);assert.equal(await page.evaluate(()=>profiles.length),0);
    await child.locator('#chatInput').fill('My name is David Evans.');await child.locator('#sendChatButton').click();await page.waitForFunction(()=>window.profiles.length===1);await page.waitForFunction(()=>document.querySelector('[data-eyes-people]').textContent.includes('David Evans'));assert.equal(await page.evaluate(()=>profiles[0].recognitionEnabled),false);assert.equal(await page.evaluate(()=>saved.length),0);assert.ok((await page.evaluate(()=>events)).some(e=>e.identity_source==='self_introduction'&&e.display_name==='David Evans'));
    await child.locator('#sendChatButton').click();await page.waitForTimeout(80);assert.equal(await page.evaluate(()=>profiles.length),1);await page.locator('#vp3AgentChatPopup header button').click();
  });
  await check('plain yes in popup captures photos without sending a second general Chat request',async()=>{await page.waitForFunction(()=>greetings.some(t=>t.includes('remember me visually')));await page.locator('.vp3-orb-ball').press('Enter');const child=page.frames().find(f=>f!==page.mainFrame());const before=await child.evaluate(()=>window.submissions.length);await child.locator('#chatInput').fill('Yes');await child.locator('#sendChatButton').click();await page.waitForFunction(()=>saved.length===1);assert.equal(await child.evaluate(()=>window.submissions.length),before);assert.equal(await page.evaluate(()=>profiles[0].embeddings.length),3);assert.equal(await page.evaluate(()=>profiles[0].portraits.length),3);assert.equal(await page.evaluate(()=>profiles[0].recognitionEnabled),true);await child.waitForFunction(()=>document.querySelector('[data-photo-state]')?.dataset.photoState==='saved');assert.match(await child.locator('[data-photo-state]').innerText(),/Three photos saved/);assert.equal(await child.locator('[data-photo-state] img').count(),0);await child.getByRole('button',{name:'Open Agent Eyes gallery'}).click();await page.waitForFunction(()=>!document.querySelector('.vp3-eyes-panel').hidden);await page.locator('[data-eyes-close]').click();await page.locator('#vp3AgentChatPopup header button').click();});
  await check('orb follows mirrored camera movement and remains within the viewport',async()=>{await page.mouse.move(0,0);await page.locator('h1').click();await page.evaluate(()=>window.mockFaces[0].box[0]=.12*640);await page.waitForTimeout(1800);const right=await page.locator('.vp3-orb-root').boundingBox();await page.evaluate(()=>window.mockFaces[0].box[0]=.68*640);await page.waitForTimeout(1800);const left=await page.locator('.vp3-orb-root').boundingBox();assert.ok(left.x<right.x-100);assert.ok(left.x>=0&&left.y>=0&&left.x+left.width<=1281&&left.y+left.height<=851);});
  await check('reduced motion and camera Stop halt following',async()=>{await page.emulateMedia({reducedMotion:'reduce'});const before=await page.locator('.vp3-orb-root').boundingBox();await page.evaluate(()=>window.VP3AgentOrb.follow([{box:[.1,.3,.2,.2]}]));await page.waitForTimeout(180);const after=await page.locator('.vp3-orb-root').boundingBox();assert.equal(after.x,before.x);await page.evaluate(()=>window.VP3AgentEyes.stop());assert.equal(await page.locator('.vp3-orb-root').getAttribute('data-following'),'false');});
  if(process.env.ORB_SCREENSHOT)await page.screenshot({path:process.env.ORB_SCREENSHOT});
  assert.deepEqual(errors,[],'uncaught browser errors');await context.close();
  console.log(`AGENT_ORB_BROWSER=PASS (${checks} cases)`);
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
