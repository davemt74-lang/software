import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
import {randomUUID} from 'node:crypto';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const page=await browser.newPage({viewport:{width:1280,height:900}}),errors=[],requests=[],jobs=new Map();
page.on('pageerror',e=>errors.push(e.message));
const runtime=await fs.readFile(new URL('../coding-canvas-runtime-v1.js',import.meta.url),'utf8');
const data=runtime.match(/const samplePixel = '([^']+)'/)[1];
let paid=0,loseAdmission=false,conflict=false,selected=[],token='d'.repeat(64),holdPixels=null;
const prior=[{id:randomUUID(),title:'Earlier cover',source_revision:1},{id:randomUUID(),title:'Earlier illustration',source_revision:1}];
const done=(title,extra={})=>({id:randomUUID(),request_id:randomUUID(),title,message:'',status:'completed',operation:'generate',source_id:null,source_revision:2,image_available:true,saved_to_library:true,...extra});
for(let i=0;i<14;i++){const job=done(i===13?'Original cactus':i===12?'Original garden':'Older image '+i);jobs.set(job.id,job);}
const original=[...jobs.values()].at(-1);
await page.route('https://gallery.test/',r=>r.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;padding:12px;font:16px Arial;box-sizing:border-box}</style><main id="host"></main>'}));
await page.route('https://gallery.test/api',async route=>{
  const input=route.request().postDataJSON();requests.push(input);
  assert.equal(input.expected_permission,'a'.repeat(64));assert.equal(input.revision,2);
  const reply=value=>route.fulfill({json:{ok:true,...value}});
  if(input.action==='image_list'){
    const all=[...jobs.values()].reverse(),at=input.before?all.findIndex(j=>j.id===input.before):-1;
    return reply({image_jobs:all.slice(at+1,at+13)});
  }
  if(input.action==='image_reuse_catalog')return reply({image_reuse:{rows:prior,selected,revision_token:token,next_before:null}});
  if(input.action==='image_reuse_save'){
    if(conflict){conflict=false;return route.fulfill({status:409,json:{error:'The approved images changed. Reload before saving your selection.'}});}
    assert.equal(input.expected_collection,token);selected=input.selected;token='e'.repeat(64);
    for(const row of prior){if(selected.includes(row.id)){const job=done(row.title,{id:row.id,source_revision:1});jobs.set(job.id,job);}else jobs.delete(row.id);}
    return reply({image_reuse:{rows:prior,selected,revision_token:token,next_before:null}});
  }
  if(['image_pixels','image_reuse_pixels'].includes(input.action)){
    if(holdPixels)await holdPixels;
    return reply({image_pixels:{id:input.generation_id,title:jobs.get(input.generation_id)?.title||prior.find(p=>p.id===input.generation_id)?.title||'Private image',data}});
  }
  if(input.action==='image_edit'){
    let job=[...jobs.values()].find(j=>j.request_id===input.request_id);
    if(!job){job=done('New variation',{request_id:input.request_id,status:'queued',image_available:false,operation:'edit',source_id:input.options.source});jobs.set(job.id,job);}
    if(loseAdmission){loseAdmission=false;return route.fulfill({status:502,json:{error:'Interrupted response'}});}
    return reply({image_job:job});
  }
  const job=jobs.get(input.generation_id);assert.ok(job);
  if(input.action==='image_advance'&&job.status==='queued'){paid++;job.status='completed';job.image_available=true;}
  assert.ok(['image_status','image_advance'].includes(input.action));return reply({image_job:job});
});
async function mount({phone=false,enabled=true}={}){
  await page.goto('https://gallery.test/');
  await page.addStyleTag({content:await fs.readFile(new URL('../coding-canvas-image-gallery-v1.css',import.meta.url),'utf8')});
  for(const file of ['coding-canvas-images-v1.js','coding-canvas-image-gallery-v1.js'])await page.addScriptTag({content:await fs.readFile(new URL('../'+file,import.meta.url),'utf8')});
  await page.evaluate(({phone,enabled})=>{
    let generation=1;
    window.fixtureContext={key:'owner:7:app:2:a',canvasId:'10000000-0000-4000-8000-000000000001',revision:2,permission:'a'.repeat(64),canGenerate:enabled,canEdit:true,canManage:!phone,reference:null};
    const request=async(action,fields)=>{const response=await fetch('/api',{method:'POST',body:JSON.stringify({action,...fields})});const result=await response.json();if(!response.ok)throw Object.assign(new Error(result.error),{status:response.status});return result;};
    window.fixtureBridge=enabled?VP3CanvasImagesHostV1.createBridge({context:{owner:1,agent:7,canvasId:fixtureContext.canvasId,revision:2,sourceHash:'b'.repeat(64),permission:'a'.repeat(64),editEnabled:true},
      request,isCurrent:()=>generation===1,reply:()=>{}}):null;
    window.fixtureGallery=VP3CanvasImageGalleryV1.create({host:document.getElementById('host'),getContext:()=>fixtureContext,getBridge:()=>fixtureBridge,request});
    fixtureGallery.bind(fixtureContext);
    window.switchAccount=()=>{generation++;fixtureBridge?.close();fixtureBridge=null;fixtureContext={...fixtureContext,key:'different-owner',canGenerate:false};fixtureGallery.bind(fixtureContext);};
  },{phone,enabled});
  await page.locator('.vp3-image-gallery>summary').click();
}
const card=title=>page.locator('.vp3-image-gallery-card').filter({has:page.getByText(title,{exact:true})});
try{
  await mount();await card('Original cactus').waitFor();assert.equal(paid,0);
  await page.waitForFunction(()=>document.querySelectorAll('.vp3-image-gallery-card img[src]').length===2);
  assert.equal(requests.filter(r=>r.action==='image_pixels').length,2,'Opening a gallery bounds previews and creates no paid jobs');
  await card('Original cactus').getByRole('button',{name:'Preview',exact:true}).click();
  await page.locator('dialog[open] img').evaluate(image=>image.decode());
  assert.ok(await page.locator('dialog[open]').evaluate(el=>el.getBoundingClientRect().width>=innerWidth-2));
  await page.getByRole('button',{name:'Close image',exact:true}).click();
  await card('Original cactus').getByRole('button',{name:'Use as reference',exact:true}).click();
  await page.getByLabel('Describe your edit').fill('Make the pot white while keeping this cactus');
  await page.getByRole('button',{name:'Create variation',exact:true}).evaluate(el=>el.click());
  assert.equal(requests.filter(r=>r.action==='image_edit').length,0,'Synthetic DOM clicks cannot request a paid gallery variation');
  loseAdmission=true;
  await page.getByRole('button',{name:'Create variation',exact:true}).click();await card('New variation').getByText('completed',{exact:true}).waitFor();
  assert.equal(paid,1);assert.equal(requests.filter(r=>r.action==='image_edit').length,1,'A lost admission response recovers the same gallery job');
  assert.equal(original.status,'completed');assert.equal(jobs.get(original.id).id,original.id);
  await card('New variation').getByRole('button',{name:'View source image'}).click();
  await page.locator('dialog[open] p').getByText('Original cactus',{exact:true}).waitFor();await page.getByRole('button',{name:'Close image',exact:true}).click();
  await page.getByRole('button',{name:'Load earlier images',exact:true}).click();
  await page.waitForFunction(()=>document.querySelectorAll('.vp3-image-gallery-card').length===15);
  assert.equal(await page.locator('.vp3-image-gallery-card').count(),15,'Earlier result pages merge without losing originals or duplicating new variants');
  await page.getByText('Reuse images from earlier versions',{exact:true}).click();
  await page.getByRole('button',{name:'Preview Earlier cover',exact:true}).click();await page.locator('dialog[open]').waitFor();await page.getByRole('button',{name:'Close image',exact:true}).click();
  assert.deepEqual(selected,[],'Previewing an old result does not grant it to generated app code');
  await page.getByLabel('Earlier cover · version 1',{exact:true}).check();conflict=true;
  await page.getByRole('button',{name:'Allow selected images in this version'}).click();
  await page.getByText('The approved images changed. Reload before saving your selection.',{exact:true}).waitFor();
  assert.equal(await page.getByLabel('Earlier cover · version 1',{exact:true}).isChecked(),true,'A conflict preserves the owner draft for review');
  assert.equal(await page.getByRole('button',{name:'Allow selected images in this version'}).isDisabled(),true);
  await page.getByRole('button',{name:'Reload approved images'}).click();await page.getByLabel('Earlier cover · version 1',{exact:true}).uncheck();await page.getByLabel('Earlier cover · version 1',{exact:true}).check();
  await page.getByRole('button',{name:'Allow selected images in this version'}).click();await card('Earlier cover').waitFor();
  assert.equal(paid,1);assert.deepEqual(selected,[prior[0].id]);await card('Earlier cover').getByText('Approved from version 1',{exact:true}).waitFor();
  if(process.env.VP3_GALLERY_SCREENSHOTS){await fs.mkdir(process.env.VP3_GALLERY_SCREENSHOTS,{recursive:true});await page.screenshot({path:process.env.VP3_GALLERY_SCREENSHOTS+'/owner-gallery.png',fullPage:true});}
  prior[0].available=false;await page.getByRole('button',{name:'Reload approved images'}).click();
  await page.getByLabel('Earlier cover · version 1 · unavailable',{exact:true}).uncheck();
  assert.equal(await page.getByRole('button',{name:'Preview Earlier cover',exact:true}).isDisabled(),true,'An unavailable approved image remains removable');
  await page.getByRole('button',{name:'Allow selected images in this version'}).click();
  await page.waitForFunction(id=>!document.querySelector('[data-image-id="'+id+'"]'),prior[0].id);assert.equal(paid,1);
  await page.setViewportSize({width:390,height:844});await mount({phone:true});await card('Original cactus').waitFor();
  assert.equal(await page.getByText('Reuse images from earlier versions',{exact:true}).isVisible(),false,'The phone gallery cannot offer owner-only approval controls');
  assert.ok(await page.locator('body').evaluate(el=>el.scrollWidth<=innerWidth),'Phone gallery has no horizontal page overflow');
  await card('Original cactus').getByRole('button',{name:'Preview',exact:true}).click();
  assert.ok(await page.locator('dialog[open]').evaluate(el=>Math.abs(el.getBoundingClientRect().width-innerWidth)<2&&Math.abs(el.getBoundingClientRect().height-innerHeight)<2),'Phone image review fills the viewport');
  if(process.env.VP3_GALLERY_SCREENSHOTS){await fs.mkdir(process.env.VP3_GALLERY_SCREENSHOTS,{recursive:true});await page.screenshot({path:process.env.VP3_GALLERY_SCREENSHOTS+'/phone-fullscreen.png'});}
  await page.getByRole('button',{name:'Close image',exact:true}).click();
  let release;holdPixels=new Promise(resolve=>{release=resolve;});
  const request=page.waitForRequest(req=>req.postDataJSON()?.action==='image_pixels');
  await card('Older image 8').getByRole('button',{name:'Preview',exact:true}).click();await request;
  await page.evaluate(()=>window.switchAccount());release();holdPixels=null;
  assert.equal(await page.locator('dialog[open]').count(),0);assert.equal(await page.locator('.vp3-image-gallery img[src]').count(),0,'Account changes remove previews and discard late private pixels');
  await page.setViewportSize({width:1280,height:900});await mount();await card('Original cactus').waitFor();
  for(let i=0;i<14;i++){const job=done('History refresh image '+i);jobs.set(job.id,job);}
  await page.getByRole('button',{name:'Refresh images',exact:true}).click();await card('History refresh image 13').waitFor();
  assert.equal(await page.locator('.vp3-image-gallery-card').count(),12,'Refreshing restarts the cursor after more than one page of new images');
  await page.getByRole('button',{name:'Load earlier images',exact:true}).click();await page.waitForFunction(()=>document.querySelectorAll('.vp3-image-gallery-card').length===24);
  await page.getByRole('button',{name:'Load earlier images',exact:true}).click();await page.waitForFunction(()=>document.querySelectorAll('.vp3-image-gallery-card').length===29);
  assert.equal(new Set(await page.locator('.vp3-image-gallery-card').evaluateAll(cards=>cards.map(c=>c.dataset.imageId))).size,29,'Refresh and older pages retain every intervening result exactly once');
  await mount({enabled:false});const before=requests.length;
  await page.getByText('Apply a tested app version and enable image generation to use its gallery.',{exact:true}).waitFor();
  assert.equal(requests.length,before,'An unapproved version cannot read history or spend credits through the gallery');
  assert.deepEqual(errors,[]);
  console.log('Canvas gallery browser passed: bounded previews, full-screen phone review, genuine edits, lost-response recovery, lineage, pagination, explicit continuity, stale review, revocation and account teardown.');
}finally{await browser.close();}
