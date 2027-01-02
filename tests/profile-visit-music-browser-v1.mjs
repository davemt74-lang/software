// Real HTML audio and both production clients. All URLs are intercepted locally.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_EXECUTABLE||process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const scripts=['profile-visit-v1.js','assets/js/profile-music-discovery-v1.js'];
const ticket='a'.repeat(32), url='https://profile.test/profile.php?username=fixture-owner';
const posts=[],errors=[];
try {
  const page=await browser.newPage();
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',async route=>{
    const request=route.request(), path=new URL(request.url()).pathname.slice(1);
    if(scripts.includes(path))return route.fulfill({contentType:'text/javascript',body:readFileSync(new URL('../'+path,import.meta.url))});
    assert.equal(request.url(),url);
    if(request.method()==='POST'){
      posts.push(Object.fromEntries(new URLSearchParams(request.postData())));
      return route.fulfill({status:204});
    }
    return route.fulfill({contentType:'text/html',body:`<!doctype html>
      <script defer data-vp3-visit="${ticket}" data-endpoint="${url}" src="/${scripts[0]}"></script>
      <script defer src="/${scripts[1]}"></script>
      <section data-profile-music><audio controls preload="none" data-visit-recording="10"></audio></section>`});
  });
  await page.goto(url);
  // Silent PCM avoids network, licensed music and automation-specific fake media.
  await page.evaluate(async()=>{
    const wave=new ArrayBuffer(8000*30*2+44), view=new DataView(wave);
    for(const [index,text] of [[0,'RIFF'],[8,'WAVEfmt '],[36,'data']])new Uint8Array(wave,index,text.length).set(new TextEncoder().encode(text));
    for(const [index,n] of [[4,wave.byteLength-8],[16,16],[24,8000],[28,16000],[40,wave.byteLength-44]])view.setUint32(index,n,true);
    for(const [index,n] of [[20,1],[22,1],[32,2],[34,16]])view.setUint16(index,n,true);
    const player=document.querySelector('audio');
    player.src=URL.createObjectURL(new Blob([wave],{type:'audio/wav'}));
    player.muted=true;
    await player.play();
  });
  const played=seconds=>page.waitForFunction(n=>document.querySelector('audio').currentTime>=n,seconds,{timeout:12000});
  await played(3.5);
  assert.deepEqual(posts,[{vp3_visit:ticket}],'muted playback confirms only the visible page');
  const player=page.locator('audio');
  await player.evaluate(a=>{a.muted=false;a.currentTime=11;});
  await played(11.6);
  await player.evaluate(a=>a.pause());
  assert.equal(posts.length,1,'seek and partial play cannot report a listen');
  await player.evaluate(a=>a.play());
  await played(15.8);
  assert.deepEqual(posts,[{vp3_visit:ticket},{vp3_music_visit:ticket,catalog_track_id:'10'}],'one confirmed, advancing play submits only the scoped ID');
  await player.evaluate(async a=>{a.pause();a.currentTime=0;await a.play();});
  await played(4);
  assert.equal(posts.length,2,'replaying does not send another visit detail');
  assert.deepEqual(errors,[]);
  console.log('PROFILE_VISIT_MUSIC_BROWSER_V1=PASS');
} finally { await browser.close(); }
