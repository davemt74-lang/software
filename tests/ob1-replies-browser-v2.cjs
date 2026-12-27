const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {chromium}=require(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const chat=readFileSync(require.resolve('../chat.js'),'utf8');
const origin='https://vp3-fixture.test';
const pageHtml=`<!doctype html><meta charset="utf-8"><button id="newChatButton">New Chat</button><div id="chatHistory"></div>
<section id="chatThread" data-view="chat"><div id="chatWelcome"></div></section>
<form id="chatForm"><textarea id="chatInput"></textarea><button id="sendChatButton">Send</button></form>
<script>window.STONEFELLOW_CHAT={userId:1,agentId:0,initialConversationId:42,initialView:'chat',endpoint:'/api/chat.php',csrf:'fixture',workingAttentionBinding:'owner-session'};</script><script src="/chat.js"></script>`;
(async()=>{
  const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  try{
    for(const width of [390,1280]){
      const page=await browser.newPage({viewport:{width,height:820}});
      page.setDefaultTimeout(4500);
      const errors=[],sends=[];
      page.on('pageerror',e=>errors.push(e.message));
      await page.route(origin+'/**',route=>{
        const path=new URL(route.request().url()).pathname;
        if(path==='/')return route.fulfill({contentType:'text/html',body:pageHtml});
        if(path==='/chat.js')return route.fulfill({contentType:'text/javascript',body:chat});
        const req=route.request().postDataJSON()||{};
        if(req.action==='load')return route.fulfill({json:{ok:true,messages:[41,42,43,44].map(id=>({
          id,role:'assistant',message:'Private question '+id+'?',context_json:JSON.stringify({
            source:'specialist_event_v1',finding_question_v2:id!==44,specialist_history_v1:id===43
          })
        }))}});
        if(req.action==='send')sends.push(req);
        return route.fulfill({json:{ok:true,answer:'Saved',conversation_id:42,updates:[],conversations:[]}});
      });
      await page.goto(origin);
      const text=page.locator('#chatInput'),reply=id=>page.locator('[data-finding-reply="'+id+'"] button');
      await reply(41).waitFor();
      assert.equal(await page.locator('[data-finding-reply]').count(),2);
      await reply(41).click();
      await page.locator('#sendChatButton').click();
      assert.equal(sends.length,0);
      await text.fill('Keep my original draft');
      await reply(41).click();
      assert.equal(await text.inputValue(),'Regarding question #41 — Keep my original draft');
      await reply(42).click();
      await reply(42).click();
      const expected='Regarding question #42 — Keep my original draft';
      assert.equal(await text.inputValue(),expected);
      await page.evaluate(()=>window.STONEFELLOW_CHAT.userId=2);
      await reply(41).click();
      assert.equal(await text.inputValue(),expected);
      await page.evaluate(()=>window.STONEFELLOW_CHAT.userId=1);
      await page.locator('#sendChatButton').click();
      await page.waitForFunction(()=>document.querySelector('#chatThread').innerText.includes('Saved'));
      assert.equal(sends.length,1);
      assert.equal(sends[0].message,expected);
      assert.equal(sends[0].initiative_reply,undefined);
      assert.deepEqual(errors,[]);
      await page.close();
      console.log('Verified finding reply selection and send at '+width+'px.');
    }
  }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
