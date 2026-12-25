const {chromium}=require('playwright'), http=require('node:http'),fs=require('node:fs'),assert=require('node:assert/strict');
// Local only. Real Chromium workers and scopes, simulated push service, browser
// permission and display API. Optional PHP runs use a disposable MariaDB.
const {execFile}=require('node:child_process'),run=require('node:util').promisify(execFile);
const probe=async mode=>{
  if(!process.argv.includes('--with-mysql'))return;
  assert.ok(process.env.VP3_TEST_MYSQL_DSN);
  const {stdout}=await run('php',['tests/phone-agent-workspace-sources-v1.php',mode],{timeout:140000});
  assert.ok(stdout.includes(mode.startsWith('owner-pwa-')?'PASS '+mode+' · signed owner controls':
    mode.startsWith('original-')?'PASS '+mode+' with provider transport simulated':
    mode==='main-test-contention'?'PASS A busy installation rolls back promptly':'PASS '+mode+' · 45 Main Feed + 45 Phone'));
  console.log(stdout.trim().split('\n').at(-1));
};
const marker='--vp3-local-test='+process.pid;
function ourBrowserIsRunning(){
  if(process.platform!=='linux')return false;
  return fs.readdirSync('/proc').some(pid=>{
    if(!/^\d+$/.test(pid))return false;
    try{return fs.readFileSync('/proc/'+pid+'/cmdline','utf8').split('\0').includes(marker);}catch{return false;}
  });
}
const wait=ms=>new Promise(res=>setTimeout(res,ms));
const received=[],delivered=[];
const server=http.createServer(async(req,res)=>{
  const path=req.url.slice(1).split('?')[0];
  if(['main-feed-worker-v1.js','phone-service-worker-v1.js','phone-offline-shopping.html','phone-offline-shopping.js','phone-offline-shopping.css'].includes(path)){
    res.writeHead(200,{'Content-Type':path.endsWith('.js')?'application/javascript':'text/plain'});const code=fs.readFileSync(path,'utf8');
    const mock=path.endsWith('worker-v1.js')?"Object.defineProperty(self,'Notification',{value:{permission:'granted'}});Object.defineProperty(self.registration,'pushManager',{value:{getSubscription:async()=>({endpoint:'https://push.invalid/test'})}});self.registration.showNotification=async (title,options)=>{await fetch('/simulation',{method:'POST',body:JSON.stringify({title,body:options.body,scope:self.registration.scope,clients:(await self.clients.matchAll({type:'window',includeUncontrolled:true})).length})})};\n":"";
    res.end(mock+code);return;
  }
  if(path==='simulation'){let data='';for await (const c of req)data+=c; delivered.push(JSON.parse(data));console.log("SIMULATED DISPLAY",data);res.writeHead(200); res.end('ok');return;}
  if(path.startsWith('api/')){
    let txt='';for await(const piece of req)txt+=piece;
    const msg=JSON.parse(txt);received.push({path,kind:msg.action||msg.kind,preview:msg.preview_result});
    console.log(JSON.stringify(received.at(-1)));
    res.writeHead(200,{'Content-Type':'application/json'});
    res.end(JSON.stringify(path==='api/phone-location-v1.php'?{ok:true,activity_preview:{title:'Longfellow',body:'3 new emails in Gmail.'}}:{ok:true,confirmed:msg.action==='confirm_installation'}));return;
  }
  res.writeHead(200,{'Content-Type':'text/html'});res.end('<title>VP3 local isolated test</title>');
});
(async()=>{
  await new Promise(r=>server.listen(0,'127.0.0.1',r));const origin='http://127.0.0.1:'+server.address().port;
  const browser=await chromium.launchPersistentContext('',{headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:[marker,'--no-sandbox','--disable-background-networking']});
  try{
    const context=browser;await context.grantPermissions(['notifications'],{origin});
    const page=context.pages()[0]||await context.newPage();const session=await context.newCDPSession(page);
    await page.goto(origin+'/chat.php');
    console.log('Permission',await page.evaluate(()=>Notification.permission));
    const regs={}, versions={};
    session.on('ServiceWorker.workerRegistrationUpdated',({registrations})=>{for(const r of registrations)regs[new URL(r.scopeURL).pathname.slice(1)]=r;});
    session.on('ServiceWorker.workerVersionUpdated',({versions:vs})=>{for(const v of vs)versions[v.registrationId]=v;});
    session.on('ServiceWorker.workerErrorReported',e=>console.log('SW ERROR',e.errorMessage.errorMessage));
    await session.send('ServiceWorker.enable');
    const installation='b'.repeat(32);
    await page.evaluate(async id=>{
      for(const [script,scope] of [['main-feed-worker-v1.js','chat.php'],['phone-service-worker-v1.js','phone-location.php']]){
        const r=await navigator.serviceWorker.register(script,{scope});
        for(let i=0;i<80&&r.active?.state!=='activated';i++)await new Promise(done=>setTimeout(done,40));
        if(r.active?.state!=='activated')throw Error('worker failed');
      }
      await caches.open('vp3-main-on:/chat.php:'+id);
    },installation);
    const ids=Object.keys(regs);console.log('registered',ids);
    const versionIds=Object.fromEntries(ids.map(k=>[k,versions[regs[k].registrationId]?.versionId]));
    if(process.platform==='linux')assert.equal(ourBrowserIsRunning(),true);
    const phone=await context.newPage();await phone.goto(origin+'/phone-location.php');
    await probe('alerts-open');
    await probe('original-open');
    await probe('owner-pwa-open');
    await probe('main-test-contention');
    const first={'chat.php':{v:1,agent:7,conversation:12,message:99,title:'Longfellow',body:'Your next learning activity is ready.',event:'8'.repeat(32),installation,proof:'C'.repeat(43)},'phone-location.php':{v:1,event_ref:'9'.repeat(32),receipt_token:'A'.repeat(43),display:{title:'Longfellow',body:'3 new emails in Gmail.'}}};
    for(const k of ids)await session.send('ServiceWorker.deliverPushMessage',{origin,registrationId:regs[k].registrationId,data:JSON.stringify(first[k])});
    const displays=()=>received.filter(x=>x.kind==='displayed').length;
    for(let i=0;i<70&&displays()<2;i++)await wait(100);
    assert.equal(displays(),2);assert.equal(delivered.length,2);
    assert.ok(delivered.every(x=>x.clients>0&&x.title==='Longfellow'));
    console.log('PASS both scopes with open Chat and Phone windows');
    received.length=0;delivered.length=0;
    await phone.close();await page.goto('about:blank');
    for(const id of Object.values(versionIds))await session.send('ServiceWorker.stopWorker',{versionId:id});
    await wait(350);
    assert.ok(Object.values(versions).every(v=>v.runningStatus==='stopped'));
    console.log('states',Object.values(versions).map(v=>v.runningStatus));console.log('open pages',context.pages().map(p=>p.url()));
    const data={'chat.php':{v:1,agent:0,conversation:14,message:29,title:'Longfellow',body:'3 new emails in Gmail.',event:'a'.repeat(32),installation,proof:'c'.repeat(43)},'phone-location.php':{v:1,event_ref:'d'.repeat(32),receipt_token:'A'.repeat(43),display:{title:'Longfellow',body:'3 new emails in Gmail.'}}};
    const send=async k=>session.send('ServiceWorker.deliverPushMessage',{origin,registrationId:regs[k].registrationId,data:JSON.stringify(data[k])});
    for(const k of ids)await send(k);
    for(let i=0;i<55&&received.filter(x=>['displayed','not_displayed'].includes(x.kind)).length<2;i++)await wait(100);
    console.log('push receipts',received.length,'active after',context.serviceWorkers().length);
    for(const worker of context.serviceWorkers())console.log('worker evidence',await worker.evaluate(async()=>({permission:Notification.permission,scope:registration.scope.split('/').pop(),windowClients:(await clients.matchAll({type:'window',includeUncontrolled:true})).length,alerts:(await registration.getNotifications()).map(n=>[n.title,n.body])})));
    assert.equal(received.filter(x=>x.kind==='displayed').length,2);
    assert.equal(delivered.length,2);assert.ok(delivered.every(x=>x.clients===0&&x.title==='Longfellow'));console.log('PASS two independently registered workers. Simulated push and display calls, no open site windows.');
    const worker=context.serviceWorkers().find(w=>w.url().includes('/main-feed-worker'));
    console.log('cleared local opt-in marker only',await worker.evaluate(id=>caches.delete('vp3-main-on:/chat.php:'+id),installation));
    data['chat.php'].event='e'.repeat(32);
    await send('chat.php');await wait(900);
    assert.equal(delivered.length,2);
    assert.ok(received.some(r=>r.kind==='not_displayed'));
    await worker.evaluate(async id=>{
      const digest=await crypto.subtle.digest('SHA-256',new TextEncoder().encode('https://push.invalid/test'));
      const hash=Array.from(new Uint8Array(digest),v=>v.toString(16).padStart(2,'0')).join('');
      await caches.open('vp3-main-consent:/chat.php:'+id+':'+hash);
    },installation);
    data['chat.php'].event='f'.repeat(32);
    await send('chat.php');await wait(800);assert.equal(delivered.length,3);
    assert.ok(received.some(r=>r.kind==='confirm_installation'));
    await worker.evaluate(async id=>{await caches.open('vp3-main-off:/chat.php:'+id)},installation);
    data['chat.php'].event='1'.repeat(32);await send('chat.php');await wait(400);
    assert.equal(delivered.length,3);
    console.log('PASS missing local consent fails closed, verified recovery and explicit Off');
  }finally{await browser.close();}
  assert.equal(ourBrowserIsRunning(),false);
  console.log('Browser has exited. Only server processes will run during this check.');
  await probe('alerts-closed');
  await probe('original-closed');
  await probe('owner-pwa-closed');
})().catch(e=>{console.error(e,e.stdout?.slice(-1400));process.exitCode=1}).finally(()=>{server.closeAllConnections();server.close()});
