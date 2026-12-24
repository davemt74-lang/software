import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { localPort, preparePhoneSite } from './fixtures/phone-site-v1.mjs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';

const repo = fileURLToPath(new URL('..', import.meta.url));
const { chromium } = createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const php = process.env.VP3_PHP_BINARY || 'php';
const temp = mkdtempSync(path.join(tmpdir(), 'vp3-camera-e2e-'));
const site = path.join(temp, 'web');
const sessions = path.join(temp, 'sessions');
let browser, server;
let serverErrors = '';

function seedSite() {
  const users = preparePhoneSite(repo, site, sessions, php);
  // The existing Editor renders the owner's project and media lists even when both are empty.
  execFileSync(php, ['-r', `
    $pdo=new PDO('sqlite:'.$argv[1]);
    $pdo->exec('CREATE TABLE video_editor_projects (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE user_media_assets (id INTEGER PRIMARY KEY, user_id INTEGER, media_type TEXT, title TEXT,
      mime_type TEXT, file_path TEXT, file_size INTEGER, duration_seconds REAL, source TEXT, metadata_json TEXT, created_at TEXT, updated_at TEXT)');
  `, path.join(temp,'data.sqlite')]);
  return users;
}

async function eventually(label, check, timeout=20000) {
  const end = Date.now()+timeout;
  do { if (await check()) return; await delay(180); } while (Date.now()<end);
  throw Error(label);
}

async function startSite() {
  const address = '127.0.0.1:'+await localPort();
  server = spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',address,'-t',site],{stdio:['ignore','ignore','pipe']});
  server.stderr.on('data', b=>{ for (const s of b.toString().split('\n')) if (/Fatal error|Parse error|Uncaught/.test(s)) serverErrors+=s+'\n'; });
  const origin='http://'+address;
  await eventually('PHP fixture failed to start',async()=>fetch(origin+'/health.txt').then(r=>r.ok).catch(()=>false));
  return origin;
}

async function post(context, url, data, user) {
  const headers = user ? {'X-VP3-Working-Attention':user.binding} : {'X-VP3-Phone':'1'};
  const response = await context.request.post(url,{headers,data:user?{...data,csrf_token:user.csrf}:data});
  assert.match(response.headers()['content-type']||'',/application\/json/,url+' must return JSON ('+response.status()+')');
  return {status:response.status(),body:await response.json()};
}

function success(result, label) {
  assert.equal(result.body.ok,true,label+' returned '+result.status+' '+(result.body.error||''));
  return result.body;
}

const trackingEndpoint='/api/phone-tracking-v1.php';
const holderEndpoint='/api/phone-location-v1.php';
const editorEndpoint='/api/phone-camera-v1.php';
const cameraProbe = () => {
  const Peer = window.RTCPeerConnection;
  window.cameraPeers = [];
  window.RTCPeerConnection = class extends Peer {
    constructor(configuration) {
      super(configuration);
      window.cameraPeers.push(this);
    }
  };
  const originals = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
  window.cameraReads=[];
  window.recordingStarts=0;
  window.recordedBlobs=new Map();
  const createObjectURL=URL.createObjectURL.bind(URL);
  URL.createObjectURL=blob=>{
    const source=createObjectURL(blob);
    if (blob instanceof Blob && blob.type.startsWith('video/')) window.recordedBlobs.set(source,blob);
    return source;
  };
  const revokeObjectURL=URL.revokeObjectURL.bind(URL);
  URL.revokeObjectURL=source=>{
    window.recordedBlobs.delete(source);
    revokeObjectURL(source);
  };
  if (window.MediaRecorder) {
    const Recorder=window.MediaRecorder;
    window.MediaRecorder=class extends Recorder {
      constructor(...args) {
        super(...args);
        this.addEventListener('start',()=>window.recordingStarts++);
      }
    };
  }
  navigator.mediaDevices.getUserMedia = async options=>{
    const read={options,tracks:[]};
    window.cameraReads.push(read);
    const stream=await originals(options);
    read.tracks=stream.getTracks();
    return stream;
  };
};

async function privateContext(baseURL, user) {
  const context = await browser.newContext({baseURL});
  await context.addCookies([{name:'PHPSESSID',value:user.session,url:baseURL,httpOnly:true,sameSite:'Lax'}]);
  return context;
}

async function pair(baseURL, ownerClient, owner, name, allowLocation=false) {
  const context = await browser.newContext({baseURL,viewport:{width:390,height:844},isMobile:true});
  await context.addInitScript(cameraProbe);
  await context.grantPermissions(['camera'],{origin:baseURL});
  const phone=await context.newPage();
  const invite=success(await post(ownerClient,trackingEndpoint,{action:'invite',request_id:randomUUID()},owner),'invite');
  const claimed=phone.waitForResponse(r=>new URL(r.url()).pathname===holderEndpoint && r.request().postDataJSON()?.action==='claim');
  await phone.goto(invite.phone_url);
  await phone.locator('#phone-name').fill(name);
  await phone.locator('#phone-claim').click();
  const claim=await (await claimed).json();
  assert.ok(claim.ok && claim.device?.id,'existing QR flow pairs the phone');
  const approved=success(await post(ownerClient,trackingEndpoint,{action:'approve',request_id:randomUUID(),device_id:claim.device.id,
    generation:claim.device.generation,role:'owner',allow_location:allowLocation},owner),'approve phone');
  assert.equal(approved.device.allow_location,allowLocation);
  return { context, phone, device:approved.device };
}

async function sendChat(context, user, message, conversationId=8, key=randomUUID()) {
  const data={action:'send',message,input_mode:'text',agent_context:{user_agent_id:0},conversation_id:conversationId,idempotency_key:key};
  return success(await post(context,'/api/chat.php',data,user),'private Agent Chat');
}

