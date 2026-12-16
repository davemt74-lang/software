import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {chromium} from 'playwright';

const root = new URL('../', import.meta.url);
const source = name => fs.readFile(new URL(name, root), 'utf8');
const browser = await chromium.launch({headless:true,
  ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH ? {executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH} : {})});
const page = await browser.newPage({viewport:{width:1280,height:800}});
page.setDefaultTimeout(10000);
const errors = [], calls = [];
page.on('pageerror', error => errors.push(error.message));
let routeDelay = 0, failRoute = false, routeGate = null, sendGate = null, failSend = false, failHistory = false, failLoad = false;
let streamState = 'success';
let recentPlayback=[];
let loadGate = null;
let nextMessageId = 1000;
const messages = new Map([[42,[]],[43,[{id:101,role:'assistant',message:'The other conversation'}]]]);
const youtubeIds = ['dQw4w9WgXcQ', 'M7lc1UVf-VE'];
const youtubeCommands = ['Search YouTube for typed video results', 'Search YouTube for spoken video results'];
const artistResearchCommand = 'Research artist Neko Case near Phoenix for shows';
const gmailReadAloud = 'Read it aloud.';
const gmailVoiceBody = 'Private delivery request due at 3 PM.';
const youtubeRecallCommand = 'It was a song in the YouTube playlist you returned in search results';
const youtubeRecallSource = 201;
let playedInVp3 = [];
let youtubeOfferRequests = 0;
const youtubeTitle = 'Video title <img src=x onerror=alert(1)>';
const youtubeResult = query => ({
  query, expires_at: Math.floor(Date.now() / 1000) + 600,
  videos: [
    {video_id:youtubeIds[0],made_for_kids:false,title:youtubeTitle,channel_title:'Example channel',
      thumbnail_url:'https://i.ytimg.com/vi/'+youtubeIds[0]+'/hqdefault.jpg'},
    {video_id:youtubeIds[1],made_for_kids:true,title:'Second video',channel_title:'Second channel',
      thumbnail_url:'https://i.ytimg.com/vi/'+youtubeIds[0]+'/default.jpg'},
    {video_id:'abcDEF123-_',title:'Unverified embed'},
    {video_id:'../evil-id!',title:'Invalid result',thumbnail_url:'https://example.test/a.jpg'},
  ]
});
const youtubeRecallResult = () => ({...youtubeResult('quiet jazz music'), suggestion_kind:'playlist',
  suggestion_reason:'A playlist already returned in this chat.', taste_topic:'quiet jazz', source_message_id:youtubeRecallSource});
let youtubeFrameRequests = 0;
const html = `<!doctype html><html lang="en-US"><head><meta charset="UTF-8"></head><body>
<div class="chat-app"><aside class="chat-sidebar"><strong>VP3</strong><button id="newChatButton">New chat</button><div id="chatHistory"></div></aside>
<main class="chat-main"><header class="chat-topbar">Agent Chat</header><section class="chat-thread" id="chatThread"><div id="chatWelcome" hidden></div>
${'<article class="message"><div class="message-body">Conversation history</div></article>'.repeat(40)}</section>
<div class="chat-composer-shell" id="chatComposerShell"><form class="chat-composer" id="chatForm"><button id="chatAgentBriefButton" type="button" aria-label="Agent status">✦</button><textarea id="chatInput" rows="1" aria-label="Message"></textarea><button type="button" class="chat-voice-button" id="chatVoiceButton" aria-label="Start voice conversation">◉</button><button type="submit" id="sendChatButton" aria-label="Send message">↑</button></form><div id="chatVoiceStatus" class="chat-voice-status" hidden></div></div></main></div></body></html>`;
await page.route('http://chat.test/', route => route.fulfill({contentType:'text/html',headers:{'Referrer-Policy':'same-origin'},body:html}));
const youtubeLogo = await fs.readFile(new URL('assets/youtube-logo-v1.png', root));
await page.route('http://chat.test/assets/youtube-logo-v1.png', route => route.fulfill({contentType:'image/png',body:youtubeLogo}));
await page.route('https://i.ytimg.com/**', route => route.fulfill({contentType:'image/png',body:youtubeLogo}));
await page.route('https://www.youtube.com/embed/**', route => {
  youtubeFrameRequests++;
  return route.fulfill({contentType:'text/html',body:'<title>YouTube iframe fixture</title>'});
});
const youtubeApi = `
  window.YT = {PlayerState:{PLAYING:1,ENDED:0}, Player:class {
    constructor(frame, config) {
      window.youtubeFixture = this;
      this.frame = frame;
      this.events = config.events;
      this.state = -1;
      this.position = 0;
      this.videoId = new URL(frame.src).pathname.split('/').pop();
      queueMicrotask(() => {this.events.onReady({target:this});window.watchFixtureReady?.();});
    }
    getPlayerState() { return this.state; }
    getCurrentTime() { return this.position; }
    getPlaybackRate() { return 1; }
    getVideoUrl() { return 'https://www.youtube.com/watch?v='+this.videoId; }
    change(state) { this.state=state; this.events.onStateChange({target:this,data:state}); }
    pauseVideo() { this.change(2); }
    destroy() {}
  }};
  window.onYouTubeIframeAPIReady();
`;
await page.route('https://www.youtube.com/iframe_api', route => route.fulfill({contentType:'text/javascript',body:youtubeApi}));
await page.route('**/api/**', async route => {
  if (new URL(route.request().url()).pathname === '/api/youtube-playback') {
    const data = Object.fromEntries(new URLSearchParams(route.request().postData()));
    assert.equal(data.csrf_token, 'fixture');
    if (data.action === 'offer') {
      youtubeOfferRequests++;
      return route.fulfill({json:{ok:true,offer:true}});
    }
    if (data.action === 'snooze' || data.action === 'save_taste') return route.fulfill({json:{ok:true}});
    if (data.action === 'record') {
      assert.equal(data.video_id, youtubeIds[0]);
      assert.match(data.message_id, /^[1-9][0-9]*$/);
      playedInVp3.push({...youtubeResult('').videos[0], played_at:Math.floor(Date.now()/1000),
        expires_at:Math.floor(Date.now()/1000)+600, message_id:Number(data.message_id), play_id:data.play_id});
      return route.fulfill({json:{ok:true,recorded:true}});
    }
    if (data.action === 'remove') {
      playedInVp3 = playedInVp3.filter(item => item.play_id !== data.play_id);
      return route.fulfill({json:{ok:true,capture_key:'fixture-next'}});
    }
    return route.fulfill({json:{ok:true,enabled:true,history:playedInVp3}});
  }
  const payload = route.request().postDataJSON() || {};
  calls.push({...payload, path:new URL(route.request().url()).pathname});
  if(new URL(route.request().url()).pathname==='/api/chat-stream-v121.php'){
    if(sendGate)await sendGate;
    const event=streamState==='success'?{type:'done',data:{ok:true,conversation_id:42,answer:'Completed streamed reply',user_message_id:nextMessageId++,assistant_message_id:nextMessageId++,
      ...(payload.message===gmailReadAloud ? {answer:gmailVoiceBody,private_email_read:true,gmail_local_read_aloud:true} : {}),
      ...(payload.message===youtubeCommands[1] ? {youtube_results:youtubeResult('Spoken video results')} : {})}}:streamState==='auth'?{type:'error',error:'Sign in required'}:{type:'delta',delta:'Unconfirmed partial reply'};
    return route.fulfill({status:streamState==='auth'?401:200,contentType:'application/x-ndjson',body:JSON.stringify(event)+'\n'});
  }
  if(new URL(route.request().url()).pathname==='/api/research')return route.fulfill({json:{ok:true,contract:'vp3.chat-browser-research.v1',requests:[],runtimes:[],projects:[]}});
  if (payload.action === 'task.route') {
    if (routeGate) await routeGate;
    if (routeDelay) await new Promise(resolve => setTimeout(resolve, routeDelay));
    return route.fulfill(failRoute ? {status:503,json:{ok:false,error:'HomeServer routing unavailable'}} : {json:{ok:true,route:'chat'}});
  }
  if(payload.action==='recent_history')return route.fulfill({json:{ok:true,user_id:1,tracks:recentPlayback}});
  if (payload.action === 'send') {
    if(sendGate)await sendGate;
    if(failSend)return route.fulfill({status:503,json:{ok:false,error:'Provider unavailable'}});
    return route.fulfill({json:{ok:true,conversation_id:payload.conversation_id||42,answer:'I heard you.',user_message_id:nextMessageId++,assistant_message_id:nextMessageId++,media:payload.message==='Show Studio handoff link'?[{id:9,title:'From the asteroid you saved me',album:'Studio',audio:'/media.php?track=9&type=audio',cover:'',detail:'/track.php?id=9'}]:[],
      ...(payload.message===youtubeCommands[0] ? {youtube_results:youtubeResult('Typed video results')} : {}),
      ...(payload.message===artistResearchCommand ? {sources:[
        {source:'artist-web:'+'a'.repeat(64),title:'Venue <details>',url:'https://venue.example/show',coverage:'page_excerpt'},
        {source:'artist-web:'+'b'.repeat(64),title:'Another listing',url:'https://other.example/show',coverage:'search_match'},
        {source:'artist-web:'+'c'.repeat(64),title:'Unsafe source',url:'javascript:alert(1)',coverage:'page_excerpt'},
      ]} : {}),
      ...(payload.message===youtubeRecallCommand ? {youtube_results:youtubeRecallResult()} : {}),
      ...(payload.message==='/youtube picks' ? {youtube_results:{...youtubeResult('mellow music'),
        suggestion_reason:'Matches the music you asked for.',taste_topic:'mellow'}} : {}),
      ...(payload.message==='Create a YouTube playlist of quiet jazz' ? {youtube_results:{...youtubeResult('quiet jazz music'),
        suggestion_kind:'playlist',suggestion_reason:'Based on the music you asked for.',taste_topic:'quiet jazz'}} : {})}});
  }
  if(payload.action==='load'){
    if(loadGate)await loadGate;
    return route.fulfill(failLoad?{status:503,json:{ok:false,error:'History unavailable'}}:{json:{ok:true,messages:messages.get(Number(payload.conversation_id))||[]}});
  }
  if(payload.action==='history' && failHistory)return route.abort();
  return route.fulfill({json:{ok:true,conversations:[],items:[],schedules:[],updates:[],folders:[]}});
});
// Editor/participant loaders are outside this fixture; no external requests occur.
await page.route('**/*.js?**', route => route.fulfill({contentType:'text/javascript',body:''}));

