import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
import {localPort} from './fixtures/phone-site-v1.mjs';
const source=path.resolve(fileURLToPath(new URL('..',import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-github-admin-v2-'));
const php=process.env.PHP_BINARY||'php',origin='https://vp3-github.example.test';
const env={...process.env,VP3_PR_HTTP_SOURCE:source,VP3_PR_FIXTURE_ROOT:path.join(root,'private'),VP3_PR_FIXTURE_DB:path.join(root,'data.sqlite')};
delete env.VP3_TEST_MYSQL_DSN;
let server,browser,logs='',checks=0,authorizeCount=0;const network=[];
const check=(condition,label)=>{assert.ok(condition,label);checks++;};
const escape=value=>String(value).replaceAll('&','&amp;').replaceAll('"','&quot;').replaceAll('<','&lt;');
try {
  for(const dir of ['includes','admin','api'])await fs.mkdir(path.join(root,dir));
  for(const name of ['connection-github.php','connection-github-callback.php','github-watch-worker.php','github-connect-v2.js','github-connect-v2.css'])await fs.copyFile(path.join(source,name),path.join(root,name));
  for(const name of ['github-app.php','_header.php','_footer.php','admin-header-standard-v1.css','admin-agent-v1.css'])await fs.copyFile(path.join(source,'admin',name),path.join(root,'admin',name));
  await fs.writeFile(path.join(root,'includes/bootstrap.php'),'<?php require '+JSON.stringify(path.join(source,'tests/fixtures/github-admin-connect-v2.php'))+';');
  for(const name of ['agent-connection-github-v1.php','agent-connection-settings-view-v1.php','agent-github-specialist-v1.php','agent-github-watches-v1.php', 'agent-github-escalations-v1.php', 'agent-operator-owner-github-v1.php','agent-github-watches-schema-v1.php','agent-github-webhooks-v1.php','admin-agent-v1.php','browser-usage-assets-v1.php','github-cron-setup-v1.php'])
    await fs.writeFile(path.join(root,'includes',name),'<?php require_once '+JSON.stringify(path.join(source,'includes',name))+';');
  await fs.copyFile(path.join(source,'includes/agent-connection-github-popup-view-v2.php'),path.join(root,'includes/agent-connection-github-popup-view-v2.php'));
  await fs.copyFile(path.join(source,'api/agent-github-v1.php'),path.join(root,'api/agent-github-v1.php'));
  // Use the real Admin header/footer and asset runtimes; only network/storage are isolated.
  await fs.writeFile(path.join(root,'router.php'),`<?php
  $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
  if(preg_match('~\\.(css|js)$~',$path)){
    $file=realpath(getenv('VP3_PR_HTTP_SOURCE').$path);
    if($file&&str_starts_with($file,getenv('VP3_PR_HTTP_SOURCE').'/')){header('Content-Type: '.(str_ends_with($file,'.css')?'text/css':'text/javascript'));readfile($file);return true;}
  }
  return false;`);
  await fs.writeFile(path.join(root,'ready.txt'),'ready');
  const port=await localPort(),base='http://127.0.0.1:'+port;
  server=spawn(php,['-d','display_errors=0','-S','127.0.0.1:'+port,'-t',root,path.join(root,'router.php')],{env,stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',chunk=>logs+=chunk);
  for(let n=0;;n++){try{if((await fetch(base+'/ready.txt')).ok)break;}catch{}if(n>80)throw Error('PHP fixture did not start');await new Promise(resolve=>setTimeout(resolve,50));}
  const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:1440,height:1000}});
  context.on('request',request=>{if(/connection-github|github.com/.test(request.url()))network.push(request.method()+' '+request.url());});
  context.on('requestfailed',request=>network.push('FAILED '+request.url()+' '+request.failure()?.errorText));
  const errors=[];
  context.on('page',page=>page.on('pageerror',error=>errors.push(error.message)));
  await context.route(origin+'/**',async route=>{
    const request=route.request(),address=new URL(request.url());
    if(address.pathname.startsWith('/api/')&&address.pathname!=='/api/agent-github-v1.php'){
      await route.fulfill({contentType:'application/json',body:'{"ok":true,"unread":0,"items":[]}'});return;
    }
    const headers={...request.headers()};delete headers.host;delete headers['content-length'];
    const response=await fetch(base+address.pathname+address.search,{method:request.method(),headers,body:['GET','HEAD'].includes(request.method())?undefined:request.postDataBuffer(),redirect:'manual'});
    // Reissue external redirects as a fresh browser navigation so the provider fixture
    // is intercepted too. Native 302 semantics remain covered by agent-github-http-v1.
    const destination=response.headers.get('location');
    if(response.status===302&&destination?.startsWith('https://github.com/')){
      const redirectHeaders={'content-type':'text/html','cache-control':'no-store'};
      if(response.headers.has('set-cookie'))redirectHeaders['set-cookie']=response.headers.get('set-cookie');
      await route.fulfill({status:200,headers:redirectHeaders,body:'<script>location.replace('+JSON.stringify(destination)+')</script>'});return;
    }
    await route.fulfill({status:response.status,headers:Object.fromEntries(response.headers),body:Buffer.from(await response.arrayBuffer())});
  });
  await context.route('https://github.com/**',async route=>{
    const request=route.request(),address=new URL(request.url());
    if(address.pathname==='/settings/apps/new'){
      const body=new URLSearchParams(request.postData()),manifest=JSON.parse(body.get('manifest'));
      assert.equal(manifest.callback_urls[0],origin+'/connection-github-callback.php');
      check(Object.values(manifest.default_permissions).every(value=>value==='read'),'Registration retains read-only permissions');
      check(manifest.hook_attributes.active===true&&manifest.hook_attributes.url===origin+'/api/github-webhook-v1.php','New registration configures the authenticated watch event endpoint');
      const callback=manifest.redirect_url+'?'+new URLSearchParams({state:address.searchParams.get('state'),code:'fixture_manifest_code_123'});
      await route.fulfill({contentType:'text/html',body:'<h1>GitHub App registration fixture</h1><a href="'+escape(callback)+'">Create App</a>'});return;
    }
    if(address.pathname==='/login/oauth/authorize'){
      authorizeCount++;
      assert.equal(address.searchParams.get('code_challenge_method'),'S256');
      assert.equal(address.searchParams.get('redirect_uri'),origin+'/connection-github-callback.php');
      const callback=origin+'/connection-github-callback.php?'+new URLSearchParams({state:address.searchParams.get('state'),code:'fixture_oauth_callback_123'});
      await route.fulfill({contentType:'text/html',body:'<h1>GitHub authorization fixture</h1><a href="'+escape(callback)+'">Approve GitHub</a><a href="'+escape(callback.replace('code=fixture_oauth_callback_123','error=access_denied'))+'">Cancel</a>'});return;
    }
    await route.fulfill({contentType:'text/html',body:'<h1>GitHub installation fixture</h1>'});
  });
  const page=await context.newPage();
  await page.goto(origin+'/admin/github-app.php');
  const cron=page.locator('[data-github-cron-command]');
  const cronText=await cron.textContent();
  check(cronText.endsWith(root+'/github-watch-worker.php --once')&&!cronText.includes('/absolute/path/'),'Cron command uses this installation root');
  check(!/php-fpm|php-cgi/.test(cronText),'Cron command uses a CLI executable');
  await page.evaluate(()=>Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async text=>{window.copiedCron=text;}}}));
  await page.getByRole('button',{name:'Copy command',exact:true}).click();
  await page.getByText('Cron command copied.',{exact:true}).waitFor();
  check(await page.evaluate(()=>window.copiedCron)===cronText,'Copy command copies only the generated command');
  await page.evaluate(()=>{navigator.clipboard.writeText=async()=>{throw Error('Clipboard blocked');};document.execCommand=()=>false;});
  await page.getByRole('button',{name:'Copy command',exact:true}).click();
  await page.getByText('Command selected.',{exact:false}).waitFor();
  check(await page.evaluate(()=>String(getSelection()))===cronText,'Blocked clipboard leaves the exact command selected for manual copying');
  check(await page.getByRole('button',{name:'Copy command',exact:true}).isEnabled(),'Copy remains available after a clipboard failure');
  await page.evaluate(()=>{getSelection().removeAllRanges();navigator.clipboard.writeText=async text=>{window.copiedCron=text;};});
  check(await page.locator('[data-admin-standard-header]').count()===1,'Real shared Admin header remains');
  check(await page.locator('#adminSidebar').count()===1,'Real shared Admin sidebar remains');
  check(await page.getByRole('form',{name:'Admin Agent chatbar'}).count()===1,'Native Admin Agent footer remains');
  check(await page.locator('[data-github-connect]').isDisabled(),'Missing setup disables Connect GitHub');
  check((await page.locator('[role=alert]').allTextContents()).join(' ').includes('HTTPS'),'Missing public address is explained without a partial page');
  await page.locator('details.github-existing-app').filter({has:page.getByText('Use an existing GitHub App',{exact:true})}).evaluate(element=>element.open=true);
  check(await page.getByLabel('Client secret',{exact:true}).count()===1,'Missing address still renders the complete existing-App form');
  const invalidRegistration=await fetch(base+'/admin/github-app.php',{method:'POST',body:new URLSearchParams({action:'register',owner_key:'1',csrf_token:'pr-fixture-csrf-1'})});
  const invalidHtml=await invalidRegistration.text();
  check(invalidRegistration.ok&&!invalidHtml.includes('name="manifest"')&&invalidHtml.includes('Use an existing GitHub App'),'Failed preflight never publishes an empty manifest or truncates Admin');
  await page.getByLabel('Public HTTPS site address',{exact:true}).fill(origin);
  await page.getByRole('button',{name:'Save address',exact:true}).click();
  await page.getByText('GitHub site address saved.',{exact:false}).waitFor();
  check((await page.locator('.github-callback').filter({hasText:'Authorization callback'}).locator('code').textContent())===origin+'/connection-github-callback.php','Address can be repaired in Admin without editing config.php');
  await page.getByRole('button',{name:'Register GitHub App',exact:true}).click();
  await page.getByRole('button',{name:'Continue registration on GitHub',exact:true}).click();
  await page.getByRole('link',{name:'Create App',exact:true}).click();
  await page.getByText('GitHub App registered.',{exact:false}).waitFor();
  check(await page.getByText('Webhook secret configured.',{exact:false}).count()===1,'Manifest conversion saves the webhook secret without exposing it');
  check(!(await page.content()).includes('w'.repeat(40)),'Saved webhook secret is never rendered into the Admin page');
  check(await page.locator('[data-github-connect]').isEnabled(),'Registered App enables the account modal');
  const adminAddress=page.url();
  const screenshotDir=process.env.VP3_GITHUB_SCREENSHOT_DIR||path.join(source,'tests/artifacts/github-admin');await fs.mkdir(screenshotDir,{recursive:true});
  await page.screenshot({path:path.join(screenshotDir,'github-admin-desktop.png'),fullPage:true});
  await page.getByRole('button',{name:'Connect GitHub',exact:true}).click();
  const dialog=page.locator('dialog.github-connect-dialog'),settings=page.frameLocator('dialog iframe');
  await settings.getByRole('button',{name:'Continue with GitHub',exact:true}).waitFor();
  check(page.url()===adminAddress&&await dialog.isVisible(),'Connect opens an in-page modal and keeps the Admin URL');
  check(await settings.locator('.admin-sidebar,.chat-sidebar').count()===0,'Modal has no duplicated shell');
  await page.screenshot({path:path.join(screenshotDir,'github-connect-modal.png')});
  const popupPromise=page.waitForEvent('popup');
  await settings.getByRole('button',{name:'Continue with GitHub',exact:true}).click();
  const popup=await popupPromise;await popup.getByRole('link',{name:'Approve GitHub',exact:true}).waitFor();
  check(popup.url().startsWith('https://github.com/'),'Authorization opens in a separate GitHub window');
  await page.evaluate(()=>{
    const frame=document.querySelector('dialog iframe'),attempt=frame.contentDocument.querySelector('[name=popup_attempt]').value;
    frame.contentWindow.postMessage({channel:'vp3-github-auth-v2',owner:'1',attempt,result:'connected'},location.origin);
  });
  check(await settings.getByRole('button',{name:'Continue with GitHub',exact:true}).isDisabled(),'A completion message from another window cannot finish authorization');
  await popup.getByRole('link',{name:'Approve GitHub',exact:true}).click();
  await settings.getByText('Connected as fixture-admin',{exact:true}).waitFor();
  check(page.url()===adminAddress&&await dialog.isVisible(),'Successful authorization returns to the same open modal');
  check(await settings.locator('input[name="repositories[]"]').count()===1,'Connected modal lists installed repositories');
  check(await settings.getByRole('link',{name:'Open GitHub specialist & PR tracking',exact:true}).getAttribute('target')==='_blank','Workspace link opens outside the account modal');
  check(await settings.getByRole('link',{name:'Admin Development tracker',exact:true}).getAttribute('target')==='_blank','Admin tracker link opens outside the account modal');
  await settings.locator('input[name="repositories[]"]').check();
  await settings.getByRole('button',{name:'Save repository access',exact:true}).click();
  await settings.getByText('GitHub permissions saved.',{exact:true}).waitFor();
  await page.waitForFunction(()=>document.querySelector('[data-github-repo-count]').textContent==='1');
  check(await page.locator('[data-github-account]').textContent()==='@fixture-admin','Admin summary is refreshed from server state');
  check(await page.locator('[data-github-repo-count]').textContent()==='1','Saved repository count updates without leaving Admin');
  await page.getByRole('button',{name:'Close GitHub connection',exact:true}).click();
  await dialog.waitFor({state:'detached'});
  check(await page.locator('dialog').count()===0,'Closing removes the embedded settings');
  check(await page.locator('[data-github-connect]').evaluate(element=>document.activeElement===element),'Closing restores focus to Connect');
  await page.getByRole('button',{name:'Manage GitHub',exact:true}).click();
  await settings.getByRole('button',{name:'Reconnect GitHub',exact:true}).waitFor();
  const canceledPopup=page.waitForEvent('popup');await settings.getByRole('button',{name:'Reconnect GitHub',exact:true}).click();
  const cancel=await canceledPopup;await cancel.getByRole('link',{name:'Cancel',exact:true}).click();
  await settings.getByText('GitHub did not finish authorization. You can try again.',{exact:true}).waitFor();
  check(await settings.getByRole('button',{name:'Reconnect GitHub',exact:true}).isEnabled(),'Canceled authorization can retry in place');
  const frame=page.frames().find(frame=>new URL(frame.url()).pathname==='/connection-github.php');
  await frame.evaluate(()=>{window.savedOpen=window.open;window.open=()=>null;});
  const before=authorizeCount;await settings.getByRole('button',{name:'Reconnect GitHub',exact:true}).click();
  await settings.getByText('The GitHub window could not open.',{exact:false}).waitFor();
  check(authorizeCount===before,'Popup blockers do not start an orphaned authorization');
  await frame.evaluate(()=>{window.open=window.savedOpen;});
  const closedPopup=page.waitForEvent('popup');await settings.getByRole('button',{name:'Reconnect GitHub',exact:true}).click();
  const closed=await closedPopup;await closed.close();
  await settings.getByText('The GitHub window closed. You can try again.',{exact:true}).waitFor();
  check(await settings.getByRole('button',{name:'Reconnect GitHub',exact:true}).isEnabled(),'Manually closed popup restores retry');
  await settings.locator('input[name="repositories[]"]').focus();await page.keyboard.press('Escape');
  await page.waitForFunction(()=>!document.querySelector('dialog'));
  check(await page.locator('dialog').count()===0,'Escape inside embedded settings closes the modal');
  for(const width of [1280,768,390,320]){
    await page.setViewportSize({width,height:900});
    check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Admin page fits '+width+'px');
    check(await cron.evaluate(element=>element.scrollWidth<=element.clientWidth+1),'Cron command wraps within '+width+'px');
    if(width===320){await cron.scrollIntoViewIfNeeded();await page.screenshot({path:path.join(screenshotDir,'github-cron-320.png'),fullPage:true});}
    await page.getByRole('button',{name:'Manage GitHub',exact:true}).click();
    await settings.getByRole('button',{name:'Reconnect GitHub',exact:true}).waitFor();
    const box=await page.locator('dialog').boundingBox();
    check(box.x>=0&&box.x+box.width<=width+1&&box.y>=0&&box.y+box.height<=901,'Modal fits viewport '+width+'px');
    check(await settings.locator('body').evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Embedded controls fit '+width+'px');
    if(width===390)await page.screenshot({path:path.join(screenshotDir,'github-connect-mobile.png')});
    await page.getByRole('button',{name:'Close GitHub connection',exact:true}).click();
    await dialog.waitFor({state:'detached'});
  }
  await page.setViewportSize({width:1440,height:1000});
  const wrongOwner=await fetch(base+'/connection-github.php?view=specialist-settings&owner_user_id=2');
  check(wrongOwner.status===403,'Modal rejects another VP3 owner');
  const participant=await fetch(base+'/connection-github.php?view=specialist-settings&owner_user_id=1',{headers:{'X-Test-Participant':'1'}});
  check(participant.status===403,'Participants cannot open owner GitHub settings');
  const memberAdmin=await fetch(base+'/admin/github-app.php',{headers:{'X-Test-User':'3'}});
  check(memberAdmin.status===403,'Member cannot open platform App setup');
  await page.getByRole('button',{name:'Manage GitHub',exact:true}).click();
  await settings.getByRole('button',{name:'Disconnect GitHub',exact:true}).click();
  await settings.getByText('GitHub disconnected from VP3.',{exact:true}).waitFor();
  await page.waitForFunction(()=>document.querySelector('[data-github-account]').textContent==='Not connected');
  check(await page.locator('[data-github-repo-count]').textContent()==='0','Disconnect clears the account summary and selected repositories');
  await page.getByRole('button',{name:'Close GitHub connection',exact:true}).click();
  await dialog.waitFor({state:'detached'});
  await page.getByRole('button',{name:'Connect GitHub',exact:true}).click();
  await settings.getByRole('button',{name:'Continue with GitHub',exact:true}).waitFor();
  const switchedPopup=page.waitForEvent('popup');await settings.getByRole('button',{name:'Continue with GitHub',exact:true}).click();
  const switched=await switchedPopup;await switched.getByRole('link',{name:'Approve GitHub',exact:true}).waitFor();
  await context.setExtraHTTPHeaders({'X-Test-User':'3'});
  await switched.getByRole('link',{name:'Approve GitHub',exact:true}).click();
  await page.waitForFunction(()=>document.querySelector('[data-github-connect]').disabled);
  await dialog.waitFor({state:'detached'});
  check(await page.locator('dialog').count()===0,'Changing VP3 accounts withdraws the old owner modal');
  check(await page.locator('[data-github-account]').textContent()==='Status unavailable','Changed account cannot retain a confirmed owner summary');
  check((await page.locator('[data-github-admin-status]').textContent()).includes('account or session changed'),'Changed session requires a reload before reconnecting');
  await context.setExtraHTTPHeaders({});
  check(errors.length===0,'Shared shell and modal produce no browser runtime errors: '+errors.join('; '));
  check(!logs.includes('PHP Fatal error')&&!logs.includes('PHP Warning'),'Actual PHP controllers and shared shell render without errors');
  const exchanges=execFileSync(php,['-r','$p=new PDO($argv[1]);echo $p->query("SELECT setting_value FROM settings WHERE setting_key=\'fixture_github_exchange_count\'")->fetchColumn();','sqlite:'+path.join(root,'data.sqlite')],{encoding:'utf8'});
  check(exchanges==='1','Canceled, blocked and closed attempts do not exchange provider codes');
  console.log(`GITHUB_ADMIN_CONNECT_BROWSER_V2=PASS (${checks} journeys)`);
  console.log('Screenshots: '+screenshotDir);
}catch(error){console.error(logs.slice(-5000));console.error(JSON.stringify(network.slice(-12)));console.error(browser?.contexts()[0]?.pages().map(page=>page.url()));throw error;}
finally{await browser?.close();server?.kill();if(!process.env.VP3_GITHUB_SCREENSHOT_DIR)await fs.rm(root,{recursive:true,force:true});}
