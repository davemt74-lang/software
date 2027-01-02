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
const temp=mkdtempSync(path.join(tmpdir(),'vp3-files-')),site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
let server,browser;const errors=[];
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
  const screen=process.env.VP3_PHONE_SCREENSHOTS;
  if(screen)mkdirSync(screen,{recursive:true});
  const snapshot=async(p,n)=>{if(screen)await p.screenshot({path:path.join(screen,n+'.png')});};
  for(const p of [page,one,two]){p.on('pageerror',e=>errors.push(e.message));p.setDefaultTimeout(12000);}
  page.on('dialog',dialog=>dialog.accept());
  const selector=page.locator('#phone-selector');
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
  const files=one.locator('#phone-files'),modal=files.locator('dialog'),dialogText=txt=>modal.getByText(txt,{exact:true});
  const launch=async p=>{await p.locator('#phone-home-grid [data-app=files]').click();await p.locator('#phone-files .pf-tabs').waitFor();};
  const reload=async()=>{await drain();await one.reload();await launch(one);};
  const noOverflow=async()=>assert.ok(await one.evaluate(()=>[document.documentElement,document.querySelector('#phone-files'),...document.querySelectorAll('dialog[open]')].every(n=>n.scrollWidth<=n.clientWidth+1)));
  const select=async(items,kind='files')=>{
    await click('Add files');await modal.locator('input[data-source='+kind+']').setInputFiles(items);
    await dialogText('Review selection').waitFor();
  };
  const file=(name,data,mimeType='text/plain')=>({name,buffer:Buffer.from(data),mimeType});
  const text=file('Field notes.txt','LOCAL-ONLY-SECRET-18473\nA night in the desert.');
  let source='%PDF-1.4\n',xref='xref\n0 4\n0000000000 65535 f \n';
  const objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>','<< /Type /Page /Parent 2 0 R /Resources << >> /MediaBox [0 0 100 100] >>'];
  objects.forEach((obj,i)=>{
    xref+=String(source.length).padStart(10,'0')+' 00000 n \n';source+=(i+1)+' 0 obj\n'+obj+'\nendobj\n';
  });
  const pdf=file('Brief.pdf',source+xref+'trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n'+source.length+'\n%%EOF','application/pdf');
  const sound=Buffer.alloc(8044,128);
  sound.write('RIFF');sound.writeUInt32LE(sound.length-8,4);sound.write('WAVEfmt ',8);sound.writeUInt32LE(16,16);
  sound.writeUInt16LE(1,20);sound.writeUInt16LE(1,22);sound.writeUInt32LE(8000,24);sound.writeUInt32LE(8000,28);
  sound.writeUInt16LE(1,32);sound.writeUInt16LE(8,34);sound.write('data',36);sound.writeUInt32LE(8000,40);
  const wav=file('Piano.wav',sound,'audio/wav');
  await one.goto('/phone-location.php');await two.goto('/phone-location.php');
  await launch(one);await launch(two);
  await files.getByText('Bring your files here').waitFor();
  for(const [width,height] of [[320,580],[844,390],[390,844]]){
    await one.setViewportSize({width,height});await noOverflow();
    assert.equal(await one.locator('#phone-app-dock button').count(),4);
  }
  await snapshot(one,'files-empty');
  console.log('PASS Files launches from Home, dock, compact / landscape / phone layouts, two approved phones, AI off');
  const musicURL='/assets/vp3-player/music.php',album=file('Local-Fixture-Only.Vp3','MUSIC-LOCAL-BYTES'),
      recovery=file('recovery-secret (2).txt','MUSIC-LOCAL-SECRET');
  const openMusic=modal.getByRole('link',{name:'Open in Music',exact:true});
  assert.equal(await files.getByRole('link',{name:'Music · .vp3'}).getAttribute('href'),musicURL);
  await click('Add files');
  assert.equal(await modal.getByRole('link',{name:'Open .vp3 or USB album in Music'}).getAttribute('href'),musicURL);
  await modal.locator('input[data-source=files]').setInputFiles([album,recovery,file('restore.vp3r','retry')]);
  await dialogText('Private music').waitFor();await noOverflow();await snapshot(one,'files-music');
  assert.equal(await openMusic.getAttribute('href'),musicURL);
  assert.equal(await modal.locator('input,a[download],audio,video,pre,img').count(),0);
  assert.doesNotMatch(await modal.innerText(),/Local-Fixture-Only|recovery-secret|MUSIC-LOCAL/i);
  await click('Close');
  await one.evaluate(async id=>{
    const api=window.VP3LocalFilesV1;
    for(const name of ['album.vp3','file.VP3B','Update-1.vp3u','Update-2.VP3U','snapshot.vp3t','retry.vp3r','root','recovery-secret.txt','recovery-secret 2.txt']){
      let read=false;
      const choice=await api.inspect({name,size:256*1024*1024,slice(){read=true;throw Error('unexpected read');}});
      if(read||!choice.music||choice.file||choice.chosen||choice.path)throw Error('private picker leaked '+name);
    }
    for(const marker of ['VP3M\r\n\x1a\n','VP3B\x01\0\0\0','VP3L\x01\0\0\0','VP3U\x01\0\0\0']){
      const choice=await api.inspect(new File([marker+'MUSIC-LOCAL-BYTES'],'renamed.txt'));
      if(!choice.music||choice.file||choice.chosen)throw Error('renamed private file');
    }
    const store=await api.open(id);
    let refused=false;
    try{
      const file=new File(['MUSIC-LOCAL-SECRET'],'recovery-secret.txt');
      await store.importFiles(0,[{file,path:'plain.txt',size:file.size}]);
    }catch(e){refused=e.message.includes('Music');}
    const state=await store.read();store.close();
    if(!refused||state.entries.length||state.revision)throw Error('unexpected retained private pick');
  },a);
  console.log('PASS Music route precedes ordinary preview and paired storage, including backups, retry references and renamed content');
  const pixels=await one.evaluate(()=>{
    const cv=document.createElement('canvas');cv.width=480;cv.height=300;
    const ctx=cv.getContext('2d'),g=ctx.createLinearGradient(0,0,0,300);
    g.addColorStop(0,'#174c94');g.addColorStop(.58,'#e5b692');g.addColorStop(1,'#ca6a38');
    ctx.fillStyle=g;ctx.fillRect(0,0,480,300);ctx.beginPath();ctx.arc(308,148,40,0,Math.PI*2);ctx.fillStyle='#ffe2a3';ctx.fill();
    for(const [i,color] of ['#aa5756','#5c4267','#183e5b'].entries()){
      ctx.beginPath();ctx.moveTo(0,300);for(let x=0;x<=480;x++)ctx.lineTo(x,175+36*i+18*Math.cos(x*.018+i*2)+6*Math.sin(x*.069));
      ctx.lineTo(480,300);ctx.fillStyle=color;ctx.fill();
    }
    return cv.toDataURL().split(',')[1];
  });
  const photo=file('Sonoran dusk.png',Buffer.from(pixels,'base64'),'image/png');
  const drop=file('Deselected.txt','excluded');
  await select([album,recovery,text,photo,pdf,wav,drop,file('Fake.png','Not an image'),file('Hidden.svg','<svg/>')]);
  await openMusic.waitFor();assert.equal(await modal.locator('input[type=checkbox]').count(),7);
  assert.equal(await modal.locator('input[type=checkbox]:disabled').count(),2);
  await modal.locator('label').filter({hasText:drop.name}).locator('input').uncheck();
  await modal.getByText(/4 files selected/).waitFor();await noOverflow();await snapshot(one,'files-review');
  const save=async()=>{await click('Keep on this phone');await modal.waitFor({state:'hidden'});};
  await save();
  await files.getByText(/4 files saved/).waitFor();
  await one.locator('#phone-files .pf-icon img').waitFor();
  const stored=async()=>one.evaluate(async id=>{
    const store=await VP3LocalFilesV1.open(id);
    try{return (await store.read()).entries;}finally{store.close();}
  },a);
  const total=[text,photo,pdf,wav].reduce((n,x)=>n+x.buffer.length,0);
  assert.equal((await stored()).reduce((n,x)=>n+x.size,0),total);
  assert.equal((await home()).files_report.bytes,null);
  assert.equal(await two.getByText(text.name).count(),0);
  const other=await one.evaluate(async id=>{const s=await VP3LocalFilesV1.open(id);const data=await s.read();s.close();return data.entries;},b);
  assert.deepEqual(other,[]);
  console.log('PASS Picker review, deselection, signature and type rejection, thumbnail, exact local size, no cross-phone or cross-pairing visibility');
  const trial=file('Private temporary.txt','brief visit');
  await select([trial]);await click('Use once');await click('Open '+trial.name);
  await dialogText('brief visit').waitFor();
  const download=async()=>{
    const [item]=await Promise.all([one.waitForEvent('download'),modal.getByRole('link',{name:'Export a copy'}).click()]);
    return readFileSync(await item.path());
  };
  assert.deepEqual(await download(),trial.buffer);
  await click('Close');await openPhoneApp(one,'home');await launch(one);
  await button('Open '+trial.name).waitFor();
  assert.equal((await stored()).length,4);
  await reload();assert.equal(await button('Open '+trial.name).count(),0);assert.equal(await button('Use once').count(),0);
  await click('Open '+pdf.name);assert.match(await modal.getByRole('link',{name:'Open PDF'}).getAttribute('href'),/^blob:/);
  assert.deepEqual(await download(),pdf.buffer);await click('Close');
  await click('Open '+wav.name);await modal.locator('audio').waitFor();
  assert.deepEqual(await download(),wav.buffer);await click('Close');
  await click('Open '+photo.name);await modal.locator('.pf-art').evaluate(img=>img.decode());
  await click('Use as wallpaper');await one.locator('.phone-photo-stage').waitFor();await click('Use wallpaper');
  await one.locator('#phone-home.custom-photo').waitFor({state:'attached'});await reload();
  assert.equal(await one.locator('#phone-home.custom-photo').count(),1);
  console.log('PASS Temporary references end on reload, byte-exact download, persisted PDF / WAV / photo, existing wallpaper editor and scaled Home copy');
  await select([file('Different name.txt',text.buffer),file('Field notes.txt','new version'),file('Field notes.txt','another version')]);
  await save();await files.getByText(/2 files saved · 1 duplicates skipped · 2 renamed/).waitFor();
  await button('Open Field notes (2).txt').waitFor();await button('Open Field notes (3).txt').waitFor();
  await click('Projects');await click('New project');await modal.getByLabel('Project name').fill('Desert sessions');await click('Create');
  await click('Open Desert sessions');await click('New folder');await modal.getByLabel('Folder name').fill('Lyrics');await click('Create');
  await button('Open Desert sessions/Lyrics').waitFor();
  await click('My Files');await click('Options for '+text.name);await click('Add to favorites');await click('Favorites');
  await click('Options for '+text.name);await click('Rename or move');
  await modal.getByLabel('Destination').selectOption('Desert sessions/Lyrics');
  await modal.getByLabel('Name',{exact:true}).fill('Verse.exe');await click('Save changes');await modal.getByText(/Keep the original file extension/).waitFor();
  await modal.getByLabel('Name',{exact:true}).fill('Verse.txt');await click('Save changes');
  await click('Open Desert sessions/Lyrics/Verse.txt');assert.deepEqual(await download(),text.buffer);await click('Close');
  await click('Recent');await button('Open Desert sessions/Lyrics/Verse.txt').waitFor();
  await click('My Files');await files.getByRole('searchbox').fill('verse');await button('Open Desert sessions/Lyrics/Verse.txt').waitFor();
  await files.getByRole('searchbox').fill('');await snapshot(one,'files-browse');
  console.log('PASS Content deduplication, suffix collisions, projects and subfolders, favorites, rename, move, immutable extension, recent and search');


  const dir=path.join(temp,'Recordings');
  mkdirSync(path.join(dir,'Take A'),{recursive:true});mkdirSync(path.join(dir,'Take B'),{recursive:true});
  writeFileSync(path.join(dir,'Take A','Memo.txt'),'First take');
  writeFileSync(path.join(dir,'Take B','Memo.txt'),'Second take');
  writeFileSync(path.join(dir,'Take B',album.name),album.buffer);
  writeFileSync(path.join(dir,'Take B',recovery.name),recovery.buffer);
  await select(dir,'folder');await save();await click('Open Recordings');await click('Open Recordings/Take A');await click('Open Recordings/Take A/Memo.txt');
  await dialogText('First take').waitFor();await click('Close');await click('My Files');
  const nested=await stored();assert.ok(nested.some(r=>r.path==='Recordings/Take B/Memo.txt'));
  assert.doesNotMatch(JSON.stringify(nested),/Local-Fixture-Only|recovery-secret|MUSIC-LOCAL/i);
  assert.deepEqual(readFileSync(path.join(dir,'Take B',album.name)),album.buffer);
  await click('Export');const zip=await download();await click('Close');
  const archive=path.join(temp,'export.zip');writeFileSync(archive,zip);
  execFileSync('unzip',['-t',archive]);
  const names=execFileSync('unzip',['-Z1',archive],{encoding:'utf8'}).trim().split('\n').sort();
  assert.deepEqual(names,nested.map(r=>r.path+(r.kind==='folder'?'/':'')).sort());
  assert.deepEqual(execFileSync('unzip',['-p',archive,'Desert sessions/Lyrics/Verse.txt']),text.buffer);
  await click('Options for Recordings');await click('Delete copy');await click('Close');await button('Open Recordings').waitFor();
  await click('Options for Recordings');await click('Delete copy');await click('Confirm removal');await button('Open Recordings').waitFor({state:'hidden'});
  assert.equal(readFileSync(path.join(dir,'Take A','Memo.txt'),'utf8'),'First take');
  assert.equal((await stored()).some(r=>r.path.startsWith('Recordings')),false);
  console.log('PASS Real nested folder selection, duplicate basenames, ZIP structure, CRC and source bytes, cancel deletion, recursive deletion preserves originals');
  const bytes=(await stored()).reduce((n,r)=>n+r.size,0);
  await click('Storage');await button('Share Files total').waitFor();await noOverflow();await snapshot(one,'files-storage');
  await click('Share Files total');assert.ok((await modal.innerText()).includes(bytes.toLocaleString('en-US')+' bytes'));
  assert.equal((await home()).files_report.bytes,null);
  await click('Confirm sharing');await button('Remove shared total').waitFor();
  assert.equal((await current()).policy.files_bytes,bytes);assert.equal((await dashboard()).phones[b].policy.files_bytes,undefined);
  await page.reload();await selector.waitFor();await selector.click();await page.locator('[data-focus="'+a+'"]').click();
  await page.locator('#phone-view-overview').getByText('VP3 Files',{exact:true}).waitFor();
  // The label renders before the asynchronous dashboard snapshot arrives.
  await page.locator('#phone-view-overview').getByText(bytes.toLocaleString('en-US')+' bytes').first().waitFor();
  assert.ok((await page.locator('#phone-view-overview').innerText()).includes(bytes.toLocaleString('en-US')+' bytes'));
  await click('Remove shared total');await modal.getByText(/Snapshot removed/).waitFor();
  const bad=async(values,expected=422)=>{
    const res=await handset.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{
      action:'dashboard_home',operation:'files_report',device_id:a,bytes:42,expected_revision:2,confirmed:true,...values}});
    assert.equal(res.status(),expected,await res.text());
  };
  await bad({filename:'blocked'});await bad({confirmed:false});await bad({bytes:-1});await bad({bytes:'42'});await bad({expected_revision:0},409);
  assert.equal((await home()).files_report.bytes,null);assert.equal((await current()).policy.files_bytes,null);
  await click('Clear previews');await modal.getByText(/Previews cleared/).waitFor();await click('Close');
  assert.equal(await files.locator('img').count(),0);await click('Open '+photo.name);assert.deepEqual(await download(),photo.buffer);await click('Close');
  console.log('PASS Exact preview and opt-in owner snapshot, independent pairing, withdrawal, extra fields, invalid consent, stale replay, thumbnail-only cleanup');
  const mp4=path.join(temp,'clip.mp4');
  execFileSync(process.env.VP3_VIDEO_FFMPEG||'ffmpeg',['-nostdin','-v','error','-f','lavfi','-i','color=c=red:s=128x96:d=0.4','-c:v','libx264','-threads','1',mp4]);
  const video=file('Short clip.mp4',readFileSync(mp4),'video/mp4');
  await select([video],'photos');await save();await click('Open '+video.name);
  await modal.locator('video[controls]').waitFor();assert.deepEqual(await download(),video.buffer);await click('Close');
  console.log('PASS Photo Library picker, local video controls and unchanged MP4 export');
  const secret=Buffer.alloc(5*1024*1024+35,97);secret.write('PRIVATE-TRACK-SECRET-2985');
  const large=file('Large private.txt',secret);
  await select([large]);await save();await reload();await click('Open '+large.name);
  assert.deepEqual(await download(),secret);await click('Close');
  const backend=(await stored()).find(x=>x.path===large.name).backend;
  assert.ok(['idb','opfs'].includes(backend));
  console.log('PASS Chunked 5 MiB+ file exact reload and download via '+backend);
  await click('Storage');await click('Delete saved copies');await click('Confirm deletion');
  await files.getByText('Bring your files here').waitFor();
  assert.equal((await stored()).length,0);assert.equal(await one.locator('#phone-home.custom-photo').count(),1);
  const fallback=await one.evaluate(async()=>{
    const api=window.VP3LocalFilesV1,ok=(n,m)=>{if(!n)throw Error(m);};
    const f=(name,data)=>new File([data],name,{type:'text/plain'});
    const big=await api.inspect(f('Long.txt','x'.repeat(6*1024*1024))),first=await api.inspect(f('Other.txt','data'));
    const bad=await api.inspect(f('../secret.txt','unsafe'));ok(bad.error,'path traversal');
    const denial=await api.inspect({name:'Locked.txt',size:2,slice(){throw Error('locked');}});ok(denial.error,'lost file access');
    ok((await api.inspect({name:'Over.txt',size:257*1024*1024})).error,'oversize');
    const db=await api.open('cancel-case'),abort=new AbortController(),checks=[];
    let interrupted=false;
    try{
      await db.importFiles(0,[first,big],'',{signal:abort.signal,progress:(n,total)=>{
        checks.push(n);if(n>total*.63)abort.abort();
      }});
    }catch(e){interrupted=e.name==='AbortError';}
    ok(interrupted&&checks.length>5,'cancel midway');ok((await db.read()).entries.length===0,'partial catalog');db.close();
    const countParts=()=>new Promise((resolve,reject)=>{
      const open=indexedDB.open('vp3-files-v1-cancel-case');open.onerror=reject;
      open.onsuccess=()=>{
        const request=open.result.transaction('parts').objectStore('parts').count();
        request.onsuccess=()=>{resolve(request.result);open.result.close();};
      };
    });
    ok(await countParts()===0,'orphan IDB parts');
    if(navigator.storage?.getDirectory&&navigator.locks){
      const dir=await (await navigator.storage.getDirectory()).getDirectoryHandle('vp3-files-v1-cancel-case');
      for await(const key of dir.keys())throw Error('orphan '+key);
      await dir.getFileHandle(crypto.randomUUID(),{create:true});
      const reopened=await api.open('cancel-case');reopened.close();
      for await(const key of dir.keys())throw Error('leftover '+key);
    }
    const repeat=await api.open('cancel-case');
    const result=await repeat.importFiles(0,[first,big]);
    ok(api.measure(result.added)===big.size+first.size,'retry bytes');
    let stale=false;try{await repeat.change(0,{type:'clear'});}catch(e){stale=/another tab/.test(e.message);}
    ok(stale,'stale destructive edit');await repeat.change(1,{type:'clear'});repeat.close();
    Object.defineProperty(navigator,'locks',{configurable:true,value:undefined});
    const atomic=await api.open('without-locks');
    const copy=await atomic.importFiles(0,[big]);ok(copy.added[0].backend==='idb','no OPFS fallback');
    ok((await atomic.fileFor(copy.added[0])).size===big.size,'atomic IDB bytes');
    await atomic.change(1,{type:'clear'});atomic.close();delete navigator.locks;
    return true;
  });
  assert.ok(fallback);
  console.log('PASS Mid-write cancellation and retry, no orphan data, interrupted-session sweep, unsafe paths, oversize, denied read, stale write, atomic fallback');


  await one.evaluate(()=>{
    if(!navigator.storage)Object.defineProperty(navigator,'storage',{configurable:true,value:{}});
    Object.defineProperty(navigator.storage,'estimate',{configurable:true,value:async()=>({quota:100,usage:100})});
    Object.defineProperty(navigator.storage,'persist',{configurable:true,value:async()=>false});
    Object.defineProperty(navigator.storage,'persisted',{configurable:true,value:async()=>false});
    Object.defineProperty(navigator,'canShare',{configurable:true,value:({files})=>files.length===1});
    Object.defineProperty(navigator,'share',{configurable:true,value:async({files})=>{window.sharedTest=await files[0].text();}});
    delete HTMLInputElement.prototype.webkitdirectory;
  });
  await click('Storage');await modal.getByText(/Low space/).waitFor();await click('Request persistent storage');
  await modal.getByText(/Persistence unavailable/).waitFor();await click('Close');
  await click('Add files');assert.equal(await button('Choose folder').count(),0);await click('Close');
  await select([text,trial]);
  await click('Keep on this phone');await modal.getByText(/Not enough space/).waitFor();
  assert.equal((await stored()).length,0);
  await click('Use once');await click('Open '+text.name);assert.deepEqual(await download(),text.buffer);
  assert.equal(await one.evaluate(()=>window.sharedTest),undefined);
  await click('Share a copy');await one.waitForFunction(()=>window.sharedTest);
  assert.equal(await one.evaluate(()=>window.sharedTest),text.buffer.toString());await click('Close');
  await click('Storage');await click('Forget temporary files');
  await reload();await select([text]);await save();assert.equal((await stored()).length,1);
  await one.evaluate(id=>new Promise((resolve,reject)=>{
    const r=indexedDB.deleteDatabase('vp3-files-v1-'+id);r.onsuccess=()=>resolve(true);r.onerror=reject;
  }),a);
  await reload();await files.getByText('Bring your files here').waitFor();assert.equal((await stored()).length,0);
  await one.addInitScript(()=>{
    const open=IDBFactory.prototype.open;
    IDBFactory.prototype.open=function(key,...args){
      if(key.startsWith('vp3-files-v1-'))throw new DOMException('Unavailable','SecurityError');
      return open.call(this,key,...args);
    };
  });
  await reload();await files.getByText(/Device storage is unavailable/).waitFor();
  await select([text]);assert.ok(await button('Keep on this phone').isDisabled());
  await click('Use once');await click('Open '+text.name);assert.deepEqual(await download(),text.buffer);await click('Close');
  console.log('PASS Full storage, persistence denied, multi-select fallback, explicit Web Share mock, cleared site storage, denied IDB and temporary export');
  const cache=await one.evaluate(async()=>{
    const items=[];
    if(window.caches)for(const key of await caches.keys()){
      for(const req of await (await caches.open(key)).keys())items.push(req.url);
    }
    return items;
  });
  const final=await home();
  assert.deepEqual(final.allowance,initial.allowance);assert.equal(final.files_report.bytes,null);
  const forbidden=/LOCAL-ONLY-SECRET|PRIVATE-TRACK-SECRET|Short(?:%20| )clip|Brief\.pdf|Sonoran(?:%20| )dusk|Field(?:%20| )notes|\.wav|Verse\.txt|Private(?:%20| )temporary|Recordings|Desert(?:%20| )sessions|Large(?:%20| )private|brief visit/i;
  assert.ok(!forbidden.test(JSON.stringify([sent,cache,await dashboard()])));
  const writes=sent.filter(([,body])=>body).map(([,body])=>JSON.parse(body));
  assert.ok(!writes.some(data=>/upload|image_create|media_submit|chat_send|canvas_generate|agent_send/.test(data.action)));
  assert.deepEqual(writes.filter(data=>data.operation==='files_report').map(data=>data.bytes),[bytes,null]);
  for(const msg of writes.filter(data=>data.operation==='files_report')){
    assert.deepEqual(Object.keys(msg).sort(),['action','bytes','confirmed','device_id','expected_revision','operation']);
  }
  console.log('PASS No private names, paths or content markers in requests, owner data or cache keys, exactly two consent writes, zero token delta');

  await click('Add files');await modal.locator('input[data-source=files]').setInputFiles(album);
  await openMusic.waitFor();await drain();
  const [navigation]=await Promise.all([one.waitForRequest(req=>req.isNavigationRequest()),openMusic.click()]);
  assert.equal(navigation.url(),baseURL+musicURL);assert.equal(navigation.method(),'GET');
  assert.equal((await navigation.allHeaders()).referer,undefined);
  assert.equal(await one.evaluate(()=>document.referrer),'');
  assert.doesNotMatch(JSON.stringify([sent,cache,await dashboard()]),/Local-Fixture-Only|recovery-secret|MUSIC-LOCAL/i);
  console.log('PASS Private Music remains accessible without paired Files storage, with no query, referrer or upload');

  assert.deepEqual(errors,[]);
}finally{
  await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
