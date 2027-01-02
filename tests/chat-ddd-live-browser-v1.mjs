import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {execFileSync,spawn} from 'node:child_process';
import {createInterface} from 'node:readline';
import {createRequire} from 'node:module';
const {chromium,webkit} = createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const origin = 'https://ddd.test';
const source = path => fs.readFile(new URL('../'+path,import.meta.url));
const assets = ['chat.css','chat-cognitive-presentation-v510.js','chat-cognitive-presentation-v510.css','chat-connection-diagnostics-v1.js',
  'chat-model-picker-v1.js','coding-canvas-sidebar-v1.css',
  'chat-ddd-tests-v10.js','chat-ddd-tests-v10.css',
  'chat-ddd-productivity-v1.js','chat-ddd-productivity-v1.css','chat-ddd-live-v1.js','chat-ddd-live-v1.css','chat-ddd-icons-v1.js','assets/ddd-agent-v1.webp',
  'assets/ddd-human-v1.glb','modules/ddd-body-v1.js','modules/ddd-rig-v1.js','modules/ddd-editor-v1.js',
  'modules/ddd-wire-v1.js','modules/ddd-editor-v1.css',
  'modules/ddd-room-v1.js','modules/ddd-room-view-v1.js','modules/ddd-room-mesh-v1.js',
  'modules/ddd-room-motion-v1.js','assets/ddd-room-v1/studio.glb'];
const body = new Map(await Promise.all(assets.map(async path => ['/'+path,await source(path)])));
import {dddSpecialistLabels} from './fixtures/ddd-specialist-labels.mjs';
const labels=dddSpecialistLabels();
assert.ok(Object.keys(labels).length>=24);
const html = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'+
  '<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/chat-cognitive-presentation-v510.css"><body><button id="chatAgentBriefButton">Brief</button>'+
  '<aside id="chatAgentBriefPopover" hidden><div data-agent-brief-content></div><footer></footer></aside>'+
  '<div id="chatThread" data-view="chat"><section id="chatLiveContext" hidden></section></div><form id="chatForm"><textarea id="chatInput"></textarea></form>'+
  '<script>window.cid=59;window.STONEFELLOW_CHAT={userId:7,agentId:2,mainFeedConversationId:59,workingAttentionBinding:"SECRET_BINDING"};'+
  'window.STONEFELLOW_AGENT_IDENTITY_V236={displayName:"Longfellow",agentId:2};'+
  'window.VP3_COGNITIVE_PRESENTATION_V510={debugCanvas:"/chat-ddd-live-v1.js?v=test",agentId:2,workingAttentionBinding:"SECRET_BINDING",initiativeRuntime:true,liveContext:true,debugKeySettings:{account:"/settings-ai-providers.php",installation:"/admin/ai.php"},specialistLabels:'+JSON.stringify(labels)+'};'+
  'window.STONEFELLOW_CHAT_CONTINUITY_V87={agentId:()=>2,conversationId:()=>cid,isReady:()=>true,isRestoring:()=>false,chatCanvasStatus:()=>({view:"chat",ready:true,renderedMessageIds:[77]})};'+
  'window.VP3AgentEyes={diagnostics:()=>({owner_user_id:7,agent_id:2,conversation_id:59})};window.VP3AgentMotion={diagnostics:()=>({enabled:false})};'+
  'window.VP3_COGNITIVE_PRESENTATION_V510.cloudProcesses={url:"/admin/process-debug-v1.php",trace:"1111111111111111",rows:['+
  '{trace:"1111111111111111",route:"chat.php",method:"GET",session:74709,held:3,setup:74732,ms:null,'+
  'overlap:{trace:"2222222222222222",route:"api/phone-workspace-v1.php",action:"operator_signal_claim",method:"POST",ms:74700,held:89875,minimum:true,setup:89866,total:89875,marks:{features:99,other:"SECRET_MARK"}}}]};'+
  'window.VP3PhoneWorkspaceV1={operatorHealth:()=>({groups:[{title:"Workers",rows:[{name:"Scheduled calls",value:"Stale"}]}],reads:[]})};'+
  'window.VP3VoiceDiagnostics={snapshot:()=>({})};</script>'+
  '<script src="/chat-connection-diagnostics-v1.js"></script><script src="/chat-cognitive-presentation-v510.js"></script></body></html>';

const useWebkit=process.env.DDD_BROWSER==='webkit';
let browser,page;
const errors=[], reads=[], mutations=[];
let names=['tasks','research','education'], phase='Prepare morning briefing', expiry=47000, percent=75;
let fault=0, wrong=false, failAsset=false;
let productivityResponse;
const productReads=[];
let adjustSnapshot = value => value;
// Keep the prior deadline and next planned read distinct across live dashboard refreshes.
const checkedAt=Date.now()-3000;
const taskCheck={coverage:'ready',attempt:new Date(checkedAt).toISOString(),checked:new Date(checkedAt).toISOString(),
  attempt_due:new Date(checkedAt-10000).toISOString(),due:new Date(checkedAt+300000).toISOString(),
  eligible_delay_seconds:10,attempt_gap_seconds:310};
function snapshot() {
  const now=Date.now();
  const iso=offset=>new Date(now+offset).toISOString();
  return {agent_id:2,conversation_id:wrong ? 61 : 59,observed_at:iso(0),release:'aabbccddeeff',
    initiative:{agent_id:2,conversation_id:59,enabled:true,state:'running',reason:'reviewing',policy_revision:'a'.repeat(32),
      active_jobs:names.map((id,i)=>({id:'workflow:'+(i+1),specialist:id,expiresAt:now+expiry,kind:'preparation',
        step:phase,phase:'preparing',progress_percent:percent,at:iso(-3000-1000*i)})),
      background_check:{state:'completed',run:82,child:83,dispatch_seconds:0,work_seconds:2},
      execution_timeline:[{run_id:83,specialist:'gmail',kind:'preparation',state:'completed',
        queued_at:iso(-4000),started_at:iso(-3000),finished_at:iso(-2000),receipt:true,attempts:1,
        pickup_seconds:1,elapsed_seconds:1,delivery:'posted',message_id:77,posted_at:iso(-1000),goal:'SECRET_GOAL'},
        {run_id:82,kind:'assessment',specialist:'ob1',state:'completed',receipt:false,delivery:'SECRET_DELIVERY'},
        {run_id:84,kind:'preparation',state:'approved',waiting_seconds:5,specialist:'SECRET_SPECIALIST'}],
      minute_schedule:{state:'completed',configured_seconds:300,expected_seconds:300,setting_applied:true,
        timer:{state:'running',age:4,by:'chat'},timer_verified:true,pass_source:'timer',
        host_interval:900,host_age:20,interval_seconds:300,cadence_verified:true,revision:'SECRET_INTERVAL'},
      latest_assessment_run:{status:'completed',at:iso(-6000)},last_assessment:{at:iso(-6000),outcome:'idle',run_id:8,
        ob1_mission_unavailable:2,ob1_mission_invalid:4900,ob1_save_retries:1}},
    engagement:{gate:'ready',chat_decisions:{reviewed:4,posted:1,held:2,private:1,rows:[
      {role:'mission',status:'posted',reason:'posted',run_id:411,at:1766000000,source:'SECRET_NATIVE'},
      {role:'commerce',status:'held',reason:'question_spacing',run_id:412,at:1766000001},
      {role:'tasks',status:'private',reason:'owner_choice',run_id:413,at:1766000002},
      {role:'tasks',status:'held',reason:'awaiting_evidence',run_id:414,at:1766000003},
      {role:'tasks',status:'posted',reason:'SECRET_UNKNOWN',run_id:415,at:1766000003},
      {role:'SECRET_OWNER',status:'posted',reason:'posted',run_id:416,at:1766000003}
    ]},owner_review:{state:'ready',quiet:true,
      roles:{tasks:{state:'quiet',checked:1766000000},research:{state:'retrying',attempt:1766000050}},
      items:[{id:'fbe876a5140c',role:'tasks',priority:'high',route:'posted',stage:'accepted',response:'accepted',outcome:'unknown',
        execution:'executed',verified:true,channels:{main_push:['opened','failed'],phone_push:['accepted'],bell:'unread',voice:'suppressed',voice_reason:'agent_voice_off'},
        objective:'SECRET_PRIVATE_BENEFIT',token:'SECRET_DO_NOT_SEND'}]},role_reviews:{overdue:2,oldest_wait_seconds:327,awaiting_ob1:1,invalid:1,
      authority:{tasks:{review:'eligible',routes:{pending:'ask'}},ob1:{review:'coordinator'}},
      engagement_routes:{tasks:'owner_rules',ob1:'coordinate'},
      decisions:{tasks:{decision_status:'missing',contract_mode:'compact',decision_validated:false,repair_attempted:true,
        preserved_holds:1,assignment_runs:[438],subject_outcomes:[{subject:1,state:'hold'},{subject:2,state:'queued',run_id:438,source:'SECRET_TASK'}]},
        ob1:{decision_status:'validated',decision_validated:true,contract_mode:'full'}},
      roles:{tasks:taskCheck,gmail:{coverage:'limited',attempt:iso(-3000),attempt_due:iso(-230000),checked:iso(-530000),due:iso(-230000),retry:iso(27000),
        awaiting_ob1:true,pending:true,lease:'SECRET_NOT_FOR_CLIPBOARD'},research:{coverage:'invalid'},
        brainstorm:{coverage:'limited',brief:{state:'queued',queued_seconds:27,oldest_dated_source_seconds:940,
          replacement_count:1,source:'SECRET_PRIVATE_BRIEF'}}}},specialist_scan:{at:iso(-22000),specialists:Object.fromEntries(Object.keys(labels).map(id=>[id,{coverage:'ready'}]))},
      specialist_jobs:Object.fromEntries(names.map((id,i)=>[id,{action:phase,state:'working',phase:'preparing',run_id:i+1,at:iso(-3000-1000*i),expires_at:iso(expiry)}])),
      recent_posts:[{at:iso(-1200),message_id:77,delivery:'posted',proof:'receipt'}],specialist_assignments:{gmail:{status:'queued',at:iso(-2300)}}}};
}
const locator=selector=>page.locator(selector);
const click=key=>locator('[data-do="'+key+'"]').click();
const open=async()=>{
  await locator('#chatAgentBriefButton').focus();
  for (let i=0;i<3;i++) await page.keyboard.press('d');
  await locator('.chat-initiative-debug').waitFor();
};
const countWires=n=>page.waitForFunction(n=>document.querySelectorAll('.ddd-flow').length===n,n);
const centered=key=>page.waitForFunction(key=>{
  // The report shell can appear before the canvas and the requested tile mount.
  const r=document.querySelector('.ddd-rail')?.getBoundingClientRect();
  const c=document.querySelector('.ddd-tile[data-id="'+key+'"]')?.getBoundingClientRect();
  return !!r && !!c && c.left>=r.left-1 && c.right<=r.right+1 && !!document.querySelector('[data-wire="energy-'+key+'"]');
},key);
const refresh=async()=>{
  const n=reads.length;
  await locator('[data-initiative-debug-refresh]').click();
  await page.waitForFunction(()=>!document.querySelector('[data-initiative-debug-refresh]')?.disabled);
  assert.ok(reads.length>n);
};
const draws=async()=>{await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));};
const settle=async n=>page.waitForTimeout(n);
async function measure() {
  return page.evaluate(()=>{
    const root=document.querySelector('.ddd-viz'), dialog=root.parentElement;
    const box=node=>node.getBoundingClientRect();
    const rail=box(root.querySelector('.ddd-rail'));
    const body=box(root.querySelector('.ddd-person'));
    const expanded=root.classList.contains('ddd-expanded');
    const wires=[...root.querySelectorAll('.ddd-flow')].map(g=>{
      const id=g.dataset.wire.slice(7);
      const tile=box(root.querySelector('.ddd-tile[data-id="'+id+'"] '+(expanded?'.ddd-icon':'.ddd-wave')));
      const p=g.querySelector('path'), start=p.getPointAtLength(0), end=p.getPointAtLength(p.getTotalLength());
      const x=tile.x+tile.width/2;
      return {id,visible:x>=rail.left&&x<=rail.right,aligned:Math.abs(start.x+box(root).x-x)<1 &&
        (!expanded || Math.abs(start.y+box(root).y-tile.bottom)<1),
        attached:end.x+box(root).x>=body.left&&end.x+box(root).x<=body.right&&end.y+box(root).y>body.y&&end.y+box(root).y<body.bottom};
    });
    const rects=[...root.querySelectorAll('.ddd-bubble')].map(box);
    const overlap=rects.some((r,i)=>rects.slice(i+1).some(s=>s.left<r.right&&s.right>r.left&&s.top<r.bottom&&s.bottom>r.top));
    const runtimeFits=[...root.querySelectorAll('.ddd-state span,.ddd-state b')].every(n=>n.scrollWidth<=n.clientWidth+1);
    return {width:innerWidth, runtimeFits, overflow:dialog.scrollWidth-dialog.clientWidth, height:dialog.scrollHeight-dialog.clientHeight,
      overlap, wires, joins:root.querySelectorAll('.ddd-lead').length,
      clipped:rects.some(r=>r.left<0||r.right>innerWidth||r.bottom>box(root.querySelector(expanded?'.ddd-motion':'.ddd-replay')).top)};
  });
}
async function launch(){
  browser=useWebkit ? await webkit.launch({headless:true}) :
    await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
  page=await browser.newPage({viewport:{width:1536,height:1024},acceptDownloads:true,hasTouch:true});
  page.setDefaultTimeout(5000);
  page.on('pageerror',e=>{errors.push(e.message);console.error(e.stack);});
  await page.addInitScript(()=>Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async text=>{window.report=text;}}}));
  await page.route(origin+'/**',async route=>{
    const request=route.request(), url=new URL(request.url());
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:html});
    if(failAsset && url.pathname.includes(failAsset))return route.fulfill({status:404});
    if(body.has(url.pathname))return route.fulfill({contentType:url.pathname.endsWith('.glb')?'model/gltf-binary':url.pathname.endsWith('.webp')?'image/webp':url.pathname.endsWith('.css')?'text/css':'text/javascript',body:body.get(url.pathname)});
    if(request.method()==='POST') mutations.push(url.pathname);
    if(url.pathname==='/api/cognitive-presentation-v510.php'){
      if(url.searchParams.get('action')==='initiative_diagnostics'){
        if(url.searchParams.get('scope')==='productivity'){
          assert.equal(request.method(),'GET');
          assert.equal(request.headers()['x-vp3-working-attention'],'SECRET_BINDING');
          assert.equal(url.searchParams.get('agent_id'),'2');
          assert.equal(url.searchParams.get('conversation_id'),'59');
          const hours=Number(url.searchParams.get('hours'));
          assert.ok([1,24,168,720].includes(hours));
          productReads.push(hours);
          return route.fulfill({json:{ok:true,productivity:productivityResponse(hours)}});
        }
        if(url.searchParams.get('scope')==='role_report'){
          assert.equal(request.method(),'GET');
          const more=url.searchParams.has('runs'),role=url.searchParams.get('role');
          const t=Math.floor(Date.now()/1000)-10;
          const profile=role==='profile'&&!more?{status:'ready',phones:1,enabled:1,browsers:1,events:[
            {kind:'profile_visit',message_id:454,posted:t,recorded:t,guest:'SECRET_NAME',routes:[
              {channel:'owner',number:1,stage:'shown',attempt:t+1,accepted:t+2,shown:t+3,reason:'SECRET_OWNER',token:'SECRET_TOKEN'},
              {channel:'browser',number:1,stage:'accepted',accepted:t+2}]},
            // The unrelated card deliberately has an epoch ending in the requested message ID.
            {kind:'profile_message',message_id:452,posted:t-5-((t-5-454)%1000),block:'enqueue_failed',routes:[]},
            {kind:'profile_call',message_id:451,posted:t-9,routes:[{channel:'owner',number:1,stage:'skipped',reason:'owner_off'}]}]}:undefined;
          return route.fulfill({json:{ok:true,report:{agent_id:2,conversation_id:59,role,profile,scope:'9'.repeat(24),state:'ready',
            observed:Math.floor(Date.now()/1000),records:[],rows:[{id:'workflow:'+(more?70:111),run_id:more?70:111,
              title:'Inspect '+role,state:'completed',receipt:true,created_epoch:1700000000,updated_epoch:1700000030,pickup_seconds:12,
              delivery:'private',secret:'PRIVATE_BODY'}],next:more?null:{stamp:'9'.repeat(24),runs:111,steps:-1,journal:-1}}}});
        }
        reads.push(url);
        if(url.searchParams.get('scope')==='assessment' && fault!==403){
          return route.fulfill({json:{ok:true,checkpoint:{agent_id:2,conversation_id:wrong?61:59,
            observed_at:new Date().toISOString(),run_id:13268,verified_run_id:12920,wake:'queued',worker:'fresh',minute:'never_seen',
            execution_timeline:[{run_id:13846,specialist:'brainstorm',kind:'preparation',state:'approved',
              attempts:1,retry:'lease_expired',due_at:new Date(Date.now()+60000).toISOString(),goal:'PRIVATE_GOAL'},
              {run_id:13841,specialist:'github',kind:'preparation',state:'completed',delivery:'private',receipt:false}],
            revision:'a'.repeat(32),state:'completed'}}});
        }
        if(fault)return route.fulfill({status:fault,json:{ok:false,error:'SECRET_RESPONSE'}});
        return route.fulfill({json:{ok:true,diagnostics:adjustSnapshot(snapshot())}});
      }
      return route.fulfill({json:{ok:true,state:{brief:{agent_name:'Longfellow',economics_usage:{available:true,known_cost_micros:80000}},
        live_context:{state:'quiet'}}}});
    }
    return route.fulfill({json:{ok:true,private:'SECRET_RESPONSE'}});
  });
}

