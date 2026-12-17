// Replay the two recurring browser reads with virtual time and a hung transport.
import assert from 'node:assert/strict';
import {chromium} from 'playwright';
import {readFileSync} from 'node:fs';
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
const page=await browser.newPage();
try{
  await page.clock.install({time:new Date('2026-12-17T20:00:01Z')});
  await page.clock.pauseAt(new Date('2026-12-17T20:00:02Z'));
  await page.route('**/*',route=>route.fulfill({contentType:'text/html',body:'<html><body><div id="chatThread" data-view="chat"></div><form id="chatForm"><textarea id="chatInput"></textarea></form></body></html>'}));
  await page.goto('http://localhost/');
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.evaluate(()=>{
    const scope={agentId:0,userId:1,mainFeedConversationId:41,workingAttentionBinding:'localQA'};
    window.STONEFELLOW_CHAT=scope;
    window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>41,agentId:()=>0,isReady:()=>true,isRestoring:()=>false};
    window.VP3_PROFILE_CALLS_PA3C={role:'owner',endpoint:'/api/profile-calls-pa3c.php'};
    const start=Date.now();let opened=false;window.requests={library:[],owner_state:[]};
    window.fetch=(input,init)=>{
      const action=new URL(input,location.href).searchParams.get('action');
      if(action==='library'&&!opened){opened=true;return Promise.resolve(Response.json({ok:true,recordings:[]}));}
      if(!window.requests[action])return Promise.resolve(Response.json({ok:true}));
      if(window.requests[action].some(r=>r.state==='waiting'))window.overlap=true;
      const entry={at:Math.round((Date.now()-start)/1000),state:'waiting'};window.requests[action].push(entry);
      return new Promise((resolve,reject)=>{
        init?.signal?.addEventListener('abort',()=>{entry.state='abort'; reject(new DOMException('aborted','AbortError'));},{once:true});
      });
    };
  });
  for(const name of ['chat-startup-requests-v1','artist-listening-recordings','profile-calls-pa3c']){
    await page.addScriptTag({content:readFileSync(new URL('../'+name+'.js',import.meta.url),'utf8')});
  }
  for(const ms of [14500,58500,65000,63000]){
   await page.clock.runFor(ms);
   const summary=await page.evaluate(()=>({overlap:!!window.overlap,counts:Object.fromEntries(
     Object.entries(requests).map(([key,rows])=>[key,{
       started:rows.length,open:rows.filter(r=>r.state==='waiting').length,
       cancelled:rows.filter(r=>r.state==='abort').length,
     }]))}));
   assert.ok(!summary.overlap,JSON.stringify(summary));
   for(const count of Object.values(summary.counts)){
     assert.ok(count.open<=1 && count.started>=1);
     assert.equal(count.open+count.cancelled,count.started);
     if(ms>20000)assert.ok(count.cancelled>=3,'Timeout freed the next check');
   }
   console.log('PASS recurring checks with blocked responses',summary.counts);
  }
  assert.deepEqual(errors,[]);
}finally{await browser.close()}
