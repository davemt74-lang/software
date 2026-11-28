import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {chromium,webkit} from 'playwright';
import {startMusicPerformanceFixture} from './music-performance-fixture-v1.mjs';

// Production controllers, actual PHP routes and canonical database reports.
// The lost-response case executes its real request before aborting delivery.
const engine=process.env.MUSIC_PERFORMANCE_BROWSER||'chromium';
assert.ok(['chromium','webkit'].includes(engine));
const artifacts=path.resolve(process.env.MUSIC_PERFORMANCE_ARTIFACT_DIR||'test-results/music-performance-'+engine);
await fs.mkdir(artifacts,{recursive:true});
const fixture=await startMusicPerformanceFixture();
const contexts=[],errors=[],requests=[],captures=[],clearances=[],contrasts=[];
let browser,checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const check=(value,label)=>{assert.ok(value,label);checks++;};
const chatCards=page=>page.locator('[data-music-performance][data-performance-source="chat"]');
const mindCard=page=>page.locator('[data-music-performance][data-performance-source="top-of-mind"]');
const changed=(page,action)=>page.waitForResponse(response=>response.url().endsWith('/api/music-performance-v1.php')
  &&response.request().postDataJSON()?.action===action);
async function responseData(promise,status=200){
  const response=await promise,data=await response.json();
  equal(response.status(),status,JSON.stringify(data));equal(data.ok,status===200,JSON.stringify(data));return data;
}
async function settled(card){await card.waitFor({state:'visible'});await card.page().waitForFunction(element=>
  element?.isConnected&&element.getAttribute('aria-busy')==='false',await card.elementHandle());}
