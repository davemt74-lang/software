import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {spawn} from 'node:child_process';
import {createServer} from 'node:net';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),tmp=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-device-browser-'));
const probe=createServer();await new Promise(r=>probe.listen(0,'127.0.0.1',r));const port=probe.address().port;await new Promise(r=>probe.close(r));
const origin='http://127.0.0.1:'+port;
const server=spawn(process.env.PHP_BINARY||'php',['-S','127.0.0.1:'+port,'-t',root,root+'/tests/fixtures/hardware-device-router-v1.php'],{env:{...process.env,STRIPE_SECRET_KEY:'',VP3_HARDWARE_STRIPE_WEBHOOK_SECRET:'',VP3_HARDWARE_STORE_TEST_DB:tmp+'/device.sqlite'},stdio:['ignore','pipe','pipe']});
let logs='',browser;server.stdout.on('data',v=>logs+=v);server.stderr.on('data',v=>logs+=v);
const results=[],errors=[],wire=[];const check=(ok,label)=>{assert.ok(ok,label);results.push(label);};
const artifacts=root+'/artifacts/hardware-device';await fs.mkdir(artifacts,{recursive:true});
try{
 let ready=false;for(let i=0;i<160;i++){try{const r=await fetch(origin+'/fixture/hardware-owned?hardware_owned=1&owner=2');const body=await r.text();if(r.ok&&body.includes('vp3HardwareOwnedTemplate')){ready=true;break;}if(body.includes('Fatal error'))throw new Error(body.slice(-1800));}catch(error){if(String(error).includes('Fatal error'))throw error;}await new Promise(r=>setTimeout(r,50));}
 assert.ok(ready,'Isolated device fixture did not start: '+logs.slice(-1200));
 browser=await chromium.launch({headless:true,args:['--no-sandbox',...(process.env.VP3_BROWSER_SINGLE_PROCESS==='1'?['--no-zygote','--single-process']:[])],...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
 const page=await browser.newPage({viewport:{width:1440,height:1050}});page.on('pageerror',e=>errors.push(e.message));
 page.on('request',r=>{if(r.url().endsWith('/api/device-link-v1.php')){const p=r.postDataJSON();wire.push({action:p?.action,type:p?.message?.message_type});}});
 await page.goto(origin+'/fixture/hardware-owned?hardware_owned=1&owner=2');
 const panel=page.locator('#vp3HardwareOwnedCanvas'),kit=panel.locator('[data-kit-connections]');
 await kit.getByText('No device is paired yet.',{exact:false}).waitFor();
 check(await page.locator('#chatInput').isVisible(),'Connection cards retain the existing Agent composer');
 await kit.getByRole('button',{name:'Start simulated Audio Starter',exact:true}).click();
 const audio=kit.locator('[data-device-id]').filter({has:page.getByRole('heading',{name:'Audio Starter simulation',exact:true})});
 await audio.locator('[data-component-id="controller"][data-component-state="ready"]').waitFor();
 check(await audio.getAttribute('data-connection-state')==='connected','Simulator completes actual pairing, verifier exchange, session and readiness report');
 check((await audio.innerText()).includes('Simulated device')&&(await audio.innerText()).includes('no physical microphone'),'Simulation is explicitly labeled and never presented as a physical microphone test');
 await kit.getByRole('button',{name:'Start simulated Screen + Camera Starter',exact:true}).click();
 const screen=kit.locator('[data-device-id]').filter({has:page.getByRole('heading',{name:'Screen + Camera Starter simulation',exact:true})});
 await screen.locator('[data-component-id="camera"]').waitFor();
 check(await kit.locator('[data-device-id]').count()===2,'Two distinct kit profiles connect without merging identities');
 check(await screen.locator('[data-component-id]').count()===7,'Screen profile exposes stable controller, microphone, speaker, display, touch, camera and power IDs');
 check(!wire.some(r=>/capture|record|play|camera|microphone/.test(r.action||'')),'Simulator never invokes a sensor or physical action');
 await audio.getByRole('button',{name:'Test connection',exact:true}).click();
 await audio.getByText('Connection test passed',{exact:true}).waitFor({timeout:20000});
 const receipt=await page.request.post(origin+'/fixture/device-control',{data:{action:'messages'}});const messages=(await receipt.json()).messages;
 check(messages.length===1&&messages[0].role==='assistant','Real device acknowledgement writes one canonical private Chat message');
 const context=JSON.parse(messages[0].context_json);
 check(context.device_connection_test_v1.kind==='simulated'&&context.device_connection_test_v1.physical_verified===false,'Chat receipt preserves source identity and physical-unverified status');
 check(wire.some(r=>r.type==='announcement.acknowledge'),'Acknowledgement traverses the actual device HTTP endpoint');
 await audio.getByRole('button',{name:'Simulate speaker error',exact:true}).click();
 await audio.locator('[data-component-id="speaker"][data-component-state="error"]').waitFor({timeout:15000});
 check((await audio.innerText()).includes('simulated_codec_error'),'An authenticated component failure updates its live diagnostic card');
 await audio.getByRole('button',{name:'Restore simulated speaker',exact:true}).click();
 await audio.locator('[data-component-id="speaker"][data-component-state="ready"]').waitFor({timeout:15000});
 check(true,'A fresh component report clears a recovered simulated failure');
 for(const [name,width]of[['desktop',1440],['tablet',768],['mobile',390]]){
  await page.setViewportSize({width,height:1050});await panel.evaluate(e=>e.scrollTop=0);await page.screenshot({path:artifacts+'/'+name+'.png',fullPage:true});
  const layout=await panel.evaluate(e=>({horizontal:e.scrollWidth>e.clientWidth+1||document.documentElement.scrollWidth>innerWidth+1,nested:[...e.querySelectorAll('*')].filter(n=>!['TEXTAREA','SELECT'].includes(n.tagName)&&['auto','scroll'].includes(getComputedStyle(n).overflowY)&&n.scrollHeight>n.clientHeight+1).length}));
  check(!layout.horizontal&&layout.nested===0,name+' cards fit without horizontal overflow or nested scrollbars');
  check(await page.locator('#chatInput').isVisible(),name+' retains the original Chat composer');
 }
 await audio.getByRole('button',{name:'Revoke connection',exact:true}).click();
 await page.waitForFunction(()=>[...document.querySelectorAll('[data-device-id]')].some(e=>e.querySelector('h4')?.textContent==='Audio Starter simulation'&&e.dataset.connectionState==='revoked'));
 check(await audio.locator('[data-component-state="ready"]').count()===0,'Revocation clears current component readiness');
 check(await screen.getAttribute('data-connection-state')==='connected','Revoking one kit preserves the other kit connection');
 const html=await panel.innerHTML();check(!html.includes('vp3kit_')&&!html.includes('vp3sess_'),'Credentials and session secrets are absent from the rendered interface');
 await page.locator('#chatThread [data-chat-message-id="'+messages[0].id+'"]').waitFor({state:'attached'});
 check(await page.locator('#chatThread [data-chat-message-id="'+messages[0].id+'"]').count()===1,'Canonical Chat renders the acknowledged receipt exactly once');
 await panel.getByRole('button',{name:'Close My hardware',exact:true}).click();await page.waitForTimeout(250);
 check(!(await page.locator('#vp3HardwareOwnedCanvas').count()),'Closing My hardware disposes its simulator UI');
 check(await page.locator('#chatThread [data-chat-message-id="'+messages[0].id+'"]').isVisible(),'Saved connection receipt is visible when returning to Chat');
 await page.goto(origin+'/fixture/hardware-owned?hardware_owned=1&owner=3');
 await panel.locator('[data-kit-connections]').getByText('No device is paired yet.',{exact:false}).waitFor();
 check(!(await panel.innerText()).includes('Audio Starter simulation'),'A different account cannot inherit device cards or simulator credentials');
 check(errors.length===0,'No uncaught browser errors: '+errors.join('; '));
 console.log('HARDWARE_DEVICE_BROWSER_V1=PASS checks='+results.length+'\n'+results.map(r=>'  '+r).join('\n'));
}catch(error){console.error('Fixture tail: '+logs.slice(-3000));throw error;}
finally{await browser?.close();server.kill('SIGTERM');await fs.rm(tmp,{recursive:true,force:true});}
