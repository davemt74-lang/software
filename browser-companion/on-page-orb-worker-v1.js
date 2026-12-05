/* Optional site presence; no page reading, model call or server save at injection time. */
const VP3_ORB_V1='vp3-on-page-orb-v1';
const VP3_ORB_ACTIONS_V1=new Set(['auto_review','auto_pause','chat','read_page','region','try_on','annotate','calendar','knowledge','curious','research','reminder','task','explain']);
// This worker owns the pending key. Serialize its short storage mutations so
// a cleanup based on an older read cannot remove a newer reviewed selection.
let vp3OrbPendingTailV1=Promise.resolve();
function vp3OrbPendingMutationV1(change){const result=vp3OrbPendingTailV1.then(change);vp3OrbPendingTailV1=result.catch(()=>{});return result;}
function vp3OrbPendingSameV1(left,right){return !!left&&!!right&&['request_id','created_at','tab_id','document_id','connection_key'].every(key=>left[key]===right[key]);}
function vp3OrbPendingClearV1(expected=null){return vp3OrbPendingMutationV1(async()=>{
  if(expected!==null){const current=(await chrome.storage.session.get(['pending_orb_action_v1'])).pending_orb_action_v1;if(!vp3OrbPendingSameV1(current,expected))return false;}
  await chrome.storage.session.remove('pending_orb_action_v1');return true;
});}
function vp3OrbSiteV1(raw){try{const u=new URL(String(raw||''));return /^https?:$/.test(u.protocol)&&!u.username&&!u.password?u.origin:'';}catch{return '';}}
function vp3OrbMatchV1(site){const u=new URL(site);return u.protocol+'//'+u.hostname+'/*';}
async function vp3OrbPrefsV1(){const r=await chrome.storage.local.get(['orb_preferences_v1','orb_position_v1']);const p=r.orb_preferences_v1||{};return {enabled:p.enabled===true,sites:Array.isArray(p.sites)?p.sites.filter(x=>vp3OrbSiteV1(x)===x).slice(0,100):[],all:p.all===true,hidden:Array.isArray(p.hidden)?p.hidden.filter(x=>vp3OrbSiteV1(x)===x).slice(0,100):[],position:r.orb_position_v1||{x:1,y:1}};}
async function vp3OrbAllowedV1(tab){const site=vp3OrbSiteV1(tab?.url);if(!site)return false;const p=await vp3OrbPrefsV1(),s=await chrome.storage.session.get(['orb_once_v1']);if(s.orb_once_v1?.[tab.id]===site)return true;return p.enabled&&!p.hidden.includes(site)&&(p.all||p.sites.includes(site))&&await chrome.permissions.contains({origins:[vp3OrbMatchV1(site)]});}
async function vp3OrbCurrentV1(sender){if(sender?.id!==chrome.runtime.id||!sender.tab?.id||sender.frameId!==0||!vp3OrbSiteV1(sender.url))throw Error('Unsupported page sender.');const tab=await chrome.tabs.get(sender.tab.id);if(tab.url!==sender.url||!await vp3OrbAllowedV1(tab))throw Error('Page access changed.');const identity=await chrome.scripting.executeScript({target:{tabId:tab.id},func:()=>location.href});if(!sender.documentId||identity[0]?.documentId!==sender.documentId)throw Error('The page document changed.');return tab;}
async function vp3OrbBroadcastV1(message){const tabs=await chrome.tabs.query({});await Promise.allSettled(tabs.filter(t=>vp3OrbSiteV1(t.url)).map(t=>chrome.tabs.sendMessage(t.id,{type:'vp3_orb_control',...message},{frameId:0})));}
async function vp3OrbRegisterV1(){
  if(!chrome.scripting?.getRegisteredContentScripts)return;
  const old=await chrome.scripting.getRegisteredContentScripts({ids:[VP3_ORB_V1]});if(old.length)await chrome.scripting.unregisterContentScripts({ids:[VP3_ORB_V1]});
  const p=await vp3OrbPrefsV1();if(!p.enabled)return;
  const permissions=await chrome.permissions.getAll();const granted=permissions.origins||[];
  let matches=p.all?granted.filter(x=>/^(https?:\/\/|<all_urls>)/.test(x)):p.sites.filter(site=>granted.some(g=>g===vp3OrbMatchV1(site)||g==='<all_urls>'||g===new URL(site).protocol+'//*/*')).map(vp3OrbMatchV1);
  matches=[...new Set(matches)];if(matches.length)await chrome.scripting.registerContentScripts([{id:VP3_ORB_V1,matches,js:['on-page-orb-v1.js'],runAt:'document_idle',allFrames:false,persistAcrossSessions:true,world:'ISOLATED'}]);
}
async function vp3OrbShowV1(tab){if(!tab?.id||!vp3OrbSiteV1(tab.url))throw Error('Open a normal webpage to show the Agent.');const state=await chrome.storage.session.get(['orb_once_v1']);await chrome.storage.session.set({orb_once_v1:{...(state.orb_once_v1||{}),[tab.id]:vp3OrbSiteV1(tab.url)}});await chrome.scripting.executeScript({target:{tabId:tab.id},files:['on-page-orb-v1.js']});return {shown:true};}
async function vp3OrbConfigureV1(input){if(input.enabled===false||input.remove)await vp3AutoPauseV1(input.remove||null).catch(()=>{});const p=await vp3OrbPrefsV1();if(input.site){const site=vp3OrbSiteV1(input.site);if(!site||site!==input.site||!await chrome.permissions.contains({origins:[vp3OrbMatchV1(site)]}))throw Error('Allow Chrome access to this website first.');p.sites=[...new Set([...p.sites,site])];p.hidden=p.hidden.filter(x=>x!==site);p.enabled=true;}
  if(typeof input.enabled==='boolean')p.enabled=input.enabled;
  if(input.all===true){if(!await chrome.permissions.contains({origins:['https://*/*','http://*/*']}))throw Error('Allow website access in Chrome first.');p.all=true;p.enabled=true;}
  if(input.all===false)p.all=false;
  if(input.remove){p.sites=p.sites.filter(x=>x!==input.remove);p.hidden=p.hidden.filter(x=>x!==input.remove);}
  delete p.position;await chrome.storage.local.set({orb_preferences_v1:p});await chrome.storage.session.remove('orb_once_v1');await vp3OrbBroadcastV1({action:'remove'});await vp3OrbRegisterV1();
  if(p.enabled){const tabs=await chrome.tabs.query({});for(const tab of tabs)if(await vp3OrbAllowedV1(tab))await chrome.scripting.executeScript({target:{tabId:tab.id},files:['on-page-orb-v1.js']}).catch(()=>{});}
  return vp3OrbPrefsV1();
}
async function vp3OrbBoundCaptureV1(tab,text){const results=await chrome.scripting.executeScript({target:{tabId:tab.id},func:()=>({url:location.href})});const documentId=results?.[0]?.documentId||'';const snapshot=await activeCapture(tab);if(typeof text==='string'&&text.trim())snapshot.selected_text=utf8Limit(text.trim(),6000);snapshot.selected_text=String(snapshot.selected_text||'').slice(0,6000);const current=await chrome.tabs.get(tab.id);const after=await chrome.scripting.executeScript({target:{tabId:tab.id},func:()=>location.href});if(!current.active||current.url!==tab.url||!documentId||after[0]?.documentId!==documentId)throw Error('The page changed. Select the material again.');return {capture:snapshot,document_id:documentId};}
async function vp3OrbRegionV1(tab,bound){
  let changed=false;const activated=info=>{if(info.windowId===tab.windowId&&info.tabId!==tab.id)changed=true;};const updated=(id,change)=>{if(id===tab.id&&(change.url||change.status==='loading'))changed=true;};const focused=id=>{if(id!==tab.windowId)changed=true;};chrome.tabs.onActivated?.addListener(activated);chrome.tabs.onUpdated.addListener(updated);chrome.windows?.onFocusChanged?.addListener(focused);
  await chrome.tabs.sendMessage(tab.id,{type:'vp3_orb_control',action:'conceal',hidden:true},{frameId:0}).catch(()=>{});
  try{
    const photo=await selectScreenshotRegion();if(photo.cancelled)return null;
    const current=await chrome.tabs.get(tab.id),active=(await chrome.tabs.query({active:true,currentWindow:true}))[0];
    const identity=await chrome.scripting.executeScript({target:{tabId:tab.id},func:()=>({url:location.href})});
    if(changed||active?.id!==tab.id||current.url!==tab.url||(bound.document_id&&identity[0]?.documentId!==bound.document_id))throw Error('The page changed during capture. Select it again.');
    const bitmap=await createImageBitmap(await (await fetch(photo.data_url)).blob());const scale=Math.min(1,1280/Math.max(bitmap.width,bitmap.height));const canvas=new OffscreenCanvas(Math.max(1,Math.round(bitmap.width*scale)),Math.max(1,Math.round(bitmap.height*scale)));canvas.getContext('2d').drawImage(bitmap,0,0,canvas.width,canvas.height);bitmap.close();
    let blob=await canvas.convertToBlob({type:'image/jpeg',quality:.86});if(blob.size>300000)blob=await canvas.convertToBlob({type:'image/jpeg',quality:.65});if(blob.size>310000)throw Error('Choose a smaller region.');const bytes=new Uint8Array(await blob.arrayBuffer());let binary='';for(let i=0;i<bytes.length;i+=32768)binary+=String.fromCharCode(...bytes.subarray(i,i+32768));return {data_url:'data:image/jpeg;base64,'+btoa(binary),metadata:{width:canvas.width,height:canvas.height}};
  }finally{chrome.tabs.onActivated?.removeListener(activated);chrome.tabs.onUpdated.removeListener(updated);chrome.windows?.onFocusChanged?.removeListener(focused);await chrome.tabs.sendMessage(tab.id,{type:'vp3_orb_control',action:'conceal',hidden:false},{frameId:0}).catch(()=>{});}
}
async function vp3OrbOpenV1(action,tab,text='',opening=null,requireOrbGrant=false){
  if(!VP3_ORB_ACTIONS_V1.has(action))throw Error('Unknown page action.');
  // Open synchronously from the original toolbar/context-menu/content-script gesture.
  if(action==='auto_pause')return vp3AutoPauseV1(vp3OrbSiteV1(tab.url));
  if(action==='auto_review')return vp3AutoReviewV1(tab,opening);
  opening=opening||chrome.sidePanel.open({tabId:tab.id});
  await opening;const connection=await connectionContext();let bound,region=null;
  if(action==='read_page'){
    // A page read ignores any highlight and never collects form fields or hidden content.
    const read=await chrome.scripting.executeScript({target:{tabId:tab.id},func:vp3ReadVisiblePageV1});
    const value=read[0]?.result;
    if(!value?.text?.trim())throw Error('This page has no readable text. Select text or capture an area instead.');
    bound={document_id:read[0]?.documentId,capture:{available:true,source_url:tab.url,canonical_url:tab.url,title:Array.from(String(tab.title||'Webpage')).slice(0,190).join(''),selected_text:value.text,page_reading:{truncated:value.truncated===true},captured_at:new Date().toISOString()}};
  }else bound=await vp3OrbBoundCaptureV1(tab,text);
  if(action!=='chat'&&action!=='region'&&action!=='try_on'&&!bound.capture.selected_text){const read=await chrome.scripting.executeScript({target:{tabId:tab.id},func:()=>{const root=document.querySelector('article,main,[role=main]')||document.body;const walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT);let text='';while(walker.nextNode()&&text.length<6000){const node=walker.currentNode,p=node.parentElement;if(!p||p.closest('script,style,input,textarea,select,button,nav,header,footer,aside,[contenteditable],[aria-hidden=true]')||!p.getClientRects().length||getComputedStyle(p).visibility==='hidden')continue;text+=' '+node.textContent.trim();}return text.trim().slice(0,6000);}});if(read[0]?.documentId!==bound.document_id)throw Error('The page changed while reading.');bound.capture.selected_text=String(read[0]?.result||'').slice(0,6000);}
  if(action==='try_on'){
    const result=await chrome.scripting.executeScript({target:{tabId:tab.id},func:()=>{
      const text=el=>(el?.innerText||el?.getAttribute('content')||'').trim().replace(/\s+/g,' ');
      const root=document.querySelector('[itemtype$="/Product"],main,[role="main"]')||document.body;
      const description=text(root.querySelector('[itemprop="description"]'))||text(document.querySelector('meta[property="og:description"],meta[name="description"]'));
      const variants=[...root.querySelectorAll('select,[aria-checked="true"],[aria-pressed="true"]')].filter(el=>el.getClientRects().length)
        .map(el=>el.selectedOptions?.[0]?.textContent||el.getAttribute('aria-label')||text(el)).map(v=>String(v||'').trim()).filter(Boolean).slice(0,4);
      return [text(root.querySelector('h1'))||document.title,...variants,description].filter(Boolean).join(' · ').slice(0,500);
    }});
    if(result[0]?.documentId!==bound.document_id)throw Error('The product page changed. Select it again.');
    bound.capture.selected_text=[bound.capture.selected_text,result[0].result].filter(Boolean).join(' · ').slice(0,500);
    region=await vp3OrbRegionV1(tab,bound);if(!region)return {cancelled:true};
  }
  if(action==='region'){region=await vp3OrbRegionV1(tab,bound);if(!region)return {cancelled:true};bound.capture.selected_text='';action='explain';}
  if(!await connectionStillCurrent(connection))throw Error('The connected account changed.');
  const pending={action,capture:bound.capture,region,tab_id:tab.id,document_id:bound.document_id,connection_key:await crypto.subtle.digest('SHA-256',new TextEncoder().encode(connection.base_url+'|'+connection.token)).then(b=>Array.from(new Uint8Array(b),x=>x.toString(16).padStart(2,'0')).join('')),created_at:Date.now(),request_id:crypto.randomUUID().replaceAll('-','')};
  await vp3OrbPendingMutationV1(async()=>{
    if(!await connectionStillCurrent(connection))throw Error('The connected account changed.');
    const current=await chrome.tabs.get(tab.id).catch(()=>null);
    const identity=current&&await chrome.scripting.executeScript({target:{tabId:tab.id},func:()=>location.href}).catch(()=>[]);
    // Manual context-menu/shortcut gestures retain their activeTab authority.
    // Only the validated content-orb entry point requires optional site rules.
    if(!current?.active||current.url!==tab.url||identity?.[0]?.documentId!==bound.document_id||(requireOrbGrant&&!await vp3OrbAllowedV1(current)))throw Error('The page changed. Select the material again.');
    await chrome.storage.session.set({pending_orb_action_v1:pending});
  });
  await chrome.alarms.create('vp3-orb-selection-expiry',{when:Date.now()+300000});chrome.runtime.sendMessage({type:'orb_pending_changed'}).catch(()=>{});return {opened:true};
}
async function vp3OrbConsumeV1(){const s=await chrome.storage.session.get(['pending_orb_action_v1']);const p=s.pending_orb_action_v1;if(!p)return null;if(Date.now()-p.created_at>300000||Date.now()<p.created_at){await vp3OrbPendingClearV1(p);return null;}const tab=await chrome.tabs.get(p.tab_id).catch(()=>null);if(!tab||tab.url!==p.capture?.source_url){await vp3OrbPendingClearV1(p);return null;}const identity=await chrome.scripting.executeScript({target:{tabId:p.tab_id},func:()=>location.href}).catch(()=>[]);if(!p.document_id||identity[0]?.documentId!==p.document_id){await vp3OrbPendingClearV1(p);return null;}const c=await connectionContext();const key=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(c.base_url+'|'+c.token)).then(b=>Array.from(new Uint8Array(b),x=>x.toString(16).padStart(2,'0')).join(''));if(key!==p.connection_key){await vp3OrbPendingClearV1(p);return null;}return vp3OrbPendingMutationV1(async()=>{const current=(await chrome.storage.session.get(['pending_orb_action_v1'])).pending_orb_action_v1;return vp3OrbPendingSameV1(current,p)?p:null;});}
async function vp3OrbTryOnV1(message){
  const pending=await vp3OrbConsumeV1(),connection=await connectionContext();
  if(!pending?.region||pending.request_id!==message.request_id)throw Error('Select the product area again.');
  const account=await currentAccount(),owner=Number(account.user?.id);
  if(!owner||!await connectionStillCurrent(connection))throw Error('Reconnect your VP3 account.');
  const agent=Number(message.agent_id||0),chat=Number(message.conversation_id||0);
  if(!Number.isSafeInteger(agent)||agent<0||!Number.isSafeInteger(chat)||chat<0)throw Error('Choose a private Agent Chat.');
  const url=new URL(connection.base_url+'/chat.php');url.searchParams.set('agent',agent?String(agent):'system');if(chat)url.searchParams.set('conversation_id',String(chat));
  const target=await chrome.tabs.create({url:url.href});
  for(let i=0;i<80;i++){
    await new Promise(resolve=>setTimeout(resolve,250));
    const tab=await chrome.tabs.get(target.id);if(tab.status!=='complete')continue;
    if(!tab.url||new URL(tab.url).origin!==url.origin||new URL(tab.url).pathname!==url.pathname)throw Error('Sign in to the connected VP3 account and try again.');
    const identity=await chrome.scripting.executeScript({target:{tabId:target.id},world:'MAIN',func:()=>({
      owner:String(window.STONEFELLOW_CHAT?.userId||''),agent:Number(window.STONEFELLOW_CHAT?.agentId||0),
      chat:Number(window.STONEFELLOW_CHAT_CONTINUITY_V87?.conversationId?.()||0),
      ready:!!window.VP3TryOn&&!!window.STONEFELLOW_CHAT_CONTINUITY_V87?.isReady?.()
    })});const page=identity[0];
    if(!page?.result?.ready)continue;
    if(page.result.owner!==String(owner)||page.result.agent!==agent||(chat&&page.result.chat!==chat))throw Error('Open the same signed-in VP3 account and Agent Chat.');
    const fresh=await vp3OrbConsumeV1();
    if(fresh?.request_id!==pending.request_id||!await connectionStillCurrent(connection))throw Error('The product selection changed.');
    const result=await chrome.scripting.executeScript({target:{tabId:target.id,documentIds:[page.documentId]},world:'MAIN',
      func:p=>window.VP3TryOn.fromCompanion(p),args:[{owner,agent,chat,image:fresh.region.data_url,details:fresh.capture.selected_text||fresh.capture.title}]});
    if(!result[0]?.result)throw Error('Reopen the private Chat and try again.');
    await vp3OrbPendingClearV1(fresh);return {opened:true};
  }
  throw Error('Open the updated VP3 Chat, then try again.');
}
async function vp3OrbMessageV1(message,sender,opening=null){const type=message?.type;
  if(/^orb_(boot|action|hide|position|auto_dirty)$/.test(type)&&sender?.tab&&vp3OrbSiteV1(sender.url)){
    const tab=await vp3OrbCurrentV1(sender);
    if(type==='orb_auto_dirty'){if(tab.active)vp3AutoChangedV1();return {scheduled:true};}
    if(type==='orb_boot')return {show:true,position:(await vp3OrbPrefsV1()).position};
    if(type==='orb_position'){const p=message.position;if(!p||!Number.isFinite(p.x)||!Number.isFinite(p.y)||p.x<0||p.x>1||p.y<0||p.y>1)throw Error('Invalid orb position.');await chrome.storage.local.set({orb_position_v1:{x:p.x,y:p.y}});return {saved:true};}
    if(type==='orb_hide'){
      const site=vp3OrbSiteV1(tab.url);await vp3AutoPauseV1(site).catch(()=>{});if(message.scope==='site'){const p=await vp3OrbPrefsV1();delete p.position;p.hidden=[...new Set([...p.hidden,site])];await chrome.storage.local.set({orb_preferences_v1:p});}
      const s=await chrome.storage.session.get(['orb_once_v1']);const once=s.orb_once_v1||{};delete once[tab.id];await chrome.storage.session.set({orb_once_v1:once});await chrome.tabs.sendMessage(tab.id,{type:'vp3_orb_control',action:'remove'},{frameId:0}).catch(()=>{});return {hidden:true};
    }
    return vp3OrbOpenV1(String(message.action||''),tab,String(message.text||'').slice(0,6000),opening,true);
  }
  if(!vp3OrbInternalV1(sender))throw Error('Webpages cannot use private Browser Companion commands.');
  if(type==='orb_try_on')return vp3OrbTryOnV1(message);
  if(type==='orb_preferences')return vp3OrbPrefsV1();
  if(type==='orb_configure')return vp3OrbConfigureV1(message.preferences||{});
  if(type==='orb_show'){const tab=(await chrome.tabs.query({active:true,currentWindow:true}))[0];return vp3OrbShowV1(tab);}
  if(type==='orb_consume')return vp3OrbConsumeV1();
  if(type==='orb_clear'){await vp3OrbPendingClearV1();return {cleared:true};}
  if(type==='orb_pending_changed')return {notified:true};
  if(type==='orb_busy'){await vp3OrbBroadcastV1({action:'busy',busy:message.busy===true});return {updated:true};}
  throw Error('Unsupported orb request.');
}
chrome.permissions?.onRemoved?.addListener(()=>{vp3OrbPendingMutationV1(()=>chrome.storage.session.remove(['pending_orb_action_v1','orb_once_v1'])).then(()=>vp3OrbBroadcastV1({action:'remove'})).then(vp3OrbRegisterV1).catch(()=>{});});
chrome.permissions?.onAdded?.addListener(()=>vp3OrbRegisterV1().catch(()=>{}));
chrome.storage.onChanged?.addListener((changes,area)=>{if(area==='local'&&(changes.device_token||changes.base_url))vp3OrbPendingClearV1().then(()=>vp3OrbBroadcastV1({action:'busy',busy:false})).catch(()=>{});});
chrome.tabs.onUpdated.addListener((id,change)=>{if(change.url||change.status==='loading')chrome.storage.session.get(['orb_once_v1','pending_orb_action_v1']).then(async s=>{const once=s.orb_once_v1||{};delete once[id];await chrome.storage.session.set({orb_once_v1:once});if(s.pending_orb_action_v1?.tab_id===id)await vp3OrbPendingClearV1(s.pending_orb_action_v1);}).catch(()=>{});});
chrome.tabs.onRemoved.addListener(id=>{chrome.storage.session.get(['orb_once_v1','pending_orb_action_v1']).then(async s=>{const once=s.orb_once_v1||{};delete once[id];await chrome.storage.session.set({orb_once_v1:once});if(s.pending_orb_action_v1?.tab_id===id)await vp3OrbPendingClearV1(s.pending_orb_action_v1);}).catch(()=>{});});
chrome.commands?.onCommand?.addListener((command,tab)=>{if(command==='vp3-open-agent'&&tab?.id)vp3OrbOpenV1('chat',tab).catch(()=>{});});
chrome.runtime.onStartup?.addListener(()=>vp3OrbRegisterV1().catch(()=>{}));
vp3OrbRegisterV1().catch(()=>{});

function vp3OrbRegisterMenusV1(){const labels={chat:'Open Agent Chat',read_page:'Read this page',region:'Capture area',annotate:'Annotate',calendar:'Add to calendar',knowledge:'Add to Knowledge',curious:"I’m curious",research:'Research this',reminder:'Set reminder',task:'Add task',explain:'Explain this'};for(const [action,title]of Object.entries(labels))chrome.contextMenus.create({id:'vp3-page-'+action,parentId:'vp3-quick-root',title,contexts:['page','selection','link','image']});}

function vp3OrbInternalV1(sender){if(sender?.id!==chrome.runtime.id)return false;const base=chrome.runtime.getURL('');return typeof sender.url==='string'&&sender.url.startsWith(base)&&['sidepanel.html','popup.html','options.html','background.js'].includes(sender.url.slice(base.length).split('?')[0].split('#')[0]);}

chrome.alarms.onAlarm.addListener(alarm=>{if(alarm.name==='vp3-orb-selection-expiry')chrome.storage.session.get(['pending_orb_action_v1']).then(s=>{if(s.pending_orb_action_v1&&Date.now()-s.pending_orb_action_v1.created_at>=300000)return vp3OrbPendingClearV1(s.pending_orb_action_v1);}).catch(()=>{});});
