// Shipped heartbeat and DDD clients. Keep responses, focus edges and clock
// under fixture control to reproduce late, skipped and conflicting requests.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE||'playwright');
const files=['agent-activity-v94.js','chat-connection-diagnostics-v1.js'];
const scripts=new Map(files.map(file=>['/'+file,readFileSync(new URL('../'+file,import.meta.url),'utf8')]));
const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH||process.env.CHROMIUM_EXECUTABLE||undefined});
const errors=[];
try{
  const context=await browser.newContext();
  const start=new Date('2026-12-20T00:00:00Z');
  await context.clock.install({time:start});
  await context.clock.setFixedTime(start);
  await context.clock.pauseAt(start);
  await context.route('**/*',route=>{
    const path=new URL(route.request().url()).pathname;
    if(scripts.has(path))return route.fulfill({contentType:'application/javascript',body:scripts.get(path)});
    if(path!=='/chat.php')return route.abort();
    return route.fulfill({contentType:'text/html',body:`<!doctype html><meta charset="utf-8"><textarea id="chatInput"></textarea>
      <script src="/chat-connection-diagnostics-v1.js"></script><script src="/agent-activity-v94.js"></script>`});
  });
  async function open(focus,random,responses){
    const page=await context.newPage();
    page.on('pageerror',error=>errors.push(error.message));
    await page.addInitScript(({focus,random,responses})=>{
      Math.random=()=>random;
      window.cid=15;window.calls=[];window.beacons=[];window.responses=responses;
      Object.defineProperty(document,'hidden',{get:()=>!focus});
      document.hasFocus=()=>focus;
      window.setFocus=value=>{
        focus=value;document.dispatchEvent(new Event('visibilitychange'));window.dispatchEvent(new Event(focus?'focus':'blur'));
      };
      window.STONEFELLOW_CHAT={userId:1,agentId:9,workingAttentionBinding:'PRIVATE_BINDING'};
      window.STONEFELLOW_ACTIVITY={csrf:'PRIVATE_CSRF',endpoint:'/api/agent-activity-v94.php',surface:'chat'};
      window.STONEFELLOW_CHAT_CONTINUITY_V87={isReady:()=>true,agentId:()=>9,conversationId:()=>cid};
      navigator.sendBeacon=(_,data)=>{beacons.push(JSON.parse(data.get('context')));return true;};
      window.fetch=async(url,options)=>{
        const payload=JSON.parse(options.body);
        calls.push({...payload,at:Date.now(),binding:options.headers['X-VP3-Working-Attention']});
        let result=responses.shift()||'saved';
        if(result==='hold')result=await new Promise(resolve=>window.release=resolve);
        const status=['activity_busy','activity_changed'].includes(result)?409:result==='activity_unavailable'?503:200;
        const headers={'Server-Timing':'vp3_owner;dur=24, vp3_hold;dur=5',
          'X-VP3-Owner-Source':status===200?'heartbeat':'PRIVATE_WRONG_SOURCE',
          'X-VP3-Owner-Overlap':random===0.5?'job':'PRIVATE_WRONG_HOLDER',
          'Retry-After':status===503?'6':'2','X-VP3-Activity-Issue':result};
        const data=status===200?{ok:true,owner_user_id:1,server_time_ms:Date.now(),
          ...(result==='legacy'?{}:{activity_saved:result==='saved'})}:{ok:false,code:result,error:'PRIVATE_ERROR'};
        return new Response(JSON.stringify(data),{status,headers});
      };
    },{focus,random,responses});
    await page.goto('https://chat-heartbeat.test/chat.php');
    return page;
  }
  const calls=page=>page.evaluate(()=>window.calls);
  const lines=page=>page.evaluate(()=>VP3ChatConnectionDiagnosticsV1.snapshot({includeFeatures:true}).processLines.join('\n'));
  const active=await open(true,0.5,['activity_busy','activity_unavailable','skipped','saved']);
  const second=await open(false,0.1,['activity_busy','skipped']);
  const third=await open(false,0.9,['activity_busy','skipped']);
  const tabs=[active,second,third];
  const counts=()=>Promise.all(tabs.map(async page=>(await calls(page)).length));
  await active.evaluate(()=>{
    for(let i=0;i<30;i++)document.dispatchEvent(new KeyboardEvent('keydown',{key:'x'}));
    window.dispatchEvent(new Event('vp3:chat-context-ready'));
    return StonefellowAgentActivity.refreshCoreContext();
  });
  await context.clock.runFor(2199);
  assert.deepEqual(await counts(),[1,1,1]);
  assert.match(await lines(active),/activity_busy.*consecutive failures 1/);
  assert.match(await lines(active),/overlapping local holder · job.*account row lock wait 24 ms/);
  assert.match(await lines(second),/blocker unconfirmed/);
  await context.clock.runFor(1);
  assert.match(await lines(active),/activity_unavailable.*consecutive failures 2.*next check in 6400 ms/);
  await context.clock.runFor(6400);
  assert.match(await lines(active),/skipped.*consecutive failures 2.*last foreground save unconfirmed/);
  await context.clock.runFor(29500);
  assert.deepEqual(await counts(),[4,1,1]);
  assert.match(await lines(active),/saved.*consecutive failures 0.*peak 2.*last recovery 38100 ms/);
  assert.match(await lines(active),/first owner lock in this request · heartbeat.*cumulative owner hold 5 ms/);
  assert.match(await lines(active),/Chat heartbeat HTTP 409.*activity_busy 1/);
  await context.clock.runFor(7900);assert.deepEqual(await counts(),[4,2,1]);
  await context.clock.runFor(8000);assert.deepEqual(await counts(),[4,2,2]);
  const packets=await Promise.all(tabs.map(calls));
  assert.equal(new Set(packets.map(rows=>rows[0].context.activity_tab)).size,3);
  for(const rows of packets)for(const [index,row] of rows.entries()){
    assert.equal(row.binding,'PRIVATE_BINDING');assert.equal(row.context.activity_sequence,index+1);
    assert.equal(row.context.activity_observed_at,row.at);
  }
  for(const page of tabs)assert.doesNotMatch(await lines(page),/PRIVATE_/);
  console.log('PASS three tabs, independent cadence, fresh observations and confirmed DDD recovery after 409, 503 and a fenced snapshot');
  await active.evaluate(()=>setFocus(false));
  await second.evaluate(()=>{responses.push('legacy');setFocus(true);});
  assert.deepEqual(await counts(),[5,3,2]);
  assert.equal((await calls(active)).at(-1).context.chat_focused,false);
  assert.equal((await calls(second)).at(-1).context.chat_focused,true);
  assert.match(await lines(second),/unconfirmed.*last foreground save unconfirmed/);
  await second.evaluate(()=>{responses.push('hold','activity_busy');void StonefellowAgentActivity.refreshCoreContext();});
  await second.evaluate(()=>{
    window.dispatchEvent(new Event('stonefellow:chat-context-changing'));cid=22;
    window.dispatchEvent(new Event('vp3:chat-context-ready'));release('saved');
  });
  assert.equal((await calls(second)).at(-1).context.conversation_id,22);
  assert.match(await lines(second),/activity_busy.*consecutive failures 1.*last foreground save unconfirmed/);
  await context.clock.runFor(2040);
  assert.match(await lines(second),/last recovery 2040 ms/);
  await second.evaluate(()=>{responses.push('activity_changed');return StonefellowAgentActivity.refreshCoreContext();});
  assert.match(await lines(second),/activity_changed.*stopped/);
  const stopped=(await calls(second)).length;
  await second.evaluate(()=>{window.dispatchEvent(new Event('pageshow'));setFocus(true);});
  await active.evaluate(()=>{responses.push('activity_busy');setFocus(true);});
  for(const page of [active,third])await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
  const before=await counts();
  await context.clock.runFor(150000);
  assert.deepEqual(await counts(),before);assert.equal(before[1],stopped);
  for(const page of [active,third]){
    const beacons=await page.evaluate(()=>window.beacons);
    assert.equal(beacons.length,1);assert.equal(beacons[0].visible,false);assert.equal(beacons[0].chat_focused,false);
    assert.equal(beacons[0].activity_sequence,(await calls(page)).length+1);
  }
  assert.deepEqual(errors,[]);
  console.log('PASS focus handoff, late conversation response, stale binding retirement, departure beacons and no polling after close');
}finally{await browser.close();}
