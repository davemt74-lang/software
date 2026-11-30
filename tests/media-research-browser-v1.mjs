import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {chromium,webkit} from 'playwright';
import {startMediaResearchFixture} from './media-research-fixture-v1.mjs';

// Production UI, real PHP endpoints and database. Public provider IO is the
// controlled fixture; no research/save/reminder endpoint is mocked.
const engine=process.env.MEDIA_RESEARCH_BROWSER||'chromium';
assert.ok(['chromium','webkit'].includes(engine));
const artifacts=path.resolve(process.env.MEDIA_RESEARCH_ARTIFACT_DIR||'test-results/media-research-'+engine);
await fs.mkdir(artifacts,{recursive:true});
const fixture=await startMediaResearchFixture();
const errors=[],captures=[],contexts=[],requests=[],clearances=[],contrasts=[];
let browser,checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;};
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
const panel=page=>page.locator('[data-media-research-library]');
const reader=page=>panel(page).locator('[data-research-reader]');
const rows=page=>panel(page).locator('[data-research-entry]');
const count=async table=>Number((await fixture.rows('SELECT COUNT(*) AS n FROM '+table))[0].n);
const changed=(page,action)=>page.waitForResponse(response=>response.url().endsWith('/api/media-research-v1.php')&&response.request().postDataJSON()?.action===action);
async function result(promise,status=200){const response=await promise,data=await response.json();equal(response.status(),status,JSON.stringify(data));equal(data.ok,status===200);return data;}
async function settled(page){await panel(page).waitFor({state:'visible'});await page.waitForFunction(()=>document.querySelector('[data-media-research-library]')?.getAttribute('aria-busy')==='false');}
async function open(page,reference){const waiting=changed(page,'read');await page.evaluate(ref=>window.VP3MediaResearchV1.openResult(ref),reference);await result(waiting);await settled(page);await reader(page).waitFor({state:'visible'});}
async function library(page,view='recent'){
  const waiting=changed(page,'list');await page.locator('[data-media-research-open]').first().click();await result(waiting);await settled(page);
  if(view!=='recent'){const next=changed(page,'list');await panel(page).locator('[data-research-view="'+view+'"]').click();await result(next);await settled(page);}
}
async function pageFor(viewport={width:1280,height:900},suffix=''){
  const context=await browser.newContext({viewport,hasTouch:viewport.width<600});contexts.push(context);
  const [name,...value]=fixture.cookie.split('=');await context.addCookies([{name,value:value.join('='),url:fixture.base}]);
  const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));
  page.on('request',request=>{if(request.url().includes('/api/media-research'))requests.push({url:request.url(),body:request.postDataJSON()});});
  await page.goto(fixture.base+'/chat.php?agent=7&conversation_id=14'+suffix);
  await page.waitForFunction(()=>window.VP3MediaResearchV1&&window.STONEFELLOW_CHAT_CONTINUITY?.isReady?.()
    &&!window.STONEFELLOW_CHAT_CONTINUITY?.isRestoring?.()&&window.STONEFELLOW_CHAT_CONTINUITY?.conversationId?.()===14);
  return page;
}
async function visibleBrief(page,research){
  const heading=reader(page).getByRole('heading',{level:3,name:research.title,exact:true});
  await heading.scrollIntoViewIfNeeded();
  check(await heading.isVisible(),'The selected canonical subject is visible in the reader heading.');
  equal(await reader(page).locator('time').getAttribute('datetime'),research.checked_at,
    'The reader displays the exact canonical evidence check time.');
  equal(research.brief?.version,1,'The selected result has the canonical version1 structured brief.');
  const findings=research.brief.sections.flatMap(section=>section.findings);
  check(findings.length>0,'The real worker fixture produced at least one validated canonical finding.');
  for(const section of research.brief.sections){
    const block=reader(page).locator('[data-research-section="'+section.key+'"]');
    equal(await block.getByRole('heading',{level:4}).textContent(),section.title,'The canonical brief section heading is displayed.');
    const quotes=block.locator('blockquote');
    equal(await quotes.count(),section.findings.length,'Every canonical finding has exactly one rendered quotation in its section.');
    for(const [index,finding] of section.findings.entries()){
      const quote=quotes.nth(index),source=research.sources.find(item=>item.source===finding.source);
      check(source&&source.coverage==='page_excerpt','A displayed finding is bound to a checked canonical page source.');
      await quote.scrollIntoViewIfNeeded();
      check(await quote.isVisible(),'The exact canonical quotation and its attribution are visible.');
      equal(await quote.locator('p').textContent(),finding.quote,'The quotation exactly matches the canonical finding.');
      equal(await quote.locator('a').getAttribute('href'),source.url,'The quotation links to its exact canonical source URL.');
      equal(await quote.locator('a').textContent(),source.title+' · Page excerpt','The quotation displays the canonical source title and coverage.');
    }
  }
}
async function selectedTabContrast(page,view){
  const button=panel(page).locator('[data-research-view="'+view+'"]');
  const search=panel(page).locator('[data-research-search]');
  equal(await button.getAttribute('aria-pressed'),'true',view+' is selected before checking its text contrast.');
  const measure=async state=>{
    const style=await button.evaluate(async element=>{
      await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
      const css=getComputedStyle(element);
      let opacity=1;for(let node=element;node;node=node.parentElement)opacity*=Number(getComputedStyle(node).opacity);
      return {color:css.color,backgroundColor:css.backgroundColor,backgroundImage:css.backgroundImage,opacity,
        hover:element.matches(':hover'),focus:element.matches(':focus'),focusVisible:element.matches(':focus-visible'),
        outlineStyle:css.outlineStyle,outlineWidth:css.outlineWidth};
    });
    equal([style.hover,style.focus],[state==='hovered',state==='focused'],view+' has the actual '+state+' interaction state.');
    const rgb=value=>/^rgba?\(/.test(value)?value.match(/[\d.]+/g).map(Number):[];
    const foreground=rgb(style.color),background=rgb(style.backgroundColor);
    const luminance=channels=>channels.slice(0,3).map(value=>{
      const channel=value/255;return channel<=.04045?channel/12.92:((channel+.055)/1.055)**2.4;
    }).reduce((total,value,index)=>total+value*[.2126,.7152,.0722][index],0);
    // These controls have opaque, solid backgrounds. Reject an unsupported
    // rendered surface instead of claiming a ratio for an unseen backdrop.
    const measurable=foreground.length>=3&&background.length>=3&&(foreground[3]??1)===1&&(background[3]??1)===1
      &&style.opacity===1&&style.backgroundImage==='none';
    const first=luminance(foreground),second=luminance(background);
    const ratio=measurable?(Math.max(first,second)+.05)/(Math.min(first,second)+.05):null;
    const evidence={view,state,...style,ratio};contrasts.push(evidence);
    check(measurable&&ratio>=4.5,view+' selected '+state+' text has at least 4.5:1 computed contrast: '+JSON.stringify(evidence));
    if(state==='focused')check(style.focusVisible&&style.outlineStyle!=='none'&&parseFloat(style.outlineWidth)>0,
      view+' selected tab retains a visible outline after real keyboard navigation.');
  };
  await search.click();await page.mouse.move(0,0);await measure('normal');
  // The search field follows the two view controls in the real page tab order.
  // Navigate with the keyboard so :focus-visible is exercised in both engines.
  for(let i=0;i<3&&!await button.evaluate(element=>element===document.activeElement);i++)await page.keyboard.press('Shift+Tab');
  await measure('focused');
  await search.click();await page.mouse.move(0,0);await button.hover();await measure('hovered');
}
async function capture(page,name,anchor){
  if(anchor){
    await anchor.scrollIntoViewIfNeeded();
    const delta=await anchor.evaluate(element=>{
      const box=element.getBoundingClientRect(),header=document.querySelector('.chat-topbar')?.getBoundingClientRect();
      const composer=document.querySelector('#chatComposerShell')?.getBoundingClientRect();
      const top=Math.max(0,header?.bottom||0)+8,bottom=Math.min(innerHeight,composer?.top||innerHeight)-8;
      return box.bottom>bottom?box.bottom-bottom:box.top<top?box.top-top:0;
    });
    if(delta)await page.locator('#chatThread').evaluate((element,amount)=>{element.scrollBy({top:amount,behavior:'instant'});},delta);
    const clearance=await anchor.evaluate(element=>{
      const header=document.querySelector('.chat-topbar')?.getBoundingClientRect(),composer=document.querySelector('#chatComposerShell')?.getBoundingClientRect();
      const top=Math.max(0,header?.bottom||0)+8,bottom=Math.min(innerHeight,composer?.top||innerHeight)-8;
      const nested=[...element.querySelectorAll('button,a,input,textarea')].filter(item=>item.getBoundingClientRect().height>0);
      const controls=(nested.length?nested:[element]).map(control=>{
        const box=control.getBoundingClientRect(),cx=box.left+box.width/2,cy=box.top+box.height/2;
        const points=[[cx,box.top+2],[box.left+2,cy],[cx,cy],[box.right-2,cy],[cx,box.bottom-2]];
        const clear=box.width>4&&box.height>4&&box.top>=top-1&&box.bottom<=bottom+1&&box.left>=0&&box.right<=innerWidth
          &&points.every(([x,y])=>{const hit=document.elementFromPoint(x,y);return hit===control||control.contains(hit);});
        return {label:control.textContent.trim(),top:box.top,bottom:box.bottom,left:box.left,right:box.right,clear};
      });return {top,bottom,controls};
    });
    clearances.push({name,...clearance});
    check(clearance.controls.every(control=>control.clear),name+' controls are fully visible and unobstructed by the real header/composer: '+JSON.stringify(clearance));
  }
  check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),name+' fits the viewport without horizontal scrolling');
  const file=path.join(artifacts,name+'.png');await page.screenshot({path:file,fullPage:false});captures.push(file);
}

