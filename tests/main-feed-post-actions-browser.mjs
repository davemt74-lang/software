import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {chromium} from 'playwright';

const files=['chat.js','chat-youtube-v1.js','task-workspace-v1.js','task-chat-actions-v1.js','chat-cognitive-presentation-v510.js',
  'chat-youtube-v1.css','task-workspace-v1.css'];
const assets=Object.fromEntries(await Promise.all(files.map(async file=>[file,await readFile(new URL('../'+file,import.meta.url),'utf8')])));
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const origin='https://feed.test';
const offer=id=>({id,role:'assistant',message:'Want to watch something on YouTube?',context_json:JSON.stringify({
  source:'agent_initiative',initiative_output:{type:'initiative_coordination',state:'needs_owner',evidence_revisions:{'casual:youtube':'f'.repeat(64)}},
  initiative_work:{owner_user_id:1,agent_id:0,conversation_id:42,run_id:id,review_actions:[],
    followthrough:{reply_ref:'b'.repeat(64),revision:1,state:'open'}}})});
const video=(id,title,extra={})=>({video_id:id,title,channel_title:'Test channel',message_id:301,expires_at:Math.ceil(Date.now()/1000)+2000,...extra});
const messages=[offer(10),offer(11),{id:12,role:'assistant',message:'Call the supplier',context_json:JSON.stringify({
  tool_receipt:{capability:'tasks.manage',record_id:72}})}];