async function pageFor(viewport={width:1280,height:900}){
  const context=await browser.newContext({viewport,hasTouch:viewport.width<600,locale:'en-US',timezoneId:'UTC'});contexts.push(context);
  const [name,...value]=fixture.cookie.split('=');await context.addCookies([{name,value:value.join('='),url:fixture.base}]);
  const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));
  page.on('request',request=>{if(request.url().includes('/api/music-performance-v1.php'))requests.push({page:viewport.width,body:request.postDataJSON()});});
  await page.goto(fixture.base+'/chat.php?agent=7&conversation_id=14');
  await page.waitForFunction(()=>window.VP3MusicPerformanceV1&&window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()
    &&!window.STONEFELLOW_CHAT_CONTINUITY?.isRestoring?.()&&window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()===14);
  return page;
}
async function send(page,query){
  const typed=page.waitForResponse(response=>response.url().includes('/api/chat-v236.php')&&response.request().postDataJSON()?.action==='send');
  const reading=changed(page,'read'),reviewing=changed(page,'review');
  await page.locator('#chatInput').fill(query);await page.locator('#sendChatButton').click();
  const done=await responseData(typed),loaded=await responseData(reading),review=await responseData(reviewing);
  equal(loaded.performance.reference,done.music_performance_v1.reference,'The rendered report is the exact typed Chat snapshot.');
  equal(review.reference,done.music_performance_v1.reference,'Only the report that was rendered is acknowledged.');
  const card=chatCards(page).last();await settled(card);
  return {done,performance:loaded.performance,review,card};
}
async function rendered(card,performance,compact=false){
  equal(await card.getByRole('heading',{level:3}).textContent(),performance.workspace.name,'The authorized workspace is named.');
  equal(await card.locator('time').getAttribute('datetime'),performance.snapshot_at,'The exact immutable snapshot time is visible.');
  equal(await card.locator('[data-performance-metric="qualified_plays"] dd').textContent(),performance.summary.qualified_plays.toLocaleString('en-US'),
    'Qualified plays match the canonical snapshot.');
  if(!compact){
    equal(await card.locator('[data-performance-metric="starts"] dd').textContent(),performance.summary.starts.toLocaleString('en-US'),
      'Starts remain distinct from qualified plays.');
    equal(await card.locator('[data-performance-ranking] li').count(),Math.min(3,performance.ranking.items.length),'The default ranking is bounded and readable.');
    equal(await card.locator('[data-performance-ranking] li strong').first().textContent(),performance.ranking.items[0].title,'The highest ranked exact recording is shown first.');
  }
  equal(await card.locator('[data-performance-open-report]').getAttribute('href'),new URL(performance.actions[0].url,fixture.base).href,
    'Open report preserves the exact canonical selector route.');
  check((await card.textContent()).includes(performance.view==='dated'?performance.period.start_date:'All retained measured history'),
    'The report declares its dated or retained-history scope.');
}
async function contrast(page,control,label){
  await control.scrollIntoViewIfNeeded();
  const measure=async state=>{
    const style=await control.evaluate(async element=>{
      await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
      const css=getComputedStyle(element);let opacity=1;
      for(let node=element;node;node=node.parentElement)opacity*=Number(getComputedStyle(node).opacity);
      return {color:css.color,backgroundColor:css.backgroundColor,backgroundImage:css.backgroundImage,opacity,
        hover:element.matches(':hover'),focus:element.matches(':focus'),focusVisible:element.matches(':focus-visible'),
        outlineStyle:css.outlineStyle,outlineWidth:css.outlineWidth};
    });
    equal([style.hover,style.focus],[state==='hovered',state==='focused'],label+' has its actual '+state+' interaction state.');
    const rgb=value=>/^rgba?\(/.test(value)?value.match(/[\d.]+/g).map(Number):[];
    const foreground=rgb(style.color),background=rgb(style.backgroundColor);
    const luminance=channels=>channels.slice(0,3).map(value=>{const n=value/255;return n<=.04045?n/12.92:((n+.055)/1.055)**2.4;})
      .reduce((sum,value,index)=>sum+value*[.2126,.7152,.0722][index],0);
    const measurable=foreground.length>=3&&background.length>=3&&(foreground[3]??1)===1&&(background[3]??1)===1
      &&style.opacity===1&&style.backgroundImage==='none';
    const a=luminance(foreground),b=luminance(background),ratio=measurable?(Math.max(a,b)+.05)/(Math.min(a,b)+.05):null;
    const evidence={label,state,...style,ratio};contrasts.push(evidence);
    check(measurable&&ratio>=4.5,label+' '+state+' text has at least 4.5:1 actual computed contrast: '+JSON.stringify(evidence));
    if(state==='focused')check(style.focusVisible&&style.outlineStyle!=='none'&&parseFloat(style.outlineWidth)>0,
      label+' has a visible keyboard focus outline.');
  };
  await page.locator('#chatInput').click();await page.mouse.move(0,0);await measure('normal');
  // The composer follows this final Chat card in the real page tab order.
  // A real Shift+Tab must reach the target without activating its destination.
  await page.locator('#chatInput').click();await page.mouse.move(0,0);
  for(let i=0;i<4&&!await control.evaluate(element=>element===document.activeElement);i++)await page.keyboard.press('Shift+Tab');
  await measure('focused');
  await page.locator('#chatInput').click();await page.mouse.move(0,0);await control.hover();await measure('hovered');
}
async function capture(page,name,anchor,{drawer=false}={}){
  if(anchor){
    await anchor.scrollIntoViewIfNeeded();
    const bounds=element=>{
      const inDrawer=element.closest('#chatNotificationDrawer');
      const header=inDrawer?inDrawer.querySelector('.chat-notification-tabs')?.getBoundingClientRect():document.querySelector('.chat-topbar')?.getBoundingClientRect();
      const composer=inDrawer?null:document.querySelector('#chatComposerShell')?.getBoundingClientRect();
      return {top:Math.max(0,header?.bottom||0)+8,bottom:Math.min(innerHeight,composer?.top||innerHeight)-8};
    };
    const delta=await anchor.evaluate((element,source)=>{
      const {top,bottom}=Function('element','return ('+source+')(element)')(element),box=element.getBoundingClientRect();
      return box.bottom>bottom?box.bottom-bottom:box.top<top?box.top-top:0;
    },bounds.toString());
    if(delta)await page.locator(drawer?'.chat-notification-drawer-body':'#chatThread').evaluate((element,amount)=>element.scrollBy({top:amount,behavior:'instant'}),delta);
    const clearance=await anchor.evaluate((element,source)=>{
      const {top,bottom}=Function('element','return ('+source+')(element)')(element);
      const nested=[...element.querySelectorAll('button,a,input,textarea')].filter(item=>item.getBoundingClientRect().height>0);
      const controls=(nested.length?nested:[element]).map(control=>{
        const box=control.getBoundingClientRect(),cx=box.left+box.width/2,cy=box.top+box.height/2;
        const points=[[cx,box.top+2],[box.left+2,cy],[cx,cy],[box.right-2,cy],[cx,box.bottom-2]];
        return {label:control.textContent.trim(),top:box.top,bottom:box.bottom,left:box.left,right:box.right,
          clear:box.width>4&&box.height>4&&box.top>=top-1&&box.bottom<=bottom+1&&box.left>=0&&box.right<=innerWidth
            &&points.every(([x,y])=>{const hit=document.elementFromPoint(x,y);return hit===control||control.contains(hit);})};
      });return {top,bottom,controls};
    },bounds.toString());
    clearances.push({name,...clearance});check(clearance.controls.every(control=>control.clear),name+' controls are fully visible and unobstructed: '+JSON.stringify(clearance));
  }
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),name+' has no horizontal viewport overflow.');
  const file=path.join(artifacts,name+'.png');await page.screenshot({path:file,fullPage:false});captures.push(file);
}
async function destination(page,performance,name){
  const target=await page.context().newPage();target.on('pageerror',error=>errors.push(error.message));
  const route=performance.view==='dated'?'/api/music-analytics-v1.php':'/api/music-listening-totals-v1.php';
  const loading=target.waitForResponse(response=>response.url().includes(route)&&response.request().postDataJSON()?.action==='report');
  const navigation=await target.goto(new URL(performance.actions[0].url,fixture.base).href);equal(navigation.status(),200,'The actual report destination authorizes this workspace.');
  const response=await loading,data=await response.json();equal(response.status(),200,JSON.stringify(data));equal(data.ok,true,JSON.stringify(data));
  const sent=response.request().postDataJSON();
  for(const [key,value] of Object.entries(performance.selectors))equal(sent[key],value,'The full report applies exact '+key+' from the snapshot action.');
  equal(data.summary,performance.summary,'The live full report initially matches the canonical snapshot metrics.');
  const heading=target.locator(performance.view==='dated'?'#musicOverviewTitle':'#musicListeningTotalsTitle');
  await heading.waitFor({state:'visible'});await heading.scrollIntoViewIfNeeded();
  check(await target.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),name+' destination fits its viewport.');
  const file=path.join(artifacts,name+'.png');await target.screenshot({path:file,fullPage:false});captures.push(file);
  await target.close();
}

