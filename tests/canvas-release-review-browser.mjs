import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {createRequire} from 'node:module';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {localPort} from './fixtures/phone-site-v1.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const source=fileURLToPath(new URL('..',import.meta.url));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'canvas-release-review-'));
const php=process.env.VP3_PHP_BINARY || 'php';
const env={...process.env,VP3_CANVAS_RECOVERY_SOURCE:source,VP3_CANVAS_RECOVERY_DB:path.join(root,'records.sqlite')};
for (const key of ['VP3_SECTION7_MYSQL_DSN','VP3_CLOUD_SCHEDULE_DSN','VP3_IMAGE_TEST_DSN','VP3_TEST_MYSQL_DSN']) delete env[key];
let browser, server;
try {
  const fixture=JSON.parse(execFileSync(php,[source+'/tests/fixtures/canvas-release-review-v1.php'],{env,encoding:'utf8'}));
  await fs.mkdir(root+'/includes');
  await fs.copyFile(source+'/tests/fixtures/canvas-release-review-v1.php',root+'/includes/bootstrap.php');
  for (const name of ['coding-canvas-jobs-v1','coding-canvas-command-grants-v1','coding-canvas-publishing-v1','coding-canvas-public-view-v1']) {
    await fs.writeFile(root+'/includes/'+name+'.php',`<?php require_once getenv('VP3_CANVAS_RECOVERY_SOURCE').'/includes/${name}.php';`);
  }
  for (const name of ['canvas-app.php','canvas-app-v1.js','canvas-app-v1.css','coding-canvas-runtime-v1.js'])
    await fs.copyFile(source+'/'+name,root+'/'+name);
  const port=await localPort(),base='http://127.0.0.1:'+port;
  server=spawn(php,['-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','inherit']});
  const visitor=base+'/canvas-app.php?preview=visitor&agent=7&revision=2&canvas='+fixture.visitor;
  for(let i=0;;i++){
    try{await fetch(base+'/canvas-app-v1.css');break;}catch(error){if(i===60)throw error;}
    await new Promise(resolve=>setTimeout(resolve,50));
  }
  assert.equal((await fetch(visitor,{headers:{'X-Fixture-Anonymous':'1'}})).status,404);
  assert.equal((await fetch(visitor,{headers:{'X-Fixture-User':'2'}})).status,404);
  assert.equal((await fetch(visitor.replace(fixture.visitor,fixture.private))).status,404);
  const draftUrl=visitor.replace(fixture.visitor,fixture.unpublished).replace('revision=2','revision=1');
  const draft=await fetch(draftUrl);
  assert.equal(draft.status,200);
  assert.equal((await fetch(base+'/canvas-app.php?app=legacy-checklist')).status,404);
  const guest=await (await fetch(base+'/canvas-app.php?app=public-schedule')).text();
  const review=await (await fetch(visitor)).text();
  const payload=text=>JSON.parse(text.match(/id="publicCanvasData">([^<]*)</)[1]);
  assert.deepEqual(payload(review),payload(guest));
  assert.ok(!review.includes('PRIVATE_FIXTURE'));
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  for(const viewport of [{width:1440,height:1000},{width:390,height:844}]){
    const page=await browser.newPage({viewport});
    const writes=[];
    page.on('request',request=>{if(request.method()!=='GET')writes.push(request.url());});
    await page.goto(draftUrl);
    await page.frameLocator('iframe').getByRole('heading',{name:'Public schedule'}).waitFor();
    const records=base+'/canvas-app.php?preview=records&agent=7&revision=2&canvas='+fixture.records;
    await page.goto(records);
    const frame=page.frameLocator('iframe');
    await frame.getByText('20',{exact:true}).waitFor();
    await frame.getByRole('button',{name:'Rename first'}).click();
    await frame.getByText('Preview edit',{exact:true}).waitFor();
    await frame.getByRole('button',{name:'Remove last'}).click();
    await frame.getByText('19',{exact:true}).waitFor();
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
    await page.close();
    const original=JSON.parse(execFileSync(php,['-r',
      ' $p=new PDO("sqlite:".$argv[1]);$q=$p->prepare("SELECT k.content_text FROM knowledge_items k JOIN vp3_coding_canvases_v1 c ON c.state_item_id=k.id WHERE c.id=?");$q->execute([$argv[2]]);echo $q->fetchColumn();',
      env.VP3_CANVAS_RECOVERY_DB,fixture.records],{encoding:'utf8'}));
    assert.deepEqual(original,fixture.original);
    assert.equal(writes.length,0);
    console.log(viewport.width+'px: visitor renderer, temporary rename and deletion, all 20 original records verified.');
  }
} finally {
  await browser?.close();
  if(server && server.exitCode===null){server.kill();await new Promise(resolve=>server.once('exit',resolve));}
  await fs.rm(root,{recursive:true,force:true});
}
