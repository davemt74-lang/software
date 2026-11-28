import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
import {randomUUID} from 'node:crypto';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const context=await browser.newContext({viewport:{width:1280,height:900}}),page=await context.newPage();
const errors=[],requests=[],jobs=new Map(),autoJobs=new Map();let providerCalls=0,loseAdmission=false,loseReads=false,holdPixels=null;
page.on('pageerror',error=>errors.push(error.message));
const png='iVBORw0KGgoAAAANSUhEUgAAAUAAAAC0CAYAAADl5PURAAAFXElEQVR4nO3UQY5cRRBF0d6Tl8KEiSWWwQpYFgtiYCQ2YGRDicZuml9V/+eLyDiDM08p492X3/74/TPARC/pBwCkCCAwlgACYwkgMJYAAmMJIDCWAAJjCSAwlgACYwkgMJYAAmMJIDCWAAJjCSAwlgACYwkgMJYAAmMJIDCWAAJjCSAwlgACYwkgMJYAAmMJIDCWAMIGPv368W7pN1cggNDYI+ETwn8IIDR0RviEUAChnSviNzWCAghNXBm+qSEUQGhgZfwmRVAAobhE/KZEUAChOAG8jgBCYcn4TYigAEJR6fBNiKAAQlHp6AkgEJEO3oQI/vjLzwIIFaVjt3MAv4TvRgChmHTodo3g6/AJIBSVjtxuAXwrfAIIRaUjt0sA3wufAEJR6ch1D+CR8AkgFJWOXNcA3hM+AYSi0pHrFsBHwieAUFQ6cl0C+Ez4BBCKSkeuegDPCJ8AQlHpyFUN4JnhE0AoKh25agG8InwCCEWlI1clgFeGTwChqHTk0gFcET4BhKLSkUsFcGX4BBAKS4duZfwS4RNAKCwduxUBTIZPAKG4dPCuil86egIIDaSjd3YA07ETQGgmHb4z4peOnABCY13jl46bAMIGugUwHTUBhM10iF86ZgIIG6sav3TEBBAGET4BhNGS8UtHSwCBr4RPAGE84RNA4ETpOAkgsFw6SgIILJeOkQACy6UjJIDAcun4VPDy4acfPt+kPwS4Xjo6lfwrgEII+0rHpqI3AyiGsI90ZCr73wAKIfSUjksHhwMohtBDOiqdPBRAIYR60jHp6KkAiiHkpSPS2WkBFEJYKx2PHZweQDGEa6WjsZNLAyiEcJ50LHa0JIBiCI9LR2JnywMohHBMOg4TxAIohvC2dBQmKRFAIQThGx9AMWSidAQmKxtAIWR36fHTIIBiyG7So6dpAIWQztJjZ5MAiiGdpEfOxgEUQqpKj5tBARRDqkiPmuEBFEIS0mNGAMWQ5dIjRgCFkOXS40UAxZDl0qNFAIWQ5dJjRQDFkOXSI0UAhZDl0uNEAEtIDxHhQwDj0sNE+BDAEtJjRfgQwLj0eBE+BLCE9KARPu4jgEI4Rnps1COAYri99MioSwCFcFvpcVGfAIrhdtKjog8BFMJtpMdEPwJYRDoenaVHRF8CWEw6Jp2kx0N/AlhYOjBVpUfDPgSwgXRwqkiPhf0IYDPpCAkfOxHAptJREj52IIAbSIdK+OhKADeSDpfw0Y0AbiodM+GjAwHcXDpuwkdlAjhIOnjCRzUCOJDwwV8EcDjhYzIB5CvhYyIB5DvCxxQCyH8SPnYngBwifOxIALmL8LETAeRh6eOFR91uWAB5WvqY4ahvb1cAOVX6wOFb792rAHKJ9NHDkTsVQC6XHgJz3HubAsgy6XGwr0dvUgCJSA+G/s64QwEkKj0i+jnz/gSQMtLDoq6rbk4AKSc9Nuq4+tYEkNLSA2S/6L0mgLSQHiV7he9GAGknPVR6R+81AaSt9HjpG74bAWQL6UHTJ3qvCSBbSY+cHuG7EUC2lR7+ZOm/P0oA2V46BpOk//peAsgo6UDsKP2nzxBARkpHYwfpPzyDADJeOiSdpP/qbAIIf0vHpbL031xFAOEN6eBUkP6DFQQQ3pGOkPBdSwDhoHSYRO98Agh3SsdK+M4jgPCEdMBE7zkCCCdIR034HiOAcLJ06ETvOAGEiwhffQIIC4heTQIICwlfLQIIIaKXJ4AQJnw5AgiFiN5aAggFCd8aAgiMJYDAWAIIjCWAwFgCCIwlgMBYAgiMJYDAWAIIjCWAwFgCCIwlgMBYAgiMJYDAWAIIjCWAwFgCCIwlgMBYAgiM9Scy2nP17eKdtwAAAABJRU5ErkJggg==';
await page.route('https://canvas-images.test/',route=>route.fulfill({contentType:'text/html',body:'<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><main id="host"></main>'}));
await page.route('https://canvas-images.test/api',async route=>{
  const input=route.request().postDataJSON();requests.push(input);assert.equal(input.canvas_id,'10000000-0000-4000-8000-000000000001');
  assert.equal(input.expected_permission,'a'.repeat(64));assert.equal(input.revision,1);
  const reply=value=>route.fulfill({json:{ok:true,...value}});
  if(input.action==='image_generate'){
    const automatic=input.options.automatic,event=automatic?automatic.trigger+':'+automatic.key:null;
    let job=event?autoJobs.get(event):[...jobs.values()].find(job=>job.request_id===input.request_id);
    if(!job){job={id:randomUUID(),request_id:input.request_id,trigger:automatic?.trigger||'manual',status:'queued',title:input.options.title||'A cactus',message:'',
      image_available:false,saved_to_library:false};jobs.set(job.id,job);}
    if(event)autoJobs.set(event,job);
    if(loseAdmission){loseAdmission=false;return route.fulfill({status:502,json:{error:'Connection interrupted.'}});}
    return reply({image_job:job});
  }
  if(input.action==='image_list'){
    if(loseReads)return route.fulfill({status:503,json:{error:'History connection interrupted.'}});
    return reply({image_jobs:[...jobs.values()].reverse()});
  }
  const job=jobs.get(input.generation_id);assert.ok(job);
  if(input.action==='image_advance'){
    if(job.status==='queued'){providerCalls++;job.status='generating';await new Promise(resolve=>setTimeout(resolve,250));job.status='completed';job.image_available=true;job.saved_to_library=true;}
    return reply({image_job:job});
  }
  if(input.action==='image_status')return reply({image_job:job});
  if(input.action==='image_pixels'){
    if(holdPixels)await holdPixels;
    return reply({image_pixels:{id:job.id,title:job.title,data:'data:image/png;base64,'+png}});
  }
  throw Error('Unknown image API '+input.action);
});
const artifact={html:'<h1>Canvas image lab</h1><label>Image prompt<input id="prompt" value="A cactus"></label><button id="generate">Generate image</button><button id="show">Show latest</button><div id="image"></div><p id="state"></p><p id="startup"></p><p id="privacy"></p>',
  css:'body{font:16px system-ui}input,button{font:inherit;min-height:44px;max-width:100%;box-sizing:border-box}label{display:flex;flex-direction:column;gap:8px}button{margin:8px 8px 8px 0}#image{width:100%}',
  js:`let prompt='A cactus',latest=null;const render=job=>{latest=job;CanvasUI.text('#state',job.status);CanvasUI.text('#privacy',JSON.stringify(Object.keys(job)));};
    CanvasUI.on('#prompt','input',event=>{prompt=event.value;});
    CanvasImages.generate({prompt:'Unsolicited startup image'}).catch(error=>CanvasUI.text('#startup',error.message));
    CanvasImages.list().then(jobs=>{if(jobs[0])render(jobs[0]);}).catch(error=>CanvasUI.text('#state',error.message));
    CanvasUI.on('#generate','click',async()=>{try{CanvasUI.text('#state','Requesting…');render(await CanvasImages.generate({prompt}));}catch(error){CanvasUI.text('#state',error.message);}});
    CanvasUI.on('#show','click',async()=>{if(latest?.image_available)try{const shown=await CanvasImages.show('#image',latest.id);CanvasUI.text('#privacy',JSON.stringify(shown));}catch(error){CanvasUI.text('#state',error.message);}});
    setInterval(async()=>{if(latest&&['queued','generating'].includes(latest.status))try{render(await CanvasImages.status(latest.id));}catch(error){CanvasUI.text('#state',error.message);}},1500);`
};
async function mount(mode='live',{triggers=[],source=artifact,failed=false,bridgeTriggers=triggers}={}){
  await page.goto('https://canvas-images.test/');
  for(const name of ['coding-canvas-runtime-v1.js','coding-canvas-images-v1.js'])await page.addScriptTag({content:await fs.readFile(new URL('../'+name,import.meta.url),'utf8')});
  await page.evaluate(({artifact,mode,triggers,bridgeTriggers})=>{
    const runtime=window.VP3CanvasRuntimeV1,frame=document.createElement('iframe'),nonce=runtime.token();
    frame.style='width:100%;height:780px;border:0';frame.sandbox='allow-scripts';
    const current=()=>window.fixtureFrame===frame&&frame.isConnected;
    const bridge=window.VP3CanvasImagesHostV1.createBridge({context:{owner:1,agent:7,canvasId:'10000000-0000-4000-8000-000000000001',
      revision:1,sourceHash:'b'.repeat(64),permission:'a'.repeat(64),automaticTriggers:bridgeTriggers},isCurrent:current,
      request:async(action,fields,signal)=>{const response=await fetch('/api',{method:'POST',headers:{'Content-Type':'application/json'},signal,body:JSON.stringify({action,...fields})});
        const result=await response.json();if(!response.ok)throw Object.assign(new Error(result.error),{status:response.status});return result;},
      reply:data=>frame.contentWindow.postMessage({channel:runtime.channel,nonce,...data},'*')});
    window.fixtureFrame=frame;window.fixtureBridge=bridge;window.fixtureMessages=[];
    window.addEventListener('message',event=>{if(event.source!==frame.contentWindow||event.origin!=='null'||event.data?.channel!==runtime.channel||event.data.nonce!==nonce)return;
      window.fixtureMessages.push({kind:event.data.kind,action:event.data.action});if(event.data.kind==='image_rpc')void bridge.receive(event.data);});
    frame.srcdoc=runtime.createDocument({channel:runtime.channel,nonce,parentOrigin:location.origin,artifact,state:{},workerKey:runtime.token(),
      maxText:runtime.maxText,stateLimit:runtime.stateLimit,canSaveState:true,images:{mode,automatic:{triggers,timer_interval_seconds:60}}});document.getElementById('host').replaceChildren(frame);
  },{artifact:source,mode,triggers,bridgeTriggers});
  await page.waitForFunction(failed=>window.fixtureMessages.some(message=>message.kind===(failed?'error':'ready')),failed);
  return page.frameLocator('iframe');
}
try{
  let app=await mount();await app.locator('#startup').getByText('Use a button to generate an image.').waitFor();
  assert.equal(requests.filter(r=>r.action==='image_generate').length,0,'No startup paid request can cross the gesture gate');
  await app.getByRole('button',{name:'Generate image',exact:true}).evaluate(button=>button.click());
  assert.equal(requests.filter(r=>r.action==='image_generate').length,0,'Untrusted programmatic clicks cannot authorize generation');
  await app.getByRole('button',{name:'Generate image',exact:true}).click();await app.locator('#state').getByText('completed',{exact:true}).waitFor();
  assert.equal(providerCalls,1);assert.equal(jobs.size,1);
  await app.getByRole('button',{name:'Show latest'}).click();await app.locator('#image img').waitFor();
  await app.locator('#image img').evaluate(image=>image.decode());
  assert.ok(await app.locator('#image img').evaluate(image=>image.naturalWidth>0));
  assert.equal(await app.locator('#privacy').textContent(),'{"shown":true}','Generated worker sees only the display acknowledgement');
  assert.doesNotMatch(await app.locator('#state').textContent(),/data:|api_key|asset_url/);
  assert.equal(await page.evaluate(()=>JSON.stringify(sessionStorage).includes('A cactus')),false,'Recovery storage contains no raw prompts');
  app=await mount();await app.locator('#state').getByText('completed',{exact:true}).waitFor();
  assert.equal(providerCalls,1,'Reopening restores image history without a new request');
  await app.getByRole('button',{name:'Show latest'}).click();await app.locator('#image img').waitFor();
  loseAdmission=true;
  await app.getByLabel('Image prompt').fill('A flowering cactus');await app.getByRole('button',{name:'Generate image',exact:true}).click();
  await page.waitForFunction(()=>window.fixtureMessages.filter(m=>m.action==='generate').length===1);
  await app.locator('#state').getByText('completed',{exact:true}).waitFor();
  assert.equal(providerCalls,2,'A lost admission response recovers one original request');
  loseAdmission=true;loseReads=true;
  await app.getByLabel('Image prompt').fill('A tall cactus');await app.getByRole('button',{name:'Generate image',exact:true}).click();
  await app.locator('#state').getByText('Connection interrupted.').waitFor();
  const uncertain=requests.filter(r=>r.action==='image_generate').at(-1).request_id;assert.equal(jobs.size,3);
  // Reload while reads are unavailable, then retry the same deliberate interaction.
  app=await mount();await app.locator('#state').getByText('History connection interrupted.').waitFor();loseReads=false;
  await app.getByLabel('Image prompt').fill('A tall cactus');await app.getByRole('button',{name:'Generate image',exact:true}).click();
  await page.waitForFunction(()=>window.fixtureMessages.some(m=>m.action==='generate'));
  await app.locator('#state').getByText('completed',{exact:true}).waitFor();assert.equal(jobs.size,3);assert.equal(providerCalls,3);
  assert.equal(requests.filter(r=>r.action==='image_generate'&&r.request_id===uncertain).length,1,'Uncertain recovery uses a read before any second admission');
  let release;holdPixels=new Promise(resolve=>{release=resolve;});
  const pixelsRequest=page.waitForRequest(r=>r.postDataJSON()?.action==='image_pixels');
  await app.getByRole('button',{name:'Show latest'}).click();await pixelsRequest;
  await page.evaluate(()=>{window.fixtureBridge.close();window.fixtureFrame.remove();});release();holdPixels=null;
  assert.equal(await page.locator('#host img').count(),0,'Late private bytes are withdrawn after the account/frame closes');
  const paid=requests.filter(r=>r.action==='image_generate').length;
  app=await mount('sample');await app.getByRole('button',{name:'Generate image',exact:true}).click();
  await app.locator('#state').getByText('completed',{exact:true}).waitFor();await app.getByRole('button',{name:'Show latest'}).click();
  await app.getByText('Preview sample · no image generated or credits used.').waitFor();
  await app.locator('#image img').evaluate(image=>image.decode());
  assert.equal(requests.filter(r=>r.action==='image_generate').length,paid,'Sample previews never admit a paid request');
  for(const width of [1280,390]){await page.setViewportSize({width,height:900});assert.ok(await app.locator('body').evaluate(body=>body.scrollWidth<=innerWidth),'Image app fits desktop and phone widths');}
  await page.addStyleTag({content:await fs.readFile(new URL('../chat-coding-canvas-v1.css',import.meta.url),'utf8')});
  await page.evaluate(()=>{
    const host=document.createElement('section');host.id='permissions';document.getElementById('host').prepend(host);
    const settings={available:true,enabled:false,phone_enabled:false,daily_limit:5,revision_token:'c'.repeat(64),can_manage:true};
    const current={key:'first-app',canvasId:'10000000-0000-4000-8000-000000000001',revision:1,settings};
    window.permissionRequests=[];window.permissionSaves=0;
    window.permissions=window.VP3CanvasImagesHostV1.createPermissions({host,getContext:()=>current,
      request:async(action,fields)=>{window.permissionRequests.push({action,...fields});
        if(window.stalePermission){window.stalePermission=false;throw new Error('Canvas image permissions changed. Reopen the app.');}
        return {image_generation:{...settings,...fields.settings,revision_token:'d'.repeat(64)}};},
      onSaved:value=>{window.permissionSaves++;current.settings=value;}});
    window.permissions.bind(current);
  });
  const permission=page.getByRole('group',{name:'Image generation',exact:true});
  assert.equal(await permission.getByLabel('Also allow approved connected phones to generate images').isEnabled(),false);
  assert.equal(await permission.getByLabel('Automatically generate when this app opens').isEnabled(),false);
  assert.equal(await permission.getByLabel('Minimum time between timer images (minutes)').isVisible(),false);
  await permission.getByLabel('Allow image generation in this app',{exact:true}).check();
  await permission.getByLabel('Also allow approved connected phones to generate images').check();
  await permission.getByLabel('Maximum image requests per 24 hours').fill('3');
  await permission.getByLabel('Automatically generate when this app opens').check();
  await permission.getByLabel('Automatically generate on app events').check();
  await permission.getByLabel('Automatically generate on a timer').check();
  await permission.getByLabel('Minimum time between timer images (minutes)').fill('2');
  await permission.getByRole('button',{name:'Save image permissions',exact:true}).click();
  await permission.getByText('Image generation enabled for this app version.').waitFor();
  const saved=await page.evaluate(()=>window.permissionRequests[0]);assert.deepEqual(saved.settings,{enabled:true,phone_enabled:true,daily_limit:3,
    automatic_triggers:['startup','event','timer'],timer_interval_seconds:120});
  assert.equal(saved.expected_permission,'c'.repeat(64));assert.equal(saved.revision,1);
  await page.evaluate(()=>{window.stalePermission=true;});await permission.getByRole('button',{name:'Save image permissions',exact:true}).click();
  await permission.getByText('Canvas image permissions changed. Reopen the app.').waitFor();
  await permission.getByRole('button',{name:'Reload image permissions'}).click();await permission.getByText('Image permissions refreshed.').waitFor();
  assert.equal(requests.filter(r=>r.action==='image_generate').length,paid,'Editing and reloading permissions never creates an image');
  for(const width of [1280,390]){await page.setViewportSize({width,height:900});assert.ok(await page.locator('body').evaluate(body=>body.scrollWidth<=innerWidth),'Image permission controls fit desktop and phone widths');}
  app=await mount('unavailable');await app.locator('#startup').getByText('Image generation is not enabled in this app.').waitFor();
  await app.getByRole('button',{name:'Generate image',exact:true}).click();await app.locator('#state').getByText('Image generation is not enabled in this app.').waitFor();
  assert.equal(requests.filter(r=>r.action==='image_generate').length,paid,'Public or ungranted runtimes cannot reach image admission');
  function automaticArtifact(trigger,key,{broken=false}={}){
    return {html:'<h1>Automatic image app</h1><p id="policy"></p><p id="state"></p><p id="privacy"></p><div id="image"></div>',
      css:'body{font:16px system-ui}#image{width:100%}',
      js:[
        "let latest;CanvasUI.text('#policy',JSON.stringify(CanvasImages.automatic));",
        "const render=async job=>{latest=job;CanvasUI.text('#state',job.status);if(job.image_available){const shown=await CanvasImages.show('#image',job.id);CanvasUI.text('#privacy',JSON.stringify(shown));}};",
        "CanvasImages.generate({prompt:'An automatic cactus',automatic:"+JSON.stringify({trigger,key})+"})",
        ".then(render).catch(error=>CanvasUI.text('#state',error.message));",
        "setInterval(async()=>{if(latest&&['queued','generating'].includes(latest.status))try{await render(await CanvasImages.status(latest.id));}catch(error){CanvasUI.text('#state',error.message);}},1500);",
        broken?"throw new Error('Broken source must never dispatch a paid startup request');":''
      ].join('\n')};
  }
  app=await mount('live',{source:automaticArtifact('startup','cover')});
  await app.locator('#state').getByText('The owner has not enabled this automatic image trigger for this app version.').waitFor();
  assert.equal(requests.filter(r=>r.action==='image_generate').length,paid,'Automatic calls remain default-off even when manual generation is enabled');
  app=await mount('live',{triggers:['startup'],bridgeTriggers:[],source:automaticArtifact('startup','cover')});
  await app.locator('#state').getByText('The owner has not enabled this automatic image trigger for this app version.').waitFor();
  assert.equal(requests.filter(r=>r.action==='image_generate').length,paid,'A stale or widened iframe policy cannot bypass the trusted host policy');
  app=await mount('live',{triggers:['startup'],source:automaticArtifact('startup','broken-cover',{broken:true}),failed:true});
  await page.waitForTimeout(350);
  assert.equal(requests.filter(r=>r.action==='image_generate').length,paid,'Startup code must finish healthy before a queued automatic request reaches admission');
  app=await mount('live',{triggers:['startup'],source:automaticArtifact('startup','cover')});
  await app.locator('#state').getByText('completed',{exact:true}).waitFor();await app.locator('#image img').evaluate(image=>image.decode());
  assert.equal(providerCalls,4,'An approved startup needs no click and generates once');
  assert.equal(await app.locator('#privacy').textContent(),'{"shown":true}','Automatic code still receives no private image bytes');
  assert.deepEqual(JSON.parse(await app.locator('#policy').textContent()),{triggers:['startup'],timer_interval_seconds:60});
  const ordered=await page.evaluate(()=>window.fixtureMessages.map(m=>m.kind==='image_rpc'?m.action:m.kind));
  assert.ok(ordered.indexOf('ready')<ordered.indexOf('generate'),'Parent readiness precedes paid automatic admission');
  await page.evaluate(()=>sessionStorage.clear());
  app=await mount('live',{triggers:['startup'],source:automaticArtifact('startup','cover')});
  await app.locator('#state').getByText('completed',{exact:true}).waitFor();assert.equal(providerCalls,4,'A fresh host reuses the original automatic event');
  loseAdmission=true;loseReads=true;
  app=await mount('live',{triggers:['event'],source:automaticArtifact('event','scene-2')});
  await app.locator('#state').getByText('Connection interrupted.').waitFor();
  const uncertainAutomatic=requests.filter(r=>r.action==='image_generate').at(-1).request_id;
  app=await mount('live',{triggers:['event'],source:automaticArtifact('event','scene-2')});
  await app.locator('#state').getByText('History connection interrupted.').waitFor();loseReads=false;
  app=await mount('live',{triggers:['event'],source:automaticArtifact('event','scene-2')});
  await app.locator('#state').getByText('completed',{exact:true}).waitFor();
  assert.equal(providerCalls,5);assert.equal(requests.filter(r=>r.action==='image_generate'&&r.request_id===uncertainAutomatic).length,1,'Automatic reload recovery reads the admitted event before attempting another admission');
  const beforeSample=requests.filter(r=>r.action==='image_generate').length;
  app=await mount('sample',{source:automaticArtifact('timer','preview-period')});
  await app.getByText('Preview sample · no image generated or credits used.').waitFor();
  assert.equal(requests.filter(r=>r.action==='image_generate').length,beforeSample,'Automatic timer previews render samples and spend no credits');
  app=await mount('unavailable',{source:automaticArtifact('event','public-event')});
  await app.locator('#state').getByText('Image generation is not enabled in this app.').waitFor();
  assert.equal(requests.filter(r=>r.action==='image_generate').length,beforeSample,'Public automatic runtimes have no paid authority');
  assert.deepEqual(errors,[]);
  console.log('Canvas images browser passed: genuine manual clicks, default-off automatic grants, healthy startup before admission, event/reload recovery, private rendering, timer samples, permission edits and phone sizing.');
}finally{await browser.close();}
