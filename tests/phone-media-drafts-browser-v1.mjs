import assert from 'node:assert/strict';
import http from 'node:http';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
import {createHash} from 'node:crypto';
const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const read=f=>fs.readFile(new URL('../'+f,import.meta.url),'utf8');
const scripts=['phone-media-drafts-v1.js','phone-media-submission-v1.js','phone-recording-holder-v1.js','phone-camera-holder-v1.js'];
const assets=new Map(await Promise.all([...scripts,'phone-media-drafts-v1.css'].map(async f=>['/'+f,await read(f)])));
const id='a'.repeat(32),other='b'.repeat(32),sid='c'.repeat(32),rid='d'.repeat(32),tid='e'.repeat(32);
const device={id,generation:2,status:'approved',editor_access:{enabled:true,revision:1,destination:{revision:0,project_id:0}}};
const html='<!doctype html><meta name="viewport" content="width=device-width"><style>*{box-sizing:border-box}body{margin:8px;font:16px sans-serif}img,video{max-width:100%}button{max-width:100%;min-height:44px}article,section{min-width:0}</style><link rel="stylesheet" href="/phone-media-drafts-v1.css"><div id="phone-location" data-endpoint="/api/phone-location-v1.php"></div><button id="phone-tab-editor">Editor</button><div id="phone-media-drafts"></div><div id="phone-record-drafts"></div>'
  +await read('includes/phone-editor-app-view.php')+await read('includes/phone-camera-app-view.php')
  +scripts.map(s=>'<script src="/'+s+'"></script>').join('')+'<script>window.device='+JSON.stringify(device)+';window.app=VP3PhoneMediaSubmissionV1();app.bind(device,true);window.camera=VP3PhoneCameraHolder(async(action,fields)=>{const r=await fetch("/api/phone-location-v1.php",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({action,...fields})});if(!r.ok)throw Error("Request ended");return r.json()});camera.bind(device.id,"Owner");camera.draftDevice(device,true);window.rec={bindDevice:(d,e)=>{camera.bind(d?.id||null,"Owner");camera.draftDevice(d,e)}};</script>';
