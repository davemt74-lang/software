// node tests/chat-automatic-routing-browser-v1.mjs
// Chromium runs the shipped Chat composer and model picker. A small HTTP fixture supplies its
// page and fixed account. PHP CLI workers share the same isolated SQLite meter.
import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {once} from 'node:events';
import {mkdirSync,mkdtempSync,rmSync} from 'node:fs';
import {createRequire} from 'node:module';
import {createServer} from 'node:net';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as pause} from 'node:timers/promises';
import {fileURLToPath} from 'node:url';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const fixture=fileURLToPath(new URL('./fixtures/chat-automatic-routing-v1.php',import.meta.url));
const root=mkdtempSync(join(tmpdir(),'vp3-routing-'));
const phpBin=process.env.VP3_PHP_BINARY||'php';
const env={...process.env,VP3_ROUTING_TEST_DIR:root};
const options=['-d','allow_url_fopen=0','-d','display_errors=stderr','-d',
  'disable_functions=curl_init,curl_exec,curl_setopt,curl_setopt_array,curl_getinfo,curl_error,curl_close,fsockopen,pfsockopen,stream_socket_client'];
const cli=action=>JSON.parse(execFileSync(phpBin,[...options,fixture,action],{env,encoding:'utf8',timeout:60000}));
const home=['homeserver','local:8b'],openai=['openai','gpt-5.4-mini'],claude=['anthropic','claude-haiku-4-5'];
let php,browser,logs='';
const errors=[];
function verify(result,calls,debits,ok=true){
  assert.equal(result.ok,ok,JSON.stringify(result));
  assert.deepEqual(result.calls,calls);
  assert.equal(result.debits,debits,'One usage commit per paid success, none for rejection or local execution');
}
function specialists(target){
  const result=cli('specialists');
  assert.equal(new Set(result.specialists).size,28);
  assert.deepEqual(result.calls,result.specialists.map(()=>target),'Each specialist must use the selected route exactly once');
  assert.equal(result.debits,target===home?0:result.specialists.length);
  if(target!==home){
    const receipts=cli('ledger').rows.slice(-result.specialists.length);
    assert.deepEqual(receipts.map(r=>r.specialist_key),result.specialists);
    assert.ok(receipts.every(r=>r.provider===target[0]&&r.service_key==='initiative'&&r.service_status==='completed'));
  }
}
const pick=async(page,model)=>{
  await page.locator('#select').click();
  await page.locator('.vp3-model-choice').filter({hasText:model}).first().click();
};
const turn=async(page,message='Hello')=>{
  await page.locator('#chatInput').fill(message);
  const [response]=await Promise.all([
    page.waitForResponse(r=>r.url().endsWith('/api/chat.php')&&r.request().postDataJSON()?.action==='send'),
    page.locator('#sendChatButton').click()
  ]);
  assert.equal(response.status(),200);
  const body=await response.text();
  try{return JSON.parse(body);}catch{throw new Error(body);}
};

