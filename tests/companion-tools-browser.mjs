import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {setTimeout as delay} from 'node:timers/promises';
import {chromium} from 'playwright';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const repo=fileURLToPath(new URL('..',import.meta.url)),temp=mkdtempSync(path.join(tmpdir(),'companion-tools-'));
const site=path.join(temp,'web'),sessions=path.join(temp,'sessions'),php=process.env.VP3_PHP_BINARY||'php';
let browser,server,logs='';
try {
  const [owner,other]=preparePhoneSite(repo,site,sessions,php);
  for(const script of ['phone-agent-paired-http-v1.php','companion-tools-schema.php'])
    execFileSync(php,['-d','session.save_path='+sessions,path.join(repo,'tests/fixtures',script),site]);
  const port=await localPort(),baseURL='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>logs+=b);
  for(let i=0;i<60;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await delay(80);}
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const desktop=await browser.newContext({baseURL}),phone=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  const post=async(ctx,url,data,headers={})=>{const r=await ctx.request.post(url,{data,headers});return {code:r.status(),...await r.json()};};
  const ok=r=>{assert.equal(r.ok,true,JSON.stringify(r));return r;};
  const tracking=(action,data={})=>post(desktop,'/api/phone-tracking-v1.php',{action,csrf_token:owner.csrf,...data},{'X-VP3-Working-Attention':owner.binding});
  const paired=(params,q='')=>post(phone,'/api/phone-location-v1.php'+q,params,{'X-VP3-Phone':'1'});
  const invite=ok(await tracking('invite',{request_id:randomUUID()}));
  let d=ok(await paired({action:'claim',invite:new URL(invite.phone_url,baseURL).hash.slice(8),name:'Test iPhone'})).device;
  d=ok(await tracking('approve',{device_id:d.id,generation:d.generation,role:'owner',allow_location:false,request_id:randomUUID()})).device;
  const request=(action,fields={})=>post(desktop,'/api/companion-tools-v1.php',{...fields,action,owner:1,csrf:owner.csrf});
  assert.equal((await paired({action:'remote_read',device_id:d.id},'?companion_remote=1')).ok,false);
  ok(await tracking('agent_access',{device_id:d.id,generation:d.generation,expected_revision:0,enabled:true,confirmed:true,agent_id:0,notifications_enabled:false}));
  const host=await desktop.newPage(),remote=await phone.newPage();
  host.setDefaultTimeout(10000);remote.setDefaultTimeout(10000);
  const wav=Buffer.alloc(44+120*8000,128);
  wav.write('RIFF');wav.writeUInt32LE(wav.length-8,4);wav.write('WAVEfmt ',8);wav.writeUInt32LE(16,16);
  wav.writeUInt16LE(1,20);wav.writeUInt16LE(1,22);wav.writeUInt32LE(8000,24);wav.writeUInt32LE(8000,28);
  wav.writeUInt16LE(1,32);wav.writeUInt16LE(8,34);wav.write('data',36);wav.writeUInt32LE(wav.length-44,40);
  await host.route('**/media.php?*',route=>{
    const u=new URL(route.request().url());
    if(u.searchParams.get('type')==='audio'){
      const start=Number(/bytes=(\d+)-/.exec(route.request().headers().range||'')?.[1]||0);
      return route.fulfill({status:206,contentType:'audio/wav',headers:{'Accept-Ranges':'bytes','Content-Range':'bytes '+start+'-'+(wav.length-1)+'/'+wav.length},body:wav.subarray(start)});
    }
    return route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" fill="teal"/></svg>'});
  });
  await host.goto('/chat.php?view=player',{waitUntil:'domcontentloaded',timeout:45000});
  const first=host.locator('[data-player-queue="for-you"] audio[data-track-id="1"]').first();
  if(!await host.locator('[data-chat-view="player"]').isVisible())await host.locator('[data-chat-view-target="player"]').first().click();
  await first.evaluate(async a=>{a.muted=true;await a.play();a.currentTime=33;a.pause();});
  assert.equal(await host.evaluate(()=>window.VP3RemoteAudio().next),true);
  await remote.goto('/companion-tools.php?mode=remote&device='+d.id);
  await remote.getByText(/Enable phone remote on the player/).waitFor();
  await host.getByRole('button',{name:'Enable phone remote',exact:true}).last().click();
  await remote.getByRole('heading',{name:'Track 1'}).waitFor();
  await remote.getByRole('button',{name:'Play',exact:true}).click();await remote.getByRole('button',{name:'Pause',exact:true}).waitFor();
  assert.equal(await first.evaluate(v=>v.paused),false);
  await first.evaluate(v=>{v.pause();v.currentTime=33;});await remote.getByRole('button',{name:'Play',exact:true}).waitFor();
  await remote.locator('#time').filter({hasText:'0:33'}).waitFor();await remote.getByRole('button',{name:'Back 10 seconds'}).click();await remote.locator('#time').filter({hasText:'0:23'}).waitFor();
  await remote.getByRole('button',{name:'Next',exact:true}).click();await remote.getByRole('heading',{name:'Track 2'}).waitFor();
  await remote.locator('#catalog input').fill('Desert');await remote.getByRole('button',{name:'Search',exact:true}).click();
  const sunset=remote.locator('#results li').filter({hasText:'Desert Sunset'});
  const rain=remote.locator('#results li').filter({hasText:'Desert Rain'});
  await sunset.waitFor();assert.equal(await remote.locator('#results li').count(),2);
  await rain.getByRole('button',{name:'Play next'}).click();
  await remote.waitForFunction(()=>document.querySelector('#upcoming li')?.textContent==='Desert Rain');
  assert.equal(await host.locator('#chatQueueList strong').allTextContents().then(t=>t.includes('Desert Rain')),true);
  await rain.getByRole('button',{name:'Add to end'}).click();
  await remote.waitForFunction(()=>document.querySelector('#upcoming li:last-child')?.textContent==='Desert Rain');
  await host.getByRole('button',{name:'Open Up Next queue'}).click();
  await host.locator('#chatQueueList article').filter({hasText:'Desert Rain'}).getByRole('button',{name:'Move up'}).click();
  await remote.waitForFunction(()=>document.querySelector('#upcoming li')?.textContent==='Desert Rain');
  await remote.getByRole('button',{name:'Next',exact:true}).click();
  await remote.getByRole('heading',{name:'Desert Rain'}).waitFor();
  assert.ok(await host.evaluate(()=>Array.from(document.querySelectorAll('audio')).some(a=>!a.paused&&a.dataset.trackId==='4')));
  console.log('PASS published catalog search, Play next, Add to end, desktop reordering and native playback');
  assert.match(await remote.locator('#art').getAttribute('src'),/^data:image\/jpeg/);
  await host.keyboard.press('Escape');
  await host.getByRole('button',{name:'Turn off phone remote',exact:true}).last().click();
  await remote.getByText(/Enable phone remote on the player/).waitFor();
  ok(await tracking('agent_access',{device_id:d.id,generation:d.generation,expected_revision:1,enabled:false}));
  await remote.getByText('Open the remote from an approved phone with private Agent access.').waitFor();
  console.log('PASS paired remote, desktop and phone playback state, rewind, next, revocation');
  const scan=await desktop.newPage();await scan.setViewportSize({width:390,height:844});await scan.goto('/companion-tools.php?mode=scan');
  const picture=await scan.evaluate(()=>{
    const c=document.createElement('canvas');c.width=1000;c.height=650;const g=c.getContext('2d');
    g.fillStyle='#424048';g.fillRect(0,0,1000,650);g.transform(1,.06,.15,1,100,85);
    g.fillStyle='#fff';g.fillRect(0,0,730,420);g.fillStyle='#167981';g.fillRect(0,0,35,420);
    g.fillStyle='#192123';g.font='bold 42px sans-serif';g.fillText('Jordan Lee',65,100);
    g.font='32px sans-serif';['North Print','jordan@example.com','+1 602 555 0124'].forEach((t,i)=>g.fillText(t,65,168+i*58));
    return c.toDataURL('image/png').split(',')[1];
  });
  await scan.locator('#upload').setInputFiles({name:'tilted.png',mimeType:'image/png',buffer:Buffer.from(picture,'base64')});
  await scan.getByRole('button',{name:'Preview corrected card'}).click();
  const jpeg=await scan.locator('#corrected').getAttribute('src');
  const pixels=await scan.locator('#corrected').evaluate(async im=>{
    await im.decode();const c=document.createElement('canvas');c.width=im.naturalWidth;c.height=im.naturalHeight;const g=c.getContext('2d');g.drawImage(im,0,0);
    return {ratio:c.width/c.height,brand:[...g.getImageData(13,c.height/2,1,1).data],white:[...g.getImageData(c.width-22,c.height-22,1,1).data]};
  });
  assert.ok(pixels.ratio>1.62&&pixels.ratio<1.81,JSON.stringify(pixels));assert.ok(pixels.brand.slice(0,3).every((x,i)=>Math.abs(x-[22,121,129][i])<7));assert.ok(pixels.white.slice(0,3).every(x=>x>247));
  if(process.env.VP3_TEST_LOCAL_OCR){
    await scan.getByRole('button',{name:'Read contact details'}).click();await scan.waitForFunction(()=>document.getElementById('email').value==='jordan@example.com');
    assert.match(await scan.locator('#name').inputValue(),/Jordan Lee/);console.log('PASS real OCR of photographed card');
  }else{
    for(const [field,val] of Object.entries({name:'Jordan Lee',company:'North Print',email:'jordan@example.com',phone:'+1 602 555 0124'}))await scan.locator('#'+field).fill(val);
  }
  await scan.getByRole('button',{name:'Scan back'}).click();
  await scan.getByRole('button',{name:'Cancel back scan'}).click();
  assert.equal(await scan.locator('#corrected').getAttribute('src'),jpeg);
  const reverse=await scan.evaluate(()=>{
    const c=document.createElement('canvas');c.width=860;c.height=480;
    const g=c.getContext('2d');g.fillStyle='#f7e6c5';g.fillRect(0,0,c.width,c.height);
    g.fillStyle='#202020';g.font='bold 44px sans-serif';g.fillText('+1 480 555 0188',80,200);
    return c.toDataURL('image/png').split(',')[1];
  });
  await scan.getByRole('button',{name:'Scan back'}).click();
  await scan.locator('#upload').setInputFiles({name:'reverse.png',mimeType:'image/png',buffer:Buffer.from(reverse,'base64')});
  await scan.getByRole('button',{name:'Use full photo'}).click();
  await scan.getByRole('button',{name:'Preview corrected card'}).click();
  const backJpeg=await scan.locator('#correctedBack').getAttribute('src');assert.notEqual(backJpeg,jpeg);
  assert.equal(await scan.locator('#corrected').getAttribute('src'),jpeg);
  if(process.env.VP3_TEST_LOCAL_OCR){
    await scan.getByRole('button',{name:'Read contact details'}).click();
    await scan.getByRole('button',{name:/Use phone from back/}).click();
    assert.match(await scan.locator('#phone').inputValue(),/480/);
    assert.equal(await scan.locator('#email').inputValue(),'jordan@example.com');
  }
  assert.equal(await scan.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
  await scan.getByRole('button',{name:'Review contact'}).click();
  const response=scan.waitForResponse(r=>r.request().postData()?.includes('"action":"card_save"'));
  await scan.getByRole('button',{name:'Save contact and card'}).click();
  const res=await response,created=ok(await res.json()),saved=res.request().postDataJSON();
  await scan.getByRole('link',{name:'Open contact'}).waitFor();
  assert.equal(ok(await post(desktop,'/api/companion-tools-v1.php',saved)).contact_id,created.contact_id);
  assert.equal(ok(await request('card_read',{contact_id:created.contact_id})).image,jpeg);
  assert.equal(ok(await request('card_read',{contact_id:created.contact_id})).back_image,backJpeg);
  const contact=await desktop.newPage();await contact.goto('/contacts.php?edit_cloud='+created.contact_id,{waitUntil:'domcontentloaded'});
  await contact.locator('#savedContactCardBack').waitFor();
  assert.equal(await contact.locator('#savedContactCard').getAttribute('src'),jpeg);
  assert.equal(await contact.locator('#savedContactCardBack').getAttribute('src'),backJpeg);
  await contact.close();
  assert.equal((await request('card_save',{...saved,back_image:jpeg})).code,409);
  assert.equal((await request('card_save',{...saved,request_id:randomUUID(),back_image:'broken'})).code,422);
  assert.equal((await request('card_save',{...saved,request_id:randomUUID()})).code,409);
  const match=ok(await request('card_match',{name:saved.name,email:saved.email,phone:saved.phone,company:saved.company})).match;assert.equal(match.name,'Jordan Lee');
  const next=ok(await request('card_save',{...saved,action:'card_save',company:'North Print Studio',back_image:null,revision:match.revision,request_id:randomUUID()}));
  assert.equal(next.contact_id,created.contact_id);
  const gallery=ok(await request('card_read',{contact_id:next.contact_id}));
  assert.equal(gallery.back_image,null);assert.equal(ok(await request('card_read',{contact_id:next.contact_id,before:gallery.older})).back_image,backJpeg);
  assert.ok(gallery.older);assert.equal(ok(await request('card_read',{contact_id:next.contact_id,before:gallery.older})).image,jpeg);
  assert.equal((await request('card_save',{...saved,action:'card_save',revision:match.revision,request_id:randomUUID()})).code,409);
  const foreign=await browser.newContext({baseURL});await foreign.addCookies([{name:'PHPSESSID',value:other.session,url:baseURL}]);
  assert.equal(ok(await post(foreign,'/api/companion-tools-v1.php',{action:'card_read',contact_id:created.contact_id,owner:2,csrf:other.csrf})).image,null);
  assert.equal((await post(phone,'/api/companion-tools-v1.php',saved)).code,401);
  console.log('PASS front/back independent correction, combined review, atomic save, single-sided history and private access');
  console.log('PASS crop, perspective, brand color, review, save, retries, matched contact update and owner-only card retrieval');
} catch(e){console.error(logs.slice(-2400));throw e;}finally{await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});}
