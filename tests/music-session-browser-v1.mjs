import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {randomUUID} from 'node:crypto';
import {chromium,webkit} from 'playwright';
import {startMusicSessionFixture} from './music-session-fixture-v1.mjs';

// Real session endpoint, database, browser controller and native audio. Only Google/iframe transport is controlled.
const engine=process.env.MUSIC_SESSION_BROWSER||'chromium';
assert.ok(['chromium','webkit'].includes(engine));
const artifacts=path.resolve(process.env.MUSIC_SESSION_ARTIFACT_DIR||`test-results/music-session-${engine}`);
await fs.mkdir(artifacts,{recursive:true});
const fixture=await startMusicSessionFixture();
const contexts=[],errors=[],captures=[],clearances=[];
let browser,checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;};
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const count=table=>Number(fixture.readDb('SELECT COUNT(*) AS n FROM '+table)[0].n);
const sql=(statement,args=[])=>fixture.run('$q=db()->prepare($argv[2]);$q->execute(json_decode($argv[3],true,512,JSON_THROW_ON_ERROR));',statement,JSON.stringify(args));
const sessionRow=()=>fixture.readDb('SELECT * FROM music_sessions_v1 WHERE owner_user_id=11 AND agent_id=7')[0];
const panelFor=page=>page.locator('[data-chat-view="player"] [data-music-session]').first();
const sessionResponse=(page,action,accept=()=>true)=>page.waitForResponse(response=>{
  if(!response.url().endsWith('/api/music-session-v1.php'))return false;
  const body=response.request().postDataJSON();return body?.action===action&&accept(body);
});
const checkResponse=async(promise,status=200)=>{
  const response=await promise,data=await response.json();equal(response.status(),status,JSON.stringify(data));return data;
};
async function read(){const r=await fixture.sessionRequest('read');const d=await fixture.json(r);equal(r.status,200,JSON.stringify(d));return d.session;}
async function checkpoint(entries,current_index=0,receipt=null){
  const current=await read();const r=await fixture.sessionRequest('checkpoint',{
    entries,current_index,receipt,expected_revision:current.session.revision,request_id:randomUUID()});
  const d=await fixture.json(r);equal(r.status,200,JSON.stringify(d));return d.session;
}
async function appendResult(page,source,source_id){
  const seed=await fixture.seed({conversation_id:43,intent:'queue_append',autoplay:true,items:[{source,source_id}]});
  await page.evaluate(async seed=>{
    const message=document.createElement('article');message.className='message assistant';
    message.dataset.chatMessageId=String(seed.assistant_message_id);
    message.dataset.chatConversationId='43';message.dataset.chatMessageRole='assistant';
    const body=document.createElement('div');body.className='message-body';message.append(body);
    const thread=document.querySelector('#chatThread');thread.insertBefore(message,thread.querySelector('.chat-listening-continuation'));
    await window.VP3_MUSIC_CHAT_V1.attach(message,seed.music_chat_v1,{live:true});
  },seed);
}
async function waitUntil(fn,label,attempts=180){
  for(let i=0;i<attempts;i++){if(await fn()){checks++;return;}await new Promise(resolve=>setTimeout(resolve,100));}
  assert.fail(label+'\n'+fixture.logs.slice(-12000));
}

