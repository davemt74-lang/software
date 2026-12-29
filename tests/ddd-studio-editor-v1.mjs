// Public, camera-denied editor through the actual DDD entry. All assets come
// from this checkout. No local HomeServer grant, private endpoint or devices.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile} from 'node:fs/promises';
import {inspectStudioRoom} from '../modules/ddd-studio-roomfile-v1.js';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const origin='https://edit.test';
const basePath='assets/ddd-room-v1/studio.glb';
const asset=name=>readFile(new URL('../'+name,import.meta.url));
const allowed=new Set(['chat-ddd-live-v1.css','assets/ddd-human-v1.glb',basePath,
 ...['wire','editor','body','rig','studio-reference','studio-replay','studio-trial','room-view','room-motion',
 'studio-editor','studio-edits','studio-motion','studio-package','studio-roomfile'].map(k=>'modules/ddd-'+k+'-v1.js'),
 ...['editor','studio-trial','studio-editor'].map(k=>'modules/ddd-'+k+'-v1.css')]);
function externalReference(glb){
 const end=20+glb.readUInt32LE(12),doc=JSON.parse(glb.subarray(20,end).toString('utf8'));
 doc.buffers[0].uri='https://fixture.invalid/studio.bin';
 const raw=Buffer.from(JSON.stringify(doc)),length=(raw.length+3)&~3;
 const json=Buffer.alloc(length,32);
 raw.copy(json);
 const altered=Buffer.concat([glb.subarray(0,20),json,glb.subarray(end)]);
 altered.writeUInt32LE(altered.length,8);altered.writeUInt32LE(length,12);
 return altered;
}
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
 args:['--disable-webgl','--disable-accelerated-2d-canvas']});
