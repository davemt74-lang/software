import assert from 'node:assert/strict';
import {mkdirSync,writeFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
import {startMusicCatalogReviewFixture,catalogReviewRoute} from './music-catalog-review-fixture-v1.mjs';
import {catalogCapture,catalogContrast} from './music-catalog-browser-helpers-v1.mjs';

const playwright=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.MUSIC_CATALOG_REVIEW_BROWSER||'chromium';assert.ok(['chromium','webkit'].includes(engine));
const artifacts=resolve(process.env.MUSIC_CATALOG_REVIEW_ARTIFACT_DIR||`artifacts/music-catalog-review-v1/${engine}`);mkdirSync(artifacts,{recursive:true});
const f=await startMusicCatalogReviewFixture(),s=f.seed;
let browser,checks=0;const evidence=[],screenshots=[],errors=[];
const equal=(a,b,label)=>{assert.deepEqual(a,b,label);checks++;};
const ok=(value,label)=>{assert.ok(value,label);checks++;};
const reviewUrl=(query='Shared composition',review='all',state='all')=>f.base+'/music-catalog-review.php?'+new URLSearchParams({workspace:'1',query,review,state});
const capture=async(page,locator,name)=>{const file=join(artifacts,name+'.png');await catalogCapture(page,locator,file,name,ok,evidence);screenshots.push(name+'.png');};
const ready=page=>page.waitForFunction(()=>{const r=document.querySelector('[data-review-results]');return r&&document.querySelector('[data-review-coverage]')?.textContent.includes('Checked');});
const planState=(page,state)=>page.locator(`[data-credit-preview-result][data-preview-state="${state}"]`).waitFor();
async function context(width,height){
  const result=await browser.newContext({viewport:{width,height},extraHTTPHeaders:{'X-User':'11'}});
  const [name,...parts]=f.cookie.split('=');await result.addCookies([{name,value:parts.join('='),url:f.base}]);return result;
}
async function choose(page,scope,searchSelector,party){
  const host=page.locator(scope);await host.locator('details').filter({has:page.locator(searchSelector)}).locator('summary').first().click();
  await host.locator(searchSelector).fill(party.name);await host.getByRole('button',{name:'Search contributors',exact:true}).click();
  await host.locator('input[type=radio][value="'+party.party_id+'"]').check();
}
async function controls(page,label){
  const result=await page.locator('[data-catalog-review]').evaluate(root=>{
    const elements=[...root.querySelectorAll('button,input:not([type=checkbox]):not([type=radio]):not([type=hidden]),select,summary,.mcr-checkbox,.mcr-choice')].filter(x=>x.getClientRects().length);
    return elements.map(x=>({label:(x.textContent||x.name||x.getAttribute('aria-label')||x.tagName).slice(0,60),height:x.getBoundingClientRect().height}));
  });ok(result.every(x=>x.height>=43.5),label+' controls have44px targets: '+JSON.stringify(result.filter(x=>x.height<43.5)));
}
try{
  browser=await playwright[engine].launch({headless:true,executablePath:process.env.MUSIC_CATALOG_REVIEW_BROWSER_EXECUTABLE||undefined});
  const archive=await f.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'delete',...f.catalogInput(s.shared_catalog_ids[2])});
  equal(archive.status,200,'The fixture archives a real shared sibling through the existing endpoint.');await f.json(archive);
  for(const [width,height,label] of [[1440,1000,'desktop'],[390,844,'phone390'],[320,740,'phone320']]){
    const ctx=await context(width,height),page=await ctx.newPage();page.on('pageerror',error=>errors.push(error.message));
    const requests=[];page.on('request',request=>{if(new URL(request.url()).pathname===catalogReviewRoute&&request.method()==='POST')requests.push(request.postDataJSON());});
    let loseApply=label==='phone390';
    await page.route('**'+catalogReviewRoute,async route=>{
      if(route.request().postDataJSON().action==='apply'&&loseApply){loseApply=false;const committed=await route.fetch();equal(committed.status(),200,'The real server committed before the response was lost.');await route.abort('failed');}
      else await route.continue();
    });
    await page.goto(reviewUrl());await ready(page);equal(await page.locator('[data-recording-select]').count(),3,label+' lists the complete shared composition, including its archived sibling.');
    await controls(page,label+' native page');await capture(page,page.locator('[data-review-coverage]'),'catalog-'+label);
    if(label==='desktop')await catalogContrast(page,page.getByRole('button',{name:'Search catalog',exact:true}),'Search catalog',ok,evidence);
    await page.locator('[data-recording-select][value="'+s.shared_recording_ids[0]+'"]').check();
    const original=f.getMetadata(s.shared_catalog_ids[0]).metadata.writers[0];
    await choose(page,'[data-credit-source]','[data-credit-source-search]',original);
    await page.locator('[data-credit-field="writers"]').check();
    const target=original.party_id===s.source_credit.party_id?s.target_party:s.source_credit;
    if(label==='phone320'){
      await page.getByRole('combobox',{name:'Replacement',exact:true}).selectOption('new');await page.getByLabel('Contributor name',{exact:true}).fill('Reviewed mobile composer');
      await page.getByLabel('IPI / CAE, if known',{exact:true}).fill('00777888999');await page.getByLabel('PRO / collecting society, if known',{exact:true}).fill('ASCAP');
    }else await choose(page,'[data-credit-replacement]','[data-credit-target-search]',target);
    const beforePreview=f.coreSnapshot();await page.locator('[data-credit-preview]').click();await planState(page,'incomplete');
    equal(await page.locator('.mcr-main').evaluate(node=>node.scrollTop),0,label+' incomplete preview focus keeps the member header fixed.');
    equal(f.coreSnapshot(),beforePreview,label+' incomplete preview creates no canonical metadata or parties.');
    equal(await page.locator('[data-credit-apply]').count(),0,label+' cannot apply a partial shared selection.');
    equal(await page.locator('[data-additional-recording]').count(),2);
    ok((await page.locator('[data-credit-additional]').textContent()).includes('Archived'),'Archived impact is explicitly visible.');
    if(label==='phone390')await capture(page,page.locator('[data-credit-additional]'),'shared-impact-phone390');
    for(const checkbox of await page.locator('[data-additional-recording]').all())await checkbox.check();
    await page.getByRole('button',{name:'Add the checked recordings',exact:true}).click();
    await page.locator('[data-credit-preview]').click();await planState(page,'ready');
    equal(await page.locator('.mcr-main').evaluate(node=>node.scrollTop),0,label+' ready preview focus scrolls only its content owner.');
    equal(await page.locator('.mcr-work .mcr-plan-songs li').count(),3,label+' complete preview names all three affected recordings.');
    equal(await page.locator('[data-credit-apply]').isEnabled(),false,'Apply requires a separate explicit confirmation.');
    if(label==='desktop')await capture(page,page.locator('.mcr-change-table'),'reviewed-occurrences-desktop');
    if(label==='phone320'){
      await capture(page,page.locator('.mcr-change-table'),'reviewed-occurrences-phone320');
      const edited=await f.postJson('/api/music-song-metadata-v1.php',{workspace_id:1,action:'save',...f.catalogInput(s.shared_catalog_ids[1],{title:'Shared composition - concurrent canonical edit'})});
      equal(edited.status,200);await f.json(edited);const afterEdit=f.coreSnapshot();
      await page.locator('[data-credit-confirm]').check();await page.locator('[data-credit-apply]').click();await planState(page,'stale');
      equal(f.coreSnapshot(),afterEdit,'Stale browser apply cannot partially mutate the shared work.');
      equal(await page.locator('[data-credit-apply]').count(),0);await capture(page,page.locator('[data-credit-conflicts]'),'conflict-phone320');
      await page.getByRole('button',{name:'Create a new preview',exact:true}).click();await planState(page,'ready');
    }
    const before=s.shared_catalog_ids.map(id=>f.getMetadata(id));await page.locator('[data-credit-confirm]').check();
    const apply=page.locator('[data-credit-apply]');ok(await apply.isEnabled(),'Reviewed complete proposal is explicitly applicable.');
    await capture(page,apply,'explicit-apply-'+label);
    if(label==='desktop')await catalogContrast(page,apply,'Apply reviewed change',ok,evidence);
    await apply.click();
    if(label==='phone390'){
      const retry=page.locator('[data-credit-retry]').filter({hasText:'Retry the same apply request'});await retry.waitFor();
      await page.waitForFunction(()=>[...document.querySelectorAll('[data-credit-retry]')].some(control=>control.textContent==='Retry the same apply request'&&!control.disabled));
      await capture(page,retry,'lost-acknowledgment-phone390');await retry.click();
      const attempts=requests.filter(x=>x.action==='apply');equal(attempts.length,2);equal(attempts[0],attempts[1],'Uncertain apply resends the exact frozen UUID, preview/hash and selection.');
    }
    await page.locator('[data-credit-receipt]').waitFor();
    for(const [index,id] of s.shared_catalog_ids.entries())equal(f.getMetadata(id).revision,before[index].revision+1,label+' appends one revision per affected recording.');
    equal(f.getMetadata(s.shared_catalog_ids[2]).archived_at,before[2].archived_at,label+' preserves the archived sibling lifecycle.');
    await capture(page,page.locator('[data-credit-receipt] h2'),'completion-'+label);
    const appliedCount=requests.filter(x=>x.action==='apply').length;await page.reload();await page.locator('[data-credit-receipt]').waitFor();
    equal(requests.filter(x=>x.action==='apply').length,appliedCount,'Reload opens the saved receipt without applying again.');
    const storage=await page.evaluate(()=>JSON.stringify({local:{...localStorage},session:{...sessionStorage}}));
    for(const secret of s.private_sentinels)ok(!storage.includes(secret),'Browser storage excludes unrelated private source metadata.');
    await ctx.close();
  }

  const ctx=await context(320,740),page=await ctx.newPage();page.on('pageerror',error=>errors.push(error.message));
  await page.goto(reviewUrl('Needs metadata'));await ready(page);
  const song=page.locator('[data-review-results] a[href*="music-library.php"]').first(),href=new URL(await song.getAttribute('href'),f.base);
  equal(Number(href.searchParams.get('edit')),s.incomplete_catalog_id,'Native finding targets exact catalog identity.');
  const editor=await ctx.newPage();const opened=await editor.goto(href.href);equal(opened.status(),200);await editor.locator('[data-song-catalog-editor]').waitFor();
  // Follow the fragment destination with an actual user scroll through the
  // form. WebKit otherwise preserves the initial fragment anchor on the style
  // recalculation performed by screenshot capture, undoing a scripted scroll.
  await editor.waitForLoadState('networkidle');
  const editorViewport=await editor.locator('.ml-wrap').boundingBox(),editorStart=await editor.locator('.ml-wrap').evaluate(node=>node.scrollTop);
  await editor.mouse.move(editorViewport.x+editorViewport.width-6,editorViewport.y+editorViewport.height/2);await editor.mouse.wheel(0,240);
  await editor.waitForFunction(previous=>document.querySelector('.ml-wrap').scrollTop>previous,editorStart);
  await capture(editor,editor.getByRole('button',{name:'Save song',exact:true}),'native-editor-phone320');await editor.close();
  const paging=f.addPaging();await page.goto(reviewUrl('Paging evidence','audio','active'));await ready(page);
  equal(await page.locator('[data-recording-select]').count(),0,'A zero-match scan remains distinct from the end of the catalog.');
  ok(await page.locator('[data-review-next]').isEnabled(),'Continuation remains available after1000 candidates with no matching finding.');
  await capture(page,page.locator('[data-review-next]'),'empty-continuation-phone320');await page.locator('[data-review-next]').click();await ready(page);
  const found=f.getMetadata(paging.at(-1));await page.locator('[data-recording-select][value="'+found.recording_id+'"]').waitFor();
  const repair=page.locator('[data-review-results] a[href*="music-file-repair.php"]').first();
  const repairUrl=new URL(await repair.getAttribute('href'),f.base);equal(Number(repairUrl.searchParams.get('id')),paging.at(-1));
  const target=await ctx.newPage();equal((await target.goto(repairUrl.href)).status(),200);ok((await target.textContent('body')).includes('Replace'),'Actual repair destination has usable native controls.');await target.close();
  f.execute('UPDATE artist_workspaces_v181 SET artist_user_id=14 WHERE id=1');await page.getByRole('button',{name:'Search catalog',exact:true}).click();
  await page.getByRole('heading',{name:'Catalog review is unavailable',exact:true}).waitFor();
  equal(await page.locator('[data-recording-select]').count(),0);ok(!(await page.locator('[data-catalog-review]').textContent()).includes('Paging evidence'),'Revocation clears retained private labels and actions.');
  await capture(page,page.locator('[data-catalog-review] h1'),'revoked-phone320');await ctx.close();
  equal(errors,[],'Shipped native review/editor controllers have no browser exceptions.');
  ok(!/PHP Warning|Fatal error|Parse error/.test(f.logs),'Actual native HTTP routes have no PHP failure.');
  writeFileSync(join(artifacts,'evidence.json'),JSON.stringify({browser:engine,checks,skips:0,screenshots,evidence},null,2)+'\n');
  console.log('MUSIC_CATALOG_REVIEW_BROWSER_V1=PASS '+engine+' ('+checks+' checks; '+screenshots.length+' screenshots; zero skips)');
}catch(error){console.error(f.logs.split('\n').filter(line=>!/ Accepted$| Closing$/.test(line)).slice(-30).join('\n'));throw error;}
finally{await browser?.close();f.close();}
