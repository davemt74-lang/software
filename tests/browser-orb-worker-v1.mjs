import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import crypto from 'node:crypto';
const dir='browser-companion/';
const id='hfolffhjjhgjmomfkeefhndkgehombbk';
const events=new Map();const event=name=>({addListener:fn=>{const a=events.get(name)||[];a.push(fn);events.set(name,a);},removeListener:fn=>events.set(name,(events.get(name)||[]).filter(x=>x!==fn))});
const local={device_token:'a'.repeat(64),base_url:'https://vp3.me',orb_preferences_v1:{enabled:true,sites:['https://example.test'],hidden:[],all:false}},session={};
const area=data=>({get:async keys=>Object.fromEntries((Array.isArray(keys)?keys:typeof keys==='string'?[keys]:Object.keys(data)).filter(k=>Object.hasOwn(data,k)).map(k=>[k,data[k]])),set:async values=>Object.assign(data,structuredClone(values)),remove:async keys=>{for(const k of Array.isArray(keys)?keys:[keys])delete data[k];}});
let tab={id:1,windowId:7,active:true,url:'https://example.test/article'},documentId='document-a',permission=true,reloadDuringCapture=false,opens=0,syncOpen=false,fetches=0,registered=[],injections=[];
const menus=[];
const chrome={runtime:{id,getURL:p=>'chrome-extension://'+id+'/'+p,onMessage:event('message'),onInstalled:event('installed'),onStartup:event('startup'),sendMessage:async()=>({ok:true})},storage:{local:area(local),session:area(session),onChanged:event('storage')},
 tabs:{get:async()=>({...tab}),query:async()=>[{...tab}],sendMessage:async()=>{},create:async()=>({id:2}),update:async()=>({}),onActivated:event('activated'),onUpdated:event('updated'),onRemoved:event('removed'),onCreated:event('created')},windows:{onFocusChanged:event('focused')},
 permissions:{contains:async()=>permission,getAll:async()=>({origins:permission?['https://vp3.me/*','https://example.test/*']:[]}),onAdded:event('permission-added'),onRemoved:event('permission-removed')},
 scripting:{getRegisteredContentScripts:async()=>registered,unregisterContentScripts:async()=>{registered=[];},registerContentScripts:async rows=>{registered=rows;},executeScript:async spec=>{injections.push(spec);if(spec.files)return [{documentId}];const text=spec.func.toString();if(text.includes('createTreeWalker'))return [{result:{text:'Visible article, no input fields',truncated:false},documentId}];if(text.includes('selected_text')){if(reloadDuringCapture){documentId='document-reloaded';reloadDuringCapture=false;}return [{result:{selected_text:'Selected workshop excerpt',canonical_url:tab.url,page_text_sha256:'b'.repeat(64),metadata:{}},documentId}];}return [{result:{url:tab.url},documentId}];}},
 sidePanel:{open:()=>{opens++;syncOpen=true;return Promise.resolve();},setPanelBehavior:async()=>{}},contextMenus:{create:item=>menus.push(item),removeAll:fn=>fn(),onClicked:event('menu')},notifications:{create:async()=>{},clear:async()=>{},onClicked:event('notification'),onButtonClicked:event('notification-button'),onClosed:event('notification-close')},alarms:{get:async()=>null,create:async()=>{},clear:async()=>{},onAlarm:event('alarm')},identity:{onSignInChanged:event('sign-in')},downloads:{onCreated:event('download')},commands:{onCommand:event('command')},action:{setBadgeText:async()=>{}}};
