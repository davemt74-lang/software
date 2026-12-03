import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';
const f=await githubWatchFixture({retries:true});
const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');let browser,page,checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;};
try{
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  page=await browser.newPage({viewport:{width:1180,height:900}});const errors=[];page.on('pageerror',error=>errors.push(error.message));page.setDefaultTimeout(15000);
  await page.goto(f.base+'/chat.php');await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  const card=page.locator('[data-github-watch-card]');await card.waitFor();await card.locator('summary').first().click();
  const reviewButton=page.getByRole('button',{name:'Review retry · PRIVATE_WORKFLOW',exact:true});
  // Chat can report context ready while its initial restore still disables actions.
  await page.waitForFunction(()=>document.querySelector('[data-github-watch-action="retry-review"]')?.disabled===false);
  await reviewButton.focus();await page.waitForFunction(()=>document.activeElement?.dataset.githubWatchAction==='retry-review');await page.keyboard.press('Enter');
  const approve=page.getByRole('button',{name:'Approve retry of failed jobs',exact:true});await approve.waitFor();
  const dialog=page.locator('[data-github-watch-dialog]');
  check((await dialog.innerText()).includes('Attempt 1')&&(await dialog.innerText()).includes('Failed job 201'),'review displays the exact failed attempt and jobs');
  check((await dialog.innerText()).includes('<img src=x onerror=alert(1)>')&&await dialog.locator('img').count()===0,'workflow names remain literal text');
  check(Number(f.scalar('SELECT COUNT(*) FROM agent_github_retries_v1'))===0,'opening a review cannot dispatch a retry');
  await page.keyboard.press('Escape');check(await reviewButton.evaluate(el=>el===document.activeElement),'Escape restores keyboard focus to the source control');
  await reviewButton.click();await approve.waitFor();
  const directory=path.resolve('artifacts/chat-source-commands');await fs.mkdir(directory,{recursive:true});
  for(const width of [1180,320]){
    await page.setViewportSize({width,height:900});check(await dialog.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'retry review fits '+width+' pixels');
    check(await dialog.locator('.vp3-gh-watch-content').evaluate(el=>el.scrollWidth<=el.clientWidth+1),'exact source identifiers wrap at '+width+' pixels');
    await page.screenshot({path:path.join(directory,'github-retry-review-'+width+'.png'),fullPage:true});
  }
  await f.configure({retry_lost:true});await approve.click();await card.getByText('Retry response unconfirmed',{exact:true}).waitFor();
  check(Number(f.scalar('SELECT COUNT(*) FROM agent_github_retries_v1'))===1,'uncertain submission retains one durable action receipt');
  await page.getByRole('button',{name:'Check retry result',exact:true}).click();
  const writes=(await fs.readFile(f.root+'/retry-writes.jsonl','utf8')).trim().split('\n');check(writes.length===1,'read-only recovery never resends a lost request');
  await f.configure({retry_attempt:2,states:{17:'running'}});f.worker('running');await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  await card.getByText('Retried workflow running',{exact:true}).waitFor();
  await f.configure({retry_attempt:2,states:{17:'passed'}});f.worker('passed');await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  await card.getByText('Retried workflow passed',{exact:true}).waitFor();
  check(await card.getByText('A later attempt was observed. Who started it could not be verified.',{exact:true}).count()===1,'recovery does not falsely attribute an externally observed attempt');
  await page.screenshot({path:path.join(directory,'github-retry-passed-mobile.png'),fullPage:true});
  check(await page.locator('[data-github-watch-card]').count()===1&&Number(f.scalar('SELECT COUNT(*) FROM chat_messages'))===1,'progress stays in one original Chat card');
  await f.configure({retry_attempt:3,states:{17:'failure'}});f.worker('failure');await page.evaluate(()=>VP3ChatGitHubWatches.refresh());
  await page.getByRole('button',{name:'Review retry · PRIVATE_WORKFLOW',exact:true}).click();await approve.waitFor();
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:github-access-changed',{detail:{origin:'test'}})));
  check(await page.locator('[data-github-watch-dialog]').count()===0,'access withdrawal closes an open exact-source retry review');
  check(await page.locator('[data-github-retry]').count()===0,'access withdrawal removes private retry details');
  check(await card.evaluate(el=>el.closest('[data-chat-message-id]')._vp3ChatGitHubWatches.members.every(member=>member.retries.length===0)),'access withdrawal clears retained retry receipt objects');
  check(errors.length===0,'actual Chat retry journey has no browser errors');
  console.log('GITHUB_RETRY_BROWSER_V1=PASS '+checks+' checks');
}catch(error){
  if(page){try{
    const diagnostic=await page.evaluate(()=>{const r=window.STONEFELLOW_CHAT_CONTINUITY_V87;return {ready:r?.isReady?.(),busy:r?.isBusy?.(),restoring:r?.isRestoring?.(),conversation:r?.conversationId?.(),reviewButtonDisabled:document.querySelector('[data-github-watch-action="retry-review"]')?.disabled,dialogStatus:document.querySelector('[data-github-watch-dialog] [role="status"]')?.textContent?.slice(0,600)};});
    console.error('GITHUB_RETRY_BROWSER_DIAGNOSTIC_V1='+JSON.stringify(diagnostic));
    const directory=path.resolve('artifacts/chat-source-commands');await fs.mkdir(directory,{recursive:true});await page.screenshot({path:path.join(directory,'github-retry-failure.png'),fullPage:true});
  }catch{}}
  throw error;
}finally{await browser?.close();await f.close();}