function previewLink(reply, baseURL, conversation = 8) {
  assert.match(reply.answer,/Studio iPhone/i);
  const action=reply.actions?.find(a=>a.type==='open_url' && a.label==='Open private camera preview');
  assert.ok(action,'Chat reply exposes the native preview link');
  const url=new URL(action.url,baseURL);
  assert.equal(url.origin,baseURL);
  assert.equal(url.pathname,'/video-editor.php');
  assert.equal(url.searchParams.get('conversation_id'),String(conversation));
  assert.match(url.searchParams.get('camera_session'),/^[a-f0-9]{32}$/);
  return url;
}

async function movingPreview(editor) {
  await editor.locator('#phoneCameraPreview[data-state="live"]').waitFor({timeout:28000});
  await decodedVideo(editor.locator('#phoneCameraPreviewVideo'));
}

async function decodedVideo(player) {
  const evidence=await player.evaluate(video=>new Promise((resolve,reject)=>{
    const timeout=setTimeout(()=>reject(Error('remote video never presented a second moving frame')),5000);
    video.requestVideoFrameCallback((_,first)=>video.requestVideoFrameCallback((_,second)=>{
      clearTimeout(timeout);
      resolve({width:video.videoWidth,time:second.mediaTime-first.mediaTime,frames:second.presentedFrames-first.presentedFrames,
        tracks:video.srcObject?.getTracks().map(track=>[track.kind,track.readyState])});
    }));
  }));
  assert.ok(evidence.width>0 && evidence.time>0 && evidence.frames>0,'private preview presents successive decoded frames');
  assert.deepEqual(evidence.tracks,[['video','live']]);
  assert.equal(await player.evaluate(video=>
    [...document.querySelectorAll('video,audio')].filter(el=>el.srcObject===video.srcObject).length),1,
    'the private stream is attached only to the owner preview');
}

async function shareMapPosition(phone, point) {
  const identity={device_id:phone.device.id,generation:phone.device.generation};
  const grant=success(await post(phone.context,holderEndpoint,{action:'start',...identity}),'holder grants GPS').device;
  success(await post(phone.context,holderEndpoint,{action:'fix',...identity,generation:grant.generation,
    ...point,accuracy:8,fix_at:Math.floor(Date.now()/1000)}),'send simulated phone position');
}

async function openMapPreview(map, trigger, keyboard=false) {
  if (keyboard) await trigger.press('Enter');
  else await trigger.click();
  await map.locator('.vp3-footer-stream[data-state="live"]').waitFor({timeout:30000});
  assert.equal(await map.locator('#phone-stream-dialog').isVisible(),false,'the actual map control opens the shared footer instead of a second modal');
  await decodedVideo(map.locator('.vp3-footer-stream video'));
}

async function mapPreviewCleared(map) {
  await eventually('a stopped or revoked map stream clears its video',()=>map.locator('.vp3-footer-stream video')
    .evaluateAll(videos=>videos.every(video=>!video.srcObject)));
}

async function screenshot(page, name) {
  const capture=process.env.VP3_PHONE_SCREENSHOTS;
  if (!capture) return;
  mkdirSync(capture,{recursive:true});
  await page.screenshot({path:path.join(capture,name+'.png'),animations:'disabled'});
}

async function openChatStream(chat, announcement) {
  const originalURL=chat.url();
  const pages=chat.context().pages().length;
  await announcement.getByRole('button',{name:'Show live stream',exact:true}).click();
  const live=chat.locator('.vp3-footer-stream[data-state="live"]');
  await live.waitFor({timeout:30000});
  assert.equal(chat.url(),originalURL,'opening a stream keeps the owner in the same conversation');
  assert.equal(chat.context().pages().length,pages,'the stream stays in the same tab');
  assert.equal(await live.evaluate(panel=>Boolean(panel.closest('dialog,[role="dialog"]'))),false,
    'the player renders at the shared footer without a second modal');
  assert.equal(await chat.locator('#chatThread .phone-chat-live-preview').count(),0,'the announcement does not start a second inline player');
  await decodedVideo(live.getByLabel('Private connected phone camera',{exact:true}));
}

async function reviewedTake(phone) {
  const player=phone.locator('#phone-record-review');
  await player.waitFor();
  await player.evaluate(async video=>{
    video.muted=true;
    await video.play();
  });
  await eventually('a reviewed take contains playable video frames',()=>player.evaluate(video=>
    video.videoWidth>0 && video.currentTime>0));
  return player.evaluate(async video=>{
    video.pause();
    const source=video.currentSrc;
    if (!source.startsWith('blob:')) throw Error('unsubmitted recording must be local to the holder');
    const reviewed=window.recordedBlobs.get(source);
    if (!reviewed) throw Error('review must play the actual recorded video blob');
    const blob=await reviewed.arrayBuffer();
    const hash=await crypto.subtle.digest('SHA-256',blob);
    return {bytes:blob.byteLength,digest:Array.from(new Uint8Array(hash),byte=>byte.toString(16).padStart(2,'0')).join('')};
  });
}

