import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({dependencies:true});const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');let browser,checks=0;
const check=(v,label)=>{assert.ok(v,label);checks++;};
try{
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const page=await browser.newPage({viewport:{width:1180,height:900}}),errors=[];page.on('pageerror',error=>errors.push(error.message));page.setDefaultTimeout(15000);
  await page.goto(f.base+'/chat.php');await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  const card=page.locator('[data-github-watch-card]');await card.waitFor();const open=page.getByRole('button',{name:'Review dependencies and conflicts',exact:true});
  // Chat continuity can be ready while its initial card read is still restoring.
  // Keyboard focus does not auto-wait for an enabled control as click does.
  await page.waitForFunction(()=>{const button=document.querySelector('[data-github-watch-action="dependencies-review"]');return Boolean(button&&!button.disabled);});
  await open.focus();await page.keyboard.press('Enter');const dialog=page.locator('[data-github-watch-dialog]'),save=page.getByRole('button',{name:'Save reviewed dependencies',exact:true});await save.waitFor();
  check(Number(f.scalar('SELECT COUNT(*) FROM chat_github_dependencies_v1'))===0,'opening a dependency review does not persist a plan');
  await page.keyboard.press('Escape');check(await open.evaluate(el=>el===document.activeElement),'dependency Escape restores the original Chat control');
  await open.click();await save.waitFor();
  const ids=f.value('$pdo->query("SELECT watch_id FROM chat_github_watch_members_v1 ORDER BY position")->fetchAll(PDO::FETCH_COLUMN)');
  await page.getByRole('button',{name:'Add dependency',exact:true}).click();
  check(await save.isEnabled()===false,'editing dependencies invalidates the previous review consent');
  await page.getByLabel('PR needing dependency',{exact:true}).selectOption(ids[1]);await page.getByLabel('Required PR',{exact:true}).selectOption(ids[2]);await page.getByRole('button',{name:'Add dependency',exact:true}).click();
  await page.getByRole('button',{name:'Review updated dependencies',exact:true}).click();await page.waitForFunction(()=>!document.querySelector('[data-github-watch-action="dependencies-save"]').disabled);
  const directory=path.resolve('artifacts/chat-source-commands');await fs.mkdir(directory,{recursive:true});
  for(const width of [1180,320]){
    await page.setViewportSize({width,height:900});check(await dialog.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'dependency dialog fits '+width+' pixels');
    check(await dialog.locator('.vp3-gh-watch-content').evaluate(el=>el.scrollWidth<=el.clientWidth+1),'dependency controls and exact PR text wrap at '+width+' pixels');
    await page.screenshot({path:path.join(directory,'github-dependencies-review-'+width+'.png'),fullPage:true});
  }
  await save.click();const graph=page.locator('[data-github-dependencies]');await graph.waitFor();
  check(await graph.getByText('Waiting for required PR merges',{exact:true}).count()===2,'the original card reports the reviewed dependency blockers');
  await f.configure({states:{17:'passed',18:'passed',19:'merged'}});
  f.run('$pdo->exec("UPDATE agent_github_watches_v1 SET next_due_epoch=0,retry_until=0 WHERE status=\'active\'");vp3_github_watch_tick_v1($pdo,null,"csg_http");vp3_chat_github_watch_drain_v1($pdo);');
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());await graph.getByText('Merge observed',{exact:true}).waitFor();
  check(await graph.getByText('Waiting for required PR merges',{exact:true}).count()===1,'a verified prerequisite merge advances only its direct next PR');
  await page.screenshot({path:path.join(directory,'github-dependencies-progress-mobile.png'),fullPage:true});
  check(await page.locator('[data-github-watch-card]').count()===1&&Number(f.scalar('SELECT COUNT(*) FROM chat_messages'))===1,'dependency progress stays in the existing original Chat card');
  await open.click();await save.waitFor();await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:github-access-changed',{detail:{origin:'test'}})));
  check(await page.locator('[data-github-watch-dialog]').count()===0&&await page.locator('[data-github-dependencies]').count()===0,'access withdrawal closes dependency reviews and removes private graph details');
  check(await card.evaluate(el=>el.closest('[data-chat-message-id]')._vp3ChatGitHubWatches.dependencies.available===false),'access withdrawal clears the cached private dependency graph');
  check(errors.length===0,'actual dependency Chat journeys produce no browser errors');
  console.log('GITHUB_DEPENDENCIES_BROWSER_V1=PASS '+checks+' checks');
}catch(error){
  console.error('Dependency fixture PHP log:',f.logs);
  if(browser){for(const page of browser.contexts().flatMap(context=>context.pages()))console.error('Dependency browser state:',await page.locator('body').innerText().catch(()=>''));}
  throw error;
}finally{await browser?.close();await f.close();}
