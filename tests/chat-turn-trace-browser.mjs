import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {chromium} from 'playwright';

// Actual Chat, mission routing and image cards with a controlled transport and diagnostic sink.
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],
  ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
const page=await browser.newPage();
const errors=[];
page.on('pageerror',e=>errors.push(e.message));
page.setDefaultTimeout(5000);
await page.route('**/*',route=>route.request().isNavigationRequest()
  ?route.fulfill({contentType:'text/html',body:'<!doctype html><html lang="en-US"><body><div class="chat-app">'+
    '<aside class="chat-sidebar"><button id="newChatButton">New</button><div id="chatHistory"></div></aside>'+
    '<main class="chat-main"><header class="chat-topbar">Chat</header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div></section>'+
    '<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm">'+
    '<textarea id="chatInput"></textarea><button type="button" id="chatVoiceButton">Voice</button><button type="submit" id="sendChatButton">Send</button>'+
    '</form><div id="chatVoiceStatus"></div></div></main></div></body></html>'})
  :route.abort());
try {
  await page.goto('https://chat.test/');
  await page.evaluate(()=>{
    window.STONEFELLOW_CHAT={userId:1,agentId:7,endpoint:'/api/chat.php',initialConversationId:41,initialView:'chat',csrf:'private-token'};
    window.VP3_AGENT_TEAMS_A3={endpoint:'/api/teams.php',csrf:'private-token'};
    window.VP3_CANVAS_MEDIA_V1={endpoint:'/api/media.php',csrf:'private-token',agentId:7};
    window.timeline=[];window.headersSeen=[];window.enabled=true;
    let turns=0;
    window.VP3ConversationTrace={
      enabled:()=>enabled,begin:()=>++turns,
      emit(code,fields,id){timeline.push({code,fields,id});},
      headers(response,id){this.emit('response.headers',{status:response.status},id);},
      server(metrics,id){this.emit('metric',metrics,id);}
    };
    const job='f0421b5c-38f7-45d5-b538-2215b9c4f446';
    let completed=false;
    window.fetch=async(url,init={})=>{
      const p=JSON.parse(init.body||'{}');
      if(p.action==='task.route')return Response.json({ok:true,route:'chat'});
      if(url==='/api/media.php'){
        const generation={id:p.generation_id,title:'private-title',status:'queued',count:1};
        if(p.action==='cancel')generation.status='cancelled';
        if(p.action==='tick'){
          await new Promise(resolve=>{window.finish=resolve;});
          if(p.generation_id===job)completed=true;
        }
        if(completed&&p.generation_id===job){
          Object.assign(generation,{status:'completed',provider_started:true,created_at:'2024-04-01 10:00:00',provider_started_at:'2024-04-01 10:00:03',
            assets:[{id:9,media_type:'photo',available:true,url:'/media-library-file-v86.php?id=9'}]});
        }
        return Response.json({ok:true,generation});
      }
      if(p.action!=='send')return Response.json({ok:true,messages:[],items:[],conversations:[],schedules:[],updates:[],folders:[]});
      const i=headersSeen.push(init.headers['X-VP3-Conversation-Trace']||'off');
      if(i===3)return Response.json({ok:false,error:'private-failure'},{status:429});
      const data={ok:true,conversation_id:41,answer:'private-reply '+i,user_message_id:810+i*2,assistant_message_id:811+i*2,conversation_trace_v1:{totalMs:10}};
      if(i===2)Object.assign(data,{tool_receipt:{contract:'vp3.tool-receipt.v1',operation:'queue',capability:'images.generate',status:'completed',record_id:42},
        canvas_media:{generation_ids:[job]}});
      return Response.json(data);
    };
  });
  for(const file of ['chat-canvas-media-v1.js','chat.js','chat-tools.js','chat-agent-teams-a3.js']){
    await page.addScriptTag({content:await fs.readFile(new URL('../'+file,import.meta.url),'utf8')});
  }
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady()&&document.querySelector('#vp3ChatTaskMode'));
  const send=async(text,mode='chat')=>{
    await page.evaluate(({text,mode})=>{
      document.querySelector('#vp3ChatTaskMode').value=mode;
      chatInput.value=text;
      chatForm.requestSubmit();
    },{text,mode});
  };
  const wait=code=>page.waitForFunction(code=>timeline.some(e=>e.code===code),code);
  const events=()=>page.evaluate(()=>timeline);
  await send('Tell me about private-prompt','automatic');
  await wait('reply.frame');
  const first=await events();
  assert.deepEqual(first.map(x=>x.code),['route.start','route.done','chat.submit','chat.pending','request.start','response.headers','metric','request.done','reply.visible','reply.done','input.ready','reply.frame']);
  assert(first.every(x=>x.id===1));assert.equal(first.find(e=>e.code==='reply.done').fields.saved,true);
  assert.equal(await page.evaluate(()=>chatForm._vp3RouteTrace),undefined);
  console.log('PASS one routed turn through the rendered saved reply');
  await page.evaluate(()=>{window.VP3ImageComposer={requestContext:()=>({assetIds:[865499,865500],referenceRevisions:['private-rev','private-rev']})};});
  await send('Generate an image of a private-prompt');
  await wait('image.progress');
  await page.evaluate(()=>finish());
  await wait('image.done');
  await page.waitForFunction(()=>timeline.some(e=>e.id===2&&e.code==='reply.frame'));
  const second=(await events()).slice(first.length);
  for(const code of ['image.submit','image.queued','image.worker','image.progress','image.done'])assert(second.some(x=>x.code===code),code);
  assert(second.every(x=>x.id===2));assert.equal(second.find(e=>e.code==='image.done').fields.queueMs,3000);
  assert.equal(second.find(x=>x.code==='image.submit').fields.references,2);
  assert.equal(second.find(x=>x.code==='image.queued').fields.references,2);
  await page.evaluate(()=>{delete window.VP3ImageComposer;});
  console.log('PASS image queue, async worker, provider timing and completed card stay associated');
  await send('private-failed-send');
  await wait('request.failed');
  const before=await events();
  assert.equal(before.find(e=>e.code==='request.failed').fields.reason,'rate_limit');
  assert.doesNotMatch(JSON.stringify(before),/private-|f0421b5c|media-library|865499|865500/);
  await page.evaluate(()=>{window.enabled=false;});
  await send('private-disabled-send');
  await page.waitForFunction(()=>chatThread.textContent.includes('private-reply 4'));
  assert.deepEqual(await page.evaluate(()=>headersSeen),['1','1','1','off']);
  assert.deepEqual(await events(),before);
  assert.deepEqual(errors,[]);
  console.log('PASS redacted failure, no private data, diagnostics off bypasses trace header and events');
  await page.evaluate(()=>{delete window.VP3ConversationTrace;});
  await page.addScriptTag({content:await fs.readFile(new URL('../chat-conversation-trace-v1.js',import.meta.url),'utf8')});
  await send('private-collector-prompt','automatic');
  await page.waitForFunction(()=>VP3ConversationTrace.snapshot().rows.some(row=>row.events.some(e=>e.code==='reply.done')));
  const [rows,report]=await page.evaluate(()=>[VP3ConversationTrace.snapshot().rows,VP3ConversationTrace.report()]);
  assert.equal(rows.length,1);assert.equal(rows[0].status,'Complete');assert(rows[0].metrics.some(m=>m.key==='input.ready'));
  assert.equal(rows[0].events.filter(e=>e.code==='response.headers').length,1);
  assert.match(report,/route.start/);assert.match(report,/reply.visible/);assert.doesNotMatch(report,/private-/);
  assert.deepEqual(errors,[]);
  console.log('PASS real DDD collector retains a single redacted routed request through the rendered reply');
  await page.evaluate(()=>{
    const host=document.createElement('section');host.className='vp3-canvas-media';host.id='resumed';
    host._vp3CanvasMediaRef={generation_ids:['1e421b5c-38f7-45d5-b538-2215b9c4f446']};
    chatThread.append(host);
  });
  await page.locator('#resumed button.vp3-image-cancel').click();
  await page.waitForFunction(()=>VP3ConversationTrace.snapshot().rows[0].events.some(e=>e.code==='image.cancelled'));
  const resumed=await page.evaluate(()=>VP3ConversationTrace.snapshot().rows[0]);
  assert.deepEqual(resumed.events.map(x=>x.code),['turn.start','image.recover','image.progress','image.worker','image.cancel','image.cancelled']);
  await page.evaluate(()=>{window.VP3ImageComposer={requestContext:()=>{throw new Error('private-reference-error');}};});
  await send('Generate an image of a private-prompt');
  const blocked=await page.evaluate(()=>VP3ConversationTrace.snapshot().rows[0]);
  assert.equal(blocked.events.at(-1).code,'image.failed');
  assert.equal(blocked.events.at(-1).fields.stage,'reference');
  assert.doesNotMatch(JSON.stringify(blocked),/private-/);
  assert.deepEqual(errors,[]);
  console.log('PASS resumed image tracking, confirmed cancellation and reference validation failure');
  const bounds=await page.evaluate(()=>{
    const c=VP3ConversationTrace;
    c.clear();
    for(let n=0;n<54;n++)c.begin('text');
    const id=c.begin('voice');
    for(let n=0;n<100;n++)c.emit('speech.interim',{count:n},id);
    c.emit('speaker.match',{speaker:'private-name',confidence:.8},id);
    const me=c.snapshot(),dump=c.report();
    const other=c.snapshot(987654);
    c.pause(true);c.pause(false);c.emit('audio.first',{},id);
    const abandoned=c.snapshot().rows[0].status;
    window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:3}}));
    return [me.rows.length,me.rows[0].events.length,me.rows[0].trimmed,(dump.match(/^Turn /gm)||[]).length,
      dump.includes('private-name'),other.rows.length,abandoned,c.begin('text'),c.report()];
  });
  assert.deepEqual(bounds,[50,96,6,16,false,0,'Capture paused',null,'']);
  console.log('PASS bounded history, export, interrupted capture and Chat/participant isolation');
} catch(error){
  console.error(await page.evaluate(()=>timeline),errors);
  throw error;
} finally {await browser.close();}