async function verifyRecording(chat, selected, second, foreign) {
  const panel=chat.locator('.vp3-footer-stream [data-phone-recording-owner]');
  const phone=selected.phone;
  await phone.setViewportSize({width:375,height:620});
  const uploads=[];
  phone.on('request',request=>{
    if (new URL(request.url()).pathname===holderEndpoint && request.method()==='POST' &&
        request.headers()['content-type']?.startsWith('multipart/form-data')) uploads.push(request);
  });
  await panel.getByRole('button',{name:'Request recording',exact:true}).click();
  const start=phone.locator('#phone-record-start');
  await start.waitFor({timeout:20000});
  assert.equal(await phone.evaluate(()=>window.recordingStarts),0,'the owner request waits for the holder to start recording');
  assert.equal(await second.phone.locator('#phone-record-start').isVisible(),false,'the other camera has no recording request');
  const firstStop=phone.locator('#phone-record-stop');
  await start.click();
  await eventually('first real MediaRecorder is running',()=>phone.evaluate(()=>window.recordingStarts===1));
  // Drop the sending device offline while the real recorder and private previews are running.
  const before=await phone.evaluate(()=>window.cameraPeers.length);
  await selected.context.setOffline(true);
  await phone.locator('#phone-record-status').filter({hasText:'Recording locally'}).waitFor({timeout:5000});
  await delay(650);
  await selected.context.setOffline(false);
  await eventually('phone rebuilds the interrupted video transport',()=>phone.evaluate(count=>
    window.cameraPeers.slice(count).some(p=>p.connectionState==='connected'),before),25000);
  await decodedVideo(chat.locator('.vp3-footer-stream[data-state="live"] video'));
  assert.deepEqual(await phone.evaluate(()=>[window.recordingStarts,window.cameraReads.length,
    window.cameraReads[0].tracks[0].readyState]),[1,1,'live'],'handoff keeps the original capture and recorder');
  assert.equal(uploads.length,0,'recovery never submits the local take');
  await delay(850);
  await firstStop.click();
  const first=await reviewedTake(phone);
  assert.ok(first.bytes>0);
  assert.equal(await phone.locator('#phone-camera-mode').isVisible(),false,'the compact camera preview shows one sharing status during review');
  assert.equal(await phone.locator('#phone-camera-status').isVisible(),true);
  assert.equal(await phone.locator('#phone-record-review').evaluate(video=>video.controls && video.playsInline),true);
  for (const id of ['phone-record-review','phone-record-save','phone-record-submit','phone-record-redo']) {
    const control=phone.locator('#'+id);
    await control.scrollIntoViewIfNeeded();
    assert.ok(await control.evaluate(el=>{
      const rect=el.getBoundingClientRect(), dialog=el.closest('dialog[open]')?.getBoundingClientRect();
      const target=document.elementFromPoint(rect.x+rect.width/2,rect.y+rect.height/2);
      return dialog && rect.left>=Math.max(0,dialog.left)-1 && rect.right<=Math.min(innerWidth,dialog.right)+1 &&
        rect.height>=44 && el.contains(target);
    }),id+' is reachable inside the camera dialog on a short portrait phone');
  }
  await screenshot(phone,'phone-recording-review');
  const [download]=await Promise.all([phone.waitForEvent('download'),phone.locator('#phone-record-save').click()]);
  const savedPath=await download.path();
  assert.ok(savedPath,'the holder can download the reviewed take');
  assert.equal(createHash('sha256').update(readFileSync(savedPath)).digest('hex'),first.digest);
  await phone.locator('#phone-record-redo').click();
  await eventually('holder starts a second real MediaRecorder',()=>phone.evaluate(()=>window.recordingStarts===2));
  await delay(1450);
  await firstStop.click();
  const final=await reviewedTake(phone);
  assert.notEqual(final.digest,first.digest,'the replacement is a distinct second recording');
  assert.equal(uploads.length,0,'review, download and re-record keep both takes local until submission');
  const clip=panel.locator('[data-phone-recording-clip]');
  assert.equal(await clip.isVisible(),false,'a reviewed clip is not yet available to its recipient');
  await phone.locator('#phone-record-submit').click();
  await clip.waitFor({timeout:30000});
  assert.ok(uploads.length>0,'the holder explicitly submitted the final video');
  const clipURL=await clip.getAttribute('href');
  assert.match(new URL(clipURL,chat.url()).pathname,/\/media-library-file-v86\.php$/);
  const delivered=await chat.context().request.get(clipURL);
  assert.equal(delivered.status(),200);
  const deliveredBytes=await delivered.body();
  assert.equal(deliveredBytes.length,final.bytes);
  assert.equal(createHash('sha256').update(deliveredBytes).digest('hex'),final.digest,
    'the owner receives exactly the reviewed replacement recording');
  assert.equal((await foreign.request.get(clipURL)).status(),404,'another owner cannot fetch the submitted clip');
  assert.equal((await second.context.request.get(clipURL)).status(),403,'the idle handset cannot fetch the clip');
  assert.equal(await second.phone.evaluate(()=>window.recordingStarts),0);
  return clipURL;
}

