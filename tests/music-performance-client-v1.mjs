import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import {randomUUID} from 'node:crypto';

// Shipped controller with explicit DOM/transport boundaries. Real database,
// HTTP, Chat/voice and browser geometry are qualified by their separate suites.
class Node {
  constructor(tag) {this.tag=tag;this.children=[];this.dataset={};this.attributes={};this.events={};this.ownText='';this.className='';this.hidden=false;}
  get textContent(){return this.ownText+this.children.map(child=>child.textContent).join('');}
  set textContent(value){this.ownText=String(value);this.replaceChildren();}
  get isConnected(){return this.tag==='body'||Boolean(this.parentNode?.isConnected);}
  append(...items){for(const item of items){item.remove();item.parentNode=this;this.children.push(item);}}
  remove(){if(this.parentNode){this.parentNode.children=this.parentNode.children.filter(item=>item!==this);this.parentNode=null;}}
  replaceChildren(...items){for(const item of [...this.children])item.remove();this.append(...items);}
  setAttribute(key,value){this.attributes[key]=String(value);}
  removeAttribute(key){delete this.attributes[key];}
  addEventListener(key,callback){(this.events[key]??=[]).push(callback);}
  click(){if(!this.disabled)for(const callback of this.events.click||[])callback({target:this,preventDefault(){}});}
  all(match){return [...(match(this)?[this]:[]),...this.children.flatMap(item=>item.all(match))];}
  matches(selector){return selector==='[hidden]'?this.hidden:selector.startsWith('.')?this.className.split(' ').includes(selector.slice(1)):this.tag===selector;}
  querySelector(selector){return this.all(item=>item!==this&&item.matches(selector))[0]||null;}
  querySelectorAll(selector){return this.all(item=>item!==this&&item.matches(selector));}
  closest(selector){return this.matches(selector)?this:this.parentNode?.closest(selector)||null;}
  getBoundingClientRect(){return {width:300,height:600,top:40,bottom:640};}
  focus(){} scrollIntoView(){}
}
const source=await fs.readFile(new URL('../chat-music-performance-v1.js',import.meta.url),'utf8');
const protocol='vp3_music_performance_v1';
const metrics={playback_requests:12,starts:10,qualified_plays:8,listening_ms:480000,completed_plays:4,
  completion_known_plays:5,completion_percent:80,legacy_sessions:2,legacy_listening_ms:8000,
  emitted_bytes:500000,reserved_bytes:600000,media_requests:10};
const base={protocol,owner_user_id:11,agent_id:7,conversation_id:43,reference:{kind:'snapshot',id:'a'.repeat(32)},result_hash:'b'.repeat(64),
  workspace:{id:330,name:'Canyon <script>Music</script>'},view:'dated',snapshot_at:'2026-11-28T12:00:00Z',
  origin:{conversation_id:43,message_id:9},period:{start_date:'2026-10-01',end_date:'2026-10-07',timezone:'America/Phoenix'},
  selectors:{workspace_id:330,period:'custom',start_date:'2026-10-01',end_date:'2026-10-07',timezone:'America/Phoenix',channel:'all',traffic:'audience',recording_id:'',album_id:0,site_id:''},
  summary:metrics,ranking:{metric:'listening_ms',items:[{recording_id:'fixture',catalog_track_id:1,title:'A saved song',metrics}],pagination:{total:25,offset:0,limit:20,has_more:true}},
  coverage:{notes:['Unknown duration is kept separate.']},availability:{native:'available',provider:'unavailable',legacy:'available'},history:null,
  comparison:{basis:'preceding_equal_calendar_days_v1',status:'limited',period:{start_date:'2026-09-24',end_date:'2026-09-30',timezone:'America/Phoenix'},
    summary:{...metrics,qualified_plays:0,listening_ms:0,completion_percent:null},coverage:{},availability:{native:'available',provider:'unavailable'},
    deltas:{qualified_plays:{current:8,previous:0,absolute:8,relative_percent:null},listening_ms:{current:480000,previous:0,absolute:480000,relative_percent:null},
      completion_percent:{current:80,previous:null,percentage_points:null}},notes:['The connected-site measurement source is unavailable.']},
  source_activity:{pages:{items:[{url:'https://artist.test/music',site_id:'safe-site',provenance:'registered_site_reported_page',metrics},
    {url:'javascript:alert(1)',site_id:null,provenance:'source_context',metrics}],pagination:{has_more:false}},surfaces:{items:[{surface:'agent_chat',metrics}],pagination:{has_more:false}},sites:[]},
  observations:[{kind:'qualified_change',text:'8 qualified listens, compared with 0 in the preceding period.'}],
  recommendation:{kind:'review_coverage',text:'Review the unavailable measurement source.',action:{type:'open_report',label:'Review coverage',url:'/music-workspace.php?workspace=330&music_report=dated'}},
  actions:[{type:'open_report',label:'Open report',url:'/music-workspace.php?workspace=330&music_report=dated'},
    {type:'refresh',label:'Refresh',view:'dated',selectors:null}]};
