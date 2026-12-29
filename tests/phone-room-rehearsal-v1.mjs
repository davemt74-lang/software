// node tests/phone-room-rehearsal-v1.mjs /absolute/path/rehearsal.html [screenshot-prefix]
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFile,writeFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import {isAbsolute} from 'node:path';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const [file,prefix]=process.argv.slice(2);
if(prefix)assert.ok(isAbsolute(prefix));
const html=await readFile(file,'utf8');
const source=(name,ext)=>readFile(new URL('../modules/phone-room-'+name+'-v1.'+ext,import.meta.url),'utf8');
const css=await source('rehearsal','css');
const script=[...html.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/gi)];
assert.equal(script.length,2);
const executable=script.find(([,attrs])=>!attrs.includes('application/json'))[2];
const capture=(await source('capture','js')).replace(/^export (?=class |function |const )/gm,'').trim();
const ui=(await source('rehearsal','js')).replace(/^import .*?;\s*/,'').trim();
const hash=createHash('sha256').update(executable).digest('base64');
assert.ok(executable.trim().startsWith(capture)&&executable.trim().endsWith(ui)&&
  /^[;\s]*$/.test(executable.trim().slice(capture.length,-ui.length)),'Unexpected code in the rehearsal');
assert.ok(html.includes(css.trim())&&html.includes("script-src 'sha256-"+hash+"'")&&
  html.includes("default-src 'none'")&&html.includes("connect-src 'none'"),'Check compiled assets and policy');
const url='https://room-rehearsal.invalid/';
const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH,
  args:['--disable-webgl','--disable-accelerated-2d-canvas']});
