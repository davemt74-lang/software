(() => {
  'use strict';
  window.VP3PhonePushOwnerV1=({host,request})=>{
    if(!host)return null;
    let device=null,available=false,generation=0,busy=false,status=null,checkedAt=0,intent=null,notice='';
    const make=(tag,text)=>{const node=document.createElement(tag);if(text)node.textContent=text;return node;};
    const title=make('h3','PWA notifications'),health=make('p'),send=make('button','Send test PWA notification'),refresh=make('button','Refresh notification status'),report=make('button','Copy notification health'),feedback=make('p'),history=make('div'),historyDetails=make('details'),historySummary=make('summary','View notification history'),actions=make('div');
    for(const b of [send,refresh,report])b.type='button';feedback.setAttribute('role','status');
    actions.className='phone-command-row';actions.append(send,refresh,report);historyDetails.append(historySummary,history);
    host.append(title,health,actions,feedback,historyDetails);
    const stamp=epoch=>Number.isSafeInteger(epoch)&&epoch>0?new Date(epoch*1000).toLocaleString():'';
    function testSummary(test){
      if(!test)return 'No test in recent notification history.';
      const parts=[test.stage==='not_shown'?'The phone could not show the alert':test.stage];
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
      try{const data=await request('push_status',{device_id:id});if(v!==generation)return;if(!valid(data,id))throw Error();status=data;checkedAt=Date.now();notice='';}
      catch(_error){if(v===generation){status=null;notice='Notification status could not be confirmed. Refresh to try again.';}}
      finally{if(v===generation){busy=false;render();}}
    }
    function bind(next,ready){
      const changed=next?.id!==device?.id;
      if(changed){generation++;status=null;intent=null;busy=false;checkedAt=0;notice='';}
      device=next;available=Boolean(ready)&&!!next&&next.status==='approved';
      render();if(available&&Date.now()-checkedAt>10000)void load();
    }
    refresh.addEventListener('click',event=>{if(event.isTrusted)void load();});
    send.addEventListener('click',async event=>{
      if(!event.isTrusted||send.disabled)return;
      const v=generation,id=device.id,sub=status.subscription_revision,config=status.delivery.revision;
      const previous=intent?.event_ref?status.history.items.find(row=>row.event_ref===intent.event_ref):null;
      if(previous&&(previous.opened_epoch>0||previous.client_observed_epoch>0||previous.expires_epoch<=Math.floor(Date.now()/1000)||['failed','cancelled','expired','uncertain'].includes(previous.state)))intent=null;
      if(!intent||intent.sub!==sub||intent.config!==config)intent={sub,config,request_id:Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('')};
      const attempt=intent;busy=true;notice='Requesting test…';render();
      try{
        const data=await request('push_test_owner',{device_id:id,subscription_revision:sub,config_revision:config,confirmed:true,request_id:attempt.request_id});
        if(v!==generation||intent!==attempt)return;
        if(!valid(data,id)||!/^[a-f0-9]{32}$/.test(data.test?.event_ref||''))throw Error();
        attempt.event_ref=data.test.event_ref;status=data;historyDetails.open=true;checkedAt=Date.now();notice='Test saved. Check the phone and refresh delivery status.';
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
        lines.push('Recent alerts ('+recent.length+'): '+count('opened')+' opened, '+count('shown')+' shown without a tap, '+
          count('accepted')+' awaiting a display report, '+count('not_shown')+' could not display, '+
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
