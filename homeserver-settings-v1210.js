(()=>{'use strict';
const root=document.querySelector('[data-homeserver-settings]');if(!root)return;
const api=root.dataset.api||'',acceptanceApi=root.dataset.acceptanceApi||'',csrf=root.dataset.csrf||'',byId=id=>document.getElementById(id);
const els={
 pill:byId('hsStatePill'),label:byId('hsStateLabel'),alert:byId('hsAlert'),card:byId('hsConnectCard'),
 title:byId('hsConnectionTitle'),detail:byId('hsConnectionDetail'),stepper:byId('hsStepper'),
 tokenPanel:byId('hsTokenPanel'),generate:byId('hsGenerateToken'),tokenResult:byId('hsTokenResult'),
 token:byId('hsPairingToken'),copy:byId('hsCopyToken'),regenerate:byId('hsRegenerateToken'),
 connectedActions:byId('hsConnectedActions'),disconnectedActions:byId('hsDisconnectedActions'),
 recoveryActions:byId('hsRecoveryActions'),startOver:byId('hsStartOver'),
 test:byId('hsTestConnection'),reconnect:byId('hsReconnect'),disconnect:byId('hsDisconnect'),remove:byId('hsRemove'),
 info:byId('hsConnectionInfo'),capsCard:byId('hsCapabilitiesCard'),caps:byId('hsCapabilities'),
 refresh:byId('hsRefresh'),deviceName:byId('hsDeviceName'),deviceId:byId('hsDeviceId'),
 relayStatus:byId('hsRelayStatus'),lastSeen:byId('hsLastSeen'),version:byId('hsVersion'),
 reconnectStatus:byId('hsReconnectStatus'),build:byId('hsBuild'),scopeCount:byId('hsScopeCount'),
 acceptanceCard:byId('hsReleaseAcceptanceCard'),acceptanceRun:byId('hsRunReleaseAcceptance'),
 acceptanceStatus:byId('hsReleaseAcceptanceStatus'),acceptanceSummary:byId('hsReleaseAcceptanceSummary'),
 acceptanceChecks:byId('hsReleaseAcceptanceChecks')
};
let passiveRead=0,busy=false,pollTimer=null,pollCount=0,rawToken='',settingsState='';
const labels={not_connected:'Not connected',connecting:'Connecting',connected:'Connected',reconciling:'Reconciling',connection_error:'Connection error',disconnected:'Disconnected'};
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function setBusy(v){busy=!!v;if(busy)passiveRead++;if(els.card)els.card.setAttribute('aria-busy',busy?'true':'false');root.querySelectorAll('button').forEach(button=>{button.disabled=busy;});}
function showAlert(message,type='error'){if(!els.alert)return;if(!message){els.alert.hidden=true;els.alert.textContent='';els.alert.className='hs-alert';return;}els.alert.hidden=false;els.alert.textContent=message;els.alert.className='hs-alert'+(['success','warning'].includes(type)?' '+type:'');}
function fmtDate(value){if(!value)return'Not yet';const raw=String(value),d=new Date(raw.includes('T')?raw:raw.replace(' ','T')+'Z');return Number.isNaN(d.getTime())?raw:d.toLocaleString();}
async function request(url,options={}){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json',...(options.headers||{})},...options});let data={};try{data=await r.json();}catch(_){const e=new Error('HomeServer returned an invalid response.');e.status=r.status;throw e;}if(!r.ok||!data.ok){const e=new Error(data.error||'HomeServer request failed.');e.status=r.status;e.payload=data;throw e;}return data;}
function getStatus(force=false,signal){const target=force?(api+(api.includes('?')?'&':'?')+'refresh=1'):api;return request(target,{method:'GET',signal});}
function renderAcceptance(result){if(!result)return;const summary=result.summary||{},ready=Number(summary.ready||0),warnings=Number(summary.warnings||0),blocked=Number(summary.blocked||0),productionReady=Boolean(result.production_ready);if(els.acceptanceStatus)els.acceptanceStatus.textContent=productionReady?'Ready for HomeServer 2.4':'Needs attention';if(els.acceptanceSummary)els.acceptanceSummary.textContent=ready+' ready · '+warnings+' warnings · '+blocked+' blocked';if(els.acceptanceChecks){const checks=Array.isArray(result.checks)?result.checks:[];els.acceptanceChecks.innerHTML=checks.length?checks.map(check=>'<span title="'+esc(check?.detail||'')+'">'+esc(check?.label||'Check')+': '+esc(String(check?.status||'unknown').replaceAll('_',' '))+'</span>').join(''):'<span>No checks returned.</span>';}}
async function runReleaseAcceptance(){if(busy||!acceptanceApi)return;setBusy(true);try{const body=new URLSearchParams({csrf_token:csrf});const data=await request(acceptanceApi,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:body.toString()});renderAcceptance(data.acceptance||{});showAlert(data.acceptance?.production_ready?'HomeServer 2.4 release acceptance passed.':'HomeServer release acceptance found items that need attention.',data.acceptance?.production_ready?'success':'error');}catch(e){renderError(e);}finally{setBusy(false);}}
function post(action){const body=new URLSearchParams({action,csrf_token:csrf});return request(api,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:body.toString()});}
function stopPoll(){if(pollTimer)clearTimeout(pollTimer);pollTimer=null;pollCount=0;}
function tokenPending(status){return ['pending','redeeming'].includes(status?.account_pairing?.status||'');}
function setSteps(status){const state=status.connection_state||'not_connected',pending=tokenPending(status);els.stepper.hidden=!['not_connected','connecting'].includes(state);els.stepper.querySelectorAll('.hs-step').forEach((node,index)=>{node.classList.remove('active','complete');const n=index+1;if(state==='connecting'||pending){if(n===1)node.classList.add('complete');if(n===2)node.classList.add('active');}else if(n===1)node.classList.add('active');});}
function paintContact(view){
 const put=(id,value)=>{const node=byId(id);if(node)node.textContent=value;};
 put('hsSaved',view.identity);
 put('hsAvailability',view.state);
 put('hsUpdate',view.update);
 put('hsReadiness',view.capabilities);
 put('hsBlocker',view.blocker);
 put('hsRoundTripStatus',view.verified);
 put('hsBrainStatus',view.capabilities);
 put('hsLastSeen',view.contact);
 put('hsVersion',view.installed);
 if(view.saved===true&&!view.online){
   els.pill.dataset.state='uncertain';
   els.label.textContent='Uncertain';
   els.title.textContent='HomeServer connection saved';
   els.detail.textContent='Live availability is uncertain. Refresh after your PC wakes. Your saved connection stays in place.';
   if(els.acceptanceCard)els.acceptanceCard.hidden=true;
   els.reconnectStatus.textContent='Waiting for contact';
 }else if(view.online&&view.capabilities==='Database blocked'){
   els.detail.textContent='HomeServer is reachable. Some Cloud database features need attention.';
   if(els.acceptanceCard)els.acceptanceCard.hidden=true;
 }else if(view.saved===null){
   els.pill.dataset.state='uncertain';
   els.label.textContent='Unavailable';
   els.title.textContent='HomeServer status unavailable';
   els.detail.textContent='Refresh to check the saved connection.';
   els.info.hidden=false;
   if(els.acceptanceCard)els.acceptanceCard.hidden=true;
 }
}
const observation=globalThis.VP3HomeServerStatusR7?.watch(paintContact);
// Use only the full account response for connector permissions. A heartbeat
// cannot enable setup, and a lost POST response must never resend the action.
const connectors=byId('hsConnectorAccess'),notice=byId('hsConnectorNotice');
function renderConnectors(status){
 if(!connectors)return;
 const saved=status.paired===true&&['connected','connection_error'].includes(status.connection_state);
 const custom=status.transport==='custom_websocket';
 const canSetup=custom&&status.connected===true;
 const messages={
   connector_upgrade_required:'Run the Cloud database upgrade first.',
   revocation_unconfirmed:'Revocation needs confirmation. Access is blocked.',
   setup_pending:'Setup is incomplete. Revoke access before trying again.',
   account_inactive:'Account access is disabled.',
   revoked:'Access revoked.',
   connector_setup_required:'Access is off.',
   unsupported_transport:'Unavailable with this connection.'
 };
 let shown=false;
 for(const row of connectors.querySelectorAll('[data-connector]')){
   const name=row.dataset.connector,grant=status[name+'_connector'],controls=row.querySelector('[data-controls]');
   controls.replaceChildren();
   const blocked=grant?.blocker==='revocation_unconfirmed';
   const active=grant?.configured===true&&grant?.provisioned===true;
   const pending=grant?.blocker==='setup_pending';
   row.hidden=!grant||(!saved&&!blocked)||(!custom&&!blocked&&!active&&!pending);
   if(row.hidden)continue;
   shown=true;
   row.querySelector('[role=status]').textContent=active?'Access enabled.':(messages[grant.blocker]||'Access could not be verified.');
   const add=(verb,label)=>{
     const button=document.createElement('button');
     button.type='button';
     button.className='hs-button '+(verb==='revoke'?'danger-outline':'quiet');
     button.textContent=label;
     button.addEventListener('click',()=>changeConnector(verb,name,row));
     controls.append(button);
   };
   if(canSetup&&grant.supported===true&&['connector_setup_required','revoked'].includes(grant.blocker)){
     add('provision','Enable '+row.querySelector('strong').textContent);
   }
   if(active||pending||blocked)add('revoke',blocked?'Confirm revocation':'Revoke access');
   controls.hidden=!controls.childElementCount;
 }
 connectors.hidden=!shown&&!(saved&&!custom);
 byId('hsConnectorSummary').textContent=!custom?
   'These connectors require a custom WebSocket relay. Your standard HTTPS connection and other HomeServer features stay available.':
   'Manage each permission separately. Revoking access leaves your HomeServer connected.'+
   (canSetup?'':' Bring your HomeServer online to enable access.');
}
async function changeConnector(verb,name,row){
 if(busy||row.hidden||connectors.hidden||pollTimer)return;
 const scope=name==='scheduling'?'view availability and manage personal and team bookings':'read products and orders, share checkout links and request approved fulfillment updates';
 const label=row.querySelector('strong').textContent;
 if(!confirm(verb==='revoke'?'Revoke '+label+' access for this HomeServer?':'Allow HomeServer to '+scope+'?'))return;
 setBusy(true);
 notice.hidden=false;
 notice.textContent='Checking '+label+' access…';
 try{
   const body=new URLSearchParams({action:verb+'_'+name,csrf_token:csrf});
   const result=await request(connectors.dataset.api,{method:'POST',body});
   const grant=result.connector;
   if(verb==='revoke'?grant?.blocker!=='revoked':grant?.provisioned!==true)throw new Error();
   notice.textContent=label+(verb==='revoke'?' access revoked.':' access enabled.');
 }catch{
   notice.textContent='Could not confirm the '+label+' change. Check the current access status before trying again.';
 }finally{
   // Refresh once without forcing a connection test or a second mutation.
   setBusy(false);
   connectors.querySelectorAll('[data-controls]').forEach(node=>node.replaceChildren());
   await loadSettings();
 }
}
function render(status,{preserveAlert=false}={}){status=status||{};const state=status.connection_state||'not_connected',reconciling=state==='connected'&&Boolean(status.reconciliation?.needs_reconciliation),displayState=reconciling?'reconciling':state;
 settingsState=state;
 renderConnectors(status);
 const account=status.account_pairing||{},pending=tokenPending(status);
 if(els.pill)els.pill.dataset.state=state;if(els.label)els.label.textContent=labels[displayState]||'HomeServer';setSteps({...status,connection_state:state});
 els.tokenPanel.hidden=state!=='not_connected';els.tokenResult.hidden=!rawToken;
 els.connectedActions.hidden=!['connected','connection_error'].includes(state);
 els.disconnectedActions.hidden=state!=='disconnected'||status.can_remove===false;
 els.recoveryActions.hidden=!['connection_error','disconnected'].includes(state);
 els.info.hidden=state==='not_connected';els.capsCard.hidden=!['connected','connection_error'].includes(state);
 if(state==='not_connected'){els.title.textContent='Connect HomeServer';els.detail.textContent=pending?('A VP3 pairing token is active'+(account.expires_at?' until '+fmtDate(account.expires_at):'')+'. Paste it into HomeServer → VP3 Cloud Connection.'):'Generate a one-time token below, then paste it into HomeServer → VP3 Cloud Connection.';}
 else if(state==='connecting'){els.title.textContent='Connecting to HomeServer';els.detail.textContent='HomeServer is redeeming the account token and starting the outbound VP3 HTTPS session.';}
 else if(state==='connected'){els.title.textContent=reconciling?'HomeServer connected — reconciling':'HomeServer connected';els.detail.textContent=reconciling?'VP3 has the live HomeServer heartbeat and is reconciling Agent Brain/data continuity before HomeServer-backed context is treated as current.':'VP3 is receiving the live HomeServer HTTPS heartbeat and continuity is current for the capabilities authorized for this pairing.';}
 else if(state==='connection_error'){els.title.textContent='HomeServer is not connected';els.detail.textContent='The connection is saved. Refresh after your PC wakes.';}
 else{els.title.textContent='HomeServer disconnected';els.detail.textContent='VP3 Cloud credentials are no longer active for this pairing. Remove it or start a fresh pairing.';}
 els.generate.textContent=pending?'Generate New Pairing Token':'Generate Pairing Token';
 els.deviceName.textContent=status.device_name||'HomeServer';els.deviceId.textContent=status.device_id||'—';
 els.relayStatus.textContent=status.transport==='vp3_https'?'VP3 HTTPS Relay':'Custom WebSocket Relay';
 els.lastSeen.textContent=fmtDate(status.last_seen_at);els.version.textContent=status.installed_version||'—';
 els.reconnectStatus.textContent=reconciling?'reconciliation pending':(status.reconnect_status||'—').replaceAll('_',' ');els.build.textContent=status.build||'—';
 const scopes=Array.isArray(status.paired_scopes)?status.paired_scopes:[];els.scopeCount.textContent=String(scopes.length);
 const caps=Array.isArray(status.capabilities)?status.capabilities:[];els.caps.innerHTML=caps.length?caps.map(v=>'<span>'+esc(v)+'</span>').join(''):'<span>None reported</span>';
 els.reconnect.hidden=state!=='connection_error';els.disconnect.hidden=!['connected','connection_error','connecting'].includes(state);els.remove.hidden=state!=='disconnected'||status.can_remove===false;if(els.acceptanceCard)els.acceptanceCard.hidden=state!=='connected'||reconciling;
 const syncError=status.reconciliation?.last_error||'',unavailable=status.reconciliation?.last_summary?.unavailable_datasets||{},filesUnavailable=unavailable.files==='permission_required:files.read';
 const datasetLabels={memory:'Memory',knowledge:'Knowledge',contacts:'Contacts',tasks:'Tasks',calendar:'Calendar',files:'Files',notifications:'Notifications'},limited=Object.keys(datasetLabels).filter(name=>typeof unavailable[name]==='string'&&/^(snapshot_limited|snapshot_unavailable|scope_limited):/.test(unavailable[name]));
 const partialWarning=limited.length?'Continuity has partial coverage for '+limited.map(name=>datasetLabels[name]).join(', ')+'. Existing records are retained.':'';
 if(byId('hsSharedSync'))byId('hsSharedSync').textContent=fmtDate(status.diagnostics?.last_shared_sync_at);
 const view=observation?.observe(status);
 if(!preserveAlert){if(view?.saved&&!view.online)showAlert('');else if(status.error)showAlert(status.error);else if(reconciling&&syncError)showAlert('HomeServer is connected. Continuity sync failed: '+syncError);else if(filesUnavailable)showAlert('Authorized continuity is current. Native HomeServer files are excluded because VP3 does not have files.read permission. Review VP3 permissions in HomeServer Connected Apps.'+(partialWarning?' '+partialWarning:''),'warning');else if(partialWarning)showAlert('HomeServer is connected. '+partialWarning,'warning');else if(!busy)showAlert('');}
 if(pending&&!pollTimer)schedulePoll();if(['connected','disconnected','connection_error'].includes(state)&&!pending)stopPoll();}
function renderError(e){if(connectors)connectors.hidden=true;if(e?.payload?.status)render(e.payload.status,{preserveAlert:true});else if(observation)observation.observe(null,true);else if(els.pill){els.pill.dataset.state='connection_error';els.label.textContent=labels.connection_error;}showAlert(e?.message||'HomeServer request failed.');}
function applyTokenResponse(data,message){const token=data.account_pairing_token||{},value=token.token||'';if(!value)throw new Error('VP3 did not return the new pairing token.');rawToken=value;els.token.textContent=value;els.tokenResult.hidden=false;render(data.status||{});showAlert(message,'success');schedulePoll();}
async function generateToken(){if(busy)return;setBusy(true);try{const data=await post('generate_pairing_token');applyTokenResponse(data,'Pairing token generated. Paste it into HomeServer → VP3 Cloud Connection.');}catch(e){renderError(e);}finally{setBusy(false);}}
function schedulePoll(){stopPoll();pollCount=0;const tick=async()=>{if(pollCount++>300){stopPoll();showAlert('HomeServer connection or reconciliation did not finish. Refresh status or start over if the problem persists.');return;}try{const data=await getStatus(true);const status=data.status||{},reconciling=status.connection_state==='connected'&&Boolean(status.reconciliation?.needs_reconciliation);render(status);if(status.connection_state==='connected'&&!reconciling){stopPoll();showAlert('HomeServer connected and continuity reconciled successfully.','success');return;}if(tokenPending(status)||reconciling)pollTimer=setTimeout(tick,3000);else stopPoll();}catch(e){stopPoll();renderError(e);}};pollTimer=setTimeout(tick,2000);}
els.generate?.addEventListener('click',generateToken);els.regenerate?.addEventListener('click',generateToken);
els.copy?.addEventListener('click',async()=>{if(!rawToken)return;try{await navigator.clipboard.writeText(rawToken);showAlert('Pairing token copied.','success');}catch(_){showAlert('Copy was blocked by the browser. Select the token and copy it manually.');}});
els.test?.addEventListener('click',async()=>{if(busy)return;setBusy(true);try{const data=await post('test_connection');render(data.status||{});const rt=data.round_trip||{};if(rt.verified!==true){showAlert('HomeServer did not confirm the round trip.','warning');return;}showAlert('Cloud → HomeServer → Cloud verified'+(rt.latency_ms!=null?' in '+rt.latency_ms+' ms':'')+'.','success');}catch(e){renderError(e);}finally{setBusy(false);}});els.acceptanceRun?.addEventListener('click',runReleaseAcceptance);
els.reconnect?.addEventListener('click',async()=>{if(busy)return;setBusy(true);try{const data=await post('reconnect');render(data.status||{});}catch(e){renderError(e);}finally{setBusy(false);}});
els.disconnect?.addEventListener('click',async()=>{if(busy||!confirm('Disconnect VP3 from this HomeServer?'))return;setBusy(true);try{const data=await post('disconnect');rawToken='';els.tokenResult.hidden=true;render(data.status||{});showAlert('HomeServer disconnected from VP3 Cloud.','success');}catch(e){renderError(e);}finally{setBusy(false);}});
els.remove?.addEventListener('click',async()=>{if(busy||!confirm('Remove this disconnected HomeServer pairing from VP3 Cloud?'))return;setBusy(true);try{const data=await post('remove');rawToken='';els.tokenResult.hidden=true;render(data.status||{});showAlert('HomeServer pairing record removed.','success');}catch(e){renderError(e);}finally{setBusy(false);}});
els.startOver?.addEventListener('click',async()=>{if(busy||!confirm('Clear the saved HomeServer pairing and generate a fresh VP3 pairing token?'))return;setBusy(true);try{const data=await post('reset_pairing');applyTokenResponse(data,'Old pairing cleared. A fresh VP3 pairing token is ready.');}catch(e){renderError(e);}finally{setBusy(false);}});
els.refresh?.addEventListener('click',async()=>{if(busy)return;setBusy(true);try{const data=await getStatus(true);render(data.status||{});}catch(e){renderError(e);}finally{setBusy(false);}});
async function loadSettings(){
 if(busy||pollTimer)return;
 const id=++passiveRead;
 const request=globalThis.AbortController?new AbortController():null;
 const timer=setTimeout(()=>request?.abort(),8500);
 try{
   const data=await getStatus(false,request?.signal);
   if(id!==passiveRead)return;
   if(!data.status?.connection_state)throw new Error('HomeServer status unavailable.');
   render(data.status);
 }catch(e){
   if(id===passiveRead)renderError(e.name==='AbortError'?new Error('HomeServer status check timed out.'):e);
 }finally{clearTimeout(timer);}
}
// Keep the existing settings load and explicit controls. When the shared
// sidebar is present, its owner-checked snapshot drives contact updates.
// A heartbeat cannot supply credentials or complete an account action.
void loadSettings();
const contactButton=byId('vp3HomeServerStatus');
if(observation&&contactButton?.dataset.healthUrl){
 const claim=root.querySelector('[data-hs-device-claim]');
 contactButton.addEventListener('vp3:home-contact-r7',event=>{
   if(busy||pollTimer||document.hidden||claim?.getAttribute('aria-busy')==='true')return;
   const view=event.detail;
   // Only the full Settings response can change account controls. Preserve
   // the existing completion check for a code the user explicitly claimed.
   if(!['connected','connection_error'].includes(settingsState)){
     if(settingsState&&view.saved===true&&claim?.querySelector('form')?.hidden)void loadSettings();
     return;
   }
   observation.stop();
   paintContact(view);
   if(view.online){
     const pending=view.capabilities==='Sync pending';
     els.pill.dataset.state='connected';
     els.label.textContent=pending?'Reconciling':'Connected';
     els.title.textContent='HomeServer connected';
     els.detail.textContent=view.blocker==='None reported'?'VP3 received a recent HomeServer heartbeat.':view.blocker;
     els.reconnectStatus.textContent=pending?'Reconciliation pending':'Not needed';
     if(els.acceptanceCard)els.acceptanceCard.hidden=settingsState!=='connected'||pending||view.capabilities==='Database blocked';
   }else if(view.saved===false){
     els.pill.dataset.state='disconnected';
     els.label.textContent=view.state;
     els.title.textContent='HomeServer connection changed';
     els.detail.textContent='Refresh to check the current connection settings.';
     els.reconnectStatus.textContent='Unverified';
     if(els.acceptanceCard)els.acceptanceCard.hidden=true;
   }
 });
}else{
 // Legacy pages without the shared status component retain their refresh cycle.
 setInterval(()=>{if(document.visibilityState==='visible')void loadSettings();},10000);
}
})();
