import {openPhoneApp} from './fixtures/phone-navigation-v1.mjs';
import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {fileURLToPath} from 'node:url';
import {randomUUID} from 'node:crypto';
import {createRequire} from 'node:module';
import {setTimeout as delay} from 'node:timers/promises';
import {preparePhoneSite,localPort} from './fixtures/phone-site-v1.mjs';
const {chromium}=createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE||'playwright');
const repo=fileURLToPath(new URL('..',import.meta.url)),php=process.env.VP3_PHP_BINARY||'php';
const root=mkdtempSync(tmpdir()+'/phone-chat-video-'),site=root+'/web',sessions=root+'/sessions';
let server,browser,errors='',checks=0;
const check=(v,label)=>{assert.ok(v,label);console.log('PASS '+label);checks++;};
try{
 const users=preparePhoneSite(repo,site,sessions,php),owner=users[0];
 // Simulate a shared host where the detached PHP launcher is unavailable.
 rmSync(site+'/phone-live-scene-worker-v1.php');
 const sql=code=>execFileSync(php,['-r',`$p=new PDO('sqlite:'.$argv[1]);$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);${code}`,root+'/data.sqlite'],{encoding:'utf8'});
 sql("$p->exec('CREATE TABLE user_media_assets(id INTEGER PRIMARY KEY,user_id INTEGER,media_type TEXT,title TEXT,mime_type TEXT,file_path TEXT,file_size INTEGER,duration_seconds REAL,source TEXT,metadata_json TEXT,created_at TEXT,updated_at TEXT)');$p->exec(\"CREATE TABLE video_editor_projects(id INTEGER PRIMARY KEY,user_id INTEGER,title TEXT,settings_json TEXT,timeline_json TEXT,created_at TEXT,updated_at TEXT)\");$p->exec(\"INSERT INTO video_editor_projects VALUES(1,1,'Original project','{}','[]',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)\");");
 const origin='http://127.0.0.1:'+await localPort();server=spawn(php,['-d','session.save_path='+sessions,'-d','display_errors=0','-S',origin.slice(7),'-t',site],{stdio:['ignore','ignore','pipe']});
 server.stderr.on('data',b=>{if(/Fatal error|Parse error|Uncaught|Warning:/.test(String(b)))errors+=b;});
 for(let i=0;i<100;i++){try{if((await fetch(origin+'/health.txt')).ok)break;}catch{}await delay(50);}
 async function ownerCall(action,fields={},headers={}){
  const response=await fetch(origin+'/api/phone-tracking-v1.php',{method:'POST',headers:{'Content-Type':'application/json',Cookie:'PHPSESSID='+owner.session,'X-VP3-Working-Attention':owner.binding,...headers},body:JSON.stringify({action,csrf_token:owner.csrf,...fields})});
  return {status:response.status,...await response.json()};
 }
 const invite=await ownerCall('invite',{request_id:randomUUID()});assert.equal(invite.ok,true);
 const response=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action:'claim',invite:invite.invite,name:'Camera phone'})});
 const claim=await response.json();assert.equal(claim.ok,true);const cookie=response.headers.getSetCookie().find(c=>c.startsWith('vp3_phone_device_v1=')).split(';')[0];
 await ownerCall('approve',{device_id:claim.device.id,generation:claim.device.generation,request_id:randomUUID(),allow_location:false});
 async function holder(action,fields={},headers={}){const response=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1',Cookie:cookie,...headers},body:JSON.stringify({action,...fields})});
  return {status:response.status,...await response.json()};}
 let device=(await holder('status')).device;const binding={device_id:device.id,generation:device.generation};
 assert.equal((await ownerCall('editor_access',{...binding,expected_revision:0,enabled:true})).ok,true);
 browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,args:['--allow-loopback-in-peer-connection','--disable-features=WebRtcHideLocalIpsWithMdns','--use-fake-device-for-media-stream','--use-fake-ui-for-media-stream','--no-sandbox']});
 const phone=await browser.newContext({viewport:{width:390,height:844},permissions:['camera','microphone']});
 await phone.addCookies([{name:'vp3_phone_device_v1',value:cookie.split('=')[1],domain:'127.0.0.1',path:'/api/phone-location-v1.php',httpOnly:true,sameSite:'Strict'}]);
 const page=await phone.newPage();
 await page.addInitScript(()=>{
   window.mics=[];
   const get=navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
   navigator.mediaDevices.getUserMedia=async options=>{
     if(options.audio&&window.rejectMic)throw new DOMException('Permission denied','NotAllowedError');
     const stream=await get(options);
     window.mics.push(...stream.getAudioTracks());
     return stream;
   };
 });
 page.setDefaultTimeout(12000);
 await page.goto(origin+'/phone-location.php');
 await openPhoneApp(page,'chat');
 const chooser=page.waitForEvent('filechooser');
 await page.getByRole('button',{name:'Attach video'}).click();
 await (await chooser).setFiles(repo+'/tests/fixtures/phone-camera-recording-vp8.webm');
 await page.locator('#clip-review[open]').waitFor();
 await page.locator('#clip-caption').fill('Out by the front gate');
 check(sql('echo $p->query("SELECT COUNT(*) FROM user_media_assets")->fetchColumn();')==='0','selecting and previewing an attachment sends nothing');
 await page.route('**/*media_submit=1',async route=>{await route.fetch();await route.abort('failed');},{times:1});
 await page.locator('#clip-send').click();
 await page.getByText(/Tap Send to Chat to retry/).waitFor();
 await page.locator('#clip-send').click();
 await page.getByText('Sent to private Agent Chat.').waitFor();
 const receipt=()=>JSON.parse(sql('echo json_encode($p->query("SELECT s.asset_id,s.conversation_id,t.answer FROM vp3_phone_chat_turns_v1 t JOIN vp3_phone_media_submissions_v1 s ON s.receipt_id=t.assistant_message_id ORDER BY s.asset_id")->fetchAll(PDO::FETCH_ASSOC));'));
 const rows=receipt();
 check(rows.length===1&&rows[0].answer==='Camera phone sent a video.\nOut by the front gate','lost receipt and retry produce one labeled, captioned post');
 const assetUrl=origin+'/media-library-file-v86.php?id='+rows[0].asset_id;
 check((await page.request.get(assetUrl)).status()===403,'paired browser cannot read private owner media');
 const ownerContext=await browser.newContext();
 await ownerContext.addCookies([{name:'PHPSESSID',value:owner.session,url:origin}]);
 const ownerPage=await ownerContext.newPage();
 check((await ownerPage.request.get(assetUrl,{headers:{Range:'bytes=0-15'}})).status()===206,'signed-in owner can seek the saved media');
 await ownerPage.goto(origin+'/health.txt');
 await ownerPage.evaluate(url=>{const video=document.createElement('video'); video.controls=true;video.src=url;document.body.append(video);},assetUrl);
 await ownerPage.waitForFunction(()=>document.querySelector('video')?.videoWidth>0);
 check(true,'Chromium decodes the video from owner storage');
 await page.locator('#clip-discard').click();
 await page.locator('#phone-apps-toggle').click();
 await page.locator('#phone-app-camera').click();
 await page.locator('#phone-camera-start').click();
 await page.waitForFunction(()=>!document.getElementById('clip-controls').hidden);
 const cid=Number(rows[0].conversation_id);
 const settings=page.locator('#phone-app-settings');
 const openSettings=()=>page.getByRole('button',{name:'Camera settings'}).click();
 const doneSettings=()=>settings.getByRole('button',{name:'Done'}).click();
 check(!await page.locator('#clip-mic').isVisible()&&!await page.locator('#phone-camera-editor').isVisible()&&
   !await page.locator('#phone-camera-title').isVisible()&&!await page.locator('#phone-camera-scene-note').count(),
   'no header, microphone, Editor or explanatory banner on the camera surface');
 for(const [width,height] of [[320,568],[390,844],[844,390]]){
   await page.setViewportSize({width,height});
   const fits=await page.evaluate(()=>{
     const rect=id=>document.querySelector(id).getBoundingClientRect();
     const view=rect('#phone-camera-preview'),close=rect('#phone-camera-close'),badge=rect('#phone-camera-mode');
     const footer=rect('.camera-toolbar'),gear=rect('#phone-camera-settings'),record=rect('#clip-record'),stop=rect('#phone-camera-stop');
     return view.top===0&&view.left===0&&view.width===innerWidth&&Math.abs(view.bottom-footer.top)<1&&
       close.left<32&&close.top<32&&close.width>=44&&close.right<badge.left&&
       gear.right<record.left&&record.right<stop.left&&stop.right<=innerWidth&&record.top>=footer.top&&
       Math.abs(footer.bottom-innerHeight)<1&&document.getElementById('phone-camera').scrollHeight<=innerHeight;
   });
   check(fits,'edge-to-edge preview, separated controls and bottom dock at '+width+'×'+height);
 }
 await page.setViewportSize({width:390,height:844});
 await openSettings();
 check(await settings.locator('#phone-camera-editor').isVisible()&&!await settings.locator('#clip-mic').isChecked(),
   'camera settings include authorized Editor uploads and microphone defaults off');
 await page.evaluate(()=>window.rejectMic=true);
 await settings.locator('#clip-mic').click();
 await page.waitForFunction(()=>!document.getElementById('clip-mic').checked);
 check(await page.locator('#phone-camera-audio-status').textContent()==='Microphone permission denied. Video only.'&&
   await page.evaluate(()=>document.getElementById('phone-camera-preview').srcObject.getVideoTracks()[0].readyState==='live'),
   'a denied microphone returns to video with a clear explanation');
 await page.evaluate(()=>window.rejectMic=false);
 await settings.locator('#clip-mic').check();
 await doneSettings();
 await page.locator('#clip-record').click();
 await page.getByText('Recording with microphone audio.').waitFor();
 const captured=()=>JSON.parse(sql('echo json_encode($p->query("SELECT kind,source_id,frames FROM vp3_phone_video_scenes_v1 ORDER BY kind,source_id")->fetchAll(PDO::FETCH_ASSOC));'));
 for(let i=0;i<40&&!captured().find(job=>job.kind==='live'&&job.frames);i++)await delay(150);
 const liveJob=captured().find(job=>job.kind==='live');
 check(liveJob?.frames&&await page.locator('#phone-camera-preview').getAttribute('data-scene-source')===liveJob.source_id,'a live session automatically supplies pixels from its own tagged element');
 const state=()=>JSON.parse(sql(`echo json_encode($p->query("SELECT state,attempts,next_at,created_at,frames FROM vp3_phone_video_scenes_v1 WHERE kind='live' AND source_id='${liveJob.source_id}'")->fetch(PDO::FETCH_ASSOC));`));
 check(Object.keys(JSON.parse(liveJob.frames)).length===1&&Number(state().next_at)-Number(state().created_at)<20,
   'one accepted live snapshot becomes immediately eligible without the export worker');
 const invite2=await ownerCall('invite',{request_id:randomUUID()});
 const claimReply=await fetch(origin+'/api/phone-location-v1.php',{method:'POST',headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},body:JSON.stringify({action:'claim',invite:invite2.invite,name:'Second phone'})});
 const claim2=await claimReply.json();
 const cookie2=claimReply.headers.getSetCookie().find(c=>c.startsWith('vp3_phone_device_v1=')).split(';')[0];
 assert.equal((await ownerCall('approve',{device_id:claim2.device.id,generation:claim2.device.generation,request_id:randomUUID(),allow_location:false})).ok,true);
 const secondBind={device_id:claim2.device.id,generation:(await holder('status',{}, {Cookie:cookie2})).device.generation};
 sql(`$p->prepare("INSERT OR REPLACE INTO vp3_paired_phone_threads_v1(device_id,owner_user_id,agent_id,conversation_id) VALUES(?,1,0,?)")->execute(['${secondBind.device_id}',${cid}]);`);
 const requested2=await holder('camera_prepare',{device_id:secondBind.device_id},{Cookie:cookie2});
 assert.ok(requested2.camera?.session_id,JSON.stringify(requested2));
 const secondId=requested2.camera.session_id;
 assert.equal((await holder('camera_start',{session_id:secondId},{Cookie:cookie2})).ok,true);
 const ownFrame=await page.evaluate(()=>{const canvas=document.createElement('canvas');canvas.width=64;canvas.height=48;
   const ctx=canvas.getContext('2d');ctx.fillStyle='#ff00ff';ctx.fillRect(0,0,64,48);return canvas.toDataURL('image/jpeg');});
 assert.notEqual(ownFrame,Object.values(JSON.parse(liveJob.frames))[0]);
 const beforeRetry=state();
 const repeated=await holder('video_scene_frame',{...binding,kind:'live',source_id:liveJob.source_id,offset_ms:1,image:ownFrame});
 check(repeated.accepted&&state().frames===beforeRetry.frames&&state().next_at===beforeRetry.next_at,
   'a second or retried screenshot cannot replace the pending image or change its deadline');
 const frame2={...secondBind,kind:'live',source_id:secondId,offset_ms:0,image:ownFrame};
 check((await holder('video_scene_frame',frame2,{Cookie:cookie2})).ok,'a second phone can share in the same Chat while the first stream is live');
 check((await holder('video_scene_frame',{...frame2,...binding})).status===403,'one paired phone cannot supply frames for the other live session');
 await holder('camera_stop',{session_id:secondId},{Cookie:cookie2});
 await delay(1500);
 await page.locator('#clip-record').click();
 await page.locator('#clip-review[open]').waitFor();
 check(await page.evaluate(()=>{
   const video=document.getElementById('phone-camera-preview');
   return video.muted&&video.srcObject.getAudioTracks().length===0&&video.srcObject.getVideoTracks()[0].readyState==='live'
     &&window.mics.length===1&&window.mics[0].readyState==='live'&&window.mics[0].enabled;
 }),'ending a recording keeps the shared mic live and the local monitor muted');
 const download=page.waitForEvent('download');
 await page.locator('#clip-save').click();check(/\.(mp4|webm)$/.test((await download).suggestedFilename()),'save to phone offers a video download');
 await page.keyboard.press('Escape');
 await page.locator('#phone-camera-stop').click();
 check(await page.evaluate(()=>window.mics.every(track=>track.readyState==='ended')&&!document.getElementById('clip-mic').checked),
   'ending the share releases microphone hardware and resets consent');
 await page.locator('#phone-camera-close').click();
 await page.locator('#clip-attach').click();
 await page.locator('#clip-send').click();
 await page.getByText('Sent to private Agent Chat.').waitFor();
 check(receipt().length===2&&Number(receipt()[1].conversation_id)===cid,'a recorded clip can be sent to the original private chat after sharing stops');
 for(let i=0;i<45&&!captured().some(job=>job.kind==='upload'&&Object.keys(JSON.parse(job.frames||'{}')).length===3);i++)await delay(120);
 const uploadJob=captured().find(job=>job.kind==='upload'&&Object.keys(JSON.parse(job.frames||'{}')).length===3);
 check(!!uploadJob,'a sent video automatically supplies three timestamped frames without playing its review');
 const sample=Object.values(JSON.parse(uploadJob.frames))[0];
 check((await holder('video_scene_frame',{...binding,kind:'live',source_id:liveJob.source_id,offset_ms:0,image:sample})).status===409,'an ended stream cannot supply additional frames');
 check((await holder('video_scene_frame',{...binding,kind:'upload',source_id:liveJob.source_id,offset_ms:0,image:sample})).status===403,'a live reference cannot impersonate an upload');
 const firstAttempt=await holder('video_scene_frame',{...binding,kind:'upload',source_id:uploadJob.source_id,offset_ms:73,image:sample},{Cookie:''});
 check(firstAttempt.status===401,'another browser needs the paired credential to supply frames');
 // Simulate closing the phone immediately after upload. The worker decodes the stored file.
 sql(`$p->prepare("UPDATE vp3_phone_video_scenes_v1 SET frames=NULL WHERE source_id=? AND kind='upload'")->execute(['${uploadJob.source_id}']);$p->exec("UPDATE vp3_phone_video_scenes_v1 SET next_at=0");`);
 const calls=execFileSync(php,['-d','display_errors=stderr','-d','error_reporting=22527','-r',`
 require $argv[1].'/includes/bootstrap.php';require_once $argv[1].'/includes/phone-tracking-chat-v1.php';
 $row=db()->query("SELECT * FROM vp3_phone_video_scenes_v1 WHERE kind='upload' AND frames IS NULL LIMIT 1")->fetch(PDO::FETCH_ASSOC);
 [,,$asset]=vp3_scene_source_v1(db(),$row);
 try{if(!vp3_scene_file_frames_v1($row,$asset))throw new RuntimeException('No worker video frames');}catch(Throwable $e){fwrite(STDERR,$e->getMessage().' '.($e->getPrevious()?->getMessage()??''));exit(1);}
 $calls=0;
 $provider=static function($prompt,$images,$user)use(&$calls){
   if((int)$user['id']!==1||!str_contains($prompt,'weather')||!$images||count($images)>3)throw new LogicException('Invalid observation');
   foreach($images as $image)if(!getimagesizefromstring(base64_decode(explode(',',$image,2)[1])))throw new LogicException('Invalid frame');
   $calls++;$dimensions=getimagesizefromstring(base64_decode(explode(',',$images[0],2)[1]));
   return ['ok'=>true,'answer'=>'Test observation from '.count($images).' chronological frames. Sample '.$dimensions[0].'x'.$dimensions[1].'.'];
 };
 foreach([1,2] as $n){
   if(!vp3_scene_live_work_v1(db(),null,$provider)||$calls!==$n)throw new LogicException('Live recovery did not claim one session');
 }
 if(vp3_scene_live_work_v1(db(),null,$provider))throw new LogicException('Live recovery touched an upload or repeated a report');
 while(vp3_scene_work_v1(db(),$provider)){}
 echo $calls;`,site],{encoding:'utf8'});
 check(calls==='4','the owner agent receives four separate vision requests for two streams and two uploads');
 const results=JSON.parse(sql('echo json_encode($p->query("SELECT j.kind,j.source_id,j.frames,j.state,t.answer,t.map_device_id FROM vp3_phone_video_scenes_v1 j JOIN vp3_phone_chat_turns_v1 t ON t.assistant_message_id=j.message_id")->fetchAll(PDO::FETCH_ASSOC));'));
 check(results.length===4&&results.every(r=>r.state==='done'&&r.frames===null&&r.source_id===r.map_device_id&&r.answer.includes('Agent Eyes · '+(r.source_id===secondId?'Second phone':'Camera phone'))&&r.answer.includes('Test observation')),'each source gets one durable private Chat reply and releases its sampled images');
 check(results.every(r=>r.answer.includes('Sample 64x48.')===(r.source_id===secondId)),'only the second stream’s Chat reply refers to its distinctive frame');
 await page.locator('#clip-discard').click();
 await page.locator('#phone-apps-toggle').click();
 await page.locator('#phone-app-camera').click();
 await openSettings();
 await settings.locator('#phone-camera-editor').click();
 await page.locator('#phone-editor').waitFor({state:'visible'});
 check(!await settings.isVisible()&&!await page.locator('#phone-camera').isVisible(),'Editor opens from settings after closing both camera dialogs');
 check(!errors,errors||'no PHP warnings');
} finally {
 await browser?.close();server?.kill();rmSync(root,{recursive:true,force:true});
}