async function verifyMapMarker(origin, desktop, owner, idle) {
  const paired=await pair(origin,desktop,owner,'Map camera',true);
  await shareMapPosition(paired,{latitude:33.45,longitude:-112.08});
  // Distinct Phoenix and Tucson fixtures stay selectable at the local map's max fit zoom (7).
  await shareMapPosition(idle,{latitude:32.22,longitude:-110.97});
  const mapContext=await privateContext(origin,owner);
  const map=await mapContext.newPage();
  await map.goto('/phone-tracking.php');
  const pin=map.locator('.phone-map-marker[title^="Map camera"]');
  const idlePin=map.locator('.phone-map-marker[title^="Crew Android"]');
  const livePin=map.locator('.phone-map-marker.is-streaming[title^="Map camera"]');
  await pin.waitFor();
  await idlePin.waitFor();
  await map.getByRole('button',{name:'Fit phones',exact:true}).click();
  await idlePin.click();
  assert.equal(await map.locator('#phone-detail').getAttribute('data-device-id'),idle.device.id);
  assert.equal(await map.locator('#phone-stream-dialog').isVisible(),false,'an ordinary GPS pin still selects its phone');
  assert.equal(await map.locator('.phone-map-marker.is-streaming').count(),0);
  await paired.phone.getByRole('tab',{name:'Chat',exact:true}).click();
  await paired.phone.locator('#phone-apps-toggle').click();
  await paired.phone.locator('#phone-app-camera').click();
  await paired.phone.locator('#phone-camera-local').click();
  await paired.phone.waitForFunction(()=>document.querySelector('#phone-camera-preview')?.videoWidth>0);
  assert.equal(await map.locator('.phone-map-marker.is-streaming').count(),0,'local preview is private to the handset');
  const prepared=paired.phone.waitForResponse(r=>new URL(r.url()).pathname===holderEndpoint &&
    r.request().postDataJSON()?.action==='camera_prepare');
  await paired.phone.locator('#phone-camera-start').click();
  const {camera}=await (await prepared).json();
  assert.ok(camera?.session_id);
  await livePin.waitFor({timeout:30000});
  assert.equal(await livePin.getAttribute('aria-haspopup'),'dialog');
  assert.equal(await map.locator('.phone-map-marker.is-streaming').count(),1);
  const ring=await livePin.evaluate(marker=>{
    const style=getComputedStyle(marker,'::before');
    return {color:style.borderTopColor,animation:style.animationName};
  });
  const [red,green,blue]=ring.color.match(/\d+/g).map(Number);
  assert.ok(red>green*2 && red>blue*2 && ring.animation!=='none','the live marker has an animated red ring');
  await map.emulateMedia({reducedMotion:'reduce'});
  assert.equal(await livePin.evaluate(marker=>getComputedStyle(marker,'::before').animationName),'none');
  await openMapPreview(map,livePin);
  const streamIdentity=await map.evaluate(()=>JSON.parse(sessionStorage.getItem('vp3-footer-media-v1:'+window.VP3_FOOTER_MEDIA_V1.owner_id)).stream);
  assert.equal(streamIdentity.device_id,paired.device.id,'the dock is bound to the selected streaming phone');
  assert.equal(streamIdentity.session_id,camera.session_id,'the dock uses the holder-authorized camera session');
  assert.match(await map.locator('[data-media-type="stream"] .vp3-footer-media-title').innerText(),/Map camera/i);
  const editor=await desktop.newPage();
  const editorURL=new URL('/video-editor.php',origin);
  editorURL.searchParams.set('agent',camera.agent_id || 'system');
  editorURL.searchParams.set('conversation_id',camera.conversation_id);
  editorURL.searchParams.set('camera_session',camera.session_id);
  await editor.goto(editorURL.href);
  await movingPreview(editor);
  await decodedVideo(map.locator('.vp3-footer-stream video'));
  await map.getByRole('button',{name:'Close stream',exact:true}).click();
  await map.locator('.vp3-footer-stream').waitFor({state:'hidden'});
  await mapPreviewCleared(map);
  await movingPreview(editor);
  await openMapPreview(map,livePin,true);
  assert.equal(await paired.phone.evaluate(()=>window.cameraReads.length),1,'opening and reopening the map uses the existing sensor track');
  assert.equal(await idle.phone.evaluate(()=>window.cameraReads.length),0);
  const status=success(await post(paired.context,holderEndpoint,{action:'status'}),'map camera before revocation').device;
  success(await post(desktop,trackingEndpoint,{action:'revoke',request_id:randomUUID(),
    device_id:status.id,generation:status.generation},owner),'revoke the phone while its popup is playing');
  await pin.waitFor({state:'hidden',timeout:20000});
  await mapPreviewCleared(map);
  await ended(editor,paired.phone);
  assert.equal(await idlePin.isVisible(),true);
  await mapContext.close();
  await editor.close();
  await paired.context.close();
}

async function ended(editor, phone) {
  await eventually('the editor clears its private preview',()=>editor.evaluate(()=>{
    const root=document.querySelector('#phoneCameraPreview');
    return ['stopped','unavailable'].includes(root?.dataset.state) && !document.querySelector('#phoneCameraPreviewVideo')?.srcObject;
  }));
  await eventually('the holder releases every acquired physical camera track',()=>phone.evaluate(()=>
    window.cameraReads.length>0 && window.cameraReads.every(r=>r.tracks.length>0 && r.tracks.every(t=>t.readyState==='ended'))));
}

