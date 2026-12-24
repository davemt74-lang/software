// A different disposable account from the one under observation. No outbound requests.
import {chromium} from 'playwright';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const limits=JSON.parse(readFileSync(new URL('./autonomous-load-limits-v7.json',import.meta.url),'utf8'));

export function checkColdTimings(timings,pages) {
  assert.equal(timings.length,20);
  assert.equal(pages.length,6);
  assert.ok(timings.every(ms=>ms>=0&&ms<limits.chat_ms),'Every cold Chat start must be under '+limits.chat_ms+' ms');
  assert.ok(pages.every(ms=>ms>=0&&ms<limits.page_ms),'Upgrade and DDD must be under '+limits.page_ms+' ms');
}

export async function autonomousColdStarts(origin, session, read, diagnostics, stallStart, phase2=false) {
  const browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
  const timings=[],pages=[];
  const check=async uri=>{
    const t=performance.now();
    const response=await read(uri);
    const body=await response.text();
    if(uri===diagnostics)assert.equal(JSON.parse(body).diagnostics.conversation_id,8);
    else assert.match(body,/id="upgradeStatus"/);
    const ms=Math.ceil(performance.now()-t);
    pages.push(ms);
    console.log('PAGE7',uri===diagnostics?'DDD':'Upgrade',ms);
  };
  try {
    for(let trial=1;trial<=10;trial++){
      for(const width of [1280,390]){
        const ctx=await browser.newContext({viewport:{width,height:844},isMobile:width===390,
          hasTouch:width===390,timezoneId:'America/Phoenix',serviceWorkers:'block'});
        try{
          await ctx.addCookies([{name:'PHPSESSID',value:session,url:origin,httpOnly:true,sameSite:'Lax'}]);
          const page=await ctx.newPage();
          await page.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());
          await page.goto(origin+'/chat.php',{waitUntil:'commit',timeout:10000});
          await page.waitForFunction(phase2=>{
            const chat=window.STONEFELLOW_CHAT_CONTINUITY_V87;
            const row=phase2?[...document.querySelectorAll('[data-chat-message-id]')].find(el=>el.textContent.includes('Offline acknowledgment 817')):document.querySelector('[data-chat-message-id="103"]'),box=document.querySelector('#chatInput');
            const visible=el=>{const r=el?.getBoundingClientRect();return r?.width>0&&r.height>0&&r.bottom>0&&r.top<innerHeight;};
            const ready=chat?.conversationId?.()===8 && chat.isReady() && !chat.isRestoring() &&
              visible(row)&&row.textContent.includes(phase2?'Offline acknowledgment 817':'Connected message')&&visible(box)&&!box.disabled&&!box.readOnly;
            if(ready)performance.mark('vp3-test-visible');
            return ready;
          },phase2,{timeout:6500});
          await page.locator('#chatInput').fill('Private test draft',{timeout:3000});
          // Require Playwright actionability including hit testing. Do not create messages.
          await page.locator('#sendChatButton').click({trial:true,timeout:3000});
          const stages=await page.evaluate(()=>{
            const action=Math.ceil(performance.now());
            const nav=performance.getEntriesByType('navigation')[0];
            return {action,firstByte:Math.ceil(nav.responseStart),html:Math.ceil(nav.responseEnd),
              visible:Math.ceil(performance.getEntriesByName('vp3-test-visible','mark')[0].startTime)};
          });
          // Keep Send readiness independent of the document's load event. Both
          // use the same navigation origin even if the load handler finishes first.
          await page.waitForLoadState('load',{timeout:limits.full_ms});
          await page.waitForFunction(()=>performance.getEntriesByType('navigation')[0].loadEventEnd>0,
            null,{timeout:limits.full_ms});
          stages.full=await page.evaluate(()=>Math.ceil(performance.getEntriesByType('navigation')[0].loadEventEnd));
          timings.push(stages.action);
          console.log('COLD7',width,trial,stages.action);
          console.log('STAGES7',JSON.stringify({width,trial,...stages}));
          assert.ok(stages.full>=stages.html&&stages.full<limits.full_ms,'Full Chat load exceeded the document target');
        }finally{await ctx.close();}
      }
      if(trial===1||trial===10){await check('upgrade.php');await check(diagnostics);}
    }
  }finally{await browser.close();}
  assert.ok(performance.now()-stallStart<125000,'cold starts overran the planned delay');
  await new Promise(resolve=>setTimeout(resolve,Math.ceil(125000-(performance.now()-stallStart))));
  await check('upgrade.php');await check(diagnostics);
  console.log('STALL7',Math.floor(performance.now()-stallStart));
  checkColdTimings(timings,pages);
  if(phase2)assert.ok(Math.max(...timings)<2000,'Send must be actionable in under 2s on each cold start');
}
