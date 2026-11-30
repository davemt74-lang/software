import assert from 'node:assert/strict';
import {mkdirSync,writeFileSync,readFileSync} from 'node:fs';
import {join,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createHash,randomBytes} from 'node:crypto';
import {startMusicIntakeFixture,musicIntakeRoute,intakeDescriptor} from './music-intake-fixture-v1.mjs';

const playwright=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const engine=process.env.MUSIC_INTAKE_BROWSER||'chromium';assert.ok(['chromium','webkit'].includes(engine));
const artifacts=resolve(process.env.MUSIC_INTAKE_ARTIFACT_DIR||`artifacts/music-intake-v1/${engine}`);mkdirSync(artifacts,{recursive:true});
const f=await startMusicIntakeFixture();let browser,activePage,liveRequests=[],checks=0;
const evidence=[],screenshots=[],errors=[];
const transportSnapshots=[],transportPageIds=new WeakMap();let transportPageSequence=0,transportCaptureError=false;
const equal=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);checks++;evidence.push(label);};
const ok=(value,label)=>{assert.ok(value,label);checks++;evidence.push(label);};
const hash=value=>createHash('sha256').update(value).digest('hex');
const repository=resolve(fileURLToPath(new URL('..',import.meta.url)));
const fixtureSources=[
  'admin/stem-import-review-v79.js','admin/stem-browser-zip-v79.js',
  'api/music-intake-v1.php','api/stem-direct-v79.php',
  'includes/music-intake-v1.php','includes/music-stem-recovery-v1.php',
  'includes/music-import-upload-limits-v1.php','includes/music-project-import.php','includes/stems.php',
  'music-intake.php','music-project-import.php','music-library.php',
  'assets/js/music-intake-v1.js','assets/css/music-intake-v1.css',
  'music-import-progress-v1.js','music-import-progress-v1.css',
  'includes/music-song-metadata-form-v1.php','assets/js/music-song-metadata-form-v1.js','assets/css/music-song-metadata-form-v1.css',
  'includes/music-catalog-review-v1.php','assets/js/music-catalog-review-v1.js','assets/css/music-catalog-review-v1.css',
  'includes/music-workspace-resources-v331.php',
];
const harnessSources=['tests/music-intake-browser-v1.mjs','tests/music-intake-fixture-v1.mjs','tests/music-stem-recovery-fixture-v1.mjs'];
const hashes=(root,paths)=>Object.fromEntries(paths.map(path=>[path,hash(readFileSync(join(root,path)))]));
let fixtureSourceHashes,harnessSourceHashes;
const row=id=>`[data-intake-item="${id}"]`;
const saved=id=>f.query('SELECT * FROM music_intake_sessions_v1 WHERE item_id=?',[id])[0];
const receipt=id=>JSON.parse(saved(id).receipt_json);
const count=table=>Number(f.query('SELECT COUNT(*) AS n FROM '+table)[0].n);
const requestFields=request=>{
  const body=request.postData()||'';if((request.headers()['content-type']||'').includes('application/json'))return JSON.parse(body);
  const fields={};for(const match of body.matchAll(/name="([^"\r\n]+)"\r\n\r\n([^\r\n]*)/g))fields[match[1]]=match[2];return fields;
};
const ready=page=>page.waitForFunction(()=>{const n=document.querySelector('[data-intake-private]');return n&&!n.hidden;});
const settleNavigation=async page=>{if(page.viewportSize().width<=720)await page.waitForFunction(()=>{const n=document.getElementById('chatSidebar');return n&&n.getBoundingClientRect().right<=0&&n.getAnimations().every(a=>a.playState!=='running');});};
const show=async locator=>locator.evaluate(node=>{const wrap=node.closest('.mi-wrap,.ml-wrap,.project-wrap');if(wrap)wrap.scrollTo({top:wrap.scrollTop+node.getBoundingClientRect().top-wrap.getBoundingClientRect().top-16,behavior:'instant'});else node.scrollIntoView({block:'start',behavior:'instant'});});
const capture=async(page,name)=>{
  await page.evaluate(()=>document.fonts.ready);
  await page.waitForFunction(()=>{const n=document.querySelector('.mi-wrap,.ml-wrap,.project-wrap');const key=[n?.scrollTop,innerWidth,innerHeight].join(':');const p=window.__intakeCapture;window.__intakeCapture={key,frames:p?.key===key?p.frames+1:0};return window.__intakeCapture.frames>=4;},undefined,{polling:'raf'});
  await page.screenshot({path:join(artifacts,name),fullPage:false});screenshots.push(name);
};
const geometry=async(page,label)=>{
  const value=await page.evaluate(()=>{
    const root=document.querySelector('#musicIntake'),visible=n=>n.getClientRects().length>0;
    const scrollers=[...document.querySelectorAll('body *')].filter(n=>visible(n)&&!n.matches('input,textarea,select')&&/auto|scroll/.test(getComputedStyle(n).overflowY)&&n.scrollHeight>n.clientHeight+2).map(n=>n.className||n.tagName);
    const controls=[...root.querySelectorAll('button,a.mi-button,select,input:not([type=hidden])')].filter(visible).map(n=>({label:(n.textContent||n.getAttribute('data-intake-file')||n.type).slice(0,70),height:n.getBoundingClientRect().height}));
    return {viewport:innerWidth,width:document.documentElement.scrollWidth,root:root.clientWidth,content:root.scrollWidth,scrollers,controls};
  });
  ok(value.width<=value.viewport+1,label+' has no document overflow');ok(value.content<=value.root+1,label+' cards wrap within the content');equal(value.scrollers.length,1,label+' uses one vertical content scroller');
  ok(value.controls.every(control=>control.height>=43.5),label+' visible actions and file fields have44px targets: '+JSON.stringify(value.controls.filter(c=>c.height<43.5)));evidence.push({label,geometry:value});
};
const restoreActionGeometry=async(page,review,label)=>{
  const action=review.locator('[data-review-autofill]');
  await page.evaluate(()=>document.fonts.ready);
  await action.scrollIntoViewIfNeeded();
  const value=await action.evaluate(node=>{
    const rect=element=>{const r=element.getBoundingClientRect();return {left:r.left,top:r.top,right:r.right,bottom:r.bottom,width:r.width,height:r.height};};
    const content=element=>{const r=rect(element),s=getComputedStyle(element),n=name=>parseFloat(s[name])||0;return {left:r.left+n('borderLeftWidth')+n('paddingLeft'),top:r.top+n('borderTopWidth')+n('paddingTop'),right:r.right-n('borderRightWidth')-n('paddingRight'),bottom:r.bottom-n('borderBottomWidth')-n('paddingBottom')};};
    const fits=(inner,outer)=>inner.left>=outer.left-1&&inner.top>=outer.top-1&&inner.right<=outer.right+1&&inner.bottom<=outer.bottom+1;
    const button=rect(node),section=content(node.closest('.stem-import-review-section-head')),dialog=rect(node.closest('.stem-import-review')),viewport={left:0,top:0,right:innerWidth,bottom:innerHeight};
    const range=document.createRange();range.selectNodeContents(node);
    const textRects=[...range.getClientRects()].filter(r=>r.width>0&&r.height>0).map(r=>({left:r.left,top:r.top,right:r.right,bottom:r.bottom}));
    const center={x:(button.left+button.right)/2,y:(button.top+button.bottom)/2};
    const hitPoints=[center,{x:button.left+3,y:center.y},{x:button.right-3,y:center.y},{x:center.x,y:button.top+3},{x:center.x,y:button.bottom-3},...textRects.map(r=>({x:(r.left+r.right)/2,y:(r.top+r.bottom)/2}))].map(point=>({...point,hitsAction:node.contains(document.elementFromPoint(point.x,point.y))}));
    return {label:node.textContent.trim().replace(/\s+/g,' '),enabled:!node.disabled,visible:node.getClientRects().length>0,
      button,section,dialog,viewport,textRects,hitPoints,
      fitsSection:fits(button,section),fitsDialog:fits(button,dialog),fitsViewport:fits(button,viewport),
      completeText:textRects.length>0&&textRects.every(r=>fits(r,button)&&fits(r,section)&&fits(r,dialog)&&fits(r,viewport)),
      noButtonClipping:node.scrollWidth<=node.clientWidth+1&&node.scrollHeight<=node.clientHeight+1};
  });
  evidence.push({label,restoreActionGeometry:value});
  ok(value.visible&&value.enabled&&value.label==='Restore Parsed Suggestions',label+' Restore Parsed Suggestions is visible and enabled');
  ok(value.fitsSection&&value.fitsDialog&&value.fitsViewport,label+' Restore Parsed Suggestions stays inside section content, dialog and viewport: '+JSON.stringify({button:value.button,section:value.section,dialog:value.dialog,viewport:value.viewport}));
  ok(value.completeText&&value.noButtonClipping,label+' the complete Restore Parsed Suggestions label is visible');
  ok(value.hitPoints.every(point=>point.hitsAction),label+' Restore Parsed Suggestions receives center, edge and text-line clicks');
};
// Observe native Blob metadata with no added asynchronous wait. Preserve the
// original fetch arguments/return/rejection and every existing transport route.
const observeIntakeChunks=()=>{
  const nativeFetch=window.fetch,probe={timeOrigin:performance.timeOrigin,chunks:[],overflow:false,observerError:false};
  window.__intakeChunkDiagnostics=probe;
  window.fetch=function(...args){
    try{
      const [input,init]=args,body=init?.body,requestUrl=typeof input==='string'?new URL(input,location.href):input instanceof URL?input:null;
      if(requestUrl?.origin===location.origin&&requestUrl.pathname==='/api/music-intake-v1.php'&&body instanceof FormData&&body.get('action')==='chunk'){
        const chunk=body.get('chunk'),session=body.get('session_id'),asset=body.get('asset_key'),index=body.get('chunk_index');
        if(probe.chunks.length>=256)probe.overflow=true;
        else probe.chunks.push({session_id:typeof session==='string'&&/^[a-f0-9]{32}$/.test(session)?session:null,
          asset_key:['master','artwork'].includes(asset)?asset:null,chunk_index:typeof index==='string'&&/^\d{1,10}$/.test(index)?Number(index):null,
          nativeBlobBytes:chunk instanceof Blob?chunk.size:null});
      }
    }catch(_){probe.observerError=true;}
    return Reflect.apply(nativeFetch,this,args);
  };
};
const captureTransport=async page=>{
  if(!page||page.isClosed())return;
  const value=await page.evaluate(()=>window.__intakeChunkDiagnostics||null);
  if(value){if(!transportPageIds.has(page))transportPageIds.set(page,++transportPageSequence);value.page=transportPageIds.get(page);
    const prior=transportSnapshots.findIndex(row=>row.page===value.page&&row.timeOrigin===value.timeOrigin);if(prior>=0)transportSnapshots[prior]=value;else if(transportSnapshots.length<32)transportSnapshots.push(value);else throw new Error('Chunk diagnostic document bound exceeded.');}
};
const transportDetails=()=>{try{return {nativeDocuments:transportSnapshots,nativeCaptureError:transportCaptureError,server:f.chunkDiagnostics()};}catch(_){return {nativeDocuments:transportSnapshots,nativeCaptureError:transportCaptureError,serverReadError:true};}};
const contextFor=async(width,height)=>{const context=await browser.newContext({viewport:{width,height},extraHTTPHeaders:{'X-User':'11'}});const [name,...parts]=f.cookie.split('=');await context.addCookies([{name,value:parts.join('='),url:f.base}]);await context.addInitScript(observeIntakeChunks);return context;};
const file=(name,buffer,mimeType='application/octet-stream')=>({name,mimeType,buffer});
const choose=async(page,id,role,buffer,name)=>page.locator(row(id)+` [data-intake-file="${role}"]`).setInputFiles(file(name,buffer));
const waitIdle=async(page,id)=>page.waitForFunction(id=>{const n=document.querySelector(`[data-intake-item="${id}"]`);return n&&n.querySelector('[data-intake-resume]')&&!n.querySelector('[data-intake-resume]').disabled;},id);
const waitReview=async(page,review,id)=>{
  const ready=await page.waitForFunction(id=>{
    const item=document.querySelector(`[data-intake-item="${id}"]`);
    if(item?.querySelector('.mi-status.error')?.getClientRects().length)return 'error';
    return [...document.querySelectorAll('[role="dialog"]')].some(node=>node.querySelector('[data-review-save]')&&node.getClientRects().length)?'review':false;
  },id,{timeout:30000});
  try{if(await ready.jsonValue()==='error')throw new Error('Intake reported an error before project review; see the original page state and bounded chunk diagnostics.');}finally{await ready.dispose();}
  await review.waitFor();
};
const waitSaved=async(page,id,project=false)=>page.waitForFunction(({id,project})=>{const n=document.querySelector(`[data-intake-item="${id}"]`);return n&&(project?n.querySelector('.mi-state')?.textContent==='Complete':n.textContent.includes('Edit song details'));},{id,project});
const nativeProjectRead=async(context,target,label)=>{
  const destination=await context.newPage();destination.on('pageerror',error=>errors.push(error.message));
  try{
    const before=f.coreSnapshot(),clock=Math.floor(Date.now()/1000);
    equal((await destination.goto(f.base+'/music-project-import.php?workspace=1&track='+target.catalog_track_id)).status(),200,label+' native project opens the exact existing target');
    await destination.locator('#stemZipInput').waitFor();await destination.waitForLoadState('networkidle');
    await destination.waitForFunction(second=>Math.floor(Date.now()/1000)>second,clock);
    await destination.reload();await destination.locator('#stemZipInput').waitFor();await destination.waitForLoadState('networkidle');
    equal(f.coreSnapshot(),before,label+' native GET and reload across a second boundary do not touch the catalog, project or target revision');
    return await f.stem.checked(f.stem.request({workspace_id:1,track_id:target.production_track_id,upload_id:'0'.repeat(32)},'list'));
  }finally{await destination.close();}
};
try{
  fixtureSourceHashes=hashes(f.root,fixtureSources);harnessSourceHashes=hashes(repository,harnessSources);
  const launch={headless:true};if(engine==='chromium'&&process.env.MUSIC_INTAKE_CHROMIUM_EXECUTABLE)launch.executablePath=process.env.MUSIC_INTAKE_CHROMIUM_EXECUTABLE;
  browser=await playwright[engine].launch(launch);
  for(const [width,height,label]of [[1440,1000,'desktop'],[390,844,'phone390'],[320,740,'phone320']]){
    const context=await contextFor(width,height),page=await context.newPage();activePage=page;page.on('pageerror',error=>errors.push(error.message));
    const requests=[];liveRequests=requests;const lose=new Set();let heldChunk=null,releaseChunk=null;
    await page.route('**/api/music-intake-v1.php',async route=>{
      const fields=requestFields(route.request());requests.push({endpoint:'intake',...fields});
      if(lose.has(fields.action)){lose.delete(fields.action);f.dropAck(fields.action);await route.continue();return;}
      if(fields.action==='chunk'&&heldChunk){const reached=heldChunk;heldChunk=null;reached();await new Promise(resolve=>releaseChunk=resolve);try{await route.continue();}catch(_){}return;}
      await route.continue();
    });
    await page.route('**/api/stem-direct-v79.php',async route=>{const fields=requestFields(route.request());requests.push({endpoint:'stem',...fields});if(lose.has(fields.action)){
      // save_finish carries text fields only. The v79 route deliberately clears
      // output buffers, so discard its real response at the network boundary.
      lose.delete(fields.action);const actual=await route.fetch();assert.equal(actual.status(),200,'Lost project completion follows an actual successful save: '+await actual.text());await route.abort('failed');return;
    }await route.continue();});
    equal((await page.goto(f.base+'/music-intake.php?workspace=1')).status(),200,label+' opens the actual native intake page');await ready(page);await settleNavigation(page);
    const beforeIds=new Set(await page.locator('[data-intake-item]').evaluateAll(nodes=>nodes.map(n=>n.dataset.intakeItem)));
    await page.locator('[data-intake-masters]').setInputFiles([file('Evening light.wav',f.files.master,'audio/wav'),file('Morning glass.wav',f.wav,'audio/wav')]);
    const ids=(await page.locator('[data-intake-item]').evaluateAll(nodes=>nodes.map(n=>n.dataset.intakeItem))).filter(id=>!beforeIds.has(id));equal(ids.length,2,label+' adds two separate intended rows');
    const [first,second]=ids;await page.locator(row(first)+' [data-intake-title]').fill('Evening light '+label);await page.locator(row(second)+' [data-intake-title]').fill('Morning glass '+label);
    await page.locator(row(first)+' [data-intake-album]').selectOption('1');await choose(page,first,'artwork',f.artwork,'Hand-selected cover.png');await choose(page,first,'project',f.project,'Evening light REAPER.zip');
    equal(await page.locator(row(second)+' [data-intake-album]').inputValue(),'0',label+' unassigned second album is explicit');
    equal(await page.locator(row(second)+' [data-intake-file="artwork"]').evaluate(n=>n.files.length),0,label+' artwork is never inferred from neighboring rows');
    const catalogBefore=count('artist_catalog_tracks_v181'),stemsBefore=count('track_stems');await geometry(page,label+' prepared queue');await show(page.locator(row(first)));await capture(page,'prepared-'+label+'.png');
    if(label==='phone390'){
      lose.add('start');await page.locator(row(first)+' [data-intake-resume]').click();await waitIdle(page,first);
      await page.waitForFunction(id=>document.querySelector(`[data-intake-item="${id}"] .mi-status.error`),first);
      ok(saved(first)&&saved(first).status==='uploading','Lost start response creates one server identity');equal(count('artist_catalog_tracks_v181'),catalogBefore,'Lost start creates no catalog song');
      const original=requests.filter(r=>r.endpoint==='intake'&&r.action==='start').at(-1),startId=saved(first).session_id;
      await show(page.locator(row(first)+' .mi-status'));await capture(page,'start-interrupted-phone390.png');
      const beforeReload=requests.length,core=f.coreSnapshot();await captureTransport(page);await page.reload();await ready(page);await settleNavigation(page);
      ok(requests.slice(beforeReload).every(r=>['probe','list','read','status'].includes(r.action)),'Reload after lost start only discovers saved progress');equal(f.coreSnapshot(),core,'Reload cannot save or overwrite catalog data');
      equal(saved(first).session_id,startId,'Reload recovers the same original session');
      ok(await page.locator(row(first)+' [data-intake-title]').evaluate(node=>node.readOnly),'Started title remains frozen after reload');
      const mutations=requests.filter(r=>!['probe','list','read','status'].includes(r.action)).length;
      await choose(page,first,'master',Buffer.alloc(f.files.master.length,5),'Evening light.wav');
      await page.waitForFunction(id=>document.querySelector(`[data-intake-item="${id}"]`)?.textContent.includes('does not match the original'),first);
      equal(requests.filter(r=>!['probe','list','read','status'].includes(r.action)).length,mutations,'Wrong-content reselection sends no upload request');
      await show(page.locator(row(first)+' .mi-status'));await capture(page,'file-mismatch-phone390.png');
      await choose(page,first,'master',f.files.master,'Renamed original.wav');await choose(page,first,'artwork',f.artwork,'Renamed cover.png');await choose(page,first,'project',f.project,'Renamed project.zip');
      lose.add('chunk');await page.locator(row(first)+' [data-intake-resume]').click();await waitIdle(page,first);await page.waitForFunction(id=>document.querySelector(`[data-intake-item="${id}"] .mi-status.error`),first);
      equal(JSON.parse(saved(first).assets_json).master.received_bytes,65536,'Lost chunk response retains exactly the server acknowledged bytes');
      equal(f.droppedAck().status,200,'Deliberate acknowledgement loss follows a successful actual binary browser upload');
      const beforeChunkReload=requests.length;await captureTransport(page);await page.reload();await ready(page);await settleNavigation(page);
      ok(requests.slice(beforeChunkReload).every(r=>['probe','list','read','status'].includes(r.action)),'Reload after lost chunk remains read-only');
      ok((await page.locator(row(first)).textContent()).includes('64 KB'),'Reopened item explains its saved byte progress');
      await show(page.locator(row(first)+' .mi-files'));await capture(page,'saved-progress-phone390.png');
      for(const [role,bytes,name]of [['master',f.files.master,'Evening light.wav'],['artwork',f.artwork,'Cover.png'],['project',f.project,'Evening light REAPER.zip']])await choose(page,first,role,bytes,name);
      const beforeResume=requests.length;lose.add('commit');await page.locator(row(first)+' [data-intake-resume]').click();await waitIdle(page,first);await page.waitForFunction(id=>document.querySelector(`[data-intake-item="${id}"] .mi-status.error`),first);
      equal(saved(first).status,'committed','Lost final response still has one atomic completed song');equal(count('artist_catalog_tracks_v181'),catalogBefore+1,'Uncertain completion creates exactly one song');
      ok(requests.slice(beforeResume).filter(r=>r.action==='chunk'&&r.asset_key==='master').every(r=>Number(r.chunk_index)>=1),'Resume starts at the confirmed offset');
      equal(requests.filter(r=>r.action==='start'&&r.item_id===first).map(({endpoint,...body})=>body),[original].map(({endpoint,...body})=>body),'Original item UUID and payload remain immutable');
      const beforeCompletedReload=requests.length,completed=f.coreSnapshot();await captureTransport(page);await page.reload();await ready(page);await settleNavigation(page);await waitSaved(page,first);
      ok(requests.slice(beforeCompletedReload).every(r=>['probe','list','read','status'].includes(r.action)),'Reload of completed song never starts its optional project');equal(f.coreSnapshot(),completed,'Completed rediscovery has no second catalog effect');
      ok((await page.locator(row(first)).textContent()).includes('project pending'),'Saved master and unfinished project are shown separately');
      await show(page.locator(row(first)));await capture(page,'project-pending-phone390.png');
      const pendingTarget={workspace_id:1,track_id:receipt(first).production_track_id,upload_id:randomBytes(16).toString('hex')};
      const pending=await f.stem.checked(f.stem.request(pendingTarget,'probe'));
      await f.stem.checked(f.stem.init(pendingTarget,{manifest:{zip:intakeDescriptor('project','Evening light REAPER.zip',f.project),files:[intakeDescriptor('project','Piano.mp3',f.mp3)],rpp:intakeDescriptor('project','Session.rpp',f.rpp)},fields:{intake_session_id:saved(first).session_id}}));
      const readBefore=await nativeProjectRead(context,receipt(first),'Pending associated project');
      equal(readBefore.items.length,1,'Native rediscovery retains exactly one original project staging identity');
      ok(readBefore.items[0].can_resume&&readBefore.items[0].status!=='stale','Pending project stays resumable after the native page reload');
      equal((await f.stem.checked(f.stem.request(pendingTarget,'probe'))).target_revision,pending.target_revision,'Native pending project reload preserves its reviewed target revision');
      await choose(page,first,'project',f.project,'Original package.zip');lose.add('save_finish');await page.locator(row(first)+' [data-intake-resume]').click();
    }else{
      if(label==='phone320'){
        const reached=new Promise(resolve=>heldChunk=resolve);await page.locator(row(first)+' [data-intake-resume]').click();await reached;
        await page.locator('[data-intake-pause]').click();releaseChunk?.();await waitIdle(page,first);
        await page.waitForFunction(id=>document.querySelector(`[data-intake-item="${id}"] .mi-state`)?.textContent==='Paused',first);
        equal(saved(first).status,'paused','Actual Pause queue retains its existing server upload');
        const paused=f.snapshot(),before=requests.length;await captureTransport(page);await page.reload();await ready(page);await settleNavigation(page);equal(f.snapshot(),paused,'A paused queue survives reload without a state change');
        ok(requests.slice(before).every(r=>['probe','list','read','status'].includes(r.action)),'Reopening a paused queue never starts work');
        await show(page.locator(row(first)+' .mi-status'));await capture(page,'paused-phone320.png');
        for(const [role,bytes,name]of [['master',f.files.master,'Evening light.wav'],['artwork',f.artwork,'Cover.png'],['project',f.project,'Evening light REAPER.zip']])await choose(page,first,role,bytes,name);
        await page.locator(row(first)+' [data-intake-resume]').click();
      }else await page.locator('[data-intake-start]').click();
    }
    const review=page.locator('[role="dialog"]').filter({has:page.locator('[data-review-save]')});await waitReview(page,review,first);
    equal(saved(first).status,'committed',label+' master is saved independently before project review');
    equal(count('track_stems'),stemsBefore,label+' reviewed project has not activated new stems yet');
    ok((await review.textContent()).includes('Piano.mp3'),label+' actual ZIP parser shows the exact original stem');
    const reviewLayout=await review.evaluate(node=>({width:node.getBoundingClientRect().width,scroll:node.scrollWidth,client:node.clientWidth,buttons:[...node.querySelectorAll('button')].filter(n=>n.getClientRects().length).map(n=>n.getBoundingClientRect().height)}));
    ok(reviewLayout.width<=width&&reviewLayout.scroll<=reviewLayout.client+1,label+' REAPER review fits the viewport');ok(reviewLayout.buttons.every(height=>height>=43.5),label+' REAPER review actions have44px targets');
    if(label==='phone320')await restoreActionGeometry(page,review,label);
    await capture(page,'project-review-'+label+'.png');
    if(label==='phone320'){
      await review.locator('[data-review-cancel]').click();await waitSaved(page,first);
      await page.waitForFunction(id=>/optional.*cancelled/i.test(document.querySelector(`[data-intake-item="${id}"]`)?.textContent||''),first);
      equal(f.query('SELECT COUNT(*) AS n FROM track_stems WHERE track_id=?',[receipt(first).production_track_id])[0].n,0,'Cancelling review leaves the saved song without new stems');
      const cancelSnapshot=f.coreSnapshot(),before=requests.length;await captureTransport(page);await page.reload();await ready(page);await settleNavigation(page);equal(f.coreSnapshot(),cancelSnapshot,'Reload retains the cancelled optional project without starting again');ok(requests.slice(before).every(r=>['probe','list','read','status'].includes(r.action)),'Cancelled project recovery is read-only');
    }else{
      await review.locator('[data-review-save]').click();
      if(label==='phone390'){
        await page.waitForFunction(id=>document.querySelector(`[data-intake-item="${id}"] .mi-status.error`),first);
        const recovered=await f.stem.checked(f.stem.request({workspace_id:1,track_id:receipt(first).production_track_id,upload_id:'0'.repeat(32)},'list'));equal(recovered.items[0].status,'complete','Lost project final acknowledgement preserves its completed server receipt');
        const before=requests.length,core=f.coreSnapshot();await captureTransport(page);await page.reload();await ready(page);await settleNavigation(page);await waitSaved(page,first,true);
        ok(requests.slice(before).every(r=>['probe','list','read','status'].includes(r.action)),'Reload discovers completed project without save/init/chunk requests');equal(f.coreSnapshot(),core,'Project recovery cannot rewrite the saved song or stems');
      }else await waitSaved(page,first,true);
      const stem=f.query('SELECT * FROM track_stems WHERE track_id=?',[receipt(first).production_track_id]);equal(stem.length,1,label+' exact intended production track receives one stem');equal(hash(readFileSync(join(f.root,stem[0].file_path))),hash(f.mp3),label+' production parser saved the original MP3');
      if(label==='desktop')await waitSaved(page,second);
      const afterNative=await nativeProjectRead(context,receipt(first),label+' completed project');equal(afterNative.items[0].status,'complete',label+' native reload keeps the original completed project current');ok(afterNative.items[0].receipt.available,label+' native reload retains current project availability');
    }
    if(label==='desktop')await waitSaved(page,second);
    else{
      // Drafts keep their association metadata after a reload but require the
      // original browser file to be selected again before explicit start.
      await choose(page,second,'master',f.wav,'Morning glass.wav');await page.locator(row(second)+' [data-intake-resume]').click();await waitSaved(page,second);
    }
    equal(count('artist_catalog_tracks_v181'),catalogBefore+2,label+' two intended rows produce exactly two catalog songs');
    const firstReceipt=receipt(first),secondReceipt=receipt(second);
    ok(firstReceipt.catalog_track_id!==secondReceipt.catalog_track_id&&firstReceipt.production_track_id!==secondReceipt.production_track_id,label+' song identities and production targets never cross');
    const firstCatalog=f.query('SELECT * FROM artist_catalog_tracks_v181 WHERE id=?',[firstReceipt.catalog_track_id])[0],secondCatalog=f.query('SELECT * FROM artist_catalog_tracks_v181 WHERE id=?',[secondReceipt.catalog_track_id])[0];
    equal([Number(firstCatalog.album_id),Number(secondCatalog.album_id),Number(firstCatalog.is_published),Number(secondCatalog.is_published)],[1,0,0,0],label+' exact album choices and unpublished state survive the batch');
    equal(hash(readFileSync(join(f.root,firstCatalog.audio_path))),hash(f.files.master),label+' first song retains its own master');equal(hash(readFileSync(join(f.root,secondCatalog.audio_path))),hash(f.wav),label+' second song retains its own master');
    ok(firstReceipt.cover_photo_id>0&&secondReceipt.cover_photo_id===null,label+' optional artwork stays on the selected song only');
    await geometry(page,label+' completed queue');await show(page.locator(row(first)));await capture(page,'completed-'+label+'.png');
    const editor=page.locator(row(first)+' [data-intake-links]').getByRole('link',{name:'Edit song details',exact:true});const href=await editor.getAttribute('href');ok(href.includes('edit='+firstReceipt.catalog_track_id),label+' editor opens the exact saved catalog identity');
    await editor.click();await page.waitForURL('**/music-library.php?**');equal((await page.locator('input[name="id"]').inputValue()),String(firstReceipt.catalog_track_id),label+' native editor loads the intended saved song');await settleNavigation(page);
    if(label==='desktop'){await show(page.locator('#editor'));await capture(page,'native-editor-desktop.png');}
    await page.goto(f.base+'/music-project-import.php?workspace=1&track='+firstReceipt.catalog_track_id);await page.locator('#stemZipInput').waitFor();await settleNavigation(page);
    if(label==='phone390'){
      ok((await page.locator('body').textContent()).includes('Audio available'),'Exact native project page reports saved stem availability');
      await show(page.locator('.project-card').first());await capture(page,'native-project-phone390.png');
    }
    await page.goto(f.base+'/music-intake.php?workspace=1');await ready(page);await settleNavigation(page);
    if(label==='phone390'){
      f.execute('UPDATE track_projects SET project_name=? WHERE track_id=?',['Later independently edited project',firstReceipt.production_track_id]);
      const changed=f.coreSnapshot();await page.getByRole('button',{name:'Check saved uploads',exact:true}).click();
      await page.waitForFunction(id=>/current.*changed|project.*changed|no longer/i.test(document.querySelector(`[data-intake-item="${id}"] .mi-status`)?.textContent||''),first);
      equal(f.coreSnapshot(),changed,'Reopening a stale completed project cannot restore or overwrite its old revision');
      equal(await page.locator(row(first)+' [data-intake-resume]').isVisible(),false,'A completed old project receipt never offers an automatic replacement');
      equal(await page.locator(row(first)+' .mi-state').textContent(),'Song saved · project changed','A retained completed receipt distinguishes a changed current project');
      ok(await page.locator(row(first)+' .mi-status').evaluate(el=>el.classList.contains('error')&&!el.classList.contains('success')),'Changed project availability uses attention styling');
      await show(page.locator(row(first)+' .mi-status'));await capture(page,'project-changed-phone390.png');
    }
    if(label==='phone320'){
      const prior=await page.locator('[data-intake-item]').count();await page.locator('[data-intake-masters]').setInputFiles(Array.from({length:31},(_,i)=>file('Too many '+i+'.wav',f.wav,'audio/wav')));
      equal(await page.locator('[data-intake-item]').count(),prior,'An oversized browser batch is rejected without partial draft rows');ok((await page.locator('#musicIntake').textContent()).includes('30'),'Browser batch limit explains the allowed size');
      f.execute('UPDATE users SET enabled=0 WHERE id=11');const revoked=f.snapshot();await page.getByRole('button',{name:'Check saved uploads',exact:true}).click();await page.getByRole('heading',{name:'Song intake unavailable',exact:true}).waitFor();
      equal(await page.locator('[data-intake-item]').count(),0,'Current authority loss clears private queue titles, file identities and actions');equal(await page.evaluate(()=>localStorage.getItem('vp3.music-intake.v1:11:1')),null,'Current authority loss removes the old workspace browser checkpoint');equal(f.snapshot(),revoked,'Revoked refresh performs no upload or catalog write');
      await capture(page,'revoked-phone320.png');f.execute('UPDATE users SET enabled=1 WHERE id=11');
    }
    await captureTransport(page);await context.close();
  }
  // Keep the original mouse journeys intact and qualify keyboard use on a
  // separate real queue. A disabled upload trigger is not a focus-return target.
  {
    const context=await contextFor(320,740);context.setDefaultTimeout(30000);context.setDefaultNavigationTimeout(30000);
    const page=await context.newPage();activePage=page;page.on('pageerror',error=>errors.push(error.message));
    const requests=[];liveRequests=requests;
    page.on('request',request=>{
      const url=new URL(request.url());if(url.origin!==f.base)return;
      const endpoint=url.pathname==='/api/music-intake-v1.php'?'intake':url.pathname==='/api/stem-direct-v79.php'?'stem':null;
      if(endpoint)requests.push({endpoint,action:requestFields(request).action});
    });
    try{
      await page.goto(f.base+'/music-intake.php?workspace=1');await ready(page);await settleNavigation(page);
      const beforeIds=new Set(await page.locator('[data-intake-item]').evaluateAll(nodes=>nodes.map(n=>n.dataset.intakeItem)));
      await page.locator('[data-intake-masters]').setInputFiles(file('Keyboard evening.wav',f.files.master,'audio/wav'));
      const ids=(await page.locator('[data-intake-item]').evaluateAll(nodes=>nodes.map(n=>n.dataset.intakeItem))).filter(id=>!beforeIds.has(id));
      equal(ids.length,1,'Keyboard320 prepares one distinct intended song');
      const id=ids[0];await choose(page,id,'project',f.project,'Keyboard evening REAPER.zip');
      const catalogBefore=count('artist_catalog_tracks_v181');
      await page.evaluate(()=>{
        const identify=node=>{
          if(node?.matches('[data-intake-resume]'))return 'start-song';
          if(node?.matches('[data-review-project="project_name"]'))return 'project-name';
          if(node?.matches('[data-review-project="tempo_bpm"]'))return 'tempo-bpm';
          if(node?.matches('[data-review-track="title"]'))return 'track-title';
          if(node?.matches('[data-review-autofill]'))return 'restore';
          if(node?.matches('[data-review-save]'))return 'save';
          if(node?.matches('[data-intake-masters]'))return 'masters';
          if(node?.matches('button')&&node.textContent==='Start another batch')return 'new-batch';
          return 'other';
        };
        const keys=[];
        document.addEventListener('keydown',event=>{
          if(['Enter','Tab','Escape'].includes(event.key))keys.push({key:event.key,shift:event.shiftKey,trusted:event.isTrusted,
            repeat:event.repeat,alt:event.altKey,ctrl:event.ctrlKey,meta:event.metaKey,target:identify(event.target)});
        },true);
        window.__intakeKeyboardProbe={keys,focus:()=>identify(document.activeElement),
          background:()=>[...document.body.children].filter(node=>!node.matches('.stem-import-review-shell')).map((node,index)=>({index,tag:node.tagName,id:node.id,inert:node.inert}))};
      });
      const focus=()=>page.evaluate(()=>window.__intakeKeyboardProbe.focus()),focusStates=[];
      const backgroundBefore=await page.evaluate(()=>window.__intakeKeyboardProbe.background());
      await page.waitForFunction(id=>{const action=document.querySelector(`[data-intake-item="${id}"] [data-intake-resume]`);return action&&!action.disabled&&!action.hidden;},id);
      await page.locator(row(id)+' [data-intake-resume]').focus();focusStates.push(await focus());
      equal(focusStates.at(-1),'start-song','Keyboard320 can focus the native Start song action');
      await page.keyboard.press('Enter');
      const review=page.locator('[role="dialog"]').filter({has:page.locator('[data-review-save]')});await waitReview(page,review,id);
      equal(saved(id).status,'committed','Keyboard320 Enter saves the master before project review');
      const originalReceiptJson=saved(id).receipt_json,target=receipt(id);
      await page.waitForFunction(()=>document.activeElement?.matches('[data-review-project="project_name"]'));
      focusStates.push(await focus());equal(focusStates.at(-1),'project-name','Keyboard320 review initially focuses editable Project name');
      const backgroundDuring=await page.evaluate(()=>window.__intakeKeyboardProbe.background());
      equal(backgroundDuring,backgroundBefore.map(node=>({...node,inert:true})),'Keyboard320 review makes the existing background inert');
      await page.keyboard.press('Tab');focusStates.push(await focus());
      equal(focusStates.at(-1),'tempo-bpm','Keyboard320 native Tab reaches the next editable project field');
      await page.keyboard.press('Shift+Tab');focusStates.push(await focus());
      equal(focusStates.at(-1),'project-name','Keyboard320 native Shift+Tab returns to Project name');
      await page.keyboard.press('Shift+Tab');await page.keyboard.press('Shift+Tab');focusStates.push(await focus());
      equal(focusStates.at(-1),'restore','Keyboard320 native Shift+Tab reaches the first dialog action');
      await page.keyboard.press('Shift+Tab');focusStates.push(await focus());
      equal(focusStates.at(-1),'save','Keyboard320 native Shift+Tab wraps inside the dialog to Save Import');
      await page.keyboard.press('Tab');focusStates.push(await focus());
      equal(focusStates.at(-1),'restore','Keyboard320 native Tab wraps inside the dialog to Restore Parsed Suggestions');
      await page.keyboard.press('Escape');await review.waitFor({state:'detached'});
      equal(await review.count(),0,'Keyboard320 native Escape closes the project review');
      await page.waitForFunction(id=>{
        const item=document.querySelector(`[data-intake-item="${id}"]`),batch=[...document.querySelectorAll('#musicIntake button')].find(node=>node.textContent==='Start another batch');
        return /optional.*cancelled/i.test(item?.textContent||'')&&batch&&!batch.disabled;
      },id);
      const retained={catalogsAdded:count('artist_catalog_tracks_v181')-catalogBefore,status:saved(id).status,receiptJson:saved(id).receipt_json};
      equal(retained,{catalogsAdded:1,status:'committed',receiptJson:originalReceiptJson},'Keyboard320 Escape retains exactly one committed song and its original receipt');
      const catalog=f.query('SELECT * FROM artist_catalog_tracks_v181 WHERE id=?',[target.catalog_track_id])[0];
      const masterSha256=hash(readFileSync(join(f.root,catalog.audio_path))),expectedMasterSha256=hash(f.files.master);
      equal(masterSha256,expectedMasterSha256,'Keyboard320 Escape preserves the exact saved listening master bytes');
      const projects=f.query('SELECT status,state_json FROM music_stem_recovery_v1 WHERE owner_user_id=? AND workspace_id=? AND track_id=?',[11,1,target.production_track_id]);
      const cancellation={projects:projects.length,status:projects[0]?.status,reviewApproved:projects.length===1?JSON.parse(projects[0].state_json).review_approved:null,
        stems:Number(f.query('SELECT COUNT(*) AS n FROM track_stems WHERE track_id=?',[target.production_track_id])[0].n),
        aborts:requests.filter(request=>request.endpoint==='stem'&&request.action==='abort').length,
        activationActions:requests.filter(request=>request.endpoint==='stem'&&['review','save_open','save_rpp','save_db','row_add','file_place','save_finish'].includes(request.action)).map(request=>request.action)};
      equal(cancellation,{projects:1,status:'cancelled',reviewApproved:false,stems:0,aborts:1,activationActions:[]},'Keyboard320 Escape performs one real project abort without approving or activating stems');
      const backgroundAfter=await page.evaluate(()=>window.__intakeKeyboardProbe.background());
      equal(backgroundAfter,backgroundBefore,'Keyboard320 Escape restores every prior background inert state');
      const coreBefore=hash(JSON.stringify(f.coreSnapshot())),newBatch=page.getByRole('button',{name:'Start another batch',exact:true});
      await newBatch.focus();focusStates.push(await focus());
      equal(focusStates.at(-1),'new-batch','Keyboard320 can focus a current enabled action after cancellation');
      await page.keyboard.press('Enter');await page.waitForFunction(()=>document.activeElement?.matches('[data-intake-masters]'));
      focusStates.push(await focus());
      const continued={focus:focusStates.at(-1),announcement:await page.locator('#musicIntake > [role="status"]').textContent(),coreSha256:hash(JSON.stringify(f.coreSnapshot()))};
      equal(continued,{focus:'masters',announcement:'New batch ready. Choose up to 30 listening masters.',coreSha256:coreBefore},'Keyboard320 native Enter starts another batch and focuses Listening masters without a server write');
      const keys=await page.evaluate(()=>window.__intakeKeyboardProbe.keys);
      const expectedKeys=[['Enter',false,'start-song'],['Tab',false,'project-name'],['Tab',true,'tempo-bpm'],['Tab',true,'project-name'],
        ['Tab',true,'track-title'],['Tab',true,'restore'],['Tab',false,'save'],['Escape',false,'restore'],['Enter',false,'new-batch']]
        .map(([key,shift,target])=>({key,shift,trusted:true,repeat:false,alt:false,ctrl:false,meta:false,target}));
      equal(keys,expectedKeys,'Keyboard320 records the exact trusted native Enter Tab Shift+Tab Escape sequence');
      evidence.push({label:'keyboard phone320',keyboardJourney:{version:1,viewport:[320,740],keys,focusStates,backgroundBefore,backgroundDuring,backgroundAfter,
        retained:{catalogsAdded:retained.catalogsAdded,status:retained.status,originalReceiptRetained:retained.receiptJson===originalReceiptJson},
        masterSha256,expectedMasterSha256,cancellation,dialogClosed:await review.count()===0,continued,coreBefore}});
    }finally{try{await captureTransport(page);}catch(_){transportCaptureError=true;}finally{await context.close();}}
  }
  equal(errors,[],'Native queue, parser, review and destination runtime emit no uncaught browser errors');
  ok(!/Fatal error|graph sync failed/.test(f.logs),'Actual host routes have all required production schema fields');
  equal(hashes(f.root,fixtureSources),fixtureSourceHashes,'Actual copied production source remains unchanged throughout the browser journey');
  equal(hashes(repository,fixtureSources),fixtureSourceHashes,'Browser evidence binds the exact current production source');
  equal(hashes(repository,harnessSources),harnessSourceHashes,'Browser harness source remains frozen throughout the journey');
  writeFileSync(join(artifacts,'evidence.json'),JSON.stringify({browser:engine,checks,skips:0,screenshots,evidence,sourceHashes:{...fixtureSourceHashes,...harnessSourceHashes},fixtureHostSha256:hash(readFileSync(join(f.root,'includes/bootstrap.php'))),chunkDiagnostics:transportDetails()},null,2)+'\n');
  console.log(`MUSIC_INTAKE_BROWSER_V1=PASS ${checks} checks; ${engine}; ${screenshots.length} screenshots; actual intake/v79 HTTP and native routes; zero skips`);
}catch(error){let pageText='',ack=null;try{await captureTransport(activePage);}catch(_){transportCaptureError=true;}try{pageText=await activePage?.locator('body').textContent();await activePage?.screenshot({path:join(artifacts,'failure.png')});}catch(_){}try{const value=f.droppedAck();ack={endpoint:value.endpoint,action:value.action,status:value.status};}catch(_){}writeFileSync(join(artifacts,'failure.json'),JSON.stringify({error:error.stack,checks,errors,pageText,ack,evidence,sourceHashes:{...fixtureSourceHashes,...harnessSourceHashes},requests:liveRequests.map(value=>Object.fromEntries(['endpoint','action','session_id','asset_key','chunk_index','workspace_id'].filter(key=>Object.hasOwn(value,key)).map(key=>[key,value[key]]))),chunkDiagnostics:transportDetails(),logs:f.logs},null,2));throw error;}
finally{await browser?.close();f.close();}
