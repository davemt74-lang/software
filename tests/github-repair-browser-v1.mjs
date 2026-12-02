import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import {githubWatchFixture} from './fixtures/chat-github-watches-browser-v1.mjs';

const f=await githubWatchFixture({repairs:true});
const {chromium}=await import(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
let browser,checks=0;
const check=(condition,label)=>{assert.ok(condition,label);checks++;};
const same=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;};
try {
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  const page=await browser.newPage({viewport:{width:1180,height:900}}),errors=[];
  page.on('pageerror',error=>errors.push(error.message));page.setDefaultTimeout(15000);
  await page.goto(f.base+'/chat.php');await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
  const card=page.locator('[data-github-watch-card]');await card.waitFor();await card.locator('summary').first().click();
  const message=f.scalar('SELECT id FROM chat_messages'),frozen=f.scalar('SELECT context_json FROM chat_messages');
  const review=page.getByRole('button',{name:'Review repair assignment',exact:true});await review.focus();await page.keyboard.press('Enter');
  await page.getByRole('button',{name:'Assign reviewed repair',exact:true}).waitFor();
  check((await page.locator('[data-github-watch-dialog]').innerText()).includes('Assigned head:'),'Repair review shows the assigned exact source before any coding work');
  same(f.scalar('SELECT COUNT(*) FROM agent_development_revisions_v1'),0,'Opening the actual repair review cannot create coding work');
  await page.keyboard.press('Escape');check(await review.evaluate(el=>el===document.activeElement),'Escape returns keyboard focus to the originating repair control');
  await review.click();await page.getByRole('button',{name:'Assign reviewed repair',exact:true}).click();
  await card.getByText('Queued for OB1 and Coding',{exact:true}).waitFor();
  same(f.scalar('SELECT COUNT(*) FROM agent_development_revisions_v1'),1,'Reviewed browser assignment uses one existing native coding job');
  const job=f.value('vp3_dev_claim_v1($pdo,"gr_http")');
  f.run('vp3_dev_progress_v1($pdo,"'+job.id+'","'+job.lease+'","testing");');
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());await card.getByText('Testing repair',{exact:true}).waitFor();
  const screenshots=path.resolve('artifacts/chat-source-commands');await fs.mkdir(screenshots,{recursive:true});
  await page.screenshot({path:path.join(screenshots,'github-repair-testing-desktop.png'),fullPage:true});
  const head='e'.repeat(40);
  f.run('vp3_dev_finish_v1($pdo,"'+job.id+'","'+job.lease+'",["head_sha"=>"'+head+'","artifact_sha"=>str_repeat("f",64),"bundle_sha"=>str_repeat("8",64),'
    +'"preview_url"=>vp3_dev_preview_origin_v1()."/revisions/'+head+'/","summary"=>"Fixture <img src=x onerror=alert(1)> candidate.","checks"=>["Assigned failure reproduced.","Regression passed."]],"gr_http");');
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());await card.getByText('Candidate ready for review',{exact:true}).waitFor();
  const publication=page.getByRole('button',{name:'Review candidate publication',exact:true});await publication.click();
  const dialog=page.locator('[data-github-watch-dialog]');await page.getByRole('button',{name:'Approve this commit for draft PR',exact:true}).waitFor();
  check((await dialog.innerText()).includes(head),'Publication review shows the complete exact tested candidate');
  check((await dialog.innerText()).includes('<img src=x onerror=alert(1)>'),'Untrusted candidate text stays literal');
  same(await dialog.locator('img').count(),0,'Candidate summaries cannot create active HTML');
  same(f.scalar('SELECT publication_hash FROM agent_github_repairs_v1'),'','Opening publication review grants no write authority');
  for(const width of [1180,320]){
    await page.setViewportSize({width,height:900});
    check(await dialog.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Publication dialog fits '+width+' pixels');
    check(await dialog.locator('.vp3-gh-watch-content').evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Exact commit and checks wrap at '+width+' pixels');
    await page.screenshot({path:path.join(screenshots,'github-repair-publication-'+width+'.png'),fullPage:true});
  }
  await page.keyboard.press('Escape');
  f.run('$r=vp3_github_repair_publication_review_v1($pdo,csg_scope(),"'+job.id+'");'
    +'vp3_github_repair_publication_approve_v1($pdo,csg_scope(),"'+job.id+'",$r["review_revision"],"gr_http");'
    +'$p=vp3_github_repair_publication_claim_v1($pdo,"gr_http");vp3_github_repair_publication_uncertain_v1($pdo,$p["id"],$p["lease"]);');
  await page.evaluate(()=>VP3ChatGitHubWatches.refresh());await card.getByText('Publication result needs checking',{exact:true}).waitFor();
  await page.getByRole('button',{name:'Check publication result',exact:true}).click();
  await page.getByRole('button',{name:'Review candidate publication',exact:true}).click();
  await page.getByRole('button',{name:'Approve this commit for draft PR',exact:true}).waitFor();
  same(f.scalar('SELECT status FROM agent_development_revisions_v1'),'uncertain','Checking an unconfirmed publication cannot redispatch a writer');
  await page.getByRole('button',{name:'Approve this commit for draft PR',exact:true}).click();await card.getByText('Candidate approved',{exact:true}).waitFor();
  same(f.scalar('SELECT status FROM agent_development_revisions_v1'),'approved','An uncertain publication requires a fresh explicit candidate approval before another lease');
  await page.getByRole('button',{name:'Cancel repair',exact:true}).click();await card.getByText('Repair canceled',{exact:true}).waitFor();
  same(f.scalar('SELECT id FROM chat_messages'),message,'Browser controls retain the original native Chat message');
  same(f.scalar('SELECT context_json FROM chat_messages'),frozen,'Repair details stay outside generic persisted model context');
  same(await page.locator('[data-github-watch-card]').count(),1,'Review, progress and cancellation retain exactly one card');
  await page.getByRole('button',{name:'Review repair assignment',exact:true}).click();await page.getByRole('button',{name:'Assign reviewed repair',exact:true}).waitFor();
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:github-access-changed',{detail:{origin:'test'}})));
  same(await page.locator('[data-github-watch-dialog]').count(),0,'Access withdrawal closes repair reviews immediately');
  same(await page.locator('[data-github-repair]').count(),0,'Access withdrawal removes repair details from the DOM');
  same(errors,[],'Actual Chat repair journeys produce no browser errors');
  console.log('GITHUB_REPAIR_BROWSER_V1=PASS '+checks+' checks');
} finally {await browser?.close();await f.close();}
