// Run inside the Cloud repository. A loopback collector terminates every Send.
// This measures browser delivery and a PHP history query, never host capacity.
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {execFileSync} from 'node:child_process';
import {readFileSync as read} from 'node:fs';
import {createHash} from 'node:crypto';
import {chromium} from 'playwright';
const git=(...args)=>execFileSync('git',args,{maxBuffer:12*1024**2});
const prior=process.argv[2]||'06d213871e29df20685e9b9486234a11c5ebf4e7';
assert.match(prior,/^[a-f0-9]{40}$/);
const scenario=process.argv[3]||'baseline';
assert.ok(['baseline','combined'].includes(scenario));
// Compare the actual checked-out assets, including staged edits before publication.
const candidate=git('write-tree').toString().trim();
const plan={prior,candidateTree:candidate,scenario,measure:'synthetic browser + loopback PHP',repetitions:3,widths:[1280,390],
  caches:['cold','warm'],order:'alternating',messages:15,offscreenDelayMs:211,chatLimit:3000,pageLimit:5000,
  fixedActions:['history','one Send'],scheduler:'off',hardware:'same host, one browser at a time',
  unavailable:['production locks','queue age','Windows thermals','hosting workload','actual provider','physical phone']};
console.log(JSON.stringify({plan}));
const html=read('tests/chat-history-slow-browser-v1.mjs','utf8').match(/const html=`([\s\S]*?)`;/)[1]
 .replace('initialConversationId:35','mainFeedConversationId:35,initialConversationId:35');
const history=read('tests/main-feed-startup-benchmark.mjs','utf8').match(/const history=String.raw`([\s\S]*?)`;/)[1];
const assets=[...html.matchAll(/(?:src|href)="\/(.+?\.(?:css|js))"/g)].map(m=>m[1]);
const builds=[prior,candidate].map(sha=>Object.fromEntries(assets.map(f=>['/'+f,git('show',sha+':'+f)])));
assert.ok(assets.includes('chat.js')&&assets.includes('chat-voice.js'));
assert.ok(git('show',prior+':includes/agent-chat-history-page-v1.php').equals(read('includes/agent-chat-history-page-v1.php')));
for(const [build,files] of builds.entries())console.log(JSON.stringify({build,assets:Object.fromEntries(
 Object.entries(files).map(([f,data])=>[f,createHash('sha256').update(data).digest('hex')]))}));
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const records=[];
try{
 for(const width of plan.widths)for(let index=0;index<plan.repetitions;index++)for(const build of (index%2?[1,0]:[0,1])){
  let event;
  const server=createServer(async(req,res)=>{
    const r=event, path=new URL(req.url,'http://localhost').pathname;
    const send=(body,type='application/json',cache='no-store')=>{
      if(res.destroyed)return;
      r.responseBytes+=Buffer.byteLength(body);
      res.writeHead(200,{'Content-Type':type,'Cache-Control':cache});res.end(body);
    };
    r.requests++;
    if(path==='/chat.php')return send(html,'text/html; charset=utf-8');
    if(builds[build][path])return send(builds[build][path],path.endsWith('.js')?'text/javascript':'text/css','public, max-age=600');
    let raw='';for await(const chunk of req)raw+=chunk;
    const input=raw.startsWith('{')?JSON.parse(raw):{};
    if(['load','history_findings'].includes(input.action)){
      const started=performance.now();
      const data=execFileSync('php',['-r',history,raw],{encoding:'utf8'});
      r.phpWallMs+=performance.now()-started;r.phpRequests++;
      if(JSON.parse(data).messages.some(m=>m.id===7))await new Promise(ok=>setTimeout(ok,plan.offscreenDelayMs));
      return send(data);
    }
    if(input.action==='send'){
      assert.equal(input.conversation_id,35);assert.equal(input.message,'Local test');
      r.sends++;
      return send(JSON.stringify({ok:true,conversation_id:35,agent_id:0,messages:[],assistant_message_id:17,user_message_id:16,reply:'Local response'}));
    }
    send(JSON.stringify({ok:true,messages:[],conversations:[],updates:[]}));
  });
  await new Promise(ok=>server.listen(0,'127.0.0.1',ok));
  const context=await browser.newContext({viewport:{width,height:844},timezoneId:'America/Phoenix'});
  try{
   const page=await context.newPage(), origin='http://127.0.0.1:'+server.address().port;
   page.setDefaultTimeout(8500);
   const errors=[];page.on('pageerror',e=>errors.push(e.name));
   await page.addInitScript(()=>{
     window.sentAt=null;
     const watch=()=>{
       const row=document.querySelector('[data-chat-message-id="15"]');
       const action=row?.querySelector('.brief-callback-actions button');
       if(row?.offsetHeight&&action?.offsetHeight&&!action.disabled){
         window.shellAt=performance.now();
       }else requestAnimationFrame(watch);
     };
     requestAnimationFrame(watch);
     const original=window.fetch;
     window.fetch=function(url,opts){
       if(typeof opts?.body==='string'&&opts.body.startsWith('{')&&JSON.parse(opts.body).action==='send')
         window.sentAt=performance.now();
       return original.apply(this,arguments);
     };
   });
   for(const cache of plan.caches){
     event={width,index,build,cache,phpWallMs:0,phpRequests:0,requests:0,responseBytes:0,sends:0};
     await page.goto(origin+'/chat.php',{waitUntil:'domcontentloaded'});
     await page.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()===35&&
       !window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring()&&document.querySelector('[data-chat-message-id="15"]'));
     await page.locator('#chatInput').fill('Local test');
     await page.locator('#sendChatButton').click();
     await page.waitForFunction(()=>window.sentAt&&window.shellAt&&performance.getEntriesByType('navigation')[0].loadEventEnd);
     await page.waitForTimeout(350);
     Object.assign(event,await page.evaluate(()=>({sendMs:Math.ceil(window.sentAt),pageMs:Math.ceil(Math.max(window.shellAt,performance.getEntriesByType('navigation')[0].loadEventEnd))})));
     event.phpWallMs=+event.phpWallMs.toFixed(3);
     event.miss=event.sendMs>=plan.chatLimit||event.pageMs>=plan.pageLimit;
     event.errors=errors.slice();records.push(event);console.log(JSON.stringify(event));
     assert.equal(event.sends,1);assert.deepEqual(errors,[]);
   }
  }finally{await context.close();server.closeAllConnections();server.close()}
 }
}finally{await browser.close()}
assert.equal(records.length,24);assert.ok(records.every(row=>row.phpRequests>0));
console.log(JSON.stringify({count:records.length,misses:records.filter(x=>x.miss).length,hostQualified:false}));
if(records.some(x=>x.miss))process.exitCode=1;