// The browser consumes native loop snapshots inside this test's ordinary Chat
// shell. The PHP worker uses an isolated owner, local sources and a real clock.
async function runNativeLoop(){
  const start=async()=>{
    await page.goto(origin);await open();await locator('.ddd-viz').waitFor();
    assert.equal(await locator('.ddd-tile').count(),29);
  };
  const inspect=async(loop,presence)=>{
    assert.equal(loop.status,'running');
    assert.equal(loop.presence,presence);
    assert.equal(Object.keys(loop.roles).length,29);
    assert.ok(loop.exchanges.length);
    adjustSnapshot=s=>({...s,loop});
    await refresh();
    await click('loops');
    const report=locator('.ddd-role');
    assert.equal(await report.locator('[data-r=loop-role]').count(),29);
    assert.equal(await report.locator('.dr-content .dr-card').count(),loop.exchanges.length+2+
      loop.management.assignments.length+loop.management.actions.length);
    // A timer can turn several times in one UTC minute. OB1 reviews the
    // committed productivity checkpoint, while live counters keep advancing.
    const reviewed=loop.management.at;
    assert.equal(reviewed,loop.productivity.coverage.last);
    assert.equal(reviewed,loop.productivity.management.at);
    assert.ok(reviewed<=loop.at&&Math.floor(reviewed/60)===Math.floor(loop.at/60));
    assert.equal(loop.management.behind,reviewed<loop.at);
    assert.equal((await report.innerText()).includes('Previous worker turn'),reviewed<loop.at);
    for(const [role,row] of Object.entries(loop.roles)){
      assert.equal(row.review_at,reviewed,role+' has the latest committed review');
      assert.equal(row.review_at,loop.productivity.management.reviews[role].at);
    }
    console.log('PASS checkpoint · '+presence+' · worker '+loop.at+' · OB1 '+reviewed+' · 29 matching reviews');
    assert.match(await report.innerText(),/Local rule/);
    assert.match(await report.innerText(),/Latest OB1 model receipt/);
    const [download]=await Promise.all([page.waitForEvent('download'),report.locator('[data-r=export]').click()]);
    const saved=JSON.parse(await fs.readFile(await download.path(),'utf8')).loop;
    const events=xs=>xs.map(x=>[x.id,x.from,x.to,x.received,x.completed,x.outcome]).sort();
    assert.deepEqual(events(saved.exchanges),events(loop.exchanges));
    for(const [role,row] of Object.entries(loop.roles)){
      for(const k of ['cycles','away_cycles','received','sent','inspections'])assert.equal(saved.roles[role][k],row[k]);
    }
    await report.locator('[data-r=close]').click();
    // The worker has an isolated test owner. Remap just this fixture's scope to the Chat shell.
    const payload=loop.productivity;
    assert.equal(payload.hours,24);
    productivityResponse=()=>({...payload,agent_id:2,conversation_id:59});
    await click('productivity');
    const dash=locator('.ddd-productivity');
    await dash.locator('.dp-stat').first().waitFor();
    for(const k of ['completed','collaborations','checks','shared','received','findings']){
      assert.equal(await dash.locator('.dp-stat[data-key="'+k+'"] strong').textContent(),payload.team[k].toLocaleString('en-US'));
    }
    const tab=title=>dash.locator('.dp-nav').getByRole('button',{name:title,exact:true}).click();
    await tab('Specialists');
    const rows=await dash.locator('.dp-table tbody tr').evaluateAll(trs=>trs.map(tr=>[tr.dataset.role,
      tr.querySelector('[data-key=shared]')?.textContent,tr.querySelector('[data-key=contributions]')?.textContent]));
    assert.equal(rows.length,29);
    for(const [id,shared,assists] of rows){
      assert.equal(shared,String(payload.roles[id].shared));
      assert.equal(assists,String(payload.roles[id].contributions));
    }
    await tab('Collaboration map');
    await dash.locator('.dp-map').waitFor();
    assert.ok(await dash.locator('.dp-edge').count());
    await tab('OB1 management');
    const m=payload.management;
    assert.ok(m.at>0&&m.at<=payload.now);
    assert.deepEqual(Object.keys(m.reviews).sort(),Object.keys(loop.roles).sort());
    const section=k=>dash.locator('.dp-manager-nav button[data-section="'+k+'"]').click();
    await section('evaluations');
    const roles=await dash.locator('.dp-manager-record').evaluateAll(rows=>
      rows.map(row=>[row.dataset.role,row.querySelector('.dp-reason').textContent,row.querySelector('.dp-outcome span').textContent]));
    assert.equal(roles.length,29);
    for(const [role,summary,next] of roles){
      const review=m.reviews[role];
      assert.ok(review.at>0&&review.at<=m.at&&summary&&next);
      assert.equal(summary,review.summary);assert.equal(next,review.next);
    }
    await section('impact');
    for(const key of ['interventions','verified','failed','held','prevented']){
      assert.equal(await dash.locator('.dp-measure[data-key="'+key+'"] strong').textContent(),m.stats[key].toLocaleString('en-US'));
    }
    await section('learning');
    assert.equal(await dash.locator('.dp-manager-record').count(),m.learning.length);
    console.log('PASS native OB1 management · '+presence+' · '+roles.length+' evaluations · '+m.timeline.length+' timeline entries');
    await dash.locator('.dp-close').click();
    console.log('PASS native productivity · '+presence+' · '+payload.team.checks+' checks · '+rows.length+' roles · '+payload.journeys.length+' trails');
    assert.deepEqual(errors,[]);assert.deepEqual(mutations,[]);
    console.log('PASS native DDD · '+presence+' · '+loop.cycles+' cycles · 29 roles · '+loop.exchanges.length+' handoffs');
  };
  await start();
  const strict=process.argv.includes('--fresh-each');
  const worker=spawn(process.env.VP3_PHP_BINARY||'php',['tests/agent-loop-v1.php','--stream',...(strict?['--fresh-each']:[])],
    {cwd:new URL('../',import.meta.url),stdio:['pipe','pipe','inherit']});
  const done=new Promise(resolve=>{worker.once('error',resolve);worker.once('close',resolve);});
  const timeout=setTimeout(()=>worker.kill('SIGKILL'),strict?650000:200000);
  const lines=createInterface({input:worker.stdout,crlfDelay:Infinity})[Symbol.asyncIterator]();
  const checkpoint=async()=>{
    for(;;){
      const {value,done}=await lines.next();
      assert.ok(!done,'The loop worker ended before the next checkpoint.');
      if(value.startsWith('LOOP='))return JSON.parse(value.slice(5));
    }
  };
  try{
    const first=await checkpoint();
    await inspect(first,'recent');
    await browser.close();assert.ok(page.isClosed()&&!browser.isConnected());
    console.log('Browser closed. Waiting for the independent worker.');
    worker.stdin.end('closed\n');
    const second=await checkpoint();
    assert.equal(await done,0);
    assert.ok(!browser.isConnected()&&second.at>first.at&&second.cycles>first.cycles);
    assert.ok(second.productivity.management.at>first.productivity.management.at,'Management continued after the browser exited');
    for(const [role,review] of Object.entries(first.productivity.management.reviews)){
      assert.ok(second.productivity.management.reviews[role].at>review.at,role+' was evaluated with no active browser');
    }
    for(const [role,row] of Object.entries(first.roles)){
      const next=second.roles[role];
      if(strict&&role!=='ob1')assert.ok(next.inspections>row.inspections&&next.last_inspection>first.at,role+' fresh source read after browser exit');
      assert.ok(next.cycles>row.cycles&&next.away_cycles>row.away_cycles,'Background checks for '+role);
    }
    const previous=new Set(first.exchanges.map(x=>x.id));
    const created=second.exchanges.filter(x=>!previous.has(x.id));
    const completed=second.exchanges.filter(x=>x.completed>first.at);
    assert.ok(created.length||completed.length,'The worker advanced a handoff while the browser was closed.');
    console.log('PASS closed browser · 29 roles advanced · '+created.length+' new handoffs · '+completed.length+' completed');
    adjustSnapshot=s=>({...s,loop:second});
    await launch();await start();await inspect(second,'away');
    console.log('DDD_NATIVE_LOOP=PASS');
  }finally{
    clearTimeout(timeout);
    if(worker.exitCode===null&&worker.signalCode===null)worker.kill();
  }
}

try{
  await launch();
  if(process.argv.includes('--engagement-tests'))await runEngagementTests();
  else if(process.argv.includes('--native-loop'))await runNativeLoop();
  else if(process.argv.includes('--productivity'))await runProductivity();
  else await runStandard();
}finally{await browser?.close();}

async function runEngagementTests(){
  const config={url:'/api/ddd-tests-v10.php',module:'/chat-ddd-tests-v10.js',style:'/chat-ddd-tests-v10.css',saved:false};
  const calls=[];
  await page.route(origin+config.url,async route=>{
    const req=route.request(),input=new URLSearchParams(req.postData());
    const action=input.get('action');
    calls.push(action);
    assert.equal(req.headers()['x-vp3-working-attention'],'SECRET_BINDING');
    assert.deepEqual(['owner','agent','chat','csrf_token'].map(k=>input.get(k)),['7','2','59','fake']);
    const now=Math.floor(Date.now()/1000);
    const active=action==='start'?{mode:'open',minutes:30,requested:now,start:now+1,end:now+1801,outcome:'running',
      id:'a'.repeat(24),settings_match:true,worker_observed:false,elapsed:0,beats:0,hidden:0,max_gap:0,
      loops:0,sweeps:0,jobs:0,worker_ms:0}:null;
    await route.fulfill({json:{ok:true,owner:7,agent:2,chat:59,data:{now,active,runs:{},comparable:false,last_issue:null}}});
  });
  await page.route(origin+'/',route=>route.fulfill({contentType:'text/html',
    body:html.replace('debugCanvas:', 'csrf:"fake",tests:'+JSON.stringify(config)+',debugCanvas:')}));
  for(const width of [390,1366]){
    await page.setViewportSize({width,height:844});
    await page.goto(origin);await open();await locator('.ddd-viz').waitFor();
    const entry=locator('button[data-ddd-tests]');
    const controls=locator('.initiative-debug-actions button:visible');
    const bounds=await controls.evaluateAll(nodes=>nodes.map(n=>n.getBoundingClientRect().toJSON()));
    assert.ok(bounds.every(b=>b.x>=0&&b.right<=width));
    assert.equal(await entry.count(),1);
    await entry.click();
    await locator('dialog.ddt [data-start]:enabled').click();
    await locator('dialog.ddt [data-cancel]:enabled').waitFor();
    await page.keyboard.press('Escape');
    await locator('dialog.ddt').waitFor({state:'hidden'});
    await locator('[data-initiative-debug-copy]').click();
    await page.waitForFunction(()=>window.report?.includes('DDD · Engagement tests'));
    const copied=await page.evaluate(()=>window.report);
    assert.match(copied,/Chat open · running/);
    assert.doesNotMatch(copied,/SECRET_BINDING|a{24}/);
    await entry.click();await locator('dialog.ddt [data-cancel]:enabled').click();
    await locator('dialog.ddt [data-start]:enabled').waitFor();
    await locator('dialog.ddt [data-close]').click();
    await locator('[data-initiative-debug-close]').click();
    assert.equal(await locator('dialog.ddt').count(),0);
    await open();
    await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-report]')?.textContent.includes('DDD · Engagement tests'));
    await locator('[data-initiative-debug-close]').click();
  }
  assert.deepEqual(calls,['status','start','cancel','status','status','start','cancel','status']);
  assert.deepEqual(errors,[]);
  console.log('DDD_TESTS_INTEGRATION=PASS desktop and mobile launcher, restore, cancellation, copied results');
}