base.actions[1].selectors=base.selectors;
const json=value=>JSON.parse(JSON.stringify(value));
const proofFor=value=>({reference:value.reference,result_hash:value.result_hash,token:'test-proof-'.repeat(5),expires_at:new Date(Date.now()+60000).toISOString(),generation:'7'});
let checks=0;
const check=(actual,message)=>{assert.ok(actual,message);checks++;};
const equal=(actual,expected,message)=>{assert.deepEqual(actual,expected,message);checks++;};
const storage=new Map();
function world(){
  const body=new Node('body'),thread=new Node('div');thread.id='chatThread';body.append(thread);
  const events={},documentEvents={},requests=[],snapshots=new Map([[base.reference.id,json(base)]]),receipts=new Map();
  let cid=43,readDenied=false,delayRead=null,delayReview=null,delayRefresh=null,loseRefresh=false,writes=0;
  const document={body,hidden:false,createElement:tag=>new Node(tag),createTextNode:content=>{const element=new Node('#text');element.textContent=content;return element;},
    getElementById:key=>key==='chatThread'?thread:null,addEventListener:(key,callback)=>(documentEvents[key]??=[]).push(callback)};
  const config={endpoint:'/api/music-performance-v1.php',csrf:'fixture',userId:11,agentId:7,workingAttentionBinding:'binding'};
  const runtime={conversationId:()=>cid,isReady:()=>true,isRestoring:()=>false,isBusy:()=>false,showChatView:()=>{}};
  const window={VP3_MUSIC_PERFORMANCE_V1_CONFIG:config,STONEFELLOW_CHAT:{userId:11,agentId:7,csrf:'fixture',workingAttentionBinding:'binding'},
    STONEFELLOW_CHAT_CONTINUITY_V87:runtime,VP3ParticipantContinuity:{selectedContext:()=>null},
    addEventListener:(key,callback)=>(events[key]??=[]).push(callback),dispatchEvent:event=>{for(const callback of events[event.type]||[])callback(event);}};
  const response=(data,status=200)=>({ok:status>=200&&status<300,status,json:async()=>json(data)});
  const fetch=async(url,options)=>{
    const input=JSON.parse(options.body);requests.push({url,options,input});
    equal(url.origin,'https://vp3.test','Report API stays on the current origin');
    equal(options.redirect,'error','Report API does not follow a redirect');
    if(input.action==='read'){
      const data=readDenied?response({ok:false,message:'Revoked'},403):response({ok:true,performance:snapshots.get(input.reference.id)});
      if(delayRead){const delayed=delayRead;delayRead=null;await delayed;}return data;
    }
    if(input.action==='review'){
      if(delayReview){const delayed=delayReview;delayReview=null;await delayed;}
      return response({ok:true,reference:input.reference,result_hash:input.result_hash,generation:input.review_generation,reviewed_at:new Date().toISOString(),replayed:false});
    }
    if(input.action==='report'){
      let report=receipts.get(input.request_id);
      if(!report){writes++;report={...json(base),reference:{kind:'snapshot',id:'c'.repeat(32)},result_hash:'d'.repeat(64),snapshot_at:'2026-11-28T13:00:00Z'};
        receipts.set(input.request_id,report);snapshots.set(report.reference.id,report);}
      if(loseRefresh){loseRefresh=false;throw new Error('Response lost after snapshot save');}
      if(delayRefresh){const delayed=delayRefresh;delayRefresh=null;await delayed;}
      return response({ok:true,performance:report,music_performance_review_v1:proofFor(report)});
    }
    throw new Error('Unexpected request');
  };
  const context={window,document,Node,fetch,location:{href:'https://vp3.test/chat.php',origin:'https://vp3.test'},URL,AbortController,
    crypto:{randomUUID},sessionStorage:{getItem:key=>storage.get(key)||null,setItem:(key,value)=>storage.set(key,value),removeItem:key=>storage.delete(key)},
    Date,Intl,Map,Set,WeakMap,JSON,Number,Object,Array,String,Promise,Math,Event:class{constructor(type){this.type=type;}},
    setTimeout:()=>1,clearTimeout:()=>{},innerHeight:900,getComputedStyle:()=>({visibility:'visible'})};
  vm.runInNewContext(source,context,{filename:'chat-music-performance-v1.js'});
  return {body,thread,window,document,requests,runtime:window.VP3_MUSIC_PERFORMANCE_V1,config,
    message(){const element=new Node('article');const content=new Node('div');content.className='message-body';
      const transcript=new Node('div');transcript.className='message-text';transcript.textContent=base.workspace.name+' — Private report summary';content.append(transcript);
      element.append(content);thread.append(element);return element;},
    report(value){snapshots.set(value.reference.id,json(value));},
    deny(value){readDenied=value;},delay(value){delayRead=value;},delayReview(value){delayReview=value;},delayRefresh(value){delayRefresh=value;},lose(){loseRefresh=true;},writes:()=>writes,
    event(type){window.dispatchEvent({type});},visibility(value){document.hidden=value;for(const fn of documentEvents.visibilitychange||[])fn();},setCid(value){cid=value;}};
}
const settle=async()=>{for(let i=0;i<15;i++)await Promise.resolve();};
let app=world();
const first=app.message();
await app.runtime.attach(first,base,{live:false,music_performance_review_v1:proofFor(base)});await settle();
check(first.textContent.includes('Canyon <script>Music</script>'),'Workspace text is retained as text');
check(first.querySelectorAll('script').length===0,'Source labels cannot create scripts');
equal(first.querySelector('.message-text').textContent,'Music Workspace performance report','Private measurements are not duplicated outside the revocable canonical card');
check(first.textContent.includes('Unknown')&&!first.textContent.includes('Infinity'),'Unknown completion and a zero baseline stay honest');
check(first.textContent.includes('first 20 songs'),'Bounded ranking discloses remaining songs');
equal(app.requests.filter(item=>item.input.action==='review').length,0,'History cannot acknowledge a review even if a caller supplied proof');
equal(app.requests.filter(item=>item.input.action==='report').length,0,'Opening a saved report does not aggregate');
check(!first.querySelectorAll('a').some(link=>String(link.href).startsWith('javascript:')),'Unsafe source-page scheme is not linked');
const live=app.message();await app.runtime.attach(live,base,{live:true,music_performance_review_v1:proofFor(base)});await settle();
equal(app.requests.filter(item=>item.input.action==='review').length,1,'Visible live report acknowledges its exact proof once');
check(live.textContent.includes('Last report'),'Successful acknowledgement explains Top of Mind destination');
const invalid=app.message();await app.runtime.attach(invalid,base,{live:true,music_performance_review_v1:{...proofFor(base),result_hash:'e'.repeat(64)}});await settle();
equal(app.requests.filter(item=>item.input.action==='review').length,1,'Proof for different evidence cannot acknowledge this snapshot');
const expired=app.message();await app.runtime.attach(expired,base,{live:true,music_performance_review_v1:{...proofFor(base),expires_at:'2000-01-01T00:00:00Z'}});await settle();
equal(app.requests.filter(item=>item.input.action==='review').length,1,'Expired proof is not renewed by opening a report');
app.lose();live.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
equal(app.writes(),1,'First explicit refresh creates one snapshot');
check(live.textContent.includes('earlier snapshot'),'Uncertain refresh keeps the displayed snapshot age clear');
live.querySelectorAll('button').find(item=>item.textContent==='Retry refresh').click();await settle();
const refreshes=app.requests.filter(item=>item.input.action==='report');
equal(refreshes.length,2,'Uncertain refresh has an explicit retry');
equal(refreshes[0].input.request_id,refreshes[1].input.request_id,'Lost refresh acknowledgement keeps the exact request UUID');
equal(app.writes(),1,'Refreshing after a lost acknowledgement does not create a second snapshot');
equal(refreshes[0].input.selectors,base.selectors,'Refresh retains the exact original date/timezone/source selectors');
app.deny(true);await app.runtime.attach(first,base,{live:false});
check(!first.textContent.includes(base.workspace.name)&&first.textContent.includes('no longer available'),'Revocation removes old report content');
app.deny(false);
let release;app.delay(new Promise(resolve=>{release=resolve;}));const late=app.message();const pending=app.runtime.attach(late,base,{live:false});
await settle();app.window.STONEFELLOW_CHAT.userId=12;release();await pending;
check(!late.textContent.includes(base.workspace.name)&&!late.querySelector('.vp3-music-performance'),'Late response from another account is removed');
app.window.STONEFELLOW_CHAT.userId=11;
const original=app.runtime.requestId('How is my music doing?',0);
check(/^[a-f0-9-]{36}$/.test(original),'Typed turn gets a canonical UUID');
equal(app.runtime.requestId('How is my music doing?',0),original,'Uncertain typed retry retains original Chat 0 identity');
app=world();equal(app.runtime.requestId('How is my music doing?',0),original,'Reload retains frozen original Chat 0 identity');
check(app.runtime.requestId('How is my music doing?',43)!==original,'A new explicit Chat is a distinct request identity');
const current=app.runtime.requestId('How is my music doing?',43);app.runtime.completeRequest(current);
check(app.runtime.requestId('How is my music doing?',43)!==current,'Confirmed completion renews the next intended turn');
app.config.workingAttentionBinding='changed';equal(app.runtime.requestId('How is my music doing?',43),undefined,'Changed authority cannot allocate a report request');
app.config.workingAttentionBinding='binding';
const closed=app.message();await app.runtime.attach(closed,base,{live:false});app.event('stonefellow:chat-context-changing');
check(!closed.querySelector('.vp3-music-performance'),'Changing private Chat clears report cards');
const hidden=app.message();await app.runtime.attach(hidden,base,{live:false});app.visibility(true);
check(!hidden.textContent.includes(base.workspace.name),'Hidden document drops displayed report contents');
app.visibility(false);await settle();check(hidden.textContent.includes(base.workspace.name),'Returning checks authority and reads the exact saved snapshot again');
app=world();
let releaseReview;app.delayReview(new Promise(resolve=>{releaseReview=resolve;}));
const hiddenReview=app.message();await app.runtime.attach(hiddenReview,base,{live:true,music_performance_review_v1:proofFor(base)});await settle();
app.visibility(true);app.visibility(false);await settle();
check(hiddenReview.textContent.includes('Retry update'),'A visibility interruption preserves explicit review retry after access is rechecked');
equal(app.requests.filter(item=>item.input.action==='review').length,1,'Returning to a report does not silently repeat its review');
releaseReview();await settle();
check(hiddenReview.textContent.includes('Retry update'),'Late acknowledgement from the interrupted display cannot replace its current status');
hiddenReview.querySelectorAll('button').find(item=>item.textContent==='Retry update').click();await settle();
const reviews=app.requests.filter(item=>item.input.action==='review');
equal(reviews[0].input,reviews[1].input,'Explicit review retry retains the original exact proof and generation');
check(hiddenReview.textContent.includes('Last report'),'Review retry confirms the exact saved report');
app=world();
const hiddenRefresh=app.message();await app.runtime.attach(hiddenRefresh,base,{live:false});
let releaseRefresh;app.delayRefresh(new Promise(resolve=>{releaseRefresh=resolve;}));
hiddenRefresh.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
app.visibility(true);releaseRefresh();await settle();
check(!hiddenRefresh.textContent.includes(base.workspace.name),'Late refresh cannot repopulate a hidden document');
app.visibility(false);await settle();
check(hiddenRefresh.textContent.includes('Retry refresh'),'Returning after an uncertain refresh restores its explicit retry');
hiddenRefresh.querySelectorAll('button').find(item=>item.textContent==='Retry refresh').click();await settle();
const hiddenRefreshes=app.requests.filter(item=>item.input.action==='report');
equal(hiddenRefreshes[0].input.request_id,hiddenRefreshes[1].input.request_id,'Visibility interruption preserves the frozen refresh request');
equal(app.writes(),1,'Interrupted refresh retry creates no additional snapshot');
app=world();
let releaseOldReview;app.delayReview(new Promise(resolve=>{releaseOldReview=resolve;}));
const replacing=app.message();await app.runtime.attach(replacing,base,{live:true,music_performance_review_v1:proofFor(base)});await settle();
replacing.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
releaseOldReview();await settle();
check(replacing.textContent.includes('Last report')&&!replacing.textContent.includes('Retry update'),'An older review response cannot overwrite the refreshed report acknowledgement');
app=world();
const legacyReport=json(base);legacyReport.selectors.channel='legacy';legacyReport.selectors.traffic='all';
legacyReport.availability={native:'available',provider:'available',legacy:'available'};
legacyReport.comparison.availability=legacyReport.availability;legacyReport.observations=[];legacyReport.recommendation=null;
app.report(legacyReport);const legacy=app.message();await app.runtime.attach(legacy,legacyReport,{live:false});
check(legacy.textContent.includes('Not comparable')&&!legacy.textContent.includes('no percentage baseline'),'Legacy-only comparison does not present measured zeros or a percentage baseline');
check(legacy.textContent.includes('Measured ranking is unavailable')&&legacy.textContent.includes('legacy sessions'),'Legacy-only report separates unavailable measurements from retained historical evidence');
app=world();const sourceReport=json(base);sourceReport.selectors.site_id='specific-site';sourceReport.observations=[];sourceReport.recommendation=null;
app.report(sourceReport);const noProvider=app.message();await app.runtime.attach(noProvider,sourceReport,{live:false});
check(noProvider.textContent.includes('Measured ranking is unavailable'),'Available native schema cannot substitute for an unavailable selected connected site');
app=world();
check(await app.runtime.open(base),'A report can reopen in a temporary current Chat message');
const reopened=app.thread.children.at(-1);
check(reopened.children[0].className==='message-avatar'&&reopened.children[1].className==='message-body',
  'A reopened report occupies the Chat content column after its avatar, including loading and error states');
