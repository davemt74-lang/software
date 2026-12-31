// A real Chat document, isolated synthetic account, and concurrent PHP readers.
// No requests may reach an external host. The only test send is intercepted.
import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {existsSync,readFileSync,writeFileSync,mkdtempSync,rmSync,copyFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as sleep} from 'node:timers/promises';
import {chromium} from 'playwright';
import {prepareMainFeedSite} from './fixtures/main-feed-site-v1.mjs';
import {localPort} from './fixtures/phone-site-v1.mjs';

const tmp=mkdtempSync(join(tmpdir(),'vp3-browser-return-')),site=join(tmp,'site'),sessions=join(tmp,'sessions');
const php=process.env.VP3_PHP_BINARY||'php',servers=[];
import {tlsBrowserSite} from './fixtures/browser-tls-v30.mjs';
let browser,front,release,sendCount=0;
async function server() {
  const port=await localPort(),origin='http://127.0.0.1:'+port;
  const child=spawn(php,['-d','session.save_path='+sessions,'-d','opcache.enable_cli=1','-d','opcache.file_update_protection=0',
    '-d','opcache.memory_consumption=256','-d','opcache.optimization_level=0','-S','127.0.0.1:'+port,'-t',site],{stdio:'ignore'});
  servers.push(child);
  for(let i=0;i<120;i++){
    if(await fetch(origin+'/health.txt').then(r=>r.ok,()=>false))return origin;
    await sleep(25);
  }
  throw Error('test listener unavailable');
}
async function waitForFile(name) {
  for(let i=0;i<400&&!existsSync(join(site,name));i++)await sleep(25);
  assert.equal(readFileSync(join(site,name),'utf8'),'1','lookup must release the session');
}
try {
  const owner=prepareMainFeedSite(process.cwd(),site,sessions,php,tmp);
  execFileSync(php,['-r',String.raw`
    $db=new PDO('sqlite:'.$argv[1]);
    foreach (['web-logins-v1','usage-intervals-v1'] as $schema) {
      $sql=file_get_contents('sql/'.$schema.'.sql');
      $db->exec(preg_replace(['/^\s*KEY [^\n]+$/m','/\) ENGINE=.+;/'],['',');'],$sql));
    }`,join(tmp,'data.sqlite')]);
  const config=join(site,'config.php');
  writeFileSync(config,readFileSync(config,'utf8').replace("'base_path'=>'']","'base_path'=>'','base_url'=>'https://vp3.example.test']"));
  const auth=join(site,'includes/auth.php');
  writeFileSync(auth,readFileSync(auth,'utf8').replace('    $pdo = db();',`
    $name=$_SERVER['HTTP_X_TEST_PAUSE']??'';
    $marker=dirname(__DIR__).'/'.$name;
    if(in_array($name,['phone-read','history-read','switch-read'],true)&&!file_exists($marker)){
        file_put_contents($marker,(string)session_status());
        for($i=0;$i<1200&&!file_exists($marker.'-resume');$i++)usleep(25000);
    }
    $pdo = db();`));
  const main=await server(),history=await server(),phone=await server();
  // The probe has an independent listener so optional panels cannot block it.
  front=await tlsBrowserSite(Number(new URL(main).port),Number(new URL(phone).port));
  const siteUrl=front.url;
  writeFileSync(config,readFileSync(config,'utf8').replace('https://vp3.example.test',siteUrl));
  const request=(origin,name='',mutation=false,session=owner.session)=>fetch(origin+(mutation?'/api/agent-phone-shell-v1.php':'/api/player-library-v76.php'), {
    method:'POST',headers:{cookie:'PHPSESSID='+session,'content-type':'application/json',
      'X-Test-Pause':name,'X-VP3-Working-Attention':owner.binding},
    body:JSON.stringify(mutation ? {action:'phone_context',create:true,agent_id:7,csrf_token:'invalid'}
      : {action:'recent_history',csrf_token:owner.csrf})});
  browser=await chromium.launch({executablePath:process.env.VP3_LOGIN_CHROMIUM||process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined,
    args:['--disable-gpu','--disable-software-rasterizer','--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1','--no-proxy-server']});
  const context=await browser.newContext({serviceWorkers:'block',ignoreHTTPSErrors:true});
  await context.addCookies([{name:'PHPSESSID',value:owner.session,url:siteUrl,secure:true,httpOnly:true,sameSite:'Lax'}]);
  const page=await context.newPage();
  if(process.env.VP3_RETURN_TRACE)page.on('response',async r=>{
    if(r.url().includes('/api/browser-return-v1.php'))console.log('probe',r.status(),await r.json().catch(()=>null));
  });
  const sent=new Promise(resolve=>{release=resolve;});
  await page.route(/^(?!https:\/\/127[.]0[.]0[.]1:)|notification|push-v1|\/api\/(?:chat(?:-v236)?)\.php/,async route=>{
    const r=route.request(),url=new URL(r.url());
    if(url.origin!==siteUrl || /notification|push-v1/.test(url.pathname))return route.abort();
    if(/^\/api\/chat(-v236)?\.php$/.test(url.pathname)&&r.method()==='POST'&&r.postDataJSON()?.action==='send'){
      ++sendCount;
      await sent;
      return route.fulfill({json:{ok:false,error:'Simulated offline response'},status:503});
    }
    return route.continue();
  });
  const ready=()=>page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady?.()
    &&!document.querySelector('#chatInput')?.disabled && window.__vp3UsageV1===true && !!document.querySelector('[data-return-proof]'),null,{timeout:45000});
  const pending=request(history,'history-read'),stale=request(phone,'phone-read',true);
  await Promise.all([waitForFile('history-read'),waitForFile('phone-read')]);
  await page.goto(siteUrl+'/chat.php',{waitUntil:'commit',timeout:30000});
  for(const name of ['phone-read','history-read'])writeFileSync(join(site,name+'-resume'),'');
  const [res,refusal]=await Promise.all([pending,stale]);
  assert.equal(res.status,200);assert.equal(res.headers.get('X-VP3-Session-Transition'),'enrolled');
  assert.equal((await res.json()).ok,true);
  assert.equal(refusal.status,403);assert.equal(refusal.headers.get('X-VP3-Session-Transition'),'enrolled');
  assert.equal((await request(history)).status,200);
  assert.equal((await request(phone,'',true)).status,419);
  await ready();
  assert((await context.cookies()).some(c=>c.name==='__Host-vp3-browser-v1'));
  console.log('PASS enrollment race, stale mutation refused and fresh history read');
  // Use an independent copy to avoid racing Chat's own PHP session writes.
  const switchId='switch'+owner.session,file=join(sessions,'sess_'+switchId);
  copyFileSync(join(sessions,'sess_'+owner.session),file);
  const switched=request(history,'switch-read',false,switchId);
  await waitForFile('switch-read');
  copyFileSync(join(sessions,'sess_'+owner.other.session),file);
  writeFileSync(join(site,'switch-read-resume'),'');
  assert.equal((await switched).status,403);
  console.log('PASS concurrent account switch rejects previous read');
  const input=page.locator('#chatInput'),prompt=page.getByText('Reconnect',{exact:true});
  const probe=()=>page.evaluate(()=>window.dispatchEvent(new Event('vp3:browser-check')));
  const lose=()=>context.clearCookies({name:'PHPSESSID'});
  async function restore(step){
    await lose();
    const next=page.waitForEvent('framenavigated',{predicate:f=>f===page.mainFrame(),timeout:20000});
    await probe();
    try { await next; } catch (error) {
      console.log('recovery state',step,await page.evaluate(()=>({
        visible:!document.hidden,focused:document.hasFocus(),hasInput:!!document.querySelector('#chatInput'),
        busy:window.STONEFELLOW_CHAT_CONTINUITY?.isBusy?.(),voice:window.STONEFELLOW_CHAT_CONTINUITY?.hasVoicePreview?.(),
        prompt:!!document.querySelector('aside[role=status]'),loaded:!!window.__vp3UsageV1
      })));
      throw error;
    }
    await ready();
    assert.equal(await prompt.count(),0);assert.equal(await input.inputValue(),'');
    console.log('PASS '+step);
  }
  await restore('clean Chat');
  await input.fill('draft');await input.fill('');await input.blur();
  await restore('cleared draft');
  await page.evaluate(()=>{const field=document.createElement('textarea');field.defaultValue='Saved';document.body.append(field);});
  await restore('saved values');
  await input.fill('private unsent');await input.blur();
  await lose();await probe();await prompt.waitFor({timeout:18000});
  assert.equal(await input.inputValue(),'private unsent');
  await Promise.all([page.waitForEvent('framenavigated',{predicate:f=>f===page.mainFrame()}),prompt.click()]);
  await ready();assert.equal(await input.inputValue(),'private unsent');
  console.log('PASS unsent text retained after reconnect');
  await input.fill('synthetic pending turn');await input.press('Enter');
  await page.waitForSelector('#chatStopButton:not([hidden])',{state:'attached',timeout:8000});
  if(process.env.VP3_RETURN_TRACE)console.log('pending',sendCount,await page.evaluate(()=>[document.hasFocus(),document.hidden,navigator.onLine]));
  await lose();await probe();await prompt.waitFor({timeout:18000});
  assert.equal(sendCount,1);
  const check=page.waitForResponse(r=>r.url().includes('/api/browser-return-v1.php'));
  await prompt.click();
  await (await check).finished();
  assert.equal(await prompt.count(),1);assert.equal(sendCount,1);
  // A different account takes over this browser while the turn is pending.
  // Reconnect must hide the old page before that account can use it.
  await context.addCookies([{name:'PHPSESSID',value:owner.other.session,url:siteUrl,secure:true,httpOnly:true,sameSite:'Lax'}]);
  await probe();await page.getByText('Return to VP3',{exact:true}).waitFor({timeout:25000});
  release();
  assert.equal(await input.count(),0);assert.equal(sendCount,1);
  assert(!(await page.locator('body').innerText()).includes('synthetic pending turn'));
  console.log('PASS pending send held once, account switch hides private content');
} finally {
  release?.();await browser?.close();front?.close();for(const child of servers)child.kill();rmSync(tmp,{recursive:true,force:true});
}
