import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {execFileSync} from 'node:child_process';
import {chromium} from 'playwright';
const read=name=>fs.readFileSync(name,'utf8');
const markup=execFileSync(process.env.VP3_PHP_BINARY||'php',['tests/member-agent-voice-fixture.php'],{encoding:'utf8'});
const chatMarkup=execFileSync(process.env.VP3_PHP_BINARY||'php',['tests/member-agent-voice-fixture.php','main-chat'],{encoding:'utf8'});
let agents=[{id:7,display_name:'Longfellow',is_default:1,is_active:1,voice_enabled:0}],enabled=true,autoGreet=false,autoGreetReady=true,savedVoice={voice_id:'',voice_name:''},writes=[];
let phoneAssigned=false,calling={owner_user_id:1,available:true,enabled:true,revision:0};
let cartRequests=0,cartStatus=200,cartGate=null;
let cartData={owner_id:1,currency:'usd',cart:{revision:1,items:[{product_id:'fixture-kit',quantity:2,product:{title:'Test kit <img src=x onerror=alert(1)>',price_cents:1250,currency:'usd'}}]}};
const server=http.createServer(async(req,res)=>{
 const url=new URL(req.url,'http://test');
 if(url.pathname.startsWith('/api/')){
  const chunks=[];for await(const chunk of req)chunks.push(chunk);const body=JSON.parse(Buffer.concat(chunks).toString()||'{}');
  if(req.method==='POST')writes.push({path:url.pathname,...body});
  let result={ok:true};
  if(url.pathname.includes('hardware-store')){
   assert.equal(req.method,'POST');assert.equal(body.action,'cart_summary');assert.equal(body.owner_id,1);assert.equal(body.csrf_token,'test');cartRequests++;
   const snapshot=structuredClone(cartData);if(cartGate)await cartGate;
   res.statusCode=cartStatus;result=cartStatus===200?{ok:true,...snapshot}:{ok:false,error:'Private SQL details must not be displayed.'};
  }else if(url.pathname.includes('user-agent-system')){
   if(body.action==='set_default_agent')agents=agents.map(a=>({...a,is_default:Number(a.id===body.agent_id)}));
   result.state={agents,system_voice:savedVoice};
  }else if(url.pathname.includes('phone-cloud')){
   if(body.action==='set_browser_calling'){assert.equal(req.headers['x-vp3-phone-owner'],'1');assert.equal(body.revision,calling.revision);assert.equal(typeof body.enabled,'boolean');calling={...calling,enabled:body.enabled,revision:calling.revision+1};result.browser_calling=calling;}
   result.state={number:phoneAssigned?{id:1,phone_e164:'+16025550111',agent_name:'Longfellow'}:null,browser_calling:calling};
  }else if(url.pathname.includes('studio-voice-profile'))result.state={voice:{has_clone_binding:true,clone_enabled:true}};
  else if(url.pathname.includes('chat-settings')){
   if(body.action==='save_agent_voice')enabled=body.agent_voice_enabled;
   if(body.action==='save_auto_greet')autoGreet=body.auto_greet_enabled;
   result={ok:true,agent_voice_allowed:true,agent_auto_greet_allowed:true,agent_auto_greet_ready:autoGreetReady,chat:{agent_voice_enabled:enabled,auto_greet_enabled:autoGreet}};
  }
  else if(url.pathname.includes('agent-voice-settings')){
   if(body.action==='save_system_voice')savedVoice={voice_id:body.voice_id,voice_name:body.voice_id?'George':''};
   result={ok:true,selected:savedVoice,voices:[{voice_id:'GeorgeVoice123',name:'George'}]};
  }else result={ok:true,ready:true,verified:true,voice_name:savedVoice.voice_name||'Configured voice',voice_source:'account_default'};
  res.setHeader('Content-Type','application/json');res.end(JSON.stringify(result));return;
 }
 if(url.pathname.endsWith('.js')||url.pathname.endsWith('.css')){res.setHeader('Content-Type',url.pathname.endsWith('.css')?'text/css':'text/javascript');res.end(read(url.pathname.slice(1)));return;}
 const actualMarkup=url.pathname==='/chat'?chatMarkup:markup;
 const pageMarkup=url.searchParams.has('legacy')?actualMarkup.replaceAll('data-vp3-global-agent-voice',''):actualMarkup;
 const menuScript='<script src="/member-agent-voice-menu.js"></script>',settingsScript=url.pathname==='/chat'?'<script src="/chat-settings-v237.js"></script>':'';
 const runtimeScripts=url.searchParams.has('reverse')?settingsScript+menuScript:menuScript+settingsScript;
 const popupCss='<link rel="stylesheet" href="/agent-composer-v1.css">';
 res.setHeader('Content-Type','text/html');res.end(`<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/chat-header-ui.css">${url.searchParams.has('popup-first')?popupCss:''}<link rel="stylesheet" href="/member-agent-voice-menu.css">${url.searchParams.has('popup-first')?'':popupCss}<link rel="stylesheet" href="/agent-orb.css"><style>body{margin:0;font:14px system-ui}.chat-top-dropdown{position:fixed;right:10px;top:50px}</style><main><h1>${url.pathname==='/chat'?'Agent Chat':'Account'}</h1>${pageMarkup}</main><script>
window.originalVoiceToggle=document.querySelector('[data-agent-voice-toggle]');document.getElementById('chatProfileButton').addEventListener('click',()=>document.getElementById('chatProfileDropdown').hidden=!document.getElementById('chatProfileDropdown').hidden);
window.speechCount=0;window.busy=false;window.VP3_ORB_ADAPTER={ownerKey:'1',chatUrl:'/chat',isMainChat:()=>location.pathname==='/chat',state:()=>({state:'idle'}),busy:()=>window.busy,greet:async()=>{speechCount++;return window.allowAudio!==false;},responseWindow:()=>{window.responseStarts=(window.responseStarts||0)+1;return true;},cancelResponseWindow:()=>{window.responseCancels=(window.responseCancels||0)+1;}};
window.VP3EyesCore={visualState:v=>({state:v.state||'idle',recording:false}),followPoint:()=>null};
window.STONEFELLOW_CHAT_SETTINGS={endpoint:'/api/chat-settings-v237.php',csrf:'test'};
window.permission={state:'granted',onchange:null};Object.defineProperty(navigator,'permissions',{value:{query:async()=>permission}});
window.mediaCalls=0;Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async()=>{mediaCalls++;return {getTracks:()=>[{stop(){}}]};}}});
</script>${runtimeScripts}<script src="/agent-orb.js"></script><script src="/agent-orb-motion.js"></script><script src="/agent-welcome.js"></script><script src="/agent-response-window.js"></script>`);
});
await new Promise(r=>server.listen(0,'127.0.0.1',r));const base=`http://127.0.0.1:${server.address().port}`;
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});let checks=0;
const check=async(name,fn)=>{await fn();console.log('PASS '+name);checks++;};
try{
 const context=await browser.newContext({viewport:{width:1280,height:800}}),page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.goto(base+'/chat');await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.agent);
 await check('one upper voice toggle with both real menu and Chat settings runtimes',async()=>{await page.locator('#chatProfileButton').click();assert.equal(await page.locator('#chatProfileDropdown input[aria-label="Agent Voice"]').count(),1);assert.equal(await page.locator('#chatProfileDropdown .chat-profile-summary input[aria-label="Agent Voice"]').count(),1);assert.equal(await page.locator('.vp3-agent-voice-dashboard input[aria-label="Agent Voice"]').count(),0);});
 await check('Agent Voice and Auto Greet stay aligned and independently persist',async()=>{
  const voice=page.getByRole('checkbox',{name:'Agent Voice',exact:true});
  const greet=page.getByRole('checkbox',{name:'Auto Greet',exact:true});
  const row=page.getByRole('group',{name:'Agent voice preferences'});
  assert.equal(await row.getByRole('checkbox').count(),2);
  const voiceBox=await voice.boundingBox(),greetBox=await greet.boundingBox();
  assert.equal(voiceBox.y,greetBox.y);
  assert.ok(voiceBox.x+voiceBox.width<greetBox.x);
  assert.ok(await voice.isChecked());
  assert.equal(await greet.isChecked(),false);
  if(process.env.VP3_AGENT_MENU_SCREENSHOTS)await page.screenshot({path:process.env.VP3_AGENT_MENU_SCREENSHOTS+'/agent-menu-desktop.png'});
  await page.evaluate(()=>{window.lastAutoGreet=null;window.addEventListener('vp3:agent-auto-greet',event=>{window.lastAutoGreet=event.detail.enabled;});});
  await greet.focus();await page.keyboard.press('Space');
  await page.waitForFunction(()=>window.lastAutoGreet===true);
  assert.equal(writes.filter(w=>w.action==='save_auto_greet'&&w.auto_greet_enabled===true).length,1);
  assert.equal(writes.filter(w=>w.action==='save_agent_voice').length,0);
  assert.ok(await voice.isChecked());
  await page.reload();
  await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.autoGreetEnabled===true);
  await page.locator('#chatProfileButton').click();
  assert.ok(await greet.isChecked());
  await greet.uncheck();
  await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.autoGreetEnabled===false);
  assert.equal(writes.filter(w=>w.action==='save_auto_greet'&&w.auto_greet_enabled===false).length,1);
  assert.ok(await voice.isChecked());
 });
 await check('320px menu keeps both switches on one row and explains unavailable storage',async()=>{
  const narrow=await browser.newContext({viewport:{width:320,height:680},hasTouch:true});
  const small=await narrow.newPage();
  autoGreetReady=false;
  try {
   await small.goto(base+'/chat');await small.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.agent);
   await small.locator('#chatProfileButton').tap();
   const voice=small.getByRole('checkbox',{name:'Agent Voice',exact:true});
   const greet=small.getByRole('checkbox',{name:'Auto Greet',exact:true});
   const voiceBox=await voice.boundingBox(),greetBox=await greet.boundingBox();
   assert.equal(voiceBox.y,greetBox.y);
   assert.ok(voiceBox.x>=0&&greetBox.x+greetBox.width<=320);
   assert.ok(await voice.isEnabled());
   assert.ok(await greet.isDisabled());
   assert.match(await small.locator('label').filter({has:greet}).getAttribute('title'),/Database Upgrade/);
   if(process.env.VP3_AGENT_MENU_SCREENSHOTS)await small.screenshot({path:process.env.VP3_AGENT_MENU_SCREENSHOTS+'/agent-menu-mobile.png'});
  } finally {autoGreetReady=true;await narrow.close();}
 });
 await check('a cross-tab Auto Greet opt-out is delivered while settings are still loading',async()=>{
  const early=await context.newPage();
  let resolveSettings;
  const waitingForSettings=new Promise(resolve=>{resolveSettings=resolve;});
  await early.route('**/api/chat-settings-v237.php?*',resolveSettings);
  await early.addInitScript(()=>{
   window.STONEFELLOW_CHAT={autoGreetEnabled:true};
   window.earlyAutoGreet=[];
   window.addEventListener('vp3:agent-auto-greet',event=>window.earlyAutoGreet.push(event.detail));
  });
  await early.goto(base+'/account');
  await waitingForSettings;
  try {
   await page.evaluate(()=>localStorage.setItem('vp3:auto-greet-sync:1',JSON.stringify({enabled:false,at:Date.now()})));
   await early.waitForFunction(()=>window.earlyAutoGreet.some(event=>event.enabled===false&&event.fromStorage===true));
   assert.equal(await early.evaluate(()=>window.STONEFELLOW_CHAT.autoGreetEnabled),false);
  } finally {await early.close();}
 });
 await check('an authorized read cancels a stale Auto Greet bootstrap',async()=>{
  const stale=await context.newPage();
  await stale.addInitScript(()=>{
   window.STONEFELLOW_CHAT={autoGreetEnabled:true};
   window.addEventListener('vp3:agent-auto-greet',event=>{window.staleAutoGreet=event.detail;});
  });
  try {
   await stale.goto(base+'/chat');
   await stale.waitForFunction(()=>window.staleAutoGreet?.enabled===false&&window.staleAutoGreet?.source==='settings-read');
   assert.equal(await stale.evaluate(()=>window.STONEFELLOW_CHAT.autoGreetEnabled),false);
  } finally {await stale.close();}
 });
 await check('Chat skips the Orb greeting with Agent Voice and microphone permission enabled',async()=>{for(let index=0;index<2;index++){await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.agent);assert.equal(await page.evaluate(()=>speechCount),0);assert.equal(await page.evaluate(()=>mediaCalls),0);assert.equal(await page.locator('.vp3-agent-setup-notice').count(),0);if(index===0)await page.reload();}});
 await check('saved microphone permission still greets once outside Chat without requesting capture',async()=>{const account=await context.newPage();await account.goto(base+'/account');await account.waitForFunction(()=>speechCount===1);assert.equal(await account.evaluate(()=>mediaCalls),0);await account.reload();await account.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.agent);assert.equal(await account.evaluate(()=>speechCount),0);await account.close();});
 await page.locator('#chatProfileButton').click();
 await check('actual system voice dropdown persists provider choice',async()=>{await page.waitForSelector('[data-vp3-system-voice] option[value="GeorgeVoice123"]',{state:'attached'});await page.locator('[data-vp3-system-voice]').selectOption('GeorgeVoice123');await page.waitForFunction(()=>document.querySelector('[data-vp3-system-voice-status]').textContent.includes('saved'));assert.equal(savedVoice.voice_id,'GeorgeVoice123');assert.equal(writes.filter(w=>w.action==='save_system_voice').length,1);});
 await check('single master mutation persists and follows navigation to another member page',async()=>{await page.locator('[data-vp3-global-agent-voice]').uncheck();await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.enabled===false);assert.equal(writes.filter(w=>w.action==='save_agent_voice').length,1);await page.goto(base+'/account');await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.enabled===false);await page.locator('#chatProfileButton').click();assert.equal(await page.locator('[data-vp3-global-agent-voice]').isChecked(),false);assert.equal(await page.locator('[data-vp3-global-agent-voice]').count(),1);assert.equal(await page.locator('[data-vp3-system-voice]').inputValue(),'GeorgeVoice123');});
 await check('unfinished default selection persists reminder until saved',async()=>{agents=[...agents.map(a=>({...a,is_default:0})),{id:8,display_name:'Guide',is_default:0,is_active:1}];await page.reload();await page.waitForSelector('.vp3-agent-setup-notice:not([hidden])');assert.match(await page.locator('.vp3-agent-setup-notice').innerText(),/Choose your default agent/);await page.locator('.vp3-agent-setup-notice button').click();await page.locator('[data-vp3-agent-selector]').selectOption('8');await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.agent?.id===8);assert.equal(agents.find(a=>a.id===8).is_default,1);assert.equal(await page.locator('.vp3-agent-setup-notice').isVisible(),false);});
 await check('reply window starts only after completed spoken question with voice enabled',async()=>{await page.locator('[data-vp3-global-agent-voice]').check();await page.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE.enabled);await page.evaluate(()=>{window.responseStarts=0;window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'start',text:'What should I call you?'}}));});assert.equal(await page.evaluate(()=>responseStarts),0);await page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail:{state:'end',text:'What should I call you?',completed:true}})));await page.waitForFunction(()=>responseStarts===1);await page.evaluate(()=>{for(const detail of [{state:'start',text:'Cancel?'},{state:'end',text:'Cancel?',completed:false},{state:'start',text:'Information only.'},{state:'end',text:'Information only.',completed:true}])window.dispatchEvent(new CustomEvent('stonefellow:agent-proactive-speech',{detail}));});assert.equal(await page.evaluate(()=>responseStarts),1);});
 await check('Eyes start, permission denial and Eyes stop obey bounded listening authority',async()=>{await page.evaluate(()=>window.dispatchEvent(new Event('vp3:agent-eyes-started')));await page.waitForFunction(()=>responseStarts===2);await page.evaluate(()=>{permission.state='denied';window.dispatchEvent(new Event('vp3:agent-eyes-started'));});await page.waitForTimeout(50);assert.equal(await page.evaluate(()=>responseStarts),2);await page.evaluate(()=>window.dispatchEvent(new Event('vp3:agent-eyes-stopped')));assert.ok(await page.evaluate(()=>responseCancels)>0);});
 await page.locator('#chatProfileButton').click();
 await check('orb moves within viewport with camera off, freezes near pointer and respects reduced motion',async()=>{await page.clock.install();await page.mouse.move(600,400);const before=await page.locator('.vp3-orb-root').boundingBox();await page.clock.runFor(10000);const moved=await page.locator('.vp3-orb-root').boundingBox();assert.ok(Math.hypot(moved.x-before.x,moved.y-before.y)>15);assert.ok(moved.x>=0&&moved.y>=0&&moved.x+moved.width<=1280&&moved.y+moved.height<=800);await page.mouse.move(moved.x+10,moved.y+10);const paused=await page.locator('.vp3-orb-root').boundingBox();await page.clock.runFor(3000);assert.deepEqual(await page.locator('.vp3-orb-root').boundingBox(),paused);await page.mouse.move(600,400);await page.emulateMedia({reducedMotion:'reduce'});const reduced=await page.locator('.vp3-orb-root').boundingBox();await page.clock.runFor(5000);assert.deepEqual(await page.locator('.vp3-orb-root').boundingBox(),reduced);assert.equal(await page.locator('.vp3-orb-root').getAttribute('data-floating'),'false');assert.equal(await page.locator('[data-orb-motion]').count(),0);});
 await check('orb controls hide until hover or keyboard focus and remain available by touch',async()=>{await page.mouse.move(500,400);await page.evaluate(()=>document.activeElement?.blur());assert.equal(await page.locator('.vp3-orb-controls').evaluate(n=>getComputedStyle(n).visibility),'hidden');await page.locator('.vp3-orb-root').hover();assert.equal(await page.locator('.vp3-orb-controls').evaluate(n=>getComputedStyle(n).visibility),'visible');await page.mouse.move(500,400);await page.locator('.vp3-orb-ball').focus();assert.equal(await page.locator('.vp3-orb-controls').evaluate(n=>getComputedStyle(n).visibility),'visible');await page.evaluate(()=>{document.activeElement.blur();const ball=document.querySelector('.vp3-orb-ball');ball.dispatchEvent(new PointerEvent('pointerdown',{bubbles:true,pointerType:'touch',button:1}));});assert.equal(await page.locator('.vp3-orb-controls').evaluate(n=>getComputedStyle(n).visibility),'visible');await page.locator('h1').click();assert.equal(await page.locator('.vp3-orb-controls').evaluate(n=>getComputedStyle(n).visibility),'hidden');});
 for(const route of ['/chat?legacy=1','/chat?legacy=1&reverse=1','/account?legacy=1'])await check('legacy upper toggle is adopted once on '+route,async()=>{
  const isolated=await browser.newContext(),p=await isolated.newPage();await p.goto(base+route);await p.waitForFunction(()=>window.VP3_AGENT_PREFERENCE_STATE?.agent);
  await p.locator('#chatProfileButton').click();
  assert.equal(await p.locator('#chatProfileDropdown input[aria-label="Agent Voice"]').count(),1);
  assert.equal(await p.evaluate(()=>document.querySelector('[data-vp3-global-agent-voice]')===originalVoiceToggle),true,'Keep the original upper control');
  const before=writes.filter(w=>w.action==='save_agent_voice').length;await p.locator('[data-vp3-global-agent-voice]').uncheck();await p.waitForFunction(()=>VP3_AGENT_PREFERENCE_STATE.enabled===false);
  assert.equal(writes.filter(w=>w.action==='save_agent_voice').length,before+1,'One change produces exactly one request');
  await p.locator('[data-vp3-global-agent-voice]').check();await p.waitForFunction(()=>VP3_AGENT_PREFERENCE_STATE.enabled===true);
  await p.evaluate(()=>{const duplicate=originalVoiceToggle.closest('label').cloneNode(true);duplicate.querySelector('input').removeAttribute('data-vp3-global-agent-voice');document.querySelector('[data-vp3-agent-voice-body]').append(duplicate);});
  await p.waitForFunction(()=>document.querySelectorAll('#chatProfileDropdown input[aria-label="Agent Voice"]').length===1);
  assert.equal(await p.evaluate(()=>document.querySelector('[data-vp3-global-agent-voice]')===originalVoiceToggle),true);
  await isolated.close();
 });
 await check('assigned-number Browser calling defaults On and the universal switch persists Off across pages and tabs',async()=>{
  phoneAssigned=true;await page.goto(base+'/chat');await page.locator('#chatProfileButton').click();
  const toggle=page.getByRole('switch',{name:'Browser calling',exact:true});await toggle.waitFor();assert.equal(await toggle.isChecked(),true);
  await toggle.uncheck();await page.waitForFunction(()=>document.querySelector('[aria-label="Browser calling"]').disabled===false);
  assert.equal(calling.enabled,false);assert.equal(writes.filter(w=>w.action==='set_browser_calling').length,1);
  await page.goto(base+'/account');await page.locator('#chatProfileButton').click();await toggle.waitFor();assert.equal(await toggle.isChecked(),false);
  const second=await context.newPage();await second.goto(base+'/chat');await second.locator('#chatProfileButton').click();await second.getByRole('switch',{name:'Browser calling',exact:true}).waitFor();
  assert.equal(await second.getByRole('switch',{name:'Browser calling',exact:true}).isChecked(),false);
  await toggle.check();await second.waitForFunction(()=>document.querySelector('[aria-label="Browser calling"]')?.checked===true);
  assert.equal(calling.enabled,true);assert.equal(writes.filter(w=>w.action==='set_browser_calling').length,2);
  assert.equal(await page.locator('[aria-label="Browser calling"]').count(),1);await second.close();
 });
 await check('user-menu tabs read the owner cart on demand, preserve Account drafts and clear stale private responses',async()=>{
  const isolated=await browser.newContext({viewport:{width:1280,height:700}}),p=await isolated.newPage();p.on('pageerror',e=>errors.push(e.message));
  const before=cartRequests;await p.goto(base+'/chat');await p.locator('#chatProfileButton').click();await p.locator('[data-vp3-agent-name]').waitFor();
  assert.equal(cartRequests,before);assert.equal(await p.locator('.vp3-agent-voice-head,[data-vp3-voice-provider]').count(),0);
  assert.equal(await p.getByRole('tablist',{name:'User menu'}).getByRole('tab').count(),2);
  await p.getByLabel('Agent name',{exact:true}).fill('Unsaved account draft');await p.getByRole('tab',{name:'Shopping cart',exact:true}).click();
  await p.waitForFunction(()=>document.querySelector('[data-vp3-cart-items]').children.length===1);
  assert.equal(cartRequests,before+1);assert.match(await p.locator('[data-vp3-cart-status]').innerText(),/2 items/);
  assert.match(await p.locator('[data-vp3-cart-subtotal]').innerText(),/25\.00/);assert.equal(await p.locator('[data-vp3-cart-items] img,[data-vp3-cart-items] script').count(),0);
  const destination=new URL(await p.locator('[data-vp3-cart-open]').getAttribute('href'),base);assert.equal(destination.searchParams.get('hardware_store_tab'),'cart');
  await p.getByRole('tab',{name:'Account',exact:true}).click();assert.equal(await p.getByLabel('Agent name',{exact:true}).inputValue(),'Unsaved account draft');assert.equal(await p.locator('[data-vp3-cart-items] li').count(),0);
  await p.getByRole('tab',{name:'Shopping cart',exact:true}).click();await p.waitForFunction(()=>document.querySelector('[data-vp3-cart-items]').children.length===1);
  cartStatus=503;await p.locator('[data-vp3-cart-refresh]').click();await p.waitForFunction(()=>document.querySelector('[data-vp3-cart-status]').textContent.includes('could not be loaded'));
  assert.equal(await p.locator('[data-vp3-cart-items] li').count(),0);assert.doesNotMatch(await p.locator('[data-vp3-menu-panel="cart"]').innerText(),/Private SQL/);
  cartStatus=200;const ownCart=structuredClone(cartData);cartData={...cartData,owner_id:2,cart:{items:[{quantity:1,product:{title:'Foreign cart title',price_cents:100,currency:'usd'}}]}};
  await p.locator('[data-vp3-cart-refresh]').click();await p.waitForFunction(()=>document.querySelector('[data-vp3-cart-status]').textContent.includes('could not be loaded'));
  assert.equal(await p.getByText('Foreign cart title',{exact:true}).count(),0);cartData=ownCart;
  let release;cartGate=new Promise(r=>release=r);const pending=p.waitForRequest(r=>r.url().endsWith('/api/hardware-store-v1.php'));await p.locator('[data-vp3-cart-refresh]').click();await pending;
  await p.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:44}})));release();cartGate=null;
  await p.locator('[data-vp3-cart-refresh]').click();assert.match(await p.locator('[data-vp3-cart-status]').innerText(),/own account/);assert.equal(await p.locator('[data-vp3-cart-items] li').count(),0);
  await p.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:0}})));
  cartData={owner_id:1,currency:'usd',cart:{revision:2,items:[]}};await p.locator('[data-vp3-cart-refresh]').click();await p.waitForFunction(()=>document.querySelector('[data-vp3-cart-status]').textContent.includes('is empty'));
  await p.clock.install();cartGate=new Promise(r=>release=r);const timed=p.waitForRequest(r=>r.url().endsWith('/api/hardware-store-v1.php'));await p.locator('[data-vp3-cart-refresh]').click();await timed;await p.clock.runFor(15001);
  await p.waitForFunction(()=>document.querySelector('[data-vp3-cart-status]').textContent.includes('took too long'));assert.equal(await p.locator('[data-vp3-cart-refresh]').isEnabled(),true);release();cartGate=null;
  await p.getByRole('tab',{name:'Shopping cart',exact:true}).focus();await p.keyboard.press('ArrowLeft');assert.equal(await p.getByRole('tab',{name:'Account',exact:true}).getAttribute('aria-selected'),'true');
  await isolated.close();
 });
 await check('phone information stays in menu flow and the active panel scrolls with both real popup stylesheet orders',async()=>{
  await fs.promises.mkdir('tests/artifacts',{recursive:true});
  for(const size of [{width:1280,height:480},{width:320,height:640}])for(const first of [false,true]){
   const isolated=await browser.newContext({viewport:size}),p=await isolated.newPage();p.on('pageerror',e=>errors.push(e.message));
   await p.goto(base+'/chat'+(first?'?popup-first=1':''));await p.locator('#chatProfileButton').click();await p.getByRole('switch',{name:'Browser calling',exact:true}).waitFor();
   const layout=await p.evaluate(()=>{
    const card=document.querySelector('[data-vp3-agent-phone-card]'),menu=document.getElementById('chatProfileDropdown'),panel=document.querySelector('[data-vp3-menu-panel="account"]');
    const c=card.getBoundingClientRect(),before=card.previousElementSibling.getBoundingClientRect(),after=card.nextElementSibling.getBoundingClientRect(),m=menu.getBoundingClientRect();
    const incoming=document.createElement('section');incoming.className='vp3-agent-phone-card';incoming.textContent='Incoming call';document.body.append(incoming);const popupPosition=getComputedStyle(incoming).position;incoming.remove();
    return {position:getComputedStyle(card).position,popupPosition,inFlow:c.top>=before.bottom-1&&after.top>=c.bottom-1,menuBottom:m.bottom,viewport:innerHeight,rootOverflow:getComputedStyle(menu).overflowY,scrollable:panel.scrollHeight>panel.clientHeight,width:menu.clientWidth,scrollWidth:menu.scrollWidth};
   });
   assert.equal(layout.position,'static');assert.equal(layout.popupPosition,'fixed');assert.equal(layout.inFlow,true);assert.ok(layout.menuBottom<=layout.viewport+1);assert.equal(layout.rootOverflow,'hidden');assert.equal(layout.scrollable,true);assert.ok(layout.scrollWidth<=layout.width+1);
   const panel=p.locator('[data-vp3-menu-panel="account"]');await panel.hover();await p.mouse.wheel(0,1200);await p.waitForFunction(()=>document.querySelector('[data-vp3-menu-panel="account"]').scrollTop>0);
   assert.equal(await p.getByRole('tab',{name:'Shopping cart',exact:true}).isVisible(),true);
   await p.getByRole('link',{name:'Agent settings',exact:true}).scrollIntoViewIfNeeded();
   assert.equal(await p.getByRole('link',{name:'Agent settings',exact:true}).evaluate(link=>{const r=link.getBoundingClientRect(),hit=document.elementFromPoint(r.x+r.width/2,r.y+r.height/2);return hit===link||link.contains(hit);}),true);
   if(!first)await p.screenshot({path:'tests/artifacts/user-menu-'+(size.width===320?'mobile':'desktop')+'.png'});
   await isolated.close();
  }
 });
 assert.deepEqual(errors,[]);await context.close();console.log(`AGENT_VOICE_MENU_BROWSER=PASS (${checks} cases)`);
}finally{await browser.close();await new Promise(r=>server.close(r));}
