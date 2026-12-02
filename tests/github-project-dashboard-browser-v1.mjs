import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({dependencies:true,dashboard:true});
const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
let browser,checks=0;const check=(ok,label)=>{assert.ok(ok,label);checks++;};
const origin='https://cloud.example',directory=path.resolve('artifacts/chat-source-commands/github-dashboard');
try{
  const id=f.scalar('SELECT id FROM chat_github_watch_groups_v1'),ids=f.value('$pdo->query("SELECT watch_id FROM chat_github_watch_members_v1 ORDER BY position")->fetchAll(PDO::FETCH_COLUMN)');
  const edges=[{dependent:ids[0],requires:ids[1]},{dependent:ids[1],requires:ids[2]}];
  f.run('$f=["pdo"=>$pdo,"owner"=>csg_user(1),"scope"=>csg_scope(),"group"=>["id"=>'+JSON.stringify(id)+'],"edges"=>json_decode('+JSON.stringify(JSON.stringify(edges))+',true)];gd_save($f,gd_review($f));');
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:1365,height:1000}}),requests=[],errors=[];let actor='1',hold=null;
  context.on('page',page=>page.on('pageerror',error=>errors.push(error.message)));
  await context.route(origin+'/**',async route=>{
    const req=route.request(),url=new URL(req.url()),headers={...req.headers(),'X-Test-User':actor};delete headers.host;delete headers['content-length'];
    requests.push({path:url.pathname,action:(()=>{try{return JSON.parse(req.postData()||'{}').action;}catch{return '';}})()});
    const response=await fetch(f.base+url.pathname+url.search,{method:req.method(),headers,body:['GET','HEAD'].includes(req.method())?undefined:req.postDataBuffer(),redirect:'manual'});
    const body=Buffer.from(await response.arrayBuffer());
    if(hold&&url.pathname==='/api/github-project-dashboard-v1.php'){const gate=hold;hold=null;gate.entered();await gate.wait;}
    await route.fulfill({status:response.status,headers:Object.fromEntries(response.headers),body});
  });
  const page=await context.newPage();page.setDefaultTimeout(15000);await page.goto(origin+'/github-workspace.php');
  const panel=page.locator('[data-github-dashboard]'),cards=panel.locator('[data-watch-id]'),groups=panel.locator('[data-group-id]');
  await cards.nth(2).waitFor();
  check(await page.getByRole('tab',{name:'Overview',exact:true}).getAttribute('aria-selected')==='true','owner workspace opens the saved private overview by default');
  check(await page.locator('#chatSidebar').count()===1&&await page.locator('[data-member-header]').count()===1,'production owner page preserves the shared navigation and header');
  check(requests.filter(r=>r.path==='/api/agent-github-v1.php').length===0,'opening Overview does not browse GitHub or dispatch the live workspace endpoint');
  check(await groups.locator('ol li').count()===3&&(await groups.textContent()).includes('Waiting for dependencies'),'reviewed dependency order and transitive blockers appear in the original private group');
  check(await groups.getByRole('link',{name:'Open original Chat'}).getAttribute('href')===origin+'/chat.php?agent=7&conversation_id=11','project navigation points to the exact original private Chat');
  await panel.locator('[data-github-dashboard-group]').selectOption(id);check(await cards.count()===3,'group filter uses the original bounded watch membership');
  await panel.locator('[data-github-dashboard-repository]').selectOption('7');check(await cards.count()===3,'repository filtering retains only matching saved observations');
  await panel.locator('[data-github-dashboard-filter]').selectOption('failing');check(await cards.count()===0&&(await panel.textContent()).includes('No saved watches match'),'empty status filter is explained without provider requests');
  await panel.getByRole('button',{name:/Saved watches/}).click();await cards.nth(2).waitFor();
  await f.configure({states:{17:'failure',18:'passed',19:'running'}});
  f.run('$pdo->exec("UPDATE agent_github_watches_v1 SET next_due_epoch=0,retry_until=0");vp3_github_watch_tick_v1($pdo,null,"csg_http");');
  f.run('$q=$pdo->query("SELECT id,record_enc FROM agent_github_watches_v1 WHERE number=17");$r=$q->fetch(PDO::FETCH_ASSOC);$record=json_decode(ai_decrypt_secret($r["record_enc"]),true);$record["title"]="<img src=x onerror=window.dashboardXss=1> ".str_repeat("Long literal source title ",12);$pdo->prepare("UPDATE agent_github_watches_v1 SET record_enc=? WHERE id=?")->execute([ai_encrypt_secret(json_encode($record)),$r["id"]]);');
  await panel.getByRole('button',{name:'Refresh overview',exact:true}).click();await panel.locator('[data-category=failing]').waitFor();
  check(await panel.locator('[data-category=waiting]').count()===1&&await panel.locator('[data-category=checks_passed]').count()===1,'server-updated failure, waiting and passed observations have distinct truthful categories');
  check(await panel.locator('img').count()===0&&await page.evaluate(()=>!window.dashboardXss),'provider text is displayed literally and cannot create active DOM');
  await fs.mkdir(directory,{recursive:true});
  for(const width of [1365,320]){
    await page.setViewportSize({width,height:1000});
    const geometry=await panel.evaluate(el=>({panel:el.scrollWidth<=el.clientWidth+1,cards:[...el.querySelectorAll('.github-dashboard-card')].every(card=>card.scrollWidth<=card.clientWidth+1),page:document.documentElement.scrollWidth<=innerWidth+1,scrolls:[...el.querySelectorAll('*')].filter(e=>['auto','scroll'].includes(getComputedStyle(e).overflowY)&&e.scrollHeight>e.clientHeight+1).length}));
    check(geometry.panel&&geometry.cards&&geometry.page,'real owner cards and exact source commits wrap at '+width+' pixels');
    check(geometry.scrolls===0,'owner overview adds no nested vertical scroll region at '+width+' pixels');
    await page.screenshot({path:path.join(directory,'owner-overview-'+width+'.png'),fullPage:true});
  }
  await page.getByRole('tab',{name:'Overview',exact:true}).focus();await page.keyboard.press('ArrowRight');
  check(await page.getByRole('tab',{name:'Watches & pull requests',exact:true}).getAttribute('aria-selected')==='true'&&await panel.isHidden(),'keyboard tab navigation opens existing watch controls');
  await page.keyboard.press('Home');await cards.first().waitFor();
  check(await page.getByRole('tab',{name:'Overview',exact:true}).evaluate(el=>el===document.activeElement),'keyboard Home restores focus and owner overview');
  let release,entered;const waiting=new Promise(resolve=>entered=resolve);hold={entered,wait:new Promise(resolve=>release=resolve)};
  await panel.getByRole('button',{name:'Refresh overview',exact:true}).click();await waiting;
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:github-access-changed')));release();
  await page.waitForFunction(()=>document.querySelector('[data-github-dashboard-status]').textContent.includes('access changed'));
  check(await cards.count()===0&&await groups.count()===0,'access change clears source cards and rejects an already-returning stale read');
  await panel.getByRole('button',{name:'Refresh overview',exact:true}).click();await cards.first().waitFor();
  await f.configure({denied:['account.access']});await panel.getByRole('button',{name:'Refresh overview',exact:true}).click();
  await page.waitForFunction(()=>document.querySelector('[data-github-dashboard-cards]').childElementCount===0);
  check(await groups.count()===0&&!((await panel.textContent()).includes('PRIVATE_PR')),'fresh account denial withdraws private sources from visible and cached render');
  await f.configure({denied:[]});actor='2';await page.goto(origin+'/admin/github-connection-status.php');const admin=page.locator('[data-github-connection-status]');await admin.locator('.github-admin-status-row').nth(2).waitFor();
  check(await page.locator('#adminSidebar').count()===1&&await page.locator('[data-admin-standard-header]').count()===1,'status-only Admin page keeps the production shared Admin shell');
  check(!(await admin.textContent()).includes('PRIVATE_PR')&&!(await admin.textContent()).includes('fixture/private-repo')&&!(await admin.textContent()).includes('fixture-owner'),'Admin DOM contains no other user’s GitHub identity or source data');
  check(await admin.locator('a').count()===1,'Admin offers no links into users’ repositories, PRs or original Chat');
  f.run('for($i=4;$i<=25;$i++)$pdo->prepare("INSERT INTO users(id,is_active,password_hash,role,display_name) VALUES(?,1,\'fixture\',\'member\',?)")->execute([$i,"<svg onload=alert(1)> Owner ".$i]);');
  await admin.getByRole('button',{name:'Refresh status',exact:true}).click();await admin.locator('.github-admin-status-row').nth(19).waitFor();
  check(await admin.locator('.github-admin-status-row').count()===20&&await admin.locator('svg').count()===0,'Admin status list is bounded and VP3 display names remain literal');
  await admin.getByRole('button',{name:'Next users',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-github-admin-page]').textContent==='User page 2');
  check(await admin.locator('.github-admin-status-row').count()===5,'Admin next page shows the remaining users without source access');
  await admin.getByRole('button',{name:'Previous users',exact:true}).click();await admin.locator('.github-admin-status-row').nth(19).waitFor();
  for(const width of [1365,320]){
    await page.setViewportSize({width,height:1000});check(await admin.evaluate(el=>el.scrollWidth<=el.clientWidth+1&&document.documentElement.scrollWidth<=innerWidth+1),'status-only Admin page wraps at '+width+' pixels');
    await page.screenshot({path:path.join(directory,'admin-status-'+width+'.png'),fullPage:true});
  }
  await f.configure({denied:['users.manage']});await admin.getByRole('button',{name:'Refresh status',exact:true}).click();await page.waitForFunction(()=>document.querySelector('[data-github-admin-users]').childElementCount===0);
  check((await admin.textContent()).includes('administrator access required'),'Admin permission loss clears the per-user status list');
  check(errors.length===0,'production dashboard browser journeys have no uncaught JavaScript errors: '+errors.join('; '));
  check(!/Fatal|Uncaught|Warning:/.test(f.logs),'production dashboard browser journeys have no PHP errors');
  console.log('GITHUB_PROJECT_DASHBOARD_BROWSER_V1=PASS '+checks+' checks');
}finally{await browser?.close();await f.close();}
