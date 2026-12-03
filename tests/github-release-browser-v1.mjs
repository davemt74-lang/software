import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture,showGitHubReceiptForScreenshot} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({releases:true});let browser,checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;};
const origin='https://cloud.example',directory=path.resolve('artifacts/chat-source-commands/github-releases');
try{
  const shell=await fetch(f.base+'/github-workspace.php',{headers:{Cookie:f.cookie}}),html=await shell.text();
  check(shell.status===200&&html.includes('github-releases-v1.js')&&html.includes('releases_endpoint')&&!/Fatal|Warning:/.test(html),'actual private workspace shell provides release asset hashes and endpoint without PHP failures');
  const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:1365,height:1000}}),errors=[],requests=[];let actor='1',hold=null;
  context.on('page',page=>page.on('pageerror',error=>errors.push(error.message)));
  await context.route(origin+'/**',async route=>{const req=route.request(),url=new URL(req.url()),headers={...req.headers(),'X-Test-User':actor};delete headers.host;delete headers['content-length'];const action=(()=>{try{return JSON.parse(req.postData()||'{}').action;}catch{return '';}})();requests.push({path:url.pathname,action});
    const response=await fetch(f.base+url.pathname+url.search,{method:req.method(),headers,body:['GET','HEAD'].includes(req.method())?undefined:req.postDataBuffer(),redirect:'manual'}),body=Buffer.from(await response.arrayBuffer());
    if(hold&&url.pathname==='/api/github-releases-v1.php'){const gate=hold;hold=null;gate.entered();await gate.wait;}
    await route.fulfill({status:response.status,headers:Object.fromEntries(response.headers),body});});
  const page=await context.newPage();page.setDefaultTimeout(18000);await page.goto(origin+'/github-workspace.php');const group=page.locator('[data-github-release-group]').first();await group.waitFor();
  check(requests.filter(r=>r.path==='/api/github-releases-v1.php').length===0,'overview does not automatically collect source, obtain a package or create a release');
  await group.getByRole('button',{name:'Release packages',exact:true}).focus();await page.keyboard.press('Enter');let panel=group.locator('[data-github-release-panel]');await page.waitForFunction(()=>document.querySelector('[data-github-release-action="review"]')?.disabled===false);
  check(requests.filter(r=>r.path==='/api/github-releases-v1.php').every(r=>r.action==='read'),'opening the real control reads saved history only');
  await panel.getByRole('button',{name:'Review merged release',exact:true}).click();await panel.getByRole('heading',{name:'Merged source reviewed',exact:true}).waitFor();
  check((await panel.textContent()).includes('fixture/private-repo')&&(await panel.textContent()).includes('merged')&&(await panel.textContent()).includes('attempt 2'),'merged source, included PRs and exact producer attempt are visible');
  check(await panel.getByRole('link',{name:'Download approved full ZIP',exact:true}).count()===0,'source review cannot expose an unapproved package download');
  await panel.getByRole('button',{name:'Prepare / recover full package',exact:true}).click();await panel.getByRole('button',{name:'Approve exact package download',exact:true}).waitFor();
  check((await panel.textContent()).includes('Every eligible Cloud source file matches the exact Git tree.')&&(await panel.textContent()).includes('Installation not observed'),'actual verified ZIP remains distinct from an installed release');
  await panel.getByRole('button',{name:'Approve exact package download',exact:true}).focus();await page.keyboard.press('Enter');await panel.getByRole('link',{name:'Download approved full ZIP',exact:true}).waitFor();
  check(await page.evaluate(()=>document.activeElement?.hasAttribute('data-github-release-status')),'keyboard package approval returns focus to its saved receipt status');
  const href=await panel.getByRole('link',{name:'Download approved full ZIP',exact:true}).getAttribute('href');check(new URL(href).origin===origin,'download points to the current owner-protected controller without exposing provider URLs');
  await panel.getByRole('button',{name:'Propose deployment',exact:true}).click();await panel.getByRole('button',{name:'Approve exact handoff',exact:true}).waitFor();
  check((await panel.textContent()).includes('awaiting separate approval. No deployment has been executed.'),'package approval does not approve deployment');
  await panel.getByRole('button',{name:'Approve exact handoff',exact:true}).click();await panel.getByRole('link',{name:'Open Cloud Hosting',exact:true}).waitFor();
  check((await panel.textContent()).includes('approved for native review. No deployment has been executed.')&&!requests.some(r=>r.path.startsWith('/api/cloud-hosting')),'handoff approval retains existing Hosting execution authority');
  await panel.getByRole('button',{name:'I uploaded and extracted this package',exact:true}).click();await panel.getByText('Installation reported by you — source and database unverified',{exact:true}).waitFor();
  check(await panel.getByRole('button',{name:'Verify this installation',exact:true}).count()===0,'ordinary users cannot inspect the platform installation filesystem');
  await fs.mkdir(directory,{recursive:true});
  for(const width of [1365,320]){await page.setViewportSize({width,height:1000});await showGitHubReceiptForScreenshot(page,panel.locator('[data-github-release-id]').first());const g=await panel.evaluate(el=>({panel:el.scrollWidth<=el.clientWidth+1,page:document.documentElement.scrollWidth<=innerWidth+1,nested:[...el.querySelectorAll('*')].filter(e=>['auto','scroll'].includes(getComputedStyle(e).overflowY)&&e.scrollHeight>e.clientHeight+1).length}));check(g.panel&&g.page&&g.nested===0,'private release receipt wraps without nested scrollbars at '+width+' pixels');await page.screenshot({path:path.join(directory,'release-receipt-'+width+'.png'),fullPage:true});}
  let release,entered;const waiting=new Promise(resolve=>entered=resolve);hold={entered,wait:new Promise(resolve=>release=resolve)};await panel.getByRole('button',{name:'Read saved history',exact:true}).click();await waiting;await page.evaluate(()=>window.dispatchEvent(new Event('vp3:github-access-changed')));release();await page.waitForFunction(()=>!document.querySelector('[data-github-release-panel]'));
  check(await page.locator('[data-github-release-panel]').count()===0,'permission withdrawal clears private cached release data and fences a delayed saved response');
  const groupId=f.scalar('SELECT id FROM chat_github_watch_groups_v1 LIMIT 1');await page.goto(origin+'/chat.php?agent=7&conversation_id=11');const chatGroup=page.locator('[data-github-release-group="'+groupId+'"]');await chatGroup.getByRole('button',{name:'Release packages',exact:true}).waitFor();await chatGroup.getByRole('button',{name:'Release packages',exact:true}).click();panel=chatGroup.locator('[data-github-release-panel]');await panel.getByRole('link',{name:'Download approved full ZIP',exact:true}).waitFor();
  check(await page.locator('[data-chat-message-role="assistant"]').count()===1,'original Chat retains one source card while reading the same durable release history');await showGitHubReceiptForScreenshot(page,panel.locator('[data-github-release-id]').first());await page.screenshot({path:path.join(directory,'release-original-chat-320.png'),fullPage:true});
  await page.getByRole('button',{name:'Open chats',exact:true}).click();await page.getByRole('button',{name:'New chat',exact:true}).click();await page.waitForFunction(()=>!document.querySelector('[data-github-release-panel]'));check(await page.locator('[data-github-release-panel]').count()===0,'switching conversations removes private release details');
  actor='2';await page.goto(origin+'/admin/github-connection-status.php');await page.locator('.github-admin-status-row').nth(2).waitFor();check(await page.locator('[data-github-release-group],[data-github-release-panel]').count()===0&&!(await page.locator('[data-github-connection-status]').textContent()).includes('fixture/private-repo'),'Main Admin sees connection status only, with no user source or release data');
  check(errors.length===0,'actual release browser controls produce no uncaught errors: '+errors.join('; '));check(!/Fatal|Uncaught|Warning:/.test(f.logs),'actual release browser journey produces no PHP errors');console.log('GITHUB_RELEASE_BROWSER_V1=PASS '+checks+' checks');
}finally{await browser?.close();await f.close();}