const context=vm.createContext({chrome,crypto:crypto.webcrypto,TextEncoder,TextDecoder,URL,URLSearchParams,Headers,AbortController,Blob,structuredClone,console,setTimeout,clearTimeout,setInterval,clearInterval,btoa:s=>Buffer.from(s,'binary').toString('base64'),atob:s=>Buffer.from(s,'base64').toString('binary'),fetch:async()=>{fetches++;return new Response(JSON.stringify({ok:true}),{headers:{'Content-Type':'application/json'}});}});
context.importScripts=(...files)=>{for(const name of files)vm.runInContext(fs.readFileSync(dir+name,'utf8'),context,{filename:name});};
vm.runInContext(fs.readFileSync(dir+'background.js','utf8'),context,{filename:'background.js'});
await new Promise(r=>setTimeout(r,10));
const listener=events.get('message')[0],content={id,tab:{...tab},frameId:0,documentId:'document-a',url:tab.url},internal={id,url:chrome.runtime.getURL('sidepanel.html')};
let checks=0;function check(value,message){assert.ok(value,message);checks++;console.log('PASS '+message);}
function call(message,sender=internal){return new Promise(resolve=>{assert.equal(listener(message,sender,resolve),true);});}
const boot=await call({type:'orb_boot'},content);check(boot.ok&&boot.value.show,'an allowed source document receives only the public orb configuration');
check(!JSON.stringify(boot).includes(local.device_token)&&fetches===0,'orb injection does not read an account, dispatch a model or expose a credential');
for(const type of ['state','capture','page_capture','share','agent_workspace','open_url','set_base_url','disconnect','orb_preferences','orb_configure','orb_consume']){const r=await call({type,payload:{action:'options'},url:'https://evil.test',preferences:{all:true}},content);check(!r.ok,'a webpage cannot invoke private '+type);}
check(fetches===0,'rejected webpage commands never reach the server');
for(const sender of [{...content,frameId:2},{...content,id:'other-extension'},{...content,url:'https://different.test/'},{...content,documentId:'previous-document'},{...content,url:'about:blank',origin:'https://example.test'}])check(!(await call({type:'orb_boot'},sender)).ok,'an untrusted extension, frame, origin or stale document cannot bootstrap an orb');
const before=opens;syncOpen=false;const opening=call({type:'orb_action',action:'calendar',text:'Selected date'},content);check(syncOpen&&opens===before+1,'the protected side panel opens synchronously inside the content-script gesture');const handoff=await opening;
check(handoff.ok&&handoff.value.opened&&session.pending_orb_action_v1.capture.selected_text==='Selected date','an exact selected excerpt reaches one temporary native review handoff');
check(!Object.hasOwn(local,'pending_orb_action_v1')&&fetches===0,'opening a review neither persists page data locally nor runs inference');
const pending=(await call({type:'orb_consume'})).value;check(pending.capture.source_url===tab.url&&pending.document_id===documentId,'the protected panel receives the exact captured document');
documentId='same-url-reload';check((await call({type:'orb_consume'})).value===null,'a same-URL reload withdraws the old pending document even before its navigation listener runs');documentId='document-a';
reloadDuringCapture=true;check(!(await call({type:'orb_action',action:'calendar',text:'Original selection'},content)).ok,'a document replacement between identity and capture cannot create a mixed pending source');documentId='document-a';await call({type:'orb_action',action:'calendar',text:'Selected date'},content);
const changedToken=local.device_token;local.device_token='c'.repeat(64);check((await call({type:'orb_consume'})).value===null,'an account/token change withdraws an old pending selection');local.device_token=changedToken;
documentId='document-b';check(!(await call({type:'orb_action',action:'task'},content)).ok,'a reloaded same-URL page cannot reuse its previous document sender');documentId='document-a';
permission=false;check(!(await call({type:'orb_boot'},content)).ok,'revoked website permission withdraws automatic site presence');permission=true;
check((await call({type:'orb_position',position:{x:.4,y:.7}},content)).ok&&local.orb_position_v1.x===.4,'orb position is persisted independently of page material');
check(!(await call({type:'orb_position',position:{x:Infinity,y:1}},content)).ok,'non-finite positions cannot corrupt the floating control');
await call({type:'orb_action',action:'read_page'},content);check(session.pending_orb_action_v1.action==='read_page'&&session.pending_orb_action_v1.capture.selected_text==='Visible article, no input fields','Read this page ignores a highlight and captures the rendered main content');
const pageReadId=session.pending_orb_action_v1.request_id;await call({type:'orb_action',action:'read_page'},content);check(session.pending_orb_action_v1.request_id!==pageReadId,'A new page gesture receives a fresh capture identity so another Chat cannot inherit its request');
check(!JSON.stringify(session.pending_orb_action_v1).includes('page_text_excerpt'),'The page reading handoff contains only the bounded source, not an unrelated full-body capture');
await call({type:'orb_hide',scope:'site'},content);check(local.orb_preferences_v1.hidden.includes('https://example.test'),'hide-site settings survive as site rules without storing the page URL');
check(!(await call({type:'orb_boot'},content)).ok,'a hidden website cannot immediately bootstrap another orb');
await call({type:'orb_configure',preferences:{site:'https://example.test'}});check(!local.orb_preferences_v1.hidden.includes('https://example.test'),'explicit site re-enabling removes its hide rule');
const onlyText=JSON.stringify(local);check(!onlyText.includes('Selected date')&&!onlyText.includes('/article'),'durable preferences contain neither the selection nor its full browsing URL');
session.pending_orb_action_v1={created_at:Date.now()-400000};for(const fn of events.get('alarm'))await fn({name:'vp3-orb-selection-expiry'});await new Promise(r=>setTimeout(r,5));check(!session.pending_orb_action_v1,'an MV3 alarm clears an expired transient selection');
check((await call({type:'orb_preferences'},internal)).ok,'the protected settings page retains access to its own site controls');

