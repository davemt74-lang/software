import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {mkdirSync,writeFileSync} from 'node:fs';
import {resolve,join} from 'node:path';
import {startMusicPerformanceFixture,startMusicPerformanceDestinationFixture,performanceRoute} from './music-performance-fixture-v1.mjs';

const playwright=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const browserName=process.env.MUSIC_PERFORMANCE_BROWSER||'chromium';
assert.ok(['chromium','webkit'].includes(browserName));
const artifacts=resolve(process.env.MUSIC_PERFORMANCE_ARTIFACT_DIR||`artifacts/music-performance-v1/${browserName}`);
mkdirSync(artifacts,{recursive:true});
const f=await startMusicPerformanceFixture(),native=await startMusicPerformanceDestinationFixture();
let browser,checks=0;const evidence=[],screenshots=[],errors=[];
const watchErrors=(page,label)=>page.on('pageerror',error=>{
  const detail={page:label,url:page.url(),message:error.message,stack:error.stack,afterCheck:checks};
  errors.push(detail);console.error('MUSIC_PERFORMANCE_PAGE_ERROR '+JSON.stringify(detail));
});
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;evidence.push(label);};
const ok=(a,label)=>{assert.ok(a,label);checks++;evidence.push(label);};
const launch={headless:true};
if(browserName==='chromium'&&process.env.MUSIC_PERFORMANCE_CHROMIUM_EXECUTABLE)launch.executablePath=process.env.MUSIC_PERFORMANCE_CHROMIUM_EXECUTABLE;
const count=async table=>Number((await f.rows('SELECT COUNT(*) AS n FROM '+table))[0].n);
const query='Show my artist performance for workspace 330 for the last 7 days';
const plan={operation:'music_performance_read',ids:['music.performance.read'],workspace_id:330,view:'dated',period:'7d',timezone:'America/Phoenix',channel:'all',traffic:'audience'};
const ready=page=>page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady?.());
const cardReady=page=>page.waitForFunction(()=>document.querySelector('.vp3-music-performance')?.dataset.performanceState==='ready');
const send=async(page,text)=>{await page.locator('#chatInput').fill(text);await page.locator('#sendChatButton').click();};
const capture=async(page,name,anchor=null)=>{
  if(anchor)await anchor.evaluate(async node=>{
    node.scrollIntoView({block:'start'});
    await new Promise((resolve,reject)=>{
      const started=performance.now();let previous=null,stable=0;
      const check=now=>{
        const top=node.getBoundingClientRect().top;
        stable=previous!==null&&Math.abs(previous-top)<.1?stable+1:0;previous=top;
        if(stable>=4&&now-started>=100)resolve();
        else if(now-started>3000)reject(new Error('The normal Chat scroll did not settle before capture.'));
        else requestAnimationFrame(check);
      };
      requestAnimationFrame(check);
    });
  });
  await page.screenshot({path:join(artifacts,name),fullPage:false});screenshots.push(name);
};
const geometry=async(page,card,label)=>{
  const result=await card.evaluate(node=>({viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,
    cardWidth:node.getBoundingClientRect().width,cardScroll:node.scrollWidth,cardClient:node.clientWidth,
    controls:[...node.querySelectorAll('button,.vp3-performance-actions>a,summary,.vp3-performance-next>a')].map(n=>({text:n.textContent,height:n.getBoundingClientRect().height}))}));
  ok(result.documentWidth<=result.viewport+1,label+' has no document horizontal overflow');
  ok(result.cardScroll<=result.cardClient+1,label+' wraps report content within the card');
  ok(result.cardWidth>=Math.min(280,result.viewport-70),label+' report occupies the content column rather than the avatar column');
  ok(result.controls.every(x=>x.height>=44),label+' controls and disclosures have44px targets');
  evidence.push({label,geometry:result});
};
const mountActivityCenter=async page=>{
  await page.evaluate(()=>{
    const cfg=window.STONEFELLOW_CHAT;
    window.STONEFELLOW_NOTIFICATION_DRAWER={endpoint:'/api/_fixture-notifications.php',topOfMindEndpoint:'/api/agent-top-of-mind-v1.php',
      userId:cfg.userId,agentId:cfg.agentId,csrf:cfg.csrf,workingAttentionBinding:cfg.workingAttentionBinding};
    const menu=document.createElement('div');menu.id='chatNotificationMenu';
    const button=document.createElement('button');button.id='chatNotificationButton';button.type='button';button.className='chat-icon-button';button.textContent='○';button.setAttribute('aria-label','Activity Center');menu.append(button);
    const actions=document.createElement('div');actions.className='chat-topbar-actions';
    const profile=document.createElement('div');profile.id='chatProfileMenu';actions.append(menu,profile);document.querySelector('.chat-topbar').append(actions);
  });
  for(const file of ['agent-top-of-mind-v1.css','chat-notifications-drawer-v240.css'])await page.addStyleTag({url:f.base+'/'+file});
  for(const file of ['chat-notifications-drawer-v240.js','agent-top-of-mind-v1.js'])await page.addScriptTag({url:f.base+'/'+file});
};
const barrier=()=>{let release;const promise=new Promise(resolve=>release=resolve);return {promise,release};};
const waitForGate=async(gate,label)=>{let timer;try{return await Promise.race([gate.promise,new Promise((_,reject)=>{
  timer=setTimeout(()=>reject(new Error(label+' did not reach the actual HTTP boundary.')),20000);
})]);}finally{clearTimeout(timer);}};
try{
  await f.plan(query,plan);
  browser=await playwright[browserName].launch(launch);
  const context=await browser.newContext({viewport:{width:1440,height:1000},timezoneId:'America/Phoenix'}),page=await context.newPage();
  watchErrors(page,'original Chat');
  const requests=[],turns=[];
  page.on('request',r=>{if(new URL(r.url()).pathname===performanceRoute&&r.method()==='POST')requests.push(r.postDataJSON());});
  page.on('response',async r=>{if(r.url().includes('/api/chat-v236.php')&&r.request().postDataJSON()?.action==='send'){try{turns.push(await r.json());}catch{}}});
  equal((await page.goto(f.base+'/chat.php?conversation_id=14')).status(),200,'Actual Chat shell opens');await ready(page);
  const before=await count('chat_messages');await send(page,query);await cardReady(page);
  const card=page.locator('.vp3-music-performance').last();
  await page.waitForFunction(()=>document.querySelector('.vp3-performance-status')?.textContent.includes('Last report'));
  equal(await card.locator('.vp3-performance-metrics strong').allTextContents(),['3','45 s','50%','3'],'Actual typed Chat card shows the canonical native/provider metrics');
  equal(await count('chat_messages'),before+2,'The composer creates one original user/assistant turn');
  equal(requests.filter(x=>x.action==='review').length,1,'One visible live card acknowledges its original display proof');
  const live=turns.find(x=>x.music_performance_v1),report=live.music_performance_v1;
  equal((await f.latest()).reference,report.reference,'The visible result becomes the exact Last report');
  ok((await card.textContent()).includes('no percentage baseline')&&(await card.textContent()).includes('preceding period'),'Comparison includes an honest zero baseline');
  ok(!(await page.locator('.message.assistant').last().locator('.message-text').textContent()).includes('qualified listens'),'Revocable report figures live only inside the canonical card');
  for(const field of ['PRIVATE RIGHTS','private@example.test','PRIVATE-QUERY'])ok(!(await card.textContent()).includes(field),'Card omits private evidence '+field);
  const nativeLink=new URL(await card.locator('.vp3-performance-actions a').getAttribute('href'));
  for(const [key,value] of Object.entries(report.selectors))if(key!=='workspace_id')equal(nativeLink.searchParams.get(key),String(value),'Native action preserves '+key);
  const top=(await f.json('/api/agent-top-of-mind-v1.php?agent_id=7&conversation_id=14&scope=chat',undefined,{'X-VP3-Working-Attention':f.binding})).data;
  equal(top.ok,true,'Actual Top of Mind controller accepts the current owner/Agent/Chat');
  equal(top.state.music_performance_v1.reference,report.reference,'Top of Mind projects the exact reviewed report');
  equal(top.state.music_performance_v1.music_performance_review_v1,undefined,'Top of Mind history never supplies new display proof');
  await mountActivityCenter(page);

  for(const [width,height,label] of [[1440,1000,'desktop'],[390,844,'phone390'],[320,700,'phone320']]){
    await page.setViewportSize({width,height});await card.evaluate(n=>n.scrollIntoView({block:'start'}));await geometry(page,card,label);
    await capture(page,'report-'+label+'.png',card);
    await card.getByText('Source-page activity (2)',{exact:true}).click();
    await card.getByText('Source-page activity (2)',{exact:true}).scrollIntoViewIfNeeded();
    ok((await card.textContent()).includes('Registered site · reported page'),label+' states reported source-page provenance');
    await capture(page,'sources-'+label+'.png',card.getByText('Source-page activity (2)',{exact:true}).locator('..'));
    await card.getByText('Source-page activity (2)',{exact:true}).click();
    const action=card.locator('[data-performance-refresh]');await action.scrollIntoViewIfNeeded();
    await card.locator('.vp3-performance-actions a').focus();await page.keyboard.press('Tab');
    equal(await action.evaluate(n=>document.activeElement===n),true,label+' actual Tab navigation reaches Refresh');
    const hit=await action.evaluate(n=>{const r=n.getBoundingClientRect(),p=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return n===p||n.contains(p);});
    ok(hit,label+' Refresh is clear of the fixed composer and header');
    equal(await action.evaluate(n=>getComputedStyle(n).outlineStyle),'solid',label+' keyboard focus remains visible');
    const reviews=requests.filter(x=>x.action==='review').length;
    await page.evaluate(()=>window.STONEFELLOW_NOTIFICATION_CENTER.openBrain());
    const last=page.locator('[aria-label="Last music performance report"]');await last.waitFor();await last.scrollIntoViewIfNeeded();
    ok((await last.textContent()).includes('3 qualified listens')&&(await last.textContent()).includes('America/Phoenix'),label+' Last report states captured metrics and reporting timezone');
    ok(await last.evaluate(n=>n.scrollWidth<=n.clientWidth+1),label+' Last report wraps within its drawer');
    ok(await last.getByRole('button',{name:'Open saved report'}).evaluate(n=>n.getBoundingClientRect().height>=44),label+' Last report has a44px action');
    await page.locator('#chatNotificationDrawer').screenshot({path:join(artifacts,'top-of-mind-'+label+'.png')});screenshots.push('top-of-mind-'+label+'.png');
    await last.getByRole('button',{name:'Open saved report'}).click();await cardReady(page);
    await page.waitForFunction(()=>['#chatNotificationDrawer','.chat-notification-drawer-backdrop'].every(selector=>{
      const node=document.querySelector(selector),style=node&&getComputedStyle(node);
      return node?.hidden&&style.display==='none'&&!node.classList.contains('open')
        &&(selector!=='.chat-notification-drawer-backdrop'||Number(style.opacity)===0)
        &&node.getAnimations().every(animation=>animation.playState!=='running');
    }));
    equal(requests.filter(x=>x.action==='review').length,reviews,label+' Top of Mind rediscovery reads without a new acknowledgment');
  }
  await card.locator('[data-performance-refresh]').scrollIntoViewIfNeeded();await capture(page,'actions-phone320.png');

  // The server commits the refresh but its response is lost. A retry must use
  // the same frozen UUID/selectors, never create a second report generation.
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=0 WHERE session_id=3301');
  const snapshots=await count('music_performance_snapshots_v1');let dropped=false;
  await page.route('**'+performanceRoute,async route=>{const body=route.request().postDataJSON();
    if(body.action==='report'&&!dropped){dropped=true;await route.fetch();await route.abort('failed');}else await route.continue();});
  await card.locator('[data-performance-refresh]').click();await card.getByRole('button',{name:'Retry refresh',exact:true}).waitFor();
  equal(await card.locator('.vp3-performance-metrics strong').allTextContents(),['3','45 s','50%','3'],'Uncertain refresh keeps explicitly labeled earlier evidence');
  equal(await count('music_performance_snapshots_v1'),snapshots+1,'Lost response already committed one canonical new report');
  await capture(page,'refresh-retry-phone320.png');
  await card.getByRole('button',{name:'Retry refresh',exact:true}).click();
  await page.waitForFunction(()=>document.querySelector('.vp3-performance-metrics strong')?.textContent==='2');
  const refreshRequests=requests.filter(x=>x.action==='report');equal(refreshRequests.length,2,'One refresh and one explicit recovery request');
  equal(refreshRequests[0],refreshRequests[1],'Recovery resends exact original UUID, current scope and selectors');
  equal(await count('music_performance_snapshots_v1'),snapshots+1,'Recovery does not duplicate the committed snapshot');
  await page.unroute('**'+performanceRoute);
  const reviewsBeforeHistory=requests.filter(x=>x.action==='review').length;
  // Allow the actual activity/read requests to finish before a deliberate
  // navigation; WebKit reports a cancelled live poll as an access-control error.
  await page.waitForLoadState('networkidle');await page.reload();await ready(page);await cardReady(page);
  equal(await page.locator('.vp3-performance-metrics strong').allTextContents(),['3','45 s','50%','3'],'History restores the exact original Chat snapshot, not a later transient refresh');
  equal(requests.filter(x=>x.action==='review').length,reviewsBeforeHistory,'History restore does not mint or acknowledge a display proof');

  const other=await context.newPage();watchErrors(other,'rediscovered Chat');
  await other.goto(f.base+'/chat.php?conversation_id=15');await ready(other);
  const projected=(await f.performance('read',{conversation_id:15,reference:report.reference,result_hash:report.result_hash})).data.performance;
  const previousReviewed=(await f.latest(15)).reference;
  equal(await other.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),projected),true,'Same-Agent rediscovery uses the currently open authorized Chat');await cardReady(other);
  await geometry(other,other.locator('.vp3-music-performance'),'Rediscovered desktop report');
  equal((await f.latest(15)).reference,previousReviewed,'Read-only rediscovery cannot replace Last report');
  equal(await other.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),projected),true,'A second currently authorized card opens the same workspace snapshot');
  const sameWorkspace=other.locator('.vp3-music-performance');equal(await sameWorkspace.count(),2,'Two private330 report cards are present before revocation');
  await f.rows('INSERT INTO artist_workspaces_v181(id,artist_user_id,workspace_name) VALUES(331,1,?)',['Unrelated Studio']);
  const independent=(await f.performance('report',{conversation_id:15,request_id:randomUUID(),view:'dated',selectors:{...report.selectors,workspace_id:331}}));
  equal(independent.response.status,200,'An unrelated owned workspace has its own actual canonical report');
  equal(await other.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),independent.data.performance),true,'The unrelated workspace report opens alongside the private cards');
  const firstPrivate=sameWorkspace.nth(0),secondPrivate=sameWorkspace.nth(1),unrelated=sameWorkspace.nth(2);
  equal(await unrelated.locator('h3').textContent(),'Unrelated Studio','The third card belongs to a distinct authorized workspace');
  await mountActivityCenter(other);

  // Hold real successful replies from before revocation, then allow a second
  // real refresh to observe the committed loss of workspace authority. Neither
  // the older card reply nor a delayed Last report poll may restore private data.
  const oldReportReady=barrier(),oldReportRelease=barrier(),oldReportDone=barrier();
  const deniedReady=barrier(),deniedRelease=barrier(),deniedDone=barrier();
  let reportsIntercepted=0,oldReportStatus,deniedStatus;
  await other.route('**'+performanceRoute,async route=>{
    if(route.request().postDataJSON()?.action!=='report'){await route.continue();return;}
    reportsIntercepted++;
    if(reportsIntercepted===1){
      const response=await route.fetch();oldReportStatus=response.status();oldReportReady.release();
      await oldReportRelease.promise;try{await route.fulfill({response});}catch(error){
        if(!/closed|cancelled|canceled|aborted|not found|already handled/i.test(error.message))throw error;
      }finally{oldReportDone.release();}return;
    }
    if(reportsIntercepted===2){
      deniedReady.release();await deniedRelease.promise;
      const response=await route.fetch();deniedStatus=response.status();await route.fulfill({response});deniedDone.release();return;
    }
    await route.continue();
  });
  await secondPrivate.locator('[data-performance-refresh]').click();await waitForGate(oldReportReady,'The pre-revocation refresh');
  equal(oldReportStatus,200,'The delayed report was authorized by the real server before revocation');
  await firstPrivate.locator('[data-performance-refresh]').click();await waitForGate(deniedReady,'The second explicit refresh');
  await other.evaluate(()=>window.STONEFELLOW_NOTIFICATION_CENTER.openBrain());
  const mountedLast=other.locator('[aria-label="Last music performance report"]');await mountedLast.waitFor();
  ok((await mountedLast.textContent()).includes('Performance Studio'),'The mounted Last report initially contains the same private workspace');
  const oldPollReady=barrier(),oldPollRelease=barrier(),oldPollDone=barrier();let oldPoll;
  await other.route('**/api/agent-top-of-mind-v1.php*',async route=>{
    const response=await route.fetch();oldPoll=await response.json();oldPollReady.release();
    await oldPollRelease.promise;try{await route.fulfill({response});}catch(error){
      if(!/closed|cancelled|canceled|aborted|not found|already handled/i.test(error.message))throw error;
    }finally{oldPollDone.release();}
  });
  await other.evaluate(()=>window.dispatchEvent(new Event('vp3:music-performance-reviewed')));
  await waitForGate(oldPollReady,'The pre-revocation Last report poll');
  equal(oldPoll.state.music_performance_v1.workspace.id,330,'The delayed actual Top of Mind response contains the previously authorized workspace');
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');deniedRelease.release();
  await waitForGate(deniedDone,'The refresh denied after revocation');equal(deniedStatus,403,'The actual current-authority check rejects the revoked workspace');
  await other.waitForFunction(()=>[...document.querySelectorAll('.vp3-music-performance')].slice(0,2).every(node=>node.dataset.performanceState==='error'));
  for(const [index,privateCard] of [[1,firstPrivate],[2,secondPrivate]]){
    ok(!(await privateCard.textContent()).includes('Performance Studio'),'Revocation removes private workspace text from card'+index);
    equal(await privateCard.locator('.vp3-performance-metrics,a,[data-performance-refresh]').count(),0,'Revocation removes figures and report actions from card'+index);
  }
  equal(await unrelated.getAttribute('data-performance-state'),'ready','The unrelated authorized workspace remains usable');
  equal(await unrelated.locator('.vp3-performance-metrics strong').allTextContents(),['0','0 s','Unknown','0'],'The unrelated canonical figures are preserved');
  equal(await unrelated.locator('a,[data-performance-refresh]').count(),3,'The unrelated report retains its native, recommendation and Refresh actions');
  await other.waitForFunction(()=>!document.querySelector('[aria-label="Last music performance report"]'));
  ok(!(await other.locator('#chatNotificationDrawer').textContent()).includes('Performance Studio'),'Workspace denial clears the mounted private Last report');
  oldReportRelease.release();oldPollRelease.release();await waitForGate(oldReportDone,'The delayed report completion');await waitForGate(oldPollDone,'The delayed Last report completion');
  await other.waitForLoadState('networkidle');
  await other.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  equal(await firstPrivate.getAttribute('data-performance-state'),'error','Late successful replies cannot restore the first revoked card');
  equal(await secondPrivate.getAttribute('data-performance-state'),'error','Late successful replies cannot restore the second revoked card');
  equal(await mountedLast.count(),0,'A delayed previously authorized poll cannot restore Last report');
  equal(await unrelated.getAttribute('data-performance-state'),'ready','Delayed private replies do not disturb the unrelated workspace');
  await other.locator('#chatNotificationDrawer').screenshot({path:join(artifacts,'revoked-top-of-mind-desktop.png')});screenshots.push('revoked-top-of-mind-desktop.png');
  await other.evaluate(()=>window.STONEFELLOW_NOTIFICATION_CENTER.close());
  await other.waitForFunction(()=>document.getElementById('chatNotificationDrawer')?.hidden);
  await other.unroute('**'+performanceRoute);await other.unroute('**/api/agent-top-of-mind-v1.php*');
  await geometry(other,firstPrivate,'Unavailable rediscovered report');
  equal(await f.latest(15),null,'Revocation also clears Last report on the server');
  await capture(other,'revoked-desktop.png',firstPrivate);await other.waitForLoadState('networkidle');await other.close();
  await f.rows('UPDATE artist_workspaces_v181 SET artist_user_id=1 WHERE id=330');
  await f.rows('UPDATE music_listening_sessions_v1 SET accepted_played_ms=20000 WHERE session_id=3301');

  const firstContext=await browser.newContext({viewport:{width:390,height:844}}),first=await firstContext.newPage();
  watchErrors(first,'initial Chat recovery');
  await first.goto(f.base+'/chat.php?first_chat=1');await ready(first);
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),0,'First-ever Chat starts with literal zero');
  const firstCounts={chats:await count('chat_conversations'),messages:await count('chat_messages'),models:await count('fixture_model_calls')};
  const sends=[];let lostTurn;
  await first.route('**/api/chat-v236.php?agent=7',async route=>{const body=route.request().postDataJSON();
    if(body?.action==='send'){sends.push(body);const response=await route.fetch();if(!lostTurn){lostTurn=await response.json();await route.abort('failed');return;}await route.fulfill({response});return;}await route.continue();});
  await send(first,query);await first.waitForFunction(()=>!window.STONEFELLOW_CHAT_CONTINUITY_V87.isBusy());
  ok(lostTurn?.ok,'The first Chat response committed before transport acknowledgement was lost');
  await first.waitForLoadState('networkidle');await first.reload();await ready(first);
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT.initialConversationId),lostTurn.conversation_id,'Reloaded server selects the newly allocated positive Chat');
  equal(await first.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),0,'Saved uncertain turn retains original zero despite server default');
  equal(await first.locator('#chatInput').inputValue(),query,'The uncertain draft survives reload');
  await first.locator('#sendChatButton').click();await cardReady(first);
  equal(sends.length,2,'Reload retries the original turn once');equal(sends[0].music_performance_request_id,sends[1].music_performance_request_id,'Reload preserves the performance request UUID');
  equal(sends.map(x=>x.conversation_id),[0,0],'Both transports retain original Chat zero');
  equal(await count('chat_conversations'),firstCounts.chats+1);equal(await count('chat_messages'),firstCounts.messages+2);equal(await count('fixture_model_calls'),firstCounts.models+1);
  await capture(first,'chat-zero-recovered-phone390.png');await first.waitForLoadState('networkidle');await firstContext.close();

  // The selected source names must remain visible even when the actual dated
  // report has no matching activity and therefore no ranked-song rows.
  const albumTitle='Midnight Sessions — Northern Lights / Acoustic Edition with Previously Unreleased Live Performances from the Desert Studio';
  await f.rows('INSERT INTO artist_catalog_albums_v181(id,workspace_id,title) VALUES(339,330,?)',[albumTitle]);
  const selectedResponse=await f.performance('report',{request_id:randomUUID(),view:'dated',selectors:{workspace_id:330,period:'custom',
    start_date:'2020-01-01',end_date:'2020-01-01',timezone:'America/Phoenix',channel:'provider',traffic:'audience',
    recording_id:f.seed.recording_id,album_id:339,site_id:f.seed.site_id}});
  equal(selectedResponse.response.status,200,'The actual filtered zero-activity report is accepted');
  const selectedReport=selectedResponse.data.performance;
  equal(selectedReport.ranking.items,[],'The selected report has no ranked rows to supply incidental source names');
  equal(selectedReport.selection_labels,{recording:'Performance song',album:albumTitle,site:'Artist site'},'The backend captures exact selected names independently of measured activity');
  const selectedContext=await browser.newContext({viewport:{width:1440,height:1000}}),selectedPage=await selectedContext.newPage();
  watchErrors(selectedPage,'selected zero-activity Chat');
  await selectedPage.goto(f.base+'/chat.php?conversation_id=14');await ready(selectedPage);
  equal(await selectedPage.evaluate(value=>window.VP3_MUSIC_PERFORMANCE_V1.open(value),selectedReport),true,'The actual saved selected report opens through the shipped controller');
  const selectedCard=selectedPage.locator('.vp3-music-performance').last(),selection=selectedCard.locator('.vp3-performance-selection');
  await selection.waitFor();
  equal(await selection.locator('dt').allTextContents(),['Recording','Album','Site'],'Every active filter has its own visible label');
  equal(await selection.locator('dd').allTextContents(),['Performance song',albumTitle,'Artist site'],'The shipped card renders exact canonical selected names');
  equal(await selectedCard.locator('.vp3-performance-metrics strong').allTextContents(),['0','0 s','Unknown','0'],'Selected names do not fabricate listening or completion');
  for(const [width,height,label] of [[1440,1000,'desktop'],[390,844,'phone390'],[320,700,'phone320']]){
    await selectedPage.setViewportSize({width,height});await selectedCard.evaluate(n=>n.scrollIntoView({block:'start'}));
    await selectedPage.waitForFunction(()=>[...document.querySelectorAll('.vp3-performance-selection dt,.vp3-performance-selection dd')].every(item=>{
      const r=item.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);
      return r.top>=0&&r.bottom<=innerHeight&&Boolean(hit&&(hit===item||item.contains(hit)));
    }));
    await geometry(selectedPage,selectedCard,'Selected zero-activity '+label);
    const labels=await selection.evaluate(n=>{
      const luminance=value=>{const rgb=value.match(/[\d.]+/g)?.slice(0,3).map(Number);if(!rgb||rgb.length!==3)return null;
        return rgb.map(v=>{v/=255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4;}).reduce((total,v,index)=>total+v*[.2126,.7152,.0722][index],0);};
      const background=luminance(getComputedStyle(n).backgroundColor);
      return [...n.querySelectorAll('dt,dd')].map(item=>{const rect=item.getBoundingClientRect(),foreground=luminance(getComputedStyle(item).color);
        const hit=document.elementFromPoint(rect.left+rect.width/2,rect.top+rect.height/2);
        return {text:item.textContent,wraps:item.scrollWidth<=item.clientWidth+1,visible:rect.top>=0&&rect.bottom<=innerHeight&&Boolean(hit&&(hit===item||item.contains(hit))),
          contrast:background===null||foreground===null?0:(Math.max(background,foreground)+.05)/(Math.min(background,foreground)+.05)};});
    });
    ok(labels.every(item=>item.wraps),label+' exact selector labels wrap without truncation or horizontal scroll');
    ok(labels.every(item=>item.visible),label+' all selected labels are visible and unobstructed: '+JSON.stringify(labels));
    ok(labels.every(item=>item.contrast>=4.5),label+' selected labels meet4.5:1 text contrast using computed colors');
    evidence.push({label:'selected-labels-'+label,labels});await capture(selectedPage,'selected-zero-'+label+'.png');
  }
  const selectedRefresh=selectedCard.locator('[data-performance-refresh]');await selectedRefresh.scrollIntoViewIfNeeded();
  await selectedCard.locator('.vp3-performance-actions a').focus();await selectedPage.keyboard.press('Tab');
  equal(await selectedRefresh.evaluate(n=>document.activeElement===n&&getComputedStyle(n).outlineStyle==='solid'),true,'The selected320px report retains visible keyboard focus on Refresh');
  ok(await selectedRefresh.evaluate(n=>{const r=n.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return hit===n||n.contains(hit);}),
    'The selected320px report action stays clear of the composer');
  await capture(selectedPage,'selected-zero-actions-phone320.png');await selectedPage.waitForLoadState('networkidle');await selectedContext.close();

  // Open the exact action emitted by a report against the actual native page.
  const nativeContext=await browser.newContext({viewport:{width:1440,height:1000},timezoneId:'UTC',extraHTTPHeaders:{'X-User':'11'}});
  const destination=await nativeContext.newPage();watchErrors(destination,'native report destination');const nativeRequests=[];
  destination.on('request',r=>{if(/\/api\/music-(analytics|listening-totals)-v1\.php$/.test(r.url())&&r.method()==='POST')nativeRequests.push({url:r.url(),body:r.postDataJSON()});});
  const dated=native.report('dated',{workspace_id:1,period:'7d',timezone:'America/Phoenix',channel:'provider',traffic:'audience',site_id:native.seed.production.site_id,recording_id:native.seed.recordings[10]});
  equal((await destination.goto(native.base+dated.performance.actions[0].url)).status(),200,'Exact dated action opens actual Music Workspace');
  await destination.waitForFunction(()=>document.getElementById('musicAnalytics')?.dataset.reportState==='ready');
  equal(nativeRequests.length,1,'A dated destination loads only its targeted report');
  for(const [key,value] of Object.entries(dated.performance.selectors))equal(nativeRequests[0].body[key],value,'Dated destination hydrates exact '+key);
  equal(nativeRequests[0].body.offset,0);equal(nativeRequests[0].body.limit,20);equal(await destination.locator('#musicAnalyticsMetrics strong').allTextContents(),['1','1','20 s','100%']);
  equal(await destination.locator('#musicAnalyticsTimezone').inputValue(),'America/Phoenix','Captured timezone supersedes this browser UTC');
  const landing=await destination.locator('#musicOverviewTitle').evaluate(n=>({top:n.getBoundingClientRect().top,
    headerBottom:document.querySelector('[data-member-header]').getBoundingClientRect().bottom}));
  ok(landing.top>=landing.headerBottom,'The exact dated action lands its heading below the fixed native header');
  ok(await destination.locator('#musicAnalyticsRefresh').evaluate(n=>n.getBoundingClientRect().top>=document.querySelector('[data-member-header]').getBoundingClientRect().bottom),
    'The native exact destination also exposes its complete Refresh action');
  await capture(destination,'destination-dated-desktop.png');
  const totals=native.report('totals',{workspace_id:1,channel:'provider',traffic:'audience'});nativeRequests.length=0;
  await destination.goto(native.base+totals.performance.actions[0].url);
  await destination.waitForFunction(()=>document.getElementById('musicListeningTotals')?.dataset.reportState==='ready');
  equal(nativeRequests.length,1,'An all-retained destination does not also fetch a dated overview');
  equal(nativeRequests[0].body.scope,'workspace');equal(nativeRequests[0].body.workspace_id,1);equal(nativeRequests[0].body.channel,'provider');equal(nativeRequests[0].body.traffic,'audience');
  await destination.setViewportSize({width:390,height:844});
  await destination.waitForFunction(()=>{const nav=document.getElementById('chatSidebar');return nav.getBoundingClientRect().right<=0&&nav.getAnimations().every(a=>a.playState!=='running');});
  await destination.locator('#musicListeningTotals').evaluate(n=>n.scrollIntoView({block:'start'}));
  const target=destination.locator('#musicListeningTotals').getByRole('button',{name:'Refresh totals',exact:true});
  ok(await target.evaluate(n=>{const r=n.getBoundingClientRect(),p=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return n===p||n.contains(p);}),
    'Mobile native report action is clear of the settled sidebar and fixed header');
  ok(await destination.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Mobile native destination has no horizontal overflow');
  await capture(destination,'destination-totals-phone390.png');
  nativeRequests.length=0;
  const malformed=await destination.goto(native.base+'/music-workspace.php?workspace=1&music_report=totals&scope=platform');
  equal(malformed.status(),422,'Malformed report destination fails before fallback workspace selection');equal(nativeRequests.length,0,'Rejected destination makes no broad report request');
  await destination.waitForLoadState('networkidle');await nativeContext.close();
  await page.waitForLoadState('networkidle');await context.close();
  equal(errors,[],'Actual browser runtimes complete without page errors');
  ok(!/Fatal error|PHP Warning|Parse error/.test(f.logs+'\n'+native.logs),'Actual controllers and destination page emit no PHP failures');
  writeFileSync(join(artifacts,'evidence.json'),JSON.stringify({browser:browserName,browser_version:browser.version(),checks,skips:0,screenshots,evidence},null,2)+'\n');
  console.log('MUSIC_PERFORMANCE_BROWSER_V1=PASS '+browserName+' ('+checks+' checks; '+screenshots.length+' screenshots; zero skips)');
}catch(error){
  let index=0;for(const context of browser?.contexts()||[])for(const page of context.pages()){
    await page.screenshot({path:join(artifacts,'failure-'+index++ +'.png'),fullPage:false}).catch(()=>{});
  }
  writeFileSync(join(artifacts,'failure-evidence.json'),JSON.stringify({browser:browserName,checks,evidence,pageErrors:errors,error:String(error)},null,2)+'\n');
  console.error(f.logs.slice(-2000)+'\n'+native.logs.slice(-2000));throw error;
}
finally{await browser?.close();f.close();native.close();}
