import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({insights:true}),{chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');let browser,checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;};
const origin='https://cloud.example',directory=path.resolve('artifacts/chat-source-commands/github-ci-insights');
try{
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:1365,height:1000}}),errors=[],requests=[];let hold=null,actor='1';
  context.on('page',page=>page.on('pageerror',error=>errors.push(error.message)));
  await context.route(origin+'/**',async route=>{
    const req=route.request(),url=new URL(req.url()),headers={...req.headers(),'X-Test-User':actor};delete headers.host;delete headers['content-length'];
    const action=(()=>{try{return JSON.parse(req.postData()||'{}').action;}catch{return '';}})();requests.push({path:url.pathname,action});
    const response=await fetch(f.base+url.pathname+url.search,{method:req.method(),headers,body:['GET','HEAD'].includes(req.method())?undefined:req.postDataBuffer(),redirect:'manual'}),body=Buffer.from(await response.arrayBuffer());
    if(hold&&url.pathname==='/api/github-ci-insights-v1.php'){const gate=hold;hold=null;gate.entered();await gate.wait;}
    await route.fulfill({status:response.status,headers:Object.fromEntries(response.headers),body});
  });
  const page=await context.newPage();page.setDefaultTimeout(15000);await page.goto(origin+'/github-workspace.php');const watch=page.locator('[data-github-ci-watch]').filter({has:page.locator('[data-github-ci-open]')}).first();
  await watch.waitFor();const watchId=await watch.getAttribute('data-github-ci-watch');
  // Exercise PR17, whose native fixture has a verified failed-then-passed attempt.
  const id=f.scalar('SELECT id FROM agent_github_watches_v1 WHERE number=17'),control=page.locator('[data-github-ci-watch="'+id+'"]');
  check(requests.filter(r=>r.path==='/api/github-ci-insights-v1.php').length===0,'owner overview makes no automatic CI metadata requests');
  await control.getByRole('button',{name:'CI performance',exact:true}).focus();await page.keyboard.press('Enter');let panel=control.locator('[data-github-ci-panel]');
  await panel.getByRole('button',{name:'Analyze current PR',exact:true}).waitFor();await page.waitForFunction(()=>{const panel=document.querySelector('[data-github-ci-panel]');return panel&&!panel.querySelector('[data-github-ci-action="analyze"]').disabled;});
  check(requests.filter(r=>r.path==='/api/github-ci-insights-v1.php').every(r=>r.action==='read'),'opening an insight panel reads only the saved snapshot');
  check(Number(f.scalar('SELECT COUNT(*) FROM agent_github_ci_insights_v1'))===0,'opening the real panel does not create a snapshot or request a provider');
  await panel.getByRole('button',{name:'Analyze current PR',exact:true}).focus();await page.keyboard.press('Enter');await panel.getByText('Historical workflow performance',{exact:true}).waitFor();
  check(await page.evaluate(()=>document.activeElement?.hasAttribute('data-github-ci-status')),'keyboard analysis returns focus to the report status');
  check((await panel.textContent()).includes('1 failed then passed')&&(await panel.textContent()).includes('does not prove a flaky test'),'retry effectiveness is distinguished from a verified flaky-test cause');
  check(await panel.locator('img,script').count()===0&&(await panel.textContent()).includes('<img')&&(await panel.textContent()).includes('<script>'),'provider names remain literal and cannot create active report DOM');
  check((await panel.textContent()).includes('Cost unknown: no rate supplied.')&&(await panel.textContent()).includes('not a GitHub bill'),'absent pricing remains unknown with honest billing limits');
  const count=requests.filter(r=>r.path==='/api/github-ci-insights-v1.php').length;await panel.getByLabel('Optional USD per measured job minute',{exact:true}).fill('0.01');await panel.getByText('Illustrative estimate: USD 0.4000',{exact:true}).waitFor();
  check(requests.filter(r=>r.path==='/api/github-ci-insights-v1.php').length===count,'editing a local cost assumption does not call GitHub, a model or the server');
  await panel.getByLabel('Optional USD per measured job minute',{exact:true}).fill('-1');check((await panel.locator('[data-github-ci-estimate]').textContent()).includes('Enter a decimal rate'),'invalid cost assumptions cannot produce a displayed price');await panel.getByLabel('Optional USD per measured job minute',{exact:true}).fill('0.01');
  check(await panel.getByRole('button',{name:'Analyze current PR',exact:true}).isDisabled(),'saved cooldown prevents repeated analysis clicks');
  await panel.locator('.github-ci-history details').first().locator('summary').click();
  check((await panel.locator('.github-ci-history').textContent()).includes('observed job span'),'historical points retain exact run/attempt and measured job span context');
  check(await panel.getByRole('button').count()===2,'optimization report exposes saved-read and analysis controls without write/retry buttons');
  check((await panel.textContent()).includes('Actual test-command coverage has not been inspected.')&&(await panel.textContent()).includes('all meaningful security, database, integration and browser acceptance'),'coverage candidates preserve the acceptance/governance boundary');
  await fs.mkdir(directory,{recursive:true});
  for(const width of [1365,320]){
    await page.setViewportSize({width,height:1000});const geometry=await panel.evaluate(el=>({panel:el.scrollWidth<=el.clientWidth+1,page:document.documentElement.scrollWidth<=innerWidth+1,nested:[...el.querySelectorAll('*')].filter(e=>['auto','scroll'].includes(getComputedStyle(e).overflowY)&&e.scrollHeight>e.clientHeight+1).length}));
    check(geometry.panel&&geometry.page&&geometry.nested===0,'real CI report wraps without nested scrollbars at '+width+' pixels');await page.screenshot({path:path.join(directory,'ci-performance-'+width+'.png'),fullPage:true});
  }
  const requestsBefore=requests.filter(r=>r.path==='/api/github-ci-insights-v1.php'&&r.action==='analyze').length;
  await control.getByRole('button',{name:'Hide CI performance',exact:true}).click();check(await control.locator('[data-github-ci-panel]').count()===0,'closing the report removes private rendered data');
  await control.getByRole('button',{name:'CI performance',exact:true}).click();panel=control.locator('[data-github-ci-panel]');await panel.getByText('Historical workflow performance',{exact:true}).waitFor();
  check(requests.filter(r=>r.path==='/api/github-ci-insights-v1.php'&&r.action==='analyze').length===requestsBefore,'reopening recovers durable evidence through reads without another collection');
  let release,entered;const waiting=new Promise(resolve=>entered=resolve);hold={entered,wait:new Promise(resolve=>release=resolve)};
  await panel.getByRole('button',{name:'Read saved snapshot',exact:true}).click();await waiting;await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:github-access-changed')));release();
  await page.waitForFunction(()=>document.querySelectorAll('[data-github-ci-panel]').length===0);
  check(await page.locator('[data-github-ci-panel]').count()===0,'access withdrawal clears report caches and fences a deliberately delayed saved response');
  await page.getByRole('button',{name:'Refresh overview',exact:true}).click();await page.locator('[data-github-ci-watch="'+id+'"] [data-github-ci-open]').waitFor();
  await f.configure({denied:['account.access']});await page.locator('[data-github-ci-watch="'+id+'"] [data-github-ci-open]').click();await page.waitForFunction(()=>document.querySelector('[data-github-ci-status]')?.textContent.includes('Sign in'));
  check(await page.locator('[data-github-ci-panel]').getByText('Historical workflow performance',{exact:true}).count()===0,'fresh account denial cannot restore retained CI source data');
  await f.configure({denied:[]});actor='2';await page.goto(origin+'/admin/github-connection-status.php');await page.locator('.github-admin-status-row').nth(2).waitFor();
  check(await page.locator('[data-github-ci-panel],[data-github-ci-watch]').count()===0&&!(await page.locator('[data-github-connection-status]').textContent()).includes('Native MySQL'),'Main Admin remains connection-status-only after CI insights are installed');
  check(errors.length===0,'actual CI report browser journeys produce no uncaught errors: '+errors.join('; '));check(!/Fatal|Uncaught|Warning:/.test(f.logs),'actual CI report browser journeys produce no PHP errors');
  console.log('GITHUB_CI_INSIGHTS_BROWSER_V1=PASS '+checks+' checks');
}finally{await browser?.close();await f.close();}
