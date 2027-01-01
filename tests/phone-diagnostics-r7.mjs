import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {setTimeout as delay} from 'node:timers/promises';
import {localPort,preparePhoneSite} from './fixtures/phone-site-v1.mjs';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const root=fileURLToPath(new URL('..',import.meta.url)),tmp=mkdtempSync(path.join(tmpdir(),'vp3-phone-health-'));
const site=path.join(tmp,'web'),sessions=path.join(tmp,'sessions'),php=process.env.VP3_PHP_BINARY||'php';
let server,browser;
const errors=[], checks=[], actions=[];
function mediaFixture(){
  const native=navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
  const capture=window.capture={inputs:[],tracks:[],releases:0,removed:[],keys:[],calls:[],denied:false,hold:false};
  navigator.mediaDevices.getUserMedia=async constraints=>{
    capture.inputs.push(constraints);
    if(capture.denied) throw new DOMException('Denied','NotAllowedError');
    // Chromium's synthetic camera has no physical lens. Simulate facing mode
    // only inside this disposable test context, still using real video frames.
    const facing=constraints.video?.facingMode?.exact;
    const stream=await native(facing?{video:true,audio:false}:constraints);
    capture.tracks.push(...stream.getTracks());
    for(const track of stream.getVideoTracks()){
      const settings=track.getSettings.bind(track);
      track.getSettings=()=>({...settings(),facingMode:capture.wrongLens?'unknown':facing});
    }
    if(capture.hold) await new Promise(resolve=>capture.deliver=resolve);
    return stream;
  };
  // Keep tests for local capture decisions independent of end-to-end transport.
  capture.useTestRoute=()=>{
    window.VP3PhoneDiagnosticsTransport={async review({key,revision,device_id,generation}){
      capture.keys.push({key,revision,device_id,generation});
      return {label:'Test machine',camera:capture.audioOnly?null:'environment',microphone:true,
        expiresAt:Date.now()+(capture.short?1500:120000),
        async start({video,audio,onStatus,onStop,signal}){
          capture.calls.push([video?.kind||null,audio?.kind||null]);
          capture.end=onStop;
          capture.status=onStatus;
          onStatus('Delivery unverified');
          return {remove:kind=>capture.removed.push(kind),stop(){capture.releases++;return Promise.resolve(signal.aborted&&!capture.lost);}};
        }};
    }};
  };
}
try{
  preparePhoneSite(root,site,sessions,php);
  const seed=JSON.parse(execFileSync(php,['-r',`
    require $argv[1]; $db=new PDO("sqlite:".$argv[2]);
    echo json_encode(phone_diagnostics_fixture_r7($db));
  `,path.join(root,'tests/phone-diagnostics-fixture-r7.php'),path.join(tmp,'data.sqlite')],{encoding:'utf8'}));
  const address='127.0.0.1:'+await localPort(),origin='http://'+address;
  server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',address,'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data',b=>{if(/Fatal error|Parse error|Uncaught/.test(String(b)))errors.push('PHP failure');});
  for(let i=0;i<50;i++){
    if(await fetch(origin+'/health.txt').then(r=>r.ok).catch(()=>false))break;
    await delay(100);
  }
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined,
    args:['--use-fake-device-for-media-stream','--use-fake-ui-for-media-stream']});
  const context=await browser.newContext({baseURL:origin,viewport:{width:390,height:844},isMobile:true,serviceWorkers:'block'});
  await context.addCookies([{name:'vp3_phone_device_v1',value:seed.token,domain:'127.0.0.1',path:'/api/phone-location-v1.php',httpOnly:true,sameSite:'Strict'}]);
  await context.addInitScript(mediaFixture);
  const page=await context.newPage();
  page.setDefaultTimeout(10000);
  page.on('pageerror',err=>errors.push(err.message));
  let changed=false;
  await page.route('**/*',async route=>{
    const req=route.request(),url=new URL(req.url());
    if(url.origin!==origin)return route.abort();
    if(req.method()==='POST' && req.postData()){
      if(url.searchParams.get('diagnostics_r7')){
        checks.push(req.postDataJSON());
        if(changed){
          const response=await route.fetch();
          return route.fulfill({response,json:{...await response.json(),revision:'d'.repeat(64)}});
        }
      }
      else if(req.headers()['content-type']?.startsWith('application/json')) actions.push(req.postDataJSON().action);
    }
    return route.continue();
  });
  await page.goto('/phone-location.php');
  const get=id=>page.locator('#phone-diagnostics'+(id?'-'+id:''));
  const click=id=>get(id).click();
  const wait=(id,text)=>get(id).filter({hasText:text}).waitFor();
  const tracksEnded=async()=>assert.ok(await page.evaluate(()=>capture.tracks.every(t=>t.readyState==='ended') && !document.querySelector('#phone-diagnostics-preview').srcObject));
  const open=async()=>{
    await click('open');
    try{await wait('status','Local preview ends');}
    catch(error){throw Error('Unable to open diagnostic panel. '+await get('status').textContent()+' '+errors.join(', '),{cause:error});}
  };
  const close=async()=>{await click('close');await tracksEnded();};
  await page.locator('#phone-tab-connection').click();
  await page.locator('#phone-health summary').click();
  await open();
  assert.deepEqual(checks[0],{action:'check',device_id:seed.device_id,generation:seed.generation});
  assert.equal(await page.evaluate(()=>capture.inputs.length),0);
  for(const [width,height] of [[320,568],[740,360],[390,844]]){
    await page.setViewportSize({width,height});
    assert.ok(await get().evaluate(el=>el.scrollWidth<=el.clientWidth));
    assert.ok(await get('stop').isVisible());
  }
  await click('audio');
  await wait('signal','Peak');
  assert.deepEqual(await page.evaluate(()=>capture.inputs),[{audio:true,video:false}]);
  await click('audio');await tracksEnded();
  await get('lens').selectOption('user');
  await click('video');
  await wait('picture',/Front · [1-9][0-9]+ × [1-9][0-9]+ · [1-9][0-9.]* fps/);
  assert.deepEqual(await page.evaluate(()=>[capture.inputs[1].video.facingMode,capture.inputs[1].audio]),[{exact:'user'},false]);
  await page.evaluate(()=>capture.denied=true);
  await click('audio');await wait('signal','Permission declined');
  assert.ok(await get('preview').isVisible());
  await get('lens').selectOption('environment');await tracksEnded();
  await close();
  console.log('PASS owner-only check with real PHP, local video frames, mic only, independent denial, lens change and three responsive layouts');
  await page.evaluate(()=>{capture.denied=false;capture.wrongLens=true;});
  await open();await click('video');await wait('picture','lens unverified');await close();
  await page.evaluate(()=>{capture.wrongLens=false;capture.hold=true;});
  await open();await click('video');
  await page.waitForFunction(()=>!!capture.deliver);
  await click('stop');await page.evaluate(()=>capture.deliver());await close();
  await page.evaluate(()=>capture.hold=false);
  await open();await click('video');await get('preview').waitFor();
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:phone-call-state',{detail:{busy:true}})));
  await tracksEnded();await close();
  const count=await page.evaluate(()=>capture.inputs.length);
  await click('open');await wait('status','already in use');await close();
  assert.equal(await page.evaluate(()=>capture.inputs.length),count);
  await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:phone-call-state',{detail:{busy:false}})));
  await open();await click('audio');await wait('signal','Peak');
  await page.evaluate(()=>navigator.mediaDevices.dispatchEvent(new Event('devicechange')));
  await close();
  console.log('PASS wrong lens, cancelled late grant, call interrupt and busy refusal, device change');
  await page.evaluate(()=>capture.useTestRoute());
  async function review(){
    await get('key').fill('abcdef-ghijk-lmnop-qrstuvwxyz');
    await click('review');await wait('remote','Test machine');
    assert.equal(await get('key').inputValue(),'');
  }
  await open();await review();
  assert.equal(await page.evaluate(()=>capture.inputs.length),count+1);
  assert.equal(await page.evaluate(()=>capture.keys.at(-1).key),'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
  await click('video');await get('preview').waitFor();await click('audio');await wait('signal','Peak');
  assert.ok(await get('share').isDisabled());
  assert.equal(await page.evaluate(()=>capture.calls.length),0);
  await get('sound').check();await click('share');
  assert.deepEqual(await page.evaluate(()=>capture.calls),[['video','audio']]);
  await click('audio');
  assert.deepEqual(await page.evaluate(()=>capture.removed),['audio']);
  assert.ok(await get('preview').isVisible());
  await click('stop');await wait('remote','Phone and HomeServer stopped');await tracksEnded();
  const stale=await get('remote').textContent();
  await page.evaluate(()=>capture.status('Late remote report'));
  assert.equal(await get('remote').textContent(),stale);
  await close();
  await page.evaluate(()=>{capture.audioOnly=true;capture.lost=true;});
  await open();await review();assert.ok(await get('video').isDisabled());
  await click('audio');await wait('signal','Peak');assert.ok(await get('share').isDisabled());
  await get('sound').check();await click('share');
  assert.deepEqual(await page.evaluate(()=>capture.calls.at(-1)),[null,'audio']);
  await page.evaluate(()=>capture.end());await wait('remote','release unconfirmed');await close();
  await page.evaluate(()=>{capture.audioOnly=false;capture.lost=false;});
  await open();await review();await click('video');await get('preview').waitFor();await click('share');
  assert.deepEqual(await page.evaluate(()=>capture.calls.at(-1)),['video',null]);
  await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
  await tracksEnded();await close();
  console.log('PASS explicit test review, no sharing on preview, separate consent, combined and single-input requests, partial stop, stale replies, confirmed and unconfirmed release');
  await page.evaluate(()=>capture.short=true);
  await open();await review();await wait('status','Test time ended');await close();
  await open();await click('audio');await wait('signal','Peak');
  changed=true;
  await wait('status','Phone access changed');await close();
  console.log('PASS test expiry and live permission revision change end the active run');
  assert.ok(!actions.some(x=>/^(camera_(?!status)|chat_send|recording_start|scene_upload)/.test(x||'')));
  assert.ok(checks.every(x=>x.action==='check' && Object.keys(x).length===3));
  assert.deepEqual(errors,[]);
}finally{
  await browser?.close();
  server?.kill();
  rmSync(tmp,{recursive:true,force:true});
}
