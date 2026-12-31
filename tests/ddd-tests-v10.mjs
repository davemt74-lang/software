// Local Chromium and a routed HTTPS origin. No credentials, installed account,
// worker, notification channel or live network request are involved.
import assert from 'node:assert/strict';
import {mkdir, readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import {join} from 'node:path';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const read=path=>readFile(new URL('../'+path,import.meta.url),'utf8');
const origin='https://vp3.test';
const url='/api/ddd-tests-v10.php';
const names=(await read('includes/agent-specialist-catalog-v1.php')).split('$rows = [')[1].split('];')[0];
const roles={ob1:'OB1',...Object.fromEntries([...names.matchAll(/'([\w-]+)'=>\['([^']+)'/g)].map(m=>[m[1],m[2]]))};
assert.equal(Object.keys(roles).length,29);
const counts=(await read('includes/agent-ddd-metrics-v10.php')).match(/const COUNTS='([^']+)'/)[1].split(' ');
const output=process.env.DDD_QA;
if(output)await mkdir(output,{recursive:true});
const assets=new Map();
for(const name of ['chat.css','chat-cognitive-presentation-v510.css','chat-ddd-live-v1.css',
  'chat-ddd-tests-v10.js','chat-ddd-tests-v10.css','chat-ddd-icons-v1.js']){
  assets.set('/'+name,await read(name));
}

const fixture=`<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/chat-cognitive-presentation-v510.css">
<link rel="stylesheet" href="/chat-ddd-live-v1.css"><link rel="stylesheet" href="/chat-ddd-tests-v10.css"></head><body>
<dialog class="chat-initiative-debug ddd" id="panel"><button id="entry">Tests</button></dialog>
<script type="module">
import {mountTests} from './chat-ddd-tests-v10.js';
const panel=document.querySelector('#panel');
panel.showModal();
window.current=true;
window.changes=0;
window.copied='';
const fetchLocal=window.fetch.bind(window);
window.fetch=(url,options)=>{
  window.latestSignal=options?.signal??url.signal;
  return fetchLocal(url,options);
};
Object.defineProperty(navigator,'clipboard',{value:{writeText:async text=>{window.copied=text;}}});
window.recreate=(saved=false)=>{
  window.m?.dispose();
  window.m=mountTests({panel,url:'${url}',owner:1,agent:17,chat:170,binding:'bound',csrf:'check',
      live:()=>window.current,changed:()=>window.changes++,saved});
};
window.recreate();
document.querySelector('#entry').onclick=()=>m.open();
window.ready=true;
</script></body></html>`;

const ids={open:'ab'.repeat(12),closed:'cd'.repeat(12),retry:'aa'.repeat(12)};
const start=1798372800;
function metrics(mode,from,to){
  const closed=mode==='closed';
  const rows=Object.fromEntries(Object.entries(roles).map(([id,label],i)=>{
    const r=Object.fromEntries(counts.map(key=>[key,0]));
    const active=i<11;
    Object.assign(r,{eligible:true,label,inspections:i?4:0,reviews:i?3:4,acknowledgments:i?4:0,
      assignments:active?2:0,started:active?2:0,completed:active?(closed?1:2):0,held:active&&closed?1:0,
      handoffs:i<7?1:0,received:i>0&&i<=7?1:0,resolved:i>0&&i<=5?1:0,
      posted:i<3?1:0,replies:i===1&&!closed?1:0,responses:i===1&&!closed?1:0,
      push_attempted:i<3?1:0,push_accepted:i<3?1:0,push_displayed:i<2?1:0,push_opened:i===0?1:0,
      calls:active?2:0,measured:active?2:0,tokens:active?1800:null,cost_micros:active?12500:null,
      latency_ms:active?1450:null,tokens_per_result:active?(closed?1800:900):null,
      pickup_seconds:active?12:null,success_pct:active?100:null,last_at:to-30,
      proactive:i===1?1:0,requested:i===2?1:0,native:i===0?1:0,outputs:i&&active?1:0,
      availability:'enabled',hold_reasons:i===0?{quiet:1}:{},
      observation:{reason:'queued_work',at:to-75,next:to-30},
      review:{outcome:'no_assignment',basis:'deadline',next:'verify',at:to-50}});
    r.events=r.inspections+r.reviews+r.completed+r.handoffs+r.posted;
    return [id,r];
  }));
  const totals=Object.fromEntries([...counts,'tokens','cost_micros'].map(key=>
    [key,Object.values(rows).reduce((n,row)=>n+(row[key]??0),0)]));
  Object.assign(totals,{latency_ms:1450,tokens_per_result:closed?1800:900,pickup_seconds:12,success_pct:100,last_at:to-30});
  return {start:from,end:to,roles:rows,totals,routing:{routed:1,deferred:0,recovered:0,carry_in:0,
    trail:[{from:'ob1',to:'commerce',assigned:from+120,decided:from+123,decision:'verify',reason:'new_report'}]},issues:[],partial:false,unlinked_assistant:4};
}
function run(mode,minutes=30){
  const closed=mode==='closed';
  const from=start+(closed?3600:0),end=from+minutes*60;
  return {id:ids[mode],mode,minutes,requested:from-(closed?90:1),start:from,end,
    last_chat:closed?from-90:end-5,beats:closed?0:30,hidden:0,max_gap:closed?0:61,
    plan_jobs:2,prepare_jobs:20,carry_in:0,series:{jobs:{count:22,first:from+13,last:end-30,gap:600},
      ...(closed?{late_jobs:{count:18,first:from+420,last:end-30,gap:600}}:{})},
    loops:4,sweeps:3,jobs:22,worker_ms:8500,first_worker:from+13,last_worker:end-30,
    longest_worker_gap:600,outcome:'complete',reason:'',settings_match:true,worker_observed:true,
    worker_progress:true,first_progress:from+21,last_progress:end-30,regular_progress:true,progress_gap:600,interval:900,
    leadership:{due:28,full:27,events:35,served:34,waiting:{planning:20},coordinator_pending:1,coordinator:4,
      verified_sites:2,sites:3,window_seconds:minutes*60-210,matched_commits:2,matched_passes:2,early:1,inherited:2,
      requested:2,routine:0,unknown_origin:0,leadership:{reports:1,acknowledged:0,pending:1}},
    observer_database:{engine:'MariaDB',isolation:'REPEATABLE-READ'},
    evidence:{due_at_start:28,observed:27,unknown:1,timeline:[{role:'brainstorm',origin:'cron',cause:'background',job:'ee4c5a06b5c90bcb',attempt:2,
      claimed_ms:(from+403)*1000,began_ms:(from+405)*1000,ended:from+420,matched:true,distinct:true,committed:true,
      facts:{'job.deadlock':1,'job.retry':1,'db.commit':16200}}],attempts:1,roles:{},commits:1,independent:1,passes:1},
    reliability:{specialists:28,due:28,served:1,partial:0,unconfirmed:27,unresolved:1,evaluated:29,reviewed:0,
      turns:{timer:{turns:3,interval:900,expected:3,missed:0,last:from+800}},
      rows:Object.fromEntries(Object.keys(roles).map(id=>[id,{state:id==='planning'?'served':'unconfirmed',due:1,
        offered:1,checked:id==='planning'?1:0,skipped:0,rule_at:from+600,review_at:null,inspected_at:null}])),
      operations:[{role:'brainstorm',kind:'prepare',origin:'timer',operation:'ef0123456789',attempt:1,
        stage:'unresolved',outcome:'unknown',provider:'returned',at:from+700}]},
    elapsed:minutes*60,sampled:end,metrics:metrics(mode,from,end)};
}
const empty=()=>({media_now:{consent:2,verified:2,playable:1,on_demand:1,unavailable:0,last_verified:start},now:start,active:null,runs:{},comparable:false,last_issue:null,grace:90});
const pair=()=>({...empty(),now:start+5500,runs:{open:run('open'),closed:run('closed')},comparable:true});
function begin(state,mode,minutes){
  const requested=state.now, from=requested+(mode==='closed'?90:1), end=from+minutes*60;
  return {...state,last_issue:null,active:{id:state.runs[mode]?ids.retry:ids[mode],mode,minutes,requested,
    start:from,end,last_chat:requested,beats:0,hidden:0,max_gap:0,loops:0,sweeps:0,jobs:0,
    worker_ms:0,first_worker:0,last_worker:0,longest_worker_gap:0,settings_match:true,worker_observed:false,
    outcome:mode==='closed'?'armed':'running',reason:'',elapsed:0}};
}
const redacted=value=>assert.doesNotMatch(JSON.stringify(value)??'',/SECRET_|csrf_token|X-VP3-Working-Attention|(?:ab|cd|aa){12}/i);
const boundary=(path,p,request)=>{
  assert.equal(path,origin+url);
  assert.equal(request.method(),'POST');
  assert.equal(request.headers()['x-vp3-working-attention'],'bound');
  assert.equal(p.csrf_token,'check');
  assert.deepEqual([p.owner,p.agent,p.chat],['1','17','170']);
  assert.ok(Object.keys(p).every(k=>['owner','agent','chat','csrf_token','action','mode','minutes','id'].includes(k)));
  assert.ok(['status','start','cancel'].includes(p.action));
  if(p.action==='start'){
    assert.ok(['open','closed'].includes(p.mode));
    assert.ok(['30','35','40','45'].includes(p.minutes));
  }else{
    assert.ok(!p.mode&&!p.minutes);
    if(p.action==='cancel')assert.match(p.id,/^[0-9a-f]{24}$/);
    else assert.ok(!p.id);
  }
};
async function create(browser,width,height){
  const page=await browser.newPage({viewport:{width,height},isMobile:width<500,hasTouch:width<500,
    timezoneId:'America/Phoenix',serviceWorkers:'block',reducedMotion:'reduce'});
  page.setDefaultTimeout(4500);
  const mock={state:empty(),calls:[],errors:[],fault:null};
  page.on('pageerror',err=>mock.errors.push(err));
  await page.route('**/*',async route=>{
    const request=route.request(),path=request.url(),{origin:host,pathname}=new URL(path);
    try{
      assert.equal(host,origin);
      if(pathname==='/')return await route.fulfill({contentType:'text/html',body:fixture});
      if(assets.has(pathname))return await route.fulfill({
        contentType:pathname.endsWith('.css')?'text/css':'text/javascript',body:assets.get(pathname)});
      if(pathname==='/favicon.ico')return await route.fulfill({status:204});
      assert.equal(pathname,url,'Unexpected API or external request');
      const body=new Response(request.postDataBuffer(),{headers:{'content-type':request.headers()['content-type']}});
      const fields=await body.formData();
      const p=Object.fromEntries(fields);
      assert.equal([...fields].length,Object.keys(p).length);
      boundary(path,p,request);
      mock.calls.push(p);
      if(mock.pending)await mock.pending;
      if(typeof mock.fault==='number')return await route.fulfill({status:mock.fault,json:{ok:false,message:'SECRET_ERROR'}});
      if(p.action==='start'){
        assert.equal(mock.state.active,null);
        assert.equal(p.id??'',mock.state.runs[p.mode]?.id??'');
        mock.state=begin(mock.state,p.mode,Number(p.minutes));
      }
      if(p.action==='cancel'){
        assert.equal(p.id,mock.state.active.id);
        mock.state={...mock.state,last_issue:'cancelled',active:null};
      }
      const data=structuredClone(mock.state);
      data.extra='SECRET_PRIVATE_MESSAGE';
      if(data.runs.open){
        data.runs.open.metrics.roles.tasks.source_text='SECRET_SOURCE';
        data.runs.open.metrics.totals.access_token='SECRET_TOKEN';
      }
      const reply={ok:true,owner:1,agent:17,chat:170,data,message:'SECRET_RESPONSE'};
      if(['owner','agent','chat'].includes(mock.fault))reply[mock.fault]=501;
      await route.fulfill({json:reply});
    }catch(error){
      mock.errors.push(error);
      await route.abort().catch(()=>{});
    }
  });
  await page.goto(origin);
  if(mock.errors.length)throw mock.errors[0];
  await page.waitForFunction(()=>window.ready);
  return {mock,page};
}

async function exercise(browser,width,height){
  const {mock,page}=await create(browser,width,height);
  const modal=page.locator('dialog.ddt'),entry=page.locator('#entry');
  const tab=name=>modal.getByRole('tab',{name,exact:true});
  const button=name=>modal.getByRole('button',{name,exact:true});
  const duration=modal.locator('select');
  const report=()=>page.evaluate(()=>window.m.report());
  const paint=()=>page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done))));
  const shot=async(name)=>{
    await paint();
    if(output)await page.screenshot({path:join(output,'ddd-'+name+'-'+width+'.png')});
    const box=await modal.boundingBox();
    assert.ok(box&&box.x>=-1&&box.x+box.width<=width+1&&box.y>=-1&&box.y+box.height<=height+1,
      name+' dialog fits the viewport '+JSON.stringify(box));
    const overflow=await modal.evaluate(el=>[el.scrollWidth-el.clientWidth,document.documentElement.scrollWidth-innerWidth]);
    assert.ok(overflow.every(x=>x<2),name+' has no horizontal overflow '+overflow);
    redacted(await modal.innerText());
    redacted(await report());
  };
  const call=async(locator,action)=>{
    const before=mock.calls.length;
    const [response]=await Promise.all([page.waitForResponse(origin+url),locator.click()]);
    await response.finished();
    await paint();
    if(mock.errors.length)throw mock.errors[0];
    assert.equal(mock.calls.length,before+1,'Exactly one request for '+action);
    const sent=mock.calls.at(-1);
    assert.equal(sent.action,action);
    return sent;
  };
  const refresh=()=>call(button('Refresh'),'status');
  const roleRows=async()=>{
    await modal.locator('details:not(.ddt-more)').nth(28).waitFor({state:'attached'});
    const headings=await modal.locator('details:not(.ddt-more) > summary').allTextContents();
    assert.equal(headings.length,29);
    for(const label of Object.values(roles))assert.ok(headings.some(text=>text.includes(label)),label+' is represented');
  };
  const copy=async()=>{
    await page.evaluate(()=>window.copied='');
    await button('Copy results').click();
    await page.waitForFunction(()=>window.copied.length>0);
    const text=await page.evaluate(()=>window.copied);
    redacted(text);
    assert.match(text,/OB1/i);
    return text;
  };
  try{
    await call(entry,'status');
    await modal.waitFor({state:'visible'});
    for(const label of ['Chat open','Browser closed','Compare'])assert.equal(await tab(label).count(),1);
    assert.deepEqual(await duration.locator('option').evaluateAll(list=>list.map(el=>el.value)),['30','35','40','45']);
    await shot('setup');
    await duration.selectOption('45');
    const started=await call(button('Start test'),'start');
    assert.equal(started.mode,'open');
    assert.equal(started.minutes,'45');
    assert.ok(await button('Start test').isHidden());
    assert.match(await modal.innerText(),/left/i);
    assert.equal(await modal.locator('progress').getAttribute('max'),'2700');
    const active=mock.state.active;
    mock.state.now=active.start+100;
    Object.assign(active,{elapsed:100,beats:3,loops:1,jobs:1,first_worker:active.start+30,last_worker:active.start+30,
      last_chat:mock.state.now-5,sampled:mock.state.now,worker_observed:true,metrics:metrics('open',active.start,mock.state.now)});
    await refresh();
    await roleRows();
    await shot('progress');
    await call(button('Cancel test'),'cancel');
    await tab('Browser closed').click();
    await duration.selectOption('35');
    const armed=await call(button('Arm test'),'start');
    assert.equal(armed.mode,'closed');
    assert.equal(armed.minutes,'35');
    assert.match(await modal.innerText(),/90-second wait/i);
    assert.match(await modal.innerText(),/37 minutes/);
    assert.equal(await modal.locator('progress').getAttribute('value'),'0');
    await shot('armed');
    await call(button('Cancel test'),'cancel');

    mock.state=pair();
    await refresh();
    await tab('Chat open').click();
    await roleRows();
    assert.match(await modal.innerText(),/Fresh inspections/);
    await modal.locator('details[data-key="routing-open"] summary').click();
    assert.match(await modal.innerText(),/Specialist report awaiting review/);
    await modal.locator('details[data-key="routing-open"] summary').click();
    await shot('open');
    const primary=modal.locator('details[data-key=ob1]');
    await primary.locator('summary').click();
    assert.ok(await primary.evaluate(el=>el.open));
    await primary.locator('.ddt-role-note').waitFor();
    assert.match(await primary.innerText(),/Task waiting.*Next evaluation due.*deadline.*Quiet hours/);
    await primary.evaluate(el=>el.scrollIntoView({block:'start'}));
    await shot('role');
    await refresh();
    assert.ok(await primary.evaluate(el=>el.open),'Expanded role survives a refresh');
    await tab('Browser closed').click();
    await roleRows();
    await shot('closed');
    await tab('Compare').click();
    await roleRows();
    await shot('compare');
    const comparison=await modal.innerText();
    const completed=modal.locator('.ddt-content > .ddt-compare > div').filter({hasText:'Completed'});
    assert.deepEqual(await completed.locator('dd').allTextContents(),['22','11','-11']);
    assert.match(comparison,/Matched 30 minute windows/);
    if(output){
      await modal.locator('.ddt-content > .ddt-compare').evaluate(el=>el.scrollIntoView({block:'start'}));
      await shot('deltas');
      await modal.getByRole('tabpanel').evaluate(el=>el.scrollTop=0);
    }
    const text=await copy();
    assert.match(text,/27 of 28 due specialists fully checked/);
    assert.match(text,/MariaDB .*REPEATABLE-READ/);
    assert.match(text,/Brainstorm .*attempt 2 .*deadlock × 1 .*retry × 1 .*commit 16.20 ms/);
    assert.match(text,/2 results in 2 passes/);
    assert.match(text,/1 pending of 4 incoming handoffs/);
    assert.equal(text,await report(),'Copied evidence and main DDD results agree');
    assert.match(text,/Attempts \| Accepted \| Shown \| Opened \| Push failures/);
    assert.match(text,/Proactive posts \| Requested posts \| Other native posts \| Origin unknown/);
    assert.match(text,/Other assistant messages 4/);
    assert.match(text,/Positive decisions \| Marked useful/);
    assert.match(text,/Repeated progress verified/);
    assert.match(text,/Timed plans 2/);
    assert.match(text,/Jobs starting over 5 min after Chat · 18/);
    assert.match(text,/Stoneward Media now · 2 sites with consent/);
    assert.match(text,/Quiet hours × 1/);
    assert.ok(text.includes('Total | 112 | 88 | 112 | 22 | 22 | 11'),'Closed totals include actual verified results');
    assert.match(text,/closed/i);
    assert.match(text,/open/i);
    for(const [id,label] of Object.entries(roles))assert.ok(text.includes(label)||text.includes(id),'Missing copied role '+id);
    const clean=await report();
    assert.ok(clean&&JSON.stringify(clean).length>10,'Results are available to the main DDD report');
    redacted(clean);

    assert.match(clean,/Complete service 1 \/ 28 specialists .*27 unconfirmed/);
    assert.match(clean,/Local rules evaluated for 29 roles .*validated reviews for 0 specialists/);
    assert.match(clean,/operation ef0123456789 .*unresolved .*unknown/);
    if(width>500){
      let release;
      const before=mock.calls.length;
      mock.pending=new Promise(resolve=>{release=resolve;});
      await page.evaluate(()=>{void m.refresh();void m.refresh();});
      try{
        await page.waitForFunction(()=>document.querySelector('.ddt [role=status]')?.innerText.includes('Stale'),null,{timeout:9000});
        assert.equal(mock.calls.length,before+1);
        assert.equal(await report(),clean,'a delayed request cannot renew or erase old data');
      }finally{release();mock.pending=null;}
      await page.waitForFunction(()=>!document.querySelector('.ddt [data-refresh]').disabled);
    }

    // A transient read error retains only the last completed comparison in this scope.
    mock.fault=503;await refresh();
    assert.match(await report(),/previous report from.*[\s\S]*OB1 reviews/);
    assert.ok(await modal.locator('[data-start]').isDisabled());
    mock.fault=null;await refresh();
    // Server eligibility is decisive even if both sets of totals are present.
    mock.state.comparable=false;
    mock.state.runs.closed.settings_match=false;
    await refresh();
    assert.notEqual(await modal.innerText(),comparison);
    assert.match(await modal.innerText(),/setting|match|incompatib|unavailable|different/i);
    assert.deepEqual(await completed.locator('dd').allTextContents(),['22','11','']);
    await shot('mismatch');
    mock.state=pair();
    mock.state.comparable=false;
    mock.state.runs.closed=run('closed',35);
    await refresh();
    assert.match(await modal.innerText(),/Durations differ/);
    mock.state=pair();
    mock.state.comparable=false;
    mock.state.runs.closed.metrics.partial=true;
    mock.state.runs.closed.metrics.issues=['usage_unavailable'];
    await refresh();
    assert.match(await modal.innerText(),/Partial evidence.*usage unavailable/);
    mock.state=pair();
    mock.state.comparable=false;
    mock.state.runs.closed.worker_observed=false;
    await refresh();
    assert.match(await modal.innerText(),/No server worker was observed/);
    mock.state=pair();
    mock.state.comparable=false;
    Object.assign(mock.state.runs.closed,{worker_progress:false,regular_progress:null,first_progress:0,last_progress:0,
      jobs:0,loops:0,sweeps:1,progress_gap:null});
    mock.state.runs.open.hidden=mock.state.runs.open.beats;
    await refresh();
    assert.match(await modal.innerText(),/Visit only/);
    assert.match(await copy(),/All Chat signals were hidden/);
    mock.state=pair();
    for(const sample of Object.values(mock.state.runs)){
      const role=sample.metrics.roles.development;
      for(const key of Object.keys(role))if(key!=='label')role[key]=null;
      role.eligible=false;
    }
    await refresh();
    assert.match(await modal.innerText(),/outside this Chat’s permissions/);
    assert.match(await copy(),/Agent Development \| Unavailable/);
    mock.state={...empty(),last_issue:'chat_returned'};
    await refresh();
    await tab('Browser closed').click();
    assert.match(await modal.innerText(),/return|interrupted|reopen/i);
    await shot('interrupted');

    // Scope mismatch and HTTP errors cannot render a response for another user.
    mock.state=pair();
    const errors={409:/changed or another/,419:/Session expired/,503:/unavailable/i};
    for(const fault of ['owner','agent','chat',409,419,503]){
      mock.fault=fault;
      await refresh();
      redacted(await modal.innerText());
      assert.equal(await modal.locator('details').count(),0);
      assert.match(await modal.getByRole('status').innerText(),errors[fault]??/linked private Main Feed/i);
      assert.ok(await button('Copy results').isDisabled());
      assert.doesNotMatch(await report(),/OB1 reviews/);
    }
    await shot('error');
    mock.fault=null;
    await refresh();
    await roleRows();
    await button('Close tests').click();
    await modal.waitFor({state:'hidden'});
    assert.ok(await page.locator('#panel').evaluate(el=>el.open));
    // A saved result loads while the test dialog is closed, then selects
    // the matched comparison on first open. Arrow navigation preserves focus.
    const [saved]=await Promise.all([page.waitForResponse(origin+url),page.evaluate(()=>window.recreate(true))]);
    await saved.finished();
    await paint();
    assert.ok(await modal.isHidden());
    assert.match(await report(),/Matched 30 minute windows/);
    await entry.click();
    await roleRows();
    assert.equal(await tab('Compare').getAttribute('aria-selected'),'true');
    await tab('Compare').press('Home');
    assert.equal(await tab('Chat open').getAttribute('aria-selected'),'true');
    assert.ok(await tab('Chat open').evaluate(el=>el===document.activeElement));
    await page.evaluate(()=>window.current=false);
    assert.equal(await report(),'');
    const paused=mock.calls.length;
    await page.evaluate(()=>window.m.refresh());
    assert.equal(mock.calls.length,paused,'Revoked context cannot request a refresh');
    await page.evaluate(()=>window.current=true);
    const retry=await call(button('Start test'),'start');
    assert.equal(retry.id,ids.open,'Retest is bound to the previously observed run');
    await call(button('Cancel test'),'cancel');

    // A request that has reached the API cannot repaint a disposed dashboard.
    let release;
    mock.pending=new Promise(done=>release=done);
    await Promise.all([page.waitForRequest(origin+url),button('Refresh').click()]);
    const before=await page.evaluate(()=>{
      const signal=window.latestSignal;
      window.m.dispose();
      return {changes:window.changes,aborted:signal?.aborted};
    });
    release();
    await paint();
    assert.equal(before.aborted,true,'Disposing the panel aborts its in-flight refresh');
    assert.equal(await page.locator('dialog.ddt').count(),0);
    assert.equal(await page.evaluate(()=>window.changes),before.changes);
    assert.deepEqual(mock.errors,[]);
    console.log('DDD_TESTS_V10=PASS width='+width+' roles=29 requests='+mock.calls.length);
  }catch(error){
    console.error('DDD UI failure',width,mock.calls.map(c=>c.action+'/'+(c.mode||'')),mock.errors);
    console.error((await modal.innerText({timeout:250}).catch(()=>'' )).slice(0,1500));
    if(output)await page.screenshot({path:join(output,'ddd-debug-'+width+'.png')}).catch(()=>{});
    throw error;
  }finally{
    await page.close();
  }
}

const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||undefined});
try{
  for(const [width,height] of [[1440,960],[390,844]])await exercise(browser,width,height);
}finally{
  await browser.close();
}
