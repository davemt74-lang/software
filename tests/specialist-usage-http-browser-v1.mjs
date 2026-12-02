import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import fs from 'node:fs/promises';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';

// Usage API, admin page, bootstrap, authentication, permissions and accounting
// are production. General/SM1 read transports isolate report reads from ordinary
// Chat maintenance; the SM1 catalog and private Soul read use their real services.
const source=path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const root=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-sm2-http-browser-'));
const artifacts=process.env.VP3_SM2_SCREENSHOT_DIR||path.join(os.tmpdir(),'vp3-sm2-http-browser-images');
const php=process.env.PHP_BINARY||'php';
const fixture=path.join(source,'tests/fixtures/specialist-usage-http-v1.php');
const env={...process.env,VP3_USAGE_HTTP_ROOT:root,VP3_USAGE_HTTP_MYSQL:'0'};
const run=(action,...args)=>JSON.parse(execFileSync(php,[fixture,action,...args],{env,encoding:'utf8',maxBuffer:5*1024*1024}));
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
let browser,server,logs='',checks=0;
const errors=[],notificationRequests=[];
const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
try{
  await fs.mkdir(artifacts,{recursive:true});
  await fs.mkdir(path.join(root,'api'));
  await fs.cp(path.join(source,'includes'),path.join(root,'includes'),{recursive:true});
  await fs.cp(path.join(source,'admin'),path.join(root,'admin'),{recursive:true});
  for(const item of await fs.readdir(source,{withFileTypes:true})){
    if(item.isFile()&&/\.(?:js|css)$/.test(item.name))await fs.copyFile(path.join(source,item.name),path.join(root,item.name));
  }
  await fs.copyFile(path.join(source,'api/specialist-usage-v1.php'),path.join(root,'api/specialist-usage-v1.php'));
  await fs.writeFile(path.join(root,'api/chat-settings-v237.php'),"<?php header('Content-Type: application/json'); echo json_encode(['ok'=>true,'chat'=>['presence_mode'=>'online','social_chat_enabled'=>true,'sound_enabled'=>true,'agent_voice_enabled'=>false]]);");
  await fs.writeFile(path.join(root,'api/specialist-management-v1.php'),[
    '<?php',
    "define('VP3_SPECIALIST_USAGE_READ_ONLY',true);",
    "require_once dirname(__DIR__).'/includes/bootstrap.php';",
    "require_once dirname(__DIR__).'/includes/agent-specialist-management-http-v1.php';",
    "header('Content-Type: application/json');",
    '$user=current_user();$pdo=db();',
    'if(!$user){http_response_code(401);exit(json_encode([\'ok\'=>false]));}',
    '$binding=vp3_specialist_management_http_binding_v1($user,session_id(),csrf_token());',
    "if(($_SERVER['REQUEST_METHOD']??'')!=='GET'||!hash_equals($binding,(string)($_SERVER['HTTP_X_VP3_OWNER_BINDING']??''))){",
    "http_response_code(409);exit(json_encode(['ok'=>false,'message'=>'Your account session changed. Refresh before opening specialist settings.']));}",
    "if(($_GET['view']??'')==='soul'){",
    "echo json_encode(vp3_specialist_management_http_v1($pdo,$user,'GET',$_GET,['binding'=>$binding,'request_binding'=>$binding]));exit;}",
    '$state=vp3_specialist_management_state_v1($pdo,$user);',
    '$balance=subscription_ai_balance_readonly_v1($pdo,$user);',
    "$state['usage']=['unit'=>'tokens','allowance'=>$balance['package_allowance'],'used'=>$balance['used'],'remaining'=>$balance['remaining'],'unlimited'=>$balance['unlimited']];",
    "echo json_encode(['ok'=>true,'state'=>$state,'ownerBinding'=>$binding]);",
  ].join('\n'));
  const chat=await fs.readFile(path.join(source,'chat.php'),'utf8');
  const runtime=chat.slice(chat.indexOf('$chatSettingsRuntime ='),chat.indexOf('\n$cognitiveCardsRuntime ='));
  assert.match(runtime,/usageEndpoint/);
  assert.ok(runtime.indexOf("'/specialist-usage-v1.js?v=")<runtime.indexOf("'/chat-specialist-management-v1.js?v="));
  await fs.writeFile(path.join(root,'index.php'),[
    "<?php define('VP3_SPECIALIST_USAGE_READ_ONLY',true);require __DIR__.'/includes/bootstrap.php';",
    "$user=current_user();$chatSettingsBuild='usage-http-browser';",
    runtime,
    '?>',
    '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
    '<link rel="stylesheet" href="/chat-specialist-rail-v1.css">',
    '<style>body{margin:0;font:16px Arial;background:#f5f6f8}#sfOnlineRailV109{position:fixed;right:8px;top:20px;bottom:70px;width:44px}#chatInput{position:fixed;bottom:12px;left:12px;width:50%}</style>',
    '</head><body><aside id="sfOnlineRailV109" data-agent-chat-rail><div id="sfChatSettingsRailSlotV132"></div></aside>',
    '<section id="chatThread" data-view="chat"></section><textarea id="chatInput" aria-label="Chat message"></textarea>',
    '<?php echo $chatSettingsRuntime; ?><script src="/chat-specialist-rail-v1.js"></script></body></html>',
  ].join('\n'));
  await fs.writeFile(path.join(root,'ready.txt'),'ready');
  const setup=run('setup');assert.equal(setup.readonly_enforced,true);
  // The existing permission-denied public header also uses MySQL NOW().
  // Supply only that SQL-dialect function on the actual read-only connection.
  await fs.writeFile(path.join(root,'sqlite-compat.php'),[
    '<?php',
    "$config=require __DIR__.'/config.php';",
    "require_once __DIR__.'/includes/db.php';",
    "db()->sqliteCreateFunction('NOW',static fn():string=>gmdate('Y-m-d H:i:s'));",
  ].join('\n'));
  const before=run('snapshot');assert.deepEqual(before,setup.snapshot);
  const probe=net.createServer();await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
  const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
  const base='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+path.join(root,'sessions'),'-d','display_errors=0',
    '-d','auto_prepend_file='+path.join(root,'sqlite-compat.php'),'-S','127.0.0.1:'+port,'-t',root],{env,stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',chunk=>{logs+=chunk;});
  let ready=false;
  for(let attempt=0;attempt<80;attempt++){
    try{if((await fetch(base+'/ready.txt')).ok){ready=true;break;}}catch{}
    await new Promise(resolve=>setTimeout(resolve,50));
  }
  assert.ok(ready,logs);
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const context=await browser.newContext({viewport:{width:1280,height:1000}});
  const login=async user=>{
    await context.clearCookies();
    const [name,value]=setup.sessions[user].cookie.split('=');
    await context.addCookies([{name,value,url:base}]);
  };
  const page=await context.newPage();page.setDefaultTimeout(10000);
  page.on('pageerror',error=>errors.push(error.message));
  page.on('request',request=>{
    if(['/api/member-notifications.php','/api/agent-phone-shell-v1.php'].includes(new URL(request.url()).pathname))notificationRequests.push(request.url());
  });
  const loaded=()=>page.locator('.su-notice').filter({hasText:'Updated'}).first().waitFor();
  const selectAccount=async id=>{
    await page.getByRole('combobox',{name:'Account',exact:true}).selectOption(String(id));
    await Promise.all([page.waitForURL('**/admin/ai-data-usage-v236.php?user='+id+'#specialist-usage'),page.getByRole('button',{name:'View usage',exact:true}).click()]);
  };
  const noPrivateUsage=async()=>{
    assert.doesNotMatch(await page.locator('.su-panel').first().innerText(),/private-(?:password|subscription-metadata|trace|stage|provider-request|soul|key|config)|other-owner-only-model|SQLSTATE/i);
  };
  await login(1);await page.goto(base);
  await page.evaluate(()=>VP3ChatSettings.open('specialists'));await loaded();
  await check('Actual owner session and production chat wiring render exact ledger totals and current balance',async()=>{
    const roster=await page.evaluate(()=>VP3SpecialistManagement.snapshot().state.specialists);
    assert.deepEqual((await page.locator('[data-specialist-id]').evaluateAll(nodes=>nodes.map(node=>node.dataset.specialistId))).sort(),roster.map(item=>item.id).sort());
    const video=roster.find(item=>item.id==='video');
    assert.equal(video.kind,'extra');assert.equal(video.enabled,false);assert.equal(video.activity_mode,'on_request');
    assert.equal(await page.locator('[data-specialist-id="annotation"]').count(),1);
    assert.equal(await page.locator('[data-specialist-id="github"]').count(),1);
    assert.match(await page.locator('[data-specialist-usage-summary="gmail"]').innerText(),/2 executions.*0 VP3 tokens charged.*\$0\.00018 \+ unknown/);
    await page.getByText('All usage and attribution',{exact:true}).click();
    const text=await page.locator('.su-panel').first().innerText();
    assert.match(text,/Reported model tokens\s+1,240/);assert.match(text,/VP3 tokens charged\s+225/);
    assert.match(text,/Estimated provider cost · USD\s+\$0\.00066 \+ unknown/);
    const balance=await page.locator('[data-usage-balance]').innerText();
    assert.match(balance,/Package allowance\s+1,000/);assert.match(balance,/Package remaining\s+800/);
    assert.match(balance,/Usable token credits\s+150/);assert.match(balance,/Reserved tokens\s+50/);
    assert.match(balance,/Available after reservations\s+900/);assert.match(text,/Unattributed usage/);
    await noPrivateUsage();await page.getByText('All usage and attribution',{exact:true}).click();
    for(const width of [1280,320]){
      await page.setViewportSize({width,height:1000});
      await page.locator('.chat-settings-dialog').evaluate(node=>{node.scrollTop=0;});
      await page.screenshot({path:path.join(artifacts,'usage-real-catalog-'+width+'.png')});
    }
    await page.setViewportSize({width:1280,height:1000});
  });
  await check('Filtered real Gmail report preserves unsaved specialist name and Soul through period changes',async()=>{
    await page.locator('[data-specialist-id="gmail"] .sm1-row-open').click();
    await page.locator('[data-sm1-soul-text]').waitFor();
    await page.locator('[data-sm1-name]').fill('Unsubmitted Gmail name');
    await page.locator('[data-sm1-soul-text]').fill('Unsubmitted owner Soul draft.');
    await page.locator('[data-specialist-usage-detail] > summary').click();
    await page.locator('[data-specialist-usage-detail] .su-record').first().waitFor();
    assert.equal(await page.locator('[data-specialist-usage-detail] .su-record').count(),2);
    assert.match(await page.locator('[data-specialist-usage-detail]').innerText(),/Personal API/);
    assert.equal(await page.locator('[data-specialist-usage-detail] [data-usage-balance]').count(),0);
    await page.getByRole('combobox',{name:'Usage period',exact:true}).selectOption('all');await loaded();
    await page.locator('[data-specialist-usage-detail] .su-record').first().waitFor();
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'Unsubmitted Gmail name');
    assert.equal(await page.locator('[data-sm1-soul-text]').inputValue(),'Unsubmitted owner Soul draft.');
  });
  await check('Real owner report fits desktop, 390px and 320px with one dialog scroller',async()=>{
    for(const width of [1280,390,320]){
      await page.setViewportSize({width,height:1000});
      await page.locator('[data-specialist-usage-detail]').evaluate(node=>node.scrollIntoView({block:'start'}));
      const geometry=await page.evaluate(()=>({scroll:document.documentElement.scrollWidth,width:innerWidth,
        panels:[...document.querySelectorAll('.su-panel')].filter(node=>node.getClientRects().length).map(node=>({scroll:node.scrollWidth,width:node.clientWidth,overflow:getComputedStyle(node).overflowY}))}));
      assert.ok(geometry.scroll<=geometry.width+1,JSON.stringify(geometry));
      assert.ok(geometry.panels.every(item=>item.scroll<=item.width+1&&!['auto','scroll'].includes(item.overflow)),JSON.stringify(geometry));
      await page.screenshot({path:path.join(artifacts,'usage-real-owner-'+width+'.png')});
    }
  });
  await check('Changing the real signed-in session quarantines a stale owner view',async()=>{
    await login(2);await page.getByRole('button',{name:'Refresh usage',exact:true}).click();
    await page.getByText(/Your account access changed/).waitFor();
    assert.equal(await page.locator('.su-record').count(),0);
    assert.equal(await page.locator('[data-sm1-soul-text]').count(),0);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot().length),0);
    assert.doesNotMatch(await page.locator('body').innerText(),/other-owner-only-model/);
  });
  await check('Actual administrator page enforces permission and explicit account selection',async()=>{
    const denied=await page.goto(base+'/admin/ai-data-usage-v236.php');
    assert.equal(denied.status(),403);
    await login(3);await page.goto(base+'/admin/ai-data-usage-v236.php?user=1');await loaded();
    assert.equal(await page.locator('body').getAttribute('data-specialist-usage-read-only'),'true');
    assert.equal(await page.locator('script[src*="agent-phone-shell-v1.js"]').count(),0);
    await login(6);await page.goto(base+'/admin/ai-data-usage-v236.php');
    assert.equal(await page.locator('body').getAttribute('data-specialist-usage-read-only'),'true');
    await page.getByRole('button',{name:'Notifications',exact:true}).click();
    assert.equal(await page.locator('#adminNotificationDropdown').isVisible(),true);
    assert.equal(await page.locator('#adminNotificationDropdown').getByRole('link',{name:/View all notifications/}).getAttribute('href'),'/notifications.php');
    await page.getByRole('button',{name:'Notifications',exact:true}).click();
    assert.equal(await page.locator('.su-metric').count(),0);
    await selectAccount(1);await loaded();
    assert.match(await page.locator('.su-subject').innerText(),/Usage Owner 1/);
    assert.match(await page.locator('#specialistUsageAdminReport').innerText(),/Reported model tokens\s+1,240/);
    await page.getByText('AI usage is unavailable. Check Database Upgrade and stored accounting records.',{exact:true}).waitFor();
    assert.equal(await page.locator('.ai-usage-stat').count(),0);
    await page.getByRole('combobox',{name:'Specialist',exact:true}).selectOption('gmail');await loaded();
    assert.equal(await page.locator('.su-record').count(),2);
    assert.equal(await page.locator('[data-usage-balance]').count(),0);
    await noPrivateUsage();
  });
  await check('Authorized admin can view inactive historical data and an overdue period remains explicit',async()=>{
    await selectAccount(4);await loaded();
    assert.match(await page.locator('#specialistUsageAdminReport').innerText(),/Reported model tokens\s+321/);
    await selectAccount(7);
    await page.getByText(/current subscription period is unavailable/).waitFor();
    assert.match(await page.locator('[data-usage-balance]').innerText(),/Subscription renewal is pending/);
    assert.equal(await page.locator('.su-record').count(),0);
    await page.getByRole('combobox',{name:'Usage period',exact:true}).selectOption('all');await loaded();
    assert.match(await page.locator('#specialistUsageAdminReport').innerText(),/Reported model tokens\s+80/);
    for(const width of [1280,320]){
      await page.setViewportSize({width,height:1000});
      if(width<=900)await page.waitForFunction(()=>document.getElementById('adminSidebar').getBoundingClientRect().right<=0);
      await page.locator('#specialist-usage').evaluate(node=>window.scrollTo(0,window.scrollY+node.getBoundingClientRect().top-80));
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
      await page.screenshot({path:path.join(artifacts,'usage-real-admin-'+width+'.png')});
    }
  });
  await check('All production report/page reads leave credits, reservations, ledgers and renewal state unchanged',async()=>{
    assert.deepEqual(run('snapshot'),before);
    assert.deepEqual(notificationRequests,[],'Read-only administrator page must not start a mutating notification poll');
  });
  await check('Revoking real ai.manage clears previously rendered administrator usage',async()=>{
    run('sql',"DELETE FROM role_permissions WHERE role='producer' AND permission_key='ai.manage'");
    await page.getByRole('button',{name:'Refresh usage',exact:true}).click();
    await page.getByText(/Usage access changed/).waitFor();
    assert.equal(await page.locator('.su-record').count(),0);assert.equal(await page.locator('.su-metric').count(),0);
    assert.equal(await page.locator('.su-subject').textContent(),'');
    assert.equal(await page.getByRole('combobox',{name:'Usage period',exact:true}).isDisabled(),true);
    run('sql',"INSERT INTO role_permissions VALUES('producer','ai.manage')");
    run('sql',"DELETE FROM role_permissions WHERE role='producer' AND permission_key='account.access'");
    const response=await page.goto(base+'/admin/ai-data-usage-v236.php?user=1');
    assert.equal(response.status(),403);
    assert.match(await page.locator('body').innerText(),/AI usage access is required/);
    assert.equal(await page.getByRole('combobox',{name:'Account',exact:true}).count(),0);
  });
  assert.deepEqual(errors,[]);
  assert.doesNotMatch(logs,/PHP (?:Fatal error|Warning)|readonly database|SQLSTATE/);
  console.log('SPECIALIST_USAGE_HTTP_BROWSER_V1=PASS ('+checks+' scenarios)');
}catch(error){
  console.error(logs.slice(-6000));throw error;
}finally{
  if(browser)await browser.close();
  if(server&&server.exitCode===null){server.kill('SIGTERM');await new Promise(resolve=>server.once('exit',resolve));}
  await fs.rm(root,{recursive:true,force:true});
}