function youtubeTransport(){
  const players=[];
  window.__sessionYouTube={players,active:()=>players.findLast(p=>!p.destroyed),acknowledged:0};
  window.addEventListener('vp3:youtube-history-changed',()=>window.__sessionYouTube.acknowledged++);
  window.YT={PlayerState:{UNSTARTED:-1,ENDED:0,PLAYING:1,PAUSED:2,BUFFERING:3,CUED:5},Player:class{
    constructor(frame,options){this.frame=frame;this.events=options.events;this.position=0;this.started=performance.now();this.state=1;this.destroyed=false;players.push(this);
      queueMicrotask(()=>{if(!this.destroyed){this.events.onReady({target:this});this.events.onStateChange({target:this,data:1});}});}
    getPlayerState(){return this.state;}
    getCurrentTime(){return this.position+(this.state===1?(performance.now()-this.started)/1000:0);}
    getDuration(){return 60;}
    getPlaybackRate(){return 1;}
    getVolume(){return 100;}
    isMuted(){return false;}
    getVideoUrl(){return 'https://www.youtube.com/watch?v='+new URL(this.frame.src).pathname.split('/').at(-1);}
    seekTo(position){this.position=position;this.started=performance.now();}
    playVideo(){this.position=this.getCurrentTime();this.started=performance.now();this.state=1;this.events.onStateChange({target:this,data:1});}
    pauseVideo(){this.position=this.getCurrentTime();this.state=2;this.events.onStateChange({target:this,data:2});}
    end(){this.position=60;this.state=0;this.events.onStateChange({target:this,data:0});}
    destroy(){this.position=this.getCurrentTime();this.state=2;this.destroyed=true;}
  }};
}
async function openPlayer(page){
  await page.waitForFunction(()=>window.VP3_MUSIC_SESSION_V1&&window.VP3_MUSIC_CHAT_V1&&window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()===43);
  await page.locator('[data-chat-view-target="player"]').first().click();
  await page.locator('[data-chat-view="player"]').waitFor({state:'visible'});
  await page.locator('[data-music-session-open]').click();
  const panel=panelFor(page);await panel.waitFor({state:'visible'});
  await page.waitForFunction(()=>{
    const panel=document.querySelector('[data-chat-view="player"] [data-music-session]');
    return panel&&panel.querySelector('.vp3-music-session-summary')?.textContent&&!panel.querySelector('.vp3-music-session-summary').textContent.includes('Loading');
  });
  return panel;
}
async function pageFor(viewport={width:1280,height:900}){
  const context=await browser.newContext({viewport,hasTouch:viewport.width<600,extraHTTPHeaders:{'X-User':'11'}});contexts.push(context);
  await context.addInitScript(youtubeTransport);
  const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://www.youtube.com/**',route=>route.fulfill({contentType:'text/html',body:
    '<!doctype html><html><body style="margin:0;background:#162536;color:white;font:16px Arial;display:grid;place-items:center;height:100vh">Visible YouTube transport fixture</body></html>'}));
  await page.route('https://i.ytimg.com/**',route=>route.fulfill({contentType:'image/svg+xml',body:
    '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="120"><rect width="120" height="120" fill="#315a83"/></svg>'}));
  await page.goto(fixture.baseURL+'/chat.php?conversation_id=43');
  return {page,context,panel:await openPlayer(page)};
}
async function refresh(page){const waiting=sessionResponse(page,'read');await panelFor(page).getByRole('button',{name:'Refresh session',exact:true}).click();await checkResponse(waiting);return panelFor(page);}
async function enabled(control){await control.waitFor({state:'visible'});await control.page().waitForFunction(element=>!element.disabled,await control.elementHandle());}
async function nativeReady(page,panel){
  await panel.locator('[data-music-state="playing"],[data-music-state="blocked"],[data-music-state="unavailable"]').waitFor();
  if(await panel.locator('[data-music-state="blocked"]').count()){
    const toggle=page.locator('#chatNowPlayingToggle');if(await toggle.isVisible())await toggle.click();else await page.locator('[data-listening-toggle]').click();
  }
  await panel.locator('[data-music-state="playing"]').waitFor();
  await page.waitForFunction(()=>[...document.querySelectorAll('audio.chat-audio-player')].some(audio=>!audio.paused&&!audio.seeking
    &&audio.readyState>=HTMLMediaElement.HAVE_CURRENT_DATA&&window.VP3MusicListeningV1.attach(audio)?.receipt?.()));
}
async function receiptSaved(page){
  await page.waitForFunction(()=>window.VP3_MUSIC_CHAT_V1.queueSnapshot?.()?.receipt);
  const receipt=await page.evaluate(()=>window.VP3_MUSIC_CHAT_V1.queueSnapshot().receipt);
  await waitUntil(()=>JSON.stringify(JSON.parse(sessionRow().receipt_json||'null'))===JSON.stringify(receipt),'The actual acknowledged receipt reaches the saved session');
  return receipt;
}
async function capture(page,label,panel,anchor){
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),label+': no horizontal overflow');
  equal(await panel.evaluate(element=>[...element.querySelectorAll('*')].flatMap(child=>{
    if(!child.getClientRects().length)return[];
    const style=getComputedStyle(child),box=child.getBoundingClientRect(),problems=[];
    if(['auto','scroll'].includes(style.overflowY)&&child.scrollHeight>child.clientHeight+2)problems.push('nested vertical scroll');
    if(child.matches('button,input,select,summary')&&box.height<43.5)problems.push('small touch target');
    return problems;
  })),[],label+': normal page scrolling and usable touch controls');
  await anchor.evaluate(element=>element.scrollIntoView({block:'center',behavior:'instant'}));
  const adjustment=await anchor.evaluate(element=>{
    const thread=document.querySelector('#chatThread'),box=element.getBoundingClientRect();
    const header=document.querySelector('.chat-topbar,.fixture-top')?.getBoundingClientRect();
    const footers=['#chatComposerShell','#chatNowPlaying'].map(selector=>document.querySelector(selector))
      .filter(footer=>footer?.getClientRects().length).map(footer=>footer.getBoundingClientRect());
    const top=Math.max(0,thread.getBoundingClientRect().top,header?.bottom||0)+8;
    const bottom=Math.min(innerHeight,...footers.map(footer=>footer.top))-8;
    const fits=box.height<=bottom-top;
    const delta=box.bottom>bottom?box.bottom-bottom:box.top<top?box.top-top:0;
    const before=thread.scrollTop;
    // Exercise ordinary page scrolling only: keep the real player and both
    // persistent footer bars unchanged, including the paused native player.
    if(fits&&delta)thread.scrollBy({top:delta,behavior:'instant'});
    return {fits,available_height:bottom-top,anchor_height:box.height,scroll_delta:thread.scrollTop-before};
  });
  check(adjustment.fits,label+': the complete target fits between the real header and both footer bars');
  const visible=await page.waitForFunction(async element=>{
    const before=element.getBoundingClientRect();await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
    const box=element.getBoundingClientRect(),thread=document.querySelector('#chatThread').getBoundingClientRect();
    const header=document.querySelector('.chat-topbar,.fixture-top')?.getBoundingClientRect();
    const footers=['#chatComposerShell','#chatNowPlaying'].map(selector=>document.querySelector(selector))
      .filter(footer=>footer?.getClientRects().length).map(footer=>footer.getBoundingClientRect());
    const top=Math.max(0,thread.top,header?.bottom||0),bottom=Math.min(innerHeight,...footers.map(footer=>footer.top));
    const x=box.left+box.width/2,ys=[box.top+box.height/2];
    if(element.tagName==='IFRAME')ys.push(box.top+2,box.bottom-2);
    const unobstructed=ys.every(y=>{const hit=document.elementFromPoint(x,y);return hit===element||element.contains(hit);});
    if(!element.isConnected||Math.abs(before.top-box.top)>=.5||box.left<0||box.right>innerWidth||box.top<top||box.bottom>bottom||!unobstructed)return false;
    return {top_limit:top,bottom_limit:bottom,anchor_top:box.top,anchor_bottom:box.bottom,edge_hit_tests:ys.length};
  },await anchor.elementHandle());
  clearances.push({label,...adjustment,...await visible.jsonValue()});await visible.dispose();
  await anchor.click({trial:true});
  await page.screenshot({path:path.join(artifacts,label+'.png')});captures.push(label+'.png');
}

