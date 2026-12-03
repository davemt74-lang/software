import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {spawn} from 'node:child_process';
import {mkdtempSync,mkdirSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php',repo=fileURLToPath(new URL('..',import.meta.url));
const temp=mkdtempSync(path.join(tmpdir(),'vp3-owner-location-')),site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
let server,browser;const errors=[];
try{
  const [owner,other]=preparePhoneSite(repo,site,sessions,php),port=await localPort(),baseURL='http://127.0.0.1:'+port;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',data=>{if(/Fatal error|Uncaught|Parse error/.test(String(data)))errors.push(String(data));});
  for(let i=0;i<50;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await new Promise(r=>setTimeout(r,100));}
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const desktop=await browser.newContext({baseURL,viewport:{width:1280,height:900},permissions:['geolocation'],geolocation:{latitude:33.44838,longitude:-112.07404,accuracy:8}});
  const handset=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  const second=await browser.newContext({baseURL});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  async function ownerAPI(action,values={}){
    const headers={'X-VP3-Working-Attention':owner.binding};
    const response=action==='state'?await desktop.request.get('/api/phone-tracking-v1.php',{headers}):await desktop.request.post('/api/phone-tracking-v1.php',{headers,data:{action,csrf_token:owner.csrf,request_id:randomUUID(),...values}});
    const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;
  }
  async function phoneAPI(context,action,values={}){const response=await context.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action,...values}});const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;}
  async function pair(context,name){const invite=await ownerAPI('invite');const {device}=await phoneAPI(context,'claim',{invite:invite.invite,name});await ownerAPI('approve',{device_id:device.id,generation:device.generation,role:'guest',allow_location:false});return device.id;}
  const firstId=await pair(handset,'Location receiver');await pair(second,'Unselected receiver');
  const main=await desktop.newPage(),phone=await handset.newPage();
  for(const p of [main,phone])p.on('pageerror',error=>errors.push(error.message));
  await main.goto('/phone-tracking.php');await phone.goto('/phone-location.php');
  main.setDefaultTimeout(15000);phone.setDefaultTimeout(15000);
  await main.locator('[data-focus="'+firstId+'"]').click();
  await phone.getByRole('tab',{name:'Location',exact:true}).click();
  assert.equal(await phone.locator('#phone-owner-map').isVisible(),true);
  assert.equal(await phone.locator('#phone-connection #phone-checkins').count(),0);
  assert.equal(await phone.locator('#phone-location-controls').evaluate(e=>e.open),false,'map is primary; personal controls start collapsed');
  let starts=0,fixes=0;
  main.on('request',request=>{if(request.method()==='POST'&&new URL(request.url()).pathname==='/api/phone-tracking-v1.php'){const action=request.postDataJSON()?.action;if(action==='push_location')starts++;if(action==='owner_location_fix')fixes++;}});
  await main.getByRole('button',{name:'Push location',exact:true}).click();
  await main.getByRole('button',{name:'Stop pushing location',exact:true}).waitFor();
  await phone.locator('#phone-owner-details').filter({hasText:'33.44838'}).waitFor();
  assert.match(await phone.locator('#phone-owner-status').textContent(),/Live location from/);
  assert.equal(await phone.locator('#phone-owner-map .phone-owner-position,#phone-owner-map .phone-owner-accuracy').count(),2,'map shows owner marker and accuracy circle');
  assert.equal((await phoneAPI(handset,'status')).device.location_state,'off','receiving a location never requests handset GPS');
  assert.equal((await phoneAPI(second,'status')).device.owner_location.point,null,'unselected phone has no owner location');
  const started=Date.now();await desktop.setGeolocation({latitude:33.45123,longitude:-112.07891,accuracy:9});
  await phone.locator('#phone-owner-details').filter({hasText:'33.45123'}).waitFor();
  assert.ok(Date.now()-started<15000,'fresh movement reaches the map within the live polling window');
  assert.ok(fixes>=1);assert.equal(starts,1,'live movement does not restart sharing or queue repeated alerts');
  assert.match(await phone.locator('#phone-owner-directions').getAttribute('href'),/destination=33.45123%2C-112.07891/);
  const paused=await phoneAPI(handset,'status');paused.device.owner_location.point.updated_epoch-=30;
  const phoneRoute='**/api/phone-location-v1.php';
  await phone.route(phoneRoute,route=>route.request().postDataJSON()?.action==='status'?route.fulfill({json:paused}):route.continue());
  await phone.evaluate(()=>window.dispatchEvent(new Event('online')));await phone.getByText(/Last known location from/).waitFor();
  await phone.unroute(phoneRoute);await phone.evaluate(()=>window.dispatchEvent(new Event('online')));await phone.getByText(/Live location from/).waitFor();
  await phone.locator('#phone-owner-map').dispatchEvent('pointerdown');
  if(process.env.VP3_PHONE_SCREENSHOTS){mkdirSync(process.env.VP3_PHONE_SCREENSHOTS,{recursive:true});for(const width of [320,390,1280]){await phone.setViewportSize({width,height:844});await phone.getByRole('tab',{name:'Chat',exact:true}).click();await phone.getByRole('tab',{name:'Location',exact:true}).click();await phone.screenshot({path:path.join(process.env.VP3_PHONE_SCREENSHOTS,'owner-location-'+width+'.png')});const geometry=await phone.evaluate(()=>({body:document.documentElement.scrollWidth,width:innerWidth,bottom:document.getElementById('phone-location').getBoundingClientRect().bottom,height:innerHeight}));assert.ok(geometry.body<=geometry.width+1&&geometry.bottom<=geometry.height+2,JSON.stringify(geometry));}}
  await main.getByRole('button',{name:'Stop pushing location',exact:true}).click();
  await phone.getByText(/No location is being shared/).waitFor();
  assert.equal(await phone.locator('#phone-owner-map .leaflet-interactive').count(),0,'stopping removes both marker and accuracy');
  const storage=await phone.evaluate(()=>JSON.stringify([Object.entries(localStorage),Object.entries(sessionStorage)]));assert.ok(!storage.includes('33.45123')&&!storage.includes('latitude'),'phone never caches owner coordinates in web storage');
  await main.getByRole('button',{name:'Push location',exact:true}).click();await main.getByRole('button',{name:'Stop pushing location',exact:true}).waitFor();
  await phone.locator('#phone-owner-details').filter({hasText:'33.45123'}).waitFor();
  await main.reload();await phone.getByText(/No location is being shared/).waitFor();assert.equal(starts,2,'reloading never restarts an owner sensor session');
  assert.deepEqual(errors,[]);
  console.log('PASS Real owner/phone HTTP, live map movement, scoped receiver, sensor independence, stop, page-close cleanup, and no silent restart.');
}finally{if(browser)await browser.close();if(server)server.kill();rmSync(temp,{recursive:true,force:true});}
