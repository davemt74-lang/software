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
    $db->exec("DROP TABLE user_agents;
      CREATE TABLE user_agents (id INTEGER PRIMARY KEY,owner_user_id INTEGER,agent_key TEXT,display_name TEXT,
        agent_role TEXT,engine_key TEXT,instructions TEXT,is_default INTEGER,is_profile_agent INTEGER,
        is_active INTEGER,voice_enabled INTEGER,created_at TEXT,updated_at TEXT);
      INSERT INTO user_agents(id,owner_user_id,display_name,agent_role,is_active,is_default,is_profile_agent)
        VALUES(7,1,'Named owner agent','personal',1,1,0);
      UPDATE chat_conversations SET user_agent_id=7 WHERE id=8;
      INSERT INTO chat_messages(id,conversation_id,role,message) VALUES (100,8,'assistant','Existing Main Feed post'),
        (101,9,'assistant','Separate system conversation')");
  `, path.join(temp, 'data.sqlite'), path.join(repo, 'tests/fixtures/phone-camera-chat-shell.sql')]);
  const port = await localPort();
  const origin = 'http://127.0.0.1:' + port;
  server = spawn(php, ['-d','session.save_path=' + sessions,'-d','display_errors=0','-S','127.0.0.1:' + port,'-t',site], {stdio:'ignore'});
  browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  const context = await browser.newContext();
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
  const page = await context.newPage();
  await page.goto(origin + '/chat.php?agent=system&conversation_id=9', {waitUntil:'domcontentloaded'});
  await page.getByText('Separate system conversation', {exact:true}).first().waitFor();
  // The normal phone activity bridge requests a fresh scoped sidebar listing.
  const refreshed = page.waitForResponse(response => response.request().postData()?.includes('"action":"list"') && response.ok());
  await page.evaluate(() => window.dispatchEvent(new CustomEvent('vp3:personal-phone-activity', {detail:{owner_id:1}})));
  await refreshed;
  const feed = page.locator('#chatHistory [data-main-feed] .chat-history-item');
  await page.waitForFunction(() => document.querySelector('#chatHistory [data-main-feed] small')?.textContent === '');
  assert.equal(await feed.count(), 1);
  await feed.click();
  await page.getByText('Existing Main Feed post', {exact:true}).first().waitFor();
  assert.equal(new URL(page.url()).searchParams.get('agent'), '7');
  assert.equal(await page.evaluate(() => window.STONEFELLOW_CHAT_CONTINUITY_V87.conversationId()), 8);
  await page.goto(origin + '/chat.php', {waitUntil:'domcontentloaded'});
  await page.getByText('Existing Main Feed post', {exact:true}).first().waitFor();
  execFileSync(php, ['-r', `
    $db=new PDO('sqlite:'.$argv[1]);
    $db->exec("UPDATE chat_conversations SET user_agent_id=NULL WHERE id=8");
  `, path.join(temp, 'data.sqlite')]);
  await page.goto(origin + '/chat.php', {waitUntil:'domcontentloaded'});
  await page.getByText('Existing Main Feed post', {exact:true}).first().waitFor();
  assert.equal(await page.evaluate(() => window.STONEFELLOW_CHAT.agentId), 0);
  console.log('PASS Main Feed survives scoped list refresh, opens its owning agent and loads automatically on default entry');
} finally {
  await browser?.close();
  server?.kill();
  rmSync(temp, {recursive:true, force:true});
}
