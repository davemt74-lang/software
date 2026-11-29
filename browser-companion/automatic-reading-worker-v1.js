/* Site consent is private; content scripts send only change hints, never authority. */
const VP3_AUTO_SCRIPT_V1='vp3-automatic-reading-v1';
let vp3AutoEpochV1=0,vp3AutoBusyV1=false,vp3AutoTimerV1=null,vp3AutoCandidateV1=null,vp3AutoTailV1=Promise.resolve();
const vp3AutoKeyV1=async c=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(c.base_url+'|'+c.token))),x=>x.toString(16).padStart(2,'0')).join('');
function vp3AutoMutationV1(fn){const p=vp3AutoTailV1.then(fn,fn);vp3AutoTailV1=p.catch(()=>{});return p;}
async function vp3AutoStoreV1(){return (await chrome.storage.local.get(['automatic_reading_v1'])).automatic_reading_v1||{key:'',grants:[]};}
async function vp3AutoStateV1(context){const s=await vp3AutoStoreV1();return s.key===await vp3AutoKeyV1(context)?s:{key:await vp3AutoKeyV1(context),grants:[]};}
async function vp3AutoApiV1(action,payload,context){return authorizedFetch('/api/extension-page-capture-v1.php',{method:'POST',json:{action,agent_id:0,conversation_id:0,...payload}},'agent.message',context);}
async function vp3AutoPatchV1(context,id,generation,patch){return vp3AutoMutationV1(async()=>{if(!await connectionStillCurrent(context))return false;const s=await vp3AutoStateV1(context),g=s.grants.find(x=>x.id===id&&x.generation===generation);if(!g)return false;Object.assign(g,patch);await chrome.storage.local.set({automatic_reading_v1:s});return true;});}
async function vp3AutoTabV1(){const tab=(await chrome.tabs.query({active:true,lastFocusedWindow:true}))[0];if(!tab?.id||!vp3OrbSiteV1(tab.url))return null;const win=await chrome.windows.get(tab.windowId);return win.focused&&await vp3OrbAllowedV1(tab)&&await chrome.permissions.contains({origins:[vp3OrbMatchV1(vp3OrbSiteV1(tab.url))]})?tab:null;}
function vp3AutoScheduleV1(delay=3200){clearTimeout(vp3AutoTimerV1);vp3AutoTimerV1=setTimeout(()=>vp3AutoTickV1().catch(()=>{}),delay);}
function vp3AutoChangedV1(){vp3AutoEpochV1++;vp3AutoCandidateV1=null;vp3AutoScheduleV1();}
async function vp3AutoRegisterV1(){
  if(!chrome.scripting?.getRegisteredContentScripts)return;
  const old=await chrome.scripting.getRegisteredContentScripts({ids:[VP3_AUTO_SCRIPT_V1]});if(old.length)await chrome.scripting.unregisterContentScripts({ids:[VP3_AUTO_SCRIPT_V1]});
  let c;try{c=await connectionContext();}catch{return;}const s=await vp3AutoStateV1(c),matches=[];
  for(const g of s.grants)if(g.armed&&g.enabled&&await chrome.permissions.contains({origins:[vp3OrbMatchV1(g.site)]}))matches.push(vp3OrbMatchV1(g.site));
  if(matches.length)await chrome.scripting.registerContentScripts([{id:VP3_AUTO_SCRIPT_V1,matches:[...new Set(matches)],js:['automatic-reading-observer-v1.js'],runAt:'document_idle',allFrames:false,persistAcrossSessions:true,world:'ISOLATED'}]);
}
async function vp3AutoBadgeV1(tab,enabled,ready){await chrome.tabs.sendMessage(tab.id,{type:'vp3_orb_control',action:'automatic',enabled:!!enabled,ready:!!ready},{frameId:0}).catch(()=>{});}
async function vp3AutoStatusV1(){
  const c=await connectionContext(),s=await vp3AutoStateV1(c),tab=await vp3AutoTabV1();
  const live=await vp3AutoApiV1('auto_list',{},c);
  const site=vp3OrbSiteV1(tab?.url),grant=s.grants.find(g=>g.site===site)||null;
  return {site,grant,annotation:live.annotation||null,sites:s.grants.map(g=>({site:g.site,enabled:!!g.armed})),ready:true};
}
async function vp3AutoEnableV1(payload){
  const c=await connectionContext(),tab=await vp3AutoTabV1();if(!tab||payload.site!==vp3OrbSiteV1(tab.url))throw Error('Allow the Agent on this website and keep its tab focused first.');
  const epoch=++vp3AutoEpochV1;vp3AutoCandidateV1=null;
  const g=await vp3AutoApiV1('auto_enable',payload,c);
  if(epoch!==vp3AutoEpochV1){await vp3AutoApiV1('auto_pause',{grant_id:g.id},c).catch(()=>{});throw Error('The page changed. Enable automatic reading again.');}
  await vp3AutoMutationV1(async()=>{if(!await connectionStillCurrent(c))throw Error('Browser connection changed.');const s=await vp3AutoStateV1(c);s.grants=s.grants.filter(x=>x.site!==g.site);s.grants.push({...g,armed:false,last:null,error:''});await chrome.storage.local.set({automatic_reading_v1:s});});
  return g;
}
async function vp3AutoArmV1(payload){
  const c=await connectionContext(),s=await vp3AutoStateV1(c),g=s.grants.find(x=>x.id===payload.id&&x.generation===payload.generation);
  if(!g||g.agent_id!==payload.agent_id||g.conversation_id!==payload.conversation_id)throw Error('The approved Agent Chat changed.');
  if(!await vp3AutoPatchV1(c,g.id,g.generation,{armed:true}))throw Error('The browser connection or approved website changed.');await vp3AutoRegisterV1();const tab=await vp3AutoTabV1();
  if(tab&&vp3OrbSiteV1(tab.url)===g.site){await chrome.scripting.executeScript({target:{tabId:tab.id},files:['automatic-reading-observer-v1.js']});await vp3AutoBadgeV1(tab,true,false);}
  vp3AutoChangedV1();return {armed:true};
}
async function vp3AutoPauseV1(site=null){
  vp3AutoChangedV1();let c;try{c=await connectionContext();}catch{return {paused:true};}const ids=[];
  await vp3AutoMutationV1(async()=>{const s=await vp3AutoStateV1(c);for(const g of s.grants)if(!site||g.site===site){g.armed=false;g.enabled=false;g.error='';ids.push(g.id);}await chrome.storage.local.set({automatic_reading_v1:s});});
  await vp3AutoRegisterV1();const tabs=await chrome.tabs.query({});await Promise.allSettled(tabs.filter(t=>!site||vp3OrbSiteV1(t.url)===site).map(t=>vp3AutoBadgeV1(t,false,false)));
  if(!site)await vp3AutoApiV1('auto_pause',{},c);else for(const id of ids)await vp3AutoApiV1('auto_pause',{grant_id:id},c);
  return {paused:true};
}
async function vp3AutoReviewV1(tab,opening=null){
  await (opening||chrome.sidePanel.open({tabId:tab.id}));const c=await connectionContext(),s=await vp3AutoStateV1(c),g=s.grants.find(g=>g.site===vp3OrbSiteV1(tab.url));
  if(!g?.armed||!g.last?.id)throw Error('Open Automatic reading in the Agent panel to review its status.');
  const review={id:g.last.id,agent_id:g.agent_id,conversation_id:g.conversation_id,key:s.key};
  await chrome.storage.session.set({automatic_review_v1:review});chrome.runtime.sendMessage({type:'auto_review_changed'}).catch(()=>{});return {opened:true};
}
async function vp3AutoConsumeV1(){const c=await connectionContext(),r=(await chrome.storage.session.get(['automatic_review_v1'])).automatic_review_v1;return r?.key===await vp3AutoKeyV1(c)?r:null;}
async function vp3AutoTickV1(){
  if(vp3AutoBusyV1)return;vp3AutoBusyV1=true;let c,g,prepared=null,epoch=vp3AutoEpochV1;
  try{
    c=await connectionContext();const tab=await vp3AutoTabV1();if(!tab)return;const s=await vp3AutoStateV1(c);g=s.grants.find(g=>g.site===vp3OrbSiteV1(tab.url)&&g.enabled&&g.armed);if(!g)return;
    const livePolicy=await vp3AutoApiV1('auto_list',{},c);
    if(livePolicy.annotation?.allowed===false){await vp3AutoPatchV1(c,g.id,g.generation,{armed:false,enabled:false,error:'Annotation is unavailable or paused. Review it in Chat → Specialists, then enable this website again.'});await vp3AutoBadgeV1(tab,false,false);return;}
    const read=(await chrome.scripting.executeScript({target:{tabId:tab.id},func:vp3ReadVisiblePageV1}))[0],v=read?.result;
    if(!v?.visible||!v.ready||v.url!==tab.url||Array.from(v.text||'').length<40)return;
    const u=new URL(v.url),fingerprint=await vp3AutoKeyV1({base_url:JSON.stringify([g.id,g.generation,u.origin,u.pathname,v.text,!!v.truncated]),token:''});
    const current=async()=>{if(epoch!==vp3AutoEpochV1||!await connectionStillCurrent(c))return false;const a=await vp3AutoTabV1();if(a?.id!==tab.id||a.url!==tab.url)return false;const identity=(await chrome.scripting.executeScript({target:{tabId:tab.id},func:vp3ReadVisiblePageV1}))[0];return identity?.documentId===read.documentId&&identity.result?.url===v.url&&identity.result?.visible&&identity.result?.text===v.text&&identity.result?.truncated===v.truncated;};
    if(!await current())return;
    if(g.last?.fingerprint===fingerprint){
      if(['unknown','dispatching'].includes(g.last.state)){const saved=await vp3AutoApiV1('status',{agent_id:g.agent_id,conversation_id:g.conversation_id,id:g.last.id},c);await vp3AutoPatchV1(c,g.id,g.generation,{last:{...g.last,state:saved.state}});if(!await current())return;g.last.state=saved.state;}
      await vp3AutoBadgeV1(tab,true,g.last.state==='ready');return;
    }
    await vp3AutoBadgeV1(tab,true,false);
    if(!vp3AutoCandidateV1||vp3AutoCandidateV1.fingerprint!==fingerprint||vp3AutoCandidateV1.document!==read.documentId){vp3AutoCandidateV1={fingerprint,document:read.documentId,at:Date.now()};vp3AutoScheduleV1();return;}
    if(Date.now()-vp3AutoCandidateV1.at<3000){vp3AutoScheduleV1();return;}
    if(g.remaining<1&&Date.now()/1000<g.reset_epoch||Date.now()/1000<g.next_allowed_epoch)return;
    const scope={agent_id:g.agent_id,conversation_id:g.conversation_id,grant_id:g.id,generation:g.generation};
    prepared=await vp3AutoApiV1('auto_prepare',{...scope,request_id:crypto.randomUUID().replaceAll('-',''),source:{url:v.url,title:Array.from(v.title||'Webpage').slice(0,190).join(''),text:v.text,mode:'text',image:'',captured_at:new Date().toISOString(),page:{truncated:!!v.truncated}}},c);
    if(!await current()){if(prepared.state==='prepared')await vp3AutoApiV1('auto_cancel',{...scope,id:prepared.id},c).catch(()=>{});return;}
    // Publish the receipt before inference. A lost response is inspectable, never retried.
    await vp3AutoPatchV1(c,g.id,g.generation,{last:{fingerprint,id:prepared.id,state:prepared.state},error:''});
    let result=prepared;
    if(prepared.state==='prepared'){
      try{result=await vp3AutoApiV1('auto_analyze',{...scope,id:prepared.id,timezone:Intl.DateTimeFormat().resolvedOptions().timeZone},c);}
      catch(e){result=await vp3AutoApiV1('status',{agent_id:g.agent_id,conversation_id:g.conversation_id,id:prepared.id},c).catch(()=>({id:prepared.id,state:'unknown'}));await vp3AutoPatchV1(c,g.id,g.generation,{error:String(e.message||e)});}
    }
    const fresh=await vp3AutoApiV1('auto_list',{},c).catch(()=>null),budget=fresh?.grants?.find(x=>x.id===g.id&&x.generation===g.generation);
    await vp3AutoPatchV1(c,g.id,g.generation,{...(budget||{}),last:{fingerprint,id:prepared.id,state:result.state}});
    if(await current())await vp3AutoBadgeV1(tab,true,result.state==='ready');
  }catch(e){if(c&&g){
    const fresh=await vp3AutoApiV1('auto_list',{},c).catch(()=>null),live=fresh?.grants?.find(x=>x.id===g.id);
    const revoked=e.status===401||e.status===403||live&&(live.generation!==g.generation||!live.enabled);
    await vp3AutoPatchV1(c,g.id,g.generation,{...(live?.generation===g.generation?live:{}),...(revoked?{armed:false,enabled:false}:{}),error:String(e.message||e)}).catch(()=>{});
    if(revoked){await vp3AutoRegisterV1().catch(()=>{});const tab=await vp3AutoTabV1().catch(()=>null);if(tab)await vp3AutoBadgeV1(tab,false,false);}
  }}finally{vp3AutoBusyV1=false;}
}
async function vp3AutoMessageV1(m,sender){
  if(!vp3OrbInternalV1(sender))throw Error('Use Automatic reading in the protected Agent panel.');
  if(m.type==='auto_status')return vp3AutoStatusV1();if(m.type==='auto_enable')return vp3AutoEnableV1(m.payload||{});if(m.type==='auto_arm')return vp3AutoArmV1(m.payload||{});
  if(m.type==='auto_pause')return vp3AutoPauseV1(m.site||null);if(m.type==='auto_consume')return vp3AutoConsumeV1();if(m.type==='auto_review_changed')return {notified:true};throw Error('Unsupported automatic reading request.');
}
chrome.tabs.onActivated?.addListener(vp3AutoChangedV1);chrome.tabs.onUpdated.addListener((id,change)=>{if(change.url||change.status)vp3AutoChangedV1();});
chrome.tabs.onRemoved.addListener(vp3AutoChangedV1);chrome.windows?.onFocusChanged?.addListener(vp3AutoChangedV1);
chrome.permissions?.onRemoved?.addListener(()=>vp3AutoPauseV1().catch(()=>{}));
chrome.storage.onChanged.addListener((changes,area)=>{if(area==='local'&&(changes.device_token||changes.base_url)){vp3AutoChangedV1();vp3AutoMutationV1(()=>chrome.storage.local.remove('automatic_reading_v1')).then(()=>chrome.storage.session.remove('automatic_review_v1')).then(vp3AutoRegisterV1).catch(()=>{});}});
chrome.alarms.onAlarm.addListener(alarm=>{if(alarm.name==='vp3-auto-reading')vp3AutoTickV1().catch(()=>{});});
chrome.runtime.onStartup?.addListener(()=>{vp3AutoRegisterV1().catch(()=>{});vp3AutoScheduleV1();});
setTimeout(()=>{chrome.alarms.create('vp3-auto-reading',{periodInMinutes:1});vp3AutoRegisterV1().catch(()=>{});vp3AutoScheduleV1();},0);
