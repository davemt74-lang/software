import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';

// Browser permissions and push service are fakes. Exercise actual trusted taps,
// status API actions, the shipped panel and its responsive CSS in Chromium.
export async function testMainPanel(browser){
  const script=await readFile(new URL('../../main-feed-push-v1.js',import.meta.url),'utf8');
  const style=await readFile(new URL('../../chat-notifications-drawer-v240.css',import.meta.url),'utf8');
  const page=await browser.newPage({viewport:{width:360,height:640}});
  const actions=[],errors=[];
  let failures=0;
  const id='1'.repeat(32);
  const state={ok:true,expanded:true,preview:false,subscribed:false,result:null,installation:null,
    state:'ready',application_server_key:'A'.repeat(87),key_id:'test'};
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
    if(input.action==='enable'||input.action==='restore')Object.assign(state,{subscribed:true,installation:id,restore:null});
    if(input.action==='test'){assert.equal(input.installation,id);state.result='queued';}
    if(input.action==='preview'){assert.equal(input.installation,id);state.preview=input.preview;}
    if(input.action==='disable')Object.assign(state,{subscribed:false,installation:null,result:null});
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
    await page.addScriptTag({content:script});
    await page.locator('[data-main-alert-check]').waitFor();
    assert.deepEqual(actions,['status']);
    assert.equal(await page.evaluate(()=>window.VP3MainPushHealthV1().reason),'permission');
    assert.equal(await page.evaluate(()=>window.asks),0);
    const open=()=>page.evaluate(()=>{const a=document.querySelector('aside');a.hidden=false;window.VP3MainPushOpenV1(a);});
    await open();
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
    await page.getByText('Send test',{exact:true}).click();
    await page.getByText(/Test queued/).waitFor();
    assert.equal(await page.getByText('Send test',{exact:true}).isDisabled(),true);
    Object.assign(state,{result:'shown',display_seconds:2});await open();
    await page.getByText(/Browser receipt \+2s/).waitFor();
    await page.getByText(/Tap the test notification to verify opening/).waitFor();
    Object.assign(state,{result:'opened'});await open();
    await page.getByText(/Main Feed test opened on this device/).waitFor();
    Object.assign(state,{result:'accepted',last_test:{stage:'opened',age:75}});await open();
    await page.getByText(/Last test · 1 min ago · Main Feed test opened on this device/).waitFor();
    assert.deepEqual(await page.evaluate(()=>window.VP3MainPushHealthV1()),{checked:true,subscribed:true,stage:'opened',seconds:75});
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
