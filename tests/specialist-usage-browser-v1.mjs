import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {createRequire} from 'node:module';

const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const browser=await chromium.launch({headless:true,args:['--no-sandbox'],executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
const origin='https://specialist-usage.test',artifacts=process.env.VP3_SM2_SCREENSHOT_DIR||path.join(os.tmpdir(),'vp3-specialist-usage-browser');
fs.mkdirSync(artifacts,{recursive:true});
const scripts=['chat-settings-v237.js','specialist-usage-v1.js','chat-specialist-management-v1.js','chat-specialist-rail-v1.js'];
const styles=['chat-settings-v237.css','specialist-usage-v1.css','chat-specialist-management-v1.css','chat-specialist-rail-v1.css'];
const source=file=>fs.readFileSync(new URL('../'+file,import.meta.url),'utf8');
const zero=()=>({executions:0,provider_executions:0,model_tokens:0,cloud_tokens:0,known_cost_micros:0,unknown_cost_requests:0,unknown_usage_requests:0,pending_requests:0,
  legacy_debit_entries:0,legacy_debit_model_tokens:0,legacy_debit_known_cost_micros:0,legacy_debit_unknown_cost_entries:0,unknown_split_requests:0,
  receipt_outside_period_debit_entries:0,receipt_outside_period_cloud_tokens:0,currency:'USD'});
const gmail={...zero(),executions:11,provider_executions:10,model_tokens:1000,cloud_tokens:500,known_cost_micros:45000,unknown_cost_requests:1,unknown_usage_requests:1,pending_requests:1,
  legacy_debit_entries:1,legacy_debit_model_tokens:200,legacy_debit_known_cost_micros:9000,receipt_outside_period_debit_entries:1,receipt_outside_period_cloud_tokens:50};
const unattributed={...zero(),executions:1,provider_executions:1,cloud_tokens:20,unknown_cost_requests:1,unknown_usage_requests:1};
const labels=[['tasks','Tasks & Lists'],['gmail','Gmail'],['coding','Coding'],['unattributed','Unattributed']];
const management={contract:'vp3.specialist-management.v1',ready:true,revision:'revision1',version:1,origin:'configured',
  package:{name:'Five extra specialists'},slots:{limit:5,used:1,remaining:4,legacy:false},usage:{unit:'tokens',allowance:5000,used:520,remaining:4480},
  specialists:labels.filter(([id])=>id!=='unattributed').map(([id,label])=>({id,label,kind:id==='tasks'?'basic':'extra',display_name:label,custom_name:'',
    enabled:id!=='coding',available:true,active:id!=='coding',rail_visible:id!=='coding',activity_mode:'on_request',soul_role:id,reason:id==='coding'?'user_disabled':null}))};
const requests=[],errors=[];let failNext=false,wrongSubject=false,noSubscription=false,held=null,holdNext=false,unavailable=false,balanceMode='available';
function report(period='subscription',specialist='all',page=1,subjectId=1){
  const summary=id=>id==='gmail'?{...gmail}:id==='unattributed'?{...unattributed}:zero();
  const overall=Object.fromEntries(Object.entries(zero()).map(([key,value])=>[key,typeof value==='number'?gmail[key]+unattributed[key]:value]));
  const gmailRecords=Array.from({length:12},(_,i)=>({created_at:'2026-11-28 12:00:00',specialist_id:'gmail',
    origin:i===0?'subscription':'execution',source:i===2?'homeserver_local':'vp3_cloud',provider:subjectId===2?'Second account provider':'Fixture provider',model:'model <safe>',
    service_status:i===1?'pending':'completed',usage_known:i!==1,model_tokens:i===1?null:i===0?200:100,cloud_tokens:[1,2].includes(i)?0:50,
    cost_micros:i===1?null:i===0?9000:i===2?0:5000,cost_status:i===1?'pending':'known',cost_basis:i===0?'current_configured_rates':'stored_estimate'}));
  const unassigned=[{...gmailRecords[1],specialist_id:'unattributed',origin:'execution',service_status:'unknown',cloud_tokens:20,cost_status:'usage_unreported'}];
  const recent=specialist==='all'?[...gmailRecords,...unassigned]:specialist==='gmail'?gmailRecords:specialist==='unattributed'?unassigned:[];
  return {available:!unavailable&&!(noSubscription&&period==='subscription'),
    period:{requested:period,kind:period,status:noSubscription&&period==='subscription'?'unavailable':'ready',label:period==='today'?'Today':period==='all'?'All recorded time':'Current subscription period',
      start:period==='all'?null:'2026-11-01 00:00:00',end:'2026-12-01 00:00:00',timezone:'UTC',as_of:'2026-11-28 12:00:00',available:!(noSubscription&&period==='subscription')},
    balance:{status:balanceMode,schema_ready:true,unlimited:balanceMode==='unlimited',period_refresh_due:balanceMode==='renewal_due',package:{name:'Five extra specialists'},
      as_of:'2026-11-28 12:00:00',period:{start:'2026-11-01 00:00:00',end:'2026-12-01 00:00:00'},
      package_allowance:balanceMode==='unlimited'?null:5000,used:balanceMode==='unlimited'?null:520,package_remaining:balanceMode==='unlimited'?null:4480,
      credits_remaining:balanceMode==='unlimited'?null:150,reserved:balanceMode==='unlimited'?null:50,remaining:balanceMode==='unlimited'?null:4580},summary:specialist==='all'?overall:summary(specialist),
    by_specialist:labels.map(([key,label])=>({key,label,summary:summary(key)})),
    by_funding:[{key:'vp3',label:'VP3-funded',summary:specialist==='all'?overall:summary(specialist)},{key:'user_key',label:'Personal API',summary:zero()},{key:'local',label:'Local and tools',summary:zero()}],
    recent:recent.slice((page-1)*10,page*10),pagination:{page,per_page:10,pages:Math.max(1,Math.ceil(recent.length/10)),total:recent.length}};
}
const page=await browser.newPage({viewport:{width:1280,height:1000}});page.setDefaultTimeout(8000);page.on('pageerror',error=>errors.push(error.message));
await page.route(origin+'/**',async route=>{
  const req=route.request(),url=new URL(req.url()),file=url.pathname.slice(1);
  if(scripts.includes(file))return route.fulfill({contentType:'text/javascript; charset=utf-8',body:source(file)});
  if(styles.includes(file))return route.fulfill({contentType:'text/css',body:source(file)});
  if(file==='settings')return route.fulfill({json:{ok:true,chat:{presence_mode:'online',social_chat_enabled:true,sound_enabled:true,agent_voice_enabled:false}}});
  if(file==='management'){
    assert.equal(req.method(),'GET','Usage interactions cannot mutate specialist settings');
    return route.fulfill({json:url.searchParams.get('view')==='soul'?{ok:true,ownerBinding:'fixture-owner',specialist:url.searchParams.get('specialist'),
      soul:{role:'email',content:'Private default instructions for this owner.',version:0,revision:'soul1'},history:[0]}:{ok:true,state:management,ownerBinding:'fixture-owner'}});
  }
  if(file==='usage'){
    assert.equal(req.method(),'GET');assert.equal(req.headers()['x-vp3-owner-binding'],'fixture-owner');
    const input=Object.fromEntries(url.searchParams);requests.push(input);
    if(failNext){failNext=false;return route.fulfill({status:503,json:{ok:false,message:'Recorded usage is unavailable. Try again.'}});}
    const subjectId=Number(input.user||1),value={ok:true,ownerBinding:'fixture-owner',subject:{id:wrongSubject?99:subjectId,display_name:subjectId===2?'Second Account':'Owner One'},
      report:report(input.period,input.specialist,Number(input.page),subjectId)};
    if(holdNext){holdNext=false;held=()=>route.fulfill({json:value});return;}
    return route.fulfill({json:value});
  }
  const admin=file==='admin';
  return route.fulfill({contentType:'text/html; charset=utf-8',body:`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map(file=>`<link rel="stylesheet" href="/${file}">`).join('')}
    <style>body{margin:0;background:#f5f6f8;font:16px Arial}#sfOnlineRailV109{position:fixed;right:8px;top:20px;bottom:70px;width:44px}.admin-wrap{max-width:1000px;padding:14px;margin:auto}</style></head><body>
    ${admin?'<main class="admin-wrap"><section class="su-panel su-admin"><h2>Specialist usage</h2><div id="specialistUsageAdminReport"></div></section></main>':'<aside id="sfOnlineRailV109" data-agent-chat-rail><div id="sfChatSettingsRailSlotV132"></div></aside><section id="chatThread" data-view="chat"></section><textarea id="chatInput" aria-label="Chat message"></textarea>'}
    <script>window.STONEFELLOW_CHAT_SETTINGS={endpoint:'/settings',csrf:'fixture'};window.STONEFELLOW_SPECIALIST_MANAGEMENT={endpoint:'/management',usageEndpoint:'/usage',csrf:'fixture',ownerBinding:'fixture-owner',ownerId:1};${admin?"window.VP3_SPECIALIST_USAGE_ADMIN={endpoint:'/usage',view:'admin',subjectId:2,ownerBinding:'fixture-owner'};":''}</script>
    ${(admin?['specialist-usage-v1.js']:scripts).map(file=>`<script src="/${file}"></script>`).join('')}</body></html>`});
});
let checks=0;const check=async(label,fn)=>{await fn();checks++;console.log('PASS '+label);};
const loaded=()=>page.locator('.su-notice').filter({hasText:'Updated'}).first().waitFor();
const open=async()=>{await page.evaluate(()=>VP3ChatSettings.open('specialists'));await loaded();};
try{
  await page.goto(origin);await open();
  await check('Recorded usage leaves the existing plan, slots, balance and activated roster intact',async()=>{
    assert.match(await page.locator('.sm1-plan').innerText(),/1 of 5 extra specialist slots selected/);
    assert.match(await page.locator('.sm1-plan').innerText(),/520 of 5,000 tokens used · 4,480 available/);
    assert.match(await page.locator('[data-specialist-usage-summary="gmail"]').innerText(),/11 executions · 1 historical debit · 500 VP3 tokens charged · Est\. \$0\.045 \+ unknown/);
    assert.match(await page.locator('[data-specialist-usage-summary="coding"]').innerText(),/No recorded usage/);
    assert.equal(await page.locator('[data-specialist-toggle="coding"]').isChecked(),false);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot().some(row=>row.key.startsWith('coding'))),false);
  });
  await check('Current balance stays separate from historical usage, including unlimited and pending renewal',async()=>{
    await page.getByText('All usage and attribution',{exact:true}).click();
    const balance=page.locator('[data-usage-balance]');
    assert.match(await balance.innerText(),/Package allowance\s+5,000/);assert.match(await balance.innerText(),/Usable token credits\s+150/);
    assert.match(await balance.innerText(),/Reserved tokens\s+50/);assert.match(await balance.innerText(),/Available after reservations\s+4,580/);
    assert.match(await balance.innerText(),/Saved subscription period ends/);
    balanceMode='unlimited';await page.getByRole('button',{name:'Refresh usage',exact:true}).click();await loaded();
    assert.match(await balance.innerText(),/Unlimited allowance/);assert.doesNotMatch(await balance.innerText(),/9007199254740991|922337203685477/);
    assert.equal(await balance.getByText('Unlimited',{exact:true}).count(),3);
    balanceMode='renewal_due';await page.getByRole('button',{name:'Refresh usage',exact:true}).click();await loaded();
    assert.match(await balance.innerText(),/Subscription renewal is pending/);
    balanceMode='available';await page.getByRole('button',{name:'Refresh usage',exact:true}).click();await loaded();
    await page.getByText('All usage and attribution',{exact:true}).click();
  });
  await page.locator('[data-specialist-id="gmail"] .sm1-row-open').click();
  await page.locator('[data-sm1-soul-text]').waitFor();
  await page.locator('[data-sm1-name]').fill('My unsaved specialist name');
  await page.locator('[data-sm1-soul-text]').fill('My unsaved private instructions must survive report navigation.');
  await page.locator('[data-specialist-usage-detail] > summary').click();
  await page.locator('[data-specialist-usage-detail] .su-record').first().waitFor();
  await check('Usage detail separates charged tokens, partial costs, historical estimates and pending records',async()=>{
    const detail=page.locator('[data-specialist-usage-detail]');
    assert.match(await detail.innerText(),/500[\s\S]*\$0\.045 \+ unknown/);
    assert.match(await detail.innerText(),/\$0\.009 estimated historical cost/);
    assert.match(await detail.innerText(),/Historical estimates are kept separate/);
    assert.match(await detail.innerText(),/50 VP3 tokens settled in this period for executions recorded outside it/);
    assert.match(await detail.innerText(),/Usage unreported/);
    assert.match(await detail.innerText(),/current configured rates/);
    assert.equal(await detail.locator('script,b').count(),0);
    assert.equal(await detail.locator('.su-record').count(),10);
  });
  await check('Period and page changes preserve preference and private Soul drafts',async()=>{
    await page.getByRole('combobox',{name:'Usage period',exact:true}).selectOption('today');await loaded();
    await page.locator('[data-specialist-usage-detail] .su-record').first().waitFor();
    await page.locator('[data-specialist-usage-detail]').getByRole('button',{name:'Next',exact:true}).click();
    await page.locator('[data-specialist-usage-detail]').getByText('Page 2 of 2 · 12 records',{exact:true}).waitFor();
    assert.equal(await page.locator('[data-specialist-usage-detail] .su-record').count(),2);
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'My unsaved specialist name');
    assert.match(await page.locator('[data-sm1-soul-text]').inputValue(),/^My unsaved private instructions/);
    assert.equal(await page.getByText('Specialist settings saved.',{exact:true}).count(),0);
  });
  await check('Late responses cannot replace a newer selected reporting period',async()=>{
    holdNext=true;await page.getByRole('combobox',{name:'Usage period',exact:true}).selectOption('month');
    for(let i=0;i<50&&!held;i++)await new Promise(resolve=>setTimeout(resolve,10));assert.ok(held);
    await page.getByRole('combobox',{name:'Usage period',exact:true}).selectOption('all');await loaded();
    await held();held=null;
    assert.match(await page.locator('.su-period').first().innerText(),/All recorded time/);
    assert.equal(await page.getByRole('combobox',{name:'Usage period',exact:true}).inputValue(),'all');
  });
  await check('Unavailable reporting is explicit and retries do not erase drafts or fabricate zero usage',async()=>{
    failNext=true;await page.getByRole('button',{name:'Refresh usage',exact:true}).click();
    await page.getByText('Recorded usage is unavailable. Try again.',{exact:true}).waitFor();
    assert.equal(await page.locator('[data-sm1-name]').inputValue(),'My unsaved specialist name');
    await page.getByRole('button',{name:'Retry loading usage',exact:true}).click();await loaded();
    noSubscription=true;await page.getByRole('combobox',{name:'Usage period',exact:true}).selectOption('subscription');
    await page.getByText(/current subscription period is unavailable/).waitFor();
    assert.equal(await page.locator('[data-specialist-usage-summary="gmail"]').textContent(),'');
    await page.getByRole('combobox',{name:'Usage period',exact:true}).selectOption('month');await loaded();noSubscription=false;
  });
  await check('Usage panels fit desktop and 320px without adding nested scrolling',async()=>{
    for(const width of [1280,390,320]){
      await page.setViewportSize({width,height:900});await loaded();
      await page.locator('[data-specialist-usage-detail] .su-record').first().waitFor();
      const geometry=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,
        panels:[...document.querySelectorAll('.su-panel')].filter(n=>n.getClientRects().length).map(n=>({scroll:n.scrollWidth,client:n.clientWidth,vertical:getComputedStyle(n).overflowY})),
        controls:[...document.querySelectorAll('.su-panel button,.su-panel select')].filter(n=>n.getClientRects().length).map(n=>n.getBoundingClientRect().height)}));
      assert.ok(geometry.scroll<=width+1);assert.ok(geometry.panels.every(p=>p.scroll<=p.client+1&&!['auto','scroll'].includes(p.vertical)));
      assert.ok(geometry.controls.every(height=>height>=43.5));
      await page.locator('[data-specialist-usage-detail]').evaluate(n=>n.scrollIntoView({block:'start'}));
      await page.screenshot({path:path.join(artifacts,'specialist-usage-'+width+'.png')});
    }
  });
  await check('Participant context clears usage and ignores an outstanding private report',async()=>{
    holdNext=true;await page.getByRole('button',{name:'Refresh usage',exact:true}).click();
    for(let i=0;i<50&&!held;i++)await new Promise(resolve=>setTimeout(resolve,10));assert.ok(held);
    await page.evaluate(()=>{window.participant={id:7};window.VP3ParticipantContinuity={selectedContext:()=>window.participant};window.dispatchEvent(new Event('vp3:participant-selection-changed'));});
    await held();held=null;
    assert.equal(await page.locator('.su-record').count(),0);assert.equal(await page.locator('.su-subject').textContent(),'');
    await page.evaluate(()=>{window.participant=null;window.dispatchEvent(new Event('vp3:participant-selection-changed'));});await loaded();
    assert.match(await page.locator('[data-sm1-soul-text]').inputValue(),/^My unsaved private instructions/);
  });
  await check('A mismatched owner report quarantines usage, private settings and the rail',async()=>{
    wrongSubject=true;await page.getByRole('button',{name:'Refresh usage',exact:true}).click();
    await page.getByText(/Your account access changed/).waitFor();
    assert.equal(await page.locator('.su-record').count(),0);assert.equal(await page.locator('[data-sm1-soul-text]').count(),0);
    assert.equal(await page.evaluate(()=>VP3ChatSpecialists.snapshot().length),0);wrongSubject=false;
  });
  await page.goto(origin+'/admin');await loaded();
  await check('The admin report has an explicit subject and exact specialist filtering',async()=>{
    assert.match(await page.locator('.su-subject').innerText(),/Second Account/);
    assert.ok(requests.some(input=>input.view==='admin'&&input.user==='2'));
    await page.getByRole('combobox',{name:'Specialist',exact:true}).selectOption('unattributed');await loaded();
    assert.equal(requests.at(-1).specialist,'unattributed');
    assert.equal(await page.locator('.su-record').count(),1);
    assert.match(await page.locator('.su-metric').last().innerText(),/Unavailable/);
    assert.match(await page.locator('.su-record').first().innerText(),/Second account provider/);
  });
  await check('Admin phone layout wraps and an unexpected account response clears prior details',async()=>{
    await page.setViewportSize({width:320,height:900});
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
    await page.screenshot({path:path.join(artifacts,'specialist-usage-admin-320.png')});
    wrongSubject=true;await page.getByRole('button',{name:'Refresh usage',exact:true}).click();
    await page.getByText(/Usage access changed/).waitFor();
    assert.equal(await page.getByText('Second account provider',{exact:true}).count(),0);
    assert.equal(await page.locator('.su-metric').count(),0);
    assert.equal(await page.getByRole('combobox',{name:'Usage period',exact:true}).isDisabled(),true);wrongSubject=false;
  });
  assert.deepEqual(errors,[]);
  console.log(`SPECIALIST_USAGE_BROWSER_V1=PASS (${checks} scenarios)`);
}finally{await browser.close();}