const events=[];
try{
  const ctx=await browser.newContext({viewport:{width:1280,height:800},offline:true,permissions:[],
    hasTouch:true,acceptDownloads:false,serviceWorkers:'block',reducedMotion:'reduce'});
  let served=0;
  await ctx.route('**/*',route=>{
    const request=route.request();
    if(served<2&&request.isNavigationRequest()&&request.method()==='GET'&&request.url()===url){
      ++served;
      return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
    }
    events.push('external request');
    return route.abort();
  });
  await ctx.addInitScript(()=>{
    const denied=[];
    Object.defineProperty(window,'denied',{value:denied});
    const stop=name=>()=>{denied.push(name);throw Error('Unavailable in rehearsal');};
    for(const name of ['localStorage','sessionStorage','indexedDB','caches','MediaRecorder','Notification']){
      Object.defineProperty(window,name,{get:stop(name)});
    }
    for(const name of ['getUserMedia','getDisplayMedia','enumerateDevices']){
      if(navigator.mediaDevices)navigator.mediaDevices[name]=stop(name);
    }
    navigator.sendBeacon=stop('beacon');
    navigator.geolocation.getCurrentPosition=stop('location');
    navigator.geolocation.watchPosition=stop('location');
    window.fetch=stop('fetch');
    for(const method of ['toBlob','toDataURL','captureStream'])HTMLCanvasElement.prototype[method]=stop(method);
    addEventListener('securitypolicyviolation',()=>denied.push('content policy'));
    const now=Date.now;
    window.offset=0;
    Date.now=()=>now()+window.offset;
  });
  const page=await ctx.newPage();
  page.setDefaultTimeout(10000);
  for(const event of ['download','popup','pageerror','worker','websocket','dialog'])
    page.on(event,()=>events.push(event));
  await page.goto(url);
  const get=selector=>page.locator(selector);
  const tap=id=>get('#'+id).tap();
  const wait=id=>get('#'+id).waitFor({state:'visible'});
  const noPreview=async()=>assert.equal(await get('img,canvas,video,audio,iframe,form,a').count(),0);
  async function cleared(){
    await wait('approve');
    await noPreview();
    assert.equal(await get('#timer').textContent(),'');
    assert.equal(await get('#actions button').count(),1);
  }
  async function open(){
    await tap('approve');
    await wait('release');
    await noPreview();
    await tap('release');
    await wait('take');
    await noPreview();
  }
  async function fit(width,height){
    await page.setViewportSize({width,height});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth&&
      [...document.querySelectorAll('button')].every(el=>{
        const rect=el.getBoundingClientRect();
        return rect.height>=44&&rect.left>=0&&rect.right<=innerWidth;
      })),'Controls clipped or too small at '+width);
  }
  async function shot(suffix){
    if(prefix)await writeFile(prefix+'-'+suffix+'.png',await page.screenshot({fullPage:true}),{flag:'wx',mode:0o600});
  }
  async function hide(){
    await page.evaluate(()=>{
      Object.defineProperty(document,'hidden',{configurable:true,value:true});
      document.dispatchEvent(new Event('visibilitychange'));
      delete document.hidden;
    });
    await cleared();
  }
  await cleared();
  const original=await get('#fixture').textContent();
  await shot('desktop');
  for(const [w,h] of [[320,568],[568,320],[768,960],[390,844]])await fit(w,h);
  await tap('approve');
  await tap('cancel');
  await cleared();
  // Neither tab may acquire the other one's active fixture or inherit its grant.
  const other=await ctx.newPage();
  other.setDefaultTimeout(6500);
  await other.goto(url);
  for(const [first,second] of [[page,other],[other,page]]){
    for(const tab of [first,second]){
      await tab.locator('#approve').click();
      await tab.locator('#release').click();
      if(tab===first)await tab.locator('#take').waitFor();
    }
    await second.locator('#approve').waitFor();
    assert.match(await second.locator('#prompt').innerText(),/Another tab/);
    assert.equal(await second.locator('canvas,img,video').count(),0);
    await first.locator('#cancel').click();
    await first.locator('#approve').waitFor();
  }
  assert.deepEqual(await other.evaluate(()=>denied),[]);
  await other.close();
  console.log('PASS exclusive practice camera across two tabs in both start orders');
  await open();
  await tap('take');
  await wait('plate canvas'); // Validate the actual masked browser pixels below.
  assert.ok(await page.evaluate(()=>{
    const canvas=document.querySelector('#plate canvas');
    const ctx=canvas.getContext('2d');
    const masked=x=>ctx.getImageData(x,0,48,24).data.every((n,i)=>n===(i%4===3?255:0));
    return canvas.width===960&&canvas.height===720&&masked(0)&&masked(912)&&
      ctx.getImageData(300,100,5,5).data.some((n,i)=>i%4!==3&&n>30);
  }));
  assert.deepEqual(await get('.meters b').allTextContents(),['Fresh frame','Clear','Aligned','1 / 15']);
  await shot('phone');
  await fit(320,568);
  await tap('cancel');
  await cleared();

  // Keep one skipped position until the other 14 pass. Only that gap can be retaken.
  await open();
  await tap('take');
  await wait('plate canvas');
  await tap('skip');
  await tap('run');
  await wait('retake');
  assert.equal(await get('#heading').textContent(),'View 2 is unknown');
  assert.equal(await get('.progress .ok').count(),14);
  assert.equal(await get('.progress .gap').count(),1);
  assert.equal(await get('#review,img').count(),0);
  await tap('retake');
  await wait('review');
  assert.equal(await get('.progress .ok').count(),15);
  assert.equal(await get('img').count(),0);
  await tap('review');
  await wait('keep');
  await get('img').evaluate(img=>img.decode());
  assert.equal(await get('canvas').count(),0);
  assert.ok(await page.evaluate(()=>document.querySelector('img').src===
    JSON.parse(document.getElementById('fixture').textContent).candidate.image));
  await fit(1280,800);
  await shot('review');
  await tap('keep');
  await wait('clear');
  assert.match(await get('#prompt').textContent(),/saved room is unchanged/);
  await hide();

  await open();
  await tap('run');
  await wait('plate canvas');
  await tap('pause');
  await wait('take');
  assert.ok(await get('.progress .ok').count()<15);
  await hide();
  await open();
  await tap('run');
  await wait('review');
  await tap('review');
  await tap('discard');
  await cleared();

  // A partial set can finish without drawing a candidate or inventing evidence.
  await open();
  await page.evaluate(()=>{
    for(let i=0;i<15;i++)document.getElementById('skip').click();
  });
  await wait('finish');
  await tap('finish');
  assert.match(await get('#heading').textContent(),/15 views left unknown/);
  await noPreview();
  await tap('restart');
  await cleared();

  // Hold a decoded image until after cancel. Its delayed resolution cannot repaint.
  await open();
  await page.evaluate(()=>{
    const decode=HTMLImageElement.prototype.decode;
    HTMLImageElement.prototype.decode=async function(){
      await decode.call(this);
      await new Promise(resolve=>{window.resumeFrame=resolve;});
    };
  });
  await tap('take');
  await page.waitForFunction(()=>typeof window.resumeFrame==='function');
  await tap('cancel');
  await page.evaluate(()=>window.resumeFrame());
  await cleared();
  await open();
  await page.evaluate(()=>{window.offset=301000;});
  await cleared();
  assert.match(await get('#prompt').textContent(),/expired/);
  assert.equal(original===await get('#fixture').textContent(),true);
  assert.deepEqual(await page.evaluate(()=>window.denied),[]);
  assert.deepEqual(await ctx.cookies(),[]);
  assert.deepEqual(events,[]);
  assert.equal(page.url(),url);
  console.log('PASS 15 views, both masks, missing view, review, keep and discard, cancellation, pause, expiry, late decode and concealment');
  console.log('PASS desktop and touch, no device, encoding, storage, network or navigation');
}finally{
  await browser.close();
}
