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
async function boot(stage,mode='chat',tracing=false){
  await page.goto('https://chat.test/');
  await page.evaluate(({stage,spoken,tracing})=>{
    if(tracing){
      let serial=0;
      window.timeline=[];
      window.VP3ConversationTrace={
        enabled:()=>true,begin:()=>++serial,
        emit(code,info,id){timeline.push({code,info,id});},
        headers(_response,id){timeline.push({code:'headers',id});}
      };
    }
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
      if(stage==='typed-body'&&p.action==='send'){
        return new Response(new ReadableStream({start(c){
          window.release=()=>{
            c.enqueue(new TextEncoder().encode(JSON.stringify({ok:true,conversation_id:41,answer:'Typed reply.',user_message_id:104,assistant_message_id:105})));
            c.close();
          };
        }}),{headers:{'Content-Type':'application/json'}});
      }
      if(!String(url).includes('chat-stream-v121.php'))return Response.json({ok:true,messages:[],items:[],conversations:[],schedules:[],updates:[],folders:[]});
      window.traceHeader=init.headers['X-VP3-Conversation-Trace'];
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
  },{stage,spoken,tracing});
  for(const file of ['chat.js','chat-tools.js','voice-lease-v122.js','chat-voice.js','chat-agent-teams-a3.js']){
    await page.addScriptTag({content:await fs.readFile(new URL('../'+file,import.meta.url),'utf8')});
  }
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady()&&document.querySelector('#vp3ChatTaskMode'));
  await page.evaluate(mode=>{document.querySelector('#vp3ChatTaskMode').value=mode;VP3ConversationControls.listen();},mode);
  if(stage==='typed-body'){
    await tick(200);
    await page.evaluate(()=>{
      chatThread.style.cssText='max-height:160px; overflow:auto';
      const spacer=document.createElement('div');spacer.style.height='950px';chatThread.append(spacer);
      chatThread.scrollTop=32;
      chatInput.value='How is your day going?';chatForm.requestSubmit();
    });
    await page.waitForFunction(()=>typeof window.release==='function'&&timeline.some(e=>e.code==='headers'));
    await tick(800);
    const held=await state();
    assert.equal(held.active,0,'do not restart the microphone at headers');
    assert.equal(held.status,'thinking');
    assert.equal(held.busy,true);
    assert.equal(await page.evaluate(()=>chatThread.scrollTop),32,'preserve scroll position while thinking');
    assert.equal(await page.locator('.typing .message-text').innerText(),'Thinking…');
    await page.evaluate(()=>release());await tick(850);
    await page.waitForFunction(()=>timeline.some(e=>e.code==='input.ready')&&!!active());
    const result=await state();
    assert.equal(result.active,1);assert.equal(result.peak,1);
    assert.equal(result.busy,false);
    assert.equal(await page.evaluate(()=>chatThread.scrollTop),32,'preserve scroll position on completion');
    const ids=await page.evaluate(()=>timeline.filter(e=>['chat.submit','request.start','headers','reply.done','input.ready'].includes(e.code)).map(e=>e.id));
    assert.equal(ids.length,5);assert.equal(new Set(ids).size,1);
    console.log('PASS typed headers before body retain turn ownership, scroll position and microphone suspension');
    return;
  }
  await tick(200);await say(ask);await tick(2000);
  await page.waitForFunction(()=>typeof window.release==='function'&&!!active());
  const start=await state();
  assert.equal(start.active,1);assert.equal(start.tracks,1);assert.equal(start.peak,1);
  assert.equal(start.playing,stage==='stream');
}
try{
  await page.clock.install();
  await boot('typed-body','chat',true);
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
  // A pending speaker match has no authority to cut audio or write a draft.
  // Superseded, failed, timed-out and cancelled checks must never become turns.
  async function slowGuard(){
    await page.evaluate(()=>{
      window.decisions=[];window.attachments=[];
      window.VP3VoiceGuard={
        attach(stream,context){attachments.push([stream.getTracks()[0]===tracks[0],context.state]);},
        reset(){},detach(){},
        check:async()=>({allowed:true,participant:{participant_id:'7'}}),
        takeContext:()=>({participant_id:'7',source:'local_voice_similarity',authentication_authority:false}),
        isKnownOnly:()=>true,
        canInterrupt:()=>new Promise((resolve,reject)=>decisions.push({resolve,reject}))
      };
      dispatchEvent(new Event('vp3:voice-guard-ready'));
      dispatchEvent(new CustomEvent('vp3:voice-filter-change',{detail:{enabled:false}}));
      dispatchEvent(new CustomEvent('vp3:voice-filter-change',{detail:{enabled:true}}));
    });
    assert.deepEqual(await page.evaluate(()=>attachments),[[true,'running'],[true,'running']]);
    assert.equal((await state()).tracks,1);
  }
  await boot('stream');await slowGuard();
  await say(next);await tick(60);
  assert.equal((await state()).playing,true);assert.equal((await state()).input,'');
  await say('Play some music');await tick(100);
  await page.evaluate(()=>{decisions[0].resolve(true);decisions[1].resolve(false);});
  await tick(80);
  await say('Search YouTube for music');await page.evaluate(()=>decisions[2].reject(Error('offline')));
  await tick(150);await say(next);await tick(5100);
  await page.evaluate(()=>decisions[3].resolve(true));await tick(100);
  assert.equal((await state()).playing,true);assert.equal((await state()).busy,true);
  assert.deepEqual((await state()).requests,[ask]);assert.equal((await state()).input,'');
  await say(next);
  await page.evaluate(()=>{active().stop();});
  await tick(150);await page.evaluate(()=>decisions[4].resolve(true));await tick(400);
  assert.deepEqual((await state()).requests,[ask,next],'a final-only match survives normal native end');
  assert.equal((await state()).interruptions,1);assert.equal((await state()).peak,1);
  await tick(120);await say('An old command');await tick(80);await say('stop listening');
  await page.evaluate(()=>decisions[5].resolve(true));await tick(400);
  assert.equal((await state()).tracks,0);assert.deepEqual((await state()).requests,[ask,next]);

  await boot('stream');await slowGuard();await say(next);
  await page.evaluate(()=>{
    dispatchEvent(new CustomEvent('vp3:voice-filter-change',{detail:{enabled:true}}));
    decisions[0].resolve(true);
  });
  await tick(100);
  assert.equal((await state()).playing,true,'changing the filter invalidates a pending decision');
  await say('stop');await tick(300);
  await page.evaluate(()=>{
    window.VP3_MUSIC_CHAT_V1={command:text=>text==='Play some music'?'play':null};
    window.VP3_CHAT_YOUTUBE_V1={command:text=>text.startsWith('Search YouTube')?'search':null};
    window.VP3VoiceGuard.check=async()=>({allowed:true});
  });
  await say('Play some music');await tick(2200);
  await say('Search YouTube for music');await tick(2200);
  await page.evaluate(()=>{window.VP3VoiceGuard.check=async()=>{throw Error('matcher offline');};});
  await say(next);await tick(2200);
  assert.deepEqual((await state()).requests,[ask],'idle player commands and failed checks cannot bypass speaker filtering');
  assert.equal((await state()).status,'listening');assert.equal((await state()).input,'');
  // Exercise the actual owner guard, local profile matcher and voice pipeline
  // together. Synthetic frames are used in place of a physical microphone.
  await boot('stream','chat',true);
  const features=await fs.readFile(new URL('../voice-profile-core.js',import.meta.url),'utf8');
  await page.evaluate(async features=>{
    const url=URL.createObjectURL(new Blob([features],{type:'text/javascript'}));
    const core=await import(url);
    Object.assign(window.AudioContext.prototype,{
      createBiquadFilter:()=>({frequency:{},connect(){},disconnect(){}}),
      createGain:()=>({gain:{},connect(){},disconnect(){}}),
      createScriptProcessor:()=>window.processor={connect(){},disconnect(){}}
    });
    const sample=(kind='voice')=>Float32Array.from({length:2048*8},(_,i)=>{
      const t=i/16000;
      return kind==='silence'?0:kind==='steady'?.12*Math.sin(t*37000):
        (.08*Math.sin(t*1256)+.04*Math.sin(t*3140))*(.7+.3*Math.sin(t*13));
    });
    const e=core.voiceEmbeddingFromPcm(sample(),16000);
    window.VP3_ORB_ADAPTER={
      ownerKey:'voice-barge',voiceFeatureUrl:url,isMainChat:()=>true,
      voiceTurnContext:()=>({owner_user_id:1,agent_id:7,conversation_id:41}),
      loadVoiceProfiles:async()=>[{id:'p1',name:'David',voiceEmbeddings:[e,e,e],
        voiceRecognitionEnabled:true,voiceProfileReady:true,voiceConsent:true,consentRevision:1}]
    };
    window.feedSignal=kind=>{
      const pcm=sample(kind);
      for(let offset=0;offset<pcm.length;offset+=2048)
        processor.onaudioprocess({inputBuffer:{getChannelData:()=>pcm.slice(offset,offset+2048)}});
    };
  },features);
  await page.addScriptTag({content:await fs.readFile(new URL('../agent-voice-guard.js',import.meta.url),'utf8')});
  await page.waitForFunction(()=>window.processor&&VP3VoiceGuard.isKnownOnly());
  await page.evaluate(()=>feedSignal('steady'));await say('Background broadcast');
  await tick(200);assert.equal((await state()).playing,true);assert.equal((await state()).input,'');
  await page.evaluate(()=>{active().onspeechstart();feedSignal('silence');feedSignal('voice');active().onspeechend();});await say(next);await tick(400);
  assert.deepEqual((await state()).requests,[ask,next]);
  assert.equal(await page.evaluate(()=>requests[1].agent_context.voice_speaker.participant_id),'p1');
  assert.equal((await state()).peak,1);
  const events=await page.evaluate(()=>timeline);
  const rejected=events.find(e=>e.code==='barge.rejected');
  const match=events.find(e=>e.code==='speaker.match');
  assert.equal(rejected?.info.reason,'steady-noise');
  assert.equal(match?.info.engine,'lightweight');
  assert.equal(match.info.speaker,'David');
  assert.ok(match.info.confidence>.9);
  assert.notEqual(match.id,rejected.id);
  const replacement=events.filter(e=>e.id===match.id).map(e=>e.code);
  for(const event of ['mic.speech','mic.end','speech.final','barge.attempt','barge.accepted',
      'speaker.start','voice.dispatch','request.start','headers','token.first','audio.first'])
    assert.ok(replacement.includes(event),event+' missing in '+replacement.join(', '));
  assert.equal(await page.evaluate(()=>traceHeader),'1');
  assert.equal(events.filter(e=>e.code==='audio.first').length,2);
  for(const secret of [ask,spoken,next,'Background broadcast','p1','voiceEmbeddings','participant_id'])
    assert.ok(!JSON.stringify(events).includes(secret),'private voice data escaped into diagnostics');
  assert.deepEqual(errors,[]);
  console.log('CHAT_VOICE_INTERRUPTION_BROWSER=PASS');
}catch(error){console.error(errors,await state().catch(()=>null));throw error;}
finally{await browser.close();}