try {
  browser=await (engine==='webkit'?webkit:chromium).launch({headless:true});
  const initial=await checkpoint(fixture.entries,0,{kind:'n',id:String(fixture.seeded.native)});
  const quietCounts=[count('track_play_sessions'),count('vp3_youtube_playback_v1'),count('vp3_youtube_playlist_plays_v1')];
  const quietWrites=count('music_session_requests_v1');
  const first=await pageFor();const page=first.page;let panel=first.panel;
  await enabled(panel.getByRole('button',{name:'Resume session',exact:true}));
  equal([count('track_play_sessions'),count('vp3_youtube_playback_v1'),count('vp3_youtube_playlist_plays_v1')],quietCounts,'Opening Player and restoring a session does not play');
  equal(count('music_session_requests_v1'),quietWrites,'Restore and fresh reads do not checkpoint again');
  check((await panel.textContent()).includes('Resume from 0:22'),'The confirmed native position is explained');
  equal(await panel.locator('.vp3-music-items > li').count(),3,'The exact mixed queue is displayed');
  await capture(page,'desktop-quiet-restoration',panel,panel.getByRole('button',{name:'Resume session',exact:true}));

  const resumeResponse=sessionResponse(page,'resolve');await panel.getByRole('button',{name:'Resume session',exact:true}).click();
  const resume=await checkResponse(resumeResponse);equal(resume.media_playback.track_id,71,'Resume resolves the exact current native item');
  await nativeReady(page,panel);
  check(await page.evaluate(()=>[...document.querySelectorAll('audio.chat-audio-player')].some(audio=>!audio.paused&&audio.currentTime>=21.5)),'Native audio seeks to the confirmed saved position');
  equal(count('track_play_sessions'),quietCounts[0]+1,'Explicit native Resume creates one actual canonical play');
  await receiptSaved(page);
  const nativeBeforeAppend=await page.evaluateHandle(()=>[...document.querySelectorAll('audio.chat-audio-player')].find(audio=>!audio.paused));
  const nativePlayCount=count('track_play_sessions');
  const nativeAppend=sessionResponse(page,'checkpoint',body=>body.entries?.length===4);
  await appendResult(page,'vp3','45');
  const nativeAppended=await checkResponse(nativeAppend);
  equal(nativeAppended.session.items.map(item=>[item.source,item.source_id]),[['vp3','71'],['youtube','vp300000006'],['vp3','42'],['vp3','45']],
    'Appending a bound native result preserves the exact restored queue and adds one tail entry');
  await page.waitForFunction(()=>document.querySelectorAll('[data-chat-view="player"] [data-music-session] .vp3-music-items > li').length===4);
  check(await page.evaluate(audio=>audio.isConnected&&!audio.paused,nativeBeforeAppend),'The acknowledged append preserves the playing native audio element');
  equal(count('track_play_sessions'),nativePlayCount,'Appending to a restored queue does not restart or record the current native song');
  equal(Number(sessionRow().current_index),0,'Appending leaves the current native queue index unchanged');
  await nativeBeforeAppend.dispose();
  await capture(page,'desktop-explicit-native-resume',panel,panel.locator('[data-music-next]'));
  const priorYt=count('vp3_youtube_playback_v1')+count('vp3_youtube_playlist_plays_v1');
  await enabled(panel.locator('[data-music-next]'));
  const nextResponse=sessionResponse(page,'resolve');await panel.locator('[data-music-next]').click();
  const next=await checkResponse(nextResponse);equal(next.youtube_results.videos[0].video_id,'vp300000006','Next resolves the frozen YouTube entry');
  await page.waitForFunction(()=>window.__sessionYouTube.active()?.state===1&&window.__sessionYouTube.acknowledged>0);
  await waitUntil(()=>count('vp3_youtube_playback_v1')+count('vp3_youtube_playlist_plays_v1')===priorYt+1,'YouTube starts exactly one canonical play');
  check(await page.evaluate(()=>[...document.querySelectorAll('audio.chat-audio-player')].every(audio=>audio.paused)),'Switching to YouTube pauses the native player');
  await receiptSaved(page);
  equal(Number(sessionRow().current_index),1,'Acknowledged source switching checkpoints the exact current index');
  const youtubeBeforeAppend=await page.evaluateHandle(()=>window.__sessionYouTube.active().frame);
  const youtubePlayers=await page.evaluate(()=>window.__sessionYouTube.players.length);
  const youtubePlayCount=count('vp3_youtube_playback_v1')+count('vp3_youtube_playlist_plays_v1');
  const youtubeAppend=sessionResponse(page,'checkpoint',body=>body.entries?.length===5);
  await appendResult(page,'youtube','vp300000003');
  const youtubeAppended=await checkResponse(youtubeAppend);
  equal(youtubeAppended.session.items.map(item=>[item.source,item.source_id]),
    [['vp3','71'],['youtube','vp300000006'],['vp3','42'],['vp3','45'],['youtube','vp300000003']],
    'Appending another bound source preserves mixed queue order and the restored YouTube entry');
  await page.waitForFunction(()=>document.querySelectorAll('[data-chat-view="player"] [data-music-session] .vp3-music-items > li').length===5);
  check(await page.evaluate(frame=>frame.isConnected&&window.__sessionYouTube.active().frame===frame&&window.__sessionYouTube.active().state===1,youtubeBeforeAppend),
    'The acknowledged append preserves the exact active YouTube iframe');
  equal(await page.evaluate(()=>window.__sessionYouTube.players.length),youtubePlayers,'Appending does not construct a replacement YouTube player');
  equal(count('vp3_youtube_playback_v1')+count('vp3_youtube_playlist_plays_v1'),youtubePlayCount,'Appending does not restart or record the current YouTube song');
  equal(Number(sessionRow().current_index),1,'Appending leaves the current YouTube queue index unchanged');
  await youtubeBeforeAppend.dispose();
  await capture(page,'desktop-youtube-session',panel,panel.locator('iframe'));
  await page.evaluate(()=>window.VP3_MUSIC_CHAT_V1.runCommand('stop'));
  const beforeReload=[count('track_play_sessions'),count('vp3_youtube_playback_v1'),count('vp3_youtube_playlist_plays_v1')];
  const stoppedId=sessionRow().session_id;
  await page.reload();panel=await openPlayer(page);
  equal(sessionRow().session_id,stoppedId,'Stop retains the saved lifecycle');
  equal(Number(sessionRow().current_index),1,'Reload preserves the current queue item');
  equal([count('track_play_sessions'),count('vp3_youtube_playback_v1'),count('vp3_youtube_playlist_plays_v1')],beforeReload,'Reload remains quiet for both sources');
  equal(await page.evaluate(()=>window.__sessionYouTube.players.length),0,'Restoring a YouTube selection creates no iframe player');

  // Commit a save then lose only its response. Retry must use the same request and show its current playlist.
  let firstSave=null,saveBody=null;
  const lostSave=async route=>{
    const body=route.request().postDataJSON();if(body?.action!=='save_playlist'||firstSave)return route.continue();
    saveBody=body;const response=await route.fetch();firstSave=await response.json();await route.abort('failed');
  };
  await page.route('**/api/music-session-v1.php',lostSave);
  const beforeLists=count('music_chat_playlists_v1');
  await panel.getByLabel('Save session as a private playlist').fill('Evening browser session');
  await panel.getByRole('button',{name:'Save as playlist',exact:true}).click();
  await panel.getByRole('button',{name:'Retry saving session',exact:true}).waitFor({state:'visible'});
  equal(count('music_chat_playlists_v1'),beforeLists+1,'Lost save response still created exactly one list');
  check(firstSave?.ok&&firstSave.playlist.playlist.id,'The lost response belonged to the actual canonical playlist');
  const savedId=firstSave.playlist.playlist.id;
  sql('UPDATE music_chat_playlists_v1 SET title=?,revision=revision+1 WHERE playlist_id=?',['Renamed after save',savedId]);
  await page.unroute('**/api/music-session-v1.php',lostSave);
  const retryResponse=sessionResponse(page,'save_playlist');await panel.getByRole('button',{name:'Retry saving session',exact:true}).click();
  const retry=await checkResponse(retryResponse);
  equal([retry.replayed,retry.playlist.playlist.id,retry.playlist.playlist.title],[true,savedId,'Renamed after save']);
  equal(count('music_chat_playlists_v1'),beforeLists+1,'Retry does not duplicate a saved list');
  check((await panel.textContent()).includes('Renamed after save'),'The UI reports the current acknowledged playlist title');

  // Another actual tab can update the current revision; a stale tab cannot overwrite it.
  const other=await pageFor();const second=other.page;
  // Opening can join an earlier read while its rendered panel is already visible.
  // Acknowledge that read before creating the intentionally stale-tab conflict.
  const staleSnapshot=await second.evaluate(()=>window.VP3_MUSIC_SESSION_V1.refresh());
  equal(staleSnapshot.session.revision,Number(sessionRow().revision),'The second tab acknowledges its snapshot before the peer mutation');
  const removeResponse=sessionResponse(page,'remove');await panel.getByRole('button',{name:/^Remove from session /}).last().click();
  const removed=await checkResponse(removeResponse);equal(removed.session.items.length,4,'First tab removes only its selected entry');
  const conflict=sessionResponse(second,'end');await panelFor(second).getByRole('button',{name:'End session',exact:true}).click();
  await checkResponse(conflict,409);
  equal(JSON.parse(sessionRow().entries_json).length,4,'Stale tab cannot restore the removed entry or end newer work');
  await refresh(second);check((await panelFor(second).textContent()).includes('Song 2 of 4'),'Refreshing the stale tab shows the acknowledged current state');
  await other.context.close();

  await checkpoint(fixture.entries,0,null);panel=await refresh(page);
  sql("UPDATE tracks SET visibility='private',owner_user_id=22,title='PRIVATE BROWSER SESSION TITLE' WHERE id=71");
  panel=await refresh(page);
  // The response arrives before updateSession finishes replacing the rendered player.
  // Await the actual redacted UI; a response alone is not an acknowledgement of rendering.
  await page.waitForFunction(()=>{
    const panel=document.querySelector('[data-chat-view="player"] [data-music-session]');
    const text=panel?.textContent||'';
    return panel&&!text.includes('History Moonlight')&&!text.includes('PRIVATE BROWSER SESSION TITLE');
  });
  check(!(await panel.textContent()).includes('History Moonlight')&&!(await panel.textContent()).includes('PRIVATE BROWSER SESSION TITLE'),'Private source revocation removes stale and current titles');
  check(await panel.getByRole('button',{name:'Play session',exact:true}).isDisabled(),'Unavailable current entry cannot start playback');
  check(await panel.getByRole('button',{name:'Save as playlist',exact:true}).isDisabled(),'Unavailable source cannot be copied into another playlist');
  await capture(page,'desktop-unavailable-session',panel,panel.getByRole('button',{name:/^Remove from session /}).first());
  for(const width of [320,390]){
    const mobile=await pageFor({width,height:844});
    check(!(await mobile.panel.textContent()).includes('History Moonlight'),'Private metadata stays redacted at '+width+'px');
    await capture(mobile.page,'phone-'+width+'-session',mobile.panel,mobile.panel.getByRole('button',{name:/^Remove from session /}).first());
    await mobile.context.close();
  }
  const removeUnavailable=sessionResponse(page,'remove');await panel.getByRole('button',{name:/^Remove from session /}).first().click();
  const remaining=await checkResponse(removeUnavailable);equal(remaining.session.items[0].source,'youtube','Unavailable entry is removed without an invented replacement');
  sql("UPDATE tracks SET visibility='public',owner_user_id=11,title='History Moonlight' WHERE id=71");

  // Release an old successful read only after End is acknowledged: it must not resurrect the old card.
  let releaseRead,capturedRead;const gate=new Promise(resolve=>{releaseRead=resolve;});const captured=new Promise(resolve=>{capturedRead=resolve;});let held=false;
  const delayedRead=async route=>{
    if(route.request().postDataJSON()?.action!=='read'||held)return route.continue();
    held=true;const response=await route.fetch();capturedRead();await gate;await route.fulfill({response});
  };
  await page.route('**/api/music-session-v1.php',delayedRead);
  await panel.getByRole('button',{name:'Refresh session',exact:true}).click();await captured;
  const ending=sessionResponse(page,'end');await panel.getByRole('button',{name:'End session',exact:true}).click();
  const ended=await checkResponse(ending);equal(ended.session.session.status,'ended');releaseRead();
  await page.unroute('**/api/music-session-v1.php',delayedRead);
  await page.waitForFunction(()=>document.querySelector('[data-chat-view="player"] .vp3-music-session-summary')?.textContent.includes('has ended'));
  equal(sessionRow().status,'ended','A delayed old read cannot restore an ended session');
  equal(count('music_chat_playlists_v1'),beforeLists+1,'Ending leaves the saved private playlist intact');
  await capture(page,'desktop-ended-session',panel,panel.getByRole('button',{name:'Refresh session',exact:true}));

  const newSession=await checkpoint(fixture.entries,0,null);check(newSession.session.id!==initial.session.id,'A new intentional session receives a different lifecycle');
  await refresh(page);
  let releaseScope,capturedScope;const scopeGate=new Promise(resolve=>{releaseScope=resolve;});const scopeCaptured=new Promise(resolve=>{capturedScope=resolve;});let scopeHeld=false;
  const delayedScope=async route=>{
    if(route.request().postDataJSON()?.action!=='read'||scopeHeld)return route.continue();
    scopeHeld=true;const response=await route.fetch();capturedScope();await scopeGate;
    try{await route.fulfill({response});}catch(error){if(!route.request().failure())throw error;}
  };
  await page.route('**/api/music-session-v1.php',delayedScope);
  await panel.getByRole('button',{name:'Refresh session',exact:true}).click();await scopeCaptured;
  await page.evaluate(()=>{window.STONEFELLOW_CHAT.userId=22;window.dispatchEvent(new Event('stonefellow:chat-context-changing'));});
  releaseScope();await page.unroute('**/api/music-session-v1.php',delayedScope);
  await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  equal(await page.locator('[data-music-session]').count(),0,'An old response cannot restore private session UI after account/context changes');
  equal(errors,[],'Production browser controllers raised no page errors');
  check(!/Fatal error|PHP Warning|Parse error/.test(fixture.logs),fixture.logs.slice(-16000));
  await fs.writeFile(path.join(artifacts,'browser-validation.json'),JSON.stringify({browser:engine,checks,screenshots:captures,clearances,
    boundary:'Production PHP, SQLite, native audio and browser controllers; controlled Google/YouTube iframe transport. No physical-device or live-account certification.'},null,2));
  console.log(`Music sessions ${engine}: ${checks} checks passed; ${captures.length} screenshots saved.`);
} catch(error){console.error(fixture.logs.slice(-24000));throw error;}
finally{await Promise.allSettled(contexts.map(context=>context.close()));await browser?.close();fixture.close();}