async function quickShareHistory(origin,desktop,owner) {
  // Substitute only the model in the disposable site. Run the normal HTTP
  // capture, detached worker, lease, permission checks and Chat storage.
  const worker=path.join(site,'phone-live-scene-worker-v1.php');
  const original=readFileSync(worker,'utf8');
  const simulated=original.replace('vp3_scene_live_work_v1(db(),$argv[1]);',`vp3_scene_live_work_v1(db(),$argv[1],static function($prompt,$frames,$user){
      if((int)$user['id']!==1||count($frames)!==1||!str_contains($prompt,'single snapshot'))throw new LogicException('Unexpected scope');
      $size=getimagesizefromstring(base64_decode(explode(',',$frames[0],2)[1],true));
      if(!$size||$size[2]!==IMAGETYPE_JPEG||max($size[0],$size[1])>640)throw new LogicException('Missing snapshot');
      file_put_contents(dirname(__DIR__).'/captures','1',FILE_APPEND|LOCK_EX);
      $gate=dirname(__DIR__).'/hold-response';
      for($n=0;$n<450&&is_file($gate);$n++){usleep(100000);clearstatcache(true,$gate);}
      return ['ok'=>true,'answer'=>'Test observation from the shared camera snapshot.'];
  });`);
  assert.notEqual(simulated,original);
  writeFileSync(worker,simulated);
  const {phone,context,device}=await pair(origin,desktop,owner,'Pocket camera');
  await context.grantPermissions(['camera','microphone'],{origin});
  await phone.locator('#phone-tab-chat').click();
  await phone.locator('#phone-apps-toggle').click();
  await phone.locator('#phone-app-camera').click();
  await phone.locator('#phone-camera-local').click();
  await phone.waitForFunction(()=>document.querySelector('#phone-camera-preview')?.videoWidth>0);
  const started=phone.waitForResponse(r=>new URL(r.url()).pathname===holderEndpoint && r.request().postDataJSON()?.action==='camera_start');
  await phone.locator('#phone-camera-start').click();
  const {camera}=await (await started).json();
  assert.equal(camera.device_id,device.id);
  const fields={conversation_id:camera.conversation_id,agent_context:{user_agent_id:camera.agent_id}};
  const load=async()=>success(await post(desktop,'/api/chat.php',{action:'load',...fields},owner),'owner transcript');
  const startText='Pocket camera started sharing its camera.';
  const stopText='Private camera sharing ended for Pocket camera.';
  const live=(await load()).messages.find(m=>m.message===startText);
  assert.ok(live,'private history includes start before the first activity poll');
  assert.match(JSON.stringify(live),/Show live stream/);
  const observation='Test observation from the shared camera snapshot.';
  const reports=async()=> (await load()).messages.filter(m=>m.message.includes(observation));
  await eventually('a separate analysis must arrive before stop, without opening a viewer or running video export',async()=>(await reports()).length===1,12000);
  const report=(await reports())[0];
  assert.ok(Number(report.id)>Number(live.id)&&report.role==='assistant');
  assert.match(report.message,/Agent Eyes · Pocket camera/);
  assert.doesNotMatch(JSON.stringify(report),/Show live stream|data:image/);
  assert.equal(readFileSync(path.join(temp,'captures'),'utf8'),'1');
  console.log('PASS first live JPEG triggers one independent Agent Eyes report in the original private Chat while still sharing');
  const stopped=phone.waitForResponse(r=>new URL(r.url()).pathname===holderEndpoint && r.request().postDataJSON()?.action==='camera_stop');
  await phone.locator('#phone-camera-stop').click();
  assert.equal((await (await stopped).json()).ok,true);
  success(await post(context,holderEndpoint,{action:'camera_stop',session_id:camera.session_id}),'retry stop');
  const history=(await load()).messages.filter(m=>[startText,stopText].includes(m.message));
  assert.deepEqual(history.map(m=>m.message),[startText,stopText]);
  assert.doesNotMatch(JSON.stringify(history),/Show live stream/);
  const poll=async()=>success(await post(desktop,'/api/chat.php',{action:'activity',phone_updates:true,...fields},owner),'owner activity');
  assert.deepEqual((await poll()).phone_updates.map(m=>m.message_id),[Number(history[1].id)]);
  assert.deepEqual((await poll()).phone_updates,[]);
  assert.equal((await load()).messages.filter(m=>[startText,stopText].includes(m.message)).length,2);
  const schema=fileURLToPath(new URL('./fixtures/phone-camera-chat-shell.sql',import.meta.url));
  execFileSync(php,['-r',"(new PDO('sqlite:'.$argv[1]))->exec(file_get_contents($argv[2]));",path.join(temp,'data.sqlite'),schema]);
  const chat=await desktop.newPage();
  await chat.addInitScript(cameraProbe);
  await chat.goto('/chat.php?agent='+(camera.agent_id||'system')+'&conversation_id='+camera.conversation_id);
  for(const text of [startText,observation,stopText]){
    const message=chat.locator('#chatThread .message.assistant').filter({hasText:text});
    await message.waitFor({timeout:20000});assert.equal(await message.count(),1);
  }
  assert.equal(await chat.getByRole('button',{name:'Show live stream',exact:true}).count(),0);
  console.log('PASS companion camera start and stop with Chat closed, live-only action, ordered saved history and duplicate suppression');
  // A second stream starts with the owner's Chat already open. Let the
  // viewer connect before releasing the delayed model response.
  const gate=path.join(temp,'hold-response');
  writeFileSync(gate,'hold');
  try{
    await phone.locator('#phone-camera-start').click();
    const announcement=chat.locator('#chatThread .message.assistant').filter({hasText:startText}).last();
    await eventually('new start post while Chat stays open',async()=>await chat.locator('#chatThread .message.assistant').filter({hasText:startText}).count()===2);
    await openChatStream(chat,announcement);
    assert.equal((await reports()).length,1,'no second analysis before the model responds');
  }finally{rmSync(gate,{force:true});}
  const posted=chat.locator('#chatThread .message.assistant').filter({hasText:observation});
  await eventually('analysis arrives with the live viewer open',async()=>await posted.count()===2);
  assert.equal((await reports()).length,2);
  assert.equal(readFileSync(path.join(temp,'captures'),'utf8'),'11');
  assert.ok(await chat.locator('.vp3-footer-stream[data-state="live"]').isVisible());
  console.log('PASS a delayed report appears exactly once in the open Chat without closing the active stream viewer');
  assert.equal(await phone.evaluate(()=>window.cameraReads.some(r=>r.options.audio)),false,'sharing starts without microphone access');
  const player=chat.locator('.vp3-footer-stream video');
  const sound=chat.locator('.vp3-footer-stream').getByRole('button',{name:/^(Mute|Unmute) stream$/});
  const microphone=async enabled=>{
    await phone.getByRole('button',{name:'Camera settings'}).click();
    const settings=phone.locator('#phone-app-settings');
    await settings.locator('#clip-mic').setChecked(enabled);
    await settings.getByRole('button',{name:'Done'}).click();
  };
  const packets=()=>chat.evaluate(async()=>{
    let received=0;
    for(const peer of window.cameraPeers){
      if(peer.connectionState!=='connected') continue;
      for(const row of (await peer.getStats()).values()) {
        if(row.type==='inbound-rtp'&&(row.kind||row.mediaType)==='audio') received+=row.packetsReceived||0;
      }
    }
    return received;
  });
  await microphone(true);
  await eventually('enabling microphone on the existing stream delivers inbound audio packets',async()=>(await packets())>3,30000);
  await sound.waitFor();
  if(await player.evaluate(video=>video.muted))await sound.click();
  await eventually('live microphone and moving picture share the same player',()=>player.evaluate(video=>
    !video.muted&&!video.paused&&video.videoWidth>0&&video.srcObject?.getAudioTracks().some(t=>t.readyState==='live'&&!t.muted)));
  await sound.click();
  assert.equal(await player.evaluate(video=>video.muted),true);
  await sound.click();
  assert.equal(await player.evaluate(video=>video.muted),false);
  await phone.locator('#clip-record').click();
  await phone.getByText('Recording with microphone audio.').waitFor();
  await delay(1300);
  await phone.locator('#clip-record').click();
  await phone.locator('#clip-review[open]').waitFor();
  const duringReview=await packets();
  await eventually('live sound continues while reviewing the finished recording',async()=>(await packets())>duringReview+10);
  await phone.keyboard.press('Escape');
  await microphone(false);
  await eventually('microphone hardware and all outgoing sound tracks released',()=>phone.evaluate(()=>
    window.cameraReads.filter(r=>r.options.audio).length===1&&window.cameraReads.flatMap(r=>r.tracks)
      .every(t=>t.kind!=='audio'||t.readyState==='ended')&&window.cameraPeers.filter(p=>p.connectionState==='connected')
      .every(p=>p.getSenders().every(s=>s.track?.kind!=='audio'))));
  assert.ok(await player.evaluate(v=>!v.paused&&v.srcObject.getVideoTracks()[0].readyState==='live'));
  await microphone(true);
  const resume=await packets();
  await eventually('microphone resumes on the same viewer',async()=>(await packets())>resume+10);
  assert.equal((await reports()).length,2);
  await phone.locator('#phone-camera-stop').click();
  await eventually('stop sharing releases camera and mic',()=>phone.evaluate(()=>
    window.cameraReads.flatMap(r=>r.tracks).every(t=>t.readyState==='ended')));
  console.log('PASS live Chat receives microphone packets, can mute, keeps sound through recording stop, and follows holder off/on/stop');
}

