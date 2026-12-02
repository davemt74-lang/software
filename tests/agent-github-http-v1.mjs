import assert from 'node:assert/strict';import {execFileSync,spawn} from 'node:child_process';import fs from 'node:fs/promises';import os from 'node:os';import path from 'node:path';import {fileURLToPath} from 'node:url';import {localPort} from './fixtures/phone-site-v1.mjs';
const source=fileURLToPath(new URL('..',import.meta.url)),root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-github-http-')),php=process.env.VP3_PHP_BINARY||'php';
const env={...process.env,VP3_PR_HTTP_SOURCE:source,VP3_PR_FIXTURE_ROOT:path.join(root,'private-runtime'),VP3_PR_FIXTURE_DB:path.join(root,'data.sqlite')};delete env.VP3_TEST_MYSQL_DSN;let server,logs='',checks=0;
try{
 await fs.mkdir(path.join(root,'api'));await fs.mkdir(path.join(root,'includes'));await fs.mkdir(path.join(root,'admin'));
 for(const name of ['connection-github.php','connection-github-callback.php'])await fs.copyFile(path.join(source,name),path.join(root,name));
 for(const name of ['github-connect-v2.js','github-connect-v2.css'])await fs.copyFile(path.join(source,name),path.join(root,name));
 for(const name of ['agent-connection-settings-view-v1.php','agent-connection-github-popup-view-v2.php'])await fs.copyFile(path.join(source,'includes',name),path.join(root,'includes',name));
 await fs.copyFile(path.join(source,'tests/fixtures/agent-github-http-v1.php'),path.join(root,'includes/bootstrap.php'));
 for(const name of ['agent-github-v1.php','agent-development-github-v1.php'])await fs.copyFile(path.join(source,'api',name),path.join(root,'api',name));
 for(const name of ['agent-github-specialist-v1.php','agent-development-github-v1.php','agent-connection-github-v1.php','agent-github-watches-v1.php', 'agent-github-escalations-v1.php', 'agent-operator-owner-github-v1.php','agent-github-watches-schema-v1.php'])await fs.writeFile(path.join(root,'includes',name),'<?php require_once getenv("VP3_PR_HTTP_SOURCE")."/includes/'+name+'";');
 for(const name of ['admin.css','admin-tech.css','_agent-development-prs-v1.php','_agent-development-prs-summary-v1.php','agent-development-prs-v1.css','agent-development-prs-v1.js','agent-development-prs-summary-v1.js'])await fs.copyFile(path.join(source,'admin',name),path.join(root,'admin',name));
 await fs.writeFile(path.join(root,'tracker.php'),'<?php require __DIR__."/includes/bootstrap.php";$owner=1; ?><!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PR tracking acceptance</title><link rel="stylesheet" href="/admin/admin.css"><link rel="stylesheet" href="/admin/admin-tech.css"><link rel="stylesheet" href="/admin/agent-development-prs-v1.css"><main style="padding:20px;max-width:1100px;margin:auto"><?php require __DIR__."/admin/_agent-development-prs-v1.php"; ?></main></html>');
 await fs.writeFile(path.join(root,'dashboard.php'),'<?php require __DIR__."/includes/bootstrap.php"; ?><!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><main style="padding:24px"><?php require __DIR__."/admin/_agent-development-prs-summary-v1.php"; ?></main></html>');
 await fs.writeFile(path.join(root,'ready.txt'),'ready');const port=await localPort(),base='http://127.0.0.1:'+port;
 server=spawn(php,['-d','display_errors=0','-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','pipe']});server.stderr.on('data',b=>logs+=b);
 for(let n=0;;n++){try{if((await fetch(base+'/ready.txt')).ok)break;}catch{}if(n>80)throw Error('GitHub fixture did not start');await new Promise(r=>setTimeout(r,50));}
 async function call(route,status,fields={},headers={}){const response=await fetch(base+route,{method:'POST',headers:{'Content-Type':'application/json',...headers},body:JSON.stringify({action:'state',owner_key:'1',csrf_token:'pr-fixture-csrf-1',...fields})});const text=await response.text();assert.equal(response.status,status,text);assert.match(response.headers.get('cache-control'),/no-store/);const data=JSON.parse(text);assert.equal(data.ok,status===200,text);checks++;assert.ok(!text.includes('ghu_')&&!text.includes('SECRET PROVIDER BODY'));return data;}
 const route='/api/agent-github-v1.php',tracker='/api/agent-development-github-v1.php';const state=(await call(route,200)).state,revision=state.revision;
 assert.equal(state.repositories[0].id,1357596172);
 await call(route,401,{}, {'X-Test-User':'0'});await call(route,419,{owner_key:'3'});await call(route,419,{csrf_token:'wrong'});await call(route,403,{}, {'X-Test-Participant':'1'});await call(route,403,{}, {'X-Test-Deny':'account.access'});
 for(const bad of [{action:'write'},{extra:'x'},{action:'pr',revision,repository_id:'1357596172',number:1008},{action:'pr',revision,repository_id:1357596172,number:'1008'},{action:'list',revision,repository_id:1357596172,page:0}])await call(route,422,bad);
 await call(route,409,{action:'events',revision:'f'.repeat(32)});await call(route,403,{action:'list',revision,repository_id:77,page:1});
 const found=await call(route,200,{action:'list',revision,repository_id:1357596172,page:1});assert.equal(found.items.length,5);
 const r=(await call(route,200,{action:'pr',revision,repository_id:1357596172,number:1008})).record;assert.equal(r.state,'running');assert.equal(r.workflows[0].attempt,2);assert.equal(r.counts.success,4);
 await call(route,200,{action:'events',revision});
 const member=await call(route,200,{owner_key:'3',csrf_token:'pr-fixture-csrf-3'},{'X-Test-User':'3'});assert.equal(member.state.connected,true);
 await call(tracker,403,{owner_key:'3',csrf_token:'pr-fixture-csrf-3'},{'X-Test-User':'3'});const native=(await call(tracker,200)).config;
 await call(tracker,422,{action:'save',revision:native.revision,repository:'davemt74-lang/software',token:'never-a-supported-PAT',watched:[]});
 await call(tracker,200,{action:'refresh',revision:native.revision,number:1008});await call(tracker,200,{action:'draft',revision:native.revision,number:1008,head:r.head});
 const denied=await fetch(base+route);assert.equal(denied.status,405);checks++;
 const {createRequire}=await import('node:module');const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
 try{const page=await browser.newPage({viewport:{width:1440,height:950}});const errors=[];page.on('pageerror',e=>errors.push(e.message));await page.goto(base+'/tracker.php');await page.getByText('Current heads checked.',{exact:false}).waitFor({timeout:30000});
  assert.equal(await page.locator('.pr-card').count(),5);checks++;await page.getByRole('button',{name:'Draft investigation',exact:true}).first().click();await page.locator('[data-pr-investigation]:not([hidden])').waitFor();assert.match(await page.locator('[data-pr-native-form] textarea').inputValue(),/Observed head:/);checks++;
  assert.equal(await page.locator('input[name="token"]').count(),0);checks++;
  await page.setViewportSize({width:390,height:844});await page.screenshot({path:path.join(root,'github-tracker-mobile.png'),fullPage:true});assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false);checks++;
  await page.goto(base+'/dashboard.php');await page.getByText('Last sync',{exact:false}).waitFor({timeout:30000});assert.equal(await page.locator('.pr-summary-row').count(),2);checks++;assert.equal(new URL(await page.locator('.pr-summary-row a').first().getAttribute('href'),base).pathname,'/admin/agent-development.php');checks++;
  assert.deepEqual(errors,[]);checks++;await page.screenshot({path:path.join(root,'github-dashboard.png'),fullPage:true});
 }finally{await browser.close();}
 const start=await fetch(base+'/connection-github.php',{method:'POST',redirect:'manual',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({action:'start',csrf_token:'pr-fixture-csrf-1',owner_key:'1'})});assert.equal(start.status,302);const cookie=start.headers.get('set-cookie').split(';')[0],authorize=new URL(start.headers.get('location'));assert.equal(authorize.origin,'https://github.com');assert.equal(authorize.searchParams.get('code_challenge_method'),'S256');checks++;
 const callback=base+'/connection-github-callback.php?'+new URLSearchParams({state:authorize.searchParams.get('state'),code:'test_oauth_callback_123'});
 const wrong=await fetch(callback,{redirect:'manual',headers:{Cookie:cookie,'X-Test-User':'3'}});assert.equal(wrong.status,400);checks++;
 // A rejected account switch consumes the pending response; the user must explicitly start again.
 const restart=await fetch(base+'/connection-github.php',{method:'POST',redirect:'manual',headers:{Cookie:cookie,'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({action:'start',csrf_token:'pr-fixture-csrf-1',owner_key:'1'})});const freshAuth=new URL(restart.headers.get('location'));
 const complete=base+'/connection-github-callback.php?'+new URLSearchParams({state:freshAuth.searchParams.get('state'),code:'test_oauth_callback_456'});
 const connected=await fetch(complete,{redirect:'manual',headers:{Cookie:cookie}});assert.equal(connected.status,302);assert.equal(connected.headers.get('location'),'/connection-github.php?result=connected');checks++;
 const replay=await fetch(complete,{redirect:'manual',headers:{Cookie:cookie}});assert.equal(replay.status,400);checks++;
 const after=(await call(route,200)).state;assert.equal(after.connected,true);assert.deepEqual(after.repositories,[]);assert.equal(after.agent_read,false);checks++;
 const count=execFileSync(php,['-r','$p=new PDO($argv[1]);echo $p->query("SELECT setting_value FROM settings WHERE setting_key=\'fixture_github_exchange_count\'")->fetchColumn();','sqlite:'+path.join(root,'data.sqlite')],{encoding:'utf8'});assert.equal(count,'1');checks++;
 console.log('AGENT_GITHUB_HTTP_BROWSER_V1=PASS ('+checks+' cases)');console.log('Screenshots: '+root);
}catch(e){console.error(logs.slice(-5000));throw e;}finally{server?.kill();}
