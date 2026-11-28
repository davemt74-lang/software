import assert from 'node:assert/strict';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
import {startMusicCatalogReviewFixture,catalogReviewRoute} from './music-catalog-review-fixture-v1.mjs';

const playwright=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.MUSIC_CATALOG_REVIEW_BROWSER||'chromium';assert.ok(['chromium','webkit'].includes(engine));
const artifacts=resolve(process.env.MUSIC_CATALOG_REVIEW_ARTIFACT_DIR||`artifacts/music-catalog-review-v1/${engine}`);mkdirSync(artifacts,{recursive:true});
const f=await startMusicCatalogReviewFixture(),s=f.seed,ids=s.shared_catalog_ids;
let browser,checks=0;const evidence=[],screenshots=[],errors=[];
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;evidence.push(label);};
const ok=(a,label)=>{assert.ok(a,label);checks++;evidence.push(label);};
const capture=async(page,name)=>{await page.screenshot({path:join(artifacts,name),fullPage:false});screenshots.push(name);};
const count=table=>Number(f.readDb('SELECT COUNT(*) AS n FROM '+table)[0].n);
const reviewUrl=(query='Shared composition',issue='all',after=0)=>f.base+'/music-library.php?'+new URLSearchParams({workspace:'1',tab:'tracks',review:'1',q:query,issue,state:'active',after:String(after)});
const ready=page=>page.waitForFunction(()=>{const root=document.querySelector('#musicCatalogReview');return root&&!root.querySelector('.mcr-private')?.hidden&&root.querySelector('[data-review-results]')?.children.length;});
const state=async(page,value)=>page.locator(`[data-review-plan][data-review-state="${value}"]`).waitFor();
const settleNavigation=async page=>{if(page.viewportSize().width<=720)await page.waitForFunction(()=>{const n=document.getElementById('chatSidebar');return n&&n.getBoundingClientRect().right<=0&&n.getAnimations().every(a=>a.playState!=='running');});};
const show=async locator=>{await locator.evaluate(node=>{
  const scroller=node.closest('.ml-wrap');
  if(scroller)scroller.scrollTo({top:scroller.scrollTop+node.getBoundingClientRect().top-scroller.getBoundingClientRect().top-20,behavior:'instant'});
  else node.scrollIntoView({block:'start',behavior:'instant'});
});};
const geometry=async(page,label)=>{
  const result=await page.evaluate(()=>{
    const root=document.querySelector('#musicCatalogReview')||document.querySelector('[data-song-catalog-editor]');
    const visible=n=>n.getClientRects().length>0;
    const scrollers=[...document.querySelectorAll('body *')].filter(n=>visible(n)&&!n.matches('input,textarea,select')&&/auto|scroll/.test(getComputedStyle(n).overflowY)&&n.scrollHeight>n.clientHeight+2).map(n=>n.className||n.tagName);
    const controls=[...root.querySelectorAll('button,select,input:not([type=checkbox]):not([type=radio]):not([type=hidden]),.mcr-select-control,.mcr-party-choice,summary,.mcr-findings a')].filter(visible).map(n=>({text:(n.textContent||n.id).slice(0,80),height:n.getBoundingClientRect().height}));
    return {viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,rootWidth:root.clientWidth,rootScroll:root.scrollWidth,scrollers,controls};
  });
  ok(result.documentWidth<=result.viewport+1,label+' has no document overflow');ok(result.rootScroll<=result.rootWidth+1,label+' wraps content without horizontal overflow');
  equal(result.scrollers.length,1,label+' uses one vertical content scroller');
  ok(result.controls.every(x=>x.height>=43.5),label+' visible fields, controls, finding links and disclosures have44px targets: '+JSON.stringify(result.controls.filter(x=>x.height<43.5)));evidence.push({label,geometry:result});
};
const hit=locator=>locator.evaluate(n=>{const r=n.getBoundingClientRect(),p=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return r.top>=0&&r.bottom<=innerHeight&&(n===p||n.contains(p));});
const settledFocus=async page=>{
  await page.waitForLoadState('load');await page.evaluate(()=>document.fonts.ready);
  await page.waitForFunction(()=>{
    const n=document.querySelector('[data-review-focused]');if(!n)return false;
    const r=n.getBoundingClientRect(),header=document.querySelector('[data-member-header]')?.getBoundingClientRect().bottom||0;
    const point=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2),active=document.activeElement;
    const visible=r.top>=header&&r.bottom<=innerHeight&&(n===point||n.contains(point))&&(n===active||n.contains(active));
    const key=[r.top,r.bottom,r.left,r.right,document.querySelector('.ml-wrap')?.scrollTop].join(':');
    const previous=window.__catalogReviewFocusGeometry;
    const frames=visible&&previous?.node===n&&previous.key===key?previous.frames+1:0;
    window.__catalogReviewFocusGeometry={node:n,key,frames};return visible&&frames>=8;
  },undefined,{polling:'raf'});
};
const contextFor=async(width,height)=>{
  const context=await browser.newContext({viewport:{width,height},extraHTTPHeaders:{'X-User':'11'}});
  const [name,...parts]=f.cookie.split('=');await context.addCookies([{name,value:parts.join('='),url:f.base}]);return context;
};
try{
  const launch={headless:true};if(engine==='chromium'&&process.env.MUSIC_CATALOG_REVIEW_CHROMIUM_EXECUTABLE)launch.executablePath=process.env.MUSIC_CATALOG_REVIEW_CHROMIUM_EXECUTABLE;
  browser=await playwright[engine].launch(launch);
  for(const [width,height,label] of [[1440,1000,'desktop'],[390,844,'phone390'],[320,700,'phone320']]){
    const context=await contextFor(width,height),page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
    const requests=[];page.on('request',r=>{if(new URL(r.url()).pathname===catalogReviewRoute&&r.method()==='POST')requests.push(r.postDataJSON());});
    let losePreview=label==='phone390',loseCommit=label==='phone390';
    await page.route('**'+catalogReviewRoute,async route=>{const body=route.request().postDataJSON();
      if((body.action==='preview'&&losePreview)||(body.action==='commit'&&loseCommit)){
        if(body.action==='preview')losePreview=false;else loseCommit=false;
        await route.fetch();await route.abort('failed');
      }else await route.continue();
    });
    equal((await page.goto(reviewUrl())).status(),200,label+' opens the actual Music Library review');await ready(page);await settleNavigation(page);
    equal(await page.locator('[data-review-select]').count(),3,label+' filter shows the three exact shared recordings');
    await geometry(page,label+' catalog');await show(page.locator('.mcr-heading'));await capture(page,'catalog-'+label+'.png');
    const original=f.getMetadata(ids[0]).metadata.writers[0];
    for(const id of ids.slice(0,2))await page.locator(`[data-review-select="${id}"]`).check();
    const sourceValue=JSON.stringify([original.party_id,original.role]);
    await page.waitForFunction(value=>[...document.querySelector('#mcrSource').options].some(x=>x.value===value),sourceValue);
    await page.locator('#mcrSource').selectOption(sourceValue);
    const target=original.party_id===s.source_credit.party_id?s.target_party:s.source_credit;
    if(label==='phone320'){
      await page.locator('#mcrTargetKind').selectOption('new');await page.locator('#mcrTargetName').fill('Reviewed Composer 320');
      await page.locator('#mcrTargetIpi').fill('00333444555');await page.locator('#mcrTargetPro').fill('BMI');
    }else{
      await page.locator('#mcrPartyQuery').fill(target.name);await page.getByRole('button',{name:'Search contributors',exact:true}).click();
      await page.locator(`input[name="mcrTargetParty"][value="${target.party_id}"]`).check();
    }
    const beforePreview=f.coreSnapshot(),previewCount=count('music_catalog_review_plans_v1');
    await page.locator('[data-review-preview]').click();
    if(label==='phone390'){
      await page.getByRole('button',{name:'Retry preview',exact:true}).waitFor();
      equal(count('music_catalog_review_plans_v1'),previewCount+1,'Lost preview response still committed exactly one saved plan');
      await page.getByRole('button',{name:'Retry preview',exact:true}).click();
      const attempts=requests.filter(x=>x.action==='preview');equal(attempts[0],attempts[1],'Browser preview retry preserves the exact UUID and reviewed draft');
    }
    await state(page,'blocked');equal(f.coreSnapshot(),beforePreview,label+' preview does not edit catalog data');
    equal(await page.locator('[data-review-apply]').count(),0,label+' incomplete shared selection offers no apply action');
    ok((await page.locator('.mcr-work').textContent()).includes('Outside this selection'),label+' shared preview names an unselected affected recording');
    if(label==='phone390'){await show(page.locator('.mcr-work'));await capture(page,'shared-blocked-phone390.png');}
    await page.locator('[data-review-add-linked]').click();
    await page.waitForFunction(()=>document.querySelector('.mcr-selection')?.textContent.includes('3 of 50 songs selected'));
    await page.locator('[data-review-preview]').click();await state(page,'ready');
    equal(await page.locator('.mcr-work .mcr-plan-songs li').count(),3,label+' full shared preview includes every affected recording');
    await geometry(page,label+' reviewed plan');
    if(label==='desktop'){await show(page.locator('[data-review-plan] h2'));await capture(page,'preview-desktop.png');}
    if(label==='phone320'){
      await show(page.locator('.mcr-change-table'));await capture(page,'preview-phone320.png');
      await show(page.locator('.mcr-work'));await capture(page,'shared-scope-phone320.png');
      const staleEdit=await f.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'save',...f.catalogInput(ids[1],{title:'Shared composition - concurrent edit'})});equal(staleEdit.status,200,'Concurrent real editor change succeeds before apply');
      const afterEdit=f.coreSnapshot();await page.locator('[data-review-apply]').click();await state(page,'stale');
      equal(f.coreSnapshot(),afterEdit,'A real stale browser apply leaves the whole batch unchanged');
      equal(await page.locator('#mcrTargetName').inputValue(),'Reviewed Composer 320','Conflict preserves the contributor draft');
      equal(await page.locator('[data-review-apply]').count(),0,'Conflicted preview cannot still apply');
      await show(page.locator('.mcr-batch > .mcr-status'));await capture(page,'conflict-phone320.png');
      await page.getByRole('button',{name:'Create new preview',exact:true}).click();await state(page,'ready');
    }
    const beforeApply=ids.map(id=>f.getMetadata(id)),partiesBefore=count('music_parties_v1');
    const apply=page.locator('[data-review-apply]');await show(apply);ok(await hit(apply),label+' final Apply is visible and clear of native chrome');
    await apply.focus();equal(await apply.evaluate(n=>document.activeElement===n),true,label+' Apply accepts keyboard focus');
    await page.keyboard.press('Enter');
    if(label==='phone390'){
      const retry=page.getByRole('button',{name:'Retry applying reviewed changes',exact:true});await retry.waitFor();
      ok(await page.locator('#mcrTargetKind').isDisabled(),'Uncertain apply freezes the reviewed draft');
      await show(page.locator('.mcr-batch > .mcr-status'));await capture(page,'apply-retry-phone390.png');await retry.click();
      const commits=requests.filter(x=>x.action==='commit');equal(commits.length,2,'One uncertain apply and one explicit browser retry');equal(commits[0],commits[1],'Apply retry resends the exact server preview/hash only');
    }
    await state(page,'committed');
    for(const [index,id] of ids.entries()){
      const metadata=f.getMetadata(id);equal(metadata.revision,beforeApply[index].revision+1,label+' applies one revision to each reviewed recording');
      equal(metadata.metadata.rights_notes,beforeApply[index].metadata.rights_notes,label+' preserves unrelated private fields');
      equal(metadata.work_id,beforeApply[index].work_id,label+' retains composition identity');
    }
    equal(count('music_parties_v1'),partiesBefore+(label==='phone320'?1:0),label+' creates only an explicitly reviewed new contributor');
    const commitsBeforeReload=requests.filter(x=>x.action==='commit').length,snapshot=f.coreSnapshot();
    await page.reload();await ready(page);await state(page,'committed');await settleNavigation(page);
    equal(requests.filter(x=>x.action==='commit').length,commitsBeforeReload,label+' reload reads the saved result without a second mutation');equal(f.coreSnapshot(),snapshot,label+' restoring a completed review is read-only');
    await show(page.locator('[data-review-plan]'));
    if(label!=='desktop')await capture(page,'applied-'+label+'.png');
    const stored=await page.evaluate(()=>JSON.stringify(Object.fromEntries(Object.keys(sessionStorage).map(key=>[key,sessionStorage.getItem(key)]))));
    for(const secret of s.private_sentinels)ok(!stored.includes(secret),label+' browser checkpoint excludes private metadata '+secret);
    await context.close();
  }

  // Real finding links open the existing form, reveal the correct section and
  // retain a bounded return URL. The native page submits through its real writer.
  const context=await contextFor(1440,1000),page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
  for(const [width,height,label,field,issue] of [[1440,1000,'desktop','writers','credits'],[390,844,'phone390','isrc','identifiers'],[320,700,'phone320','artwork','artwork']]){
    await page.setViewportSize({width,height});const originalUrl=reviewUrl('Needs metadata',issue,s.incomplete_catalog_id-1);
    await page.goto(originalUrl);await ready(page);await settleNavigation(page);
    const finding=page.locator(`.mcr-findings a[href*="review_field=${field}"]`).first();const href=await finding.getAttribute('href');
    ok(href.includes('edit='+s.incomplete_catalog_id),label+' finding targets the exact song');await finding.click();
    await page.locator(`form[data-song-review-focus="${field}"]`).waitFor();
    await page.waitForFunction(expected=>{const form=document.querySelector('[data-song-catalog-editor]'),active=document.activeElement;
      if(!form?.contains(active))return false;
      if(expected==='writers')return !!active.closest('[data-party-group-container="writers"]');
      if(expected==='isrc')return active.matches('[data-identifier="isrc"]');
      return active.matches('[name="cover_photo_id"]');
    },field);
    ok(await page.evaluate(()=>{let n=document.activeElement;while(n){if(n.tagName==='DETAILS'&&!n.open)return false;n=n.parentElement;}return true;}),label+' exact field opens every enclosing details section');
    await settledFocus(page);
    ok(await hit(page.locator('[data-review-focused]')),label+' focused field is visibly reachable below native chrome');
    await geometry(page,label+' exact metadata editor');await capture(page,'field-'+field+'-'+label+'.png');
    ok(await hit(page.locator('[data-review-focused]')),label+' focused field remains visible after screenshot stylesheet synchronization');
    const back=page.getByRole('link',{name:'Back to catalog review',exact:true});const backUrl=new URL(await back.getAttribute('href'),f.base);
    equal(backUrl.searchParams.get('q'),'Needs metadata',label+' return link retains search');equal(backUrl.searchParams.get('issue'),issue,label+' return link retains review area');equal(backUrl.searchParams.get('after'),String(s.incomplete_catalog_id-1),label+' return link retains continuation');
    if(field==='writers'){
      const originalWork=f.getMetadata(s.incomplete_catalog_id).work_id;
      const add=page.locator('[data-party-add="writers"]');
      if(await add.isDisabled()){
        await page.locator('[data-review-composition-choice]').click();
        equal(await page.locator('[data-work-select]').evaluate(n=>document.activeElement===n),true,'Empty locked credits provide a usable explicit composition choice');
        await page.locator('[data-work-select]').selectOption('');
      }
      await add.click();await page.locator('[data-party-list="writers"] [data-party-field="name"]').first().fill('Manual reviewed writer');
      const save=page.getByRole('button',{name:'Save song',exact:true});await show(save);ok(await hit(save),'Native editor final Save remains reachable in its single scroller');
      await Promise.all([page.waitForNavigation({waitUntil:'load'}),save.click()]);await page.locator('form[data-song-review-focus="writers"]').waitFor();
      equal(new URL(page.url()).searchParams.get('review_after'),String(s.incomplete_catalog_id-1),'Actual native save redirects with the original review cursor');
      equal(f.getMetadata(s.incomplete_catalog_id).metadata.writers[0].name,'Manual reviewed writer','The focused native form saves through the canonical metadata writer');
      equal(f.getMetadata(s.incomplete_catalog_id).work_id,originalWork,'Explicitly editing this work preserves its canonical composition identity');
    }
    await page.getByRole('link',{name:'Back to catalog review',exact:true}).click();await ready(page);
    equal(new URL(page.url()).searchParams.get('after'),String(s.incomplete_catalog_id-1),label+' back navigation returns to the same review position');
    if(field==='writers'){
      await page.locator('.mcr-findings a[href*="review_field=writers_pro"]').click();
      await page.waitForFunction(()=>document.activeElement.matches('[data-party-field="pro"]')&&!!document.activeElement.closest('[data-party-group-container="writers"]'));
      ok(await page.locator('[data-party-group-container="writers"] [data-party-field="pro"]').first().evaluate(n=>n.readOnly),'Exact PRO focus keeps saved immutable contributor facts read-only');
      await settledFocus(page);
      await capture(page,'field-writers-pro-desktop.png');
      ok(await hit(page.locator('[data-review-focused]')),'Exact PRO field remains visible after screenshot stylesheet synchronization');
      await page.getByRole('link',{name:'Back to catalog review',exact:true}).click();await ready(page);
    }
  }
  const paging=f.addPaging();await page.goto(reviewUrl('Paging evidence','audio'));await ready(page);await settleNavigation(page);
  equal(await page.locator('[data-review-select]').count(),0,'A zero-finding scan renders a useful empty part of the catalog');
  const next=page.locator('[data-review-next]');ok(await next.isEnabled(),'Continue remains available after an empty400-row issue scan');
  await show(page.locator('#musicCatalogReview > .mcr-status'));await capture(page,'empty-issue-page-phone320.png');await next.click();
  await page.locator(`[data-review-select="${paging.at(-1)}"]`).waitFor();equal(await page.locator('[data-review-select]').count(),1,'Continuing reaches the later actual missing-audio finding');
  await geometry(page,'Continued320px findings');await show(page.locator('.mcr-row'));await capture(page,'continued-finding-phone320.png');
  const audio=page.locator('.mcr-findings a[href*="music-file-repair.php"]').first();equal(await audio.getAttribute('target'),'_blank','Audio repair opens the existing workflow while preserving the review tab');
  const popupPromise=page.waitForEvent('popup');await audio.click();const repair=await popupPromise;await repair.waitForLoadState();
  equal(new URL(repair.url()).searchParams.get('id'),String(paging.at(-1)),'Repair finding retains the exact catalog identity');
  ok((await repair.textContent('body')).includes('Replace'),'Actual repair page opens usable controls');await repair.close();
  await page.setViewportSize({width:1440,height:1000});await page.goto(reviewUrl());await ready(page);
  f.execute('UPDATE artist_workspaces_v181 SET artist_user_id=14 WHERE id=1');await page.getByRole('button',{name:'Search catalog',exact:true}).click();
  await page.getByRole('heading',{name:'Catalog review is unavailable',exact:true}).waitFor();
  ok(!(await page.locator('#musicCatalogReview').textContent()).includes('Shared composition - studio recording'),'Current authority loss removes private catalog row content');
  equal(await page.locator('[data-review-select]').count(),0,'Revoked review cannot retain actionable selections');
  await show(page.locator('#musicCatalogReview h1'));await capture(page,'revoked-desktop.png');await context.close();
  equal(errors,[],'Both native editor and review runtime complete without browser errors');
  ok(!/PHP Warning|Fatal error|Parse error/.test(f.logs),'Real review, editor and repair routes emit no PHP failures');
  writeFileSync(join(artifacts,'evidence.json'),JSON.stringify({browser:engine,checks,skips:0,screenshots,evidence},null,2)+'\n');
  console.log('MUSIC_CATALOG_REVIEW_BROWSER_V1=PASS '+engine+' ('+checks+' checks; '+screenshots.length+' screenshots; zero skips)');
}catch(error){console.error(f.logs.slice(-5000));throw error;}
finally{await browser?.close();f.close();}
