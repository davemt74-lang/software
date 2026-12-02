import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const repo=new URL('..',import.meta.url),base='https://footer-media.test',video='abcdefghijk',records=new Map(),requests=[],errors=[];
let checks=0,denied=false;
const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const context=await browser.newContext({viewport:{width:1440,height:1000}});
await context.addInitScript(()=>{
  window.VP3ParticipantContinuity={selectedContext:()=>window.participant?{participant_id:9}:null};
  window.YT={PlayerState:{PLAYING:1,PAUSED:2,BUFFERING:3,ENDED:0},Player:class{
    constructor(frame,config){this.events=config.events;this.frame=frame;this.state=-1;const u=new URL(frame.src);this.id=u.pathname.split('/').at(-1);this.position=Number(u.searchParams.get('start')||0);window.yt=this;
      const ready=()=>{this.events.onReady({target:this});if(u.searchParams.get('autoplay')==='1'){if(sessionStorage.getItem('blockAutoplay')){this.state=2;this.events.onAutoplayBlocked();}else this.change(1);}};
      if(sessionStorage.getItem('deferYTReady'))window.finishYTReady=ready;else queueMicrotask(ready);}
    getVideoUrl(){return 'https://www.youtube.com/watch?v='+this.id;}getCurrentTime(){return this.position;}getPlayerState(){return this.state;}getPlaybackRate(){return 1;}
    change(state){this.state=state;this.events.onStateChange({data:state,target:this});}playVideo(){this.change(1);}pauseVideo(){this.change(2);}seekTo(n){this.position=n;}destroy(){this.destroyed=true;}
  }};
  window.VP3PhoneCameraICE={gather:()=>{}};
  window.cameraRequests=[];
  window.VP3PhoneCameraPreview={post:async(endpoint,headers,payload)=>{
    cameraRequests.push({endpoint,headers,payload});return {ok:true,camera:{viewer_id:payload.viewer_id,device_id:payload.device_id,session_id:payload.session_id}};
  },receive:options=>{window.cameraReceiver=options;options.display('live','Live video');return{finish:(state,text)=>{options.display(state,text);options.onEnd();}};}};
  window.VP3PhoneRecordingOwner={bind:()=>()=>{}};
});
await context.route('**/*',async route=>{
  const u=new URL(route.request().url());
  if(u.origin==='https://www.youtube.com')return route.fulfill({contentType:'text/html',body:'<!doctype html><title>Native IFrame transport fixture</title>'});
  if(u.origin!==base)return route.abort();
  if(u.pathname==='/playback'){
    const f=Object.fromEntries(new URLSearchParams(route.request().postData()));requests.push(f);assert.equal(f.csrf_token,'fixture-csrf');
    if(f.action==='dock_source'){
      if(denied)return route.fulfill({status:404,json:{ok:false}});
      const prior=records.get(f.play_id),known=prior&&prior.video_id===f.video_id;
      return route.fulfill({json:{ok:true,source:{owner_user_id:1,source_message_id:101,conversation_id:41,agent_id:7,playlist_id:'',
        video:{video_id:f.video_id,title:'Private workshop',made_for_kids:false},expires_at:Math.floor(Date.now()/1000)+600,
        continuation:{play_id:f.play_id||'',recorded:!!known,watch_seconds:prior?.watch_seconds||0,position_seq:prior?.position_seq||0},
        playback:{captureKey:!f.play_id||known?'fixture-capture':'',watchCapture:false,resumeCapture:true,playlistReady:true}}}});
    }
    if(f.action==='record'){if(!records.has(f.play_id))records.set(f.play_id,{video_id:f.video_id,position_seq:0,watch_seconds:0});return route.fulfill({json:{ok:true,recorded:true}});}
    if(f.action==='position_save'){const r=records.get(f.play_id);if(r&&Number(f.position_seq)>r.position_seq){r.position_seq=Number(f.position_seq);r.position_ms=Number(f.position_ms);}return route.fulfill({json:{ok:true,recorded:!!r}});}
    if(f.action==='position')return route.fulfill({json:{ok:true,resume_ms:null}});
    throw Error('Unexpected native action '+f.action);
  }
  if(u.pathname==='/assets/youtube-logo-v1.png')return route.fulfill({contentType:'image/png',body:await fs.readFile(new URL('.'+u.pathname,repo))});
  if(/\.(js|css)$/.test(u.pathname)){
    try{return route.fulfill({contentType:u.pathname.endsWith('.js')?'application/javascript; charset=utf-8':'text/css; charset=utf-8',body:await fs.readFile(new URL('.'+u.pathname,repo),'utf8')});}
    catch{return route.fulfill({status:404,body:'Missing fixture asset'});}
  }
  const owner=u.searchParams.get('owner')==='2'?2:1,child=u.pathname==='/child';
  return route.fulfill({contentType:'text/html',body:`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;background:#f4f7f6;font:14px system-ui}aside.sidebar{width:230px;height:100vh;border-right:1px solid #ddd}.chat-thread{position:absolute;top:70px;left:260px}.vp3-orb-bar{position:fixed;bottom:24px;left:calc(50% + 115px);transform:translateX(-50%);width:min(760px,calc(100vw - 290px));height:64px;background:white;border:1px solid #bbb;border-radius:14px;display:flex;align-items:center}.vp3-orb-bar textarea{flex:1;min-width:0;height:40px}button{cursor:pointer} @media(max-width:760px){aside.sidebar{display:none}.chat-thread{left:16px}.vp3-orb-bar{left:50%;width:calc(100vw - 24px)}}</style><link rel="stylesheet" href="/footer-media-v1.css"><link rel="stylesheet" href="/chat-youtube-v1.css"></head><body>${child?'':'<aside class="sidebar">VP3 · Existing sidebar</aside><form class="vp3-orb-bar" id="chatForm"><textarea aria-label="Message your Agent"></textarea><button type="button">Send</button></form><section id="vp3PhoneCallBar" class="vp3-phone-callbar" hidden><strong>Call connected</strong><button id="muteCall" type="button" onclick="window.callMuted=!window.callMuted">Mute</button><button id="endCall" type="button" onclick="window.callEnded=true;this.parentElement.hidden=true">Hang up</button></section>'}<section class="chat-thread" id="chatThread" data-view="chat"><article data-chat-message-id="101"><div class="message-text">Watch a workshop</div></article></section><script>window.VP3_FOOTER_MEDIA_V1={owner_id:${owner},csrf:'fixture-csrf',binding:'fixture-binding',youtube_endpoint:'/playback',youtube_script:'/chat-youtube-v1.js',camera_endpoint:'/camera',camera_ice:'/phone-camera-ice-v1.js',camera_receiver:'/phone-camera-receiver-v1.js',camera_recording:'/phone-recording-chat-owner-v1.js'};window.VP3_YOUTUBE_PLAYBACK_V1={ownerId:${owner},endpoint:'/playback',csrf:'fixture-csrf',captureKey:'fixture-capture',resumeCapture:true,playlistReady:true};</script><script src="/footer-media-v1.js" defer></script><script src="/chat-youtube-v1.js" defer></script></body></html>`});
});
const page=await context.newPage();page.setDefaultTimeout(10000);page.on('pageerror',e=>errors.push(e.message));
const load=async(url='/')=>{await page.goto(base+url);await page.waitForFunction(()=>window.VP3_CHAT_YOUTUBE_V1&&window.VP3FooterMediaV1);};
const player=()=>page.waitForFunction(()=>window.yt?.frame.isConnected&&!window.yt.destroyed);
async function attach(){await page.evaluate(()=>document.querySelectorAll('article .vp3-youtube-results').forEach(e=>e.remove()));await page.evaluate(video=>VP3_CHAT_YOUTUBE_V1.attach(document.querySelector('article'),{videos:[{video_id:video,title:'Private workshop',made_for_kids:false}],source_message_id:101,expires_at:Math.floor(Date.now()/1000)+600}),video);}
async function start(){await attach();await page.getByRole('button',{name:'Play in Chat · Private workshop',exact:true}).click();await player();}
async function aligned(){await page.waitForFunction(()=>{const d=document.querySelector('.vp3-footer-media'),f=document.getElementById('chatForm');if(!d||d.hidden)return false;const a=d.getBoundingClientRect(),b=f.getBoundingClientRect();return Math.abs(a.right-b.right)<2&&a.bottom<=b.top-8&&a.left>=0&&a.top>=0;});check(true,'media dock follows the actual footer’s upper right edge');}
try{
  await load();await attach();check(await page.locator('iframe').count()===0,'ordinary saved Chat restoration stays quiet');
  await page.getByRole('button',{name:'Play in Chat · Private workshop',exact:true}).click();await player();await aligned();
  await page.waitForFunction(()=>window.yt.state===1);
  const videoDock=page.locator('[data-media-type="youtube"]');
  await page.evaluate(()=>{window.minimizedFrame=yt.frame;window.minimizedPlayId=JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube.play_id;});
  await videoDock.getByRole('button',{name:'Minimize',exact:true}).click();
  check(await page.evaluate(()=>yt.state===1&&yt.frame===minimizedFrame&&!yt.destroyed),'minimizing the active video preserves playback in the same native iframe');
  await page.evaluate(()=>{yt.change(3);yt.change(1);yt.position=12.345;});
  await page.waitForFunction(()=>JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube.position_ms===12345);
  check(await page.evaluate(()=>{const hint=JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube;return yt.state===1&&!hint.paused&&hint.play_id===minimizedPlayId;}),'buffering and advancing position while minimized preserve the same playing receipt');
  await videoDock.getByRole('button',{name:'Pause video',exact:true}).click();
  check(await page.evaluate(()=>yt.state===2&&JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube.paused),'the compact Pause control pauses the existing video and saves the observed paused state');
  await videoDock.getByRole('button',{name:'Expand',exact:true}).click();
  check(await page.evaluate(()=>yt.state===2)&&await videoDock.locator('.vp3-footer-media-playback').isHidden(),'expanding a paused video keeps it paused and hides the compact control');
  await videoDock.getByRole('button',{name:'Minimize',exact:true}).click();
  check(await page.evaluate(()=>yt.state===2),'minimizing a previously paused video never resumes it');
  await videoDock.getByRole('button',{name:'Play video',exact:true}).click();
  check(await page.evaluate(()=>yt.state===1&&yt.position===12.345&&yt.frame===minimizedFrame&&document.querySelector('[data-media-type="youtube"]').dataset.collapsed==='true'),'compact Play resumes at the same position without expanding or replacing the player');
  await page.evaluate(()=>VP3_CHAT_YOUTUBE_V1.runCommand('pause'));
  check(await videoDock.getByRole('button',{name:'Play video',exact:true}).isVisible(),'an Agent pause command updates the same compact control');
  await videoDock.getByRole('button',{name:'Play video',exact:true}).focus();await page.keyboard.press('Enter');
  check(await page.evaluate(()=>yt.state===1),'compact playback is keyboard operable');
  await page.evaluate(()=>{
    Object.defineProperty(document,'hidden',{configurable:true,get:()=>true});document.dispatchEvent(new Event('visibilitychange'));
    yt.state=2; // A browser can pause a frozen iframe without delivering a native state event.
    Object.defineProperty(document,'hidden',{configurable:true,get:()=>false});document.dispatchEvent(new Event('visibilitychange'));
  });
  check(await videoDock.getByRole('button',{name:'Play video',exact:true}).isVisible(),'returning from a browser pause refreshes compact playback from observed native state');
  check(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube.paused),'a browser-observed pause is retained for the next page');
  await videoDock.getByRole('button',{name:'Play video',exact:true}).click();
  check(records.size===1&&requests.filter(x=>x.action==='record').length===1,'minimize and compact pause/resume do not create another listen');
  await fs.mkdir(new URL('../artifacts/footer-media/',import.meta.url),{recursive:true});
  for(const size of [{width:1440,height:1000},{width:768,height:900},{width:390,height:844},{width:320,height:740}]){
    await page.setViewportSize(size);await aligned();
    check(await page.evaluate(()=>{const b=document.querySelector('.vp3-footer-media-playback').getBoundingClientRect();return yt.state===1&&b.width>=36&&b.height>=(innerWidth<=480?44:36)&&b.left>=0&&b.right<=innerWidth&&document.documentElement.scrollWidth<=innerWidth;}),'compact playback remains active with usable controls at '+size.width+'px');
    if(size.width===1440||size.width===390)await page.screenshot({path:new URL('../artifacts/footer-media/minimized-'+(size.width===1440?'desktop':'mobile')+'.png',import.meta.url).pathname});
  }
  await page.setViewportSize({width:1440,height:1000});
  await videoDock.getByRole('button',{name:'Expand',exact:true}).click();
  check(await page.evaluate(()=>yt.state===1&&yt.frame===minimizedFrame),'expanding an active video leaves its existing playback uninterrupted');
  await page.evaluate(()=>{window.originalFrame=yt.frame;yt.position=27.452;});
  await page.waitForFunction(()=>JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube.position_ms===27452);
  const before=await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube);
  check(!JSON.stringify(before).includes('capture')&&!JSON.stringify(before).includes('Private workshop'),'navigation stores only bounded source references and actual position');
  await page.evaluate(()=>{document.querySelector('article').remove();dispatchEvent(new Event('stonefellow:chat-context-changing'));document.getElementById('chatThread').dataset.view='coding';dispatchEvent(new Event('vp3:chat-canvas-view-changed'));});
  check(await page.evaluate(()=>yt.frame===originalFrame&&originalFrame.isConnected&&!yt.destroyed),'tool and Chat view changes preserve the same docked native iframe');
  await load('/next-page');await player();await page.waitForFunction(()=>yt.position===27.452);
  check(await page.evaluate(()=>yt.state)===1,'active video resumes at its millisecond playhead after a full page load');
  check(records.size===1&&requests.filter(x=>x.action==='record').length===1,'page navigation retains the same actual listen instead of recording another start');
  check(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube.play_id)===before.play_id,'canonical playback identity survives navigation');
  await page.evaluate(()=>{yt.position=43.125;yt.pauseVideo();});await load('/paused');await player();
  check(await page.evaluate(()=>yt.position===43.125&&yt.state===2),'user pause and exact timeline survive new page loads');
  await page.locator('[data-media-type="youtube"]').getByRole('button',{name:'Resume at 0:43',exact:true}).click();
  await page.evaluate(()=>{yt.position=56.875;sessionStorage.setItem('blockAutoplay','1');});await load('/blocked');await player();
  check(await page.evaluate(()=>yt.state===2&&yt.position===56.875),'browser autoplay denial keeps the same timeline and visible Resume action');
  await videoDock.getByRole('button',{name:'Minimize',exact:true}).click();
  check(await videoDock.getByRole('button',{name:'Play video',exact:true}).isVisible(),'blocked autoplay offers an explicit Play in the minimized controls');
  await videoDock.getByRole('button',{name:'Play video',exact:true}).click();check(await page.evaluate(()=>yt.state===1),'compact Play explicitly recovers browser-blocked playback');
  await page.evaluate(()=>sessionStorage.removeItem('blockAutoplay'));
  await videoDock.getByRole('button',{name:'Expand',exact:true}).click();
  await page.evaluate(()=>{VP3_CHAT_YOUTUBE_V1.stopDock();sessionStorage.setItem('deferYTReady','1');});await load('/loading-player');await attach();
  await page.getByRole('button',{name:'Play in Chat · Private workshop',exact:true}).click();await player();
  await videoDock.getByRole('button',{name:'Minimize',exact:true}).click();
  check(await videoDock.getByRole('button',{name:'Video loading',exact:true}).isDisabled(),'a minimized loading player does not claim ready playback controls');
  await page.evaluate(()=>{sessionStorage.removeItem('deferYTReady');finishYTReady();});await page.waitForFunction(()=>yt.state===1);
  check(await videoDock.getByRole('button',{name:'Pause video',exact:true}).isVisible(),'a video minimized before readiness starts normally and updates its native control');
  for(const size of [{width:1440,height:1000},{width:768,height:900},{width:390,height:844},{width:320,height:740}]){
    await page.setViewportSize(size);await aligned();check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'dock fits the viewport without horizontal scrolling');
  }
  await page.evaluate(()=>{window.originalCall=document.getElementById('vp3PhoneCallBar');originalCall.hidden=false;});await page.locator('[data-media-type="call"]').waitFor({state:'visible'});
  await page.getByRole('button',{name:'Mute',exact:true}).click();check(await page.evaluate(()=>window.callMuted&&originalCall===document.querySelector('[data-media-type="call"] #vp3PhoneCallBar')),'active call uses its original native controls and event handlers');
  await page.locator('[data-media-type="call"]').getByRole('button',{name:'Minimize',exact:true}).click();check(!await page.evaluate(()=>window.callEnded),'minimizing a call never hangs up');
  const scope={owner_user_id:1,agent_id:7,conversation_id:41,device_id:'a'.repeat(32),session_id:'b'.repeat(32)};
  check(!await page.evaluate(scope=>VP3FooterMediaV1.openStream({...scope,viewer_surface:'other'}),scope),'an unknown viewer surface cannot dispatch private signaling');
  await page.evaluate(scope=>{
    window.STONEFELLOW_CHAT={csrf:'fixture-csrf',workingAttentionBinding:'fixture-binding'};
    window.STONEFELLOW_CHAT_CONTINUITY={phoneCameraScope:()=>({owner:1,agent:7,conversation:41})};
    const post=document.createElement('article');post.className='message assistant';post.dataset.chatMessageId='110';post.dataset.chatConversationId='41';
    const body=document.createElement('div');body.className='message-body';const b=document.createElement('button');b.textContent='Show live stream';b.dataset.phoneLiveStream=scope.session_id;b.dataset.phoneLiveDevice=scope.device_id;b.dataset.phoneLiveAgent='7';b.dataset.phoneLiveConversation='41';body.append(b);post.append(body);document.getElementById('chatThread').append(post);
    const script=document.createElement('script');script.src='/phone-camera-chat-preview-v1.js';script.dataset.cameraEndpoint='/camera';document.body.append(script);
  },scope);await page.waitForLoadState('networkidle');await page.getByRole('button',{name:'Show live stream',exact:true}).click();await page.getByText('Live video',{exact:true}).waitFor();
  check(await page.locator('.phone-chat-live-preview').count()===0,'the actual Chat live-stream control opens the shared footer viewer');
  check(await page.evaluate(()=>cameraRequests.some(r=>r.payload.action==='camera_chat_open')),'the actual Chat control retains its native viewer slot independently of Phone Tracking');
  await page.evaluate(scope=>{
    const host=document.createElement('div');host.id='nativeMap';host.dataset.ownerId='1';host.dataset.csrf='fixture-csrf';host.dataset.binding='fixture-binding';document.body.append(host);
    const d=document.createElement('dialog');d.id='phone-stream-dialog';d.dataset.endpoint='/camera';d.innerHTML='<h2 id="phone-stream-name"></h2><section id="phone-stream-preview"><video id="phone-stream-video"></video><p id="phone-stream-status"></p><button id="phone-stream-retry">Retry</button><button id="phone-stream-close">Close</button></section>';document.body.append(d);
  },scope);await page.addScriptTag({url:base+'/phone-map-camera-v1.js'});
  await page.evaluate(scope=>{vp3PhoneMapCameraV1(document.getElementById('nativeMap'),()=>Math.floor(Date.now()/1000),()=>{}).open({id:scope.device_id,status:'approved',name:'Approved phone',live_camera:{session_id:scope.session_id,agent_id:7,conversation_id:41,expires_at:Math.floor(Date.now()/1000)+600}},false);},scope);
  await page.getByText('Live video',{exact:true}).waitFor();check(!await page.locator('#phone-stream-dialog').evaluate(d=>d.open),'the actual Phone Tracking control uses the dock instead of a second modal');
  check(await page.evaluate(()=>cameraRequests.every(r=>/^camera_(chat|map)_(open|status|answer|close)$/.test(r.payload.action)&&r.headers['X-CSRF-Token']==='fixture-csrf')&&cameraRequests.some(r=>r.payload.action==='camera_map_open')),'live preview reuses its native approved viewer signaling without starting the phone camera');
  check(await page.evaluate(()=>{const first=cameraRequests.find(r=>r.payload.action==='camera_chat_open').payload;return cameraRequests.some(r=>r.payload.action==='camera_chat_close'&&r.payload.viewer_id===first.viewer_id)&&cameraRequests.find(r=>r.payload.action==='camera_map_open').payload.viewer_id!==first.viewer_id;}),'switching native surfaces releases only the original viewer before opening an independent peer');
  check(await page.evaluate(()=>yt.state===1&&document.querySelector('[data-media-type="youtube"]').dataset.collapsed==='true'),'opening a phone preview minimizes YouTube without interrupting its playback');
  await load('/stream-page');await page.getByText('Live video',{exact:true}).waitFor();
  check(await page.evaluate(()=>cameraRequests.some(r=>r.payload.action==='camera_map_open'&&r.payload.conversation_id===41)),'live stream reattaches its original approved scope on a new page');
  await page.getByRole('button',{name:'Close stream',exact:true}).click();check(!await page.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).stream),'Close stream clears only its viewer navigation hint');
  await page.locator('[data-media-type="youtube"]').getByRole('button',{name:'Expand',exact:true}).click();await page.locator('[data-media-type="youtube"]').getByRole('button',{name:'Close player',exact:true}).click();await load('/closed');check(!await page.evaluate(()=>window.yt),'closed videos stay closed after navigation');
  await page.evaluate(()=>{const frame=document.createElement('iframe');frame.id='orbChild';frame.src='/child';document.body.append(frame);});
  const child=await (await page.waitForSelector('#orbChild')).contentFrame();await child.waitForFunction(()=>window.VP3_CHAT_YOUTUBE_V1);await child.evaluate(video=>VP3_CHAT_YOUTUBE_V1.attach(document.querySelector('article'),{videos:[{video_id:video,title:'Child workshop',made_for_kids:false}],source_message_id:101,expires_at:Math.floor(Date.now()/1000)+600}),video);
  await child.getByRole('button',{name:'Play in Chat · Child workshop',exact:true}).click();await player();
  check(await child.locator('.vp3-youtube-frame').count()===0&&await page.locator('.vp3-footer-media .vp3-youtube-frame').count()===1,'embedded Orb Chat delegates playback to the same owner’s real footer');
  await child.evaluate(()=>VP3_CHAT_YOUTUBE_V1.runCommand('pause'));check(await page.evaluate(()=>yt.state===2),'embedded Chat controls the existing parent player');
  const saved=await page.evaluate(()=>sessionStorage.getItem('vp3-footer-media-v1:1')),second=await context.newPage();second.on('pageerror',e=>errors.push(e.message));
  await second.addInitScript(value=>sessionStorage.setItem('vp3-footer-media-v1:1',value),saved);await second.goto(base+'/duplicate');await second.getByText('This video is paused here. Resume when your other VP3 player is closed.',{exact:true}).waitFor();
  check(await second.locator('.vp3-youtube-frame').count()===0,'a copied tab cannot silently start a second owner player');
  await page.evaluate(()=>VP3_CHAT_YOUTUBE_V1.stopDock());await second.getByRole('button',{name:'Resume here',exact:true}).click();await second.waitForFunction(()=>window.yt?.frame.isConnected);
  check(true,'explicit Resume can acquire the released native playback slot');await second.close();
  await load('/?owner=2');check(await page.locator('.vp3-youtube-frame').count()===0,'another account never resumes a previous owner’s video');
  await load('/');await start();denied=true;await load('/revoked');await page.getByText('This video is no longer available. Open it again from Chat.',{exact:true}).waitFor();check(await page.locator('.vp3-youtube-frame').count()===0,'revoked or deleted source cannot restore from browser storage');denied=false;
  await start();await page.evaluate(()=>{window.participant=true;dispatchEvent(new Event('vp3:participant-selection-changed'));});check(await page.locator('.vp3-youtube-frame').count()===0,'participant selection immediately stops private media');
  check(errors.length===0,'no browser runtime errors: '+errors.join(', '));
  await fs.mkdir(new URL('../artifacts/footer-media/',import.meta.url),{recursive:true});
  await page.evaluate(()=>{window.participant=false;dispatchEvent(new Event('vp3:participant-selection-changed'));});await start();
  const rapid=await page.evaluate(async()=>{const ref={message_id:101,video_id:'abcdefghijk'},a=VP3FooterMediaV1.playYouTube(ref),b=VP3FooterMediaV1.playYouTube(ref);const [one,two]=await Promise.all([a.ready,b.ready]);return !one&&!!two&&document.querySelectorAll('.vp3-youtube-frame').length===1;});check(rapid,'rapid selections start only the newest source with one native iframe');
  const cancelled=await page.evaluate(async()=>{const old=yt.frame,pending=VP3FooterMediaV1.playYouTube({message_id:101,video_id:'abcdefghijk'});pending.stop();await pending.ready;return old.isConnected&&yt.frame===old&&!yt.destroyed;});check(cancelled,'cancelling an unopened selection preserves the existing player');
  await page.evaluate(scope=>{const stored=JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1'));stored.stream={...scope,owner:1,at:Date.now()};sessionStorage.setItem('vp3-footer-media-v1:1',JSON.stringify(stored));const a=document.createElement('a');a.href='/logout.php';a.textContent='Sign out';a.addEventListener('click',e=>e.preventDefault());document.body.append(a);},scope);await page.getByRole('link',{name:'Sign out',exact:true}).click();check(await page.evaluate(()=>!VP3_CHAT_YOUTUBE_V1.isOpen()&&!JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).stream&&!JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:1')).youtube),'native Sign out clears active media and an already detached viewer hint');await start();
  await page.setViewportSize({width:1440,height:1000});await aligned();await page.screenshot({path:new URL('../artifacts/footer-media/desktop.png',import.meta.url).pathname});
  await page.setViewportSize({width:390,height:844});await aligned();await page.screenshot({path:new URL('../artifacts/footer-media/mobile.png',import.meta.url).pathname});
  console.log('FOOTER_MEDIA_BROWSER=PASS ('+checks+' journeys)');
}catch(error){console.error('MEDIA DEBUG',JSON.stringify({errors,requests:requests.slice(-8),body:await page.locator('body').innerText()}));throw error;}finally{await browser.close();}
