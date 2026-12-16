import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {createRequire} from 'node:module';
const {chromium} = createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const origin = 'https://ddd.test';
const source = path => fs.readFile(new URL('../'+path,import.meta.url));
const assets = ['chat.css','chat-cognitive-presentation-v510.js','chat-cognitive-presentation-v510.css','chat-connection-diagnostics-v1.js',
  'chat-ddd-live-v1.js','chat-ddd-live-v1.css','chat-ddd-icons-v1.js','assets/ddd-agent-v1.webp'];
const body = new Map(await Promise.all(assets.map(async path => ['/'+path,await source(path)])));
const catalog = (await source('includes/agent-specialist-catalog-v1.php')).toString().split('$rows = [')[1].split('];')[0];
const labels = Object.fromEntries(Array.from(catalog.matchAll(/'([\w-]+)'=>\['([^']+)'/g),m=>[m[1],m[2]]));
assert.ok(Object.keys(labels).length>=24);
const html = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'+
  '<link rel="stylesheet" href="/chat.css"><link rel="stylesheet" href="/chat-cognitive-presentation-v510.css"><body><button id="chatAgentBriefButton">Brief</button>'+
  '<aside id="chatAgentBriefPopover" hidden><div data-agent-brief-content></div><footer></footer></aside>'+
  '<div id="chatThread" data-view="chat"><section id="chatLiveContext" hidden></section></div><form id="chatForm"><textarea id="chatInput"></textarea></form>'+
  '<script>window.cid=59;window.STONEFELLOW_CHAT={userId:7,agentId:2,mainFeedConversationId:59,workingAttentionBinding:"SECRET_BINDING"};'+
  'window.STONEFELLOW_AGENT_IDENTITY_V236={displayName:"Longfellow",agentId:2};'+
  'window.VP3_COGNITIVE_PRESENTATION_V510={debugCanvas:"/chat-ddd-live-v1.js?v=test",agentId:2,workingAttentionBinding:"SECRET_BINDING",initiativeRuntime:true,liveContext:true,specialistLabels:'+JSON.stringify(labels)+'};'+
  'window.STONEFELLOW_CHAT_CONTINUITY_V87={agentId:()=>2,conversationId:()=>cid,isReady:()=>true,isRestoring:()=>false,chatCanvasStatus:()=>({view:"chat",ready:true,renderedMessageIds:[77]})};'+
  'window.VP3AgentEyes={diagnostics:()=>({owner_user_id:7,agent_id:2,conversation_id:59})};window.VP3AgentMotion={diagnostics:()=>({enabled:false})};'+
  'window.VP3VoiceDiagnostics={snapshot:()=>({})};</script>'+
  '<script src="/chat-connection-diagnostics-v1.js"></script><script src="/chat-cognitive-presentation-v510.js"></script></body></html>';

const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined});
const page=await browser.newPage({viewport:{width:1536,height:1024},acceptDownloads:true,hasTouch:true});
page.setDefaultTimeout(5000);
const errors=[], reads=[], mutations=[];
let names=['tasks','research','education'], phase='Prepare morning briefing', expiry=47000, percent=75;
let fault=0, wrong=false, failAsset=false;
function snapshot() {
  const now=Date.now();
  const iso=offset=>new Date(now+offset).toISOString();
  return {agent_id:2,conversation_id:wrong ? 61 : 59,observed_at:iso(0),release:'aabbccddeeff',
    initiative:{agent_id:2,conversation_id:59,enabled:true,state:'running',reason:'reviewing',policy_revision:'a'.repeat(32),
      active_jobs:names.map((id,i)=>({id:'workflow:'+(i+1),specialist:id,expiresAt:now+expiry,kind:'preparation',
        step:phase,phase:'preparing',progress_percent:percent,at:iso(-3000-1000*i)})),
      latest_assessment_run:{status:'completed',at:iso(-6000)},last_assessment:{at:iso(-6000),outcome:'idle',run_id:8}},
    engagement:{gate:'ready',specialist_scan:{at:iso(-22000),specialists:Object.fromEntries(Object.keys(labels).map(id=>[id,{coverage:'ready'}]))},
      specialist_jobs:Object.fromEntries(names.map((id,i)=>[id,{action:phase,state:'working',phase:'preparing',run_id:i+1,at:iso(-3000-1000*i),expires_at:iso(expiry)}])),
      recent_posts:[{at:iso(-1200),message_id:77}],specialist_assignments:{gmail:{status:'queued',at:iso(-2300)}}}};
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
  const r=document.querySelector('.ddd-rail').getBoundingClientRect();
  const c=document.querySelector('.ddd-tile[data-id="'+key+'"]').getBoundingClientRect();
  return c.left>=r.left-1 && c.right<=r.right+1 && !!document.querySelector('[data-wire="energy-'+key+'"]');
},key);
const refresh=async()=>{
  const n=reads.length;
  await locator('[data-initiative-debug-refresh]').click();
  await page.waitForFunction(()=>!document.querySelector('[data-initiative-debug-refresh]')?.disabled);
  assert.ok(reads.length>n);
};
const settle=async n=>page.waitForTimeout(n);
async function measure() {
  return page.evaluate(()=>{
    const root=document.querySelector('.ddd-viz'), dialog=root.parentElement;
    const box=node=>node.getBoundingClientRect();
    const rail=box(root.querySelector('.ddd-rail'));
    const body=box(root.querySelector('.ddd-person'));
    const wires=[...root.querySelectorAll('.ddd-flow')].map(g=>{
      const id=g.dataset.wire.slice(7);
      const tile=box(root.querySelector('.ddd-tile[data-id="'+id+'"] .ddd-wave'));
      const p=g.querySelector('path'), start=p.getPointAtLength(0), end=p.getPointAtLength(p.getTotalLength());
      const x=tile.x+tile.width/2;
      return {id,visible:x>=rail.left&&x<=rail.right,aligned:Math.abs(start.x+box(root).x-x)<1,
        attached:end.x+box(root).x>=body.left&&end.x+box(root).x<=body.right&&end.y+box(root).y>body.y&&end.y+box(root).y<body.bottom};
    });
    const rects=[...root.querySelectorAll('.ddd-bubble')].map(box);
    const overlap=rects.some((r,i)=>rects.slice(i+1).some(s=>s.left<r.right&&s.right>r.left&&s.top<r.bottom&&s.bottom>r.top));
    const runtimeFits=[...root.querySelectorAll('.ddd-state span,.ddd-state b')].every(n=>n.scrollWidth<=n.clientWidth+1);
    return {width:innerWidth, runtimeFits, overflow:dialog.scrollWidth-dialog.clientWidth, height:dialog.scrollHeight-dialog.clientHeight,
      overlap, wires, joins:root.querySelectorAll('.ddd-lead').length,
      clipped:rects.some(r=>r.left<0||r.right>innerWidth||r.bottom>box(root.querySelector('.ddd-replay')).top)};
  });
}
page.on('pageerror',e=>{errors.push(e.message);console.error(e.stack);});
try {
  await page.addInitScript(()=>Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async text=>{window.report=text;}}}));
  await page.route(origin+'/**',async route=>{
    const request=route.request(), url=new URL(request.url());
    if(url.pathname==='/')return route.fulfill({contentType:'text/html',body:html});
    if(failAsset && url.pathname.includes(failAsset))return route.fulfill({status:404});
    if(body.has(url.pathname))return route.fulfill({contentType:url.pathname.endsWith('.webp')?'image/webp':url.pathname.endsWith('.css')?'text/css':'text/javascript',body:body.get(url.pathname)});
    if(request.method()==='POST') mutations.push(url.pathname);
    if(url.pathname==='/api/cognitive-presentation-v510.php'){
      if(url.searchParams.get('action')==='initiative_diagnostics'){
        reads.push(url);
        if(fault)return route.fulfill({status:fault,json:{ok:false,error:'SECRET_RESPONSE'}});
        return route.fulfill({json:{ok:true,diagnostics:snapshot()}});
      }
      return route.fulfill({json:{ok:true,state:{brief:{agent_name:'Longfellow',economics_usage:{available:true,known_cost_micros:80000}},
        live_context:{state:'quiet'}}}});
    }
    return route.fulfill({json:{ok:true,private:'SECRET_RESPONSE'}});
  });
  await page.goto(origin);
  await open();
  await locator('.ddd-viz').waitFor();
  await countWires(3);
  await page.waitForFunction(()=>document.querySelector('.ddd-person').naturalWidth>0);
  await settle(350);
  const sections=[];
  async function suite(name,run) {
    let count=0;
    const check=(value,message)=>{ assert.ok(value,name+' · '+message);count++; };
    await run(check);
    assert.equal(count,10,'Verification count for '+name);
    sections.push([name,count]);
    console.log('PASS '+name+' · '+count+'/10');
  }
  const dashboard=locator('.ddd-viz'),title=locator('.ddd-objective strong');
  const active=()=>locator('.ddd-tile[data-state=working]').count();
  const wires=()=>locator('.ddd-flow').count();
  const wireIds=()=>locator('.ddd-flow').evaluateAll(nodes=>nodes.map(n=>n.dataset.wire.slice(7)));
  const text=sel=>locator(sel).innerText();
  const draws=async()=>{await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));};
  const correct=stats=>stats.wires.every(w=>w.attached && w.aligned && w.visible);

  await suite('Data and objective',async check=>{
    check(reads.length===1 && reads[0].searchParams.get('conversation_id')==='59' && reads[0].searchParams.get('agent_id')==='2','exact scope');
    check(await text('.ddd-profile strong')==='Longfellow','owner agent name');
    check((await text('.ddd-fields')).includes('Main Feed'),'main feed');
    check((await text('.ddd-fields')).includes('59'),'current conversation');
    check((await text('.ddd-fields')).includes('Automated'),'mode');
    check(await title.innerText()===phase,'actual job');
    check(await locator('progress').evaluate(p=>p.value)===75,'progress');
    check((await text('.ddd-runtime')).includes('Verified'),'delivery');
    check((await text('.ddd-metrics')).includes('3 active specialists'),'active count');
    check((await text('.ddd-metrics')).includes('$0.08'),'ledger estimate');
  });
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
    check((await text('#initiativeDebugDetailTitle'))==='Coding','specialist diagnostics');
    await locator('.ddd-return').click();await locator('[data-initiative-debug-copy]').click();
    const copied=await page.evaluate(()=>window.report);
    check(/Initiative Debug/.test(copied) && copied.includes('Specialists in this build') && !/SECRET_/.test(copied),'safe clipboard report');
    const [download]=await Promise.all([page.waitForEvent('download'),locator('[data-initiative-debug-download]').click()]);
    check((await fs.readFile(await download.path(),'utf8')).includes('Specialists in this build'),'download report');
  });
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
    fault=0;wrong=true;phase='Wrong conversation';await refresh();
    check(!((await text('.ddd-viz')).includes(phase)) && await wires()===0,'reject different conversation');
    wrong=false;phase='Recovered';await refresh();await countWires(1);
    check(await title.innerText()==='Recovered','recovery');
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
  });
  await suite('Touch and connectivity',async check=>{
    failAsset='ddd-agent-v1.webp';
    await page.reload();await open();
    await page.waitForFunction(()=>document.querySelector('[data-initiative-debug-copy-status]')?.textContent.includes('unavailable'));
    check(await locator('[data-initiative-debug-connection]').isVisible(),'missing portrait fallback');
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
  assert.deepEqual(errors,[]);
  console.log('DDD_LIVE=PASS ('+sections.length+' sections, '+sections.reduce((n,s)=>n+s[1],0)+' checks)');
} finally { await browser.close(); }
