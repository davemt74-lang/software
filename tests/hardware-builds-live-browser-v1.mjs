import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {spawn} from 'node:child_process';
import {randomUUID,randomBytes} from 'node:crypto';
import {createServer} from 'node:net';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(new URL('..',import.meta.url).pathname),tmp=await fs.mkdtemp(path.join(os.tmpdir(),'vp3-live-kit-'));
const probe=createServer();await new Promise(r=>probe.listen(0,'127.0.0.1',r));const port=probe.address().port;await new Promise(r=>probe.close(r));
const origin='http://127.0.0.1:'+port;
const server=spawn(process.env.PHP_BINARY||'php',['-S','127.0.0.1:'+port,'-t',root,root+'/tests/fixtures/hardware-device-router-v1.php'],{env:{...process.env,STRIPE_SECRET_KEY:'',VP3_HARDWARE_STRIPE_WEBHOOK_SECRET:'',VP3_HARDWARE_STORE_TEST_DB:tmp+'/live.sqlite'},stdio:['ignore','pipe','pipe']});
let logs='',browser,page;server.stdout.on('data',v=>logs+=v);server.stderr.on('data',v=>logs+=v);
const checks=[],errors=[];const check=(value,label)=>{assert.ok(value,label);checks.push(label);};
const artifacts=root+'/artifacts/hardware-builds-live';await fs.mkdir(artifacts,{recursive:true});
async function owner(action,data={}){
 const response=await page.request.post(origin+'/api/hardware-owned-devices-v1.php',{headers:{'X-VP3-Working-Attention':'fixture-store-binding-2'},data:{owner_id:2,csrf_token:'fixture-store-token-2',action,...data}});
 const result=await response.json();assert.equal(response.status(),200,JSON.stringify(result));return result;
}
async function device(action,data={},grant=null){
 const response=await page.request.post(origin+'/api/device-link-v1.php',{headers:grant?{Authorization:'Bearer '+grant.credential,...(grant.session_token?{'X-VP3-Device-Session':grant.session_token}:{})}:{},data:{protocol:'vp3.device.v1',action,...data}});
 const result=await response.json();assert.equal(response.status(),200,JSON.stringify(result));return result;
}
async function paired(unit,kind='physical'){
 const verifier=randomBytes(32).toString('hex'),pair=await device('pair_start',{profile:unit.profile,kind,verifier});
 await owner('pair_approve',{code:pair.code,pairing_id:pair.pairing_id,profile:unit.profile,kind,name:'Office kit',unit_id:unit.id});
 const grant=await device('pair_exchange',{pairing_id:pair.pairing_id,verifier,request_id:randomUUID()});
 Object.assign(grant,await device('open',{device_id:grant.device_id,installation_id:grant.installation_id,policy_revision:grant.policy_revision,request_id:randomUUID(),boot_id:randomUUID()},grant));
 grant.sequence=1;return grant;
}
async function report(grant,{state='ready',link='connected',simulated=false}={}){
 const components={controller:{state:link==='disconnected'?'unavailable':'ready'},microphone:{state:'unknown'},speaker:{state:link==='disconnected'?'unknown':state,...(state==='error'?{error_code:'codec_unavailable'}:{})},power:{state:'unknown'}};
 await device('event',{message:{protocol:'vp3.device.v1',message_id:randomUUID(),device_id:grant.device_id,installation_id:grant.installation_id,session_id:grant.session_id,message_type:'device.state.report',sequence:grant.sequence++,timestamp:new Date().toISOString(),policy_revision:grant.policy_revision,payload:{firmware_version:simulated?'simulated':'0.1.0',sdk_version:'vp3-homeserver-usb-diagnostics-1',source:simulated?'simulation':'usb_driver',board_link:simulated?'unverified':link,components}}},grant);
}
try{
 let ready=false;for(let i=0;i<160;i++){try{const r=await fetch(origin+'/fixture/hardware-owned?hardware_owned=1&owner=2');const body=await r.text();if(r.ok&&body.includes('vp3HardwareOwnedTemplate')){ready=true;break;}}catch{}await new Promise(r=>setTimeout(r,50));}
 assert.ok(ready,logs.slice(-2000));
 browser=await chromium.launch({headless:true,args:['--no-sandbox',...(process.env.VP3_BROWSER_SINGLE_PROCESS==='1'?['--no-zygote','--single-process']:[])],...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
 page=await browser.newPage({viewport:{width:1440,height:1050}});page.setDefaultTimeout(15000);page.on('pageerror',e=>errors.push(e.message));
 await page.goto(origin+'/fixture/hardware-owned?hardware_owned=1&owner=2');
 await page.locator('[data-hardware-unit-id]').first().waitFor();
 const units=(await owner('list')).units.filter(r=>r.profile==='audio-starter-v1');assert.equal(units.length,2);
 const a=await paired(units[0]),b=await paired(units[1]);await report(a,{state:'error'});await report(b);
 await page.evaluate(()=>window.VP3HardwareBuildsV1.open());
 const panel=page.locator('#vp3HardwareBuildsCanvas'),unit=panel.locator('#vhs-live-unit'),installation=panel.locator('#vhs-live-installation');
 await unit.locator('option[value="'+units[0].id+'"]').waitFor({state:'attached'});
 check(await panel.locator('.scene [data-live-state]').count()===0,'Planning view never inherits another kit’s diagnostic readings');
 await unit.selectOption(units[0].id);
 check(await panel.locator('.scene [data-live-state]').count()===0,'Selecting a purchased unit still requires its exact installation');
 const baseline=await panel.locator('#vp3-hardware-studio').evaluate(e=>JSON.stringify(e.vp3BuildExplorer.getDraft()));
 await installation.selectOption(a.installation_id);
 await panel.locator('.scene [data-part=speaker][data-live-state=error]').waitFor();
 await panel.locator('[data-live-component=speaker]').click();
 await panel.locator('[data-diagnostic-component=speaker][data-live-state=error]').waitFor();
 check((await panel.locator('#vhs-detail').innerText()).includes('codec_unavailable'),'Clicking a diagram component exposes its actual bounded driver error');
 check((await panel.locator('#vhs-live-status').innerText()).includes('HomeServer USB driver report'),'The diagram identifies the gateway report source');
 check((await panel.locator('#vhs-live-status').innerText()).includes('Physical function unverified'),'Driver reports explicitly preserve physical acceptance as unverified');
 check(await panel.locator('#vp3-hardware-studio').evaluate(e=>JSON.stringify(e.vp3BuildExplorer.getDraft()))===baseline,'Live overlays do not write saved/manual build state');
 await unit.selectOption(units[1].id);await installation.selectOption(b.installation_id);
 await panel.locator('.scene [data-part=speaker][data-live-state=ready]').waitFor();
 check(await installation.locator('option').count()===2,'A second identical kit offers only its own installation');
 await report(b,{link:'disconnected'});await panel.locator('#vhs-live-refresh').click();
 await panel.locator('.scene [data-part=speaker][data-live-state=unknown]').waitFor();
 check((await panel.locator('#vhs-live-status').innerText()).includes('Board link: disconnected'),'An online gateway exposes a disconnected board without green components');
 await report(b);await panel.locator('#vhs-live-refresh').click();await panel.locator('.scene [data-part=speaker][data-live-state=ready]').waitFor();
 check(true,'Only a fresh board report restores readiness after USB recovery');
 await page.request.post(origin+'/fixture/device-control',{data:{action:'report_stale',id:b.device_id}});await panel.locator('#vhs-live-refresh').click();
 await panel.locator('.scene [data-part=speaker][data-live-state=unknown]').waitFor();
 check((await panel.locator('#vhs-live-status').innerText()).includes('No fresh report'),'Fresh gateway contact cannot preserve a stale component report');
 await report(b);await panel.locator('#vhs-live-refresh').click();await panel.locator('.scene [data-part=speaker][data-live-state=ready]').waitFor();
 const aged=(await owner('list')).devices.find(r=>r.id===b.device_id);
 await panel.locator('#vp3-hardware-studio').evaluate((e,row)=>{const now=new Date();row.last_report=new Date(now.getTime()-89000).toISOString();e.vp3BuildExplorer.setDiagnostics(row,now.toISOString());},aged);
 await panel.locator('.scene [data-part=speaker][data-live-state=unknown]').waitFor({timeout:5000});
 check(true,'The client watchdog expires component readiness even between successful refreshes');
 await panel.locator('#vhs-live-refresh').click();await panel.locator('.scene [data-part=speaker][data-live-state=ready]').waitFor();
 const row=(await owner('list')).devices.find(r=>r.id===b.device_id);
 await owner('revoke',{id:b.device_id,expected_revision:row.revision});await panel.locator('#vhs-live-refresh').click();
 await panel.locator('.scene [data-part=speaker][data-live-state=unknown]').waitFor();check(true,'Revocation immediately withdraws the selected installation’s readiness');
 const simulated=await paired(units[1],'simulated');await report(simulated,{simulated:true});await panel.locator('#vhs-live-refresh').click();
 await installation.locator('option[value="'+simulated.installation_id+'"]').waitFor({state:'attached'});await installation.selectOption(simulated.installation_id);await panel.locator('[data-live-component=speaker]').click();
 check((await panel.locator('#vhs-live-status').innerText()).startsWith('SIMULATION')&&(await panel.locator('#vhs-detail').innerText()).includes('Simulated ready'),'Simulated serial boards remain visibly labeled on the real diagram');
 const diagnostics=panel.getByRole('region',{name:'Live kit diagnostics',exact:true});
 for(const [name,width]of[['desktop',1440],['tablet',768],['mobile',390]]){
  await page.setViewportSize({width,height:1050});await diagnostics.scrollIntoViewIfNeeded();await page.screenshot({path:artifacts+'/'+name+'.png',fullPage:true});
  const layout=await panel.evaluate(e=>({horizontal:e.scrollWidth>e.clientWidth+1||document.documentElement.scrollWidth>innerWidth+1,nested:[...e.querySelectorAll('*')].filter(n=>!['TEXTAREA','SELECT'].includes(n.tagName)&&['auto','scroll'].includes(getComputedStyle(n).overflowY)&&n.scrollHeight>n.clientHeight+1).length}));
  check(!layout.horizontal&&layout.nested===0,name+' diagnostics fit without horizontal overflow or nested scrolling');
  check(await page.locator('#chatInput').isVisible(),name+' preserves the existing Agent composer');
 }
 await panel.locator('.studio-stage').scrollIntoViewIfNeeded();await page.screenshot({path:artifacts+'/mobile-diagram.png',fullPage:true});
 await panel.locator('#vhs-board').selectOption('s31');
 await page.waitForFunction(()=>!document.querySelector('.scene [data-live-state]'));
 check(await unit.inputValue()===''&&await panel.locator('.scene [data-live-state]').count()===0,'Changing board configuration clears installation selection and all overlays');
 const screenUnit=(await owner('list')).units.find(r=>r.profile==='screen-camera-starter-v1'),screen=await paired(screenUnit);
 await device('event',{message:{protocol:'vp3.device.v1',message_id:randomUUID(),device_id:screen.device_id,installation_id:screen.installation_id,session_id:screen.session_id,message_type:'device.state.report',sequence:screen.sequence++,timestamp:new Date().toISOString(),policy_revision:screen.policy_revision,payload:{firmware_version:'0.3.1',sdk_version:'vp3-homeserver-usb-diagnostics-1',source:'usb_driver',board_link:'connected',components:Object.fromEntries(['controller','microphone','speaker','display','touch','camera','power'].map(id=>[id,{state:id==='power'?'unknown':id==='camera'?'unavailable':'ready'}]))}}},screen);
 await panel.locator('#vhs-live-refresh').click();await unit.selectOption(screenUnit.id);await installation.selectOption(screen.installation_id);
 await panel.locator('[data-live-component=touch]').click();await panel.locator('[data-diagnostic-component=touch][data-live-state=ready]').waitFor();
 check(await panel.locator('[data-diagnostic-component=display][data-live-state=ready]').count()===1,'LCD inspector separates display and touch driver reports');
 await panel.locator('[data-live-component=microphone]').click();check(await panel.locator('[data-diagnostic-component=microphone][data-live-state=ready]').count()===1,'Board inspector exposes microphone readiness independently of controller status');
 await panel.locator('[data-live-component=camera]').click();await panel.locator('[data-diagnostic-component=camera][data-live-state=unavailable]').waitFor();
 check(true,'A camera driver failure remains visible without starting camera capture');
 await panel.locator('#vhs-board').selectOption('lyrat');await unit.selectOption(units[0].id);await installation.selectOption(a.installation_id);
 await panel.locator('.scene [data-part=speaker][data-live-state=error]').waitFor();
 await page.route('**/api/hardware-owned-devices-v1.php',route=>route.fulfill({status:503,json:{ok:false}}));await panel.locator('#vhs-live-refresh').click();
 await panel.locator('#vhs-live-status').getByText('Current diagnostics unavailable.',{exact:false}).waitFor();
 check(await panel.locator('.scene [data-live-state]').count()===0&&await unit.isDisabled()&&await installation.isDisabled(),'A failed refresh clears cached readings and cannot misreport unknown inventory as unpaired');
 await page.unroute('**/api/hardware-owned-devices-v1.php');await panel.locator('#vhs-live-refresh').click();await panel.locator('.scene [data-part=speaker][data-live-state=error]').waitFor();
 await page.evaluate(()=>{window.STONEFELLOW_CHAT.userId=3;});await page.waitForTimeout(1100);
 check(await panel.count()===0,'Owner context withdrawal disposes the live diagram and polling');
 await page.goto(origin+'/fixture/hardware-owned?owner=3');await page.evaluate(()=>window.VP3HardwareBuildsV1.open());await page.locator('#vhs-live-status').getByText('No purchased kit matches',{exact:false}).waitFor();
 check(await page.locator('.scene [data-live-state]').count()===0,'Another account cannot reuse the previous installation or readings');
 check(errors.length===0,'No uncaught JavaScript errors: '+errors.join('; '));
 console.log('HARDWARE_BUILDS_LIVE_BROWSER_V1=PASS checks='+checks.length+'\n'+checks.map(v=>'  '+v).join('\n'));
}catch(error){console.error(logs.slice(-2500));throw error;}
finally{await browser?.close();server.kill('SIGTERM');await fs.rm(tmp,{recursive:true,force:true});}
