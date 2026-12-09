import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {chromium} from 'playwright';
const script=await fs.readFile(new URL('../agent-page-engagement-v1.js',import.meta.url),'utf8');
const css=await fs.readFile(new URL('../agent-page-engagement-v1.css',import.meta.url),'utf8');
await fs.mkdir(new URL('./artifacts/',import.meta.url),{recursive:true});
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
let journeys=0;
try{
 for(const width of [1280,390]){
  const page=await browser.newPage({viewport:{width,height:844}}),requests=[],errors=[];
  let latest=20,update=null,deny=false;
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://member.test/**',async route=>{
   const request=route.request();if(!request.url().includes('/api/'))return route.fulfill({contentType:'text/html',body:'<meta name="viewport" content="width=device-width,initial-scale=1"><h1>My workspace</h1><textarea aria-label="Notes"></textarea><button id="outside">Done</button><button class="vp3-orb-ball" style="position:fixed;bottom:20px;right:20px">Agent</button>'});
   const body=request.method()==='POST'?request.postDataJSON():null;requests.push({url:request.url(),body});
   assert.equal(request.headers()['x-vp3-working-attention'],'session-binding');
   if(deny)return route.fulfill({status:403,json:{ok:false}});
   if(body)assert.equal(body.csrf_token,'fixture');
   if(request.url().includes('/presentation')){
    if(body.action==='voice_claim')return route.fulfill({json:{ok:true,owner_user_id:1,agent_id:7,conversation_id:35,
     working_attention_binding:'session-binding',activity_tab:body.activity_tab,claim:{message_id:body.message_id,run_id:body.run_id,
      request_id:body.request_id,token:'a'.repeat(64),text:update.text}}});
    return route.fulfill({json:{ok:true}});
   }
   return route.fulfill({json:{ok:true,state:{contract:'vp3.agent.page-engagement.v1',owner_user_id:1,agent_id:7,conversation_id:35,
    working_attention_binding:'session-binding',enabled:true,policy_revision:'a'.repeat(32),latest_id:latest,
    updates:body?.action==='pulse'&&body.after_id<latest&&update?[update]:[]}}});
  });
  await page.goto('https://member.test/workspace');await page.clock.install();
  await page.evaluate(()=>{
   window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,csrf:'fixture',workingAttentionBinding:'session-binding',agentVoiceEnabled:false,
    pageEngagementEndpoint:'/api/page',presentationEndpoint:'/api/presentation',chatUrl:'/chat.php'};
   window.phoneActive=false;window.VP3PhoneWorkspaceV1={attention:()=>window.phoneActive?{call_id:'active'}:null};
   window.speech=[];window.STONEFELLOW_NOTIFICATION_CENTER={announceWhen:async(text,allowed,options)=>{
    document.body.dataset.stonefellowAgentState='speaking';const result=allowed();window.speech.push({text,result,autoReply:options.autoReply});
    delete document.body.dataset.stonefellowAgentState;return result;
   }};
   window.mediaCalls=0;Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:()=>{window.mediaCalls++;throw Error('No capture should start');}},configurable:true});
  });
  await page.addStyleTag({content:css});await page.addScriptTag({content:script});
  const step=async ms=>{for(let left=ms;left>0;left-=2000){await page.clock.runFor(Math.min(left,2000));await page.waitForTimeout(30);}await page.waitForTimeout(80);};
  await step(100);assert.equal(requests.length,1);assert.equal(await page.locator('.vp3-agent-page-engagement').isVisible(),false);
  const post=id=>({message_id:id,run_id:100+id,live_notice:false,text:'A verified useful update <img src=x onerror=alert(1)>',voice_allowed:true,url:`/chat.php?agent=7&conversation_id=35&message_id=${id}`});
  latest=21;update=post(21);await step(11000);
  assert.equal(await page.getByRole('region',{name:'Agent update'}).isVisible(),true);
  assert.equal(await page.locator('.vp3-agent-page-engagement img').count(),0);
  assert.equal(await page.getByRole('link',{name:'Open in Chat'}).getAttribute('href'),'https://member.test/chat.php?agent=7&conversation_id=35&message_id=21');
  await page.screenshot({path:new URL(`./artifacts/member-page-${width}.png`,import.meta.url).pathname});
  assert.equal(requests.filter(row=>row.body?.action==='voice_claim').length,0,'voice-off still permits the visible verified card');
  assert.equal(requests.filter(row=>row.body?.action==='initiative_tick').length,1,'a member page uses the canonical worker');
  assert.equal(await page.locator('iframe').count(),0,'background engagement never loads a hidden Chat');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  await page.getByRole('button',{name:'Dismiss',exact:true}).click();
  await page.getByRole('textbox',{name:'Notes'}).fill('My saved work');latest=22;update=post(22);await step(70000);
  assert.equal(await page.locator('.vp3-agent-page-engagement').isVisible(),false,'typing holds both the card and cursor');
  assert.equal(requests.filter(row=>row.body?.action==='pulse').at(-1).body.page_busy,true);
  await page.getByRole('button',{name:'Done'}).click();await page.evaluate(()=>window.phoneActive=true);await step(11000);
  assert.equal(await page.locator('.vp3-agent-page-engagement').isVisible(),false,'an active call holds proactive engagement');
  await page.evaluate(()=>{window.phoneActive=false;window.dispatchEvent(new CustomEvent('stonefellow:agent-voice',{detail:{enabled:true}}));window.VP3AgentPageEngagement.refresh();});
  await step(11000);await step(11000);
  assert.equal(await page.locator('.vp3-agent-page-engagement').isVisible(),true);
  await page.waitForTimeout(100);
  assert.deepEqual(await page.evaluate(()=>window.speech.map(x=>[x.result,x.autoReply])),[[true,false]],'the existing queue speaks without opening a microphone reply window');
  assert.equal(requests.filter(row=>row.body?.action==='voice_finish').at(-1)?.body.outcome,'spoken');
  await page.getByRole('button',{name:'Dismiss',exact:true}).click();await step(11000);
  assert.equal(await page.locator('.vp3-agent-page-engagement').isVisible(),false,'repeat polls do not replay the card');
  assert.equal(await page.getByRole('textbox',{name:'Notes'}).inputValue(),'My saved work');
  assert.equal(await page.evaluate(()=>window.mediaCalls),0);
  deny=true;await step(11000);const stopped=requests.length;await step(60000);
  assert.equal(requests.length,stopped,'authorization loss stops the page loop');assert.equal(await page.locator('.vp3-agent-page-engagement').isVisible(),false);
  assert.deepEqual(errors,[]);await page.close();journeys++;
 }
 for(const width of [1280,390]){
  const context=await browser.newContext({viewport:{width,height:850}});
  const page=await context.newPage();
  let version=1;
  const calls=[];
  await page.addInitScript(()=>{
    window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,workingAttentionBinding:'session',csrf:'token',agentVoiceEnabled:false,
      specialistPage:location.pathname.slice(1),pageEngagementEndpoint:'/api/page',presentationEndpoint:'/api/voice',chatUrl:'/chat.php'};
    window.VP3AgentOrb={activityAction:async action=>{window.lastDiscussion=action;return true;}};
    window.VP3_ORB_ADAPTER={ownerKey:'1',isMainChat:()=>false,busy:()=>false,greet:()=>{throw Error('Generic greeting on specialist page');}};
    window.VP3_AGENT_PREFERENCE_STATE={agent:{name:'Lead'},enabled:true,allowed:true};
  });
  await page.route('https://opener.test/**',route=>{
    const url=new URL(route.request().url());
    if(url.pathname!=='/api/page')return route.fulfill({contentType:'text/html',body:'<main>Workspace</main>'});
    const key=url.searchParams.get('page');calls.push(key);
    const family=key==='media-library.php'?'media':'planning';
    const token=(family==='media'?'e':String(version)).repeat(64);
    return route.fulfill({json:{ok:true,state:{contract:'vp3.agent.page-engagement.v1',owner_user_id:1,agent_id:7,conversation_id:35,
      working_attention_binding:'session',enabled:true,policy_revision:'a'.repeat(32),latest_id:20,
      opener:{page:key,name:family==='media'?'Media & Entertainment':'Planning & Scheduling',token,
        text:family==='media'?'You paused Summer Rain. Resume listening?':'Rehearsal moved to '+version+' PM. Review the plan?',
        report_url:'/agent-finding-report.php?agent_id=7&conversation_id=35&specialist='+family+'#finding-'+token,
        chat_url:family==='media'?'/chat.php?agent=7&conversation_id=35&message_id=19':null,speech_enabled:false}}}});
  });
  const welcome=await fs.readFile(new URL('../agent-welcome.js',import.meta.url),'utf8');
  async function visit(name){
    await page.goto('https://opener.test/'+name);await page.addScriptTag({content:script});await page.addScriptTag({content:welcome});
  }
  await visit('calendar.php');await page.getByText('Rehearsal moved to 1 PM. Review the plan?').waitFor();
  await page.getByRole('button',{name:'Discuss in Chat'}).click();
  assert.match(await page.evaluate(()=>window.lastDiscussion.discussion),/Rehearsal moved to 1 PM/);
  await visit('media-library.php');await page.getByText('You paused Summer Rain. Resume listening?').waitFor();
  assert.match(await page.getByRole('link',{name:'Open Chat post'}).getAttribute('href'),/message_id=19$/);
  await visit('calendar.php');await page.waitForFunction(()=>!window.VP3AgentPageEngagement.status().checking);await page.waitForTimeout(100);
  assert.equal(await page.locator('.vp3-agent-page-engagement').isVisible(),false,'returning to an unchanged specialist is quiet');
  version=2;await visit('calendar.php');await page.getByText('Rehearsal moved to 2 PM. Review the plan?').waitFor();
  assert.ok(calls.includes('calendar.php')&&calls.includes('media-library.php'));
  await context.close();journeys++;
 }
 for(const route of ['chat','admin/settings']){
  const page=await browser.newPage();let calls=0;
  await page.route('https://guard.test/**',r=>r.fulfill({contentType:'text/html',body:'<h1>Existing surface</h1>'}));
  await page.goto('https://guard.test/'+route);
  await page.evaluate(isChat=>{window.VP3_ORB_CONFIG={pageEngagementEndpoint:'/api/page'};if(isChat)window.STONEFELLOW_CHAT={userId:1};window.fetch=()=>{window.accidentalFetch=true;throw Error('Guard');};},route==='chat');
  await page.addScriptTag({content:script});assert.equal(await page.evaluate(()=>Boolean(window.accidentalFetch)),false);await page.close();journeys++;
 }
 console.log(`Member-page browser: ${journeys} journeys passed (desktop, mobile, quiet/typing/call/voice, canonical tick, no replay or capture, revocation, Chat/Admin guards).`);
}finally{await browser.close();}
