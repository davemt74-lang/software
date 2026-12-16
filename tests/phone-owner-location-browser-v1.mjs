import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {spawn,execFileSync} from 'node:child_process';
import {createServer} from 'node:http';
import {mkdtempSync,mkdirSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID,randomBytes} from 'node:crypto';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const php=process.env.VP3_PHP_BINARY||process.env.PHP_BINARY||'php',repo=fileURLToPath(new URL('..',import.meta.url));
const tripMode=process.env.VP3_PHONE_TRIP_STATUS==='1',startLabel=tripMode?'On my way':'Push location',stopLabel=tripMode?'End trip':'Stop pushing location';
const temp=mkdtempSync(path.join(tmpdir(),tripMode?'vp3-phone-push-http-trip-':'vp3-owner-location-')),site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
let routeProvider='',routeDuration=615;
const pushFixture=(action,values={})=>JSON.parse(execFileSync(php,[path.join(repo,'tests/phone-push-http-fixture-v1.php'),site,action,JSON.stringify(values)],
  {encoding:'utf8',env:{...process.env,VP3_PHONE_ROUTE_OSRM_URL:routeProvider}}));
let server,browser,router;const errors=[],routeCalls=[];
try{
  const [owner,other]=preparePhoneSite(repo,site,sessions,php),port=await localPort(),baseURL='http://127.0.0.1:'+port;
  const pushConfig=tripMode?pushFixture('setup'):null;
  const env={...process.env,VP3_PHONE_ROUTE_OSRM_URL:'',VP3_PHONE_DRIVE_OVERPASS_URL:''};
  if(tripMode){
    router=createServer((req,res)=>{
      routeCalls.push({url:req.url,headers:req.headers});
      const match=new URL(req.url,'http://127.0.0.1').pathname.match(/\/route\/v1\/driving\/(.+)$/);
      const [origin,destination]=match[1].split(';').map(pair=>pair.split(',').map(Number));
      const mid=origin.map((coordinate,i)=>(coordinate+destination[i])/2);
      res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify({
        code:'Ok',routes:[{duration:routeDuration,geometry:{type:'LineString',coordinates:[origin,mid,destination]}}],
      }));
    });
    await new Promise((resolve,reject)=>router.once('error',reject).listen(0,'127.0.0.1',resolve));
    routeProvider=env.VP3_PHONE_ROUTE_OSRM_URL=`http://127.0.0.1:${router.address().port}`;
  }
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site],{stdio:['ignore','ignore','pipe'],env});
  server.stderr.on('data',data=>{if(/Fatal error|Uncaught|Parse error/.test(String(data)))errors.push(String(data));});
  for(let i=0;i<50;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await new Promise(r=>setTimeout(r,100));}
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const desktop=await browser.newContext({baseURL,viewport:{width:1280,height:900},permissions:['geolocation'],geolocation:{latitude:33.44838,longitude:-112.07404,accuracy:8}});
  const handset=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true,permissions:['geolocation'],geolocation:{latitude:33.45,longitude:-112.07,accuracy:8}});
  const second=await browser.newContext({baseURL});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  async function ownerAPI(action,values={}){
    const headers={'X-VP3-Working-Attention':owner.binding};
    const response=action==='state'?await desktop.request.get('/api/phone-tracking-v1.php',{headers}):await desktop.request.post('/api/phone-tracking-v1.php',{headers,data:{action,csrf_token:owner.csrf,request_id:randomUUID(),...values}});
    const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;
  }
  async function phoneAPI(context,action,values={}){const response=await context.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action,...values}});const data=await response.json();assert.equal(data.ok,true,JSON.stringify(data));return data;}
  async function pair(context,name){const invite=await ownerAPI('invite');const {device}=await phoneAPI(context,'claim',{invite:invite.invite,name});await ownerAPI('approve',{device_id:device.id,generation:device.generation,role:'guest',allow_location:true});return device.id;}
  const firstId=await pair(handset,'Location receiver');await pair(second,'Unselected receiver');
  if(tripMode){
    await phoneAPI(handset,'push_register',{device_id:firstId,subscription_revision:0,confirmed:true,key_id:pushConfig.key_id,subscription:{endpoint:'https://web.push.apple.com/Qhttp_fixture_'+firstId,expirationTime:null,keys:{p256dh:pushConfig.public_key,auth:randomBytes(16).toString('base64url')}}});
    pushFixture('dispatch'); // Isolate the trip journey from its approval alert.
  }
  const tileZooms=[];
  await handset.route('https://tile.openstreetmap.org/**',async route=>{
    tileZooms.push(Number(new URL(route.request().url()).pathname.split('/')[1]));
    await route.fulfill({contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+k5PkAAAAASUVORK5CYII=','base64')});
  });
  await handset.route('**/assets/phone-map/leaflet.js',async route=>{
    const response=await route.fetch();
    await route.fulfill({response,body:await response.text()+"\nL.Map.addInitHook(function(){if(this.getContainer().id==='phone-owner-map')window.testTripMap=this;});"});
  });
  async function assertStreet(point) {
    await phone.waitForFunction(([lat,lng])=>{
      const map=window.testTripMap;
      return map?.getZoom()===17 && map.getCenter().distanceTo([lat,lng])<5;
    },[point.latitude,point.longitude]);
    assert.ok(tileZooms.includes(17),'street tiles requested at neighborhood zoom');
  }
  const main=await desktop.newPage();let phone=await handset.newPage();
  for(const p of [main,phone])p.on('pageerror',error=>errors.push(error.message));
  await main.goto('/phone-tracking.php');await phone.goto('/phone-location.php');
  main.setDefaultTimeout(15000);phone.setDefaultTimeout(15000);
  if(tripMode){
    const openSettings=async()=>{
      await phone.getByText('Connected to ',{exact:false}).first().waitFor({state:'attached'});
      await phone.waitForFunction(()=>document.querySelector('#phone-menu-label')?.textContent==='Location receiver');
      await phone.locator('#phone-user-menu > summary').click();
      await phone.locator('[data-phone-open="notifications"]').click();
      await phone.locator('#phone-notification-switch').waitFor({state:'visible'});
    };
    const toggle=phone.getByRole('switch',{name:'Notifications',exact:true});
    await openSettings();assert.equal(await toggle.isChecked(),true);
    await toggle.uncheck();await phone.getByText('Notifications are Off for this connection.',{exact:true}).waitFor();
    await phone.reload();await openSettings();assert.equal(await toggle.isChecked(),false);
    await toggle.check();await phone.waitForFunction(()=>!document.getElementById('phone-notification-switch').disabled);
    // This browser uses an injected push provider. Restore its subscription after turning delivery back on.
    const state=await phoneAPI(handset,'status');
    await phoneAPI(handset,'push_register',{device_id:firstId,subscription_revision:state.device.push.revision,confirmed:true,key_id:pushConfig.key_id,subscription:{endpoint:'https://web.push.apple.com/Qhttp_fixture_'+firstId,expirationTime:null,keys:{p256dh:pushConfig.public_key,auth:randomBytes(16).toString('base64url')}}});
  }
  await main.locator('#phone-selector').click();await main.locator('[data-focus="'+firstId+'"]').click();
  await main.locator('#phone-section-trips').click();
  await main.locator('#phone-owner-share-duration').selectOption('15');
  if(!tripMode)await main.locator('#phone-section-location').click();
  await phone.getByRole('tab',{name:'Location',exact:true}).click();
  assert.equal(await phone.locator('#phone-owner-map').isVisible(),true);
  assert.equal(await phone.locator('#phone-connection #phone-checkins').count(),0);
  assert.equal(await phone.locator('#phone-location-controls').evaluate(e=>e.open),false,'map is primary; personal controls start collapsed');
  let starts=0,fixes=0,startAttempts=0;const startRequests=new Set();
  main.on('request',request=>{if(request.method()==='POST'&&new URL(request.url()).pathname==='/api/phone-tracking-v1.php'){const body=request.postDataJSON(),action=body?.action;if(['push_location','owner_trip_start'].includes(action)){startAttempts++;startRequests.add(body.request_id);starts=startRequests.size;}if(action==='owner_location_fix')fixes++;}});
  const ownerRoute='**/api/phone-tracking-v1.php';let loseTripAck=tripMode;
  if(tripMode)await main.route(ownerRoute,async route=>{
    if(loseTripAck&&route.request().postDataJSON()?.action==='owner_trip_start'){loseTripAck=false;assert.equal((await (await route.fetch()).json()).ok,true);await route.fulfill({status:503,json:{ok:false,error:'Isolated lost trip acknowledgement'}});}
    else await route.continue();
  });
  await main.getByRole('button',{name:startLabel,exact:true}).click();
  if(tripMode){
    await main.getByRole('button',{name:'Retry On my way',exact:true}).waitFor();
    await main.getByRole('button',{name:stopLabel,exact:true}).waitFor(); // Server polling has confirmed the existing trip.
    await main.getByRole('button',{name:'Retry On my way',exact:true}).click();
    await main.getByRole('button',{name:'Retry On my way',exact:true}).waitFor({state:'detached'});await main.unroute(ownerRoute);
    assert.equal(startAttempts,2);assert.equal(starts,1,'the real UI retries the same trip intent after a lost acknowledgement');
  }
  await main.getByRole('button',{name:stopLabel,exact:true}).waitFor();
  await phone.locator('#phone-owner-details').filter({hasText:'33.44838'}).waitFor();
  assert.match(await phone.locator('#phone-owner-status').textContent(),/Live location from/);
  assert.equal(await phone.locator('#phone-owner-map .phone-owner-position,#phone-owner-map .phone-owner-accuracy').count(),2,'map shows owner marker and accuracy circle');
  assert.equal((await phoneAPI(handset,'status')).device.location_state,'off','receiving a location never requests handset GPS');
  const tripPoint=(await phoneAPI(handset,'status')).device.owner_location.point;
  await assertStreet(tripPoint);
  assert.equal(tripPoint.ends_epoch-tripPoint.shared_epoch,900,'selected duration reaches the server');
  assert.match(await phone.locator('#phone-owner-remaining').textContent(),/1[45]:\d\d left/,'phone shows the server time limit');
  assert.equal(await phone.locator('#phone-owner-distance').textContent(),'—','missing phone location does not imply zero distance');
  assert.equal(await phone.locator('#phone-owner-map .phone-trip-phone-position').count(),0,'receiving a trip never creates a phone GPS pin');
  assert.equal((await phoneAPI(second,'status')).device.owner_location.point,null,'unselected phone has no owner location');
  if(tripMode){
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^On my way/}).waitFor();
    const sent=pushFixture('dispatch');assert.equal(sent.payloads.length,1,'On my way dispatches one real queued trip event through the mock transport');
    assert.deepEqual(Object.keys(sent.payloads[0]),['v','event_ref','receipt_token']);
    assert.deepEqual((await phoneAPI(handset,'push_resolve',{device_id:firstId,event_ref:sent.payloads[0].event_ref})).target,{tab:'location'});
    const delayPanel=main.locator('#phone-owner-trip-delay');
    await delayPanel.getByText('Running late',{exact:true}).click();
    const delayButton=delayPanel.getByRole('button',{name:'10 minutes',exact:true}),delayRequests=[];
    await main.route(ownerRoute,async route=>{
      if(route.request().method()!=='POST'||route.request().postDataJSON()?.action!=='owner_trip_delay')return route.continue();
      delayRequests.push(route.request().postDataJSON());
      if(delayRequests.length===1){
        assert.equal((await (await route.fetch()).json()).ok,true);
        return route.fulfill({status:503,json:{ok:false,error:'Isolated lost delay receipt'}});
      }
      return route.continue();
    });
    await delayButton.click();
    await delayPanel.getByText(/Choose the same delay to retry/).waitFor();
    await delayButton.click();
    await delayPanel.getByText(/Notification queued/).waitFor();
    await main.unroute(ownerRoute);
    assert.equal(delayRequests.length,2);assert.equal(delayRequests[0].request_id,delayRequests[1].request_id);
    const lateAlert=pushFixture('dispatch').payloads;
    assert.equal(lateAlert.length,1,'the identity of the update survives a lost response');
    const eventRef=lateAlert[0].event_ref;
    assert.equal((await phoneAPI(handset,'push_preview',{event_ref:eventRef})).trip_delay_minutes,10);
    assert.equal((await phoneAPI(second,'push_preview',{event_ref:eventRef})).trip_delay_minutes,null);
    const opened=phone.waitForResponse(response=>response.request().method()==='POST'&&new URL(response.url()).pathname==='/api/phone-location-v1.php'
      &&response.request().postDataJSON()?.action==='push_resolve');
    await phone.goto('/phone-location.php?push_event='+eventRef);
    assert.deepEqual((await (await opened).json()).target,{tab:'location'});
    await phone.locator('#phone-owner-trip-delay').filter({hasText:/^Running about 10 minutes late · .+/}).waitFor();
    assert.equal((await phoneAPI(handset,'status')).device.location_state,'off','the installed phone can receive a delay without sharing GPS');
    assert.ok((await phoneAPI(handset,'status')).device.push.delivery.history.items.some(item=>item.kind==='owner_trip_delay'&&item.delay_minutes===10&&item.stage==='opened'));
    const gotIt=phone.getByRole('button',{name:'Got it',exact:true});
    const confirmation=phone.locator('#phone-owner-trip-acknowledgment-status');
    const ownerAck=main.locator('.phone-trip-card-acknowledgment');
    const latest=(await phoneAPI(handset,'status')).device.owner_location.trip.current;
    assert.equal(latest.acknowledged_epoch,null,'opening a notification alone does not acknowledge the trip');
    const ackRoute='**/api/phone-location-v1.php',ackRequests=[];
    await phone.route(ackRoute,async route=>{
      const request=route.request().postDataJSON();
      if(request?.action!=='trip_acknowledge')return route.continue();
      ackRequests.push(request);
      if(ackRequests.length===1)return route.fulfill({status:503,json:{ok:false,error:'Temporary test outage'}});
      return route.continue();
    });
    await gotIt.click();
    await confirmation.filter({hasText:'Tap Got it to try again'}).waitFor();
    await gotIt.click();
    await confirmation.filter({hasText:/^Acknowledged · .+/}).waitFor();
    await ownerAck.filter({hasText:/^Acknowledged · .+/}).waitFor();
    assert.equal(await gotIt.isVisible(),false);
    assert.deepEqual(ackRequests,Array(2).fill({action:'trip_acknowledge',trip_ref:latest.trip_ref}));
    await phone.unroute(ackRoute);
    const accepted=(await phoneAPI(handset,'status')).device;
    assert.equal(accepted.location_state,'off','acknowledging never enables receiver GPS');
    const repeated=await phoneAPI(handset,'trip_acknowledge',{trip_ref:latest.trip_ref});
    assert.equal(repeated.trip_acknowledgment.acknowledged_epoch,accepted.owner_location.trip.current.acknowledged_epoch);
    assert.equal(pushFixture('dispatch').payloads.length,0,'acknowledgment does not duplicate a trip notification');
  }else{
    assert.equal(await phone.getByRole('button',{name:'Got it',exact:true}).isVisible(),false,'ordinary location sharing has no trip acknowledgment');
  }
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
  await phone.locator('#phone-location-controls summary').click();
  const phoneStarted=phone.waitForResponse(response=>new URL(response.url()).pathname==='/api/phone-location-v1.php'&&response.request().postDataJSON()?.action==='start');
  await phone.getByRole('button',{name:'Start sharing',exact:true}).click();
  assert.equal((await (await phoneStarted).json()).ok,true);
  // Refresh the native emulator's position after its sharing grant, rather than
  // allowing an old cached sensor timestamp to stand in for a current reading.
  await new Promise(r=>setTimeout(r,1100));
  await handset.setGeolocation({latitude:33.45,longitude:-112.07,accuracy:8});
  await phone.locator('#phone-location-status').filter({hasText:/received this phone/}).waitFor();
  await phone.locator('#phone-owner-distance-label').filter({hasText:'Live distance'}).waitFor();
  assert.equal(await phone.locator('#phone-owner-map .phone-trip-phone-position,#phone-owner-map .phone-trip-phone-accuracy').count(),2,'second consented location has its own pin and accuracy circle');
  assert.equal(await phone.locator('#phone-owner-map .phone-trip-connection').count(),1,'straight-line guide connects the two locations');
  await assertStreet({latitude:33.45,longitude:-112.07});
  const outsideDistance=await phone.locator('#phone-owner-distance').textContent();
  assert.match(outsideDistance,/\d.*(?:ft|mi)/);
  await phone.locator('#phone-owner-map').scrollIntoViewIfNeeded();
  const mapBox=await phone.locator('#phone-owner-map').boundingBox();
  await phone.mouse.move(mapBox.x+mapBox.width/2,mapBox.y+mapBox.height*.6);await phone.mouse.down();
  await phone.mouse.move(mapBox.x+mapBox.width/2+60,mapBox.y+mapBox.height*.6+20,{steps:6});await phone.mouse.up();
  await phone.getByRole('button',{name:'Fit trip',exact:true}).waitFor();
  await phone.getByRole('button',{name:'Fit trip',exact:true}).click();
  await phone.getByRole('button',{name:'Following trip',exact:true}).waitFor();
  // A fresh outside owner reading establishes direction. Keep both native
  // emulator streams live while the owner approaches and remains nearby.
  await desktop.setGeolocation({latitude:33.45124,longitude:-112.07892,accuracy:8});
  await phone.locator('#phone-owner-details').filter({hasText:'33.45124'}).waitFor();
  let arrived=null,nearbySent=false;const tripStates=new Set();
  for(let sample=0,deadline=Date.now()+45000;Date.now()<deadline;sample++){
    await handset.setGeolocation({latitude:33.45+sample*0.000001,longitude:-112.07,accuracy:8});
    await desktop.setGeolocation({latitude:33.45001+sample*0.000001,longitude:-112.07001,accuracy:8});
    await new Promise(r=>setTimeout(r,4000));
    const current=(await phoneAPI(handset,'status')).device;
    if(tripMode){
      tripStates.add(current.owner_location.trip.current.state);
      if(!nearbySent&&current.owner_location.trip.current.state==='nearby'){assert.equal(pushFixture('dispatch').payloads.length,1,'Nearby sends one status event');nearbySent=true;}
    }
    if(current.owner_location.arrival.arrived_epoch>0){arrived=current;break;}
  }
  assert.ok(arrived,'fresh owner and receiver streams must confirm arrival within the live test window');
  await phone.locator(tripMode?'#phone-owner-trip-state':'#phone-owner-arrival').filter({hasText:tripMode?/^Arrived/:/arrived near your shared location/}).waitFor();
  if(tripMode){
    assert.ok(tripStates.has('nearby')&&tripStates.has('arrived'),'native streams advance through Nearby and Arrived');
    const sent=pushFixture('dispatch');assert.equal(sent.payloads.length,1,'trip arrival dispatches one event without a legacy duplicate');
    assert.deepEqual((await phoneAPI(handset,'push_resolve',{device_id:firstId,event_ref:sent.payloads[0].event_ref})).target,{tab:'location'});
  }
  assert.notEqual(await phone.locator('#phone-owner-distance').textContent(),outsideDistance,'distance updates as owner approaches the phone');
  const ownerPin=await phone.locator('#phone-owner-map .phone-owner-position').boundingBox(),phonePin=await phone.locator('#phone-owner-map .phone-trip-phone-position').boundingBox();
  assert.ok(ownerPin.width>phonePin.width+3,'different pin sizes keep both colours visible when locations coincide');
  assert.equal(await main.locator('#phone-owner-share-duration').inputValue(),'15','state polling preserves the duration selection');
  const staleTrip=await phoneAPI(handset,'status');staleTrip.device.fix_at-=65;staleTrip.device.location_state='stale';
  await phone.route(phoneRoute,route=>route.request().postDataJSON()?.action==='status'?route.fulfill({json:staleTrip}):route.continue());
  await phone.evaluate(()=>window.dispatchEvent(new Event('online')));await phone.locator('#phone-owner-distance-label').filter({hasText:'Last known distance'}).waitFor();
  assert.notEqual(await phone.locator('#phone-owner-distance').textContent(),'—','stale distance stays visible with an explicit label');
  await phone.unroute(phoneRoute);await phone.evaluate(()=>window.dispatchEvent(new Event('online')));
  const endingTrip=await phoneAPI(handset,'status');endingTrip.device.owner_location.point.ends_epoch=endingTrip.device.owner_location.server_epoch+1;
  await phone.route(phoneRoute,route=>route.request().postDataJSON()?.action==='status'?route.fulfill({json:endingTrip}):route.continue());
  await phone.evaluate(()=>window.dispatchEvent(new Event('online')));await phone.getByText(/No location is being shared/).waitFor();
  assert.equal(await phone.locator('#phone-owner-map .phone-owner-position').count(),0,'local time limit removes owner pin without waiting for a new server payload');
  assert.equal(await phone.locator('#phone-owner-map .phone-trip-phone-position').count(),1,'local expiry keeps phone GPS independent');
  // Offline re-renders the same status without another server response.
  const offlineExpiry=await phone.evaluate(()=>{
    window.dispatchEvent(new Event('offline'));
    const count=selector=>document.querySelectorAll('#phone-owner-map '+selector).length;
    return [count('.phone-owner-position'),count('.phone-owner-accuracy'),count('.phone-trip-phone-position'),
      document.getElementById('phone-owner-directions').hasAttribute('href')];
  });
  assert.deepEqual(offlineExpiry,[0,0,1,false],'replaying the last status must not restore an expired pin or directions');
  await phone.unroute(phoneRoute);await phone.evaluate(()=>window.dispatchEvent(new Event('online')));await phone.getByText(/Live location from/).waitFor();
  await phone.evaluate(id=>{window.arrivalAnnouncements=0;new MutationObserver(()=>window.arrivalAnnouncements++).observe(document.getElementById(id),{childList:true,characterData:true,subtree:true});},tripMode?'phone-owner-trip-state':'phone-owner-arrival');
  await new Promise(r=>setTimeout(r,1100));
  assert.equal(await phone.evaluate(()=>window.arrivalAnnouncements),0,'unchanged arrival confirmation is not repeatedly announced');
  assert.ok((await phoneAPI(handset,'status')).device.owner_location.arrival.arrived_epoch>0,'native browser movement confirms owner arrival at the receiver');
  assert.equal((await phoneAPI(second,'status')).device.owner_location.arrival.arrived_epoch,0,'another phone does not receive this arrival');
  await phone.locator('#phone-location-controls summary').click();
  await phone.getByRole('tab',{name:'Chat',exact:true}).click();await phone.getByRole('tab',{name:'Location',exact:true}).click();
  assert.equal(await phone.locator('#phone-location-page').evaluate(e=>e.scrollTop),0,'returning to Location brings the map and arrival banner back to the top');
  await phone.locator('#phone-owner-map').dispatchEvent('pointerdown');
  if(process.env.VP3_PHONE_SCREENSHOTS){mkdirSync(process.env.VP3_PHONE_SCREENSHOTS,{recursive:true});for(const width of [320,390,1280]){await phone.setViewportSize({width,height:844});await phone.getByRole('tab',{name:'Chat',exact:true}).click();await phone.getByRole('tab',{name:'Location',exact:true}).click();await phone.screenshot({path:path.join(process.env.VP3_PHONE_SCREENSHOTS,(tripMode?'trip-status-':'owner-location-')+width+'.png')});const geometry=await phone.evaluate(()=>({body:document.documentElement.scrollWidth,width:innerWidth,bottom:document.getElementById('phone-location').getBoundingClientRect().bottom,height:innerHeight}));assert.ok(geometry.body<=geometry.width+1&&geometry.bottom<=geometry.height+2,JSON.stringify(geometry));}}
  await main.getByRole('button',{name:stopLabel,exact:true}).click();
  await phone.getByText(/No location is being shared/).waitFor();
  assert.equal(await phone.locator('#phone-owner-map .phone-owner-position,#phone-owner-map .phone-owner-accuracy').count(),0,'stopping owner removes its pin and accuracy');
  assert.equal(await phone.locator('#phone-owner-map .phone-trip-phone-position').count(),1,'independently consented phone pin remains');
  assert.equal(await phone.locator('#phone-owner-distance').textContent(),'—');
  assert.equal(await phone.locator('#phone-owner-map .phone-trip-connection').count(),0);
  if(tripMode){
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Trip ended/}).waitFor();
    assert.match(await phone.locator('#phone-owner-trip-acknowledgment-status').textContent(),/^Acknowledged · /,'acknowledgment remains visible after the trip ends');
    const sent=pushFixture('dispatch');assert.equal(sent.payloads.length,1,'End trip dispatches its terminal receipt without owner GPS');
    assert.deepEqual((await phoneAPI(handset,'push_resolve',{device_id:firstId,event_ref:sent.payloads[0].event_ref})).target,{tab:'location'});
    const history=(await phoneAPI(handset,'status')).device.push.delivery.history.items;
    for(const stage of ['on_my_way','nearby','arrived','ended'])assert.equal(history.filter(i=>i.kind==='owner_trip'&&i.trip_state===stage).length,1,'real notification history records '+stage+' once');
    await phone.getByRole('button',{name:'Phone settings',exact:true}).first().click();
    await phone.getByText('View notification history',{exact:true}).click();
    for(const label of ['On my way','Nearby','Arrived','Trip ended'])await phone.locator('#phone-push-history strong').filter({hasText:label+' · '}).first().waitFor();
    await phone.getByRole('tab',{name:'Location',exact:true}).click();
    await phone.locator('#phone-owner-trip-progress summary').click();
    assert.equal(await phone.locator('#phone-owner-trip-progress li[data-reached=true]').count(),4,'Location retains the complete four-stage timeline after ending');
    if(process.env.VP3_PHONE_SCREENSHOTS){
      await phone.setViewportSize({width:320,height:844});
      await phone.locator('#phone-owner-trip-progress').screenshot({path:path.join(process.env.VP3_PHONE_SCREENSHOTS,'trip-progress-ended-320.png')});
      assert.ok(await phone.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'expanded trip timeline fits a small phone');
      await main.setViewportSize({width:390,height:844});await main.locator('#phone-owner-trip-progress summary').click();
      await main.locator('#phone-owner-trip-progress').screenshot({path:path.join(process.env.VP3_PHONE_SCREENSHOTS,'trip-owner-ended-390.png')});
    }
  }
  const storage=await phone.evaluate(()=>JSON.stringify([Object.entries(localStorage),Object.entries(sessionStorage)]));assert.ok(!storage.includes('33.45123')&&!storage.includes('latitude'),'phone never caches owner coordinates in web storage');
  await desktop.setGeolocation({latitude:33.45123,longitude:-112.07891,accuracy:8});
  await main.getByRole('button',{name:startLabel,exact:true}).click();await main.getByRole('button',{name:stopLabel,exact:true}).waitFor();
  await phone.locator('#phone-owner-details').filter({hasText:'33.45123'}).waitFor();
  if(tripMode){
    const before=(await phoneAPI(handset,'status')).device.owner_location;
    pushFixture('dispatch');
    await main.reload();
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Paused · On my way/}).waitFor();
    await phone.getByRole('button',{name:'Got it',exact:true}).waitFor();
    await main.locator('#phone-selector').click();await main.locator('[data-focus="'+firstId+'"]').click();
    await main.locator('#phone-owner-trip-delay summary').waitFor();
    const resume=main.getByRole('button',{name:'Resume trip',exact:true});
    await resume.waitFor();
    await main.locator('#phone-view-trips').getByText(/Your GPS · Paused · Last GPS.*±8 m/).waitFor();
    const fixesWhilePaused=fixes;
    await handset.setOffline(true);
    await phone.locator('#phone-owner-gps-health').filter({hasText:/This phone · Offline/}).waitFor();
    await handset.setOffline(false);
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Paused · On my way/}).waitFor();
    assert.equal(fixes,fixesWhilePaused,'reloading and reconnecting never silently restart owner GPS');
    await desktop.setGeolocation({latitude:33.45140,longitude:-112.07891,accuracy:9});
    await resume.click();
    await phone.locator('#phone-owner-details').filter({hasText:'33.45140'}).waitFor();
    await phone.getByText(/Live location from/).waitFor();
    const after=(await phoneAPI(handset,'status')).device.owner_location;
    assert.equal(after.point.ends_epoch,before.point.ends_epoch);
    assert.equal(after.trip.current.trip_ref,before.trip.current.trip_ref);
    assert.deepEqual(after.trip.current.timeline.map(e=>e.state),before.trip.current.timeline.map(e=>e.state));
    assert.equal(pushFixture('dispatch').payloads.length,0,'resume adds no push event');
    await main.getByRole('button',{name:stopLabel,exact:true}).click();
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Trip ended/}).waitFor();
    assert.equal(await resume.count(),0,'ended trips have no Resume control');
  }else{
    await main.reload();await phone.getByText(/No location is being shared/).waitFor();
  }
  assert.equal(starts,2,'reloading and recovery never start a replacement trip');
  if(tripMode){
    const initial=(await phoneAPI(handset,'status')).device;
    await phoneAPI(handset,'stop',{device_id:firstId,generation:initial.generation});
    await main.getByRole('button',{name:'Manage saved places',exact:true}).click();
    const form=main.locator('#phone-destination-form');
    await form.getByLabel('Destination name').fill('Studio');
    await form.getByLabel('Latitude').fill('33.45');
    await form.getByLabel('Longitude').fill('-112.07');
    await form.getByRole('button',{name:'Save destination',exact:true}).click();
    await main.getByRole('button',{name:'Favorite Studio',exact:true}).click();
    await main.getByRole('button',{name:'Remove favorite Studio',exact:true}).waitFor();
    await form.getByLabel('Destination name').fill('North gate');
    await form.getByLabel('Latitude').fill('33.4475');
    await form.getByLabel('Longitude').fill('-112.07');
    await form.getByRole('button',{name:'Save destination',exact:true}).click();
    await main.getByRole('button',{name:'Favorite North gate',exact:true}).waitFor();
    await main.getByRole('tab',{name:'Connected phones',exact:true}).click();
    const picker=main.getByLabel('Trip destination');
    assert.equal(await picker.locator('optgroup[label="Favorites"] option').count(),1,'favorited places appear in the trip picker');
    await picker.selectOption({label:'Studio'});
    await main.getByLabel('Sharing duration',{exact:true}).selectOption('15');
    await main.getByRole('button',{name:'Save trip shortcut',exact:true}).click();
    const shortcut=main.getByRole('button',{name:'Studio · 15 min',exact:true});
    await shortcut.waitFor();
    await main.getByLabel('After confirmed arrival').selectOption('2');
    const shareEta=main.getByRole('checkbox',{name:'Share live route and driving ETA'});
    assert.equal(await shareEta.isChecked(),false,'per-trip route consent is off by default');
    await shareEta.check();
    await phone.getByRole('tab',{name:'Chat',exact:true}).click();
    await desktop.setGeolocation({latitude:33.455,longitude:-112.07,accuracy:8});
    pushFixture('dispatch');
    await main.getByRole('button',{name:'On my way',exact:true}).click();
    await main.getByRole('button',{name:'End trip',exact:true}).waitFor();
    const tripRef=(await phoneAPI(handset,'status')).device.owner_location.trip.current.trip_ref;
    assert.equal((await phoneAPI(second,'trip_eta',{trip_ref:tripRef})).refreshed,false,'the other paired phone cannot request an estimate');
    assert.equal(routeCalls.length,0,'status reads and an inactive Location tab do not contact the route service');
    await phone.getByRole('tab',{name:'Location',exact:true}).click();
    await phone.locator('#phone-owner-destination-legend').filter({hasText:'Studio'}).waitFor();
    await phone.locator('#phone-owner-distance-label').filter({hasText:'Distance to destination'}).waitFor();
    assert.equal(await phone.locator('.phone-trip-phone-position').count(),0);
    assert.equal(await phone.locator('.phone-trip-destination-position').count(),1);
    assert.match(await phone.getByRole('link',{name:'Directions to destination'}).getAttribute('href'),/33\.45%2C-112\.07/);
    await phone.locator('#phone-owner-route-value').filter({hasText:/1[01] min/}).waitFor();
    const car=phone.locator('.phone-owner-car');let road=phone.locator('.phone-trip-road-route');
    await car.waitFor();
    await road.waitFor({state:'attached'});
    await phone.locator('#phone-owner-road-legend').filter({hasText:'Remaining route'}).waitFor();
    assert.ok(await road.evaluate(line=>line.getTotalLength()>0),'isolated OSRM draws the road line on the installed phone without discovery');
    assert.equal(routeCalls.length,1);
    assert.match(routeCalls[0].url,/^\/route\/v1\/driving\/-112\.07000,33\.45500;-112\.07000,33\.45000\?overview=simplified&geometries=geojson&steps=false&radiuses=150;150$/);
    assert.equal(routeCalls[0].headers.cookie,undefined,'no paired-device identity reaches the route service');
    assert.equal((await phoneAPI(handset,'trip_eta',{trip_ref:tripRef})).refreshed,false,'repeated reads share the per-trip request limit');
    await phone.getByRole('button',{name:'Got it',exact:true}).click();
    await phone.locator('#phone-owner-trip-acknowledgment-status').filter({hasText:/^Acknowledged · .+/}).waitFor();
    const acknowledgedRoute=(await phoneAPI(handset,'status')).device;
    assert.equal(acknowledgedRoute.location_state,'off');
    assert.equal(acknowledgedRoute.owner_location.trip.current.route_eta.status,'estimated',
      'acknowledgment preserves the opted-in route estimate without enabling receiver GPS');
    if(process.env.VP3_PHONE_SCREENSHOTS){
      mkdirSync(process.env.VP3_PHONE_SCREENSHOTS,{recursive:true});
      for(const width of [320,390,1280]){
        await phone.setViewportSize({width,height:844});
        await phone.getByRole('tab',{name:'Chat',exact:true}).click();
        await phone.getByRole('tab',{name:'Location',exact:true}).click();
        await phone.locator('#phone-owner-route-value').filter({hasText:/1[01] min/}).waitFor();
        // Measure the route overview after using its control at each viewport.
        await phone.locator('#phone-owner-follow').click();
        await phone.getByRole('button',{name:'Following trip',exact:true}).waitFor();
        const geometry=await phone.evaluate(()=>{
          const route=document.getElementById('phone-owner-route');
          const value=document.createRange();
          value.selectNodeContents(document.getElementById('phone-owner-route-value'));
          return {
            body:document.documentElement.scrollWidth,width:innerWidth,
            route:route.getBoundingClientRect().toJSON(),etaLines:value.getClientRects().length,
            stats:route.parentElement.getBoundingClientRect().toJSON(),
            road:document.querySelector('.phone-trip-road-route').getBoundingClientRect().toJSON(),
            legend:document.querySelector('.phone-trip-legend').getBoundingClientRect().toJSON()
          };
        });
        assert.ok(geometry.body<=width+1&&geometry.route.left>=0&&geometry.route.right<=width+1,
          'the actual driving estimate fits the receiving screen: '+JSON.stringify(geometry));
        assert.equal(geometry.etaLines,1,'the driving time fits on one line');
        assert.ok(geometry.road.height>45&&geometry.road.top>=geometry.stats.bottom&&geometry.road.bottom<=geometry.legend.top,
          'the route is scaled below the trip stats and above the map legend: '+JSON.stringify(geometry));
        await phone.screenshot({path:path.join(process.env.VP3_PHONE_SCREENSHOTS,'trip-eta-'+width+'.png')});
      }
      await phone.setViewportSize({width:390,height:844});
    }
    await desktop.setGeolocation({latitude:33.4539,longitude:-112.07,accuracy:8});
    await phone.locator('#phone-owner-details').filter({hasText:'33.45390'}).waitFor();
    const progress=await phoneAPI(handset,'status');
    assert.deepEqual(progress.device.owner_location.trip.current.route_eta.path[0],[33.4539,-112.07],'the live GPS reading trims the route ahead');
    progress.device.owner_location.point.updated_epoch-=30;
    await phone.route(phoneRoute,route=>route.request().postDataJSON()?.action==='status'?route.fulfill({json:progress}):route.continue());
    await phone.evaluate(()=>window.dispatchEvent(new Event('online')));
    await phone.locator('#phone-owner-route-note').filter({hasText:/Last GPS · /}).waitFor();
    await phone.locator('.phone-owner-car.is-stale').waitFor();
    await road.waitFor({state:'detached'});
    await phone.unroute(phoneRoute);
    await phone.evaluate(()=>window.dispatchEvent(new Event('online')));
    await road.waitFor({state:'attached'});
    pushFixture('dispatch');

    // Closing the companion means the owner page is the only possible source of route requests.
    await phone.close();
    const alerts=main.getByRole('button',{name:'Notify this phone about ETA changes',exact:true});
    await alerts.click();
    await main.getByRole('button',{name:'Stop ETA change alerts',exact:true}).waitFor();
    async function refreshWithCompanionClosed(duration,latitude){
      routeDuration=duration;
      // Release the provider throttle in this isolated fixture. Leave the real GPS publisher,
      // HTTP endpoint, route computation and two-sample notification logic in place.
      execFileSync(php,['-r',`$db=new PDO('sqlite:'.$argv[1]);
        $db->prepare('UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=0 WHERE trip_ref=? AND attempt_ref IS NULL')->execute([$argv[2]]);`,
        path.join(temp,'data.sqlite'),tripRef]);
      const routed=main.waitForResponse(response=>response.request().method()==='POST'&&response.request().postDataJSON()?.action==='owner_trip_eta_refresh',
        {timeout:20000});
      await desktop.setGeolocation({latitude,longitude:-112.07,accuracy:8});
      const result=await (await routed).json();
      assert.equal(result.ok,true);
      assert.equal(result.refreshed,true);
      assert.equal(handset.pages().length,0);
    }
    await refreshWithCompanionClosed(615,33.45392);
    assert.deepEqual(pushFixture('dispatch').payloads,[],'the baseline is silent');
    await refreshWithCompanionClosed(1060,33.45394);
    assert.deepEqual(pushFixture('dispatch').payloads,[],'a single shifted estimate is silent');
    await refreshWithCompanionClosed(1055,33.45396);
    const etaPush=pushFixture('dispatch').payloads;
    assert.equal(etaPush.length,1,'the second confirmed estimate notifies the phone with its page closed');
    assert.deepEqual(Object.keys(etaPush[0]),['v','event_ref','receipt_token']);
    const etaRef=etaPush[0].event_ref;
    const etaPreview=await phoneAPI(handset,'push_preview',{event_ref:etaRef});
    assert.ok(etaPreview.trip_eta_arrival_epoch>Math.floor(Date.now()/1000)+1000);
    assert.equal((await phoneAPI(second,'push_preview',{event_ref:etaRef})).trip_eta_arrival_epoch,null);
    phone=await handset.newPage();phone.setDefaultTimeout(15000);phone.on('pageerror',error=>errors.push(error.message));
    road=phone.locator('.phone-trip-road-route');
    const etaOpened=phone.waitForResponse(response=>response.request().method()==='POST'&&new URL(response.url()).pathname==='/api/phone-location-v1.php'
      &&response.request().postDataJSON()?.action==='push_resolve');
    await phone.goto('/phone-location.php?push_event='+etaRef);
    assert.deepEqual((await (await etaOpened).json()).target,{tab:'location'});
    await phone.getByRole('tab',{name:'Location',exact:true}).waitFor();
    const etaRecord=(await phoneAPI(handset,'status')).device.push.delivery.history.items.find(item=>item.kind==='owner_trip_eta');
    assert.equal(etaRecord?.stage,'opened');
    assert.equal(etaRecord.eta_arrival_epoch,etaPreview.trip_eta_arrival_epoch);
    await main.getByRole('button',{name:'Stop ETA change alerts',exact:true}).click();
    await alerts.waitFor();
    const withoutAlerts=(await phoneAPI(handset,'status')).device.owner_location;
    assert.equal(withoutAlerts.trip.current.route_sharing.eta_alerts.enabled,false);
    assert.equal(withoutAlerts.point.share_ref,progress.device.owner_location.point.share_ref);
    assert.equal((await phoneAPI(handset,'push_preview',{event_ref:etaRef})).trip_eta_arrival_epoch,null,'a withdrawn alert cannot preview its ETA');

    await picker.selectOption({label:'North gate'});
    await main.getByRole('button',{name:'Change destination',exact:true}).click();
    await phone.locator('#phone-owner-destination-legend').filter({hasText:'North gate'}).waitFor();
    await phone.locator('#phone-owner-trip-destination-change').filter({hasText:'Destination changed'}).waitFor();
    const changed=pushFixture('dispatch').payloads;
    assert.equal(changed.length,1,'a changed saved destination sends one alert');
    assert.deepEqual((await phoneAPI(handset,'push_resolve',{device_id:firstId,event_ref:changed[0].event_ref})).target,{tab:'location'});
    assert.equal((await phoneAPI(handset,'status')).device.owner_location.trip.current.trip_ref,tripRef);
    await phone.getByText('Meet me here',{exact:true}).click();
    await phone.getByRole('button',{name:'Use my location',exact:true}).click();
    await phone.getByRole('button',{name:'Send pickup pin',exact:true}).click();
    await main.getByRole('button',{name:'Use pickup pin',exact:true}).waitFor();
    assert.equal((await phoneAPI(handset,'status')).device.location_state,'off','one-shot pickup does not start companion GPS sharing');
    await main.getByRole('button',{name:'Use pickup pin',exact:true}).click();
    await phone.locator('#phone-owner-destination-legend').filter({hasText:'Pickup pin'}).waitFor();
    assert.equal(await phone.locator('#phone-owner-route').isVisible(),false,'pickup location stays outside the route provider');
    await road.waitFor({state:'detached'});
    await desktop.setGeolocation({latitude:33.4551,longitude:-112.07,accuracy:8});
    await phone.locator('#phone-owner-details').filter({hasText:'33.45510'}).waitFor(); // Seed the outside baseline for the new pickup pin.
    pushFixture('dispatch');
    for(let attempt=0;attempt<7;attempt++){
      await desktop.setGeolocation({latitude:33.45006+attempt*0.000001,longitude:-112.07,accuracy:8});
      await new Promise(resolve=>setTimeout(resolve,3000));
      if((await phoneAPI(handset,'status')).device.owner_location.trip.current.state==='arrived')break;
    }
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Arrived/}).waitFor();
    await phone.getByText(/Sharing ends after arrival at/).waitFor();
    assert.equal(await phone.locator('#phone-owner-route').isVisible(),false,'confirmed arrival removes the ETA');
    const delivered=pushFixture('dispatch').payloads;
    assert.equal(delivered.length,1,'one fixed destination arrival alert is dispatched with holder GPS off');
    assert.deepEqual((await phoneAPI(handset,'push_resolve',{device_id:firstId,event_ref:delivered[0].event_ref})).target,{tab:'location'});
    await main.getByRole('button',{name:'End trip',exact:true}).click();
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Trip ended/}).waitFor();
    assert.equal(await phone.locator('.phone-trip-destination-position').count(),0);
    await desktop.setGeolocation({latitude:33.455,longitude:-112.07,accuracy:8});
    await shortcut.click();
    await phone.locator('#phone-owner-destination-legend').filter({hasText:'Studio'}).waitFor();
    const reopened=(await phoneAPI(handset,'status')).device.owner_location;
    assert.equal(reopened.point.ends_epoch-reopened.point.shared_epoch,900,'one tap starts a new trip at the saved destination and duration');
    assert.notEqual(reopened.trip.current.trip_ref,tripRef);
    await main.getByRole('button',{name:'End trip',exact:true}).click();
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Trip ended/}).waitFor();
    pushFixture('dispatch');
    await phone.getByText('Request a pickup',{exact:true}).click();
    await phone.getByRole('button',{name:'Use my location',exact:true}).click();
    await phone.getByRole('button',{name:'Send pickup request',exact:true}).click();
    const acceptPickup=main.getByRole('button',{name:'On my way to pickup',exact:true});
    await acceptPickup.waitFor();
    const pretrip=(await phoneAPI(handset,'status')).device;
    assert.equal(pretrip.owner_location.point,null,'the pickup request does not start owner sharing');
    assert.equal(pretrip.location_state,'off','one-time pickup GPS does not enable receiver sharing');
    assert.ok(pretrip.owner_location.pickup_request?.pickup_ref);
    await main.locator('#phone-selector').click();
    await main.locator('[data-focus="'+firstId+'"] small').filter({hasText:'Pickup requested'}).waitFor();
    await main.locator('#phone-selector').click();
    await acceptPickup.click();
    await phone.locator('#phone-owner-destination-legend').filter({hasText:'Pickup pin'}).waitFor();
    const acceptedPickup=(await phoneAPI(handset,'status')).device.owner_location;
    assert.equal(acceptedPickup.pickup_request,null);
    assert.equal(acceptedPickup.trip.current.destination.latitude,pretrip.owner_location.pickup_request.latitude);
    assert.equal(acceptedPickup.trip.current.destination.longitude,pretrip.owner_location.pickup_request.longitude);
    assert.equal(acceptedPickup.trip.current.state,'on_my_way');
    const call=main.locator('.phone-trip-call');
    assert.equal(await call.count(),0,'trips hide the call icon when calling is unavailable');
    await main.evaluate(()=>{
      window.VP3PhoneWorkspaceV1={openConnectedPhone(device,button){
        window.testTripCall={id:device.id,label:button.getAttribute('aria-label')};return true;
      }};
    });
    let callEnabled=true;
    const callStateRoute=/\/api\/phone-tracking-v1\.php\?action=state$/;
    await main.route(callStateRoute,async route=>{
      const response=await route.fetch(),data=await response.json();
      const receiver=data.devices.find(device=>device.id===firstId);
      receiver.communication={call_permission_saved:callEnabled,profile_id:'a'.repeat(32),revision:1,phone_revision:1};
      receiver.agent_chat={agent_id:0,conversation_id:123};
      await route.fulfill({response,json:data});
    });
    await call.waitFor();
    await call.click();
    assert.deepEqual(await main.evaluate(()=>window.testTripCall),{id:firstId,label:'Call phone'},'the trip icon opens the existing calling workspace for the paired phone');
    callEnabled=false;
    await call.waitFor({state:'detached'});
    await main.unroute(callStateRoute);
    pushFixture('dispatch');
    await main.getByRole('button',{name:'I’m here',exact:true}).click();
    await phone.locator('#phone-owner-trip-here').filter({hasText:/^I’m here · .+/}).waitFor();
    assert.match(await phone.locator('#phone-owner-trip-state').textContent(),/^On my way/,'the manual alert does not replace the automatic state');
    const herePush=pushFixture('dispatch').payloads;
    assert.equal(herePush.length,1,'manual presence dispatches one phone alert');
    const opened=phone.waitForResponse(response=>response.request().method()==='POST'&&new URL(response.url()).pathname==='/api/phone-location-v1.php'
      &&response.request().postDataJSON()?.action==='push_resolve');
    await phone.goto('/phone-location.php?push_event='+herePush[0].event_ref);
    assert.deepEqual((await (await opened).json()).target,{tab:'location'});
    await phone.locator('#phone-owner-trip-here').filter({hasText:/^I’m here · .+/}).waitFor();
    const hereHistory=(await phoneAPI(handset,'status')).device.push.delivery.history.items;
    assert.ok(hereHistory.some(item=>item.kind==='owner_trip_here'&&item.stage==='opened'));
    await phone.getByRole('button',{name:'Coming out',exact:true}).click();
    await phone.locator('#phone-owner-trip-reply-status').filter({hasText:'Coming out sent'}).waitFor();
    await main.locator('.phone-trip-card-coming-out').filter({hasText:'Coming out'}).waitFor();
    assert.match(await phone.locator('#phone-owner-trip-state').textContent(),/^On my way/);
    await main.getByRole('button',{name:'End trip',exact:true}).click();
    await phone.locator('#phone-owner-trip-state').filter({hasText:/^Trip ended/}).waitFor();
    for(const page of [main,phone]){
      const history=page.locator('#phone-trip-history');
      await history.getByText('Trip history',{exact:true}).click();
      const pickups=history.locator('details').filter({has:page.locator('summary').filter({hasText:/^Pickup pin/})});
      await pickups.first().waitFor();
      const reply=pickups.filter({has:page.getByText('Coming out',{exact:true})});
      await reply.locator('summary').click();
      await reply.getByText('I’m here',{exact:true}).waitFor();
      await reply.getByText('Coming out',{exact:true}).waitFor();
    }
    assert.deepEqual((await phoneAPI(second,'trip_history')).trip_history.items,[]);
  }
  assert.deepEqual(errors,[]);
  console.log(tripMode?'PASS Real trip HTTP/browser: closed-companion ETA alerts, trip controls, pickup, I’m here, Coming out, scoped history and permission-gated calling.':'PASS Real owner/phone HTTP, live map movement, owner arrival at the sharing receiver, scoped receipt, sensor independence, stop and page-close cleanup.');
}finally{if(browser)await browser.close();if(server)server.kill();if(router)router.close();rmSync(temp,{recursive:true,force:true});}