async function runStandard(){
  // Use the actual settings and status code in the same dashboard, including
  // the state in which the owner has never opened Activity Center or Agent Eyes.
  {
    const phone={ref:'1'.repeat(32),version:'2'.repeat(32),agent:'Longfellow',label:'Private handset',
      enabled:true,reason:'ready',history:{activity:[
        {kind:'gmail_arrival',stage:'opened',created:1700000000,attempt:1700000001,accepted:1700000002,shown:1700000003,opened:1700000004,http:201},
        {kind:'phone_stream',stage:'retry',created:1699999999,reason:'worker_retry',retry:1700000020}
      ],tests:[]}};
    let writes=[],pending=false;
    const pushUrl=origin+'/api/main-feed-push-v1.php';
    const handler=async route=>{
      const input=route.request().postDataJSON();
      if(input.action!=='status')writes.push(input);
      if(input.action==='phone_test'){
        if(writes.length===1)return route.fulfill({status:409,json:{ok:false,code:'alert_busy',reason:'lock_timeout'}});
        pending=true;
        phone.test={kind:'test',stage:'queued',age:0};
        phone.history.tests=[{kind:'test',stage:'queued',created:1700000009}];
      }
      return route.fulfill({json:{ok:true,subscribed:false,state:'worker_unavailable',test_available:true,owner_phones:[phone],
        push_debug:{at:1700000009,heartbeat:'stale',worker_at:1699999465,interval:60,fresh_for:180,transport:true,
          runtime:'8.2',wake:'available',checkpoints:[{mode:'minute',stage:'checking_inbox',started:1700000000,at:1700000001}]},
        phone_delivery_state:'worker_unavailable',queue:pending?{queued:{count:1,oldest:1700000009}}:{},
        routes:{available:true,agent:'Longfellow',browsers:1,registered:1,authorized:1,phones:1,renew:0,off:0,wrong_agent:0,
          devices:[{channel:'main',here:true,label:'This browser',reason:'ready',registered:true,activity:[
            {kind:'image_ready',stage:'accepted',created:1700000005,accepted:1700000006}]},
            {channel:'phone',label:'Connected',registered:true,notifications:true,inbox:true,activity:[
              {kind:'phone_location',stage:'skipped',reason:'missing_consent',created:1700000000}]}]}}});
    };
    await page.route(pushUrl,handler);
    await page.setViewportSize({width:390,height:844});
    await page.goto(origin);
    await page.evaluate(()=>{
      delete window.VP3AgentEyes;
      window.STONEFELLOW_NOTIFICATION_DRAWER={mainPush:true,csrf:'PRIVATE_CSRF',userId:7};
    });
    await page.addStyleTag({content:(await source('chat-notifications-drawer-v240.css')).toString()});
    await page.addScriptTag({content:(await source('main-feed-push-v1.js')).toString()});
    await open();
    const button=locator('.ddd-metrics button[data-do=notifications]');
    await button.waitFor();
    await button.tap();
    const modal=locator('.ddd-notifications[open]');
    const tab=name=>modal.getByRole('button',{name,exact:true});
    await modal.getByText('Gmail',{exact:true}).waitFor();
    assert.equal(await modal.locator('article').count(),4);
    assert.ok((await modal.innerText()).includes('Provider HTTP 201'));
    await modal.locator('select').selectOption({label:'Problems'});
    assert.equal(await modal.locator('article').count(),2);
    await modal.locator('select').selectOption({index:0});
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/notifications.png'});
    await tab('Diagnostics').click();
    await modal.getByText(/544s ago/).waitFor();
    assert.ok((await modal.innerText()).includes('checking inbox'));
    assert.equal(writes.length,0);
    await tab('Settings').click();
    await modal.getByText('Longfellow · On').waitFor();
    assert.equal(await modal.evaluate(d=>d.scrollWidth<=d.clientWidth),true);
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/settings.png'});
    await tab('Send test').tap();
    await modal.getByText(/Last phone test/).waitFor();
    assert.equal(writes.length,2);
    assert.equal(writes[0].action,'phone_test');
    assert.deepEqual(writes[0],writes[1]);
    await tab('Refresh').click();
    await tab('History').click();
    await modal.getByText('Test',{exact:true}).waitFor();
    await page.keyboard.press('Escape');
    await modal.waitFor({state:'hidden'});
    assert.ok(await button.isVisible());
    await locator('[data-initiative-debug-copy]').click();
    const copy=await page.evaluate(()=>window.report);
    for(const text of ['phone_test','HTTP 409','lock_timeout','Owner phone 1','Gmail','checking inbox','1 queued','Provider HTTP 201']){
      assert.ok(copy.includes(text),text+' visible in DDD copy');
    }
    assert.doesNotMatch(copy,/PRIVATE_CSRF|Private handset|1{32}|2{32}/);
    await page.evaluate(()=>{
      const drawer=document.createElement('aside');
      drawer.id='standin';drawer.innerHTML='<header class="chat-notification-drawer-head"></header>';
      document.body.append(drawer);
      window.VP3MainPushOpenV1(drawer);
      drawer.hidden=true;
    });
    assert.equal(await locator('#standin .main-push-panel').count(),1);
    await page.setViewportSize({width:1440,height:900});
    await button.click();
    await tab('Settings').click();
    await modal.getByText('Longfellow · On').waitFor();
    assert.equal(await locator('.main-push-panel').count(),1);
    await click('dismiss');
    await page.waitForFunction(()=>document.querySelector('#standin .main-push-panel'));
    await locator('[data-initiative-debug-close]').click();
    await page.unroute(pushUrl,handler);
    await page.setViewportSize({width:1536,height:1024});
    reads.length=0;
    console.log('PASS notification history, worker timing, safe retry, shared settings, mobile layout and redacted DDD export');
  }
  // Replay a host that stops returning assets and both diagnostics after Chat opens.
  const embedded=execFileSync(process.env.VP3_PHP_BINARY||'php',['-r',
    "require 'includes/chat-fast-open-v1.php';echo vp3_chat_ddd_assets_v1();"],
    {cwd:new URL('../',import.meta.url),encoding:'utf8'});
  assert.ok(embedded.includes('data-ddd-embedded')&&embedded.includes('data-conversation-trace'));
  const blocked=[],scopes=[];
  let beganFull=0;
  let unstick;
  const stalled=new Promise(resolve=>{unstick=resolve;});
  const offline=async route=>{
    const url=new URL(route.request().url());
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:html.replace('</body>',()=>embedded+'</body>')});
    if(url.pathname.startsWith('/chat-ddd-')){blocked.push(url.pathname);return route.abort();}
    if(url.searchParams.get('action')==='initiative_diagnostics'&&scopes.length<2){
      scopes.push(url.searchParams.get('scope')||'full');
      if(scopes.length===1)beganFull=Date.now();
      else assert.ok(Date.now()-beganFull>=11500,'a hung overview does not race a second diagnostic read');
      await stalled;
      return route.abort().catch(()=>{});
    }
    return route.fallback();
  };
  await page.route(origin+'/**',offline);
  await page.goto(origin);
  await page.evaluate(()=>{
    const runtime=window.STONEFELLOW_CHAT_CONTINUITY_V87;
    runtime.isRestoring=()=>true;
  });
  await open();
  await locator('.ddd-viz').waitFor();
  await page.evaluate(()=>{
    window.firstDDD=document.querySelector('.ddd-viz');
    window.dispatchEvent(new CustomEvent('stonefellow:chat-context-changing',{detail:{initialRestore:true}}));
    window.STONEFELLOW_CHAT_CONTINUITY_V87.isRestoring=()=>false;
    window.dispatchEvent(new Event('vp3:chat-context-ready'));
  });
  assert.ok(await page.evaluate(()=>firstDDD.isConnected),'local report follows the first authorized restore');
  await page.waitForFunction(()=>!document.querySelector('[data-initiative-debug-refresh]').disabled,null,{timeout:20000});
  assert.deepEqual(scopes,['full','assessment']);
  assert.deepEqual(blocked,[],'no separate core DDD assets are needed');
  await locator('[data-initiative-debug-copy]').click();
  const stalledReport=await page.evaluate(()=>window.report);
  assert.match(stalledReport,/No snapshot received/);
  assert.match(stalledReport,/DDD display · Dashboard/);
  assert.match(stalledReport,/Session overlap · POST api\/phone-workspace-v1\.php operator_signal_claim · 74700 ms of 74709 ms · held at least 89875 ms/);
  assert.match(stalledReport,/Phone Operator[\s\S]*Scheduled calls · Stale/);
  assert.match(stalledReport,/Holder milestones in ms · features \+99/);
  assert.match(await locator('a[href*="process-debug-v1.php"]').first().getAttribute('href'),/trace=1111111111111111$/);
  assert.doesNotMatch(stalledReport,/SECRET_/);
  unstick();
  await page.waitForFunction(()=>document.querySelector('.ddd-objective')?.innerText.includes('Prepare morning briefing'),null,{timeout:18000});
  assert.ok(await page.evaluate(()=>firstDDD.isConnected),'automatic retry fills the same dashboard');
  await page.evaluate(()=>{
    const runtime=window.STONEFELLOW_CHAT_CONTINUITY_V87;
    runtime.isRestoring=()=>true;
    window.dispatchEvent(new Event('vp3:chat-canvas-view-changed'));
    runtime.isRestoring=()=>false;
    window.dispatchEvent(new Event('vp3:chat-context-ready'));
  });
  assert.ok(await page.evaluate(()=>firstDDD.isConnected),'same conversation restore');
  await page.evaluate(()=>{window.cid=61;window.dispatchEvent(new Event('vp3:chat-context-ready'));});
  assert.equal(await locator('.chat-initiative-debug').count(),0,'new id clears old diagnostics');
  await page.unroute(origin+'/**',offline);
  // A scoped fallback starts only after the full read times out. It cannot
  // claim the stale assessment was verified or supply a snapshot time.
  let releaseFull;
  const waitForFull=new Promise(resolve=>{releaseFull=resolve;});
  const slowFull=async route=>{
    const params=new URL(route.request().url()).searchParams;
    if(params.get('action')==='initiative_diagnostics'&&!params.has('scope'))await waitForFull;
    return route.fallback();
  };
  await page.route('**/cognitive-presentation-v510.php*',slowFull);
  await page.reload();await open();
  await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-read]')?.textContent.includes('Run 13268'),null,{timeout:17500});
  await page.waitForFunction(()=>!document.querySelector('[data-initiative-debug-refresh]').disabled);
  await locator('[data-initiative-debug-copy]').click();
  const earlyReport=await page.evaluate(()=>window.report);
  assert.match(earlyReport,/No snapshot received/);
  assert.match(earlyReport,/Run 13268 · unverified/);
  assert.doesNotMatch(earlyReport,/SECRET_/);
  releaseFull();
  await refresh();
  assert.equal(await locator('[data-initiative-debug-read]').textContent(),'');
  await page.unroute('**/cognitive-presentation-v510.php*',slowFull);
  // A busy optional panel cannot hold the dashboard or replace a new revision.
  let finishExtras;
  const extrasGate=new Promise(resolve=>{finishExtras=resolve});
  const split=async route=>{
    const p=new URL(route.request().url()).searchParams;
    if(p.get('parts')==='overview')return route.fulfill({json:{ok:true,diagnostics:{...snapshot(),remaining:'extras'}}});
    if(p.get('parts')==='extras'){
      await extrasGate;
      return route.fulfill({json:{ok:true,diagnostics:{...snapshot(),revision:'b'.repeat(32)}}});
    }
    return route.fallback();
  };
  await page.route('**/cognitive-presentation-v510.php*',split);
  await page.reload();await open();
  await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-read]')?.textContent.includes('Overview ready'));
  await locator('[data-initiative-debug-copy]').click();
  assert.doesNotMatch(await page.evaluate(()=>window.report),/No snapshot received/);
  finishExtras();
  await page.waitForFunction(()=>!document.querySelector('[data-initiative-debug-refresh]').disabled);
  assert.match(await locator('[data-initiative-debug-read]').textContent(),/unavailable for this snapshot/);
  await page.unroute('**/cognitive-presentation-v510.php*',split);
  // A standalone module may finish after the compact fallback is already usable.
  // Release the pending module only after observing the fallback. A fixed
  // delay gave the browser just 500 ms to sample the visible retry control.
  let releaseCanvas;
  const canvasPending=new Promise(resolve=>{releaseCanvas=resolve;});
  const delayed=async route=>{await canvasPending;return route.fallback();};
  await page.route('**/chat-ddd-live-v1.js*',delayed);
  try{
    await page.reload();await open();
    await locator('.vp3-ddd-compact button').waitFor({timeout:14500});
  }finally{releaseCanvas();}
  await locator('.ddd-viz').waitFor();
  assert.ok(!await locator('.vp3-ddd-compact').isVisible(),'late dashboard attaches without manual retry');
  await page.unroute('**/chat-ddd-live-v1.js*',delayed);
  console.log('PASS DDD initial restore, stalled diagnostics and checkpoint, local report, automatic recovery, identity fence and late display');
  reads.length=0;
  await page.reload();
  await open();
  await locator('.ddd-viz').waitFor();
  await countWires(3);
  await page.waitForFunction(()=>document.querySelector('.ddd-person').naturalWidth>0);
  await locator('.pose-dots').waitFor();
  await settle(350);
  // Background refreshes re-announce the same owner and canvas.
  await page.evaluate(()=>{window.originalDDD=document.querySelector('.ddd-viz');});
  for (const type of ['vp3:chat-canvas-view-changed','vp3:participant-task-context','vp3:participant-selection-changed','vp3:chat-context-ready']) {
    await page.evaluate(type=>window.dispatchEvent(new CustomEvent(type,{detail:{participant_id:-1}})),type);
    assert.ok(await page.evaluate(()=>window.originalDDD.isConnected && window.originalDDD.closest('dialog').open),type);
  }
  const sections=[];
  async function suite(name,run,expected=10) {
    let count=0;
    const check=(value,message)=>{ assert.ok(value,name+' · '+message);count++; };
    await run(check);
    assert.equal(count,expected,'Verification count for '+name);
    sections.push([name,count]);
    console.log('PASS '+name+' · '+count+'/'+expected);
  }
  const dashboard=locator('.ddd-viz'),title=locator('.ddd-objective strong');
  const active=()=>locator('.ddd-tile[data-state=working]').count();
  const wires=()=>locator('.ddd-flow').count();
  const wireIds=()=>locator('.ddd-flow').evaluateAll(nodes=>nodes.map(n=>n.dataset.wire.slice(7)));
  const text=sel=>locator(sel).innerText();
  const correct=stats=>stats.wires.every(w=>w.attached && w.aligned && w.visible);

  await suite('Data and objective',async check=>{
    check(reads.length===1 && reads[0].searchParams.get('conversation_id')==='59' && reads[0].searchParams.get('agent_id')==='2','exact scope');
    check(await text('.ddd-profile strong')==='Longfellow','owner agent name');
    check((await text('.ddd-fields')).includes('Main Feed'),'main feed');
    check((await text('.ddd-fields')).includes('59'),'current conversation');
    check((await text('.ddd-fields')).includes('Automated'),'mode');
    check(await title.innerText()===phase,'actual job');
    check(await locator('.ddd-objective progress').evaluate(p=>p.value)===75,'progress');
    check((await text('.ddd-runtime')).includes('Verified'),'delivery');
    check((await text('.ddd-metrics')).includes('3 active specialists'),'active count');
    check((await text('.ddd-metrics')).includes('$0.08'),'ledger estimate');
  });
  // Replay actual payload shapes in the shared DDD inspector, including
  // information deliberately prohibited in exported diagnostics.
  await page.addScriptTag({content:(await source('chat-conversation-trace-v1.js')).toString()});
  await page.evaluate(()=>{
    const t=VP3ConversationTrace;
    const first=t.begin('voice');
    t.emit('speech.final',{transcript:'SECRET_WORDS',audio:'SECRET_AUDIO'},first);
    t.emit('speaker.match',{speaker:'SECRET_DISPLAY',confidence:.91,engine:'trained'},first);
    t.emit('request.start',{},first);
    window.sampleTurn=first;
  });
  await settle(120);
  await locator('.ddd-metrics button[data-do=conversation]').click();
  const timeline=locator('.ddd-conversation');
  await timeline.getByText(/Speaker matched/).waitFor();
  await page.evaluate(()=>{
    const t=VP3ConversationTrace;
    t.headers({status:200},sampleTurn);
    t.headers({status:200},sampleTurn);
    t.server({events:[
      {stage:'server.session',at_ms:0,duration_ms:9,status:'ok'},
      {stage:'server.provider',at_ms:12,duration_ms:75,provider:'openai',status:'ok'},
      {stage:'server.token',at_ms:38,status:'ok'},
      {stage:'server.done',at_ms:90,status:'ok'}
    ]},sampleTurn);
    t.emit('token.first',{},sampleTurn);
    t.emit('reply.visible',{saved:true},sampleTurn);
    t.emit('audio.first',{engine:'system'},sampleTurn);
    t.emit('audio.end',{},sampleTurn);
  });
  await timeline.getByText(/Longest measured server stage/).waitFor();
  assert.equal(await timeline.getByText('Headers received').count(),1);
  assert.ok((await timeline.innerText()).includes('SECRET_DISPLAY'));
  assert.equal(await timeline.locator('.ddd-turn-scale i[style*="width"]').count(),2);
  await refreshViaEvent();
  async function refreshViaEvent(){
    await page.evaluate(()=>document.querySelector('[data-initiative-debug-refresh]').click());
    await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-report]')?.textContent.includes('server.provider'));
  }
  const dump=await locator('[data-initiative-debug-report]').textContent();
  assert.ok(dump.includes('audio.first')&&!/SECRET_(DISPLAY|WORDS|AUDIO)/.test(dump));
  for(const width of [1366,390,320]){
    await page.setViewportSize({width,height:840});
    await settle(120);
    assert.ok(await timeline.evaluate(n=>n.scrollWidth<=n.clientWidth+1&&n.getBoundingClientRect().right<=innerWidth),'timeline width '+width);
    if(process.env.DDD_TRACE_QA)await page.screenshot({path:process.env.DDD_TRACE_QA+'-'+width+'.png'});
  }
  await page.evaluate(()=>{
    const t=VP3ConversationTrace;
    const id=t.begin('image');
    t.emit('image.queued',{references:2},id);
    t.emit('image.failed',{reason:'network'},id);
  });
  await timeline.getByText('Image failed',{exact:true}).waitFor();
  await timeline.locator('select').selectOption('1');
  await timeline.getByText('Playback ended').waitFor();
  await timeline.getByText('Latest',{exact:true}).click();
  await timeline.getByText('Pause capture').click();
  assert.equal(await page.evaluate(()=>VP3ConversationTrace.begin('voice')),null);
  await timeline.getByText('Resume capture').click();
  await timeline.getByText('Clear history').click();
  await timeline.getByText(/Send a message/).waitFor();
  await timeline.locator('[data-do=dismiss]').click();
  await page.setViewportSize({width:1536,height:1024});
  await settle(350);
  console.log('PASS real-time conversation timeline, privacy, DDD report, narrow phones, pause, history, clear');
  // The one-second clock must update the worker button, never the latency
  // cell beside it. Watch through a tick even if a live refresh also paints.
  const footer=locator('.ddd-metrics');
  const elapsed=await footer.evaluate(async node=>{
    const worker=node.querySelector('[data-do="worker"]');
    const before=worker.textContent;
    const valid=()=>worker.nextElementSibling.textContent.startsWith('Latency ') &&
      worker.getAttribute('aria-label').startsWith(worker.textContent+' · ');
    let intact=valid();
    const watch=new MutationObserver(()=>{intact&&=valid();});
    watch.observe(node,{subtree:true,childList:true,characterData:true,attributes:true});
    await new Promise(done=>setTimeout(done,2100));
    watch.disconnect();
    return {intact,advanced:before!==worker.textContent};
  });
  assert.ok(elapsed.intact,'Live uptime must preserve latency and its own accessible label');
  assert.ok(elapsed.advanced,'The worker button clock should advance while live');
  await suite('Responsive canvas',async check=>{
    for (const [width,height] of [[1536,1024],[1366,768],[1024,768],[390,844],[320,568]]) {
      await page.setViewportSize({width,height}); await settle(580);await draws();
      const result=await measure();
      check(result.runtimeFits && result.overflow<=1 && (width<961 || result.height<=1),'fit '+width);
      check(result.joins===4 && !result.overlap && !result.clipped && result.wires.length>0 && correct(result),'geometry '+width);
      if(process.env.DDD_QA) await page.screenshot({path:process.env.DDD_QA+'/view-'+width+'.png'});
    }
  });
  await page.setViewportSize({width:1536,height:1024});
  await settle(520);
  await suite('Waveforms and connectors',async check=>{
    check(await locator('.ddd-tile').count()===Object.keys(labels).length+1,'full catalog plus OB1');
    assert.match(await locator('.ddd-tile[data-id=tasks]').getAttribute('aria-label'),/fbe876a5140c · high · posted/);
    check(await locator('.ddd-person').evaluate(img=>img.naturalHeight>900),'transparent high resolution asset');
    check(await active()===3 && await wires()===3,'one curve per visible active source');
    check(correct(await measure()),'wires measured to visible sources');
    check(await locator('.ddd-tile[data-id=tasks] strong path').first().getAttribute('d')!==await locator('.ddd-tile[data-id=tasks] .ddd-wave path').first().getAttribute('d'),'icon independent of waveform');
    check(await locator('.ddd-dots').first().evaluate(n=>n.getAnimations().length===1),'energy animation');
    check(await locator('.ddd-tile[data-state=working] .ddd-wave').first().evaluate(n=>n.getAnimations({subtree:true}).length>0),'active wave animation');
    await click('motion');
    check(await dashboard.evaluate(n=>n.getAnimations({subtree:true}).length===0),'toggle stops all motion');
    await click('motion');await page.emulateMedia({reducedMotion:'reduce'});await draws();
    check(await dashboard.evaluate(n=>n.getAnimations({subtree:true}).length===0),'reduced motion');
    check(await wires()===3 && await locator('[data-do=motion]').isDisabled(),'still connections');
    await page.emulateMedia({reducedMotion:'no-preference'});await draws();
  });
  await suite('Expanded wireframe',async check=>{
    const stage=locator('.ddd-stage'),before=await stage.boundingBox();
    const header=locator('.chat-initiative-debug.ddd > header');
    assert.ok(await header.isVisible(),'normal dashboard has its header');
    const controls=locator('.ddd-motion :is([data-camera],[data-pipe],[data-animation],[data-angle],[data-editor]):visible');
    const bubbles=locator('.ddd-bubble');
    const dimmed=()=>bubbles.evaluateAll(nodes=>nodes.length===4 && nodes.every(n=>Number(getComputedStyle(n).opacity)<1));
    await click('expand');await page.mouse.move(2,2);await draws();
    check(!await locator('.ddd-replay:visible,.ddd-strip > .ddd-row:visible,.ddd-info:visible,.ddd-events:visible').count(),'hide replay, strip heading, settings and sidebars');
    check(!await locator('.ddd-wave:visible,.ddd-tile span:visible').count() && await locator('.ddd-tile').evaluateAll(nodes=>
      nodes.every(n=>n.title && n.title===n.getAttribute('aria-label') && n.querySelector('.ddd-icon').getBoundingClientRect().width>0)),
      'icon-only buttons retain names and tooltips');
    check((await locator('.ddd-strip').boundingBox()).height<=44 && (await stage.boundingBox()).height>before.height,'reclaim space for wireframe');
    for(const [width,height] of [[1536,1024],[390,844],[320,568]]) {
      await page.setViewportSize({width,height});await settle(520);await draws();
      const view=await measure();
      assert.ok(await header.isHidden() && await locator('[data-do=expand]').isVisible() &&
        await dashboard.evaluate(el=>el.getBoundingClientRect().height>=innerHeight-1),
        'expanded ticker uses the full height and retains restore at '+width);
      assert.equal(await controls.count(),5,'camera, tracking, motion, view and Pose Studio at '+width);
      assert.equal(await locator('.ddd-metrics > :visible').count(),9,'status bar at '+width);
      check(view.overflow<=1 && view.height<=1 && !view.clipped && !view.overlap && view.joins===4 &&
        view.wires.length===3 && correct(view),'cards, controls and live icon connectors fit '+width+' '+JSON.stringify(view));
      assert.ok(await dimmed(),'subdued cards at '+width);
      if(width===320){
        // Wide system fonts used to push the camera row up over the lower cards.
        const style=await page.addStyleTag({content:'.ddd .ddd-camera-controls button {font-family:"DejaVu Sans",system-ui,sans-serif;letter-spacing:.4px}'});
        try {
          await draws();
          const wide=await measure();
          assert.ok(!wide.clipped && !wide.overlap && wide.overflow<=1 && wide.height<=1,'wide camera labels leave all cards visible');
          assert.ok(await locator('.ddd-camera-controls button:visible').evaluateAll(buttons=>
            buttons.length===2 && buttons[0].offsetTop===buttons[1].offsetTop &&
            buttons.every(b=>b.scrollWidth<=b.clientWidth+1 && b.scrollHeight<=b.clientHeight+1)),
          'the camera and tracking labels fit side by side');
        } finally {
          await style.evaluate(node=>node.remove());
        }
      }
      if(process.env.DDD_QA) await page.screenshot({path:process.env.DDD_QA+'/expanded-'+width+'.png'});
    }
    await page.setViewportSize({width:1536,height:1024});await draws();
    await bubbles.first().hover();
    check(await bubbles.first().evaluate(n=>getComputedStyle(n).opacity==='1'),'hover restores contrast');
    await page.mouse.move(2,2);
    await bubbles.first().focus();
    await page.keyboard.press('Shift+Tab');await page.keyboard.press('Tab');
    // Refresh without taking focus. This fixture sends a new assessment
    // on every poll, so keeping a stale card cannot pass the check.
    const focused=await bubbles.first().elementHandle();
    const previousKey=await focused.evaluate(n=>{
      const key=n.dataset.event;
      document.querySelector('[data-initiative-debug-refresh]').click();
      return key;
    });
    await page.waitForFunction(()=>!document.querySelector('[data-initiative-debug-refresh]').disabled);
    assert.ok(await focused.evaluate((n,key)=>n===document.activeElement &&
      n.dataset.event!==key && n.matches(':focus-visible') && getComputedStyle(n).opacity==='1',previousKey),
      'a live update must preserve keyboard focus and full contrast on the refreshed card');
    // Exercise the first frame as well as a settled card. A refresh can
    // insert a new bubble just before the keyboard reaches it.
    check(await bubbles.first().evaluate(n=>{
      if(!n.matches(':focus-visible')||getComputedStyle(n).opacity!=='1')return false;
      n.style.animationName='none';void n.offsetWidth;
      n.style.removeProperty('animation-name');
      const entry=n.getAnimations().find(a=>a.animationName==='ddd-enter');
      if(!entry)return getComputedStyle(n).opacity==='1';
      entry.pause();entry.currentTime=0;
      try{return getComputedStyle(n).opacity==='1';}finally{entry.finish();}
    }),'keyboard focus restores contrast, including the first frame');
    await click('expand');await settle(500);await draws();
    assert.ok(await header.isVisible() && await locator('[data-initiative-debug-copy]').isVisible(),'restore the header and its original actions');
    check(await locator('.ddd-replay').isVisible() && await locator('[data-do=motion]').isVisible() &&
      await locator('.ddd-tile span').first().isVisible() && await locator('.ddd-wave').first().isVisible(),'restore replay, names and waveforms');
    check(await controls.count()===5 && await bubbles.evaluateAll(nodes=>nodes.every(n=>getComputedStyle(n).opacity==='1')) &&
      await wires()===3 && correct(await measure()),'restore full contrast and waveform connections');
  });
  await suite('Active specialist slider',async check=>{
    names=['development'];phase='Review source changes';percent=42;
    await refresh();await centered('development');await settle(300);
    check(await locator('.ddd-rail').evaluate(n=>n.scrollLeft>100),'auto follow');
    check((await wireIds()).join()==='development','old energy removed');
    check(await title.innerText()===phase,'new objective');
    names=['development','brainstorm'];await refresh();await centered('brainstorm');
    check((await wireIds()).includes('brainstorm'),'newest distant source first');
    check(correct(await measure()),'skip offscreen lanes');
    await page.waitForFunction(()=>!!document.querySelector('[data-wire="energy-development"]'),null,{timeout:9500});
    check((await wireIds()).includes('development'),'rotate distant sources');
    await settle(300);
    await click('prev');await settle(550);await draws();
    check(await locator('.ddd-rail').evaluate(n=>n.scrollLeft>0 && n.scrollLeft<n.scrollWidth-n.clientWidth-1),'manual browsing');
    await click('follow');await centered('brainstorm');
    check(correct(await measure()),'resume following');
    const first=locator('.ddd-tile').first();
    await first.focus(); await page.keyboard.press('End'); await settle(650);
    check(await page.evaluate(()=>document.activeElement.dataset.id)==='ob1','keyboard end');
    await page.keyboard.press('Home');await settle(650);
    check(await page.evaluate(()=>document.activeElement.dataset.id)==='brainstorm','keyboard home');
    await click('follow');
  });
  await suite('Replay and live resume',async check=>{
    names=['tasks'];phase='Review scheduled tasks';percent=20;await refresh();
    await click('pause');
    check(await text('.ddd-status')==='Paused','paused');
    check(await dashboard.evaluate(n=>n.getAnimations({subtree:true}).length===0),'no energy while paused');
    names=['coding'];phase='Review canvas';percent=50;await refresh();
    check(await title.innerText()==='Review scheduled tasks','new snapshots do not move playback');
    check((await text('.ddd-objective')).includes('20%'),'progress paused');
    const before=reads.length;
    await click('live');
    check((await title.innerText())===phase && await text('.ddd-status')==='Live','latest restored');
    await click('back');check(await dashboard.evaluate(n=>n.hasAttribute('data-history')),'step back');
    await click('forward');check(await title.innerText()===phase,'step ahead');
    const range=locator('.ddd-timeline input');
    await range.press('Home');
    check(await range.evaluate(n=>n.value===n.min) && await text('.ddd-status')==='Paused','time scrub');
    await click('play');await draws();
    check(await text('.ddd-status')==='Replay','plays recorded events');
    await click('live');
    check(reads.length===before && !mutations.length,'replay triggers no work or network');
    if (process.env.DDD_QA) await page.screenshot({path:process.env.DDD_QA+'/playback.png'});
  });
  await suite('Every specialist and OB1 · normal and icon views',async check=>{
    await refresh();await page.setViewportSize({width:1440,height:900});
    const report=locator('.ddd-role'),dismiss=report.locator('[data-r=close]');
    for(const expanded of [false,true]){
      if(expanded)await click('expand');
      for(const [id,expected] of Object.entries({...labels,ob1:'OB1'})){
        const tile=locator('.ddd-tile[data-id="'+id+'"]');
        await tile.evaluate((t,icon)=>{
          const target=icon?t.querySelector('svg'):t;
          t.focus({preventScroll:true});target.dispatchEvent(new MouseEvent('click',{bubbles:true}));
        },expanded);
        check(await report.isVisible()&&await text('#ddd-role-title')===expected,'report '+id+' expanded='+expanded);
        if(id==='tasks'||id==='ob1'){
          for(let i=0;i<8;i++)await report.locator('[data-r=tab'+i+']').click();
          assert.doesNotMatch(await report.innerText(),/SECRET_|PRIVATE_BODY/);
          await report.locator('[data-r=tab4]').click();
          await report.getByText(/fbe876a5140c/).first().waitFor();
          await page.keyboard.press('Escape');
        }else await dismiss.click();
        await report.waitFor({state:'hidden'});
      }
      if(expanded)await click('expand');
    }
    await page.setViewportSize({width:390,height:844});await draws();await click('expand');
    await locator('.ddd-tile[data-id=tasks]').tap();
    for(let i=0;i<8;i++){
      await report.locator('[data-r=tab'+i+']').click();
      const fits=await report.evaluate(r=>r.scrollWidth<=innerWidth&&r.offsetHeight<=innerHeight&&r.querySelector('.dr-content').scrollWidth<=innerWidth);
      check(fits,'mobile tab '+i+' fits');
      if(process.env.DDD_QA&&[0,4,6].includes(i))await page.screenshot({path:process.env.DDD_QA+'/role-'+i+'.png'});
    }
    await dismiss.click();await click('expand');await page.setViewportSize({width:1536,height:1024});await draws();
    assert.doesNotMatch(await text('.ddd-list'),/Diagnostic snapshot/,'report reads cannot replace actual specialist events');
  },2*(Object.keys(labels).length+1)+8);
  await suite('Ticker, activity and reports',async check=>{
    await page.evaluate(()=>fetch('/api/phone-workspace-v1.php?action=state&token=SECRET_QUERY',{headers:{Authorization:'SECRET_HEADER'}}));
    await page.waitForFunction(()=>Array.from(document.querySelectorAll('.ddd-bubble strong')).some(n=>n.textContent==='Phone'));
    check((await text('.ddd-chats')).includes('HTTP 200'),'live request in bubble');
    check(!/SECRET_/.test(await text('.ddd-viz')),'transport metadata only');
    await locator('.ddd-bubble').filter({hasText:'Phone'}).first().click();
    check((await text('.ddd-inside')).includes('phone-workspace-v1.php'),'inspect one event');
    await page.keyboard.press('Escape');
    check(await dashboard.isVisible() && !await locator('.ddd-inspect').isVisible(),'escape scoped to detail');
    await locator('.ddd-filter select').selectOption('specialists');
    check((await text('.ddd-list')).includes('Coding'),'filter');
    await locator('.ddd-filter select').selectOption('');
    await click('log');
    check(await locator('.ddd-inside .ddd-event').count()>6,'extended history');
    await click('dismiss');
    await click('expand');check(!await locator('.ddd-info').isVisible(),'expand');
    await click('expand');
    await locator('.ddd-tile[data-id=coding]').click();
    check(await locator('.ddd-role[open]').count()===1&&await text('#ddd-role-title')==='Coding','full screen specialist diagnostics');
    await locator('[data-r="tab2"]').click();await locator('[data-r="older"]').click();
    await locator('.ddd-role').getByText(/workflow:70/).first().waitFor();
    assert.ok((await text('.dr-content')).includes('workflow:111')&&!(await text('.dr-content')).includes('PRIVATE_BODY'),'paged role history keeps earlier results and removes payloads');
    const [historyExport]=await Promise.all([page.waitForEvent('download'),locator('[data-r=export]').click()]);
    const roleFile=JSON.parse(await fs.readFile(await historyExport.path(),'utf8'));
    assert.equal(roleFile.role,'coding');
    assert.ok(roleFile.tasks.some(t=>t.run_id===70)&&roleFile.tasks.some(t=>t.run_id===111));
    assert.doesNotMatch(JSON.stringify(roleFile),/PRIVATE_BODY|SECRET_|Inspect coding/);
    await locator('[data-r="tab7"]').click();await locator('[data-r="classic"]').click();
    assert.ok((await text('#initiativeDebugDetailTitle'))==='Coding','classic specialist diagnostics');
    await locator('.ddd-return').click();await locator('[data-initiative-debug-copy]').click();
    const copied=await page.evaluate(()=>window.report);
    assert.match(copied,/4 reviewed · 1 posted · 2 waiting · 1 kept out of Chat/);
    assert.match(copied,/Run 411.*Posted · Saved to Chat/);
    assert.match(copied,/Latest OB1 decisions.*1 validated · 1 unvalidated · 0 without a receipt/);
    assert.match(copied,/Decision status · missing · compact contract · repair attempted · preserved holds 1/);
    assert.match(copied,/Subject 1 in this plan · hold.*Subject 2 in this plan · queued · Run 438/);
    assert.doesNotMatch(copied,/SECRET_TASK/);
    assert.match(copied,/Run 412.*Held · Waiting after a recent Chat post/);
    assert.match(copied,/Run 413.*Private · Your preference or earlier decision applies/);
    assert.match(copied,/Run 414.*Held · Waiting for current source evidence/);
    assert.doesNotMatch(copied,/Run 41[56]|Missions skipped · Invalid record/);
    assert.match(copied,/Missions skipped · Unavailable.*2/);
    assert.match(copied,/Database recovery.*Saved on attempt 2 using the same model response/);
    assert.match(copied,/Admin interval: 5 min · verified/);
    assert.match(copied,/Last worker pickup: dispatch 0s · work 2s · run 82 · assignment 83/);
    assert.match(copied,/Run 83: .*pickup 1s.*attempts 1.*elapsed 1s.*Chat message 77 posted/);
    assert.match(copied,/Run 82: OB1 · completed · receipt unverified/);
    assert.match(copied,/Run 84: Preparation · approved · waiting 5s/);
    assert.match(copied,/Last cron backup check: 20 seconds ago · 900 seconds between checks/);
    assert.match(copied,/Cloud timer: Running · signal 4 seconds ago/);
    assert.match(copied,/Last short pass source: Cloud timer/);
    assert.doesNotMatch(copied,/The host is checking less often/);
    assert.match(copied,/Last two completed short passes: 300 seconds apart · recent/);
    check(/Initiative Debug/.test(copied) && copied.includes('Specialists in this build') && !/SECRET_/.test(copied),'safe clipboard report');
    const [prior,next]=await page.evaluate(values=>values.map(value=>
      new Date(value).toLocaleString(undefined,{dateStyle:'medium',timeStyle:'long'})),[taskCheck.attempt_due,taskCheck.due]);
    assert.notEqual(prior,next);
    const timingRow=copied.split('\n').find(line=>line.includes('Deadline for that attempt '+prior));
    assert.ok(timingRow?.includes('Next inspection due '+next)&&timingRow.includes('Wait after becoming eligible 10s')
      &&timingRow.includes('Time between attempts 310s'),'report preserves both deadlines and both durations on the same review');
    assert.ok(copied.includes('327s oldest wait')&&copied.includes('Coverage Partial')
      &&copied.includes('Waiting for OB1')&&copied.includes('Record unavailable'),'role review timing and incomplete evidence survive copy');
    assert.match(copied,/fbe876a5140c · tasks · high · posted · accepted · accepted · unknown · Preparation executed · Result verified · Bell unread · Voice suppressed \(agent voice off\) · Main push opened, failed · Phone accepted/);
    assert.ok(copied.includes('Checked · Quiet')&&copied.includes('Review retry scheduled')&&!copied.includes('SECRET_PRIVATE_BENEFIT'));
    assert.ok(copied.includes('Time in queue 27s')&&copied.includes('Oldest dated source 940s')
      &&copied.includes('Replacements 1'),'the copied report distinguishes a new job from its older evidence');
    const [download]=await Promise.all([page.waitForEvent('download'),locator('[data-initiative-debug-download]').click()]);
    check((await fs.readFile(await download.path(),'utf8')).includes('Specialists in this build'),'download report');
  });
  await suite('Profile delivery',async check=>{
    const report=locator('.ddd-role');
    await page.setViewportSize({width:390,height:844});await draws();await click('expand');
    await locator('.ddd-tile[data-id=profile]').evaluate(t=>t.querySelector('svg').dispatchEvent(new MouseEvent('click',{bubbles:true})));
    await report.locator('nav [data-r=tab8]').click();
    await report.getByText('Chat message 454',{exact:false}).first().waitFor();
    const content=await report.innerText();
    check(content.includes('Owner phone 1 · App accepted for display'),'phone evidence');
    check(content.includes('Browser 1 · Provider accepted'),'separate browser evidence');
    check(content.includes('The queue write failed'),'queue error detail');
    check(content.includes('Main Feed alerts were off for this phone.'),'opt-out retained');
    check(!content.includes('SECRET_'),'no private data');
    check(await report.evaluate(r=>r.scrollWidth<=innerWidth&&r.offsetHeight<=innerHeight&&r.querySelector('.dr-content').scrollWidth<=innerWidth),'phone width');
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/profile-mobile.png'});
    await report.locator('input[type=search]').fill('454');
    const filtered=await report.innerText();
    check(filtered.includes('Chat message 454')&&!filtered.includes('queue write failed')
      &&!filtered.includes('Chat message 452'),'filter to Chat card despite matching timestamp');
    await report.locator('input[type=search]').fill('Chat message 452');
    assert.match(await report.innerText(),/The queue write failed/);
    await report.locator('input[type=search]').fill('45');
    assert.match(await report.innerText(),/No matching Profile events/);
    await report.locator('input[type=search]').fill('');
    const [download]=await Promise.all([page.waitForEvent('download'),report.locator('[data-r=export]').click()]);
    const saved=await fs.readFile(await download.path(),'utf8');
    check(JSON.parse(saved).profile.events.length===3&&!saved.includes('SECRET_'),'private export');
    await page.setViewportSize({width:1536,height:1024});await draws();
    await report.locator('[data-r=refresh]').click();
    await report.getByText('Chat message 454',{exact:false}).first().waitFor();
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/profile-desktop.png'});
    await report.locator('select').first().selectOption('tasks');
    check(!await report.locator('nav [data-r=tab8]').isVisible(),'delivery limited to Profile');
    check(!(await report.innerText()).includes('Chat message 454'),'old scope cleared');
    await report.locator('[data-r=close]').click();await click('expand');await draws();
  });

  await suite('Continuous activity',async check=>{
    const report=locator('.ddd-role'),dismiss=report.locator('[data-r=close]');
    const ids=await locator('.ddd-tile').evaluateAll(nodes=>nodes.map(n=>n.dataset.id));
    const handoffs=locator('.ddd-handoffs .ddd-handoff'),now=Math.floor(Date.now()/1000);
    const loop={
      status:'running',origin:'timer',presence:'away',at:now,began:now-65,cycles:7,
      labels:{compare:'Compare evidence',peer_input:'Another role requested a fresh check.',blocked:'Check source access'},
      roles:Object.fromEntries(ids.map(id=>[id,{action:id==='tasks'?'blocked':'compare',reason:'peer_input',coverage:'ready',
        at:now-1,next:now+10,cycles:6,changes:1,inspections:3,away_cycles:4,blocked:0,sent:1,received:2,secret:'SECRET_DATA'}])),
      exchanges:[
        {id:'a'.repeat(12),from:'gmail',to:'tasks',kind:'finding',reason:'peer_input',at:now-10,received:now-8,
          completed:now-5,outcome:'changed',count:2,run_id:431,purpose:'Check a deadline <img src=x>',body:'PRIVATE_BODY'},
        {id:'b'.repeat(12),from:'ob1',to:'research',kind:'request',reason:'queued_work',at:now-3,received:0,completed:0,outcome:'pending'},
        {id:'c'.repeat(12),from:'ob1',to:'unknown',kind:'review',at:now},
        {id:'d'.repeat(12),from:'ob1',to:'ob1',kind:'request',at:now}]
    };
    loop.management={at:now,partial:true,assignments:[{role:'tasks',at:now-3,run:242,assessment:133,
        attempts:2,start:now-80,status:'completed',output:'report',delivery:'pending',reason:'question_spacing',secret:'SECRET_BODY'}],
      actions:[{role:'tasks',peer:'gmail',action:'consult',at:now-4,status:'active'}]};
    adjustSnapshot=s=>({...s,loop,initiative:{...s.initiative,queue_review:{oldest_due_seconds:65,
      rows:[{run_id:243,specialist:'tasks',kind:'preparation',reason:'due',age_seconds:3200,due_seconds:65,attempts:0}]}}});
    await refresh();await draws();
    check(ids.length===29&&await handoffs.count()===2,'only known endpoints with evidence');
    check((await handoffs.last().innerText()).includes('Gmail → Tasks')&&await handoffs.first().innerText().then(v=>v.includes('OB1 → Research')),'newest directed handoffs');
    await handoffs.last().press('Enter');
    const trace=await report.innerText();
    check(trace.includes('2s after send')&&trace.includes('5s after send')&&trace.includes('431')&&trace.includes('Another role requested a fresh check.'),'handoff evidence and timing');
    check(trace.includes('<img src=x>')&&!await report.locator('img').count()&&!trace.includes('SECRET_')&&!trace.includes('PRIVATE_BODY'),'text only');
    const [download]=await Promise.all([page.waitForEvent('download'),report.locator('[data-r=export]').click()]);
    const saved=await fs.readFile(await download.path(),'utf8'),data=JSON.parse(saved).loop;
    check(!/SECRET_|PRIVATE_BODY|Check a deadline/.test(saved)&&data.exchanges.length===1&&Object.keys(data.roles).join()==='gmail','scoped numeric export');
    await dismiss.click();
    await click('loops');
    check(await report.locator('[data-r=loop-role]').count()===29&&(await report.innerText()).includes('No recent Chat presence'),'team view');
    const work=await report.innerText();
    check(['OB1 follow-through','Run 242','Run 133','Run 243','Incomplete evidence','Question spacing'].every(x=>work.includes(x)),'assignment, hold and queue timing');
    await report.locator('[data-r=loop-role][data-role=tasks]').click();
    check((await report.innerText()).includes('Check source access')&&!(await report.innerText()).includes('OB1 → Research'),'role filter and blocker');
    await dismiss.click();
    const [txt]=await Promise.all([page.waitForEvent('download'),locator('[data-initiative-debug-download]').click()]);
    const exported=await fs.readFile(await txt.path(),'utf8');
    check(exported.includes('away_cycles=4')&&exported.includes('from=gmail to=tasks')&&!exported.includes('Check a deadline'),'redacted DDD text');
    await page.setViewportSize({width:390,height:844});await draws();await click('expand');
    await handoffs.first().click();
    check((await report.innerText()).includes('No receipt recorded')&&await report.evaluate(r=>r.scrollWidth<=innerWidth&&r.querySelector('.dr-content').scrollWidth<=innerWidth),'mobile expanded view and pending receipt');
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/loop-mobile.png'});
    await dismiss.click();await click('expand');await page.setViewportSize({width:1536,height:1024});await draws();
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/loop-live.png'});
    fault=503;await refresh();await draws();
    check(await handoffs.count()===2&&await text('.ddd-status')==='Read failed'&&
      (await text('.ddd-connections')).includes('Stale'),'transient failure preserves labeled historical connections');
    await click('loops');
    check((await report.innerText()).includes('Historical reading'),'stale loop stays readable');
    await dismiss.click();
    const [last]=await Promise.all([page.waitForEvent('download'),locator('[data-initiative-debug-download]').click()]);
    const prior=await fs.readFile(await last.path(),'utf8');
    check(prior.includes('status=stale')&&prior.includes('assessment=133')&&prior.includes('run=243')&&!prior.includes('SECRET_'),'stale export preserves scope and exact evidence');
    fault=0;
    // Restore the handoff-only sample before checking every directed edge.
    delete loop.management;
    adjustSnapshot=s=>({...s,loop});
    await refresh();await draws();
    await click('pause');loop.exchanges=[];await refresh();
    check(await handoffs.count()===2,'paused records retained');
    await click('live');await draws();
    check(await handoffs.count()===0,'no inferred handoffs from worker activity');
    loop.exchanges=ids.map((from,i)=>({from,to:ids[(i+1)%ids.length],id:(i+1).toString(16).padStart(12,'0'),
      at:now-i,received:now,completed:now,count:3,outcome:ids[(i+1)%ids.length]==='ob1'?'coordinate':'unchanged',kind:'report',reason:'new_report'}));
    await refresh();await click('loops');
    check(await report.locator('.dr-content .dr-card').count()===31,'29 directed handoffs and two worker cards');
    check((await report.innerText()).includes('Local rule · Coordinate')&&(await report.innerText()).includes('Latest OB1 model receipt'),'local routing and model receipts are distinct');
    const roleSelect=report.locator('select').first();
    for(const id of ids){
      await roleSelect.selectOption(id);
      assert.equal(await report.locator('.dr-content .dr-card').count(),id==='ob1'?31:4,id);
      assert.equal(await report.locator('.dr-metrics').count(),1,id);
    }
    check(await report.locator('[data-r=tab9]').getAttribute('aria-pressed')==='true','activity retained through 29 role changes');
    await dismiss.click();await click('pause');
    delete loop.roles.gmail;await refresh();
    check(await handoffs.count()===0,'no prior links after removing a role');
    await click('live');await click('loops');
    check(!(await report.locator('.dr-content').innerText()).includes('Gmail'),'routes redacted when role access ends');
    await dismiss.click();
    loop.status='late';loop.fault='db_error';await refresh();await click('loops');
    check((await report.innerText()).includes('Db error')&&await report.locator('.dr-card.dr-alert').count()===1,'stale worker');
    await dismiss.click();
    loop.status='off';await refresh();
    check((await handoffs.count())===0,'inactive worker hides historical links');
    adjustSnapshot=s=>s;await refresh();
    check(!await locator('.ddd-connections').isVisible(),'unavailable evidence cleared');
  },23);

  await suite('Expiry, fallback and scope',async check=>{
    names=['research'];percent=null;phase='Search <img src=x onerror=alert(1)>';expiry=1700;
    await refresh();await countWires(1);
    check(await title.innerText()===phase && await title.locator('img').count()===0,'safe objective text');
    check(await locator('.ddd-objective progress').evaluate(node=>!node.hasAttribute('value')),'unknown progress never fabricated');
    await countWires(0);
    check(await active()===0,'expire a verified lease without polling');
    expiry=45000;phase='Read specialist findings';await refresh();await countWires(1);
    fault=503;await refresh();await countWires(0);
    check(await text('.ddd-status')==='Read failed' && await active()===0,'failed snapshot');
    const notice=()=>text('[data-initiative-debug-read]');
    assert.match(await notice(),/Last full snapshot .*OB1 check · Run 13268 · unverified/);
    assert.match(await notice(),/Chat wake queued · Server worker fresh · Minute worker never seen/);
    assert.match(await notice(),/Run 13846 · Brainstorm · approved · attempts 1 · lease expired, retry scheduled/);
    assert.match(await notice(),/Run 13841 · GitHub · completed · receipt unverified/);
    assert.doesNotMatch(await notice(),/PRIVATE_GOAL|delivery private/);
    assert.equal(reads.at(-1).searchParams.get('scope'),'assessment');
    assert.equal(reads.at(-1).searchParams.get('conversation_id'),'59');
    fault=0;wrong=true;phase='Wrong conversation';await refresh();
    assert.doesNotMatch(await notice(),/Run 13268/);
    check(!((await text('.ddd-viz')).includes(phase)) && await wires()===0,'reject different conversation');
    wrong=false;phase='Recovered';await refresh();await countWires(1);
    assert.equal(await notice(),'');
    check(await title.innerText()==='Recovered','recovery');
    const beforeHidden=reads.length;
    const visibility=hidden=>page.evaluate(value=>{
      Object.defineProperty(document,'hidden',{configurable:true,value});
      document.dispatchEvent(new Event('visibilitychange'));
    },hidden);
    phase='Updated in another tab';
    await visibility(true);
    assert.ok(await dashboard.count()===1,'switching tabs keeps the diagnostic dialog open');
    await page.waitForFunction(()=>document.querySelector('.ddd-objective')?.innerText.includes('Updated in another tab'),null,{timeout:18500});
    assert.ok(reads.length===beforeHidden+1,'fresh data arrives during the hidden tab interval');
    await visibility(false);
    assert.ok(await title.innerText()===phase&&reads.length===beforeHidden+1,'return preserves the view without a duplicate request');
    await page.evaluate(()=>{delete document.hidden;});
    await page.evaluate(()=>window.dispatchEvent(new Event('stonefellow:chat-context-changing')));
    check(await dashboard.count()===0,'teardown on conversation switch');
    await open();await dashboard.waitFor();await countWires(1);
    await page.evaluate(()=>window.dispatchEvent(new CustomEvent('vp3:participant-task-context',{detail:{participant_id:7}})));
    check(await dashboard.count()===0,'participant boundary');
    await page.reload();await open();await dashboard.waitFor();fault=403;await refresh();
    check(await dashboard.count()===0,'loss of access closes DDD');
    fault=0;failAsset='ddd-live';await page.reload();await open();
    await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-copy-status]')?.textContent.includes('unavailable'));
    check(await locator('[data-initiative-debug-connection]').isVisible() && await dashboard.count()===0,'original report fallback');
    assert.ok(await locator('.vp3-ddd-compact').isVisible(),'compact view works without module');
    failAsset=false;
    await locator('.vp3-ddd-compact button').click();
    await dashboard.waitFor();
    assert.ok(!await locator('.vp3-ddd-compact').isVisible(),'retry restores dashboard without closing or reloading');
    failAsset='chat-ddd-live-v1.css';await page.reload();await open();
    await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-report]')?.textContent.includes('stylesheet unavailable'));
    assert.ok(await locator('.vp3-ddd-compact button').isVisible(),'stylesheet failure leaves controls and retry');
    failAsset='chat-ddd-icons-v1.js';await page.reload();await open();await dashboard.waitFor();
    assert.ok(await dashboard.isVisible(),'icons cannot block the dashboard');
    failAsset=false;
  });
  // Native touch injection uses a Chromium DevTools session.
  if (!useWebkit) await suite('Touch and connectivity',async check=>{
    failAsset='ddd-agent-v1.webp';
    await page.reload();await open();
    await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-report]')?.textContent.includes('portrait unavailable'));
    check(await dashboard.isVisible() && await locator('.ddd-avatar.ddd-no-portrait').isVisible(),'missing portrait preserves dashboard');
    failAsset=false;names=['tasks'];phase='Review tasks';percent=0;
    await page.setViewportSize({width:390,height:844});await page.reload();await open();await dashboard.waitFor();await centered('tasks');await settle(400);
    check(await text('.ddd-objective span')==='0%','real zero progress');
    const rail=locator('.ddd-rail');
    const initial=await rail.evaluate(n=>n.scrollLeft);
    const bounds=await rail.boundingBox();
    const touch=await page.context().newCDPSession(page);
    const swipe=(type,x)=>touch.send('Input.dispatchTouchEvent',{type,touchPoints:x?[{x,y:bounds.y+bounds.height/2}]:[]});
    // A snapped swipe may move Tasks from the second slot to the first.
    // Move it fully past the viewport before checking for detached paths.
    const tasks=locator('.ddd-tile[data-id="tasks"]');
    const offscreen=()=>tasks.evaluate(tile=>tile.getBoundingClientRect().right<=tile.closest('.ddd-rail').getBoundingClientRect().left+1);
    for (let attempt=0;attempt<3 && !await offscreen();attempt++) {
      await swipe('touchStart',340);
      for (let i=1;i<=12;i++) {await swipe('touchMove',340-i*24);await settle(18);}
      await settle(100);await swipe('touchEnd');await settle(500);
    }
    check(await rail.evaluate(n=>n.scrollLeft)>initial+150,'touch swipe');
    check(await dashboard.isVisible() && !await locator('.initiative-debug-content').isVisible(),'swipe does not open a card');
    check(await offscreen() && await wires()===0,'no offscreen energy');
    await locator('[data-do=follow]').tap();await centered('tasks');await settle(350);
    check(correct(await measure()) && await wires()===1,'tap recenters on active specialist');
    await page.context().setOffline(true);await countWires(0);
    check(await text('.ddd-status')==='Offline','offline state');
    await page.context().setOffline(false);await countWires(1);
    check(await text('.ddd-status')==='Live','fresh read on reconnect');
    await page.setViewportSize({width:844,height:390});await settle(550);
    const rotated=await measure();
    check(rotated.overflow===0 && rotated.wires.length===1 && correct(rotated),'rotation');
    await locator('[data-initiative-debug-close]').tap();
    check(await dashboard.count()===0 && await page.evaluate(()=>document.activeElement.id==='chatAgentBriefButton'),'close restores focus');
    await touch.detach();
  });
  fault=0;failAsset=false;
  await suite('Delivery evidence and worker status',async check=>{
    names=[];
    let confirmed=false, worker='stale', sameRun=true;
    adjustSnapshot=s=>{
      const at=new Date(Date.now()-120000).toISOString();
      Object.assign(s.initiative,{state:'waiting',runner_state:worker,runner_last_success_at:at});
      s.engagement.post_checked=true;
      s.engagement.last_post={at,message_id:77,proof:'saved_message'};
      s.engagement.recent_posts=confirmed ?
        [{at,message_id:77,specialist:'tasks',run_id:213,delivery:'posted',proof:'receipt'}] : [];
      if (confirmed) {
        s.engagement.specialist_jobs.gmail={phase:'presenting',state:'queued',action:'Prepare Gmail update',run_id:214,at};
        s.engagement.specialist_handoffs={gmail:{state:'queued',reason:'assignment_queued',run_id:sameRun?214:212}};
      }
      return s;
    };
    await page.setViewportSize({width:1366,height:768});
    await page.reload();await open();await dashboard.waitFor();
    await locator('.ddd-status').filter({hasText:'Live'}).waitFor();
    const delivery=()=>locator('.ddd-runtime .ddd-state').nth(1).innerText();
    check((await delivery()).includes('Unverified'),'saved row without a confirmed post');
    check(!/Message (77|posted|rendered)/.test(await text('.ddd-viz')),'no synthetic delivery or render');
    await locator('[data-initiative-debug-copy]').click();
    check((await page.evaluate(()=>window.report)).includes('Latest verified Chat text: None verified'),'report agrees');
    check((await text('.ddd-metrics')).includes('Worker stale'),'late check-in is visible while connected');
    confirmed=true;await refresh();
    check((await delivery()).includes('Queued'),'current handoff remains queued');
    check((await text('.ddd-chats')).includes('Tasks & Lists'),'earlier receipt identifies its own specialist');
    sameRun=false;worker='failed';await refresh();
    check((await delivery()).includes('Last post') && (await delivery()).includes('Verified'),'different run stays separate');
    check((await text('.ddd-metrics')).includes('Worker failed'),'failed worker');
    worker='fresh';await refresh();
    check((await text('.ddd-metrics')).includes('Uptime'),'worker warning clears on recovery');
    check(!mutations.length,'inspection starts no work');
  });
  let runId=83, outcome='running', mismatch=false;
  const meter=locator('.ddd-meter'), progress=locator('.ddd-progress progress');
  const amount=()=>progress.getAttribute('value');
  const moving=()=>meter.evaluate(n=>n.getAnimations({subtree:true}).some(a=>a.animationName==='ddd-progress-sweep'));
  const filled=async pct=>{
    await page.waitForFunction(pct=>{
      const track=document.querySelector('.ddd-meter'), width=track.getBoundingClientRect().width;
      return width>0 && Math.abs(track.querySelector('.ddd-fill').getBoundingClientRect().width-width*pct/100)<1;
    },pct);
    return await amount()===String(pct) && await text('.ddd-progress span')===pct+'%';
  };
  await suite('Live OB1 progress',async check=>{
    names=['ob1'];phase='Review current specialist findings';percent=0;
    adjustSnapshot=s=>{
      const h=s.initiative, task=s.engagement.specialist_jobs.ob1;
      Object.assign(h.active_jobs[0],{id:'workflow:'+runId,phase:'reviewing',kind:'assessment'});
      Object.assign(task,{run_id:runId+(mismatch?1:0),phase:'reviewing'});
      h.latest_assessment_run={run_id:task.run_id,status:outcome,at:s.observed_at};
      if (outcome!=='running') {
        h.active_jobs=[];h.state='waiting';task.state=outcome;
        if (outcome==='completed') {
          h.last_assessment={run_id:task.run_id,at:s.observed_at,outcome:'idle'};
        } else if (outcome==='changed') {
          Object.assign(h.latest_assessment_run,{status:'failed',reason_code:'assessment_sources_changed'});
          Object.assign(task,{phase:'coordinating',state:'waiting',action:'Recheck changed inputs before coordinating'});
        } else {
          h.state='failed';h.reason='model_unavailable';
          h.failure_detail={run_id:task.run_id,model_diagnostic:'provider_authentication',model_http_status:401};
        }
      }
      return s;
    };
    await page.setViewportSize({width:1536,height:864});await page.reload();await open();await centered('ob1');
    check(await title.innerText()===phase && await filled(0) && await moving(),'a true zero has a moving activity indicator');
    percent=null;await refresh();
    check(await amount()===null && await moving() && !(await text('.ddd-progress')).includes('%'),'unknown progress has no numeric claim');
    percent=20;await refresh();
    check(await filled(20) && await moving(),'first real checkpoint');
    const shift=await meter.locator('.ddd-shine').evaluate(async n=>{
      const left=()=>n.getBoundingClientRect().left;
      const first=left();await new Promise(done=>setTimeout(done,220));return Math.abs(first-left());
    });
    check(shift>1 && await amount()==='20','the highlight moves while the reported value stays fixed');
    percent=40;await refresh();
    check(await filled(40) && await meter.evaluate(n=>n.hasAttribute('data-advance')),'advance within the same run');
    percent=60;await refresh();await locator('[data-initiative-debug-copy]').click();
    check(await filled(60) && /Stage progress: 60%/.test(await page.evaluate(()=>window.report)),'report and progress agree');
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/ob1.png'});
    await click('pause');percent=80;await refresh();
    check(await filled(60) && !await moving(),'pause freezes both checkpoint and motion');
    await click('live');
    check(await filled(80) && await moving(),'resume restores the latest observation');
    outcome='completed';await refresh();
    check(await filled(100) && await text('.ddd-objective em')==='Last completed' && !await moving() && !await wires(),
      'only the completed matching run gets the full bar');
    await refresh();
    check(!await meter.isVisible(),'completion leaves the current objective at the next observation');
  });
  await suite('Progress boundaries and mobile',async check=>{
    outcome='running';runId++;percent=20;
    await page.setViewportSize({width:390,height:844});await refresh();await centered('ob1');
    check(await filled(20) && await moving() && (await measure()).overflow===0,'phone meter visible and animated');
    await locator('[data-initiative-debug-copy]').click();
    await click('motion');
    check(await filled(20) && !await moving(),'manual motion preference');
    await click('motion');await page.emulateMedia({reducedMotion:'reduce'});percent=60;await refresh();
    check(await filled(60) && !await moving(),'reduced motion still advances');
    await page.emulateMedia({reducedMotion:'no-preference'});await draws();
    runId++;percent=20;await refresh();
    check(await filled(20) && await moving(),'new run starts at its own value');
    mismatch=true;percent=80;await refresh();
    check(await amount()===null,'another run cannot supply the value');
    mismatch=false;await refresh();outcome='changed';await refresh();
    check(!await meter.isVisible() && !await moving() && (await text('.ddd-objective small')).includes('Inputs changed'),
      'withdrawn review waits without a live progress bar');
    outcome='running';runId++;percent=60;await refresh();outcome='failed';await refresh();
    check(!await meter.isVisible() && !await moving() && !await wires(),'a failed provider request never reaches 100');
    outcome='running';runId++;percent=40;await refresh();fault=503;await refresh();
    check(!await meter.isVisible() && !await moving(),'read failure removes active progress');
    fault=0;await refresh();mismatch=true;outcome='completed';await refresh();
    check(!await meter.isVisible(),'completion of a different run is ignored');
    check(!mutations.length,'progress needs no extra work requests');
  });
  await suite('Assessment status and evidence',async check=>{
    let reason='assessment_sources_changed', auth=false;
    adjustSnapshot=s=>{
      const h=s.initiative, e=s.engagement, at=s.observed_at;
      h.active_jobs=[];h.state='waiting';
      h.last_assessment={at:new Date(Date.now()-3600000).toISOString(),run_id:40,outcome:'idle'};
      h.latest_assessment_run={run_id:48,at,status:'failed',reason_code:reason};
      h.failure_detail={run_id:49,stage:'Private preparation',status:'failed',model_diagnostic:'provider_authentication',model_http_status:401};
      e.workflow_failures=[{...h.failure_detail,specialist:'brainstorm'},
        ...[48,47,45,42].map(run_id=>({run_id,specialist:'ob1',stage:'Assessment',status:'failed',reason_code:run_id===48?reason:'assessment_sources_changed',
          ...(auth && run_id===48?{model_diagnostic:'provider_authentication',model_provider:'anthropic',
            key_source:'installation',at,model_http_status:401}:{})}))];
      if(auth){
        h.failure_detail=e.workflow_failures[1];
        e.provider_proof={selected_route:'pending',status:'blocked',window_seconds:2700,
          cloud_policy:{mode:'configured',primary:'openai',fallback:'anthropic'},
          account_cloud_history:{conversation:{provider:'openai',at:Math.floor(Date.now()/1000),result:'success',switched:true}}};
      }
      e.specialist_jobs={ob1:{run_id:48,at,action:'Recheck changed inputs before coordinating',phase:'coordinating',state:'waiting'}};
      if (reason==='ok') {
        h.latest_assessment_run={run_id:50,status:'completed',at};
        h.last_assessment={run_id:50,outcome:'idle',at};e.specialist_jobs={};
      }
      return s;
    };
    const row=locator('.ddd-runtime [data-do=assessment]');
    await page.setViewportSize({width:1024,height:768});await refresh();
    check(await row.getAttribute('data-tone')==='waiting' && (await row.innerText()).includes('Inputs changed'),'superseded assessment');
    check((await measure()).runtimeFits,'sidebar fits with reason');
    await row.focus();await page.keyboard.press('Enter');
    check((await text('#ddd-inspect-title')).includes('Run 48'),'keyboard opens the selected assessment');
    check((await text('.ddd-inside')).includes('4 recent reviews') && (await text('.ddd-inside')).includes('Run 40'),'prior verified result and exact failure count');
    const explanation=await text('.ddd-inside');
    check(explanation.includes('Assessment failed') && explanation.includes('No retry is scheduled') &&
      !/401|Run 49|rejected/.test(explanation),'failed run ended without a retry or a cause borrowed from Brainstorm');
    await page.keyboard.press('Escape');
    reason='model_unavailable';await refresh();
    check((await row.innerText()).includes('Failed'),'model failure with no matching authentication evidence');
    auth=true;await refresh();
    check((await row.innerText()).includes('Key rejected') && await row.getAttribute('data-tone')==='bad','confirmed authentication failure');
    assert.match(await row.innerText(),/Last review/);
    await row.click();
    check((await text('.ddd-inside')).includes('HTTP 401'),'provider status on the correct run');
    const rejection=await text('.ddd-inside');
    assert.match(rejection,/Anthropic rejected the credential for this assessment/);
    assert.match(rejection,/primary OpenAI · fallback Anthropic/);
    assert.match(rejection,/Last automatic Chat cloud attempt on this account/);
    assert.doesNotMatch(rejection,/Later response · same provider and key source|Recovery verified/);
    await click('dismiss');
    await locator('[data-initiative-debug-copy]').click();
    const history=await page.evaluate(()=>window.report);
    assert.match(history,/Last failed run · recorded credential rejection/);
    assert.match(history,/Route check pending/);
    assert.doesNotMatch(history,/Current failure|Cloud verification blocked/);
    reason='ok';await refresh();
    check((await row.innerText()).includes('Completed') && await row.getAttribute('data-tone')==='good','later assessment supersedes failure');
    await page.setViewportSize({width:390,height:844});reason='assessment_sources_changed';auth=false;await refresh();
    await row.tap();
    check((await text('.ddd-inside')).includes('Source records changed') && mutations.length===0,'phone opens details without dispatching work');
  });
  const epoch=Date.now()-600000;
  const when=n=>new Date(epoch+n*1000).toISOString();
  const changed={run_id:202,action_id:502,at:when(20),specialist:'ob1',stage:'Assessment',status:'failed',
    reason_code:'assessment_sources_changed',change_kind:'revised',changed_source:'calendar',change_checkpoint:'before_save',evidence:'receipt'};
  const denied={run_id:204,action_id:504,at:when(40),specialist:'brainstorm',stage:'Private preparation',status:'failed',
    reason_code:'model_unavailable',model_diagnostic:'provider_authentication',model_http_status:401,model_provider:'openai',
    step:'brainstorm.explore',key_source:'account',attempt:1,max_attempts:3,evidence:'receipt'};
  let proof=[],reasonRows=[denied,changed], outcomeRun={run_id:202,status:'failed',at:changed.at,reason_code:changed.reason_code};
  let plan={run_id:202,mode:'fresh_review',conflicts:1,eligible_at:when(50)};
  let workerState='stale', lastSweep=when(-100), lastAttempt=when(-100), completedReview=null;
  adjustSnapshot=s=>{
    const h=s.initiative;
    Object.assign(h,{state:'waiting',active_jobs:[],failure_detail:reasonRows[0],
      latest_assessment_run:{...outcomeRun,recovery:plan},last_assessment:completedReview||{run_id:150,at:when(-30),outcome:'idle'},
      verified_work:proof,runner_state:workerState,runner_last_attempt_at:lastAttempt,runner_last_success_at:lastSweep,
      foreground_last_tick_at:when(60)});
    Object.assign(s.engagement,{specialist_jobs:{},specialist_assignments:{},workflow_failures:reasonRows});
    return s;
  };
  const detailText=()=>text('.ddd-inside');
  const dismiss=()=>click('dismiss');
  const panelRow=locator('.ddd-runtime [data-do=assessment]');
  const issue=async id=>{
    await click('recovery');
    const button=locator('.ddd-inside [data-event="failure:'+id+'"]');
    if(!await button.isVisible())await locator('.ddd-recovered summary').click();
    await button.click();
  };
  const settings=locator('.ddd-inside .ddd-settings');
  const report=async()=>{await locator('[data-initiative-debug-copy]').click();return page.evaluate(()=>window.report);};
  const shot=async name=>{if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/'+name+'.png'});};
  const fitsDialog=()=>locator('.ddd-inspect').evaluate(n=>n.getBoundingClientRect().right<=innerWidth&&n.scrollWidth<=n.clientWidth+1);
  await page.setViewportSize({width:1366,height:860});await page.reload();await open();await panelRow.waitFor();
  const normalRows=reasonRows;
  reasonRows=[
    {run_id:205,at:when(21),specialist:'research',stage:'Research',status:'failed',
      reason_code:'public_search_unavailable',search_failure:'provider_refused'},
    {run_id:206,at:when(22),specialist:'brainstorm',stage:'Execution',phase:'Checking Chat access',status:'failed',
      reason_code:'storage_contention',storage_diagnostic:{stage:'binding',code:'storage_contention',
        reference:'abcdef123456',database_code:1205,sqlstate:'HY000',message:'SECRET_SQL'}},
    {run_id:207,at:when(23),specialist:'ob1',stage:'Assessment',status:'failed',
      reason_code:'assessment_unverified',assessment_error:'invalid_json'}
  ];
  await refresh();await issue(205);
  assert.match(await detailText(),/Provider declined automated search/);
  await dismiss();await issue(206);
  assert.match(await detailText(),/HY000/);assert.match(await detailText(),/abcdef123456/);
  assert.doesNotMatch(await detailText(),/SECRET_SQL/);
  await dismiss();await issue(207);
  assert.match(await detailText(),/invalid_json/);assert.match(await detailText(),/No retry scheduled/);
  await dismiss();
  const safeReport=await report();
  assert.match(safeReport,/abcdef123456/);assert.doesNotMatch(safeReport,/SECRET_SQL/);
  reasonRows=normalRows;await refresh();
  console.log('PASS failure causes, retry status and scoped database diagnostics');
  await suite('Credential health',async check=>{
    await issue(204);
    check((await detailText()).includes('OpenAI'),'specific provider');
    check((await detailText()).includes('My API keys'),'account funding');
    check((await detailText()).includes('HTTP 401'),'provider rejection');
    check((await settings.getAttribute('href'))===origin+'/settings-ai-providers.php','opens account settings');
    check((await settings.getAttribute('rel')).includes('noopener'),'settings tab isolated');
    await shot('key');await dismiss();
    reasonRows=[{...denied,key_source:'installation',model_provider:'anthropic'},changed];await refresh();await issue(204);
    check((await detailText()).includes('Anthropic'),'fallback provider');
    check((await detailText()).includes('VP3 installation'),'installation funding');
    check(await settings.getAttribute('href')===origin+'/admin/ai.php','admin settings');
    await dismiss();reasonRows=[{...denied,key_source:'unsupported',model_provider:'PRIVATE_PROVIDER'},changed];await refresh();await issue(204);
    check(!await settings.count()&&!(await detailText()).includes('PRIVATE_PROVIDER'),'unknown credential never guessed');
    check(!(await detailText()).includes('expired'),'rejection does not imply expiration');
    await dismiss();reasonRows=[denied,changed];await refresh();
  });
  await suite('Assessment diagnostics',async check=>{
    await panelRow.click();
    check((await detailText()).includes('Calendar'),'source is attributed');
    check((await detailText()).includes('Before saving'),'checkpoint');
    check((await detailText()).includes('Updated'),'change kind');
    check(!(await detailText()).includes('OpenAI'),'separate auth issue');
    check(await fitsDialog(),'assessment fits');
    await shot('assessment');await dismiss();
    const copy=await report();
    check(copy.includes('Changed source: Calendar'),'source exported');
    check(copy.includes('Detected: Before saving'),'checkpoint exported');
    check(copy.includes('Key source: My API keys'),'account funding exported');
    reasonRows=[denied,{...changed,changed_source:'PRIVATE_SOURCE',change_checkpoint:'SECRET_STEP'}];await refresh();await panelRow.click();
    check(!/PRIVATE_SOURCE|SECRET_STEP/.test(await detailText()),'unknown source and phase suppressed');
    await dismiss();
    check(!/PRIVATE_SOURCE|SECRET_STEP/.test(await report()),'copy uses same vocabulary');
    reasonRows=[denied,changed];await refresh();
  });
  await suite('Assessment recovery',async check=>{
    await panelRow.click();
    check((await detailText()).includes('Fresh review eligible'),'eligibility on the affected run');
    check((await detailText()).includes('No retry is scheduled for this run'),'old request is terminal');
    await dismiss();
    check((await report()).includes('Fresh review eligible'),'report includes fresh review');
    plan={...plan,mode:'normal',conflicts:3,eligible_at:when(320)};await refresh();await issue(202);
    check((await detailText()).includes('Normal review eligible'),'normal cadence after cap');
    check((await detailText()).includes('Two accelerated checks used'),'review cap described');
    await dismiss();plan={...plan,run_id:900};await refresh();await panelRow.click();
    check(!(await detailText()).includes('eligible'),'mismatched eligibility hidden');
    await dismiss();plan=null;await refresh();
    check(!(await report()).includes('Fresh review eligible'),'legacy case');
    check(!await meter.isVisible(),'waiting for new job has no progress');
    check(!await wires(),'withdrawn run is disconnected');
    check(!mutations.length,'viewing recovery never requeues');
  });
  await suite('Background worker health',async check=>{
    const button=locator('[data-do=worker]');
    check((await button.innerText()).includes('Worker stale'),'overdue sweep');
    await button.focus();await page.keyboard.press('Enter');
    check((await detailText()).includes('Last attempt'),'attempt time');
    check((await detailText()).includes('Last success'),'verified sweep time');
    check((await detailText()).includes('Open Chat check'),'foreground shown separately');
    await dismiss();workerState='failed';lastAttempt=when(90);await refresh();
    check((await button.innerText()).includes('Worker failed'),'failure');
    workerState='fresh';await refresh();await click('worker');
    check(!(await text('#ddd-inspect-title')).includes('recovered'),'unchanged sweep cannot recover');
    await dismiss();lastSweep=lastAttempt=when(95);await refresh();await click('worker');
    check((await text('#ddd-inspect-title')).includes('Worker recovered'),'new sweep verifies recovery');
    await dismiss();workerState='never_seen';lastSweep=lastAttempt='';await refresh();await click('worker');
    check((await detailText()).includes('No verified sweep'),'never seen');
    await dismiss();workerState='unknown';await refresh();await click('worker');
    check((await text('#ddd-inspect-title')).includes('unverified'),'no false success');
    await dismiss();
    check(!mutations.length,'worker inspection read only');
  });
  await suite('Interactive error diagnostics',async check=>{
    workerState='stale';lastSweep=lastAttempt=when(-150);await refresh();await click('recovery');
    check((await text('#ddd-inspect-title')).includes('Failures and recovery'),'dedicated inspector');
    check(await locator('.ddd-inside .ddd-issue').count()===3,'one worker and two distinct runs');
    check(await fitsDialog(),'desktop fits');
    await shot('recovery');await locator('.ddd-inside [data-event="failure:204"]').click();
    check((await text('#ddd-inspect-title')).includes('Brainstorm · Run 204'),'exact job opens');
    check((await detailText()).includes('504'),'exact action');
    check((await detailText()).includes('1 of 3'),'recorded attempt');
    check((await detailText()).includes('This AI request stopped'),'impact');
    check((await detailText()).includes('Check the key'),'remediation');
    await dismiss();await page.setViewportSize({width:320,height:740});await click('recovery');
    check(await fitsDialog(),'small screen list fits');
    await locator('.ddd-inside [data-event="failure:202"]').tap();
    check((await text('#ddd-inspect-title')).includes('OB1') && await fitsDialog(),'touch opens exact run');
    await shot('phone');await dismiss();
  });
  await suite('Recovery verification',async check=>{
    const verified=async id=>{await issue(id);const value=await detailText();await dismiss();return value;};
    const ok={run_id:207,at:when(67),specialist:'brainstorm',step:denied.step,model_provider:'openai',key_source:'account',kind:'preparation'};
    proof=[{...ok,at:when(38)}];await refresh();
    check(!(await verified(204)).includes('Later response · same provider and key source'),'old receipt ignored');
    proof=[{...ok,key_source:'installation'}];await refresh();
    check(!(await verified(204)).includes('Later response · same provider and key source'),'different funding ignored');
    proof=[{...ok,model_provider:'anthropic'}];await refresh();
    check(!(await verified(204)).includes('Later response · same provider and key source'),'different provider ignored');
    proof=[{...ok,run_id:204}];await refresh();
    check(!(await verified(204)).includes('Later response · same provider and key source'),'same failed run ignored');
    proof=[ok];await refresh();
    check((await verified(204)).includes('Later response · same provider and key source'),'matched provider and key source');
    check((await report()).includes('Later response · same provider and key source: Run 207'),'proof in export');
    check(!(await verified(202)).includes('Recovery verified'),'provider cannot clear stale assessment');
    const unrelated=await verified(204);
    assert.match(unrelated,/Later activity/);assert.doesNotMatch(unrelated,/Recovery verified/);
    assert.match(unrelated,/Run 207 later succeeded with the same provider/);
    assert.doesNotMatch(unrelated,/Check the key/);
    proof=[{...ok,replaces_run_id:204,model_provider:'anthropic'}];await refresh();
    const switched=await verified(204);
    assert.match(switched,/Recovery verified/);
    assert.doesNotMatch(switched,/Later response · same provider and key source|succeeded with the same provider/);
    proof=[{...ok,replaces_run_id:204}];await refresh();
    assert.match(await verified(204),/Recovery verified/);
    completedReview={run_id:208,at:when(72),outcome:'idle'};outcomeRun={...completedReview,status:'completed'};await refresh();
    check((await verified(202)).includes('Run 208'),'new verified assessment clears stale input');
    reasonRows=[denied,{...denied,specialist:'ob1',stage:'Assessment',run_id:202,model_provider:'anthropic'}];await refresh();
    const superseded=await verified(202);
    assert.match(superseded,/Run 208 superseded this assessment/);
    assert.doesNotMatch(superseded,/Later response · same provider and key source|Check the key|source changes/);
    reasonRows=[denied,changed];await refresh();
    await click('recovery');
    check(await locator('.ddd-issue[data-level=good]').count()===2,'both verified history rows retained');
    await dismiss();fault=503;await refresh();await click('recovery');
    check(await locator('.ddd-issue[data-level=good]').count()===0 && !mutations.length,'stale read cannot claim recovery');
    await dismiss();fault=0;
  });
  await suite('Independent OB1 changes and recovery history',async check=>{
    const event={changed_source:'calendar',change_kind:'revised',change_checkpoint:'before_save',
      input_code:'cdf1234500',detail:'title'};
    completedReview={run_id:212,at:when(80),outcome:'assignments_queued',queued:1,
      input_changes:[event,{...event,input_code:'PRIVATE_ID',detail:'SECRET_CHANGE'}],
      ob1_jobs_held:1,ob1_ideas_held:1,ob1_finding_held:1};
    outcomeRun={...completedReview,status:'completed'};
    reasonRows=[changed,{...denied,run_id:214,at:when(85)}];
    proof=[];workerState='fresh';await refresh();
    await click('recovery');
    const history=locator('.ddd-recovered');
    check(await history.count()===1&&!await history.evaluate(n=>n.open),'verified history starts closed');
    check(await locator('[data-event="failure:214"]').isVisible()&&!await locator('[data-event="failure:202"]').isVisible(),
      'a newer outstanding issue is visible independently');
    check((await page.locator('.ddd-group-title').first().innerText()).includes('1')&&(await text('.ddd-recovered summary')).includes('1'),'counts are separate');
    await shot('changes');
    await history.locator('summary').focus();await page.keyboard.press('Enter');
    check((await history.innerText()).includes('Run 212')&&!(await history.innerText()).includes('Run 214'),'history links the later proof');
    await locator('[data-event="saved-review"]').tap();
    check((await detailText()).includes('Jobs withheld')&&(await detailText()).includes('Ideas withheld'),'saved and withheld work are distinct');
    check((await detailText()).includes('Calendar · cdf1234500')&&(await detailText()).includes('Title changed'),'input and change are identified');
    check(await fitsDialog()&&!(await detailText()).includes('PRIVATE_ID'),'narrow view and privacy');
    await dismiss();await panelRow.click();
    check((await detailText()).includes('Before saving')&&(await detailText()).includes('Combined finding withheld'),'assessment includes validation point');
    await dismiss();const copy=await report();
    check(copy.includes('Recovery history')&&copy.includes('Needs review')&&copy.includes('cdf1234500'),'downloadable evidence is grouped');
    check(!/SECRET_CHANGE|PRIVATE_ID/.test(copy)&&!mutations.length,'no raw data, writes or retry');
  });
  await suite('Recent activity before request',async check=>{
    const event={changed_source:'activity_situations',change_kind:'revised',change_checkpoint:'before_request',
      input_code:'aabb001122',detail:'title',channel:'notifications'};
    reasonRows=Array.from({length:8},(_,i)=>({...changed,...event,run_id:200+i,at:when(i)}));
    completedReview={run_id:220,at:when(99),outcome:'idle',queued:0,input_changes:[event],ob1_rebuilt:1,ob1_review_version:3,ob1_activity_deferred:1};
    outcomeRun={...completedReview,status:'completed'};await refresh();await click('recovery');
    const group=locator('.ddd-recovered');
    check(!await group.evaluate(n=>n.open),'history defaults closed');
    check((await group.innerText()).includes('Recovery history · 8'),'eight separate entries');
    check(!await locator('.ddd-issue[data-level=waiting]').isVisible(),'none pending');
    check((await detailText()).includes('Latest saved review'),'saved work distinct from errors');
    await group.locator('summary').tap();
    check((await group.innerText()).includes('Run 220 verified a new assessment after 8 earlier reviews.'),'one recovery for multiple runs');
    check(await group.locator('.ddd-issue').count()===8,'all run details preserved');
    await dismiss();await panelRow.tap();
    check((await detailText()).includes('Rebuilt once'),'bounded rebuild');
    check((await detailText()).includes('Notifications')&&await fitsDialog(),'channel and layout');
    await dismiss();const copy=await report();
    assert.ok(copy.includes('Activity check v3')&&copy.includes('1 changing item was left out of this assessment'),'activity deferral in diagnostics');
    check(copy.includes('Recent activity · Notifications · aabb001122')&&copy.includes('Before the AI request'),'receipt channel exported');
    check(!mutations.length,'diagnostics do not invoke a new assessment');
  });
  await suite('Wireframe pose editor',async check=>{
    await page.setViewportSize({width:1366,height:855});
    await page.emulateMedia({reducedMotion:'no-preference'});
    const bar=locator('.ddd-motion'),studio=locator('.ddd-studio');
    const button=id=>studio.locator('#'+id);
    const keys=async()=>{
      // The editor takes an exclusive lock, writes and reads back before confirming a local draft.
      await studio.locator('#storage[data-state="draft"]').waitFor({timeout:5000});
      return page.evaluate(()=>JSON.parse(localStorage.getItem('vp3.poses.v1:7')).keys);
    };
    check(await bar.isVisible()&&await locator('.ddd-body .pose-dots').isVisible(),'model on DDD');
    await bar.locator('[data-animation]').selectOption('Walk');
    await bar.locator('[data-angle]').selectOption('Overhead');
    await bar.locator('[data-editor]').click();
    check(await button('view').inputValue()==='Overhead'&&await button('motion').inputValue()==='Walk','view and motion carry into editor');
    await button('verify').click();
    await page.waitForFunction(()=>document.querySelector('.ddd-studio .studio-host').shadowRoot.getElementById('result').textContent.includes('/6 file headers'));
    assert.match(await button('result').innerText(),/Camera · off/);
    assert.match(await button('result').innerText(),/vision_bundle.mjs/);
    await button('dismiss').click();
    await button('home').click();await button('neutral').click();await draws();
    check(await button('joint').locator('option').count()===21,'editable joints');
    await button('name').fill('Stand');await button('add').click();await draws();
    const p=await studio.locator('.pose-dots').evaluate(canvas=>{
      const {width:w,height:h}=canvas,rect=canvas.getBoundingClientRect();
      const pixels=canvas.getContext('2d').getImageData(0,0,w,h).data;
      let x=0,y=0,n=0;
      for(let k=0;k<pixels.length;k+=4){
        if(pixels[k]>240&&pixels[k+1]<190&&pixels[k+2]<95&&pixels[k+3]>245){x+=k/4%w;y+=Math.floor(k/4/w);n++}
      }
      return n&&[rect.x+x/n*rect.width/w,rect.y+y/n*rect.height/h];
    });
    check(!!p,'highlighted left wrist');
    await page.mouse.move(...p);await page.mouse.down();
    await page.mouse.move(p[0]+62,p[1]-72,{steps:8});await page.mouse.up();
    await button('name').fill('Reach');await button('duration').fill('1.2');await button('add').click();
    const [a,b]=await keys();
    check(a.name==='Stand'&&b.name==='Reach'&&b.ms===1200&&b.pose.some((v,i)=>Math.abs(v-a.pose[i])>.02),'wrist drag changes pose and duration persists');
    await button('prev').click();check((await keys())[0].name==='Reach','key reordering');
    await button('undo').click();check((await keys())[0].name==='Stand','undo reorder');
    await button('play').click();await settle(300);
    check(await button('motion').inputValue()==='Custom'&&Number(await button('seek').inputValue())>0,'custom playback');
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/editor.png'});
    await button('close').click();
    check(await bar.locator('[data-animation]').inputValue()==='Custom','loop on DDD');
    await locator('[data-initiative-debug-close]').click();await open();await bar.locator('[data-editor]').click();
    check(await studio.locator('[data-key]').count()===2,'reopen saved poses');
    await button('close').click();
  });
  await suite('Agent Eyes and body tracking',async check=>{
    const camera=locator('.ddd-motion [data-camera]'),pipe=locator('.ddd-motion [data-pipe]');
    const status=locator('.ddd-motion small');
    const checked=async()=>await pipe.getAttribute('aria-checked')==='true';
    await page.evaluate(()=>{
      let running=false,gen=0;
      const context={owner_user_id:7,agent_id:2,conversation_id:59};
      window.probe={starts:0,stops:0,loads:0,frames:0,closed:0,context};
      window.VP3AgentEyes={
        async start(){
          probe.starts++;gen++;
          if(probe.slow)await new Promise(r=>probe.grant=r);
          running=true;
        },
        stop(){probe.stops++;running=false;dispatchEvent(new Event('vp3:agent-eyes-stopped'))},
        diagnostics:()=>({...context,capture_generation:gen,state:probe.grant&&probe.slow&&!running?'starting':'off',
          startup:{version:'eyes-startup-v1',state:running?'ready':'idle',stage:running?'ready':'camera',elapsed_ms:running?321:undefined}}),
        motionSource:()=>running?{capture_id:gen,context}:null,
        detectBodyFrame:(id,signal,fn)=>running&&id===gen&&!signal.aborted&&fn(Object.assign(document.createElement('canvas'),
          {videoWidth:640,videoHeight:480,readyState:4,currentTime:probe.frozen?probe.frames:++probe.frames}))
      };
    });
    body.set('/assets/mediapipe/vision_bundle.mjs',`
      export const FilesetResolver={forVisionTasks:async()=>({})};
      export const PoseLandmarker={createFromOptions:async(_,options)=>{
        probe.loads++;probe.options=options;
        if(probe.slow)await new Promise(r=>probe.finish=r);
        const p=Array.from({length:33},()=>({x:0,y:0,z:0,visibility:0}));
        for(const [i,x,y] of [[11,.2,-.48],[13,.31,-.24],[15,.31,.02],[23,.09,0],[25,.1,.4],[27,.1,.8]]){
          for(const k of [0,1])p[i+k]={x:k?-x:x,y,z:0,visibility:1};
        }
        const plane=p.map(v=>({...v,x:.5+v.x*.41,y:.5+v.y*.55}));
        return {detectForVideo(){
          plane[23].visibility=probe.hipsHidden?0:1;
          return {landmarks:probe.empty?[]:probe.multi?[plane,plane]:[plane],worldLandmarks:[p],
            segmentationMasks:[{width:4,height:4,getAsFloat32Array(){probe.masks=(probe.masks||0)+1;return new Float32Array(16).fill(1)}}],
            close(){probe.closed++}};
        },close(){probe.disposed=true}};
      }};`);
    check(!await checked()&&await camera.innerText()==='Start Agent Eyes camera','camera and tracking default off');
    await pipe.click();check(!await checked()&&(await status.innerText()).includes('camera first'),'toggle never silently starts camera');
    await camera.click();
    check(await page.evaluate(()=>probe.starts===1&&!probe.loads)&&await camera.innerText()==='Stop camera','explicit camera, model stays unloaded');
    await pipe.click();await page.waitForFunction(()=>window.probe.masks>=2);
    const preview=locator('.ddd-mirror');
    assert.ok(await preview.isHidden());
    await locator('.ddd-motion [data-viewfinder]').click();
    await preview.waitFor({state:'visible'});
    assert.equal(await preview.evaluate(el=>el.width),360);
    await click('expand');await draws();
    assert.ok(await preview.isVisible() && await checked() && await locator('.ddd-motion [data-viewfinder]').isVisible());
    await click('expand');await draws();
    assert.ok(await checked() && await preview.isVisible() && await page.evaluate(()=>probe.starts===1 && probe.stops===0));
    await locator('.ddd-motion [data-viewfinder]').click();
    assert.ok(await preview.isHidden()&&await preview.evaluate(el=>el.width===0));
    check(await checked()&&await page.evaluate(()=>probe.loads===1&&probe.options.outputSegmentationMasks&&probe.closed>=2),'one tracker, mask and result cleanup');
    assert.ok((await report()).includes('MediaPipe body tracking: Tracking one person · Cloud assets'),'scoped body tracker source and state in DDD export');
    await page.waitForFunction(()=>document.querySelector('.ddd-body .pose-surface').style.opacity==='0');
    await locator('.ddd-motion [data-editor]').click();
    const studio=locator('.ddd-studio');
    await studio.locator('#verify').click();
    assert.match(await studio.locator('#result').innerText(),/12 of 12 anchors/);
    assert.match(await studio.locator('#result').innerText(),/fitted to front view/);
    await studio.locator('#dismiss').click();
    await studio.locator('#close').click();
    await locator('.ddd-motion [data-angle]').selectOption('Back');await draws();await settle(150);
    check(await locator('.ddd-body .pose-surface').evaluate(n=>n.style.opacity==='1'),'mask only in front view');
    await page.evaluate(()=>probe.multi=true);await page.waitForFunction(()=>document.querySelector('.ddd-motion small').textContent==='One person at a time');
    check(await checked()&&!mutations.length,'multiple people suspend mapping without uploads');
    await pipe.click();check(!await checked()&&await page.evaluate(()=>probe.disposed&&!probe.stops),'tracking off leaves camera alone');
    await page.evaluate(()=>{probe.multi=false;probe.context.conversation_id=77});await pipe.click();
    check(!await checked()&&await page.evaluate(()=>probe.loads===1),'cross-chat isolation');
    await camera.click();
    check(await page.evaluate(()=>probe.stops===1),'stop camera');
    await page.evaluate(()=>probe.context.conversation_id=59);await camera.click();
    await locator('[data-initiative-debug-close]').click();
    check(await page.evaluate(()=>probe.stops===2),'close releases DDD-owned camera');
  });
  await suite('Camera and MediaPipe startup progress',async check=>{
    await open();
    const bar=locator('.ddd-motion'),camera=bar.locator('[data-camera]'),pipe=bar.locator('[data-pipe]');
    const progress=name=>bar.locator('progress[aria-label="'+name+' startup"]');
    const value=name=>progress(name).evaluate(el=>el.value+'/'+el.max);
    await camera.waitFor();
    check((await report()).includes('Previous MediaPipe attempt in this Chat: Cloud assets'),'last result survives closing DDD');
    await page.evaluate(()=>{probe.empty=true;probe.slow=true});
    await camera.click();
    check(await value('Camera')==='4/7'&&!await progress('MediaPipe').isVisible(),'permission is not readiness');
    await page.evaluate(()=>probe.grant());
    await page.waitForFunction(()=>document.querySelector('.ddd-motion [data-camera]').textContent==='Stop camera');
    check(await value('Camera')==='7/7'&&await page.evaluate(()=>probe.loads===1),'no automatic tracking');
    await pipe.click();
    await page.waitForFunction(()=>typeof probe.finish==='function');
    check(await value('MediaPipe')==='3/4'&&await value('Camera')==='7/7','model opens separately');
    await shot('loading-pose');
    await page.setViewportSize({width:390,height:844});
    await bar.scrollIntoViewIfNeeded();
    check(await bar.locator('.pose-meters').evaluate(el=>el.scrollWidth<=el.clientWidth&&el.getBoundingClientRect().right<=innerWidth),'mobile progress fits');
    await shot('loading-mobile');
    await page.evaluate(()=>{probe.slow=false;probe.finish()});
    const waitForHint=message=>page.waitForFunction(m=>document.querySelector('.ddd-motion small').textContent.includes(m),message);
    await waitForHint('No person');
    check(await value('MediaPipe')==='4/4'&&(await report()).includes('No person detected'),'loaded with no body');
    await page.evaluate(()=>{probe.empty=false;probe.hipsHidden=true});
    await waitForHint('shoulders and hips');
    check((await report()).includes('Shoulders or hips unclear'),'partial body guidance');
    await page.evaluate(()=>probe.frozen=true);
    await waitForHint('No fresh camera frames');
    check((await report()).includes('No fresh frames'),'frozen video is distinct from a missing pose');
    await page.evaluate(()=>{probe.frozen=probe.hipsHidden=false});
    await waitForHint('Tracking');
    const text=await report();
    check(/MediaPipe body frames: \d+ processed · [1-9]\d* mapped/.test(text)&&text.includes('MediaPipe first pose:')&&text.includes('Camera startup duration: 321 ms'),'live recovery and timing');
    await page.setViewportSize({width:1366,height:860});
    await bar.locator('[data-editor]').click();
    assert.equal(await locator('.ddd-studio progress:visible').count(),2);
    await shot('tracking-editor');
    await locator('.ddd-studio #close').click();
    await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
    check(!await progress('MediaPipe').isVisible()&&(await report()).includes('Window lost focus'),'blur preserves the stop reason');
    await camera.click();
    assert.equal(await bar.locator('progress:visible').count(),0);
    await page.evaluate(()=>window.dispatchEvent(new Event('stonefellow:chat-context-changing')));
    await open();await camera.waitFor();
    assert.doesNotMatch(await report(),/Previous MediaPipe attempt|MediaPipe body frames/);
  });
  await suite('Room controls in live DDD',async check=>{
    const camera=locator('.ddd-motion [data-camera]'),room=locator('.ddd-motion [data-room]');
    const viewer=locator('dialog[aria-label="Agent Eyes room mesh"]');
    check(await room.isHidden(),'mapping is opt-in and requires a camera');
    const before=await page.evaluate(()=>[probe.starts,probe.frames,probe.loads]);
    await camera.click();await room.waitFor();
    check(await room.isEnabled(),'camera unlocks mapping');
    await page.setViewportSize({width:390,height:844});
    await room.scrollIntoViewIfNeeded();
    check(await room.evaluate(el=>{const box=el.getBoundingClientRect();return box.left>=0&&box.right<=innerWidth&&el.scrollWidth<=el.clientWidth+1}),'mobile control fits');
    await page.route('**/modules/ddd-room-view-v1.js*',route=>route.abort('failed'),{times:1});
    await room.click();
    await viewer.getByText('Room mapping could not load.').waitFor();
    await page.evaluate(()=>window.dispatchEvent(new Event('vp3:eyes-diagnostics-changed')));
    assert.ok(await viewer.getByText('Room mapping could not load.').isVisible());
    assert.equal(await page.evaluate(()=>probe.frames),before[1]);
    await viewer.locator('[data-cancel]').click();
    await room.click();await viewer.locator('[data-now]').waitFor();
    check(await viewer.locator('[role=status]').innerText().then(t=>t.includes('Snapshot in')),'visible countdown');
    await page.keyboard.press('Escape');await viewer.waitFor({state:'detached'});
    check(await dashboard.isVisible()&&await room.isEnabled(),'Escape leaves dashboard and camera open');
    await room.click();await viewer.locator('[data-sample]').click();
    await viewer.locator('#track').waitFor();
    check(await viewer.locator('.meta b').innerText()==='Sample studio','sample studio before capture');
    check(await page.evaluate(([n,f,l])=>probe.starts===n+1&&probe.frames===f&&probe.loads===l,before),'no new camera, frame or pose request');
    await viewer.locator('#track').click();
    await page.waitForFunction(()=>document.querySelector('.ddd-motion').dataset.poseStage==='tracking');
    check(await viewer.locator('#track').getAttribute('aria-pressed')==='true','room shares the DDD tracker');
    await viewer.locator('#backBtn').click();
    check(await locator('.ddd-motion [data-pipe]').getAttribute('aria-checked')==='false'&&await room.isEnabled(),'return to DDD releases the room tracker');
    // The room module opens asynchronously. A detached dialog before it mounts
    // is not evidence that changing chats cancelled the countdown.
    const captured=await page.evaluate(()=>probe.frames);
    await room.click();
    await viewer.locator('[data-now]').waitFor({state:'visible'});
    await page.evaluate(()=>probe.context.conversation_id=60);
    await viewer.waitFor({state:'detached'});
    check(await dashboard.isVisible()&&await room.isEnabled()&&!mutations.length&&
      await page.evaluate(n=>probe.frames===n,captured),'chat boundary cancels before capture or upload');
    await page.evaluate(()=>probe.context.conversation_id=59);
    await camera.click();await locator('[data-initiative-debug-close]').click();
  });
  await suite('Connected equipment and Chat model choices',async check=>{
    // Use a tiny same-origin stand-in. The simulator is installed separately.
    let arcReads=0, arcAvailable=true;
    await page.route(origin+'/vp3-arc.php?*',route=>{
      arcReads++;
      assert.equal(new URL(route.request().url()).searchParams.get('owner'),'7');
      return arcAvailable ? route.fulfill({contentType:'text/html',body:
        '<!doctype html><html data-arc-ready><body><button id="arc-exit">Close ARC</button></body></html>'}) :
        route.fulfill({status:404,body:'Unavailable'});
    });
    const arc=locator('dialog.vp3-arc-window'),launchArc=locator('.ddd-arc-launch');
    const exitArc=page.frameLocator('.vp3-arc-window iframe').locator('#arc-exit');
    const xxx=async()=>{for(let i=0;i<3;i++)await page.keyboard.press('x');};
    let owned=false,connected=true,bad=false,inventories=0;
    const connectedHtml=html.replace('</body>',
      '<link rel="stylesheet" href="/coding-canvas-sidebar-v1.css"><div hidden data-chat-model-owner="7"><span>Agent Chat</span><button id="vp3AgentChatModel">Automatic</button></div>'+
      '<script src="/chat-model-picker-v1.js"></script></body>').replace('debugCanvas:',
      'csrf:"test",connections:{owner:7,url:"/api/ddd-connections-v1.php",inventory:"/api/homeserver-model-inventory-v1.php"},debugCanvas:');
    await page.route(origin+'/',route=>route.fulfill({contentType:'text/html',body:connectedHtml}));
    await page.route(origin+'/api/ddd-connections-v1.php',route=>{
      const data=new URLSearchParams(route.request().postData());
      assert.equal(data.get('csrf_token'),'test');assert.equal(data.get('owner'),'7');
      if(bad)return route.fulfill({status:503,json:{ok:false}});
      const home={connected,inventory:connected,state:connected?'Connected':'Offline',brain:connected,transport:'VP3 HTTPS',
        installed:'1.4.1',latest:'1.5.0',seen:new Date().toISOString(),update:'Update available',settings:'/settings-homeserver.php'};
      const hardware=owned?{state:'1/1 online',count:1,devices:[{name:'Entryway',product:'Welcome mat',state:'Connected',
        setup:'installed',firmware:'1.2.3',sdk:'2.0.0',contact:new Date().toISOString(),report:new Date().toISOString(),
        revision:'A',current_revision:'B',url:'/chat.php?hardware_owned=1&hardware_unit_id=one'}]}:
        {count:0,state:'None owned',products:[{title:'Audio starter kit',price:'USD 89.00',url:'/shop.php?item=kit'},
          {title:'Camera kit',price:'Request a quote',url:'/chat.php?hardware_store=1&hardware_item=camera'}]};
      hardware.manage='/chat.php?hardware_owned=1';
      return route.fulfill({json:{ok:true,owner:7,agent:2,pref:'auto',home,hardware,checked:new Date().toISOString(),
        cloud:[{provider:'anthropic',funding:'own_key',model:'example-cloud',label:'Cloud example'}]}});
    });
    await page.route(origin+'/api/homeserver-model-inventory-v1.php',route=>{
      inventories++;
      return route.fulfill({json:{ok:true,inventory:{state:'reported',chat_models:[{model:'small:7b',proof:'SECRET_PIN'},{model:'large:14b',proof:'SECOND'}]}}});
    });
    names=['tasks','research','commerce'];phase='Prepare morning briefing';percent=75;fault=0;wrong=false;failAsset=false;
    adjustSnapshot=value=>value;
    await page.setViewportSize({width:1440,height:900});await page.reload();await open();
    const panel=locator('.ddd-inspect'),inside=locator('.ddd-connection-body');
    await locator('[data-do=home] small:text-is("Connected")').waitFor();
    await locator('.pose-dots').waitFor();await click('expand');await settle(600);
    check(await locator('.ddd-metrics > :visible').count()===9 && await locator('.ddd-motion').isVisible() && inventories===0,'live status without inventory traffic');
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/connected.png'});
    // Repaint the live footer between press and release, as Chat diagnostics
    // can do on pointerdown. Exercise the status itself, not the button edge.
    const pressStatus=async key=>{
      const status=locator('[data-do="'+key+'"] small');
      await status.hover();
      await page.mouse.down();
      try{
        await page.evaluate(()=>{
          const pause=document.querySelector('.ddd-viz [data-do=pause]');
          pause.click();
          pause.click();
        });
      }finally{await page.mouse.up();}
      await panel.waitFor({state:'visible',timeout:4000});
    };
    await pressStatus('home');await inside.getByText('Update available').waitFor();
    const settingsLink=inside.getByRole('link',{name:'Open HomeServer settings',exact:true});
    const localHealth=inside.getByRole('link',{name:/^Open the phone check on this PC/});
    check((await inside.innerText()).includes('1.4.1')&&
      await settingsLink.getAttribute('href')===origin+'/settings-homeserver.php'&&
      await localHealth.getAttribute('href')==='http://127.0.0.1:4377/assets/phone-check-r7.html'&&
      await localHealth.getAttribute('rel')==='noopener noreferrer',
      'installed version, latest release and separate local health destination');
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/server.png'});
    check(!await launchArc.count(),'no simulator in HomeServer');
    await click('dismiss');await pressStatus('hardware');await inside.getByText('Audio starter kit').waitFor();
    check(await launchArc.isVisible()&&!arcReads,'ARC has a separate lazy launcher');
    await launchArc.click();await exitArc.waitFor();
    check(await arc.evaluate(d=>d.open&&d.clientWidth===innerWidth&&d.clientHeight===innerHeight),'full screen ARC');
    await exitArc.click();await arc.waitFor({state:'detached'});
    check(await panel.isVisible()&&await inside.isVisible(),'return to Hardware');
    check((await inside.locator('a.ddd-product').evaluateAll(all=>all.map(n=>n.getAttribute('href')))).join()===origin+'/shop.php?item=kit,'+origin+'/chat.php?hardware_store=1&hardware_item=camera','actual product destinations');
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/store.png'});
    owned=true;await locator('[data-refresh-connections]').click();await inside.getByText('1.2.3').waitFor();
    check(await inside.locator('.ddd-product').count()===0&&(await inside.innerText()).includes('Store revision B'),'paired hardware replaces products');
    const report=await locator('[data-initiative-debug-report]').textContent();
    check(report.includes('HomeServer · Connected')&&report.includes('Hardware · 1/1 online')&&!report.includes('Entryway')&&!report.includes('SECRET_PIN'),'minimal status in report');
    await page.setViewportSize({width:390,height:844});await draws();
    check(await panel.evaluate(n=>n.scrollWidth<=n.clientWidth+1 && n.getBoundingClientRect().right<=innerWidth),'phone modal fit');
    bad=true;await locator('[data-refresh-connections]').click();await inside.getByText(/records are unavailable/).waitFor();
    check(!await inside.locator('a').count(),'failed read never offers products');
    check(await launchArc.isVisible()&&arcReads===1,'device refresh leaves the launcher intact');
    bad=false;await click('dismiss');await click('expand');await locator('[data-initiative-debug-close]').click();
    await locator('#chatInput').focus();await xxx();
    check(!await arc.count()&&await locator('#chatInput').inputValue()==='xxx','preserve typing');
    await locator('#chatAgentBriefButton').focus();await xxx();await exitArc.waitFor();
    check(arcReads===2&&await arc.evaluate(d=>d.clientWidth===innerWidth),'mobile shortcut launches directly');
    await exitArc.press('Escape');await arc.waitFor({state:'detached'});
    arcAvailable=false;await xxx();await arc.getByText(/unavailable/).waitFor();
    await arc.getByRole('button',{name:'Close'}).click();await arc.waitFor({state:'detached'});
    check(arcReads===3&&!await dashboard.isVisible(),'uninstalled simulator can be dismissed without loading DDD');
    const picker=locator('#vp3AgentChatModel'),menu=locator('.vp3-model-menu');
    await picker.click();await menu.getByText('large:14b',{exact:true}).click();
    const selection=()=>page.evaluate(()=>VP3ChatModelV1.selection());
    check((await selection()).model==='large:14b'&&(await selection()).route==='homeserver','individual HomeServer model');
    await picker.click();await menu.getByText('Cloud example',{exact:true}).click();
    check((await selection()).provider==='anthropic'&&(await selection()).route==='vp3_cloud','explicit Cloud even with HomeServer online');
    connected=false;await picker.click();await menu.getByText('Offline',{exact:true}).waitFor();
    check(!await menu.getByText('small:7b',{exact:true}).count()&&await menu.getByText('Cloud example',{exact:true}).isVisible(),'remove stale inventory, keep Cloud');
    await menu.getByText('Automatic',{exact:true}).click();assert.equal(await selection(),null);
  },18);
  assert.deepEqual(errors,[]);
  console.log('DDD_LIVE=PASS ('+sections.length+' sections, '+sections.reduce((n,s)=>n+s[1],0)+' checks)');
}

