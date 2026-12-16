(() => {
  'use strict';
  const cfg=window.STONEFELLOW_NOTIFICATION_DRAWER;
  if(!cfg?.mainPush||!cfg.csrf||!Number.isSafeInteger(cfg.userId))return;
  const app=new URL('./chat.php',location.href),worker=new URL('./main-feed-worker-v1.js',app);
  const endpoint=new URL('./api/main-feed-push-v1.php',app);
  const marker=id=>'vp3-main-on:'+app.pathname+':'+id;
  const apple=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
  const installed=()=>navigator.standalone===true||matchMedia('(display-mode: standalone)').matches;
  const hash=async text=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(text))),
    n=>n.toString(16).padStart(2,'0')).join('');
  const decode=key=>Uint8Array.from(atob(key.replaceAll('-','+').replaceAll('_','/')+'='),c=>c.charCodeAt(0));
  const stateLabels={
    upgrade_required:'Run Admin → Database Upgrade to install alerts.',
    off:'Background delivery is off in Admin → Phone.',
    enrollment_off:'Enable notification enrollment in Admin → Phone.',
    credential_unavailable:'Check notification credentials in Admin → Phone.',
    worker_unavailable:'No recent notification worker run. Check the cron command in Admin → Phone.',
    transport_unavailable:'The server cannot send alerts. Check its PHP runtime in Admin → Phone.'
  };
  const outcomes={queued:'Test queued. Waiting for the worker.',accepted:'Push service accepted the alert. Display unconfirmed.',
    shown:'This app reported showing the last notification.',uncertain:'The last send could not be confirmed.',
    failed:'The last alert failed. Check Admin → Phone.',retry:'Waiting to retry delivery.',expired:'Subscription expired. Reconnect to resume.',
    unavailable:'The last delivery check failed. The worker will check again.'};
  let reg,sub,data,endpointHash='',busy=false,host,timer,report,button,test;
  function say(text){report.textContent=text;}
  async function send(action,extra={}){
    const controller=new AbortController(),stop=setTimeout(()=>controller.abort(),10000);
    try{
      const response=await fetch(endpoint.href,{method:'POST',credentials:'same-origin',mode:'same-origin',cache:'no-store',
        redirect:'error',referrerPolicy:'strict-origin',signal:controller.signal,headers:{'Content-Type':'application/json','X-VP3-Main':'1'},
        body:JSON.stringify({action,csrf:cfg.csrf,owner:cfg.userId,endpoint_hash:endpointHash,...extra})});
      const value=await response.json();
      if(!response.ok||!value.ok)throw Error(value.code==='main_feed_required'?'Create your first private Chat with + to activate Main Feed.'
        :response.status===429?'Wait one minute before sending another test.':response.status===409?'Subscription changed. Reopen Activity Center.'
        :'Could not verify the signed-in account. Reload Chat.');
      return value;
    }finally{clearTimeout(stop);}
  }
  function render(){
    const on=data.subscribed&&Notification.permission==='granted';
    button.hidden=false;
    button.textContent=on?'Turn off':data.result==='expired'?'Reconnect':'Turn on';
    button.disabled=busy||(!on&&(!data.application_server_key||data.state==='off'||Notification.permission==='denied'));
    test.hidden=!on;
    test.disabled=busy||data.state!=='ready'||data.result==='queued';
    say(stateLabels[data.state]||(Notification.permission==='denied'?'Allow notifications for VP3 in device settings.'
      :outcomes[data.result]||(on?'On for this installation. Send a test to check delivery.':'Receive email and other Main Feed alerts when Chat is closed.')));
  }
  async function check(){
    if(apple&&!installed()){say('In Safari, share this Chat to Add to Home Screen. Open VP3 from that icon and turn on alerts.');return;}
    if(!window.isSecureContext||!navigator.serviceWorker||!('PushManager' in window)||!window.Notification||!window.caches||!crypto.subtle){
      say('Push is unavailable in this browser. Open the installed app over HTTPS.');return;
    }
    reg=await navigator.serviceWorker.register(worker.href,{scope:app.href,updateViaCache:'none'});
    if(!reg.active)reg=await navigator.serviceWorker.ready;
    if(reg.scope!==app.href||reg.active?.scriptURL!==worker.href||!reg.pushManager)throw Error('Main Feed worker unavailable.');
    sub=await reg.pushManager.getSubscription();
    endpointHash=sub?await hash(sub.endpoint):'';
    data=await send('status');
    if(data.subscribed&&Notification.permission==='granted')await caches.open(marker(data.installation));
  }
  async function run(fn){
    if(busy)return;
    busy=true;clearTimeout(timer);button.disabled=test.disabled=true;
    let ok=false;
    try{await fn();ok=true;}
    catch(error){say(error.name==='Error'?error.message:'Could not confirm alerts. Reopen Activity Center and try again.');}
    finally{
      busy=false;
      if(ok&&data)render();
      if(!ok){button.hidden=false;button.textContent='Check again';button.disabled=false;test.hidden=true;data=null;}
      if(ok&&data&&['queued','accepted','uncertain','retry'].includes(data.result)&&!host.closest('[hidden]')){
        timer=setTimeout(()=>{if(!document.hidden&&!host.closest('[hidden]'))void run(check);},8000);
      }
    }
  }
  async function toggle(){
    if(!data)return check();
    if(data.subscribed&&Notification.permission==='granted'){
      const id=data.installation;
      await caches.delete(marker(id));
      await send('disable',{installation:id});
      data={...data,subscribed:false,installation:null,result:null};
      try{await sub?.unsubscribe();}catch{/* The server already removed this endpoint. */}
      sub=null;endpointHash='';
      say('Main Feed notifications are off on this device.');
      return;
    }
    // The permission request must start inside the user's tap.
    if(Notification.permission!=='granted'&&await Notification.requestPermission()!=='granted')return;
    const key=decode(data.application_server_key);
    const oldKey=sub?.options?.applicationServerKey;
    if(sub&&(data.result==='expired'||(oldKey&&String(new Uint8Array(oldKey))!==String(key)))){
      if(!await sub.unsubscribe())throw Error('This subscription could not be renewed.');
      sub=null;
    }
    sub=sub||await reg.pushManager.subscribe({applicationServerKey:key,userVisibleOnly:true});
    endpointHash=await hash(sub.endpoint);
    data=await send('enable',{key_id:data.key_id,subscription:sub.toJSON()});
    if(!data.subscribed)throw Error('The server did not confirm enrollment.');
    await caches.open(marker(data.installation));
  }
  window.VP3MainPushOpenV1=drawer=>{
    if(!host){
      host=document.createElement('section');host.className='main-push-panel';
      host.innerHTML='<div><strong>Main Feed notifications</strong><button type="button" hidden></button><button type="button" hidden>Send test</button></div><p role="status">Checking this installation…</p>';
      [button,test]=host.querySelectorAll('button');report=host.querySelector('p');
      const head=drawer.querySelector('.chat-notification-drawer-head');
      const wrap=document.createElement('div');head.replaceWith(wrap);wrap.append(head,host);
      button.addEventListener('click',event=>{if(event.isTrusted)void run(toggle);});
      test.addEventListener('click',event=>{if(event.isTrusted&&data?.subscribed)void run(async()=>{
        data=await send('test',{installation:data.installation});
      });});
      document.addEventListener('visibilitychange',()=>{if(!document.hidden&&!drawer.hidden)void run(check);});
    }
    void run(check);
  };
})();
