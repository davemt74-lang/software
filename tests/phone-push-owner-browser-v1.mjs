import assert from 'node:assert/strict';
import http from 'node:http';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const scripts=new Map(await Promise.all(['phone-push-history-v1.js','phone-push-owner-v1.js'].map(async file=>['/'+file,await fs.readFile(new URL('../'+file,import.meta.url),'utf8')])));
const css=await fs.readFile(new URL('../phone-tracking-v1.css',import.meta.url),'utf8');
const id='a'.repeat(32),second='b'.repeat(32),now=Math.floor(Date.now()/1000);let tests=0,lost=false,hold=false,release;const calls=[];
const item=(stage,index=1)=>({event_ref:index.toString(16).padStart(32,'0'),device_id:id,subscription_revision:4,kind:'test',state:['shown','opened','attempting'].includes(stage)?'accepted':stage,stage,attempts:stage==='queued'?0:1,created_epoch:now-10,expires_epoch:now+600,send_started_epoch:stage==='queued'?0:now-8,provider_accepted_epoch:['accepted','shown','opened'].includes(stage)?now-7:0,client_observed_epoch:['shown','opened'].includes(stage)?now-6:0,opened_epoch:stage==='opened'?now-5:0,retry_at:stage==='retry'?now+60:0,reason:stage==='failed'?'The push service rejected the notification.':''});
let entries=['queued','attempting','accepted','shown','opened','retry','uncertain','failed','cancelled','expired'].map((stage,i)=>item(stage,i+1));
entries.find(item=>item.stage==='shown').preview_result='timeout';
let stale=false;
const status=device=>({ok:true,device_id:device,subscription_revision:4,enabled:true,subscribed:true,delivery:{revision:3,enabled:true,state:stale?'worker_unavailable':'ready',ready:!stale,worker:{state:stale?'stale':'observed',last_observed_epoch:stale?now-300:now,code:'ready',runtime:'8.2'}},history:{available:true,retention_days:30,items:device===id?entries:[]}});
const html='<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>*,*::before,*::after{box-sizing:border-box}body{font:16px sans-serif;margin:0}button{margin:4px;max-width:100%}section{max-width:700px}li p{overflow-wrap:anywhere}</style><link rel="stylesheet" href="/phone-tracking-v1.css"><main class="phone-workspace"><section class="phone-notification-panel" id="owner"></section><script src="/phone-push-history-v1.js"></script><script src="/phone-push-owner-v1.js"></script><script>window.ownerPhone=VP3PhonePushOwnerV1({host:document.getElementById("owner"),request:async(action,fields)=>{const response=await fetch("/api",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({action,...fields})});if(!response.ok)throw Object.assign(Error(),{status:response.status});return response.json();}});ownerPhone.bind({id:"'+id+'",name:"Test phone",status:"approved"},true);</script>';
const server=http.createServer(async(req,res)=>{
 if(req.url==='/phone-tracking-v1.css'){res.writeHead(200,{'Content-Type':'text/css'}).end(css);return;}
 if(scripts.has(req.url)){res.writeHead(200,{'Content-Type':'text/javascript'}).end(scripts.get(req.url));return;}
 if(req.url==='/api'){
  let body='';for await(const part of req)body+=part;const request=JSON.parse(body);calls.push(request);
  if(request.action==='push_test_owner'){
   const result=status(request.device_id);result.test=item('queued',11);result.test.event_ref=request.request_id;
   if(!entries.some(row=>row.event_ref===request.request_id))entries.unshift({...result.test});result.history.items=entries;
   if(lost){lost=false;res.writeHead(503).end('{}');return;}
   if(hold)await new Promise(resolve=>release=resolve);
   res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify(result));return;
  }
  res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify(status(request.device_id)));return;
 }
 res.writeHead(200,{'Content-Type':'text/html'}).end(html);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const base='http://127.0.0.1:'+server.address().port;
