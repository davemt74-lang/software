import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,mkdirSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium,webkit}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php',repo=fileURLToPath(new URL('..',import.meta.url));
const temp=mkdtempSync(path.join(tmpdir(),'vp3-dashboard-')),site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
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
  async function pair(context,name){const invite=await ownerAPI('invite');const {device}=await phoneAPI(context,'claim',{invite:invite.invite,name});await ownerAPI('approve',{device_id:device.id,generation:device.generation,role:'guest',allow_location:true});return device.id;}
  const page=await desktop.newPage(),one=await handset.newPage(),two=await second.newPage();
  const screen=process.env.VP3_PHONE_SCREENSHOTS;
  if(screen)mkdirSync(screen,{recursive:true});
  const snapshot=async(p,n)=>{if(screen)await p.screenshot({path:path.join(screen,n+'.png')});};
  for(const p of [page,one,two]){p.on('pageerror',e=>errors.push(e.message));p.setDefaultTimeout(12000);}
  page.on('dialog',dialog=>dialog.accept());
  const tab=k=>page.locator('#phone-section-'+k),selector=page.locator('#phone-selector');
  await page.goto('/phone-tracking.php');
  await page.getByText(/No phones connected/).waitFor();
  const a=await pair(handset,'First phone'),b=await pair(second,'Second phone');
  const dashboard=async()=>{
    const res=await desktop.request.get('/api/phone-tracking-v1.php?action=dashboard',{headers:{'X-VP3-Working-Attention':owner.binding}});
    const data=await res.json();assert.ok(data.ok,JSON.stringify(data));return data;
  };
  assert.deepEqual(Object.keys((await dashboard()).phones).sort(),[a,b].sort());
  await page.reload();await selector.waitFor();
  const choose=async id=>{await selector.click();await page.locator('[data-focus="'+id+'"]').click();};
  await choose(a);await page.locator('#phone-view-overview').getByText('Connection',{exact:true}).waitFor();
  await page.locator('#phone-view-overview').scrollIntoViewIfNeeded();await snapshot(page,'overview');
  const keys=['overview','location','trips','calls','transcripts','notifications','apps','usage','access','activity'];
  assert.equal(await page.locator('.pd-tabs [role=tab]').count(),10);
  for(const [width,height] of [[1280,880],[768,1024],[390,844],[844,390],[320,640]]){
    await page.setViewportSize({width,height});await page.emulateMedia({reducedMotion:'reduce'});
    for(const k of keys){
      await tab(k).click();const panel=page.locator('#phone-view-'+k);
      assert.equal(await panel.isVisible(),true,k);
      assert.equal(await page.locator('.pd-view:visible').count(),1);
      assert.equal(await tab(k).getAttribute('aria-selected'),'true');
      assert.equal(await panel.getAttribute('aria-labelledby'),'phone-section-'+k);
      const layout=await page.evaluate(()=>{
        const main=document.querySelector('.phone-tracking-main'),head=document.querySelector('.pd-head'),map=document.querySelector('#phone-map'),tabs=document.querySelector('.pd-tabs');
        return {overflow:main.scrollWidth-main.clientWidth,sticky:getComputedStyle(head).position,hero:!!(map.compareDocumentPosition(head)&Node.DOCUMENT_POSITION_FOLLOWING),
          row:new Set([...tabs.children].map(el=>el.offsetTop)).size,buttons:[...document.querySelectorAll('.pd-view:not([hidden]) button')].filter(b=>b.offsetWidth&&!b.textContent.trim()&&!b.getAttribute('aria-label')&&!b.getAttribute('aria-labelledby')&&!b.title).map(b=>b.outerHTML.slice(0,180))};
      });
      if(layout.overflow>2)await snapshot(page,'overflow-'+k+width);
      assert.ok(layout.overflow<=2,k+' '+width+' '+JSON.stringify(layout));assert.equal(layout.sticky,'sticky');assert.ok(layout.hero);assert.equal(layout.row,1);assert.deepEqual(layout.buttons,[],k);
      if(width===390)await snapshot(page,k+'-mobile');
    }
    console.log('PASS All ten owner tabs, keyboard labels, single row, hero and width '+width);
  }
  await tab('activity').press('ArrowRight');assert.equal(await tab('overview').getAttribute('aria-selected'),'true');
  await tab('overview').press('End');await page.getByRole('button',{name:'Shared photos',exact:true}).click();
  await page.getByText(/No photos submitted/).waitFor();
  await tab('usage').click();await page.getByLabel('Daily tokens',{exact:true}).fill('3200');
  await page.getByLabel('Monthly tokens',{exact:true}).fill('60000');await page.getByLabel('Per job',{exact:true}).fill('1500');
  await page.getByLabel('AI policy',{exact:true}).selectOption('capped');
  await page.getByRole('button',{name:'Review limits'}).click();
  await page.locator('.pd-message').filter({hasText:'Saved.'}).waitFor();
  assert.equal((await dashboard()).phones[a].policy.daily,3200);
  await choose(b);assert.equal(await page.getByLabel('Daily tokens',{exact:true}).inputValue(),'');
  await page.reload();await page.locator('#phone-detail[data-device-id="'+b+'"]').waitFor();
  await tab('usage').waitFor();assert.equal(await tab('usage').getAttribute('aria-selected'),'true');
  await selector.click();await page.getByLabel('Filter phones').fill('first');assert.equal(await page.locator('.phone-device:visible').count(),1);
  assert.equal(await page.locator('#phone-detail').isVisible(),false);
  await page.locator('[data-focus="'+a+'"]').click();await tab('overview').click();
  await page.getByRole('tab',{name:'History',exact:true}).click();await page.locator('#phone-panel-history').waitFor();
  await page.getByRole('tab',{name:'Saved places',exact:true}).click();await page.locator('#phone-panel-places').waitFor();
  await page.getByRole('tab',{name:'Connected phones',exact:true}).click();
  await page.goto('/phone-tracking.php?layout=classic');await page.locator('#phone-devices button').first().waitFor();
  assert.equal(await selector.count(),0);await page.getByText('Use dashboard').click();await selector.waitFor();
  console.log('PASS All phones, filtering, approval isolation, budgets, restore, history, places, shared photos and Classic view');
  const sent=[];
  one.on('request',req=>{if(req.method()==='POST')sent.push(req.postData()||'');});
  await one.goto('/phone-location.php');await two.goto('/phone-location.php');
  for(const p of [one,two])await p.locator('#phone-home').waitFor();
  const open=async()=>{await one.locator('[data-app=settings]').first().click();await one.getByRole('button',{name:'Choose or edit wallpaper'}).click();};
  await open();
  const pixels=await one.evaluate(()=>{const cv=document.createElement('canvas');cv.width=300;cv.height=400;const ctx=cv.getContext('2d');ctx.fillStyle='#956ecd';ctx.fillRect(0,0,300,400);ctx.fillStyle='orange';ctx.fillRect(20,80,240,300);return cv.toDataURL();});
  await one.locator('[data-wallpaper-source=files]').setInputFiles({name:'no-upload-private-test.png',mimeType:'image/png',buffer:Buffer.from(pixels.split(',')[1],'base64')});
  await one.locator('.phone-photo-stage').waitFor();
  for(const label of ['Crop / zoom','Horizontal','Vertical','Brightness','Dimming','Blur','Contrast'])await one.getByLabel(label,{exact:true}).press('ArrowRight');
  await one.getByRole('button',{name:'Use wallpaper'}).click();await one.locator('#phone-home.custom-photo').waitFor();
  await one.waitForFunction(()=>document.querySelector('.phone-local-wall').width>200);
  await snapshot(one,'wallpaper');await one.reload();await one.locator('#phone-home.custom-photo').waitFor();
  assert.equal(await two.locator('#phone-home.custom-photo').count(),0);
  assert.equal(sent.some(x=>/no-upload-private-test|data:image|file_base64|image_generate|wallpaper/.test(x)),false);
  const live=await dashboard();assert.equal(live.phones[a].storage,null);assert.equal(live.phones[a].battery,null);
  assert.equal(live.phones[a].balance.used,0);assert.equal(live.phones[b].balance.used,0);
  await open();await one.getByRole('button',{name:'Remove photo'}).click();await one.locator('#phone-home:not(.custom-photo)').waitFor();
  assert.deepEqual(errors,[]);
  console.log('PASS Wallpaper, crop and effects, independent pairing storage, reload, reset, no uploads or AI');
}finally{
  await browser?.close();server?.kill();rmSync(temp,{recursive:true,force:true});
}