// Chrome storage reads return snapshots. Pause one real worker read while a
// later trusted action publishes, then resume the earlier consumer/cleanup.
function defer(){let resolve;const promise=new Promise(done=>{resolve=done;});return {promise,resolve};}
function holdPendingRead(){
  const get=chrome.storage.session.get,ready=defer(),release=defer();let held=false;
  chrome.storage.session.get=async keys=>{
    const value=structuredClone(await get(keys));
    if(!held&&(Array.isArray(keys)?keys:[keys]).includes('pending_orb_action_v1')){
      held=true;ready.resolve();await release.promise;
    }
    return value;
  };
  return {ready:ready.promise,release:()=>release.resolve(),restore:()=>{chrome.storage.session.get=get;}};
}
const settleWorker=()=>new Promise(resolve=>setImmediate(resolve));
const publishResearch=async(label,doc=documentId)=>{
  const response=await call({type:'orb_action',action:'research',text:label},{...content,documentId:doc});
  assert.ok(response.ok,response.error);return session.pending_orb_action_v1.request_id;
};
await call({type:'orb_clear'});
{
  const held=holdPendingRead();const startup=call({type:'orb_consume'});await held.ready;
  const fresh=await publishResearch('New selection after empty startup read');
  held.release();const result=await startup;held.restore();
  check(result.ok&&result.value===null,'an empty startup snapshot does not invent a selected item');
  check(session.pending_orb_action_v1?.request_id===fresh,'an empty startup consume cannot erase a newly published selection');
}
{
  session.pending_orb_action_v1.created_at=Date.now()-400000;
  const held=holdPendingRead();const expired=call({type:'orb_consume'});await held.ready;
  const fresh=await publishResearch('Replacement after an expired snapshot');
  held.release();const result=await expired;held.restore();
  check(result.ok&&result.value===null,'an expired snapshot remains unavailable');
  check(session.pending_orb_action_v1?.request_id===fresh,'expired cleanup cannot erase a newer pending request');
}
{
  const held=holdPendingRead();const oldDocument=call({type:'orb_consume'});await held.ready;
  documentId='document-next';const fresh=await publishResearch('Selection in the new document');
  held.release();const result=await oldDocument;held.restore();
  check(result.ok&&result.value===null,'a superseded document snapshot is still rejected');
  check(session.pending_orb_action_v1?.request_id===fresh,'old document cleanup preserves the replacement document selection');
}
{
  const held=holdPendingRead();const oldRead=call({type:'orb_consume'});await held.ready;
  const fresh=await publishResearch('Newer selection in the same document');
  held.release();const result=await oldRead;held.restore();
  check(result.ok&&result.value===null,'a delayed valid read does not return an older replaced selection');
  check((await call({type:'orb_consume'})).value?.request_id===fresh,'the current same-document selection remains readable');
}
{
  const held=holdPendingRead();const oldAccount=call({type:'orb_consume'});await held.ready;
  const previousToken=local.device_token;local.device_token='e'.repeat(64);
  const fresh=await publishResearch('Selection for the current connection');
  held.release();const result=await oldAccount;held.restore();
  check(result.ok&&result.value===null,'a delayed consume cannot return the previous connection selection');
  check(session.pending_orb_action_v1?.request_id===fresh,'previous connection cleanup preserves a newly authorized handoff');
  await call({type:'orb_clear'});local.device_token=previousToken;
  await publishResearch('Selection before navigation');
}
{
  const held=holdPendingRead();for(const fn of events.get('updated'))fn(tab.id,{status:'loading'});await held.ready;
  documentId='document-after-navigation';const fresh=await publishResearch('New selection after navigation');
  held.release();await settleWorker();held.restore();
  check(session.pending_orb_action_v1?.request_id===fresh,'delayed navigation cleanup cannot delete a newer document handoff');
  documentId='document-after-second-navigation';for(const fn of events.get('updated'))fn(tab.id,{status:'loading'});await settleWorker();
  check(!session.pending_orb_action_v1,'current navigation still withdraws the previous document handoff');
}
{
  await publishResearch('Selection before connection change');
  const previousToken=local.device_token;local.device_token='d'.repeat(64);
  for(const fn of events.get('storage'))fn({device_token:{oldValue:previousToken,newValue:local.device_token}},'local');await settleWorker();
  check(!session.pending_orb_action_v1,'current connection invalidation still removes its pending selection');
  local.device_token=previousToken;
  await publishResearch('Selection before permission removal');permission=false;
  for(const fn of events.get('permission-removed'))fn({origins:['https://example.test/*']});await settleWorker();
  check(!session.pending_orb_action_v1,'current website permission removal still clears the pending selection');
  permission=true;
}
{
  await publishResearch('Expired action before a fresh alarm-time selection');session.pending_orb_action_v1.created_at=Date.now()-400000;
  const held=holdPendingRead();for(const fn of events.get('alarm'))fn({name:'vp3-orb-selection-expiry'});await held.ready;
  const fresh=await publishResearch('Fresh selection while old alarm read is pending');
  held.release();await settleWorker();held.restore();
  check(session.pending_orb_action_v1?.request_id===fresh,'an old expiry alarm cannot remove a newly published selection');
}
{
  const remove=chrome.storage.session.remove;let fail=true;
  chrome.storage.session.remove=async keys=>{
    if(fail&&(Array.isArray(keys)?keys:[keys]).includes('pending_orb_action_v1')){fail=false;throw Error('Fixture storage removal failed');}
    return remove(keys);
  };
  const failed=await call({type:'orb_clear'});chrome.storage.session.remove=remove;
  check(!failed.ok&&failed.error==='Fixture storage removal failed','failed pending storage cleanup is reported without a false receipt');
  const fresh=await publishResearch('Selection after a failed cleanup');
  check((await call({type:'orb_consume'})).value?.request_id===fresh,'a failed mutation does not poison later pending operations');
}
{
  await call({type:'orb_clear'});
  const preferences=structuredClone(local.orb_preferences_v1),open=context.vp3OrbOpenV1;
  local.orb_preferences_v1={enabled:false,sites:[],hidden:[],all:false};delete session.orb_once_v1;
  let operation;
  // Observe the original Promise from the actual registered manual handlers.
  context.vp3OrbOpenV1=(...args)=>{operation=open(...args);return operation;};
  syncOpen=false;
  for(const fn of events.get('menu'))fn({menuItemId:'vp3-page-research',selectionText:'Explicit context menu selection'},{...tab});
  check(syncOpen,'a manual context-menu gesture still opens the panel immediately when the optional orb is disabled');
  await operation;
  check(session.pending_orb_action_v1?.action==='research'&&session.pending_orb_action_v1.capture.selected_text==='Explicit context menu selection',
    'the explicit context-menu handoff retains its activeTab authority without optional orb preferences');
  operation=null;syncOpen=false;
  for(const fn of events.get('command'))fn('vp3-open-agent',{...tab});
  check(syncOpen,'the manual keyboard gesture still opens the protected panel synchronously');
  await operation;
  check(session.pending_orb_action_v1?.action==='chat','the keyboard handoff remains available with the optional orb disabled');
  context.vp3OrbOpenV1=open;
  check(!(await call({type:'orb_action',action:'research',requireOrbGrant:false},{...content,documentId})).ok,
    'a content page cannot opt out of its orb grant by supplying a manual-source flag');
  local.orb_preferences_v1=preferences;await call({type:'orb_clear'});
  const execute=chrome.scripting.executeScript;let revoke=true;
  chrome.scripting.executeScript=async spec=>{
    const result=await execute(spec);
    if(revoke&&spec.func?.toString().includes('selected_text')){revoke=false;local.orb_preferences_v1.enabled=false;}
    return result;
  };
  const revoked=await call({type:'orb_action',action:'research'},{...content,documentId});chrome.scripting.executeScript=execute;
  check(!revoked.ok&&!session.pending_orb_action_v1,'content-orb publication rechecks its site rules after capture');
  local.orb_preferences_v1=preferences;
}
console.log('BROWSER_ORB_WORKER=PASS ('+checks+' checks)');
