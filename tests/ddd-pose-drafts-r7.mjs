// Exercise the actual editor in isolated browser profiles. No credentials, camera or HTTP server.
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
import {humanRig} from '../modules/ddd-rig-v1.js';
import {unpack} from '../modules/ddd-editor-v1.js';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const assets=new Map();
for(const file of ['assets/ddd-human-v1.glb','modules/ddd-editor-v1.css','modules/ddd-editor-v1.js','modules/ddd-body-v1.js','modules/ddd-rig-v1.js','modules/ddd-gnm-r7.js']){
 assets.set('/'+file,await fs.readFile(new URL('../'+file,import.meta.url)));
}
const buf=assets.get('/assets/ddd-human-v1.glb');
const rig=humanRig(buf.buffer.slice(buf.byteOffset,buf.byteOffset+buf.length));
const legacy=JSON.stringify({format:'vp3.poses.1',keys:[{pose:[...rig.rest],ms:700,name:'Original',smooth:true}]},null,2);
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
 const context=await browser.newContext();
 const errors=[],unexpected=[];
 await context.route('**/*',route=>{
  const request=route.request(),url=new URL(request.url()),file=url.pathname;
  if(request.method()!=='GET'||url.origin!=='https://editor.test'||url.search&&(file!=='/modules/ddd-gnm-r7.js'||url.search!=='?v=1')||!(file==='/'||assets.has(file))){
   unexpected.push(request.url());return route.abort();
  }
  if(file==='/')return route.fulfill({contentType:'text/html',body:'<!doctype html><style>dialog{width:94vw;height:92vh;padding:0} .studio-host{height:100%}</style><main></main>'});
  return route.fulfill({body:assets.get(file),contentType:file.endsWith('.js')?'application/javascript':file.endsWith('.css')?'text/css':'application/octet-stream'});
 });
 const primary='vp3.poses.v1:7',scope=primary+':agent:2';
 async function tab(){
  const page=await context.newPage();
  page.setDefaultTimeout(5000);
  page.on('pageerror',e=>errors.push(String(e)));
  await page.goto('https://editor.test/');
  await page.evaluate(async()=>{
   const {studio}=await import('/modules/ddd-editor-v1.js');
   const raw=await (await fetch('/assets/ddd-human-v1.glb')).arrayBuffer();
   const style=await (await fetch('/modules/ddd-editor-v1.css')).text();
   window.start=({owner=7,agent=2,profile}={})=>{
    window.scope?.abort();
    const noop=()=>{};
    const scope=window.scope=new AbortController();
    if(!window.STONEFELLOW_CHAT)window.STONEFELLOW_CHAT={};
    Object.assign(window.STONEFELLOW_CHAT,{userId:owner,agentId:agent,profileId:profile,mainFeedDestination:{agent_id:2}});
    studio({scope,raw:raw.slice(0),style,owner,agent,conversation:9,embedded:true,live:()=>true,
      dock:document.querySelector('main'),panel:document.body,enabled:()=>true,paused:()=>false,
      eyes:noop,onDraw:noop,changeView:noop,changeClip:noop,status:noop,focus:noop}).open();
   };
  });
  const state=async name=>page.locator('#storage[data-state="'+name+'"]').waitFor();
  const mount=options=>page.evaluate(opt=>window.start(opt),options);
  const add=async name=>{
   await page.locator('#name').fill(name);
   await page.click('#add');
  };
  const read=key=>page.evaluate(key=>localStorage.getItem(key),key);
  const list=()=>page.locator('[data-key] span').allTextContents();
  return {page,state,mount,add,read,list};
 }
 const a=await tab();
 await a.page.evaluate(([key,value])=>localStorage.setItem(key,value),[primary,legacy]);
 await a.mount();await a.state('legacy');
 assert.deepEqual(await a.list(),['Original']);
 await a.page.click('#plus');await a.state('edit');
 await a.page.fill('#name','Unfinished');
 a.page.once('dialog',d=>d.dismiss());
 await a.page.click('[data-key]');
 assert.equal(await a.page.inputValue('#name'),'Unfinished');
 await a.mount({agent:3});
 assert.equal(await a.page.inputValue('#name'),'');
 const unloadPrevented=()=>a.page.evaluate(()=>!dispatchEvent(new Event('beforeunload',{cancelable:true})));
 assert.equal(await unloadPrevented(),true);
 await a.mount();await a.state('edit');
 assert.equal(await a.page.inputValue('#name'),'Unfinished');
 await a.add('Second');await a.state('draft');
 assert.equal(await a.read(primary),legacy);
 assert.equal(await unloadPrevented(),false);
 const first=await a.read(scope);
 assert.deepEqual(unpack(first,rig.rest).map(k=>k.name),['Original','Second']);
 assert.equal(JSON.parse(first).localDraft.revision,1);
 const [exported]=await Promise.all([a.page.waitForEvent('download'),a.page.click('#gnm')]);
 assert.equal(exported.suggestedFilename(),'VP3-GNM-motion.json');
 const motion=JSON.parse(await fs.readFile(await exported.path(),'utf8'));
 assert.equal(motion.format,'vp3.gnm.motion.1');
 assert.equal(motion.frames.length,2);
 assert.equal(motion.controls.length,64);
 assert.equal(motion.frames[1].rotations.length,64);
 assert.ok(!JSON.stringify(motion).includes('localDraft'));
 assert.equal(await a.read(scope),first);
 console.log('PASS Pose Studio exports timed GNM controls without changing the original draft');
 await a.page.click('#pending');await a.state('pending');
 const pending=await a.read(scope);
 assert.equal(JSON.parse(pending).localDraft.pending,true);
 await a.mount();await a.state('pending');
 assert.deepEqual(await a.list(),['Original','Second']);
 await a.mount({agent:3});await a.state('empty');
 await a.add('Another agent');await a.state('draft');
 await a.mount({profile:51});await a.state('empty');
 await a.add('Another profile');await a.state('draft');
 await a.mount({owner:8});await a.state('empty');
 await a.add('Another owner');await a.state('draft');
 await a.mount({profile:51});assert.deepEqual(await a.list(),['Another profile']);
 await a.mount({agent:3});assert.deepEqual(await a.list(),['Another agent']);
 assert.equal(await a.read(scope),pending);
 assert.equal(await a.read(primary),legacy);
 console.log('PASS original JSON preserved, owner/agent/profile isolation, unsaved/local/pending, reopen');
 await a.mount();
 await a.page.evaluate(()=>{
  const write=Storage.prototype.setItem;
  Storage.prototype.setItem=function(...args){
   if(window.blockWrites)throw new DOMException('Full','QuotaExceededError');
   if(!window.dropWrites)write.apply(this,args);
  };
  window.blockWrites=true;
 });
 await a.add('During quota');await a.state('error');
 assert.doesNotMatch(await a.page.innerText('#status'),/Saved|Updated/);
 assert.equal(await a.read(scope),pending);
 await a.mount({agent:3});assert.deepEqual(await a.list(),['Another agent']);
 assert.equal(await unloadPrevented(),true);
 await a.mount();await a.state('error');
 assert.equal((await a.list()).at(-1),'During quota');
 await a.page.evaluate(()=>{window.blockWrites=false;window.dropWrites=true;});
 await a.page.click('#retryDraft');await a.state('error');
 assert.equal(await a.read(scope),pending);
 await a.page.evaluate(()=>{window.dropWrites=false;});
 await a.page.click('#retryDraft');await a.state('draft');
 assert.equal(JSON.parse(await a.read(scope)).keys.at(-1).name,'During quota');
 console.log('PASS full storage and dropped writes keep editable data, no false success, retry readback');
 const b=await tab();
 await b.mount();
 const baseline=JSON.parse(await a.read(scope));
 await Promise.all([a.add('Editor A'),b.add('Editor B')]);
 await Promise.all([a,b].map(tab=>tab.page.waitForSelector('#storage:is([data-state=conflict],[data-state=draft])')));
 const latest=await a.read(scope);
 const last=JSON.parse(latest);
 assert.equal(last.keys.length,baseline.keys.length+1);
 assert.equal(last.localDraft.revision,baseline.localDraft.revision+1);
 const [winner,loser]=last.keys.at(-1).name==='Editor A'?[a,b]:[b,a];
 await winner.state('draft');await loser.state('conflict');
 assert.notEqual((await loser.list()).at(-1),last.keys.at(-1).name);
 await loser.page.click('#replace');await loser.state('conflict');
 assert.equal(await a.read(scope),latest);
 const [download]=await Promise.all([loser.page.waitForEvent('download'),loser.page.click('#save')]);
 const portable=await fs.readFile(await download.path(),'utf8');
 assert.doesNotMatch(portable,/localDraft|pending|profile/);
 assert.equal(unpack(portable,rig.rest).at(-1).name,(await loser.list()).at(-1));
 await winner.page.evaluate(()=>{
  window.STONEFELLOW_CHAT.agentId=99;
  window.exportsAttempted=0;
  const link=HTMLAnchorElement.prototype.click;
  HTMLAnchorElement.prototype.click=function(){
   if(this.download)window.exportsAttempted++;
   else link.call(this);
  };
 });
 await winner.add('Invalid session');await winner.state('locked');
 for(const action of ['save','export','gnm'])await winner.page.click('#'+action);
 assert.equal(await winner.page.evaluate(()=>window.exportsAttempted),0);
 const denied=await tab();
 await denied.page.evaluate(()=>{
  Object.defineProperty(window,'localStorage',{get(){throw new DOMException('Blocked','SecurityError')}});
 });
 await denied.mount();await denied.state('locked');
 await denied.add('No storage');await denied.state('locked');
 const [copy]=await Promise.all([denied.page.waitForEvent('download'),denied.page.click('#save')]);
 const saved=await fs.readFile(await copy.path(),'utf8');
 assert.deepEqual(unpack(saved,rig.rest).map(k=>k.name),['No storage']);
 assert.doesNotMatch(saved,/localDraft|pending|profile/);
 console.log('PASS blocked browser storage allows local export, stale account cannot export');
 assert.equal(await a.read(scope),latest);
 assert.equal(await a.read(primary),legacy);
 assert.deepEqual(errors,[]);assert.deepEqual(unexpected,[]);
 console.log('PASS simultaneous editor conflict, portable JSON recovery, stale identity denied, no outbound pose traffic');
}finally{await browser.close()}
