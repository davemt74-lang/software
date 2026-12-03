import assert from 'node:assert/strict';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
import {createHash} from 'node:crypto';
import {startMusicDiscoveryFixture,musicDiscoveryRoute} from './music-discovery-fixture-v1.mjs';

const playwright=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.MUSIC_DISCOVERY_BROWSER||'chromium';assert.ok(['chromium','webkit'].includes(engine));
const artifacts=resolve(process.env.MUSIC_DISCOVERY_ARTIFACT_DIR||`artifacts/music-discovery-v1/${engine}`);mkdirSync(artifacts,{recursive:true});
const digest=file=>createHash('sha256').update(readFileSync(file)).digest('hex');
const harnessFiles=['tests/music-discovery-fixture-v1.mjs','tests/music-discovery-browser-v1.mjs'];
const harnessHashes=Object.fromEntries(harnessFiles.map(file=>[file,digest(resolve(file))]));
const f=await startMusicDiscoveryFixture();let browser,activePage,checks=0;
const productionFiles=['assets/js/music-discovery-v1.js','assets/css/music-discovery-v1.css','assets/js/music-chat-v1.js','assets/js/music-session-v1.js','assets/js/music-listening-v1.js','assets/js/profile-music-discovery-v1.js','assets/css/profile-music-discovery-v1.css','chat.js','chat-media-research-v1.js','chat-media-research-v1.css','profile.php','media.php','includes/artist-music-v185.php','includes/permissions.php','includes/music-discovery-v1.php','includes/music-discovery-profile-v1.php','includes/agent-media-research-v1.php','includes/agent-media-research-followup-v1.php','includes/agent-initiative-youtube-playlist-v1.php','api/music-discovery-v1.php','api/media-research-v1.php','tests/fixtures/music-discovery-v1.php'];
const copiedSourceHashes=Object.fromEntries(productionFiles.map(file=>[file,digest(join(f.root,file))]));
const evidence=[],screenshots=[],errors=[],allRequests=[];
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;evidence.push(label);};
const ok=(value,label)=>{assert.ok(value,label);checks++;evidence.push(label);};
const count=table=>Number(f.readDb('SELECT COUNT(*) AS n FROM '+table)[0].n);
const panel=page=>page.locator('[data-music-discovery]');
const result=page=>page.locator(`[data-music-result-id="${f.seed.result.result_id}"]`);
const origin=(page,index=0)=>result(page).locator('.vp3-music-item').nth(index);
const body=request=>{try{return request.postDataJSON();}catch(_){return {};}};
const responseFor=(page,action,accept=()=>true)=>page.waitForResponse(response=>response.url().endsWith(musicDiscoveryRoute)&&body(response.request()).action===action&&accept(body(response.request())));
const researchResponse=(page,action,intent)=>page.waitForResponse(response=>response.url().endsWith('/api/media-research-v1.php')&&body(response.request()).action===action&&(!intent||body(response.request()).intent===intent));
const reader=page=>page.locator('[data-research-reader]');
const followupClick=async(page,control,intent,{staged=false,status=200}={})=>{
  const pending=researchResponse(page,'followup',intent);await control.click();const response=await pending;const data=await response.json();
  equal(response.status(),status,'Actual research '+intent+' has current server authority');equal(data.ok,status===200);
  if(status!==200){await reader(page).waitFor({state:'hidden'});return data;}
  if(staged)await reader(page).waitFor({state:'hidden'});else await reader(page).locator('[data-research-followup]').waitFor({state:'visible'});
  equal(data.followup.intent,intent);return data.followup;
};
const idle=async page=>page.waitForFunction(()=>document.querySelector('[data-music-discovery]')?.getAttribute('aria-busy')==='false');
const readClick=async(page,control,action='read',accept=()=>true)=>{
  // WebKit can finish automatic scrolling with this control behind the composer.
  // Require the same stable, unobscured geometry as the retained keyboard/capture checks.
  await show(control);await stable(page,control);
  const pending=responseFor(page,action,accept);await control.click();const response=await pending;const data=await response.json();equal(response.status(),200,'Actual '+action+' response succeeds');equal(data.ok,true);await idle(page);equal(await panel(page).locator('.vp3-discovery-status.is-error').count(),0,'Actual '+action+' response is accepted by the production renderer');return data;
};
const open=async(page,index=0,album=false)=>{
  const data=await readClick(page,origin(page,index).locator(album?'[data-discovery-album]':'[data-discovery-explore]'));
  await panel(page).locator('h4').waitFor();return data;
};
const show=async locator=>locator.evaluate(node=>node.scrollIntoView({block:'center',behavior:'instant'}));
const showStart=async locator=>locator.evaluate(node=>node.scrollIntoView({block:'start',behavior:'instant'}));
const stable=async(page,locator,{focus=false}={})=>{
  await page.evaluate(()=>document.fonts.ready);
  return page.waitForFunction(({element,focus})=>{
    if(!element?.isConnected)return false;const box=element.getBoundingClientRect(),thread=element.closest('#chatThread');
    const top=thread?Math.max(thread.getBoundingClientRect().top,document.querySelector('.fixture-top,.chat-topbar')?.getBoundingClientRect().bottom||0):0;
    const footer=thread?document.querySelector('#chatComposerShell')?.getBoundingClientRect().top:innerHeight;
    const x=box.left+box.width/2,y=box.top+Math.min(box.height/2,22),hit=document.elementFromPoint(x,y);
    const key=[box.top,box.bottom,box.left,box.right,document.scrollingElement?.scrollTop,thread?.scrollTop].join(':');
    const previous=element.__discoveryStable;element.__discoveryStable={key,frames:previous?.key===key?previous.frames+1:0};
    return (!focus||document.activeElement===element)&&element.__discoveryStable.frames>=5&&box.top>=top-1&&box.top+Math.min(box.height,44)<=Math.min(innerHeight,footer||innerHeight)&&box.left>=-1&&box.right<=innerWidth+1&&(hit===element||element.contains(hit));
  },{element:await locator.elementHandle(),focus},{polling:'raf',timeout:15000});
};
const capture=async(page,name,anchor)=>{
  if(anchor)await stable(page,anchor);
  await page.screenshot({path:join(artifacts,name),fullPage:false});screenshots.push(name);
};
const geometry=async(page,label,root=panel(page))=>{
  const value=await root.evaluate(element=>({viewport:innerWidth,width:document.documentElement.scrollWidth,client:element.clientWidth,scroll:element.scrollWidth,
    problems:[...element.querySelectorAll('*')].filter(n=>n.getClientRects().length).flatMap(n=>{
      const style=getComputedStyle(n),box=n.getBoundingClientRect(),out=[];
      if(['auto','scroll'].includes(style.overflowY)&&n.scrollHeight>n.clientHeight+2)out.push('nested scroll '+n.className);
      if(n.matches('button,a,input,summary')&&box.height<43.5)out.push('small action '+n.textContent.trim().slice(0,60)+' '+box.height);
      return out;
    })}));
  ok(value.width<=value.viewport+1,label+' document fits the viewport');ok(value.scroll<=value.client+1,label+' content wraps');equal(value.problems,[],label+' uses normal scrolling and44px actions');evidence.push({label,geometry:value});
};
const contextFor=async(width,height)=>{
  const context=await browser.newContext({viewport:{width,height},hasTouch:width<600,extraHTTPHeaders:{'X-User':'11'}});
  await context.addCookies(f.cookie.split(';').map(part=>{const [name,...value]=part.trim().split('=');return {name,value:value.join('='),url:f.base};}));
  // External thumbnail transport only; all music/profile/research/player APIs
  // and browser controllers are the copied production source.
  await context.route('https://i.ytimg.com/**',route=>route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="120" height="120"><rect width="120" height="120" fill="#315a83"/></svg>'}));
  return context;
};
const pageFor=async(context)=>{
  const page=await context.newPage();activePage=page;page.on('pageerror',error=>errors.push(error.message));
  page.on('request',request=>{if(request.url().startsWith(f.base))allRequests.push({url:new URL(request.url()).pathname,...body(request)});});
  equal((await page.goto(f.base+'/chat.php?conversation_id=42&agent_id=7')).status(),200,'Actual Chat opens');
  await page.waitForFunction(()=>window.VP3_MUSIC_DISCOVERY_V1&&window.VP3_MUSIC_SESSION_V1&&window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()&&window.STONEFELLOW_CHAT_CONTINUITY.conversationId()===42);
  await origin(page).locator('[data-discovery-explore]').waitFor();return page;
};
const nativeDestination=async(context,page,link,target,label)=>{
  const before=count('track_play_sessions'),pending=context.waitForEvent('page');await link.click();const destination=await pending;activePage=destination;
  destination.on('pageerror',error=>errors.push(error.message));await destination.waitForLoadState('load');
  const exact=destination.locator('#'+target);await exact.waitFor();await stable(destination,exact,{focus:true});
  equal(await exact.evaluate(n=>document.activeElement===n),true,label+' focuses the exact canonical target');
  ok(!new URL(destination.url()).hash,label+' consumes only the exact arrival fragment');
  ok(await destination.locator('[data-profile-music]').isVisible(),label+' opens Music directly');
  equal(await destination.locator('[data-profile-music] audio').evaluateAll(nodes=>nodes.every(n=>n.paused&&!n.autoplay&&n.preload==='none')),true,label+' native destination does not autoplay');
  equal(count('track_play_sessions'),before,label+' native destination creates no listening event');
  await geometry(destination,label,destination.locator('[data-profile-music]'));
  const tabs=await destination.locator('.profile-tabs button').evaluateAll(nodes=>nodes.filter(n=>n.getClientRects().length).map(n=>({label:n.textContent.trim(),height:n.getBoundingClientRect().height})));
  ok(tabs.every(tab=>tab.height>=43.5),label+' native profile tabs have44px targets: '+JSON.stringify(tabs));
  await capture(destination,'native-'+label+'.png',exact);await destination.close();await page.bringToFront();activePage=page;
};

try{
  const launch={headless:true};if(engine==='chromium'&&process.env.MUSIC_DISCOVERY_CHROMIUM_EXECUTABLE)launch.executablePath=process.env.MUSIC_DISCOVERY_CHROMIUM_EXECUTABLE;
  browser=await playwright[engine].launch(launch);
  const quietCounts=['track_play_sessions','track_play_events','vp3_youtube_playback_v1','vp3_youtube_playlist_plays_v1','music_session_requests_v1','media_research_saved_v1'].map(count);
  for(const [width,height,label]of [[1440,1000,'desktop'],[390,844,'phone390'],[320,740,'phone320']]){
    const context=await contextFor(width,height),page=await pageFor(context);
    equal(await result(page).locator('.vp3-music-item').count(),4,label+' original result is retained');
    await page.locator('#chatInput').fill('Keep my unfinished question '+label);
    const read=await open(page);equal([read.artist.workspace_id,read.artist.artist_user_id],[14,11],label+' follows native artist identity');
    await stable(page,panel(page).locator('h4'),{focus:true});await geometry(page,label+' artist');await capture(page,'artist-'+label+'.png',panel(page).locator('h4'));
    const draftBefore=count('chat_messages');await readClick(page,panel(page).locator('[data-discovery-ask]'),'prompt');
    equal(await page.locator('#chatInput').inputValue(),'Keep my unfinished question '+label,label+' keeps the existing draft');
    await panel(page).locator('[data-discovery-draft]').waitFor();ok((await panel(page).locator('[data-discovery-draft]').textContent()).includes(f.base+'/dawn-ensemble'),label+' proposed question carries the verified absolute artist source');
    equal(count('chat_messages'),draftBefore,label+' asking prepares a draft without sending');
    if(label==='desktop'){await show(panel(page).locator('[data-discovery-draft]'));await capture(page,'preserved-draft-desktop.png',panel(page).locator('[data-discovery-use-question]'));}
    await page.locator('#chatInput').fill('');await readClick(page,panel(page).locator('[data-discovery-use-question]'),'prompt');
    ok((await page.locator('#chatInput').inputValue()).includes('supporting sources'),label+' explicit Add question stages the source-aware question');equal(count('chat_messages'),draftBefore,label+' staged question still requires Send');
    await page.locator('#chatInput').fill('Keep my unfinished question '+label);
    let albumPages=0;while(!await panel(page).locator('[data-discovery-album-id="65"]').count()){
      await readClick(page,panel(page).locator('[data-discovery-more-albums]'));ok(++albumPages<6,label+' album paging terminates');
    }
    const album=await readClick(page,panel(page).locator('[data-discovery-album-id="65"] [data-discovery-view-album]'));
    equal(album.album.id,65,label+' opens an album beyond the former40 cap');
    const ordered=album.recordings.items.map(item=>item.catalog_track_id);equal(ordered.slice(0,4),[265,235,234,233],label+' first album page follows track_number');
    const continuation=await readClick(page,panel(page).locator('[data-discovery-more-recordings]'));
    equal([...ordered,...continuation.recordings.items.map(item=>item.catalog_track_id)],[265,...Array.from({length:35},(_,i)=>235-i)],label+' decreasing album cursor preserves exact order');
    await geometry(page,label+' album continuation');await capture(page,'album-order-'+label+'.png',panel(page).locator('h4'));
    if(label==='desktop')await nativeDestination(context,page,panel(page).getByRole('link',{name:'Open album profile ↗',exact:true}),'music-album-65','album-desktop');
    await open(page);let trackPages=0;while(!await panel(page).locator('[data-discovery-track-id="310"]').count()){
      await readClick(page,panel(page).locator('[data-discovery-more-recordings]'));ok(++trackPages<8,label+' recording paging terminates');
    }
    await nativeDestination(context,page,panel(page).locator('[data-discovery-track-id="310"]').getByRole('link',{name:'Open recording ↗',exact:true}),'music-track-310','track-'+label);
    equal(await page.locator('#chatInput').inputValue(),'Keep my unfinished question '+label,label+' profile navigation leaves the Chat draft intact');
    await open(page);const firstResearch=await readClick(page,panel(page).locator('[data-discovery-research]'),'research');
    equal(firstResearch.items,[],label+' filtered research group is explicitly empty');ok(firstResearch.has_more,label+' empty research group keeps continuation');
    if(label==='phone320')await capture(page,'empty-research-phone320.png',panel(page).locator('h4'));
    const older=await readClick(page,panel(page).locator('[data-discovery-more-research]'),'research');
    equal(older.items.map(item=>item.result_hash),f.researchSeed.matching.map(item=>item.result_hash),label+' exact original research survives beyond30days');
    ok((await panel(page).textContent()).includes('31 days ago')&&(await panel(page).textContent()).includes('Saved for later'),label+' research age and retained state are visible');
    if(label==='desktop')await capture(page,'earlier-research-desktop.png',panel(page).locator('h4'));
    const reading=page.waitForResponse(r=>r.url().endsWith('/api/media-research-v1.php')&&body(r.request()).action==='read');await panel(page).locator('[data-discovery-open-research]').first().click();
    const opened=await reading;equal(opened.status(),200,label+' opens the actual research reader');equal((await opened.json()).research.result_hash,older.items[0].result_hash);
    await page.locator('[data-research-reader]').waitFor({state:'visible'});ok((await page.locator('[data-research-reader]').textContent()).includes(older.items[0].body.slice(0,70)),label+' reader has the substantive original brief');
    await show(page.locator('[data-research-reader] h3').first());await capture(page,'research-reader-'+label+'.png',page.locator('[data-research-reader] h3').first());
    const researchMessages=count('chat_messages');
    const question=await followupClick(page,reader(page).locator('[data-research-ask]'),'ask');
    equal(question.result_hash,older.items[0].result_hash,label+' follow-up binds the original unposted finding');
    equal(await page.locator('#chatInput').inputValue(),'Keep my unfinished question '+label,label+' research follow-up preserves the existing composer');
    ok(question.prompt.includes(older.items[0].checked_at)&&question.prompt.includes(older.items[0].sources[0].url),label+' question carries its exact date and supporting source');
    await geometry(page,label+' research follow-up',reader(page));await showStart(reader(page).locator('[data-research-followup] h4'));
    await capture(page,'research-question-'+label+'.png',reader(page).locator('[data-research-followup] h4'));
    const fallback=await followupClick(page,reader(page).locator('[data-research-videos]'),'videos');
    equal(fallback.mode,'draft',label+' unavailable prepared videos offer an explicit Find videos question');
    equal(await reader(page).locator('[data-research-followup-use]').textContent(),'Find videos in Chat');
    equal(await page.locator('#chatInput').inputValue(),'Keep my unfinished question '+label,label+' video discovery never silently submits a new prompt');
    if(label==='phone390'){await show(reader(page).locator('[data-research-followup-use]'));await capture(page,'research-find-videos-phone390.png',reader(page).locator('[data-research-followup-use]'));}
    const artist=await followupClick(page,reader(page).locator('[data-research-artist]'),'artist');
    equal([artist.artist.workspace_id,artist.artist.artist_user_id],[14,11],label+' research Explore artist follows canonical native provenance');
    equal(await reader(page).locator('[data-research-artist-link]').getAttribute('href'),f.base+'/dawn-ensemble');
    if(label==='phone320'){await showStart(reader(page).locator('[data-research-followup] h4'));await capture(page,'research-artist-phone320.png',reader(page).locator('[data-research-followup] h4'));}
    await followupClick(page,reader(page).locator('[data-research-ask]'),'ask');await page.locator('#chatInput').fill('');
    const staged=await followupClick(page,reader(page).locator('[data-research-followup-use]'),'ask',{staged:true});
    equal(await page.locator('#chatInput').inputValue(),staged.prompt,label+' explicit Add question rechecks and stages only the reviewed exact source');
    equal(count('chat_messages'),researchMessages,label+' finding actions do not deliver research or Send a Chat turn');
    await page.locator('#chatInput').fill('Keep my unfinished question '+label);
    const channel=await open(page,1);equal(channel.artist.kind,'youtube_channel');equal(channel.artist.channel_url,null,label+' missing verified channel URL stays explicit');
    equal(await panel(page).locator('[data-discovery-track-id],[data-discovery-album-id]').count(),0,label+' channel does not inherit same-name native catalog');
    equal(await panel(page).getByRole('link',{name:'Open verified video ↗',exact:true}).getAttribute('href'),'https://www.youtube.com/watch?v=vp300000001');
    if(label==='phone390'){await geometry(page,'phone390 channel');await capture(page,'youtube-channel-phone390.png',panel(page).locator('h4'));}
    await panel(page).locator('[data-discovery-close]').click();equal(await origin(page,1).locator('[data-discovery-explore]').evaluate(n=>document.activeElement===n),true,label+' Back to song restores source control focus');
    const duplicate=await open(page,2);equal([duplicate.artist.name,duplicate.artist.workspace_id,duplicate.artist.profile_url],['Dawn Ensemble',15,'/other-dawn'],label+' duplicate artist name keeps its exact source');
    await panel(page).locator('[data-discovery-close]').click();
    if(label==='phone320'){
      const destination=await context.newPage();activePage=destination;equal((await destination.goto(f.base+'/dawn-ensemble?music_track=501#music-track-501')).status(),200);
      await stable(destination,destination.locator('#profileMusicNotice'),{focus:true});equal(await destination.locator('#music-track-501').count(),0,'Unavailable exact native target is not substituted');
      await capture(destination,'native-unavailable-phone320.png',destination.locator('#profileMusicNotice'));await destination.close();activePage=page;
    }
    await context.close();
  }
  equal(['track_play_sessions','track_play_events','vp3_youtube_playback_v1','vp3_youtube_playlist_plays_v1','music_session_requests_v1','media_research_saved_v1'].map(count),quietCounts,'Every browse, draft, source page, reload and research open remains quiet');

  // A private completed result has a direct library destination even without
  // an original assistant message. Prepared videos are read from its exact
  // existing cache, never searched, posted, saved or played by these actions.
  const currentResearch=f.addCurrentResearch(),prepared=f.prepareResearchVideos(currentResearch.reference);
  const preparedBefore=f.snapshot(),preparedPlays=count('track_play_sessions');
  for(const [width,height,label]of [[1440,1000,'desktop'],[390,844,'phone390'],[320,740,'phone320']]){
    const context=await contextFor(width,height),page=await pageFor(context);
    await page.locator('#chatInput').fill('Keep my private research question '+label);
    await page.locator('[data-chat-view-target="player"]').click();
    const listing=researchResponse(page,'list');await page.locator('[data-media-research-open]').click();const library=await (await listing).json();
    equal(library.library.items[0].result_hash,prepared.research.result_hash,label+' current private finding appears first in the actual library');
    const pending=researchResponse(page,'read');await page.locator('[data-research-entry] [data-research-open-result]').first().click();const resultData=await (await pending).json();
    equal([resultData.research.result_hash,resultData.research.delivery,resultData.research.origin.message_id],[prepared.research.result_hash,'private',null],label+' private library result opens without a Chat delivery');
    await reader(page).waitFor({state:'visible'});
    const videos=await followupClick(page,reader(page).locator('[data-research-videos]'),'videos');
    equal(videos.mode,'videos');equal(await reader(page).locator('[data-research-video-link]').evaluateAll(nodes=>nodes.map(node=>node.href)),['https://www.youtube.com/watch?v=vp300000001','https://www.youtube.com/watch?v=vp300000002'],label+' only exact eligible prepared video links are shown');
    equal(await page.locator('#chatInput').inputValue(),'Keep my private research question '+label);
    equal(count('track_play_sessions'),preparedPlays,label+' showing prepared links never starts playback');
    equal(await page.locator('iframe[src*="youtube"]').count(),0,label+' prepared links never instantiate a provider player');
    await geometry(page,label+' prepared videos',reader(page));await showStart(reader(page).locator('[data-research-followup] h4'));
    await capture(page,'research-prepared-videos-'+label+'.png',reader(page).locator('[data-research-followup] h4'));
    if(label==='phone390'){
      f.execute('UPDATE vp3_initiative_youtube_playlist_v1 SET expires_at=1 WHERE run_id=?',[prepared.research.reference.run_id]);
      const expired=await followupClick(page,reader(page).locator('[data-research-videos]'),'videos');equal(expired.mode,'draft');
      equal(await reader(page).locator('[data-research-video-link]').count(),0,'Expired prepared links are withdrawn on the next explicit current check');
      await show(reader(page).locator('[data-research-followup-use]'));await capture(page,'research-expired-videos-phone390.png',reader(page).locator('[data-research-followup-use]'));
      f.execute('UPDATE vp3_initiative_youtube_playlist_v1 SET expires_at=? WHERE run_id=?',[prepared.playlist.expires_at,prepared.research.reference.run_id]);
      await page.locator('#chatInput').fill('');const staged=await followupClick(page,reader(page).locator('[data-research-followup-use]'),'videos');
      // Reauthorization sees the restored prepared cache and now returns links,
      // so it must never stage the older fallback as a question.
      equal(staged.mode,'videos');
      equal(await page.locator('#chatInput').inputValue(),'','A fallback action rechecks current availability instead of staging a stale question');
    }
    if(label==='phone320'){
      f.execute('UPDATE users SET account_allowed=0 WHERE id=11');await followupClick(page,reader(page).locator('[data-research-ask]'),'ask',{status:403});
      equal(await page.locator('[data-research-video-link],[data-research-followup-draft]').count(),0,'Current authority loss removes all private follow-through content');
      await show(page.locator('.vp3-media-research-notice'));await capture(page,'research-authority-withdrawn-phone320.png',page.locator('.vp3-media-research-notice'));
      f.execute('UPDATE users SET account_allowed=1 WHERE id=11');
    }
    await context.close();
  }
  equal(f.snapshot(),preparedBefore,'Research library and follow-through make no durable changes, provider writes, saved items or Chat messages');

  // Native keyboard acceptance uses a separate real320px context. Keep every
  // original mouse journey/capture intact; the research reader is not a modal.
  {
    const context=await contextFor(320,740);context.setDefaultTimeout(30000);context.setDefaultNavigationTimeout(30000);
    const page=await context.newPage();activePage=page;page.on('pageerror',error=>errors.push(error.message));
    const requests=[],bindings=[],focusStates=[];let revoked=false;
    const kind=url=>new URL(url).pathname===musicDiscoveryRoute?'discovery':new URL(url).pathname==='/api/media-research-v1.php'?'research':null;
    page.on('request',request=>{
      if(!request.url().startsWith(f.base))return;const input=body(request) ?? {},endpoint=kind(request.url());
      allRequests.push({url:new URL(request.url()).pathname,action:input.action,intent:input.intent});
      if(endpoint)requests.push({endpoint,action:input.action,intent:input.intent||null});
    });
    try{
      equal((await page.goto(f.base+'/chat.php?conversation_id=42&agent_id=7')).status(),200,'Keyboard320 opens the actual native Chat');
      await page.waitForFunction(()=>window.VP3_MUSIC_DISCOVERY_V1&&window.VP3_MUSIC_SESSION_V1&&window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()&&window.STONEFELLOW_CHAT_CONTINUITY.conversationId()===42);
      await origin(page).locator('[data-discovery-explore]').waitFor();
      const originalDraft='Keep my keyboard research question',before=f.snapshot(),messagesBefore=count('chat_messages');
      const playTables=['track_play_sessions','track_play_events','vp3_youtube_playback_v1','vp3_youtube_playlist_plays_v1','music_session_requests_v1'],playsBefore=playTables.map(count);
      await page.locator('#chatInput').fill(originalDraft);
      await page.evaluate(()=>{
        const identify=node=>{
          for(const [selector,name]of [['[data-discovery-explore]','explore'],['[data-music-discovery] h4','discovery-heading'],['[data-discovery-refresh]','refresh'],['[data-discovery-close]','close'],
            ['[data-chat-view-target="player"]','player'],['[data-media-research-open]','library'],['[data-research-open-result]','open-result'],['[data-research-reader] > h3','reader-heading'],
            ['[data-research-ask]','ask'],['[data-research-videos]','videos'],['[data-research-artist]','artist'],['[data-research-followup-use]','use-question'],['#chatInput','composer']])if(node?.matches(selector))return name;
          return node?.matches('button')&&node.textContent==='Back to Chat'?'back-chat':'other';
        };
        const keys=[];document.addEventListener('keydown',event=>{
          if(['Enter',' ','Tab','Escape'].includes(event.key))keys.push({key:event.key,shift:event.shiftKey,trusted:event.isTrusted,repeat:event.repeat,alt:event.altKey,ctrl:event.ctrlKey,meta:event.metaKey,target:identify(event.target)});
        },{capture:true,passive:true});window.__discoveryKeyboardProbe={keys,focus:()=>identify(document.activeElement)};
      });
      const focus=()=>page.evaluate(()=>window.__discoveryKeyboardProbe.focus());
      const press=async(control,key)=>{
        await control.waitFor({state:'visible'});const target=await control.elementHandle();
        try{await page.waitForFunction(node=>node?.isConnected&&!node.disabled,target);await control.focus();
          await page.waitForFunction(node=>node?.isConnected&&!node.disabled&&document.activeElement===node,target);await page.keyboard.press(key);
        }finally{await target?.dispose();}
      };
      const keyResponse=async(control,key,endpoint,action,intent=null)=>{
        const pending=page.waitForResponse(response=>kind(response.url())===endpoint&&body(response.request()).action===action&&(!intent||body(response.request()).intent===intent));
        await press(control,key);const response=await pending,data=await response.json(),input=body(response.request());
        const value=endpoint==='discovery'?data:action==='list'?data.library:action==='read'?data.research:data.followup;
        bindings.push({endpoint,action,intent,status:response.status(),ok:data.ok,requestScope:[input.agent_id,input.conversation_id],requestReference:input.reference||null,requestHash:input.result_hash||null,
          responseScope:value?[value.owner_user_id,value.agent_id,value.conversation_id]:null,reference:value?.reference||null,hash:value?.result_hash||null});
        return {status:response.status(),data};
      };
      const researchIdle=()=>page.waitForFunction(()=>document.querySelector('[data-media-research-library]')?.getAttribute('aria-busy')==='false');
      const openPrepared=async()=>{
        await press(page.locator('[data-chat-view-target="player"]'),'Enter');await page.waitForFunction(()=>document.querySelector('#chatThread')?.dataset.view==='player');
        const listing=await keyResponse(page.locator('[data-media-research-open]'),'Space','research','list');await researchIdle();
        const opened=await keyResponse(page.locator('[data-research-entry] [data-research-open-result]').first(),'Enter','research','read');
        await reader(page).waitFor({state:'visible'});await researchIdle();return {listing,opened};
      };
      const follow=async(intent,key='Enter',use=false)=>{
        const action=reader(page).locator(use?'[data-research-followup-use]':'[data-research-'+(intent==='ask'?'ask':intent==='videos'?'videos':'artist')+']');
        const response=await keyResponse(action,key,'research','followup',intent);
        if(response.status===403)await reader(page).waitFor({state:'hidden'});else if(use)await reader(page).waitFor({state:'hidden'});else{await researchIdle();await reader(page).locator('[data-research-followup]').waitFor({state:'visible'});}
        return response;
      };
      const opener=origin(page).locator('[data-discovery-explore]'),opened=await keyResponse(opener,'Enter','discovery','read');await idle(page);
      equal([opened.status,opened.data.ok,opened.data.origin.selection,opened.data.artist.workspace_id,opened.data.artist.artist_user_id],[200,true,f.seed.selections.native,14,11],'Keyboard320 Enter opens the exact canonical artist through actual HTTP');
      await page.waitForFunction(()=>document.activeElement?.matches('[data-music-discovery] h4'));focusStates.push(await focus());
      equal(focusStates.at(-1),'discovery-heading','Keyboard320 native discovery initially focuses its heading');
      await page.keyboard.press('Tab');focusStates.push(await focus());equal(focusStates.at(-1),'refresh','Keyboard320 native Tab reaches Refresh discovery');
      await page.keyboard.press('Tab');focusStates.push(await focus());equal(focusStates.at(-1),'close','Keyboard320 native Tab reaches Back to song');
      await page.keyboard.press('Shift+Tab');focusStates.push(await focus());equal(focusStates.at(-1),'refresh','Keyboard320 native Shift+Tab returns to Refresh discovery');
      await page.keyboard.press('Escape');await panel(page).waitFor({state:'detached'});focusStates.push(await focus());
      equal({panels:await panel(page).count(),expanded:await opener.getAttribute('aria-expanded'),focused:await opener.evaluate(node=>document.activeElement===node)},{panels:0,expanded:'false',focused:true},'Keyboard320 native Escape closes discovery and restores the exact current opener');
      const first=await openPrepared();
      equal([first.listing.data.library.items[0].reference,first.listing.data.library.items[0].result_hash],[prepared.research.reference,prepared.research.result_hash],'Keyboard320 native Space opens the current private finding in Research library');
      equal([first.opened.data.research.reference,first.opened.data.research.result_hash,first.opened.data.research.delivery,first.opened.data.research.origin.message_id],[prepared.research.reference,prepared.research.result_hash,'private',null],'Keyboard320 native Enter opens the exact unposted research result');
      await page.waitForFunction(()=>document.activeElement?.matches('[data-research-reader] > h3'));focusStates.push(await focus());
      await page.keyboard.press('Tab');focusStates.push(await focus());equal(focusStates.at(-1),'ask','Keyboard320 native Tab reaches Ask a follow-up from the reader heading');
      const asked=await follow('ask'),question=asked.data.followup;
      equal([question.mode,question.reference,question.result_hash],['draft',prepared.research.reference,prepared.research.result_hash],'Keyboard320 native Ask binds the exact current saved evidence');
      ok(question.prompt.includes(prepared.research.checked_at)&&question.prompt.includes(prepared.research.sources[0].url),'Keyboard320 proposed question retains its checked date and supporting source');
      const askDraft=await page.locator('#chatInput').inputValue();equal(askDraft,originalDraft,'Keyboard320 Ask preserves the existing composer draft');
      const videos=(await follow('videos','Space')).data.followup,videoUrls=['https://www.youtube.com/watch?v=vp300000001','https://www.youtube.com/watch?v=vp300000002'];
      equal([videos.mode,videos.videos.map(video=>video.url)],['videos',videoUrls],'Keyboard320 native Space returns only the exact eligible prepared videos');
      equal(await reader(page).locator('[data-research-video-link]').evaluateAll(nodes=>nodes.map(node=>node.href)),videoUrls,'Keyboard320 prepared video links match the actual current response');
      const artist=(await follow('artist')).data.followup;
      equal([artist.mode,artist.artist.workspace_id,artist.artist.artist_user_id],['artist',14,11],'Keyboard320 native Explore artist keeps canonical native identity');
      const artistHref=await reader(page).locator('[data-research-artist-link]').getAttribute('href');equal(artistHref,f.base+'/dawn-ensemble','Keyboard320 artist action exposes the exact available native profile');
      await press(page.getByRole('button',{name:'Back to Chat',exact:true}),'Enter');await page.waitForFunction(()=>document.querySelector('#chatThread')?.dataset.view==='chat'&&document.activeElement?.id==='chatInput');focusStates.push(await focus());
      equal({focus:focusStates.at(-1),draft:await page.locator('#chatInput').inputValue(),readerVisible:await reader(page).isVisible()},{focus:'composer',draft:originalDraft,readerVisible:false},'Keyboard320 native Back to Chat restores composer focus and keeps the draft');
      const second=await openPrepared();
      equal([second.opened.data.research.reference,second.opened.data.research.result_hash],[prepared.research.reference,prepared.research.result_hash],'Keyboard320 reopening retains the same exact private research');
      const askedAgain=(await follow('ask')).data.followup;
      equal(askedAgain.prompt,question.prompt,'Keyboard320 a new native Ask rechecks and returns the same sourced question');
      await page.locator('#chatInput').fill('');const staged=(await follow('ask','Enter',true)).data.followup;
      equal({mode:staged.mode,reference:staged.reference,hash:staged.result_hash,prompt:await page.locator('#chatInput').inputValue(),returnedPrompt:staged.prompt},{mode:'draft',reference:prepared.research.reference,hash:prepared.research.result_hash,prompt:question.prompt,returnedPrompt:question.prompt},'Keyboard320 explicit native Add question freshly authorizes and stages the exact returned prompt');
      await page.waitForFunction(()=>document.querySelector('#chatThread')?.dataset.view==='chat'&&document.activeElement?.id==='chatInput');focusStates.push(await focus());
      equal(focusStates.at(-1),'composer','Keyboard320 explicit question staging returns focus to the Chat composer');
      const third=await openPrepared();
      equal([third.opened.data.research.reference,third.opened.data.research.result_hash],[prepared.research.reference,prepared.research.result_hash],'Keyboard320 current reader opens the same finding before authority withdrawal');
      f.execute('UPDATE users SET account_allowed=0 WHERE id=11');revoked=true;const denied=await follow('ask');
      equal([denied.status,denied.data.ok],[403,false],'Keyboard320 native follow-up enforces actual current authority');
      equal({visible:await reader(page).isVisible(),privateNodes:await page.locator('[data-research-video-link],[data-research-followup-draft],[data-research-artist-link]').count()},{visible:false,privateNodes:0},'Keyboard320 authority withdrawal clears the private reader and its actions');
      equal(await page.locator('#chatInput').inputValue(),staged.prompt,'Keyboard320 denied follow-up keeps the explicitly staged composer draft');
      f.execute('UPDATE users SET account_allowed=1 WHERE id=11');revoked=false;
      const after=f.snapshot();equal(after,before,'Keyboard320 browsing and follow-through leave every durable server table unchanged');
      equal(count('chat_messages'),messagesBefore,'Keyboard320 native follow-up and staging never Send a Chat turn');
      equal(playTables.map(count),playsBefore,'Keyboard320 native navigation never creates playback or queue receipts');
      const baseBinding={requestScope:[7,42],responseScope:[11,7,42],status:200,ok:true,requestReference:null,requestHash:null,reference:null,hash:null};
      const listing={...baseBinding,endpoint:'research',action:'list',intent:null},readBinding={...baseBinding,endpoint:'research',action:'read',intent:null,requestReference:prepared.research.reference,reference:prepared.research.reference,hash:prepared.research.result_hash};
      const followBinding=intent=>({...readBinding,action:'followup',intent,requestHash:prepared.research.result_hash});
      const expectedBindings=[{...baseBinding,endpoint:'discovery',action:'read',intent:null},listing,readBinding,followBinding('ask'),followBinding('videos'),followBinding('artist'),
        listing,readBinding,followBinding('ask'),followBinding('ask'),listing,readBinding,{...followBinding('ask'),status:403,ok:false,responseScope:null,reference:null,hash:null}];
      equal({requests,bindings},{requests:expectedBindings.map(({endpoint,action,intent})=>({endpoint,action,intent})),bindings:expectedBindings},'Keyboard320 all13 real HTTP requests retain exact scope references hashes and current response status');
      const keys=await page.evaluate(()=>window.__discoveryKeyboardProbe.keys);
      const expectedKeys=[['Enter',false,'explore'],['Tab',false,'discovery-heading'],['Tab',false,'refresh'],['Tab',true,'close'],['Escape',false,'refresh'],
        ['Enter',false,'player'],[' ',false,'library'],['Enter',false,'open-result'],['Tab',false,'reader-heading'],['Enter',false,'ask'],[' ',false,'videos'],['Enter',false,'artist'],['Enter',false,'back-chat'],
        ['Enter',false,'player'],[' ',false,'library'],['Enter',false,'open-result'],['Enter',false,'ask'],['Enter',false,'use-question'],
        ['Enter',false,'player'],[' ',false,'library'],['Enter',false,'open-result'],['Enter',false,'ask']]
        .map(([key,shift,target])=>({key,shift,target,trusted:true,repeat:false,alt:false,ctrl:false,meta:false}));
      equal(keys,expectedKeys,'Keyboard320 records the exact22 trusted native Enter Space Tab Shift+Tab Escape inputs');
      const playerState={pages:context.pages().length,youtubeFrames:await page.locator('iframe[src*="youtube"]').count(),playing:await page.locator('audio').evaluateAll(nodes=>nodes.filter(node=>!node.paused).length)};
      equal(playerState,{pages:1,youtubeFrames:0,playing:0},'Keyboard320 reader actions open no popup provider player or implicit audio');
      const hashValue=value=>createHash('sha256').update(JSON.stringify(value)).digest('hex');
      evidence.push({label:'keyboard phone320',keyboardJourney:{version:1,viewport:[320,740],keys,focusStates,requests,bindings,reference:prepared.research.reference,resultHash:prepared.research.result_hash,
        checkedAt:prepared.research.checked_at,sourceUrl:prepared.research.sources[0].url,videoUrls,artistUrl:artistHref,expectedArtistUrl:f.base+'/dawn-ensemble',
        originalDraft,retainedDraft:askDraft,stagedPrompt:staged.prompt,deniedDraft:await page.locator('#chatInput').inputValue(),beforeSha256:hashValue(before),afterSha256:hashValue(after),
        messagesBefore,messagesAfter:count('chat_messages'),playsBefore,playsAfter:playTables.map(count),playerState,readerWithdrawn:!await reader(page).isVisible()}});
    }finally{if(revoked)f.execute('UPDATE users SET account_allowed=1 WHERE id=11');await context.close();}
  }

  const context=await contextFor(1440,1000),page=await pageFor(context);
  const playlist=page.locator(`[data-music-playlist-id="${f.seed.playlist.playlist.id}"]`);
  const playlistRead=await readClick(page,playlist.locator('.vp3-music-item [data-discovery-explore]').first());
  equal([playlistRead.origin.selection.kind,playlistRead.origin.selection.playlist_id],['playlist',f.seed.playlist.playlist.id],'Saved playlist discovery retains its exact current private selector');
  await open(page);
  let release,arrived;const held=new Promise(resolve=>arrived=resolve);
  const delayed=async route=>{const actual=await route.fetch();arrived();await new Promise(resolve=>release=resolve);try{await route.fulfill({response:actual});}catch(_){}};
  await page.route('**/api/music-discovery-v1.php',delayed);await panel(page).locator('[data-discovery-refresh]').click();await held;
  await page.locator('#chatInput').fill('Typing while a read is pending');release();await idle(page);await page.unroute('**/api/music-discovery-v1.php',delayed);
  equal(await page.locator('#chatInput').evaluate(n=>document.activeElement===n),true,'Delayed discovery does not steal later composer focus');
  equal(await page.locator('#chatInput').inputValue(),'Typing while a read is pending');
  let fail=true;const lost=async route=>{if(fail){fail=false;await route.fetch();await route.abort('failed');}else await route.continue();};
  await page.route('**/api/music-discovery-v1.php',lost);await panel(page).locator('[data-discovery-refresh]').click();await panel(page).locator('[data-discovery-retry]').waitFor();
  await capture(page,'read-retry-desktop.png',panel(page).locator('[data-discovery-retry]'));await readClick(page,panel(page).locator('[data-discovery-retry]'));await page.unroute('**/api/music-discovery-v1.php',lost);

  const playBefore=count('track_play_sessions');const native=panel(page).locator('[data-discovery-track-id="141"]');
  const played=await readClick(page,native.locator('[data-discovery-play]'),'play');equal(played.media_playback.track_id,41,'Explicit discovery Play preserves exact native source');
  await native.locator('[data-discovery-show-player]').waitFor();
  await page.waitForFunction(()=>[...document.querySelectorAll('audio.chat-audio-player')].some(audio=>audio.readyState>=2));
  if(!await page.evaluate(()=>[...document.querySelectorAll('audio.chat-audio-player')].some(audio=>!audio.paused))){const toggle=page.locator('#chatNowPlayingToggle');await toggle.click();}
  await page.waitForFunction(()=>[...document.querySelectorAll('audio.chat-audio-player')].some(audio=>!audio.paused&&window.VP3MusicListeningV1.attach(audio)?.receipt?.()));
  equal(count('track_play_sessions'),playBefore+1,'Only explicit Play creates the actual native listening receipt');
  await page.waitForFunction(()=>{const image=document.getElementById('chatNowPlayingCover');return image&&!image.hidden&&image.complete&&image.naturalWidth>0;});
  ok(await page.locator('#chatNowPlayingCover').evaluate(image=>image.naturalWidth>0),'Actual Player cover renders successfully through the production media route');
  await show(native.locator('[data-discovery-show-player]'));await capture(page,'explicit-player-desktop.png',native.locator('[data-discovery-show-player]'));
  await page.locator('#chatNowPlayingToggle').click();

  // Open the established Player/session controller and let an actual native
  // receipt advance its canonical session while discovery remains visible.
  await page.locator('[data-chat-view-target="player"]').click();await page.locator('[data-music-session-open]').click();
  const sessionPanel=page.locator('[data-chat-view="player"] [data-music-session]');await sessionPanel.waitFor({state:'visible'});
  const receiptCheckpoint=page.waitForResponse(response=>response.url().endsWith('/api/music-session-v1.php')&&body(response.request()).action==='checkpoint'&&Boolean(body(response.request()).receipt));
  await sessionPanel.getByRole('button',{name:/^(Resume|Play) session$/,exact:true}).click();
  await sessionPanel.locator('[data-music-state="playing"],[data-music-state="blocked"]').waitFor();
  if(await sessionPanel.locator('[data-music-state="blocked"]').count())await page.locator('#chatNowPlayingToggle').click();
  await page.waitForFunction(()=>window.VP3_MUSIC_CHAT_V1.queueSnapshot?.()?.receipt);
  equal((await receiptCheckpoint).status(),200,'Playing receipt reaches the canonical session checkpoint before explicit discovery');
  await page.waitForFunction(()=>document.querySelector('[data-chat-view="player"] [data-music-session]')?.getAttribute('aria-busy')==='false');
  const sessionOpen=await readClick(page,sessionPanel.locator('.vp3-music-item [data-discovery-explore]').first());
  equal(sessionOpen.origin.selection.kind,'session','Playing session exposes its canonical selector');
  const startRevision=sessionOpen.origin.selection.revision,reads=allRequests.filter(r=>r.url===musicDiscoveryRoute).length;
  const samePanel=await panel(page).elementHandle();
  const playingAudio=await page.evaluateHandle(()=>[...document.querySelectorAll('audio.chat-audio-player')].find(audio=>!audio.paused));
  const checkpoint=page.waitForResponse(response=>response.url().endsWith('/api/music-session-v1.php')&&body(response.request()).action==='checkpoint'&&body(response.request()).entries?.length===2,{timeout:35000});
  await sessionPanel.locator('.vp3-music-item').first().getByRole('button',{name:'Add to queue',exact:true}).click();
  equal((await checkpoint).status(),200,'An explicit queue append receives an actual saved-session checkpoint');
  await page.waitForFunction(()=>document.querySelector('[data-music-discovery]')?.getAttribute('aria-busy')==='false');
  ok(await samePanel.evaluate(n=>n.isConnected),'Acknowledged same-song checkpoint preserves the open discovery panel');
  ok(await playingAudio.evaluate(n=>n.isConnected&&!n.paused),'Session checkpoint keeps the actual current native audio playing');
  equal(allRequests.filter(r=>r.url===musicDiscoveryRoute).length,reads,'Same-song session checkpoint makes no discovery request');
  const updated=await readClick(page,panel(page).locator('[data-discovery-refresh]'));ok(updated.origin.selection.revision>startRevision,'Next explicit discovery action uses the acknowledged current session revision');
  await capture(page,'session-checkpoint-desktop.png',panel(page).locator('h4'));
  await page.locator('#chatNowPlayingToggle').click();await page.locator('[data-chat-view-target="chat"]').click();await open(page);
  f.execute('UPDATE users SET account_allowed=0 WHERE id=11');const denied=responseFor(page,'read');await panel(page).locator('[data-discovery-refresh]').click();equal((await denied).status(),403,'Current account revocation is enforced on refresh');
  await page.waitForFunction(()=>!document.querySelector('[data-music-discovery] [data-discovery-track-id]'));
  ok(!(await panel(page).textContent()).includes('Album 65'),'Authority withdrawal clears earlier catalog details');await show(panel(page).locator('h4'));await capture(page,'authority-withdrawn-desktop.png',panel(page).locator('h4'));
  f.execute('UPDATE users SET account_allowed=1 WHERE id=11');await open(page);
  let releaseScope,reachedScope;const scopeReached=new Promise(resolve=>reachedScope=resolve);
  const delayedScope=async route=>{const actual=await route.fetch();reachedScope();await new Promise(resolve=>releaseScope=resolve);try{await route.fulfill({response:actual});}catch(_){}};
  await page.route('**/api/music-discovery-v1.php',delayedScope);await panel(page).locator('[data-discovery-refresh]').click();await scopeReached;
  equal(await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY.openConversation(43)),true,'Actual Chat continuity opens another owned conversation');
  releaseScope();await page.unroute('**/api/music-discovery-v1.php',delayedScope);await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY.conversationId()===43);
  equal(await panel(page).count(),0,'A delayed old-Chat response cannot restore discovery in the new conversation');
  await context.close();
  equal(errors,[],'Actual discovery, native profile, research and Player controllers have no JavaScript errors');
  ok(!/Fatal error|Uncaught (?:Error|PDOException|TypeError)/.test(f.logs),'All actual HTTP dependencies are present');
  equal(Object.fromEntries(productionFiles.map(file=>[file,digest(resolve(file))])),copiedSourceHashes,'Qualified production files are the exact copied bytes exercised throughout this browser run');
  equal(Object.fromEntries(harnessFiles.map(file=>[file,digest(resolve(file))])),harnessHashes,'The running fixture and browser assertions remained frozen');
  const sourceHashes={...copiedSourceHashes,...harnessHashes};
  writeFileSync(join(artifacts,'evidence.json'),JSON.stringify({engine,checks,skips:0,screenshots,evidence,sourceHashes,fixtureHostSha256:digest(join(f.root,'chat.php'))},null,2));
  console.log(`MUSIC_DISCOVERY_BROWSER_V1=PASS ${engine}; ${checks} checks; ${screenshots.length} screenshots; zero skips`);
}catch(error){
  if(activePage&&!activePage.isClosed()){await activePage.screenshot({path:join(artifacts,'failure.png')}).catch(()=>{});writeFileSync(join(artifacts,'failure-dom.txt'),await activePage.locator('body').innerText().catch(()=>''));}
  writeFileSync(join(artifacts,'failure.json'),JSON.stringify({error:String(error.stack||error),checks,errors,requests:allRequests.slice(-30),logs:f.logs.slice(-14000)},null,2));throw error;
}finally{await browser?.close();f.close();}
