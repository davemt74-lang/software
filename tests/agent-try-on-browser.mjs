import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const jpeg=fs.readFileSync('tests/fixtures/eyes-creative-portrait.jpg'), data='data:image/jpeg;base64,'+jpeg.toString('base64');
let sponsored={ready:true,available:true,enabled:false,version:''};let likeness={version:'',portrait:null};let next=50;const calls=[],uploads=[];
function barrier(){
  let release;
  const waiting=new Promise(resolve=>{release=resolve;});
  return {waiting,release};
}
let slow=null;let previews=[];
const sku={id:'a'.repeat(32),label:'Blue · Classic · Large',version:1,regular:8999,price:7299,updated:1788000000,available:false,photo:true,
  history:[{price:7299,available:false,updated:1788000000}]};
const option2={...sku,id:'b'.repeat(32),label:'Red · Classic · Medium',available:true};
const productOffer={message:75,product:'Jacket',brand:'Mesa Field',thumbnail:'/photo'};
let alert=null;
let pair={ids:[],version:''};
let shopping={version:'',preferences:{styles:[],brands:[],categories:[]},dismissed:[{campaign:'test',label:'Old offer',dismissed_at:1}]};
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
      if(action==='finish'){if(slow)await slow.upload.waiting;out={asset:{id:++next}};}
    }else{
      const b=JSON.parse(raw);calls.push(b);
      assert.equal(b.conversation_id,11);assert.equal(b.agent_id,7);
      if(b.action==='try_on_history')out={previews,pair,next:0};
      if(b.action==='try_on_edit'){
        const row=previews.find(x=>x.id===b.id);
        assert.equal(b.version,row.version);
        Object.assign(row,{name:b.name,notes:b.notes,favorite:b.favorite,version:row.version+'1'});
        out={version:row.version};
      }
      if(b.action==='try_on_remove')previews=previews.filter(x=>x.id!==b.id);
      if(b.action==='try_on_pair'){assert.equal(b.version,pair.version);pair={ids:b.ids,version:'saved'};out={pair};}
      if(b.action==='try_on_save_offer'){previews.find(x=>x.id===b.id).offer.saved='In Considering';out={offer:{saved:'In Considering'}};}
      if(b.action==='try_on_preferences')out=shopping;
      if(b.action==='try_on_preferences_save'){
        assert.equal(b.version,shopping.version);
        for(const group of Object.keys(shopping.preferences))shopping.preferences[group]=b[group].split(', ').filter(Boolean);
        shopping.version+='v';out=shopping;
      }
      if(b.action==='try_on_restore'){shopping.dismissed=[];out=shopping;}
      if(b.action==='try_on_sample_info')out={sample:{brand:'Sol Arcade',product:'Amber lens frames',ppr_cents:50,artwork:'/photo'},recent_photos:[{id:81,label:'Try-on result · Last outfit'}]};
      if(b.action==='try_on_product_interest')out=b.samples_only?{match:{reason:'Matched eyewear.'},generation:{id:'sample',status:'queued'}}:{match:{reason:'No live match.',description:'An olive overshirt with chest pockets.',advertising_keywords:['overshirt','olive','chest pockets']}};
      if(b.action==='try_on_sponsored'){assert.equal(b.version,sponsored.version);sponsored={...sponsored,enabled:b.enabled,version:b.enabled?'on':'off'};out={sponsored};}
      if(b.action==='try_on_offer'){assert.equal(b.message,75);out={...productOffer,product_asset:82,options:[sku,option2]};}
      if(b.action==='try_on_option'){
        assert.equal(b.option_version,1);out=b.option===sku.id?{option:{...sku,watch:alert},product_asset:90}:{option:option2,product_asset:91};
      }
      if(b.action==='try_on_watch'){
        assert.equal(b.option,sku.id);assert.equal(b.target,'74.99');
        alert={ref:'c'.repeat(32),version:'watch1',active:true,target:7499,asset:2};out={watch:alert};
      }
      if(b.action==='try_on_unwatch'){assert.equal(b.ref,alert.ref);alert=null;out={watch:{active:false}};}
      if(b.action==='try_on_watches')out={watches:alert?[{...productOffer,option:{...sku,available:true},watch:alert,look:previews[0]}]:[]};
      if(b.action==='try_on_picks')out={picks:[{...productOffer,option:b.watch?sku:option2,why:'Similar to a favorite'}]};
      if(b.action==='try_on_portraits')out={likeness,sponsored,self_participant_id:5,portraits:[{id:5,revision:'r',display_name:'David'},{id:7,revision:'q',display_name:'Guest'}]};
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
      if(slow&&b.action==='try_on_product_interest'){
        await slow.analysis.waiting;
        out={match:{winner:'ad-live',reason:'Product matched.'},generation:{id:'live-ad',status:'queued'}};
      }
      if(slow&&b.action==='tick'&&b.generation_id==='live-ad'){
        await slow.render.waiting;
        out={generation:{id:'live-ad',status:'completed'}};
      }
    }
    res.setHeader('Content-Type','application/json');return res.end(JSON.stringify({ok:true,...out}));
  }
  res.end(`<html><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/chat-try-on.css"><body><div id="chatToolsContent"></div><form id="chatForm"><input id="chatInput"></form>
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
  assert.equal(await get('placement').isChecked(),false);assert.equal(uploads.length,0);
  assert(!calls.find(c=>c.action==='try_on_product_interest'));
  await get('placement').check();await page.waitForFunction(()=>document.querySelector('[data-placement]').checked);
  await get('grants').selectOption('1');await get('portrait').waitFor();assert(await get('personal').isDisabled());
  await get('grants').selectOption('0');await get('portrait').waitFor();await get('remember').check();
  assert.equal(await get('load').innerText(),'Add photo');
  assert.equal(await get('details').inputValue(),'');assert.equal(calls.filter(c=>c.action==='try_on_generate').length,0);
  await get('generate').click();await get('output').waitFor();assert.equal(calls.find(c=>c.action==='try_on_generate').details,'');
  assert.equal(await get('observation').textContent(),'What the agent sees: An olive overshirt with chest pockets.');
  assert.equal(await get('keywords').textContent(),'Advertising keywords: overshirt, olive, chest pockets');
  const analysis=calls.find(c=>c.action==='try_on_product_interest');assert.equal(analysis.sponsored_version,'on');assert(!calls.find(c=>c.action==='try_on_generate').test_ad);assert.deepEqual(analysis.product,calls.find(c=>c.action==='try_on_generate').product);assert(!('portrait' in analysis));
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
  assert.equal(calls.find(c=>c.action==='try_on_likeness').owner_confirmed,true);
  await open();await get('portrait').waitFor();assert(await get('placement').isChecked());
  await get('file').setInputFiles({name:'live.jpg',mimeType:'image/jpeg',buffer:jpeg});
  await page.waitForFunction(()=>document.querySelector('[data-ad-status]').textContent==='No live match.');
  const live=calls.filter(c=>c.action==='try_on_product_interest').at(-1);
  assert.equal(live.permission,'v');assert.deepEqual(live.portrait,likeness.portrait);assert(!live.samples_only);
  await get('close').click();
  // Block the shared upload, analysis and ad render separately. Each fitting must
  // complete before the blocked step is released, with no duplicate product upload.
  for(const during of ['analysis','render']){
    await open();await get('portrait').waitFor();
    const n=calls.length,priorUploads=uploads.length;
    slow={upload:barrier(),analysis:barrier(),render:barrier()};
    const requestFor=(action,id)=>page.waitForRequest(req=>req.url().endsWith('/api')&&req.method()==='POST'
        &&req.postDataJSON().action===action&&(!id||req.postDataJSON().generation_id===id));
    const finish=page.waitForRequest(req=>req.url().endsWith('/upload')&&req.postData()?.includes('finish'));
    await get('file').setInputFiles({name:'slow.jpg',mimeType:'image/jpeg',buffer:jpeg});
    await finish;
    if(during==='analysis'){
      await get('generate').click();slow.upload.release();
      await get('output').waitFor();
      const adTick=requestFor('tick','live-ad');slow.analysis.release();await adTick;
      slow.render.release();await get('ad-status').getByText(/personalized ad is in Chat/).waitFor();
    }else{
      const adTick=requestFor('tick','live-ad');
      slow.upload.release();slow.analysis.release();await adTick;
      await get('generate').click();
      assert(await get('personal').isEnabled());assert(await get('placement').isEnabled());
      await get('placement').uncheck();
      await get('ad-status').getByText(/matching is off/).waitFor();
      assert(await get('generate').isDisabled());
      await get('output').waitFor();
      const late=page.waitForResponse(r=>r.url().endsWith('/api')&&r.request().postDataJSON()?.generation_id==='live-ad');
      slow.render.release();await late;
      assert.match(await get('ad-status').innerText(),/matching is off/);
    }
    assert.match(await get('status').innerText(),/Preview saved/);
    assert.equal(uploads.length,priorUploads+1);
    const fits=calls.slice(n).filter(c=>c.action==='try_on_generate'),ads=calls.slice(n).filter(c=>c.action==='try_on_product_interest');
    assert.equal(fits.length,1);assert.equal(ads.length,1);assert.deepEqual(fits[0].product,ads[0].product);
    await get('close').click();slow=null;
    console.log('PASS private preview is independent of delayed '+during);
  }
  const boundary=calls.length;
  await page.goto('http://127.0.0.1:'+server.address().port+'/?vp3_offer=75');await get('product').waitFor();
  assert(calls.slice(boundary).some(c=>c.action==='reference'&&c.asset_id===82));
  assert(!calls.slice(boundary).some(c=>c.action==='try_on_product_interest'));assert.deepEqual(errors,[]);
  console.log('PASS opt-in only, guest blocked, approved portrait bound, no second placement on preview or offer');
  assert(!new URL(page.url()).searchParams.has('vp3_offer'));
  for(const width of [390,1280]){
    await page.setViewportSize({width,height:844});
    if(width===1280){
      await page.goto('http://127.0.0.1:'+server.address().port+'/?conversation_id=11&vp3_offer=75');
      await get('product').waitFor();
      assert.equal(new URL(page.url()).searchParams.get('conversation_id'),'11');
    }
    assert(await get('sponsor-box').isHidden());
    await get('close').click();
    const before=calls.length;
    await open();await get('sponsor-box').waitFor();
    await page.waitForFunction(()=>!document.querySelector('[data-placement]').disabled);
    assert(await get('product').isHidden());assert(await get('testing').isVisible());
    assert.doesNotMatch(await get('provider-note').innerText(),/advertised product/);
    assert(!calls.slice(before).some(row=>row.action==='try_on_offer'));
    const marker=calls.length;
    previews=[];
    await get('compare').locator('summary').click();
    await page.waitForFunction(()=>document.querySelector('[data-compare-status]').textContent.includes('Save two'));
    await get('compare').locator('summary').click();
    previews=[1,2,3].map(id=>({id,url:'/photo?look='+id,created_at:'2026-12-12 09:11:00'}));
    await get('compare').locator('summary').click();
    await get('pair').waitFor();
    assert.equal(await get('look-left').getAttribute('src'),'/photo?look=1');
    assert.equal(await get('look-right').getAttribute('src'),'/photo?look=2');
    assert(await get('left').evaluate(select=>select.options[1].disabled&&select.options[1].matches(':disabled')));
    await get('right').selectOption('2');
    assert.equal(await get('look-right').getAttribute('src'),'/photo?look=3');
    assert.equal(await get('right').evaluate(e=>e.selectedOptions[0].textContent),'Preview 3');
    assert(await get('when-right').evaluate(e=>e.textContent.length>5&&e.scrollWidth<=e.clientWidth+1));
    const bounds=await get('pair').evaluate(row=>{
      const [a,b]=Array.from(row.querySelectorAll('img'),img=>img.getBoundingClientRect());
      return a.width>80&&a.right<b.left&&b.right<=innerWidth&&row.scrollWidth<=row.clientWidth+1;
    });
    assert(bounds,'previews stay side by side within the dialog');
    assert(calls.slice(marker).every(c=>c.action==='try_on_history'||c.action==='try_on_portrait'||c.action==='reference'));
    await get('close').click();assert.equal(await get('look-left').getAttribute('src'),null);
  }
  const fromChat=calls.length;
  await page.evaluate(()=>VP3TryOn.openOffer(75,11));await get('product').waitFor();
  assert(!calls.slice(fromChat).some(c=>c.action==='try_on_product_interest'));
  await get('grants').selectOption('0');await get('portrait').waitFor();
  await get('generate').click();await get('output').waitFor();
  assert.equal(calls.filter(c=>c.action==='try_on_generate').at(-1).offer_message,75);
  await get('file').setInputFiles({name:'replacement.jpg',mimeType:'image/jpeg',buffer:jpeg});
  await get('provider-note').getByText(/replacement product/).waitFor();
  await get('generate').click();await get('output').waitFor();
  assert.equal(calls.filter(c=>c.action==='try_on_generate').at(-1).offer_message,undefined);
  assert(!calls.slice(fromChat).some(c=>c.action==='try_on_product_interest'));
  await get('close').click();
  assert.deepEqual(errors,[]);
  console.log('PASS single-use phone and desktop offers, private comparison, no extra generation or matching at 390px and 1280px');
  const start=calls.length;
  await page.goto('http://127.0.0.1:'+server.address().port+'/?vp3_ppr_test=1');
  await d.getByRole('heading',{name:'Try products with your Agent'}).waitFor();
  assert.equal(await get('generate').isVisible(),false);
  await get('outfit').check();
  await get('file').setInputFiles({name:'my-outfit.jpg',mimeType:'image/jpeg',buffer:jpeg});
  await get('status').getByText(/Your test ad is in Chat/).waitFor();
  const activity=calls.slice(start).find(c=>c.action==='try_on_product_interest');
  assert.equal(activity.own_outfit,true);assert.equal(activity.sample,undefined);assert.equal(activity.campaign,undefined);
  await get('outfit').uncheck();
  const selectedInterest=page.waitForResponse(res=>{const req=res.request();return req.method()==='POST'&&req.url().endsWith('/api')&&req.postDataJSON()?.action==='try_on_product_interest'&&req.postDataJSON()?.product?.id===81;});
  await get('recent').selectOption('81');await selectedInterest;
  await page.waitForFunction(()=>document.querySelector('[data-status]').textContent.includes('Your test ad is in Chat'));
  assert.equal(calls.filter(c=>c.action==='try_on_product_interest').at(-1).product.id,81);
  console.log('PASS the Agent responds to outfit upload and recent try-on selection with no ad generation command');
  const base='http://127.0.0.1:'+server.address().port;
  await page.goto(base);
  const command=async value=>{
    await page.locator('#chatInput').fill(value);
    await page.locator('#chatInput').press('Enter');
  };
  const lookMarker=calls.length;
  const lastWeek=new Date();lastWeek.setDate(lastWeek.getDate()-7);
  previews=['Black jacket','Blue jacket','Olive shirt'].map((name,i)=>({id:i+1,name,notes:'',favorite:false,version:'new',
    url:'/photo?look='+(i+1),created_at:lastWeek.toISOString(),
    offer:{brand:'Mesa Field',product:name,thumbnail:'/photo',saved:''}}));
  await page.setViewportSize({width:1280,height:820});
  await command('/looks blue');
  const gallery=get('gallery');
  await gallery.getByRole('heading',{name:'Blue jacket'}).waitFor();
  assert.equal(await gallery.locator('article').count(),1);
  await gallery.getByText('Edit look').click();
  await gallery.getByLabel('Name',{exact:true}).fill('Blue jacket for work');
  await gallery.getByLabel('Private notes').fill('<b>Private</b>');
  await gallery.getByText('Save changes').click();
  await gallery.getByText('<b>Private</b>').waitFor();assert.equal(await gallery.locator('b').count(),0);
  await gallery.getByRole('button',{name:/Favorite/}).click();
  await gallery.locator('[aria-pressed=true]').waitFor();
  await get('look-search').fill('');await get('favorites').check();
  assert.equal(await gallery.locator('article').count(),1);
  await gallery.getByText('Save offer').click();await gallery.getByText('In Considering').waitFor();
  await get('compare').locator('summary').click();await get('pair').waitFor();
  await get('right').selectOption('2');await get('left').selectOption('1');
  await get('save-pair').click();await get('compare-status').getByText(/Comparison saved/).waitFor();
  await get('close').click();
  assert.equal(await gallery.locator('img').count(),0);
  await page.setViewportSize({width:390,height:844});await page.reload();
  await open();await get('compare').locator('summary').click();
  await get('compare-status').getByText(/saved comparison/).waitFor();
  assert.equal(await get('look-left').getAttribute('src'),'/photo?look=2');
  assert.equal(await get('look-right').getAttribute('src'),'/photo?look=3');
  await get('close').click();
  await command('Show me the blue jacket I tried on last week alongside the black one. Which one did I favorite, and where can I buy it?');
  await get('pair').waitFor();
  assert.equal(await get('look-left').getAttribute('src'),'/photo?look=2');
  assert.equal(await get('look-right').getAttribute('src'),'/photo?look=1');
  assert.match(await get('left').evaluate(el=>el.selectedOptions[0].textContent),/★ Blue jacket/);
  assert.equal(await get('pair').getByText('Shop the Look').count(),2);
  for(const width of [320,390,1280]){
    await page.setViewportSize({width,height:844});
    assert(await d.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'saved pair fits at '+width);
  }
  await get('preferences').locator('summary').click();
  await get('styles').fill('striped, vintage');await get('brands').fill('Mesa');await get('categories').fill('shirt');
  await get('pref-save').click();await get('pref-status').getByText(/preferences saved/).waitFor();
  await get('dismissed').getByText('Restore').click();await get('dismissed').getByText('No dismissed campaigns.').waitFor();
  await get('close').click();await open();await get('preferences').locator('summary').click();
  await get('pref-fields').waitFor();
  assert.equal(await get('styles').inputValue(),'striped, vintage');
  await get('pref-clear').click();await get('pref-save').click();await get('pref-status').getByText(/preferences saved/).waitFor();
  await get('close').click();await command('show my favorite looks');
  await gallery.getByText('Edit look').click();page.once('dialog',popup=>popup.accept());
  await gallery.getByText('Remove from My Looks').click();
  await get('looks-status').getByText(/Removed/).waitFor();assert.equal(await gallery.locator('article').count(),0);
  assert(!calls.slice(lookMarker).some(row=>['try_on_shop','try_on_generate','try_on_sponsored','try_on_product_interest'].includes(row.action)));
  await get('close').click();assert.deepEqual(errors,[]);
  console.log('PASS private gallery, favorite search, natural-language recall, pair resume after reload, preferences and safe removal');
  await page.setViewportSize({width:390,height:780});
  const marker=calls.length;
  for(const phrase of ['let me know when my report is ready','watch for a message from Mike','notify me when my meeting starts']){
    const accepted=await page.evaluate(text=>{
      document.querySelector('#chatInput').value=text;
      return document.querySelector('#chatForm').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
    },phrase);
    assert(accepted,'ordinary requests must go to Chat');
  }
  await command('I like that blue jacket in my saved looks. Let me know when the large is available for under $75.');
  await get('picks').getByText('Review alert').click();
  assert.deepEqual(calls.slice(marker).filter(c=>c.action==='try_on_picks').map(c=>[c.query,c.budget,c.watch]),[['blue jacket large','74.99',true]]);
  const panel=get('option-panel');
  await panel.getByText('Price history').click();
  assert.equal(await panel.getByText('Buy Now').count(),0);
  assert.equal(await panel.getByLabel(/Alert price/).inputValue(),'74.99');
  await panel.getByText('Watch this option').click();
  await panel.getByText(/Watching at/).waitFor();
  await get('grants').selectOption('0');await get('portrait').waitFor();
  await get('generate').click();await get('output').waitFor();
  await get('variant').selectOption(option2.id);
  await panel.getByText('Buy Now').waitFor();
  await get('generate').click();await get('output').waitFor();
  const fittings=calls.slice(marker).filter(c=>c.action==='try_on_generate');
  assert.deepEqual(fittings.map(f=>[f.option,f.product.id,f.portrait.id]),[[sku.id,90,5],[option2.id,91,5]]);
  assert.notEqual(fittings[0].request,fittings[1].request);
  assert(await d.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
  await get('close').click();
  await page.goto('http://127.0.0.1:'+server.address().port+'/?conversation_id=11&vp3_watch='+alert.ref);
  await get('watch-list').getByText('Keep watching').click();
  assert(!new URL(page.url()).searchParams.has('vp3_watch'));
  await get('watch-list').getByText('Compare').click();
  await get('look-left').waitFor();
  await get('close').click();
  await command('/shop jacket under $80');
  await get('picks').getByText('Similar to a favorite').waitFor();
  await get('watch-list').getByText('Stop watching').click();
  await get('watch-list').getByText(/No active alerts/).waitFor();
  assert(!calls.slice(marker).some(c=>['try_on_option_shop','try_on_shop','try_on_product_interest'].includes(c.action)));
  await get('close').click();assert.deepEqual(errors,[]);
  console.log('PASS mobile shopping commands, watch, two variant fittings, deep link, comparison and cancellation');
  console.log('Passed upload, approved and reused portraits, two-reference generation, one-time screen crop, camera and extension handoff journeys.');
}finally{await browser.close();server.close();}