const server=http.createServer((req,res)=>{if(assets.has(req.url)){res.writeHead(200,{'Content-Type':req.url.endsWith('.css')?'text/css':'text/javascript; charset=utf-8'}).end(assets.get(req.url));return;}res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'}).end(html);});
await new Promise(r=>server.listen(0,'127.0.0.1',r));const origin='http://127.0.0.1:'+server.address().port;
const hash=b=>createHash('sha256').update(b).digest('hex');const size=512*1024;
let browser,checks=0;const check=(v,text)=>{assert.ok(v,text);checks++;console.log('PASS '+text);};
async function fixture({denied=false}={}){
 const context=await browser.newContext({viewport:{width:320,height:780}}),entries=new Map(),calls=[],errors=[];
 let partial=false,lost=false,corrupt=false,ended=false,cameraAvailable=false,assets=0;
 await context.addInitScript(()=>{window.draftCaptureStarts=0;window.VP3PhoneCameraICE={gather:async()=>{throw Error('Unexpected camera startup');}};if(navigator.mediaDevices)navigator.mediaDevices.getUserMedia=async()=>{window.draftCaptureStarts++;throw Error('Unexpected camera startup');};});
 if(denied)await context.addInitScript(()=>Object.defineProperty(window,'indexedDB',{value:undefined}));
 await context.route('**/api/phone-location-v1.php*',async route=>{
  const req=route.request(),json=async data=>route.fulfill({status:200,contentType:'application/json',body:JSON.stringify({ok:true,...data})});
  if((req.headers()['content-type']||'').includes('application/json')){
   const data=req.postDataJSON();if(data.action==='camera_status')return json({camera:cameraAvailable?{device_id:id,session_id:sid,state:'sharing',expires_at:Math.floor(Date.now()/1000)+600,recording:{id:rid,state:entries.get(tid)?.submitted?'submitted':'reviewing',take_id:tid,max_bytes:32*1024*1024,chunk_bytes:size}}:null,ice_servers:[]});calls.push(data);
   if(data.action==='media_submit_status'){
    const row=entries.get(data.submission_id),hashes=row?.hashes||[];
    return json({next_index:hashes.length,chunk_hashes:corrupt&&hashes.length?hashes.map(()=> '0'.repeat(64)):hashes,submitted:!!row?.submitted,
      stage:row?.submitted?'received':'uploading',routing:row?.submitted?{state:'timeline_added',project_title:'Field project'}:undefined});
   }
   if(data.action==='camera_record_review'){
    if(ended)return route.fulfill({status:409,contentType:'application/json',body:'{"ok":false}'});
    const row=entries.get(tid);return json({recording:{id:rid,take_id:tid,state:row?.submitted?'submitted':'reviewing',max_bytes:32*1024*1024,chunk_bytes:size},next_index:row?.hashes.length||0,chunk_hashes:row?.hashes||[]});
   }
   return json({});
  }
  const data=await new Response(req.postDataBuffer(),{headers:{'Content-Type':req.headers()['content-type']}}).formData();
  const fields=Object.fromEntries([...data].filter(([k])=>k!=='chunk')),index=Number(fields.index),key=fields.submission_id||fields.take_id;
  calls.push(fields);if(partial&&index===1)return route.abort('failed');
  const bytes=Buffer.from(await data.get('chunk').arrayBuffer()),row=entries.get(key)||{hashes:[],submitted:false};
  if(index<row.hashes.length)assert.equal(row.hashes[index],hash(bytes));else{assert.equal(index,row.hashes.length);row.hashes.push(hash(bytes));}
  if(row.hashes.length===Math.ceil(Number(fields.total_bytes)/size)&&!row.submitted){row.submitted=true;assets++;}entries.set(key,row);
  if(lost&&row.submitted){lost=false;return route.abort('failed');}
  if(fields.action==='camera_record_chunk')return json({next_index:row.hashes.length,recording:{id:rid,take_id:tid,state:row.submitted?'submitted':'reviewing'}});
  return json({next_index:row.hashes.length,submitted:row.submitted,routing:row.submitted?{state:'timeline_added',project_title:'Field project'}:undefined});
 });
 const page=await context.newPage();page.on('pageerror',e=>errors.push(String(e)));await page.goto(origin);
 const choose=async(name,bytes=Buffer.from('local photo bytes'),mimeType='image/png')=>{await page.locator('#phone-media-choose-input').setInputFiles({name,mimeType,buffer:bytes});await page.waitForFunction(()=>!document.getElementById('phone-media-status').textContent.includes('Saving a draft'));};
 const list=()=>page.evaluate(()=>VP3PhoneDraftStoreV1.list(VP3PhoneDraftStoreV1.scope(device)));
 return {context,page,choose,list,calls,entries,errors,assets:()=>assets,partial:v=>partial=v,lost:v=>lost=v,corrupt:v=>corrupt=v,ended:v=>ended=v,camera:v=>cameraAvailable=v,
  async shelf(kind='media'){const d=page.locator('#phone-'+(kind==='media'?'media':'record')+'-drafts details').first();if(await d.getAttribute('open')===null)await d.locator('summary').first().click();return d;},close:()=>context.close()};
}
try{
 browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{}),args:['--no-sandbox']});
 {
  const f=await fixture();await f.choose('<img onerror=alert(1)>.png');await f.page.getByText(/Saved on this phone for up to 7 days/).waitFor();
  check(f.calls.length===0,'selection saves original bytes locally without uploading');
  check((await f.list())[0].blob instanceof Object,'real IndexedDB retains a Blob');
  await f.page.reload();await f.page.locator('#phone-media-drafts article').first().waitFor({state:'attached'});await f.shelf();
  check(await f.page.locator('#phone-media-drafts strong').textContent()==='<img onerror=alert(1)>.png','filename survives reload as safe text');
  check(await f.page.locator('#phone-media-drafts img[onerror]').count()===0,'saved filename is never parsed as HTML');
  await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/Draft restored/).waitFor();
  check(f.calls.every(c=>c.action==='media_submit_status'),'restoring reads native status but sends no chunks');
  check(await f.page.locator('#phone-media-image').evaluate(async img=>await (await fetch(img.src)).text())==='local photo bytes','the restored preview has exact original bytes');
  await f.page.locator('#phone-media-send').click();await f.page.getByText(/Submitted and added/).waitFor();
  await f.page.waitForFunction(async()=> (await VP3PhoneDraftStoreV1.list(VP3PhoneDraftStoreV1.scope(device)))[0].blob===null);
  check(f.assets()===1,'one native submission produces one accepted asset');
  check((await f.list())[0].blob===null,'accepted receipt releases the stored media bytes');
  await f.page.reload();await f.shelf();check(await f.page.getByRole('button',{name:'Review saved draft'}).count()===0,'accepted receipt survives reload without offering another upload');
  check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'draft shelf fits a 320px phone without horizontal scrolling');
  check(f.errors.length===0,'shipped draft and upload modules have no Chrome page errors');await f.close();
 }
 {
  const f=await fixture();const video=Buffer.alloc(size*2+34,65);await f.choose('interrupted.webm',video,'video/webm');f.partial(true);
  await f.page.locator('#phone-media-send').click();await f.page.getByText(/still here/).waitFor();check(f.entries.values().next().value.hashes.length===1,'interrupted upload retains one committed native chunk');
  await f.page.reload();await f.page.locator('#phone-media-drafts article').first().waitFor({state:'attached'});await f.shelf();await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/Draft restored/).waitFor();
  f.partial(false);const start=f.calls.length;await f.page.locator('#phone-media-send').click();await f.page.getByText(/Submitted and added/).waitFor();
  check(f.calls.slice(start).filter(c=>c.action==='media_submit_chunk').map(c=>+c.index).join(',')==='1,2','real reload resumes after the verified accepted prefix');
  check(f.assets()===1,'resumed upload creates one asset');await f.close();
 }
 {
  const f=await fixture();await f.choose('lost-final.png');f.lost(true);await f.page.locator('#phone-media-send').click();await f.page.getByText(/still here/).waitFor();
  const count=f.calls.filter(c=>c.action==='media_submit_chunk').length;await f.page.reload();await f.page.locator('#phone-media-drafts article').first().waitFor({state:'attached'});await f.shelf();await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/Submitted and added/).waitFor();
  check(f.assets()===1&&f.calls.filter(c=>c.action==='media_submit_chunk').length===count,'lost final reply reconciles the native receipt without another chunk or asset');await f.close();
 }
 {
  const f=await fixture();await f.choose('proof.webm',Buffer.alloc(size+30,66),'video/webm');f.partial(true);await f.page.locator('#phone-media-send').click();await f.page.getByText(/still here/).waitFor();
  await f.page.reload();await f.page.locator('#phone-media-drafts article').first().waitFor({state:'attached'});await f.shelf();f.corrupt(true);const before=f.calls.length;
  await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/saved bytes do not match/).waitFor();
  check(f.calls.slice(before).every(c=>c.action==='media_submit_status')&&(await f.list())[0].blob!==null,'mismatched accepted bytes stop recovery and preserve the local file');await f.close();
 }
 {
  const f=await fixture();await f.choose('permission.png');await f.page.evaluate(()=>{device.editor_access.revision=2;app.bind(device,true);});await f.shelf();
  check(await f.page.getByRole('button',{name:'Review saved draft'}).isDisabled(),'changed Editor revision blocks the saved submission');
  check(await f.page.getByRole('link',{name:'Save copy to device'}).count()===1,'holder can still download their own saved file after permission change');
  await f.page.evaluate(other=>{device={...device,id:other};app.bind(device,true);rec.bindDevice(device,true);},other);await f.page.waitForFunction(async()=>!(await VP3PhoneDraftStoreV1.list(VP3PhoneDraftStoreV1.scope(device))).length);
  await f.page.locator('#phone-media-drafts').waitFor({state:'hidden'});check(await f.page.locator('#phone-media-drafts').isHidden(),'new pairing cannot display the previous pairing drafts');await f.close();
 }
 {
  const f=await fixture();for(let i=0;i<5;i++){await f.choose('draft-'+i+'.png');await f.page.getByText(/Saved on this phone for up to 7 days/).waitFor();}
  await f.choose('sixth.png');await f.page.getByText(/Draft storage is full/).first().waitFor();check((await f.list()).length===5,'sixth draft cannot silently evict an unfinished take');
  await f.page.evaluate(async()=>{const rows=await VP3PhoneDraftStoreV1.list(VP3PhoneDraftStoreV1.scope(device));const db=await new Promise(r=>{const q=indexedDB.open('vp3-phone-media-drafts-v1',1);q.onsuccess=()=>r(q.result);});await new Promise(r=>{const tx=db.transaction('drafts','readwrite');tx.objectStore('drafts').put({...rows[0],created:Date.now()-8*86400000});tx.oncomplete=r;});db.close();});
  check((await f.list()).length===4,'expired draft is pruned at the bounded seven-day limit');await f.close();
 }
 {
  const f=await fixture({denied:true});await f.choose('private-mode.png');await f.page.locator('#phone-media-status').filter({hasText:/cannot save drafts/}).waitFor();check(await f.page.locator('#phone-media-review').isVisible(),'unavailable storage keeps the current review and explains the recovery limitation');check(!await f.page.getByText(/Saved on this phone for up to 7 days/).count(),'unavailable storage never claims a durable save');check(await f.page.locator('#phone-media-save').evaluate(async a=>a.download==='private-mode.png'&&await (await fetch(a.href)).text()==='local photo bytes'),'unavailable storage still offers a working local file download');await f.close();
 }
 {
  const f=await fixture();await f.page.evaluate(async({id,sid,rid,tid})=>{await VP3PhoneDraftStoreV1.activate(id+':2');await VP3PhoneDraftStoreV1.save(id+':2',{kind:'recording',id:tid,deviceId:id,generation:2,recordingId:rid,session:sid,filename:'requested.webm',mime:'video/webm',blob:new Blob(['camera take'],{type:'video/webm'}),stage:'Saved on phone'});},{id,sid,rid,tid});
  f.camera(true);await f.page.reload();await f.page.locator('#phone-record-drafts article').first().waitFor({state:'attached'});await f.shelf('record');await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/Saved take restored/).waitFor();
  check(f.calls.filter(c=>c.action==='camera_record_chunk').length===0&&await f.page.evaluate(()=>draftCaptureStarts===0),'restoring a requested recording starts neither capture nor upload');
  await f.page.locator('#phone-record-submit').click();await f.page.getByText(/submitted and received/).waitFor();check(f.assets()===1,'restored request uses its original native recording and take');await f.close();
 }
 {
  const f=await fixture();await f.page.evaluate(async({id,sid,rid,tid})=>{await VP3PhoneDraftStoreV1.activate(id+':2');await VP3PhoneDraftStoreV1.save(id+':2',{kind:'recording',id:tid,deviceId:id,generation:2,recordingId:rid,session:sid,filename:'ended.webm',mime:'video/webm',blob:new Blob(['ended take'],{type:'video/webm'})});},{id,sid,rid,tid});
  f.ended(true);await f.page.reload();await f.page.locator('#phone-record-drafts article').first().waitFor({state:'attached'});await f.shelf('record');await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/recording request ended or changed/).waitFor();
  check(f.assets()===0&&(await f.list())[0].blob!==null,'ended request cannot be revived or redirected and retains a downloadable local take');await f.close();
 }
 {
  const f=await fixture();const result=await f.page.evaluate(async()=>{
    const scope=VP3PhoneDraftStoreV1.scope(device),entry=n=>({kind:'editor',id:n.toString(16).padStart(32,'0'),deviceId:device.id,generation:device.generation,filename:'atomic.png',mime:'image/png',blob:new Blob(['data'],{type:'image/png'})});
    for(let n=1;n<=4;n++)await VP3PhoneDraftStoreV1.save(scope,entry(n));
    const answers=await Promise.allSettled([VP3PhoneDraftStoreV1.save(scope,entry(5)),VP3PhoneDraftStoreV1.save(scope,entry(6))]);
    const count=(await VP3PhoneDraftStoreV1.list(scope)).length;
    await VP3PhoneDraftStoreV1.activate('b'.repeat(32)+':2');
    const old=await VP3PhoneDraftStoreV1.save(scope,entry(7)).then(()=>false,()=>true);
    return {success:answers.filter(x=>x.status==='fulfilled').length,count,old};
  });check(result.success===1&&result.count===5,'concurrent IndexedDB writers cannot exceed the draft cap');check(result.old,'an old context cannot recreate its draft after a connection switch');await f.close();
 }
 {
  const f=await fixture();await f.page.evaluate(()=>{const put=IDBObjectStore.prototype.put;IDBObjectStore.prototype.put=function(...args){if(this.name==='drafts')throw new DOMException('full','QuotaExceededError');return put.apply(this,args);};});
  await f.choose('quota.png');await f.page.locator('#phone-media-status').filter({hasText:/Draft storage is unavailable/}).waitFor();check(f.errors.length===0&&(await f.list()).length===0,'synchronous quota failure aborts cleanly and never claims the draft was saved');await f.close();
 }
 {
  const f=await fixture();await f.choose('😀'.repeat(70)+'.png');await f.page.getByText(/Saved on this phone for up to 7 days/).waitFor();await f.page.reload();await f.page.locator('#phone-media-drafts article').first().waitFor({state:'attached'});await f.shelf();
  await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/Draft restored/).waitFor();
  check((await f.list())[0].filename==='😀'.repeat(70)+'.png','Unicode filename and immutable upload descriptor survive reopening');
  await f.page.getByRole('button',{name:'Discard saved draft',exact:true}).click();await f.page.waitForFunction(()=>document.getElementById('phone-media-review').hidden);
  check((await f.list()).length===0&&f.assets()===0,'discard removes the active local review without creating or deleting owner media');await f.close();
 }
 {
  const f=await fixture();const result=await f.page.evaluate(async()=>{
    const s=VP3PhoneDraftStoreV1.scope(device),make=n=>({kind:'editor',id:n.toString(16).padStart(32,'0'),deviceId:device.id,generation:device.generation,filename:'bounded.webm',mime:'video/webm',blob:new Blob([new Uint8Array(32*1024*1024)],{type:'video/webm'})});
    for(let i=1;i<=4;i++)await VP3PhoneDraftStoreV1.save(s,make(i));
    const rejected=await VP3PhoneDraftStoreV1.save(s,{...make(5),blob:new Blob(['x'],{type:'video/webm'})}).then(()=>false,()=>true);
    const bytes=(await VP3PhoneDraftStoreV1.list(s)).reduce((n,r)=>n+r.blob.size,0);return {rejected,bytes};
  });check(result.rejected&&result.bytes===128*1024*1024,'real Blob storage enforces the 128 MiB bound without evicting unfinished media');await f.close();
 }
 {
  const f=await fixture();const result=await f.page.evaluate(async()=>{const s=VP3PhoneDraftStoreV1.scope(device);for(let n=1;n<=31;n++)await VP3PhoneDraftStoreV1.save(s,{kind:'editor',id:n.toString(16).padStart(32,'0'),deviceId:device.id,generation:device.generation,filename:'receipt.png',mime:'image/png',blob:null,stage:'Received by owner'});const rows=await VP3PhoneDraftStoreV1.list(s);await VP3PhoneDraftStoreV1.save(s,{kind:'editor',id:'f'.repeat(32),deviceId:device.id,generation:device.generation,filename:'next.png',mime:'image/png',blob:new Blob(['next'],{type:'image/png'})});return {receipts:rows.length,active:(await VP3PhoneDraftStoreV1.list(s)).filter(r=>r.blob).length};});
  check(result.receipts===30&&result.active===1,'bounded accepted receipts do not consume unfinished draft slots');await f.close();
 }
 {
  const f=await fixture();await f.page.evaluate(()=>{device.local_media_scope='9'.repeat(64);app.bind(device,true);rec.bindDevice(device,true);});await f.choose('generation.png');await f.page.getByText(/Saved on this phone for up to 7 days/).waitFor();
  await f.page.evaluate(()=>{device.generation++;app.bind(device,true);rec.bindDevice(device,true);});await f.shelf();
  check((await f.list()).length===1&&await f.page.getByRole('link',{name:'Save copy to device'}).count()===1,'ordinary GPS/permission generation changes preserve the holder’s local media');
  check(await f.page.getByRole('button',{name:'Review saved draft'}).isDisabled(),'old generation cannot resume its original external submission');await f.close();
 }
 {
  const f=await fixture();await f.page.evaluate(()=>{device.editor_access.destination={revision:0,project_id:12,project_title:'Confidential owner project',auto_add:true};app.bind(device,true);});await f.choose('private-context.png');await f.page.getByText(/Saved on this phone for up to 7 days/).waitFor();
  check(!JSON.stringify(await f.list()).includes('Confidential owner project'),'durable vault retains original routing revision without caching private project details');
  await f.page.reload();await f.page.evaluate(()=>{device.editor_access.destination={revision:1,project_id:13,project_title:'Another project',auto_add:true};app.bind(device,true);});await f.page.locator('#phone-media-drafts article').first().waitFor({state:'attached'});await f.shelf();await f.page.getByRole('button',{name:'Review saved draft'}).click();await f.page.getByText(/Draft restored/).waitFor();
  check(await f.page.locator('#phone-media-destination').textContent()==='The original destination changed. Submit to the private library for owner review.','reopened draft cannot display a new project as its frozen original destination');await f.close();
 }
 console.log('PHONE_MEDIA_DRAFTS_BROWSER_V1=PASS ('+checks+' checks; real Chrome IndexedDB/Blob/reload and shipped controllers)');
}finally{if(browser)await browser.close();await new Promise(r=>server.close(r));}
