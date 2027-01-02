(() => {
  'use strict';
  const root = document.getElementById('phone-location');
  if (!root) return;

  const el = id => document.getElementById('phone-' + id);
  const prefix = 'vp3-phone:' + location.pathname + ':';
  // Only the device API receives the HttpOnly cookie. No GPS samples or device credentials go into web storage.
  function read(area, key) {
    try { return JSON.parse(window[area].getItem(prefix + key)); } catch { return null; }
  }
  function write(area, key, data) {
    try {
      const storage = window[area];
      if (data === null) storage.removeItem(prefix + key);
      else storage.setItem(prefix + key, JSON.stringify(data));
    } catch { /* Some private browsers disable web storage. In-memory controls still work. */ }
  }
  const receiptHost=document.getElementById('phone-response-receipt');
  const receiptDialog=document.getElementById('phone-response-dialog');
  let activeNotice=null,noticeEpoch=0;
  const dismissReceipt=()=>{activeNotice=null;hideOwnerResponse();};
  receiptDialog?.addEventListener('cancel',event=>{event.preventDefault();dismissReceipt();});
  receiptDialog?.querySelector('form')?.addEventListener('submit',event=>{event.preventDefault();dismissReceipt();});
  function hideOwnerResponse(){
    noticeEpoch++;
    if(receiptDialog?.open)receiptDialog.close();
    if(receiptHost){receiptHost.hidden=true;receiptHost.replaceChildren();}
  }
  async function openOwnerResponse(notice){
    activeNotice=notice;hideOwnerResponse();
    const epoch=noticeEpoch,fields={device_id:notice.device_id,event_ref:notice.event_ref};
    const current=()=>epoch===noticeEpoch&&!document.hidden&&!dead&&available&&device?.id===notice.device_id&&device.status==='approved';
    try{
      const data=await request('push_owner_response',fields);
      if(!current())return;
      if(data.owner_page){
        const url=new URL('phone-tracking.php',location.href);url.searchParams.set('notice',notice.target.notice_ref);location.assign(url.href);return;
      }
      receiptDialog.showModal();
      window.VP3ShowPhoneReceipt(receiptHost,data.response_receipt,()=>request('push_owner_response_file',fields),current);
    }catch{if(current()){receiptHost.textContent='This phone response is no longer available.';receiptHost.hidden=false;if(!receiptDialog.open)receiptDialog.showModal();}}
  }
  const now = () => Math.floor(Date.now() / 1000);
  const mobileActive = d => ['waiting', 'live', 'stale'].includes(d?.location_state);
  const stoppable = d => mobileActive(d) || d?.location_state === 'requested';
  const updateInterval = d => [5,15,30].includes(d?.update_interval_seconds) ? d.update_interval_seconds : 5;
  const highAccuracy = d => d?.accuracy_mode !== 'balanced';
  const secure = window.isSecureContext;
  const secretPattern = /^[A-Za-z0-9_-]{43}$/;
  const hash = location.hash.slice(1);
  if (location.hash) history.replaceState(null, '', location.pathname + location.search);
  const invite = hash.startsWith('invite=') ? new URLSearchParams(hash).get('invite') : hash;
  let claim = read('sessionStorage', 'claim');
  if (claim && (!secretPattern.test(claim.invite) || claim.expires <= now())) claim = null;
  if (invite && secretPattern.test(invite) && (!claim || claim.invite !== invite)) {
    claim = {invite, expires:now() + 300};
  }
  write('sessionStorage', 'claim', claim);
  let device = null;
  let owner = '';
  let actionBusy = false;
  let run = null;
  function storedEnd() {
    const item = read('localStorage','pending');
    return item && ['stop','denied','disconnect'].includes(item.action) && typeof item.id === 'string' &&
      Number.isSafeInteger(item.generation) ? item : null;
  }
  let pending = storedEnd();
  const scopes = ['history','places'];
  function storedWithdrawal(scope) {
    const value = read('localStorage',scope + '-withdrawal');
    if (!value || typeof value.id !== 'string' || !Number.isSafeInteger(value.generation)) return null;
    if (scope === 'places') return value.action === 'set_place_permission' && Number.isSafeInteger(value.place_permission_version) ? value : null;
    return ['stop_history','decline_history'].includes(value.action) && Number.isSafeInteger(value.history_version)
      ? value : null;
  }
  const withdrawals = {history:storedWithdrawal('history'), places:storedWithdrawal('places')};
  function matchesWithdrawal(scope, intent, d) {
    if (!intent || !d || intent.id !== d.id) return false;
    return scope === 'history' ? intent.history_version === d.history_version
      : intent.generation === d.generation && intent.place_permission_version === d.place_permission_version;
  }
  function withdrawing(scope) {
    return matchesWithdrawal(scope,withdrawals[scope],device)
      || matchesWithdrawal(scope,storedWithdrawal(scope),device);
  }
  function clearWithdrawal(scope) {
    const stored = storedWithdrawal(scope), intent = withdrawals[scope];
    if (intent && stored?.id === intent.id && stored.generation === intent.generation
      && stored.history_version === intent.history_version && stored.place_permission_version === intent.place_permission_version
      && stored.action === intent.action) {
      write('localStorage',scope + '-withdrawal',null);
    }
    withdrawals[scope] = storedWithdrawal(scope);
  }
  const arrivalKey = 'arrival-withdrawal:';
  const ruleIdPattern = /^[a-f0-9]{32}$/;
  const arrivalWithdrawals = new Map();
  function readArrivalWithdrawal(ruleId) {
    const item = read('localStorage',arrivalKey + ruleId);
    return item && item.rule_id === ruleId && typeof item.device_id === 'string'
      && Number.isSafeInteger(item.generation) && Number.isSafeInteger(item.rule_version)
      && ['decline_arrival','stop_arrival'].includes(item.action) ? item : null;
  }
  // Each rule has its own key so simultaneous withdrawals in different tabs remain independent.
  try {
    for (const key of Object.keys(localStorage)) {
      if (!key.startsWith(prefix + arrivalKey)) continue;
      const ruleId = key.slice((prefix + arrivalKey).length);
      const intent = ruleIdPattern.test(ruleId) && readArrivalWithdrawal(ruleId);
      if (intent) arrivalWithdrawals.set(ruleId,intent);
    }
  } catch { /* Offline withdrawals still work in memory when storage is disabled. */ }
  function arrivalRules() {
    return Array.isArray(device?.arrival_rules) ? device.arrival_rules.filter(rule =>
      rule && ruleIdPattern.test(rule.id) && rule.generation === device.generation && Number.isSafeInteger(rule.version)
      && typeof rule.place_name === 'string' && ['active','requested'].includes(rule.state)) : [];
  }
  function sameArrivalIntent(item,rule) {
    return !!item && item.device_id === device?.id && item.generation === device.generation
      && item.rule_id === rule.id && (item.rule_version === rule.version
        || (item.action === 'decline_arrival' && rule.state === 'active' && rule.version === item.rule_version + 1));
  }
  function endingArrival(rule) {
    return sameArrivalIntent(arrivalWithdrawals.get(rule.id),rule) || sameArrivalIntent(readArrivalWithdrawal(rule.id),rule);
  }
  function clearArrivalIntent(item) {
    const stored = readArrivalWithdrawal(item.rule_id);
    if (stored?.device_id === item.device_id && stored.generation === item.generation
      && stored.rule_version === item.rule_version && stored.action === item.action) {
      write('localStorage',arrivalKey + item.rule_id,null);
    }
    if (arrivalWithdrawals.get(item.rule_id) === item) arrivalWithdrawals.delete(item.rule_id);
  }
  function arrivalGrants() {
    return Object.fromEntries(arrivalRules().filter(rule => rule.state === 'active' && !endingArrival(rule))
      .map(rule => [rule.id,rule.version]));
  }
  let available = false;
  let initial = true;
  let info = '';
  // Only this open page can describe the browser result of its own attempt.
  let gpsNotice = null;
  const policyMessage = 'This page’s permissions policy blocks location. Ask the site owner to allow geolocation on the phone connection page.';
  function policyBlocksLocation() {
    try {
      const policy = document.permissionsPolicy || document.featurePolicy;
      return policy?.allowsFeature?.('geolocation') === false;
    } catch { return false; }
  }
  function noteGps(message) {
    gpsNotice = {id:device.id,generation:device.generation,message};
  }
  let chain = Promise.resolve();
  let currentPoll=null, missedPolls=0, pollAfter=0, rateLimitedUntil=0, acceptedAt=0, issue='', lifecycle=0;
  const reads=window.VP3PhoneReadsV1;
  const health=window.VP3PhoneHealthV1?.({
    check:checkHealth,
    features:()=>({camera:camera?.health?.(),notifications:push?.health?.()})
  });
  const reading={chat_status:'chat',information_list:'requests',camera_status:'camera'};
  const seen={};
  function phoneKey(){
    return device?[device.id,device.generation,device.status].join('/'):'';
  }
  function requestsKey(){
    const p=device?.communication;
    return p?[p.profile_id,p.revision,p.request_permission_saved].join('/'):'';
  }
  let dead = false;
  const queue = task => { chain = chain.then(task).catch(() => { info = 'Connection interrupted. Check again.'; render(); }); };
  const endpoint = new URL(root.dataset.endpoint, location.href);
  if (endpoint.origin !== location.origin) return;

  async function request(action, data = {}, keepalive = false) {
    const name=reading[action],epoch=lifecycle,identity=phoneKey(),tab=root.dataset.tab;
    const profile=action==='information_list'?requestsKey():'';
    // A location generation change does not end a camera session. Camera
    // responses are independently fenced by the holder's session revision.
    const valid=()=>epoch===lifecycle&&!dead&&(action==='camera_status'||identity===phoneKey())&&(!profile||profile===requestsKey());
    const active=()=>valid()&&!document.hidden&&available&&!pending&&navigator.onLine!==false&&tab===root.dataset.tab;
    const serial=name?(seen[name]=(seen[name]||0)+1):0;
    const report=(tone,title,hint)=>{
      if(name&&valid()&&serial===seen[name])health?.report(name,tone,title,hint);
    };
    const perform=()=>{
      if(name&&!keepalive&&window.VP3PageLeavingV1?.())throw new DOMException('Page closing','AbortError');
      return transport(action,data,keepalive);
    };
    try{
      const result=reads?await reads.read(action,perform,active,()=>report('neutral','Retrying','Waiting for VP3')):await perform();
      if(name&&!valid())throw new DOMException('Connection changed','AbortError');
      if(action==='chat_status'&&Array.isArray(result.turns)){
        report('ok',result.turns.length?'Loaded':'Empty',result.turns.length?'Messages available':'No messages on this phone');
      }else if(action==='information_list'){
        const info=result.information;
        if(!Array.isArray(info?.items)||info.profile_id!==device?.communication?.profile_id||info.profile_revision!==device?.communication?.revision)
          throw Object.assign(Error('Requests changed'),{status:409});
        report('ok',info.items.length?'Loaded':'Empty',info.items.length?'Requests available':'No requests on this phone');
      }else if(action==='camera_status')report('ok','Ready','Camera service reachable');
      return result;
    }catch(error){
      if(name&&valid()&&serial===seen[name]&&!(error.name==='AbortError'&&window.VP3PageLeavingV1?.()))health?.failed(name,error);
      // A section may lose one permission while pairing remains valid.
      // Ask the authoritative status endpoint before clearing a phone.
      if(action!=='status'&&identity&&valid()&&[401,403,419].includes(error.status)&&error.code!=='unexpected_response')schedulePoll();
      throw error;
    }
  }
  async function transport(action,data,keepalive) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), action === 'chat_send' ? 90000 : action==='task_recipe_preview'?20000 : (['information_attach_file','information_chunk','information_download'].includes(action)||(action==='task_list_reply'&&data.photo))?30000:10000);
    const target=new URL(endpoint);
    if(action==='information_attach_file')target.searchParams.set('information_file','1');
    try {
      const response = await fetch(target, {
        method:'POST', credentials:'same-origin', cache:'no-store', redirect:'error',
        mode:'same-origin', referrerPolicy:'strict-origin', signal:controller.signal, keepalive,
        headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
        body:JSON.stringify({action,...data})
      });
      const result = await response.json().catch(() => null);
      if (!response.ok || result?.ok !== true) {
        const error = new Error('Phone action unavailable');
        error.status = response.status;
        error.retryAfter=reads?.waitFor(response)||0;
        if(!result||result.ok!==false)error.code='unexpected_response';
        else if(['upgrade_required','main_feed_required','connection_changed','chat_unavailable'].includes(result.code))error.code=result.code;
        throw error;
      }
      if(action==='chat_status'&&!Array.isArray(result.turns)||action==='camera_status'&&!Object.hasOwn(result,'camera')
        ||action==='status'&&(!result.device||typeof result.device.id!=='string'||!Number.isSafeInteger(result.device.generation)
          ||!['approved','pending','denied','revoked'].includes(result.device.status)))
        throw Object.assign(Error('Incomplete phone response'),{code:'unexpected_response',status:response.status});
      return result;
    } catch(error) {
      if(controller.signal.aborted)throw Object.assign(Error('Phone check timed out'),{code:'timeout'});
      if(error instanceof TypeError)throw Object.assign(Error('Network unavailable'),{code:'network'});
      throw error;
    } finally { clearTimeout(timer); }
  }
  const scenes = window.VP3PhoneSceneCapture?.(request);
  const chatVideo = window.VP3PhoneChatVideo?.(scenes);
  const meals = window.VP3PhoneMealV1?.(request, () =>
    secure && available && !initial && !dead && !pending && !claim && device?.status === 'approved' ? device : null);
  const camera = window.VP3PhoneCameraHolder?.(request,undefined,chatVideo,meals);
  const mediaSubmission = window.VP3PhoneMediaSubmissionV1?.({scenes,beforeCapture:()=>camera?.prepareCapture?.()});
  const productionTasks=window.VP3PhoneProductionTasksV1?.({request,submission:mediaSubmission,openEditor:()=>chat?.openEditor?.()});
  const transcriptions=window.VP3PhoneTranscriptList?.(el('transcriptions'),request);
  const sharedTaskLists=window.VP3PhoneTaskListsV3?.({request});
  const mixReviews=window.VP3MixReviews?.();
  const mediaReviews=window.VP3PhoneMediaReviewsHolderV1?.({request,submission:mediaSubmission,openEditor:()=>chat?.openEditor?.()});
  const savedPlace = window.VP3PhoneSavedPlace?.(request);
  const ownerLocation = window.VP3PhoneOwnerLocationV1?.(request);
  const diagnostics = window.VP3PhoneDiagnosticsR7?.({
    busy: () => !!chatVideo?.isActive?.() || !['idle','requested','error','unsupported'].includes(camera?.health?.())
  });
  let agentWorkspace = null;
  const catchup=el('catchup');
  let notificationLanding=new URL(location.href).searchParams.has('push_event');
  let recover=true,recovering=false,recoveryScope='',retryRecovery=0;
  function clearActivity(view){
    if(!catchup)return;
    if(view)catchup.querySelector('[data-view="'+view+'"]')?.remove();
    else catchup.replaceChildren();
    catchup.hidden=!catchup.childElementCount;
  }
  function seenReplies(id){
    const last=read('localStorage','seen-replies');
    return new Set(last?.id===id&&Array.isArray(last.ids)?last.ids:[]);
  }
  function rememberReplies(id,turns){
    if(device?.id!==id||document.hidden)return;
    const ids=seenReplies(id);
    for(const row of turns)if(row.state==='replied'&&/^[a-f0-9-]{32,36}$/i.test(row.request_id))ids.add(row.request_id);
    write('localStorage','seen-replies',{id,ids:[...ids].slice(-100)});
    clearActivity('chat');
  }
  // Read snapshots only. Do not visit Inbox, mark messages read, replay a
  // submission or activate the camera while recovering an interrupted session.
  async function recoverActivity(){
    if(!chat||notificationLanding||!catchup||!recover||recovering||Date.now()<retryRecovery||document.hidden||dead||!available||initial||claim||pending||
       device?.status!=='approved'||navigator.onLine===false)return;
    recover=false;recovering=true;
    const key=recoveryScope,epoch=lifecycle,id=device.id,fields={device_id:id};
    try{
      // The just-verified status includes the permission-scoped number of
      // pending and accepted requests. Only open their contents on selection.
      const [messages,inbox]=await Promise.allSettled([
        chat.selectedTab?.()==='chat'?null:request('chat_status',fields),agentWorkspace?.refresh?.()
      ]);
      if(epoch!==lifecycle||key!==recoveryScope||!available||document.hidden||dead||device?.id!==id){recover=true;return;}
      clearActivity();
      const add=(view,label,open)=>{
        if(chat?.selectedTab?.()===view)return;
        const b=document.createElement('button');b.type='button';b.className='secondary';b.dataset.view=view;b.textContent=label;
        b.addEventListener('click',e=>{if(e.isTrusted&&device?.id===id&&key===recoveryScope&&available)void open();});
        catchup.append(b);catchup.hidden=false;
      };
      const known=seenReplies(id);
      const replies=messages.value?.turns?.filter(t=>t.state==='replied'&&!known.has(t.request_id)).length||0;
      if(replies)add('chat',replies===1?'1 new reply':replies+' new replies',()=>chat.openChat());
      const count=device.communication?.request_permission_saved===true?device.communication.information_pending:0;
      if(count)add('requests',count===1?'1 open request':count+' open requests',()=>chat.openRequests());
      const summary=agentWorkspace?.recoverySummary?.(id);
      if(summary?.approval)add('agent','Check Inbox approval',()=>chat.openAgent());
      else if(summary?.unread||summary?.needs)add('agent','Inbox · '+summary.unread+' unread · '+summary.needs+' need action'+(summary.complete?'':' (partial)'),()=>chat.openAgent());
      if([messages,inbox].some(s=>s.status==='rejected'&&![401,403,404,419].includes(s.reason?.status))){
        recover=true;retryRecovery=Date.now()+30000;
      }
    }finally{recovering=false;}
  }
  const chat = window.VP3PhoneAgentChat?.(request, {
    meals,
    camera: () => camera?.open(),
    savePlace: () => savedPlace?.open(),
    leaveAgent: () => agentWorkspace?.leave() ?? true,
    onMessages:rememberReplies,
    launchChat:()=>shell?.launchChat(),
    onTabChange: view => {
      clearActivity(view);
      shell?.show(view);
      transcriptions?.visible(view==='transcriptions');
      agentWorkspace?.setVisible(view === 'agent');
      queueMicrotask(()=>shortcuts?.wake());
      if(view==='lists')void sharedTaskLists?.open();
      if(view==='location')ownerLocation?.visible();
      queueMicrotask(()=>{if(view==='requests'&&el('information'))el('information').open=true;renderInformation();});
    }
  });
  const shareIntake=window.VP3PhoneShare?.({request,chat,mediaSubmission});
  const shortcuts=window.VP3CompanionShortcuts?.({request,lists:sharedTaskLists,
    openLists:()=>chat?.openLists(),openTrip:()=>chat?.openLocation()});
  el('open-shared-lists')?.addEventListener('click',()=>void chat?.openLists());
  el('camera-editor')?.addEventListener('click',()=>{
    el('app-settings')?.close();
    camera?.close?.();
    void chat?.openEditor?.();
  });
  const shell=window.VP3PhoneShellV1?.({chat,request,meals,openApp:ref=>agentWorkspace?.openNotification(ref),openCamera:()=>camera?.open(),refreshInbox:()=>agentWorkspace?.refreshFeed()});
  agentWorkspace = window.VP3PhoneAgentWorkspaceV1?.({shell:chat,health,onAccessChange:()=>shell?.refreshApps?.(),
    readReplies:id=>request('chat_status',{device_id:id}),seenReplies});
  const handoff=window.VP3PhoneHandoffV1?.({request:(action,body)=>new Promise((resolve,reject)=>queue(async()=>{
    try{
      if(dead||document.hidden)throw Error('Phone page not active');
      const result=await request(action,body);
      if(['handoff_offer','handoff_cancel'].includes(action)&&result.device)accept(result);
      resolve(result);
    }catch(error){reject(error);}
  })),onMoved:result=>{accept(result);info='Connection moved. Review your sharing and communication preferences.';render();schedulePoll();}});
  const push=window.VP3PhonePushSubscriptionsV1?.({request:(action,body)=>new Promise((resolve,reject)=>queue(async()=>{
    try{if(dead||document.hidden||!device||device.id!==body.device_id)throw Error('Phone connection changed');
      const result=await request(action,body);if(!dead&&result.device?.id===device?.id){accept(result);render();}resolve(result);
    }catch(error){reject(error);}
  })),onUnavailable:()=>shell?.openNotifications?.()??chat?.openConnection(),onResolved:async notification=>{
    if(dead||pending||notification.device_id!==device?.id)return;
    const target=notification.target;
    // The phone only gets a fixed, sign-in-protected destination. The PWA
    // pairing is never an owner session and never supplies a redirect URL.
    if(target.tab==='main_feed'){location.assign(new URL('./chat.php',location.href).href);return;}
    if(target.tab==='owner'){await openOwnerResponse(notification);return;}
    if(target.tab==='reminder'){const targetUrl=new URL('task-reminder-open-v2.php',location.href);targetUrl.searchParams.set('event',target.reminder_ref);location.assign(targetUrl.href);return;}
    if(target.tab==='info'){
      const delivery=device?.push?.delivery;
      const test=delivery?.last_test?.event_ref===notification.event_ref ||
        delivery?.history?.items?.some(item=>item.event_ref===notification.event_ref&&item.kind==='test');
      if(test&&shell?.openNotifications)await shell.openNotifications();
      else await chat?.openConnection();
    }
    else if(target.tab==='location'||target.tab==='phone')chat?.openLocation?.();
    else if(target.tab==='chat')chat?.openNotification(target.request_id);
    else if(target.tab==='agent')await agentWorkspace?.openNotification(target.item_refs||target.item_ref);
    else if(target.tab==='editor'){if(target.assignment_ref)await productionTasks?.openNotification(target.assignment_ref);else await mediaReviews?.openNotification(target.media_review_ref);}
    else if(target.tab==='requests'&&target.mix_ref){
      if(await chat?.openRequests?.()===false||dead||pending||notification.device_id!==device?.id)return;
      await mixReviews?.open(target.mix_ref);
    }
    else if(target.tab==='requests'&&target.shared_list_ref){
      if(await chat?.openLists?.()===false||dead||pending||notification.device_id!==device?.id)return;
      await sharedTaskLists?.openNotification(target.shared_list_ref,target.shared_task_id);
    }
    else if(target.tab==='requests'&&device?.communication?.request_permission_saved===true){
      if(await (chat?.openRequests?.()??chat?.openConnection())===false||dead||pending||notification.device_id!==device?.id)return;
      infoDetails.open=true;renderInformation();exchange?.openNotification(target.exchange_id);
    }
  }});
  const checkins=window.VP3PhoneLocationCheckinsV1?.({request:(action,body)=>new Promise((resolve,reject)=>queue(async()=>{
    try{if(dead||document.hidden||!device||device.id!==body.device_id||device.generation!==body.generation||pending)throw Error('Phone changed');
      const result=await request(action,body);if(!dead&&result.device?.id===device?.id){accept(result);render();}resolve(result);
    }catch(error){reject(error);}
  }))});
  function discardDeferred(session) {
    clearTimeout(session.timer);
    session.timer = null;
    session.next = null;
  }
  function clearSensorWatch(id) {
    if (id === null) return;
    try { navigator.geolocation.clearWatch(id); } catch { /* Cancelled readers also ignore late callbacks. */ }
  }
  // Only a confirmed holder tap creates a resumable session. Persist no fixes or credentials.
  const sameWatch=(saved,d)=>!!saved&&!!d&&saved.id===d.id&&saved.generation===d.generation
    &&saved.scope===(d.local_media_scope||'');
  function forgetSharing(d){
    if(sameWatch(read('localStorage','sharing'),d))write('localStorage','sharing',null);
  }
  function resumeSharing(){
    const saved=read('localStorage','sharing');
    if(!saved||run||pending||storedEnd()||dead||document.hidden||!available||!secure||!owner||actionBusy||!device)return;
    if(!sameWatch(saved,device)||device.status!=='approved'||!device.allow_location||!mobileActive(device)){
      write('localStorage','sharing',null);return;
    }
    if(!navigator.geolocation||navigator.onLine===false||policyBlocksLocation())return;
    const session={id:device.id,baseGeneration:device.generation,generation:device.generation,startSent:true,confirmed:true,
      watch:null,next:null,lastTime:Number(device.fix_at)||0,lastSent:null,timer:null,sending:false,needsFresh:false,
      interval:updateInterval(device),highAccuracy:highAccuracy(device)};
    run=session;
    monitor(session);
  }
  function cancelWatch() {
    const previous = run;
    run = null;
    if (previous) {
      clearSensorWatch(previous.watch);
      discardDeferred(previous);
    }
    write('sessionStorage', 'watch', null);
    return previous;
  }
  function clearPending() {
    const stored = read('localStorage', 'pending');
    if (pending && stored?.id === pending.id && stored.generation === pending.generation && stored.action === pending.action) {
      write('localStorage', 'pending', null);
    }
    if (gpsNotice?.end === pending) gpsNotice = null;
    pending = null;
  }
  function endDevice(message) {
    write('localStorage','seen-replies',null);clearActivity();
    write('localStorage','sharing',null);
    lifecycle++;issue=message;missedPolls=pollAfter=rateLimitedUntil=acceptedAt=0;
    void window.VP3OfflineShopping?.clear().catch(()=>{});
    cancelWatch();
    clearPending();
    for (const scope of scopes) clearWithdrawal(scope);
    for (const item of arrivalWithdrawals.values()) clearArrivalIntent(item);
    device = null;
    gpsNotice = null;
    owner = '';
    available = true;
    initial = false;
    info = message;
  }
  function accept(result) {
    const next = result.device;
    if (!next || typeof next.id !== 'string' || !Number.isSafeInteger(next.generation)) throw new Error('Invalid phone response');
    if (next.status === 'revoked' || next.status === 'denied') {
      endDevice('This connection has ended. Scan a new QR code to connect again.');
      return;
    }
    const awaitingStart = run && !run.confirmed && next.id === run.id && next.generation === run.baseGeneration &&
      next.status === 'approved' && next.allow_location && !mobileActive(next);
    if (run && !awaitingStart && (next.id !== run.id || next.generation !== run.generation ||
        next.status !== 'approved' || !next.allow_location || !mobileActive(next))) {forgetSharing(device);cancelWatch();}
    if (gpsNotice && !gpsNotice.end && (gpsNotice.id !== next.id || gpsNotice.generation !== next.generation)) gpsNotice = null;
    if(device&&(device.id!==next.id||device.generation!==next.generation)){
      void window.VP3OfflineShopping?.clear().catch(()=>{});
    }else if(!device){
      void window.VP3OfflineShopping?.sync().catch(()=>{});
    }
    if(device&&device.id!==next.id)lifecycle++;
    acceptedAt=Date.now();issue='';missedPolls=pollAfter=rateLimitedUntil=0;
    device = next;
    owner = typeof result.owner_name === 'string' ? result.owner_name : '';
    initial = false;
    available = true;
    if (run && (run.interval !== updateInterval(next) || run.highAccuracy !== highAccuracy(next))) {
      const replaceWatch = run.highAccuracy !== highAccuracy(next);
      run.interval = updateInterval(next);
      run.highAccuracy = highAccuracy(next);
      clearTimeout(run.timer);
      run.timer = null;
      if (replaceWatch) {
        run.next = null;
        monitor(run);
      }
      if (run) sendLatestFix(run);
    }
  }
  let commSignature='',commBusy=false,commNotice='';
  function renderCommunication(){
    const section=el('communication'),form=el('communication-form'),feedback=el('communication-feedback');if(!section||!form||!feedback)return;
    const p=device?.communication,ready=device?.status==='approved'&&available&&!pending&&secure&&!dead&&navigator.onLine!==false&&p&&typeof p.phone_e164==='string';
    section.hidden=!ready;
    if(!ready){form.replaceChildren();commSignature='';commNotice='';feedback.textContent='';return;}
    feedback.textContent=commNotice;
    const sig=device.id+'/'+p.revision+'/'+String(commBusy);
    if(sig===commSignature)return;
    commSignature=sig;form.replaceChildren();
    const add=(label,input)=>{const l=document.createElement('label');l.textContent=label;l.append(input);form.append(l);return input;};
    const field=(label,type,value)=>{const i=document.createElement('input');i.type=type;i.value=value;i.disabled=commBusy;return add(label,i);};
    const number=field('My personal phone number','tel',p.phone_e164);number.autocomplete='tel';number.maxLength=64;number.placeholder='+1 602 555 0100';
    const note=document.createElement('p');note.textContent='Only the approved account sees a masked number. Changing it clears call consent. No SMS verification is required.';form.append(note);
    const check=(label,key,disabled)=>{const i=document.createElement('input');i.type='checkbox';i.checked=p[key]===true;i.disabled=commBusy||disabled;const l=document.createElement('label');l.className='phone-communication-check';l.append(i,document.createTextNode(label));form.append(l);return i;};
    const calls=check('Allow telephone calls from this Agent','holder_calls',!p.owner_calls||!p.phone_saved);
    const proactive=check('Allow proactive check-ins','holder_proactive',!p.owner_calls||!p.phone_saved);
    const scheduled=check('Allow scheduled AI voice calls with recording and transcription','holder_scheduled_agent',!calls.checked);
    const spontaneous=check('Allow unscheduled AI voice check-ins with recording and transcription','holder_spontaneous_agent',!calls.checked||!proactive.checked);
    const updateAgentOptions=()=>{
      scheduled.disabled=commBusy||!calls.checked;
      spontaneous.disabled=commBusy||!calls.checked||!proactive.checked;
      if(scheduled.disabled&&!commBusy)scheduled.checked=false;
      if(spontaneous.disabled&&!commBusy)spontaneous.checked=false;
    };
    calls.addEventListener('change',updateAgentOptions);
    proactive.addEventListener('change',updateAgentOptions);
    const requests=check('Allow information requests','holder_requests',!p.owner_requests);
    const memory=check('Allow future relationship memory','holder_memory',false);
    calls.addEventListener('change',()=>{if(!calls.checked)proactive.checked=false;});
    proactive.addEventListener('change',()=>{if(proactive.checked&&!calls.checked)proactive.checked=false;});
    const zone=field('Time zone (IANA name)','text',p.timezone);zone.maxLength=80;zone.required=true;
    const start=field('Earliest call','time',p.window_start),end=field('Latest call','time',p.window_end);start.required=end.required=true;
    const max=field('Maximum calls per day','number',String(p.max_calls_per_day));max.min='1';max.max='3';max.required=true;
    const gap=field('Minimum minutes between calls','number',String(p.min_gap_minutes));gap.min='120';gap.max='10080';gap.required=true;
    const save=document.createElement('button');save.type='submit';save.textContent='Save communication preferences';save.disabled=commBusy;form.append(save);
    const explanation=document.createElement('p');explanation.textContent='Information exchange requires both users’ permission. Autonomous calls and relationship memory are not running yet. Existing GPS and camera permissions are separate.';form.append(explanation);
    form.onsubmit=event=>{
      event.preventDefault();
      if(!event.isTrusted||commBusy||actionBusy||pending||dead||!available||navigator.onLine===false||device?.status!=='approved'||device.communication?.revision!==p.revision)return;
      const body={device_id:device.id,generation:device.generation,communication_revision:p.revision,phone_e164:number.value,
        holder_calls:calls.checked&&!calls.disabled,holder_proactive:calls.checked&&proactive.checked&&!proactive.disabled,
        holder_scheduled_agent:scheduled.checked&&!scheduled.disabled,holder_spontaneous_agent:spontaneous.checked&&!spontaneous.disabled,
        holder_requests:requests.checked&&!requests.disabled,holder_memory:memory.checked,
        timezone:zone.value.trim(),window_start:start.value,window_end:end.value,max_calls_per_day:Number(max.value),min_gap_minutes:Number(gap.value)};
      commBusy=true;commNotice='Saving…';renderCommunication();
      queue(async()=>{try{
        if(dead||pending||!available||navigator.onLine===false||device?.id!==body.device_id||device.generation!==body.generation||device.communication?.revision!==body.communication_revision){commNotice='Connection changed. Review the current settings.';return;}
        const result=await request('save_communication_profile',body);
        if(dead||pending||device?.id!==body.device_id)return;
        accept(result);commNotice='Preferences saved. Autonomous calls remain disabled.';
      }catch(error){commNotice='Preferences could not be saved. Check the current connection and retry.';if([401,403,404].includes(error.status))reportFailure(error);else schedulePoll();}
      finally{commBusy=false;commSignature='';render();}});
    };
  }

  const infoDetails=el('information'),infoHost=el('information-host');
  const exchange=window.VP3PhoneInformationV1?.({holder:true,request,onChanged:()=>schedulePoll()});
  if(exchange&&infoHost)infoHost.append(exchange.root);
  function renderInformation(){
    if(!infoDetails||!exchange)return;
    if(device&&available&&!pending&&secure)window.VP3PhoneReplyDraftsV1?.sync(device);
    const permitted=device?.status==='approved'&&available&&!pending&&!dead&&secure&&navigator.onLine!==false&&device.communication?.request_permission_saved===true;
    infoDetails.hidden=!permitted;
    if(!permitted)infoDetails.open=false;
    const state=el('requests-status');
    if(state){
      state.hidden=Boolean(permitted);
      state.textContent=device?.status!=='approved'?'Connect and approve this phone to review requests.':
        !available||pending||dead||!secure||navigator.onLine===false?'Reconnect to review information requests.':
        device.communication?.owner_requests===false?'In Phone Tracking, the owner needs to select this phone, open Permissions, choose Allow information requests and save.':
        device.communication?.holder_requests===false?'In Phone settings, open Communication preferences, choose Allow information requests and save.':
        'Information exchange is paused. Review its permissions in Phone settings.';
    }
    el('information-summary').textContent='Information exchange'+(Number.isSafeInteger(device?.communication?.information_pending)?' ('+device.communication.information_pending+' open)':'');
    exchange.bind(device,permitted,permitted&&infoDetails.open&&!(el('requests')||el('connection')).hidden);
  }
  infoDetails?.addEventListener('toggle',renderInformation);
  el('tab-connection')?.addEventListener('click',()=>queueMicrotask(renderInformation));
  el('tab-chat')?.addEventListener('click',()=>queueMicrotask(renderInformation));
  const dialer=window.VP3RemoteDialerV1?.holder({request:dialerRequest});
  if(dialer){el('dialer-alert-host')?.append(dialer.alert);el('dialer-settings-host')?.append(dialer.prefs);}
  const managedCall=window.VP3ManagedCallUIV1?.holder({request:managedHolderRequest});
  if(managedCall)el('managed-alert-host')?.append(managedCall.root);
  function managedHolderRequest(action,body){
    return new Promise((resolve,reject)=>queue(async()=>{
      try{
        if(!dialerAvailable()||document.hidden||device.id!==body.device_id||device.generation!==body.generation||device.managed_callback?.request?.request_id!==body.managed_request_id)throw Error('Managed request changed.');
        const result=await request(action,body);
        if(device?.id!==body.device_id||pending||dead)throw Error('Connection changed.');
        accept(result);render();resolve(result);
      }catch(error){reject(error);schedulePoll();}
    }));
  }
  function dialerAvailable(){return secure&&!dead&&!pending&&available&&navigator.onLine!==false&&device?.status==='approved';}
  function dialerRequest(action,body,keepalive=false){
    return new Promise((resolve,reject)=>queue(async()=>{
      try{
        if(!dialerAvailable()||device.id!==body.device_id||device.generation!==body.generation||device.dialer?.revision!==body.dialer_revision||(!keepalive&&document.hidden))throw Error('Dialer scope changed.');
        const result=await request(action,body,keepalive);
        if(device?.id!==body.device_id||pending||dead)throw Error('Connection changed.');
        accept(result);render();resolve(result);
      }catch(error){reject(error);schedulePoll();}
    }));
  }
  function render() {
    if(activeNotice&&(!available||device?.id!==activeNotice.device_id||device.status!=='approved')){activeNotice=null;hideOwnerResponse();}
    void window.VP3OfflineShopping?.state().then(saved=>{if(el('offline-entry'))el('offline-entry').hidden=!saved||(device&&saved.id!==device.id);}).catch(()=>{});
    dialer?.bind(device,dialerAvailable());
    managedCall?.bind(device,dialerAvailable());
    renderInformation();
    renderCommunication();
    const connected = device?.status === 'approved';
    shell?.bind(device,owner,secure&&available&&!dead&&!pending&&navigator.onLine!==false);
    checkins?.bind(device,secure&&available&&!initial&&!dead&&!pending&&!actionBusy&&navigator.onLine!==false);
    handoff?.bind(device,secure&&available&&!initial&&!dead&&navigator.onLine!==false&&!pending&&!claim&&!actionBusy);
    push?.bind(device,secure&&available&&!initial&&!dead&&navigator.onLine!==false&&!pending&&!claim&&!actionBusy);
    const queued = Boolean(pending && pending.id === device?.id);
    const paired = connected && pending?.action !== 'disconnect' ? device : null;
    const recoveryKey=paired&&available?phoneKey()+'/'+requestsKey():'';
    if(recoveryScope!==recoveryKey){recoveryScope=recoveryKey;clearActivity();recover=true;retryRecovery=0;}
    scenes?.bind(paired);
    camera?.bind(paired?.id || null, owner);
    diagnostics?.bind(paired,secure&&available&&!initial&&!dead&&!pending&&navigator.onLine!==false);
    camera?.draftDevice?.(paired,secure&&available&&!dead&&!pending&&navigator.onLine!==false);
    chatVideo?.bind(paired,secure&&available&&!dead&&!pending&&navigator.onLine!==false);
    mediaSubmission?.bind(paired,secure&&available&&!dead&&!pending&&navigator.onLine!==false);
    savedPlace?.bind(paired, owner, available && !queued && navigator.onLine !== false);
    ownerLocation?.bind(paired,owner,available&&!queued&&navigator.onLine!==false&&!dead);
    transcriptions?.bind(available ? paired?.id : null);
    chat?.bind(paired?.id || null, available && navigator.onLine !== false, paired?.name, owner);
    meals?.sync();
    shareIntake?.bind(paired,secure&&available&&!dead&&!pending&&navigator.onLine!==false);
    chat?.setEditor({enabled:paired?.editor_access?.enabled===true});
    productionTasks?.bind(paired,secure&&available&&!initial&&!dead&&!pending&&navigator.onLine!==false);
    sharedTaskLists?.bind(paired,secure&&available&&!initial&&!dead&&!pending&&navigator.onLine!==false);
    const contactQR=el('open-contact-qr');
    if(contactQR)contactQR.hidden=paired?.status!=='approved';
    const remoteLink=el('open-remote'),scanLink=el('open-card-scan');
    if(remoteLink&&scanLink){
      remoteLink.hidden=scanLink.hidden=!paired||paired.status!=='approved';
      if(!remoteLink.hidden)remoteLink.href='companion-tools.php?mode=remote&device='+encodeURIComponent(paired.id);
      else remoteLink.removeAttribute('href');
    }
    shortcuts?.bind(paired,secure&&available&&!initial&&!dead&&!pending&&navigator.onLine!==false);
    mixReviews?.bind(paired,secure&&available&&!initial&&!dead&&!pending&&navigator.onLine!==false);
    mediaReviews?.bind(paired,secure&&available&&!initial&&!dead&&!pending&&navigator.onLine!==false);
    health?.bind({
      key:phoneKey(),phone:device?.id.slice(0,8),status:device?.status,online:navigator.onLine!==false,
      confirmed:available,secure,initial,blocked:queued,reason:issue,until:pollAfter,acceptedAt,
      limited:rateLimitedUntil>Date.now(),requestsKey:requestsKey(),requests:device?.communication?.request_permission_saved===true,
      ownerAllows:device?.communication?.owner_requests,holderAllows:device?.communication?.holder_requests,
      waiting:device?.communication?.information_pending
    });
    agentWorkspace?.bind(paired,secure&&available&&!initial&&!dead&&navigator.onLine!==false&&!queued&&!claim);
    const gps = Boolean(secure && navigator.geolocation);
    el('label').textContent = device?.name || 'Connect this phone';
    el('badge').textContent = device ? (connected ? 'Connected phone' : 'Pending approval') : 'Phone Tracking';
    el('details').hidden = !device;
    el('owner').textContent = owner || 'Checking account…';
    el('preference-row').hidden = !connected || !device.allow_location;
    el('preferences').textContent = 'Every ' + updateInterval(device) + ' seconds · ' +
      (highAccuracy(device) ? 'High accuracy' : 'Balanced accuracy');
    el('controls').hidden = !device && (initial || Boolean(claim));
    if(claim?.manual && claim.expires<=now()&&!actionBusy){claim=null;el('pair-code').value='';}
    el('pair-entry').hidden = !secure || Boolean(device) || Boolean(claim) || initial || !available;
    el('pair-continue').disabled = actionBusy || navigator.onLine===false;
    el('join').hidden = !secure || Boolean(device) || !claim || initial;
    if (claim?.name && el('name').value === '') el('name').value = claim.name;
    el('claim').disabled = actionBusy || navigator.onLine === false;
    el('pair-cancel').hidden=!claim?.manual;el('pair-cancel').disabled=actionBusy;
    el('start').hidden = !connected || !device.allow_location || !gps || !owner || !available || queued || !!run || mobileActive(device);
    el('start').disabled = actionBusy;
    el('stop').hidden = !connected || queued || !(run || stoppable(device));
    el('stop').textContent = device?.location_state === 'requested' && !run ? 'Decline sharing request' : 'Stop sharing';
    el('disconnect').hidden = !device || queued;
    el('retry').hidden = !secure || (!device && !claim && available) || (available && !queued);
    el('consent').textContent = connected && device.allow_location && owner
      ? 'Start sharing lets ' + owner + ' see this phone’s latest location, accuracy and update time until you stop sharing. GPS may pause while closed or locked. Updates resume when you reopen this app.' : '';
    renderPermissions(connected && device.allow_location && !queued);
    let message = 'Scan the QR code or enter a fresh pairing code from VP3 Phone Tracking.';
    let gpsState = 'Off';
    if (!secure) message = 'Open this page over HTTPS to connect and share location.';
    else if (initial) message = 'Checking your connection…';
    else if (device?.status === 'pending') message = 'Waiting for the account owner to approve this phone.';
    else if (connected) {
      message = device.allow_location ? 'You choose when to share your location.' : 'The owner has disabled location access for this phone.';
      if (device.location_state === 'requested') message = 'The owner requested your location. Tap Start sharing to allow it.';
      if (device.location_state === 'denied') message = 'The previous location attempt ended without access. Tap Start sharing to try again.';
      if (mobileActive(device) && !run) message = 'This phone has an open sharing session. You can stop it here.';
      if (run && !run.confirmed) message = 'Requesting sharing permission…';
      else if (device.location_state === 'waiting') message = 'Waiting for a fresh location from this phone…';
      const age = typeof device.fix_at === 'number' ? now() - device.fix_at : Infinity;
      if (device.location_state === 'live' && age <= 60 && age >= -5 && available) {
        gpsState = 'Shared at ' + new Date(device.fix_at*1000).toLocaleTimeString();
        message = 'VP3 received this phone’s location' + (Number.isFinite(device.accuracy) ? ' (±' + Math.round(device.accuracy) + ' m).' : '.');
      } else if (device.location_state === 'stale' || (device.location_state === 'live' && age > 60)) {
        gpsState = device.fix_at?'Last known · '+new Date(device.fix_at*1000).toLocaleString():'Last known'; message = 'VP3 is waiting for a fresh location. Locked or suspended phones may pause updates.';
      } else if (mobileActive(device) || run) gpsState = 'Awaiting update';
      if (run?.sensorMessage) message = run.sensorMessage;
      if (!run && device.allow_location && gpsNotice?.id === device.id && gpsNotice.generation === device.generation) {
        message = gpsNotice.message;
      }
      if (!gps) message = 'Location is unavailable in this browser. Open this page in a browser with location access.';
    } else if (claim) message = 'Choose a name so the owner can recognize this phone. Pairing leaves location off.';
    if (queued) {
      gpsState = 'Stopped on this page';
      message = pending.action === 'disconnect' ? 'Waiting to confirm disconnection with VP3.' :
        'Location collection stopped on this page. Waiting for VP3 to confirm.';
    } else if (!available && !initial && device) {
      gpsState = 'Unconfirmed'; message = 'Cannot reach VP3. Its current connection status is unknown.';
    }
    el('gps').textContent = gpsState;
    el('status').textContent = connected&&available&&!info&&!queued
      ? 'Connected to '+(owner||'the account owner')+'. Manage location sharing on the Location tab.'
      : secure&&info?info:message;
    if(el('location-status'))el('location-status').textContent=secure&&info?info:message;
  }
  function renderPermissions(connected) {
    const historyState = device?.history_state || 'off';
    const days = device?.history_retention_days;
    const period = days === 1 ? '1 day' : days + ' days';
    const canApprove = mobileActive(device) && available && secure && !!owner && !actionBusy && !dead && navigator.onLine !== false;
    renderArrivals(connected,canApprove);
    const endingHistory = withdrawing('history');
    el('history').hidden = !connected || !Number.isSafeInteger(device?.history_version);
    let historyText = 'Off';
    if (endingHistory) historyText = 'History is off on this phone. Waiting for VP3 to confirm.';
    else if (historyState === 'requested') historyText = (owner || 'The owner') + ' wants to keep a trail of this phone’s shared locations for ' + period + '.';
    else if (historyState === 'active') historyText = (owner || 'The owner') + ' can keep each new shared location for ' + period + '.';
    el('history-status').textContent = historyText;
    el('history-accept').hidden = el('history-decline').hidden = historyState !== 'requested' || endingHistory;
    el('history-accept').disabled = !canApprove;
    el('history-decline').disabled = actionBusy;
    el('history-stop').hidden = historyState !== 'active' || endingHistory;
    const endingPlaces = withdrawing('places');
    const allowed = device?.allow_saved_places === true;
    el('places').hidden = !connected || !mobileActive(device) || typeof device.allow_saved_places !== 'boolean';
    const who = owner || 'The owner';
    el('places-status').textContent = endingPlaces ? 'Permission withdrawn on this phone. Waiting for VP3 to confirm.'
      : allowed ? who + ' can save named places during this live session. Saved places remain until the owner deletes them.'
      : 'Allow ' + who + ' to save your current and future live locations as named places. Saved places remain until the owner deletes them.';
    el('places-allow').hidden = allowed || endingPlaces;
    el('places-allow').disabled = !canApprove;
    el('places-stop').hidden = !allowed || endingPlaces;
  }
  let arrivalSignature = '';
  function renderArrivals(connected,canApprove) {
    const rules = connected && mobileActive(device) ? arrivalRules() : [];
    const rows = rules.map(rule => ({rule,ending:endingArrival(rule)}));
    const signature = JSON.stringify([rows,owner,canApprove,actionBusy]);
    if (arrivalSignature === signature) return;
    arrivalSignature = signature;
    el('arrivals').hidden = !rows.length;
    const list = el('arrival-rules');
    list.replaceChildren();
    for (const {rule,ending} of rows) {
      const row = document.createElement('li'), name = document.createElement('h3'), status = document.createElement('p');
      row.dataset.ruleId = rule.id;
      name.textContent = rule.place_name;
      const who = owner || 'The account owner';
      if (ending) status.textContent = 'Alerts stopped on this phone. Waiting for VP3 to confirm.';
      else if (rule.state === 'active') status.textContent = who + ' can receive one private Agent Chat alert per visit here during this sharing session.';
      else status.textContent = who + ' requests one private Agent Chat alert per visit here while this phone shares live.';
      if (!ending && rule.offers_local_search) {
        status.textContent += ' An arrival can prompt the account owner to approve a local business search.';
      }
      row.append(name,status);
      if (!ending) {
        const buttons = document.createElement('div');
        buttons.className = 'phone-permission-buttons';
        function add(action,label,secondary) {
          const button = document.createElement('button');
          button.type = 'button';
          button.dataset.arrivalAction = action;
          button.textContent = label;
          button.className = secondary ? 'secondary' : '';
          button.disabled = action === 'accept_arrival' ? !canApprove : action === 'decline_arrival' && actionBusy;
          button.addEventListener('click',() => actOnArrival(rule,action));
          buttons.append(button);
        }
        if (rule.state === 'requested') {
          add('accept_arrival','Allow arrival alerts',false);
          add('decline_arrival','Decline',true);
        } else add('stop_arrival','Stop arrival alerts',true);
        row.append(buttons);
      }
      list.append(row);
    }
  }
  function reportArrivalFailure(error) {
    // A rule may have been removed while this phone was off-line. Check the credential and scope separately.
    if ([403,404,409].includes(error.status)) {
      info = 'The arrival alert changed. Checking this phone’s current permissions.';
      schedulePoll();
    } else reportFailure(error);
  }
  async function flushArrivalWithdrawals() {
    if (!device || dead || pending || navigator.onLine === false) return;
    for (const item of Array.from(arrivalWithdrawals.values())) {
      const rule = arrivalRules().find(r => r.id === item.rule_id);
      if (!rule || !sameArrivalIntent(item,rule)) { clearArrivalIntent(item); continue; }
      // A lost acceptance reply can leave a local decline one revision behind the server's active grant.
      const action = rule.state === 'active' ? 'stop_arrival' : 'decline_arrival';
      const body = {device_id:item.device_id,generation:item.generation,rule_id:item.rule_id,rule_version:rule.version};
      try {
        accept(await request(action,body));
        clearArrivalIntent(item);
        info = '';
      } catch (error) { reportArrivalFailure(error); break; }
    }
  }
  function actOnArrival(rule,action) {
    const current = arrivalRules().find(r => r.id === rule.id && r.version === rule.version && r.state === rule.state);
    if (!current || pending || dead || endingArrival(rule) || (action === 'decline_arrival' && actionBusy)) return;
    const body = {device_id:device.id,generation:device.generation,rule_id:rule.id,rule_version:rule.version};
    if (action === 'accept_arrival') {
      if (rule.state !== 'requested' || !owner || !secure || !available || actionBusy || navigator.onLine === false
        || device.status !== 'approved' || !device.allow_location || !mobileActive(device)) return;
      actionBusy = true;
      render();
      queue(async () => {
        try {
          if (!pending && !dead && available && navigator.onLine !== false && body.device_id === device?.id
            && body.generation === device.generation && !endingArrival(rule)
            && arrivalRules().some(r => r.id === rule.id && r.version === rule.version && r.state === 'requested')) {
            accept(await request(action,body)); info = '';
          }
        } catch (error) { reportArrivalFailure(error); }
        finally { actionBusy = false; render(); }
      });
      return;
    }
    if (action !== (rule.state === 'requested' ? 'decline_arrival' : 'stop_arrival')) return;
    const intent = {...body,action};
    write('localStorage',arrivalKey + rule.id,intent);
    arrivalWithdrawals.set(rule.id,intent);
    render();
    queue(async () => { await flushArrivalWithdrawals(); render(); });
  }
  function grantScope(scope) {
    if (!device || !owner || !available || dead || !secure || actionBusy || pending || withdrawing(scope)
      || navigator.onLine === false || device.status !== 'approved' || !device.allow_location || !mobileActive(device)) return;
    const history = scope === 'history';
    if (history ? device.history_state !== 'requested' : device.allow_saved_places !== false) return;
    const body = {device_id:device.id,generation:device.generation};
    if (history) body.history_version = device.history_version;
    else { body.allow_saved_places = true; body.place_permission_version = device.place_permission_version; }
    actionBusy = true;
    render();
    queue(async () => {
      try {
        if (dead || pending || withdrawing(scope) || navigator.onLine === false || body.device_id !== device?.id
          || body.generation !== device.generation || (history ? body.history_version !== device.history_version :
            body.place_permission_version !== device.place_permission_version)) return;
        accept(await request(history ? 'accept_history' : 'set_place_permission',body));
        info = '';
      } catch (error) { reportFailure(error); }
      finally { actionBusy = false; render(); }
    });
  }
  async function flushWithdrawal(scope) {
    const item = withdrawals[scope];
    if (!item || !device || pending || dead || navigator.onLine === false) return;
    if (!matchesWithdrawal(scope,item,device) || (scope === 'history'
      ? !['requested','active'].includes(device.history_state) : device.allow_saved_places !== true)) {
      clearWithdrawal(scope);
      return;
    }
    const body = {device_id:item.id,generation:device.generation};
    if (scope === 'history') body.history_version = item.history_version;
    else { body.allow_saved_places = false; body.place_permission_version = item.place_permission_version; }
    try {
      accept(await request(item.action,body));
      if (withdrawals[scope] === item) clearWithdrawal(scope);
      info = '';
    } catch (error) { reportFailure(error); }
  }
  function withdrawScope(scope) {
    if (!device || withdrawing(scope) || pending) return;
    const intent = {id:device.id,generation:device.generation};
    if (scope === 'history') {
      if (!['requested','active'].includes(device.history_state)) return;
      intent.history_version = device.history_version;
      intent.action = device.history_state === 'requested' ? 'decline_history' : 'stop_history';
    } else {
      if (!device.allow_saved_places) return;
      intent.action = 'set_place_permission';
      intent.place_permission_version = device.place_permission_version;
    }
    write('localStorage',scope + '-withdrawal',intent);
    withdrawals[scope] = intent;
    render();
    queue(async () => { await flushWithdrawal(scope); render(); });
  }
  function reportFailure(error,pairing=false) {
    if (pairing&&error.code!=='unexpected_response'&&[401,403,404].includes(error.status)) {
      endDevice('Connection expired or disconnected. Scan a new QR code to connect again.');
    } else if (!pairing&&[401,403,404,419].includes(error.status)){
      info='Access changed. Checking the phone connection.';
      schedulePoll();
    } else if (error.status === 409) {
      info = 'The phone’s permissions changed. Checking the current state.';
      schedulePoll();
    } else {
      if (run) discardDeferred(run);
      available = false;
      issue=error.code==='upgrade_required'?'The owner needs to run Database Upgrade.':
        error.code==='unexpected_response'?'The server did not return VP3 phone data (HTTP '+error.status+').':
        error.code==='timeout'?'The phone check timed out.':'Cannot reach VP3. Check your connection and try again.';
      info = pending ? '' : issue;
    }
  }
  // Persist only a terminal intent. No start request or GPS sample is ever queued for offline replay.
  function rememberEnd(action, id, generation) {
    if (!id || !Number.isSafeInteger(generation)) return;
    pending = {id,generation,action};
    write('localStorage', 'pending', pending);
  }
  async function sendEnd(keepalive = false) {
    const item = pending;
    if (!item || navigator.onLine === false || !device || item.id !== device.id) return;
    try {
      const result = await request(item.action,{device_id:item.id,generation:item.generation},keepalive);
      const message = pending === item && gpsNotice?.end === item ? gpsNotice.message : '';
      if (pending === item) clearPending();
      info = '';
      accept(result);
      if (message && device?.id === item.id) noteGps(message);
      if (item.action === 'disconnect') endDevice('Phone disconnected. Scan a new QR code to pair again.');
    } catch (error) {
      if (error.status === 409 && pending === item) { clearPending(); info = 'The sharing session changed. Checking its current state.'; schedulePoll(); }
      else reportFailure(error);
    }
    render();
  }
  function finish(action, reason = '') {
    if (!device) return;
    forgetSharing(device);
    const previous = cancelWatch();
    rememberEnd(action,device.id,previous?.startSent ? previous.generation : device.generation);
    gpsNotice = reason ? {end:pending,message:reason} : null;
    info = '';
    render();
    queue(sendEnd);
  }
  let remoteCheck='',finishedCheck='';
  function verifyConnection(id,challenge){
    if(!/^[a-f0-9]{32}$/.test(challenge||'')||remoteCheck||finishedCheck===challenge||!health||document.hidden)return;
    const current=()=>device?.id===id&&device.status==='approved'&&!dead&&!pending&&!document.hidden&&available;
    if(!current())return;
    remoteCheck=challenge;
    const epoch=lifecycle;
    // Reuse the same permission-limited reads as Check now. The next normal
    // status poll carries the result. A challenge cannot initiate capture.
    void checkHealth().then(completed=>{
      if(completed&&epoch===lifecycle&&current())finishedCheck=challenge;
    }).catch(()=>{}).finally(()=>{remoteCheck='';});
  }
  async function poll() {
    if (!secure || dead || window.VP3PageLeavingV1?.() || navigator.onLine===false) return false;
    const version=lifecycle;
    try {
      const sample=health?.sample?.();
      const result = await request('status',sample?{device_id:device.id,health:sample,health_check:finishedCheck}:{});
      if(version!==lifecycle)return false;
      info = '';
      accept(result);
      if(!result.health_check)finishedCheck='';
      else verifyConnection(result.device.id,result.health_check);
      // Retire an interrupted, unconfirmed Start. Never turn an owner's request into consent.
      const interrupted = read('sessionStorage','watch');
      if (!run && !pending && interrupted) {
        write('sessionStorage','watch',null);
        if (interrupted.id === device?.id && interrupted.generation === device.generation && mobileActive(device) && !sameWatch(read('localStorage','sharing'),device)) {
          rememberEnd('stop',device.id,device.generation);
        }
      }
      if (pending && device) {
        if (pending.id !== device.id || pending.generation !== device.generation) clearPending();
        else await sendEnd();
      }
      if(version===lifecycle)resumeSharing();
      for (const scope of scopes) await flushWithdrawal(scope);
      await flushArrivalWithdrawals();
      return version===lifecycle&&available;
    } catch (error) {
      if(version!==lifecycle)return false;
      if (!device && error.code!=='unexpected_response' && [401,403,404].includes(error.status)) {
        endDevice(claim ? '' : (hash && !secretPattern.test(invite) ? 'Invalid invitation. Scan a new QR code.' : issue));
      } else {
        reportFailure(error,true);
        if(!available){
          // Back off in the existing heartbeat. Never put a sleep in front
          // of the holder’s Stop, Disconnect or pending consent withdrawal.
          const backoff=reads?.delay(++missedPolls)||3000;
          rateLimitedUntil=error.retryAfter?Date.now()+error.retryAfter:0;
          pollAfter=Math.max(rateLimitedUntil,Date.now()+backoff);
        }
      }
      return false;
    } finally { initial = false; render(); if(version===lifecycle)void recoverActivity(); }
  }
  function schedulePoll(force=false) {
    if (dead || !secure || navigator.onLine===false) return;
    if(currentPoll)return currentPoll;
    if(!pending&&!run&&(Date.now()<rateLimitedUntil||force!==true&&Date.now()<pollAfter))return;
    const version=lifecycle;
    const work=chain.then(()=>version===lifecycle?poll():false);
    const task=work.catch(()=>false).finally(()=>{if(currentPoll===task)currentPoll=null;});
    chain=currentPoll=task;
    return task;
  }
  async function checkHealth(){
    if(!await schedulePoll(true)||device?.status!=='approved'||dead||document.hidden||pending)return;
    const data={device_id:device.id};
    const checks=[request('chat_status',data),agentWorkspace?.checkHealth?.()];
    if(device.communication?.request_permission_saved===true)checks.push(request('information_list',data));
    await Promise.allSettled(checks);
    return true;
  }

  function enterPairingCode(event){
    event.preventDefault();
    if(!event.isTrusted||actionBusy||!secure||device||claim||initial||!available||document.hidden||navigator.onLine===false)return;
    const code=el('pair-code').value.trim();
    if(!secretPattern.test(code)){info='Enter the full 43-character pairing code.';render();return;}
    // Never navigate with or persist the manually entered secret. The same
    // approved QR claim endpoint and original holder proof are used.
    claim={invite:code,expires:now()+300,manual:true};
    el('pair-code').value='';info='';render();el('name').focus();
  }
  async function claimPhone(event) {
    event.preventDefault();
    if (actionBusy || !secure || !claim || device || dead || (claim.manual&&(!event.isTrusted||document.hidden))) return;
    if(claim.expires<=now()){claim=null;write('sessionStorage','claim',null);info='This pairing code expired. Ask for a fresh code.';render();return;}
    const name = el('name').value.trim();
    if (!name) { el('name').focus(); return; }
    push?.connectGesture(event);
    actionBusy = true; info = 'Sending your connection request…'; render();
    if (!claim.key) claim.key = Array.from(crypto.getRandomValues(new Uint8Array(32)), b=>b.toString(16).padStart(2,'0')).join('');
    claim.name = name; if(!claim.manual)write('sessionStorage','claim',claim);
    const attempt=claim;
    queue(async () => {
      try {
        if(dead||claim!==attempt||device||attempt.expires<=now())return;
        const result = await request('claim',{invite:attempt.invite,name,claim_key:attempt.key});
        if(dead||claim!==attempt){schedulePoll();return;}
        accept(result); claim = null; write('sessionStorage','claim',null); info = '';
      } catch (error) {
        if ([401,403,404,409,410].includes(error.status)) {
          claim = null; write('sessionStorage','claim',null);
          info = 'This invitation expired or has been used. Ask the owner for a new QR code.';
        } else info = 'Connection request could not be confirmed. Try again.';
      } finally { actionBusy = false; render(); }
    });
  }
  function canCollect(session) {
    return run === session && available && !dead && navigator.onLine !== false && !withdrawing('places');
  }
  function historyVersion() {
    return device?.history_state === 'active' && !withdrawing('history') ? device.history_version : null;
  }
  function fresh(time) {
    return Number.isFinite(time) && time >= now() - 55 && time <= now() + 5;
  }
  function reportDelay(session) {
    return session.lastSent === null ? 0 : Math.max(0, session.lastSent + session.interval * 1000 - performance.now());
  }
  function sendLatestFix(session) {
    if (!canCollect(session) || !session.confirmed || session.sending || !session.next || session.timer !== null) return;
    const delay = reportDelay(session);
    if (delay > 0) {
      session.timer = setTimeout(() => {
        session.timer = null;
        sendLatestFix(session);
      }, Math.ceil(delay));
      return;
    }
    session.sending = true;
    queue(async () => {
      try {
        // A preceding status response may have lengthened the interval while this upload was queued.
        if (reportDelay(session) > 0) return;
        const sample = session.next;
        const sampleHistory = session.nextHistory;
        const activeGrants = arrivalGrants();
        const grants = Object.fromEntries(Object.entries(session.nextArrivals || {}).filter(([id,version]) => activeGrants[id] === version));
        session.next = null;
        if (!sample || !canCollect(session)) return;
        const time = Math.floor(sample.timestamp / 1000);
        if (!fresh(time) || time <= session.lastTime) return;
        const {latitude,longitude,accuracy} = sample.coords;
        const result = await request('fix',{device_id:session.id,generation:session.generation,latitude,longitude,accuracy,fix_at:time,
          ...(sampleHistory && sampleHistory === historyVersion() ? {history_version:sampleHistory} : {}),
          ...(Object.keys(grants).length ? {arrival_grants:grants} : {})});
        if (run !== session) return;
        session.lastTime = time;
        session.lastSent = performance.now();
        session.needsFresh = false;
        session.sensorMessage = '';
        accept(result);
        info = '';
      } catch (error) {
        if (run !== session) return;
        if ([401,403,404,409].includes(error.status)) cancelWatch();
        if (error.status === 422) {
          session.needsFresh = true;
          info = 'Waiting for a fresh GPS reading.';
        } else reportFailure(error);
      } finally {
        session.sending = false;
        // Only the newest unsent sample survives an in-flight upload, within this grant.
        if (canCollect(session)) sendLatestFix(session);
        else session.next = null;
        render();
      }
    });
  }
  function monitor(session) {
    // Ignore a late callback from a watch replaced during the same sharing session.
    const reader = {};
    session.reader = reader;
    session.needsFresh = false;
    session.hasReading = false;
    clearSensorWatch(session.watch);
    session.watch = null;
    session.refreshedAt = Date.now();
    try {
      const watch = navigator.geolocation.watchPosition(position => {
        if (!canCollect(session) || session.reader !== reader) return;
        const {latitude,longitude,accuracy} = position.coords;
        if (!fresh(Math.floor(position.timestamp / 1000)) ||
            ![latitude,longitude,accuracy].every(Number.isFinite) || Math.abs(latitude)>90 ||
            Math.abs(longitude)>180 || accuracy<0 || accuracy>40075000) return;
        session.hasReading = true;
        if (Math.floor(position.timestamp / 1000) <= session.lastTime) return;
        if (!session.next || position.timestamp >= session.next.timestamp) {
          session.next = position;
          session.nextHistory = historyVersion();
          session.nextArrivals = arrivalGrants();
        }
        sendLatestFix(session);
      }, error => {
        if (run !== session || session.reader !== reader) return;
        if (error.code === 1) {
          if (policyBlocksLocation()) stopReader(session,policyMessage);
          else finish('denied','Location permission was denied for this attempt. Check location access for this site and browser. On iPhone, open Settings → Privacy & Security → Location Services → Safari Websites and choose While Using the App.');
        } else {
          session.needsFresh = true;
          session.sensorMessage = (error.code === 3 ? 'The location request timed out.' : 'The phone could not determine its location.') +
            ' Waiting for a fresh reading.';
          render();
        }
      }, {enableHighAccuracy:session.highAccuracy,maximumAge:0,timeout:20000});
      if (run === session && session.reader === reader) session.watch = watch;
      else clearSensorWatch(watch);
    } catch {
      if (run === session) stopReader(session,policyBlocksLocation() ? policyMessage :
        'The browser could not start location updates. Tap Start sharing to try again.');
    }
  }
  function stopReader(session, message) {
    if (session.startSent) { finish('stop',message); return; }
    // The queued server grant has not left this page. Leave the owner's request intact for retry.
    cancelWatch();
    noteGps(message);
    info = '';
    render();
  }
  function start() {
    if (dead || !available || !secure || !navigator.geolocation || !owner || actionBusy || run || pending ||
        device?.status !== 'approved' || !device.allow_location || mobileActive(device)) return;
    info = '';
    if (policyBlocksLocation()) { noteGps(policyMessage); render(); return; }
    gpsNotice = null;
    const initialGeneration = device.generation;
    const session = {id:device.id,baseGeneration:initialGeneration,startSent:false,generation:initialGeneration + (device.location_state === 'requested' ? 0 : 1),
      watch:null,confirmed:false,next:null,lastTime:0,lastSent:null,timer:null,sending:false,needsFresh:false,
      interval:updateInterval(device),highAccuracy:highAccuracy(device)};
    run = session; actionBusy = true;
    write('sessionStorage','watch',{id:session.id,generation:session.generation}); render();
    // Ask for browser permission directly in the holder's tap. Send no sample until the matching server grant is confirmed.
    queue(async () => {
      try {
        if (run !== session) return;
        session.startSent = true;
        const result = await request('start',{device_id:session.id,generation:initialGeneration});
        if (run !== session) return;
        session.generation = result.device.generation;
        accept(result);
        if (run !== session) return;
        session.confirmed = true;
        write('sessionStorage','watch',null);
        write('localStorage','sharing',{id:session.id,generation:session.generation,scope:device.local_media_scope||''});
        sendLatestFix(session);
      } catch (error) {
        if (run !== session) return;
        cancelWatch();
        if (!error.status || error.status >= 500) rememberEnd('stop',session.id,session.generation);
        reportFailure(error);
      } finally { actionBusy = false; render(); }
    });
    monitor(session);
  }
  el('pair-entry').addEventListener('submit',enterPairingCode);
  el('join').addEventListener('submit',claimPhone);
  el('pair-cancel').addEventListener('click',event=>{
    if(!event.isTrusted||actionBusy||!claim?.manual)return;
    claim=null;el('name').value='';el('pair-code').value='';info='';render();el('pair-code').focus();
  });
  el('start').addEventListener('click',start);
  el('stop').addEventListener('click',() => finish('stop'));
  el('disconnect').addEventListener('click',() => finish('disconnect'));
  el('history-accept').addEventListener('click',() => grantScope('history'));
  el('history-decline').addEventListener('click',() => withdrawScope('history'));
  el('history-stop').addEventListener('click',() => withdrawScope('history'));
  el('places-allow').addEventListener('click',() => grantScope('places'));
  el('places-stop').addEventListener('click',() => withdrawScope('places'));
  el('retry').addEventListener('click',()=>schedulePoll(true));
  window.addEventListener('online',()=>{notificationLanding=false;recover=true;retryRecovery=0;schedulePoll(true);void window.VP3OfflineShopping?.sync().catch(()=>{});});
  window.addEventListener('offline',() => {
    lifecycle++;currentPoll=null;
    if (run) discardDeferred(run);
    available = false; info = ''; render();
  });
  window.addEventListener('storage',event => {
    if (typeof event.key === 'string' && event.key.startsWith(prefix + arrivalKey)) {
      const id = event.key.slice((prefix + arrivalKey).length);
      if (!ruleIdPattern.test(id)) return;
      const item = readArrivalWithdrawal(id);
      if (item) arrivalWithdrawals.set(id,item);
      else arrivalWithdrawals.delete(id);
      render(); schedulePoll(); return;
    }
    for (const scope of scopes) {
      if (event.key === prefix + scope + '-withdrawal') {
        withdrawals[scope] = storedWithdrawal(scope);
        render(); schedulePoll(); return;
      }
    }
    if(event.key===prefix+'sharing'&&run?.confirmed&&!sameWatch(read('localStorage','sharing'),device)){
      cancelWatch();schedulePoll();return;
    }
    if (event.key !== prefix+'pending') return;
    pending = storedEnd();
    if (pending && pending.id === run?.id && pending.generation === run.generation) cancelWatch();
    schedulePoll();
  });
  window.addEventListener('pagehide',() => {
    hideOwnerResponse();
    dead = true;lifecycle++;currentPoll=null;
    el('pair-code').value='';
    if(claim?.manual){claim=null;write('sessionStorage','claim',null);}
    dialer?.invalidate();
    managedCall?.invalidate();
    exchange?.clear();
    if (run) {
      const old = cancelWatch();
      // Detach the page's sensor only. A later visible page must revalidate this
      // exact approved generation and ask the OS for a fresh reading.
      if(old.confirmed&&sameWatch(read('localStorage','sharing'),device))return;
      rememberEnd('stop',old.id,old.generation);
      // Keep the pending marker until a confirmed reply or a later authoritative status.
      if (navigator.onLine !== false) void request('stop',{device_id:old.id,generation:old.generation},true).catch(()=>{});
    }
  });
  window.addEventListener('pageshow',() => { recover=true;dead = false; schedulePoll(true); });
  document.addEventListener('visibilitychange',() => { if (document.hidden){notificationLanding=false;hideOwnerResponse();exchange?.clear();dialer?.invalidate();managedCall?.invalidate();}else {recover=true;schedulePoll(true);if(activeNotice)void openOwnerResponse(activeNotice);} });
  setInterval(() => {
    if (document.hidden || dead || window.VP3PageLeavingV1?.()) return;
    if (device || !available) schedulePoll();
    // A stationary device may receive no watch events. A fresh sensor read is required to keep a marker live.
    if (run?.confirmed && canCollect(run) && !run.sending && !run.next) {
      // Allow the native reader to finish its first acquisition before replacing it.
      const interval = run.needsFresh ? 6000 : Math.max(run.interval * 1000, run.hasReading ? 0 : 25000);
      if (Date.now() - Math.max(run.refreshedAt, run.lastTime * 1000) >= interval) monitor(run);
    }
  }, 3000);
  render();
  schedulePoll();
})();
