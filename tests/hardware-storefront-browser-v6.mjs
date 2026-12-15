import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {spawn} from 'node:child_process';
import {createServer} from 'node:net';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname);
const tmp=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-hardware-store-'));
const probe=createServer();await new Promise(resolve=>probe.listen(0,'127.0.0.1',resolve));
const port=probe.address().port;await new Promise(resolve=>probe.close(resolve));
const origin='http://127.0.0.1:'+port;
const server=spawn(process.env.PHP_BINARY||'php',['-S','127.0.0.1:'+port,'-t',root,root+'/tests/fixtures/hardware-store-router-v1.php'],{
  env:{...process.env,STRIPE_SECRET_KEY:'',VP3_HARDWARE_STRIPE_WEBHOOK_SECRET:'',VP3_HARDWARE_STORE_TEST_DB:tmp+'/store.sqlite'},stdio:['ignore','pipe','pipe'],
});
let logs='';server.stdout.on('data',c=>logs+=c);server.stderr.on('data',c=>logs+=c);
let browser,page;
const checks=[];const check=(ok,label)=>{assert.ok(ok,label);checks.push(label);};
const artifact=root+'/artifacts/hardware-store';await fs.mkdir(artifact,{recursive:true});
const storeUrl=owner=>origin+'/fixture/hardware-store?hardware_store=1&owner='+owner;
const api=async(page,owner,action,data={})=>{
  const response=await page.request.post(origin+'/api/hardware-store-v1.php',{data:{action,owner_id:owner,csrf_token:'fixture-store-token-'+owner,...data}});
  return {status:response.status(),body:await response.json()};
};
try{
  browser=await chromium.launch({headless:true,args:['--no-sandbox',...(process.env.VP3_BROWSER_SINGLE_PROCESS==='1'?['--no-zygote','--single-process']:[])],
    ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  let ready=false;
  // Readiness probes must drain their bodies too: abandoning a large response
  // can leave Node's HTTP parser paused when the PHP connection closes.
  for(let i=0;i<80;i++){try{const response=await fetch(storeUrl(2));await response.arrayBuffer();if(response.ok){ready=true;break;}}catch{}await new Promise(resolve=>setTimeout(resolve,50));}
  assert.ok(ready,'The real PHP store fixture must start. '+logs.slice(-3000));
  const shop=origin+'/shop.php',errors=[];
  check((await fetch(shop)).status===404,'A public shop starts closed');
  const admin=await browser.newPage();
  await admin.goto(storeUrl(1));
  await admin.locator('[data-store-tab="settings"]').click();
  await admin.locator('[name=public_shop]').check();
  await admin.locator('#vps-save-settings').click();
  await admin.locator('#vps-status').getByText('Store settings saved.',{exact:true}).waitFor();
  page=await browser.newPage({viewport:{width:375,height:812}});page.setDefaultTimeout(15000);
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('https://**',r=>r.abort());
  const res=await page.goto(shop);
  check(res.ok()&&!/supplier_offers|stock_reserved|Fixture procurement private|Private Draft|Warning:|Fatal error:|fixture-store-token/.test(await res.text()),'Only public product details are shared');
  const fits=()=>page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1);
  check(await fits(),'Mobile catalog fits');
  await page.screenshot({path:artifact+'/storefront-mobile.png'});
  await page.locator('[data-kind=kit]').click();
  check(await page.locator('[data-category]:visible').count()===2,'Category filter');
  await page.locator('[data-kind=all]').click();
  await page.locator('#search').fill('VP3-FIXTURE-CONTROL');
  check(await page.locator('[data-category]:visible').count()===1,'Search by SKU');
  await page.locator('a.listing:visible').click();
  await page.locator('[data-add]').waitFor();
  check((await page.locator('body').innerText()).includes('5 V DC')&&await page.locator('img[src=x]').count()===0,'Technical specifications are escaped');
  await page.locator('[data-add]').click();
  check((await page.locator('#checkout').textContent()).includes('Sign in')&&await fits(),'Guest sees the sign-in handoff');
  await page.reload();await page.locator('#bag').click();
  check((await page.locator('#count').textContent())==='1','Guest bag persists');
  await page.route('**/login.php*',r=>r.fulfill({contentType:'text/html',body:'Fixture sign in'}));
  await page.locator('#checkout').click();await page.waitForURL('**/login.php*');
  const dest=new URL(page.url()).searchParams.get('return_to');
  check(dest==='/shop.php?bag=1','Sign-in returns to bag');
  await page.context().addCookies([{name:'hardware_store_owner',value:'2',url:origin}]);
  await page.goto(origin+dest);
  await page.route('**/chat.php*',async r=>r.fulfill({response:await page.request.get(origin+'/fixture/hardware-store'+new URL(r.request().url()).search)}));
  const handoff=page.waitForResponse(r=>r.url().endsWith('/api/hardware-store-v1.php')&&r.request().postDataJSON().action==='bag_merge');
  await page.locator('#checkout').click();
  const response=await handoff;
  check(response.ok(),'Guest cart transferred '+response.status());
  await page.waitForURL('**/chat.php*');
  await page.locator('[data-store-tab="cart"][aria-pressed=true]').waitFor();
  check((await page.locator('#vp3HardwareStoreCanvas').innerText()).includes('VP3 Control Module'),'Account checkout shows the selected model');
  const replay=await page.request.post(response.url(),{data:response.request().postDataJSON()});
  const current=(await api(page,2,'bootstrap')).body.cart;
  check(replay.ok()&&current.items.length===1&&current.items[0].quantity===1,'Retry cannot double the cart');
  await page.context().addCookies([{name:'hardware_store_owner',value:'3',url:origin}]);
  const theft=await page.request.post(response.url(),{data:{...response.request().postDataJSON(),owner_id:3,csrf_token:'fixture-store-token-3'}});
  check(theft.status()===409,'A transfer cannot be reused by another account');
  await page.setViewportSize({width:1366,height:875});await page.goto(shop);
  check(await fits()&&(await page.locator('#count').textContent())==='0','Successful handoff clears the bag and desktop fits');
  await page.screenshot({path:artifact+'/storefront-desktop.png'});
  check(!errors.length,'Storefront browser errors '+errors.join(', '));
  console.log(JSON.stringify({checks:checks.length,results:checks},null,2));
}catch(e){
  console.error(logs.slice(-700),await page?.locator('body').innerText({timeout:2000}).then(s=>s.slice(0,300)).catch(()=>''));throw e;
}finally{
  await browser?.close();server.kill();await fs.rm(tmp,{recursive:true,force:true});
}
