import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const page=await browser.newPage({viewport:{width:1280,height:900}});page.setDefaultTimeout(8000);
const origin='https://annotation.test',requests=[],errors=[];let checks=0,denyTarget=false,denySource=false,wrongOwner=false,gate=null;
const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
const capture=(n,kind='browser')=>({id:kind+':'+String(n).padStart(32,'0'),kind:'annotation_capture',title:'Saved '+kind+' '+n,detail:'Saved interpretation: prepare a camera workshop. <img src=x onerror=window.injected=true>',actions:[],annotation:{source_kind:kind,state:kind==='note'?'saved':'ready',captured_at:'2026-11-29T12:00:00Z',source_url:kind==='browser'?'https://example.test/article':'',selected_text:'Literal source quote. '+('Evidence_'.repeat(200)),note:kind==='note'?'My private manual note':'',quotes:['Literal source quote.'],received_answer:'',next_step:'Review before saving',historical:true}});
const manualEmail=()=>{const item=capture(5,'email');item.detail='Owner annotation: compare this camera later.';Object.assign(item.annotation,{state:'saved',capture_kind:'annotation',manual:true,note:'Compare this camera later. <img src=x onerror=window.manualNoteInjected=true>'});return item;};
await page.route(origin+'/**',async route=>{
 const url=new URL(route.request().url());if(url.pathname!=='/hub')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;font:16px Arial}#chatInput{width:90%}</style><section id="chatThread"></section><textarea id="chatInput" aria-label="Chat draft"></textarea>'});
 assert.equal(route.request().method(),'GET');assert.equal(route.request().headers()['x-vp3-working-attention'],'annotation-binding');assert.equal(url.searchParams.get('view'),'annotation');requests.push(url.href);
 const old=!!url.searchParams.get('cursor'),cid=Number(url.searchParams.get('conversation_id'));
 const items=denySource?[]:old?[capture(4)]:[capture(1),capture(2,'email'),capture(3,'note'),manualEmail()];
 const state={contract:'vp3.agent.activity.v1',owner_user_id:wrongOwner?2:1,agent_id:7,conversation_id:cid,working_attention_binding:'annotation-binding',observed_at:new Date().toISOString(),sections:[{id:'annotations',label:'Saved annotations',items}],coverage:{annotations:denySource?'limited':'ready'},pages:{annotations:{next_cursor:old?null:'1795953600000000:browser:'+String(3).padStart(32,'0')}},specialists:[{id:'annotation',state:'ready',detail:'Saved readings ready for review.',progress:null}],annotation_targets:{curiosity:!denyTarget,research:true,calendar:true,knowledge:true}};
 if(url.searchParams.get('collection')==='inventory'){
   state.sections=[];
   state.annotation_inventory={sources:{
     browser:{count:null,verified:32,first_at:'2026-11-01T08:00:00Z'},
     email:{count:null,verified:0,first_at:null},
     note:{count:0,verified:0,first_at:null}},
     browser_companion:{active:3,stable:'22.26.0',current:1,ahead:1,update_available:1,unknown:0}};
 }
 if(gate){const g=gate;gate=null;g.started();await g.release;}
 try{await route.fulfill({json:{ok:true,state}});}catch{}
});
page.on('pageerror',e=>errors.push(e.message));
try{
 await page.goto(origin);await page.evaluate(()=>{window.STONEFELLOW_CHAT={userId:1,agentId:7,workingAttentionBinding:'annotation-binding'};window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,workingAttentionBinding:'annotation-binding',activityEndpoint:'/hub'};window.currentChat=11;window.stages=[];window.STONEFELLOW_CHAT_CONTINUITY={conversationId:()=>currentChat,agentId:()=>7,isReady:()=>true,isRestoring:()=>false,stageSpecialistPrompt:(text,cid)=>{const el=document.getElementById('chatInput');if(cid!==currentChat||el.value.trim())return false;el.value=text;stages.push([text,cid]);return true;}};});
 await page.addStyleTag({content:fs.readFileSync('agent-activity-hub-v1.css','utf8')});await page.addScriptTag({content:fs.readFileSync('agent-activity-hub-v1.js','utf8')});
 await check('Closed Annotation does not request private activity',async()=>assert.equal(requests.length,0));
 const open=async()=>{await page.evaluate(()=>VP3AgentActivityHub.openSpecialist('annotation',null,{label:'Page Scout',fullReport:true}));await page.getByText('Saved browser 1',{exact:true}).waitFor();};
 const panel=page.locator('#vp3ChatSpecialistActivity');
 await check('One workspace presents browser readings, email selections and manual notes without touching the Chat draft',async()=>{await page.getByLabel('Chat draft').fill('Unsent draft kept.');await open();assert.equal(await panel.getByText('Captured source and evidence',{exact:true}).count(),4);assert.equal(await page.getByLabel('Chat draft').inputValue(),'Unsent draft kept.');assert.match(await panel.textContent(),/Historical capture/);});
 const privacy=panel.getByText('Saved sources and privacy',{exact:true});
 const report=privacy.locator('..');
 await check('Private counts load on demand, separate unavailable sources from zero, and distinguish newer clients',async()=>{
   assert.equal(requests.some(s=>new URL(s).searchParams.has('collection')),false);
   await privacy.click();
   await report.getByText(/Page readings · at least 32 · first verified/).waitFor();
   assert.match(await report.innerText(),/Gmail captures · unavailable/);
   assert.match(await report.innerText(),/Delivered notes · 0/);
   assert.match(await report.innerText(),/1 current · 1 newer · 1 with an update/);
   assert.equal(requests.filter(s=>new URL(s).searchParams.get('collection')==='inventory').length,1);
   await privacy.click();
 });
 await check('An inventory for a mismatched account is discarded',async()=>{
   wrongOwner=true;
   await privacy.click();
   await report.getByText(/could not be verified/).waitFor();
   assert.doesNotMatch(await report.innerText(),/32|newer/);
   await privacy.click();
   wrongOwner=false;
 });
 await check('A manually saved Gmail annotation retains its note and reviewed actions in specialist history',async()=>{const item=panel.locator('.vp3-agent-activity-copy').filter({hasText:'Saved email 5'});await item.getByText('Captured source and evidence',{exact:true}).click();assert.match(await item.innerText(),/Your note: Compare this camera later/);assert.match(await item.innerText(),/email · saved/);assert.equal(await item.locator('img').count(),0);assert.equal(await page.evaluate(()=>window.manualNoteInjected),undefined);assert.equal(await item.getByRole('button',{name:'Prepare Knowledge note'}).isEnabled(),true);assert.equal(await page.getByLabel('Chat draft').inputValue(),'Unsent draft kept.');});
 await check('Captured evidence and model text never execute markup',async()=>{await panel.getByText('Captured source and evidence',{exact:true}).first().click();assert.equal(await panel.locator('img').count(),0);assert.equal(await page.evaluate(()=>window.injected),undefined);assert.equal(await panel.locator('blockquote').first().textContent(),'Literal source quote.');const link=panel.getByRole('link',{name:'Open captured page'}).first();assert.equal(await link.getAttribute('href'),'https://example.test/article');assert.match(await link.getAttribute('rel'),/noopener/);});
 await check('Preparing an action preserves an existing typed Chat draft',async()=>{await panel.getByRole('button',{name:'Prepare Curiosity question'}).first().click();await panel.getByRole('status').filter({hasText:/existing Chat draft is kept/}).waitFor();assert.equal(await page.getByLabel('Chat draft').inputValue(),'Unsent draft kept.');assert.equal(await page.evaluate(()=>stages.length),0);});
 await check('A reviewed Curiosity request reuses saved interpretation and evidence and waits for Send',async()=>{await page.getByLabel('Chat draft').fill('');await panel.getByRole('button',{name:'Prepare Curiosity question'}).first().click();await panel.getByRole('status').filter({hasText:/Request prepared in Chat/}).waitFor();const text=await page.getByLabel('Chat draft').inputValue();assert.match(text,/Curiosity/);assert.match(text,/Saved interpretation/);assert.match(text,/untrusted evidence/);assert.match(text,/browser:0+1/);assert.equal(await page.evaluate(()=>stages.length),1);});
 await check('The action rechecks specialist access before staging a request',async()=>{await page.getByLabel('Chat draft').fill('');denyTarget=true;await panel.getByRole('button',{name:'Prepare Curiosity question'}).first().click();await panel.getByRole('status').filter({hasText:/source or specialist access changed/}).waitFor();assert.equal(await page.getByLabel('Chat draft').inputValue(),'');denyTarget=false;});
 await check('Older and newest history use native cursors without paying for another analysis',async()=>{await panel.getByRole('button',{name:'Older annotations'}).click();await panel.getByText('Saved browser 4',{exact:true}).waitFor();assert.ok(requests.some(s=>new URL(s).searchParams.has('cursor')));await panel.getByRole('button',{name:'Newest annotations'}).click();await panel.getByText('Saved browser 1',{exact:true}).waitFor();assert.equal(await panel.getByRole('button',{name:'Newest annotations'}).count(),0);});
 await check('A source revoked after display cannot be handed to another specialist',async()=>{denySource=true;await panel.getByRole('button',{name:'Prepare Research request'}).first().click();await panel.getByRole('status').filter({hasText:/source or specialist access changed/}).waitFor();assert.equal(await page.getByLabel('Chat draft').inputValue(),'');denySource=false;});
 const shots=process.env.VP3_ANNOTATION_SCREENSHOT_DIR||'/tmp/vp3-annotation-browser';fs.mkdirSync(shots,{recursive:true});
 await check('The full history works at desktop and phone widths without horizontal overflow',async()=>{await page.screenshot({path:path.join(shots,'annotation-desktop.png'),fullPage:true});await page.setViewportSize({width:375,height:812});await page.waitForTimeout(60);assert.ok(await panel.evaluate(e=>e.getBoundingClientRect().left>=0&&e.getBoundingClientRect().right<=innerWidth+1&&e.scrollWidth<=e.clientWidth+1));await page.screenshot({path:path.join(shots,'annotation-phone.png'),fullPage:true});});
 await check('A delayed action cannot stage evidence into a different Chat',async()=>{let started;const pending=new Promise(r=>started=r);let release;gate={started,release:new Promise(r=>release=r)};await panel.getByRole('button',{name:'Prepare Knowledge note'}).first().click();await pending;await page.evaluate(()=>{dispatchEvent(new Event('stonefellow:chat-context-changing'));currentChat=12;dispatchEvent(new Event('vp3:chat-context-ready'));});release();await page.waitForTimeout(100);assert.equal(await page.getByLabel('Chat draft').inputValue(),'');assert.equal(await page.evaluate(()=>stages.length),1);});
 await check('A mismatched account response does not expose saved material',async()=>{wrongOwner=true;await page.evaluate(()=>VP3AgentActivityHub.openSpecialist('annotation',null,{label:'Annotation',fullReport:true}));await panel.getByRole('status').filter({hasText:/could not be refreshed/}).waitFor();assert.equal(await panel.getByText('Saved browser 1',{exact:true}).count(),0);});
 assert.deepEqual(errors,[]);console.log('ANNOTATION_WORKSPACE_BROWSER=PASS ('+checks+' checks)');
}finally{await browser.close();}
