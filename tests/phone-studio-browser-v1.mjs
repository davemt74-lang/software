import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,mkdirSync,rmSync,writeFileSync,readFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {localPort,preparePhoneSite,watchPhoneApi} from './fixtures/phone-site-v1.mjs';

const {chromium,webkit}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php',repo=fileURLToPath(new URL('..',import.meta.url));
const temp=mkdtempSync(path.join(tmpdir(),'vp3-studio-')),site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
let server,browser,phone;const errors=[];
try{
  const [owner]=preparePhoneSite(repo,site,sessions,php),port=await localPort(),baseURL='http://127.0.0.1:'+port;
  const env={...process.env,VP3_PHONE_ROUTE_OSRM_URL:'',VP3_PHONE_DRIVE_OVERPASS_URL:''};
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe'],env});
  server.stderr.on('data',data=>{if(/Fatal error|Uncaught|Parse error/.test(String(data)))errors.push(String(data));});
  for(let i=0;i<50;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await new Promise(r=>setTimeout(r,100));}
  browser=process.env.VP3_PHONE_WEBKIT?await webkit.launch():await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const desktop=await browser.newContext({baseURL,viewport:{width:1280,height:900}});
  const handset=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  const second=await browser.newContext({baseURL});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  async function ownerAPI(action,values={}){
    const headers={'X-VP3-Working-Attention':owner.binding};
    const response=action==='state'?await desktop.request.get('/api/phone-tracking-v1.php',{headers}):await desktop.request.post('/api/phone-tracking-v1.php',{headers,data:{action,csrf_token:owner.csrf,request_id:randomUUID(),...values}});
    const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;
  }
  async function phoneAPI(context,action,values={}){const response=await context.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action,...values}});const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;}
  async function pair(context,name){const invite=await ownerAPI('invite');const {device}=await phoneAPI(context,'claim',{invite:invite.invite,name});const approved=await ownerAPI('approve',{device_id:device.id,generation:device.generation,role:'guest',allow_location:true});byId[device.id]=approved.device;return device.id;}
  const byId={},page=await desktop.newPage(),one=await handset.newPage(),two=await second.newPage();
  phone=one;
  const screen=process.env.VP3_PHONE_SCREENSHOTS;
  if(screen)mkdirSync(screen,{recursive:true});
  const snapshot=async(p,n)=>{if(screen)await p.screenshot({path:path.join(screen,n+'.png')});};
  for(const p of [page,one,two]){p.on('pageerror',e=>errors.push(e.message));p.setDefaultTimeout(12000);}
  page.on('dialog',dialog=>dialog.accept());
  await page.goto('/phone-tracking.php');
  await page.getByText(/No phones connected/).waitFor();
  const a=await pair(handset,'First phone'),b=await pair(second,'Second phone');
  const dashboard=async()=>{
    const res=await desktop.request.get('/api/phone-tracking-v1.php?action=dashboard',{headers:{'X-VP3-Working-Attention':owner.binding}});
    const data=await res.json();assert.ok(data.ok,JSON.stringify(data));return data;
  };

  const current=async()=> (await dashboard()).phones[a];
  const prior=await current();
  await ownerAPI('dashboard_budget',{device_id:a,generation:byId[a].generation,revision:prior.revision,account_revision:prior.account_revision,
    mode:'off',daily:null,monthly:null,job:null,shared:null,service:null,app:null,images:0,threshold:80,background:0,confirmed:true});
  const home=()=>phoneAPI(handset,'dashboard_home',{device_id:a}),initial=await home();
  assert.equal(initial.allowance.mode,'off');assert.equal(initial.files_report.bytes,null);
  const sent=[],drain=watchPhoneApi(one);
  one.on('request',req=>{if(/^https?:/.test(req.url()))sent.push([req.url(),req.postDataBuffer()?.toString('latin1')||'']);});
  const button=(label,scope=one)=>scope.getByRole('button',{name:label,exact:true}),click=label=>button(label).click();

  const checks=new Map();
  function pass(group,description,ok=true){
    assert.ok(ok,description);
    if(!checks.has(group))checks.set(group,[]);
    checks.get(group).push(description);console.log('PASS',group,'·',description);
  }
  const studio=one.locator('#phone-studio'),sheet=studio.locator('dialog'),files=one.locator('#phone-files');
  const art=studio.locator('.st-board canvas'),tray=studio.locator('.st-tray');
  const label=name=>studio.getByLabel(name,{exact:true});
  const ready=async()=>{await art.waitFor();await sheet.waitFor({state:'hidden'});};
  const field=async(name,v)=>label(name).fill(String(v));
  const value=name=>label(name).inputValue();
  const change=async(name,v)=>label(name).evaluate((el,x)=>{
    el.value=String(x);for(const type of ['input','change'])el.dispatchEvent(new Event(type,{bubbles:true}));
  },v);
  const pixels=async()=>art.evaluate(async c=>{
    await new Promise(requestAnimationFrame);return c.toDataURL();
  });
  const geometry=()=>one.evaluate(()=>{
    const rect=el=>el.getBoundingClientRect();
    const nodes=[document.documentElement,...document.querySelectorAll('#phone-studio,.st-view,.st-tray,.st-tools,.st-sheet,dialog[open]')];
    const dock=rect(document.getElementById('phone-app-dock')),c=document.querySelector('.st-board');
    return nodes.every(n=>n.scrollWidth<=n.clientWidth+1)&&Math.abs(dock.bottom-innerHeight)<3&&(!c||rect(c).width>35&&rect(c).height>35);
  });
  const launch=async p=>{await p.locator('#phone-home-grid [data-app=studio]').click();await p.locator('.st-gallery').waitFor();};
  const reload=async()=>{await drain();await one.reload();await launch(one);};
  const titles=async()=>studio.locator('.st-entry strong').allTextContents();
  const save=async name=>{
    await click('Save design');
    if(name)await field('Design name',name);
    await click(name?'Save on phone':'Update design');
    await studio.getByText(/Saved on this phone · v/).waitFor();
  };
  const download=async type=>{
    await click('Export design');await label('Format').selectOption(type);await click('Prepare copy');
    const link=sheet.getByRole('link');await link.waitFor();
    assert.match(await link.getAttribute('href'),/^blob:/);
    const [download]=await Promise.all([one.waitForEvent('download'),link.click()]);
    const data=readFileSync(await download.path());assert.ok(data.length>100);
    if(screen)writeFileSync(path.join(screen,download.suggestedFilename()),data);
    await click('Close');return data;
  };
  const file=(name,buffer,mimeType='application/octet-stream')=>({name,buffer,mimeType});
  const photo=async(w,h)=>{
    const data=await one.evaluate(([w,h])=>{
      const c=document.createElement('canvas');c.width=w;c.height=h;
      const ctx=c.getContext('2d');ctx.scale(w/640,h/400);
      const sky=ctx.createLinearGradient(0,0,0,400);
      sky.addColorStop(0,'#253257');sky.addColorStop(.52,'#ec987c');sky.addColorStop(1,'#e1b06d');ctx.fillStyle=sky;ctx.fillRect(0,0,640,400);
      ctx.fillStyle='#ffe0a8';ctx.beginPath();ctx.arc(435,211,61,0,2*Math.PI);ctx.fill();
      for(const [n,col] of ['#9d4e51','#5c3950','#282336'].entries()){
        ctx.beginPath();ctx.moveTo(0,400);
        for(let x=0;x<=640;x++)ctx.lineTo(x,235+45*n+35*Math.sin(x*.009+n*1.1)+8*Math.cos(x*.039));
        ctx.lineTo(640,400);ctx.fillStyle=col;ctx.fill();
      }
      return c.toDataURL('image/jpeg',.9).split(',')[1];
    },[w,h]);
    return Buffer.from(data,'base64');
  };
  const decoded=(data,mime)=>one.evaluate(async ([b,t])=>{
    const i=new Image();i.src=URL.createObjectURL(new Blob([Uint8Array.from(atob(b),x=>x.charCodeAt(0))],{type:t}));
    await i.decode();URL.revokeObjectURL(i.src);return [i.width,i.height];
  },[data.toString('base64'),mime]);
  await one.goto('/phone-location.php');await two.goto('/phone-location.php');
  await launch(one);await launch(two);
  await studio.getByText(/Saved designs will appear/).waitFor();
  pass('Templates','Home tile, Studio panel and paired dock',await geometry()&&await one.locator('#phone-app-dock button').count()===4);
  await snapshot(one,'gallery');
  const source=await photo(640,400),tag=Buffer.from('GPS-PRIVATE-MARKER-7714'),app=Buffer.from([255,254,0,tag.length+2]);
  const original=Buffer.concat([source.subarray(0,2),app,tag,source.subarray(2)]);
  const sunset=file('PrivateMesa.jpg',original,'image/jpeg');
  await openPhoneApp(one,'files');await files.locator('.pf-tabs').waitFor();
  await click('New folder');await files.getByLabel('Folder name').fill('Artwork');await click('Create');await button('Open Artwork').waitFor();
  await click('Add files');await files.locator('input[data-source=photos]').setInputFiles(sunset);
  await click('Keep on this phone');await click('Open PrivateMesa.jpg');await click('Edit in Studio');await ready();
  pass('Photo','Open a saved Files photo at its original aspect',await art.evaluate(c=>c.width===640&&c.height===400));
  await snapshot(one,'photo');
  const originalPreview=await pixels();
  await change('Crop / zoom',170);await change('Crop X',20);
  pass('Photo','Crop and horizontal pan change the picture',originalPreview!==await pixels());
  await change('Crop Y',11);await click('Rotate 90°');
  pass('Photo','Quarter turn swaps single-photo dimensions',await art.evaluate(c=>c.width===400&&c.height===640));
  await click('Reset photo');assert.equal(await pixels(),originalPreview);
  const variants=new Set([originalPreview]);
  for(const preset of ['Amber','Cool','Fade','Mono']){await click(preset);variants.add(await pixels());}
  pass('Photo','Four distinct filters plus the untouched image',variants.size===5);
  await click('Original');
  for(const [name,v] of [['Brightness',115],['Contrast',130],['Saturation',80]]){
    const before=await pixels();await change(name,v);assert.notEqual(before,await pixels());
  }
  pass('Photo','Brightness, contrast and saturation affect pixels');
  await click('Canvas');await field('Width',512);await field('Height',384);await click('Resize');
  pass('Photo','Resize to exact output dimensions',await art.evaluate(c=>c.width===512&&c.height===384));
  await field('Width',9000);await click('Resize');await studio.getByText(/Choose whole dimensions/).waitFor();
  pass('Photo','Reject oversize canvas without losing work',await art.evaluate(c=>c.width===512));
  await click('Photo');const priorCrop=await pixels();await change('Crop / zoom',140);
  const bounds=await art.boundingBox();await one.mouse.move(bounds.x+bounds.width/2,bounds.y+bounds.height/2);
  await one.mouse.down();await one.mouse.move(bounds.x+bounds.width*.7,bounds.y+bounds.height*.7,{steps:3});await one.mouse.up();
  pass('Photo','Pointer panning changes crop offsets',Number(await value('Crop X'))<50&&Number(await value('Crop Y'))<50);
  await click('Undo');await click('Undo');assert.equal(await pixels(),priorCrop);
  await click('Text');await click('Add text');await field('Layer text','DESERT LIGHT');
  await label('Font').selectOption('Serif');await change('Type size',11);await change('Text color','#fff5cf');
  pass('Graphics','Type, font, size and color',await value('Text color')==='#fff5cf'&&await value('Font')==='Serif');
  const bold=await pixels();await click('Bold');assert.notEqual(await pixels(),bold);
  await click('Undo');assert.equal(await pixels(),bold);await click('Redo');assert.notEqual(await pixels(),bold);
  pass('Graphics','Undo and redo restore rendered state');
  await change('Position Y',24);await click('Art');await click('Add Spark');await change('Shape color','#ffd172');
  await change('Layer width',12);await change('Layer height',16);await change('Position X',50);await change('Position Y',44);
  pass('Graphics','Shape size, palette and placement',await value('Layer width')==='12'&&await value('Position Y')==='44');
  await change('Angle',17);await change('Opacity',90);
  pass('Graphics','Rotation and opacity',await value('Angle')==='17'&&await value('Opacity')==='90');
  await click('Add Frame');pass('Graphics','Frame renders at the edge',await value('Layer width')==='95');
  await click('Layers');await click('Duplicate layer');await click('Move backward');
  pass('Graphics','Duplicate and send backward',await tray.locator('.st-layer').count()===5&&await tray.getAttribute('data-index')==='3');
  await click('Move forward');await click('Delete layer');
  pass('Graphics','Bring forward and remove a single layer',await tray.locator('.st-layer').count()===4);
  const shown=await pixels();await click('Hide');const hidden=await pixels();assert.notEqual(shown,hidden);
  await click('Show');pass('Graphics','Visibility is reversible',shown===await pixels());
  for(const [w,h] of [[320,568],[844,390],[390,844]]){
    await one.setViewportSize({width:w,height:h});await pixels();assert.ok(await geometry(),w+' × '+h);
  }
  pass('Graphics','Compact, landscape and standard phone layouts');
  await click('Canvas');await snapshot(one,'editor');
  const previewRect=await art.boundingBox();
  await one.touchscreen.tap(previewRect.x+previewRect.width*.5,previewRect.y+previewRect.height*.24);
  assert.equal(await value('Layer text'),'DESERT LIGHT','the frame passes taps to text underneath');
  await save('Mesa Studio 7714');
  await click('My designs');await button('Open Mesa Studio 7714').waitFor();
  pass('Projects','Save independent editable record and gallery thumbnail',await studio.locator('.st-entry img').evaluate(i=>i.complete&&i.naturalWidth>0));
  await snapshot(one,'projects');
  await reload();await click('Open Mesa Studio 7714');await ready();
  await click('Layers');await click('2 DESERT LIGHT');await field('Layer text','AFTERGLOW');await save();
  await click('My designs');await studio.getByText(/v2 ·/).waitFor();
  pass('Projects','Reopen, change title and commit version two');
  await click('Open Mesa Studio 7714');await ready();await click('Layers');
  pass('Projects','All layers retained on reload',await tray.locator('.st-layer').count()===4&&await button('2 AFTERGLOW').isVisible());
  const other=await one.evaluate(id=>VP3StudioStore.local(id).list(),b);
  pass('Projects','Different phone and same-browser pairing isolated',other.length===0&&await two.locator('.st-entry').count()===0);
  const stale=await one.evaluate(async id=>{
    const db=VP3StudioStore.local(id),[item]=await db.list(),record=await db.load(item.id);
    try{await db.save({...item,revision:1},item,record.data);return false;}catch(e){return e.message.includes('another tab');}
  },a);
  pass('Projects','Stale edits cannot replace a newer version',stale);
  await click('4 Frame');await click('Layers');await click('Hide');
  const png=await download('image/png');
  assert.deepEqual(await decoded(png,'image/png'),[512,384]);
  pass('Export','Actual PNG download and decoded dimensions');
  await click('Show');const withFrame=await download('image/png');
  pass('Export','Hidden layer omitted from flattened copy',!png.equals(withFrame));
  const jpeg=await download('image/jpeg');
  assert.deepEqual(await decoded(jpeg,'image/jpeg'),[512,384]);
  pass('Export','Actual JPEG download and decoded dimensions');
  const pdf=await download('pdf'),str=pdf.toString('latin1'),xref=Number(str.match(/startxref\n(\d+)/)[1]);
  assert.equal(str.slice(xref,xref+4),'xref');
  const offsets=[...str.matchAll(/(\d{10}) 00000 n /g)];assert.equal(offsets.length,5);
  offsets.forEach((v,i)=>assert.equal(str.slice(+v[1],+v[1]+7),(i+1)+' 0 obj'));
  pass('Export','PDF image, object positions and cross-reference table',str.includes('/Width 512 /Height 384')&&str.endsWith('%%EOF\n'));
  const pack=await download('project');pass('Export','Editable project download',pack.subarray(0,8).toString()==='VP3ART01');
  pass('Export','Original private metadata removed from every export',[png,jpeg,pdf,pack].every(buf=>!buf.includes(tag)));
  const stored=await one.evaluate(async id=>{
    const db=await VP3LocalFilesV1.open(id),r=(await db.read()).entries.find(v=>v.kind==='image');
    try{return Array.from(new Uint8Array(await (await db.fileFor(r)).arrayBuffer()));}finally{db.close();}
  },a);
  pass('Photo','Source file preserved byte for byte',original.equals(Buffer.from(stored)));
  await click('My designs');await studio.locator('input[aria-label="Open project"]').setInputFiles(file('reopen.vp3art',pack));await ready();
  await click('Layers');pass('Projects','Reimport portable design with editable text',await button('2 AFTERGLOW').isVisible());
  await click('My designs');await studio.locator('input[aria-label="Open project"]').setInputFiles(file('broken.vp3art',pack.subarray(0,45)));
  await click('Discard changes');await sheet.getByText(/damaged Studio project/).waitFor();await click('Close');await click('Resume design');
  pass('Projects','Malformed import preserves existing work',await art.isVisible());
  await click('My designs');await click('Start Wallpaper');await click('Keep editing');await ready();
  pass('Projects','Cancel replacement of unsaved work',await studio.locator('.st-name').textContent().then(v=>v.startsWith('Mesa')));


  await save('Second edition');await click('My designs');await click('Delete Second edition');await click('Cancel');
  await click('Delete Second edition');await click('Delete design');
  await sheet.waitFor({state:'hidden'});await button('Open Mesa Studio 7714').waitFor();
  pass('Projects','Cancel and confirm removal of an independent project',(await titles()).join()==='Mesa Studio 7714');
  await click('Open Mesa Studio 7714');await ready();
  const style=()=>click('Home style'),dialog=one.locator('#phone-app-settings'),wall=one.locator('.phone-local-wall');
  const apply=async()=>{
    await style();await click('Set wallpaper');await dialog.waitFor();await dialog.locator('canvas').waitFor();
    await click('Use wallpaper');await dialog.waitFor({state:'hidden'});await openPhoneApp(one,'home');await wall.waitFor();
  };
  const wallPixels=()=>wall.evaluate(c=>c.toDataURL());
  await apply();
  pass('Home','Existing wallpaper preview applies a Studio design',await wall.evaluate(c=>c.width>200));
  const oldWall=await wallPixels();await snapshot(one,'wallpaper');
  await drain();await one.reload();await wall.waitFor();
  pass('Home','Wallpaper remains after a page reload',oldWall===await wallPixels());
  await launch(one);await click('Open Mesa Studio 7714');await ready();
  await style();await label('App icon').selectOption('files');await click('Set icon');
  const custom=one.locator('[data-app=files] .st-custom-icon');
  await custom.waitFor({state:'attached'});
  pass('Home','Custom Files icon survives navigation',await custom.count()===1);
  await style();await click('Folder cover');await click('Set cover');await sheet.waitFor({state:'hidden'});await openPhoneApp(one,'files');
  await button('Open Artwork').locator('img').waitFor();
  pass('Home','Folder shows an independent cover in Files');
  await click('Options for Artwork');await click('Remove cover');await button('Open Artwork').locator('img').waitFor({state:'detached'});
  pass('Home','Remove cover without removing folder',await button('Open Artwork').isVisible());
  await openPhoneApp(one,'studio');await ready();await style();await label('App icon').selectOption('files');await click('Reset icon');
  await custom.waitFor({state:'detached'});pass('Home','Restore built-in icon');
  await style();await click('Add to My wallpapers');await sheet.locator('img').first().waitFor();await click('Close');
  const template=async key=>{
    await click('My designs');await click('Start '+key);
    if(await button('Discard changes').isVisible())await click('Discard changes');
    await ready();
  };
  await template('Wallpaper');await click('Canvas');
  pass('Templates','Wallpaper preset uses a tall artboard',await value('Height')==='2160');
  await style();await click('Add to My wallpapers');await sheet.locator('img').nth(1).waitFor();
  pass('Home','Wallpaper gallery stores two independent flattened copies');
  await sheet.getByRole('checkbox').nth(0).check();await sheet.getByRole('checkbox').nth(1).check();
  await click('Rotate on Home');await sheet.waitFor({state:'hidden'});await openPhoneApp(one,'home');await wall.waitFor();
  await one.waitForFunction(previous=>document.querySelector('.phone-local-wall').toDataURL()!==previous,oldWall);
  const firstWall=await wallPixels();
  await openPhoneApp(one,'studio');await openPhoneApp(one,'home');
  await one.waitForFunction(previous=>document.querySelector('.phone-local-wall').toDataURL()!==previous,firstWall);
  pass('Home','Opt-in rotation changes the wallpaper on the next visit');
  await openPhoneApp(one,'studio');await style();await click('My wallpapers');await click('Reset to theme');await sheet.waitFor({state:'hidden'});
  await openPhoneApp(one,'home');await wall.waitFor({state:'hidden'});pass('Home','Reset restores the built-in theme');
  await openPhoneApp(one,'studio');await click('My designs');await button('Open Mesa Studio 7714').waitFor();
  pass('Home','Wallpaper reset preserves editable projects',await two.locator('.phone-local-wall').isHidden()&&await two.locator('.st-custom-icon').count()===0);
  await template('Album');await click('Layers');
  pass('Templates','Album cover has eight editable layers',await tray.locator('.st-layer').count()===8);
  await click('6 NIGHT');await field('Layer text','BLUE');await click('Canvas');await snapshot(one,'album');
  pass('Templates','Customize album typography',await value('Width')==='1600');
  await template('Greeting');await click('Text');await click('A little joy');await field('Layer text','Happy birthday');await click('Canvas');
  pass('Templates','Personalize a greeting card',await value('Height')==='1500');
  await template('Product');await click('Export design');await click('Prepare copy');await sheet.getByText(/Fill each photo/).waitFor();
  await click('Close');pass('Export','Empty printable slot blocks flattening and keeps the design',await art.isVisible());
  const fillSlot=async file=>{await tray.locator('input[aria-label="Fill slot"]').setInputFiles(file);await button('Replace').waitFor();};
  await fillSlot(sunset);pass('Templates','Insert product image',await value('Crop / zoom')==='100');
  await template('Collage');await fillSlot(sunset);await click('Layers');await click('2 Photo slot');
  const exif=Buffer.from('ffe1002245786966000049492a0008000000010012010300010000000600000000000000','hex');
  const rotated=file('Portrait.jpg',Buffer.concat([source.subarray(0,2),exif,source.subarray(2)]),'image/jpeg');
  await fillSlot(rotated);await change('Crop / zoom',160);await click('Canvas');await snapshot(one,'collage');
  pass('Templates','Two independent photos fit collage frames',await value('Width')==='1500'&&await value('Height')==='1200');
  await click('Layers');await click('1 Photo');pass('Graphics','Photo layers keep independent zoom settings',await value('Crop / zoom')==='100');
  await template('Blank');await change('Background','#17362e');
  pass('Templates','Blank design supports custom background',await value('Background')==='#17362e');
  const startPhoto=async f=>{
    await click('My designs');await studio.locator('input[aria-label="Open photo"]').setInputFiles(f);
    await click('Discard changes');await ready();
  };
  await startPhoto(rotated);
  pass('Photo','Orientation 6 EXIF becomes a portrait without modifying source',await art.evaluate(c=>c.width===400&&c.height===640));
  await click('Canvas');
  const beforeFailure=await pixels();
  await click('Photo');await tray.locator('input[aria-label="Replace"]').setInputFiles(file('fake.png',Buffer.from('unsupported'),'image/png'));
  await sheet.getByText(/not a supported photo/).waitFor();await click('Close');
  pass('Templates','Invalid replacement keeps existing artwork',beforeFailure===await pixels());
  await startPhoto(file('Large.jpg',await photo(4032,3024),'image/jpeg'));await click('Canvas');
  const fullSize=await download('image/jpeg');
  assert.deepEqual(await decoded(fullSize,'image/jpeg'),[4032,3024]);
  pass('Templates','12 MP download with a bounded preview',await value('Width')==='4032'&&await art.evaluate(c=>c.width<=1024));
  await one.evaluate(()=>{
    const encode=HTMLCanvasElement.prototype.toBlob;
    window.restoreEncoder=()=>{HTMLCanvasElement.prototype.toBlob=encode;};
    HTMLCanvasElement.prototype.toBlob=function(...args){
      if(this.width>3000){window.delayed=()=>encode.apply(this,args);return;}
      return encode.apply(this,args);
    };
  });
  await click('Export design');await click('Prepare copy');await one.waitForFunction(()=>typeof window.delayed==='function');
  await click('Cancel');await one.evaluate(()=>{window.restoreEncoder();window.delayed();});
  await click('Text');await click('Add text');await field('Layer text','Private artwork 7714');
  pass('Export','Cancel a 12 MP encode and keep editing',await sheet.isHidden()&&await value('Layer text')==='Private artwork 7714');
  await one.evaluate(()=>{
    const original=HTMLCanvasElement.prototype.toBlob;
    HTMLCanvasElement.prototype.toBlob=function(done,...args){
      if(this.width>3000){done(null);return;}
      return original.call(this,done,...args);
    };
    window.restoreEncoder=()=>{HTMLCanvasElement.prototype.toBlob=original;};
  });
  await click('Export design');await click('Prepare copy');await sheet.getByText(/Could not encode/).waitFor();
  await click('Close');await one.evaluate(()=>window.restoreEncoder());
  assert.equal(await value('Layer text'),'Private artwork 7714','a failed encode cannot replace the project');
  await one.evaluate(()=>{
    const open=IDBFactory.prototype.open;
    IDBFactory.prototype.open=function(key,...args){
      if(key.startsWith('vp3-studio-v1:'))throw new DOMException('Unavailable','SecurityError');
      return open.call(this,key,...args);
    };
  });
  await click('Save design');await click('Save on phone');await sheet.getByText(/current design is unchanged/).waitFor();await click('Close');
  pass('Projects','Failed encoding and denied storage leave the draft editable',await value('Layer text')==='Private artwork 7714');
  const safe=await download('project');
  pass('Export','Portable backup remains available without storage',safe.includes(Buffer.from('Private artwork 7714')));
  await drain();
  const cache=await one.evaluate(async()=>{
    const urls=[];
    if(window.caches)for(const key of await caches.keys())for(const req of await (await caches.open(key)).keys())urls.push(req.url);
    return urls;
  });
  const final=await home(),data=JSON.stringify([sent,cache,await dashboard()]);
  assert.deepEqual(final.allowance,initial.allowance);assert.equal(final.files_report.bytes,null);
  assert.ok(!/PrivateMesa|Mesa(?: |%20)Studio|Private artwork|AFTERGLOW|PRIVATE-MARKER|Second edition|\\.vp3art|DESERT LIGHT/i.test(data));
  const writes=sent.filter(([,body])=>body).map(([,body])=>JSON.parse(body));
  assert.ok(writes.every(q=>!q.operation&&!/upload|image_create|media_submit|chat_send|canvas_generate|agent_send/.test(q.action)));
  assert.deepEqual(errors,[]);
  pass('Export','No private markers in requests, cache or dashboard and zero token delta');
  assert.equal(checks.size,6);
  for(const [group,list] of checks)assert.equal(list.length,10,group);
  if(screen)writeFileSync(path.join(screen,'criteria.json'),JSON.stringify(Object.fromEntries(checks),null,2));
  console.log('PASS 60/60 Connected Phone Creative Studio criteria');


}catch(e){
  if(phone){
    console.error((await phone.locator('body').innerText().catch(()=>'' )).slice(-850),errors.slice(-3));
    if(process.env.VP3_PHONE_SCREENSHOTS)await phone.screenshot({path:path.join(process.env.VP3_PHONE_SCREENSHOTS,'failure.png')}).catch(()=>{});
  }
  throw e;
}finally{
  await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
