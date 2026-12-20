import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
const script=name=>fileURLToPath(new URL('../'+name,import.meta.url));
const open=async()=>{
  const page=await browser.newPage();
  await page.route('**/*',r=>r.request().isNavigationRequest()?r.fulfill({body:'<!doctype html><body>',contentType:'text/html'}):r.abort());
  await page.goto('https://chat.test/');
  await page.clock.install({time:new Date('2026-01-01T12:00:00Z')});
  await page.clock.pauseAt(new Date('2026-01-01T12:00:01Z'));
  return page;
};
try{
  const page=await open();
  await page.evaluate(()=>{
    document.body.innerHTML='<aside id="sfOnlineRailV109"><div id="sfOnlineUsersV109"></div></aside><div id="sfTeamChatWindowsV109"></div>';
    window.STONEFELLOW_TEAM_CHAT={endpoint:'/api/team-chat-v109.php',csrf:'fixture',userId:4,pollMs:3000};
    window.calls=0;
    window.fetch=async()=>{calls++;return {ok:true,json:async()=>({ok:true,users:[],messages:[]})}};
  });
  await page.addScriptTag({path:script('team-chat-v109.js')});
  for(let i=0;i<8;i++){
    await page.clock.runFor(100);
    await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
  }
  assert.equal(await page.evaluate(()=>calls),9,'foreground refresh stays immediate');
  await page.clock.runFor(9300);
  assert.equal(await page.evaluate(()=>calls),12,'eight foreground events leave one three-second timer');
  console.log('PASS a single recurring Team Chat poll after repeated foreground refreshes');
  await page.close();

  for(const mode of ['transient','denied','switch','persistent']){
    const tab=await open();
    await tab.evaluate(mode=>{
      document.body.innerHTML='<section id="chatThread" data-view="chat"><article data-chat-conversation-id="8" data-chat-message-role="assistant" data-chat-message-id="42" data-gmail-routine-post="true"><div class="message-body"></div></article></section>';
      window.VP3_GMAIL_INBOX_INITIAL_V1={endpoint:'/api/gmail-inbox-initial-v1.php',connectionsUrl:'/connections.php',csrf:'test',ownerKey:'4',agentId:6};
      window.STONEFELLOW_CHAT={userId:4,agentId:6,workingAttentionBinding:'binding'};
      window.actions=[];window.projections=[];window.target=8;
      window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,agentId:()=>6,conversationId:()=>window.target,
        refreshGmailUpdates:async(id,ids)=>{
          projections.push([id,ids]);
          if(mode==='persistent'||projections.length===1)throw Object.assign(Error('test'),{status:mode==='denied'?403:503});
          return true;
        }};
      window.fetch=async(_,init)=>{
        actions.push(JSON.parse(init.body).action);
        return {ok:true,status:200,json:async()=>({ok:true,review:{state:'needs_start',inbox_updates:{scope_ref:'b'.repeat(64),pending:false,latest:null}}})};
      };
    },mode);
    await tab.addScriptTag({path:script('gmail-inbox-initial-v1.js')});
    await tab.clock.runFor(70);
    assert.deepEqual(await tab.evaluate(()=>projections),[[8,[42]]],mode);
    if(mode==='switch')await tab.evaluate(()=>{window.target=12});
    await tab.clock.runFor(7500);
    const expected=mode==='denied'||mode==='switch'?1:2;
    assert.deepEqual(await tab.evaluate(()=>projections),Array.from({length:expected},()=>[8,[42]]),mode);
    assert.ok((await tab.evaluate(()=>actions)).every(a=>a==='status'));
    console.log('PASS saved digest row check',mode);
    await tab.close();
  }
}finally{await browser.close()}
