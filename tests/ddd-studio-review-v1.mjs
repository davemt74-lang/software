// Run with no argument for synthetic controls, or pass the local compiled review.html.
// Optional STUDIO04_SHOT captures only a compiled trial, never a test double.
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFile, writeFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import {isAbsolute} from 'node:path';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const read=ext=>readFile(new URL('../modules/ddd-studio-review-v1.'+ext,import.meta.url),'utf8');
const [js,css]=await Promise.all([read('js'),read('css')]);
const scriptHash=createHash('sha256').update(js).digest('base64');
const policy="default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; "+
  "script-src 'sha256-"+scriptHash+"'; form-action 'none'; connect-src 'none'";
const compiled=process.argv[2];
const shot=compiled&&process.env.STUDIO04_SHOT;
if(shot)assert.ok(isAbsolute(shot),'STUDIO04_SHOT must be an absolute filename');
const poses=['B1','B2'], methods=['simple','refine','hints'], scenes=['base','changed','hidden'];
const reference='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAQAAAADCAIAAAA7ljmRAAAAG0lEQVQIHWPkShdkgAFGrnRBBhhg5EoXZIABACTwAYogDCeBAAAAAElFTkSuQmCC';
const overlay='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAQAAAADCAIAAAA7ljmRAAAAHElEQVQIHWM0UrrPAAOMRkr3GWCA0UjpPgMMAABUxgOdFAkP3AAAAABJRU5ErkJggg==';
const marker='<img src="https://example.invalid/deny" onerror="window.injected=true">';

function fixture(){
  const runs=[];
  for(const pose of poses)for(const method of methods){
    const cases={};
    for(const key of scenes){
      const status={base:'passed',changed:'failed',hidden:'inconclusive'}[key];
      const unknown=key==='hidden'?['monitorRight']:[];
      const grade={status,unknown,reasons:status==='failed'?['silhouette:desk']:[],
        missing:[],extras:[],shell:{dimensionErrorM:[.01,.003,.025],anchorErrorM:[.014]},
        cameras:{positionM:[.01,.02],angleDeg:[.12,.20]},minIoU:key==='base'?.844:.71,
        views:[{id:'desk',scored:true,iou:.844},{id:'desk',scored:false,iou:.012}]};
      cases[key]={grade,fit:{shell:[5.99,2.803,4.475],unknown},blender:method!=='simple',
        reference,overlay,elapsedMs:325};
    }
    runs.push({pose,method,cases,summary:{status:'failed',reasons:['changed/silhouette:desk'],
      signedChangeErrorM:.071,fixedDriftM:.005,turnErrorDeg:1.2,riseErrorM:.004}});
  }
  runs[0].cases.changed.grade.unknown=[marker];
  runs[0].cases.hidden={reference,overlay:null,fit:null,grade:{status:'unsupported'}};
  runs[0].cases.hidden.reference='https://example.invalid/block.png';
  runs[0].cases.hidden.overlay='data:image/svg+xml,<svg></svg>';
  const eligible=runs.find(run=>run.pose==='B1'&&run.method==='hints');
  eligible.decision='review';
  eligible.summary={status:'passed',reasons:[]};
  for(const item of Object.values(eligible.cases)){
    Object.assign(item.grade,{status:'passed',minIoU:.844,reasons:[]});
  }
  return {revision:'sample',runs};
}

function markup(snapshot){
  return '<!doctype html><html lang="en"><meta charset="utf-8">'+
    '<meta http-equiv="Content-Security-Policy" content="'+policy+'">'+
    '<meta name="viewport" content="width=device-width,initial-scale=1">'+
    '<style>'+css+'</style><body><main id="review"></main>'+
    '<script id="snapshot" type="application/json">'+JSON.stringify(snapshot).replaceAll('<','\\u003c')+
    '</script><script>'+js+'</script></body></html>';
}

const url='https://studio-review.invalid/';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
  args:['--disable-webgl','--disable-accelerated-2d-canvas']});

