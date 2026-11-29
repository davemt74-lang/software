import assert from 'node:assert/strict';
import {randomBytes} from 'node:crypto';
import {execFileSync,spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';

// Real package editor, pricing API, bootstrap, sessions, permissions, storage and
// calculator against disposable native SQL. No application/authentication stubs.
assert.ok(process.argv.includes('mysql'),'Run this actual package-page suite with mysql and VP3_TEST_MYSQL_* credentials.');
const source=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-sm2b-http-browser-'));
const artifacts=process.env.VP3_SM2B_SCREENSHOT_DIR||path.join(os.tmpdir(),'vp3-sm2b-http-browser-images');
const fixture=path.join(source,'tests/fixtures/specialist-pricing-http-v1.php'),php=process.env.PHP_BINARY||'php';
const env={...process.env,VP3_PRICING_HTTP_ROOT:root,VP3_PRICING_HTTP_MYSQL:'1',
  VP3_PRICING_HTTP_DATABASE:'vp3_pricing_http_'+randomBytes(6).toString('hex'),VP3_PRICING_HTTP_ROLE:'page'};
const run=(action,...args)=>{
  const value=execFileSync(php,[fixture,action,...args],{env,encoding:'utf8',maxBuffer:10*1024*1024});
  return value.trim()?JSON.parse(value):null;
};
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
let browser,server,logs='',checks=0,initialized=false;
const errors=[],pricingRequests=[];
const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
const unchangedOutsidePlan=(before,after)=>{
  for(const [table,hash] of Object.entries(before.tables))if(table!=='settings')assert.equal(after.tables[table],hash,'Unexpected '+table+' change');
  assert.deepEqual(Object.keys(after.tables),Object.keys(before.tables));
  const withoutPlan=values=>Object.fromEntries(Object.entries(values).filter(([key])=>key!=='specialist_pricing_v1.package.1'));
  assert.deepEqual(withoutPlan(after.settings),withoutPlan(before.settings));assert.deepEqual(after.due,before.due);
};
try{
  await fs.mkdir(artifacts,{recursive:true});await fs.mkdir(path.join(root,'api'));
  await fs.cp(path.join(source,'includes'),path.join(root,'includes'),{recursive:true});
  await fs.cp(path.join(source,'admin'),path.join(root,'admin'),{recursive:true});
  for(const item of await fs.readdir(source,{withFileTypes:true})){
    if(item.isFile()&&/\.(js|css)$/.test(item.name))await fs.copyFile(path.join(source,item.name),path.join(root,item.name));
  }
  await fs.copyFile(path.join(source,'api/specialist-pricing-v1.php'),path.join(root,'api/specialist-pricing-v1.php'));
  await fs.copyFile(path.join(source,'api/member-notifications.php'),path.join(root,'api/member-notifications.php'));
  await fs.writeFile(path.join(root,'ready.txt'),'ready');
  const setup=run('setup');initialized=true;
  const probe=net.createServer();await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
  const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
  const base='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+path.join(root,'sessions'),'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',chunk=>{logs+=chunk;});
  let ready=false;
  for(let attempt=0;attempt<80;attempt++){
    try{if((await fetch(base+'/ready.txt')).ok){ready=true;break;}}catch{}
    await new Promise(resolve=>setTimeout(resolve,50));
  }
  assert.ok(ready,logs);
  const api=async(input={},method='GET',status=200)=>{
    const headers={Cookie:setup.sessions[2].cookie,'X-VP3-Owner-Binding':setup.sessions[2].binding,'X-CSRF-Token':setup.sessions[2].csrf};
    if(method==='POST')headers['Content-Type']='application/json';
    const response=await fetch(base+'/api/specialist-pricing-v1.php'+(method==='GET'?'?'+new URLSearchParams({package_id:1,...input}):''),{
      method,headers,...(method==='POST'?{body:JSON.stringify({package_id:1,ownerBinding:setup.sessions[2].binding,csrf_token:setup.sessions[2].csrf,...input})}:{})});
    const text=await response.text();assert.equal(response.status,status,text);return JSON.parse(text);
  };
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:1280,height:1000}});
  const login=async id=>{
    await context.clearCookies();const [name,value]=setup.sessions[id].cookie.split('=');
    await context.addCookies([{name,value,url:base}]);
  };
  await login(2);
  const page=await context.newPage();page.setDefaultTimeout(12000);page.on('pageerror',error=>errors.push(error.message));
  page.on('request',request=>{if(new URL(request.url()).pathname==='/api/specialist-pricing-v1.php')pricingRequests.push(request);});
  const panel=()=>page.locator('#specialistPricingPreview'),result=()=>page.locator('[data-pricing-results]');
  const field=key=>page.locator('[data-pricing-field="'+key+'"]'),group=id=>page.locator('[data-pricing-group="'+id+'"]');
  const idle=()=>page.waitForFunction(()=>document.getElementById('specialistPricingPreview').getAttribute('aria-busy')!=='true');
  const click=async name=>{await panel().getByRole('button',{name,exact:true}).click();await idle();};
  const open=async()=>{
    await panel().locator(':scope > summary').click();await field('included_compute_monthly').waitFor();await idle();
  };
  const draftSnapshot=()=>page.locator('#packageForm').evaluate(form=>[...new FormData(form)]);
  const response=await page.goto(base+'/admin/packages.php?edit=1');assert.equal(response.status(),200);
  await page.waitForLoadState('networkidle');
  await check('Actual delegated package manager loads the unchanged editor; private planning data waits for an authorized request',async()=>{
    assert.equal(pricingRequests.length,0);
    assert.equal(await page.locator('[name="monthly_price_cents"]').inputValue(),'2900');
    assert.equal(await page.locator('[name="annual_price_cents"]').inputValue(),'30000');
    assert.equal(await page.locator('#packageModal').getAttribute('aria-hidden'),'false');
    assert.doesNotMatch(await page.content(),/private-(?:key|soul|trace|config|password|live-price|invoice)-canary/);
  });
  await page.locator('[name="name"]').fill('Unsaved package name');
  await page.locator('[name="description"]').fill('Unsaved description must survive planning actions.');
  await page.locator('[name="monthly_price_cents"]').fill('3100');await page.locator('[name="annual_price_cents"]').fill('31999');
  await page.locator('[name="ai_tokens_monthly"]').fill('23000');await page.locator('[name="sort_order"]').fill('99');
  const formDraft=await draftSnapshot();
  const before=run('snapshot');
  await open();
  await check('Actual pricing GET and preview are read-only and expose missing estimates rather than fabricated zero',async()=>{
    assert.equal(await result().getAttribute('data-pricing-status'),'incomplete');
    assert.equal(await field('included_compute_monthly').inputValue(),'');assert.equal(await group('development').count(),0);
    await field('included_compute_monthly').fill('2');await field('shared_overhead_monthly').fill('1');
    await group('coding').fill('1');await group('gmail').fill('3');await group('marketing').fill('5');
    await field('commercial_mode').selectOption('margin');await field('commercial_rate_percent').fill('20');
    await field('included_compute_monthly').press('Enter');
    assert.equal(page.url(),base+'/admin/packages.php?edit=1');
    await click('Preview');
    assert.equal(await result().getAttribute('data-pricing-status'),'ready');
    assert.match(await result().innerText(),/\$7\.00 – \$11\.00/);assert.match(await result().innerText(),/\$8\.75 – \$13\.75/);
    assert.match(await result().innerText(),/\$29\.00\/month/);assert.match(await result().innerText(),/\$31\.00\/month/);
    assert.match(await result().innerText(),/\$319\.99\/year/);assert.match(await result().innerText(),/Uses unsaved package inputs/);
    assert.deepEqual(run('snapshot'),before);assert.deepEqual(await draftSnapshot(),formDraft);
  });
  await check('Actual assumption saves persist only the planning key and preserve all unsaved package fields',async()=>{
    await click('Save assumptions');assert.match(await panel().innerText(),/Assumptions saved/);
    const after=run('snapshot');unchangedOutsidePlan(before,after);
    const saved=JSON.parse(after.settings['specialist_pricing_v1.package.1']);
    assert.equal(saved.assumptions.commercial_mode,'margin');assert.equal(saved.assumptions.commercial_rate_percent,'20');
    assert.equal(saved.saved_by,2);assert.deepEqual(await draftSnapshot(),formDraft);
    assert.equal((await api()).package.monthly_price_cents,2900);
    await group('marketing').fill('');await click('Save assumptions');
    assert.equal((await api()).plan.assumptions.extra_group_compute_monthly.marketing,null);
    await group('marketing').fill('5');await click('Save assumptions');
  });
  await check('Real competing-plan conflicts retain the local draft until the latest saved assumptions are reviewed',async()=>{
    const other=await api();
    await api({action:'save',revision:other.plan.revision,package_revision:other.package.revision,
      assumptions:{...other.plan.assumptions,included_compute_monthly:'4'}},'POST');
    await field('included_compute_monthly').fill('2.5');await click('Save assumptions');
    assert.match(await panel().innerText(),/Review saved assumptions before retrying/);
    assert.equal(await field('included_compute_monthly').inputValue(),'2.5');
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),true);
    await click('Review saved assumptions');assert.match(await panel().locator('.sp-review').innerText(),/USD 4\/month/);
    assert.equal(await field('included_compute_monthly').inputValue(),'2.5');
    await click('Save assumptions');assert.equal((await api()).plan.assumptions.included_compute_monthly,'2.5');
    assert.deepEqual(await draftSnapshot(),formDraft);
  });
  await check('A real preview cannot accept changed planning revisions until the manager explicitly reviews them',async()=>{
    const other=await api();
    await api({action:'save',revision:other.plan.revision,package_revision:other.package.revision,
      assumptions:{...other.plan.assumptions,shared_overhead_monthly:'8'}},'POST');
    await click('Preview');assert.match(await panel().innerText(),/Review saved assumptions before saving/);
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),true);
    assert.equal(await field('shared_overhead_monthly').inputValue(),'1');
    await click('Review saved assumptions');assert.match(await panel().locator('.sp-review').innerText(),/USD 8\/month/);
    assert.equal(await field('shared_overhead_monthly').inputValue(),'1');
    await click('Save assumptions');assert.equal((await api()).plan.assumptions.shared_overhead_monthly,'1');
    assert.deepEqual(await draftSnapshot(),formDraft);
  });
  await check('Real source-package revisions require review without copying a changed live price into the package draft',async()=>{
    run('sql','UPDATE subscription_packages SET monthly_price_cents=3300 WHERE id=1');
    await click('Save assumptions');assert.match(await panel().innerText(),/This package changed/);
    await click('Review saved assumptions');assert.match(await panel().locator('.sp-review').innerText(),/\$33\.00\/month/);
    assert.equal(await page.locator('[name="monthly_price_cents"]').inputValue(),'3100');
    const prior=run('snapshot');await click('Save assumptions');unchangedOutsidePlan(prior,run('snapshot'));
    assert.equal((await api()).package.monthly_price_cents,3300);
    assert.deepEqual(await draftSnapshot(),formDraft);await click('Preview');
  });
  await check('Real package modal and preview fit desktop, 390px and 320px with accessible controls and one scroller',async()=>{
    await panel().locator('.sp-review').evaluate(node=>{node.open=false;});
    for(const width of [1280,390,320]){
      await page.setViewportSize({width,height:1000});
      await panel().evaluate(node=>node.scrollIntoView({block:'start'}));
      const geometry=await panel().evaluate(node=>({width:node.clientWidth,scroll:node.scrollWidth,overflow:getComputedStyle(node).overflowY,
        doc:document.documentElement.scrollWidth,viewport:innerWidth,
        modal:[document.querySelector('.admin-modal-body').clientWidth,document.querySelector('.admin-modal-body').scrollWidth],
        controls:[...node.querySelectorAll('input,select,button')].filter(item=>item.getClientRects().length).map(item=>item.getBoundingClientRect().height)}));
      assert.ok(geometry.scroll<=geometry.width+1&&geometry.doc<=geometry.viewport+1&&geometry.modal[1]<=geometry.modal[0]+1,JSON.stringify(geometry));
      assert.equal(geometry.overflow,'visible');assert.ok(geometry.controls.every(height=>height>=43.5));
      await page.screenshot({path:path.join(artifacts,'pricing-real-inputs-'+width+'.png')});
      await result().evaluate(node=>node.scrollIntoView({block:'start'}));
      await page.screenshot({path:path.join(artifacts,'pricing-real-results-'+width+'.png')});
    }
  });
  await check('New packages preview without creating a package and trial packages keep an explicit unavailable monthly model',async()=>{
    const prior=run('snapshot');
    await page.goto(base+'/admin/packages.php?new=1');await page.waitForLoadState('networkidle');await open();
    await field('included_compute_monthly').fill('1');await field('shared_overhead_monthly').fill('0');
    await field('commercial_mode').selectOption('fixed_fee');await field('fixed_fee_monthly').fill('1');await click('Preview');
    assert.equal(await result().getAttribute('data-pricing-status'),'ready');assert.match(await result().innerText(),/\$2\.00/);
    assert.equal(await panel().getByRole('button',{name:'Save assumptions',exact:true}).isDisabled(),true);
    assert.equal(run('snapshot').tables.subscription_packages,prior.tables.subscription_packages);
    await page.goto(base+'/admin/packages.php?edit=4');await page.waitForLoadState('networkidle');await open();
    assert.equal(await result().getAttribute('data-pricing-status'),'unsupported_trial');
    assert.equal(await result().getByText('Modeled package price',{exact:true}).count(),0);
  });
  await check('Switching real signed-in accounts quarantines prior private pricing assumptions',async()=>{
    await page.goto(base+'/admin/packages.php?edit=1');await page.waitForLoadState('networkidle');await open();
    await login(3);await click('Preview');await panel().getByText(/Pricing access changed/).waitFor();
    assert.equal(await panel().locator('input,select,button,[data-pricing-results]').count(),0);
  });
  assert.deepEqual(errors,[]);
  const failures=logs.split('\n').filter(line=>/PHP (?:Fatal error|Warning)|SQLSTATE|reconcile failed|readonly database/.test(line));
  assert.deepEqual(failures,[]);
  console.log('SPECIALIST_PRICING_HTTP_BROWSER_V1=PASS ('+checks+' native scenarios)');
}catch(error){console.error(logs.slice(-7000));throw error;}
finally{
  if(browser)await browser.close();
  if(server&&server.exitCode===null){server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));}
  if(initialized)run('cleanup');
  await fs.rm(root,{recursive:true,force:true});
}
