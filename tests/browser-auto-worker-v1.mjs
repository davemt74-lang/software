import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import crypto from 'node:crypto';
const dir='browser-companion/';
const id='hfolffhjjhgjmomfkeefhndkgehombbk';
const events=new Map();const event=name=>({addListener:fn=>{const a=events.get(name)||[];a.push(fn);events.set(name,a);},removeListener:fn=>events.set(name,(events.get(name)||[]).filter(x=>x!==fn))});
const local={device_token:'a'.repeat(64),base_url:'https://vp3.me',orb_preferences_v1:{enabled:true,sites:['https://example.test'],hidden:[],all:false}},session={};
const area=data=>({get:async keys=>Object.fromEntries((Array.isArray(keys)?keys:typeof keys==='string'?[keys]:Object.keys(data)).filter(k=>Object.hasOwn(data,k)).map(k=>[k,data[k]])),set:async values=>Object.assign(data,structuredClone(values)),remove:async keys=>{for(const k of Array.isArray(keys)?keys:[keys])delete data[k];}});
let annotationAllowed=true,focused=true,pageText='A useful camera workshop with equipment, dates and enough visible text for this automatic reading.',nativeCalls=[],holdPrepare=null,failAnalyze=false;let tab={id:1,windowId:7,active:true,url:'https://example.test/article'},documentId='document-a',permission=true,reloadDuringCapture=false,opens=0,syncOpen=false,fetches=0,registered=[],injections=[];
const menus=[];
const chrome={runtime:{id,getURL:p=>'chrome-extension://'+id+'/'+p,onMessage:event('message'),onInstalled:event('installed'),onStartup:event('startup'),sendMessage:async()=>({ok:true})},storage:{local:area(local),session:area(session),onChanged:event('storage')},
 tabs:{get:async()=>({...tab}),query:async()=>[{...tab}],sendMessage:async()=>{},create:async()=>({id:2}),update:async()=>({}),onActivated:event('activated'),onUpdated:event('updated'),onRemoved:event('removed'),onCreated:event('created')},windows:{get:async()=>({focused}),onFocusChanged:event('focused')},
 permissions:{contains:async()=>permission,getAll:async()=>({origins:permission?['https://vp3.me/*','https://example.test/*']:[]}),onAdded:event('permission-added'),onRemoved:event('permission-removed')},
 scripting:{getRegisteredContentScripts:async()=>registered,unregisterContentScripts:async()=>{registered=[];},registerContentScripts:async rows=>{registered=rows;},executeScript:async spec=>{injections.push(spec);if(spec.files)return [{documentId}];const text=spec.func.toString();if(text.includes('createTreeWalker'))return [{result:{text:pageText,truncated:false,url:tab.url,title:'Camera workshop',visible:true,ready:true},documentId}];if(text.includes('selected_text')){if(reloadDuringCapture){documentId='document-reloaded';reloadDuringCapture=false;}return [{result:{selected_text:'Selected workshop excerpt',canonical_url:tab.url,page_text_sha256:'b'.repeat(64),metadata:{}},documentId}];}return [{result:{url:tab.url},documentId}];}},
 sidePanel:{open:()=>{opens++;syncOpen=true;return Promise.resolve();},setPanelBehavior:async()=>{}},contextMenus:{create:item=>menus.push(item),removeAll:fn=>fn(),onClicked:event('menu')},notifications:{create:async()=>{},clear:async()=>{},onClicked:event('notification'),onButtonClicked:event('notification-button'),onClosed:event('notification-close')},alarms:{get:async()=>null,create:async()=>{},clear:async()=>{},onAlarm:event('alarm')},identity:{onSignInChanged:event('sign-in')},downloads:{onCreated:event('download')},commands:{onCommand:event('command')},action:{setBadgeText:async()=>{}}};
const context=vm.createContext({chrome,crypto:crypto.webcrypto,TextEncoder,TextDecoder,URL,URLSearchParams,Headers,AbortController,Blob,structuredClone,console,setTimeout,clearTimeout,setInterval,clearInterval,btoa:s=>Buffer.from(s,'binary').toString('base64'),atob:s=>Buffer.from(s,'base64').toString('binary'),fetch:async(url,opt)=>{fetches++;const p=JSON.parse(opt.body||'{}');nativeCalls.push(p);const grant={id:'b'.repeat(32),generation:'c'.repeat(32),site:'https://example.test',agent_id:7,conversation_id:11,enabled:true,daily_limit:3,used_reads:0,remaining:3,interval_seconds:120,next_allowed_epoch:0,reset_epoch:Math.floor(Date.now()/1000)+86400};let value={};if(p.action==='auto_enable')value=grant;if(p.action==='auto_list')value={annotation:{allowed:annotationAllowed},grants:[{...grant,used_reads:1,remaining:2}]};if(p.action==='auto_prepare'){if(holdPrepare){const fn=holdPrepare;holdPrepare=null;await fn();}value={id:'d'.repeat(32),state:'prepared'};}if(p.action==='auto_analyze'){if(failAnalyze)throw new TypeError('lost paid response');value={id:p.id,state:'ready'};}if(p.action==='status')value={id:p.id,state:'ready'};return new Response(JSON.stringify({ok:true,...value}),{headers:{'Content-Type':'application/json'}});}});
context.importScripts=(...files)=>{for(const name of files)vm.runInContext(fs.readFileSync(dir+name,'utf8'),context,{filename:name});};
vm.runInContext(fs.readFileSync(dir+'background.js','utf8'),context,{filename:'background.js'});
await new Promise(r=>setTimeout(r,10));
const listener=events.get('message')[0],content={id,tab:{...tab},frameId:0,documentId:'document-a',url:tab.url},internal={id,url:chrome.runtime.getURL('sidepanel.html')};

