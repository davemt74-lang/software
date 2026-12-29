// Exercise the actual generated standalone file. Only the first file read
// is allowed. The synthetic simulation clock and wall cadence are distinct.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {pathToFileURL} from 'node:url';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const url=pathToFileURL(process.argv[2]).href;
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH});
try{
 const context=await browser.newContext({offline:true,permissions:[],acceptDownloads:false,serviceWorkers:'block'});
 const page=await context.newPage({viewport:{width:1170,height:830}});
 const errors=[];
 page.on('request',r=>{if(r.url()!==url)errors.push(r.url())});
 page.on('pageerror',e=>errors.push(e.message));
 page.on('console',m=>{if(m.type()==='error')errors.push(m.text())});
 await page.addInitScript(()=>{
  window.forbidden=[];
  for(const [obj,key] of [[navigator.mediaDevices,'getUserMedia'],[navigator.geolocation,'watchPosition'],
   [navigator.geolocation,'getCurrentPosition'],[navigator,'sendBeacon'],[window,'fetch'],[window,'WebSocket'],
   [Storage.prototype,'setItem'],[window,'open'],[window,'Worker']]){
   if(obj)Object.defineProperty(obj,key,{value:()=>{window.forbidden.push(key);throw Error(key)}});
  }
 });
 await page.goto(url);
 const $=selector=>page.locator(selector);
 const state=()=>$('#state').textContent();
 const click=id=>$('#'+id).click();
 const wait=async text=>page.waitForFunction(v=>document.getElementById('state').textContent===v,text,{timeout:16000});
 await wait('Relative only');
 await page.evaluate(()=>{
  window.changes=[];
  const progress=document.getElementById('time');
  new MutationObserver(()=>{
   if(progress.value>0){
    const sample={n:progress.value,ms:performance.now(),state:document.getElementById('state').textContent,
     position:document.getElementById('xy').textContent};
    changes.push(sample);
    requestAnimationFrame(()=>sample.next=performance.now());
   }
  }).observe(progress,{attributes:true,attributeFilter:['value']});
 });
 for(const width of [320,375,430,768,820,1170]){
  await page.setViewportSize({width,height:820});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
 }
 await click('top');assert.equal(await $('#top').getAttribute('aria-pressed'),'true');
 await click('perspective');await click('check');await wait('Floor verified');
 assert.match(await $('#error').textContent(),/4\.96 mm/);
 await click('step');await wait('Registered');
 assert.equal(await $('#time').getAttribute('value'),'1');
 await click('play');await page.waitForTimeout(220);await click('play');
 const paused=await $('#clock').textContent();await page.waitForTimeout(160);
 assert.equal(await $('#clock').textContent(),paused);
 await click('reset');
 await $('summary').click();await click('left');
 assert.ok((await $('#xy').textContent()).includes('0.42'));
 await click('center');await $('summary').click();
 assert.equal(await state(),'Relative only');
 const rows={};
 for(const [scenario,end] of Object.entries({open:132,mirror:132,hidden:132,raised:132,bump:41,
  overlap:41,frozen:41,poster:41,blocked:58})){
  await page.setViewportSize({width:scenario==='open'?1170:375,height:830});
  await $('#scenario').selectOption(scenario);
  await wait('Relative only');
  await page.evaluate(()=>changes.length=0);
  await click('play');
  await page.waitForFunction(()=>document.getElementById('play').textContent==='Replay',null,{timeout:24000});
  await page.waitForTimeout(100);
  const frames=await page.evaluate(()=>changes);
  const path=frames.filter((v,i)=>!i||v.n!==frames[i-1].n);
  assert.equal(path.length,end,scenario);
  assert.equal(path.at(-1).n,end);
  assert.equal(await state(),end===132?'Registered':end===58?'Path blocked':'Realign camera');
  if(end<132)assert.equal(path.at(-1).position,path.at(-2).position);
  if(['hidden','raised'].includes(scenario)){
   assert.ok(path.slice(40,58).every(row=>row.state==='Contact uncertain'&&row.position===path[39].position));
   assert.equal(path[58].state,'Registered');
  }
  if(scenario==='bump'){
   await $('summary').click();await click('center');
   assert.equal(await state(),'Realign camera');
   await click('check');await wait('Floor verified');
   await $('summary').click();
  }
  const next=path.filter(f=>Number.isFinite(f.next)).map(f=>f.next-f.ms);
  const gaps=path.slice(1).map((f,i)=>f.ms-path[i].ms);
  rows[scenario]={frames:end,updatesPerSec:1000*(end-1)/(path.at(-1).ms-path[0].ms),
   maxUpdateGapMs:Math.max(...gaps),meanToNextAnimationFrameMs:next.reduce((s,x)=>s+x,0)/next.length,
   last: path.at(-1).position,stopGapMs:end<132?gaps.at(-1):end===132&&scenario!=='open'&&scenario!=='mirror'?gaps[39]:null};
 }
 assert.deepEqual(await page.evaluate(()=>window.forbidden),[]);
 assert.deepEqual(errors,[]);
 assert.equal(rows.open.last,rows.mirror.last);
 assert.equal(await page.locator('canvas').count(),1);
 console.log(JSON.stringify({timing:'Measured offline Chromium UI intervals, excluding setup. No camera or display latency measurement.',
  routes:rows,forbiddenCalls:0,errors}));
}finally{await browser.close()}
