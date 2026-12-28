import assert from 'node:assert/strict';
import {spawn, execFileSync} from 'node:child_process';
import {mkdtempSync, rmSync, readFileSync, cpSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runInNewContext,Script} from 'node:vm';
import {chromium} from 'playwright';
import {prepareMainFeedSite} from './fixtures/main-feed-site-v1.mjs';
import {localPort} from './fixtures/phone-site-v1.mjs';

const repo = fileURLToPath(new URL('../', import.meta.url));
const temp = mkdtempSync(path.join(tmpdir(), 'vp3-main-feed-'));
const site = path.join(temp, 'web');
const sessions = path.join(temp, 'sessions');
const php = process.env.VP3_PHP_BINARY || 'php';
let browser, server;
try {
  const early=execFileSync(php,['-r',`
    require 'includes/chat-fast-open-v1.php';
    echo vp3_chat_early_feed_v1('<head></head>','/api/chat.php',1,4,8,'binding','test');
  `],{cwd:repo,encoding:'utf8'}).match(/<script data-main-feed-start>([\s\S]*?)<\/script>/)[1];
  function opening(suffix='',storage={}){
    const window=new EventTarget(),requests=[];
    const cfg=window.STONEFELLOW_CHAT={userId:1,agentId:4,endpoint:'/api/chat.php',workingAttentionBinding:'binding',csrf:'test'};
    runInNewContext(early,{window,URL,location:new URL('https://test.invalid/chat.php'+suffix),
      sessionStorage:{getItem:key=>JSON.stringify(storage[key])},AbortController,setTimeout,clearTimeout,
      fetch:async(url,options)=>{requests.push(options);return 'history'}});
    return {window,requests,cfg};
  }
  assert.equal(opening('?conversation_id=9').requests.length,0);
  assert.equal(opening('#reply').requests.length,0);
  assert.equal(opening('',{'vp3:chat:drafts:1:4':{8:{text:'draft'}}}).requests.length,0);
  assert.equal(opening('',{'vp3:chat:active:1:4:slow-open':{id:8,until:Date.now()+60000}}).requests.length,0);
  for(const event of ['pagehide','vp3:participant-selection-changed']){
    const {window,requests}=opening();
    window.dispatchEvent(new Event(event));
    assert.ok(requests[0].signal.aborted&&!window.VP3TakeOpeningFeed);
  }
  for(const key of ['userId','agentId','endpoint','csrf','workingAttentionBinding','body','match']){
    const {window,requests,cfg}=opening(),owner=new AbortController();
    const options={body:requests[0].body,signal:owner.signal};
    if(key==='body')options.body='{}';
    else if(key!=='match')cfg[key]='changed';
    assert.equal(await window.VP3TakeOpeningFeed(cfg,options),key==='match'?'history':null);
    assert.equal(requests[0].signal.aborted,key!=='match');
    assert.ok(!window.VP3TakeOpeningFeed);
    owner.abort();assert.ok(requests[0].signal.aborted);
  }
  const groups=JSON.parse(execFileSync(php,['-r',"echo json_encode(require 'includes/chat-module-groups-v1.php');"],{cwd:repo,encoding:'utf8'}));
  for(const [group,files] of Object.entries(groups)){
    const bundle=execFileSync(php,['-r',`$_SERVER['REQUEST_METHOD']='GET';$_GET=['group'=>$argv[1],'v'=>'0123456789abcdef'];require 'chat-modules-v1.php';`,group],
      {cwd:repo,encoding:'utf8',maxBuffer:8388608});
    new Script(bundle,{filename:group});
    for(const file of files){
      assert.match(file,/^[a-z0-9-]+[.]js$/);
      const code=readFileSync(path.join(repo,file),'utf8');
      assert.ok(bundle.includes(code));
      assert.doesNotMatch(code,/document[.]currentScript/);
      assert.match(code.replace(/^(?:\s+|\/\/[^\n]*\n|\/\*[\s\S]*?\*\/)+/,'').trimStart(),/^\((?:async|function|\s*\()/);
    }
  }
  const owner=prepareMainFeedSite(repo,site,sessions,php,temp);
  // Put an inaccessible Morning Brief in the first six rows, where it
  // previously blocked the page. Its private text must never reach the DOM.
  execFileSync(php,['-r',`
    $db=new PDO('sqlite:'.$argv[1]);
    $db->prepare('UPDATE chat_messages SET message=?,context_json=? WHERE id=100')->execute(
      ['PRIVATE_BRIEF',json_encode(['source'=>'agent_initiative_morning_brief','extra'=>'PRIVATE_MARKER'])]);
    require 'includes/specialist-events-v1.php';
    vp3_specialist_events_install_v1($db);
    // No accessible event receipt. Even a saved message with a valid id
    // must pass the live history projector before its text can appear.
    $db->prepare("INSERT INTO chat_messages(id,conversation_id,role,message,context_json) VALUES(99,8,'assistant',?,?)")
      ->execute(['PRIVATE_EVENT',json_encode(['source'=>'specialist_event_v1','specialist_event_id'=>1,'specialist_copy_v1'=>'PRIVATE_COPY'])]);
  `,path.join(temp,'data.sqlite')]);
  const port = await localPort();
  const origin = 'http://127.0.0.1:' + port;
  // Exercise a buffered history response and an HTML page larger than the buffer.
  // A new server starts cold. When enabled, the HTML and history controller
  // can reuse bytecode for shared PHP modules just as they do in a web pool.
  const cache=process.env.VP3_SPEED_OPCACHE==='1'?
    ['-d','opcache.enable_cli=1','-d','opcache.file_update_protection=0','-d','opcache.optimization_level=0','-d','opcache.memory_consumption=256']:[];
  server = spawn(php, [...cache,'-d','session.save_path=' + sessions,'-d','display_errors=0','-d','output_buffering=65536',
    '-S','127.0.0.1:' + port,'-t',site], {stdio:'ignore'});
  browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  // Load the real Chat page and PHP history controller. The original report
  // measured 657 ms to first byte, 48 ms download, and 621 ms to open history.
  // Hold independent styles and media scripts until the first send.
  const wait=ms=>new Promise(resolve=>setTimeout(resolve,Math.max(0,ms)));
  // This SQLite fixture has no subscription tables. Supply an authorized
  // roster through the normal API boundary, using every real catalog id.
  const catalog=JSON.parse(execFileSync(php,['-r',"require 'includes/agent-specialist-catalog-v1.php';echo json_encode(array_values(vp3_specialist_catalog_v1()));"],{cwd:repo,encoding:'utf8'}));
  assert.equal(catalog.length,28);
  const roster={contract:'vp3.specialist-management.v1',ready:true,version:1,revision:'1',origin:'configured',
    package:{name:'Test plan'},slots:{limit:28,used:28,remaining:0},usage:{unit:'tokens',allowance:5000,used:0,remaining:5000},
    specialists:catalog.map(item=>({...item,display_name:item.label,custom_name:'',enabled:true,available:true,
      active:true,rail_visible:true,activity_mode:'proactive',reason:null}))};
  const trials=Number(process.env.VP3_SPEED_TRIALS||2);
  for(const width of [1280,390])for(let trial=1;trial<=trials;trial++){
    const context=await browser.newContext({viewport:{width,height:844}});
    await context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
    const page=await context.newPage();
    const errors=[],held=[],traces=[],blocked=[];
    let release,loads=0,sent=0,briefs=0,specialists=0;
    const barrier=new Promise(resolve=>release=resolve);
    page.on('pageerror',e=>errors.push(e.message));
    await page.route('**/*',async route=>{
      const request=route.request(),url=new URL(request.url());
      if(url.origin!==origin)return route.abort();
      const name=url.pathname;
      // Reproduce the stalled deployment. All of these requests are held
      // until the page is complete. The shell must require none of them.
      if(['/chat.js','/chat.css','/agent-ui-v034.css','/chat-modules-v1.php','/music-hosting-chat-v1.js','/music-hosting-chat-v1.css'].includes(name)){
        blocked.push(name);await barrier;return route.abort().catch(()=>{});
      }
      if(name==='/api/specialist-management-v1.php'&&request.method()==='GET'){
        const ownerBinding=request.headers()['x-vp3-owner-binding'];
        assert.ok(ownerBinding);
        return route.fulfill({json:{ok:true,ownerBinding,state:roster}});
      }
      if (name.startsWith('/chat-ddd-'))return route.abort();
      if (url.searchParams.get('action')==='initiative_diagnostics') {
        await barrier;
        return route.abort().catch(()=>{});
      }
      if(name==='/chat-media-v86.css'||name==='/chat-youtube-v1.js'){
        held.push(name);await barrier;
        return route.continue().catch(()=>{});
      }
      const isCore=name==='/api/chat-v236.php'||name==='/api/chat.php';
      const action=isCore&&request.method()==='POST'?request.postDataJSON()?.action:'';
      if(action==='history_findings'&&request.postDataJSON()?.specialist_events){
        specialists++;assert.deepEqual(request.postDataJSON().message_ids,[99]);
        await barrier;
        return route.continue().catch(()=>{});
      }
      if(action==='history_findings'&&request.postDataJSON()?.briefs){
        briefs++;assert.deepEqual(request.postDataJSON().message_ids,[100]);
        await barrier;
        return route.continue().catch(()=>{});
      }
      if(name==='/chat.php'||action==='load'){
        if(action)loads++;
        const at=Date.now();
        const response=await route.fetch();
        const headers=response.headers();
        traces.push(headers['x-vp3-process']);
        assert.match(headers['server-timing'],/vp3_session;dur=/);
        assert.match(headers['server-timing'],/vp3_init;dur=/);
        const total=Number(/vp3_total;dur=(\d+)/.exec(headers['server-timing'])?.[1]);
        assert.ok(total>=0&&total<=Date.now()-at+10,'server duration fits inside the request');
        if(action){
          const saved=await response.text();
          assert.doesNotMatch(saved,/PRIVATE_BRIEF|PRIVATE_MARKER|PRIVATE_EVENT|PRIVATE_COPY/);
          assert.ok(JSON.parse(saved).messages.some(m=>m.id===99&&m.specialist_pending&&m.message===''&&m.context_json==='{}'));
          assert.ok(JSON.parse(saved).messages.some(m=>m.id===100&&m.brief_pending&&m.message===''));
        }
        if(!action){
          const html=await response.text();
          const core='data-chat-embedded="chat.js"';
          assert.ok(html.indexOf('data-main-feed-start')>0&&html.indexOf('data-main-feed-start')<html.indexOf(core));
          assert.ok(html.includes('data-chat-embedded="chat-startup-requests-v1.js"'));
          assert.ok(html.indexOf(core)<html.indexOf('<script data-chat-later-loader>'));
          assert.ok(html.lastIndexOf('/chat-youtube-v1.js?v=')>html.indexOf('<script data-chat-later-loader>'));
          assert.equal(html.split(core).length,2,'one local core in the original slot');
          for(const name of ['chat.css','agent-ui-v034.css'])assert.ok(html.includes('data-chat-style="'+name+'"'));
          const assets=[...html.matchAll(/<(?:script[^<>]+src|link rel="stylesheet"[^<>]* href)="([^"]+)"/g)]
            .map(m=>new URL(m[1].replaceAll('&amp;','&'),origin).pathname);
          assert.ok(assets.includes('/chat-coding-canvas-v1.js')&&assets.includes('/agent-orb.js'));
          assert.ok(!assets.includes('/chat-modules-v1.php'),'static modules work without a free PHP worker');
          assert.deepEqual(assets.filter((a,i)=>assets.indexOf(a)!==i),[],'no duplicate script or stylesheet tags');
        }
        await wait((action?621:705)-(Date.now()-at));
        return route.fulfill({response});
      }
      if(action==='send'){sent++;return route.fulfill({json:{ok:true,conversation_id:8,messages:[]}});}
      return route.continue();
    });
    try{
      await page.goto(origin+'/chat.php',{waitUntil:'commit'});
      await page.waitForFunction(()=>{
        const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87,box=document.querySelector('#chatInput');
        const visible=el=>{const r=el?.getBoundingClientRect();return r?.width>0&&r.height>0&&r.bottom>0&&r.top<innerHeight;};
        const row=document.querySelector('[data-chat-message-id="103"]');
        if(chat?.conversationId?.()===8&&chat.isReady()&&!chat.isRestoring()&&visible(row)&&row.textContent.includes('Connected message')
            &&visible(box)&&!box.readOnly&&!box.disabled){
          window.feedReadyAt??=Math.round(performance.now());return true;
        }
        return false;
      },null,{timeout:5500});
      const ms=await page.evaluate(()=>window.feedReadyAt);
      if(process.env.VP3_TRACE_TIMES)console.log(await page.evaluate(()=>performance.getEntriesByType('navigation').concat(performance.getEntriesByType('resource')).filter(n=>n.initiatorType==='fetch'||/\/(?:chat\.php|chat\.js|chat\.css|chat-header-ui\.css)/.test(n.name)).map(n=>[new URL(n.name).pathname,Math.round(n.startTime),Math.round(n.responseStart),Math.round(n.responseEnd)]).slice(0,15)));
      console.log(JSON.stringify({width,trial,ms,held,loads}));
      assert.equal(loads,1);
      assert.ok(ms<2000,'Main Feed and composer must be usable under two seconds');
      assert.ok(traces.length===2&&traces.every(trace=>/^[a-f0-9]{16}$/.test(trace)));
      await page.locator('#chatInput').fill('A local test message',{timeout:2500});
      await page.locator('#sendChatButton').click({timeout:2500});
      for(let i=0;i<40&&!sent;i++)await wait(50);
      assert.equal(sent,1,'Send dispatched before the optional assets returned');
      for(let i=0;i<30&&!briefs;i++)await wait(30);
      assert.equal(briefs,1,'exactly one independent verification');
      await page.locator('[data-history-finding="99"]').waitFor({state:'attached',timeout:2200});
      assert.equal(await page.locator('[data-chat-message-id="99"]').count(),0);
      if(width>820){
        await page.waitForFunction(()=>document.querySelectorAll('#sfOnlineRailV109 [data-chat-specialist]:not([hidden])').length>=28,null,{timeout:5000});
        const shown=await page.locator('#sfOnlineRailV109 [data-chat-specialist]:visible').evaluateAll(buttons=>buttons.map(b=>b.dataset.chatSpecialistType));
        assert.equal(catalog.filter(item=>shown.includes(item.id)).length,28,'all authorized specialists have visible launchers');
      }
      // The core diagnostics must work before optional media, the CSS and the first
      // server snapshot arrive. The owner and conversation do not change here.
      await page.waitForFunction(()=>!!window.VP3BundledDDD && !!window.VP3_COGNITIVE_PRESENTATION,null,{timeout:6800});
      await page.evaluate(()=>document.activeElement.blur());
      await page.keyboard.press('d');await page.keyboard.press('d');await page.keyboard.press('d');
      await page.locator('.ddd-viz').waitFor({timeout:5500});
      await page.waitForFunction(()=>VP3ChatConnectionDiagnosticsV1.snapshot().specialistRequest?.reason==='pending',null,{timeout:5000});
      await page.evaluate(()=>{
        window.dispatchEvent(new Event('vp3:chat-canvas-view-changed'));
        window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:-1}}));
      });
      assert.ok(await page.locator('.ddd-viz').isVisible());
      await page.locator('[data-initiative-debug-close]').click({timeout:3500});
      assert.equal(await page.locator('[data-history-finding="100"]').count(),1);
      assert.equal(await page.locator('[data-chat-message-id="100"]').count(),0);
      assert.match(await page.locator('[data-history-finding="100"]').innerText(),/Morning Brief/);
      // Both requests stay blocked until the browser itself finishes.
      await page.waitForLoadState('load',{timeout:12000});
      for(let i=0;i<60&&held.length<2;i++)await wait(50);
      assert.deepEqual([...held].sort(),['/chat-media-v86.css','/chat-youtube-v1.js']);
      assert.equal(await page.evaluate(()=>document.readyState),'complete');
      const loaded=await page.evaluate(()=>Math.round(performance.getEntriesByType('navigation')[0].loadEventEnd));
      assert.ok(loaded>0&&loaded<5000,'Browser load should finish within five seconds, even with pending verification');
      console.log(JSON.stringify({width,trial,loadEventEnd:loaded}));
      assert.deepEqual(blocked,[]);
      assert.ok(await page.evaluate(()=>!!window.VP3ChatSpecialists&&!!document.querySelector('.vp3-orb-root')
        &&!!document.querySelector('.chat-topbar-actions')&&!document.querySelector('#chatStartupProgress')),
        'the orb, specialist rail and header start before pending verification');
      assert.equal(await page.evaluate(()=>Number(window.STONEFELLOW_CHAT?.agentId)),7,'owner Main Feed identity');
      if(width>820){
        const profileButton=page.locator('.chat-topbar-actions #chatProfileButton');
        await profileButton.click({timeout:2400});
        await page.locator('#chatProfileDropdown').waitFor({state:'visible',timeout:2400});
        await profileButton.click({timeout:2400});
        console.log('PASS profile menu opens and closes, orb rendered and all 28 specialist launchers visible');
      }
      assert.equal(specialists,1,'one independent specialist batch after first paint');
      release();
      await page.waitForFunction(()=>typeof window.VP3_CHAT_YOUTUBE_V1?.command==='function',null,{timeout:6500});
      await page.locator('[data-chat-message-id="100"]').waitFor({state:'attached',timeout:9000});
      await page.locator('[data-chat-message-id="99"]').waitFor({state:'attached',timeout:9000});
      assert.equal(await page.locator('[data-history-finding="99"]').count(),0);
      assert.equal(await page.locator('[data-chat-message-id="99"]').count(),1);
      assert.match(await page.locator('[data-chat-message-id="99"]').innerText(),/no longer available/);
      assert.equal(await page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot().specialistRequest),null,'participant change clears the earlier timing');
      assert.doesNotMatch(await page.locator('#chatThread').innerText(),/PRIVATE_BRIEF|PRIVATE_MARKER|PRIVATE_EVENT|PRIVATE_COPY/);
      await page.waitForLoadState('domcontentloaded');
      for(const name of ['voice-lease-v122.js','chat-header-ui.css']){
        const copies=await page.evaluate(name=>[...document.querySelectorAll('link[rel="stylesheet"],script[src]')]
          .filter(n=>new URL(n.href||n.src).pathname.endsWith('/'+name)).length,name);
        assert.equal(copies,1,'one runtime copy of '+name);
      }
      assert.deepEqual(errors,[]);
    }catch(error){
      console.log(held,errors,loads,await page.evaluate(()=>[document.readyState,window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.(),
        [...document.querySelectorAll('[data-chat-message-id]')].map(n=>n.dataset.chatMessageId),document.body.innerText.slice(-280)]));
      throw error;
    }finally{
      release();
      await context.close();
      // Drain the previous trial's static file reads on the single-threaded
      // PHP development server before starting a new cold navigation.
      await fetch(origin+'/health.txt');
    }
  }
  // Check the real admin boundary and machine-readable record on disk.
  cpSync(path.join(repo,'admin'),path.join(site,'admin'),{recursive:true});
  const account=await browser.newContext();
  await account.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
  const debug=origin+'/admin/process-debug-v1.php';
  const denied=await account.request.get(debug,{maxRedirects:0});
  assert.notEqual(denied.status(),200,'non-admin cannot read process history');
  await account.request.get(origin+'/api/agent-chat-read-v1.php?action=PRIVATE_UNKNOWN&secret=PRIVATE_TOKEN');
  const file=path.join(site,'private/runtime-v125/processes/requests.jsonl');
  const log=readFileSync(file,'utf8');
  assert.doesNotMatch(log,/PRIVATE_|Existing Main Feed post|Connected message|csrf_token|PHPSESSID/);
  assert.ok(log.trim().split('\n').map(row=>JSON.parse(row)).some(row=>row.action==='load'&&row.status===200));
  execFileSync(php,['-r',`
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec("UPDATE users SET role='admin' WHERE id=1;
      INSERT INTO permissions VALUES ('admin.access');
      INSERT INTO role_permissions VALUES ('admin','admin.access'),('admin','account.access')");
  `,path.join(temp,'data.sqlite')]);
  const allowed=await account.request.get(debug);
  assert.equal(allowed.status(),200);
  const report=await allowed.text();
  assert.match(report,/id="processDebug"/);
  assert.match(report,/chat-v236.php/);
  assert.doesNotMatch(report,/PRIVATE_UNKNOWN|PRIVATE_TOKEN|Existing Main Feed post/);
  const processes=await account.newPage();
  await processes.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());
  await processes.setViewportSize({width:320,height:700});
  await processes.goto(debug,{waitUntil:'domcontentloaded'});
  assert.equal(await processes.locator('#admin-nav-overview .active').textContent(),'Cloud processes');
  await processes.locator('#processDebug input').fill('chat-v236.php');
  assert.ok(await processes.locator('#processDebug tbody tr:visible').count()>0);
  assert.ok(await processes.locator('#processDebug').evaluate(el=>el.scrollWidth<=el.clientWidth+1),'process rows fit a small phone');
  await processes.close();
  await account.close();
  console.log('PASS authenticated Chat and SQLite history, held CSS and media, DDD without a server snapshot, single load, Send, trace and server timing');
}finally{
  await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
