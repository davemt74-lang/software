'use strict';

// Only repeat reads. In particular, a lost POST response is never proof a send failed.
(() => {
  const reads = new Set(['chat_status','information_list','transcript_list','task_lists','task_list_read',
    'production_tasks','production_task_read','media_review_list','media_review_read','workspace_status','workspace_feed','workspace_detail']);
  function temporary(error) {
    if (error?.name === 'AbortError' || error?.code === 'upgrade_required') return false;
    if (error?.code === 'unexpected_response') return true;
    return ['timeout','network'].includes(error?.code) || [408,425,429,500,502,503,504].includes(error?.status);
  }
  function waitFor(response) {
    const value = response.headers?.get?.('Retry-After');
    if (!value) return 0;
    const ms = /^\d+$/.test(value) ? Number(value)*1000 : Date.parse(value)-Date.now();
    return Number.isFinite(ms) ? Math.max(0,ms) : 0;
  }
  function delay(attempt) {
    return Math.min(30000, 1000 * (2 ** Math.min(5,attempt)) + Math.floor(Math.random()*250));
  }
  async function read(action, perform, current, retrying) {
    if (!reads.has(action)) return perform();
    for (let attempt=0; ; attempt++) {
      try { return await perform(); }
      catch (error) {
        if (attempt>=2 || !temporary(error) || !current() || error.retryAfter>8000) throw error;
        const wait = Math.max(error.retryAfter||0,delay(attempt));
        retrying?.(attempt+1,wait);
        await new Promise(resolve=>setTimeout(resolve,wait));
        if (!current()) throw new DOMException('Phone view changed','AbortError');
      }
    }
  }
  window.VP3PhoneReadsV1 = Object.freeze({read,temporary,waitFor,delay});

  // Keep only state, counts and timestamps in this page. No messages, pairing
  // credentials, push endpoints or camera content are copied into the panel.
  window.VP3PhoneHealthV1 = ({check,features}) => {
    const get = name => document.getElementById('phone-health'+name);
    const panel=get(''),list=get('-rows'),summary=get('-summary'),button=get('-check'),notice=get('-note');
    if (!panel) return null;
    panel.hidden=false;
    const titles={pairing:'Pairing',chat:'Chat',inbox:'Inbox',requests:'Requests',camera:'Camera',notifications:'Notifications'};
    const rows={};
    const element=(type,cls,text)=>{
      const node=document.createElement(type);node.className=cls;if(text)node.textContent=text;return node;
    };
    for(const [name,title] of Object.entries(titles)) {
      const row=element('li','phone-health-row'),label=element('b','',title);
      const state=element('span','phone-health-state'),detail=element('span','phone-health-detail');
      row.dataset.feature=name;row.append(label,state,detail);list.append(row);
      rows[name]={row,state,detail};
    }
    let session='',connection={},observations={},checking=false,attempt=0,permission='',checkedAt=0,complete=false;
    const time=at=>new Date(at).toLocaleTimeString([],{hour:'numeric',minute:'2-digit',second:'2-digit'});
    function set(name,tone,text,hint) {
      const {row,state,detail}=rows[name];
      if(row.dataset.tone!==tone)row.dataset.tone=tone;
      if(state.textContent!==text)state.textContent=text;
      if(detail.textContent!==hint)detail.textContent=hint;
    }
    function paint(){
      const {phone,status,online,confirmed,secure,initial,blocked,reason,requests,ownerAllows,holderAllows,waiting,until}=connection;
      const active=status==='approved' && confirmed && online && secure && !blocked;
      const offline=!online || !secure;
      const retry=until>Date.now()?' Next check after '+time(until)+'.':'';
      if(!secure)set('pairing','warn','HTTPS needed','Open the secure VP3 Phone address.');
      else if(offline)set('pairing','warn','Offline','Reconnect to the network. VP3 will check the phone automatically.');
      else if(initial)set('pairing','neutral','Checking','Waiting for VP3 to confirm this connection.');
      else if(blocked)set('pairing','neutral','Pending','Waiting for VP3 to confirm the pending stop or disconnect.');
      else if(!confirmed)set('pairing','warn','Reconnecting',(reason||'VP3 could not confirm this phone.')+retry);
      else if(status==='pending')set('pairing','warn','Approval needed','The owner can approve this phone in Phone Tracking.');
      else if(!phone)set('pairing','warn',reason?'Disconnected':'Not paired',reason||'Scan a new pairing code from Phone Tracking.');
      else set('pairing','ok','Connected','Phone #'+phone+' · Confirmed '+time(checkedAt));
      if(!active){
        for(const key of Object.keys(titles).slice(1))set(key,'neutral','Paused',offline?'Waiting for a connection.':'Waiting for an approved phone.');
      }else{
        const showRead=(name,fallback)=>{
          const result=observations[name];
          if(!result){set(name,'neutral','Not checked',fallback);return;}
          const {tone,title,hint,at}=result;
          const stale=Date.now()-at>90000 && tone==='ok';
          set(name,stale?'neutral':tone,stale?'Check again':title,hint+' · '+time(at));
        };
        showRead('chat','Open Chat or use Check now.');
        showRead('inbox','Checking this phone’s Inbox access.');
        if(!requests) {
          if(ownerAllows===false)set('requests','warn','Owner permission','In Phone Tracking, enable Allow information requests and save.');
          else if(holderAllows===false)set('requests','warn','Your permission','Enable Allow information requests under Communication preferences.');
          else set('requests','warn','Unavailable','Check both permissions and Database Upgrade.');
        }else if(observations.requests)showRead('requests','');
        else set('requests','neutral','Allowed',Number.isSafeInteger(waiting)?waiting+' open. Check now to verify the list.':'Open Requests to check for items.');
        const {camera,notifications}=features();
        if(!camera||camera==='unsupported')set('camera','warn','Unavailable','Camera capture or live video is unavailable in this browser.');
        else if(camera==='sharing') set('camera','ok','Sharing','Live sharing is active. Stop it in Camera.');
        else if(camera==='waiting')set('camera','neutral','Waiting','Open the private preview in Chat, the map or the editor.');
        else if(camera==='reconnecting')set('camera','neutral','Reconnecting','Keep Camera open while VP3 checks the same private connection.');
        else if(camera==='reduced')set('camera','warn','Weak connection','Live video quality may drop. Move closer to Wi-Fi if possible.');
        else if(camera==='partial')set('camera','warn','Preview interrupted','Reopen the affected preview. Other viewers can stay connected.');
        else if(camera==='frozen')set('camera','warn','Camera paused','Check the local preview. If it stays frozen, stop and start sharing again.');
        else if(camera==='preview')set('camera','ok','Private preview','Only this phone can see the preview.');
        else if(camera==='starting')set('camera','neutral','Starting','Waiting for the camera.');
        else if(permission==='denied')set('camera','warn','Blocked','Allow camera access in your browser or device settings.');
        else if(camera==='error')set('camera','warn','Check camera','Open Camera for details. Sharing stays off until you start it.');
        else if(observations.camera?.tone==='warn')showRead('camera','');
        else if(camera==='requested')set('camera','neutral','Requested','Open Camera to review the request.');
        else if(!observations.camera)set('camera','neutral','Checking','Waiting for camera service status.');
        else set('camera','ok','Idle',permission==='granted'?'Permission granted. Sharing is off.':'Camera service reachable. Preview checks permission.');
        if(notifications)set('notifications',...notifications);
        else set('notifications','neutral','Unavailable','Open Notifications to check setup.');
      }
      const count=Object.values(rows).filter(({row})=>row.dataset.tone==='warn').length;
      const text=checking?'Checking…':!active?rows.pairing.state.textContent:count?count+' to review':'Connected';
      if(summary.textContent!==text)summary.textContent=text;
      panel.dataset.review=String(count>0);
      button.disabled=checking||offline||initial||blocked||(!phone&&confirmed)||!!connection.limited;
      button.textContent=checking?'Checking…':'Check now';
      const note=checking?'Rechecking the connection and approved sections…':
        complete&&active?'Check complete. Review the results above.':
        'Checks never start the camera, send messages or grant access.';
      if(notice.textContent!==note)notice.textContent=note;
    }
    // Owner diagnostics use a fixed vocabulary. A pending approval or an
    // intentionally disabled permission is not a failed read.
    function sample(){
      if(document.hidden||!session||connection.status!=='approved'||!connection.confirmed||connection.blocked)return null;
      const result={};
      for(const name of ['chat','inbox','requests']){
        const item=observations[name];
        if(!item||Date.now()-item.at>90000||name==='requests'&&!connection.requests)continue;
        const code=item.tone==='ok'?'ok':item.tone==='warn'&&({
          'Upgrade needed':'upgrade','Main Feed needed':'feed','Server response':'server',
          'Check access':'access','Please wait':'limited','Timed out':'timeout','Could not load':'network','Partial':'server'
        })[item.title];
        if(code)result[name]=code;
      }
      const {camera,notifications}=features();
      const video=({unsupported:'unsupported',reduced:'weak',partial:'interrupted',frozen:'frozen',error:'unavailable'})[camera];
      if(video)result.camera=video;
      else if(camera==='sharing'||observations.camera?.tone==='ok'&&Date.now()-observations.camera.at<=90000
        && !['waiting','reconnecting','starting'].includes(camera))result.camera='ok';
      const push=({'Install app':'install',Unsupported:'unsupported',Blocked:'permission','Permission needed':'permission',
        'App unavailable':'unavailable','Check subscription':'mismatch',Ready:'ok'})[notifications?.[1]];
      if(push)result.notifications=push;
      return result;
    }
    function report(name,tone,title,hint) {
      if(!session||!rows[name])return;
      observations[name]={tone,title,hint,at:Date.now()};
      paint();
    }
    function failed(name,error){
      if(!name||error?.name==='AbortError')return;
      if(error?.code==='upgrade_required')report(name,'warn','Upgrade needed','Ask the owner to run Database Upgrade');
      else if(error?.code==='main_feed_required')report(name,'warn','Main Feed needed','The owner needs to create a private Chat');
      else if(error?.code==='unexpected_response')report(name,'warn','Server response','VP3 did not return app data (HTTP '+error.status+')');
      else if([401,403,404,409,419].includes(error?.status))report(name,'warn','Check access','Review the pairing and section permissions');
      else if(error?.status===429)report(name,'warn','Please wait','VP3 is limiting requests. Try again later');
      else report(name,'warn',error?.code==='timeout'?'Timed out':'Could not load','Retry with Check now');
    }
    function bind(next){
      const changed=next.key!==session;
      if(changed){
        session=next.key;observations={};complete=false;permission='';checking=false;attempt++;checkedAt=0;
      }
      if(connection.requestsKey!==next.requestsKey)delete observations.requests;
      if(next.confirmed&&next.acceptedAt)checkedAt=next.acceptedAt;
      connection=next;paint();
    }
    async function refresh(){
      if(button.disabled||checking||document.hidden)return;
      const key=++attempt;
      checking=true;complete=false;paint();
      try{
        const cameraPermission=async()=>{
          try{
            const result=await navigator.permissions?.query({name:'camera'});
            if(attempt===key){permission=result?.state||'';paint();}
          }catch{/* Some WebKit versions only expose camera permission on user interaction. */}
        };
        void cameraPermission();
        await check();
      }finally{if(key===attempt){checking=false;complete=true;paint();}}
    }
    button.addEventListener('click',()=>void refresh());
    panel.addEventListener('toggle',()=>{if(panel.open&&!document.hidden&&!complete)void refresh();});
    return {bind,report,failed,sample};
  };
})();