app.deny(true);app.visibility(true);app.visibility(false);await settle();
check(reopened.textContent.includes('no longer available')&&!reopened.textContent.includes(base.workspace.name),
  'Revocation clears a reopened report while retaining a readable error in the content column');
reopened.querySelectorAll('button').find(item=>item.textContent==='Close report').click();
check(!reopened.isConnected,'Closing a temporary error removes its complete Chat row');
const chat=await fs.readFile(new URL('../chat.js',import.meta.url),'utf8');
check(chat.includes('music_performance_request_id:window.VP3_MUSIC_PERFORMANCE_V1?.requestId(message,conversationId)'),'Real typed send includes the frozen performance request');
check(chat.includes('rememberConversation();\n    pendingSend=request;'),'Real send persists the original Chat selection before an uncertain request can allocate a server Chat');
equal((chat.match(/context\.music_performance_v1,\{live:false\}/g)||[]).length,2,'Both real history paths open snapshots without live review proof');
check(chat.includes('{live:true,music_performance_review_v1:data.music_performance_review_v1}'),'Completed typed and NDJSON data can carry only their original live proof');
const voice=await fs.readFile(new URL('../chat-voice.js',import.meta.url),'utf8');
check(voice.includes("event?.type==='done'")&&voice.includes('new Response(JSON.stringify(data),{status:200'),'Voice completion forwards the complete data object into the shared renderer');
console.log(`Music performance client: ${checks} checks passed.`);