try{
  for(const width of [1220,390]){
    const page=await browser.newPage({viewport:{width,height:844}});
    page.setDefaultTimeout(5000);
    const errors=[],writes=[],requests=[],sends=[];
    page.on('pageerror',error=>errors.push(error.message));
    const card={owner:1,agent:0,chat:42,message:11,interest:'',recording:false,revision:'e'.repeat(64),resume:[],recent:[],suggestions:[],searches:[]};
    let attention={key:'a'.repeat(64),title:'Payment due',control_kind:'reminder',summary:'This reminder was due Thu, Nov 26 at 12:59 AM CST.'};
    await page.route(origin+'/**',async route=>{
      const req=route.request(),path=new URL(req.url()).pathname.slice(1);
      const ok=data=>route.fulfill({json:{ok:true,...data}});
      if(!path)return route.fulfill({contentType:'text/html',body:`<!doctype html><html><meta charset="utf-8">
        <style>[hidden]{display:none!important}</style><link rel="stylesheet" href="/chat-youtube-v1.css">
        <link rel="stylesheet" href="/task-workspace-v1.css">
        <button id="newChatButton">New Chat</button><div id="chatHistory"></div>
        <button id="chatAgentBriefButton">Agent Brief</button>
        <aside id="chatAgentBriefPopover" hidden><div data-agent-brief-content></div><footer></footer></aside>
        <section id="chatThread" data-view="chat"><div id="chatWelcome" hidden></div><section id="chatLiveContext" hidden></section></section>
        <form id="chatForm"><textarea id="chatInput"></textarea><button id="sendChatButton">Send</button></form>
        <script>
          window.STONEFELLOW_CHAT={userId:1,agentId:0,initialConversationId:42,initialView:'chat',endpoint:'/api/chat',csrf:'fixture',workingAttentionBinding:'private'};
          window.VP3_COGNITIVE_PRESENTATION_V510={agentId:0,workingAttentionBinding:'private',liveContext:true};
          window.VP3_ORB_CONFIG={csrf:'fixture',taskControlsEndpoint:'/api/tasks',taskControlsTimezone:'America/Phoenix'};
          window.VP3_YOUTUBE_PLAYBACK_V1={ownerId:1,endpoint:'/api/youtube',csrf:'fixture',connections:'/connections.php'};
          window.plays=[];window.VP3FooterMediaV1={playYouTube:source=>{plays.push(source);return {};}};
        </script><script src="/chat-youtube-v1.js"></script><script src="/chat.js"></script>
        <script src="/chat-cognitive-presentation-v510.js"></script><script src="/task-workspace-v1.js"></script>
        <script src="/task-chat-actions-v1.js"></script></html>`});
      if(assets[path])return route.fulfill({contentType:path.endsWith('.css')?'text/css':'text/javascript',body:assets[path]});
      if(path==='api/cognitive-presentation-v510.php')return ok({state:{brief:{agent_name:'Stonefellow',active:true,status_label:'Active'},
        live_context:{state:attention?'current':'quiet',attention,opening:false,initiative:{state:'off'}}}});
      if(path==='api/youtube'){
        const args=Object.fromEntries(new URLSearchParams(req.postData()));
        requests.push(args);
        if(args.action==='checkin_interest')card.interest=args.topic;
        return ok({card});
      }
      if(path==='api/tasks'){
        const args=req.postDataJSON();
        if(args.action==='post_read')return ok({mode:'task',record:{title:'Call the supplier',kind:'task',revision:'d'.repeat(64),status:'active'}});
        writes.push(args);
        if(args.action==='attention_execute')attention=null;
        return ok({message:'Saved',feedback:{choice:args.choice}});
      }
      if(path!=='api/chat')return route.fulfill({status:404});
      const args=req.postDataJSON();
      if(['send','new'].includes(args.action))sends.push(args);
      return ok({conversation_id:42,messages:args.action==='load'&&args.conversation_id===42?messages:[],updates:[],conversations:[{id:42,title:'Main Feed'}]});
    });
    try{
      await page.goto(origin);
      const shelf=page.locator('.vp3-youtube-checkin'),input=page.locator('#chatInput');
      await shelf.getByText('What do you like to watch or listen to on YouTube?').waitFor();
      assert.deepEqual(requests.map(x=>x.message_id),['11']);
      assert.equal(await page.locator('[data-chat-message-id="11"] .message-text').isVisible(),false);
      await shelf.getByText('Live music',{exact:true}).click();
      await shelf.getByText('Remember',{exact:true}).click();
      await shelf.getByText('Change',{exact:true}).waitFor();
      assert.equal(card.interest,'Live music');
      await input.fill('Preserve my draft');
      const search=shelf.getByText('Search YouTube for Live music');
      await search.click();assert.equal(await input.inputValue(),'Preserve my draft');
      await input.fill('');await search.click();assert.equal(await input.inputValue(),'Search YouTube for Live music');
      await input.fill('');
      await shelf.getByText('Forget',{exact:true}).click();
      await shelf.getByText('Remember',{exact:true}).waitFor();
      assert.equal(card.interest,'');
      card.recording=true;
      card.resume=[video('abcdefghij1','An unfinished concert',{resume_ms:91000})];
      card.recent=[video('abcdefghij2','A finished concert')];
      card.suggestions=[video('abcdefghij3','Another concert',{reason:'Same channel as “A finished concert”'})];
      await page.reload();
      for(const text of ['Continue watching','Recently watched','Suggested for you'])await shelf.getByText(text,{exact:true}).waitFor();
      assert.equal(await page.evaluate(()=>plays.length),0);
      assert.ok(await shelf.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
      card.resume[0].resume_ms=94000;
      await shelf.getByRole('button',{name:/Resume 1:31/}).click();
      await page.waitForFunction(()=>plays.length===1);
      assert.equal(await page.evaluate(()=>plays[0].position_ms),94000);
      card.suggestions=[];
      await shelf.getByRole('button',{name:/Play · Another/}).click();
      await shelf.getByText(/Your picks changed/).waitFor();
      assert.equal(await page.evaluate(()=>plays.length),1);
      const live=page.locator('[data-live-task-controls]');
      await live.getByRole('button',{name:'Done',exact:true}).waitFor();
      await live.getByRole('button',{name:'Still active'}).waitFor();
      attention.key='c'.repeat(64);
      await page.evaluate(()=>VP3_COGNITIVE_PRESENTATION.refresh());
      await live.getByLabel('Remind me in').selectOption('30');
      await live.getByRole('button',{name:'Set reminder'}).click();
      await live.waitFor({state:'detached'});
      assert.equal(writes[0].choice,'remind_in');assert.equal(writes[0].minutes,30);
      assert.equal(writes[0].source_key,'c'.repeat(64));
      const task=page.locator('[data-chat-message-id="12"]');
      await task.getByRole('button',{name:'Complete task'}).waitFor();
      await task.getByRole('button',{name:'Still active'}).click();
      await task.getByText('Saved',{exact:true}).waitFor();
      assert.equal(writes[1].choice,'still_active');assert.equal(writes[1].message_id,12);
      assert.equal(writes.length,2);assert.deepEqual(sends,[]);assert.deepEqual(errors,[]);
      console.log('PASS Main Feed onboarding, draft safety, guarded resume, live legacy reminder and saved task at '+width);
    }catch(error){
      console.error(errors,requests.map(r=>r.action),writes.map(r=>r.choice),await page.locator('#chatThread').innerText());
      throw error;
    }finally{await page.close();}
  }
}finally{await browser.close();}
