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
    $db->exec("DROP TABLE user_agents;
      CREATE TABLE user_agents (id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_key TEXT,display_name TEXT,
        agent_role TEXT,engine_key TEXT,instructions TEXT,is_default INTEGER,is_profile_agent INTEGER,
        is_active INTEGER,voice_enabled INTEGER,created_at TEXT,updated_at TEXT);
      INSERT INTO user_agents(id,owner_user_id,display_name,agent_role,is_active,is_default,is_profile_agent)
        VALUES(7,1,'Named owner agent','personal',1,1,0);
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
  page.on('framenavigated',frame=>{if(frame===page.mainFrame())navigations.push(new URL(frame.url()).search);});
  // The voice menu also requests these settings. A named default in that response must never navigate Chat.
  await page.route('**/api/user-agent-system-v236.php*',async route=>{
    await route.fulfill({json:{ok:true,state:{agents:[{id:7,is_active:1,is_default:1,display_name:'Named owner agent'}]}}});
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
  console.log('PASS Main Feed survives scoped list refresh, opens its owning agent and loads automatically on default entry');
} finally {
  await browser?.close();
  server?.kill();
  rmSync(temp, {recursive:true, force:true});
}
