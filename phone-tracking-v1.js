(() => {
  'use strict';
  const root = document.querySelector('#phone-workspace');
  if (!root) return;
  const chatPairing = root.dataset.chatPairing === '1';
  if (chatPairing) {
    let sameChat = false;
    try { sameChat = window.parent !== window && window.parent.STONEFELLOW_CHAT?.workingAttentionBinding === root.dataset.binding; } catch {}
    if (!sameChat) {
      document.body.textContent = 'Reopen private Agent Chat before connecting a phone.';
      return;
    }
  }
  const byId = id => document.getElementById(id);
  const status = byId('phone-status');
  const pairing = byId('phone-pairing');
  const streetDialog = byId('phone-street-consent');
  const revokeDialog = byId('phone-revoke-confirm');
  const pendingHost = byId('phone-pending');
  const handoffHost=byId('phone-handoff-pending');
  let handoffSignature='';
  const list = byId('phone-devices');
  const detail = byId('phone-detail');
  const transcriptSettings=window.VP3PhoneTranscriptSettings?.(byId('phone-transcript-settings'),request,root.dataset);
  const pushOwner=window.VP3PhonePushOwnerV1?.({host:byId('phone-push-owner'),request});
  const noticeRef=new URLSearchParams(location.search).get('notice');
  const receiptHost=byId('phone-response-receipt');
  let receiptEpoch=0;
  function clearReceipt(){
    receiptEpoch++;
    if(receiptHost){receiptHost.hidden=true;receiptHost.replaceChildren();}
  }
  async function openNotice(){
    if(!receiptHost||document.hidden||!/^[a-f0-9]{32}$/.test(noticeRef||''))return;
    const epoch=++receiptEpoch;
    try{
      const data=await request('push_notice',{notice_ref:noticeRef});
      if(epoch!==receiptEpoch||document.hidden)return;
      const r=data.response_receipt;
      if(!r){
        if(typeof data.target_url==='string'&&/^(?:chat|phone-tracking|video-editor)\.php(?:\?[^#\r\n]*)?$/.test(data.target_url))location.assign(new URL(data.target_url,location.href).href);
        return;
      }
      window.VP3ShowPhoneReceipt(receiptHost,r,()=>request('information_download',{device_id:r.device_id,generation:r.generation,
        profile_id:r.profile_id,profile_revision:r.profile_revision,exchange_id:r.exchange_id,version:r.version}),()=>epoch===receiptEpoch);
    }catch{if(epoch===receiptEpoch){receiptHost.replaceChildren(element('p','This phone response is no longer available.'));receiptHost.hidden=false;}}
  }
  void openNotice();
  const summary = byId('phone-detail-summary');
  const tripControls=byId('phone-owner-trip-controls'),shareDuration=byId('phone-owner-share-duration'),tripRemaining=byId('phone-owner-trip-remaining'),durationChoices=new Map();
  const delayPanel=byId('phone-owner-trip-delay'),delayForm=byId('phone-owner-trip-delay-form'),delayFeedback=byId('phone-owner-trip-delay-feedback');
  const delayOptions=delayForm.querySelector('fieldset');
  let delayTripRef='',delayIntent=null;
  const destinationSelect=byId('phone-trip-destination'), destinationFeedback=byId('phone-trip-destination-feedback');
  const etaOption=byId('phone-trip-eta-option'),etaInput=byId('phone-trip-eta');
  const routeControls=byId('phone-trip-route-controls'),routeToggle=byId('phone-trip-route-toggle'),routeHelp=byId('phone-trip-route-control-help');
  const etaAlerts=byId('phone-trip-eta-alerts'),etaAlertsToggle=byId('phone-trip-eta-alerts-toggle');
  const stopHost=byId('phone-trip-stop'),stopCurrent=byId('phone-trip-stop-current'),stopFavorites=byId('phone-trip-stop-favorites');
  const upcomingStops=byId('phone-trip-stop-upcoming');
  const guestControls=byId('phone-trip-guest-controls'),guestMode=byId('phone-trip-guest-mode'),guestCreate=byId('phone-trip-guest-create');
  const guestCopy=byId('phone-trip-guest-copy'),guestRevoke=byId('phone-trip-guest-revoke'),guestUrl=byId('phone-trip-guest-url');
  const guestFeedback=byId('phone-trip-guest-feedback'),guestNote=byId('phone-trip-guest-note');
  const guestReplies=byId('phone-trip-guest-replies'),guestLastReply=byId('phone-trip-guest-last-reply'),guestChat=byId('phone-trip-guest-chat');
  let guestScope='',guestWriting=false;
  const stopFavorite=byId('phone-trip-stop-favorite'),stopCompare=byId('phone-trip-stop-compare');
  const stopStatus=byId('phone-trip-stop-status'),stopAdd=byId('phone-trip-stop-add'),stopRemove=byId('phone-trip-stop-remove');
  const suggestedStop=byId('phone-trip-stop-suggestion'),suggestedDetail=byId('phone-trip-stop-suggestion-detail');
  const suggestedRefresh=byId('phone-trip-stop-suggestion-refresh'),suggestedAdd=byId('phone-trip-stop-suggestion-add');
  const suggestedDismiss=byId('phone-trip-stop-suggestion-dismiss'),shareStopFavorite=byId('phone-trip-stop-share-favorite');
  const sharedStopFavorite=byId('phone-trip-stop-shared-favorite'),removeStopFavorite=byId('phone-trip-stop-remove-favorite');
  let stopScope='',stopDraft=null,stopMessage='',stopIntent=null,stopFavoriteKey='';
  const autoEnd=byId('phone-trip-auto-end'),autoEndOption=byId('phone-trip-auto-end-option');
  const changeDestination=byId('phone-trip-change-destination'),saveShortcut=byId('phone-trip-save-shortcut');
  const pickupPanel=byId('phone-trip-pickup-request'),shortcutPanel=byId('phone-trip-shortcuts'),shortcutList=byId('phone-trip-shortcut-list');
  const pickupRequestPanel=byId('phone-pickup-request');
  const locationMemory=window.VP3PhoneLocationMemoryV1?.({host:byId('phone-location-memory'),request});
  const driveDiscovery=window.VP3PhoneDriveDiscoveryV1?.({host:byId('phone-drive-discovery'),request,refresh,remember:locationMemory?.write,previewStop:previewTripStop,
    previewVoiceStop:(id,searchRef,current)=>previewTripStop('suggestion',id,{searchRef,current}),
    addVoiceStop:(preview,current)=>setTripStop(true,false,{preview,current})});
  const tripHistory=window.VP3PhoneTripHistoryV1?.({host:byId('phone-trip-history'),
    remember:locationMemory?(device_id,trip_ref)=>locationMemory.write({choice:'remember',device_id,trip_ref}):null,
    saveStop:async(device_id,trip_ref,stop_ref,choice)=>{
      const result=await request('owner_trip_stop_remember',{device_id,trip_ref,stop_ref,choice});
      if(choice==='favorite'){savedDestinations=null;destinationRead=null;void loadDestinations();}
      return result;
    },
    load:async(id,before)=>(await request('trip_history',{device_id:id,...(before?{before}:{})})).trip_history});
  let tripActionAttempt=null,shortcutSignature='';
  const destinationChoices=new Map(),etaChoices=new Map();
  let savedDestinations=null, destinationRead=null, renderedDestinations=null, destinationDeviceId='';
  destinationSelect.addEventListener('change',()=>{
    const device=selected();
    if(!device)return;
    destinationChoices.set(device.id,destinationSelect.value);
    etaChoices.delete(device.id);
    renderDestinationPicker(device);
  });
  etaInput.addEventListener('change',()=>{const d=selected();if(d)etaChoices.set(d.id,etaInput.checked);});
  shareDuration.addEventListener('change',()=>{const d=selected();if(d)durationChoices.set(d.id,Number(shareDuration.value));});
  const preferences = byId('phone-preferences');
  const intervalSelect = preferences.elements.update_interval_seconds;
  const accuracySelect = preferences.elements.accuracy_mode;
  const saveSettings = preferences.querySelector('button[type=submit]');
  const settingsStatus = preferences.querySelector('[role=status]');
  const followStates = new Set(['requested', 'waiting', 'live', 'stale']);
  const stateLabels = {off:'Location off', requested:'Sharing requested', waiting:'Waiting for location', live:'Sharing live', stale:'Last known location', denied:'Location denied'};
  const roleLabels = {owner:'Owner', guest:'Guest', device:'Device'};
  let devices = [];
  let workspaceAgents=[{id:0,name:'Main Agent'}];
  let editorProjects=[];
  let selectedId = '';
  let followId = '';
  let linkedDevice = new URLSearchParams(location.search).get('device_id');
  const initialHealth=location.hash==='#phone-push-owner';
  const initialInformation=new URLSearchParams(location.search).get('profile')==='information';
  const initialAccess=new URLSearchParams(location.search).get('section')==='access';
  const initialManaged=new URLSearchParams(location.search).get('profile')==='managed';
  const initialTrip=new URLSearchParams(location.search).get('profile')==='trip';
  let openManagedFromLink=initialManaged;
  let resumeSelection = null;
  let choiceToRevoke = null;
  let requestNotice = null;
  let expires = 0;
  let clockDelta = 0;
  let staleAfter = 60;
  let revision = 0;
  let reading = false;
  let writing = false;
  let savingPreferencesFor = '';
  let available = false;
  let inviteVersion = 0;
  let listSignature = '';
  let detailSignature = '';
  let markerSignature = '';
  let lastFollowPoint = '';
  const seconds = () => Math.floor(Date.now() / 1000) + clockDelta;
  const selected = () => devices.find(d => d.id === selectedId && d.status === 'approved');
  const ownerShare=window.VP3PhoneOwnerLocationShareV1?.({request,now:seconds,
    allowed:id=>available&&!document.hidden&&devices.some(d=>d.id===id&&d.status==='approved'),
    onChange:(id,value)=>{const d=devices.find(d=>d.id===id);if(d){d.owner_location=value;render();}},
    onActivity:()=>render(),
    onStatus:message=>{status.textContent=message;}
  });
  function element(tag, text, className) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (className) node.className = className;
    return node;
  }
  function actionButton(action, label, className) {
    const button = element('button', label, className);
    button.type = 'button';
    button.dataset.action = action;
    return button;
  }
  function effectiveState(d) {
    if (d.location_state === 'live' && (!d.fix_at || seconds() - d.fix_at >= staleAfter)) return 'stale';
    return d.location_state;
  }
  function hasPoint(d) {
    return d.status === 'approved' && d.allow_location && ['live','stale'].includes(effectiveState(d))
      && Number.isFinite(d.latitude) && Number.isFinite(d.longitude) && d.fix_at > 0;
  }
  function connection(d) {
    return d.connected && seconds() - d.last_seen_at < staleAfter ? 'Connected' : 'Offline';
  }
  function timestamp(time) {
    return time ? new Date(time * 1000).toLocaleString(undefined, {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', second:'2-digit'}) : '—';
  }
  const leaflet = window.L;
  const map = leaflet?.map('phone-map', {
    minZoom:1, maxZoom:19, maxBounds:[[-86,-210],[86,210]], maxBoundsViscosity:.85,
    scrollWheelZoom:false, preferCanvas:true, attributionControl:true, zoomSnap:.25
  }).setView([22,0], 1.75);
  let countries, regions, labels, streets;
  const grid = map && leaflet.layerGroup().addTo(map);
  const cityPositions = [];
  const labelPositions = [];
  const markers = map && leaflet.layerGroup().addTo(map);
  const camera = window.vp3PhoneMapCameraV1(root, seconds, (id, fromMarker) => {
    // A map refresh may have replaced the triggering pin while the dialog was open.
    queueMicrotask(() => {
      if (document.hidden || byId('phone-stream-dialog').open) return;
      const marker = fromMarker && markers?.getLayers().find(layer => layer.options?.deviceId === id)?.getElement();
      const button = Array.from(list.querySelectorAll('[data-focus]')).find(item => item.dataset.focus === id);
      (marker || (!fromMarker && detail.querySelector('[data-action="open_stream"]')) || button || byId('phone-connect')).focus({preventScroll:true});
    });
  });
  const archive = window.vp3PhoneArchiveV1({
    map, leaflet, byId, element, seconds, timestamp, request, selectDevice, selected,
    available:() => available && !document.hidden, writing:() => writing, effectiveState,
    stopFollowing:() => { followId = ''; }, write:writeArchive,
    onReadDenied:reportFailure,
    onPlacesChanged:()=>{savedDestinations=null;destinationRead=null;void loadDestinations();}
  });
  byId('phone-trip-manage-places').addEventListener('click',()=>archive.openPanel('places'));

  async function loadDestinations(){
    if(!available||document.hidden||savedDestinations||destinationRead)return;
    const read={};
    destinationRead=read;
    try{
      const result=await request('places');
      if(destinationRead!==read||!available||document.hidden)return;
      savedDestinations={ready:result.destinations_ready===true,routeReady:result.route_eta_ready===true,shortcutsReady:result.shortcuts_ready===true,
        shortcuts:result.trip_shortcuts||[],places:Array.isArray(result.places)?result.places:[]};
    }catch(error){
      if(destinationRead===read&&[401,403,419].includes(error.status))reportFailure(error);
    }finally{
      if(destinationRead===read){destinationRead=null;render();}
    }
  }

  function renderDestinationPicker(device){
    const pick=destinationChoices.get(device.id)||'';
    if(destinationDeviceId!==device.id)autoEnd.value='0';
    if(destinationDeviceId!==device.id||renderedDestinations!==savedDestinations){
      destinationDeviceId=device.id;
      renderedDestinations=savedDestinations;
      destinationSelect.replaceChildren(new Option('Connected phone’s location',''));
      for(const [favorite,label] of [[true,'Favorites'],[false,'Saved places']]){
        const group=element('optgroup');group.label=label;
        for(const place of savedDestinations?.places||[]){
          if(place.favorite!==favorite)continue;
          const option=new Option(place.name+(place.accuracy>50?' (low GPS accuracy)':''),place.id);
          option.disabled=place.accuracy>50;
          group.append(option);
        }
        if(group.children.length)destinationSelect.append(group);
      }
      if(pick&&![...destinationSelect.options].some(option=>option.value===pick)){
        const unavailable=new Option('Saved destination unavailable',pick);
        unavailable.disabled=true;
        destinationSelect.append(unavailable);
      }
      destinationSelect.value=pick;
    }
    const location=device.owner_location,active=location?.trip?.current;
    const tripActive=Boolean(active&&active.state!=='ended');
    const canChange=Boolean(location?.trip?.controls_ready&&active?.plan&&location?.point&&location.point.share_ref===active.share_ref
      &&location.point.expires_epoch>seconds()&&(!location.point.ends_epoch||location.point.ends_epoch>seconds())&&['on_my_way','nearby'].includes(active.state));
    const validPick=Boolean(pick&&!destinationSelect.selectedOptions[0]?.disabled&&savedDestinations?.ready);
    destinationSelect.disabled=writing||!available||!savedDestinations?.ready||(tripActive&&!canChange);
    changeDestination.hidden=!canChange;
    changeDestination.disabled=destinationSelect.disabled||!validPick;
    saveShortcut.hidden=tripActive||!savedDestinations?.shortcutsReady;
    saveShortcut.disabled=writing||!available||!validPick;
    autoEndOption.hidden=tripActive||location?.trip?.controls_ready!==true;
    autoEnd.disabled=writing||!available;
    etaOption.hidden=!savedDestinations?.routeReady||!validPick||tripActive;
    etaInput.disabled=destinationSelect.disabled;
    etaInput.checked=etaChoices.get(device.id)===true;
    const sharing=active?.route_sharing;
    routeControls.hidden=!active?.plan||!sharing||(!sharing.enabled&&!sharing.can_enable);
    routeToggle.disabled=writing||!available||routeControls.hidden;
    const routeLabel=sharing?.enabled?'Stop sharing route and ETA':'Share route and ETA';
    if(routeToggle.textContent!==routeLabel)routeToggle.textContent=routeLabel;
    const routeNote=sharing?.enabled
      ?'Stops the road line and ETA on the paired phone. Your current position is still shared.'
      :'The routing service receives your current location and saved destination.';
    const routeMessage=routeNote+(active?.drive?' On the Way continues to use its own routing setting.':'');
    if(routeHelp.textContent!==routeMessage)routeHelp.textContent=routeMessage;
    const alert=sharing?.eta_alerts;
    etaAlerts.hidden=!alert||(!alert.enabled&&!alert.can_enable);
    etaAlertsToggle.disabled=writing||!available||etaAlerts.hidden;
    const alertLabel=alert?.enabled?'Stop ETA change alerts':'Notify this phone about ETA changes';
    if(etaAlertsToggle.textContent!==alertLabel)etaAlertsToggle.textContent=alertLabel;
    const message=savedDestinations?.ready===false?'Run Database Upgrade to use saved destinations.':'';
    if(destinationFeedback.textContent!==message)destinationFeedback.textContent=message;
  }
  function tripStopEstimate(preview){
    const eta=new Date(preview.arrival_epoch*1000).toLocaleTimeString([], {hour:'numeric',minute:'2-digit'});
    const detour=preview.detour_seconds?'+ '+Math.ceil(preview.detour_seconds/60)+' min':'Along the route';
    const combined=preview.detour_seconds?`${detour} total detour`:'No extra drive time';
    return preview.name+' · '+(preview.stop_count?`${preview.stop_count} stops · ${combined}`:detour)+' · Estimated arrival '+eta;
  }
  function renderTripStop(device){
    const trip=device?.owner_location?.trip?.current,plan=trip?.stop_plan;
    const scope=plan?[device.id,trip.trip_ref,trip.plan?.destination_revision,trip.route_sharing?.revision,plan.revision].join(':'):'';
    if(scope!==stopScope){
      stopScope=scope;stopDraft=null;stopMessage='';stopIntent=null;
      stopFavorite.value='';
    }
    stopHost.hidden=!plan||(!plan.can_plan&&!plan.stop);
    if(stopHost.hidden)return;
    const favorites=(savedDestinations?.places??[]).filter(place=>place.favorite);
    const key=JSON.stringify(favorites.map(place=>[place.id,place.name]));
    if(key!==stopFavoriteKey){
      stopFavoriteKey=key;
      const picked=stopFavorite.value;
      stopFavorite.replaceChildren(new Option('Choose a favorite',''),...favorites.map(place=>new Option(place.name,place.id)));
      if(favorites.some(place=>place.id===picked))stopFavorite.value=picked;
    }
    stopCurrent.hidden=!plan.stop;
    const stopLabel=plan.at_stop?(plan.live?'At ':'Last confirmed at '):'Next stop · ';
    stopCurrent.textContent=plan.stop?stopLabel+plan.stop.name:'';
    const upcoming=plan.upcoming??[];
    const upcomingKey=JSON.stringify(upcoming.map(stop=>stop.name));
    if(upcomingKey!==upcomingStops.dataset.names){
      upcomingStops.dataset.names=upcomingKey;
      upcomingStops.replaceChildren(...upcoming.map((stop,index)=>{
        const row=element('li',stop.name),remove=element('button','Remove');remove.type='button';
        remove.setAttribute('aria-label','Remove '+stop.name);
        remove.addEventListener('click',event=>{if(event.isTrusted)void setTripStop(false,false,null,index);});
        row.append(' ',remove);return row;
      }));
    }
    upcomingStops.hidden=!upcoming.length;
    for(const button of upcomingStops.querySelectorAll('button'))button.disabled=writing||!available;
    stopFavorites.hidden=(Boolean(plan.stop)&&!plan.can_append)||!favorites.length;
    stopFavorite.disabled=writing||!available||!plan.live;
    stopCompare.disabled=stopFavorite.disabled||!stopFavorite.value;
    const shared=plan.shared_favorite,proposal=plan.suggestion;
    shareStopFavorite.hidden=!Object.hasOwn(plan,'shared_favorite');
    shareStopFavorite.disabled=stopCompare.disabled||shared?.id===stopFavorite.value;
    sharedStopFavorite.hidden=removeStopFavorite.hidden=!shared;
    sharedStopFavorite.textContent=shared?'Shared for this trip · '+shared.name:'';
    removeStopFavorite.disabled=writing||!available;
    suggestedStop.hidden=!(proposal?.expires_epoch>seconds());
    if(!suggestedStop.hidden){
      const fresh=proposal.preview?.expires_epoch>seconds();
      suggestedDetail.textContent=fresh?tripStopEstimate(proposal.preview):proposal.name+' · Refresh for a current ETA';
      suggestedAdd.hidden=!fresh;
      suggestedRefresh.hidden=fresh;
      suggestedAdd.disabled=suggestedRefresh.disabled=writing||!available||!plan.live;
      suggestedDismiss.disabled=writing||!available;
    }else suggestedDetail.textContent='';
    stopRemove.hidden=!plan.stop;
    stopRemove.disabled=writing||!available;
    stopRemove.textContent=plan.at_stop||plan.near_stop?(upcoming.length?'Continue to next stop':'Continue to destination'):'Skip stop';
    const valid=stopDraft&&stopDraft.expires_epoch>seconds();
    stopAdd.hidden=!valid||Boolean(plan.stop&&!stopDraft?.stop_count);
    stopAdd.disabled=writing||!available||!plan.live;
    let message=stopMessage;
    if(valid&&!message)message=tripStopEstimate(stopDraft);
    if(!message&&plan.at_stop)message='Driving ETA resumes after departure.';
    if(!message&&!plan.stop)message=!plan.live?'Waiting for fresh GPS.':stopDraft?'Preview this stop again for a current estimate.':'Choose a favorite or preview a suggestion in On the Way.';
    if(stopStatus.textContent!==message)stopStatus.textContent=message;
  }
  async function previewTripStop(sourceKind,sourceId,voice=null){
    const device=selected(),trip=device?.owner_location?.trip?.current,plan=trip?.stop_plan;
    if(!available||document.hidden||writing||!plan?.can_plan||!plan.live||plan.stop&&!(plan.can_append&&sourceKind==='favorite')||!sourceId||voice&&!voice.current()){
      if(voice)throw Error('The route changed.');
      return;
    }
    const scope=stopScope;
    stopDraft=null;stopIntent=null;stopMessage=voice?'':'Calculating detour…';
    writing=true;revision++;
    render();
    try{
      const result=await request('owner_trip_stop_preview',{device_id:device.id,trip_ref:trip.trip_ref,
        destination_revision:trip.plan.destination_revision,stop_revision:plan.revision,source_kind:sourceKind,source_id:sourceId,
        ...(voice?{search_ref:voice.searchRef}:{})});
      if(voice){
        if(scope!==stopScope||!voice.current())throw Error('The route changed.');
        return result.stop_preview;
      }
      if(scope===stopScope){
        if(sourceKind==='proposed'){
          const current=selected()?.owner_location?.trip?.current?.stop_plan?.suggestion;
          if(current?.ref===sourceId)current.preview=result.stop_preview;
        }else stopDraft=result.stop_preview;
        stopMessage='';
      }
    }catch(error){
      if(voice)throw error;
      if(scope===stopScope)stopMessage=error.status?error.message:'Couldn’t calculate the detour. Try again.';
    }finally{
      writing=false;render();
      if(!voice&&scope===stopScope&&sourceKind==='suggestion'){
        stopHost.scrollIntoView({block:'nearest'});
        if(!stopAdd.hidden)stopAdd.focus({preventScroll:true});
      }
      void refresh();
    }
  }
  async function setTripStop(add,proposed=false,voice=null,queueIndex=null){
    const device=selected(),trip=device?.owner_location?.trip?.current,plan=trip?.stop_plan;
    const addButton=proposed?suggestedAdd:stopAdd;
    const preview=voice?.preview??(proposed?plan?.suggestion?.preview:stopDraft);
    const addUnavailable=voice?!voice.current()||!plan?.can_plan||!plan.live||Boolean(plan.stop):addButton.hidden||addButton.disabled;
    if(!available||document.hidden||writing||!plan||(add?(addUnavailable||!(preview?.expires_epoch>seconds())):stopRemove.hidden)){
      if(voice)throw Error('The route changed.');
      return;
    }
    const scope=stopScope,previewRef=add?preview.ref:null;
    if(stopIntent?.preview_ref!==previewRef||(stopIntent?.queue_index??null)!==queueIndex){
      stopIntent={device_id:device.id,trip_ref:trip.trip_ref,stop_revision:plan.revision,
        destination_revision:trip.plan.destination_revision,preview_ref:previewRef,request_id:crypto.randomUUID(),
        ...(queueIndex===null?{}:{queue_index:queueIndex})};
    }
    writing=true;const version=++revision;stopMessage='Updating the trip…';render();
    try{
      const result=await request('owner_trip_stop_set',stopIntent);
      if(version!==revision||scope!==stopScope){if(voice)throw Error('The route changed.');return;}
      const current=devices.find(item=>item.id===device.id);
      if(current&&result.owner_location)current.owner_location=result.owner_location;
      status.textContent=queueIndex!==null?'Upcoming stop removed.':add?'Stop added to the trip.':result.owner_location?.trip?.current?.stop_plan?.stop?'Trip continues to the next stop.':'Trip continues to the final destination.';
    }catch(error){
      if(scope===stopScope){
        if(error.status&&error.status<500){
          stopIntent=null;
          if(proposed&&plan.suggestion?.preview?.ref===previewRef)plan.suggestion.preview=null;
          else if(add)stopDraft=null;
        }
        stopMessage=error.status&&error.status<500?error.message:'Couldn’t confirm the change. Try the same action again.';
      }
      if(voice)throw error;
    }finally{writing=false;render();void refresh();}
  }
  stopFavorite.addEventListener('change',()=>{stopDraft=null;stopMessage='';stopIntent=null;renderTripStop(selected());});
  stopCompare.addEventListener('click',event=>{if(event.isTrusted)void previewTripStop('favorite',stopFavorite.value);});
  stopAdd.addEventListener('click',event=>{if(event.isTrusted)void setTripStop(true);});
  stopRemove.addEventListener('click',event=>{if(event.isTrusted)void setTripStop(false);});
  suggestedAdd.addEventListener('click',event=>{if(event.isTrusted)void setTripStop(true,true);});
  suggestedRefresh.addEventListener('click',event=>{if(event.isTrusted)void previewTripStop('proposed',selected()?.owner_location?.trip?.current?.stop_plan?.suggestion?.ref);});
  async function changeStopSuggestion(choice,target){
    const device=selected(),trip=device?.owner_location?.trip?.current;
    if(writing||!available||!trip?.stop_plan||!target)return;
    const scope=stopScope;writing=true;revision++;render();
    try{
      const result=await request('owner_trip_stop_suggestion',{device_id:device.id,trip_ref:trip.trip_ref,
        destination_revision:trip.plan.destination_revision,choice,target_ref:target});
      const current=devices.find(item=>item.id===device.id);
      if(current&&result.owner_location)current.owner_location=result.owner_location;
      if(scope===stopScope)stopMessage=choice==='dismiss'?'Stop suggestion dismissed.':choice==='share_favorite'?'Favorite shared for this trip.':'Favorite sharing stopped.';
    }catch(error){
      if(scope===stopScope)stopMessage=error.status?error.message:'Couldn’t update the suggestion. Try again.';
    }finally{writing=false;render();void refresh();}
  }
  shareStopFavorite.addEventListener('click',event=>{if(event.isTrusted)void changeStopSuggestion('share_favorite',stopFavorite.value);});
  removeStopFavorite.addEventListener('click',event=>{if(event.isTrusted)void changeStopSuggestion('remove_favorite',selected()?.owner_location?.trip?.current?.stop_plan?.shared_favorite?.id);});
  suggestedDismiss.addEventListener('click',event=>{if(event.isTrusted)void changeStopSuggestion('dismiss',selected()?.owner_location?.trip?.current?.stop_plan?.suggestion?.ref);});

  const listPanel=byId('phone-trip-list-offer');
  let displayedOffer=null,listSaving=false;
  listPanel?.addEventListener('click',async event=>{
    const button=event.target.closest('[data-list-choice]'),offer=displayedOffer;
    if(!button||!offer||listSaving)return;
    listSaving=true;
    const controls=[...listPanel.querySelectorAll('button')];controls.forEach(b=>b.disabled=true);
    try{
      const res=await fetch(root.dataset.taskApi,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({action:'trip_list_choice',csrf_token:root.dataset.csrf,owner_key:root.dataset.listOwner,agent_id:0,
          conversation_id:offer.conversation_id,message_id:offer.message_id,choice:button.dataset.listChoice})});
      const value=await res.json();if(!res.ok||!value.ok)throw Error(value.error||'Refresh the trip and try again.');
      if(displayedOffer?.message_id===offer.message_id){
        byId('phone-status').textContent=value.message;
        if(value.checklist_url){location.assign(value.checklist_url);return;}
      }
      await refresh();
    }catch(e){if(displayedOffer?.message_id===offer.message_id)listPanel.querySelector('[role=status]').textContent=e.message;}
    finally{listSaving=false;controls.forEach(b=>b.disabled=false);}
  });
  function renderTripGuest(device){
    if(listPanel){
      const offer=device?.list_offer;
      if(offer?.message_id!==displayedOffer?.message_id)listPanel.querySelector('[role=status]').textContent='';
      displayedOffer=offer;listPanel.hidden=!offer;
      listPanel.querySelector('[data-list-offer-heading]').textContent=offer?.heading||'';
      const link=listPanel.querySelector('[data-list-offer-chat]');
      if(offer)link.href='chat.php?agent=system&conversation_id='+offer.conversation_id+'&message_id='+offer.message_id;
      else link.removeAttribute('href');
    }
    const guest=device?.trip_guest,trip=device?.owner_location?.trip?.current;
    const active=guest&&trip?.trip_ref===guest.trip_ref&&trip.route_sharing?.enabled&&['on_my_way','nearby'].includes(trip.state);
    const link=active&&guest.link?.expires_epoch>seconds()?guest.link:null;
    guestControls.hidden=!active;
    const next=active?[device.id,guest.trip_ref,link?.href].join(':'):'';
    if(next!==guestScope){guestScope=next;guestFeedback.textContent='';guestUrl.hidden=true;guestMode.value=link?.mode??'eta';guestReplies.checked=Boolean(link?.allow_replies);}
    guestMode.disabled=guestCreate.disabled=guestRevoke.disabled=guestCopy.disabled=!available||writing||guestWriting;
    if(link&&!guestWriting)guestReplies.checked=link.allow_replies===true;
    guestReplies.disabled=guestCreate.disabled||guest?.replies_ready!==true;
    const last=active&&guest.last_reply;
    guestLastReply.hidden=guestChat.hidden=!last;
    guestLastReply.textContent=last?'Guest reply · '+last.label+' · '+timestamp(last.epoch):'';
    if(last)guestChat.href='chat.php?agent=system&conversation_id='+encodeURIComponent(last.conversation_id)+'&message_id='+encodeURIComponent(last.message_id);
    else guestChat.removeAttribute('href');
    guestCreate.textContent=link?'Replace link':'Create link';
    guestCopy.hidden=guestRevoke.hidden=!link;
    guestUrl.value=link?new URL(link.href,location.href).href:'';
    guestNote.textContent=link?(link.mode==='map'?'ETA + live map':'ETA only')+' · Expires when the trip ends or at '+timestamp(link.expires_epoch)+'.'
      :'Anyone with the link can view the detail you choose for this trip.';
  }
  async function changeTripGuest(mode,toggle=false){
    const device=selected(),guest=device?.trip_guest;
    if(guestControls.hidden||!guest||guestWriting||writing||!available)return;
    const allow=guestReplies.checked;
    guestWriting=true;renderTripGuest(device);
    try{
      const fields={device_id:device.id,trip_ref:guest.trip_ref};
      const result=toggle?await request('owner_trip_guest_toggle',{...fields,link_ref:guest.link.link_ref,allow_replies:allow})
        :await request('owner_trip_guest_set',{...fields,mode,allow_replies:mode!==null&&allow});
      const current=devices.find(d=>d.id===device.id);
      if(current&&current.owner_location?.trip?.current?.trip_ref===guest.trip_ref)current.trip_guest=result.trip_guest;
      renderTripGuest(selected());
      if(selected()?.id===device.id)guestFeedback.textContent=toggle?(allow?'Pickup replies enabled.':'Pickup replies turned off.'):mode===null?'Link access ended.':'Trip link ready to copy.';
    }catch(error){if(selected()?.id===device.id)guestFeedback.textContent=error.status?error.message:'Couldn’t update link access. Try again.';}
    finally{guestWriting=false;renderTripGuest(selected());void refresh();}
  }
  guestReplies.addEventListener('change',event=>{if(event.isTrusted&&selected()?.trip_guest?.link)void changeTripGuest(guestMode.value,true);});
  guestCreate.addEventListener('click',event=>{if(event.isTrusted)void changeTripGuest(guestMode.value);});
  guestRevoke.addEventListener('click',event=>{if(event.isTrusted)void changeTripGuest(null);});
  guestCopy.addEventListener('click',async event=>{
    if(!event.isTrusted||guestCopy.hidden||guestCopy.disabled||!guestUrl.value)return;
    const scope=guestScope;
    try{await navigator.clipboard.writeText(guestUrl.value);if(guestScope===scope)guestFeedback.textContent='Link copied.';}
    catch{
      if(guestScope!==scope)return;
      guestUrl.hidden=false;guestUrl.focus();guestUrl.select();guestFeedback.textContent='Select and copy the trip link.';
    }
  });
  function renderTripExtras(device){
    const location=device?.owner_location,current=location?.trip?.current,point=location?.point,pin=current?.plan?.pickup;
    const availablePin=pin&&point&&point.expires_epoch>seconds()&&(!point.ends_epoch||point.ends_epoch>seconds())&&pin.expires_epoch>seconds();
    pickupPanel.hidden=!availablePin;
    if(availablePin){
      const link=new URL('https://www.google.com/maps/search/');link.searchParams.set('api','1');link.searchParams.set('query',pin.latitude+','+pin.longitude);
      byId('phone-trip-pickup-preview').href=link.href;
      pickupPanel.querySelectorAll('button').forEach(button=>{button.disabled=writing||!available;});
    }else byId('phone-trip-pickup-preview').removeAttribute('href');
    const favorites=savedDestinations?.shortcuts.filter(item=>item.device_id===device?.id)||[];
    const tripActive=Boolean(current&&current.state!=='ended');
    const pickupRequest=location?.pickup_request,canPickup=!tripActive&&pickupRequest?.expires_epoch>seconds();
    pickupRequestPanel.hidden=!canPickup;
    const pickupPreview=byId('phone-pickup-request-preview');
    if(canPickup){
      const url=new URL('https://www.google.com/maps/search/');url.searchParams.set('api','1');url.searchParams.set('query',pickupRequest.latitude+','+pickupRequest.longitude);
      pickupPreview.href=url.href;
      byId('phone-pickup-request-time').textContent='Requested '+timestamp(pickupRequest.created_epoch)+' · expires '+timestamp(pickupRequest.expires_epoch);
      pickupRequestPanel.querySelector('[data-action="start_pickup_request"]').disabled=writing||!available||!window.isSecureContext||!navigator.geolocation;
      pickupRequestPanel.querySelector('[data-action="dismiss_pickup_request"]').disabled=writing||!available;
    }else pickupPreview.removeAttribute('href');
    shortcutPanel.hidden=!favorites.length;
    const signature=JSON.stringify([favorites,tripActive,writing,available]);
    if(signature===shortcutSignature)return;
    shortcutSignature=signature;
    shortcutList.replaceChildren();
    for(const favorite of favorites){
      const row=element('li'),start=actionButton('start_trip_shortcut',favorite.name+' · '+(favorite.duration_minutes?favorite.duration_minutes+' min':'Until stopped'));
      start.dataset.shortcut=favorite.shortcut_ref;start.disabled=tripActive||writing||!available||!window.isSecureContext||!navigator.geolocation;
      const remove=actionButton('remove_trip_shortcut','Remove');remove.dataset.shortcut=favorite.shortcut_ref;
      remove.setAttribute('aria-label','Remove shortcut for '+favorite.name);remove.disabled=writing||!available;
      row.append(start,remove);shortcutList.append(row);
    }
  }
  async function writeTripExtra(action,device,shortcut){
    if(!available||document.hidden||writing)return;
    const trip= device.owner_location?.trip?.current;
    const target={device_id:device.id};
    let apiAction;
    if(action==='save_trip_shortcut'){
      apiAction='owner_trip_save_shortcut';
      Object.assign(target,{destination_place_id:destinationSelect.value,duration_minutes:Number(shareDuration.value)});
    }else if(action==='remove_trip_shortcut'){
      apiAction='owner_trip_remove_shortcut';delete target.device_id;target.shortcut_ref=shortcut;
    }else if(action==='dismiss_pickup_request'){
      apiAction='owner_pickup_request_dismiss';target.pickup_ref=device.owner_location?.pickup_request?.pickup_ref;
      if(!target.pickup_ref)return;
    }else if(action==='send_trip_here'){
      if(!trip)return;
      apiAction='owner_trip_here';target.trip_ref=trip.trip_ref;
    }else if(action==='set_trip_route'||action==='set_trip_eta_alerts'){
      const sharing=trip?.route_sharing;
      const alerts=action==='set_trip_eta_alerts';
      const setting=alerts?sharing?.eta_alerts:sharing;
      if(!trip?.plan||!setting||(!setting.enabled&&!setting.can_enable))return;
      apiAction=alerts?'owner_trip_eta_alerts_set':'owner_trip_route_set';
      Object.assign(target,{trip_ref:trip.trip_ref,route_revision:sharing.revision,enabled:!setting.enabled});
    }else{
      if(!trip?.plan)return;
      apiAction=action==='dismiss_trip_pickup'?'owner_trip_dismiss_pickup':'owner_trip_change_destination';
      target.trip_ref=trip.trip_ref;
      if(action==='change_trip_destination')target.destination_place_id=destinationSelect.value;
      else target.pickup_ref=trip.plan.pickup?.pickup_ref;
      if(!target.destination_place_id&&!target.pickup_ref)return;
    }
    const key=JSON.stringify([apiAction,target]);
    if(tripActionAttempt?.key!==key)tripActionAttempt={key,fields:{...target,request_id:crypto.randomUUID(),...(target.trip_ref?{destination_revision:trip.plan.destination_revision}:{})}};
    writing=true;const version=++revision;status.textContent='Saving…';render();
    try{
      const result=await request(apiAction,tripActionAttempt.fields);
      if(version!==revision)return;
      tripActionAttempt=null;
      const currentDevice=devices.find(item=>item.id===device.id);
      if(result.owner_location&&currentDevice)currentDevice.owner_location=result.owner_location;
      if(Array.isArray(result.trip_shortcuts)&&savedDestinations)savedDestinations={...savedDestinations,shortcuts:result.trip_shortcuts};
      status.textContent=action==='save_trip_shortcut'?'Trip shortcut saved.':action==='remove_trip_shortcut'?'Trip shortcut removed.'
        :action==='dismiss_pickup_request'?'Pickup request dismissed.':action==='dismiss_trip_pickup'?'Pickup pin dismissed.'
        :action==='send_trip_here'?(result.notification?.state==='queued'?'I’m here saved. Notification queued.':'I’m here appears in Location.')
        :action==='set_trip_route'?(target.enabled?'Route and ETA sharing is on.':'Route and ETA sharing stopped.')
        :action==='set_trip_eta_alerts'?(target.enabled?'ETA change alerts are on for this trip.':'ETA change alerts are off.')
        :result.notification?.state==='queued'?'Destination updated. Notification queued.':'Destination updated in Location.';
    }catch(error){
      if(version!==revision)return;
      if(error.status&&error.status<500)tripActionAttempt=null;
      status.textContent=error.status&&error.status<500?error.message:'Couldn’t confirm the update. Try the same action again.';
    }finally{writing=false;render();void refresh();}
  }
  function drawCountryNames() {
    if (!labels) return;
    labels.clearLayers();
    grid.clearLayers();
    if (streets) return;
    const zoom = map.getZoom();
    const rank = zoom < 2 ? 1 : zoom < 3 ? 2 : zoom < 4 ? 3 : 6;
    const box = map.getBounds().pad(.1);
    const occupied = [];
    if (zoom >= 4 && regions && !map.hasLayer(regions)) regions.addTo(map);
    if (zoom < 4 && regions) regions.remove();
    // A local reference grid stays visible even when zoomed inside a single city.
    const span = Math.max(.0001, box.getEast()-box.getWest());
    const step = [0.0005,.001,.002,.005,.01,.02,.05,.1,.2,.5,1,2,5,10,20,30,60,90].find(x => x >= span/10) || 90;
    const style = {color:'#92aaa0',weight:1,opacity:.28,interactive:false,dashArray:'2 5'};
    for (let lng=Math.ceil(box.getWest()/step)*step; lng<=box.getEast(); lng+=step) {
      leaflet.polyline([[box.getSouth(),lng],[box.getNorth(),lng]],style).addTo(grid);
    }
    for (let lat=Math.ceil(box.getSouth()/step)*step; lat<=box.getNorth(); lat+=step) {
      leaflet.polyline([[lat,box.getWest()],[lat,box.getEast()]],style).addTo(grid);
    }
    const names = zoom > 4 ? cityPositions.filter(p => p.minZoom <= zoom+1).concat(labelPositions) : labelPositions;
    for (const pos of names) {
      if (pos.rank > rank || !box.contains([pos.y,pos.x])) continue;
      const point = map.latLngToContainerPoint([pos.y,pos.x]);
      const width = pos.name.length * 6.2 + 10;
      if (occupied.some(other => Math.abs(other.x - point.x) < (other.width + width) / 2 && Math.abs(other.y - point.y) < 18)) continue;
      occupied.push({x:point.x, y:point.y, width});
      leaflet.marker([pos.y,pos.x], {
        keyboard:false, interactive:false, pane:'shadowPane', icon:leaflet.divIcon({
          className:pos.city ? 'phone-city' : 'phone-country', html:element('span', pos.name), iconSize:[width,15], iconAnchor:[pos.city ? 2 : width/2,7.5]
        })
      }).addTo(labels);
    }
  }
  if (map) {
    map.attributionControl.setPrefix(false);
    map.attributionControl.addAttribution('Natural Earth');
    leaflet.control.scale({imperial:false}).addTo(map);
    map.on('dragstart', () => { if (followId) { followId = ''; render(); } });
    map.on('moveend', drawCountryNames);
    fetch(root.dataset.basemap, {credentials:'same-origin'}).then(r => {
      if (!r.ok) throw new Error();
      return r.json();
    }).then(data => {
      countries = leaflet.geoJSON(data, {interactive:false, style:{color:'#a5bcae',weight:1,opacity:.85,fillColor:'#edf0e6',fillOpacity:1}});
      if (!streets) countries.addTo(map).bringToBack();
      regions = leaflet.geoJSON(data.regions, {interactive:false,style:{color:'#a9bbac',weight:1,opacity:.8}});
      cityPositions.push(...data.cities.map(([y,x,name,minZoom]) => ({x,y,name,minZoom,city:true,rank:0})));
      labels = leaflet.layerGroup().addTo(map);
      labelPositions.push(...data.features.map(f => f.properties).sort((a,b) => a.rank-b.rank));
      drawCountryNames();
    }).catch(() => { byId('phone-map').setAttribute('aria-label','Country outlines could not load. Phone locations are also listed below.'); });
  } else {
    byId('phone-map').textContent = 'Map unavailable. Location details appear below.';
    byId('phone-streets').disabled = true;
  }
  function removeStreets() {
    if (streets) {
      map.removeLayer(streets);
      streets = null;
      if (countries) countries.addTo(map).bringToBack();
      drawCountryNames();
      byId('phone-streets').textContent = 'Street detail';
    }
  }
  byId('phone-streets').addEventListener('click', () => streets ? removeStreets() : streetDialog.showModal());
  byId('phone-street-accept').addEventListener('click', () => {
    streetDialog.close();
    if (streets || !map) return;
    if (countries) countries.remove();
    regions?.remove();
    grid.clearLayers();
    labels?.clearLayers();
    streets = leaflet.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom:19, keepBuffer:0, updateWhenIdle:true, referrerPolicy:'origin',
      attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a>'
    }).addTo(map);
    byId('phone-streets').textContent = 'Use local map';
    if (selected() && hasPoint(selected())) focusPoint(selected());
  });
  for (const id of ['phone-street-cancel','phone-street-close']) byId(id).addEventListener('click', () => streetDialog.close());
  function focusPoint(d) {
    if (!map || !hasPoint(d)) return;
    map.setView([d.latitude,d.longitude], streets ? 16 : 7, {animate:false});
  }
  function fitPhones() {
    if (!map) return;
    const points = devices.filter(hasPoint).map(d => [d.latitude,d.longitude]);
    if (points.length) {
      map.fitBounds(points, {padding:[38,38], maxZoom:streets ? 16 : 7, animate:false});
    }
  }
  byId('phone-fit').addEventListener('click', () => { followId = ''; fitPhones(); render(); });
  function renderMarkers() {
    const withPoint = devices.filter(hasPoint);
    const liveCount = withPoint.filter(d => effectiveState(d) === 'live').length;
    const staleCount = withPoint.length - liveCount;
    byId('phone-map-count').textContent = !available ? 'Location unavailable' :
      (staleCount ? liveCount+' live · '+staleCount+' last known' : liveCount ? liveCount+' sharing live' : 'No live locations');
    byId('phone-fit').disabled = !map || !withPoint.length;
    const signature = JSON.stringify([selectedId, withPoint.map(d => [d.id,d.name,d.latitude,d.longitude,d.accuracy,effectiveState(d),camera.liveCamera(d)?.session_id])]);
    if (!map || signature === markerSignature) return;
    const wasEmpty = markers.getLayers().length === 0;
    markerSignature = signature;
    markers.clearLayers();
    for (const d of withPoint) {
      const stale = effectiveState(d) === 'stale';
      const coordinate = [d.latitude,d.longitude];
      if (Number.isFinite(d.accuracy) && d.accuracy > 0) {
        leaflet.circle(coordinate, {radius:d.accuracy, interactive:false, color:stale ? '#966d36' : '#14725c', weight:1.25, fillOpacity:.16}).addTo(markers);
      }
      const streaming = Boolean(camera.liveCamera(d));
      const title = d.name+' · '+stateLabels[effectiveState(d)]+(streaming ? ' · Open live camera' : '');
      const marker = leaflet.marker(coordinate, {
        title, alt:title, deviceId:d.id, zIndexOffset:d.id === selectedId ? 1000 : 0,
        icon:leaflet.divIcon({className:'phone-map-marker'+(stale ? ' is-stale' : '')+(d.id === selectedId ? ' is-selected' : '')
          +(streaming ? ' is-streaming' : ''),iconSize:[18,18],iconAnchor:[9,9]})
      }).bindTooltip(element('span',title),{direction:'top',offset:[0,-11]}).on('click', () => {
        const device = devices.find(device => device.id === d.id);
        selectDevice(d.id);
        if (camera.liveCamera(device)) camera.open(device,true);
      }).addTo(markers);
      const icon = marker.getElement();
      icon.setAttribute('aria-label',title);
      if (streaming) icon.setAttribute('aria-haspopup','dialog');
      icon.addEventListener('keydown', event => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        event.preventDefault();
        event.stopPropagation();
        marker.fire('click');
      });
    }
    const followed = withPoint.find(d => d.id === followId);
    if (followed) {
      const position = [followed.latitude,followed.longitude].join(',');
      if (wasEmpty) focusPoint(followed);
      else if (lastFollowPoint !== position) map.panTo([followed.latitude,followed.longitude], {animate:false});
      lastFollowPoint = position;
    } else if (wasEmpty && withPoint.length) fitPhones();
    if (!withPoint.length && !wasEmpty && !archive.hasMapData()) {
      removeStreets();
      map.setView([22,0],1.75,{animate:false});
    }
  }
  function selectDevice(id) {
    if (!devices.some(d => d.id === id && d.status === 'approved')) return;
    linkedDevice = null;
    if (id !== selectedId) followId = '';
    selectedId = id;
    dashboard?.choose();
    if (selected()) focusPoint(selected());
    render();
    void loadDestinations();
  }
  function renderList(approved) {
    const signature = JSON.stringify([available, selectedId, approved.map(d => [d.id,d.name,d.role,connection(d),effectiveState(d),d.checkins,d.owner_location?.pickup_request?.expires_epoch>seconds()])]);
    if (listSignature === signature) return;
    const focusedId = list.contains(document.activeElement) ? document.activeElement.closest('[data-device-id]')?.dataset.deviceId : '';
    listSignature = signature;
    list.replaceChildren();
    if (!approved.length) {
      list.append(element('p', available ? 'No phones connected. Use + Connect Phone to pair your first phone.' : 'Phone information is unavailable.', 'phone-empty'));
    }
    for (const d of approved) {
      const wrapper = element('div');
      wrapper.dataset.deviceId = d.id;
      const button = element('button', undefined, 'phone-device');
      button.type = 'button';
      button.dataset.focus = d.id;
      button.setAttribute('aria-pressed', String(d.id === selectedId));
      const heading = element('span',undefined,'phone-device-heading');
      heading.append(element('strong',d.name),element('span',roleLabels[d.role] || 'Device','phone-role'));
      button.append(heading, element('small', connection(d)+' · '+stateLabels[effectiveState(d)]));
      if(d.owner_location?.pickup_request?.expires_epoch>seconds())button.append(element('small','Pickup requested'));
      const visit=d.checkins?.active;
      if(visit){const mins=Math.floor(visit.duration_seconds/60);button.append(element('small','Checked in'+(visit.label?' at '+visit.label:'')+' · '+Math.floor(mins/60)+'h '+mins%60+'m'));}
      else if(d.checkins?.recent?.[0]?.reason==='left_area')button.append(element('small','Automatically checked out after leaving.'));
      button.addEventListener('click', () => selectDevice(d.id));
      wrapper.append(button);
      list.append(wrapper);
      if (focusedId === d.id) button.focus({preventScroll:true});
    }
  }
  // The map remains the main workspace. These tabs are scoped to its selected phone.
  let profileTab='communication',profileDevice='',profileSignature='';
  const dashboard=!chatPairing&&window.VP3PhoneDashboardV1?.({
    root,detail,list,element,request,connection,timestamp,refresh,selected,selectDevice,
    state:d=>stateLabels[effectiveState(d)],profile:key=>{
      if(key!==profileTab){profileTab=key;profileSignature='';renderCommunication(selected());}
    }
  });
  if(!linkedDevice&&dashboard?.savedId)selectedId=dashboard.savedId;
  const exchange=window.VP3PhoneInformationV1?.({request,onChanged:()=>{void refresh();}});
  const dialerOwner=window.VP3RemoteDialerV1?.owner({request:dialerOwnerRequest});
  const managedOwner=window.VP3ManagedCallUIV1?.owner({request:managedOwnerRequest,directRoot:dialerOwner?.root,openBrowser:(d,source)=>{
    if(window.VP3PhoneWorkspaceV1?.openConnectedPhone?.(d,source)!==true)status.textContent='Review the current connected phone and assigned line before calling.';
  }});
  if(managedOwner)byId('phone-dialer-owner-host')?.append(managedOwner.root);
  else if(dialerOwner)byId('phone-dialer-owner-host')?.append(dialerOwner.root);
  async function managedOwnerRequest(action,fields){
    const d=selected();
    if(!available||writing||document.hidden||!d||d.id!==fields.device_id||d.generation!==fields.generation)throw Error('Selected phone changed.');
    writing=true;const version=++revision;
    try{
      const result=await request(action,fields);
      if(version!==revision||document.hidden)throw Error('View changed.');
      const index=devices.findIndex(x=>x.id===d.id&&x.generation===d.generation&&x.communication?.revision===d.communication?.revision);
      if(index<0)throw Error('Connected profile changed.');
      devices[index]={...devices[index],managed_callback:result.managed_callback};render();return result;
    }finally{writing=false;void refresh();}
  }
  async function dialerOwnerRequest(action,fields){
    const d=selected();
    if(!available||writing||document.hidden||!d||d.id!==fields.device_id||d.generation!==fields.generation||d.dialer?.revision!==fields.dialer_revision)throw Error('Selected phone changed.');
    writing=true;const version=++revision;
    try{
      const result=await request(action,fields);
      if(version!==revision||document.hidden)throw Error('View changed.');
      const index=devices.findIndex(x=>x.id===d.id&&x.generation===d.generation&&x.dialer?.revision===d.dialer.revision);
      if(index<0||result.dialer?.revision!==d.dialer.revision)throw Error('Dialer changed.');
      devices[index]={...devices[index],dialer:result.dialer};render();return result;
    }finally{writing=false;void refresh();}
  }
  function connectedCallReady(d){
    const p=d?.communication,link=d?.agent_chat;
    return p?.call_permission_saved===true&&/^[a-f0-9]{32}$/.test(p.profile_id||'')
      &&Number.isSafeInteger(p.revision)&&p.revision>0&&Number.isSafeInteger(p.phone_revision)&&p.phone_revision>0
      &&Number.isSafeInteger(link?.conversation_id)&&link.conversation_id>0&&Number.isSafeInteger(link.agent_id)&&link.agent_id>=0
      &&typeof window.VP3PhoneWorkspaceV1?.openConnectedPhone==='function';
  }
  function renderCommunication(d){
    const host=byId('phone-communication-profile');if(!host)return;
    host.hidden=!d;
    if(!d){exchange?.bind(null,false,false);host.replaceChildren();profileDevice='';profileSignature='';return;}
    if(profileDevice!==d.id){profileDevice=d.id;profileTab=initialAccess?'permissions':initialInformation&&linkedDevice===d.id?'information':'communication';profileSignature='';}
    exchange?.bind(d,available&&!document.hidden,profileTab==='information');
    if(profileTab==='information'&&exchange&&host.contains(exchange.root)&&host.dataset.exchangeDevice===d.id)return;
    const p=d.communication;
    const extra=profileTab==='activity'?[connection(d),d.last_seen_at,effectiveState(d),d.history_state,d.history_retention_days,Boolean(camera.liveCamera(d)),Boolean(d.agent_chat?.conversation_id)]:profileTab==='permissions'?[d.allow_location,d.holder_can_save_places,Boolean(camera.liveCamera(d)),writing]:[d.agent_chat,connectedCallReady(d)];
    const sig=JSON.stringify([d.id,d.generation,p,profileTab,extra,d.push,d.agent_access,d.owner_pwa,d.editor_access,editorProjects]);
    if(sig===profileSignature)return;
    // Do not overwrite an in-progress permission form on an unrelated GPS poll.
    const focused=host.contains(document.activeElement)&&document.activeElement.closest('form');
    const oldRev=host.dataset.profileRevision,oldAgentRev=host.dataset.agentAccessRevision,oldEditorRev=host.dataset.editorAccessRevision;
    if(focused&&oldRev===String(p?.revision??'')&&oldAgentRev===String(d.agent_access?.revision??'')&&oldEditorRev===String(d.editor_access?.revision??'')&&host.dataset.editorDestinationRevision===String(d.editor_access?.destination?.revision??'')&&profileTab==='permissions'&&!writing)return;
    profileSignature=sig;host.dataset.profileRevision=String(p?.revision??'');host.dataset.agentAccessRevision=String(d.agent_access?.revision??'');host.dataset.editorAccessRevision=String(d.editor_access?.revision??'');host.dataset.editorDestinationRevision=String(d.editor_access?.destination?.revision??'');host.replaceChildren();
    host.append(element('h3','Connected user'));
    const tabs=element('div',undefined,'phone-profile-tabs');tabs.setAttribute('aria-label','Connected user sections');
    for(const [key,title] of [['communication','Communication'],['permissions','Permissions'],['information','Information'],['activity','Activity']]){
      const b=element('button',title);b.type='button';b.setAttribute('aria-pressed',String(key===profileTab));
      b.addEventListener('click',()=>{profileTab=key;profileSignature='';renderCommunication(selected());});tabs.append(b);
    }
    host.append(tabs);
    const facts=element('dl',undefined,'phone-info');
    const field=(key,val)=>facts.append(element('dt',key),element('dd',String(val)));
    if(profileTab==='communication'){
      if(!p){host.append(element('p','Communication preferences require the latest Cloud upgrade.','phone-detail-meta'));return;}
      field('Personal number',p?.phone_saved?p.phone_masked:'Not saved');
      field('Telephone calls',p?.call_permission_saved?'Both permissions saved':p?.owner_calls?'Awaiting phone holder':'Not allowed');
      field('Proactive check-ins',p?.proactive_permission_saved?'Preference saved':'Off');
      field('Information requests',p?.request_permission_saved?'Preference saved':'Off');
      if(p){field('Calling hours',p.window_start+' – '+p.window_end+' · '+p.timezone);field('Call limit',p.max_calls_per_day+' per day · '+p.min_gap_minutes+' min between calls');}
      host.append(facts);
      const ready=connectedCallReady(d);
      const actions=element('div',undefined,'phone-command-row'),call=actionButton('open_connected_call','Call phone','phone-primary');call.disabled=!ready;actions.append(call);host.append(actions);
      host.append(element('p',ready?'Place a user-requested call with your assigned line. The Phone drawer will ask for confirmation.':!p.call_permission_saved?'Both calling permissions are required.':!d.agent_chat?.conversation_id?'Open the paired phone chat to establish its linked conversation.':'The assigned browser calling service is unavailable.','phone-detail-meta'));
      host.append(element('p','Autonomous Agent calls remain disabled. Use Information to share updates or send requests.','phone-detail-meta'));
    }else if(profileTab==='permissions'){
      const access=d.agent_access,agentForm=element('form',undefined,'phone-profile-form');
      const allow=element('input');allow.type='checkbox';allow.checked=access?.enabled===true;allow.disabled=writing||access?.ready!==true;
      const allowLabel=element('label',undefined,'phone-profile-check');allowLabel.append(allow,element('span','Allow Inbox access on this phone without signing in'));
      const agentChoice=element('select');agentChoice.setAttribute('aria-label','Agent for this phone');
      const mainAgent=workspaceAgents.find(a=>a.id===access?.main_feed_agent);
      for(const a of workspaceAgents){
        const label=(a===mainAgent?'Main Feed · ':'')+a.name+(a.id===0?' · Original Chat':'');
        const option=element('option',label);option.value=String(a.id);agentChoice.append(option);
      }
      agentChoice.value=String(access?.revision?access.agent_id:access?.main_feed_agent??0);agentChoice.disabled=writing;
      const warning={
        renew_approval:'The saved approval needs confirmation for the current account. Confirm Inbox access for this phone again.',
        pairing_changed:'The earlier approval belongs to a different pairing. Check this phone’s number before approving.',
        owner_session_only:'Inbox access currently requires a signed-in owner. Approve this phone for use without sign-in.',
        agent_unavailable:'The saved Agent is unavailable. Choose an active Agent.',
        no_private_chat:d.owner_pwa?'This Inbox has no linked private Chat. Owner notifications work independently.':'Inbox is approved. This Agent has no private Chat. Choose the Agent where you create drafts and images, or use + in Chats to start a conversation with this Agent.'
      }[access?.approval_reason];
      const grant=element('button','Save Inbox access','phone-primary');grant.type='submit';grant.disabled=writing||access?.ready!==true;
      agentForm.append(element('h4','Inbox access'),element('p',d.name+' (#'+d.id.slice(0,8)+') · '+(access?.enabled?'Approved':'Not approved'),'phone-detail-meta'),allowLabel,element('p','Share private email review and confirmed sends, canvases, images and results from the selected Agent. For requests, also select Allow information requests below and save permissions.'),agentChoice,grant);
      if(warning)agentForm.insertBefore(element('p',warning,'phone-detail-meta'),allowLabel);
      if(d.owner_pwa){
        agentForm.insertBefore(element('p','Manage owner alerts in Agent Chat → Notifications. This setting only changes the phone’s Inbox.','phone-detail-meta'),allowLabel);
      }else if(mainAgent){
        const advice=element('p',undefined,'phone-detail-meta'),useFeed=element('button','Use Main Feed');
        useFeed.type='button';useFeed.disabled=writing||access?.ready!==true;
        const explain=()=>{
          const toFeed=agentChoice.value===String(mainAgent.id);
          const changed=access.enabled&&agentChoice.value!==String(access.agent_id);
          useFeed.hidden=toFeed||!allow.checked;
          advice.hidden=!allow.checked;
          advice.textContent=(toFeed?'Main Feed selected for '+d.name+'. ':
            'This Inbox is separate from Main Feed. Main Feed alerts will skip this phone. ')+
            (changed?'Save Inbox access to replace the existing Inbox permission on this phone. The pairing and Chat history stay intact.':'');
        };
        useFeed.addEventListener('click',()=>{agentChoice.value=String(mainAgent.id);explain();grant.focus();});
        allow.addEventListener('change',explain);agentChoice.addEventListener('change',explain);explain();
        agentForm.insertBefore(advice,grant);agentForm.insertBefore(useFeed,grant);
      }
      if(access?.ready!==true)agentForm.append(element('p','Run Database Upgrade to enable approval from the main app.'));
      agentForm.addEventListener('submit',event=>{event.preventDefault();if(allow.checked&&!agentChoice.value){agentChoice.focus();return;}if(event.isTrusted&&selected()?.id===d.id&&!writing&&access?.ready)void mutate('agent_access',d,{expected_revision:access.revision,enabled:allow.checked,confirmed:allow.checked,agent_id:Number(agentChoice.value),notifications_enabled:access.enabled?access.notifications_enabled===true:d.push?.default_enabled!==false});});
      host.append(agentForm);

      const editor=d.editor_access,editorForm=element('form',undefined,'phone-profile-form');
      const editorEnabled=element('input');editorEnabled.type='checkbox';editorEnabled.checked=editor?.enabled===true;editorEnabled.disabled=writing||editor?.ready!==true;
      const editorLabel=element('label',undefined,'phone-profile-check');editorLabel.append(editorEnabled,element('span','Enable Editor uploads on this phone'));
      const editorSave=element('button','Save Editor access','phone-primary');editorSave.type='submit';editorSave.disabled=writing||editor?.ready!==true;
      editorForm.append(element('h4','Editor access'),editorLabel,element('p','Shows the Editor tab so this phone can upload and submit photos or videos to your private media library and Chat, even while your editor is closed.'),editorSave);
      if(editor?.ready!==true)editorForm.append(element('p','Run Database Upgrade to enable Editor uploads.'));
      editorForm.addEventListener('submit',event=>{event.preventDefault();if(event.isTrusted&&selected()?.id===d.id&&!writing&&editor?.ready)void mutate('editor_access',d,{expected_revision:editor.revision,enabled:editorEnabled.checked});});
      host.append(editorForm);

      const destination=editor?.destination,routeForm=element('form',undefined,'phone-profile-form');
      const projectChoice=element('select');projectChoice.setAttribute('aria-label','Editor submission destination');
      const library=element('option','Media library only');library.value='0';projectChoice.append(library);
      const choices=[...editorProjects];
      if(destination?.project_id>0&&!choices.some(p=>p.id===destination.project_id))choices.push({id:destination.project_id,title:destination.project_title});
      for(const project of choices){const option=element('option',project.title);option.value=String(project.id);projectChoice.append(option);}
      projectChoice.value=String(destination?.project_id||0);projectChoice.disabled=writing||!editor?.enabled||!destination?.ready;
      const append=element('input');append.type='checkbox';append.checked=destination?.auto_add===true;
      append.disabled=projectChoice.disabled||projectChoice.value==='0';
      const appendLabel=element('label',undefined,'phone-profile-check');appendLabel.append(append,element('span','Automatically append submissions to this saved timeline, even with the editor closed'));
      projectChoice.addEventListener('change',()=>{append.disabled=projectChoice.value==='0';if(append.disabled)append.checked=false;});
      const routeSave=element('button','Save Editor destination','phone-primary');routeSave.type='submit';routeSave.disabled=projectChoice.disabled;
      routeForm.append(element('h4','Editor destination'),projectChoice,appendLabel,
        element('p','A project destination files new submissions with that project. Timeline auto-add is optional. Existing media is not moved.'),routeSave);
      if(destination?.needs_review)routeForm.append(element('p','The saved destination is unavailable. Choose another project or Media library only.'));
      if(!editor?.enabled)routeForm.append(element('p','Enable Editor uploads before choosing a destination.'));
      routeForm.addEventListener('submit',event=>{event.preventDefault();if(event.isTrusted&&selected()?.id===d.id&&!writing&&editor?.enabled&&destination?.ready)
        void mutate('editor_destination',d,{expected_revision:destination.revision,project_id:Number(projectChoice.value),auto_add:append.checked});});
      host.append(routeForm);

      if(!p){host.append(element('p','Communication preferences require the latest Cloud upgrade.','phone-detail-meta'));return;}
      const form=element('form',undefined,'phone-profile-form');
      const checks={};
      for(const [key,label] of [['owner_calls','Allow telephone calls'],['owner_requests','Allow information requests']]){
        const l=element('label',undefined,'phone-profile-check'),input=element('input');input.type='checkbox';input.checked=p[key]===true;input.disabled=writing;checks[key]=input;l.append(input,element('span',label));form.append(l);
      }
      const save=element('button','Save permissions','phone-primary');save.type='submit';save.disabled=writing;form.append(save);
      form.addEventListener('submit',event=>{event.preventDefault();const current=selected();if(!event.isTrusted||!current||current.id!==d.id||current.communication?.revision!==p.revision||writing)return;
        void mutate('save_communication_grants',current,{communication_revision:p.revision,owner_calls:checks.owner_calls.checked,owner_requests:checks.owner_requests.checked});});
      host.append(form);
      field('Holder call consent',p.holder_calls?'Saved':'Off');field('Holder information consent',p.holder_requests?'Saved':'Off');
      field('Future relationship memory',p.holder_memory?'Requested':'Off');field('Location permission',d.allow_location?'Allowed':'Off');
      field('Saved places',d.holder_can_save_places?'Owner allows':'Off');field('Camera',camera.liveCamera(d)?'Currently shared':'Not currently shared');host.append(facts);
      host.append(element('p','The phone holder chooses their own number and preferences. Telephone and information permissions do not enable location or camera access. Private Agent reviews use the separate Inbox approval above.','phone-detail-meta'));
    }else if(profileTab==='information'){
      host.dataset.exchangeDevice=d.id;
      if(exchange)host.append(exchange.root);else host.append(element('p','Information exchange is unavailable.','phone-detail-meta'));
    }else{
      field('Connection',connection(d));field('Last seen',timestamp(d.last_seen_at));field('Location',stateLabels[effectiveState(d)]);
      field('Inbox access',!d.agent_access?.ready?'Check setup':d.agent_access.enabled?'Approved':'Approval needed');
      field('Information requests',!p?'Check setup':!p.owner_requests?'Owner permission needed':!p.holder_requests?'Phone permission needed':'Allowed');
      field('Push notifications',d.push?.default_enabled===false?'Off':d.push?.state==='registered'?'Subscription saved':d.push?.state==='unavailable'?'Needs attention':'Not enrolled');
      field('Location history',d.history_state==='active'?'Enabled · '+d.history_retention_days+' days':d.history_state==='requested'?'Awaiting holder':'Off');
      field('Live camera',camera.liveCamera(d)?'Sharing':'Not sharing');field('Phone chat',d.agent_chat?.conversation_id?'Linked':'Not linked');
      host.append(facts);
      const actions=element('div',undefined,'phone-command-row');
      for(const [panel,label] of [['history','Location history'],['places','Saved places']]){
        const b=element('button',label);b.type='button';b.addEventListener('click',()=>{if(selected()?.id===d.id)archive.openPanel(panel);});actions.append(b);
      }
      host.append(actions,element('h3','Recent telephone activity'));
      const calls=p?.recent_calls;
      if(Array.isArray(calls)&&calls.length){
        const rows=element('ul',undefined,'phone-connected-calls');
        for(const call of calls.slice(0,5))rows.append(element('li',timestamp(call.created_epoch)+' · '+String(call.state||'unknown').replaceAll('_',' ')+' · '+Math.max(0,Number(call.duration_seconds)||0)+' sec'));
        host.append(rows);
      }else host.append(element('p',Array.isArray(calls)?'No connected-phone call reservations yet.':'Connected-phone call history is unavailable.','phone-detail-meta'));
      host.append(element('p','Relationship Brain and ongoing objectives remain a separate build.','phone-detail-meta'));
    }
  }

  function renderDetail(d) {
    detail.hidden = !d;
    window.VP3PhoneTripStatusV1?.render(byId('phone-owner-trip-progress'),d?.owner_location?.trip);
    const delayTrip=d?.owner_location?.trip;
    const nextDelayRef=delayTrip?.current?.trip_ref||'';
    if(delayTripRef!==nextDelayRef){delayTripRef=nextDelayRef;delayPanel.open=false;delayFeedback.textContent='';}
    const point=d?.owner_location?.point;
    const canDelay=delayTrip?.delay_ready===true&&point&&point.share_ref===delayTrip.current?.share_ref&&point.expires_epoch>seconds()
      &&(!point.ends_epoch||point.ends_epoch>seconds())&&['on_my_way','nearby'].includes(delayTrip.current.state);
    delayPanel.hidden=!canDelay;
    delayOptions.disabled=writing||!available;
    const tripState=d?.owner_location?.trip;
    tripHistory?.bind(d?.id,tripState?.history_ready===true,available,tripState?.current?.state==='ended'?tripState.current.trip_ref:null);
    locationMemory?.bind(d,available);
    driveDiscovery?.bind(d,available,seconds(),writing);
    renderTripExtras(d);
    renderTripStop(d);
    renderTripGuest(d);
    tripControls.hidden=!d;
    if(d){
      renderDestinationPicker(d);
      if(shareDuration.dataset.deviceId!==d.id){shareDuration.value=String(durationChoices.get(d.id)??30);shareDuration.dataset.deviceId=d.id;}
      shareDuration.disabled=writing||!available||d.owner_location?.ready===false;
      const point=d.owner_location?.point;
      const scheduled=d.owner_location?.trip?.current?.plan?.auto_end_epoch;
      tripRemaining.textContent=!point?'':scheduled?'Sharing ends after arrival at '+timestamp(scheduled)+'.':point.ends_epoch>0?'Current share: '+(point.ends_epoch>seconds()?Math.ceil((point.ends_epoch-seconds())/60)+' min remaining · ends '+timestamp(point.ends_epoch):'sharing time ended.'):'Current share: until stopped.';
    }
    transcriptSettings?.bind(available ? d?.id : null);
    pushOwner?.bind(d,!writing);
    renderPreferences(d);
    renderCommunication(d);
    const shared=d?.owner_location?.point;
    const ownerLive=Boolean(shared&&!shared.paused&&seconds()-shared.updated_epoch<=20&&seconds()-shared.fix_at<60&&ownerShare?.active(d.id));
    const signature = JSON.stringify(d ? [d.id,d.name,d.role,d.agent_chat,connectedCallReady(d),d.allow_location,d.holder_can_save_places,d.generation,d.latitude,d.longitude,d.accuracy,d.fix_at,d.expires_at,connection(d),effectiveState(d),followId,camera.liveCamera(d)?.session_id,d.owner_location,ownerShare?.active(d.id),ownerLive,ownerShare?.pendingTrip(d.id),writing,available] : []);
    if (signature === detailSignature) return;
    detailSignature = signature;
    const focused = summary.contains(document.activeElement) ? document.activeElement.dataset.action : null;
    summary.replaceChildren();
    delete detail.dataset.deviceId;
    if (!d) return;
    detail.dataset.deviceId = d.id;
    if(d.role!=='owner')summary.append(element('p','Upload Meal is available only on an unassigned personal Owner phone linked to Fitness.','phone-detail-meta'));
    summary.append(element('h3',d.name),element('p',(roleLabels[d.role] || 'Device')+' · '+connection(d)+' · '+stateLabels[effectiveState(d)],'phone-detail-meta'));
    const fields = element('dl',undefined,'phone-info');
    function field(label,value) { fields.append(element('dt',label),element('dd',value)); }
    if (hasPoint(d)) {
      field(effectiveState(d) === 'stale' ? 'Last known position' : 'Position',d.latitude.toFixed(5)+', '+d.longitude.toFixed(5));
      field('Accuracy',Number.isFinite(d.accuracy) ? '± '+Math.round(d.accuracy)+' m' : 'Unavailable');
      field('Location updated',timestamp(d.fix_at));
    }
    const accessLabels = {
      off:'Phone approval required', requested:'Awaiting phone approval', denied:'Denied on phone',
      waiting:'Accepted on phone', live:'Accepted on phone', stale:'Accepted on phone'
    };
    field('Location access',d.allow_location ? accessLabels[effectiveState(d)] : 'Disabled');
    field('Session expires',timestamp(d.expires_at));
    summary.append(fields);
    const actions = element('div',undefined,'phone-command-row');
    if (Number.isSafeInteger(d.agent_chat?.conversation_id) && d.agent_chat.conversation_id > 0
        && Number.isSafeInteger(d.agent_chat.agent_id) && d.agent_chat.agent_id >= 0) {
      const link = element('a','Open phone chat');
      const url = new URL('chat.php',location.href);
      url.searchParams.set('agent',String(d.agent_chat.agent_id || 'system'));
      url.searchParams.set('conversation_id',String(d.agent_chat.conversation_id));
      link.href = url.href;
      actions.append(link);
    }
    if (camera.liveCamera(d)) {
      const play = actionButton('open_stream','View live camera','phone-primary');
      play.setAttribute('aria-haspopup','dialog');
      actions.append(play);
    }
    const trip=d.owner_location?.trip,tripActive=trip?.current&&trip.current.state!=='ended';
    const retryTrip=ownerShare?.pendingTrip(d.id);
    if(tripActive){
      if(retryTrip){const retry=actionButton('owner_trip_start','Retry On my way');retry.disabled=writing||!available;actions.append(retry);}
      if(shared&&!ownerShare?.active(d.id)&&!retryTrip){
        const resume=actionButton('owner_trip_resume','Resume trip','phone-primary');
        resume.disabled=writing||!available||trip.recovery_ready!==true||!window.isSecureContext||!navigator.geolocation;
        actions.append(resume);
      }
      if(shared&&ownerShare?.active(d.id)&&trip.recovery_ready){
        const pause=actionButton('owner_trip_pause','Pause trip');pause.disabled=writing||!available;actions.append(pause);
      }
      if(trip.here_ready&&shared){
        const here=actionButton('send_trip_here',trip.current.here_epoch?'I’m here posted':'I’m here');
        here.disabled=writing||!available||Boolean(trip.current.here_epoch)||shared.expires_epoch<=seconds();actions.append(here);
      }
      if(connectedCallReady(d)){
        const call=actionButton('open_connected_call','☎','phone-trip-call');
        call.setAttribute('aria-label','Call phone');call.setAttribute('aria-haspopup','dialog');
        call.title='Call phone';call.disabled=!available;
        actions.append(call);
      }
      const end=actionButton('owner_trip_end','End trip','phone-primary');end.disabled=writing||!available;actions.append(end);
    }
    else{
      const pushLocation=actionButton('push_location','Push location','phone-primary');
      pushLocation.disabled=writing||!available||!window.isSecureContext||!navigator.geolocation||d.owner_location?.ready===false;
      const onMyWay=actionButton('owner_trip_start',retryTrip?'Retry On my way':'On my way','phone-primary');onMyWay.disabled=pushLocation.disabled||trip?.ready!==true;
      actions.append(pushLocation,onMyWay);
      if(d.owner_location?.point){const stopLocation=actionButton('owner_location_stop','Stop pushing location');stopLocation.disabled=writing||!available;actions.append(stopLocation);}
    }
    if (d.allow_location && !followStates.has(d.location_state)) actions.append(actionButton('request_start','Request sharing','phone-primary'));
    if (followStates.has(d.location_state)) actions.append(actionButton('stop','Stop sharing','phone-primary'));
    if (hasPoint(d)) {
      const follow = actionButton('follow',followId === d.id ? 'Following phone' : 'Follow phone');
      follow.setAttribute('aria-pressed',String(followId === d.id));
      actions.append(follow);
    }
    const placeAccess = actionButton('set_holder_place_access','Allow phone to add saved locations');
    placeAccess.setAttribute('aria-pressed',String(d.holder_can_save_places === true));
    placeAccess.textContent += d.holder_can_save_places ? ' · On' : ' · Off';
    actions.append(placeAccess);
    actions.append(actionButton('revoke','Disconnect','phone-destructive'));
    summary.append(actions);
    const notice=d.owner_location?.notification;
    let locationNotice=d.owner_location?.ready===false?'Run Database Upgrade to enable owner location sharing.':'Push location shares your location with this phone. Keep this page open for live updates.';
    if(trip?.ready===false)locationNotice+=' Run Database Upgrade to enable trip controls.';
    if(shared){
      const health=window.VP3PhoneTripStatusV1?.gpsHealth;
      if(health){
        const phoneConnected=connection(d)==='Connected';
        summary.append(element('p','Your GPS · '+health(shared,available,ownerLive,seconds()),'phone-detail-meta'));
        summary.append(element('p',d.name+' GPS · '+health(hasPoint(d)?d:null,phoneConnected,phoneConnected&&effectiveState(d)==='live'),'phone-detail-meta'));
      }
      locationNotice=ownerLive?'Keep this page open for live updates.':tripActive?(ownerShare?.active(d.id)?'Waiting for fresh GPS to continue this trip.':'Trip paused. Resume with a fresh GPS reading.'):'Your last shared location · live updates are paused.';
      if(tripActive&&trip.recovery_ready!==true)locationNotice+=' Run Database Upgrade to resume.';
    }
    if(notice)locationNotice+=' '+(notice.opened_epoch?'Notification opened.':notice.client_observed_epoch?'Browser accepted the notification. Display is unconfirmed.':notice.provider_accepted_epoch?'Push service accepted the notification; display is unconfirmed.':['failed','cancelled','expired'].includes(notice.state)?'Notification '+notice.state+'.':'Notification queued; display is unconfirmed.');
    summary.append(element('p',locationNotice,'phone-detail-meta'));
    if (focused) (Array.from(actions.children).find(b => b.dataset.action === focused) || actions.firstElementChild)?.focus({preventScroll:true});
  }
  function preferencesChanged(d) {
    return Number(intervalSelect.value) !== d.update_interval_seconds || accuracySelect.value !== d.accuracy_mode;
  }
  function renderPreferences(d) {
    preferences.hidden = !d?.allow_location;
    if (preferences.hidden) {
      if (preferences.dataset.deviceId) preferences.reset();
      delete preferences.dataset.deviceId;
      delete preferences.dataset.version;
      saveSettings.disabled = true;
      settingsStatus.textContent = '';
      return;
    }
    preferences.querySelector('fieldset').disabled = d.id === savingPreferencesFor;
    const newDevice = preferences.dataset.deviceId !== d.id;
    const version = String(d.preferences_version);
    if (newDevice || preferences.dataset.version !== version) {
      const hadDraft = !newDevice && !saveSettings.disabled;
      preferences.dataset.deviceId = d.id;
      preferences.dataset.version = version;
      intervalSelect.value = String(d.update_interval_seconds);
      accuracySelect.value = d.accuracy_mode;
      settingsStatus.textContent = hadDraft ? 'Settings changed elsewhere. Review the current values before editing.' : '';
    }
    saveSettings.disabled = writing || !preferencesChanged(d);
  }
  preferences.addEventListener('change', () => {
    const d = selected();
    if (!d || d.id !== preferences.dataset.deviceId) return;
    settingsStatus.textContent = '';
    saveSettings.disabled = writing || !preferencesChanged(d);
  });
  preferences.addEventListener('submit', event => {
    event.preventDefault();
    const d = selected();
    if (!d?.allow_location || d.id !== preferences.dataset.deviceId || writing || !preferencesChanged(d)) return;
    void mutate('set_preferences',d,{
      preferences_version:Number(preferences.dataset.version),
      update_interval_seconds:Number(intervalSelect.value),
      accuracy_mode:accuracySelect.value
    });
  });
  function renderHandoffRequests(moves){
    const sig=JSON.stringify(moves.map(d=>[d.id,d.generation,d.handoff,d.name]));
    if(handoffSignature===sig)return;
    handoffSignature=sig;handoffHost.replaceChildren();
    for(const d of moves){
      const h=d.handoff,card=element('section',undefined,'phone-pending-card');
      card.dataset.handoffId=h.transfer_id;card.dataset.deviceId=d.id;
      card.append(element('h3','Move '+d.name),element('p',h.state==='approved'?'Approved. Waiting for the new app to finish.':'Compare this code with the intended phone holder before approving.'));
      card.append(element('p','Verification code: '+h.comparison_code));
      const row=element('div',undefined,'phone-command-row');
      if(h.state==='claimed')row.append(actionButton('handoff_approve','Approve move','phone-primary'));
      row.append(actionButton('handoff_owner_cancel','Cancel move'));card.append(row);handoffHost.append(card);
    }
  }
  function renderPending(pending) {
    const review = byId('phone-review');
    const moves=devices.filter(d=>d.status==='approved'&&['claimed','approved'].includes(d.handoff?.state)&&d.handoff.expires_epoch>seconds());
    review.hidden = !(pending.length+moves.length);
    review.textContent = 'Review requests ('+(pending.length+moves.length)+')';
    renderHandoffRequests(moves);
    for (const card of Array.from(pendingHost.children)) {
      if (!pending.some(d => d.id === card.dataset.deviceId)) card.remove();
    }
    for (const d of pending) {
      if (Array.from(pendingHost.children).some(card => card.dataset.deviceId === d.id)) continue;
      const card = element('section',undefined,'phone-pending-card');
      card.dataset.deviceId = d.id;
      card.append(element('h3',d.name),element('p','Wants to connect to your account.'));
      const fields = element('div',undefined,'phone-grant-fields');
      const roleLabel = element('label','Role');
      const role = element('select');
      role.name = 'role';
      for (const [value,label] of Object.entries(roleLabels)) role.add(new Option(label,value));
      role.value = Object.hasOwn(roleLabels,d.role) ? d.role : 'device';
      roleLabel.append(role);
      const locationLabel = element('label','Allow location requests');
      const location = element('input');
      location.type = 'checkbox';
      location.name = 'allow_location';
      location.checked = true;
      locationLabel.prepend(location);
      fields.append(roleLabel, locationLabel);
      const actions = element('div',undefined,'phone-command-row');
      actions.append(actionButton('approve','Approve','phone-primary'),actionButton('deny','Deny'));
      card.append(fields,element('p','Upload Meal requires a personal, unassigned Owner phone and linked VP3 Fitness account. Leave shared phones as Guest or Device.'),actions);
      pendingHost.append(card);
    }
  }
  window.addEventListener('vp3:phone-workspace-ready',()=>render());
  function render() {
    if (chatPairing) {
      renderPending(devices.filter(d => d.status === 'pending'));
      return;
    }
    const approved = devices.filter(d => d.status === 'approved');
    if (requestNotice && !status.dataset.failure) {
      const phone = approved.find(d => d.id === requestNotice.id && d.generation === requestNotice.generation);
      if (phone && ['requested','waiting'].includes(phone.location_state)) {
        const notice = phone.location_state === 'requested' ? 'Waiting for '+phone.name+' to accept sharing.' : 'Waiting for a location update from '+phone.name+'.';
        if (status.textContent !== notice) status.textContent = notice;
      } else {
        requestNotice = null;
        status.textContent = '';
      }
    }
    // A link from private Chat refers to one specific phone, even after access changes.
    if (linkedDevice !== null) selectedId = approved.find(d => d.id === linkedDevice && (initialHealth||initialInformation||initialManaged||initialTrip||dashboard?.linked||d.allow_location))?.id || '';
    else if (!approved.some(d => d.id === selectedId)) selectedId = approved[0]?.id || '';
    if (!devices.some(d => d.id === followId && hasPoint(d))) followId = '';
    camera.update(approved);
    renderList(approved);
    renderDetail(selected());
    dashboard?.bind(selected(),approved,available&&!writing);
    dialerOwner?.bind(selected(),available&&!document.hidden);
    managedOwner?.bind(selected(),available&&!document.hidden);
    if(openManagedFromLink&&selected()&&(!linkedDevice||selected().id===linkedDevice)&&available){openManagedFromLink=false;managedOwner?.setMode('managed');}
    renderPending(devices.filter(d => d.status === 'pending'));
    renderMarkers();
    archive.render(approved);
  }
  function eraseInvite() {
    inviteVersion++;
    expires = 0;
    byId('phone-qr').replaceChildren();
    byId('phone-join').removeAttribute('href');
    byId('phone-join').hidden = true;
    byId('phone-copy-invite').hidden = true;
    const field = byId('phone-copy-invite-field');
    field.value = '';
    field.hidden = true;
    byId('phone-install-code').value='';byId('phone-install-code-box').open=false;byId('phone-install-code-box').hidden=true;
    byId('phone-copy-install-status').textContent='';
    byId('phone-expiry').textContent = '';
    byId('phone-invite-box').hidden = true;
  }
  function updateExpiry() {
    if (!expires) return;
    const remaining = expires - seconds();
    if (remaining <= 0) {
      eraseInvite();
      byId('phone-invite-box').hidden = false;
      byId('phone-expiry').textContent = 'This code has expired.';
      byId('phone-refresh-invite').hidden = false;
    } else {
      byId('phone-expiry').textContent = 'Code expires in '+Math.floor(remaining/60)+':'+String(remaining%60).padStart(2,'0');
    }
  }
  function clearView(keepTrips=false) {
    dashboard?.clear();
    clearReceipt();
    ownerShare?.clear(keepTrips);
    delayIntent=null;
    tripActionAttempt=null;
    savedDestinations=null;
    destinationRead=null;
    destinationDeviceId='';
    renderedDestinations=null;
    exchange?.clear();
    revision++;
    camera.close();
    devices = [];
    selectedId = followId = '';
    lastFollowPoint = '';
    available = false;
    choiceToRevoke = null;
    archive.clear();
    if (revokeDialog.open) revokeDialog.close();
    byId('phone-revoke-message').textContent = '';
    eraseInvite();
    removeStreets();
    map?.setView([22,0],1.75,{animate:false});
    render();
  }
  async function request(action, fields, keepalive=false) {
    const url = new URL(root.dataset.endpoint, location.href);
    const opts = {credentials:'same-origin',cache:'no-store',redirect:'error',keepalive,headers:{'X-VP3-Working-Attention':root.dataset.binding, Accept:'application/json'}};
    if (['dashboard','dashboard_catalog','dashboard_transcripts','state','history','trip_history','location_memory','places','information_list','push_status','push_notice'].includes(action)) {
      url.searchParams.set('action',action);
      for (const [key,value] of Object.entries(fields || {})) url.searchParams.set(key,value);
    }
    else {
      opts.method = 'POST';
      if(action==='information_create_file')url.searchParams.set('information_file','1');
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify({...fields, action, csrf_token:root.dataset.csrf, request_id:fields?.request_id||crypto.randomUUID()});
    }
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(),['managed_reconcile','managed_end','managed_pilot_dispatch'].includes(action)?50000:action==='information_create_file'||action==='information_download'?30000:action==='drive_discovery_scan'?13000:10000);
    try {
      const response = await fetch(url,{...opts, signal:controller.signal});
      const data = await response.json();
      if (!response.ok || data.ok !== true) {
        const error = new Error(typeof data.error === 'string' ? data.error : 'Phone Tracking is unavailable.');
        error.status = response.status;
        throw error;
      }
      return data;
    } finally { clearTimeout(timer); }
  }
  function userError(error) {
    return error.status ? error.message : 'Connection unavailable. Phone information will refresh when the connection returns.';
  }
  function reportFailure(error) {
    const authFailure=[401,403,404,419].includes(error.status);
    if(authFailure)resumeSelection=null;
    else if(selectedId)resumeSelection={id:selectedId,follow:followId===selectedId};
    clearView(!authFailure);
    status.textContent = userError(error);
    status.dataset.failure = '1';
    if (pairing.open) {
      byId('phone-pair-status').textContent = status.textContent;
      byId('phone-invite-box').hidden = false;
      byId('phone-refresh-invite').hidden = false;
    }
  }
  async function refresh() {
    if (document.hidden || reading || writing) return;
    reading = true;
    const version = revision;
    try {
      const value = await request('state');
      if (revision !== version || document.hidden) return;
      if (!Array.isArray(value.devices) || !Number.isFinite(value.server_time)) throw new Error();
      clockDelta = value.server_time - Math.floor(Date.now()/1000);
      staleAfter = Number(value.stale_seconds) || 60;
      available = true;
      if (status.dataset.failure) { status.textContent = ''; delete status.dataset.failure; }
      devices = value.devices;
      ownerShare?.reconcile(devices);
      if(Array.isArray(value.agent_choices))workspaceAgents=value.agent_choices.filter(a=>Number.isSafeInteger(a.id)&&a.id>=0&&typeof a.name==='string');
      if(Array.isArray(value.editor_projects))editorProjects=value.editor_projects.filter(p=>Number.isSafeInteger(p.id)&&p.id>0&&typeof p.title==='string');
      if (resumeSelection) {
        const device = devices.find(d => d.status === 'approved' && d.id === resumeSelection.id);
        if (device) {
          selectedId = device.id;
          if (resumeSelection.follow && hasPoint(device)) followId = device.id;
        }
        resumeSelection = null;
      }
      render();
      dashboard?.poll();
      if (!chatPairing) void archive.refresh();
      if(selected())void loadDestinations();
    } catch (error) {
      if (revision === version && !document.hidden) reportFailure(error);
    } finally { reading = false; }
  }
  async function newInvite() {
    if (writing || document.hidden || !pairing.open) return;
    writing = true;
    revision++;
    eraseInvite();
    const version = inviteVersion;
    byId('phone-pair-status').textContent = 'Creating pairing code…';
    byId('phone-refresh-invite').hidden = true;
    try {
      const result = await request('invite');
      if (version !== inviteVersion || !pairing.open || document.hidden) return;
      const url = new URL(result.phone_url, location.origin);
      if (url.origin !== location.origin || !/^#invite=[\w-]{43}$/.test(url.hash) || !result.expires_at) throw new Error();
      expires = result.expires_at;
      byId('phone-invite-box').hidden = false;
      const join = byId('phone-join');
      join.href = url.href;
      join.hidden = false;
      byId('phone-copy-invite').hidden = false;
      byId('phone-install-code').value=url.hash.slice('#invite='.length);byId('phone-install-code-box').hidden=false;
      // The local encoder returns rectangles derived from its boolean matrix only.
      try {
        byId('phone-qr').innerHTML = window.LuckyQR.svg(url.href);
        byId('phone-pair-status').textContent = 'Waiting for a phone to scan.';
      } catch {
        byId('phone-pair-status').textContent = 'QR unavailable. Open the pairing link on your phone.';
      }
      updateExpiry();
    } catch (error) {
      if (version === inviteVersion && pairing.open) reportFailure(error);
    } finally { writing = false; void refresh(); }
  }
  function openPairing(createInvite) {
    if (!pairing.open) pairing.showModal();
    byId('phone-pair-status').textContent = '';
    if (createInvite) void newInvite();
    else void refresh();
  }
  byId('phone-connect').addEventListener('click', () => openPairing(true));
  byId('phone-review').addEventListener('click', () => openPairing(false));
  byId('phone-pair-close').addEventListener('click', () => pairing.close());
  pairing.addEventListener('close', () => { eraseInvite(); byId('phone-pair-status').textContent = ''; });
  byId('phone-refresh-invite').addEventListener('click',newInvite);
  byId('phone-copy-invite').addEventListener('click', async event => {
    const link = byId('phone-join'), version = inviteVersion;
    if (!event.isTrusted || link.hidden || !pairing.open || document.hidden || expires <= seconds()) return;
    try {
      await navigator.clipboard.writeText(link.href);
      if (version === inviteVersion) byId('phone-pair-status').textContent = 'Pairing link copied.';
    } catch {
      if (version !== inviteVersion) return;
      const field = byId('phone-copy-invite-field');
      field.value = link.href;
      field.hidden = false;
      field.focus();
      field.select();
      byId('phone-pair-status').textContent = 'Select and copy the pairing link.';
    }
  });
  if (chatPairing) pairing.addEventListener('close', () => {
    if (window.parent !== window) parent.postMessage({type:'vp3:phone-pairing-closed', message:status.textContent}, location.origin);
  });
  byId('phone-copy-install-code').addEventListener('click',async event=>{
    const field=byId('phone-install-code'),notice=byId('phone-copy-install-status'),version=inviteVersion;
    if(!event.isTrusted||document.hidden||!pairing.open||!byId('phone-install-code-box').open||!expires||expires<=seconds()||!/^[A-Za-z0-9_-]{43}$/.test(field.value))return;
    try{await navigator.clipboard.writeText(field.value);if(version===inviteVersion&&pairing.open)notice.textContent='Copied. Paste this code only into the intended VP3 Phone app.';}
    catch(_error){if(version===inviteVersion&&pairing.open){field.focus();field.select();notice.textContent='Select and copy the code, then paste it into VP3 Phone.';}}
  });
  function updateDevice(index, device) {
    // Mutation receipts omit camera status. Its shorter lease still comes from the last map refresh.
    devices[index] = {live_camera:devices[index].live_camera, ...device};
  }
  async function mutate(action, device, fields = {}) {
    if (!device || writing || document.hidden) return;
    writing = true;
    const version = ++revision;
    if (action !== 'set_preferences') requestNotice = null;
    const message = pairing.open ? byId('phone-pair-status') : status;
    if (action === 'set_preferences') {
      savingPreferencesFor = device.id;
      renderPreferences(device);
      settingsStatus.textContent = 'Saving settings…';
    } else message.textContent = 'Saving…';
    try {
      const agent = Number(root.dataset.chatAgent);
      const conversation = Number(root.dataset.chatConversation);
      if (['approve','request_start'].includes(action) && Number.isSafeInteger(agent) && agent >= 0 && Number.isSafeInteger(conversation) && conversation > 0) {
        fields.chat_origin = {agent_id:agent,conversation_id:conversation};
      }
      const result = await request(action, {device_id:device.id,generation:device.generation,...fields});
      if (version !== revision || document.hidden) return;
      const index = devices.findIndex(d => d.id === device.id);
      if (index >= 0) {
        if (result.device && ['approved','pending'].includes(result.device.status)) updateDevice(index,result.device);
        else devices.splice(index,1);
      }
      if (action === 'approve') { linkedDevice = null; selectedId = device.id; }
      if (action === 'request_start' && result.device) requestNotice = {id:result.device.id,generation:result.device.generation};
      if (action !== 'set_preferences') {
        const messages = {agent_access:'Inbox access '+(fields.enabled?'approved for ':'removed from ')+device.name+'.',approve:device.name+' approved.',deny:'Connection request denied for '+device.name+'.',request_start:'',stop:'Sharing stopped for '+device.name+'.',revoke:device.name+' disconnected.'};
        message.textContent = status.textContent = action === 'set_holder_place_access'
          ? (result.device.holder_can_save_places ? 'Enabled' : 'Disabled')+' saved location creation for '+device.name+'.'
          : messages[action] || (action==='save_communication_grants'?'Communication permissions saved.':'Settings saved.');
      }
      delete status.dataset.failure;
      render();
      if (action === 'set_preferences' && selectedId === device.id) settingsStatus.textContent = 'Settings saved for '+device.name+'.';
      if (pairing.open && !devices.some(d => d.status === 'pending')) pairing.close();
    } catch (error) {
      if (version === revision) {
        if (action === 'set_preferences' && error.status === 409) {
          if (selectedId === device.id) settingsStatus.textContent = 'The phone changed. Review its current settings and try again.';
        } else reportFailure(error);
      }
    } finally {
      writing = false;
      savingPreferencesFor = '';
      renderPreferences(selected());
      renderCommunication(selected());
      void refresh();
    }
  }
  async function writeArchive(action, fields) {
    if (!available || document.hidden || writing) return null;
    writing = true;
    const version = ++revision;
    try {
      const result = await request(action, fields);
      if (version !== revision || document.hidden) return null;
      if (result.device && result.device.id === fields.device_id) {
        const index = devices.findIndex(d => d.id === fields.device_id);
        if (index >= 0) updateDevice(index,result.device);
      }
      return result;
    } catch (error) {
      if (version !== revision || document.hidden) return null;
      if (!error.status || [401,419].includes(error.status)) reportFailure(error);
      throw error;
    } finally {
      writing = false;
      render();
      void refresh();
    }
  }
  handoffHost.addEventListener('click',async event=>{
    const button=event.target.closest('button[data-action]'),card=button?.closest('[data-handoff-id]');
    if(!event.isTrusted||!card||writing||document.hidden||!available)return;
    const d=devices.find(d=>d.id===card.dataset.deviceId&&d.handoff?.transfer_id===card.dataset.handoffId);
    if(!d||d.handoff.expires_epoch<=seconds())return;
    const action=button.dataset.action;
    if(!['handoff_approve','handoff_owner_cancel'].includes(action))return;
    if(action==='handoff_approve'&&!window.confirm('Does the intended holder show verification code '+d.handoff.comparison_code+'? The old session will disconnect after they finish. Holder sharing preferences will reset.'))return;
    try{const result=await writeArchive(action,{device_id:d.id,generation:d.generation,transfer_id:d.handoff.transfer_id,comparison_code:d.handoff.comparison_code,confirmed:true});if(result)byId('phone-pair-status').textContent=action==='handoff_approve'?'Move approved. The holder must finish on the new app.':'Move canceled.';}
    catch(_error){byId('phone-pair-status').textContent='Move was not confirmed. Refresh the request.';}
  });
  pendingHost.addEventListener('click', event => {
    const button = event.target.closest('button[data-action]');
    if (!button) return;
    const card = button.closest('[data-device-id]');
    const device = devices.find(d => d.id === card.dataset.deviceId && d.status === 'pending');
    const fields = button.dataset.action === 'approve' ? {role:card.querySelector('select').value,allow_location:card.querySelector('input').checked} : {};
    void mutate(button.dataset.action, device, fields);
  });
  delayForm.addEventListener('submit',async event=>{
    event.preventDefault();
    const device=selected(),trip=device?.owner_location?.trip?.current;
    const minutes=Number(event.submitter?.value);
    if(!event.isTrusted||document.hidden||!available||writing||delayPanel.hidden||!trip||![5,10,15].includes(minutes))return;
    if(delayIntent?.trip_ref!==trip.trip_ref||delayIntent.delay_minutes!==minutes){
      delayIntent={device_id:device.id,trip_ref:trip.trip_ref,delay_minutes:minutes,request_id:crypto.randomUUID()};
    }
    const intent=delayIntent;
    writing=true;const version=++revision;delayFeedback.textContent='Sending update…';render();
    try{
      const {delay}=await request('owner_trip_delay',intent);
      if(version!==revision)return;
      if(!delay||delay.minutes!==minutes)throw Error('Missing delay receipt');
      delayIntent=null;
      const current=devices.find(d=>d.id===device.id)?.owner_location?.trip?.current;
      if(current?.trip_ref===intent.trip_ref&&delay.revision>=(current.delay?.revision||0))current.delay=delay;
      if(delayTripRef===intent.trip_ref){
        delayFeedback.textContent=delay.notification?.state==='queued'?'Update saved. Notification queued for '+device.name+'.'
          :delay.notification&&delay.notification.state!=='skipped'?'Update saved. See notification history for delivery.':'Update saved in Location. No notification was queued.';
      }
    }catch(error){
      if(version!==revision)return;
      if([401,403,419].includes(error.status)){reportFailure(error);return;}
      if(error.status&&error.status<500)delayIntent=null;
      if(delayTripRef===intent.trip_ref)delayFeedback.textContent=error.status&&error.status<500?error.message:'Couldn’t confirm the update. Choose the same delay to retry.';
    }finally{writing=false;render();void refresh();}
  });
  detail.addEventListener('click', event => {
    const button=event.target.closest('button[data-action]'),action=button?.dataset.action;
    const d = selected();
    if (!d || !action || writing) return;
    if(['change_trip_destination','accept_trip_pickup','dismiss_trip_pickup','save_trip_shortcut','remove_trip_shortcut','dismiss_pickup_request','send_trip_here','set_trip_route','set_trip_eta_alerts'].includes(action)){
      if(event.isTrusted&&!button.disabled)void writeTripExtra(action,d,button.dataset.shortcut);
    }else if(['push_location','owner_trip_start','owner_trip_end','owner_trip_resume','owner_trip_pause','owner_location_stop','start_trip_shortcut','start_pickup_request'].includes(action)){
      if(!event.isTrusted||!available||document.hidden||!ownerShare||button.disabled)return;
      if(action==='start_trip_shortcut'){
        const shortcut=savedDestinations?.shortcuts.find(item=>item.shortcut_ref===button.dataset.shortcut&&item.device_id===d.id);
        if(!shortcut||button.disabled)return;
        destinationChoices.set(d.id,shortcut.place_id);destinationSelect.value=shortcut.place_id;
        shareDuration.value=String(shortcut.duration_minutes);durationChoices.set(d.id,shortcut.duration_minutes);etaChoices.delete(d.id);
      }
      const tripStart=action==='owner_trip_start'||action==='start_trip_shortcut'||action==='start_pickup_request';
      const pickupRequest=action==='start_pickup_request'?d.owner_location?.pickup_request?.pickup_ref:
        action==='owner_trip_start'?ownerShare.pendingPickup(d.id):'';
      if(action==='start_pickup_request'&&!pickupRequest)return;
      writing=true;revision++;render();
      let operation;
      if(action==='owner_trip_resume')operation=ownerShare.resumeTrip(d);
      else if(action==='owner_trip_pause')operation=ownerShare.pauseTrip(d);
      else if(action==='owner_trip_end')operation=ownerShare.endTrip(d);
      else if(action==='owner_location_stop')operation=ownerShare.stop(d);
      else if(tripStart&&!pickupRequest&&destinationSelect.value&&
          (!savedDestinations?.ready||destinationSelect.selectedOptions[0]?.disabled)){
        status.textContent='Choose an available destination before starting the trip.';
        operation=Promise.resolve();
      }else operation=ownerShare.start(d,{
        durationMinutes:Number(shareDuration.value),trip:tripStart,
        destination:tripStart&&!pickupRequest?destinationSelect.value:'',autoEndMinutes:tripStart?Number(autoEnd.value):0,
        routeEta:tripStart&&!pickupRequest&&Boolean(destinationSelect.value)&&savedDestinations?.routeReady===true&&etaChoices.get(d.id)===true,
        shortcut:action==='start_trip_shortcut'?button.dataset.shortcut:tripStart&&!pickupRequest?ownerShare.pendingShortcut(d.id):'',pickupRequest
      });
      void operation.finally(()=>{if(tripStart&&!ownerShare.pendingTrip(d.id)){etaChoices.delete(d.id);autoEnd.value='0';}writing=false;render();void refresh();});
    } else if (action === 'open_connected_call') {
      if(event.isTrusted&&(!connectedCallReady(d)||window.VP3PhoneWorkspaceV1.openConnectedPhone(d,button)!==true))status.textContent='Review the current connected phone and assigned line before calling.';
    } else if (action === 'open_stream') {
      camera.open(d,false);
    } else if (action === 'follow') {
      followId = followId === d.id ? '' : d.id;
      if (followId) focusPoint(d);
      render();
    } else if (action === 'set_holder_place_access') {
      void mutate(action,d,{holder_can_save_places:!d.holder_can_save_places,holder_place_version:d.holder_place_version});
    } else if (action === 'revoke') {
      choiceToRevoke = {id:d.id,name:d.name,generation:d.generation};
      byId('phone-revoke-message').textContent = d.name+' will stop sharing and will need a new pairing code to reconnect.';
      revokeDialog.showModal();
    } else {
      void mutate(action,d);
    }
  });
  byId('phone-revoke-cancel').addEventListener('click', () => revokeDialog.close());
  byId('phone-revoke-accept').addEventListener('click', () => {
    const target = choiceToRevoke;
    revokeDialog.close();
    if (target) void mutate('revoke', target);
  });
  revokeDialog.addEventListener('close', () => { choiceToRevoke = null; });
  function resetAndRefresh(shouldRefresh = true,keepTrips=false) {
    clearView(keepTrips);
    status.textContent = '';
    byId('phone-pair-status').textContent = '';
    if (pairing.open) pairing.close();
    if (streetDialog.open) streetDialog.close();
    if (shouldRefresh && !document.hidden) void refresh();
  }
  window.addEventListener('pagehide', event => { resumeSelection = null; resetAndRefresh(false,event.persisted===true); });
  window.addEventListener('pageshow', event => { if (event.persisted) {resetAndRefresh(true,true);void openNotice();} });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden && selectedId) resumeSelection = {id:selectedId, follow:followId === selectedId};
    resetAndRefresh(true,true);
    if(!document.hidden)void openNotice();
  });
  window.addEventListener('offline', () => reportFailure(new Error()));
  window.addEventListener('online',refresh);
  setInterval(refresh,4000);
  setInterval(() => { if (!document.hidden) { updateExpiry(); if (available) render(); } },1000);
  if (root.dataset.connect === '1') {
    const clean = new URL(location.href);
    clean.searchParams.delete('connect');
    history.replaceState(history.state,'',clean);
    openPairing(true);
  } else void refresh();
})();