async function runProductivity(){
  const now=Math.floor(Date.now()/1000);
  const ids=['a','b','c','d'].map(s=>s.repeat(24));
  const team={completed:1,checks:341,collaborations:1,advanced:1,changed:1,calls:8,measured:8,tokens:73000,
    cost_micros:367000,cost_per_result_micros:367000,ids:{completed:[ids[3]],collaborations:[ids[3]]}};
  const roles=Object.fromEntries([...new Set([...Object.keys(labels),'ob1'])].map(role=>[role,
    {eligible:role!=='research',last:now-75,completed:Number(role==='tasks'),contributions:Number(role==='gmail')}]));
  const warnings=['High activity, low productivity','Isolated specialist','Circular collaboration','Unproductive spending','Neglected opportunity','Stalled project']
    .map((title,i)=>({role:i%2?'tasks':'gmail',title,why:'Work needs attention.',next:'Inspect the latest comparison.',ids,level:i%2?'medium':'high',at:now-45-i}));
  const states=['active','held','verified','failed','expired','verified'];
  const timeline=['high_activity','isolated','circular','spending','neglected','stalled'].map((code,i)=>({
    role:i%2?'tasks':'gmail',peer:i===2?'tasks':null,id:String(i+1).repeat(24),code,
    action:['inspect','observe','break_cycle','limit_retry','assign','recover'][i],status:states[i],
    at:now-60-i,until:now+320,resolved:i>1?now-10:0,ids:[ids[0]],target:ids[0],proof:i===2?[ids[3]]:[],
    why:'Repeated activity <img src=x onerror=window.unsafe()>',next:'Check the evidence again.',
    outcome:i===2?'Duplicate handoff prevented.':'',run:100+i
  }));
  const management={at:now-45,partial:false,stats:{interventions:5,active:1,held:1,failed:1,expired:1,verified:2,
      recovered:1,assigned:0,collaborations:1,prevented:1,median_seconds:120,results:1,discovery_seconds:640,cost_saved_micros:null},
    timeline:[...timeline,{...timeline[0],role:'research',why:'SECRET_ROLE'},{...timeline[0],peer:'research',why:'SECRET_PEER'}],
    reviews:Object.fromEntries(Object.keys(roles).map(role=>[role,{at:now-120,role,state:'ready',
      summary:role==='research'?'SECRET_ROLE':'Workspace checked.',next:'Inspect this assignment.',
      peer:role==='tasks'?'gmail':null,why:'Feedback favored this peer.',ids:[ids[1]]}])),
    learning:[{role:'tasks',peer:'gmail',action:'consult',score:75,successes:2,failures:0,ids:[ids[1]]},
      {role:'gmail',peer:null,action:'inspect',score:50,successes:1,failures:1,ids:[]}]
  };
  const result=hours=>({
    management,hours,agent_id:2,conversation_id:59,now,since:now-3600*hours,stamp:'a'.repeat(24),
    coverage:{since:now-3600*hours,last:now-30,partial:false,issues:[]},team,roles,warnings,
    thresholds:{checks:120,watch_seconds:1800,findings:3,unused_seconds:3600,legs:3,calls:5,tokens:20000,cost_micros:500000,opportunity_seconds:3600,reviews:3,stalled_seconds:3600},
    ob1:{eligible:27,reviewed:25,waiting:2,coverage_pct:93,assigned:1,followed:1,follow_pct:100},
    growth:{new_sources:9,reused_sources:2,connections:6,decisions_changed:1,ids:{decisions_changed:[ids[1]]}},
    brief:[{title:'Resolved one task',text:'A finding informed a task.',ids}],
    events:[
      {kind:'outcome',role:'tasks',contributors:['gmail'],parent:ids[2],title:'A verified result <img src=x onerror=window.unsafe()>',at:now-50,id:ids[3]},
      {kind:'assignment',role:'tasks',parent:ids[1],at:now-60,id:ids[2]},
      {kind:'comparison',role:'tasks',from:'gmail',original:'review',next:'assign',parent:ids[0],status:'changed',at:now-70,id:ids[1]},
      {kind:'handoff',role:'gmail',from:'tasks',at:now-80,id:ids[0]}
    ],
    journeys:[{id:ids[0],roles:['gmail','tasks'],ids,at:now-50,outcome:true}]
  });
  productivityResponse=result;
  await page.goto(origin);await open();await locator('.ddd-viz').waitFor();
  assert.equal(productReads.length,0);
  const view=locator('.ddd-productivity');
  const press=i=>view.locator('.dp-nav button').nth(i).click();
  const fits=async()=>assert.ok(await view.evaluate(box=>
    [box,box.querySelector('.dp-body')].every(n=>n.scrollWidth<=n.clientWidth+1)&&box.clientHeight<=innerHeight+1&&box.clientWidth>=innerWidth-1));
  const capture=async key=>{
    if(process.env.DDD_QA)await page.screenshot({path:process.env.DDD_QA+'/'+key+'.png'});
  };
  await click('productivity');
  await view.locator('.dp-stat').first().waitFor();
  await fits();await capture('team');
  assert.equal(await view.locator('.dp-stat[data-key=completed] strong').innerText(),'1');
  await view.locator('.dp-stat[data-key=completed]').click();
  assert.match(await view.innerText(),/<img src/);assert.equal(await view.locator('img').count(),0);
  assert.match(await view.locator('.dp-refs').innerText(),/Record #dddddddddd · Linked record #cccccccccc/);
  await press(1);assert.equal(await view.locator('.dp-warning').count(),6);
  await view.locator('summary').click();
  assert.match(await view.innerText(),/120 rule checks/);
  await view.locator('.dp-warning').first().click();
  assert.equal(await view.locator('.dp-event').count(),4);
  await press(2);assert.match(await view.innerText(),/25 \/ 27/);
  await press(3);
  const section=k=>view.locator('.dp-manager-nav button[data-section="'+k+'"]').click();
  const role=view.getByRole('combobox',{name:'Management specialist'});
  const decision=view.locator('.dp-manager-timeline .dp-manager-record');
  assert.equal(await decision.count(),6);
  assert.doesNotMatch(await view.innerText(),/SECRET_/);
  assert.equal(await view.locator('img').count(),0);
  assert.match(await decision.first().innerText(),/Prioritize inspection/);
  assert.match(await decision.nth(2).innerText(),/Duplicate handoff prevented/);
  await decision.nth(2).locator('summary').click();
  assert.match(await decision.nth(2).innerText(),/Proof #dddddddddd/);
  await fits();await capture('management');
  await decision.nth(2).getByRole('button',{name:/View evidence/}).click();
  assert.equal(await view.locator('.dp-event').count(),2);
  await view.getByRole('button',{name:/Back to OB1 management/}).click();
  await role.selectOption('tasks');
  assert.equal(await decision.count(),3);
  await view.getByRole('combobox',{name:'Intervention status'}).selectOption('held');
  assert.equal(await decision.count(),1);
  await section('evaluations');
  assert.equal(await view.locator('.dp-manager-record').count(),1);
  assert.match(await view.innerText(),/Feedback favored this peer/);
  await role.selectOption('');
  assert.equal(await view.locator('.dp-manager-record').count(),28);
  assert.doesNotMatch(await view.innerText(),/SECRET_/);
  await capture('evaluations');
  await section('impact');
  assert.equal(await view.locator('.dp-measure').count(),14);
  assert.match(await view.locator('[data-key=discovery_seconds]').innerText(),/640 s/);
  assert.match(await view.locator('[data-key=cost_saved_micros]').innerText(),/Unmeasured/);
  assert.match(await view.locator('[data-key=median_seconds]').innerText(),/120 s/);
  await capture('impact');
  await view.locator('[data-key=verified] button').click();
  assert.equal(await decision.count(),2);
  await section('learning');
  assert.match(await view.innerText(),/75 \/ 100/);
  assert.equal(await view.locator('.dp-manager-record progress').count(),2);
  await role.selectOption('tasks');assert.equal(await view.locator('.dp-manager-record').count(),1);
  await capture('adaptation');
  await press(0);await view.locator('.dp-open-manager').click();
  assert.equal(await decision.count(),6);
  await press(4);assert.equal(await view.locator('.dp-table tbody tr').count(),29);
  assert.equal(await view.locator('tr[data-role=research] button').count(),0);
  await view.locator('thead button').first().click();
  assert.equal(await view.locator('[aria-sort]').getAttribute('aria-sort'),'ascending');
  await view.locator('tr[data-role=gmail] .dp-name').click();
  assert.match(await view.innerText(),/Contributors/);
  await press(5);assert.equal(await view.locator('.dp-edge').count(),3);
  await capture('map');
  await view.locator('.dp-replay').click();assert.equal(await view.locator('.dp-event').count(),1);
  await view.locator('input[type=range]').press('End');
  assert.equal(await view.locator('.dp-event').count(),4);
  await view.locator('.dp-arrow').last().click();assert.equal(await view.locator('.dp-event').count(),1);
  await press(5);await view.locator('.dp-filters select').first().selectOption('profile');
  assert.match(await view.innerText(),/No linked records/);
  await press(6);await view.locator('[data-key=decisions_changed]').click();
  assert.equal(await view.locator('.dp-event').count(),1);
  await press(7);await view.locator('.dp-brief').first().click();
  assert.match(await view.innerText(),/A finding informed a task/);
  await page.keyboard.press('Escape');await view.waitFor({state:'hidden'});
  assert.equal(await view.locator('.dp-event').count(),0);
  await page.setViewportSize({width:390,height:844});await draws();await click('expand');
  await click('productivity');await view.locator('.dp-stat').first().waitFor();
  await capture('mobile');await fits();
  await page.setViewportSize({width:320,height:620});
  for(let i=0;i<8;i++){await press(i);await fits();}
  await press(3);
  for(const key of ['timeline','impact','learning','evaluations']){
    await section(key);await fits();await capture('management-mobile-'+key);
  }
  const reload=async response=>{
    productivityResponse=response;
    await view.locator('.dp-tools button').first().click();
    await page.waitForFunction(()=>!document.querySelector('.ddd-productivity .dp-tools button').disabled);
  };
  await reload(h=>({...result(h),management:null}));
  assert.match(await view.innerText(),/No management report/);
  assert.equal(await view.locator('.dp-manager-record').count(),0);
  await reload(h=>({...result(h),management:{...management,timeline:[],partial:true}}));
  assert.match(await view.innerText(),/Management evidence is incomplete/);
  await section('timeline');
  assert.match(await view.innerText(),/No interventions or holds/);
  await view.locator('.dp-open-manager').click();
  assert.equal(await view.locator('.dp-manager-record').count(),28);
  await reload(result);await press(7);
  for(const hours of [1,168,720]){
    await view.locator('.dp-tools select').selectOption(String(hours));
    await view.locator('.dp-brief').first().waitFor();assert.equal(productReads.at(-1),hours);
  }
  await press(1);
  productivityResponse=h=>({...result(h),conversation_id:900});
  await view.locator('.dp-tools button').first().click();
  await view.getByText('History unavailable',{exact:true}).waitFor();
  assert.equal(await view.locator('.dp-warning').count(),0);
  productivityResponse=h=>({...result(h),coverage:{partial:true,last:now,issues:['model_history']}});
  await view.locator('.dp-tools button').first().click();await view.locator('.dp-warning').first().waitFor();
  assert.match(await view.innerText(),/Partial history/);
  await view.locator('.dp-warning').first().click();
  await view.locator('.dp-body .dp-link').first().click();
  await locator('.ddd-role[open]').waitFor();
  await view.waitFor({state:'hidden'});
  assert.deepEqual(errors,[]);assert.deepEqual(mutations,[]);
  console.log('PASS DDD productivity · 8 sections including OB1 management · 29 roles · 6 warnings · four periods · scope change · replay · 320px to 1536px');
}