async function speak(text) {
  await page.evaluate(text => {
    const recognition = window.recognizers.findLast(item => item.active);
    if (!recognition) throw Error('No active speech recognizer');
    const final = [{transcript:text,confidence:.98}]; final.isFinal = true;
    recognition.onresult({resultIndex:0,results:[final]});
  }, text);
}
const sends = () => calls.filter(call => call.action === 'send');
try {
  // Exercise actual browser WebIDL handler setters before replacing the service.
  // This needs no microphone permission or connection to the speech provider.
  await page.goto('http://chat.test/');
  await page.evaluate(()=>{window.STONEFELLOW_CHAT={userId:1};window.NativeRecognition=window.SpeechRecognition||window.webkitSpeechRecognition;});
  assert.equal(await page.evaluate(()=>typeof window.NativeRecognition),'function');
  await page.addScriptTag({content:await source('voice-lease-v122.js')});
  const nativeConstruction=await page.evaluate(()=>{
    const recognizer=new (window.SpeechRecognition||window.webkitSpeechRecognition)();
    for(const name of ['onstart','onresult','onerror','onend','onspeechstart'])recognizer[name]=()=>{};
    recognizer.continuous=false;recognizer.interimResults=true;recognizer.lang='en-US';
    return {continuous:recognizer.continuous,interimResults:recognizer.interimResults,lang:recognizer.lang};
  });
  assert.deepEqual(nativeConstruction,{continuous:false,interimResults:true,lang:'en-US'});
  console.log('PASS lease facade accepts actual Chromium recognition handlers and options');
  async function boot(fast=false, {savedVoice='1',agentVoiceEnabled=true,reload=false,localEmailVoice=false}={}) {
  if(reload)await page.reload();
  else await page.goto('http://chat.test/');
  await page.evaluate(({fast,savedVoice,agentVoiceEnabled,localEmailVoice}) => {
    window.VP3_YOUTUBE_PLAYBACK_V1 = {endpoint:'/api/youtube-playback',csrf:'fixture',captureKey:'fixture-key',proactive:true};
    window.STONEFELLOW_CHAT = {userId:1,endpoint:'/api/chat-v236.php',csrf:'fixture',initialView:'chat',
      initialConversationId:42,mainFeedConversationId:42,workingAttentionBinding:'fixture-working-attention'};
    localStorage.setItem('stonefellow:voice-mode:1',savedVoice);
    window.STONEFELLOW_AGENT_CONTEXT = {userId:1,surface:'chat',csrf:'fixture',proactiveEndpoint:'/api/context'};
    window.STONEFELLOW_AGENT_IDENTITY_V236 = {agentVoiceEnabled};
    window.VP3_AGENT_TEAMS_A3 = {endpoint:'/api/agent-missions-cloud-v1.php',csrf:'fixture'};
    window.VP3_CHAT_RESEARCH = {endpoint:'/api/research',csrf:'fixture'};
    window.VP3_PROJECT_KNOWLEDGE = {endpoint:'/api/project-knowledge-r5.php',csrf:'fixture'};
    window.recognizers = []; window.spoken = [];
    window.browserContextConsumptions=0;
    window.VP3_BROWSER_CONTEXT_V2130_RUNTIME={agentContext:()=>({surface:'fixture'}),consume:()=>{window.browserContextConsumptions++;}};
    let requestCounter=0;
    Object.defineProperty(window.crypto,'randomUUID',{value:()=> '44444444-4444-4444-8444-'+String(++requestCounter).padStart(12,'0')});
    window.SpeechRecognition = class {
      constructor() { window.recognizers.push(this); }
      start() { this.active=true; if(!window.hangRecognizer)queueMicrotask(() => this.onstart?.()); }
      stop() { this.active=false; queueMicrotask(() => this.onend?.()); }
      abort() { this.stop(); }
    };
    Object.defineProperty(window, 'speechSynthesis', {value:{
      cancel(){},getVoices:()=>localEmailVoice?[{localService:false,name:'Remote voice'},{localService:true,name:'Device voice'}]:[],
      speak(utterance){window.spoken.push(utterance.text);window.lastSpeechVoice=utterance.voice?.name;queueMicrotask(() => {utterance.onstart?.();utterance.onend?.();});}
    }});
    window.SpeechSynthesisUtterance = class { constructor(text){this.text=text;} };
    const button = document.getElementById('chatVoiceButton');
    // An old cached page may still provide an intro to the current voice asset.
    window.STONEFELLOW_CHAT_VOICE_BOOT = {button,intro:{greeting:'Old return greeting',updates:[{title:'Old Studio update'}]}};
    button.id = 'chatVoiceButtonLegacyDormant';
    if(fast)window.StonefellowPremiumVoiceV122=()=>({warm:async()=>localEmailVoice,
      createStream(){return {started:Promise.resolve(),push(text){window.premiumSpeech.push(text);},end(){},stop(){}};},stop(){}});
    window.premiumSpeech=[];
  },{fast,savedVoice,agentVoiceEnabled,localEmailVoice});
  for (const name of ['chat.css','chat-cognitive-presentation-v510.css','chat-agent-teams-a3.css','chat-tools.css','chat-youtube-v1.css']) await page.addStyleTag({content:await source(name)});
  // Real scripts, in production order; the recognition service alone is mocked.
  for (const name of ['chat-youtube-v1.js','chat.js','chat-tools.js','voice-lease-v122.js','agent-context-v131.js','chat-voice.js','chat-agent-teams-a3.js','chat-browser-research-v1.js','project-knowledge-r5.js','project-knowledge-r6.js','project-knowledge-r7.js','knowledge-actions-r8.js']) await page.addScriptTag({content:await source(name)});
  await page.waitForFunction(() => document.querySelectorAll('#chatAdvancedTools>details').length === 4 && document.querySelector('#chatTeamTools .vp3-agent-teams-a3'));
  }
  for(const agentVoiceEnabled of [false,true]){
    await boot(false,{savedVoice:agentVoiceEnabled?'1':'0',agentVoiceEnabled,reload:true});
    await page.waitForTimeout(180);
    assert.equal(await page.locator('[data-agent-intro]').count(),0);
    assert.deepEqual(await page.evaluate(()=>({recognizers:window.recognizers.length,spoken:window.spoken})),{recognizers:0,spoken:[]});
    assert.equal(await page.locator('#chatVoiceButton').getAttribute('aria-pressed'),'false');
  }
  console.log('PASS Chat reload stays quiet with voice previously on or off, including stale intro data');
  assert.equal(await page.locator('#chatToolsPanel').isVisible(), false);
  assert.equal(await page.locator('#chatComposerShell>.project-knowledge-r6').count(), 0);
  assert.equal(await page.locator('#chatToolsContent #chatKnowledgeScopeV162').count(), 1);
  for (const viewport of [{width:1280,height:800},{width:390,height:844}]) {
    await page.setViewportSize(viewport);
    assert.ok((await page.locator('#chatThread').boundingBox()).height > viewport.height * .65, 'Conversation must own the viewport');
    assert.ok((await page.locator('#chatComposerShell').boundingBox()).height < 120, 'Tools must not inflate the composer');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
    await page.getByRole('button',{name:'Chat tools',exact:true}).click();
    const actions = page.getByRole('group', {name:'Quick actions'});
    assert.equal(await actions.getByRole('link', {name:'My Contact QR code'}).getAttribute('href'), 'my-contact-qr.php');
    await actions.getByRole('button', {name:'+ New contact / Scan card'}).click();
    assert.equal(await page.getByRole('link', {name:'Scan a business card'}).getAttribute('href'), 'companion-tools.php?mode=scan');
    assert.equal(await page.getByRole('link', {name:'Enter contact manually'}).getAttribute('href'), 'contacts.php?new_contact=1');
    assert.equal(await page.locator('.project-knowledge-r5').isVisible(), false);
    await page.locator('#chatAdvancedTools > summary').click();
    assert.equal(await page.locator('.project-knowledge-r5').isVisible(), true);
    await page.getByLabel('Work mode').selectOption('chat');
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('#chatToolsButton').getAttribute('aria-expanded'), 'false');
    assert.equal(await page.locator('#chatToolsButton').evaluate(node => node === document.activeElement), true);
    await page.getByRole('button',{name:'Chat tools',exact:true}).click();
    assert.equal(await page.getByLabel('Work mode').inputValue(), 'chat', 'Closing tools must preserve context');
    await page.getByLabel('Work mode').selectOption('automatic');
    await page.getByRole('button',{name:'Close chat tools'}).click();
  }
  console.log('PASS compact desktop/mobile canvas and stateful tools');
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(() => window.STONEFELLOW_CHAT_VOICE.starts > 0);
  assert.deepEqual(await page.evaluate(()=>window.spoken),[],'Explicit listening opens without playing the stale intro');
  console.log('PASS microphone starts through real lease');
  await speak('stop listening');
  await page.waitForFunction(()=>document.querySelector('#chatVoiceButton').getAttribute('aria-pressed')==='false');
  assert.equal(sends().length,0,'Stop listening must not send a Chat question');
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(()=>document.body.dataset.stonefellowAgentState==='listening');
  console.log('PASS spoken stop listening releases capture and permits explicit restart without a Chat request');
  await page.evaluate(() => {
    const recognition=window.recognizers.findLast(item=>item.active);
    const interim=[{transcript:'Please answer',confidence:.98}];interim.isFinal=false;
    recognition.onresult({resultIndex:0,results:[interim]});
  });
  assert.equal(await page.locator('#chatInput').inputValue(),'Please answer');
  routeDelay = 3000;
  await speak('Please answer my question');
  await page.waitForFunction(() => document.querySelector('#chatInput').disabled);
  await page.waitForTimeout(2400);
  assert.doesNotMatch(await page.locator('#chatVoiceStatus').innerText(), /Chat was not submitted/);
  await page.waitForFunction(() => window.STONEFELLOW_CHAT_VOICE.apiSuccess === 1);
  assert.equal(sends().length, 1, 'Delayed routing must dispatch one Chat turn');
  assert.equal(sends()[0].input_mode, 'voice', 'Routing must retain voice identity');
  await page.waitForFunction(() => window.spoken.length === 1 && document.body.dataset.stonefellowAgentState === 'listening');
  routeDelay = 0; failRoute = true;
  await speak('Try a second question');
  await page.waitForFunction(() => document.querySelector('#chatToolsPanel').hidden === false);
  assert.match(await page.locator('.vp3-teams-status').innerText(), /routing unavailable/);
  assert.equal(sends().length, 1, 'An uncertain route must not dispatch or retry Chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.waitForFunction(() => document.body.dataset.stonefellowAgentState==='listening');
  assert.equal(await page.locator('#chatVoiceButton').getAttribute('aria-pressed'),'true','A failed route must not disable listening because a draft remains');
  assert.equal(await page.locator('#chatInput').inputValue(),'Try a second question','A failed route cannot erase its transcript');
  await page.locator('#chatInput').fill('');
  await page.waitForFunction(() => document.body.dataset.stonefellowAgentState === 'listening');
  failRoute = false;
  let release; routeGate = new Promise(resolve => {release=resolve;});
  await speak('Cancel this delayed request');
  await page.waitForFunction(() => document.querySelector('#chatInput').disabled);
  await page.locator('#chatVoiceButton').click(); // Interrupt while routing.
  release(); routeGate=null;
  await page.waitForFunction(() => !document.querySelector('#chatInput').disabled);
  assert.equal(sends().length, 1, 'A late route after Stop must never submit');
  assert.equal(await page.locator('#chatInput').inputValue(), 'Cancel this delayed request');
  await page.locator('#chatVoiceButton').click();
  assert.equal(await page.locator('#chatVoiceButton').getAttribute('aria-pressed'), 'false');
  assert.equal(await page.evaluate(() => window.STONEFELLOW_VOICE_LEASE_V122.owner), false);
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chrome');
  await page.locator('#chatInput').fill('Research a topic');
  await page.locator('#sendChatButton').click();
  assert.equal(await page.locator('#chatToolsPanel').isVisible(),true,'Explicit research must expose its consent tools');
  assert.equal(sends().length,1,'Chrome consent must not submit an ordinary Chat turn');
  await page.getByLabel('Work mode').selectOption('automatic');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.locator('#chatInput').fill('');
  await page.evaluate(()=>{window.hangRecognizer=true;});
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  // Allow all native startup watchdog attempts and microphone release delays.
  await page.waitForFunction(()=>document.querySelector('#chatVoiceButton').getAttribute('aria-pressed')==='false',null,{timeout:15000});
  assert.match(await page.locator('#chatVoiceStatus').innerText(),/did not start.*retry/);
  assert.equal(await page.locator('#chatVoiceButton').getAttribute('data-agent-state'),'error');
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_VOICE_LEASE_V122.owner),false);
  await page.evaluate(()=>{window.hangRecognizer=false;});
  // Actual canonical chat recovery, including history-refresh failure and
  // a late reply after navigation. No recovery path replays a send.
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  failSend=true;
  await page.locator('#chatInput').fill('Keep this provider failure');
  await page.locator('#sendChatButton').click();
  await page.waitForFunction(()=>!document.querySelector('#sendChatButton').disabled
    &&document.querySelector('#chatThread [data-chat-turn-notice] .message-text[role="status"]'));
  assert.equal(await page.locator('#chatInput').inputValue(),'Keep this provider failure');
  assert.match(await page.locator('#chatThread [data-chat-turn-notice]').innerText(),/Provider unavailable/,'Show the actual server failure in Chat');
  assert.equal(await page.locator('[data-chat-turn-notice].assistant,[data-chat-turn-notice][data-chat-message-id]').count(),0,
    'Local failure feedback cannot impersonate a saved assistant result');
  assert.equal(await page.getByRole('button',{name:'Check history',exact:true}).count(),0);
  assert.equal(await page.getByRole('button',{name:'Dismiss',exact:true}).count(),0);
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(()=>document.body.dataset.stonefellowAgentState==='listening');
  assert.equal(await page.locator('#chatInput').inputValue(),'Keep this provider failure','Listening preserves the existing draft');
  await page.waitForTimeout(1900);
  assert.equal(sends().filter(call=>call.message==='Keep this provider failure').length,1,'Listening does not replay a failed request');
  await page.locator('#chatVoiceButton').click();
  await page.waitForFunction(()=>document.querySelector('#chatVoiceButton').getAttribute('aria-pressed')==='false');
  await page.evaluate(()=>{
    const body=document.createElement('aside');body.id='testBrain';document.body.appendChild(body);window.VP3ChatDiagnostics.renderBrain(body);
  });
  assert.match(await page.locator('#testBrain').innerText(),/Chat session diagnostics/);
  assert.doesNotMatch(await page.locator('#testBrain').innerText(),/Keep this provider failure|Provider unavailable/,'Brain diagnostics hold status codes rather than message/provider content');
  assert.equal(await page.locator('#chatComposerShell #chatSessionDiagnostics').count(),0);
  assert.equal(await page.evaluate(()=>window.browserContextConsumptions),1,'Failed requests must retain one-turn Browser context');
  const failedCount=sends().length;
  let releaseHistory;
  loadGate=new Promise(resolve=>{releaseHistory=resolve;});
  await page.evaluate(()=>{void window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42);});
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
  await page.locator('#chatInput').fill('Edited while checking history');
  await page.locator('#sendChatButton').click();
  assert.equal(sends().length,failedCount,'Checking history blocks dispatch but keeps the draft editable');
  releaseHistory();loadGate=null;
  await page.waitForFunction(()=>!window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
  assert.equal(await page.locator('#chatInput').inputValue(),'Edited while checking history','A delayed history response must preserve edits made while checking');
  await boot();
  await page.waitForFunction(()=>!window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
  assert.equal(await page.locator('#chatInput').inputValue(),'Edited while checking history','History-time edits survive reload');
  loadGate=new Promise(resolve=>{releaseHistory=resolve;});
  await page.evaluate(()=>{window.pendingHistorySwitch=window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43);});
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
  await page.locator('#chatInput').fill('Edited before switching away');
  releaseHistory();loadGate=null;
  await page.evaluate(()=>window.pendingHistorySwitch);
  assert.equal(await page.locator('#chatInput').inputValue(),'','Edits belong to the displayed source conversation, not the pending destination');
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  assert.equal(await page.locator('#chatInput').inputValue(),'Edited before switching away','Navigation preserves edits made while its history was loading');
  assert.equal(sends().length,failedCount,'History recovery and navigation never replay the draft');
  // Preserve the existing recovery scenarios' independent draft.
  await page.locator('#chatInput').fill('Keep this provider failure');
  await boot();
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()===42);
  assert.equal(await page.locator('#chatInput').inputValue(),'Keep this provider failure');
  assert.equal(sends().length,failedCount,'Refresh restores the draft without replay');
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));
  await page.locator('#chatInput').fill('The other draft');
  await boot(false,{reload:true});
  await page.waitForFunction(()=>!window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),42,'Reload returns to Main Feed');
  assert.equal(await page.locator('#chatInput').inputValue(),'Keep this provider failure','Only the Main Feed draft appears on reload');
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));
  assert.equal(await page.locator('#chatInput').inputValue(),'The other draft','The other draft survives reload in its own conversation');
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  assert.equal(await page.locator('#chatInput').inputValue(),'Keep this provider failure');
  await page.context().setOffline(true);
  await page.locator('#chatInput').fill('Offline draft');
  await page.locator('#sendChatButton').click();
  assert.match(await page.locator('#chatRecoveryStatus').innerText(),/offline/);
  assert.equal(sends().length,failedCount,'Offline submits never reach the canonical endpoint');
  await page.context().setOffline(false);
  failSend=false;failHistory=true;
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.locator('#chatInput').fill('A successful reply with unavailable history');
  await page.locator('#sendChatButton').click();
  await page.waitForFunction(()=>!document.querySelector('#sendChatButton').disabled);
  assert.equal(await page.locator('#chatInput').inputValue(),'','History refresh cannot turn a success into a failure');
  assert.match(await page.locator('#chatThread').innerText(),/I heard you/);
  failHistory=false;
  const consumedBeforeStop=await page.evaluate(()=>window.browserContextConsumptions);
  let releaseSend;sendGate=new Promise(resolve=>{releaseSend=resolve;});
  await page.locator('#chatInput').fill('Stop an in-flight provider response');
  await page.locator('#sendChatButton').click();
  await page.getByRole('button',{name:'Stop response',exact:true}).click();
  releaseSend();sendGate=null;
  assert.equal(await page.locator('#chatInput').inputValue(),'Stop an in-flight provider response');
  assert.equal(await page.locator('#sendChatButton').isEnabled(),true);
  sendGate=new Promise(resolve=>{releaseSend=resolve;});
  await page.locator('#chatInput').fill('An old conversation request');
  await page.locator('#sendChatButton').click();
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));
  releaseSend();sendGate=null;
  await page.waitForTimeout(200);
  assert.doesNotMatch(await page.locator('#chatThread').innerText(),/I heard you/,'A late response cannot enter a different conversation');
  assert.equal(await page.locator('#chatInput').inputValue(),'The other draft');
  assert.equal(await page.evaluate(()=>window.browserContextConsumptions),consumedBeforeStop,'Stopped or stale responses cannot consume Browser context');
  const countBeforeAuth=sends().length;
  await page.route('**/api/chat-v236.php',route=>route.fulfill({status:401,json:{ok:false,error:'Sign in required'}}));
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42).catch(()=>{}));
  assert.equal(await page.evaluate(()=>sessionStorage.getItem('vp3:chat:drafts:1:0')),null,'Authorization loss clears private recovery state');
  assert.equal(await page.locator('#chatInput').inputValue(),'');
  assert.equal(sends().length,countBeforeAuth);
  console.log('PASS provider failure, selected-context/draft restore, offline recovery, independent history refresh, Stop, late reply fencing and session cleanup without replay');
  await page.unroute('**/api/chat-v236.php');
  const streams=()=>calls.filter(call=>call.path==='/api/chat-stream-v121.php');
  for(const kind of ['stop','truncated','auth']){
    streamState=kind==='auth'?'auth':kind==='truncated'?'truncated':'success';
    await boot(true);
    await page.getByRole('button',{name:'Chat tools',exact:true}).click();
    await page.getByLabel('Work mode').selectOption('chat');
    await page.getByRole('button',{name:'Close chat tools'}).click();
    await page.locator('#chatInput').fill('');
    if(kind==='stop')sendGate=new Promise(resolve=>{releaseSend=resolve;});
    await page.getByRole('button',{name:'Start voice conversation'}).click();
    await page.waitForFunction(()=>window.recognizers.some(item=>item.active));
    const before=streams().length;
    const dispatched=page.waitForRequest('**/api/chat-stream-v121.php');
    await speak('Audit the '+kind+' voice provider turn');
    assert.equal((await dispatched).headers()['x-vp3-working-attention'],'fixture-working-attention');
    if(kind==='stop'){
      await page.getByRole('button',{name:'Stop response',exact:true}).click();
      releaseSend();sendGate=null;
    }
    await page.waitForFunction(()=>!document.querySelector('#sendChatButton').disabled);
    if(kind==='truncated'){
      await page.waitForFunction(()=>document.querySelector('#chatVoiceButton').getAttribute('aria-pressed')==='true' && window.recognizers.some(item=>item.active));
      assert.match(await page.locator('#chatThread [data-chat-turn-notice]').innerText(),/ended before a completed answer/,
        'A failed stream remains actionable in Chat without a history gate');
    }else await page.waitForFunction(()=>document.querySelector('#chatVoiceButton').getAttribute('aria-pressed')==='false');
    await page.waitForTimeout(400);
    assert.equal(streams().length,before+1,'A failed/stopped voice turn must never replay');
    assert.equal(await page.evaluate(()=>window.spoken.length),0,'Unconfirmed or cancelled provider output cannot speak');
    assert.doesNotMatch(await page.locator('#chatThread').innerText(),/Completed streamed reply|Unconfirmed partial reply/);
    if(kind==='auth')assert.equal(await page.evaluate(()=>sessionStorage.getItem('vp3:chat:drafts:1:0')),null);
    else assert.match(await page.locator('#chatInput').inputValue(),new RegExp(kind));
  }
  console.log('PASS fast voice canonical Stop, truncated provider streams and expired sessions preserve owner boundaries without replay');

  streamState='success';
  messages.set(42,[{id:249,role:'assistant',message:'An email may need your attention. Want me to open it?',
    context_json:JSON.stringify({source:'agent_connection_gmail_inbox_update',gmail_conversation_offer:true})}]);
  await boot(true,{localEmailVoice:true});
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(()=>window.recognizers.some(item=>item.active));
  await speak(gmailReadAloud);
  await page.waitForFunction(text=>window.spoken.includes(text),gmailVoiceBody);
  assert.equal(streams().at(-1).gmail_offer_message_id,249);
  assert.deepEqual(await page.evaluate(()=>({voice:window.lastSpeechVoice,premium:window.premiumSpeech})),
    {voice:'Device voice',premium:[]});
  messages.set(42,[]);
  console.log('PASS spoken Gmail follow-up carries the displayed offer and reads private content only with the local voice');

  streamState='success';
  await boot(true);
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.locator('#chatInput').fill(artistResearchCommand);
  await page.locator('#sendChatButton').click();
  const artistSources=page.getByRole('group',{name:'Artist research sources'});
  await artistSources.getByRole('link',{name:'Venue <details> · Page read'}).waitFor();
  assert.equal(await artistSources.getByRole('link').count(),2,'Research renders verified reads and search leads, excluding unsafe links');
  assert.equal(await artistSources.getByRole('link',{name:'Another listing · Search lead'}).getAttribute('rel'),'noopener noreferrer');
  await page.locator('#chatInput').fill(youtubeCommands[0]);
  await page.locator('#sendChatButton').click();
  const typedYoutube = page.getByRole('region',{name:'YouTube search results'}).filter({hasText:'Typed video results'});
  await typedYoutube.waitFor();
  assert.equal(await typedYoutube.locator('.vp3-youtube-title').first().textContent(),youtubeTitle);
  assert.equal(await typedYoutube.locator('.vp3-youtube-title img').count(),0);
  assert.equal(await typedYoutube.getByRole('button',{name:/Play in Chat/}).count(),2);
  assert.equal(await typedYoutube.getByRole('link',{name:'Open on YouTube'}).count(),3,'Unverified results link out without an embed');
  assert.equal(await typedYoutube.locator('.vp3-youtube-thumbnail').count(),1,'A thumbnail must belong to the exact video');
  assert.equal(await page.locator('iframe').count(),0,'Search renders results without loading a player');
  assert.equal(youtubeFrameRequests,0);
  const playFirst = typedYoutube.getByRole('button',{name:/Play in Chat · Video title/});
  const embedRequest = page.waitForRequest('https://www.youtube.com/embed/**');
  await playFirst.click();
  const embed = await embedRequest;
  const frame = page.locator('iframe.vp3-youtube-frame');
  await frame.waitFor();
  assert.match(await frame.getAttribute('src'),new RegExp('/embed/'+youtubeIds[0]+'[?]'));
  assert.equal(await frame.getAttribute('referrerpolicy'),'strict-origin-when-cross-origin');
  assert.equal(await playFirst.getAttribute('aria-expanded'),'true');
  await page.waitForFunction(() => Boolean(window.youtubeFixture));
  assert.equal(playedInVp3.length,0,'Loading a player is not playback');
  const playbackRecorded = page.waitForResponse(response => response.url().endsWith('/api/youtube-playback'));
  await page.evaluate(() => {window.youtubeFixture.change(3); window.youtubeFixture.change(1); window.youtubeFixture.change(1);});
  await playbackRecorded;
  assert.equal(playedInVp3.length,1,'Repeated playing events for one player are recorded once');
  assert.equal(embed.headers().referer,'http://chat.test/','The iframe should override the app document policy with the site origin');
  await page.setViewportSize({width:320,height:800});
  const frameBox = await frame.boundingBox();
  assert.ok(frameBox.width >= 200 && frameBox.height >= 200,'The mobile embedded viewport keeps YouTube minimum dimensions');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth + 1),'Mobile video cannot create horizontal overflow');
  const playSecond = typedYoutube.getByRole('button',{name:'Play in Chat · Second video'});
  await playSecond.click();
  assert.equal(await frame.count(),1,'Selecting another video replaces the first iframe');
  assert.match(await frame.getAttribute('src'),new RegExp('/embed/'+youtubeIds[1]+'[?]'));
  assert.equal(await playFirst.getAttribute('aria-expanded'),'false');
  assert.equal(await typedYoutube.getByRole('link',{name:'Open on YouTube'}).nth(1).getAttribute('href'),'https://www.youtube.com/watch?v='+youtubeIds[1]);
  await typedYoutube.getByRole('button',{name:'Close player'}).click();
  assert.equal(await frame.count(),0);
  assert.equal(await playSecond.evaluate(button=>document.activeElement===button),true,'Closing returns focus to the selected video');

  await page.setViewportSize({width:1280,height:800});
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(()=>window.recognizers.some(item=>item.active));
  await speak(youtubeCommands[1]);
  const spokenYoutube = page.getByRole('region',{name:'YouTube search results'}).filter({hasText:'Spoken video results'});
  await spokenYoutube.waitFor();
  assert.equal(streams().at(-1).input_mode,'voice');
  assert.equal(await frame.count(),0,'A spoken search waits for a video selection');
  await spokenYoutube.getByRole('button',{name:'Play in Chat · Second video'}).click();
  await frame.waitFor();
  await page.waitForFunction(() => window.youtubeFixture?.frame === document.querySelector('iframe.vp3-youtube-frame') && window.youtubeFixture.state === -1);
  await page.evaluate(() => window.youtubeFixture.change(1));
  await page.waitForFunction(()=>window.recognizers.some(item=>item.active));
  await speak('Pause YouTube');
  await page.waitForFunction(()=>window.youtubeFixture?.state === 2);
  await page.waitForFunction(()=>window.recognizers.some(item=>item.active));
  await speak('Stop playing YouTube');
  await frame.waitFor({state:'detached'});
  await page.waitForFunction(()=>window.recognizers.some(item=>item.active));
  assert.equal(await page.evaluate(() => VP3_CHAT_YOUTUBE_V1.command('What was that song I played earlier?')), 'recent');
  const historyVoiceStreams = streams().length;
  await speak("Let's begin in the show What have I listened to on YouTube");
  const played = page.getByRole('region',{name:'Played in VP3'});
  await played.waitFor();
  assert.equal(streams().length, historyVoiceStreams, 'Conversational YouTube history uses the private playback reader instead of model streaming');
  assert.equal(await played.locator('.vp3-youtube-title').textContent(),youtubeTitle);
  assert.equal(playedInVp3.length,1,'A Made for Kids player never creates a history entry');
  await page.evaluate(() => window.dispatchEvent(new Event('vp3:participant-selection-changed')));
  await played.waitFor({state:'detached'});
  await page.evaluate(()=>window.VP3ConversationControls.stop());
  await spokenYoutube.getByRole('button',{name:'Play in Chat · Second video'}).click();
  await frame.waitFor();
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(43));
  assert.equal(await frame.count(),0,'Switching conversations unloads the player');
  messages.set(42,[
    {id:201,role:'assistant',message:'Saved YouTube results',context_json:JSON.stringify({youtube_results:youtubeResult('Saved video results')})},
    {id:202,role:'assistant',message:'Expired YouTube results',context_json:JSON.stringify({youtube_results:{...youtubeResult('Old video results'),expires_at:1}})},
    {id:203,role:'user',message:'User-provided metadata',context_json:JSON.stringify({youtube_results:youtubeResult('Fake video results')})},
  ]);
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  const restoredYoutube = page.getByRole('region',{name:'YouTube search results'});
  assert.equal(await restoredYoutube.count(),1,'History displays only fresh assistant results');
  assert.match(await restoredYoutube.innerText(),/Saved video results/);
  assert.equal(await frame.count(),0,'Restoring a conversation does not resume playback');
  await boot(true,{reload:true});
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  const historyTypedSends = sends().length;
  await page.locator('#chatInput').fill('What have I listened to on YouTube?');
  await page.locator('#sendChatButton').click();
  await played.waitFor();
  assert.equal(sends().length, historyTypedSends, 'Typed YouTube history avoids unrelated model dispatch');
  assert.equal(await played.locator('.vp3-youtube-title').textContent(),youtubeTitle);
  await played.getByRole('button',{name:'Remove from history'}).click();
  await played.getByRole('button',{name:'Remove from history'}).waitFor({state:'detached'});
  assert.equal(playedInVp3.length,0,'Removal updates history and the rendered card');
  console.log('PASS verified YouTube playback, voice pause/stop, private history after reload and removal');
  await page.locator('#chatInput').fill('/youtube picks');
  await page.locator('#sendChatButton').click();
  const picks = page.getByRole('region',{name:'YouTube search results'}).filter({hasText:'mellow music'});
  await picks.waitFor();
  await picks.getByRole('button',{name:'Save this music taste'}).click();
  await picks.getByRole('button',{name:'Music taste saved'}).waitFor();
  await picks.getByRole('button',{name:/Play in Chat · Video title/}).click();
  await page.waitForFunction(() => window.youtubeFixture?.frame === document.querySelector('iframe.vp3-youtube-frame'));
  await page.evaluate(() => window.youtubeFixture.change(0));
  assert.equal(youtubeOfferRequests,0,'A track ending cannot offer picks while Initiative is off');
  await page.evaluate(() => {
    window.VP3_COGNITIVE_PRESENTATION={allowsMusicOffer:()=>true};
    window.youtubeFixture.change(0);
  });
  await picks.getByRole('button',{name:'Snooze for a day'}).click();
  await picks.getByRole('button',{name:'Snooze for a day'}).waitFor({state:'detached'});
  assert.equal(youtubeOfferRequests,1);
  console.log('PASS explicit music picks, save taste, Initiative gate and snooze');
  const framesBeforeDraft = youtubeFrameRequests;
  await page.locator('#chatInput').fill('Create a YouTube playlist of quiet jazz');
  await page.locator('#sendChatButton').click();
  const playlist = page.getByRole('region',{name:'YouTube playlist draft'});
  await playlist.waitFor();
  assert.equal(await playlist.getByRole('button',{name:/Play in Chat/}).count(),2);
  assert.equal(youtubeFrameRequests,framesBeforeDraft,'A playable playlist draft waits for a selected video');
  console.log('PASS playable YouTube playlist draft is identified in Chat and waits for selection');

  await page.locator('#chatInput').fill(youtubeRecallCommand);
  await page.locator('#sendChatButton').click();
  const recalled = page.getByRole('region',{name:'YouTube playlist draft'}).filter({hasText:'A playlist already returned in this chat.'});
  await recalled.waitFor();
  const youtubeActionRequest = action => page.waitForRequest(request => request.url().endsWith('/api/youtube-playback')
    && new URLSearchParams(request.postData()).get('action') === action);
  const savedTaste = youtubeActionRequest('save_taste');
  await recalled.getByRole('button',{name:'Save this music taste'}).click();
  assert.equal(new URLSearchParams((await savedTaste).postData()).get('message_id'),String(youtubeRecallSource));
  await recalled.getByRole('button',{name:'Music taste saved'}).waitFor();

  messages.set(42,[{id:204,role:'assistant',message:'Here is that playlist',context_json:JSON.stringify({youtube_results:youtubeRecallResult()})}]);
  await boot(true,{reload:true});
  await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.openConversation(42));
  await recalled.waitFor();
  assert.equal(await frame.count(),0,'Reopening a recalled playlist waits for a user selection');
  await recalled.getByRole('button',{name:/Play in Chat · Video title/}).click();
  await page.waitForFunction(() => window.youtubeFixture?.frame === document.querySelector('iframe.vp3-youtube-frame'));
  const recordedRecall = youtubeActionRequest('record');
  await page.evaluate(() => window.youtubeFixture.change(1));
  assert.equal(new URLSearchParams((await recordedRecall).postData()).get('message_id'),String(youtubeRecallSource));
  await recalled.getByRole('button',{name:'Close player'}).click();
  console.log('PASS recalled playlist uses the original YouTube result for taste and restored playback');

  messages.set(42,[]);
  console.log('PASS typed and spoken YouTube search results, safe mobile inline playback, switch/close and history expiry');

  const watchPage = await browser.newPage();
  const watchReports = [];
  await watchPage.route('http://watch.test/**', route => route.fulfill(route.request().url().endsWith('/')
    ? {contentType:'text/html',body:'<article data-chat-message-id="3201"><div class="message-text">YouTube result</div></article>'}
    : {contentType:'image/png',body:youtubeLogo}));
  await watchPage.route('https://i.ytimg.com/**', route => route.fulfill({contentType:'image/png',body:youtubeLogo}));
  await watchPage.route('https://www.youtube.com/embed/**', route => route.fulfill({contentType:'text/html',body:'<title>Watch fixture</title>'}));
  await watchPage.route('https://www.youtube.com/iframe_api', route => route.fulfill({contentType:'text/javascript',body:youtubeApi}));
  await watchPage.route('http://watch.test/playback', route => {
    watchReports.push(Object.fromEntries(new URLSearchParams(route.request().postData())));
    return route.fulfill({json:{ok:true,recorded:true}});
  });
  await watchPage.clock.install({time:new Date('2026-01-01T00:00:00Z')});
  await watchPage.clock.pauseAt(new Date('2026-01-01T00:00:10Z'));
  await watchPage.goto('http://watch.test/');
  await watchPage.evaluate(() => {
    let playCounter = 0;
    Object.defineProperty(window.crypto,'randomUUID',{value:()=> '44444444-4444-4444-8444-'+String(++playCounter).padStart(12,'0')});
    window.VP3_YOUTUBE_PLAYBACK_V1 = {endpoint:'/playback',csrf:'fixture',captureKey:'fixture-key',watchCapture:true};
    window.watchPlayerReady = new Promise(resolve=>{window.watchFixtureReady=resolve;});
    window.firstWatchRecorded = new Promise(resolve=>window.addEventListener('vp3:youtube-history-changed',resolve,{once:true}));
  });
  await watchPage.addScriptTag({content:await source('chat-youtube-v1.js')});
  await watchPage.evaluate(result => window.VP3_CHAT_YOUTUBE_V1.attach(document.querySelector('article'),result),youtubeResult('watch fixture'));
  await watchPage.getByRole('button',{name:/Play in Chat · Video title/}).evaluate(button=>button.click());
  await watchPage.evaluate(async () => {
    await window.watchPlayerReady;
    window.youtubeFixture.change(1);
    await window.firstWatchRecorded;
  });
  const advanceWatch = async position => {
    await watchPage.evaluate(position => {window.youtubeFixture.position=position;},position);
    await watchPage.clock.fastForward(4000);
  };
  const waitForWatch = action => watchPage.waitForResponse(response => response.url()==='http://watch.test/playback'
    && new URLSearchParams(response.request().postData()).get('action')===action);
  await advanceWatch(4);
  await advanceWatch(100);
  let watchSaved = waitForWatch('watch');
  await watchPage.evaluate(() => window.youtubeFixture.change(2));
  await watchSaved;
  assert.equal(watchReports[1].watch_seconds,'4','A seek does not add watch time, and Pause flushes the watched interval');
  await watchPage.clock.fastForward(60000);
  assert.equal(watchReports.length,2,'Paused time adds no watch evidence');
  await watchPage.evaluate(() => window.youtubeFixture.change(1));
  await advanceWatch(104);
  watchSaved = waitForWatch('watch');
  await watchPage.evaluate(() => window.youtubeFixture.change(0));
  await watchSaved;
  assert.equal(watchReports[2].watch_seconds,'8','Resuming accumulates visible time on the same receipt');
  assert.equal(watchReports[2].play_id,watchReports[0].play_id);
  assert.equal(watchReports[2].message_id,'3201');
  const replaySaved = waitForWatch('record');
  await watchPage.evaluate(async () => {
    const recorded = new Promise(resolve=>window.addEventListener('vp3:youtube-history-changed',resolve,{once:true}));
    window.youtubeFixture.position=0;
    window.youtubeFixture.change(1);
    await recorded;
  });
  await replaySaved;
  assert.notEqual(watchReports[3].play_id,watchReports[0].play_id,'Replaying a finished video starts a distinct watch session');
  watchSaved = waitForWatch('watch');
  for (const position of [4,8,12]) await advanceWatch(position);
  await watchSaved;
  assert.equal(watchReports[4].watch_seconds,'12','Ongoing playback sends a bounded cumulative report before the player closes');
  await watchPage.evaluate(id => {window.youtubeFixture.videoId=id;},youtubeIds[1]);
  await advanceWatch(16);
  await watchPage.evaluate(() => window.youtubeFixture.change(2));
  assert.equal(watchReports.length,5,'An unrelated video playing in the iframe does not increase the selected video’s watch time');
  await watchPage.close();
  console.log('PASS visible advancing YouTube watch time, seek/pause exclusion, and distinct replay receipt');

  await boot();
  await page.evaluate(()=>{
    window.VP3_ORB_CONFIG={ownerKey:'1',chatUrl:'/chat.php',chatEndpoint:'/api/chat-v236.php',csrf:'fixture'};
    window.StonefellowPremiumVoiceV122=()=>({stop(){}});
    window.STONEFELLOW_NOTIFICATION_CENTER={cancelSpeech(){}};
    window.popupThread=document.getElementById('chatThread');window.popupInput=document.getElementById('chatInput');
    window.popupConversation=window.STONEFELLOW_CHAT_CONTINUITY.conversationId();
  });
  await page.addStyleTag({content:await source('agent-orb.css')});
  for(const name of ['agent-eyes-core.js','agent-orb-adapter.js','agent-orb.js'])await page.addScriptTag({content:await source(name)});
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.locator('#chatInput').fill('Preserve this popup draft');
  const popupSends=sends().length;
  await page.locator('.vp3-orb-ball').click();
  await page.locator('#vp3AgentChatPopup').waitFor({state:'visible'});
  assert.equal(await page.evaluate(()=>popupThread===document.getElementById('chatThread')&&popupInput===document.getElementById('chatInput')&&popupConversation===STONEFELLOW_CHAT_CONTINUITY.conversationId()),true);
  assert.equal(await page.locator('iframe').count(),0);
  assert.ok((await page.locator('#chatForm').boundingBox()).y>600,'The live composer must remain in the footer while Chat is open');
  assert.equal(await page.locator('#chatInput').inputValue(),'Preserve this popup draft');
  assert.equal(await page.evaluate(()=>window.recognizers.length),0,'Opening Chat must not start voice capture');
  await page.locator('#sendChatButton').click();
  await page.waitForFunction(()=>document.querySelector('#vp3AgentChatPopup #chatThread')?.innerText.includes('I heard you.'));
  assert.equal(sends().length,popupSends+1,'Popup must use the one canonical Chat send');
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(()=>window.recognizers.some(r=>r.active));
  await page.getByRole('button',{name:'Close Agent Chat',exact:true}).click();
  assert.equal(await page.locator('.chat-main > #chatThread').count(),1);
  assert.equal(await page.evaluate(()=>window.recognizers.filter(r=>r.active).length),1,'Closing the popup must preserve the current voice session');
  await page.locator('.vp3-orb-root').hover();await page.locator('[data-orb-stop]').click();
  await page.waitForFunction(()=>!window.recognizers.some(r=>r.active));
  console.log('PASS actual Cloud popup reuses canonical Chat, preserves draft/context, sends once, and keeps one voice session with working Stop');
  await boot();
  await page.evaluate(()=>localStorage.setItem('stonefellow:voice-mode:1','0'));
  await page.clock.install();
  assert.equal(await page.evaluate(()=>VP3ConversationControls.responseWindow()),true);
  await page.waitForFunction(()=>window.recognizers.some(r=>r.active));
  assert.equal(await page.evaluate(()=>localStorage.getItem('stonefellow:voice-mode:1')),'0','Temporary listening must not persist continuous listening');
  await page.clock.runFor(16000);
  assert.equal(await page.evaluate(()=>VP3ConversationControls.isEnabled()),false);
  assert.equal(await page.evaluate(()=>window.recognizers.some(r=>r.active)),false);
  assert.equal(await page.evaluate(()=>localStorage.getItem('stonefellow:voice-mode:1')),'0');
  console.log('PASS response window expires after 15 seconds, releases recognition and preserves saved listening preference');
  await page.evaluate(()=>VP3ConversationControls.listen());
  await page.waitForFunction(()=>window.recognizers.some(r=>r.active));
  await page.evaluate(()=>VP3ConversationControls.responseWindow());
  await page.clock.runFor(16000);
  assert.equal(await page.evaluate(()=>VP3ConversationControls.isEnabled()),true,'Existing continuous listening must survive a response window');
  await page.evaluate(()=>VP3ConversationControls.stop());
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-voice',{detail:{enabled:false}})));
  assert.equal(await page.evaluate(()=>VP3ConversationControls.responseWindow()),false);
  console.log('PASS response window preserves continuous listening and respects Agent Voice off');
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('stonefellow:agent-voice',{detail:{enabled:true}})));
  const responseSends=sends().length;
  await page.evaluate(()=>VP3ConversationControls.responseWindow());
  await page.waitForFunction(()=>window.recognizers.some(r=>r.active));
  await speak('My name is Dave');
  await page.clock.runFor(2200);
  await page.waitForFunction(()=>document.querySelector('#chatThread').innerText.includes('I heard you.'));
  await page.clock.runFor(1000);
  assert.equal(sends().length,responseSends+1,'A prompted name must reach canonical Chat exactly once');
  assert.equal(await page.evaluate(()=>VP3ConversationControls.isEnabled()),false);
  assert.equal(await page.evaluate(()=>window.recognizers.some(r=>r.active)),false);
  console.log('PASS a prompted name is submitted once, its answer completes and temporary listening returns off');

  await boot();
  await page.evaluate(()=>{window.sharedScreen={contract:'vp3.screen-observation.v1',owner_key:'1',captured_at:new Date().toISOString(),surface:'window',summary:'A product comparison is visible',visible_text:'Product A',site_hint:'Example store',page_title:'Comparison'};window.VP3AgentScreenShare={context:()=>window.sharedScreen};});
  const typedScreenCount=sends().length;await page.locator('#chatInput').fill('What do you think about this?');await page.locator('#chatForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>document.querySelector('#chatInput').disabled===false);
  assert.equal(sends().length,typedScreenCount+1);assert.equal(sends().at(-1).agent_context.screen_observation.summary,'A product comparison is visible');
  await page.getByRole('button',{name:'Start voice conversation'}).click();await page.waitForFunction(()=>recognizers.some(r=>r.active));
  await speak('Describe what I am showing you');await page.waitForFunction(()=>document.querySelector('#chatThread').innerText.includes('I heard you.'));
  await page.waitForTimeout(2100);assert.equal(sends().length,typedScreenCount+2);assert.equal(sends().at(-1).message,'Describe what I am showing you');assert.equal(sends().at(-1).agent_context.screen_observation.page_title,'Comparison');
  await page.evaluate(()=>{VP3ConversationControls.stop();window.sharedScreen=null;});
  await page.locator('#chatInput').fill('And now?');await page.locator('#chatForm').evaluate(form=>form.requestSubmit());await page.waitForFunction(()=>document.querySelector('#chatInput').disabled===false);
  assert.equal(sends().at(-1).agent_context?.screen_observation??null,null);
  console.log('PASS typed and spoken canonical Chat attach current screen context; stopped sharing attaches none');

  await page.evaluate(()=>{
    const current={contract:'vp3.screen-observation.v1',owner_key:'1',captured_at:new Date().toISOString(),surface:'browser',summary:'Selected share'};
    window.VP3AgentScreenShare={
      context:()=>current,
      contextForPrompt:text=>({screen_observations:text.includes('Tab 2')?[
        {...current,source_index:2,summary:'Visual evidence from the second share'},
        {...current,source_index:1,summary:'',tab_audio:{text:'Speech from the first share'}},
      ]:text.includes('Tab "Movie"')?[{...current,source_index:1,source_alias:'Movie'}]:[]}),
    };
  });
  await page.locator('#chatInput').fill('Compare Tab 2 to Tab 1');await page.locator('#chatForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>document.querySelector('#chatInput').disabled===false);
  assert.deepEqual(sends().at(-1).agent_context.screen_observations.map(o=>o.source_index),[2,1]);
  assert.equal('screen_observation' in sends().at(-1).agent_context,false);
  await page.getByRole('button',{name:'Start voice conversation'}).click();await page.waitForFunction(()=>recognizers.some(r=>r.active));
  await speak('Compare Tab 2 with what they said on Tab 1');
  await page.waitForTimeout(2100);
  assert.equal(sends().at(-1).message,'Compare Tab 2 with what they said on Tab 1');
  assert.equal(sends().at(-1).input_mode,'voice');
  assert.deepEqual(sends().at(-1).agent_context.screen_observations.map(o=>[o.source_index,o.summary,o.tab_audio?.text]),[
    [2,'Visual evidence from the second share',undefined],[1,'','Speech from the first share'],
  ]);
  assert.equal('screen_observation' in sends().at(-1).agent_context,false);
  await page.evaluate(()=>VP3ConversationControls.stop());
  await page.locator('#chatInput').fill('What is on Tab "Movie"?');await page.locator('#chatForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>document.querySelector('#chatInput').disabled===false);
  assert.deepEqual(sends().at(-1).agent_context.screen_observations.map(o=>[o.source_index,o.source_alias]),[[1,'Movie']]);
  await page.locator('#chatInput').fill('What is on Tab 3?');await page.locator('#chatForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>document.querySelector('#chatInput').disabled===false);
  assert.deepEqual(sends().at(-1).agent_context.screen_observations,[]);
  assert.equal('screen_observation' in sends().at(-1).agent_context,false);
  console.log('PASS typed and spoken Chat preserve named share evidence across context refresh without selected-share fallback');

  await boot();
  await page.evaluate(()=>{
    window.VP3_ORB_ADAPTER={ownerKey:'1',screenRequest:()=>{throw Error('Voice setup must not capture a screen');}};
    const panel=document.createElement('section');
    panel.className='vp3-eyes-panel';panel.innerHTML='<div class="vp3-eyes-content"></div>';
    document.body.append(panel);
  });
  await page.addScriptTag({content:await source('agent-screen-share.js')});
  const setupName=page.locator('[data-screen-layout-name]');
  const sessionTitle=page.locator('[data-screen-session-title]');
  for(const [name,title] of [['Studio','Studio sources'],['Research','Research sources']]){
    await setupName.fill(name);
    await sessionTitle.fill(title);
    await page.locator('[data-screen-layout-save]').click();
  }
  await sessionTitle.fill('Unsaved sources');
  const setupSends=sends().length;
  const setupRoutes=calls.filter(call=>call.action==='task.route').length;
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(()=>recognizers.some(recognizer=>recognizer.active));
  await speak('Load tab setup one');
  await page.clock.runFor(2400);
  assert.equal(await sessionTitle.inputValue(),'Studio sources');
  await page.waitForFunction(()=>recognizers.some(recognizer=>recognizer.active));
  await speak('Load tab setup Research');
  await page.clock.runFor(2400);
  assert.equal(await sessionTitle.inputValue(),'Research sources');
  await page.waitForFunction(()=>recognizers.some(recognizer=>recognizer.active));
  await speak('Load tab setup 99');
  await page.clock.runFor(2400);
  assert.equal(await sessionTitle.inputValue(),'Research sources');
  assert.match(await page.locator('[data-screen-layout-status]').innerText(),/not found/i);
  assert.equal(sends().length,setupSends,'Setup commands must not enter Chat');
  assert.equal(calls.filter(call=>call.action==='task.route').length,setupRoutes);
  await page.waitForFunction(()=>recognizers.some(recognizer=>recognizer.active));
  await speak('What does load tab setup one do?');
  await page.clock.runFor(2400);
  await page.waitForFunction(()=>document.querySelector('#chatThread').innerText.includes('I heard you.'));
  assert.equal(sends().length,setupSends+1);
  assert.equal(sends().at(-1).message,'What does load tab setup one do?');
  await page.evaluate(()=>VP3ConversationControls.stop());
  console.log('PASS finalized voice loads named Agent Eyes setups locally and ordinary questions still reach Chat');

  await boot();
  const reminderCount=sends().length;
  await page.locator('#chatInput').fill('Remind me to stretch tomorrow at 8 AM');await page.locator('#chatForm').evaluate(form=>form.requestSubmit());await page.waitForFunction(()=>document.querySelector('#chatInput').disabled===false);
  const typedReminder=sends().at(-1);assert.equal(sends().length,reminderCount+1);assert.match(typedReminder.reminder_request_id,/^[a-f0-9-]{36}$/);assert.equal(typedReminder.reminder_timezone,await page.evaluate(()=>Intl.DateTimeFormat().resolvedOptions().timeZone));
  await page.getByRole('button',{name:'Start voice conversation'}).click();await page.waitForFunction(()=>recognizers.some(r=>r.active));
  await speak('Snooze that reminder for ten minutes');await page.waitForTimeout(2100);
  const voiceReminder=sends().at(-1);assert.equal(voiceReminder.input_mode,'voice');assert.equal(voiceReminder.message,'Snooze that reminder for ten minutes');assert.notEqual(voiceReminder.reminder_request_id,typedReminder.reminder_request_id);assert.equal(voiceReminder.agent_context.timezone,typedReminder.reminder_timezone);
  await page.evaluate(()=>VP3ConversationControls.stop());
  console.log('PASS typed and spoken reminders share canonical Chat, distinct mutation references and browser timezone');

  // One uninterrupted page session: reads, general conversation and failed turns.
  await boot();
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.locator('#chatInput').fill('');
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  const mixedStart=sends().length;
  for(let turn=0;turn<20;turn++){
    await page.waitForFunction(()=>window.recognizers.some(r=>r.active)&&!document.querySelector('#chatInput').disabled);
    if(turn===4){
      for(let n=0;n<7;n++){
        const delay=await page.evaluate(n=>{const r=recognizers.findLast(r=>r.active);r.active=false;r.onerror?.({error:n%2?'network':'aborted'});r.onend?.();return STONEFELLOW_CHAT_VOICE.speechRetryDelayMs;},n);
        assert.equal(await page.locator('#chatVoiceButton').getAttribute('aria-pressed'),'true');
        assert.equal(await page.locator('#chatVoiceButton').getAttribute('data-agent-state'),n===0?'starting':'reconnecting');
        await page.clock.runFor(delay);
        await page.waitForFunction(()=>window.recognizers.some(r=>r.active));
      }
      assert.equal(await page.evaluate(()=>VP3ConversationControls.isEnabled()),true,'Seven transient browser interruptions recover with bounded backoff without a reload');
    }
    failSend=turn===6||turn===12;
    const text=['What was on my reminder list','Do I have any events on my calendar','Can we talk about pizza','What can you access'][turn%4]+' turn '+turn;
    await page.evaluate(text=>{const r=recognizers.findLast(r=>r.active);const f=[{transcript:text,confidence:.98}];f.isFinal=true;const e={resultIndex:0,results:[f]};r.onresult(e);r.onresult(e);},text);
    await page.clock.runFor(2300);
    await page.waitForFunction(()=>!document.querySelector('#chatInput').disabled&&window.STONEFELLOW_CHAT_CONTINUITY.isBusy()===false);
    assert.equal(sends().length,mixedStart+turn+1,'Every turn is submitted once, including repeated cumulative final events');
    assert.equal(sends().at(-1).message,text,'A failed draft or previous turn is never prefixed to new speech');
  }
  failSend=false;
  await page.evaluate(()=>VP3ConversationControls.stop());
  console.log('PASS 20 consecutive mixed voice turns, seven transient speech failures, two provider failures, cumulative final deduplication and no draft replay');

  await page.evaluate(()=>VP3ConversationControls.listen());await page.waitForFunction(()=>recognizers.some(r=>r.active));
  const beforeOffline=sends().length;
  await page.evaluate(()=>{Object.defineProperty(navigator,'onLine',{configurable:true,value:false});dispatchEvent(new Event('offline'));});
  await page.clock.runFor(1000);
  assert.equal(await page.evaluate(()=>recognizers.some(r=>r.active)),false,'Offline backoff releases recognition instead of retrying immediately');
  await page.evaluate(()=>{Object.defineProperty(navigator,'onLine',{configurable:true,value:true});dispatchEvent(new Event('online'));});
  await page.clock.runFor(200);
  assert.equal(await page.evaluate(()=>recognizers.some(r=>r.active)),true,'Network return resumes the enabled session without a reload');
  await page.evaluate(()=>VP3ConversationControls.stop());
  await page.evaluate(()=>{dispatchEvent(new Event('offline'));dispatchEvent(new Event('online'));});
  await page.clock.runFor(31000);
  assert.equal(await page.evaluate(()=>recognizers.some(r=>r.active)),false,'Network events cannot reopen a microphone after Stop');
  assert.equal(sends().length,beforeOffline,'Speech reconnect and online events never replay a saved Chat turn');
  console.log('PASS offline/back-online recovery and permanent Stop without background capture or request replay');

  // The optional analyser used to hold native startup behind getUserMedia.
  const monitorStartup=await page.evaluate(()=>{
    window.savedMediaDevices=Object.getOwnPropertyDescriptor(navigator,'mediaDevices');
    // chat.test is HTTP: provide the controlled monitor API explicitly.
    Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{
      getUserMedia:()=>new Promise(resolve=>{window.resolveDelayedMonitor=resolve;})
    }});
    VP3ConversationControls.listen();
    return recognizers.some(r=>r.active);
  });
  assert.equal(monitorStartup,true,'Native recognition starts in the explicit enable call with a pending monitor');
  await page.clock.runFor(15000);
  assert.equal(await page.evaluate(()=>VP3ConversationControls.state().state),'listening','An unresolved monitor cannot hang main listening');
  const lateMonitor=await page.evaluate(async()=>{
    VP3ConversationControls.stop();
    const track={readyState:'live',stop(){this.readyState='ended';},addEventListener(){}};
    window.resolveDelayedMonitor({getTracks:()=>[track],getAudioTracks:()=>[track]});
    for(let n=0;n<8;n++)await Promise.resolve();
    if(window.savedMediaDevices)Object.defineProperty(navigator,'mediaDevices',window.savedMediaDevices);
    else delete navigator.mediaDevices;
    return {ended:track.readyState==='ended',active:recognizers.some(r=>r.active)};
  });
  assert.deepEqual(lateMonitor,{ended:true,active:false},'Stop fences a late monitor stream without restarting native capture');
  console.log('PASS immediate native startup with a stalled optional monitor and safe late-stream cleanup');


  await boot();
  await page.getByRole('button',{name:'Chat tools',exact:true}).click();
  await page.getByLabel('Work mode').selectOption('chat');
  await page.getByRole('button',{name:'Close chat tools'}).click();
  await page.locator('#chatInput').fill('');
  await page.evaluate(()=>{window.VP3VoiceGuard={check:async()=>({allowed:true}),takeContext(){throw Error('Fixture context preparation failed');}};});
  await page.getByRole('button',{name:'Start voice conversation'}).click();
  await page.waitForFunction(()=>window.recognizers.some(r=>r.active));
  const prepareStart=sends().length;
  await speak('Check my reminder list after this context failure');
  await page.clock.runFor(2300);
  await page.waitForFunction(()=>!document.querySelector('#chatInput').disabled&&window.recognizers.some(r=>r.active));
  assert.equal(sends().length,prepareStart,'Preparation failure never reaches or retries the action endpoint');
  await page.evaluate(()=>{delete window.VP3VoiceGuard;});
  await speak('Talk about pizza after recovery');
  await page.clock.runFor(2300);
  await page.waitForFunction(()=>!document.querySelector('#chatInput').disabled&&window.STONEFELLOW_CHAT_CONTINUITY.isBusy()===false);
  assert.equal(sends().length,prepareStart+1);
  assert.equal(sends().at(-1).message,'Talk about pizza after recovery');
  await page.evaluate(()=>VP3ConversationControls.stop());
  console.log('PASS voice preparation errors release the pending turn and the next request works without reload or replay');

  await page.evaluate(()=>{window.VP3_ORB_ADAPTER={ownerKey:'correction-test',loadEyesProfiles:async()=>[],recordEyes:async()=>{}};});
  await page.addScriptTag({content:await source('participant-recovery-v1.js')});
  await page.addScriptTag({content:await source('agent-participant-continuity.js')});
  await page.evaluate(()=>{window.spoken=[];VP3ConversationControls.listen();});
  await page.waitForFunction(()=>recognizers.some(r=>r.active));
  let releaseParticipantSend;sendGate=new Promise(resolve=>{releaseParticipantSend=resolve;});
  const participantSendStart=sends().length;
  await speak('Show updates for the previous participant');await page.clock.runFor(2300);
  await page.waitForFunction(()=>document.querySelector('#chatInput').disabled);
  for(let i=0;i<100&&sends().length<participantSendStart+1;i++)await page.waitForTimeout(20);
  assert.equal(sends().length,participantSendStart+1);
  await page.evaluate(()=>{document.getElementById('chatInput').value="That's not me";document.getElementById('chatForm').requestSubmit();});
  assert.match(await page.locator('.vp3-recovery-question').innerText(),/Show updates for the previous participant/);
  assert.equal(sends().length,participantSendStart+1,'Correction never dispatches a second Chat request');
  releaseParticipantSend();sendGate=null;await page.clock.runFor(1200);
  await page.waitForFunction(()=>!document.querySelector('#chatInput').disabled);
  assert.equal(await page.evaluate(()=>window.spoken.length),0,'A previous participant response cannot speak after the participant changes');
  assert.equal(await page.evaluate(()=>VP3ConversationControls.isEnabled()),true,'Participant change keeps the listening preference enabled');
  await page.waitForFunction(()=>recognizers.some(r=>r.active));
  await speak("That's not me");await page.clock.runFor(2300);
  assert.equal(sends().length,participantSendStart+1,'Spoken correction also stays local');
  assert.match(await page.locator('.vp3-recovery-question').innerText(),/Show updates for the previous participant/);
  await page.evaluate(()=>VP3ConversationControls.stop());
  console.log('PASS typed and spoken correction preserve the question without replay and keep listening');

  await page.evaluate(()=>{window.STONEFELLOW_TRANSCRIPTION_CANVAS={selection:()=>({session_id:21,view:'home'})};});
  await page.locator('#chatInput').fill('Read the selected transcript');
  await page.locator('#chatForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>!document.querySelector('#chatInput').disabled);
  assert.equal(sends().at(-1).agent_context.transcript_session_id,21,'Typed Chat carries the current transcript selection');
  await page.evaluate(()=>{window.STONEFELLOW_TRANSCRIPTION_CANVAS={selection:()=>null};});
  await page.locator('#chatInput').fill('Talk about pizza with the panel closed');
  await page.locator('#chatForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>!document.querySelector('#chatInput').disabled);
  assert.equal(sends().at(-1).agent_context.transcript_session_id,0,'Closing the transcript panel drops the browser selection hint');
  console.log('PASS transcript selection follows the active panel and clears when closed');

  await page.evaluate(()=>{window.STONEFELLOW_CHAT.canStemStudio=true;window.STONEFELLOW_CHAT.stemStudioBase='/admin/stems.php';window.VP3ConversationControls={isEnabled:()=>true};});
  await page.locator('#chatInput').fill('Show Studio handoff link');await page.locator('#chatForm').evaluate(form=>form.requestSubmit());await page.waitForFunction(()=>!document.querySelector('#chatInput').disabled);
  const studioHref=await page.locator('a.chat-stem-studio').last().getAttribute('href');const studioTarget=new URL(studioHref,'http://chat.test/');
  assert.equal(studioTarget.searchParams.get('track'),'9');assert.equal(studioTarget.searchParams.get('conversation_id'),String(await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY.conversationId())));assert.equal(studioTarget.searchParams.get('voice'),'1');assert.ok(studioTarget.searchParams.has('return'));
  console.log('PASS Studio handoff link retains the active conversation, listening state and return destination');

  recentPlayback=[{id:9,title:'Recently played <img>',album:'Studio',audio:'/media.php?track=9&type=audio',cover:'/cover.png',detail:'/track.php?id=9',last_played_at:'2026-11-02T12:00:00+00:00',last_position_seconds:12}];
  await page.evaluate(()=>{STONEFELLOW_CHAT.libraryEndpoint='/api/player-library-v76.php';const s=document.createElement('section');s.id='playerRecent';s.innerHTML='<header><small>0 recent</small></header><div class="chat-player-recent-grid"></div>';document.body.append(s);window.dispatchEvent(new Event('vp3:playback-history-changed'));});
  await page.clock.runFor(500);await page.waitForFunction(()=>document.querySelector('#playerRecent strong')?.textContent==='Recently played <img>');
  assert.equal(await page.locator('#playerRecent .chat-inline-player').count(),1,'Refreshed history initializes the existing audio controls');
  assert.equal(await page.locator('#playerRecent strong img').count(),0);assert.equal(await page.locator('#playerRecent [data-resume-track]').getAttribute('data-resume-position'),'12');
  recentPlayback[0].last_position_seconds=25;await page.evaluate(()=>window.dispatchEvent(new Event('vp3:playback-history-changed')));await page.clock.runFor(500);await page.waitForFunction(()=>document.querySelector('#playerRecent [data-resume-track]')?.dataset.resumePosition==='25');
  assert.equal(await page.locator('#playerRecent header>small').innerText(),'1 recent');
  console.log('PASS saved playback updates Recently Played and resume position without a page reload, with safe text rendering');
  assert.deepEqual(errors, []);
  if (process.env.VP3_CHAT_SCREENSHOT) await page.screenshot({path:process.env.VP3_CHAT_SCREENSHOT});
  console.log('PASS compact desktop/mobile canvas; tools preserve state; actual Chat + voice lease + automatic planner retain delayed voice input, speak once, resume listening, and reject failed/cancelled late routes.');
} catch(error) { console.error('PAGE_ERRORS',errors,'API_CALLS',calls); throw error; } finally { await browser.close(); }
