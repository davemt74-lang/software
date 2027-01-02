import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync,spawn} from 'node:child_process';
import {createServer} from 'node:http';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

import {exerciseRouteErrands} from './fixtures/route-errands-browser-v1.mjs';
import {exercisePlaceLists} from './fixtures/place-lists-browser-v1.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const php=process.env.VP3_PHP_BINARY||'php',repo=fileURLToPath(new URL('..',import.meta.url));
const temp=mkdtempSync(path.join(tmpdir(),'vp3-on-the-way-')),site=path.join(temp,'web'),sessions=path.join(temp,'sessions');
const calls=[],errors=[];
const place=(id,name,lon,extra={})=>({type:'node',id,lat:33.45,lon,tags:{name,amenity:'restaurant',...extra}});
let app,browser;
const stopDurations=new Map();
const provider=createServer(async (req,res)=>{
  const target=new URL(req.url,'http://localhost');
  const resources=target.pathname.split('/');
  calls.push({path:target.pathname,headers:req.headers});
  let data;
  if(target.pathname==='/interpreter'){
    let body='';
    for await(const part of req)body+=part;
    calls.at(-1).query=new URLSearchParams(body).get('data');
    data={elements:[place(1,'Northside Tacos',-112.095,{opening_hours:'24/7',phone:'+1 (602) 555-0137',cuisine:'mexican'}),place(2,'Public Diner',-112.08,{phone:'+16025550138#9'}),
      place(3,'Long Detour Grill',-112.07),place(4,'Already Passed',-112.20),place(5,'Private Kitchen',-112.09,{access:'private'}),
      {type:'way',id:6,center:{lat:33.45,lon:-112.09501},tags:{name:'Northside Tacos',amenity:'restaurant'}},
      place(7,'Mile Marker Coffee',-112.04,{amenity:'cafe'}),place(8,'Too Soon Coffee',-112.038,{amenity:'cafe'}),
      place(9,'Long Coffee Detour',-112.03,{amenity:'cafe'}),place(10,'Mesa Fuel',-112.09,{amenity:'fuel'}),
      place(11,'',-112.089,{amenity:'toilets'}),place(12,'Members Only',-112.088,{amenity:'toilets',access:'customers'}),
      place(13,'Desert Fuel',-112.083,{amenity:'fuel'})]};
  }else if(target.pathname.startsWith('/route/v1/driving/')){
    const points=resources.at(-1).split(';').map(c=>c.split(',').map(Number));
    const [origin,dest]=points;
    data={code:'Ok',routes:[{duration:points.length>3?1380:points.length===3?(stopDurations.get(points[1][0])??1140):960,
      geometry:{type:'LineString',coordinates:points.length>=3?points:[origin,[-112.105,33.453],dest]}}]};
  }else if(target.pathname.startsWith('/table/v1/driving/')){
    const points=resources.at(-1).split(';').map(c=>Number(c.split(',')[0]));
    const last=points.indexOf(-111.98);
    const custom=new Map([[-112.04,[700,400]],[-112.038,[550,400]],[-112.03,[900,400]],[-112.09,[500,500]],[-112.089,[480,480]],[-112.083,[540,480]]]);
    const duration=(from,to)=>{
      if(from===to)return 0;
      if(!from){
        if(to===last)return 920;
        return custom.get(points[to])?.[0]??(Math.abs(points[to]+112.095)<0.00005?410:500);
      }
      if(to===last)return custom.get(points[from])?.[1]??(Math.abs(points[from]+112.07)<0.00005?850:600);
      return 600;
    };
    data={code:'Ok',durations:points.map((_,i)=>points.map((_,j)=>duration(i,j)))};
  }else{
    res.writeHead(404).end();return;
  }
  res.writeHead(200,{'Content-Type':'application/json'}).end(JSON.stringify(data));
});

