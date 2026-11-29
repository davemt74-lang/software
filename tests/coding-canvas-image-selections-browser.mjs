import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
import {randomUUID} from 'node:crypto';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const context=await browser.newContext(),page=await context.newPage(),errors=[],writes=[],receipts=new Map();
const source=await fs.readFile(new URL('../coding-canvas-runtime-v1.js',import.meta.url),'utf8'),data=source.match(/const samplePixel = '([^']+)'/)[1];
const a=randomUUID(),b=randomUUID(),bad=randomUUID(),jobs=new Map([[a,'Original cover'],[b,'Cover variation'],[bad,'Unfinished image']]);
let version=0,selected=null,previous=null,lose=false,revoked=false,hold=null;
const token=()=>version.toString(16).padStart(64,'0');
const view=()=>({revision_token:token(),areas:[{name:'cover',label:'Cover image',image_id:revoked?null:selected,title:!revoked&&selected?jobs.get(selected):'',available:!!selected&&!revoked,has_selection:!!selected,can_undo:!!previous&&!revoked,previous_image_id:revoked?null:previous,previous_title:!revoked&&previous?jobs.get(previous):''}]});
page.on('pageerror',e=>errors.push(e.message));context.on('page',p=>p.on('pageerror',e=>errors.push(e.message)));
await context.route('https://choices.test/',r=>r.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:12px;font:16px Arial}iframe{width:100%;height:480px;border:1px solid #ddd;box-sizing:border-box}</style><main id="app"></main><section id="gallery"></section>'}));
await context.route('https://choices.test/api',async route=>{
  const input=route.request().postDataJSON();assert.equal(input.expected_permission,'a'.repeat(64));
  const ok=value=>route.fulfill({json:{ok:true,...value}}),deny=(status,error)=>route.fulfill({status,json:{error}});
  if(input.action==='image_selections')return ok({image_selections:view()});
  if(input.action==='image_list')return ok({image_jobs:[...jobs].map(([id,title])=>({id,request_id:id,title,message:'',status:id===bad?'failed':'completed',image_available:id!==bad,saved_to_library:id!==bad,source_revision:1}))});
  if(input.action==='image_reuse_catalog')return ok({image_reuse:{rows:[],selected:[],revision_token:'b'.repeat(64),next_before:null}});
  if(input.action==='image_selection_save'){
    writes.push(input);if(revoked)return deny(403,'Image access changed.');
    const key=input.automatic?input.automatic.trigger+':'+input.automatic.key+':'+input.area:input.request_id;
    const plan=JSON.stringify([input.area,input.operation,input.generation_id,input.automatic||null,input.automatic?null:input.expected_selection]);
    if(receipts.has(key)){const receipt=receipts.get(key);if(receipt.plan!==plan)return deny(409,'This image selection request already has a different choice.');return ok({image_selections:{...view(),duplicate:true,applied:receipt.version===version}});}
    if(input.expected_selection!==token())return deny(409,'The saved image choices changed. Reload image areas before saving.');
    if(input.generation_id===bad)return deny(409,'Choose a completed image.');
    const next=input.operation==='undo'?previous:input.generation_id;previous=selected;selected=next;version++;receipts.set(key,{plan,version});
    if(lose){lose=false;return deny(502,'Interrupted selection response. Use Recover last image choice.');}
    return ok({image_selections:{...view(),duplicate:false,applied:true}});
  }
  if(['image_selection_pixels','image_pixels'].includes(input.action)){
    if(input.action==='image_selection_pixels'&&hold)await hold;
    if(revoked)return deny(403,'Image access changed.');
    if(input.action==='image_selection_pixels'&&input.expected_selection!==token())return deny(409,'The saved image choices changed.');
    const id=input.action==='image_selection_pixels'?selected:input.generation_id;
    return ok({image_pixels:{id,title:jobs.get(id),data,...(input.action==='image_selection_pixels'?{area:input.area,revision_token:token()}:{})}});
  }
  throw Error('Unexpected image request: '+input.action);
});
const artifact={html:'<h1>Image selection app</h1><p id="startup"></p><p id="result">Ready</p><button id="choose">Choose variation</button><button id="undo">Undo choice</button><button id="bad">Choose unfinished</button><button id="automatic">Run scene event</button><div DATA-CANVAS-IMAGE-SLOT="cover" DATA-CANVAS-IMAGE-LABEL="Cover image"></div>',css:'button{min-height:44px;margin:4px}#result{overflow-wrap:anywhere;max-height:4rem;overflow:auto}',
  js:`const show=p=>p.then(v=>CanvasUI.text('#result',JSON.stringify(v))).catch(e=>CanvasUI.text('#result',e.message));CanvasImages.select('cover','${a}').catch(e=>CanvasUI.text('#startup',e.message));CanvasUI.on('#choose','click',()=>show(CanvasImages.select('cover','${b}')));CanvasUI.on('#undo','click',()=>show(CanvasImages.undo('cover')));CanvasUI.on('#bad','click',()=>show(CanvasImages.select('cover','${bad}')));CanvasUI.on('#automatic','click',()=>show(CanvasImages.select('cover','${a}',{automatic:{trigger:'event',key:'scene:one'}})));`};
async function mount(p,phone=false,mode='live',providedArtifact=artifact,expectFailure=false){
  await p.setViewportSize(phone?{width:390,height:844}:{width:1280,height:900});await p.goto('https://choices.test/');
  await p.addStyleTag({content:await fs.readFile(new URL('../coding-canvas-image-gallery-v1.css',import.meta.url),'utf8')});
  for(const file of ['coding-canvas-runtime-v1.js','coding-canvas-image-selections-v1.js','coding-canvas-images-v1.js','coding-canvas-image-gallery-v1.js'])await p.addScriptTag({content:await fs.readFile(new URL('../'+file,import.meta.url),'utf8')});
  await p.evaluate(({artifact,phone,mode})=>{
    const runtime=VP3CanvasRuntimeV1,frame=document.createElement('iframe'),nonce=runtime.token();frame.sandbox='allow-scripts';let active=true;
    const request=async(action,fields,signal)=>{const response=await fetch('/api',{method:'POST',signal,body:JSON.stringify({action,...fields})});const result=await response.json();if(!response.ok)throw Object.assign(new Error(result.error),{status:response.status});return result;};
    const bridge=VP3CanvasImagesHostV1.createBridge({context:{owner:1,agent:7,canvasId:'10000000-0000-4000-8000-000000000001',revision:1,sourceHash:'b'.repeat(64),permission:'a'.repeat(64),automaticTriggers:['event'],hasAreas:VP3CanvasImageSelectionsV1.hasAreas(artifact.html)},request,isCurrent:()=>active,
      reply:message=>frame.contentWindow?.postMessage({channel:runtime.channel,nonce,...message},'*'),report:()=>{}});
    const ctx={key:'owner:1:7:app:1',canvasId:'10000000-0000-4000-8000-000000000001',revision:1,permission:'a'.repeat(64),canGenerate:mode==='live',canEdit:false,canManage:!phone};
    const gallery=VP3CanvasImageGalleryV1.create({host:document.getElementById('gallery'),getContext:()=>active?ctx:null,getBridge:()=>active?bridge:null,request});gallery.bind(ctx);
    window.addEventListener('message',event=>{if(event.source!==frame.contentWindow||event.origin!=='null'||event.data?.channel!==runtime.channel||event.data.nonce!==nonce)return;
      if(event.data.kind==='error')window.fixtureFault=true;if(event.data.kind==='ready'){window.fixtureReady=true;if(mode==='live')bridge.startSelections();}if(event.data.kind==='image_rpc')void bridge.receive(event.data);});
    window.closeChoices=()=>{active=false;bridge.close();frame.remove();gallery.bind(null);};
    frame.srcdoc=runtime.createDocument({channel:runtime.channel,nonce,parentOrigin:location.origin,artifact,state:{},workerKey:runtime.token(),maxText:runtime.maxText,stateLimit:runtime.stateLimit,canSaveState:false,images:{mode,automatic:{triggers:['event'],timer_interval_seconds:60}}});document.getElementById('app').append(frame);
  },{artifact:providedArtifact,phone,mode});
  await p.waitForFunction(fail=>fail?window.fixtureFault===true:window.fixtureReady===true,expectFailure);return p.frameLocator('iframe');
}
const card=(p,title)=>p.locator('.vp3-image-gallery-card').filter({has:p.getByText(title,{exact:true})});
const gallery=async p=>{await p.locator('.vp3-image-gallery>summary').click();await p.getByRole('combobox',{name:'Image area',exact:true}).waitFor();};
const choose=async(p,title)=>{await card(p,title).getByRole('button',{name:'Use in app',exact:true}).click();await p.getByRole('button',{name:'Use selected image',exact:true}).click();};
try{
  let app=await mount(page);await app.locator('#startup').getByText(/Use a button/).waitFor();assert.equal(writes.length,0,'A startup script cannot make a manual image selection');
  await gallery(page);await choose(page,'Original cover');await app.getByRole('img',{name:'Original cover',exact:true}).waitFor();assert.equal(version,1);
  app=await mount(page);await app.getByRole('img',{name:'Original cover',exact:true}).waitFor();assert.equal(version,1,'Reloading restores a choice without writing another choice or generating');
  await gallery(page);await card(page,'Cover variation').getByRole('button',{name:'Preview',exact:true}).click();await page.locator('dialog[open]').waitFor();
  assert.equal(selected,a,'Previewing a replacement leaves the active image unchanged');await page.getByRole('button',{name:'Close image',exact:true}).click();
  await choose(page,'Cover variation');await app.getByRole('img',{name:'Cover variation',exact:true}).waitFor();await page.getByRole('button',{name:'Undo image choice',exact:true}).click();await app.getByRole('img',{name:'Original cover',exact:true}).waitFor();
  selected=b;previous=a;version++;await card(page,'Original cover').getByRole('button',{name:'Use in app',exact:true}).click();await page.getByRole('button',{name:'Use selected image',exact:true}).click();
  await page.getByText('The saved image choices changed. Reload image areas before saving.',{exact:true}).waitFor();assert.equal(selected,b);assert.equal(await page.getByRole('button',{name:'Use selected image',exact:true}).isDisabled(),true);
  await page.getByRole('button',{name:'Reload image areas',exact:true}).click();await page.getByText('Last loaded choice: Cover variation · Previous: Original cover',{exact:true}).waitFor();
  await page.getByRole('button',{name:'Use selected image',exact:true}).click();await app.getByRole('img',{name:'Original cover',exact:true}).waitFor();
  lose=true;await choose(page,'Cover variation');await page.getByRole('button',{name:'Recover last image choice',exact:true}).waitFor();const committed=version;
  app=await mount(page);await gallery(page);await page.getByRole('button',{name:'Recover last image choice',exact:true}).click();await app.getByRole('img',{name:'Cover variation',exact:true}).waitFor();assert.equal(version,committed,'An uncertain selection recovers after reload without duplicating its mutation');
  await app.getByRole('button',{name:'Run scene event',exact:true}).click();await app.getByRole('img',{name:'Original cover',exact:true}).waitFor();
  await app.getByRole('button',{name:'Choose variation',exact:true}).click();await app.getByRole('img',{name:'Cover variation',exact:true}).waitFor();const manualVersion=version;
  await app.getByRole('button',{name:'Run scene event',exact:true}).click();await app.locator('#result').getByText(/"applied":false/).waitFor();assert.equal(version,manualVersion);assert.equal(selected,b,'An old automatic event preserves the later user choice');
  assert.doesNotMatch(await app.locator('#result').innerText(),/data:image|user-media|asset_id|reuse_grant/,'The generated worker receives only the safe selection projection');
  await app.getByRole('button',{name:'Choose unfinished',exact:true}).click();await app.locator('#result').getByText('Choose a completed image.',{exact:true}).waitFor();assert.equal(await app.getByRole('img',{name:'Cover variation',exact:true}).count(),1);
  assert.doesNotMatch(await app.locator('#result').innerText(),/data:image|user-media/);
  const phone=await context.newPage(),phoneApp=await mount(phone,true);await phoneApp.getByRole('img',{name:'Cover variation',exact:true}).waitFor();await gallery(phone);
  assert.equal(await phone.getByText('Reuse images from earlier versions',{exact:true}).isVisible(),false);await choose(phone,'Original cover');await phoneApp.getByRole('img',{name:'Original cover',exact:true}).waitFor();
  await app.getByRole('img',{name:'Original cover',exact:true}).waitFor({timeout:10000});assert.ok(await phone.locator('body').evaluate(el=>el.scrollWidth<=innerWidth),'Phone choices fit without horizontal page scrolling');
  await page.evaluate(()=>scrollTo(0,0));await phone.evaluate(()=>scrollTo(0,0));await app.locator('img').evaluate(image=>image.decode());await phoneApp.locator('img').evaluate(image=>image.decode());
  if(process.env.VP3_SELECTION_SCREENSHOTS){await fs.mkdir(process.env.VP3_SELECTION_SCREENSHOTS,{recursive:true});await phone.screenshot({path:process.env.VP3_SELECTION_SCREENSHOTS+'/phone-choices.png',fullPage:true});await page.screenshot({path:process.env.VP3_SELECTION_SCREENSHOTS+'/desktop-choices.png',fullPage:true});}
  revoked=true;await app.getByText('Saved image unavailable. Choose another image in Images.',{exact:true}).waitFor({timeout:10000});await phoneApp.getByText('Saved image unavailable. Choose another image in Images.',{exact:true}).waitFor({timeout:10000});assert.equal(await app.locator('img').count(),0);
  revoked=false;let release;hold=new Promise(resolve=>release=resolve);await phone.close();await mount(page);await page.evaluate(()=>window.closeChoices());release();hold=null;assert.equal(await page.locator('iframe,.vp3-image-gallery img[src]').count(),0,'Account teardown removes private selections and discards late pixels');
  const beforeSample=writes.length,sample=await mount(page,false,'sample',{
    html:'<button id="sample">Generate sample choice</button><button id="overflow">Try excess images</button><button id="clobber">Try replacing area parent</button><p id="sample-result"></p><section id="wrapper"><div data-canvas-image-slot="cover"></div></section><div id="extra"></div>',css:'',
    js:"CanvasUI.on('#sample','click',()=>CanvasImages.generate({prompt:'Preview cover'}).then(job=>CanvasImages.select('cover',job.id,{automatic:{trigger:'event',key:'sample-cover'}})).then(()=>CanvasUI.text('#sample-result','Sample choice ready')).catch(e=>CanvasUI.text('#sample-result',e.message)));CanvasUI.on('#overflow','click',()=>{CanvasUI.html('#extra',Array.from({length:5},(_,i)=>'<div id=extra'+i+' data-canvas-image-slot=dynamic'+i+'></div>').join(''));CanvasImages.generate({prompt:'Capacity sample'}).then(async job=>{for(let i=0;i<5;i++)await CanvasImages.show('#extra'+i,job.id);}).then(()=>CanvasUI.text('#sample-result','Unexpected overflow')).catch(()=>CanvasUI.text('#sample-result','Image count bounded'));});CanvasUI.on('#clobber','click',()=>CanvasImages.generate({prompt:'Parent sample'}).then(job=>CanvasImages.show('#wrapper',job.id)).then(()=>CanvasUI.text('#sample-result','Unexpected replacement')).catch(()=>CanvasUI.text('#sample-result','Image area retained')));"
  });
  await sample.getByRole('button',{name:'Generate sample choice',exact:true}).click();await sample.getByText('Sample choice ready',{exact:true}).waitFor();await sample.getByText('Preview sample · no image selected or credits used.',{exact:true}).waitFor();assert.equal(writes.length,beforeSample,'Draft/sample choices stay temporary and make no server writes');
  await sample.getByRole('button',{name:'Try excess images',exact:true}).click();await sample.getByText('Image count bounded',{exact:true}).waitFor();assert.equal(await sample.locator('img').count(),4,'Invented dynamic markers cannot bypass the four-image limit');
  await sample.getByRole('button',{name:'Try replacing area parent',exact:true}).click();await sample.getByText('Image area retained',{exact:true}).waitFor();assert.equal(await sample.locator('[data-canvas-image-slot=cover] img').count(),1,'The general display API cannot replace a parent of a saved image area');
  const publicApp=await mount(page,false,'unavailable');await publicApp.getByRole('button',{name:'Choose variation',exact:true}).click();await publicApp.locator('#result').getByText('Image generation is not enabled in this app.',{exact:true}).waitFor();assert.equal(writes.length,beforeSample,'Unavailable/public image mode cannot read or save private choices');
  await mount(page,false,'sample',{html:'<div data-canvas-image-slot="cover"><button>Retain this control</button></div>',css:'',js:''},true);assert.equal(writes.length,beforeSample,'Preview rejects nonempty image areas before app code or private image writes');
  assert.deepEqual(errors,[]);console.log('Canvas image selections browser passed: real gesture, durable reload, preview, replacement, undo, stale review, uncertain recovery, automatic event replay, phone sync, revocation and teardown.');
}finally{await browser.close();}