async function check(html,actual){
  // Only execute the pinned local viewer and a non-executable JSON payload.
  assert.ok(html.includes('content="'+policy+'"'),'unexpected content policy');
  assert.ok(html.includes('<script>'+js+'</script>')&&html.includes('<style>'+css+'</style>'),
    'review source mismatch');
  assert.equal(html.match(/<script\b/gi)?.length,2);
  const ctx=await browser.newContext({viewport:{width:1280,height:800},offline:true,permissions:[],
    hasTouch:true,acceptDownloads:false,serviceWorkers:'block',reducedMotion:'reduce'});
  const events=[];
  try{
    let served=false;
    await ctx.route('**/*',route=>{
      const req=route.request();
      if(!served&&req.url()===url&&req.isNavigationRequest()&&req.method()==='GET'){
        served=true;
        return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
      }
      events.push('external request');
      return route.abort();
    });
    await ctx.addInitScript(()=>{
      const errors=[];
      Object.defineProperty(window,'observations',{value:errors});
      const deny=name=>()=>{errors.push(name);throw Error('Unavailable in this review')};
      for(const name of ['localStorage','sessionStorage','indexedDB','caches']){
        Object.defineProperty(window,name,{get:deny(name)});
      }
      for(const name of ['getUserMedia','getDisplayMedia','enumerateDevices']){
        if(navigator.mediaDevices)navigator.mediaDevices[name]=deny(name);
      }
      navigator.sendBeacon=deny('beacon');
      window.fetch=deny('fetch');
      addEventListener('securitypolicyviolation',()=>errors.push('content policy'));
    });
    const page=await ctx.newPage();
    page.setDefaultTimeout(7500);
    for(const event of ['download','popup','pageerror','worker','websocket','dialog']){
      page.on(event,()=>events.push(event));
    }
    await page.goto(url);
    const get=selector=>page.locator(selector);
    const choose=(id,key)=>get('#'+id).selectOption(key);
    assert.equal(await get('#pose').inputValue(),'B2');
    assert.equal(await get('#method').inputValue(),'refine');
    assert.equal(await get('#scene').inputValue(),'base');
    assert.equal(await get('select').count(),3);
    assert.equal(await get('button').count(),4);
    assert.equal(await get('a,form,input,iframe,video,canvas').count(),0);
    assert.equal(await get('#inspection').isVisible(),false);
    if(!actual){
      assert.ok(await get('#accept').isDisabled());
      assert.equal(await get('#layout-result').innerText(),'Passed');
      assert.equal(await get('#verdict').innerText(),'Failed');
      assert.deepEqual(await get('.stats b').allTextContents(),['84.4%','2.5 cm','2.0 cm','7.1 cm']);
    }
    const snapshot=await get('#snapshot').textContent();
    if(shot){
      await page.evaluate(()=>Promise.all([...document.images].map(image=>image.decode())));
      await writeFile(shot,await page.screenshot({fullPage:true}),{flag:'wx',mode:0o600});
    }

    for(const pose of poses)for(const method of methods)for(const scene of scenes){
      await choose('pose',pose);
      await choose('method',method);
      await choose('scene',scene);
      const result=await page.evaluate(async ({pose,method,scene})=>{
        const report=JSON.parse(document.getElementById('snapshot').textContent);
        const run=report.runs.find(r=>r.pose===pose&&r.method===method);
        const item=run.cases[scene];
        const label={passed:'Passed',failed:'Failed',inconclusive:'Inconclusive',unsupported:'Unavailable'};
        const want=[item.reference,item.overlay].filter(src=>src?.startsWith('data:image/png;base64,'));
        if (item.fit && want.length!==2) return false;
        const photos=[...document.images];
        await Promise.all(photos.map(image=>image.decode()));
        return photos.length===want.length&&photos.every((img,i)=>img.naturalWidth>0&&
          img.src===want[i]&&img.src.startsWith('data:image/png;base64,'))&&
          document.querySelector('#verdict').textContent===label[run.summary.status]&&
          document.querySelector('#layout-result').textContent===label[item.grade.status];
      },{pose,method,scene});
      assert.ok(result,'image or verdict differed from the chosen sealed case');
      assert.equal(await get('#decision').textContent(),'');
      if(!actual)assert.equal(await get('#accept').isEnabled(),pose==='B1'&&method==='hints');
      if(await get('#accept').isEnabled()){
        assert.equal(await get('#verdict').textContent(),'Passed');
        await get('#accept').click();
        assert.match(await get('#decision').textContent(),/saved layout is unchanged/);
      }
      assert.equal(await get('#inspection').isVisible(),false);
      if(!actual&&pose==='B1'&&method==='simple'&&scene==='changed'){
        assert.ok((await get('.notes').textContent()).includes(marker));
        assert.equal(await get('.notes img').count(),0);
      }
    }
    for(const [width,height] of [[1280,800],[390,844],[320,568],[568,320]]){
      await page.setViewportSize({width,height});
      await get('#inspect').tap();
      assert.ok(await get('#inspection').isVisible());
      assert.equal(await get('#inspect').getAttribute('aria-expanded'),'true');
      assert.equal(await get('.cards article').count(),3);
      assert.match(await get('.cards .active').innerText(),/Tracky/);
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth&&
        [...document.querySelectorAll('select,button')].every(el=>{
          const rect=el.getBoundingClientRect();
          return rect.left>=0&&rect.right<=innerWidth&&rect.height>=36;
        })));
      await get('#request').tap();
      assert.match(await get('#decision').innerText(),/No camera or message/);
      await get('#keep').tap();
      assert.match(await get('#decision').innerText(),/No changes were sent or saved/);
      await get('#inspect').tap();
      assert.equal(await get('#inspection').isVisible(),false);
    }
    assert.ok((await get('#snapshot').textContent())===snapshot,'sealed evidence changed');
    assert.ok(await page.evaluate(()=>!window.injected&&window.observations.length===0));
    assert.deepEqual(await ctx.cookies(),[]);
    assert.deepEqual(events,[]);
    assert.equal(page.url(),url);
  }finally{
    await ctx.close();
  }
}

try{
  await check(compiled?await readFile(compiled,'utf8'):markup(fixture()),Boolean(compiled));
  console.log('PASS Studio 01 local review · '+(compiled?'compiled':'synthetic')+
    ' · 18 selections · desktop and phone · no network, storage, devices or writes');
}finally{
  await browser.close();
}