try{
  browser=await (engine==='webkit'?webkit:chromium).launch({headless:true});
  await fixture.helper('more',{count:22});
  const page=await pageFor();
  const typed=await send(page,'Show listening performance for workspace 330 for the last 30 days');
  equal(typed.performance.ranking.items.length,20,'The browser receives exactly the first twenty immutable rows.');
  equal(typed.performance.ranking.pagination.total,25);equal(typed.performance.ranking.pagination.has_more,true);
  await rendered(typed.card,typed.performance);
  await capture(page,'desktop-dated-report',typed.card.locator('.vp3-performance-actions'));
  await contrast(page,typed.card.locator('[data-performance-refresh]'),'Refresh report');
  await contrast(page,typed.card.locator('[data-performance-open-report]'),'Open report');
  const beforeExpansion=fixture.aggregateCalls().length;
  await typed.card.locator('[data-performance-more]').click();equal(await typed.card.locator('[data-performance-ranking] li').count(),20);
  equal(await typed.card.locator('[data-performance-more]').getAttribute('aria-expanded'),'true');
  equal(fixture.aggregateCalls().length,beforeExpansion,'Expanding the stored first twenty rows does not query another report.');
  await typed.card.locator('[data-performance-more]').click();equal(await typed.card.locator('[data-performance-ranking] li').count(),3);
  await typed.card.locator('[data-performance-coverage] summary').click();
  check((await typed.card.locator('[data-performance-coverage]').textContent()).includes('Play sessions are not unique people.'),'Coverage distinguishes sessions from people.');
  check((await typed.card.locator('[data-performance-coverage]').textContent()).includes('sessions begun in this period'),'Dated cohorts are honestly explained.');
  await capture(page,'desktop-coverage',typed.card.locator('.vp3-performance-actions'));
  await typed.card.locator('[data-performance-coverage] summary').click();
  await destination(page,typed.performance,'desktop-exact-destination');

  const beforeMind=fixture.aggregateCalls().length;
  const mindResponse=page.waitForResponse(response=>response.url().includes('/api/agent-top-of-mind-v1.php'));
  await page.locator('#fixtureOpenMind').click();const mind=await responseData(mindResponse);
  equal(mind.state.music_performance_v1.reference,typed.performance.reference,'Top of Mind projects the reviewed snapshot.');
  await settled(mindCard(page));await rendered(mindCard(page),typed.performance,true);
  equal(fixture.aggregateCalls().length,beforeMind,'Opening Top of Mind performs no aggregate query.');
  await capture(page,'desktop-last-report',mindCard(page).locator('.vp3-performance-actions'),{drawer:true});
  await page.locator('#fixtureCloseMind').click();

  let lost=false,lostBody=null,lostReply=null;
  await page.route('**/api/music-performance-v1.php',async route=>{
    const body=route.request().postDataJSON();
    if(!lost&&body.action==='report'){
      lost=true;lostBody=body;const actual=await route.fetch();equal(actual.status(),200,'The lost refresh response follows a real committed report.');
      lostReply=await actual.json();await route.abort('failed');return;
    }await route.continue();
  });
  await fixture.control('UPDATE music_listening_sessions_v1 SET accepted_played_ms=accepted_played_ms+1000 WHERE session_id=33003');
  await typed.card.locator('[data-performance-refresh]').click();await typed.card.locator('[data-performance-retry]').waitFor({state:'visible'});
  check(lost&&lostReply?.ok,'The retry case lost only delivery, after the canonical report was committed.');
  const afterLost=await fixture.counts(),afterLostAggregates=fixture.aggregateCalls().length;
  const retried=changed(page,'report'),reviewed=changed(page,'review');await typed.card.locator('[data-performance-retry]').click();
  const retry=await responseData(retried);await responseData(reviewed);await settled(typed.card);
  equal(requests.filter(row=>row.body?.action==='report').at(-1).body,lostBody,'Retry preserves the entire original request identity and selectors.');
  equal(retry.replayed,true);equal(retry.performance.reference,lostReply.performance.reference);equal(retry.performance.result_hash,lostReply.performance.result_hash);
  equal(retry.music_performance_review_v1,lostReply.music_performance_review_v1,'Retry reuses the same proof token and generation.');
  equal((await fixture.counts()).music_performance_results_v1,afterLost.music_performance_results_v1,'Retry creates no second snapshot.');
  equal(fixture.aggregateCalls().length,afterLostAggregates,'Retry never reruns the aggregate.');await page.unroute('**/api/music-performance-v1.php');
  await rendered(typed.card,retry.performance);await capture(page,'desktop-refreshed-report',typed.card.locator('.vp3-performance-actions'));

  const beforeReload=fixture.aggregateCalls().length,reviewsBefore=requests.filter(row=>row.body?.action==='review').length;
  await page.reload();await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()&&!window.STONEFELLOW_CHAT_CONTINUITY?.isRestoring?.());
  await settled(chatCards(page).last());equal(fixture.aggregateCalls().length,beforeReload,'History restoration opens its immutable original report without aggregating.');
  equal(requests.filter(row=>row.body?.action==='review').length,reviewsBefore,'History restoration cannot mint or send a new review proof.');

  const phone=await pageFor({width:390,height:844});
  const totals=await send(phone,'Show all-time listening totals for workspace 330');await rendered(totals.card,totals.performance);
  equal(totals.performance.period,null);equal(totals.performance.history.complete_lifetime,false);
  await totals.card.locator('[data-performance-coverage] summary').click();
  check((await totals.card.locator('[data-performance-coverage]').textContent()).includes('do not establish a complete lifetime total'),'All-time wording discloses retained measured history.');
  await totals.card.locator('[data-performance-coverage] summary').click();
  await capture(phone,'mobile390-totals',totals.card.locator('.vp3-performance-actions'));
  await destination(phone,totals.performance,'mobile390-totals-destination');

  const narrow=await pageFor({width:320,height:720});await settled(chatCards(narrow).last());
  const narrowCard=chatCards(narrow).last();await rendered(narrowCard,totals.performance);
  await capture(narrow,'mobile320-report',narrowCard.locator('.vp3-performance-actions'));
  const narrowMind=narrow.waitForResponse(response=>response.url().includes('/api/agent-top-of-mind-v1.php'));
  await narrow.locator('#fixtureOpenMind').click();await responseData(narrowMind);await settled(mindCard(narrow));
  await capture(narrow,'mobile320-last-report',mindCard(narrow).locator('.vp3-performance-actions'),{drawer:true});
  await narrow.locator('#fixtureCloseMind').click();

  await fixture.control('UPDATE artist_workspaces_v181 SET artist_user_id=2 WHERE id=330');
  const denied=changed(narrow,'report');await narrowCard.locator('[data-performance-refresh]').click();await responseData(denied,403);await settled(narrowCard);
  equal(await narrowCard.locator('[data-performance-metric]').count(),0,'Revocation clears every stale metric from the DOM.');
  equal(await narrowCard.locator('[data-performance-open-report]').count(),0,'Revocation removes the old report destination.');
  check(!(await narrowCard.textContent()).includes('Performance Studio'),'Revocation clears the previously authorized workspace name.');
  await capture(narrow,'mobile320-unavailable',narrowCard.locator('[data-performance-status]'));
  equal(errors,[],'No uncaught browser errors occurred in the actual journey.');
  await fs.writeFile(path.join(artifacts,'evidence.json'),JSON.stringify({engine,checks,captures,clearances,contrasts,errors},null,2));
  console.log('MUSIC_PERFORMANCE_BROWSER_V1=PASS '+engine+' '+checks+' actual HTTP/UI checks; '+captures.length+' screenshots; zero skips');
}catch(error){
  if(browser){for(const [index,context] of contexts.entries()){const page=context.pages().at(-1);if(page)await page.screenshot({path:path.join(artifacts,'failure-'+index+'.png')}).catch(()=>{});}}
  await fs.writeFile(path.join(artifacts,'failure.json'),JSON.stringify({engine,checks,error:String(error),clearances,contrasts,errors,requests,server:fixture.logs},null,2));throw error;
}finally{await browser?.close();fixture.close();}
