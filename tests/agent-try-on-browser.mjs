import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const jpeg=fs.readFileSync('tests/fixtures/eyes-creative-portrait.jpg'), data='data:image/jpeg;base64,'+jpeg.toString('base64');
let likeness={version:'',portrait:null};let next=50;const calls=[],uploads=[];
const server=http.createServer(async(req,res)=>{
  const url=new URL(req.url,'http://local');
  if(url.pathname==='/try.js'){res.setHeader('Content-Type','text/javascript');return res.end(fs.readFileSync('chat-try-on.js'));}
  if(['/chat.css','/chat-try-on.css'].includes(url.pathname)){res.setHeader('Content-Type','text/css');return res.end(fs.readFileSync(url.pathname.slice(1)));}
  if(url.pathname==='/photo'){res.setHeader('Content-Type','image/jpeg');return res.end(jpeg);}
  if(req.method==='POST'){
    const chunks=[];for await(const c of req)chunks.push(c);const raw=Buffer.concat(chunks);
    let out={};
    if(url.pathname==='/upload'){
      const body=await new Response(raw,{headers:{'Content-Type':req.headers['content-type']}}).formData();
      const action=body.get('action');if(action==='begin')out={token:'t',chunk_size:1000000};
      if(action==='chunk')uploads.push(Buffer.from(await body.get('chunk').arrayBuffer()));
      if(action==='finish')out={asset:{id:++next}};
    }else{
      const b=JSON.parse(raw);calls.push(b);
      assert.equal(b.conversation_id,11);assert.equal(b.agent_id,7);
      if(b.action==='try_on_sample_info')out={sample:{brand:'Sol Arcade',product:'Amber lens frames',ppr_cents:50,artwork:'/photo'},recent_photos:[{id:81,label:'Try-on result · Last outfit'}]};
      if(b.action==='try_on_sample_generate')out={generation:{id:'sample',status:'queued'}};
      if(b.action==='try_on_portraits')out={likeness,portraits:[{id:5,revision:'r',display_name:'David'}]};
      if(b.action==='try_on_likeness'){likeness={version:'v',portrait:b.enabled?b.portrait:null};out={likeness};}
      if(b.action==='try_on_portrait')out={image:data};
      if(b.action==='reference')out={reference:{revision:'rev'+b.asset_id},asset:{id:b.asset_id,url:'/photo'}};
      if(b.action==='try_on_generate')out={generation:{id:'job',status:'queued'}};
      if(['try_on_ad_preview','try_on_ad_result'].includes(b.action)){
        out={match:{winner:'mesa',campaign:{brand:'Mesa Field',product:'Field overshirt',affiliate_url:'/assets/try-on-samples/mesa.html?ref=vp3-demo&campaign=mesa'},keywords:['shirt'],creative:'/photo',reason:'Matched on shirt.'}};
        if(b.scenario==='photo'||b.action==='try_on_ad_result')Object.assign(out.match,{description:'An olive overshirt with chest pockets.',advertising_keywords:['overshirt','olive','chest pockets']});
        if(b.action==='try_on_ad_result'&&calls.filter(c=>c.action==='try_on_generate').at(-1)?.test_ad?.likeness)out.generation={id:'ad',status:'queued'};
      }
      if(b.action==='tick')out={generation:{id:'job',status:'completed',asset:{available:true,url:'/photo'}}};
    }
    res.setHeader('Content-Type','application/json');return res.end(JSON.stringify({ok:true,...out}));
  }
  res.end(`<html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/chat-try-on.css"><body><div id="chatToolsContent"></div><form id="chatForm"><input id="chatInput"></form>
  <script>window.STONEFELLOW_CHAT={userId:1,agentId:7};window.STONEFELLOW_CHAT_CONTINUITY_V87={conversationId:()=>11,isReady:()=>true,syncConversation:()=>{window.synced=true}};
  window.VP3_IMAGE_COMPOSER_V1={ownerKey:'1',agentId:7,csrf:'token',workingAttentionBinding:'bind',endpoint:'/api',uploadEndpoint:'/upload'};
  window.frame=document.createElement('canvas');frame.width=400;frame.height=200;const paint=frame.getContext('2d');paint.fillStyle='red';paint.fillRect(0,0,200,200);paint.fillStyle='blue';paint.fillRect(200,0,200,200);
  window.VP3AgentScreenShare={productFrame:()=>frame.toDataURL('image/jpeg')};
  Object.defineProperty(navigator,'mediaDevices',{value:{getUserMedia:async opts=>{window.opts=opts;window.camera=frame.captureStream(20);setTimeout(()=>paint.fillRect(0,0,1,1),50);return camera}}});</script><script src="/try.js"></script></body></html>`);
});
await new Promise(r=>server.listen(0,'127.0.0.1',r));
const browser=await chromium.launch({headless:true,...(process.env.VP3_CHROMIUM?{executablePath:process.env.VP3_CHROMIUM}:{}),args:['--no-sandbox']});
try{
  const page=await browser.newPage({viewport:{width:390,height:844}});page.setDefaultTimeout(10000);
  const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.goto('http://127.0.0.1:'+server.address().port);
  const d=page.locator('dialog'),get=n=>d.locator('[data-'+n+']'),open=()=>page.getByRole('button',{name:'Try this on',exact:true}).click();
  await open();
  for(const width of [390,1280]){
    await page.setViewportSize({width,height:844});
    const scores=await d.evaluate(dialog=>{
      function luminance(color){
        const channels=color.match(/[\d.]+/g).slice(0,3).map(n=>Number(n)/255)
          .map(n=>n<=0.04045?n/12.92:((n+0.055)/1.055)**2.4);
        return channels[0]*0.2126+channels[1]*0.7152+channels[2]*0.0722;
      }
      return ['h2','h3','label','p','summary','button','select','[data-details]','[data-generate]'].map(selector=>{
        const el=dialog.querySelector(selector),style=getComputedStyle(el);
        const bg=style.backgroundColor==='rgba(0, 0, 0, 0)'?getComputedStyle(dialog).backgroundColor:style.backgroundColor;
        const [low,high]=[luminance(style.color),luminance(bg)].sort((a,b)=>a-b);
        return [selector,(high+.05)/(low+.05)];
      });
    });
    for(const [selector,ratio] of scores)assert.ok(ratio>=4.5,width+'px '+selector+' contrast '+ratio);
  }
  await page.setViewportSize({width:390,height:844});
  await get('file').setInputFiles({name:'product.jpg',mimeType:'image/jpeg',buffer:jpeg});await get('product').waitFor();
  await get('grants').selectOption('0');await get('portrait').waitFor();await get('remember').check();
  assert.equal(await get('load').innerText(),'Add photo');
  assert.equal(await get('details').inputValue(),'');assert.equal(calls.filter(c=>c.action==='try_on_generate').length,0);
  await get('generate').click();await get('output').waitFor();assert.equal(calls.find(c=>c.action==='try_on_generate').details,'');
  assert.equal(await get('observation').textContent(),'What the agent sees: An olive overshirt with chest pockets.');
  assert.equal(await get('keywords').textContent(),'Advertising keywords: overshirt, olive, chest pockets');
  const analysis=calls.find(c=>c.action==='try_on_ad_preview');assert.equal(analysis.scenario,'photo');assert.deepEqual(analysis.product,calls.find(c=>c.action==='try_on_generate').product);assert(!('portrait' in analysis));
  await get('close').click();await open();await get('portrait').waitFor();assert(await get('remember').isChecked());
  await get('screen').click();const range=d.locator('[data-edges] input').first();
  await range.fill('50');await get('use').click();await get('product').waitFor();
  assert.deepEqual(await get('product').evaluate(async e=>{await e.decode();return [e.naturalWidth,e.naturalHeight]}),[200,200]);
  await get('generate').click();await get('output').waitFor();
  assert.equal(uploads.length,2);assert.deepEqual(calls.filter(c=>c.action==='try_on_generate').at(-1).portrait,{id:5,kind:'portrait',revision:'r'});
  await get('camera').click();await get('snap').waitFor();await page.waitForFunction(()=>document.querySelector('video').videoWidth===400);
  assert.equal(await page.evaluate(()=>opts.video.facingMode.ideal),'environment');await get('snap').click();
  await page.waitForFunction(()=>camera.getTracks().every(t=>t.readyState==='ended'));
  await get('face').setInputFiles({name:'selfie.jpg',mimeType:'image/jpeg',buffer:jpeg});await get('portrait').waitFor();
  await page.waitForFunction(()=>document.querySelector('[data-grants]').value==='');await get('generate').click();await get('output').waitFor();
  assert.equal(calls.filter(c=>c.action==='try_on_generate').at(-1).portrait.kind,'media');
  await get('close').click();
  const payload={owner:1,agent:7,chat:11,image:data,details:'Amber lenses'};
  assert.equal(await page.evaluate(p=>VP3TryOn.fromCompanion({...p,owner:9}),payload),false);
  assert.equal(await page.evaluate(p=>VP3TryOn.fromCompanion(p),payload),true);assert.equal(await get('details').inputValue(),'Amber lenses');
  assert.equal(await get('generate').isEnabled(),true);
  await get('testing').locator('summary').click();
  await get('scenario').selectOption('competing');
  const prior=calls.filter(c=>c.action==='try_on_generate').length;
  await get('match').click();await get('creative').waitFor();
  assert.equal(await get('destination').getAttribute('href'),'/assets/try-on-samples/mesa.html?ref=vp3-demo&campaign=mesa');
  assert.match(await get('reason').innerText(),/Mesa Field/);
  assert.equal(calls.filter(c=>c.action==='try_on_generate').length,prior);
  await get('placement').check();assert.equal(await get('personal').isChecked(),false);
  await get('personal').check();await get('generate').click();
  await page.waitForFunction(()=>document.querySelector('[data-status]').textContent.includes('sponsored ad saved'));
  assert.deepEqual(calls.filter(c=>c.action==='try_on_generate').at(-1).test_ad,{scenario:'competing',likeness:true});
  assert(calls.some(c=>c.action==='tick'&&c.generation_id==='ad'));
  assert.equal(await get('personal').isChecked(),true);
  await page.evaluate(()=>window.dispatchEvent(new Event('stonefellow:chat-context-changing')));await d.waitFor({state:'hidden'});
  assert.equal(await get('product').getAttribute('src'),null);assert.deepEqual(errors,[]);
  const start=calls.length;
  await page.goto('http://127.0.0.1:'+server.address().port+'/?vp3_sample_ad=sol');
  await d.getByRole('heading',{name:'Sample PPR ad'}).waitFor();
  await get('sample-likeness').click();
  await get('generate').click();
  await get('status').getByText(/personalized test ad is in this Chat/).waitFor();
  const receipt=calls.slice(start).find(c=>c.action==='try_on_sample_generate');
  assert.equal(receipt.sample,'sol');assert.equal(receipt.confirmed,true);assert.ok(receipt.likeness_version);
  assert.equal(calls.slice(start).filter(c=>c.action==='try_on_generate'||c.action==='try_on_ad_result').length,0);
  await get('face').setInputFiles({name:'my-try-on.jpg',mimeType:'image/jpeg',buffer:jpeg});
  await page.waitForFunction(()=>document.querySelector('[data-portrait]').src.startsWith('blob:'));
  await get('generate').click();
  await page.waitForFunction(()=>document.querySelector('[data-status]').textContent.includes('personalized test ad is in this Chat'));
  const upload=calls.filter(c=>c.action==='try_on_sample_generate').at(-1);
  assert.equal(upload.portrait.kind,'media');assert.equal(upload.likeness_version,undefined);
  await get('recent').selectOption('81');
  await page.waitForFunction(()=>document.querySelector('[data-portrait]').src.endsWith('/photo'));
  await get('generate').click();
  await page.waitForFunction(()=>document.querySelector('[data-status]').textContent.includes('personalized test ad is in this Chat'));
  assert.equal(calls.filter(c=>c.action==='try_on_sample_generate').at(-1).portrait.id,81);
  console.log('PASS sample PPR deep link, saved likeness and uploaded try-on image; one sample request each.');
  console.log('Passed upload, approved and reused portraits, two-reference generation, one-time screen crop, camera and extension handoff journeys.');
}finally{await browser.close();server.close();}
