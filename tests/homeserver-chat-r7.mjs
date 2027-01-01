// Check the real Chat boot sequence with both PHP status routes and a disconnected PC.
// This site is disposable. No owner login, device registration or remote connection is used.
import assert from 'node:assert/strict';
import {execFileSync, spawn} from 'node:child_process';
import {mkdtempSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
import {prepareMainFeedSite} from './fixtures/main-feed-site-v1.mjs';
import {localPort} from './fixtures/phone-site-v1.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const repo=fileURLToPath(new URL('../',import.meta.url));
const php=process.env.VP3_PHP_BINARY || 'php';
const temp=mkdtempSync(path.join(tmpdir(),'vp3-contact-chat-'));
const site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
const sql=statement=>execFileSync(php,['-r',`
  $db=new PDO("sqlite:".$argv[1]); $db->exec($argv[2]);
`,path.join(temp,'data.sqlite'),statement],{cwd:repo});
let server, browser;
try {
  const owner=prepareMainFeedSite(repo,site,sessions,php,temp);
  sql(`CREATE TABLE homeserver_connections(user_id INTEGER PRIMARY KEY,device_id TEXT,status TEXT,
    homeserver_token_enc TEXT,relay_token_enc TEXT,installed_version TEXT,last_seen_at TEXT);
    CREATE TABLE homeserver_https_sessions(user_id INTEGER PRIMARY KEY,device_id TEXT,status TEXT,
      installed_version TEXT,capabilities_json TEXT,last_seen_at TEXT);
    INSERT INTO homeserver_connections VALUES(1,'LOCAL_FIXTURE','paired','PRIVATE_FIXTURE',NULL,'2.4',CURRENT_TIMESTAMP);
    INSERT INTO homeserver_https_sessions VALUES(1,'LOCAL_FIXTURE','active','2.4','{}',CURRENT_TIMESTAMP);`);
  const port=await localPort(),origin='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site],{stdio:'ignore'});
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  const context=await browser.newContext({viewport:{width:1280,height:900},serviceWorkers:'block'});
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
  const page=await context.newPage();
  page.setDefaultTimeout(15000);
  const passive=[],unexpected=[],errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',route=>{
    const req=route.request(),url=new URL(req.url());
    if(url.origin!==origin)return route.abort();
    if(url.pathname==='/api/homeserver-health-r7.php'){
      // Emulate only the PC heartbeat in the isolated fixture. Even a current
      // heartbeat cannot override an account revocation or a different PC.
      sql('UPDATE homeserver_https_sessions SET last_seen_at=CURRENT_TIMESTAMP');
      passive.push([req.method(),req.headers()['x-vp3-health-owner']]);
    }else if(/^\/api\/(homeserver-(status|connection-v1200|phone-r7)|phone-diagnostics-r7)\.php$/.test(url.pathname)){
      unexpected.push(url.pathname);
      return route.abort();
    }
    return route.continue();
  });
  const chip=page.locator('#vp3HomeServerStatus');
  const availability=page.locator('#vp3HomeServerAvailability');
  const ddd=async()=>{
    const result=await context.request.post(origin+'/api/ddd-connections-v1.php',{
      form:{owner:'1',csrf_token:owner.csrf,action:'status'}});
    assert.equal(result.status(),200);
    const json=await result.json();
    assert.equal(json.owner,1);
    assert.doesNotMatch(JSON.stringify(json),/LOCAL_FIXTURE|PRIVATE_FIXTURE/);
    return json.home;
  };
  await page.goto(origin+'/chat.php',{waitUntil:'domcontentloaded'});
  await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady?.());
  await page.waitForFunction(()=>document.getElementById('vp3HomeServerStatus').dataset.state==='connected');
  assert.deepEqual(passive,[['GET','1']]);
  assert.equal((await ddd()).connected,true);
  const check=async button=>{
    const response=page.waitForResponse(r=>r.url()===origin+'/api/homeserver-health-r7.php');
    await button.click();
    const res=await response;
    assert.equal(res.status(),200);
    await page.waitForFunction(()=>!document.getElementById('vp3HealthRefresh').disabled);
    return (await res.json()).status;
  };
  assert.equal((await check(chip)).connected,true);
  await page.locator('#vp3HealthTitle').waitFor({state:'visible'});
  assert.equal(await availability.innerText(),'Connected');
  const localLink=page.locator('#vp3HomeServerModal a[href$="/assets/phone-check-r7.html"]');
  assert.equal(await localLink.getAttribute('href'),'http://127.0.0.1:4377/assets/phone-check-r7.html');
  assert.match(await localLink.getAttribute('rel'),/noopener/);
  // Leave the recent session in place. Its heartbeat must not override another device or a revocation.
  for(const [change,saved] of [["device_id='OTHER_FIXTURE'",true],["device_id='LOCAL_FIXTURE',status='revoked'",false]]){
    sql('UPDATE homeserver_connections SET '+change+' WHERE user_id=1');
    const status=await check(page.locator('#vp3HealthRefresh'));
    assert.equal(status.paired,saved);
    assert.equal(status.connected,false);
    const home=await ddd();
    assert.equal(home.connected,false);
    assert.equal(home.saved,saved);
    await page.waitForFunction(saved=>document.querySelector('#vp3HomeServerSaved').textContent===(saved?'Saved':'Not active'),saved);
    assert.notEqual(await availability.innerText(),'Connected');
  }
  assert.deepEqual(unexpected,[]);
  assert.deepEqual(errors,[]);
  console.log('PASS authenticated Chat, single startup status, DDD agreement, mismatched device, revocation and passive local guide');
} finally {
  await browser?.close();
  server?.kill();
  rmSync(temp,{recursive:true,force:true});
}