try{
  browser=await (engine==='webkit'?webkit:chromium).launch({headless:true,...(engine==='chromium'?{args:['--no-sandbox'],
    ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})}:{})});
  const page=await pageFor();
  const readyButton=page.locator('[data-chat-specialist="research:'+fixture.seed.pending.run_id+'"]');
  await readyButton.waitFor({state:'visible'});
  check(await readyButton.evaluate(element=>{
    const box=element.getBoundingClientRect();
    return box.width>0&&box.height>0&&box.top>=0&&box.left>=0&&box.bottom<=innerHeight&&box.right<=innerWidth;
  }),'The ready-result launcher is visible in the normal desktop specialist rail.');
  await readyButton.click();
  const specialist=page.locator('[data-chat-specialist-panel="research:'+fixture.seed.pending.run_id+'"]');
  const readyRead=changed(page,'read');await specialist.getByRole('button',{name:'Open result',exact:true}).click();
  const ready=await result(readyRead);equal(ready.research.reference,fixture.seed.pending.reference);
  await settled(page);await reader(page).getByText('Ready · private result · From this Chat',{exact:true}).waitFor();
  equal(ready.research.origin.message_id,null,'A ready result works without a delivered Chat message.');
  equal(ready.research.title,'wood fired oven temperature','Open result resolves the selected pending report subject.');
  await visibleBrief(page,ready.research);
  check((await reader(page).locator('[data-research-section="topic"]').textContent()).includes('Page excerpt checked'),
    'The reader distinguishes checked page excerpts from search leads in the canonical structured brief.');
  equal(await reader(page).locator('.vp3-media-research-sources a').count(),ready.research.sources.length,
    'The Sources list retains every canonical source alongside the structured findings.');
  for(const link of await reader(page).locator('.vp3-media-research-sources a').all()){
    check((await link.getAttribute('href')).startsWith('https://research.example/'));
    check((await link.getAttribute('rel')).includes('noopener'));
  }
  await capture(page,'desktop-private-ready',reader(page).locator('.vp3-media-research-actions:has([data-research-save])'));
  const beforeSave=await count('agent_reminders_v1'),workflowCount=await count('agent_workflow_runs');
  const saveWaiting=changed(page,'save');await reader(page).getByRole('button',{name:'Save for later',exact:true}).click();
  const saved=await result(saveWaiting);await settled(page);
  equal(saved.research.saved.saved,true);equal(await count('agent_reminders_v1'),beforeSave);
  equal(await count('agent_workflow_runs'),workflowCount,'Bookmarking does not schedule research.');
  await library(page,'saved');equal(await rows(page).count(),1);
  await selectedTabContrast(page,'saved');
  await capture(page,'desktop-saved-library',rows(page).first().getByRole('button',{name:'Open result'}));
  const reopen=changed(page,'read');await rows(page).first().getByRole('button',{name:'Open result'}).click();await result(reopen);await settled(page);
  await reader(page).getByRole('button',{name:'Remind me',exact:true}).click();
  equal(await reader(page).locator('[data-research-reminder-time]').inputValue(),'','Remind me asks for a time instead of choosing one.');
  equal(await count('agent_reminders_v1'),beforeSave);
  const time=new Date(Date.now()+86400000).toISOString().slice(0,16);
  await reader(page).locator('[data-research-reminder-time]').fill(time);
  await reader(page).locator('[data-research-reminder-timezone]').fill('UTC');
  await capture(page,'desktop-reminder-time',reader(page).locator('[data-research-reminder-submit]'));
  const schedule=page.waitForResponse(response=>response.url().endsWith('/api/media-research-reminder-v1.php'));
  await reader(page).getByRole('button',{name:'Schedule reminder',exact:true}).click();const scheduled=await result(schedule);await settled(page);
  equal([scheduled.start_local,scheduled.timezone,scheduled.status],[time+':00','UTC','active']);
  equal(await count('agent_reminders_v1'),beforeSave+1);

  // Lose only the acknowledgement after the real server has committed a save.
  await open(page,fixture.seed.private.reference);let intercepted=false,lostBody;
  await page.route('**/api/media-research-v1.php',async route=>{
    const body=route.request().postDataJSON();
    if(!intercepted&&body?.action==='save'){
      intercepted=true;lostBody=body;const real=await route.fetch();equal(real.status(),200);await route.abort('failed');
    }else await route.continue();
  });
  await reader(page).getByRole('button',{name:'Save for later',exact:true}).click();
  await panel(page).getByRole('button',{name:'Retry',exact:true}).waitFor({state:'visible'});
  check(intercepted);const savedRows=await count('media_research_saved_v1');
  const retryWait=changed(page,'save');await panel(page).getByRole('button',{name:'Retry',exact:true}).click();
  const retry=await result(retryWait);await settled(page);equal(retry.replayed,true);
  const lastSave=requests.filter(row=>row.body?.action==='save').at(-1).body;equal(lastSave,lostBody,'Retry sends the exact frozen request.');
  equal(await count('media_research_saved_v1'),savedRows);await page.unroute('**/api/media-research-v1.php');

  await fixture.helper('more',{title:'public garden planning',count:21});
  await library(page);equal(await rows(page).count(),10);check(await panel(page).getByRole('button',{name:'Next',exact:true}).isEnabled());
  await selectedTabContrast(page,'recent');
  const next=changed(page,'list');await panel(page).getByRole('button',{name:'Next',exact:true}).click();await result(next);await settled(page);
  check(await rows(page).count()>0);check(await panel(page).getByRole('button',{name:'Previous',exact:true}).isEnabled());
  await panel(page).locator('[data-research-search]').fill('public garden');
  const searching=changed(page,'list');await panel(page).getByRole('button',{name:'Search',exact:true}).click();await result(searching);await settled(page);
  equal(await rows(page).count(),10);check((await rows(page).allTextContents()).every(text=>text.includes('public garden planning')));
  await panel(page).locator('[data-research-search]').fill('no such topic');const empty=changed(page,'list');await panel(page).getByRole('button',{name:'Search',exact:true}).click();await result(empty);await settled(page);
  await panel(page).getByText('No matching research in this view.',{exact:true}).waitFor();

  await panel(page).getByRole('button',{name:'Back to Chat',exact:true}).click();
  await page.locator('#chatInput').fill('Research topic local public garden events');
  const typed=page.waitForResponse(response=>response.url().includes('/api/chat-v236.php')&&response.request().postDataJSON()?.action==='send');
  await page.locator('#sendChatButton').click();const typedResponse=await typed,typedData=await typedResponse.json();equal(typedResponse.status(),200,JSON.stringify(typedData));
  const directCard=page.locator('[data-research-canvas-message-id="'+typedData.assistant_message_id+'"]');
  await directCard.waitFor({state:'visible'});check((await directCard.textContent()).includes('local public garden events'));
  await capture(page,'desktop-direct-chat',directCard.getByRole('button',{name:'Open result',exact:true}));
  const directOpen=changed(page,'read');await directCard.getByRole('button',{name:'Open result',exact:true}).click();const direct=await result(directOpen);await settled(page);
  equal(direct.research.reference,{kind:'chat',message_id:typedData.assistant_message_id});
  equal(direct.research.sources.map(source=>source.coverage),['page_excerpt','page_excerpt']);
  await visibleBrief(page,direct.research);

  const phone=await pageFor({width:390,height:844},'&media_research_run='+fixture.seed.private.run_id);
  await reader(phone).waitFor({state:'visible'});await settled(phone);
  check((await reader(phone).textContent()).includes('wood fired oven temperature'),'An exact report URL opens after initial Chat restoration.');
  check(!new URL(phone.url()).searchParams.has('media_research_run'),'The one-use report route is consumed.');
  await capture(phone,'mobile390-reader',reader(phone).locator('.vp3-media-research-actions:has([data-research-save])'));
  const narrow=await pageFor({width:320,height:720});await library(narrow,'saved');
  equal(await rows(narrow).count(),2);await capture(narrow,'mobile320-library',rows(narrow).first().getByRole('button',{name:'Open result'}));
  const narrowRead=changed(narrow,'read');await rows(narrow).first().getByRole('button',{name:'Open result'}).click();
  const narrowResult=await result(narrowRead);await settled(narrow);
  await visibleBrief(narrow,narrowResult.research);
  await capture(narrow,'mobile320-reader',reader(narrow).locator('.vp3-media-research-actions:has([data-research-save])'));
  await fixture.control("UPDATE settings SET setting_value='0' WHERE setting_key='youtube_topic_research_owner_1'");
  const refresh=changed(narrow,'read');await panel(narrow).getByRole('button',{name:'Refresh',exact:true}).click();await result(refresh,403);await settled(narrow);
  equal(await reader(narrow).textContent(),'','Revoked results clear body and sources before showing recovery.');
  check(!(await panel(narrow).textContent()).includes('wood fired oven temperature'));
  await capture(narrow,'mobile320-unavailable',panel(narrow).getByRole('button',{name:'Refresh',exact:true}));
  equal(errors,[],'The shipped browser controllers produce no JavaScript errors.');
  await fs.writeFile(path.join(artifacts,'evidence.json'),JSON.stringify({engine,checks,captures:captures.map(file=>path.basename(file)),clearances,contrasts,
    real_http:true,provider_transport:'controlled fixtures',physical_device:false},null,2));
  console.log('MEDIA_RESEARCH_BROWSER_V1=PASS '+engine+' ('+checks+' checks; '+captures.length+' screenshots; real HTTP)');
}catch(error){
  if(browser){for(const context of contexts)for(const page of context.pages())await page.screenshot({path:path.join(artifacts,'failure-'+contexts.indexOf(context)+'.png'),fullPage:true}).catch(()=>{});}
  console.error(fixture.logs.split('\n').filter(line=>!/ Accepted$| Closing$/.test(line)).slice(-50).join('\n'));throw error;
}finally{for(const context of contexts)await context.close();await browser?.close();fixture.close();}