try{
 const page=await browser.newPage({viewport:{width:1280,height:800},hasTouch:true,acceptDownloads:true,
  reducedMotion:'reduce'});
 const failures=[],downloads=[],reads=[];
 page.setDefaultTimeout(8000);
 page.on('pageerror',e=>failures.push(e.message));
 page.on('worker',()=>failures.push('unexpected worker'));
 page.on('download',d=>downloads.push(d.suggestedFilename()));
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
  return route.fulfill({body:await asset(path),contentType:path.endsWith('.css')?'text/css':
   path.endsWith('.js')?'text/javascript':'model/gltf-binary'});
 });
 await page.goto(origin);
 await page.evaluate(async()=>{
  window.cid=80;
  window.STONEFELLOW_CHAT={userId:19,profileId:'first'};
  window.forbidden=[];
  window.session=new AbortController();
  const reject=what=>()=>{forbidden.push(what);throw Error(what)};
  Object.defineProperty(window,'VP3AgentEyes',{value:{
   motionSource:()=>null,isActive:()=>false,diagnostics:()=>({state:'off'}),
   isPoseCamera:()=>false,isLocalPreview:()=>false,start:reject('start'),stop:reject('stop'),
   detectBodyFrame:reject('camera'),detectMotionFrame:reject('pose'),openMirror:reject('mirror')
  }});
  Object.defineProperty(navigator,'mediaDevices',{value:{
   getUserMedia:reject('camera'),enumerateDevices:reject('devices')
  }});
  const {mountWire}=await import('/modules/ddd-wire-v1.js?build=03');
  await mountWire({root:document.querySelector('#ddd'),panel:document.querySelector('#panel'),
   signal:session.signal,requestDraw(){},asset:name=>'/'+name+'?build=03',
   options:{live:()=>true,agentId:2,conversationId:80}});
  localStorage.setItem('vp3.studio01.draft','stale');
  for(const k of ['setItem','removeItem','clear'])Storage.prototype[k]=reject('storage.'+k);
  for(const k of ['open','deleteDatabase'])IDBFactory.prototype[k]=reject('indexedDB.'+k);
  for(const k of ['room','tracky:room','vp3:presence','vp3:notification','vp3:room'])window.addEventListener(k,reject(k));
  window.BroadcastChannel=class{constructor(){reject('broadcast')()}};
  navigator.sendBeacon=reject('beacon');
 });
 const entry=page.locator('[data-studio01]'),view=page.locator('dialog[aria-label="Studio 01 sample room"]');
 const get=s=>view.locator(s),button=id=>get('aside [data-do="'+id+'"]');
 const press=async id=>button(id).click();
 const select=id=>get('.selection select').selectOption(id);
 const displayed=async()=>get('.readout b').allTextContents();
 const x=async()=>Number.parseFloat((await displayed())[0]);
 const status=()=>get('.report').textContent();
 const open=async({moved=false,keyboard=false}={})=>{
  if(keyboard){await entry.focus();await page.keyboard.press('Enter')}else await entry.click();
  await view.getByText('Sample verified').waitFor();
  if(moved){await get('[data-case="desk"]').click();await get('#apply').click()}
  if(keyboard){await get('#editRoom').focus();await page.keyboard.press('Space')}else await get('#editRoom').click();
  await button('east').waitFor();
  assert.match(await status(),/preview/i);
  assert.equal(await get('#track').isHidden(),true);
  assert.equal(await get('.selection select option').count(),21);
 };
 const shut=async()=>view.waitFor({state:'detached'});
 const capture=async()=>get('canvas').evaluate(async cv=>{
  await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
  const blob=await new Promise(resolve=>cv.toBlob(resolve));
  return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await blob.arrayBuffer())));
 });
 assert.ok(!reads.some(s=>s.includes('studio-editor')));
 await open({keyboard:true});
 assert.equal(await x(),.323);
 const original=await capture();
 await button('east').focus();await page.keyboard.press('Enter');
 assert.equal(await x(),.523);
 const after=await capture();
 assert.notDeepEqual(after,original);
 await page.keyboard.press('Control+z');
 assert.equal(await x(),.323);
 assert.deepEqual(await capture(),original);
 await page.keyboard.press('Control+y');
 assert.equal(await x(),.523);
 assert.deepEqual(await capture(),after);
 await select('monitorLeft');const left=await x();
 await select('monitorRight');const right=await x();
 assert.deepEqual([left,right,Math.round(1000*(right-left))],[.137,.822,685]);
 const visible=await capture();
 await press('visibility');
 assert.equal(await button('visibility').textContent(),'Show');
 assert.notDeepEqual(await capture(),visible);
 await select('chair');assert.equal(await x(),.174);
 const chair=await capture();
 // Chair endpoints at 90 degrees are legal, but the corner clips the
 // desktop between them. An endpoint-only validator would allow this.
 await press('ccw');
 assert.match(await status(),/movement path/);
 assert.deepEqual(await capture(),chair);
 await select('monitorRight');
 assert.equal(await x(),.822);
 assert.equal(await button('visibility').textContent(),'Show');
 await press('visibility');assert.deepEqual(await capture(),visible);
 await press('aisle');
 assert.notDeepEqual(await capture(),visible);
 await press('aisle');
 await get('canvas').focus();await page.keyboard.press('ArrowRight');
 assert.match(await status(),/Avatar moved/);
 assert.notDeepEqual(await capture(),visible);
 await press('center');
 assert.deepEqual(await capture(),visible);
 console.log('PASS real DDD entry, keyboard, offsets, hidden objects, swept turn, route and independent avatar');

 const nick='screen-1',note='Private <b>north</b> 7582';
 await press('details');
 const privateInput=async id=>{
  const input=get('#'+id);
  assert.equal(await input.getAttribute('autocorrect'),'off');
  assert.equal(await input.getAttribute('autocomplete'),'off');
  assert.equal(await input.evaluate(el=>el.spellcheck),false);
 };
 for(const field of ['objectLabel','objectNote'])await privateInput(field);
 await get('#objectNote').fill('unfinished');
 assert.match(await status(),/Unapplied/);
 assert.ok(await get('.selection select').isDisabled());
 for(const key of ['arrange','files','zones','visibility','support','lock','undo','commit'])
  assert.ok(await button(key).isDisabled(),key);
 await get('canvas').focus();await page.keyboard.press('Control+z');
 await get('#backBtn').click();await page.keyboard.press('Escape');
 assert.ok(await view.isVisible());
 assert.equal(await get('#objectNote').inputValue(),'unfinished');
 assert.equal(await button('confirm').count(),0);
 await press('discardInput');
 assert.equal(await get('#objectNote').inputValue(),'');
 assert.ok(await button('commit').isEnabled());
 await get('#objectLabel').fill('temporary');await get('#objectLabel').fill('');
 assert.ok(await get('.selection select').isEnabled());
 await get('#objectLabel').fill(nick);await get('#objectNote').fill(note);
 await press('set');await press('support');await press('lock');
 await press('arrange');await select('desk');
 assert.ok(await button('east').isDisabled());
 await select('monitorLeft');await press('details');
 assert.equal(await get('#objectLabel').inputValue(),'');
 await select('monitorRight');
 assert.equal(await get('#objectLabel').inputValue(),nick);
 assert.equal(await get('#objectNote').inputValue(),note);
 assert.ok(await button('support').isDisabled());
 await press('lock');
 await press('arrange');await select('desk');
 assert.ok(await button('east').isEnabled());
 await press('zones');
 await privateInput('zoneName');
 await get('#zoneName').fill('Home desk');await press('setZone');
 await get('#measure0').fill('700');
 assert.ok(await get('#zones').isDisabled());
 assert.ok(await button('removeZone').isDisabled());
 await press('setZone');
 assert.match(await status(),/inside the floor/);
 await get('#backBtn').click();
 assert.equal(await get('#measure0').inputValue(),'700');
 assert.ok(await button('commit').isDisabled());
 await press('discardInput');
 assert.equal(await get('#measure0').inputValue(),'0');
 assert.equal(await get('#zoneName').inputValue(),'Home desk');
 assert.ok(await button('removeZone').isEnabled());
 await get('#zones').selectOption('zone2');await get('#zoneName').fill('Other zone');await press('setZone');
 await get('.inspector').getByText(/Unresolved overlap/).waitFor();
 await get('#measure0').fill('120');await press('setZone');
 assert.doesNotMatch(await get('.inspector').textContent(),/Unresolved overlap/);
 await press('files');
 const event=page.waitForEvent('download');
 await press('export');
 const download=await event;
 const data=await readFile(await download.path());
 assert.equal(download.suggestedFilename(),'Studio-01-room.glb');
 await download.delete();
 for(const marker of [nick,note,'Home desk','Other zone'])assert.equal(data.includes(Buffer.from(marker)),false);
 const projected=await inspectStudioRoom(data,await asset(basePath));
 assert.deepEqual(projected.poses,{desk:{x:200000,z:0,yaw:0}});
 await press('arrange');await press('west');assert.equal(await x(),.323);
 await press('files');
 const file={name:'Studio-01-room.glb',mimeType:'model/gltf-binary',buffer:data};
 for(const buffer of [data.subarray(0,data.length-1),externalReference(data)]){
  await get('#roomFile').setInputFiles({...file,buffer});
  await get('.report').getByText(/Unsupported or incomplete/).waitFor();
  await press('arrange');assert.equal(await x(),.323);
  await press('files');
 }
 await get('#roomFile').setInputFiles(file);
 await button('accept').waitFor();
 assert.ok(await button('commit').isDisabled());
 await press('accept');await press('arrange');assert.equal(await x(),.523);
 await select('monitorRight');await press('details');
 assert.equal(await get('#objectNote').inputValue(),note);
 assert.equal(await get('#objectLabel').inputValue(),nick);
 await press('files');
 const inventory={room:'sample',objectCount:1,areaCount:0,areas:[],objects:[
  {id:'monitorRight',parentId:'desk',label:'West screen',approved:true,skill:'unlock',target:'private'}
 ]};
 const upload=value=>get('#labelsFile').setInputFiles({name:'inventory.json',mimeType:'application/json',
  buffer:Buffer.from(JSON.stringify(value))});
 await upload({...inventory,room:'another'});
 await get('.report').getByText(/Unsupported or incomplete/).waitFor();
 await press('details');assert.equal(await get('#objectLabel').inputValue(),nick);
 await press('files');await upload(inventory);
 await button('accept').waitFor();
 assert.doesNotMatch(await get('.inspector').textContent(),/unlock|private/);
 await press('accept');await press('details');
 assert.equal(await get('#objectLabel').inputValue(),'West screen');
 assert.equal(await get('#objectNote').inputValue(),note);
 assert.equal(await view.getByText('Open linked Canvas record').count(),0);
 await press('undo');assert.equal(await get('#objectLabel').inputValue(),nick);
 await get('#backBtn').click();
 await button('confirm').waitFor();
 await press('cancel');
 assert.equal(await get('#objectNote').inputValue(),note);
 await get('#backBtn').click();await press('confirm');await shut();
 console.log('PASS labels, notes, support, lock, overlapping zones, private GLB round trip and discard guard');

 await open({moved:true});
 assert.equal(await x(),.523);
 await press('east');assert.equal(await x(),.723);
 await press('undo');assert.equal(await x(),.523);
 await press('undo');assert.equal(await x(),.323);
 await press('suggest');await press('cancel');assert.equal(await x(),.323);
 await press('suggest');await press('accept');assert.equal(await x(),.523);
 await page.evaluate(()=>{STONEFELLOW_CHAT.profileId='second'});
 await shut();
 await open();assert.equal(await x(),.323);
 await select('monitorRight');await press('details');
 assert.equal(await get('#objectNote').inputValue(),'');
 assert.equal(await get('#objectLabel').inputValue(),'');
 await get('#objectNote').fill('not applied');
 await get('#backBtn').click();
 assert.equal(await get('#objectNote').inputValue(),'not applied');
 await page.evaluate(()=>{STONEFELLOW_CHAT.profileId='third'});
 await shut();
 await open();await select('monitorRight');await press('details');
 assert.equal(await get('#objectNote').inputValue(),'');
 await get('#objectNote').fill('temporary');await press('set');
 await page.evaluate(()=>{
  STONEFELLOW_CHAT.userId=24;
  document.querySelector('dialog[open] div').shadowRoot.querySelector('[data-do="commit"]').click();
 });
 await shut();
 console.log('PASS trial handoff, explicit proposal, new profile, account change during export');

 for(const [width,height] of [[390,844],[320,568],[844,390],[568,320]]){
  await page.setViewportSize({width,height});
  await open();assert.equal(await x(),.323);
  await button('east').tap();assert.equal(await x(),.523);
  for(const key of ['details','zones','files','arrange']){
   await button(key).tap();
   assert.equal(await button(key).getAttribute('aria-pressed'),'true');
   const issues=await view.evaluate(d=>{
    const root=d.firstElementChild.shadowRoot;
    const issues=[];
    for(const el of root.querySelectorAll('#backBtn,[data-tab],.journal button')){
     const r=el.getBoundingClientRect();
     if(!el.offsetWidth||r.left<-.5||r.right>innerWidth+.5||r.top<-.5||r.bottom>innerHeight+.5||
         !el.contains(root.elementFromPoint(r.left+r.width/2,r.top+r.height/2)))issues.push(el.textContent);
    }
    const canvas=root.querySelector('canvas');
    if(canvas.clientHeight<100||canvas.clientWidth<150)issues.push('canvas');
    if(root.querySelector('aside').scrollWidth>root.querySelector('aside').clientWidth+1)issues.push('overflow');
    return issues;
   });
   assert.deepEqual(issues,[],width+'×'+height+' '+key+' controls must be reachable');
   if(key==='details'){
    await get('#objectNote').fill('unfinished');
    await get('#backBtn').tap();
    assert.equal(await get('#objectNote').inputValue(),'unfinished');
    await button('discardInput').tap();
    assert.equal(await get('#objectNote').inputValue(),'');
   }
  }
  await button('undo').tap();assert.equal(await x(),.323);
  await button('redo').tap();assert.equal(await x(),.523);
  await get('#backBtn').tap();await button('confirm').tap();await shut();
 }
 assert.deepEqual(downloads,['Studio-01-room.glb']);
 assert.deepEqual(failures,[]);
 assert.deepEqual(await page.evaluate(()=>forbidden),[]);
 assert.equal(await page.evaluate(()=>localStorage.getItem('vp3.studio01.draft')),'stale');
 console.log('PASS phone and landscape touch, reachable controls, no camera, storage, sharing or background activity');
}finally{await browser.close()}
