import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFile} from 'node:fs/promises';

// Browser permissions and push service are fakes. Exercise actual trusted taps,
// status API actions, the shipped panel and its responsive CSS in Chromium.
export async function testMainPanel(browser,scenario="normal"){
  const script=await readFile(new URL('../../main-feed-push-v1.js',import.meta.url),'utf8');
  const style=await readFile(new URL('../../chat-notifications-drawer-v240.css',import.meta.url),'utf8');
  const page=await browser.newPage({viewport:{width:360,height:640}});
  const actions=[],errors=[];
  let failures=0;
  const dropped=new Set();
  const unsaved=scenario==='unsaved';
  const delayed=scenario==='delayed';
  const personal=scenario==='owner-pwa';
  const phone={ref:'1'.repeat(32),version:'2'.repeat(32),agent:'Longfellow',label:'Dave',enabled:false,reason:'off'};
  const commitWithoutReply=scenario==='disconnect';
  const congested=scenario==='congestion';
  const id='1'.repeat(32);
  const state={ok:true,expanded:true,preview:false,subscribed:false,result:null,installation:null,
    test_at:0,state:'ready',application_server_key:'A'.repeat(87),key_id:'test'};
  page.on('pageerror',err=>errors.push(err.message));
  page.setDefaultTimeout(5000);
  await page.route('https://vp3.test/**',async route=>{
    const request=route.request();
    if(request.url().endsWith('/chat.php')){
      return route.fulfill({contentType:'text/html',body:'<!DOCTYPE html><meta charset="utf-8"><style>'+style+
        '</style><button id="chatNotificationButton">Alerts</button><aside hidden><header class="chat-notification-drawer-head"></header></aside>'});
    }
    if(!request.url().endsWith('/api/main-feed-push-v1.php'))return route.abort();
    const input=request.postDataJSON();
    actions.push(input.action);
    if(failures>0&&input.action==='status'){failures--;return route.fulfill({status:503,body:'Unavailable'});}
    assert.equal(input.owner,7);assert.equal(input.csrf,'fixture');
    if(personal){
      if(input.action.startsWith('phone_')){
        assert.equal(input.phone,phone.ref);assert.equal(input.version,phone.version);
        if(input.action==='phone_test'){
          assert.equal(phone.enabled,true);
          phone.test={age:0,stage:'accepted',trace:createHash('sha256').update(input.request_id).digest('hex').slice(0,12)};
          return route.abort('connectionreset');
        }
        phone.enabled=input.action==='phone_enable';
        phone.version='3'.repeat(32);
        phone.reason=phone.enabled?'ready':'off';
        if(!phone.enabled)delete phone.test;
        return route.fulfill({json:{ok:true,owner_phones:[phone]}});
      }
      assert.equal(input.action,'status');
      state.owner_phones=[phone];
      state.routes={available:true,owner_phones:1,browsers:0,phones:1,registered:1,
        authorized:0,off:0,renew:1,wrong_agent:0,companions:{
          phones:0,registered:0,authorized:0,off:0,renew:0,wrong_agent:0}};
    }
    if(input.action==='enable'||input.action==='restore')Object.assign(state,{subscribed:true,installation:id,restore:null});
    if((unsaved||delayed)&&input.action==='test')return route.abort('connectionreset');
    if(input.action==='test'){assert.equal(input.installation,id);state.result='queued';state.test_at=Math.floor(Date.now()/1000);}
    if(input.action==='preview'){assert.equal(input.installation,id);state.preview=input.preview;}
    if(input.action==='disable')Object.assign(state,{subscribed:false,installation:null,result:null});
    if(commitWithoutReply&&['enable','test'].includes(input.action)&&!dropped.has(input.action)){
      dropped.add(input.action);
      return route.abort('connectionreset');
    }
    await route.fulfill({json:state});
  });
  try{
    await page.goto('https://vp3.test/chat.php');
    await page.evaluate(()=>{
      window.STONEFELLOW_NOTIFICATION_DRAWER={mainPush:true,userId:7,csrf:'fixture'};
      let sub=null;
      window.asks=0;window.registrations=0;
      window.dropEndpoint=()=>{sub=null;};
      window.Notification={permission:'default',async requestPermission(){window.asks++;return this.permission='granted';}};
      window.PushManager=class{};
      const worker={scope:location.href,active:{scriptURL:new URL('./main-feed-worker-v1.js',location.href).href},
        pushManager:{async getSubscription(){return sub;},async subscribe(){
          return sub={endpoint:'https://push.invalid/fixture',toJSON(){return {endpoint:this.endpoint};},async unsubscribe(){sub=null;}};
        }}};
      Object.defineProperty(navigator,'serviceWorker',{value:{
        getRegistration:async()=>window.registrations?worker:undefined,
        register:async()=>{
          window.registrations++;
          const active=worker.active;
          worker.active=null;worker.installing=active;
          setTimeout(()=>{worker.active=active;worker.installing=null;},140);
          return worker;
        },
        ready:new Promise(()=>{})
      }});
    });
    if(congested){
      await page.evaluate(()=>{
        window.STONEFELLOW_CHAT={userId:7,agentId:0,mainFeedConversationId:56,workingAttentionBinding:'owner'};
      });
      await page.addScriptTag({content:await readFile(new URL('../../chat-startup-requests-v1.js',import.meta.url),'utf8')});
    }
    await page.addScriptTag({content:script});
    if(congested){
      // A pending startup status read is cancelled when the owner opens the panel
      // during Chat navigation. No status read has reached the server yet.
      await page.waitForFunction(()=>window.VP3ChatStartupRequestsV1.snapshot().queued===1);
      await page.evaluate(()=>{
        const a=document.querySelector('aside');a.hidden=false;window.VP3MainPushOpenV1(a);
      });
      await page.getByText('Turn on',{exact:true}).waitFor({timeout:1600});
      assert.deepEqual(actions,['status']);
      assert.equal(await page.evaluate(()=>window.asks),0);
      console.log('PASS Main Feed opens during a pending startup queue without another permission prompt');
      return;
    }
    await page.locator('[data-main-alert-check]').waitFor();
    assert.deepEqual(actions,['status']);
    assert.equal(await page.evaluate(()=>window.VP3MainPushHealthV1().reason),'permission');
    assert.equal(await page.evaluate(()=>window.asks),0);
    const open=()=>page.evaluate(()=>{const a=document.querySelector('aside');a.hidden=false;window.VP3MainPushOpenV1(a);});
    await open();
    if(personal){
      const pwa=page.getByRole('region',{name:'Dave · Owner phone'});
      await pwa.getByRole('button',{name:'Turn on',exact:true}).click();
      await pwa.getByText('Longfellow · On').waitFor();
      await pwa.getByRole('button',{name:'Send test'}).click();
      await pwa.getByText(/Last phone test · Push service accepted · device unconfirmed/).waitFor();
      assert.equal(actions.filter(v=>v==='phone_test').length,1);
      assert.equal(await page.evaluate(()=>window.asks+window.registrations),0);
      assert.equal(await page.getByText(/Phone Tracking|Renew Inbox/).count(),0);
      assert.equal(await page.evaluate(()=>window.VP3MainPushHealthV1().ownerPhones[0].test),'accepted');
      assert.ok(await page.evaluate(()=>document.body.scrollWidth<=innerWidth));
      await pwa.getByRole('button',{name:'Turn off'}).click();
      await pwa.getByText('Longfellow · Off').waitFor();
      assert.deepEqual(actions.filter(v=>v!=='status'),['phone_enable','phone_test','phone_disable']);
      console.log('PASS Owner phone controls survive a lost test response without a browser subscription or Inbox mutation');
      return;
    }
    await page.getByText('Turn on',{exact:true}).waitFor();
    assert.equal(await page.evaluate(()=>window.registrations),0,'loading Chat and checking status cannot install a worker');
    await page.getByText('Turn on',{exact:true}).click();
    const preview=page.getByRole('checkbox');
    await preview.waitFor();
    assert.equal(await preview.isChecked(),false);
    assert.equal(await page.evaluate(()=>window.asks),1);
    assert.equal(await page.evaluate(()=>window.registrations),1,'only an explicit Turn on installs the worker');
    await preview.check();
    await page.waitForFunction(()=>!document.querySelector('input').disabled);
    assert.equal(state.preview,true);
    assert.equal(await page.evaluate(()=>document.body.scrollWidth<=innerWidth),true);
    if(delayed){
      Object.assign(state,{test_at:1700000000,result:'shown',last_test:{stage:'shown',age:300}});
      await open();await page.getByText(/Last test · 5 min ago/).waitFor();
    }
    await page.getByText('Send test',{exact:true}).click();
    if(unsaved||delayed){
      await page.getByText(/Check the last test before sending again/).waitFor();
      assert.equal(actions.filter(x=>x==='test').length,1);
      assert.equal(actions.at(-1),'status');
      assert.equal(await page.evaluate(()=>window.VP3MainPushTransportV1().some(item=>item.state==='verified')),false);
      assert.equal(await page.getByText('Send test',{exact:true}).isDisabled(),true);
      if(delayed){
        assert.equal(await page.evaluate(()=>window.VP3MainPushHealthV1().stage),'');
        Object.assign(state,{test_at:1700000300,result:'shown',last_test:{stage:'shown',age:33}});
        await page.getByText(/Last test · 33s ago/).waitFor();
        assert.ok(await page.evaluate(()=>window.VP3MainPushTransportV1().some(item=>item.action==='test'&&item.state==='verified')));
        assert.deepEqual(actions.slice(actions.indexOf('test')),['test','status','status']);
        console.log('PASS A late commit after the first status check replaces an older receipt without a second Send test');
      }
      console.log('PASS A missing test acknowledgement does not claim success or send twice');
      return;
    }
    await page.getByText(/Test queued/).waitFor();
    assert.equal(await page.getByText('Send test',{exact:true}).isDisabled(),true);
    if(commitWithoutReply){
      assert.deepEqual([...dropped],['enable','test']);
      for(const action of dropped)assert.equal(actions.filter(x=>x===action).length,1);
      assert.ok(await page.evaluate(()=>caches.keys().then(k=>k.some(v=>v.startsWith('vp3-main-on:')))));
      const trail=await page.evaluate(()=>window.VP3MainPushTransportV1());
      assert.doesNotMatch(JSON.stringify(trail),/push.invalid|fixture|1{32}/);
      assert.ok(trail.some(item=>item.action==='enable'&&item.state==='verified'));
      assert.ok(trail.some(item=>item.action==='test'&&item.state==='verified'));
      console.log('PASS Lost enrollment and test replies recovered by readback with exactly one write each');
      return;
    }
    Object.assign(state,{result:'shown',display_seconds:2});await open();
    await page.getByText(/Browser receipt \+2s/).waitFor();
    await page.getByText(/Tap the test notification to verify opening/).waitFor();
    Object.assign(state,{result:'opened'});await open();
    await page.getByText(/Main Feed test opened on this device/).waitFor();
    Object.assign(state,{result:'accepted',last_test:{stage:'opened',age:75}});await open();
    await page.getByText(/Last test · 1 min ago · Main Feed test opened on this device/).waitFor();
    assert.deepEqual(await page.evaluate(()=>window.VP3MainPushHealthV1()),{checked:true,subscribed:true,stage:'opened',seconds:75});
    Object.assign(state,{result:'expired_before_pickup',push_debug:{at:1700000600,worker_at:1699999999},
      last_test:{stage:'expired_before_pickup',age:600,created:1700000000,worker_at:1699999999,attempts:0}});
    await open();
    await page.getByText(/Expired before pickup. No delivery attempt was made/).waitFor();
    const summary=await page.evaluate(()=>window.VP3MainPushDiagnosticsV1().summary);
    assert.match(summary.join('\n'),/Expired before pickup.*0 attempts.*Last scheduled worker check/);
    assert.equal(await page.getByText('Send test',{exact:true}).isDisabled(),false);
    delete state.push_debug;
    Object.assign(state,{result:'accepted',last_test:{stage:'opened',age:75}});
    assert.equal(actions.filter(value=>value==='test').length,1);
    state.routes={available:true,agent:'Longfellow',phones:1,registered:1,authorized:0,off:0,renew:0,wrong_agent:0,browsers:1,
      last:{kind:'image_ready',age:11,outcome:'shown'}};
    failures=1;await open();
    await page.getByText(/Longfellow · 1 Main Feed subscription · 0 of 1 paired phones/).waitFor();
    await page.getByText(/approve Inbox access for Longfellow/).waitFor();
    assert.equal(await page.getByRole('link',{name:'Phone Tracking → Permissions'}).getAttribute('href'),'https://vp3.test/phone-tracking.php');
    const health=await page.evaluate(()=>window.VP3MainPushHealthV1());
    assert.equal(health.routes.authorized,0);assert.match(health.routes.last,/Image Generator/);
    assert.ok(!JSON.stringify(health).includes('Longfellow'));
    assert.equal(await page.evaluate(()=>document.body.scrollWidth<=innerWidth),true);
    state.routes.devices=[{channel:'phone',label:'Private handset',agent:'Longfellow',approval:'device',
      registered:true,notifications:true,inbox:true,reason:'deferred',activity_route:'brief',draft_route:'now',
      activity:[{kind:'gmail_arrival',stage:'accepted',trace:'af09000123',created:1700000000,accepted:1700000001}],
      test:{kind:'test',stage:'shown'}}];
    await open();
    await page.locator('summary').filter({hasText:'Private handset'}).click();
    await page.getByText(/Gmail #af09000123/).waitFor();
    await page.getByText(/Activity briefing/).waitFor();
    assert.equal(await page.evaluate(()=>document.body.scrollWidth<=innerWidth),true);
    const debug=JSON.stringify(await page.evaluate(()=>window.VP3MainPushHealthV1()));
    assert.match(debug,/af09000123/);assert.doesNotMatch(debug,/Longfellow|Private handset|push.invalid/);
    Object.assign(state.routes,{feed_scope:'original',wrong_agent:1});
    Object.assign(state.routes.devices[0],{agent_scope:'named',reason:'wrong_agent'});
    await open();
    await page.locator('summary').filter({hasText:/Main Feed uses the original Chat/}).waitFor();
    assert.equal(await page.getByRole('link',{name:'Phone Tracking → Permissions'}).getAttribute('href'),'https://vp3.test/phone-tracking.php?section=access');
    assert.doesNotMatch(await page.locator('aside').innerText(),/different agent is selected/i);
    await page.evaluate(()=>window.dropEndpoint());
    Object.assign(state,{subscribed:false,restore:id});
    await open();await page.getByText('Turn off',{exact:true}).waitFor();
    await page.waitForFunction(()=>!document.querySelector('input').disabled);
    assert.equal(actions.filter(x=>x==='restore').length,1,'recovery reuses existing consent');
    assert.equal(await page.evaluate(()=>window.asks),1);
    failures=2;await open();
    await page.getByText(/HTTP 503/).waitFor();
    state.routes.authorized=1;
    await page.getByText('Check again',{exact:true}).click();
    await page.getByText(/1 of 1 paired phones/).waitFor();
    assert.equal(actions.filter(x=>x==='test').length,1);
    state.state='worker_unavailable';await open();
    await page.getByText(/No recent notification worker/).waitFor();
    assert.equal(await page.getByText('Send test',{exact:true}).isDisabled(),true);
    await page.getByText('Turn off',{exact:true}).click();
    await page.getByText('Turn on',{exact:true}).waitFor();
    assert.equal(actions.at(-1),'disable');
    assert.equal(await page.evaluate(()=>window.registrations),1,'subsequent checks reuse the existing registration');
    assert.equal(await page.evaluate(()=>caches.keys().then(keys=>keys.filter(k=>k.startsWith('vp3-main-')).length)),0);
    assert.deepEqual(errors,[]);
    console.log('PASS Main Feed owner panel, explicit opt-in, preview privacy, test, stale worker, 360px layout, disable');
  }finally{await page.close();}
}
