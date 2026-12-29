import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {execFileSync} from 'node:child_process';
import {resolve} from 'node:path';
// Standalone endurance check. No user camera, account or microphone is opened.
const staged=process.env.VP3_MP_TEST_DIR;
assert(staged,'Set VP3_MP_TEST_DIR to the pinned motion fixtures');
const seconds=Number(process.argv[2]||900);
assert(Number.isInteger(seconds)&&seconds>=10&&seconds<=1800);
const video=resolve(staged,'test-stream-r7.y4m');
const read=file=>readFile(new URL('../'+file,import.meta.url));
const sha=data=>createHash('sha256').update(data).digest('hex');
function resident(){
 // Restrict this Linux probe to the processes launched by the current test.
 const entries=execFileSync('ps',['-eo','pid=,ppid=,comm=,rss=,args='],{encoding:'utf8',maxBuffer:4*1024*1024})
   .split('\n').map(s=>s.trim().split(/\s+/));
 const children=new Set([process.pid]);
 for(let previous=0;previous!==children.size;){
  previous=children.size;
  for(const [pid,ppid] of entries)if(children.has(+ppid))children.add(+pid);
 }
 const processes=entries.filter(([pid,,app])=>children.has(+pid)&&/^(chrome|chromium|headless_shell)/.test(app))
  .map(([pid,parent,,rss,...args])=>({pid:+pid,parent:+parent,kib:+rss,
   role:args.find(a=>a.startsWith('--type='))?.slice(7)||'browser'}));
 const rss=processes.map(p=>p.kib);
 return {largest_kib:Math.max(0,...rss),total_kib:rss.reduce((a,b)=>a+b,0),processes};
}
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined,args:['--no-sandbox','--use-fake-device-for-media-stream','--use-fake-ui-for-media-stream','--use-file-for-fake-video-capture='+video]});
try{
 const base='https://motion.test/';
 const page=await browser.newPage({viewport:{width:1280,height:844}});
 const bad=[],errors=[];
 let useReal=false;
 page.on('pageerror',e=>errors.push(String(e)));
 await page.route('**/*',async r=>{
  const url=new URL(r.request().url()),path=url.pathname.slice(1);
  const send=(data,type)=>r.fulfill({body:data,contentType:type});
  if(url.href===base)return send('<body><canvas id="sample"></canvas><main id="chatThread"></main></body>','text/html');
  if(url.origin+'/'!==base||r.request().method()!=='GET'){bad.push(path);return r.abort()}
  if(path==='assets/mediapipe/face_landmarker.task')return send(useReal?await read(path):'bad model','application/octet-stream');
  if(useReal&&path==='assets/mediapipe/hand_landmarker.task')return send(await read(path),'application/octet-stream');
  if(useReal&&path==='right_hands.jpg')return send(await readFile(staged+'/right_hands.jpg'),'image/jpeg');
  if(useReal&&path==='portrait.jpg')return send(await readFile(staged+'/portrait.jpg'),'image/jpeg');
  if((path.startsWith('assets/mediapipe/')||path.startsWith('modules/'))&&!path.includes('..'))return send(await read(path),path.endsWith('.wasm')?'application/wasm':'text/javascript');
  bad.push(path);return r.abort();
 });
 await page.goto(base);
 console.log("IDLE",JSON.stringify(resident()));
 await page.evaluate(async()=>{
  window.m=await import('/modules/ddd-face-r7.js');
  window.life=new AbortController();
 });
 assert.equal(await page.evaluate(()=>m.faceTasks(life.signal).then(()=>false,()=>true)),true);
 console.log('PASS missing or corrupt private pack denied before computing anything');
 {
  useReal=true;
  assert.equal(sha(await readFile(staged+'/portrait.jpg')),'a6f11efaa834706db23f275b6115058fa87fc7f14362681e6abe14e82749de3e');
  assert.equal(sha(await readFile(staged+'/right_hands.jpg')),'4b5134daa4cb60465535239535f9f74c2842aba3aa5fd30bf04ef5678f93d87f');
  // Run the real camera UI against a mock camera and a public model test
  // image. This fixture never uses a person from a user's saved camera data.
  await page.route(base+'**',async r=>{
   const file=new URL(r.request().url()).pathname.slice(1);
   if(r.request().method()!=='GET')return r.fallback();
   if(['agent-orb.css','agent-eyes-core.js','agent-orb-adapter.js','agent-eyes.js'].includes(file))
    return r.fulfill({body:await read(file),contentType:file.endsWith('.css')?'text/css':'text/javascript'});
   if(file==='participants')return r.fulfill({json:{ok:true,profiles:[]}});
   return r.fallback();
  });
  await page.evaluate(async()=>{
   window.STONEFELLOW_NOTIFICATION_CENTER={};window.StonefellowPremiumVoiceV122={};
   window.STONEFELLOW_CHAT={userId:1,agentId:7,profileId:'one'};
   window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,isRestoring:()=>false,conversationId:()=>42,agentId:()=>7};
   window.VP3_ORB_CONFIG={ownerKey:'1',agentId:7,participantsEndpoint:'/participants',eyesEndpoint:'/eyes',csrf:'test'};
   const orig=HTMLVideoElement.prototype.requestVideoFrameCallback,clear=CanvasRenderingContext2D.prototype.clearRect;
   window.stat={ints:[],seen:0,display:0,age:[],gaps:0,frames:0};
   window.inFrame=false;
   HTMLVideoElement.prototype.requestVideoFrameCallback=function(callback){
     return orig.call(this,async(time,meta)=>{
       stat.seen++;
       const t=performance.now();
       if(stat.last)stat.gaps+=Math.max(0,meta.presentedFrames-stat.last-1);
       stat.last=meta.presentedFrames;stat.ts=meta.captureTime??meta.presentationTime??time;
       stat.frames++;
       window.inFrame=true;
       try {await callback(time,meta)} finally {window.inFrame=false;stat.ints.push(performance.now()-t)}
     })
   };
   CanvasRenderingContext2D.prototype.clearRect=function(...args){
      if(inFrame&&this.canvas.hasAttribute('data-you')&&document.querySelector('dialog [data-calibrate]')?.hidden)
        stat.age.push(performance.now()-stat.ts);
      return clear.apply(this,args)
   };
   const req=navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
   window.calls=[];
   navigator.mediaDevices.getUserMedia=async opts=>{calls.push(opts);return window.mockStream=await req(opts)};
   const form=document.createElement('form');form.id='chatForm';form.innerHTML='<textarea id="chatInput"></textarea>';
   document.body.prepend(form);
  });
  await page.addStyleTag({url:base+'agent-orb.css'});
  for(const file of ['agent-eyes-core.js','agent-orb-adapter.js','agent-eyes.js'])await page.addScriptTag({url:base+file});
  await page.evaluate(()=>VP3AgentEyes.open('participants'));
  page.setDefaultTimeout(9500);
  await page.evaluate(async()=>{
   // A separate public two-hand fixture. The face stream remains a single video-only lease.
   const {openHands}=await import('/modules/ddd-hands-r7.js');
   const img=new Image();img.src='/right_hands.jpg';await img.decode();
   window.handImage=await createImageBitmap(img);
   window.handsTask=await openHands(life.signal);
   window.handRead=()=>{
    const f=handsTask.detectForVideo(handImage,performance.now());
    return f.landmarks.length===2&&f.landmarks.every(h=>h.length===21);
   };
   if(!handRead())throw Error('two-hand fixture failed');
   window.copies=0;window.framesOwned=0;window.peakOwned=0;window.retired=0;
   const Native=VideoFrame;
   window.VideoFrame=class extends Native{
    constructor(source){super(source);peakOwned=Math.max(peakOwned,++framesOwned)}
    async copyTo(...args){const l=await super.copyTo(...args);copies++;return l}
    close(){retired++;framesOwned--;super.close()}
   };
  });
  console.log('HANDS',JSON.stringify(resident()));
  await page.click('[data-eyes-selfie]');
  await page.click('dialog [data-face]:enabled');
  await page.click('dialog [data-calibrate]:enabled');
  assert.deepEqual(await page.evaluate(()=>[calls.length,calls[0].audio,document.querySelector('.vp3-avatar-pair input').checked,VP3AgentEyes.isActive()]),[1,false,false,false]);
  await page.check('.vp3-avatar-pair input');
  await page.evaluate(()=>{
    const fn=CanvasRenderingContext2D.prototype.ellipse;
    CanvasRenderingContext2D.prototype.ellipse=function(x,y,w,h,...args){
     if(window.assist&&this.canvas.hasAttribute('data-agent')&&y===78&&h>1)assist.shown++;
     return fn.call(this,x,y,w,h,...args);
    };
  });
  console.log('BEFORE',JSON.stringify(resident()));
  const monitor=await page.context().newCDPSession(page);
  await monitor.send('Performance.enable');
  const memory=[];
  let busy=false;
  const watch=setInterval(async()=>{
    if(busy)return;
    busy=true;
    try{
      const {metrics}=await monitor.send('Performance.getMetrics');
      const heap=await monitor.send('Runtime.getHeapUsage');
      const log=Object.fromEntries(metrics.filter(v=>['TaskDuration','Nodes','JSHeapUsedSize','Frames'].includes(v.name)).map(v=>[v.name,v.value]));
      const state=await page.evaluate(()=>({active:mockStream.active,solved:stat.age.length,calibrated:!!document.querySelector('.vp3-avatar-pair input')?.checked, frames:stat.frames}));
      const rss=resident();
      memory.push(rss.largest_kib);
      console.log('RUNTIME',JSON.stringify({utc:new Date().toISOString(),...rss,...log,...heap,...state}));
      if(!state.calibrated && state.active && await page.locator('dialog [data-calibrate]:visible:enabled').count()){
       console.log('RECALIBRATION_ATTEMPT',new Date().toISOString());
       await page.click('dialog [data-calibrate]:visible:enabled',{timeout:1300});
       await page.check('.vp3-avatar-pair input',{timeout:1300});
       console.log('TEST_RECALIBRATE',new Date().toISOString());
      }
    }catch{console.log('Monitor sample unavailable')}finally{busy=false}
  },10000);watch.unref();
  await page.evaluate(seconds=>window.duration=Number(seconds)*1000,seconds);
  console.log('START',new Date().toISOString());
  const score=await page.evaluate(async()=>{
   const t=performance.now();
   window.assist={hands:0,empty:0,late:0,speech:0,cancel:0,shown:0};
   let key=0;
   const handInterval=setInterval(()=>{
     const a=performance.now();
     if(handRead())assist.hands++;else assist.empty++;
     if(performance.now()-a>100)assist.late++;
   },1100);
   const turn=()=>{
    key+=2;
    const active=VP3AgentEyes.presentation.start({agent_id:7,conversation_id:42,user_message_id:key,assistant_message_id:key+1,role:'assistant'});
    active.boundary();assist.speech++;
    const cancel=key%4===0;setTimeout(()=>{active.stop(!cancel);if(cancel)assist.cancel++},cancel?60:140);
   };
   const speaking=setInterval(turn,5300);
   window.stat={ints:[],seen:0,display:0,age:[],gaps:0,frames:0};
   await new Promise(resolve=>requestAnimationFrame(function track(now){
      stat.display++;
      if(now-t>=window.duration)resolve();else requestAnimationFrame(track)
   }));
   clearInterval(handInterval);clearInterval(speaking);handsTask.close();handImage.close();
   const sec=(performance.now()-t)/1000, rate=n=>+(n/sec).toFixed(2);
   const p95=a=>+a.sort((x,y)=>x-y)[Math.floor(.95*a.length)]?.toFixed(2);
   return {width:innerWidth,seconds:sec,peakOwned,retired,framesOwned,copies,...assist,displayRAF:rate(stat.display),videoFPS:rate(stat.frames),solvedFPS:rate(stat.age.length),solved:stat.age.length,gaps:stat.gaps,age95:p95(stat.age),solve95:p95(stat.ints),calibrated:document.querySelector('.vp3-avatar-pair input')?.checked}
  });
  clearInterval(watch);
  console.log('AFTER',JSON.stringify(resident()));
  console.log('PROFILE',JSON.stringify(score));
  await page.evaluate(()=>{window.stopAt=performance.now();window.mockStream.getVideoTracks()[0].enabled=false});
  await page.waitForFunction(()=>!document.querySelector('.vp3-avatar-pair input')?.checked);
  await page.evaluate(()=>dispatchEvent(new Event('blur')));
  await page.waitForFunction(()=>!mockStream.active&&!document.querySelector('.vp3-avatar-pair'));
  assert.equal(await page.evaluate(()=>framesOwned),0);
  assert.ok(await page.evaluate(()=>!window.mockStream.active&&window.mockStream.getTracks().every(t=>t.readyState==='ended')&&calls.length===1&&!calls[0].audio));
  console.log('RELEASE',JSON.stringify(await page.evaluate(()=>({live:mockStream.active,framesOwned,peakOwned,retired,calls:calls.length,ms:performance.now()-stopAt}))));
  console.log('CLOSED',JSON.stringify(resident()));
  assert.ok(score.copies>0,'No CPU-backed frame reached the reader');
  assert.ok(score.seconds>=seconds&&score.solved>0&&score.peakOwned===1);
  assert.ok(score.framesOwned>=0&&score.framesOwned<=1); // A final copy can be in flight until Stop.
  assert.ok(score.hands>0&&score.speech>0&&score.shown>0);
  assert.ok(memory.filter(n=>n>0).length>=Math.floor(seconds/12));
  assert.ok(Math.max(...memory)<500*1024,'Chromium process exceeded 500 MiB');
  if(seconds>=900){
    const median=a=>a.sort((x,y)=>x-y)[Math.floor(a.length/2)];
    const growth=median(memory.slice(80,89))-median(memory.slice(4,13));
    assert.ok(growth<=32*1024,'Sustained memory growth exceeded 32 MiB');
  }
  console.log('PASS Agent Eyes camera with real landmarking, opt-in, disabled track, release and no microphone capture');
 }
 assert.deepEqual(errors,[]);assert.deepEqual(bad,[]);
}finally{await browser.close()}