let browser;const check=(ok,label)=>{assert.ok(ok,label);tests++;console.log('PASS '+label);};
try{
 browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{}),args:['--no-sandbox']});
 const page=await browser.newPage({viewport:{width:390,height:844}}),errors=[];page.on('pageerror',error=>errors.push(String(error)));
 await page.goto(base);if(errors.length)throw Error(errors.join(' | '));await page.getByText(/Subscription saved/).waitFor();await fs.mkdir(new URL('./artifacts/',import.meta.url),{recursive:true});await page.screenshot({path:new URL('./artifacts/phone-push-owner-v1.png',import.meta.url).pathname,fullPage:true});await page.getByText('View notification history',{exact:true}).click();await page.getByText('Test · Queued',{exact:true}).waitFor();
 for(const label of ['Queued','Attempting delivery','Push service accepted · display unconfirmed','Browser accepted · display unconfirmed','Opened in VP3 Phone','Waiting to retry','Send outcome uncertain · no automatic resend','Failed','Canceled','Expired'])check(await page.getByText('Test · '+label,{exact:true}).count()===1,'Chrome history: '+label);
 check(await page.getByText('Preview timed out',{exact:true}).count()===1,'history explains a delayed preview');
 check(await page.getByText(/Attempts 1/).count()>0,'history shows actual attempts and stage times');
 check(await page.getByText(/Next retry/).count()===1,'history shows next retry time');
 check(await page.locator('body').evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'mobile notification panel has no horizontal overflow');
 lost=true;await page.getByRole('button',{name:'Send test PWA notification'}).click();await page.getByText(/could not be confirmed/).waitFor();
 await page.getByRole('button',{name:'Send test PWA notification'}).click();await page.getByText(/Test saved/).waitFor();
 const attempts=calls.filter(row=>row.action==='push_test_owner');check(attempts.length===2&&attempts[0].request_id===attempts[1].request_id,'lost response retry keeps the same test identity');
 check(/^[a-f0-9]{32}$/.test(attempts[0].request_id),'owner test uses native bounded idempotency key');
 await page.reload();await page.getByText('View notification history',{exact:true}).click();await page.getByText('Test · Queued',{exact:true}).first().waitFor();check(await page.locator('li').count()===11,'saved history survives a real Chrome reload');
 stale=true;await page.getByRole('button',{name:'Refresh notification status'}).click();
 await page.getByText(/waiting for its first delivery attempt/).waitFor();
 await page.context().grantPermissions(['clipboard-read','clipboard-write'],{origin:base});
 await page.getByRole('button',{name:'Copy notification health'}).click();
 await page.getByText('Notification health copied.').waitFor();
 const report=await page.evaluate(()=>navigator.clipboard.readText());
 check(report.includes('Recent alerts (11)')&&report.includes('1 awaiting a browser receipt')&&report.includes('1 accepted by the browser with display unconfirmed')&&!report.includes(id)&&!report.includes(attempts[0].request_id),
   'copied delivery counts omit identifiers and distinguish provider acceptance from display');
 check(report.includes('Worker: stale')&&report.includes('Last worker result: ready (PHP 8.2)')&&report.includes('Status checked:'),'copied health distinguishes a stale heartbeat from its last runtime result');
 check(report.includes('Last test: queued · 0 delivery attempts · Test expires')&&!report.includes('No recorded failure'),'queued report gives actual attempt count and expiry');
 stale=false;
 hold=true;await page.getByRole('button',{name:'Send test PWA notification'}).click();await page.waitForFunction(()=>document.querySelector('button').disabled);
 await page.evaluate(id=>ownerPhone.bind({id,name:'Other phone',status:'approved'},true),second);await page.getByText('No saved notifications for this phone.').waitFor();
 release();hold=false;await page.waitForTimeout(50);check(await page.getByText('No saved notifications for this phone.').count()===1,'late old-phone test response cannot populate newly selected phone');
 await page.evaluate(()=>ownerPhone.bind(null,false));check(await page.locator('#owner').isHidden(),'disconnect clears and hides the selected phone panel');
 for(const scenario of ['normal','congestion','disconnect','unsaved','delayed','owner-pwa'])
   await (await import('./fixtures/main-feed-owner-browser-v2.mjs')).testMainPanel(browser,scenario);
 check(errors.length===0,'Chrome executes shipped notification modules without page errors');
 console.log('PHONE_PUSH_OWNER_BROWSER_V1=PASS ('+tests+' checks; actual Chrome, shipped modules, no real push provider)');
}finally{if(release)release();if(browser)await browser.close();await new Promise(resolve=>server.close(resolve));}
