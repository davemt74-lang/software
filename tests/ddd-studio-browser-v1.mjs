// Cloud main and HomeServer R7 use the same public entry point. All requests are
// intercepted locally. No camera, profile, server, external file or secrets needed.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const origin='https://studio.test';
const asset=name=>readFile(new URL('../'+name,import.meta.url));
const allowed=new Set(['chat-ddd-live-v1.css','assets/ddd-human-v1.glb','assets/ddd-room-v1/studio.glb',
 ...['ddd-wire-v1.js','ddd-editor-v1.js','ddd-editor-v1.css','ddd-body-v1.js','ddd-rig-v1.js',
   'ddd-studio-reference-v1.js','ddd-studio-replay-v1.js','ddd-studio-trial-v1.css','ddd-studio-trial-v1.js',
   'ddd-room-view-v1.js','ddd-room-motion-v1.js'].map(n=>'modules/'+n)]);
const trial='dialog[aria-label="Studio 01 sample room"]';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
 args:process.env.STUDIO_CPU?['--disable-webgl']:['--enable-unsafe-swiftshader']});
try{
 const page=await browser.newPage({viewport:{width:1280,height:800},reducedMotion:'reduce'});
 const failures=[],reads=[];
 let damage=false,hold=null;
 page.setDefaultTimeout(12000);
 page.on('pageerror',e=>failures.push(String(e)));
 page.on('download',()=>failures.push('unrequested export'));
 page.on('worker',()=>failures.push('unexpected worker'));
 await page.route('**/*',async route=>{
  const req=route.request(),url=new URL(req.url()),path=url.pathname.slice(1);
  if(url.origin!==origin||req.method()!=='GET'||path&&!allowed.has(path)){
   failures.push(req.method()+' '+url.pathname);return route.abort();
  }
  if(!path)return route.fulfill({contentType:'text/html',body:`<!doctype html>
   <meta name="viewport" content="width=device-width, initial-scale=1">
   <link rel="stylesheet" href="/chat-ddd-live-v1.css">
   <style>body{margin:0}.ddd{container-type:inline-size}.ddd-stage{position:relative;height:430px}</style>
   <div id="ddd" class="ddd"><div class="ddd-stage"><div class="ddd-body"></div></div></div><dialog id="panel"></dialog>`});
  reads.push(path);
  const body=await asset(path);
  if(path.endsWith('studio.glb')){
   if(damage)body[body.length-1]^=1;
   if(hold)await hold;
  }
  return route.fulfill({body,contentType:path.endsWith('css')?'text/css':path.endsWith('js')?'text/javascript':'model/gltf-binary'});
 });
 await page.goto(origin);
 await page.evaluate(async()=>{
  window.cid=80;
  window.STONEFELLOW_CHAT={userId:19,profileId:'first'};
  window.mode='absent';
  window.interference=[];
  window.session=new AbortController();
  const root=document.getElementById('ddd'),panel=document.getElementById('panel');
  const source=()=>({capture_id:34,pose_only:mode==='pose',context:{owner_user_id:19,agent_id:2,conversation_id:80}});
  const unexpected=name=>()=>{interference.push(name);throw Error(name)};
  const eyes={
   motionSource:()=>['allowed','pose','mirror'].includes(mode)?source():null,
   isActive:()=>['allowed','pose','mirror','busy'].includes(mode),
   diagnostics:()=>({state:mode==='busy'?'starting':'off'}),
   isPoseCamera:()=>mode==='pose',isLocalPreview:()=>mode==='mirror',
   detectBodyFrame:unexpected('capture'),start:unexpected('start'),stop:unexpected('stop'),
   openMirror:unexpected('mirror'),detectMotionFrame:unexpected('pose')
  };
  Object.defineProperty(window,'VP3AgentEyes',{get:()=>mode==='absent'?undefined:eyes});
  Object.defineProperty(navigator,'mediaDevices',{get:()=>mode==='absent'?undefined:{
   getUserMedia:unexpected('camera'),enumerateDevices:unexpected('devices')
  }});
  window.paired={online:true};
  const {mountWire}=await import('/modules/ddd-wire-v1.js?build=01');
  await mountWire({root,panel,signal:session.signal,requestDraw(){},asset:s=>'/'+s+'?build=01',
   options:{live:()=>true,agentId:2,conversationId:80}});
  localStorage.setItem('vp3.studio01.draft','untrusted prior edit');
  for(const name of ['setItem','removeItem','clear'])Storage.prototype[name]=unexpected('storage.'+name);
  for(const type of ['room','tracky:room','vp3:presence','vp3:notification','vp3:room'])
   window.addEventListener(type,unexpected(type));
  window.BroadcastChannel=class{constructor(){unexpected('broadcast')()}};
  navigator.sendBeacon=unexpected('beacon');
 });
 const entry=page.locator('[data-studio01]'),map=page.locator('[data-room]'),view=page.locator(trial);
 const get=s=>view.locator(s);
 const ready=async()=>{await entry.click();await view.getByText('Sample verified').waitFor()};
 const close=async()=>{await get('#backBtn').click();await view.waitFor({state:'detached'})};
 const label=()=>get('aside strong').textContent();
 const choose=async name=>get('[data-case="'+name+'"]').click();
 const snapshot=async()=>get('canvas').evaluate(async cv=>{
  await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
  const blob=await new Promise(resolve=>cv.toBlob(resolve));
  return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await blob.arrayBuffer())));
 });
 const set=async value=>page.evaluate(value=>{
  window.mode=value;
  window.dispatchEvent(new Event('vp3:eyes-diagnostics-changed'));
 },value);
 assert.ok(await entry.isVisible()&&await map.isHidden());
 assert.ok(!reads.some(x=>/studio|room-/.test(x)),'lazy entry');
 await ready();
 assert.ok(await get('#track').isHidden()&&await get('#save').isHidden());
 assert.equal(await get('[data-now],progress').count(),0);
 const before=await snapshot();
 await choose('desk');
 assert.equal(await label(),'Desk moved 20 cm right');
 assert.deepEqual(await snapshot(),before,'proposal cannot change the image');
 await get('#apply').click();
 assert.equal(await label(),'Applied to draft');
 const moved=await snapshot();
 assert.notDeepEqual(moved,before,'desk must actually move on screen');
 await get('#compare').click();assert.deepEqual(await snapshot(),before);
 await get('#compare').click();assert.deepEqual(await snapshot(),moved);
 await get('#discard').click();assert.deepEqual(await snapshot(),before);
 await choose('camera');assert.equal(await label(),'Alignment paused');
 assert.ok(await get('#apply').isHidden());
 await choose('monitor');assert.equal(await label(),'Right monitor out of view');
 assert.ok(await get('#apply').isHidden());
 assert.deepEqual(await snapshot(),before);
 await page.keyboard.press('Escape');await view.waitFor({state:'detached'});
 assert.ok(await map.isHidden());
 console.log('PASS no-camera Studio entry, immutable pixels, approval, compare, discard and uncertainty');

 for(const mode of ['denied','allowed','busy','pose','mirror','paired']){
  await set(mode);
  await ready();
  await choose('desk');await get('#apply').click();
  await close();
  assert.equal(await page.evaluate(()=>window.mode),mode);
  if(['pose','mirror','paired'].includes(mode)){
   // Simulate an obsolete visibility flag and an attempted click. The live
   // source must still be authorized at use, including on R7.
   await page.evaluate(()=>{
    const room=document.querySelector('[data-room]');
    room.hidden=false;room.click();
    window.dispatchEvent(new Event('vp3:eyes-diagnostics-changed'));
   });
   assert.equal(await page.locator('dialog[aria-label="Agent Eyes room mesh"]').count(),0);
  }
 }
 assert.deepEqual(await page.evaluate(()=>interference),[]);
 console.log('PASS denied, active, busy, pose, mirror and pairing without scan, stop or permission changes');

 await set('absent');
 damage=true;
 await entry.click();await view.getByText(/could not be verified/).waitFor();
 assert.equal(await get('canvas').count(),0);
 await view.getByRole('button',{name:'Close'}).click();damage=false;
 let release;
 hold=new Promise(done=>{release=done});
 const count=reads.length;
 await entry.click();await view.getByText(/Checking the Studio/).waitFor();
 await page.evaluate(()=>{STONEFELLOW_CHAT.profileId='second'});
 await view.waitFor({state:'detached'});hold=null;release();
 await ready();assert.ok(reads.length>count);
 await choose('desk');await get('#apply').click();
 await page.evaluate(()=>{STONEFELLOW_CHAT.userId=26;document.querySelector('dialog[open] div').shadowRoot.querySelector('#compare').click()});
 await view.waitFor({state:'detached'});
 await ready();assert.deepEqual(await snapshot(),before);
 await page.evaluate(()=>{window.cid=81});await view.waitFor({state:'detached'});
 await page.evaluate(()=>{window.cid=80});
 console.log('PASS corrupt GLB, late load, owner/profile changes, clean re-open and chat switch');

 for(const [width,height] of [[1366,768],[1024,680],[390,844],[320,568],[844,390],[568,320]]){
  await page.setViewportSize({width,height});
  await ready();await choose('desk');await get('#apply').click();
  await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  if(process.env.STUDIO_SHOTS)await page.screenshot({path:process.env.STUDIO_SHOTS+'/'+width+'.png'});
  const issues=await view.evaluate(d=>{
   const root=d.firstElementChild.shadowRoot,issues=[];
   const targets=[...root.querySelectorAll('button:not([hidden]),summary')].filter(el=>el.offsetWidth);
   for(const item of targets){
    const box=item.getBoundingClientRect();
    const hit=root.elementFromPoint(box.x+box.width/2,box.y+box.height/2);
    if(!item.contains(hit)||box.x<-.5||box.right>innerWidth+.5||box.y<-.5||box.bottom>innerHeight+.5)
     issues.push(item.textContent||item.id);
   }
   const cv=root.querySelector('canvas');
   if(cv.clientWidth<190||cv.clientHeight<200)issues.push('canvas');
   return issues;
  });
  assert.deepEqual(issues,[],width+'×'+height+' controls are reachable: '+issues.join(', '));
  await close();
 }
 await ready();await page.evaluate(()=>session.abort());await view.waitFor({state:'detached'});
 assert.deepEqual(await page.evaluate(()=>interference),[]);
 assert.equal(await page.evaluate(()=>localStorage.getItem('vp3.studio01.draft')),'untrusted prior edit');
 assert.deepEqual(failures,[]);
 console.log('PASS desktop, tablet, phone, landscape, teardown and zero live effects');
}finally{await browser.close()}