let checks=0;function check(v,m){assert.ok(v,m);checks++;console.log('PASS '+m);}
function call(message,sender=internal){return new Promise(resolve=>listener(message,sender,resolve));}
const tick=()=>vm.runInContext('vp3AutoTickV1()',context);
const settle=()=>vm.runInContext('if(vp3AutoCandidateV1)vp3AutoCandidateV1.at-=4000',context);
const enable=()=>call({type:'auto_enable',payload:{site:'https://example.test',agent_id:7,conversation_id:11,request_id:'e'.repeat(32),daily_limit:3,interval_seconds:120,confirmed:true}});
const arm=()=>call({type:'auto_arm',payload:{id:'b'.repeat(32),generation:'c'.repeat(32),agent_id:7,conversation_id:11}});
await tick();check(nativeCalls.length===0,'Automatic reading is off for an ordinary allowed orb website');
for(const type of ['auto_status','auto_enable','auto_arm','auto_pause','auto_consume'])check(!(await call({type},content)).ok,'A public webpage cannot invoke private '+type);
check(nativeCalls.length===0,'Rejected public automatic commands make no native request');
check((await enable()).ok,'Explicit protected permission binds the selected website and Chat');
await tick();check(nativeCalls.every(x=>x.action!=='auto_prepare'),'Enabling alone cannot read until native Chat adoption is acknowledged');
check(!(await call({type:'auto_arm',payload:{id:'b'.repeat(32),generation:'c'.repeat(32),agent_id:8,conversation_id:11}})).ok,'Another Agent cannot arm the approved website');
check((await arm()).ok,'Exact native Agent Chat adoption arms automatic reading');
focused=false;await tick();check(!nativeCalls.some(x=>x.action==='auto_prepare'),'Unfocused Chrome never captures or analyzes an automatic page');focused=true;
await tick();check(!nativeCalls.some(x=>x.action==='auto_prepare'),'An active page must settle before analysis');
settle();await tick();check(nativeCalls.filter(x=>x.action==='auto_analyze').length===1,'A settled focused approved page dispatches exactly one automatic analysis');
const analyze=nativeCalls.find(x=>x.action==='auto_analyze');check(analyze.agent_id===7&&analyze.conversation_id===11&&analyze.grant_id==='b'.repeat(32),'The physical automatic request retains its explicit Agent Chat and grant');
await tick();check(nativeCalls.filter(x=>x.action==='auto_analyze').length===1,'An unchanged page reuses its saved reading without a second paid call');
check(local.automatic_reading_v1.grants[0].remaining===2,'Protected usage reflects the native dispatch budget');
const durable=JSON.stringify(local.automatic_reading_v1);check(!durable.includes(pageText)&&!durable.includes('/article')&&!durable.includes(local.device_token),'Local automatic metadata contains no copied page text, full browsing URL or token');
check(!JSON.stringify((await call({type:'orb_auto_dirty'},content)).value).includes('grant'),'Public change hints disclose no private native identifiers');
const review=await call({type:'orb_action',action:'auto_review'},content);check(review.ok&&!JSON.stringify(review).includes('dddd'),'The public suggestion badge opens only a protected review');
check((await call({type:'auto_consume'})).value.id==='d'.repeat(32),'The private panel alone can consume the saved result identity');
pageText+=' Changed content.';await vm.runInContext('vp3AutoChangedV1()',context);await tick();settle();
holdPrepare=async()=>{tab.url='https://example.test/new-page';};await tick();
check(nativeCalls.some(x=>x.action==='auto_cancel')&&nativeCalls.filter(x=>x.action==='auto_analyze').length===1,'Navigation while preparing cancels the never-dispatched receipt before inference');
tab.url='https://example.test/article';await vm.runInContext('vp3AutoChangedV1()',context);await tick();settle();failAnalyze=true;await tick();failAnalyze=false;
check(nativeCalls.filter(x=>x.action==='auto_analyze').length===2&&nativeCalls.some(x=>x.action==='status'),'A lost paid reply recovers the existing native receipt rather than reissuing inference');
await tick();check(nativeCalls.filter(x=>x.action==='auto_analyze').length===2,'A recovered lost reply remains cached on subsequent page scans');
await call({type:'auto_pause',site:'https://example.test'});pageText+=' A different page.';await tick();settle();await tick();check(nativeCalls.filter(x=>x.action==='auto_analyze').length===2&&!local.automatic_reading_v1.grants[0].armed,'Pausing immediately withdraws local authority and prevents later analysis');
check(nativeCalls.some(x=>x.action==='auto_pause'),'Pausing also revokes the server grant generation');
await enable();await arm();permission=false;await tick();check(nativeCalls.filter(x=>x.action==='auto_analyze').length===2,'Revoked optional host permission stops automatic page reads');permission=true;
annotationAllowed=false;const beforeExtraction=injections.length;await tick();check(injections.length===beforeExtraction&&!local.automatic_reading_v1.grants[0].armed,'Current Annotation denial disarms the website before reading its document');annotationAllowed=true;await tick();check(injections.length===beforeExtraction,'Restoring package access does not silently resume old website reading');await enable();await arm();
local.device_token='f'.repeat(64);await tick();check(nativeCalls.filter(x=>x.action==='auto_analyze').length===2,'A different account or connection cannot reuse saved website consent');
vm.runInContext('clearTimeout(vp3AutoTimerV1)',context);console.log('BROWSER_AUTO_WORKER=PASS ('+checks+' checks)');
