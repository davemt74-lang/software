(() => {
  'use strict';
  window.VP3PhonePushSubscriptionsV1=({request,onResolved=()=>{},onUnavailable=()=>{}})=>{
    const root=document.getElementById('phone-location'),info=document.getElementById('phone-connection')||document.getElementById('phone-info');
    const controls=document.getElementById('phone-push-controls'),status=document.getElementById('phone-guide-notification-state');
    const toggle=document.getElementById('phone-notification-switch'),value=document.getElementById('phone-notification-value');
    const feedback=document.getElementById('phone-push-feedback');
    const reconnect=document.getElementById('phone-push-reconnect');
    const test=document.getElementById('phone-push-test'),testState=document.getElementById('phone-push-test-state');
    const historyHost=document.getElementById('phone-push-history');
    const setupLink=document.getElementById('phone-push-server-setup');
    if(!root||!info||!controls||!status||!toggle||!value||!feedback)return null;
    const scope=new URL('./phone-location.php',location.href),script=new URL('./phone-service-worker-v1.js',location.href);
    const installed=()=>navigator.standalone===true||window.matchMedia('(display-mode: standalone)').matches;
    const supported=()=>window.isSecureContext&&'serviceWorker' in navigator&&'PushManager' in window&&'Notification' in window&&!!crypto.subtle;
    const permission=()=>supported()?Notification.permission:'unsupported';
    let d=null,ready=false,version=0,busy=false,inspecting=false,checkedAt=0,registration=null,local=null,localHash='',localKeyOK=false,observed=false,notice='';
    let autoAttempt='',autoAt=0,nextAdoption=0,pendingChoice=null;
    let testRequest=null,testReceipt=null,testNotice='',pendingEvent=null,resolving=false;
    let resolveTimer=null,resolveAttempts=0,markerState=null,markerWrite=Promise.resolve();
    const reference=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
    const epoch=value=>Number.isSafeInteger(value)&&value>=0;
    const testStates=new Set(['queued','accepted','retry','uncertain','failed','cancelled','expired']);
    const view=()=>d?.push;
    const connected=()=>['approved','pending'].includes(d?.status);
    const usable=()=>ready&&!document.hidden&&!info.hidden&&connected()&&!busy&&navigator.onLine!==false;
    const hasKey=p=>p&&typeof p.application_server_key==='string'&&/^[A-Za-z0-9_-]{87}$/.test(p.application_server_key)&&/^[a-f0-9]{64}$/.test(p.key_id||'');
    const registered=p=>p?.state==='registered';
    const sameLocal=p=>!!local&&localKeyOK&&registered(p)&&localHash===p.endpoint_hash;
    const binding=()=>({device_id:d?.id,subscription_revision:view()?.revision,key_id:view()?.key_id});
    const current=expected=>connected()&&d.id===expected.device_id&&view()?.revision===expected.subscription_revision&&view()?.key_id===expected.key_id;
    const canTest=()=>d?.status==='approved'&&view()?.default_enabled!==false&&usable()&&supported()&&installed()&&registration&&observed&&exact(registration)&&sameLocal(view())&&permission()==='granted'&&view()?.delivery?.enabled===true&&view()?.delivery?.ready===true;
    function testResult(raw,expected){
      if(!raw||!reference(raw.event_ref)||raw.device_id!==expected.device_id||raw.subscription_revision!==expected.subscription_revision||!testStates.has(raw.state))return null;
      const result={event_ref:raw.event_ref,device_id:raw.device_id,subscription_revision:raw.subscription_revision,state:raw.state};
      for(const key of ['created_epoch','expires_epoch','provider_accepted_epoch','client_observed_epoch','opened_epoch']){
        if(!epoch(raw[key]))return null;result[key]=raw[key];
      }
      if(result.created_epoch<1||result.expires_epoch<=result.created_epoch||[result.provider_accepted_epoch,result.client_observed_epoch,result.opened_epoch].some(value=>value>Math.floor(Date.now()/1000)+300))return null;
      return result;
    }
    const notShown=receipt=>view()?.delivery?.history?.items?.some(item=>item.event_ref===receipt.event_ref&&item.stage==='not_shown');
    const testSettled=receipt=>receipt&&(receipt.client_observed_epoch>0||receipt.opened_epoch>0||notShown(receipt)||['failed','cancelled','expired'].includes(receipt.state)||receipt.expires_epoch<=Math.floor(Date.now()/1000));
    function testDescription(receipt){
      if(['cancelled','expired'].includes(receipt.state))return 'This test notification is no longer active. Send another test when notifications are ready.';
      if(receipt.opened_epoch>0)return 'The test notification was opened in VP3 Phone.';
      if(receipt.client_observed_epoch>0)return 'This browser accepted the test notification. Display on the phone is unconfirmed.';
      if(notShown(receipt))return 'This phone could not show the alert. Check notification history for details.';
      if(receipt.state==='failed')return 'The test could not be sent. Check your notification setup before trying again.';
      if(receipt.expires_epoch<=Math.floor(Date.now()/1000))return 'The test notification window expired without a browser receipt. Send another test when notifications are ready.';
      if(receipt.provider_accepted_epoch>0||receipt.state==='accepted')return 'The push service accepted the test. Display on this device is not confirmed.';
      if(receipt.state==='uncertain')return 'The send result is uncertain. Display on this device is not confirmed.';
      if(receipt.state==='retry')return 'The test is waiting for the server to retry. Display on this device is not confirmed.';
      return 'Test notification queued. Check this device for an alert.';
    }
    function deliveryLabel(){
      const p=view(),delivery=p?.delivery,expected=binding();
      if(p?.default_enabled===false)return testNotice||'Turn Notifications On to receive alerts and send a test.';
      const saved=testResult(delivery?.last_test,expected),own=testResult(testReceipt,expected);
      const receipt=saved&&(!own||saved.event_ref===own.event_ref||saved.created_epoch>own.created_epoch)?saved:own;
      let problem='';
      if(!p||delivery?.state==='upgrade_required')problem='The account owner needs to run Database Upgrade before server notifications can be set up.';
      else if(delivery?.state==='credential_unavailable')problem='The server notification credentials are unavailable. Ask the site administrator to check the protected key in Admin → Phone.';
      else if(!p.enrollment_enabled&&!registered(p))problem='Server notification enrollment is not enabled. The site administrator can prepare it in Admin → Phone → Connected phone notifications.';
      else if(!delivery?.enabled)problem='Server background delivery is switched off. The site administrator can enable it in Admin → Phone → Connected phone notifications.';
      else if(delivery.state==='worker_unavailable'||!delivery.ready&&delivery.worker?.state!=='observed')problem='The server notification worker has not run recently. Configure its once-per-minute cron job in Admin → Phone.';
      else if(delivery.state==='transport_unavailable')problem=delivery.worker?.code==='runtime_requires_php82'
        ?'The server notification worker needs PHP 8.2 or newer. Ask the site administrator to update its cron command in Admin → Phone.'
        :'The server worker cannot send notifications yet. Check its runtime and required extensions in Admin → Phone.';
      else if(delivery.worker?.code==='temporary_run')problem='Temporary worker active. Schedule the command in Admin → Phone every minute for alerts when the app is closed.';
      else if(!delivery.ready)problem='Finish saving the notification subscription on this phone before testing delivery.';
      const history=testNotice||(receipt?'Last test: '+testDescription(receipt):'');
      return [problem,history||(!problem?'Send a test to check this installation. A saved subscription does not confirm delivery.':'')].filter(Boolean).join(' ');
    }
    function consumeNavigation(){
      try{
        const url=new URL(location.href),values=url.searchParams.getAll('push_event');
        if(url.origin!==scope.origin||url.pathname!==scope.pathname||!values.length)return;
        pendingEvent=values.length===1&&reference(values[0])?values[0]:null;
        url.searchParams.delete('push_event');history.replaceState(null,'',url.pathname+url.search+url.hash);
      }catch(_error){pendingEvent=null;}
    }
    function cancelNavigation(){
      if(resolveTimer!==null)clearTimeout(resolveTimer);
      resolveTimer=null;resolveAttempts=0;pendingEvent=null;
    }
    function openHistory(ref){
      const p=view();
      if(!usable()||resolving||pendingEvent||d?.status!=='approved'||p?.default_enabled===false||!registered(p))return;
      if(!reference(ref)||!p.delivery?.history?.items?.some(item=>item.event_ref===ref&&item.subscription_revision===p.revision))return;
      pendingEvent=ref;void resolveNavigation();
    }
    async function resolveNavigation(){
      if(!pendingEvent||resolving||resolveTimer!==null||!ready||document.hidden||navigator.onLine===false||d?.status!=='approved')return;
      const expected=binding(),ref=pendingEvent,v=version;resolving=true;
      try{
        const result=await request('push_resolve',{device_id:expected.device_id,event_ref:ref});
        if(v!==version||!current(expected)||pendingEvent!==ref)return;
        if(document.hidden||!ready)return;
        const receipt=testResult(result,expected);
        if(!receipt||receipt.event_ref!==ref||receipt.opened_epoch<1||!result.target||!['info','phone','location','chat','requests','agent','owner','editor','reminder','main_feed'].includes(result.target.tab))throw Error('Notification source unavailable');
        const target={tab:result.target.tab};
        const fields=target.tab==='reminder'?['tab','reminder_ref']:target.tab==='editor'?(result.target.assignment_ref?['tab','assignment_ref']:['tab','media_review_ref']):target.tab==='owner'?['tab','notice_ref']:target.tab==='chat'?['tab','request_id']:target.tab==='requests'?(Object.hasOwn(result.target,'mix_ref')?['tab','mix_ref']:Object.hasOwn(result.target,'shared_list_ref')?['tab','shared_list_ref','shared_task_id']:['tab','exchange_id']):target.tab==='agent'?(result.target.item_refs?['tab','item_refs']:['tab','item_ref']):['tab'];
        if(Object.keys(result.target).some(key=>!fields.includes(key)))throw Error('Invalid notification source');
        if(target.tab==='owner'){if(!reference(result.target.notice_ref))throw Error('Invalid notification source');target.notice_ref=result.target.notice_ref;}
        if(target.tab==='chat'){if(typeof result.target.request_id!=='string'||!/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/.test(result.target.request_id))throw Error('Invalid notification source');target.request_id=result.target.request_id;}
        if(target.tab==='requests'){
          if(Object.hasOwn(result.target,'mix_ref')){
            if(!reference(result.target.mix_ref))throw Error('Invalid mix review');
            target.mix_ref=result.target.mix_ref;
          }else if(Object.hasOwn(result.target,'shared_list_ref')){
            if(!reference(result.target.shared_list_ref))throw Error('Invalid list');
            target.shared_list_ref=result.target.shared_list_ref;
            if(Object.hasOwn(result.target,'shared_task_id')){
              if(!Number.isSafeInteger(result.target.shared_task_id)||result.target.shared_task_id<1)throw Error('Invalid task');
              target.shared_task_id=result.target.shared_task_id;
            }
          }else{
            if(!reference(result.target.exchange_id))throw Error('Invalid notification source');
            target.exchange_id=result.target.exchange_id;
          }
        }
        if(target.tab==='agent'&&result.target.item_refs){
          const refs=result.target.item_refs;
          if(!Array.isArray(refs)||!refs.length||refs.length>12||!refs.every(reference)||new Set(refs).size!==refs.length)throw Error('Invalid draft group');
          target.item_refs=refs;
        }else if(target.tab==='agent'){if(!reference(result.target.item_ref))throw Error('Invalid notification source');target.item_ref=result.target.item_ref;}
        if(target.tab==='reminder'){if(!reference(result.target.reminder_ref))throw Error('Invalid notification source');target.reminder_ref=result.target.reminder_ref;}
        if(target.tab==='editor'&&result.target.assignment_ref){if(!reference(result.target.assignment_ref))throw Error('Invalid notification source');target.assignment_ref=result.target.assignment_ref;}
        else if(target.tab==='editor'){if(!reference(result.target.media_review_ref))throw Error('Invalid notification source');target.media_review_ref=result.target.media_review_ref;}
        cancelNavigation();
        testNotice=result.target.tab==='info'?'Notification opened in VP3 Phone.':'';render();
        await onResolved({event_ref:ref,device_id:expected.device_id,subscription_revision:expected.subscription_revision,state:receipt.state,opened_epoch:receipt.opened_epoch,target});
      }catch(error){
        if(v!==version||!current(expected))return;
        const policy=window.VP3PhoneReadsV1;
        const temporary=![401,403,404,409,410,422].includes(error?.status)&&policy?.temporary(error);
        // Resolving the same event preserves its first open time. Schedule outside
        // the phone action queue so Stop and Disconnect never wait for backoff.
        if(temporary&&pendingEvent===ref&&resolveAttempts<2&&!(error.retryAfter>8000)){
          const delay=Math.max(error.retryAfter||0,policy.delay(resolveAttempts++));
          testNotice='Reconnecting to open your notification…';render();
          resolveTimer=setTimeout(()=>{resolveTimer=null;void resolveNavigation();},delay);
          return;
        }
        cancelNavigation();
        testNotice=temporary?'Could not reconnect. Open the alert from notification history when you’re back online.':
          'This notification is no longer available. Review the current connection in VP3 Phone.';
        render();onUnavailable();
      }finally{if(v===version)resolving=false;}
    }
    function keyBytes(value){
      const binary=atob(value.replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-value.length%4)%4));
      return Uint8Array.from(binary,c=>c.charCodeAt(0));
    }
    function keyMatches(sub,p){
      try{
        const actual=new Uint8Array(sub.options.applicationServerKey||[]),expected=keyBytes(p.application_server_key);
        return sub.options.userVisibleOnly===true&&actual.length===expected.length&&actual.every((v,i)=>v===expected[i]);
      }catch(_error){return false;}
    }
    async function fingerprint(endpoint){
      const raw=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(endpoint));
      return Array.from(new Uint8Array(raw),v=>v.toString(16).padStart(2,'0')).join('');
    }
    function exact(reg){
      return !!reg?.active&&reg.scope===scope.href&&reg.active.scriptURL===script.href&&!!reg.pushManager;
    }
    function render(){
      const p=view(),perm=permission(),isApproved=connected();
      controls.hidden=!isApproved;
      toggle.checked=pendingChoice??(p?.default_enabled!==false);
      value.textContent=toggle.checked?'On':'Off';
      toggle.disabled=!usable()||!p||p.upgrade_required===true;
      if(reconnect){
        reconnect.hidden=!isApproved||!p?.default_enabled||!p.enrollment_enabled||!hasKey(p)||!installed()||!supported()
          ||perm==='denied'||(perm==='granted'&&sameLocal(p));
        reconnect.disabled=reconnect.hidden||!usable();
        reconnect.textContent=perm==='default'?'Allow notifications':'Reconnect notifications';
      }
      if(test){test.hidden=d?.status!=='approved'||!supported()||!installed()||!registered(p);test.disabled=test.hidden||!canTest();}
      if(setupLink)setupLink.hidden=!isApproved||p?.enrollment_enabled===true&&p?.delivery?.ready===true;
      let label='Background notifications are not enabled yet.';
      if(isApproved&&p){
        if(p.upgrade_required===true)label='Ask the owner to run Database Upgrade for Phone notifications.';
        else if(p.default_enabled===false)label='Notifications are Off for this connection.';
        else if(!installed())label='Install VP3 Phone on your Home Screen first.';
        else if(!supported())label='Notifications are not supported in this app.';
        else if(perm==='denied')label='Notifications are blocked in device settings.';
        else if(!p.enrollment_enabled&&!registered(p))label='Notification enrollment is not available yet.';
        else if(!ready)label='Connection status is unconfirmed.';
        else if(registered(p)&&sameLocal(p)&&perm==='granted'&&!p.delivery?.ready)label='Phone permission granted. Server delivery needs attention.';
        else if(registered(p)&&sameLocal(p)&&perm==='granted')label=d.status==='pending'?'Notifications allowed · waiting for owner approval.':'Notifications allowed · subscription saved.';
        else if(perm==='default')label='Allow notifications for VP3 Phone on this device.';
        else if(registered(p)&&observed&&!sameLocal(p))label='Saved subscription needs attention on this installation.';
        else if(local&&!localKeyOK)label='The server key changed. Reconnect notifications on this device.';
        else if(!registration||!observed)label='Checking notification setup…';
        else if(local)label='Browser subscription exists. Save it for this connection.';
        else if(perm==='granted')label='Permission allowed · preparing notifications…';
        else label='Allow notifications for VP3 Phone on this device.';
      }
      window.VP3PhonePushHistoryV1?.(historyHost,p?.delivery?.history,
        d?.status==='approved'&&registered(p)&&p.default_enabled!==false
          ?{revision:p.revision,available:ready&&navigator.onLine!==false,open:openHistory}:null);
      if(status.textContent!==label)status.textContent=label;
      if(feedback.textContent!==notice)feedback.textContent=notice;
      if(testState){testState.hidden=!isApproved;if(testState.textContent!==deliveryLabel())testState.textContent=deliveryLabel();}
    }
    async function inspect(force=false){
      if(!connected()||!ready||!installed()||!supported()||document.hidden||busy||inspecting||(!force&&checkedAt>0&&performance.now()-checkedAt<10000))return;
      inspecting=true;checkedAt=performance.now();
      const v=version,p=view();
      try{
        const reg=await navigator.serviceWorker.getRegistration(scope.href);
        if(v!==version)return;
        if(!exact(reg)){registration=null;observed=false;checkedAt=0;return;}
        const sub=await reg.pushManager.getSubscription();
        const hash=sub?await fingerprint(sub.endpoint):'';
        if(v!==version||view()?.key_id!==p?.key_id)return;
        registration=reg;local=sub;localHash=hash;localKeyOK=!!sub&&hasKey(p)&&keyMatches(sub,p);observed=true;
        await reconcile();
        if(v===version && sameLocal(view()))reg.active.postMessage?.({type:'vp3-named-alerts',revision:view().revision});
      }catch(_error){if(v===version){registration=null;observed=false;}}
      finally{if(v===version){inspecting=false;render();}}
    }
    async function reconcile(){
      const p=view(),v=version,id=d?.id;
      if(!ready||document.hidden||navigator.onLine===false||!connected()||busy||permission()!=='granted'||p?.default_enabled!==true||!hasKey(p)||!p.enrollment_enabled||!registration||!observed||sameLocal(p)||(local&&!localKeyOK))return;
      const key=[id,p.revision,p.key_id].join(':');
      if(autoAttempt===key&&performance.now()-autoAt<30000)return;
      autoAttempt=key;autoAt=performance.now();busy=true;render();
      const active=()=>v===version&&d?.id===id&&!document.hidden&&ready&&navigator.onLine!==false&&exact(registration)
        &&view()?.key_id===p.key_id&&view()?.revision===p.revision&&view()?.default_enabled===true&&permission()==='granted';
      try{
        for(let attempt=0;attempt<2&&active();attempt++){
          const sub=local||await registration.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:keyBytes(p.application_server_key)});
          if(!active())return;
          if(!keyMatches(sub,p))throw Error('Permission not confirmed');
          const raw=sub.toJSON(),subscription={endpoint:raw.endpoint,expirationTime:raw.expirationTime??null,keys:{p256dh:raw.keys.p256dh,auth:raw.keys.auth}};
          const hash=await fingerprint(subscription.endpoint);
          if(!active())return;
          const result=await request('push_register',{device_id:id,subscription_revision:p.revision,confirmed:true,automatic:true,key_id:p.key_id,subscription});
          if(v!==version||d?.id!==id)return;
          if(attempt===0&&result.renew_subscription===true&&result.push?.state==='off'&&result.push.revision===p.revision
              &&result.push.default_enabled===true&&active()){
            const saved=await registration.pushManager.getSubscription();
            if(!active()||!saved||!keyMatches(saved,p)||JSON.stringify(saved.toJSON())!==JSON.stringify(raw))return;
            if(!await saved.unsubscribe())throw Error('Subscription could not be renewed');
            if(!active())return;
            local=null;localKeyOK=false;localHash='';
            continue;
          }
          if(result.push?.state!=='registered'||result.push.endpoint_hash!==hash||result.push.default_enabled===false)throw Error('Subscription not confirmed');
          if(![p.revision,result.push.revision].includes(view()?.revision)||view()?.default_enabled===false)return;
          d={...d,push:result.push};local=sub;localHash=hash;localKeyOK=true;observed=true;notice='';
          break;
        }
      }catch(_error){if(v===version)notice='Automatic notification setup could not be confirmed. Open Notifications to check the connection.';}
      finally{if(v===version){busy=false;render();}}
    }
    function connectGesture(event){
      if(!event?.isTrusted||document.hidden||!supported()||!installed()||permission()!=='default')return;
      // Called synchronously from Connect, before any network wait.
      try{void Notification.requestPermission().then(()=>{render();void inspect(true);}).catch(()=>{});}catch(_error){}
    }
    // The server choice is authoritative. Repair a missed cache write after a
    // page close, switch response loss or new pairing, in acknowledgement order.
    function syncMute(enabled){
      if(!window.caches||typeof enabled!=='boolean'||markerState===enabled)return markerWrite;
      markerState=enabled;
      const marker='vp3-phone-notifications-off:'+scope.pathname;
      markerWrite=markerWrite.then(async()=>{
        if(enabled)await window.caches.delete(marker);
        else await window.caches.open(marker);
      }).catch(()=>{markerState=null;});
      return markerWrite;
    }
    function reset(){
      version++;autoAttempt='';autoAt=0;nextAdoption=0;pendingChoice=null;registration=null;local=null;localHash='';localKeyOK=false;observed=false;checkedAt=0;notice='';testRequest=testReceipt=null;testNotice='';resolving=busy=inspecting=false;
    }
    function bind(next,available){
      const changed=(next?.id||null)!==(d?.id||null)||next?.status!==d?.status||next?.push?.key_id!==d?.push?.key_id;
      if(changed){
        if(d?.id&&!(d.id===next?.id&&d.status==='pending'&&next.status==='approved'))cancelNavigation();
        reset();
      }else if(next?.push?.revision!==d?.push?.revision){cancelNavigation();testRequest=testReceipt=null;testNotice='';}
      d=next;ready=Boolean(available);
      if(ready&&connected()&&!busy&&view()?.single_switch===true)void syncMute(view().default_enabled);
      render();
      if(ready&&connected()&&view()?.single_switch===false&&!busy&&!document.hidden && Date.now()>=nextAdoption){
        nextAdoption=Date.now()+10000;
        void saveSwitch();
      }else void inspect(changed);
      void resolveNavigation();
    }
    async function saveSwitch(enabled){
      const p=view(),id=d.id,v=version,sub=sameLocal(p)?local:null;
      const fields={device_id:id,subscription_revision:p.revision};
      if(typeof enabled==='boolean')Object.assign(fields,{enabled,expected_enabled:p.default_enabled!==false});
      pendingChoice=enabled??null;busy=true;notice='';render();
      try{
        const result=await request('push_switch',fields);
        if(v!==version||d?.id!==id)return;
        if(result.push?.single_switch!==true || (typeof enabled==='boolean' && result.push.default_enabled!==enabled))throw Error();
        d={...d,push:result.push};
        await syncMute(result.push.default_enabled);
        if(v!==version||d?.id!==id)return;
        if(enabled===false&&sub){try{await sub.unsubscribe();}catch{}}
        if(enabled===true){autoAttempt='';autoAt=0;}
      }catch{
        if(v===version)notice='Could not confirm notification settings. Refresh to check.';
      }finally{
        if(v===version){pendingChoice=null;busy=false;render();void inspect(true);}
      }
    }
    toggle.addEventListener('change',event=>{
      if(!event.isTrusted||!usable()||toggle.disabled){render();return;}
      const enabled=toggle.checked;
      if(enabled && installed() && supported() && permission()==='default'){
        // iOS requires the native permission prompt to begin in this tap.
        void Notification.requestPermission().then(()=>{render();void inspect(true);}).catch(()=>{});
      }
      return saveSwitch(enabled);
    });
    reconnect?.addEventListener('click',async event=>{
      const p=view(),v=version;
      if(!event.isTrusted||!usable()||reconnect.hidden||!p?.default_enabled||!p.enrollment_enabled||!hasKey(p)||!supported()||!installed())return;
      autoAttempt='';autoAt=0;notice='';
      if(permission()==='default'){connectGesture(event);return;}
      if(permission()!=='granted')return;
      if(!observed||!exact(registration)){await inspect(true);return;}
      // Only an explicit tap may replace a stale key, and only in this app's scope.
      if(local&&!localKeyOK){
        const previous=local;
        busy=true;render();
        try{
          const current=await registration.pushManager.getSubscription();
          if(v!==version||view()?.default_enabled!==true||view()?.revision!==p.revision||!ready
            ||!current||current.endpoint!==previous.endpoint||keyMatches(current,p))return;
          if(!await current.unsubscribe())throw Error();
          if(v!==version)return;
          local=null;localHash='';localKeyOK=false;
        }catch{if(v===version)notice='Could not renew notifications. Reopen VP3 Phone and retry.';return;}
        finally{if(v===version){busy=false;render();}}
      }
      await reconcile();
    });
    test?.addEventListener('click',async event=>{
      if(!event.isTrusted||!canTest())return;
      const expected=binding(),v=version;
      const saved=testResult(view()?.delivery?.last_test,expected);
      if(testRequest&&[saved,testResult(testReceipt,expected)].some(receipt=>receipt?.event_ref===testRequest.event_ref&&testSettled(receipt)))testRequest=null;
      if(!testRequest||!current(testRequest))testRequest={...expected,request_id:Array.from(crypto.getRandomValues(new Uint8Array(16)),value=>value.toString(16).padStart(2,'0')).join('')};
      const intent=testRequest;busy=true;testNotice='Sending test request…';render();
      try{
        const result=await request('push_test',{device_id:expected.device_id,subscription_revision:expected.subscription_revision,confirmed:true,request_id:intent.request_id});
        if(v!==version||!current(expected)||testRequest!==intent||!ready||document.hidden||info.hidden)return;
        const receipt=testResult(result,expected);if(!receipt||(intent.event_ref&&intent.event_ref!==receipt.event_ref))throw Error('Test not confirmed');
        intent.event_ref=receipt.event_ref;testReceipt=receipt;testNotice='';
        if(testSettled(receipt))testRequest=null;
      }catch(_error){if(v===version&&current(expected))testNotice='The test request could not be confirmed. Try again to check the same test.';}
      finally{if(v===version){busy=false;render();}}
    });
    new MutationObserver(()=>{if(!info.hidden){render();void inspect(true);}}).observe(info,{attributes:true,attributeFilter:['hidden']});
    window.addEventListener('vp3:phone-pwa-worker-state',()=>{render();void inspect(true);});
    document.addEventListener('click',event=>{
      if(event.isTrusted&&view()?.default_enabled===true&&event.target?.closest?.('[data-phone-open="notifications"]'))connectGesture(event);
    },true);
    navigator.serviceWorker?.addEventListener?.('controllerchange',()=>{render();void inspect(true);});
    window.addEventListener('pageshow',()=>{render();void inspect(true);void resolveNavigation();});
    window.addEventListener('pagehide',()=>{cancelNavigation();reset();ready=false;render();});
    document.addEventListener('visibilitychange',()=>{if(!document.hidden){render();void inspect(true);void resolveNavigation();}});
    // Report browser subscription and server delivery independently of the saved toggle.
    function health(){
      const p=view(),delivery=p?.delivery;
      if(p?.default_enabled===false)return ['neutral','Off','Notifications are switched off.'];
      if(!p||p.upgrade_required||delivery?.state==='upgrade_required')return ['warn','Unavailable','Check notification setup and Database Upgrade.'];
      if(!installed())return ['neutral','Install app','Open VP3 Phone from the Home Screen for push alerts.'];
      if(!supported())return ['warn','Unsupported','This browser cannot receive push notifications.'];
      if(permission()==='denied')return ['warn','Blocked','Allow notifications in device settings.'];
      if(permission()!=='granted')return ['neutral','Permission needed','Open Notifications to allow alerts on this phone.'];
      if(!registered(p))return ['warn','Not subscribed','Check the subscription in Notifications.'];
      if(!observed||!registration)return inspecting?['neutral','Checking','Checking the installed app.']:['warn','App unavailable','Reopen the installed app to verify its background worker.'];
      if(!sameLocal(p))return ['warn','Check subscription','This installation does not match the saved subscription.'];
      if(!delivery?.enabled)return ['warn','Delivery off','Ask the owner to check server delivery in Admin → Phone.'];
      if(delivery.state==='credential_unavailable')return ['warn','Server key','Check notification credentials in Admin → Phone.'];
      if(delivery.state==='worker_unavailable'||!delivery.ready&&delivery.worker?.state!=='observed'){
        const last=delivery.worker?.last_observed_epoch;
        const detail=last?'Last check-in '+new Date(last*1000).toLocaleString()+'.':'No worker check-in recorded.';
        return ['warn','Worker overdue',detail+' Check the one-minute schedule in Admin → Phone.'];
      }
      if(!delivery.ready)return ['warn','Server setup','Check the notification service in Admin → Phone.'];
      const last=delivery.history?.items?.find(item=>item.subscription_revision===p.revision&&['not_shown','shown','opened','failed'].includes(item.stage));
      if(last?.stage==='not_shown')return ['warn','Display failed','Open Notifications to check the last alert and send a test.'];
      if(last?.stage==='failed')return ['warn','Send failed','Check notification history for the reason and send a test.'];
      if(delivery.worker?.code==='temporary_run')return ['warn','Temporary worker','Send a test now. Check the one-minute cron in Admin → Phone for delivery when closed.'];
      return ['ok','Ready','Subscription matched. Send a test to confirm delivery.'];
    }
    consumeNavigation();render();return {bind,connectGesture,health};
  };
})();
