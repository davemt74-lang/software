// Local rendered Studio geometry, independent of the room service or camera.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile} from 'node:fs/promises';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const host='https://editor.test',asset='assets/ddd-room-v1/studio.glb';
const allowed=new Set([asset,...['room-view','room-motion','studio-package','studio-reference',
 'studio-replay','studio-motion'].map(s=>'modules/ddd-'+s+'-v1.js')]);
const browser=await chromium.launch({
 executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
 args:['--enable-unsafe-swiftshader','--disable-gpu-compositing','--disable-accelerated-2d-canvas']
});
try{
 for(const renderer of ['cpu','gpu']){
  const page=await browser.newPage({viewport:{width:940,height:710},hasTouch:true});
  const faults=[];
  page.setDefaultTimeout(10000);
  page.on('pageerror',e=>faults.push(e.message));
  await page.route('**/*',async route=>{
   const u=new URL(route.request().url()),path=u.pathname.slice(1);
   if(u.origin!==host||path&&!allowed.has(path)){
    faults.push('Unexpected read '+path);return route.abort();
   }
   if(!path)return route.fulfill({contentType:'text/html',
    body:'<!doctype html><style>body{margin:0}#root{height:100vh}</style><div id="root"></div>'});
   return route.fulfill({body:await readFile(new URL('../'+path,import.meta.url)),
    contentType:path===asset?'model/gltf-binary':'text/javascript'});
  });
  await page.goto(host);
  await page.evaluate(async({renderer,asset})=>{
   if(renderer==='cpu'){
    const get=HTMLCanvasElement.prototype.getContext;
    HTMLCanvasElement.prototype.getContext=function(type,...args){
     return type==='webgl2'?null:get.call(this,type,...args);
    };
   }
   const {roomView}=await import('/modules/ddd-room-view-v1.js');
   const {verifyStudio01}=await import('/modules/ddd-studio-reference-v1.js');
   const {studioLayout}=await import('/modules/ddd-studio-package-v1.js');
   const {poseLayout,checkWalk}=await import('/modules/ddd-studio-motion-v1.js');
   const file=new Uint8Array(await (await fetch('/'+asset)).arrayBuffer());
   const sample=await verifyStudio01(file);
   const root=document.querySelector('#root').attachShadow({mode:'open'});
   window.life=new AbortController();
   window.show=roomView(root,file,[],life.signal,()=>{},null,null,sample);
   const base=studioLayout(sample);
   window.layout=base;
   window.options={actor:[520000,1390000,7],selected:'desk',hidden:[],route:true,
    onSelect(id){update({}, {selected:id})},
    onWalk(next){
     try{checkWalk(layout,options.actor,next)}catch{return false}
     options.actor=next;show.edit(layout,options);return true;
    }};
   window.update=(poses,changes={})=>{
    layout=poseLayout(base,poses);
    Object.assign(options,changes);
    show.edit(layout,options);
   };
   window.trial=()=>show(sample,'Original sample');
   window.ready=()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve(true))));
   update({});
  },{renderer,asset});
  const cv=page.locator('canvas');
  const state=()=>page.evaluate(async()=>{await ready();return show.state()});
  const pixels=()=>cv.evaluate(async canvas=>{
   await ready();
   const raw=await new Promise(done=>canvas.toBlob(done));
   return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await raw.arrayBuffer())));
  });
  const start=await state();
  assert.equal(start.renderer,renderer,'Use a WebGL2-capable Chromium for both paths');
  assert.equal(start.lost,false);
  assert.equal(Object.keys(start.objects).length,21);
  const before=await pixels();
  await page.evaluate(()=>update({desk:{x:200000,z:0,yaw:0}}));
  const moved=await state();
  assert.deepEqual(moved.objects.desk.block,[.523,-1.77,2.07,.804]);
  assert.deepEqual(moved.objects.desk.shadow,moved.objects.desk.block);
  assert.equal(moved.objects.monitorLeft.position[0],.137);
  assert.equal(moved.objects.monitorRight.position[0],.822);
  assert.deepEqual(moved.objects.chair,start.objects.chair);
  assert.notDeepEqual(await pixels(),before);
  await page.evaluate(()=>update({}));
  assert.deepEqual(await pixels(),before);
  // Sample an unobstructed patch just beyond both right desk edges. The
  // shadow moves toward this point, even with no selection or route drawn.
  await page.locator('[data-cam="Top"]').click();
  await page.evaluate(()=>update({},{selected:null,route:false}));
  const swatch=()=>cv.evaluate(async canvas=>{
   await ready();
   const {floor,desk}=show.state().objects;
   const px=(desk.screen[0]-floor.screen[0])/desk.position[0];
   const x=(floor.screen[0]+1.78*px)*canvas.width/canvas.clientWidth;
   const y=(floor.screen[1]-1.53*px)*canvas.height/canvas.clientHeight;
   const dest=document.createElement('canvas');
   dest.width=dest.height=5;
   const ctx=dest.getContext('2d');
   ctx.drawImage(canvas,Math.round(x)-2,Math.round(y)-2,5,5,0,0,5,5);
   const values=ctx.getImageData(0,0,5,5).data;
   return values.reduce((a,n,i)=>a+(i%4===3?0:n),0);
  });
  const shade=await swatch();
  await page.evaluate(()=>update({desk:{x:200000,z:0,yaw:0}}));
  assert.ok(await swatch()<shade,'desk contact shadow must move with the actual footprint');
  await page.evaluate(()=>{update({},{selected:'desk',route:true});show.resetView()});
  assert.deepEqual(await pixels(),before);
  const box=await cv.boundingBox(),[x,y]=start.objects.monitorRight.screen;
  await page.touchscreen.tap(box.x+x,box.y+y);
  assert.equal((await state()).selected,'monitorRight');
  await page.mouse.move(box.x+280,box.y+230);
  await page.mouse.down();await page.mouse.move(box.x+320,box.y+210);await page.mouse.up();
  assert.equal((await state()).selected,'monitorRight');
  assert.notEqual((await state()).camera.yaw,start.camera.yaw);
  await page.locator('#right').click();
  const turned=(await state()).actor;
  assert.deepEqual(turned,[520000,1390000,22]);
  await page.locator('#reset').click();
  assert.deepEqual((await state()).camera,start.camera);
  assert.deepEqual((await state()).actor,turned);
  await cv.focus();
  await page.keyboard.press('ArrowRight');
  const walked=(await state()).actor;
  assert.ok(walked[0]>turned[0]);
  await page.locator('[data-cam="Top"]').click();
  const top=(await state()).camera;
  await page.evaluate(()=>options.onWalk([520000,1390000,7]));
  assert.deepEqual((await state()).actor,start.actor);
  assert.deepEqual((await state()).camera,top);
  await page.evaluate(()=>{update({},{selected:'desk'});show.resetView()});
  assert.deepEqual(await pixels(),before,'the actor and ground marker return together');
  await page.evaluate(()=>update({desk:{x:200000,z:0,yaw:180},chair:{x:0,z:0,yaw:90}},
                                  {hidden:['chair','monitorRight']}));
  const hidden=await state();
  assert.equal(hidden.objects.monitorLeft.yaw,180);
  assert.equal(hidden.objects.monitorLeft.position[0],.909);
  assert.equal(hidden.objects.monitorRight.visible,false);
  assert.equal(hidden.objects.chair.shadow,null);
  assert.deepEqual(hidden.objects.chair.block.slice(2),[.714,.694]);
  assert.ok(Math.abs(hidden.objects.chair.block[0]-.128786)<1e-6);
  await page.evaluate(()=>update({},{actor:[520000,1390000,7],selected:'desk',hidden:[],route:false}));
  const plain=await pixels();
  await page.evaluate(()=>update({},{route:true}));
  assert.notDeepEqual(await pixels(),plain);
  assert.deepEqual(await pixels(),before);
  if(renderer==='gpu'){
   await cv.evaluate(c=>{
    window.recover=c.getContext('webgl2').getExtension('WEBGL_lose_context');
    recover.loseContext();
   });
   await page.waitForFunction(()=>show.state().lost);
   assert.equal((await state()).renderer,'cpu');
   await page.evaluate(()=>update({desk:{x:200000,z:0,yaw:0}}));
   assert.deepEqual((await state()).objects,moved.objects);
   await page.evaluate(()=>recover.restoreContext());
   await page.waitForFunction(()=>show.state().renderer==='gpu');
   assert.deepEqual((await state()).objects,moved.objects);
   await page.evaluate(()=>update({}));
   assert.deepEqual(await pixels(),before);
  }
  await page.evaluate(()=>trial());
  assert.equal((await state()).selected,undefined);
  await page.evaluate(()=>life.abort());
  assert.equal(await cv.count(),0);
  assert.deepEqual(faults,[]);
  console.log('PASS '+renderer+' transforms, obstacles, shadows, selection, route, avatar, camera'+
   (renderer==='gpu'?', context loss, edits during fallback and restoration':''));
  await page.close();
 }
}finally{await browser.close()}