try{
  cli('init');
  mkdirSync(join(root,'public'));
  const socket=createServer().listen(0,'127.0.0.1');
  await once(socket,'listening');
  const host='127.0.0.1:'+socket.address().port;
  const origin='http://'+host;
  socket.close();await once(socket,'close');
  php=spawn(phpBin,[...options,'-S',host,'-t',join(root,'public'),fixture],{
    env:{...env,PHP_CLI_SERVER_WORKERS:'2'},detached:true,stdio:['ignore','ignore','pipe']
  });
  php.stderr.on('data',b=>{logs+=b;});
  for(let i=0;i<80;i++){
    if(await fetch(origin).then(r=>r.ok,()=>false))break;
    assert.ok(php.exitCode===null&&i<79,'PHP server did not start');
    await pause(50);
  }
  browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||process.env.CHROMIUM_EXECUTABLE||undefined});
  const context=await browser.newContext();
  context.on('weberror',e=>errors.push(e.error().message));
  await context.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());
  const open=async()=>{
    const page=await context.newPage();
    page.setDefaultTimeout(5000);
    await page.goto(origin);
    await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady());
    assert.equal(await page.evaluate(()=>window.VP3ChatModelV1.selection()),null);
    return page;
  };

  // A live server offers both installed models. Exact picks never silently
  // move to another provider when HomeServer goes offline.
  cli('online');
  const first=await open();
  verify(await turn(first),[home],0);
  await pick(first,'local:3b');
  verify(await turn(first),[['homeserver','local:3b']],0);
  cli('offline');
  const stale=await turn(first);
  verify(stale,[],0,false);assert.equal(stale.code,409);

  // A fresh tab defaults to Automatic. The manual pin stays in the first
  // tab. Only the successful fallback consumes a subscription usage commit.
  await pick(first,'gpt-5.4-mini');
  const second=await open();
  verify(await turn(second),[claude,openai],1);
  const status=cli('status');
  assert.equal(status.chat.provider,'openai');
  assert.equal(status.chat.result,'success');
  assert.equal(status.chat.switched,true);
  assert.doesNotMatch(JSON.stringify(status),/fixture-|fingerprint|Hello/);
  const rows=cli('ledger').rows;
  assert.deepEqual(rows.map(r=>[r.provider,r.service_status]),[['anthropic','rejected'],['openai','completed']]);
  // Admin edits invalidate an old selection immediately in both tabs. The
  // rejected credential is held, and the admin allowed no fallback.
  cli('single_provider');
  const revoked=await turn(first);
  verify(revoked,[],0,false);assert.equal(revoked.code,409);
  verify(await turn(second),[],0,false);
  cli('inherit');
  cli('online');
  const [pinned,automatic]=await Promise.all([turn(first),turn(second)]);
  verify(pinned,[openai],1);
  verify(automatic,[home],0);
  cli('homeserver_only');
  const privatePin=await turn(first);
  verify(privatePin,[],0,false);assert.equal(privatePin.code,403);
  cli('auto');
  await pick(first,'claude-haiku-4-5');
  verify(await turn(first),[claude],0,false);
  await pick(first,'Automatic');
  verify(await turn(first),[home],0);
  cli('offline');
  const [routine,deep]=await Promise.all([turn(first),turn(second,'Do a deep dive into the architecture.')]);
  verify(routine,[openai],1);
  verify(deep,[['openai','gpt-5.6-sol']],1);
  cli('private_account');
  verify(await turn(first),[],0,false);
  cli('auto');
  await Promise.all([first.close(),second.close()]);
  assert.equal(context.pages().length,0);

  // A real CLI worker sees the same rejection even when Chat is closed,
  // and preserves the specialist runtime and service accounting.
  verify(cli('worker'),[['openai','gpt-5.6-terra']],1);
  verify(cli('research'),[['openai','gpt-5.6-sol']],1);
  assert.equal(cli('status').worker.provider,'openai');
  const background=cli('ledger').rows.slice(-2);
  assert.deepEqual(background.map(r=>[r.service_stage,r.is_background,r.specialist_key]),
    [['vp3.initiative-plan.v1',1,''],['vp3.topic-research.v1',1,'research']]);
  specialists(openai);
  cli('online');
  verify(cli('worker'),[home],0);
  specialists(home);
  cli('offline');
  cli('rotate');
  specialists(claude);
  const reopened=await open();
  verify(await turn(reopened),[claude],1);
  assert.equal(cli('status').chat.provider,'anthropic');
  const final=cli('ledger').rows;
  assert.ok(final.every(r=>['completed','rejected'].includes(r.service_status)),'No open reservations after concurrent turns');
  assert.deepEqual(errors,[]);
  assert.doesNotMatch(logs,/PHP (?:Warning|Fatal|Notice|Deprecated)/);
  console.log('CHAT_AUTOMATIC_ROUTING_BROWSER_V1=PASS open, two tabs, closed worker, key rotation, 28 specialists x 3 providers');
}catch(error){
  console.error(logs.slice(-1000),errors);throw error;
}finally{
  await browser?.close();
  if(php?.pid&&php.exitCode===null&&php.signalCode===null){
    try{process.kill(-php.pid,'SIGTERM');}catch{php.kill();}
    await once(php,'exit');
  }
  rmSync(root,{recursive:true,force:true});
}
