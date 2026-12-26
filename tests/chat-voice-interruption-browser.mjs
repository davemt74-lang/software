import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {chromium} from 'playwright';

// Real Chat, mission routing, voice ownership and streaming. Only browser
// microphone/recognition, premium audio and the network are controlled here.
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
const ask='How is the weather today?';
const spoken='The weather today is cold and windy.';
const next='Actually tell me a joke';
const tick=ms=>page.clock.runFor(ms);
const say=(text,final=true)=>page.evaluate(([text,final])=>{
  const item=[{transcript:text,confidence:.99}];item.isFinal=final;
  active().onresult({resultIndex:0,results:[item]});
},[text,final]);
const state=()=>page.evaluate(()=>({
  requests:requests.map(p=>p.message),modes:requests.map(p=>p.input_mode),
  tracks:tracks.filter(t=>t.readyState==='live').length,
  active:listeners.filter(r=>r.active).length,peak,spoken:played,playing,
  input:document.querySelector('#chatInput').value,
  busy:STONEFELLOW_CHAT_CONTINUITY_V87.isBusy(),status:VP3ConversationControls.state().state,
  interruptions:STONEFELLOW_CHAT_VOICE.interruptions,
  rejects:STONEFELLOW_CHAT_VOICE.bargeEchoRejects,
  noise:STONEFELLOW_CHAT_VOICE.noiseRejects
}));
async function boot(stage,mode='chat'){
  await page.goto('https://chat.test/');
  await page.evaluate(({stage,spoken})=>{
    window.STONEFELLOW_CHAT={userId:1,agentId:7,endpoint:'/api/chat.php',initialConversationId:41,initialView:'chat',csrf:'test'};
    window.STONEFELLOW_CHAT_VOICE_BOOT={button:document.querySelector('#chatVoiceButton')};
    window.VP3_AGENT_TEAMS_A3={endpoint:'/api/agent-missions-cloud-v1.php',csrf:'test'};
    window.listeners=[];window.tracks=[];window.requests=[];window.played=[];
    window.active=()=>listeners.findLast(r=>r.active);
    window.volume=.1;window.playing=false;window.peak=0;
    window.SpeechRecognition=class{
      constructor(){listeners.push(this);}
      start(){this.active=true;peak=Math.max(peak,listeners.filter(r=>r.active).length);queueMicrotask(()=>this.onstart?.());}
      stop(){this.active=false;queueMicrotask(()=>this.onend?.());}
      abort(){this.stop();}
    };
    Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{
      getUserMedia:async()=>{
        const track={kind:'audio',readyState:'live',stop(){this.readyState='ended';},addEventListener(){}};
        tracks.push(track);return {getTracks:()=>[track],getAudioTracks:()=>[track]};
      }
    }});
    window.AudioContext=class{
      constructor(){this.state='running';this.sampleRate=16000;}
      createMediaStreamSource(){return {connect(){}};}
      createAnalyser(){return {getFloatTimeDomainData(a){a.fill(volume);}};}
      async resume(){} async close(){}
    };
    window.StonefellowPremiumVoiceV122=()=>({
      warm:async()=>true,stop(){playing=false;},
      createStream(h){
        return {started:Promise.resolve(),push(text){played.push(text);playing=true;h.onStart();},end(){},stop(){playing=false;}};
      }
    });
    // A cancelled route/stream may still complete. Its late result must not
    // speak, overwrite the new turn, or become the next draft.
    window.fetch=async(url,init={})=>{
      const p=JSON.parse(init.body||'{}');
      if(p.action==='task.route'){
        if(stage==='route')await new Promise(resolve=>{window.release=resolve;});
        return Response.json({ok:true,route:'chat'});
      }
      if(!String(url).includes('chat-stream-v121.php'))return Response.json({ok:true,messages:[],items:[],conversations:[],schedules:[],updates:[],folders:[]});
      requests.push(p);
      const i=requests.length;
      if(stage==='inference'&&i===1)await new Promise(resolve=>{window.release=resolve;});
      const data={ok:true,conversation_id:41,answer:i===1?spoken:'A second reply.',user_message_id:810+i*2,assistant_message_id:811+i*2};
      return new Response(new ReadableStream({start(c){
        const send=item=>c.enqueue(new TextEncoder().encode(JSON.stringify(item)+'\n'));
        send({type:'start',conversation_id:41});
        send({type:'delta',delta:data.answer});
        const done=()=>{if(c.desiredSize!==0){send({type:'done',data});c.close();}};
        if(i===1&&stage==='stream')window.release=done;else done();
      }}),{headers:{'Content-Type':'application/x-ndjson'}});
    };
  },{stage,spoken});
  for(const file of ['chat.js','chat-tools.js','voice-lease-v122.js','chat-voice.js','chat-agent-teams-a3.js']){
    await page.addScriptTag({content:await fs.readFile(new URL('../'+file,import.meta.url),'utf8')});
  }
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady()&&document.querySelector('#vp3ChatTaskMode'));
  await page.evaluate(mode=>{document.querySelector('#vp3ChatTaskMode').value=mode;VP3ConversationControls.listen();},mode);
  await tick(200);await say(ask);await tick(2000);
  await page.waitForFunction(()=>typeof window.release==='function'&&!!active());
  const start=await state();
  assert.equal(start.active,1);assert.equal(start.tracks,1);assert.equal(start.peak,1);
  assert.equal(start.playing,stage==='stream');
}
try{
  await page.clock.install();
  for(const stage of ['route','inference','stream']){
    await boot(stage,stage==='route'?'automatic':'chat');
    await page.evaluate(()=>{active().onspeechstart();volume=0;active().onspeechend?.();});
    await tick(1100);await say('stop');await page.evaluate(()=>release());await tick(800);
    const end=await state();
    assert.equal(end.interruptions,1,stage);assert.equal(end.playing,false);
    assert.equal(end.input,'');assert.equal(end.busy,false);assert.equal(end.active,1);
    assert.deepEqual(end.requests,stage==='route'?[]:[ask]);
    assert.deepEqual(end.spoken,stage==='stream'?[spoken]:[]);
    await page.evaluate(()=>{volume=.1;});await tick(150);await say('stop listening');await tick(2000);
    const off=await state();
    assert.equal(off.active,0);assert.equal(off.tracks,0);assert.equal(off.peak,1);
  }
  for(const mode of ['chat','automatic']){
    for(const test of ['final','interim','image']){
      await boot('stream',mode);
      const replacement=test==='image'?'Generate an image of a blue cat':next;
      if(test==='interim'){
        await say('Actually tell me',false);await say(next,false);
      }else{
        await page.evaluate(()=>{volume=0;});await tick(1360);
      }
      await say(replacement);await tick(100);await page.evaluate(()=>release());await tick(2500);
      const end=await state();
      assert.equal(end.peak,1);assert.equal(end.active,1);assert.equal(end.input,'');
      assert.equal(end.interruptions,1);
      assert.deepEqual(end.requests,[ask,replacement]);
      assert.deepEqual(end.modes,['voice','voice']);
      assert.deepEqual(end.spoken,[spoken,'A second reply.']);
    }
  }
  await boot('stream');
  await say(spoken);assert.equal((await state()).rejects,1);
  await page.evaluate(()=>{volume=0;});await tick(3100);await say(next);
  assert.equal((await state()).noise,1);
  await page.evaluate(()=>{volume=.1;window.VP3VoiceGuard={canInterrupt:()=>false,reset(){},detach(){}};});
  await tick(200);await say(next);
  assert.equal((await state()).playing,true);assert.deepEqual((await state()).requests,[ask]);
  await tick(80);await say('stop listening');await tick(400);
  assert.equal((await state()).tracks,0);
  await boot('stream');
  await page.evaluate(()=>{volume=0;});await tick(3100);
  await page.evaluate(()=>{active().onspeechstart();volume=.015;});await tick(260);
  await page.evaluate(()=>{active().onspeechend();volume=0;});await tick(1300);
  await say('stop');await tick(500);
  assert.equal((await state()).interruptions,1,'quiet voice with a native utterance onset');
  assert.deepEqual(errors,[]);
  console.log('CHAT_VOICE_INTERRUPTION_BROWSER=PASS');
}catch(error){console.error(errors,await state().catch(()=>null));throw error;}
finally{await browser.close();}
