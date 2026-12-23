import {strict as assert} from 'node:assert';
import {spawn} from 'node:child_process';
import {existsSync,readFileSync,writeFileSync,mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as sleep} from 'node:timers/promises';
import {chromium} from 'playwright';
import {prepareMainFeedSite} from './fixtures/main-feed-site-v1.mjs';
import {localPort} from './fixtures/phone-site-v1.mjs';

// Stall an authenticated receipt and a pre-lookup music poll on separate
// processes with one session. The instrumentation only exists in our copy.
const tmp=mkdtempSync(join(tmpdir(),'chat-reload-')),site=join(tmp,'site'),sessions=join(tmp,'sessions');
const php=process.env.VP3_PHP_BINARY||'php',servers=[];
const hold=Math.max(8,Math.min(90,Number(process.env.VP3_HOLD_SECONDS||8)));
let browser,logs='',writerLog='';
async function serve(){
  const port=await localPort(),origin='http://127.0.0.1:'+port;
  const server=spawn(php,['-d','session.save_path='+sessions,'-d','opcache.enable_cli=1','-d','opcache.file_update_protection=0',
    '-d','opcache.memory_consumption=256','-d','opcache.optimization_level=0','-S','127.0.0.1:'+port,'-t',site],
    {stdio:['ignore','ignore','pipe'],env:{...process.env,VP3_TEST_HOLD:String(hold)}});
  servers.push(server);
  server.stderr.on('data',chunk=>{if(server===servers[0])writerLog=(writerLog+chunk).slice(-1200);logs=(logs+chunk).slice(-1300);});
  for(let i=0;i<80;i++){
    if(await fetch(origin+'/health.txt').then(r=>r.ok,()=>false))return origin;
    await sleep(25);
  }
  throw Error(logs);
}
try{
  const user=prepareMainFeedSite(process.cwd(),site,sessions,php,tmp);
  // Trigger the real task-maintenance hook on a regular page. No slow task
  // may execute while that page owns the session, including on Profile.
  const closure=join(site,'includes/agent-task-outcome-closure-v314.php');
  const before=readFileSync(closure,'utf8');
  const fixtureClosure=before.replace("if(!table_exists('agent_proactive_events')||!table_exists('agent_memory_items'))return;",
    "if(!isset($_SERVER['HTTP_X_TEST_TASKS']))return;")
    .replace('    $summary=',"    file_put_contents(dirname(__DIR__).'/closure',(string)session_status()); $summary=");
  assert.notEqual(before,fixtureClosure);
  writeFileSync(closure,fixtureClosure);
  writeFileSync(join(site,'profile-v900.php'),`<?php require __DIR__.'/includes/bootstrap.php';
    if (!isset($_SESSION['user_id'])){http_response_code(403);exit;}
    $GLOBALS['STONEFELLOW_BACKGROUND_DRAIN_V125']=true;echo 'ready';`);
  const read=join(site,'includes/agent-chat-read-v1.php');
  const original=readFileSync(read,'utf8');
  const fixture=original.replace(/(function vp3_chat_read_acknowledge_v1[^\n]+\s*\{)/,`$1
    if(isset($_SERVER['HTTP_X_TEST_HOLD'])){
        file_put_contents(dirname(__DIR__).'/started',(string)session_status());
        sleep((int)getenv('VP3_TEST_HOLD'));
    }`);
  assert.notEqual(fixture,original);
  writeFileSync(read,fixture);
  const auth=join(site,'includes/auth.php'),code=readFileSync(auth,'utf8');
  const stalled=code.replace('    $pdo = db();',`    if(isset($_SERVER['HTTP_X_TEST_POLL'])&&!file_exists(dirname(__DIR__).'/poll')){
        file_put_contents(dirname(__DIR__).'/poll',(string)session_status());
        sleep((int)getenv('VP3_TEST_HOLD'));
    }
    if(isset($_SERVER['HTTP_X_TEST_PHONE'])&&!file_exists(dirname(__DIR__).'/phone-poll')){
        file_put_contents(dirname(__DIR__).'/phone-poll',(string)session_status());
        sleep((int)getenv('VP3_TEST_HOLD'));
    }
    $pdo = db();`);
  assert.notEqual(stalled,code);
  writeFileSync(auth,stalled);
  const writer=await serve(),shell=await serve(),music=await serve(),phone=await serve();
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const profile=await fetch(writer+'/profile-v900.php',{method:'POST',headers:{cookie:'PHPSESSID='+user.session,'X-Test-Tasks':'1'}});
  assert.equal(await profile.text(),'ready');
  for(let i=0;i<200&&!existsSync(join(site,'closure'));i++)await sleep(25);
  assert.equal(readFileSync(join(site,'closure'),'utf8'),'1','task outcomes must run outside the session');
  const write=fetch(writer+'/api/agent-chat-read-v1.php',{method:'POST',
    headers:{cookie:'PHPSESSID='+user.session,'content-type':'application/json','X-Test-Hold':'1','X-VP3-Working-Attention':user.binding},
    body:JSON.stringify({action:'acknowledge',csrf_token:user.csrf,agent_id:7,conversation_id:8,message_ids:[102]})})
    .then(async response=>[response.status,await response.text()]).catch(error=>[0,String(error)]);
  for(let i=0;i<200&&!existsSync(join(site,'started'));i++)await sleep(25);
  if(!existsSync(join(site,'started')))throw Error(JSON.stringify(await write)+logs);
  const held=readFileSync(join(site,'started'),'utf8')==='2';
  const poll=fetch(music+'/api/player-library-v76.php',{method:'POST',
    headers:{cookie:'PHPSESSID='+user.session,'content-type':'application/json','X-Test-Poll':'1'},
    body:JSON.stringify({action:'recent_history',csrf_token:user.csrf})});
  for(let i=0;i<200&&!existsSync(join(site,'poll'));i++)await sleep(25);
  assert.equal(readFileSync(join(site,'poll'),'utf8'),'1','music poll holds the session during account lookup');
  const binding=fetch(phone+'/api/agent-phone-shell-v1.php',{method:'POST',
    headers:{cookie:'PHPSESSID='+user.session,'content-type':'application/json','X-Test-Phone':'1','X-VP3-Working-Attention':user.binding},
    body:JSON.stringify({action:'phone_context',csrf_token:'invalid',agent_id:7,create:true})});
  for(let i=0;i<200&&!existsSync(join(site,'phone-poll'));i++)await sleep(25);
  assert.equal(readFileSync(join(site,'phone-poll'),'utf8'),'1','phone context holds the session during account lookup');
  for(const width of [1280,390]){
    const context=await browser.newContext({viewport:{width,height:844}});
    await context.addCookies([{name:'PHPSESSID',value:user.session,url:shell,httpOnly:true,sameSite:'Lax'}]);
    const page=await context.newPage();
    await page.goto(shell+'/chat.php',{waitUntil:'commit',timeout:15000});
    await page.waitForFunction(()=>{
      const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87,box=document.querySelector('#chatInput');
      if(chat?.conversationId?.()===8&&chat.isReady()&&!chat.isRestoring()&&box?.offsetWidth&&!box.readOnly&&!box.disabled&&
        document.querySelector('[data-chat-message-id="103"]')?.innerText.includes('Connected message')){
        window.readyMs=Math.round(performance.now());return true;
      }
    },null,{timeout:6000});
    await page.waitForLoadState('load',{timeout:8000});
    const times=await page.evaluate(()=>{const nav=performance.getEntriesByType('navigation')[0];return {
      firstByte:Math.round(nav.responseStart),ready:window.readyMs,load:Math.round(nav.loadEventEnd)};});
    console.log(JSON.stringify({width,hold,held,...times}));
    assert.equal(held,false,'Chat acknowledgment still holds the PHP session');
    assert.ok(times.ready<3000&&times.load>0&&times.load<5000,'Chat startup exceeded target');
    // Secondary panels must regain their real styles after page load.
    await page.waitForFunction(()=>['chat-settings-v237.css','hardware-store-v1.css','chat-email-composer-v1.css']
      .every(file=>Array.from(document.querySelectorAll('link[data-chat-later]')).some(link=>
        link.sheet && new URL(link.href).pathname.endsWith('/'+file))),null,{timeout:8000});
    await context.close();
  }
  assert.equal((await binding).status,419,'detached phone context must still reject an invalid CSRF token');
  const musicResponse=await poll;
  assert.equal(musicResponse.status,200);
  assert.equal((await musicResponse.json()).ok,true);
  const [status,response]=await write;
  assert.equal(status,200,response+writerLog);
  assert.deepEqual(JSON.parse(response).message_ids,[102]);
  console.log('CHAT_SESSION_CONTENTION=PASS');
}finally{
  for(const server of servers)server.kill();
  await browser?.close();
  rmSync(tmp,{recursive:true,force:true});
}
