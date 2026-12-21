import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),requests=[],errors=[];
const device='a'.repeat(32),request='12345678-1234-4234-8234-123456789abc';
const action={type:'phone_owner_reply',device_id:device,request_id:request,message_id:72,conversation_id:12,agent_id:7};
let notices=[],replyMode='ok',run=null,reads=0;
const testState=()=>({mode:'TEST MODE',phone_e164:'+16025550999',phone_revision:1,revision:1,numbers:[{id:1,phone_e164:'+16025550101',agent_name:'Longfellow',voice_enabled:true}],devices:[{id:device,name:'Dave',inbox_notifications_enabled:false}],worker:null,worker_command:"php '/vp3/phone-test-mode-worker.php' --loop",run});
const server=http.createServer(async(req,res)=>{
  const u=new URL(req.url,'http://fixture');
  if(u.pathname.startsWith('/api/')){
    const body=req.method==='POST'?await new Promise(resolve=>{let raw='';req.on('data',v=>raw+=v);req.on('end',()=>resolve(JSON.parse(raw)));}):null;
    requests.push({path:u.pathname,body,headers:req.headers});res.setHeader('Content-Type','application/json');
    if(u.pathname==='/api/agent-phone-shell-v1.php')return res.end(JSON.stringify({ok:true,owner_user_id:1,updates:notices}));
    if(u.pathname==='/api/reply'){
      if(replyMode==='lost'){req.socket.destroy();return;}
      if(replyMode==='denied'){res.statusCode=403;return res.end('{"ok":false}');}
      return res.end('{"ok":true,"reply_message_id":81}');
    }
    if(u.pathname==='/api/test-mode'){
      assert.equal(req.headers['x-vp3-working-attention'],'binding-1');if(body)assert.equal(body.csrf_token,'csrf-1');
      if(body?.action==='tab'){
        if(body.sequence===1){res.statusCode=409;res.setHeader('Retry-After','2');return res.end('{"ok":false}');}
        return res.end('{"ok":true,"owner_user_id":1}');
      }
      if(body?.action==='arm')run={test_id:body.request_id,state:'waiting_tabs',tabs:{open_tabs:1},result:{call:'waiting',model:'waiting',request:body.request?'waiting':'off',image:body.image?'waiting':'off'}};
      if(body?.action==='cancel')run.state='cancelled';reads++;
      return res.end(JSON.stringify({ok:true,owner_user_id:1,state:testState()}));
    }
    return res.end('{"ok":false}');
  }
  const file=path.basename(u.pathname);
  if(/^(agent-orb|agent-eyes-core|agent-composer-v1|agent-phone-shell-v1|phone-reply-composer-v1|phone-test-mode-v1)\.(js|css)$/.test(file)){
    res.setHeader('Content-Type',file.endsWith('.js')?'text/javascript':'text/css');return res.end(fs.readFileSync(path.join(root,file)));
  }
  res.setHeader('Content-Type','text/html');
  if(u.pathname==='/companion')return res.end('<!doctype html><title>Credential-only companion</title><p>Companion app</p>');
  const shell={endpoint:'/api/agent-phone-shell-v1.php',reply_endpoint:'/api/reply',owner_id:1,csrf:'csrf-1',binding:'binding-1',enabled:true,admin_surface:false,voice_enabled:false};
  res.end(`<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Phone Tracking fixture</title>
  <link rel="stylesheet" href="/agent-orb.css"><link rel="stylesheet" href="/agent-composer-v1.css"><link rel="stylesheet" href="/phone-test-mode-v1.css">
  <style>body{margin:0;font:15px system-ui;background:#f4f6f7}main{padding:24px;min-height:800px}.vp3-phone-header{display:flex;gap:12px;padding:12px}#vp3PhoneWorkspace{position:absolute;right:0;top:0}</style>
  <main><h1>Phone Tracking</h1><p>Connected phones</p></main><section id="vp3PhoneWorkspace"><header class="vp3-phone-header"><button type="button">Close Phone</button></header></section>
  <script>window.VP3_AGENT_PHONE_SHELL_V1=${JSON.stringify(shell)};window.normalSends=[];window.spoken=[];
  window.STONEFELLOW_NOTIFICATION_CENTER={announceWhen:(text,allowed)=>{if(allowed())spoken.push(text)}};
  window.VP3_ORB_ADAPTER={ownerKey:'1',chatUrl:'/companion',state:()=>({state:'idle'}),isMainChat:()=>false,busy:()=>false,stop(){},listen(){},submitDraft(text){normalSends.push(text);return true;}};
  window.VP3_PHONE_TEST_MODE_V1={endpoint:'/api/test-mode',owner_id:1,agent_id:7,csrf:'csrf-1',binding:'binding-1'};</script>
  <script src="/agent-eyes-core.js" defer></script><script src="/agent-orb.js" defer></script><script src="/phone-reply-composer-v1.js" defer></script><script src="/agent-phone-shell-v1.js" defer></script><script src="/phone-test-mode-v1.js" defer></script>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const base='http://127.0.0.1:'+server.address().port;
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const context=await browser.newContext({viewport:{width:1360,height:900}}),page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));let checks=0;
const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
try{
  await page.goto(base+'/phone-tracking');await page.bringToFront();
  const input=page.locator('.vp3-agent-composer textarea'),banner=page.getByRole('region',{name:'Reply to connected phone'}),card=page.getByRole('region',{name:'Personal phone activity'});
  await input.waitFor();await input.fill('Keep my Agent draft');
  await page.waitForTimeout(2350);
  assert.deepEqual(requests.filter(r=>r.body?.action==='tab').map(r=>r.body.sequence),[1,2],'a busy tab retries once before the next heartbeat');
  notices=[{id:7,message_id:72,conversation_id:12,agent_id:7,sender_name:'Dave',message:'Meet me by the north door. <img src=x onerror=alert(1)>',speech:'Message from Dave: Meet me by the north door.',reply:action,url:'/notifications.php?open=7'}];
  await page.evaluate(()=>VP3AgentPhoneShellV1.refresh());
  await check('actual phone message and approved sender appear with a Reply action',async()=>{await card.getByRole('button',{name:'Reply',exact:true}).waitFor();assert.match(await card.innerText(),/Message from Dave/);assert.match(await card.innerText(),/north door/);assert.equal(await card.locator('img').count(),0);await page.waitForFunction(()=>spoken.length===1);assert.match(await page.evaluate(()=>spoken[0]),/Message from Dave: Meet me/);});
  await card.getByRole('button',{name:'Reply',exact:true}).click();
  await check('Reply mode sits above the real Orb footer with an explicit recipient',async()=>{await banner.waitFor();assert.equal(await input.getAttribute('placeholder'),'Enter message to Dave…');assert.equal(await input.inputValue(),'');const b=await banner.boundingBox(),f=await page.locator('.vp3-agent-composer').boundingBox();assert.ok(b.y+b.height<=f.y);});
  await input.fill('My direct reply');await input.press('Enter');
  await check('Enter submits the exact native phone association and restores the Agent draft',async()=>{await banner.waitFor({state:'hidden'});assert.equal(await input.inputValue(),'Keep my Agent draft');const sent=requests.find(r=>r.path==='/api/reply');assert.deepEqual(sent.body,{action:'reply',device_id:device,request_id:request,agent_id:7,conversation_id:12,message:'My direct reply'});assert.equal(sent.headers['x-csrf-token'],'csrf-1');assert.deepEqual(await page.evaluate(()=>normalSends),[]);assert.equal(await page.locator('iframe').count(),0);});
  await page.evaluate(a=>VP3PhoneReplyComposer.begin(a,'Dave','Another phone message'),{...action,message_id:73});await input.fill('Keep this phone draft');await banner.getByRole('button',{name:'Cancel reply'}).click();
  await check('Cancel preserves both Agent draft and the separate phone draft',async()=>{assert.equal(await input.inputValue(),'Keep my Agent draft');await page.evaluate(a=>VP3PhoneReplyComposer.begin(a,'Dave'),{...action,message_id:73});assert.equal(await input.inputValue(),'Keep this phone draft');});
  replyMode='lost';await input.press('Enter');await banner.getByText(/Delivery could not be confirmed/).waitFor();
  const before=requests.filter(r=>r.path==='/api/reply').at(-1).body;replyMode='ok';await input.press('Enter');await banner.waitFor({state:'hidden'});
  await check('lost reply acknowledgement keeps text and retries the same native request',async()=>{assert.deepEqual(requests.filter(r=>r.path==='/api/reply').at(-1).body,before);assert.equal(await input.inputValue(),'Keep my Agent draft');});
  replyMode='denied';await page.evaluate(a=>VP3PhoneReplyComposer.begin(a,'Dave'),{...action,message_id:74});await input.fill('Do not lose this reply');await input.press('Enter');await banner.getByText(/This connection changed/).waitFor();
  await check('revoked connection leaves typed text intact without invoking the Agent',async()=>{assert.equal(await input.inputValue(),'Do not lose this reply');assert.deepEqual(await page.evaluate(()=>normalSends),[]);});
  await banner.getByRole('button',{name:'Cancel reply'}).click();replyMode='ok';
  await page.evaluate(a=>VP3PhoneReplyComposer.begin(a,'Dave'),{...action,message_id:75});await input.fill('Context-bound phone draft');
  await page.evaluate(()=>dispatchEvent(new Event('stonefellow:chat-context-changing')));
  await check('changing Chat context cancels recipient mode and restores normal draft',async()=>{assert.equal(await banner.isHidden(),true);assert.equal(await input.inputValue(),'Keep my Agent draft');});
  for(const width of [320,390,1360]){
    await page.setViewportSize({width,height:800});await page.evaluate(a=>VP3PhoneReplyComposer.begin(a,'Dave','Meet me by the north door.'),{...action,message_id:76});
    await input.fill('A multiline phone reply\nwith a second line');const b=await banner.boundingBox();assert.ok(b.x>=-1&&b.x+b.width<=width+1);assert.ok(b.y>=0);await page.screenshot({path:path.join(root,'tests/artifacts','phone-reply-footer-'+width+'.png')});await banner.getByRole('button',{name:'Cancel reply'}).click();
  }
  await check('reply banner and real composer fit desktop, 390px and 320px widths',async()=>{assert.deepEqual(errors,[]);});
  await page.getByRole('button',{name:'TEST MODE',exact:true}).click();const panel=page.getByRole('dialog',{name:'Background TEST MODE'});
  await panel.getByLabel('Your admin phone number',{exact:true}).waitFor();
  await check('TEST MODE exposes the server runner and optional companion request/image controls',async()=>{assert.equal(await panel.getByLabel('Send a confirmation request to this companion app').isChecked(),false);assert.equal(await panel.getByLabel('Generate one test image and send it to this companion Inbox').isChecked(),false);assert.equal(await panel.getByRole('button',{name:'Arm TEST MODE'}).isDisabled(),true);assert.equal(await panel.getByLabel('Talk with my Agent during this test (up to 3 minutes)').isChecked(),false);assert.match(await panel.innerText(),/Request alerts are separate/);await panel.getByText('Server worker setup',{exact:true}).click();assert.match(await panel.innerText(),/phone-test-mode-worker.php/);});
  const number=panel.getByLabel('Your admin phone number',{exact:true});await number.fill('+16025550888');const readsBefore=reads;await page.waitForFunction(()=>true);await new Promise(resolve=>setTimeout(resolve,5200));
  await check('status polling preserves typed setup fields and input focus',async()=>{assert.ok(reads>readsBefore);assert.equal(await number.inputValue(),'+16025550888');assert.equal(await number.evaluate(n=>n===document.activeElement),true);});
  await number.fill('+16025550999');await panel.getByLabel('Send a confirmation request to this companion app').check();await panel.getByLabel('Generate one test image and send it to this companion Inbox').check();
  await panel.getByLabel('Talk with my Agent during this test (up to 3 minutes)').check();await panel.getByLabel(/^This is my number/).check();await panel.getByRole('button',{name:'Arm TEST MODE',exact:true}).click();
  await panel.getByText('Latest test: waiting tabs',{exact:true}).waitFor();
  await check('arming grants only one selected number, companion and explicit image/request steps',async()=>{const armed=requests.filter(r=>r.body?.action==='arm');assert.equal(armed.length,1);assert.equal(armed[0].body.device_id,device);assert.equal(armed[0].body.image,true);assert.equal(armed[0].body.conversation,true);assert.equal(armed[0].body.request,true);assert.equal(armed[0].body.mode,'TEST MODE');assert.equal(armed[0].body.phone_revision,1);assert.equal(requests.some(r=>/Calls.json|images/.test(r.path)),false);});
  await panel.getByRole('button',{name:'Cancel pending test'}).click();await panel.getByText('Latest test: cancelled',{exact:true}).waitFor();
  for(const width of [320,390,1360]){await page.setViewportSize({width,height:800});const b=await panel.boundingBox();assert.ok(b.x>=0&&b.x+b.width<=width);assert.equal(await panel.evaluate(n=>n.scrollWidth<=n.clientWidth+1),true);await page.screenshot({path:path.join(root,'tests/artifacts','phone-test-mode-'+width+'.png')});}
  await check('test dialog fits phone and desktop with one scrolling surface',async()=>{assert.deepEqual(errors,[]);});
  await panel.getByRole('button',{name:'Close',exact:true}).click();
  await page.evaluate(()=>{window.STONEFELLOW_CHAT={userId:1,agentId:7};window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>12,isReady:()=>true};const t=document.createElement('div');t.id='chatThread';t.dataset.view='chat';t.textContent='Current private Chat';document.body.append(t);});
  const speechBefore=await page.evaluate(()=>spoken.length);notices=[{id:9,message_id:90,conversation_id:12,agent_id:7,sender_name:'Dave',message:'Yes, I received the image.',speech:'Reply from Dave: Yes, I received the image.',url:'/notifications.php?open=9'}];
  await page.evaluate(()=>VP3AgentPhoneShellV1.refresh());
  await check('visible current Chat gets the actual reply announcement without a duplicate notification card',async()=>{await page.waitForFunction(n=>spoken.length===n+1,speechBefore);assert.equal(await card.isHidden(),true);assert.match(await page.evaluate(()=>spoken.at(-1)),/Reply from Dave: Yes, I received the image/);});
  const companion=await context.newPage();await companion.goto(base+'/companion');await companion.close();
  const tabs=requests.filter(r=>r.body?.action==='tab');assert.ok(tabs.length);assert.equal(new Set(tabs.map(r=>r.body.tab_id)).size,1,'credential-only companion does not register an owner tab');
  await page.close();await new Promise(resolve=>setTimeout(resolve,200));
  await check('page close sends an ordered close signal while companion stays outside workspace presence',async()=>{const rows=requests.filter(r=>r.body?.action==='tab');assert.equal(rows.at(-1).body.closed,true);assert.ok(rows.at(-1).body.sequence>rows[0].body.sequence);});
  console.log('PHONE_TEST_MODE_BROWSER_V1=PASS ('+checks+' cases)');
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
