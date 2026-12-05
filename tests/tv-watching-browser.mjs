import {readyHumanFixture} from './helpers/human-ready-fixture-v1.mjs';
// Real Chromium crops -> production PHP/SQLite history. Vision/search are fixtures.
import assert from 'node:assert/strict';import fs from 'node:fs';import os from 'node:os';import path from 'node:path';import net from 'node:net';import http from 'node:http';import {spawn} from 'node:child_process';import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');const tmp=fs.mkdtempSync(path.join(os.tmpdir(),'vp3-tv-browser-'));const probe=net.createServer();await new Promise(r=>probe.listen(0,'127.0.0.1',r));const port=probe.address().port;await new Promise(r=>probe.close(r));
const php=spawn(process.env.PHP_BINARY||'php',['-S',`127.0.0.1:${port}`,'-t',path.resolve('tests/helpers')],{env:{...process.env,VP3_TV_TEST_DB:path.join(tmp,'tv.sqlite')},stdio:['ignore','ignore','pipe']});let phpErrors='';php.stderr.on('data',b=>phpErrors+=b);for(let n=0;n<100;n++){try{if((await fetch(`http://127.0.0.1:${port}/tv-http-v1.php`,{method:'POST',body:JSON.stringify({action:'status'})})).ok)break;}catch(_){}await new Promise(r=>setTimeout(r,50));if(n===99)throw Error(phpErrors);}
let held=null,holdAnalysis=false,heldHistory=null,holdHistory=false,heldScreenStart=null,holdScreenStart=false;const requests=[],screenRequests=[];
const fixture=owner=>`<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="/agent-orb.css"></head><body><h1>TV Watching acceptance</h1><script>
window.captures=[];window.faces=[{box:[230,125,45,60],embedding:Array(32).fill(1)},{box:[20,300,60,80],embedding:Array(32).fill(1)}];window.objects=[{label:'tv',score:.95,box:[160,100,320,180]}];window.events=[];window.chatId=41;window.workbenchOpens=[];window.VP3InitiativeWorkbench={open:(tool,id)=>workbenchOpens.push({tool,id})};
window.VP3_ORB_ADAPTER={ownerKey:'${owner}',chatUrl:'/chat.php',state:()=>({state:'idle'}),busy:()=>true,isMainChat:()=>true,conversationRef:()=>({id:chatId,agent:2}),screenHistory:async(body,{signal}={})=>{const r=await fetch('/screen',{method:'POST',signal,headers:{'Content-Type':'application/json','X-Test-Owner':'${owner}'},body:JSON.stringify(body)});const data=await r.json();if(!r.ok||!data.ok||data.owner_key!=='${owner}')throw Error('Screen account changed.');return data;},cameraAllowed:async()=>true,loadEyesProfiles:async()=>[],recordEyes:async e=>events.push(e),tvRequest:async(body,{keepalive=false}={})=>{const r=await fetch('/tv',{method:'POST',keepalive,headers:{'Content-Type':'application/json','X-Test-Owner':'${owner}'},body:JSON.stringify(body)});const data=await r.json();if(!r.ok||!data.ok)throw Error(data.error||'TV failure');return data;}};
Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async options=>{captures.push(options);const c=document.createElement('canvas');c.width=640;c.height=480;const g=c.getContext('2d');g.fillStyle='rgb(220,20,20)';g.fillRect(0,0,640,480);g.fillStyle='rgb(20,180,40)';g.fillRect(160,100,320,180);g.fillStyle='white';g.fillText('Cheers',250,190);window.tvStream=c.captureStream(2);return tvStream;}}});
</script><script src="/agent-eyes-core.js"></script><script src="/agent-participant-continuity.js"></script><script src="/agent-orb.js"></script><script src="/agent-eyes.js"></script><script src="/agent-tv-watching.js"></script></body></html>`;
const server=http.createServer(async(req,res)=>{try{if(req.url==='/tv'){const chunks=[];for await(const b of req)chunks.push(b);const body=JSON.parse(Buffer.concat(chunks));requests.push(body);const response=await fetch(`http://127.0.0.1:${port}/tv-http-v1.php`,{method:'POST',headers:{'Content-Type':'application/json','X-Test-Owner':req.headers['x-test-owner']||'7'},body:JSON.stringify(body)});const data=await response.json();if(data.account_binding)data.account_binding='cloud:'+data.account_binding.split(':')[1];const text=JSON.stringify(data);if(holdAnalysis&&body.action==='analyze'){holdAnalysis=false;await new Promise(r=>held=r);}if(holdHistory&&body.action==='history'){holdHistory=false;await new Promise(r=>heldHistory=r);}res.writeHead(response.status,{'Content-Type':'application/json'});res.end(text);return;}if(req.url==='/screen'){const chunks=[];for await(const b of req)chunks.push(b);const body=JSON.parse(Buffer.concat(chunks));screenRequests.push(body);const owner=req.headers['x-test-owner'];if(holdScreenStart&&body.action==='start'){holdScreenStart=false;await new Promise(r=>heldScreenStart=r);}const data={ok:true,owner_key:owner};if(body.action==='start')data.session={session_id:body.session_id};if(body.action==='capture')data.capture={capture_id:body.capture_id,session_id:body.session_id};res.setHeader('Content-Type','application/json');res.end(JSON.stringify(data));return;}const name=path.basename(req.url.split('?')[0]);if((name.endsWith('.js')||name.endsWith('.css'))&&fs.existsSync(name)){res.setHeader('Content-Type',name.endsWith('.css')?'text/css':'text/javascript');res.end(fs.readFileSync(name));return;}const owner=new URL(req.url,'http://localhost').searchParams.get('owner')==='8'?'8':'7';res.setHeader('Content-Type','text/html');res.end(fixture(owner));}catch(error){res.writeHead(500,{'Content-Type':'application/json'});res.end(JSON.stringify({ok:false,error:String(error)}));}});await new Promise(r=>server.listen(0,'127.0.0.1',r));const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined,args:['--no-sandbox']});let checks=0;const test=async(name,fn)=>{await fn();checks++;console.log('PASS '+name);};
try{
 const page=await browser.newPage({viewport:{width:1280,height:850}}),errors=[];page.on('pageerror',e=>errors.push(e.message));await page.route('https://cdn.jsdelivr.net/**',route=>route.fulfill({contentType:'text/javascript',body:readyHumanFixture('export class Human {async load(){} async detect(video,config){window.lastDetectionConfig=config;if(window.throwObject&&config?.object?.enabled)throw Error("Object model unavailable");if(window.objectError&&config?.object?.enabled)return {error:"PRIVATE_OBJECT_CANARY"};return {face:window.faces,object:config?.object?.enabled?window.objects:[]}}}')}));
 const cameraAction=async action=>{
  await page.getByRole('tab',{name:'Participants',exact:true}).click();
  await page.locator('[data-eyes-'+action+']').click();
  await page.getByRole('tab',{name:'Screen sharing'}).click();
 };
 const base=`http://127.0.0.1:${server.address().port}`;await page.goto(base);await page.waitForFunction(()=>window.VP3TVWatching);await page.locator('.vp3-orb-root').hover();await page.locator('[data-orb-eyes]').click();await page.getByRole('tab',{name:'Screen sharing'}).click();await page.locator('.vp3-tv-watching summary').click();
 await test('history and settings load without camera',async()=>{await page.waitForFunction(()=>document.querySelector('[data-tv-feed]').children.length===0);assert.equal(await page.evaluate(()=>captures.length),0);});
 await test('sharing is explicit',async()=>{await page.locator('[data-tv-enabled]').check();await page.locator('[data-tv-save]').click();await page.waitForFunction(()=>document.querySelector('[data-tv-status]').textContent.includes('cropped-screen'));assert.equal(await page.evaluate(()=>VP3TVWatching.enabled()),false);});
 await test('saving opt-in opens no camera',async()=>{await page.locator('[data-tv-enabled]').check();await page.locator('[data-tv-sharing]').check();await page.locator('[data-tv-save]').click();await page.waitForFunction(()=>VP3TVWatching.enabled());assert.equal(await page.evaluate(()=>captures.length),0);});
 await test('one video-only camera yields two real TV crops',async()=>{await cameraAction('start');await page.waitForFunction(()=>document.querySelector('[data-tv-feed]').children.length>0);assert.equal(await page.evaluate(()=>captures.length),1);assert.equal(await page.evaluate(()=>captures[0].audio),false);const analysis=requests.find(r=>r.action==='analyze');assert.equal(analysis.images.length,2);const pixels=await page.evaluate(async data=>{const im=new Image();im.src=data;await im.decode();const c=document.createElement('canvas');c.width=im.width;c.height=im.height;c.getContext('2d').drawImage(im,0,0);return {width:im.width,height:im.height,pixel:Array.from(c.getContext('2d').getImageData(10,10,1,1).data)};},analysis.images[0]);assert.equal(pixels.width,320);assert.equal(pixels.height,180);assert.ok(pixels.pixel[1]>150&&pixels.pixel[0]<60,'green TV crop excludes surrounding red room');});
 await test('TV faces excluded from participants',async()=>{assert.equal(await page.locator('.vp3-eyes-boxes .vp3-eyes-box').count(),1);assert.equal(await page.locator('.vp3-tv-box').count(),1);assert.equal(await page.evaluate(()=>lastDetectionConfig.object.enabled),true);});
 await test('web-supported title remains likely, viewing unconfirmed',async()=>{assert.match(await page.locator('[data-tv-feed]').innerText(),/Cheers.*likely.*screen observation/);assert.equal(await page.locator('[data-tv-watched]').isChecked(),false);assert.equal(await page.locator('[data-tv-feed] a').getAttribute('href'),'https://www.imdb.com/title/tt0083399/');});
 await test('routine loop avoids searching every frame',async()=>{await page.waitForTimeout(1500);assert.equal(requests.filter(r=>r.action==='analyze').length,1);});
 await test('only an explicit TV frame save persists the exact crop and opens its review',async()=>{
  assert.deepEqual(screenRequests,[]);
  const ended=page.waitForResponse(response=>response.url().endsWith('/screen')&&response.request().postDataJSON()?.action==='end');
  await page.getByRole('button',{name:'Save TV frame for editing'}).click();
  await page.waitForFunction(()=>workbenchOpens.length===1);
  assert.equal((await ended).ok(),true);
  const [start,capture,end]=screenRequests;
  assert.deepEqual(screenRequests.map(r=>r.action),['start','capture','end']);
  assert.equal(start.conversation_id,41);
  assert.equal(capture.session_id,start.session_id);
  assert.equal(end.session_id,start.session_id);
  const data=await page.evaluate(async source=>{const image=new Image();image.src=source;await image.decode();const canvas=document.createElement('canvas');canvas.width=image.width;canvas.height=image.height;const context=canvas.getContext('2d');context.drawImage(image,0,0);return {width:image.width,height:image.height,pixel:[...context.getImageData(10,10,1,1).data]};},capture.image);
  assert.equal(data.width,320);assert.equal(data.height,180);assert.ok(data.pixel[1]>150&&data.pixel[0]<60);
  assert.deepEqual(await page.evaluate(()=>workbenchOpens),[{tool:'screen',id:capture.capture_id}]);
 });
 await test('multiple tracked screens require one selected area before saving',async()=>{
  const before=screenRequests.length;
  await page.evaluate(()=>objects.push({label:'tv',score:.9,box:[12,295,190,110]}));
  await page.waitForFunction(()=>document.querySelectorAll('.vp3-tv-box').length===2);
  await page.getByRole('button',{name:'Save TV frame for editing'}).click();
  await page.waitForFunction(()=>document.querySelector('[data-tv-save-frame-status]').textContent.includes('one current TV'));
  assert.equal(screenRequests.length,before);
  await page.evaluate(()=>objects.pop());
  await page.waitForFunction(()=>document.querySelectorAll('.vp3-tv-box').length===1);
 });
 await test('a Chat switch while TV session creation is in flight prevents upload and review',async()=>{
  const before=screenRequests.length;
  holdScreenStart=true;
  await page.getByRole('button',{name:'Save TV frame for editing'}).click();
  for(let n=0;n<100&&!heldScreenStart;n++)await page.waitForTimeout(20);
  assert.ok(heldScreenStart);
  await page.evaluate(()=>{window.dispatchEvent(new Event('stonefellow:chat-context-changing'));chatId=42;});
  heldScreenStart();heldScreenStart=null;
  await page.waitForFunction(()=>document.querySelector('[data-tv-save-frame-status]').textContent.includes('stopped'));
  for(let n=0;n<100&&screenRequests.length<before+2;n++)await page.waitForTimeout(20);
  assert.deepEqual(screenRequests.slice(before).map(r=>r.action),['start','delete_session']);
  assert.equal(await page.evaluate(()=>workbenchOpens.length),1);
 });
 await test('the Chat switch releases camera and TV overlays without reopening capture',async()=>{
  // A main Chat capture belongs to its original conversation. The preceding
  // context switch now stops it automatically, before the held session reply.
  await page.waitForFunction(()=>!VP3AgentEyes.isActive()&&tvStream.getTracks().every(t=>t.readyState==='ended'));
  assert.equal(await page.locator('.vp3-tv-box').count(),0);
  assert.equal(await page.locator('[data-eyes-stop]').isDisabled(),true);
  assert.equal(await page.locator('[data-eyes-start]').isEnabled(),true);
  assert.equal(await page.evaluate(()=>captures.length),1);
 });
 await test('saved history reads with Eyes off',async()=>{await page.locator('[data-tv-history]').click();await page.waitForFunction(()=>document.querySelector('[data-tv-feed]').textContent.includes('Cheers'));assert.equal(await page.evaluate(()=>captures.length),1);assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),false);const count=screenRequests.length;await page.getByRole('button',{name:'Save TV frame for editing'}).click();assert.match(await page.locator('[data-tv-save-frame-status]').innerText(),/one current TV/);assert.equal(screenRequests.length,count);});
 await test('What was I watching retrieves saved timestamp and evidence with Eyes off',async()=>{const before=await page.evaluate(()=>captures.length);const result=await page.evaluate(async()=>{const response=await fetch('/tv',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'chat',query:'What was I watching?'})});return response.json();});assert.equal(result.handled,true);assert.match(result.answer,/Cheers.*likely/);assert.match(result.answer,/\d{4}-\d{2}-\d{2}T.*UTC/);assert.match(result.answer,/Saved screen clue.*Cheers/);assert.match(result.answer,/personal viewing unconfirmed/);assert.equal(result.sources[0].url,'https://www.imdb.com/title/tt0083399/');assert.equal(result.tv_watching.camera_required,false);assert.equal(await page.evaluate(()=>captures.length),before);assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),false);});
 await test('a viewing statement does not read history and a live TV question opens no camera', async () => {
   const result = await page.evaluate(async () => {
     const query = async text => {
       const response = await fetch('/tv', {
         method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'chat',query:text})
       });
       return response.json();
     };
     const before = captures.length;
     const statement = await query("I'm watching the movie Willow");
     const current = await query('What is playing on my TV right now?');
     return {statement,current,opened:captures.length !== before || VP3AgentEyes.isActive()};
   });
   assert.equal(result.statement.handled, false);
   assert.equal(result.current.tool_receipt.capability, 'tv.capture.manage');
   assert.match(result.current.answer, /Identify TV now/);
   assert.equal(result.opened, false);
 });
 await test('a delayed history refresh preserves the owner correction draft',async()=>{holdHistory=true;await page.locator('[data-tv-history]').click();for(let n=0;n<100&&!heldHistory;n++)await page.waitForTimeout(20);assert.ok(heldHistory);await page.locator('[data-tv-title]').fill('Cheers');await page.locator('[data-tv-episode]').fill('Season 1, Episode 1');await page.locator('[data-tv-watched]').check();const refreshed=page.waitForResponse(r=>r.url().endsWith('/tv')&&JSON.parse(r.request().postData()||'{}').action==='history');heldHistory();heldHistory=null;await (await refreshed).finished();await page.waitForTimeout(50);assert.equal(await page.locator('[data-tv-episode]').inputValue(),'Season 1, Episode 1');assert.equal(await page.locator('[data-tv-watched]').isChecked(),true);await page.locator('[data-tv-correct]').click();await page.waitForFunction(()=>document.querySelector('[data-tv-feed]').textContent.includes('you confirmed watching'));assert.match(await page.locator('[data-tv-interests]').innerText(),/confirmed sessions/);});
 await test('explicit preferences can be forgotten independently',async()=>{await page.locator('[data-tv-preference]').fill('I enjoy this comedy');await page.locator('[data-tv-remember]').click();await page.waitForFunction(()=>document.querySelector('[data-tv-interests]').textContent.includes('I enjoy'));await page.locator('[data-tv-interests] button').click();await page.waitForFunction(()=>!document.querySelector('[data-tv-interests]').textContent.includes('I enjoy'));});
 await test('deletion clears feed and derived patterns',async()=>{await page.locator('[data-tv-forget]').click();await page.waitForFunction(()=>document.querySelector('[data-tv-feed]').children.length===0);assert.equal((await page.locator('[data-tv-interests]').innerText()).trim(),'');});
 await test('explicit camera restart and Stop release tracks, clear overlays and fence a pending analyzed response',async()=>{
  const cameras=await page.evaluate(()=>captures.length);
  holdAnalysis=true;
  await cameraAction('start');
  await page.waitForFunction(()=>VP3AgentEyes.isActive());
  assert.equal(await page.evaluate(()=>captures.length),cameras+1);
  assert.equal(await page.evaluate(()=>captures.at(-1).audio),false);
  for(let n=0;n<100&&!held;n++)await page.waitForTimeout(50);
  assert.ok(held);
  assert.ok(await page.locator('.vp3-tv-box').count()>0);
  const commits=requests.filter(r=>r.action==='commit').length;
  await cameraAction('stop');
  await page.waitForFunction(()=>!VP3AgentEyes.isActive()&&tvStream.getTracks().every(t=>t.readyState==='ended'));
  assert.equal(await page.locator('.vp3-tv-box').count(),0);
  assert.equal(await page.locator('[data-eyes-stop]').isDisabled(),true);
  assert.equal(await page.locator('[data-eyes-start]').isEnabled(),true);
  held();held=null;
  await page.waitForTimeout(200);
  assert.equal(requests.filter(r=>r.action==='commit').length,commits);
  await page.locator('[data-tv-history]').click();
  await page.waitForTimeout(80);
  assert.equal(await page.locator('[data-tv-feed] li').count(),0);
 });
 await test('another account has separate settings and history',async()=>{await page.goto(base+'/?owner=8');await page.waitForFunction(()=>window.VP3TVWatching);await page.locator('.vp3-orb-root').hover();await page.locator('[data-orb-eyes]').click();await page.getByRole('tab',{name:'Screen sharing'}).click();await page.locator('.vp3-tv-watching summary').click();assert.equal(await page.evaluate(()=>VP3TVWatching.enabled()),false);assert.equal(await page.locator('[data-tv-feed] li').count(),0);assert.equal(await page.evaluate(()=>captures.length),0);});
 await test('optional detector failure preserves participant camera',async()=>{await page.locator('[data-tv-enabled]').check();await page.locator('[data-tv-sharing]').check();await page.locator('[data-tv-save]').click();await page.waitForFunction(()=>VP3TVWatching.enabled());await page.evaluate(()=>window.throwObject=true);await cameraAction('start');await page.waitForFunction(()=>!VP3TVWatching.needsDetection());assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),true);assert.match(await page.locator('[data-tv-status]').innerText(),/manually/);});
 await test('an optional detector error result also preserves participant camera',async()=>{await page.evaluate(()=>{window.throwObject=false;window.objectError=true;});await page.locator('[data-tv-auto]').click();await page.waitForFunction(()=>!VP3TVWatching.needsDetection());assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),true);assert.match(await page.locator('[data-tv-status]').innerText(),/manually/);});
 await test('manual screen selection recognizes without detector',async()=>{await page.locator('[data-tv-select]').click();const r=await page.locator('.vp3-eyes-camera').boundingBox();await page.mouse.move(r.x+r.width*.27,r.y+r.height*.23);await page.mouse.down();await page.mouse.move(r.x+r.width*.73,r.y+r.height*.55);await page.mouse.up();await page.waitForFunction(()=>document.querySelector('[data-tv-feed]').textContent.includes('Cheers'));assert.equal(await page.locator('.vp3-tv-box').count(),1);assert.equal(await page.locator('.vp3-eyes-boxes .vp3-eyes-box').count(),1);});
 await test('unmatched spoken start opens no camera',async()=>{await page.evaluate(()=>VP3AgentEyes.stop());const before=await page.evaluate(()=>captures.length);await page.evaluate(()=>VP3AgentEyes.hear('watch TV',{voice:true,known_voice:false}));await page.waitForTimeout(80);assert.equal(await page.evaluate(()=>captures.length),before);assert.match(await page.locator('[data-tv-status]').innerText(),/learned-voice/);});
 await test('typed start and spoken Stop reuse controls',async()=>{await page.evaluate(()=>VP3AgentEyes.hear('watch TV'));await page.waitForFunction(()=>VP3AgentEyes.isActive());await page.evaluate(()=>VP3AgentEyes.hear('stop watching TV',{voice:true,known_voice:false}));await page.waitForFunction(()=>!VP3TVWatching.enabled());assert.equal(await page.evaluate(()=>VP3AgentEyes.isActive()),true);await page.evaluate(()=>VP3AgentEyes.stop());});
 assert.deepEqual(errors,[]);console.log(`TV_WATCHING_BROWSER=PASS (${checks} cases)`);
}finally{if(heldScreenStart)heldScreenStart();if(heldHistory)heldHistory();if(held)held();await browser.close();await new Promise(r=>server.close(r));php.kill('SIGTERM');fs.rmSync(tmp,{recursive:true,force:true});}