async function verifyPreviews(origin,desktop,owner,outsider){
  const foreign=await privateContext(origin,outsider);
  const selected=await pair(origin,desktop,owner,'Studio iPhone');
  const second=await pair(origin,desktop,owner,'Crew Android',true);
  const requestKey=randomUUID();
  const message='Use my iPhone as a camera';
  const reply=await sendChat(desktop,owner,message,8,requestKey);
  const link=previewLink(reply,origin);
  assert.ok(!reply.actions.some(action=>action.type==='phone_live_stream'),'a camera request has no live-stream action before the holder consents');
  const retry=await sendChat(desktop,owner,message,8,requestKey);
  assert.equal(reply.assistant_message_id,retry.assistant_message_id);
  assert.equal(previewLink(retry,origin).href,link.href);
  const id=link.searchParams.get('camera_session');
  const read=(context,user,conversation_id)=>post(context,editorEndpoint,{action:'camera_status',agent_id:0,conversation_id,session_id:id},user);
  for(const response of [await read(foreign,outsider,10),await read(desktop,owner,9)]) {
    assert.ok(response.status===403 || response.status===404 || (response.body.ok && !response.body.camera),'camera is private to the original owner and conversation');
    assert.ok(!response.body.camera?.offer_sdp && !response.body.camera?.answer_sdp);
  }
  assert.equal(success(await post(second.context,holderEndpoint,{action:'camera_status'}),'second phone').camera,null);
  const wrong=await post(second.context,holderEndpoint,{action:'camera_start',session_id:id});
  assert.ok([403,404,409].includes(wrong.status),'a second paired phone cannot respond as the selected camera');
  const editor=await desktop.newPage();
  await editor.goto(link.href);
  await editor.locator('#phoneCameraPreview').waitFor();
  const start=selected.phone.locator('#phone-camera-start');
  await start.waitFor({timeout:20000});
  assert.equal(await selected.phone.evaluate(()=>window.cameraReads.length),0,'owner request and opening the preview must leave the physical camera idle');
  assert.equal(await editor.locator('#phoneCameraPreviewVideo').evaluate(v=>v.srcObject),null);
  await start.click();
  await movingPreview(editor);
  const readConstraints=await selected.phone.evaluate(()=>window.cameraReads.map(r=>({audio:r.options.audio,tracks:r.tracks.map(t=>t.kind)})));
  assert.deepEqual(readConstraints,[{audio:false,tracks:['video']}]);
  // Keep the peer and both signaling clients connected while interrupting only outgoing frames.
  // A transport heartbeat would keep the frozen picture labeled live indefinitely.
  await selected.phone.evaluate(async () => {
    const peer = window.cameraPeers.find(connection => connection.connectionState === 'connected');
    const sender = peer?.getSenders().find(sender => sender.track?.kind === 'video');
    if (!sender) throw Error('No connected video sender');
    await sender.replaceTrack(null);
  });
  await editor.locator('#phoneCameraPreview[data-state="stalled"]').waitFor({timeout:15000});
  const hiddenFrame=await editor.locator('#phoneCameraPreviewVideo').evaluate(video=>
    !video.srcObject || video.hidden || getComputedStyle(video).opacity==='0' || getComputedStyle(video).display==='none');
  assert.ok(hiddenFrame,'a stalled private camera must hide the frozen frame');
  assert.equal(await selected.phone.evaluate(()=>window.cameraPeers.some(peer=>peer.connectionState==='connected')),true,
    'the test interrupts frame delivery independently of connection health');
  await movingPreview(editor);
  assert.deepEqual(await selected.phone.evaluate(()=>[window.cameraReads.length,window.cameraPeers.length,
    window.cameraReads[0].tracks[0].readyState]),[1,2,'live'],'rebuild one peer with the same approved camera');
  await eventually('real preview shows measured quality',async()=>/\d+ fps|\d+p/.test(await editor.locator('#phoneCameraPreviewStatus').textContent()));
  console.log('PASS frozen video recovered on the original grant with fresh decoded frames and measured quality.');
  assert.equal(await second.phone.locator('#phone-camera-start').isVisible(),false);
  await selected.phone.locator('#phone-camera-stop').click();
  await ended(editor,selected.phone);
  const activity=success(await post(desktop,'/api/chat.php',{action:'activity',phone_updates:true,conversation_id:8,
    agent_context:{user_agent_id:0}},owner),'stop announcement');
  assert.ok(activity.phone_updates.some(update=>/ended for Studio iPhone/i.test(update.speech)),
    'private Chat confirms which camera stopped');
  // Render the installed private Chat, including its account and media menus, for the reconnect.
  const chatSchema=fileURLToPath(new URL('./fixtures/phone-camera-chat-shell.sql',import.meta.url));
  execFileSync(php,['-r',"(new PDO('sqlite:'.$argv[1]))->exec(file_get_contents($argv[2]));",
    path.join(temp,'data.sqlite'),chatSchema]);
  const ownerChat=await desktop.newPage();
  await ownerChat.goto('/chat.php?agent=system&conversation_id=8');
  await ownerChat.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.()?.conversation===8);
  const chatEndpoint=await ownerChat.evaluate(()=>new URL(window.STONEFELLOW_CHAT.endpoint,location.href).href);
  async function typeCameraRequest(text) {
    await ownerChat.locator('#chatInput').fill(text);
    const [response]=await Promise.all([
      ownerChat.waitForResponse(response=>{
        const request=response.request();
        if (response.url()!==chatEndpoint || request.method()!=='POST') return false;
        const payload=request.postDataJSON();
        return payload?.action==='send' && payload.message===text;
      }),
      ownerChat.locator('#sendChatButton').click()
    ]);
    return success({status:response.status(),body:await response.json()},'camera request in the Chat composer');
  }
  const choice=await typeCameraRequest('Request a camera');
  assert.match(choice.answer,/Studio iPhone/i);
  assert.match(choice.answer,/Crew Android/i);
  await ownerChat.locator('#chatThread .message.assistant').filter({hasText:'Crew Android'}).last().waitFor();
  assert.equal(success(await post(second.context,holderEndpoint,{action:'camera_status'}),'pending phone choice').camera,null);
  const nextLink=previewLink(await typeCameraRequest('Studio iPhone'),origin);
  await ownerChat.locator('#chatThread a').filter({hasText:'Open private camera preview'})
    .and(ownerChat.locator('[href*="'+nextLink.searchParams.get('camera_session')+'"]')).waitFor();
  assert.equal(await ownerChat.getByRole('button',{name:'Show live stream',exact:true}).count(),0,
    'neither the pending camera request nor the earlier ended session offers a live stream');
  await ownerChat.close();
  assert.notEqual(nextLink.searchParams.get('camera_session'),id,'restart uses a fresh session on the existing pairing');
  await selected.context.addCookies([{name:'PHPSESSID',value:owner.session,url:origin,httpOnly:true,sameSite:'Lax'}]);
  await selected.phone.goto('/chat.php?agent=system&conversation_id=9');
  await selected.phone.waitForFunction(()=>window.STONEFELLOW_CHAT_CONTINUITY?.phoneCameraScope?.()?.conversation===9);
  assert.equal(await start.isVisible(),false,'a different conversation cannot activate the handset camera');
  await selected.phone.goto('/chat.php?agent=system&conversation_id=8');
  await editor.goto(nextLink.href);
  await start.waitFor({timeout:20000});
  assert.equal(await selected.phone.evaluate(()=>window.cameraReads.length),0,'opening the originating private Chat requires fresh consent');
  assert.equal(await start.evaluate(button=>Boolean(button.closest('#chatThread .message.assistant'))),true,
    'the phone holder can act inside the original assistant announcement');
  await start.click();
  await movingPreview(editor);
  let interruptedStop=false;
  await editor.route('**/api/phone-camera-v1.php', async route=>{
    if (!interruptedStop && route.request().postDataJSON()?.action === 'camera_stop') {
      interruptedStop=true;
      return route.abort('internetdisconnected');
    }
    return route.continue();
  });
  await editor.locator('#phoneCameraPreviewStop').click();
  await editor.getByRole('button',{name:'Retry stop'}).waitFor();
  assert.equal(interruptedStop,true);
  assert.equal(await editor.locator('#phoneCameraPreviewVideo').evaluate(v=>v.srcObject),null,
    'the local receiver stops immediately while the stop message is retried');
  await editor.getByRole('button',{name:'Retry stop'}).click();
  await ended(editor,selected.phone);
  assert.equal(await second.phone.evaluate(()=>window.cameraReads.length),0,'the other paired handset never opened its camera');
  const device=success(await post(selected.context,holderEndpoint,{action:'status'}),'pairing after private preview').device;
  assert.equal(device.id,selected.device.id);
  assert.equal(device.allow_location,false);
  assert.equal(device.latitude,null);
  // Enter via the phone's app menu with only the existing pairing cookie.
  await selected.context.clearCookies({name:'PHPSESSID'});
  await selected.phone.goto('/phone-location.php');
  await selected.phone.getByRole('tab',{name:'Chat',exact:true}).click();
  await selected.phone.locator('#phone-apps-toggle').click();
  await selected.phone.locator('#phone-app-camera').click();
  assert.equal(await selected.phone.evaluate(()=>window.cameraReads.length),0,'opening Camera leaves the sensor idle');
  await selected.phone.locator('#phone-camera-local').click();
  await selected.phone.waitForFunction(()=>document.querySelector('#phone-camera-preview')?.videoWidth>0);
  assert.equal(success(await post(selected.context,holderEndpoint,{action:'camera_status'}),'local preview').camera,null);
  const prepared=selected.phone.waitForResponse(r=>new URL(r.url()).pathname===holderEndpoint && r.request().postDataJSON()?.action==='camera_prepare');
  await selected.phone.locator('#phone-camera-start').click();
  const {camera}=await (await prepared).json();
  assert.ok(camera?.conversation_id>0,'the pairing determines the destination');
  await selected.phone.locator('#phone-camera-stop').waitFor();
  await eventually('the phone offers its video to the private editor',async()=>{
    const state=success(await post(desktop,editorEndpoint,{action:'camera_status',agent_id:camera.agent_id,
      conversation_id:camera.conversation_id,session_id:camera.session_id},owner),'private editor status');
    return Boolean(state.camera?.offer_sdp);
  });
  const selfLink=previewLink(await sendChat(desktop,owner,'Phone camera status',camera.conversation_id),origin,camera.conversation_id);
  assert.equal(selfLink.searchParams.get('camera_session'),camera.session_id);
  await editor.goto(selfLink.href);
  await movingPreview(editor);
  const mapContext=await privateContext(origin,owner);
  const map=await mapContext.newPage();
  await map.goto('/phone-tracking.php');
  await map.locator('#phone-selector').click();
  await map.locator('#phone-devices [data-focus="'+selected.device.id+'"]').click();
  assert.equal(await map.locator('.phone-map-marker').count(),0,'sharing a camera cannot reveal an unshared location');
  await openMapPreview(map,map.locator('#phone-detail [data-action="open_stream"]'));
  const startActivity=success(await post(desktop,chatEndpoint,{action:'activity',phone_updates:true,after_id:1,
    conversation_id:camera.conversation_id,agent_context:{user_agent_id:camera.agent_id}},owner),'holder start announcement');
  const receipt=startActivity.phone_updates.find(update=>update.conversation_id===camera.conversation_id &&
    /Studio iPhone started sharing/i.test(update.speech));
  assert.deepEqual(receipt?.actions,[{type:'phone_live_stream',label:'Show live stream',session_id:camera.session_id,
    device_id:selected.device.id,agent_id:camera.agent_id,conversation_id:camera.conversation_id}],
    'the owner receives the named start announcement with this phone and conversation');
  const chatContext=await privateContext(origin,owner);
  const chat=await chatContext.newPage();
  await chat.goto('/chat.php?agent='+(camera.agent_id || 'system')+'&conversation_id='+camera.conversation_id);
  const announcement=chat.locator('#chatThread .message.assistant').filter({hasText:/Studio iPhone started sharing/i});
  await openChatStream(chat,announcement);
  await screenshot(chat,'owner-chat-live-stream');
  await movingPreview(editor);
  await decodedVideo(map.locator('.vp3-footer-stream video'));
  await chat.getByRole('button',{name:'Close stream',exact:true}).click();
  const chatVideoCleared=()=>chat.locator('.vp3-footer-stream video').evaluateAll(videos=>videos.every(video=>!video.srcObject));
  await eventually('closing the Chat footer stream releases its receiver',chatVideoCleared);
  await movingPreview(editor);
  await decodedVideo(map.locator('.vp3-footer-stream video'));
  await openChatStream(chat,announcement);
  assert.equal(await selected.phone.evaluate(()=>window.cameraReads.length),1,'all three private viewers share the holder’s one authorized camera capture');
  const submittedClip=await verifyRecording(chat,selected,second,foreign);
  await selected.phone.locator('#phone-camera-stop').click();
  await ended(editor,selected.phone);
  await mapPreviewCleared(map);
  await eventually('holder stop clears the Chat footer video',chatVideoCleared);
  await chat.reload();
  const receiptLink=chat.locator('#chatThread').getByRole('link',{name:'Open submitted recording',exact:true});
  await receiptLink.waitFor({timeout:20000});
  assert.equal(await receiptLink.evaluate(link=>link.href),new URL(submittedClip,chat.url()).href,
    'the owner can reopen the submitted take from the private Chat after live sharing ends');
  await chatContext.close();
  await mapContext.close();
  assert.equal(await second.phone.evaluate(()=>window.cameraReads.length),0);
  console.log('PASS private camera: two existing pairings, scoped Chat request, real decoded WebRTC video, stalled media on a connected peer, named stop announcement, fresh consent on reconnect and editor stop.');
  console.log('PASS owner Chat camera: the holder’s start announcement opens decoded video at the shared footer, closing and reopening preserves map and editor streams, and holder stop clears all three viewers.');
  console.log('PASS per-camera recording: holder approval, local playback and download, replacement take, explicit submission, and byte-identical delivery only to the owner.');
  await verifyMapMarker(origin,desktop,owner,second);
  console.log('PASS phone map camera: only the streaming marker opens a private moving preview, concurrent editor video survives closing and reopening the popup, and revocation clears both viewers.');
}

