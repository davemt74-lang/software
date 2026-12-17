import assert from 'node:assert/strict';
import {spawn, execFileSync} from 'node:child_process';
import {mkdtempSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {chromium} from 'playwright';
import {localPort, preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const repo = fileURLToPath(new URL('../', import.meta.url));
const temp = mkdtempSync(path.join(tmpdir(), 'vp3-main-feed-'));
const site = path.join(temp, 'web');
const sessions = path.join(temp, 'sessions');
const php = process.env.VP3_PHP_BINARY || 'php';
let browser, server;
try {
  const [owner] = preparePhoneSite(repo, site, sessions, php);
  execFileSync(php, ['-r', `
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec(file_get_contents($argv[2]));
    require 'includes/agent-chat-read-v1.php';
    vp3_chat_read_ensure_schema_v1($db);
    $db->exec("ALTER TABLE knowledge_items ADD COLUMN knowledge_scope TEXT;
      INSERT INTO permissions VALUES ('personal_knowledge.access');
      INSERT INTO role_permissions VALUES ('fan','personal_knowledge.access');
      DROP TABLE user_agents;
      CREATE TABLE user_agents (id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_key TEXT,display_name TEXT,
        agent_role TEXT,engine_key TEXT,instructions TEXT,is_default INTEGER,is_profile_agent INTEGER,
        is_active INTEGER,voice_enabled INTEGER,created_at TEXT,updated_at TEXT);
      INSERT INTO user_agents(id,owner_user_id,display_name,agent_role,is_active,is_default,is_profile_agent)
        VALUES(7,1,'Longfellow','personal',1,1,0);
      UPDATE chat_conversations SET user_agent_id=7 WHERE id=8;
      INSERT INTO chat_messages(id,conversation_id,role,message) VALUES (100,8,'assistant','Existing Main Feed post'),
        (101,9,'assistant','Separate system conversation'),(102,8,'assistant','An incoming call'),(103,8,'user','Connected message');
      INSERT INTO vp3_phone_devices_v1(id,owner_user_id,token_hash,device_name,device_role,device_status,generation,location_state,created_at,expires_at,last_seen_at)
        VALUES ('fixture',1,'fake','Phone','owner','approved',1,'off',1,4102444800,1);
      INSERT INTO vp3_paired_phone_threads_v1(device_id,owner_user_id,agent_id,conversation_id) VALUES ('fixture',1,0,9);
      INSERT INTO vp3_paired_phone_turns_v1(device_id,request_id,owner_user_id,agent_id,conversation_id,user_message_id,message,state,attempted_at,origin_agent_id,origin_conversation_id)
        VALUES ('fixture','one',1,7,8,103,'Connected message','waiting',1,0,9)");
    $db->prepare('UPDATE chat_messages SET context_json=? WHERE id=102')
      ->execute([json_encode(['phone_v1'=>['kind'=>'call','call_id'=>str_repeat('a',32),'operator_signal'=>['kind'=>'incoming']]])]);
  `, path.join(temp, 'data.sqlite'), path.join(repo, 'tests/fixtures/phone-camera-chat-shell.sql')]);
  const port = await localPort();
  const origin = 'http://127.0.0.1:' + port;
  server = spawn(php, ['-d','session.save_path=' + sessions,'-d','display_errors=0','-S','127.0.0.1:' + port,'-t',site], {stdio:'ignore'});
  browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  const context = await browser.newContext();
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
  const page = await context.newPage();
  const countChats=()=>Number(execFileSync(php,['-r',
    '$db=new PDO("sqlite:".$argv[1]);echo $db->query("SELECT COUNT(*) FROM chat_conversations WHERE user_id=1")->fetchColumn();',
    path.join(temp,'data.sqlite')],{encoding:'utf8'}));
  let creations=0;
  page.on('request',request=>{if(request.postData()?.includes('"action":"new"'))creations++;});
  const initial=await context.request.get(origin+'/chat.php');
  const html=await initial.text();
  assert.match(html,/data-conversation-row="8" data-main-feed/);
  assert.doesNotMatch(html,/data-conversation-row="9"|vp3-phone-sidebar-button/);
  assert.equal(countChats(),2);
  await page.goto(origin + '/chat.php?agent=system&conversation_id=9', {waitUntil:'domcontentloaded'});
  await page.getByText('Separate system conversation', {exact:true}).first().waitFor();
  // The normal phone activity bridge requests a fresh scoped sidebar listing.
  const refreshed = page.waitForResponse(response => response.request().postData()?.includes('"action":"list"') && response.ok());
  await page.evaluate(() => window.dispatchEvent(new CustomEvent('vp3:personal-phone-activity', {detail:{owner_id:1}})));
  await refreshed;
  const feed = page.locator('#chatHistory [data-main-feed] .chat-history-item');
  await page.waitForFunction(() => document.querySelector('#chatHistory [data-main-feed] small')?.textContent === '');
  assert.equal(await feed.count(), 1);
  await feed.getByText('Calls 1',{exact:true}).waitFor({timeout:15000});
  const badges=feed.locator('[data-count-kind]');
  assert.deepEqual(await badges.allTextContents(),['Calls 1','Updates 1','Phone 1']);
  assert.equal(await page.locator('[data-conversation-row="9"] [data-count-kind="phone_count"]').count(),0);
  assert.equal(await page.locator('#chatSidebar [data-phone-workspace-toggle]').count(),0);
  for(const width of [1280,390,320]){
    await page.setViewportSize({width,height:850});
    const row=await feed.evaluate(b=>{
      const parts=[b.firstElementChild,...b.querySelectorAll('[data-count-kind]')];
      return parts.map(n=>[n.getBoundingClientRect().top+n.offsetHeight/2,n.clientWidth,n.scrollWidth,b.clientWidth,b.scrollWidth]);
    });
    assert.ok(row.every(([middle,inside,content,total,scroll])=>Math.abs(middle-row[0][0])<2&&inside>=content&&total>=scroll),
      'Main Feed and all three badges fit one row at '+width+': '+JSON.stringify(row));
  }
  await page.setViewportSize({width:1280,height:850});
  await feed.click();
  await page.getByText('Existing Main Feed post', {exact:true}).first().waitFor();
  assert.equal(new URL(page.url()).searchParams.get('agent'), '7');
  assert.equal(await page.evaluate(() => window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()), 8);
  await page.goto(origin + '/chat.php', {waitUntil:'domcontentloaded'});
  await page.getByText('Existing Main Feed post', {exact:true}).first().waitFor();
  assert.equal(await page.locator('#chatHistory [data-conversation-row="9"]').count(),0);
  assert.equal(await page.locator('#newChatButton.active').count(),0);
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.ensureConversation(true)),8);
  assert.equal(creations,0);
  assert.equal(countChats(),2);
  await page.locator('#newChatButton').click();
  await page.locator('#chatHistory [data-conversation-row="11"]').waitFor({timeout:15000});
  assert.equal(creations,1);
  assert.equal(countChats(),3);
  page.once('dialog',dialog=>dialog.accept());
  await page.locator('[data-delete-conversation="11"]').click();
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()===8,null,{timeout:15000});
  assert.equal(countChats(),2);
  assert.equal(creations,1);
  execFileSync(php, ['-r', `
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec("UPDATE chat_conversations SET user_agent_id=NULL WHERE id=8");
  `, path.join(temp, 'data.sqlite')]);
  await page.goto(origin + '/chat.php', {waitUntil:'domcontentloaded'});
  await page.getByText('Existing Main Feed post', {exact:true}).first().waitFor();
  assert.equal(await page.evaluate(() => window.STONEFELLOW_CHAT.agentId), 0);
  // A returning user can have a system-owned feed and a different default agent.
  // Include the already-dismissed preference that used to enable a second navigation.
  execFileSync(php,['-r',`
    $db=new PDO('sqlite:'.$argv[1]);
    require 'includes/main-feed-v1.php';
    vp3_main_feed_install_v1($db);
    $db->exec("INSERT OR REPLACE INTO agent_main_feeds_v1 VALUES(1,8);
      DROP TABLE user_agent_preferences;
      CREATE TABLE user_agent_preferences(user_id INTEGER PRIMARY KEY,onboarding_dismissed INTEGER,created_at TEXT,updated_at TEXT);
      INSERT INTO user_agent_preferences(user_id,onboarding_dismissed) VALUES(1,1);
      UPDATE chat_conversations SET user_agent_id=7,title='New chat' WHERE id=9;
      UPDATE chat_messages SET message='Top of mind reminder' WHERE id=101");
  `, path.join(temp,'data.sqlite')]);
  const navigations=[];
  let failCreate = true, listRequests = 0, listFailure = 0;
  const shortcut = page.getByRole('group',{name:'Saved Canvas apps'}).getByRole('button',{name:'Workshop checklist'});
  await page.route('**/api/coding-canvas-v1.php',route=>{
    if(route.request().postDataJSON().action !== 'list')return route.fulfill({json:{ok:true,job:null}});
    listRequests++;
    if (listFailure) {
      const status=listFailure;
      listFailure=0;
      return route.fulfill({status,json:{ok:false}});
    }
    return route.fulfill({json:{ok:true,owner_id:1,command_catalog:[],canvases:[
      {id:'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',agent_id:7,conversation_id:9,title:'Workshop checklist',active_revision:1}
    ]}});
  });
  await page.route('**/api/chat-v236.php*',route=>{
    if(failCreate && route.request().postDataJSON().action==='new'){
      failCreate=false;
      return route.fulfill({status:503,json:{ok:false,error:'Service unavailable.'}});
    }
    return route.continue();
  });
  page.on('framenavigated',frame=>{if(frame===page.mainFrame())navigations.push(new URL(frame.url()).search);});
  // The voice menu also requests these settings. A named default in that response must never navigate Chat.
  await page.route('**/api/user-agent-system-v236.php*',async route=>{
    await route.fulfill({json:{ok:true,state:{agents:[{id:7,is_active:1,is_default:1,display_name:'Longfellow'}]}}});
  });
  await page.addInitScript(()=>{
    localStorage.setItem('vp3:chat:active:1:0',JSON.stringify({id:9,at:Date.now()}));
    window.readySignals=0;
    window.addEventListener('vp3:chat-context-ready',()=>window.readySignals++);
  });
  await page.goto(origin+'/chat.php',{waitUntil:'domcontentloaded'});
  await page.getByText('Existing Main Feed post',{exact:true}).first().waitFor();
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady() && !window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring());
  assert.equal(await page.evaluate(()=>window.readySignals),1,'only one startup completion');
  assert.deepEqual(navigations,[''],'the preferred agent must never redirect away from a saved Main Feed');
  assert.equal(await page.locator('#chatHistory [data-conversation-row="9"]').count(),0);
  await page.evaluate(()=>document.getElementById('newChatButton').click());
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),8);
  assert.equal(countChats(),2);
  assert.equal(creations,1,'only the earlier real + click created a chat');
  await page.goto(origin+'/chat.php?agent=7&conversation_id=9',{waitUntil:'domcontentloaded'});
  await page.getByText('Top of mind reminder',{exact:true}).first().waitFor();
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),9);
  assert.equal(countChats(),2,'the existing named-agent chat is preserved');
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:agent-preferences',
    {detail:{ownerKey:'1',agent:{id:20,name:'Unrelated default'}}})));
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_AGENT_IDENTITY_V236.displayName),'Longfellow',
    'Opening a specific named agent keeps its own identity');
  await page.goto(origin+'/chat.php',{waitUntil:'domcontentloaded'});
  const feedPost = page.locator('.message.assistant').filter({hasText:'Existing Main Feed post'}).first();
  await feedPost.waitFor();
  await shortcut.waitFor({timeout:7000});
  const feedLabel=await feedPost.locator('.message-role').evaluate(el=>el.firstChild.nodeValue);
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_CHAT.agentId),0);
  const readAgent = () => page.evaluate(async () => {
    const {endpoint,csrf}=window.STONEFELLOW_CHAT;
    const result=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'list',csrf_token:csrf})});
    const {agent_id,agent_name}=await result.json();
    return [agent_id,agent_name];
  });
  assert.deepEqual(await readAgent(), [0,'Longfellow'],'A system Main Feed retains its original id with the personal display name');
  await page.locator('#newChatButton').click();
  await page.locator('#chatInput').fill('hello');
  const notice=page.locator('[data-chat-turn-notice]');
  await notice.waitFor({timeout:5000});
  assert.equal(await shortcut.isVisible(),true,'A failed + never strips already verified account shortcuts');
  assert.match(await notice.textContent(),/HTTP 503/);
  assert.equal(feedLabel,'Longfellow');
  assert.equal(await notice.locator('.message-role').textContent(),'Longfellow');
  assert.equal(await notice.locator('.message-avatar').textContent(),'L');
  await shortcut.waitFor({timeout:4000});
  assert.equal(await page.locator('#chatInput').inputValue(),'hello');
  assert.equal(countChats(),2);
  assert.equal(creations,2);
  await page.locator('#newChatButton').click();
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()>9);
  await shortcut.waitFor({timeout:4000});
  assert.equal(await page.locator('#chatInput').inputValue(),'hello');
  assert.equal(creations,3);
  assert.equal(countChats(),3);
  await page.locator('#chatHistory [data-main-feed] .chat-history-item').click();
  await feedPost.waitFor();
  await shortcut.waitFor({timeout:4000});
  const changeName = (ownerKey,name) => page.evaluate(({ownerKey,name})=>{
    window.dispatchEvent(new CustomEvent('vp3:agent-preferences',{detail:{ownerKey,agent:{id:7,name}}}));
  },{ownerKey,name});
  const nameText = () => feedPost.locator('.message-role').evaluate(n=>n.firstChild.nodeValue);
  await changeName('2','Other account');
  assert.equal(await nameText(),'Longfellow');
  await changeName('1','Renamed <b>agent</b>');
  assert.equal(await nameText(),'Renamed <b>agent</b>');
  assert.equal(await feedPost.locator('.message-role b').count(),0);
  assert.equal(await page.evaluate(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()),8);
  assert.equal(await shortcut.isVisible(),true);

  // Clear on lost access. A temporary list failure can then recover without a new chat.
  const refresh = () => page.evaluate(()=>window.dispatchEvent(new Event('vp3:canvas-list-updated')));
  listFailure=403;
  await refresh();
  await shortcut.waitFor({state:'detached',timeout:4000});
  const prior=listRequests;
  listFailure=503;
  await refresh();
  await shortcut.waitFor({timeout:5500});
  assert.ok(listRequests>=prior+2);
  assert.equal(creations,3);

  await page.unroute('**/api/user-agent-system-v236.php*');
  execFileSync(php,['-r',`
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec("UPDATE user_agents SET is_active=0 WHERE id=7;
      INSERT INTO user_agents (id,owner_user_id,display_name,agent_role,is_default,is_active,is_profile_agent)
      VALUES(12,2,'Unrelated account','personal',1,1,0),(13,1,'Public only','profile',0,1,1)");
  `,path.join(temp,'data.sqlite')]);
  await page.goto(origin+'/chat.php',{waitUntil:'domcontentloaded'});
  await feedPost.waitFor();
  assert.equal(await nameText(),'ob1');
  assert.equal(await feedPost.locator('.message-avatar').textContent(),'O');
  assert.deepEqual(await readAgent(),[0,'ob1']);
  assert.equal(countChats(),3);
  // Block the optional second read. Actual PHP must return no stored content
  // before verification, even with an unread finding between ordinary posts.
  execFileSync(php,['-r',`
    $db=new PDO('sqlite:'.$argv[1]);
    $q=$db->prepare("INSERT INTO chat_messages(id,conversation_id,role,message,context_json) VALUES (?,?,'assistant',?,?)");
    $context=json_encode(['source'=>'agent_initiative','initiative_output'=>['type'=>'initiative_coordination','private'=>'PRIVATE_CARD_BODY']]);
    $q->execute([210,8,'PRIVATE_CARD_TEXT',$context]);
    $q->execute([211,8,'Newest ordinary post','{}']);
    $q->execute([212,9,'PRIVATE_OTHER_CHAT',$context]);
  `,path.join(temp,'data.sqlite')]);
  let release,requests=0;
  const waiting=new Promise(resolve=>release=resolve);
  const findingRead=r=>r.request().postData()?.includes('"action":"history_findings"');
  await page.route('**/api/chat-v236.php*',async route=>{
    const body=route.request().postDataJSON();
    if(body.action==='send'&&body.message==='Can I send while history is checking?'){
      assert.equal(body.conversation_id,8);
      return route.fulfill({json:{ok:true,conversation_id:8,answer:'Yes, Chat is ready.',user_message_id:220,assistant_message_id:221}});
    }
    if(body.action!=='history_findings')return route.fallback();
    if(++requests===1){
      assert.deepEqual(body.message_ids,[210]);
      await waiting;
      return route.fulfill({status:503,json:{ok:false}});
    }
    return route.continue();
  });
  const first=page.waitForResponse(r=>r.request().postData()?.includes('"action":"load"')&&r.ok());
  const started=page.waitForRequest(r=>r.postData()?.includes('"action":"history_findings"'));
  await page.goto(origin+'/chat.php',{waitUntil:'domcontentloaded'});
  const response=await first;
  assert.doesNotMatch(await response.text(),/PRIVATE_CARD/);
  await started;
  await page.getByText('Newest ordinary post',{exact:true}).first().waitFor();
  await shortcut.waitFor();
  assert.equal(await page.evaluate(()=>STONEFELLOW_CHAT_CONTINUITY_V87.isReady()),true);
  const slot=page.locator('[data-history-finding="210"]');
  assert.equal(await slot.count(),1);
  assert.equal(await page.locator('[data-chat-message-id="210"]').count(),0);
  await page.locator('#chatInput').fill('Can I send while history is checking?');
  await page.locator('#chatInput').press('Enter');
  await page.getByText('Yes, Chat is ready.',{exact:true}).first().waitFor({timeout:8000});
  assert.equal(await slot.count(),1);
  const startup=await page.evaluate(()=>window.VP3ChatStartupRequestsV1.snapshot());
  assert.ok(startup.scheduled>0&&startup.peak<=3);
  await page.locator('#chatInput').fill('draft while checking');
  release();
  const checked=page.waitForResponse(r=>findingRead(r)&&r.ok());
  await slot.getByRole('button',{name:'Retry'}).click();
  const result=await (await checked).json();
  assert.deepEqual(result.messages.map(row=>Number(row.id)),[210]);
  assert.doesNotMatch(JSON.stringify(result),/PRIVATE_/);
  await page.locator('[data-chat-message-id="210"]').waitFor();
  assert.equal(await slot.count(),0);
  assert.equal(await page.locator('#chatInput').inputValue(),'draft while checking');
  assert.deepEqual(await page.locator('.message[data-chat-message-id]').evaluateAll(nodes=>
    nodes.map(n=>Number(n.dataset.chatMessageId)).filter(id=>id>=210&&id<220)),[210,211]);
  const foreign=await page.evaluate(async()=>{
    const {endpoint,csrf}=STONEFELLOW_CHAT;
    const response=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({action:'history_findings',conversation_id:8,message_ids:[212],csrf_token:csrf})});
    return (await response.json()).messages;
  });
  assert.deepEqual(foreign,[]);
  assert.equal(countChats(),3);
  // Exercise admission separately from the full page. No background fetch
  // should be sent before first paint or after its caller has aborted.
  const traffic=await context.newPage();
  await traffic.route(origin+'/traffic-test',r=>r.fulfill({contentType:'text/html',
    body:'<script>window.STONEFELLOW_CHAT={mainFeedConversationId:8,userId:1,agentId:0,workingAttentionBinding:"fixture"};'+
      'window.started=[];window.finish=[];window.fetch=url=>{started.push(url);return new Promise(r=>finish.push(r))};</script>'+
      '<script src="/chat-startup-requests-v1.js"></script>'}));
  await traffic.goto(origin+'/traffic-test');
  await traffic.evaluate(()=>{
    const aborted=new AbortController();
    for(let i=0;i<7;i++){
      fetch('/api/knowledge-scopes-v162.php?n='+i,{signal:i===1?aborted.signal:undefined}).catch(()=>{});
    }
    aborted.abort();
    for(const action of ['load','send'])void fetch('/api/chat-v236.php',{method:'POST',body:JSON.stringify({action})});
    void fetch('/api/chat-notifications-brain-v240.php?action=attention');
    void fetch('/api/agent-phone-shell-v1.php',{method:'POST',body:JSON.stringify({action:'activity'})});
    void fetch('/api/agent-task-controls-v1.php',{method:'POST',body:JSON.stringify({action:'replace'})});
  });
  assert.equal(await traffic.evaluate(()=>started.length),5);
  await traffic.evaluate(()=>dispatchEvent(new Event('vp3:chat-context-ready')));
  await traffic.waitForFunction(()=>started.length===8);
  assert.equal(await traffic.evaluate(()=>VP3ChatStartupRequestsV1.snapshot().queued),3);
  await traffic.evaluate(()=>finish[5]());
  await traffic.waitForFunction(()=>started.length===9);
  assert.deepEqual(await traffic.evaluate(()=>started.slice(5).map(x=>x.split('=')[1])),['0','2','3','4']);
  await traffic.evaluate(()=>dispatchEvent(new Event('pagehide')));
  assert.equal(await traffic.evaluate(()=>VP3ChatStartupRequestsV1.snapshot().queued),0);
  await traffic.close();
  console.log('PASS ordinary messages and Canvas ready during delayed proof, no unverified text or premature read receipt, scoped retry in order');
  console.log('PASS owner name, ob1 fallback, in-place rename, failed +, kept draft and shortcut recovery');
  console.log('PASS Main Feed survives scoped list refresh, opens its owning agent and loads automatically on default entry');
} finally {
  await browser?.close();
  server?.kill();
  rmSync(temp, {recursive:true, force:true});
}
