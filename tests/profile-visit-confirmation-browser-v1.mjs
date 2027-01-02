import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_EXECUTABLE||process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const client=readFileSync(new URL('../profile-visit-v1.js',import.meta.url));
const url='https://profile.test/profile.php?username=owner',ticket='d'.repeat(32);
try{
  const page=await browser.newPage(),posts=[];
  await page.clock.install();
  await page.addInitScript(()=>{
    let visible=false;
    Object.defineProperty(document,'visibilityState',{get:()=>visible?'visible':'hidden'});
    window.visibility=value=>{visible=value;document.dispatchEvent(new Event('visibilitychange'));};
  });
  await page.route('**/*',async route=>{
    if(route.request().method()==='POST'){
      assert.equal(route.request().url(),url);
      posts.push(route.request().postData());
      return route.fulfill({status:204});
    }
    if(route.request().url().endsWith('.js'))return route.fulfill({contentType:'text/javascript',body:client});
    return route.fulfill({contentType:'text/html',body:'<script defer src="/profile-visit-v1.js" data-vp3-visit="'+ticket+'" data-endpoint="'+url+'"></script><button>Chat</button>'});
  });
  await page.goto(url);
  await page.clock.fastForward(5000);
  assert.equal(await page.evaluate(()=>vp3ConfirmProfileVisit()),false);
  await page.evaluate(()=>visibility(true));
  await page.clock.fastForward(1000);
  await page.evaluate(()=>visibility(false));
  await page.clock.fastForward(5000);
  assert.equal(posts.length,0,'hidden and briefly visible pages stay silent');
  await page.evaluate(()=>{visibility(true);document.querySelector('button').click();document.dispatchEvent(new Event('pointerdown'));});
  await page.clock.fastForward(1000);
  assert.equal(posts.length,0,'synthetic events do not confirm a visit');
  const receipt=page.waitForResponse(r=>r.request().method()==='POST');
  await page.keyboard.press('Tab');
  assert.equal((await receipt).status(),204);
  await page.evaluate(async()=>{visibility(false);visibility(true);await Promise.all([vp3ConfirmProfileVisit(),vp3ConfirmProfileVisit()]);});
  await page.clock.fastForward(10000);
  assert.deepEqual(posts,['vp3_visit='+ticket],'one trusted interaction confirms only once across repeated visibility changes');
  console.log('PROFILE_VISIT_CONFIRMATION_BROWSER_V1=PASS');
}finally{await browser.close();}
