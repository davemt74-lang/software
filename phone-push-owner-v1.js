(() => {
  'use strict';
  // Both Phone Tracking and private Chat use the same verification path.
  // Keep an uncertain send's request ID until the exact test is terminal.
  const attempts=new Map(), running=new Set();
  window.VP3PhoneAssistanceV1=async({host,request,id,action,scope={},current,resume=false,saved=null,remember=()=>{}})=>{
    const validId=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
    const finish=()=>{remember(null);if(action==='test')attempts.delete(id);};
    const node=(tag,value)=>{const el=document.createElement(tag);el.textContent=value;return el;};
    const output=node('div',''),status=node('p','Checking this connection…');
    status.setAttribute('role','status');
    host.replaceChildren(status,output);
    const active=()=>status.isConnected&&!document.hidden&&current();
    const stamp=at=>new Date(at*1000).toLocaleString();
    const read=async(fields={})=>{
      const r=await request('phone_assist',{device_id:id,...scope,...fields});
      if(r?.device_id!==id||!Array.isArray(r.history)||!r.features)throw Error();
      return r;
    };
    const pause=ms=>new Promise(resolve=>setTimeout(resolve,ms));
    function show(r){
      output.replaceChildren();
      const details=node('details','');
      details.append(node('summary','Connection checks'));
      for(const value of Object.values(r.features))details.append(node('p',value));
      if(action==='check')details.open=true;
      output.append(details);
      if(action!=='history')return;
      const list=node('ol','');
      for(const item of r.history){
        const state=({open:'Open',verified:'Recovery verified',changed:'Cause changed',unverified:'Awaiting a fresh check'})[item.state];
        list.append(node('li',stamp(item.opened)+' · '+item.issue+' '+state+(item.ended?' '+stamp(item.ended):'')));
      }
      output.append(list.children.length?list:node('p','No recorded incidents in the last 30 days.'));
    }
    let ownsTest=false;
    try{
      if(action==='test'){
        if(running.has(id)){status.textContent='A test is already in progress for this phone.';return;}
        running.add(id);ownsTest=true;
      }
      if(resume&&(!saved||saved.until<=Date.now()))return;
      let r=await read({recheck:action==='check'&&!resume});
      if(!active())return;
      if(action==='history'){
        status.textContent=r.name+' · Connection incidents · Up to 24 recent entries';show(r);return;
      }
      if(action==='check'){
        const challenge=r.check_id;
        if(resume&&(!validId(saved.challenge)||saved.challenge!==challenge)){
          finish();status.textContent='The earlier check has expired or changed. Check again.';return;
        }
        if(!resume&&validId(challenge))remember({challenge,until:Date.now()+120000});
        show(r);
        status.textContent=r.summary+' Waiting for a fresh check from the phone…';
        for(let i=0;i<10&&challenge&&!r.checked;i++){
          await pause(2500);if(!active())return;
          r=await read();if(!active())return;
          if(r.check_id!==challenge){finish();status.textContent='A newer check has started. Check again for the latest result.';return;}
        }
        show(r);
        if(r.checked)finish();
        status.textContent=r.name+' · '+r.connection+' '+(r.checked?'Phone responded at '+stamp(r.checked)+'. Review the checks below.':
          'Fresh checks are still unconfirmed. Open VP3 Phone, then check again.');
        return;
      }
      if(action!=='test')return;
      if(!r.can_test){if(!r.notifications_enabled)finish();status.textContent=r.name+' · Test paused. '+r.features.notifications;return;}
      const sub=r.subscription_revision,config=r.config_revision;
      let intent=saved||attempts.get(id);
      if(!intent||!validId(intent.key)||intent.until<=Date.now()||intent.sub!==sub||intent.config!==config){
        if(resume){finish();status.textContent='Test settings changed. Check again.';return;}
        const key=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
        intent={sub,config,key,until:Date.now()+600000};
      }
      attempts.set(id,intent);
      if(!validId(intent.ref)&&resume){
        const pending=await read({test_request_id:intent.key});
        if(!active())return;
        if(!validId(pending.test_ref)){
          status.textContent='Test unconfirmed. Tap again to retry the same request.';return;
        }
        intent.ref=pending.test_ref;
      }
      if(!validId(intent.ref)){
        remember(intent);
        status.textContent='Requesting one test notification for '+r.name+'…';
        const response=await request('push_test_owner',{device_id:id,subscription_revision:sub,config_revision:config,
          confirmed:true,request_id:intent.key});
        if(response.device_id!==id||!/^[a-f0-9]{32}$/.test(response.test?.event_ref||''))throw Error();
        intent.ref=response.test.event_ref;
      }
      remember(intent);
      for(let i=0;i<=18&&active();i++){
        if(i)await pause(5000);
        if(!active())return;
        r=await read({event_ref:intent.ref});
        if(!active())return;
        const prefix=r.name+' · ';
        if(r.test==='opened'){
          status.textContent=prefix+'Test opened in VP3 Phone.';
          finish();return;
        }
        if(r.test==='shown'){
          status.textContent=prefix+'The browser accepted this test. Display on the phone is unconfirmed. '+
            (i===18?'No opening confirmed. Tap again to recheck this test.':'Tap this test on the phone to verify opening.');
          continue;
        }
        if(!['queued','accepted','retry'].includes(r.test)){
          status.textContent=prefix+({display:'The phone could not display this test.',uncertain:'Test outcome is uncertain.',
            expired:'The test expired.',cancelled:'The test was cancelled.',failed:'The test failed.',rejected:'The push service rejected this test.',
            subscription:'The subscription expired.'}[r.test]||'This test is unavailable for the current settings.')+' '+r.features.notifications;
          if(r.test)finish();return;
        }
        status.textContent=prefix+(r.test==='accepted'?'Push service accepted this test. ':r.test==='retry'?'Waiting to retry. ':'Test queued. ')+
          (i===18?'Display is unconfirmed. Tap again to check the same test.':'Waiting for the browser receipt…');
      }
    }catch(error){
      if(active())status.textContent=error.status===503?'Phone troubleshooting is unavailable. Check Database Upgrade.':
        error.status===409?'Phone settings changed. Refresh this check.':action==='test'?'Test unconfirmed. Tap again to check the same request.':
        'This connection could not be verified. Reopen the phone in Phone Tracking.';
    }finally{if(ownsTest)running.delete(id);}
  };
  window.VP3PhonePushOwnerV1=({host,request})=>{
    if(!host)return null;
    let device=null,available=false,generation=0,busy=false,status=null,checkedAt=0,intent=null,notice='';
    const make=(tag,text)=>{const node=document.createElement(tag);if(text)node.textContent=text;return node;};
    const title=make('h3','PWA notifications'),health=make('p'),send=make('button','Send test PWA notification'),refresh=make('button','Refresh notification status'),report=make('button','Copy notification health'),feedback=make('p'),history=make('div'),historyDetails=make('details'),historySummary=make('summary','View notification history'),actions=make('div');
    for(const b of [send,refresh,report])b.type='button';feedback.setAttribute('role','status');
    actions.className='phone-command-row';actions.append(send,refresh,report);historyDetails.append(historySummary,history);
    const incidents=make('details'),log=make('div'),again=make('button','Recheck connection');
    again.type='button';
    incidents.append(make('summary','Connection incident history'),again,log);
    host.append(title,health,actions,feedback,historyDetails,incidents);
    const slot=id=>'vp3-phone-owner-v1/'+id;
    const testSlot=id=>'vp3-phone-test-v1/'+id;
    function saveAttempt(id,value){
      try{if(value)localStorage.setItem(testSlot(id),JSON.stringify(value));else localStorage.removeItem(testSlot(id));}catch{}
    }
    function restoreAttempt(id,data){
      let stored;
      try{stored=JSON.parse(localStorage.getItem(testSlot(id)));}catch{return null;}
      if(!stored)return null;
      const event=data.history.items.find(item=>item.kind==='test'&&item.event_ref===stored.event_ref);
      if(!data.enabled||!data.subscribed||stored.sub!==data.subscription_revision||stored.config!==data.delivery.revision||
          !(stored.until>Date.now()&&stored.until<=Date.now()+600000)||!/^[a-f0-9]{32}$/.test(stored.request_id||'')||
          event&&(event.opened_epoch||event.client_observed_epoch||['failed','cancelled','expired','uncertain'].includes(event.state))){
        saveAttempt(id,null);return null;
      }
      return stored;
    }
    function savedCheck(id){
      try{const value=JSON.parse(localStorage.getItem(slot(id)));if(value?.until>Date.now()&&value.until<=Date.now()+120000)return value;
        localStorage.removeItem(slot(id));}catch{}
      return null;
    }
    function inspect(action){
      if(!incidents.open||!available||!device||document.hidden)return;
      const held=generation,id=device.id;
      const saved=action==='history'&&savedCheck(id);
      void window.VP3PhoneAssistanceV1({host:log,request,id,action:saved?'check':action,saved,resume:!!saved,
        remember:value=>{try{if(value)localStorage.setItem(slot(id),JSON.stringify(value));else localStorage.removeItem(slot(id));}catch{}},
        current:()=>incidents.open&&generation===held&&device?.id===id});
    }
    incidents.addEventListener('toggle',()=>inspect('history'));
    again.addEventListener('click',event=>{if(event.isTrusted)inspect('check');});
    const stamp=epoch=>Number.isSafeInteger(epoch)&&epoch>0?new Date(epoch*1000).toLocaleString():'';
    function testSummary(test){
      if(!test)return 'No test in recent notification history.';
      const parts=[test.stage==='not_shown'?'The phone could not show the alert':test.stage==='shown'?'Browser accepted · display unconfirmed':test.stage];
      if(Number.isSafeInteger(test.attempts))parts.push(test.attempts+' delivery attempt'+(test.attempts===1?'':'s'));
      if(test.reason)parts.push(test.reason);
      if(test.stage==='not_shown'&&test.explanation)parts.push(test.explanation);
      if(stamp(test.retry_at))parts.push('Next retry '+stamp(test.retry_at));
      if(test.stage==='queued'&&stamp(test.expires_epoch))parts.push('Test expires '+stamp(test.expires_epoch));
      return parts.join(' · ');
    }
    function issue(){
      if(!status)return 'Checking notification setup…';
      if(status.upgrade_required)return 'Run Database Upgrade to enable notification delivery.';
      if(!status.enabled)return 'Notifications are Off for this connection. Enable them on the phone to receive alerts.';
      if(status.delivery?.state==='upgrade_required')return 'Run Database Upgrade to enable notification delivery.';
      if(status.delivery?.state==='credential_unavailable')return 'The protected notification key is unavailable. Ask the administrator to check Admin → Phone.';
      if(status.enrollment_enabled===false&&!status.subscribed)return 'Server notification enrollment is Off. Prepare Connected phone notifications in Admin → Phone.';
      if(!status.subscribed)return 'No active subscription. Open the installed VP3 Phone app and allow notifications. If permission is already allowed, setup runs automatically.';
      const delivery=status.delivery;
      if(delivery?.state==='upgrade_required')return 'Run Database Upgrade to enable notification delivery.';
      if(delivery?.state==='credential_unavailable')return 'The protected notification key is unavailable. Ask the administrator to check Admin → Phone.';
      if(!delivery?.enabled)return 'Server background delivery is Off. Enable Connected phone notifications in Admin → Phone.';
      if(delivery?.state==='worker_unavailable'){
        const last=stamp(delivery.worker?.last_observed_epoch);
        const heartbeat=last?'Last worker check-in '+last+'.':'No worker check-in has been recorded.';
        const test=status.history.items.find(row=>row.kind==='test');
        const pending=test?.stage==='queued'&&test.attempts===0?' The queued test is waiting for its first delivery attempt.':'';
        return heartbeat+pending+' Check the once-per-minute phone-push-worker-v1.php cron job in Admin → Phone, then refresh notification status.';
      }
      if(delivery?.state==='transport_unavailable')return 'The notification worker cannot send. Check PHP 8.2 or newer and its required extensions in Admin → Phone.';
      return 'Subscription saved · worker '+(delivery?.worker?.state||'unavailable')+'. A test checks delivery while the phone is backgrounded or locked.';
    }
    function render(){
      host.hidden=!device;health.textContent=issue();feedback.textContent=notice;
      send.disabled=!available||busy||status?.upgrade_required===true||!status?.subscribed||!status?.enabled||status?.delivery?.enabled!==true;
      refresh.disabled=!available||busy;report.disabled=!status||busy;
      window.VP3PhonePushHistoryV1?.(history,status?.history);
    }
    function valid(data,id){return data?.device_id===id&&Number.isSafeInteger(data.subscription_revision)&&Number.isSafeInteger(data.delivery?.revision)&&Array.isArray(data.history?.items);}
    async function load(){
      if(!device||!available||busy||document.hidden)return;
      const v=generation,id=device.id;busy=true;render();
      try{const data=await request('push_status',{device_id:id});if(v!==generation)return;if(!valid(data,id))throw Error();status=data;checkedAt=Date.now();notice='';
        intent=restoreAttempt(id,data);
        if(intent)notice='Resumed notification test. Refresh to check its progress.';
      }
      catch(_error){if(v===generation){status=null;notice='Notification status could not be confirmed. Refresh to try again.';}}
      finally{if(v===generation){busy=false;render();}}
    }
    function bind(next,ready){
      const changed=next?.id!==device?.id;
      if(changed){incidents.open=false;log.replaceChildren();generation++;status=null;intent=null;busy=false;checkedAt=0;notice='';}
      device=next;available=Boolean(ready)&&!!next&&next.status==='approved';
      render();
      if(changed&&available&&host.id==='phone-push-owner'&&location.hash==='#phone-push-owner'
          &&new URLSearchParams(location.search).get('device_id')===device.id){
        host.scrollIntoView({block:'start'});
        incidents.open=new URLSearchParams(location.search).get('assist')==='history';
      }
      if(changed&&available&&savedCheck(device.id))incidents.open=true;
      if(available&&Date.now()-checkedAt>10000)void load();
    }
    refresh.addEventListener('click',event=>{if(event.isTrusted)void load();});
    send.addEventListener('click',async event=>{
      if(!event.isTrusted||send.disabled)return;
      const v=generation,id=device.id,sub=status.subscription_revision,config=status.delivery.revision;
      const previous=intent?.event_ref?status.history.items.find(row=>row.event_ref===intent.event_ref):null;
      if(previous&&(previous.opened_epoch>0||previous.client_observed_epoch>0||previous.expires_epoch<=Math.floor(Date.now()/1000)||['failed','cancelled','expired','uncertain'].includes(previous.state)))intent=null;
      if(!intent||intent.sub!==sub||intent.config!==config)intent={sub,config,until:Date.now()+600000,request_id:Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('')};
      saveAttempt(id,intent);
      const attempt=intent;busy=true;notice='Requesting test…';render();
      try{
        const data=await request('push_test_owner',{device_id:id,subscription_revision:sub,config_revision:config,confirmed:true,request_id:attempt.request_id});
        if(v!==generation||intent!==attempt)return;
        if(!valid(data,id)||!/^[a-f0-9]{32}$/.test(data.test?.event_ref||''))throw Error();
        attempt.event_ref=data.test.event_ref;saveAttempt(id,attempt);status=data;historyDetails.open=true;checkedAt=Date.now();notice='Test saved. Check the phone and refresh delivery status.';
      }catch(error){if(v===generation)notice=error.status===409?'Notification setup changed. Refresh status before testing.':'The test request could not be confirmed. Retry checks the same test.';}
      finally{if(v===generation){busy=false;render();}}
    });
    report.addEventListener('click',async event=>{
      if(!event.isTrusted||report.disabled)return;
      const v=generation,id=device.id;
      const latest=status.history.items.find(row=>row.kind==='test');
      const worker=status.delivery.worker;
      const lines=['VP3 Phone notification health','Phone: '+device.name,'Application notifications: '+(status.enabled?'On':'Off'),'Subscription: '+(status.subscribed?'Saved':'Missing'),issue(),'Worker: '+(worker?.state||'unavailable'),'Last worker: '+(stamp(worker?.last_observed_epoch)||'Never seen')];
      if(worker?.code&&worker.code!=='never_seen')lines.push('Last worker result: '+worker.code+(worker.runtime?' (PHP '+worker.runtime+')':''));
      if(checkedAt)lines.push('Status checked: '+new Date(checkedAt).toLocaleString());
      lines.push('Last test: '+testSummary(latest));
      const recent=status.history.items.slice(0,30);
      const count=(...stages)=>recent.filter(item=>stages.includes(item.stage)).length;
      if(recent.length){
        lines.push('Recent alerts ('+recent.length+'): '+count('opened')+' opened, '+count('shown')+' accepted by the browser with display unconfirmed, '+
          count('accepted')+' awaiting a browser receipt, '+count('not_shown')+' could not display, '+
          count('queued','attempting','retry')+' pending, '+count('uncertain')+' uncertain, '+
          count('failed','expired','cancelled')+' failed, expired or canceled.');
        const problem=recent.find(item=>['not_shown','failed','uncertain','retry'].includes(item.stage));
        if(problem)lines.push('Latest issue: '+testSummary(problem));
      }
      const text=lines.join('\n');
      try{await navigator.clipboard.writeText(text);if(v===generation&&id===device?.id){notice='Notification health copied.';render();}}
      catch(_error){if(v===generation){notice=text;render();}}
    });
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)void load();});
    window.addEventListener('pagehide',()=>{generation++;status=null;device=null;intent=null;available=false;busy=false;render();});
    render();return {bind};
  };
})();