try {
  const [owner, outsider]=seedSite();
  const origin=await startSite();
  browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
    args:['--use-fake-device-for-media-stream','--use-fake-ui-for-media-stream']});
  const desktop=await privateContext(origin,owner);
  if(process.argv.includes('--receipts'))await quickShareHistory(origin,desktop,owner);
  else await verifyPreviews(origin,desktop,owner,outsider);
} catch (error) {
  for (const [index,page] of (browser?.contexts().flatMap(context=>context.pages())||[]).entries()) {
    try {
      console.error('Camera failure page '+index,await page.evaluate(()=>({path:location.pathname,
        views:[...document.querySelectorAll('#phoneCameraPreview,#phone-camera-panel,.vp3-footer-stream')].map(node=>({id:node.id,state:node.dataset.state,text:node.innerText})),
        peers:window.cameraPeers?.map(peer=>({connection:peer.connectionState,ice:peer.iceConnectionState,signaling:peer.signalingState})),
        tracks:window.cameraReads?.flatMap(read=>read.tracks.map(track=>({kind:track.kind,state:track.readyState})))
      })));
      await screenshot(page,'camera-failure-'+index);
    } catch {}
  }
  if (serverErrors) console.error(serverErrors.slice(-2500));
  throw error;
} finally {
  if (browser) await browser.close();
  if (server && server.exitCode===null) { const closed=new Promise(resolve=>server.once('close',resolve)); server.kill(); await closed; }
  rmSync(temp,{recursive:true,force:true});
}
