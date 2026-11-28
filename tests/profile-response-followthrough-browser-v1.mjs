import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import http from 'node:http';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const contract='vp3.profile-response-followthrough.v1',now=Date.parse('2030-01-15T12:00:00Z'),copy=value=>structuredClone(value);
const source=readFileSync(new URL('../profile-owner-followthrough-v1.js',import.meta.url),'utf8'),css=readFileSync(new URL('../profile-owner-followthrough-v1.css',import.meta.url),'utf8');
function envelope(overrides={}){return {contract,ready:true,truncated:false,server_now_ms:now,items:[{
  contract,request_id:71,conversation_id:101,visitor_message_id:501,request_revision:1,revision:1,status:'waiting',target_seconds:3600,
  waiting_since_ms:now,due_at_ms:now+3600000,remind_at_ms:now+3600000,last_reminded_at_ms:null,overdue:false,reminder_due:false,reminder_fired:false,reminder_delivery_needed:false,editable:true,server_now_ms:now,
  question_excerpt:'When can the owner reply? <img src=x onerror=alert(1)>',...overrides,
}]};}
const server=http.createServer((req,res)=>{
  if(req.url==='/widget.js'){res.writeHead(200,{'Content-Type':'text/javascript'});res.end(source);return;}
  res.writeHead(200,{'Content-Type':'text/html'});res.end(`<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:8px;font-family:Arial}*{box-sizing:border-box}${css}</style><main id="host"></main><textarea id="privateDraft">PRIVATE_OWNER_DRAFT</textarea><script src="/widget.js"></script><script>
    window.binding={conversation_id:101,chat_conversation_id:11,chat_agent_id:7,followthrough:${JSON.stringify(envelope())}};window.saves=[];
    window.widget=VP3ProfileOwnerFollowthroughV1.attach(document.querySelector('#host'),{endpoint:'/nested/api/profile-agent.php',csrf:'fixture',source:()=>window.binding,onSaved:result=>{window.saves.push(result);window.binding.followthrough=result.followthrough;window.widget.refresh();}});
    window.project=followthrough=>{window.binding.followthrough=followthrough;window.widget.refresh();};
  </script>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const base=`http://127.0.0.1:${server.address().port}`;let browser,checks=0;
const check=(ok,label)=>{assert.ok(ok,label);checks++;console.log('PASS '+label);};
async function fixture(timezoneId='UTC'){
  const context=await browser.newContext({viewport:{width:390,height:844},timezoneId}),page=await context.newPage(),calls=[],errors=[],holds=[],operations=new Map();let saved=envelope(),clock=now;
  page.on('pageerror',error=>errors.push(error.message));await page.addInitScript(value=>{Date.now=()=>value;},now);
  await page.route('**/nested/api/profile-agent.php',async route=>{
    const request=route.request(),input=request.postDataJSON();calls.push(input);assert.equal(input.action,'owner_response_reminder');assert.equal(input.csrf_token,'fixture');assert.equal(input.conversation_id,101);assert.equal(input.owner_request_id,71);assert.equal(input.chat_conversation_id,11);assert.equal(input.chat_agent_id,7);
    let duplicate=operations.has(input.request_id);if(duplicate)assert.deepEqual(input,operations.get(input.request_id));
    else{operations.set(input.request_id,copy(input));saved={...copy(saved),server_now_ms:++clock,items:saved.items.map(item=>item.request_id===input.owner_request_id?{...item,revision:item.revision+1,remind_at_ms:input.remind_at_ms}:item)};}
    const result={ok:true,contract,duplicate,followthrough:copy(saved)};
    const pending=holds.shift();if(pending){pending({input,result,release:async(payload=result,status=200)=>{await route.fulfill({status,json:payload}).catch(()=>{});},fail:async()=>{await route.abort('failed');}});return;}
    await route.fulfill({json:result});
  });
  await page.goto(base);await page.locator('summary').click();
  return {page,calls,errors,operations,context,get saved(){return copy(saved);},hold:()=>new Promise(resolve=>holds.push(resolve)),async choose(value){await page.locator('input[type=datetime-local]').fill(value);},async submit(){await page.getByRole('button',{name:'Save reminder',exact:true}).click();},async close(){check(errors.length===0,'reminder browser has no runtime errors');await context.close();}};
}
try{
  browser=await chromium.launch({headless:true,...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH?{executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH}:{})});
  for(const [timezone,value,expected] of [['UTC','2030-01-16T08:30','2030-01-16T08:30:00Z'],['America/New_York','2030-01-16T08:30','2030-01-16T13:30:00Z']]){
    const f=await fixture(timezone);check((await f.page.locator('.profile-owner-followthrough-timezone').innerText()).includes(timezone),'reminder input identifies '+timezone);
    check(await f.page.locator('.profile-owner-followthrough img').count()===0&&(await f.page.locator('.profile-owner-followthrough-excerpt').innerText()).includes('<img'),'visitor question remains text without active markup');
    const target=await f.page.locator('.profile-owner-followthrough-target').innerText();await f.choose(value);await f.submit();await f.page.getByText(/Reminder saved for/).waitFor();
    check(f.calls.length===1&&f.calls[0].remind_at_ms===Date.parse(expected),'local reminder converts to the exact UTC epoch in '+timezone);
    const confirmation=await f.page.locator('.profile-owner-followthrough-question [role=status]').innerText();
    check(confirmation.includes(timezone)&&confirmation.includes(timezone==='UTC'?'GMT':'GMT-5'),'saved confirmation exposes timezone and UTC offset');
    check(await f.page.locator('.profile-owner-followthrough-target').innerText()===target,'custom reminder preserves the displayed frozen target');
    check(await f.page.locator('#privateDraft').inputValue()==='PRIVATE_OWNER_DRAFT'&&!JSON.stringify(f.calls).includes('PRIVATE_OWNER_DRAFT'),'reminder never submits or clears the private Chat draft');
    check(await f.page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'reminder controls fit a 390px mobile viewport');
    await f.page.getByRole('button',{name:'Pause reminders',exact:true}).click();await f.page.getByText(/Reminders paused for this question/).waitFor();
    check(f.calls.at(-1).remind_at_ms===null&&await f.page.getByRole('button',{name:'Pause reminders',exact:true}).isDisabled(),'pause uses explicit null and disables only the absent reminder');await f.close();
  }
  {
    const f=await fixture('America/New_York');
    check(await f.page.evaluate(()=>VP3ProfileOwnerFollowthroughV1.localEpoch('2030-03-10T02:30'))===null,'nonexistent spring-forward local time is rejected without normalization');
    check(await f.page.evaluate(()=>VP3ProfileOwnerFollowthroughV1.localEpoch('2030-11-03T01:30'))===Date.parse('2030-11-03T05:30:00Z'),'fall-back local time resolves consistently to the first occurrence whose offset is displayed');
    await f.choose('2030-03-10T02:30');await f.submit();await f.page.getByText(/may not exist when daylight saving time changes/).waitFor();check(f.calls.length===0,'invalid DST input never reaches the mutation endpoint');
    const bad=envelope({due_at_ms:now+7200000});await f.page.evaluate(value=>window.project(value),bad);check(await f.page.locator('.profile-owner-followthrough').isHidden(),'contradictory target envelope clears the owner controls');await f.close();
  }
  {
    const f=await fixture();await f.choose('2030-01-16T08:30');const held=f.hold();await f.submit();const first=await held;await first.fail();await f.page.getByText(/Retry keeps the same request/).waitFor();
    await f.page.evaluate(value=>window.project(value),f.saved);await f.submit();await f.page.getByText(/Reminder saved for/).waitFor();
    check(f.calls.length===2&&JSON.stringify(f.calls[0])===JSON.stringify(f.calls[1])&&f.operations.size===1,'lost acknowledgment after a newer poll retries the original exact request once');await f.close();
  }
  {
    const f=await fixture();await f.choose('2030-01-16T08:30');const held=f.hold();await f.submit();const pending=await held;
    const newer=copy(pending.result.followthrough);newer.server_now_ms+=100;newer.items[0].revision+=1;newer.items[0].remind_at_ms=Date.parse('2030-01-17T14:00:00Z');
    await f.page.evaluate(value=>window.project(value),newer);await pending.release();await f.page.getByText(/Showing the newer reminder state/).waitFor();
    check(await f.page.evaluate(()=>window.saves.length)===0&&await f.page.evaluate(()=>window.binding.followthrough.items[0].revision)===newer.items[0].revision,'delayed successful save cannot replace a newer competing-tab schedule');
    check((await f.page.locator('.profile-owner-followthrough-question').innerText()).includes('Jan 17'),'newer displayed reminder survives the delayed response');await f.close();
  }
  for(const change of ['conversation','account','answered']){
    const f=await fixture();await f.choose('2030-01-16T08:30');const held=f.hold();await f.submit();const pending=await held;
    await f.page.evaluate(change=>{if(change==='account')window.binding=null;else if(change==='conversation')window.binding={...window.binding,conversation_id:202};else window.binding.followthrough={...window.binding.followthrough,items:[]};window.widget.refresh();},change);
    check(await f.page.locator('.profile-owner-followthrough-question').count()===0,'in-flight '+change+' transition immediately clears private question controls');await pending.release();await f.page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    check(await f.page.evaluate(()=>window.saves.length)===0&&await f.page.locator('.profile-owner-followthrough-question').count()===0,'late save cannot restore a previous '+change+' context');await f.close();
  }
  for(const status of [409,503]){
    const f=await fixture();await f.choose('2030-01-16T08:30');const held=f.hold();await f.submit();const pending=await held;
    const newer=copy(pending.result.followthrough);newer.server_now_ms+=100;newer.items[0].revision+=1;newer.items[0].remind_at_ms=Date.parse('2030-01-18T14:00:00Z');
    await f.page.evaluate(value=>window.project(value),newer);await pending.release({ok:false},status);
    await f.page.getByText(status===409?/question or reminder changed/:/Retry keeps the same request/).waitFor();
    check((await f.page.locator('.profile-owner-followthrough-question').innerText()).includes('Jan 18')&&await f.page.evaluate(()=>window.binding.followthrough.items[0].revision)===newer.items[0].revision,'delayed '+status+' save failure preserves the newest observed reminder on screen');await f.close();
  }
  {
    const f=await fixture();await f.choose('2030-01-16T08:30');await f.page.evaluate(()=>window.widget.refresh());
    check(await f.page.locator('input[type=datetime-local]').inputValue()==='2030-01-16T08:30','background refresh preserves an unsent reminder input');
    await f.page.locator('input[type=datetime-local]').focus();const save=f.page.getByRole('button',{name:'Save reminder',exact:true});for(let i=0;i<10&&!(await save.evaluate(node=>node===document.activeElement));i++)await f.page.keyboard.press('Tab');
    check(await save.evaluate(node=>node===document.activeElement),'reminder submit is reachable through native date segments by keyboard');await f.close();
  }
  console.log('PROFILE_RESPONSE_FOLLOWTHROUGH_BROWSER_V1=PASS '+checks+' checks');
}finally{await browser?.close();await new Promise(resolve=>server.close(resolve));}
