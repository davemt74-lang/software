import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import {spawn} from 'node:child_process';
import {createRequire} from 'node:module';

// Serve the actual PHP landing page and its JS/CSS. Only the current Profile
// lookup/authority bootstrap and return API are fixtures; no email is sent.
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),tmp=fs.mkdtempSync(path.join(os.tmpdir(),'profile-reply-return-browser-'));
const tenant=path.join(tmp,'tenant');fs.mkdirSync(path.join(tenant,'includes'),{recursive:true});
for(const file of ['profile-reply-return.php','profile-reply-return-v1.js','profile-reply-return-v1.css'])fs.copyFileSync(path.join(root,file),path.join(tenant,file));
fs.writeFileSync(path.join(tenant,'includes/bootstrap.php'),`<?php
declare(strict_types=1);
function db():PDO {static $pdo;return $pdo??=new PDO('sqlite::memory:');}
function profile_username_normalize(string $name):string{return preg_replace('/[^a-z0-9-]/','',strtolower($name));}
function profile_by_username(PDO $pdo,string $name):?array{return $name==='fixture-owner'?['user_id'=>1,'is_public'=>1,'is_active'=>1,'profile_agent_enabled'=>1]:null;}
function current_user():?array{return null;}
function profile_chat_token(int $owner):string{return str_repeat('b',48);}
function profile_conversation_browser_namespace_v1(int $owner,int $viewer):string{return str_repeat('a',64);}
function url(string $value):string{return '/tenant'.$value;}
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
setcookie('vr_fixture_browser','same-browser',['path'=>'/tenant/','httponly'=>true,'samesite'=>'Lax']);
`);
fs.writeFileSync(path.join(tenant,'includes/profile-visitor-replies-v1.php'),'<?php function vp3_profile_visitor_replies_ready_v1(PDO $pdo):bool{return true;}');
fs.writeFileSync(path.join(tenant,'profile.php'),'<!doctype html><title>Exact Profile return</title><h1>Returned Profile</h1>');
const socket=net.createServer();await new Promise(resolve=>socket.listen(0,'127.0.0.1',resolve));const port=socket.address().port;await new Promise(resolve=>socket.close(resolve));
const php=spawn(process.env.VP3_PHP_BINARY||'php',['-d','display_errors=0','-S',`127.0.0.1:${port}`,'-t',tmp],{stdio:['ignore','ignore','pipe']});
let logs='',browser,checks=0;php.stderr.on('data',chunk=>{logs+=chunk.toString();});
const base=`http://127.0.0.1:${port}`,landing=base+'/tenant/profile-reply-return.php?u=fixture-owner',bearer='c'.repeat(64);
const check=(value,label)=>{assert.ok(value,label);checks++;console.log('PASS '+label);};
async function fixture({fragment=bearer,clock=false,width=390}={}){
  const context=await browser.newContext({viewport:{width,height:844}}),page=await context.newPage(),requests=[],api=[],errors=[],replies=[];
  if(clock)await page.clock.install();
  page.on('pageerror',error=>errors.push(error.message));
  page.on('request',request=>requests.push({url:request.url(),method:request.method(),headers:request.headers()}));
  await page.route('**/api/profile-agent.php*',async route=>{
    const request=route.request();api.push({body:request.postDataJSON(),method:request.method(),url:request.url(),headers:request.headers()});
    const response=replies.shift();
    if(typeof response==='function'){await response(route);return;}
    await route.fulfill({status:response?.status||200,json:response?.body||{ok:true,conversation_id:42,reply_message_id:102}});
  });
  await page.goto(landing+(fragment?'#'+fragment:''));
  return {context,page,requests,api,replies,button:page.getByRole('button',{name:'Open conversation',exact:true}),status:page.locator('#replyReturnStatus'),
    hold(){return new Promise(resolve=>replies.push(async route=>resolve({release:async body=>route.fulfill({json:body||{ok:true,conversation_id:42,reply_message_id:102}}).catch(()=>{}),abort:async()=>route.abort('failed').catch(()=>{})})));},
    async close(){check(errors.length===0,'actual return landing emits no browser runtime errors');await context.close();}
  };
}
try{
  let available=false;for(let i=0;i<100;i++){try{const response=await fetch(landing);if(response.ok){available=true;break;}}catch{}await new Promise(resolve=>setTimeout(resolve,25));}
  assert.ok(available,logs);
  const get=await fetch(landing),html=await get.text(),head=await fetch(landing,{method:'HEAD'}),post=await fetch(landing,{method:'POST'});
  check(get.status===200&&html.includes('id="replyReturnOpen" disabled')&&!html.includes(bearer),'actual GET renders a disabled confirmation and contains no bearer token');
  check(get.headers.get('referrer-policy')==='no-referrer'&&get.headers.get('cache-control').includes('no-store')&&get.headers.get('content-security-policy').includes("connect-src 'self'"),'actual landing headers prevent referrer leakage and storage and restrict connection origin');
  check(head.status===200&&(await head.text())===''&&post.status===405&&post.headers.get('allow')==='GET, HEAD','landing serves GET/HEAD and rejects POST without performing return redemption');
  browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  {
    const f=await fixture();await f.page.waitForTimeout(250);
    check(f.api.length===0&&await f.button.isEnabled(),'opening a valid link never consumes it or posts before explicit confirmation');
    check(new URL(f.page.url()).hash===''&&!(await f.page.locator('body').innerText()).includes(bearer),'fragment is cleared from the current URL and never rendered as content');
    check(f.requests.every(request=>!request.url.includes(bearer)&&!String(request.headers.referer||'').includes(bearer)),'bearer is absent from landing and asset request URLs and referrers');
    check(!JSON.stringify(await f.page.evaluate(()=>({...localStorage,...sessionStorage}))).includes(bearer),'return bearer is not persisted to browser storage');
    const held=f.hold();await f.button.click();const pending=await held;
    await f.page.locator('#replyReturnOpen').evaluate(node=>{node.click();node.click();});
    check(f.api.length===1&&await f.button.isDisabled(),'one explicit return attempt disables duplicate clicks while pending');
    const request=f.api[0];
    check(request.method==='POST'&&request.url===base+'/tenant/api/profile-agent.php'&&request.body.action==='reply_notifications_return'&&request.body.token===bearer&&request.body.username==='fixture-owner'&&request.body.conversation_namespace==='a'.repeat(64)&&request.body.profile_token==='b'.repeat(48),'confirmation posts exact token, current namespace and profile token to the same-origin endpoint');
    check(request.headers.cookie?.includes('vr_fixture_browser=same-browser')&&!request.headers.referer,'confirmation preserves the current browser session without a referrer');
    await pending.release({ok:true,conversation_id:42,reply_message_id:102,redirect_url:'https://foreign.invalid/leak#'+bearer});await f.page.waitForURL('**/tenant/profile.php?**');
    const target=new URL(f.page.url());
    check(target.origin===base&&target.pathname==='/tenant/profile.php'&&target.searchParams.get('username')==='fixture-owner'&&target.searchParams.get('profile_conversation')==='42'&&target.searchParams.get('profile_reply')==='102'&&!target.hash,'successful return uses only canonical same-origin conversation and reply selectors, ignoring foreign redirect data');
    check(f.requests.every(row=>!row.url.includes(bearer)&&!String(row.headers.referer||'').includes(bearer)),'redirected Profile requests cannot leak the return bearer');await f.close();
  }
  {
    const f=await fixture({fragment:'token='+bearer});
    f.replies.push({status:403,body:{ok:false,error:'<img data-injected="yes" src=x onerror="window.returnInjected=true"> Return permission changed.'}});
    await f.button.click();await f.status.getByText('Return permission changed.',{exact:false}).waitFor();
    check(await f.button.isEnabled()&&await f.page.locator('[data-injected]').count()===0&&!await f.page.evaluate(()=>window.returnInjected),'return errors render as text without injecting server-provided HTML');
    await f.page.waitForTimeout(450);check(f.api.length===1&&new URL(f.page.url()).pathname.endsWith('/profile-reply-return.php'),'failed return remains in the same browser without an automatic retry or redirect loop');
    await f.button.click();await f.page.waitForURL('**/tenant/profile.php?**');
    check(f.api.length===2&&JSON.stringify(f.api[0].body)===JSON.stringify(f.api[1].body)&&f.api[0].headers.cookie===f.api[1].headers.cookie,'explicit retry after failure preserves the exact return token and browser authority');await f.close();
  }
  {
    const f=await fixture({clock:true});const held=f.hold();await f.button.click();const pending=await held;
    await f.page.clock.fastForward(12050);await f.status.getByText(/timed out/).waitFor();
    check(await f.button.isEnabled()&&f.api.length===1,'stalled redemption times out with an explicit retry option');
    await f.page.clock.fastForward(30000);check(f.api.length===1,'a timed-out return does not automatically retry a possibly completed redemption');
    await f.button.click();await f.page.waitForURL('**/tenant/profile.php?**');
    check(f.api.length===2&&JSON.stringify(f.api[0].body)===JSON.stringify(f.api[1].body),'timeout retry retains the exact idempotent return attempt');await pending.abort();await f.close();
  }
  {
    const f=await fixture();
    for(const result of [{conversation_id:0,reply_message_id:102},{conversation_id:42,reply_message_id:-1},{conversation_id:9007199254740992,reply_message_id:102}]){
      f.replies.push({body:{ok:true,...result}});await f.button.click();await f.status.getByText(/could not be confirmed/).waitFor();
      check(new URL(f.page.url()).pathname.endsWith('/profile-reply-return.php')&&await f.button.isEnabled(),'malformed returned conversation or reply identity cannot navigate');
    }
    await f.close();
  }
  for(const fragment of ['',bearer.slice(1),'D'.repeat(64),'token='+bearer+'&extra=1','%3Cscript%3E']){
    const f=await fixture({fragment});await f.status.getByText(/incomplete/).waitFor();
    check(await f.button.isDisabled()&&f.api.length===0&&!new URL(f.page.url()).hash,'missing or malformed return bearer stays disabled and is cleared from the URL');await f.close();
  }
  {
    const f=await fixture({width:320}),bounds=await f.page.locator('main').boundingBox(),button=await f.button.boundingBox();
    check(bounds.x>=0&&bounds.x+bounds.width<=320&&button.height>=44&&await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'actual landing fits a narrow mobile viewport with accessible confirmation target');
    fs.mkdirSync(path.join(root,'artifacts/profile-visitor-replies'),{recursive:true});await f.page.screenshot({path:path.join(root,'artifacts/profile-visitor-replies/mobile-secure-return-landing.png')});await f.close();
  }
  {
    const response=await fetch(base+'/tenant/profile-reply-return.php?u=unavailable');const body=await response.text();
    check(response.status===404&&!body.includes('id="replyReturnConfig"')&&!body.includes('id="replyReturnOpen"'),'unavailable Profile produces no usable return control or authority payload');
  }
  console.log(`PROFILE_REPLY_RETURN_BROWSER_V1=PASS (${checks} checks; actual PHP/JS/CSS, explicit redemption, safe retry and narrow mobile)`);
}finally{
  await browser?.close();php.kill('SIGTERM');await new Promise(resolve=>{if(php.exitCode!==null)resolve();else php.once('exit',resolve);});fs.rmSync(tmp,{recursive:true,force:true});
}