try{
  const [owner,other]=preparePhoneSite(repo,site,sessions,php),port=await localPort(),baseURL='http://127.0.0.1:'+port;
  await new Promise(resolve=>provider.listen(0,'127.0.0.1',resolve));
  const upstream='http://127.0.0.1:'+provider.address().port;
  const db=(command,...params)=>execFileSync(php,['-r',command,path.join(temp,'data.sqlite'),...params],{encoding:'utf8'});
  db(`$pdo=new PDO('sqlite:'.$argv[1]);$pdo->exec('CREATE TABLE notifications (
    id INTEGER PRIMARY KEY,user_id INTEGER,type TEXT,title TEXT,body TEXT,target_url TEXT,source_type TEXT,source_id INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,is_read INTEGER DEFAULT 0
  )');`);
  app=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S','127.0.0.1:'+port,'-t',site],
    {env:{...process.env,VP3_PHONE_ROUTE_OSRM_URL:upstream,VP3_PHONE_DRIVE_OVERPASS_URL:upstream+'/interpreter'},stdio:['ignore','ignore','pipe']});
  app.stderr.on('data',data=>{if(/Fatal error|Uncaught|Parse error/.test(String(data)))errors.push(String(data));});
  for(let i=0;i<50;i++){try{if((await fetch(baseURL+'/health.txt')).ok)break;}catch{}await new Promise(r=>setTimeout(r,100));}
  browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const origin={latitude:33.45,longitude:-112.16,accuracy:6};
  const desktop=await browser.newContext({baseURL,permissions:['geolocation','clipboard-read','clipboard-write'],geolocation:origin});
  await desktop.addInitScript(()=>{
    const gps=navigator.geolocation,getPosition=gps.getCurrentPosition.bind(gps);
    // Chromium's emulated position otherwise keeps the timestamp from setGeolocation.
    gps.getCurrentPosition=(success,failure,options)=>getPosition(position=>success({coords:position.coords,timestamp:Date.now()}),failure,options);
    window.SpeechRecognition ||= class {};
    window.SpeechSynthesisUtterance=class {constructor(text){this.text=text;}};
    window.stopReviewSpeech=[];
    let utterance=null;
    Object.defineProperty(window,'speechSynthesis',{value:{get speaking(){return Boolean(utterance);},pending:false,
      cancel(){utterance=null;},speak(item){
        utterance=item;window.stopReviewSpeech.push(item.text);
        queueMicrotask(()=>{if(utterance!==item)return;utterance=null;item.onend?.();});
      }}});
    window.VP3TaskDictationV1={capture({onText,onEnd,current}){
      let active=true;
      const give=value=>{
        if(!active)return;active=false;window.replyToStopReview=null;
        if(window.speechSynthesis.speaking)throw Error('Capture opened before speech completed.');
        if(current())onText(value,true);onEnd();
      };
      if(window.stopSearchSpeech){const query=window.stopSearchSpeech;window.stopSearchSpeech=null;queueMicrotask(()=>give(query));}
      else window.replyToStopReview=give;
      return {get active(){return active;},cancel(){if(active){active=false;window.replyToStopReview=null;onEnd();}}};
    }};
  });
  const handset=await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true,hasTouch:true});
  const unrelated=await browser.newContext({baseURL});
  await desktop.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  async function ownerAPI(action,values={},identity=owner){
    return desktop.request.post('/api/phone-tracking-v1.php',{headers:{'X-VP3-Working-Attention':identity.binding},
      data:{action,csrf_token:identity.csrf,request_id:randomUUID(),...values}});
  }
  async function phoneAPI(context,action,values={}){
    return context.request.post('/api/phone-location-v1.php',{headers:{'X-VP3-Phone':'1'},data:{action,...values}});
  }
  async function data(response){const json=await response.json();assert.equal(json.ok,true,JSON.stringify(json));return json;}
  async function pair(context,name){
    const {invite}=await data(await ownerAPI('invite'));
    const {device}=await data(await phoneAPI(context,'claim',{invite,name}));
    return (await data(await ownerAPI('approve',{device_id:device.id,generation:device.generation,role:'guest',allow_location:true}))).device;
  }
  const device=await pair(handset,'Trip companion');
  await pair(unrelated,'Different phone');
  const destination=await data(await ownerAPI('save_destination',{name:'East Market',latitude:33.45,longitude:-111.98,favorite:false}));
  assert.ok(destination.place?.id);
  const main=await desktop.newPage(),phone=await handset.newPage();
  for(const page of [main,phone]){
    page.setDefaultTimeout(15000);
    page.on('pageerror',error=>errors.push(error.message));
  }
  await main.goto('/phone-tracking.php');
  await phone.goto('/phone-location.php');
  await openPhoneApp(phone,'location');
  await main.locator('#phone-selector').click();
  await main.locator('[data-focus="'+device.id+'"]').click();
  await main.locator('#phone-section-trips').click();
  await main.getByLabel('Trip destination').selectOption({label:'East Market'});
  await main.getByRole('button',{name:'On my way',exact:true}).click();
  const ownerPanel=main.locator('#phone-drive-discovery'),phonePanel=phone.locator('#phone-drive-discovery');
  await ownerPanel.getByRole('button',{name:'Turn on discovery'}).waitFor();
  assert.equal(calls.length,0,'map research stays off until the owner opts in');
  assert.equal(await phonePanel.isVisible(),false);
  const first=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  const keys={device_id:device.id,trip_ref:first.trip.current.trip_ref};
  assert.equal((await phoneAPI(handset,'drive_discovery_set',{...keys,enabled:true})).status(),422,'the holder cannot start discovery');
  const otherContext=await browser.newContext({baseURL});
  await otherContext.addCookies([{name:'PHPSESSID',value:other.session,url:baseURL}]);
  const otherResponse=await otherContext.request.post('/api/phone-tracking-v1.php',{headers:{'X-VP3-Working-Attention':other.binding},
    data:{action:'drive_discovery_scan',csrf_token:other.csrf,request_id:randomUUID(),...keys}});
  assert.equal(otherResponse.status(),404);
  await ownerPanel.getByRole('button',{name:'Turn on discovery'}).click();
  await ownerPanel.getByText('I found 2 places to eat ahead.').waitFor();
  await phonePanel.getByText('I found 2 places to eat ahead.').waitFor();
  const road=phone.locator('.phone-trip-road-route');
  await road.waitFor({state:'attached'});
  assert.ok(await road.evaluate(path=>path.getTotalLength()>0&&!path.hasAttribute('stroke-dasharray')),'a solid road route is drawn');
  await phone.locator('#phone-owner-road-legend').waitFor();
  await phonePanel.getByRole('button',{name:'Find dinner'}).click();
  assert.equal(await phonePanel.locator('li').count(),2);
  await phonePanel.getByText('Northside Tacos',{exact:true}).waitFor();
  assert.match(await phonePanel.locator('li').filter({hasText:'Northside Tacos'}).innerText(),/Listed as open 24 hours/);
  assert.match(await phonePanel.locator('li').filter({hasText:'Public Diner'}).innerText(),/Hours unverified/);
  assert.equal(await phonePanel.getByText('Long Detour Grill',{exact:true}).count(),0);
  assert.match(await phonePanel.getByRole('link',{name:'Directions to Public Diner'}).getAttribute('href'),/33\.45%2C-112\.08/);
  const nativeCall=phonePanel.getByRole('link',{name:'Call Northside Tacos'});
  assert.equal(await nativeCall.getAttribute('href'),'tel:+16025550137','the companion opens the system dialer with the exact listed number');
  assert.equal(await phonePanel.getByRole('link',{name:'Call Public Diner'}).count(),0,'a noncallable listing still has directions');
  await phone.evaluate(()=>{
    window.nativeCallEvents=[];
    document.addEventListener('click',event=>{
      if(!event.target.closest('.phone-drive-call'))return;
      window.nativeCallEvents.push({trusted:event.isTrusted,canceled:event.defaultPrevented});
      event.preventDefault(); // Inspect the handoff without launching any external software.
    });
  });
  await nativeCall.evaluate(link=>link.click());
  await nativeCall.click();
  assert.deepEqual(await phone.evaluate(()=>window.nativeCallEvents),[{trusted:false,canceled:true},{trusted:true,canceled:false}]);
  await main.evaluate(()=>{
    window.placeDialDraft=null;
    window.VP3PhoneWorkspaceV1={openPlaceDialer(number,name,source){window.placeDialDraft={number,name,source:source.textContent};return true;}};
  });
  await ownerPanel.getByRole('button',{name:'Find dinner'}).click();
  const ownerCall=ownerPanel.getByRole('link',{name:'Call Northside Tacos'});
  await ownerCall.evaluate(link=>link.click());
  assert.equal(await main.evaluate(()=>window.placeDialDraft),null,'synthetic card clicks do not open the owner dialer');
  await ownerCall.click();
  assert.deepEqual(await main.evaluate(()=>window.placeDialDraft),{number:'+16025550137',name:'Northside Tacos',source:'Call restaurant'});
  await main.locator('#phone-section-location').click();
  const memoryPanel=main.locator('#phone-location-memory');
  await memoryPanel.getByText('Location memory',{exact:true}).click();
  await memoryPanel.getByText('Private to your account.',{exact:true}).waitFor();
  assert.equal(await memoryPanel.getByRole('heading',{name:'Confirmed visits'}).count(),0,'using the dialer does not confirm a stop');
  await main.locator('#phone-section-trips').click();
  assert.equal(await phonePanel.getByRole('button',{name:/Save this stop|More like this|We stopped here/}).count(),0,'companion cards have no owner memory controls');
  assert.equal((await phoneAPI(handset,'location_memory_write',{choice:'save',...keys,stop_id:'node:1'})).status(),422);
  const restaurant=ownerPanel.locator('li').filter({hasText:'Northside Tacos'});
  const save=restaurant.getByRole('button',{name:/Save this stop/});
  await save.evaluate(el=>el.click());
  assert.equal(await memoryPanel.getByRole('heading',{name:'Saved stops'}).count(),0,'synthetic clicks cannot teach memory');
  await save.click();
  await restaurant.getByText('Stop saved.',{exact:true}).waitFor();
  await restaurant.getByRole('button',{name:/More like this/}).click();
  await restaurant.getByText('Preference saved for future suggestions.',{exact:true}).waitFor();
  await main.locator('#phone-section-location').click();
  assert.equal(await memoryPanel.getByRole('heading',{name:'Confirmed visits'}).count(),0);
  await memoryPanel.getByRole('heading',{name:'Preferences'}).waitFor();
  await main.locator('#phone-section-trips').click();
  const mapCalls=calls.filter(call=>call.path==='/interpreter');
  assert.equal(mapCalls.length,1,'an active window triggers one map scan');
  assert.doesNotMatch(mapCalls[0].query,/-112\.1600/,'map search receives the ahead window, away from the live origin');
  assert.ok(calls.every(call=>!call.headers.cookie),'provider requests carry no phone or owner credential');
  assert.equal((await data(await phoneAPI(unrelated,'status'))).device.owner_location.trip.current,null);
  assert.equal((await data(await ownerAPI('drive_discovery_scan',keys))).refreshed,false,'retries respect the scan lease');
  const notices=JSON.parse(db(`$pdo=new PDO('sqlite:'.$argv[1]);
    echo json_encode($pdo->query("SELECT user_id,title,target_url FROM notifications WHERE type='phone_drive_discovery'")->fetchAll(PDO::FETCH_ASSOC));`));
  assert.equal(notices.length,1);
  assert.equal(notices[0].user_id,1);
  assert.equal(notices[0].title,'Find dinner on the way?');
  assert.ok(notices[0].target_url.endsWith('#phone-drive-discovery'));

  const shareRoute=main.getByRole('button',{name:'Share route and ETA',exact:true});
  const stopRoute=main.getByRole('button',{name:'Stop sharing route and ETA',exact:true});
  assert.equal(first.trip.current.route_sharing.enabled,false,'the route starts disabled when the owner leaves its checkbox off');
  await shareRoute.evaluate(button=>button.click());
  assert.equal((await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current.route_sharing.enabled,false,
    'synthetic clicks cannot enable route sharing');
  await shareRoute.click();
  await stopRoute.waitFor();
  await phone.locator('#phone-owner-route-value').filter({hasText:/\d+ min/}).waitFor();
  await stopRoute.click();
  await shareRoute.waitFor();
  await phone.locator('#phone-owner-route').waitFor({state:'hidden'});
  await road.waitFor({state:'detached'});
  await desktop.setGeolocation({...origin,latitude:33.45012});
  await phone.locator('#phone-owner-details').filter({hasText:'33.45012'}).waitFor();
  const afterRoute=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  assert.equal(afterRoute.point.share_ref,first.point.share_ref,'the same GPS share stays active');
  assert.equal(afterRoute.trip.current.route_eta,undefined);
  assert.equal(afterRoute.trip.current.drive.path,undefined,'the discovery projection cannot expose a stopped route');
  assert.equal(afterRoute.trip.current.drive.stops.length,2,'On the Way discoveries remain accessible');

  await ownerPanel.getByRole('button',{name:'Turn off discovery'}).click();
  await phonePanel.waitFor({state:'hidden'});
  assert.equal(await phonePanel.locator('.phone-drive-call').count(),0);
  await phone.locator('.phone-trip-road-route').waitFor({state:'detached'});
  await main.locator('#phone-section-location').click();
  await memoryPanel.getByRole('button',{name:'We stopped here',exact:true}).click();
  await memoryPanel.getByRole('heading',{name:'Confirmed visits'}).waitFor();
  await main.locator('#phone-section-trips').click();
  await main.getByRole('button',{name:'End trip',exact:true}).click();
  await ownerPanel.waitFor({state:'hidden'});
  const history=main.locator('#phone-trip-history');
  await history.getByText('Trip history',{exact:true}).click();
  await history.getByText(/East Market · /).click();
  await history.getByRole('button',{name:'Remember this trip',exact:true}).click();
  await history.getByText('Saved to your private Location memory.',{exact:true}).waitFor();
  await main.locator('#phone-section-location').click();
  await memoryPanel.getByRole('heading',{name:'Remembered trips'}).waitFor();
  await memoryPanel.getByRole('button',{name:/Forget confirmed visits entry/}).click();
  await memoryPanel.getByText('Memory removed.',{exact:true}).waitFor();
  assert.equal(await memoryPanel.getByRole('heading',{name:'Confirmed visits'}).count(),0);
  await memoryPanel.getByRole('heading',{name:'Saved stops'}).waitFor();

  const favorite=(await data(await ownerAPI('save_destination',{name:'Coffee stop',latitude:33.451,longitude:-112.055,favorite:true}))).place;
  const favoriteFuel=await data(await ownerAPI('save_destination',{name:'Market Fuel',latitude:33.45,longitude:-112.06,favorite:true}));
  await main.reload();
  await main.locator('#phone-selector').click();
  await main.locator('[data-focus="'+device.id+'"]').click();
  await main.locator('#phone-section-trips').click();
  await main.getByLabel('Trip destination').selectOption({label:'East Market'});
  await main.getByRole('checkbox',{name:'Share live route and driving ETA'}).check();
  await desktop.setGeolocation({...origin,latitude:33.4501});
  await main.getByRole('button',{name:'On my way',exact:true}).click();
  await ownerPanel.getByRole('button',{name:'Turn on discovery'}).click();
  await ownerPanel.getByRole('button',{name:'Find dinner'}).click();
  const stopPanel=main.getByRole('region',{name:'Optional trip stop'});
  const suggestions=stopPanel.locator('#phone-trip-stop-suggestion');
  const suggestionNotices=()=>JSON.parse(db(`$pdo=new PDO('sqlite:'.$argv[1]);echo json_encode($pdo->query("SELECT * FROM notifications WHERE source_type='phone_trip_stop_suggestion'")->fetchAll(PDO::FETCH_ASSOC));`));
  await phonePanel.getByRole('button',{name:'Find dinner'}).click();
  const suggestTacos=phonePanel.getByRole('button',{name:'Suggest stop · Northside Tacos'});
  const tacoInput=phone.waitForRequest(request=>request.method()==='POST'&&request.url().endsWith('/api/phone-location-v1.php')
    &&request.postDataJSON().action==='trip_stop_suggest');
  await suggestTacos.click();
  const tacoSuggestion=(await tacoInput).postDataJSON();
  delete tacoSuggestion.action;
  await phonePanel.getByText('Suggested Northside Tacos · Waiting for the owner',{exact:true}).waitFor();
  await suggestions.getByText(/Northside Tacos · \+ 3 min · Estimated arrival/).waitFor();
  let active=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  const stoppedRef=active.trip.current.trip_ref;
  const tacoPreview=active.trip.current.stop_plan.suggestion.preview.ref;
  assert.equal(active.trip.current.stop_plan.stop,null,'a suggestion cannot change the route');
  assert.equal((await phoneAPI(unrelated,'trip_stop_suggest',tacoSuggestion)).status(),409,'a different paired phone cannot suggest for this trip');
  assert.equal((await phoneAPI(handset,'trip_stop_suggest',{...tacoSuggestion,latitude:33.45})).status(),422,'the paired phone cannot supply its own coordinates');
  assert.equal((await data(await phoneAPI(handset,'trip_stop_suggest',tacoSuggestion))).duplicate,true);
  const stopNotices=suggestionNotices();
  assert.equal(stopNotices.length,1,'an exact resend creates one owner notification');
  assert.equal(Number(stopNotices[0].user_id),1);
  assert.match(stopNotices[0].body,/Northside Tacos · \+ 3 min detour · Estimated arrival in 19 min/);
  assert.match(stopNotices[0].target_url,new RegExp('device_id='+device.id+'#phone-trip-stop$'));
  const reviewContext=await browser.newContext({baseURL});
  await reviewContext.addCookies([{name:'PHPSESSID',value:owner.session,url:baseURL}]);
  const review=await reviewContext.newPage();
  await review.goto(stopNotices[0].target_url);
  await review.getByText('Suggested by this phone',{exact:true}).waitFor();
  await reviewContext.close();
  await suggestions.getByRole('button',{name:'Dismiss',exact:true}).click();
  await suggestions.waitFor({state:'hidden'});
  const stale=await ownerAPI('owner_trip_stop_set',{device_id:device.id,trip_ref:stoppedRef,
    stop_revision:tacoSuggestion.stop_revision,destination_revision:tacoSuggestion.destination_revision,preview_ref:tacoPreview});
  assert.equal(stale.status(),409,'a dismissed suggestion cannot be approved from an old page');
  assert.equal((await data(await phoneAPI(handset,'trip_stop_suggest',tacoSuggestion))).duplicate,true);
  assert.equal(suggestionNotices().length,1);
  const previewStop=ownerPanel.getByRole('button',{name:'Preview stop · Northside Tacos'});
  await desktop.setGeolocation({...origin,latitude:33.4502});
  await previewStop.click();
  await stopPanel.getByText(/Northside Tacos · \+ 3 min · Estimated arrival/).waitFor();
  active=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  assert.equal(active.trip.current.stop_plan.stop,null,'a preview never shares a stop');
  await stopPanel.getByRole('button',{name:'Add stop',exact:true}).click();
  await phone.locator('#phone-owner-trip-stop').filter({hasText:'Northside Tacos'}).waitFor();
  await phone.locator('.phone-trip-stop-position').waitFor({state:'attached'});
  assert.equal(await phone.locator('.phone-trip-destination-position').count(),1);
  assert.match(await phone.getByRole('link',{name:'Directions via stop'}).getAttribute('href'),/waypoints=33\.45%2C-112\.095/);
  const routeKey={trip_ref:stoppedRef};
  const allowRefresh=()=>db(`$pdo=new PDO('sqlite:'.$argv[1]);$pdo->exec("UPDATE vp3_phone_trip_routes_v1 SET retry_epoch=0 WHERE attempt_ref IS NULL");`);
  allowRefresh();
  await desktop.setGeolocation({...origin,latitude:33.4503});
  await data(await phoneAPI(handset,'trip_eta',routeKey));
  await phone.locator('#phone-owner-route-value').filter({hasText:/1[89] min/}).waitFor();
  active=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  assert.equal(active.trip.current.destination.name,'East Market');
  assert.ok(active.trip.current.route_eta.path.some(([lat,lon])=>lat===33.45&&lon===-112.095));
  assert.equal(active.trip.current.drive.state,'stop_planned');
  assert.equal((await data(await phoneAPI(unrelated,'status'))).device.owner_location.trip.current,null);
  await desktop.setGeolocation({latitude:33.45,longitude:-112.095,accuracy:6});
  await stopPanel.getByRole('button',{name:'Continue to destination'}).waitFor();
  assert.match(await phone.locator('#phone-owner-trip-state').textContent(),/^On my way/);
  await stopPanel.getByRole('button',{name:'Continue to destination'}).click();
  await phone.locator('.phone-trip-stop-position').waitFor({state:'detached'});
  await stopPanel.getByLabel('Favorite destination for the stop').selectOption(favorite.id);
  await stopPanel.getByRole('button',{name:'Preview favorite stop'}).click();
  await stopPanel.getByText(/Coffee stop · \+ 3 min/).waitFor();
  await stopPanel.getByRole('button',{name:'Add stop',exact:true}).click();
  await phone.locator('#phone-owner-trip-stop').filter({hasText:'Coffee stop'}).waitFor();
  await stopPanel.getByRole('button',{name:'Skip stop',exact:true}).click();
  await phone.locator('#phone-owner-trip-stop').waitFor({state:'hidden'});
  active=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  assert.equal(active.trip.current.stop_plan.stop,null);
  assert.equal(active.trip.current.trip_ref,stoppedRef);

  const favoriteInput={trip_ref:stoppedRef,stop_revision:active.trip.current.stop_plan.revision,
    destination_revision:active.trip.current.plan.destination_revision,source_kind:'favorite',source_id:favorite.id,request_id:randomUUID()};
  db(`$pdo=new PDO('sqlite:'.$argv[1]);$pdo->exec('UPDATE vp3_phone_trip_stops_v1 SET suggestion_retry=0');`);
  assert.equal((await phoneAPI(handset,'trip_stop_suggest',favoriteInput)).status(),409,'private favorites cannot be suggested by ID');
  await stopPanel.getByLabel('Favorite destination for the stop').selectOption(favorite.id);
  await stopPanel.getByRole('button',{name:'Share selected favorite with this phone'}).click();
  await phonePanel.getByRole('button',{name:'Suggest favorite · Coffee stop'}).click();
  await suggestions.getByText(/Coffee stop · \+ 3 min · Estimated arrival/).waitFor();
  active=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  assert.deepEqual(active.trip.current.stop_plan.shared_favorite,{id:favorite.id,name:favorite.name},'only the chosen favorite name and reference are shared');
  const savedPreview=active.trip.current.stop_plan.suggestion.preview.ref;
  db(`$pdo=new PDO('sqlite:'.$argv[1]);$pdo->exec("UPDATE vp3_phone_trip_stops_v1 SET preview_retry=0,suggestion_json=json_set(suggestion_json,'$.review.expires_epoch',0)");`);
  await suggestions.getByRole('button',{name:'Refresh estimate'}).click();
  await suggestions.getByRole('button',{name:'Add stop',exact:true}).waitFor();
  assert.equal((await ownerAPI('owner_trip_stop_set',{device_id:device.id,trip_ref:stoppedRef,
    stop_revision:favoriteInput.stop_revision,destination_revision:favoriteInput.destination_revision,preview_ref:savedPreview})).status(),409,
    'the owner can only accept the displayed, current review');
  await suggestions.getByRole('button',{name:'Add stop',exact:true}).click();
  assert.equal(suggestionNotices().length,2,'refreshing and accepting a suggestion does not notify again');
  await phone.locator('#phone-owner-trip-stop').filter({hasText:'Next stop · Coffee stop'}).waitFor();
  await desktop.setGeolocation({latitude:favorite.latitude,longitude:favorite.longitude,accuracy:6});
  await stopPanel.getByText('At Coffee stop',{exact:true}).waitFor({timeout:40000});
  await phone.locator('#phone-owner-trip-stop').filter({hasText:'At Coffee stop'}).waitFor();
  await phone.locator('#phone-owner-route-value').filter({hasText:'At stop'}).waitFor();
  await road.waitFor({state:'detached'});
  assert.equal(await phone.locator('.phone-trip-stop-position').count(),1);
  assert.equal(await phone.locator('.phone-trip-destination-position').count(),1);
  assert.equal(await stopPanel.getByRole('button',{name:'Continue to destination'}).count(),1);
  active=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  assert.equal(active.trip.current.route_sharing.eta_alerts.enabled,false);
  assert.equal(active.trip.current.route_eta.retry_epoch,undefined,'parked companion has no route request to refresh');

  await phone.close();
  allowRefresh();
  await desktop.setGeolocation({latitude:favorite.latitude,longitude:favorite.longitude+0.003,accuracy:6});
  await main.waitForResponse(response=>{
    if(!response.url().endsWith('/api/phone-tracking-v1.php')||response.request().method()!=='POST')return false;
    const update=response.request().postDataJSON();
    return update.action==='owner_location_fix'&&update.longitude===favorite.longitude+0.003&&response.ok();
  });
  const away=await data(await phoneAPI(handset,'status'));
  assert.equal(away.device.owner_location.trip.current.stop_plan.at_stop,true,'one away fix cannot clear a stop');
  const directRefresh=main.waitForResponse(async response=>{
    if(!response.url().endsWith('/api/phone-tracking-v1.php')||response.request().method()!=='POST')return false;
    return response.request().postDataJSON().action==='owner_trip_eta_refresh'&&response.ok()&&(await response.json()).refreshed;
  },{timeout:40000});
  await desktop.setGeolocation({latitude:favorite.latitude,longitude:favorite.longitude+0.005,accuracy:6});
  await directRefresh;
  active=(await data(await phoneAPI(handset,'status'))).device.owner_location;
  assert.equal(active.trip.current.stop_plan.stop,null);
  assert.equal(active.trip.current.trip_ref,stoppedRef);
  assert.equal(active.trip.current.route_eta.status,'estimated');
  assert.equal(active.trip.current.route_eta.departure_refresh_epoch,undefined,'accepted direct route ends departure refresh eligibility');
  assert.equal(active.trip.current.route_eta.path.at(-1)[1],-111.98);
  const returned=await handset.newPage();
  returned.on('pageerror',error=>errors.push(error.message));
  await returned.goto('/phone-location.php');
  await openPhoneApp(returned,'location');
  await returned.getByRole('link',{name:'Directions to destination',exact:true}).waitFor();
  await returned.locator('.phone-trip-road-route').waitFor({state:'attached'});
  assert.equal(await returned.locator('.phone-trip-stop-position').count(),0);
  await main.getByRole('button',{name:'End trip',exact:true}).click();
  await ownerPanel.waitFor({state:'hidden'});

  // Enable a trip with no fixed destination and establish motion from accepted fixes.
  const epoch=Math.floor(Date.now()/1000);
  const free=await data(await ownerAPI('owner_trip_start',{device_id:device.id,generation:device.generation,
    duration_minutes:15,...origin,fix_at:epoch-4}));
  const trip=free.owner_location.trip.current;
  const freeKeys={device_id:device.id,trip_ref:trip.trip_ref};
  const enabled=await data(await ownerAPI('drive_discovery_set',{...freeKeys,enabled:true}));
  assert.equal(enabled.owner_location.trip.current.drive.state,'waiting_direction');
  assert.equal((await data(await ownerAPI('drive_discovery_scan',freeKeys))).refreshed,false);
  await data(await ownerAPI('owner_location_fix',{device_id:device.id,share_ref:trip.share_ref,
    ...origin,longitude:-112.1593,fix_at:epoch+1}));
  assert.equal((await data(await ownerAPI('drive_discovery_scan',freeKeys))).refreshed,true);
  const fallback=(await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current.drive;
  assert.equal(fallback.mode,'direction');
  assert.equal(fallback.path,undefined,'a direction estimate does not draw a planned road route');
  assert.ok(fallback.stops.every(stop=>stop.detour_seconds===null),'no route means detour time stays unavailable');
  await data(await ownerAPI('owner_trip_pause',{device_id:device.id,share_ref:trip.share_ref}));
  assert.equal((await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current.drive.state,'waiting_location');
  assert.equal((await data(await ownerAPI('drive_discovery_scan',freeKeys))).refreshed,false);

  await data(await ownerAPI('owner_trip_end',{device_id:device.id,share_ref:trip.share_ref}));
  await desktop.setGeolocation(origin);
  await main.locator('#phone-section-trips').click();
  await main.getByLabel('Trip destination').selectOption({label:'East Market'});
  await main.getByRole('checkbox',{name:'Share live route and driving ETA'}).check();
  await main.getByRole('button',{name:'On my way',exact:true}).click();
  await ownerPanel.getByRole('button',{name:'Turn on discovery'}).click();
  const searchContext=(await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current;
  const searchFields={device_id:device.id,trip_ref:searchContext.trip_ref,destination_revision:searchContext.plan.destination_revision,
    category:'coffee',min_minutes:10,max_minutes:20,detour_minutes:5};
  assert.equal((await ownerAPI('drive_discovery_search',{...searchFields,category:'fuel|restaurant'})).status(),422);
  assert.equal((await ownerAPI('drive_discovery_search',{...searchFields,min_minutes:20,max_minutes:10})).status(),422);
  assert.equal((await phoneAPI(handset,'drive_discovery_search',searchFields)).status(),422);
  await main.evaluate(()=>{window.stopSearchSpeech='Find coffee ten to twenty minutes ahead, with no more than a five-minute detour.';});
  const spoken=main.waitForRequest(req=>req.method()==='POST'&&req.url().endsWith('/api/phone-tracking-v1.php')&&req.postDataJSON().action==='drive_discovery_search');
  await ownerPanel.getByRole('button',{name:'Say a stop search'}).click();
  const spokenFields=(await spoken).postDataJSON();
  for(const [key,value] of Object.entries(searchFields))assert.equal(spokenFields[key],value,key);
  try{await ownerPanel.getByText('Mile Marker Coffee',{exact:true}).waitFor({timeout:30000});}
  catch(error){
    const current=(await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current;
    throw new Error(JSON.stringify({status:await ownerPanel.innerText(),drive:current?.drive,providers:calls.slice(-8).map(call=>call.path)}),{cause:error});
  }
  const coffeeCard=ownerPanel.locator('li').filter({hasText:'Mile Marker Coffee'});
  assert.match(await coffeeCard.innerText(),/\b12 min away · \+ 3 min detour · Destination ETA /);
  assert.equal(await ownerPanel.locator('li').count(),1,'category, lead and detour are enforced against routed travel times');
  const custom=(await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current.drive;
  assert.deepEqual(custom.search,{category:'coffee',min_minutes:10,max_minutes:20,detour_minutes:5});
  assert.deepEqual(custom.stops.map(stop=>stop.name),['Mile Marker Coffee']);
  assert.ok(calls.some(call=>call.query?.includes('["amenity"~"^(cafe)$"]')));
  const returnedPanel=returned.locator('#phone-drive-discovery');
  await returnedPanel.getByRole('button',{name:'Show stops',exact:true}).click();
  await returnedPanel.getByRole('button',{name:'Suggest stop · Mile Marker Coffee'}).waitFor();
  async function voiceReply(value){
    await main.waitForFunction(()=>typeof window.replyToStopReview==='function');
    await main.evaluate(text=>window.replyToStopReview(text),value);
  }
  const speechIncludes=async pattern=>{
    try{await main.waitForFunction(value=>window.stopReviewSpeech.some(text=>new RegExp(value).test(text)),pattern);}
    catch(error){throw new Error(`Expected '${pattern}' in ${JSON.stringify(await main.evaluate(()=>window.stopReviewSpeech))}`,{cause:error});}
  };
  const currentStop=async()=> (await data(await phoneAPI(handset,'status'))).device.owner_location.trip.current.stop_plan.stop;
  await speechIncludes('Mile Marker Coffee is 12 minutes ahead and adds 3 minutes');
  await voiceReply('Don’t add it.');
  await ownerPanel.getByText(/Say “Add it,” “Next option,” or “Keep going.”/).waitFor();
  assert.equal(await currentStop(),null,'an unrecognized or negated command cannot add a stop');
  await ownerPanel.getByRole('button',{name:'Listen for a reply'}).click();
  await voiceReply('Keep going.');
  await speechIncludes('Continuing to your destination');
  await ownerPanel.getByRole('button',{name:'Preview stop · Mile Marker Coffee'}).click();
  await stopPanel.getByText(/Mile Marker Coffee · \+ 3 min · Estimated arrival/).waitFor();

  db(`$pdo=new PDO('sqlite:'.$argv[1]);$pdo->exec('UPDATE vp3_phone_trip_stops_v1 SET preview_retry=0');`);
  stopDurations.set(-112.04,1200);
  await ownerPanel.getByRole('button',{name:'Hear stop options'}).click();
  const reviewAttempt=main.waitForResponse(response=>response.url().endsWith('/api/phone-tracking-v1.php')
    &&response.request().method()==='POST'&&response.request().postDataJSON().action==='owner_trip_stop_preview');
  await voiceReply('Add it.');
  const earlierVoicePreview=(await data(await reviewAttempt)).stop_preview;
  await speechIncludes('The detour changed.*adds 4 minutes');
  assert.equal(await currentStop(),null,'a larger detour requires another confirmation');
  await voiceReply('Keep going.');
  stopDurations.delete(-112.04);

  await ownerPanel.getByLabel('Stop type').selectOption('fuel');
  await ownerPanel.getByLabel('From (min ahead)').fill('5');
  await ownerPanel.getByLabel('Max detour (min)').fill('3');
  await ownerPanel.getByRole('button',{name:'Search route',exact:true}).click();
  await ownerPanel.getByText('Mesa Fuel',{exact:true}).waitFor({timeout:30000});
  assert.equal(await ownerPanel.getByText('Mile Marker Coffee',{exact:true}).count(),0);
  assert.equal((await ownerAPI('owner_trip_stop_set',{device_id:device.id,trip_ref:searchContext.trip_ref,
    destination_revision:searchContext.plan.destination_revision,stop_revision:0,preview_ref:earlierVoicePreview.ref})).status(),409,
    'an already-produced voice preview cannot be added after the trip search changes');
  await ownerPanel.getByRole('button',{name:'Hear stop options'}).click();
  await speechIncludes('Mesa Fuel is');
  await voiceReply('Next option.');
  await speechIncludes('Desert Fuel is');
  stopDurations.set(-112.083,1250);
  await voiceReply('Add it.');
  await speechIncludes('This stop now exceeds your detour limit');
  assert.equal(await currentStop(),null,'the fresh route estimate cannot bypass the detour cap');
  await voiceReply('Keep going.');
  stopDurations.delete(-112.083);

  await ownerPanel.getByLabel('Stop type').selectOption('restroom');
  await ownerPanel.getByLabel('Max detour (min)').fill('1');
  await ownerPanel.getByRole('button',{name:'Search route',exact:true}).click();
  await ownerPanel.getByText('Restroom',{exact:true}).waitFor({timeout:30000});
  assert.equal(await ownerPanel.getByText('Members Only',{exact:true}).count(),0);
  assert.ok(calls.some(call=>call.query?.includes('["amenity"~"^(toilets)$"]')));
  assert.equal((await ownerAPI('owner_trip_stop_preview',{device_id:device.id,trip_ref:searchContext.trip_ref,
    destination_revision:searchContext.plan.destination_revision,stop_revision:0,source_kind:'suggestion',source_id:'node:11',search_ref:custom.search_ref})).status(),409);
  stopDurations.set(-112.089,995);
  await ownerPanel.getByRole('button',{name:'Hear stop options'}).click();
  await speechIncludes('Restroom is');
  assert.equal(await currentStop(),null,'hearing a prompt alone cannot add the offered stop');
  await voiceReply('Add it.');
  await speechIncludes('Restroom added. Estimated arrival at your destination');
  assert.equal((await currentStop()).name,'Restroom');
  await returned.locator('#phone-owner-trip-stop').filter({hasText:'Restroom'}).waitFor();
  const guestPanel=main.getByRole('region',{name:'Temporary trip link'});
  await guestPanel.getByRole('button',{name:'Create link',exact:true}).click();
  await guestPanel.getByRole('button',{name:'Copy link',exact:true}).click();
  await guestPanel.getByText('Link copied.',{exact:true}).waitFor();
  const etaLink=await main.evaluate(()=>navigator.clipboard.readText());
  assert.match(etaLink,/\/phone-trip-guest\.php#[a-f0-9]{32}\.[a-f0-9]{64}$/);
  const guestContext=await browser.newContext({baseURL});
  const guestPage=await guestContext.newPage();
  guestPage.on('pageerror',error=>errors.push(error.message));
  const projectGuest=async(link,context=guestContext)=>{
    const target=new URL(link);
    return context.request.post(target.pathname,{headers:{'X-VP3-Trip-Guest':'1'},data:{capability:target.hash.slice(1)}});
  };
  await guestPage.goto(etaLink);
  await guestPage.getByText(/Live trip updates|Waiting for a route estimate/).waitFor();
  const etaProjection=(await data(await projectGuest(etaLink))).trip;
  assert.equal(etaProjection.mode,'eta');
  assert.equal(Object.hasOwn(etaProjection,'point'),false);
  assert.equal(Object.hasOwn(etaProjection,'path'),false);
  assert.equal((await phoneAPI(handset,'status')).ok(),true);
  assert.equal(JSON.stringify(await data(await phoneAPI(handset,'status'))).includes(etaLink.split('#')[1]),false,'guest capabilities stay on the owner UI');

  const sendPickup=(link,choice,revision)=>guestContext.request.post(new URL(link).pathname,{
    headers:{'X-VP3-Trip-Guest':'1'},data:{capability:new URL(link).hash.slice(1),choice,revision}
  });
  const allowPickup=guestPanel.getByLabel('Allow pickup replies');
  assert.equal(await allowPickup.isChecked(),false);
  assert.equal((await sendPickup(etaLink,'outside',0)).status(),403);
  await allowPickup.check();
  await guestPanel.getByText('Pickup replies enabled.').waitFor();
  await guestPage.setViewportSize({width:390,height:844});
  await guestPage.getByRole('button',{name:'I’m outside'}).click();
  await guestPage.getByText('Sent · I’m outside').waitFor();
  await guestPanel.getByText(/Guest reply · I’m outside/).waitFor();
  assert.equal((await sendPickup(etaLink,'outside',0)).status(),200,'retry has no duplicate chat turn');
  assert.equal((await sendPickup(etaLink,'five_minutes',0)).status(),409,'an older tab cannot overwrite a newer choice');
  assert.equal((await sendPickup(etaLink,'free text',1)).status(),404);
  const authorizedTrip=(await data(await projectGuest(etaLink))).trip;
  assert.equal(authorizedTrip.reply_revision,1);
  assert.equal(Object.hasOwn(authorizedTrip,'point'),false);
  assert.equal(Object.hasOwn(authorizedTrip,'conversation_id'),false);
  const chatLink=await guestPanel.getByRole('link',{name:'Open in Agent Chat'}).getAttribute('href');
  const replyChat=Number(new URL(chatLink,baseURL).searchParams.get('conversation_id'));
  const chatRead=async(action,fields={})=>data(await desktop.request.post('/api/chat.php',{
    headers:{'X-VP3-Working-Attention':owner.binding},data:{action,after_id:1,csrf_token:owner.csrf,conversation_id:replyChat,agent_context:{user_agent_id:0},...fields}
  }));
  const updates=(await chatRead('activity',{phone_updates:true})).phone_updates;
  assert.equal(updates.filter(x=>x.specialist==='location'&&x.speech.includes('Guest reply: I’m outside')).length,1);
  assert.equal((await chatRead('activity',{phone_updates:true})).phone_updates.filter(x=>x.specialist==='location').length,0);
  const thread=await chatRead('load');
  assert.ok(thread.messages.some(m=>m.message==='Location Specialist · Guest reply: I’m outside'));
  await allowPickup.uncheck();
  await guestPanel.getByText('Pickup replies turned off.').waitFor();
  assert.equal((await sendPickup(etaLink,'coming_out',1)).status(),403);
  assert.ok((await projectGuest(etaLink)).ok(),'turning off replies keeps the ETA link working');

  await main.setViewportSize({width:390,height:844});
  await guestPanel.getByLabel('Share with guests').selectOption('map');
  await guestPanel.getByRole('button',{name:'Replace link',exact:true}).click();
  await guestPanel.getByText(/ETA \+ live map · Expires/).waitFor();
  await guestPanel.getByRole('button',{name:'Copy link',exact:true}).click();
  await guestPanel.getByText('Link copied.',{exact:true}).waitFor();
  const mapLink=await main.evaluate(()=>navigator.clipboard.readText());
  assert.notEqual(mapLink,etaLink);
  assert.equal((await sendPickup(etaLink,'coming_out',1)).status(),404);
  assert.equal((await projectGuest(etaLink)).status(),404,'replacing a link invalidates the previous capability');
  await guestPage.goto(mapLink);
  await guestPage.getByRole('region',{name:'Live trip map'}).waitFor();
  assert.ok(Array.isArray((await data(await projectGuest(mapLink))).trip.point));
  await guestPanel.getByRole('button',{name:'End link access',exact:true}).click();
  await guestPage.getByText('This trip link has ended or is unavailable.').waitFor({timeout:15000});
  assert.equal((await projectGuest(mapLink)).status(),404);
  assert.equal(await guestPage.getByRole('region',{name:'Live trip map'}).count(),0);
  await main.setViewportSize({width:1280,height:720});

  const queued=stopPanel.getByRole('list',{name:'Upcoming stops'});
  await stopPanel.getByLabel('Favorite destination for the stop').selectOption({label:'Coffee stop'});
  await stopPanel.getByRole('button',{name:'Preview favorite stop'}).click();
  await stopPanel.getByText(/Coffee stop · 2 stops · \+ 7 min total detour/).waitFor();
  await stopPanel.getByRole('button',{name:'Add stop',exact:true}).click();
  await queued.getByText('Coffee stop',{exact:false}).waitFor();
  await returned.locator('#phone-owner-trip-upcoming').filter({hasText:'Coffee stop'}).waitFor();
  const waypointUrl=await returned.getByRole('link',{name:'Directions via stop'}).getAttribute('href');
  assert.match(waypointUrl,/waypoints=33\.45%2C-112\.089%7C33\.451%2C-112\.055/);

  // Keep both waypoints and the same guest capability across a publisher outage.
  await guestPanel.getByRole('button',{name:'Create link',exact:true}).click();
  await guestPanel.getByRole('button',{name:'Copy link',exact:true}).click();
  await guestPanel.getByText('Link copied.',{exact:true}).waitFor();
  const endLink=await main.evaluate(()=>navigator.clipboard.readText());
  await guestPage.goto(endLink);
  const locationState=async()=>(await data(await phoneAPI(handset,'status'))).device.owner_location;
  const beforeGap=await locationState();
  const historyCount=()=>db(`$pdo=new PDO('sqlite:'.$argv[1]);echo $pdo->query('SELECT COUNT(*) FROM vp3_phone_trip_history_v1')->fetchColumn();`);
  const beforeCount=historyCount();
  await desktop.setOffline(true);
  await main.getByText(/Connection unavailable. Phone information will refresh/).first().waitFor();
  db(`$pdo=new PDO('sqlite:'.$argv[1]);$lastFix=time()-120;
    $pdo->prepare('UPDATE vp3_phone_owner_locations_v1 SET fix_at=?,updated_epoch=? WHERE share_ref=?')
        ->execute([$lastFix,$lastFix,$argv[2]]);`,beforeGap.point.share_ref);
  // Guest polling intentionally pauses in hidden tabs. Read the seeded outage on a visible guest page.
  await guestPage.bringToFront();
  await guestPage.reload();
  await guestPage.getByText(/Last GPS update 2 min ago/).waitFor();
  await returned.bringToFront();
  await returned.getByText(/Last known location from.*Last GPS update 2 min ago/).first().waitFor();
  assert.equal(await guestPage.locator('[data-trip-eta]').isVisible(),false);
  const waitingTrip=(await data(await projectGuest(endLink))).trip;
  assert.equal(waitingTrip.state,'waiting');
  assert.equal(waitingTrip.arrival_epoch,null);
  assert.equal(Object.hasOwn(waitingTrip,'point'),false);
  await desktop.setGeolocation({latitude:33.45,longitude:-112.080,accuracy:6});
  await desktop.setOffline(false);
  await guestPage.bringToFront();
  await guestPage.locator('[data-trip-eta]').waitFor({timeout:60000});
  await returned.getByText(/Live location from/).first().waitFor();
  const recovered=await locationState();
  assert.equal(recovered.trip.current.trip_ref,beforeGap.trip.current.trip_ref);
  assert.equal(recovered.point.share_ref,beforeGap.point.share_ref);
  assert.equal(recovered.trip.current.stop_plan.stop.name,'Restroom');
  assert.equal(recovered.trip.current.stop_plan.at_stop,false);
  assert.deepEqual(recovered.trip.current.stop_plan.upcoming,beforeGap.trip.current.stop_plan.upcoming);
  assert.equal(historyCount(),beforeCount);
  await main.getByRole('button',{name:'Pause trip',exact:true}).click();
  await main.getByRole('button',{name:'Resume trip',exact:true}).waitFor();
  await desktop.setOffline(true);
  await desktop.setOffline(false);
  await main.getByRole('button',{name:'Resume trip',exact:true}).waitFor();
  assert.equal((await locationState()).point.paused,true,'reconnecting keeps a deliberately paused trip paused');
  await main.getByRole('button',{name:'Resume trip',exact:true}).click();
  await main.getByRole('button',{name:'Pause trip',exact:true}).waitFor();

  db(`$pdo=new PDO('sqlite:'.$argv[1]);$pdo->exec('UPDATE vp3_phone_trip_stops_v1 SET preview_retry=0');`);
  await stopPanel.getByLabel('Favorite destination for the stop').selectOption(favoriteFuel.place.id);
  await stopPanel.getByRole('button',{name:'Preview favorite stop'}).click();
  await stopPanel.getByText(/Market Fuel · 3 stops · \+ 7 min total detour/).waitFor();
  await stopPanel.getByRole('button',{name:'Add stop',exact:true}).click();
  await queued.getByRole('button',{name:'Remove Market Fuel'}).click();
  await queued.getByRole('button',{name:'Remove Market Fuel'}).waitFor({state:'hidden'});
  assert.equal((await currentStop()).name,'Restroom','removing a later stop preserves the active waypoint');

  // Confirm a real dwell at the first waypoint while the owner publisher is active.
  await desktop.setGeolocation({latitude:33.45,longitude:-112.089,accuracy:6});
  await stopPanel.getByText('At Restroom',{exact:true}).waitFor({timeout:40000});
  await stopPanel.getByRole('button',{name:'Continue to next stop'}).click();
  await returned.locator('#phone-owner-trip-stop').filter({hasText:'Next stop · Coffee stop'}).waitFor();
  assert.ok((await projectGuest(endLink)).ok());
  await main.getByRole('button',{name:'End trip',exact:true}).click();
  await guestPanel.waitFor({state:'hidden'});
  assert.equal((await projectGuest(endLink)).status(),404,'ending the trip ends an otherwise-valid guest link');
  assert.equal((await sendPickup(endLink,'outside',0)).status(),404,'an ended trip cannot accept guest replies');
  const historyQuery=new URLSearchParams({action:'trip_history',device_id:device.id});
  const archived=(await data(await desktop.request.get('/api/phone-tracking-v1.php?'+historyQuery,{
    headers:{'X-VP3-Working-Attention':owner.binding}
  }))).trip_history.items.find(trip=>trip.trip_ref===searchContext.trip_ref);
  const restroom=archived?.stops?.find(stop=>stop.name==='Restroom');
  assert.equal(restroom?.outcome,'visited',JSON.stringify(archived));
  assert.ok(restroom.parked_seconds>=20);
  if(!await history.evaluate(details=>details.open))await history.locator(':scope > summary').click();
  const recap=history.locator('details').filter({has:main.getByRole('heading',{name:'Restroom',exact:true,includeHidden:true})});
  await recap.locator(':scope > summary').click();
  const restSummary=recap.locator('section').filter({has:main.getByRole('heading',{name:'Restroom',exact:true})});
  await restSummary.getByText(/Visited · \d+ (?:sec|min) parked/).waitFor();
  await restSummary.getByRole('button',{name:'Save as favorite'}).click();
  await restSummary.getByText('Saved as a favorite.').waitFor();
  await restSummary.getByRole('button',{name:'Remember this visit'}).click();
  await restSummary.getByText('Saved to your private Location memory.').waitFor();
  const askStop=message=>chatRead('send',{message,idempotency_key:randomUUID(),input_mode:'text'});
  const past=await askStop('Where did I stop for a restroom last time?');
  assert.match(past.answer,/Restroom.*East Market.*GPS recorded/s);
  const pastLink=past.actions.find(action=>action.label==='Open Trip History');
  const historyPage=await desktop.newPage();
  await historyPage.setViewportSize({width:390,height:844});
  await historyPage.goto(new URL(pastLink.url,baseURL).href);
  await historyPage.locator('#phone-trip-history details[open]').getByRole('heading',{name:'Restroom',exact:true}).waitFor();
  await historyPage.close();
  assert.match((await askStop('Next time I’m here, remind me to bring water')).answer,/Reminder set/);
  assert.match((await askStop('Cancel my place reminder')).answer,/cancelled/);
  await askStop('Find my last restroom stop');
  await askStop('Next time I’m here, remind me to bring water');
  const visitTime=Math.floor(Date.now()/1000);
  const returning=(await data(await ownerAPI('owner_trip_start',{
    device_id:device.id,generation:device.generation,duration_minutes:15,
    latitude:33.46,longitude:-112.089,accuracy:5,fix_at:visitTime-17
  }))).owner_location.point;
  for(const offset of [-12,0]){
    await data(await ownerAPI('owner_location_fix',{device_id:device.id,share_ref:returning.share_ref,
      latitude:33.45,longitude:-112.089,accuracy:5,fix_at:visitTime+offset}));
  }
  const delivered=(await chatRead('load')).messages.filter(m=>m.message?.includes('Reminder at Restroom: bring water'));
  assert.equal(delivered.length,1,'the private message exists before any Chat activity poll');
  const announcements=async()=>(await chatRead('activity',{phone_updates:true})).phone_updates.filter(m=>m.speech.includes('bring water'));
  assert.equal((await announcements()).length,1);
  assert.equal((await announcements()).length,0);
  await data(await ownerAPI('owner_trip_end',{device_id:device.id,share_ref:returning.share_ref}));
  const stored=(await data(await desktop.request.get('/api/phone-tracking-v1.php?action=places',{
    headers:{'X-VP3-Working-Attention':owner.binding}
  }))).places;
  assert.ok(stored.some(place=>place.name==='Restroom'&&place.favorite));
  const memory=(await data(await desktop.request.get('/api/phone-tracking-v1.php?action=location_memory',{
    headers:{'X-VP3-Working-Attention':owner.binding}
  }))).location_memory;
  assert.ok(memory.visits.some(visit=>visit.label==='Restroom'));
  assert.ok(restroom.ref);
  await exercisePlaceLists({desktop,handset,db,site,owner,ownerAPI,data,device,cid:replyChat,chatRead,stopRef:restroom.ref});
  await exerciseRouteErrands({desktop,handset,unrelated,db,site,owner,ownerAPI,phoneAPI,data,device,destination:destination.place,stopDurations});
  assert.deepEqual(errors,[]);
  console.log('PASS On the Way browser: spoken search and stop review, desktop and mobile guest links, guest revocation, ordered waypoints, GPS stop tracking, explicit visit and favorite saves, past-stop Chat search, and one-time return reminders.');
}finally{
  if(browser)await browser.close();
  if(app)app.kill();
  provider.close();
  rmSync(temp,{recursive:true,force:true});
}
