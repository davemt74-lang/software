import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)('playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const runtime=await fs.readFile(new URL('../coding-canvas-runtime-v1.js',import.meta.url),'utf8');
const pixel=runtime.match(/const samplePixel = '([^']+)'/)[1];
const source='10000000-0000-4000-8000-000000000001',proposal='20000000-0000-4000-8000-000000000002',canvas='30000000-0000-4000-8000-000000000003',hash='a'.repeat(64),errors=[];
try{
 for(const mobile of [false,true]){
  let applied=false,stale=false;
  const context=await browser.newContext({viewport:mobile?{width:390,height:844}:{width:1280,height:900}}),page=await context.newPage();
  page.on('pageerror',e=>errors.push(e.message));
  const target={canvas_id:canvas,revision:1,area:'cover',selection_token:hash,permission_token:hash};
  const asset={id:101,media_type:'photo',mime_type:'image/png',available:true,title:'Original cover',url:'https://image-chat.test/media-library-file-v86.php?id=101'};
  const generation=()=>({id:proposal,title:'Proposed watercolor',size:'1024x1024',model:'fixture',quality:'medium',background:'opaque',status:'completed',count:1,assets:[asset],asset,
   app_target:{label:'Cover image',title:'Story app',can_apply:!applied&&!stale,can_undo:applied,is_applied:applied}});
  await context.route('https://image-chat.test/**',async route=>{
   const url=new URL(route.request().url());
   if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><style>*{box-sizing:border-box}body{font:16px Arial;margin:12px}button{min-height:44px}img{max-width:100%}fieldset{min-width:0}textarea{width:100%}.vp3-image-gallery-actions{display:flex;flex-wrap:wrap;gap:6px}</style><main id="chatThread" data-view="chat"></main><div id="gallery"></div><section id="chatToolsContent"></section><section id="chatComposerShell"><form id="chatForm"><textarea id="chatInput">My existing draft</textarea></form></section>'});
   if(url.pathname==='/media-library-file-v86.php')return route.fulfill({contentType:'image/png',body:Buffer.from(pixel.split(',')[1],'base64')});
   const input=route.request().postDataJSON(),ok=data=>route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,...data})});
   if(input.action==='image_chat_target')return ok({app_image:{target,asset,source_id:source,title:'Story app',label:'Cover image'}});
   if(input.action==='reference')return ok({reference:{asset_id:101},asset});
   if(input.action==='app_apply'){assert.equal(input.confirmed,true);assert.equal(input.generation_id,proposal);applied=true;}
   else if(input.action==='app_undo'){assert.equal(input.confirmed,true);applied=false;stale=true;}
   else assert.equal(input.action,'get');
   return ok({generation:generation()});
  });
  await page.goto('https://image-chat.test/');
  await page.evaluate(({canvas,hash,source,pixel})=>{
   window.STONEFELLOW_CHAT={userId:1,agentId:7,csrf:'test',workingAttentionBinding:'binding'};
   window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11,agentId:()=>7,isReady:()=>true,isBusy:()=>false,isRestoring:()=>false,hasInitiativeReply:()=>false};
   window.VP3_IMAGE_COMPOSER_V1={ownerKey:'1',agentId:7,csrf:'test',workingAttentionBinding:'binding',endpoint:'/media',mediaFileEndpoint:'/media-library-file-v86.php'};
   window.VP3_CANVAS_MEDIA_V1={endpoint:'/media',csrf:'test',userId:1,agentId:7};window.fixture={canvas,hash,source,pixel};
  },{canvas,hash,source,pixel});
  for(const file of ['chat-image-composer-v1.js','coding-canvas-image-gallery-v1.js','chat-canvas-media-v1.js'])await page.addScriptTag({path:new URL('../'+file,import.meta.url).pathname});
  await page.evaluate(()=>{
   const f=fixture,ctx={key:'story',canvasId:f.canvas,revision:1,permission:f.hash,canGenerate:true,canEdit:true,canManage:false};
   const job={id:f.source,title:'Original cover',status:'completed',image_available:true,operation:'generate'};
   const bridge={hasAreas:true,list:async()=>[job],status:async()=>job,pixels:async()=>({id:f.source,title:'Original',data:f.pixel}),pendingSelection:()=>false,
    selections:async()=>({revision_token:f.hash,areas:[{name:'cover',label:'Cover image',title:'Original',image_id:f.source,available:true,has_selection:true,can_undo:false}]})};
   const gallery=VP3CanvasImageGalleryV1.create({host:document.getElementById('gallery'),getContext:()=>ctx,getBridge:()=>bridge,
    request:async(action,fields)=>fetch('/canvas',{method:'POST',body:JSON.stringify({action,...fields})}).then(r=>r.json()),editInChat:value=>VP3ImageComposer.attachCanvasImage(value)});
   gallery.bind(ctx);
  });
  await page.getByText('Images',{exact:true}).click();
  await page.getByRole('button',{name:'Edit this image in Chat',exact:true}).click();
  await page.getByText('Story app · Cover image',{exact:true}).waitFor();
  assert.equal(await page.locator('#chatInput').inputValue(),'My existing draft');
  const reference=await page.evaluate(()=>VP3ImageComposer.requestContext(11));assert.deepEqual(reference.canvasTarget,target);assert.equal(reference.assetId,101);
  assert.equal(await page.evaluate(()=>sessionStorage.getItem('vp3:image-base:1:7:11')),null,'An app target is never restored as a generic base after reload');
  await page.evaluate(proposal=>{const host=document.createElement('div');host.className='vp3-canvas-media';document.getElementById('chatThread').append(host);VP3CanvasMedia.mount(host,{generation_ids:[proposal]});},proposal);
  await page.getByRole('button',{name:'Apply to app',exact:true}).click();
  await page.getByRole('button',{name:'Undo app image',exact:true}).waitFor();
  assert.equal(await page.getByRole('button',{name:'Apply to app',exact:true}).isDisabled(),true);
  await page.getByRole('button',{name:'Undo app image',exact:true}).click();
  await page.waitForFunction(()=>document.querySelector('.vp3-canvas-media')?.textContent.includes('Undo app image')&&[...document.querySelectorAll('.vp3-canvas-media button')].find(b=>b.textContent==='Undo app image')?.disabled);
  await page.evaluate(()=>window.dispatchEvent(new Event('stonefellow:chat-context-changing')));
  assert.equal(await page.evaluate(()=>VP3ImageComposer.requestContext(11)),null);
  assert.equal(await page.locator('#chatInput').inputValue(),'My existing draft');
  const width=await page.evaluate(()=>({viewport:innerWidth,scroll:document.documentElement.scrollWidth}));assert.ok(width.scroll<=width.viewport+1,'Image controls fit the viewport');
  await context.close();console.log('PASS app image Chat controls on '+(mobile?'phone':'desktop'));
 }
 assert.deepEqual(errors,[]);
}finally{await browser.close();}
