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
 scripting:{getRegisteredContentScripts:async()=>registered,unregisterContentScripts:async()=>{registered=[];},registerContentScripts:async rows=>{registered=rows;},executeScript:async spec=>{injections.push(spec);if(spec.files)return [{documentId}];const text=spec.func.toString();if(text.includes('createTreeWalker'))return [{result:'Visible article, no input fields',documentId}];if(text.includes('selected_text')){if(reloadDuringCapture){documentId='document-reloaded';reloadDuringCapture=false;}return [{result:{selected_text:'Selected workshop excerpt',canonical_url:tab.url,page_text_sha256:'b'.repeat(64),metadata:{}},documentId}];}return [{result:{url:tab.url},documentId}];}},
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
await call({type:'orb_action',action:'read_page'},content);check(session.pending_orb_action_v1.action==='explain'&&session.pending_orb_action_v1.capture.selected_text==='Selected workshop excerpt','explicit page reading uses the shared Explain review');
await call({type:'orb_hide',scope:'site'},content);check(local.orb_preferences_v1.hidden.includes('https://example.test'),'hide-site settings survive as site rules without storing the page URL');
check(!(await call({type:'orb_boot'},content)).ok,'a hidden website cannot immediately bootstrap another orb');
await call({type:'orb_configure',preferences:{site:'https://example.test'}});check(!local.orb_preferences_v1.hidden.includes('https://example.test'),'explicit site re-enabling removes its hide rule');
const onlyText=JSON.stringify(local);check(!onlyText.includes('Selected date')&&!onlyText.includes('/article'),'durable preferences contain neither the selection nor its full browsing URL');
session.pending_orb_action_v1={created_at:Date.now()-400000};for(const fn of events.get('alarm'))await fn({name:'vp3-orb-selection-expiry'});await new Promise(r=>setTimeout(r,5));check(!session.pending_orb_action_v1,'an MV3 alarm clears an expired transient selection');
check((await call({type:'orb_preferences'},internal)).ok,'the protected settings page retains access to its own site controls');
console.log('BROWSER_ORB_WORKER=PASS ('+checks+' checks)');
