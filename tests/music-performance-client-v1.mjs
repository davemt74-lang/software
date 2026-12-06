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
    querySelectorAll:selector=>body.querySelectorAll(selector),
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
      const data=readDenied?response({ok:false,message:'Revoked'},readDenied):response({ok:true,performance:snapshots.get(input.reference.id)});
      if(delayRead){const delayed=delayRead;delayRead=null;await delayed;}return data;
    }
    if(input.action==='review'){
      if(readDenied)return response({ok:false,message:'Revoked'},readDenied);
      if(delayReview){const delayed=delayReview;delayReview=null;await delayed;}
      return response({ok:true,reference:input.reference,result_hash:input.result_hash,generation:input.review_generation,reviewed_at:new Date().toISOString(),replayed:false});
    }
    if(input.action==='report'){
      if(readDenied)return response({ok:false,message:'Revoked'},readDenied);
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
    Date,Intl,Map,Set,WeakMap,JSON,Number,Object,Array,String,Promise,Math,Event:class{constructor(type){this.type=type;}},CustomEvent:class{constructor(type,init={}){this.type=type;this.detail=init.detail;}},
    setTimeout:()=>1,clearTimeout:()=>{},innerHeight:900,getComputedStyle:()=>({visibility:'visible'})};
  vm.runInNewContext(source,context,{filename:'chat-music-performance-v1.js'});
  return {body,thread,window,document,requests,runtime:window.VP3_MUSIC_PERFORMANCE_V1,config,context,
    message(){const element=new Node('article');const content=new Node('div');content.className='message-body';
      const transcript=new Node('div');transcript.className='message-text';transcript.textContent=base.workspace.name+' — Private report summary';content.append(transcript);
      element.append(content);thread.append(element);return element;},
    report(value){snapshots.set(value.reference.id,json(value));},
    deny(value){readDenied=value===true?403:value===false?0:value;},delay(value){delayRead=value;},delayReview(value){delayReview=value;},delayRefresh(value){delayRefresh=value;},lose(){loseRefresh=true;},writes:()=>writes,
    event(type){window.dispatchEvent({type});},visibility(value){document.hidden=value;for(const fn of documentEvents.visibilitychange||[])fn();},setCid(value){cid=value;}};
}
const settle=async()=>{for(let i=0;i<15;i++)await Promise.resolve();};
const reportFor=(workspace,letter)=>{
  const report=json(base);report.reference.id=letter.repeat(32);report.result_hash=letter.repeat(64);
  report.workspace={id:workspace,name:workspace===330?base.workspace.name:'Other authorized workspace'};
  report.selectors.workspace_id=workspace;report.actions[1].selectors=report.selectors;
  for(const action of [report.actions[0],report.recommendation.action])action.url='/music-workspace.php?workspace='+workspace+'&music_report=dated';
  return report;
};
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
equal(first.querySelector('.vp3-performance-selection'),null,'An older unfiltered DTO remains valid and has no invented active selectors');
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
check(!first.textContent.includes(base.workspace.name)&&first.textContent.includes('Workspace access changed'),'Revocation removes old report content');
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
const filteredReport=json(base);
filteredReport.selectors={...filteredReport.selectors,recording_id:'11111111-1111-4111-a111-111111111111',album_id:77,site_id:'33333333-3333-4333-a333-333333333333'};
filteredReport.selection_labels={recording:'A selected recording <img src=x onerror=alert(1)>',album:'An album & its exact edition',site:'Artist site / releases'};
filteredReport.summary=Object.fromEntries(Object.keys(metrics).map(key=>[key,key==='completion_percent'?null:0]));
filteredReport.ranking.items=[];filteredReport.comparison=null;filteredReport.source_activity=null;filteredReport.observations=[];filteredReport.recommendation=null;
filteredReport.availability.provider='available';filteredReport.actions[1].selectors=filteredReport.selectors;
app=world();app.report(filteredReport);const filtered=app.message();await app.runtime.attach(filtered,filteredReport,{live:false});
equal(filtered.querySelector('.vp3-music-performance').dataset.performanceState,'ready','A zero-activity selected report remains readable');
equal(filtered.querySelectorAll('dt').map(item=>item.textContent),['Recording','Album','Site'],'Only exact active selector types are listed');
equal(filtered.querySelectorAll('dd').map(item=>item.textContent),Object.values(filteredReport.selection_labels),'Saved canonical labels are visible even with an empty ranked-song list');
equal(filtered.querySelectorAll('img').length,0,'Untrusted recording markup remains literal label text');
equal(filtered.querySelector('.vp3-performance-metrics').querySelectorAll('strong').map(item=>item.textContent),['0','0 s','Unknown','0'],'Selection names do not turn zero activity or unknown completion into invented results');
for(const labels of [undefined,null,{recording:null,album:'',site:'   '}]){
  app=world();const older=json(filteredReport);if(labels===undefined)delete older.selection_labels;else older.selection_labels=labels;
  app.report(older);const message=app.message();await app.runtime.attach(message,older,{live:false});
  equal(message.querySelector('.vp3-music-performance').dataset.performanceState,'ready','Optional absent or empty selection labels preserve DTO compatibility');
  equal(message.querySelectorAll('dd').map(item=>item.textContent),Array(3).fill('Name unavailable in this snapshot'),'An active selector without a saved name is stated honestly');
}
app=world();const unselected=json(base);unselected.selection_labels=filteredReport.selection_labels;app.report(unselected);
const allSongs=app.message();await app.runtime.attach(allSongs,unselected,{live:false});
equal(allSongs.querySelector('.vp3-performance-selection'),null,'Labels supplied for inactive selectors never imply a filtered report');
for(const labels of [{recording:{name:'forged'}},{album:'a'.repeat(191)},{site:'s'.repeat(121)},{recording:'First\nSecond'},['a label']]){
  app=world();const invalid=json(filteredReport);invalid.selection_labels=labels;app.report(invalid);
  const message=app.message();await app.runtime.attach(message,invalid,{live:false});
  equal(message.querySelector('.vp3-music-performance').dataset.performanceState,'error','Malformed optional label metadata cannot render a misleading report');
  equal(message.querySelector('.vp3-performance-selection'),null,'Rejected label metadata leaves no retained source names');
}
app=world();
check(await app.runtime.open(base),'A report can reopen in a temporary current Chat message');
const reopened=app.thread.children.at(-1);
check(reopened.children[0].className==='message-avatar'&&reopened.children[1].className==='message-body',
  'A reopened report occupies the Chat content column after its avatar, including loading and error states');
app.deny(true);app.visibility(true);app.visibility(false);await settle();
check(reopened.textContent.includes('Workspace access changed')&&!reopened.textContent.includes(base.workspace.name),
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
{
  app=world();const first=app.message(),second=app.message(),other=app.message(),secondReport=reportFor(330,'1'),otherReport=reportFor(331,'2');
  app.report(secondReport);app.report(otherReport);
  await app.runtime.attach(first,base,{live:false});await app.runtime.attach(second,secondReport,{live:false});await app.runtime.attach(other,otherReport,{live:false});
  const events=[];app.window.addEventListener('vp3:music-performance-access-changed',event=>events.push(json(event.detail)));
  let releaseOld;app.delayRefresh(new Promise(resolve=>{releaseOld=resolve;}));
  second.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
  app.deny(true);first.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
  for(const message of [first,second]){
    equal(message.querySelector('.vp3-music-performance').dataset.performanceState,'error','A known403 clears every same-workspace card');
    check(!message.textContent.includes(base.workspace.name)&&!message.textContent.includes('8 qualified listens'),'No matching workspace labels or metrics remain');
    equal(message.querySelectorAll('a').length,0,'Known workspace revocation removes old source actions');
    check(message.querySelector('.message-text').textContent.includes('Workspace access changed'),'Each containing answer uses neutral workspace guidance');
  }
  equal(other.querySelector('.vp3-music-performance').dataset.performanceState,'ready','An unrelated authorized workspace remains visible');
  check(other.textContent.includes('Other authorized workspace'),'An unrelated workspace retains its own title');
  equal(events,[{owner_user_id:11,agent_id:7,conversation_id:43,workspace_id:330,generation:1}],'The denial event exposes only its exact scope and generation');
  equal(app.runtime.workspaceAvailable(base),false,'The denied workspace is fenced for other current surfaces');
  equal(app.runtime.workspaceAvailable(otherReport),true,'Other workspace projections remain available');
  releaseOld();await settle();
  check(!second.textContent.includes(base.workspace.name)&&second.querySelectorAll('button').length===0,'An older successful Refresh cannot resurrect a revoked card or its Retry');
}
for(const status of [404,409]){
  app=world();const first=app.message(),second=app.message();await app.runtime.attach(first,base,{live:false});await app.runtime.attach(second,base,{live:false});
  app.deny(status);first.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
  equal(second.querySelector('.vp3-music-performance').dataset.performanceState,'ready','A snapshot-specific'+status+' stays local to its requesting report');
  check(second.textContent.includes(base.workspace.name),'A snapshot-specific error does not revoke other reports in the workspace');
  equal(app.runtime.authorityGeneration(),0,'A snapshot-specific error does not create a workspace denial generation');
}
{
  app=world();const first=app.message(),late=app.message(),renewed=app.message(),lateReport=reportFor(330,'3');app.report(lateReport);
  await app.runtime.attach(first,base,{live:false});const started=app.runtime.authorityGeneration();
  const opaque=Object.fromEntries(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash'].map(key=>[key,lateReport[key]]));
  let releaseOld;app.delay(new Promise(resolve=>{releaseOld=resolve;}));const pending=app.runtime.attach(late,opaque,{live:false});await settle();
  app.deny(true);first.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
  app.deny(false);await app.runtime.attach(renewed,base,{live:false});
  equal(renewed.querySelector('.vp3-music-performance').dataset.performanceState,'ready','A newly requested current read can reauthorize restored access');
  equal(app.runtime.workspaceAvailable(base,started),false,'An old poll generation remains barred after reauthorization');
  equal(app.runtime.workspaceAvailable(base,app.runtime.authorityGeneration()),true,'A current poll may use the freshly authorized workspace');
  releaseOld();await pending;await settle();
  check(!late.textContent.includes(base.workspace.name)&&late.textContent.includes('Workspace access changed'),'An old opaque read cannot revive facts after a newer read succeeds');
  equal(renewed.querySelector('.vp3-music-performance').dataset.performanceState,'ready','Rejecting the old read does not erase the newer authorized card');
}
{
  // Run the complete ToM module with the same real controller generation API.
  // Its old HTTP response is held across denial and later reauthorization.
  app=world();const first=app.message();await app.runtime.attach(first,base,{live:false});
  const host={isConnected:true,innerHTML:'',contains:()=>false,querySelector:()=>null,querySelectorAll:()=>[]};
  app.document.querySelector=()=>null;app.body.classList={contains:()=>false};
  app.window.STONEFELLOW_NOTIFICATION_DRAWER={topOfMindEndpoint:'/api/agent-top-of-mind-v1.php'};
  app.window.setTimeout=()=>1;app.window.clearTimeout=()=>{};
  let heldPoll=null,tomReport=base;const originalFetch=app.context.fetch;
  app.context.MutationObserver=class{observe(){}};
  app.context.fetch=async(url,options)=>{
    if(new URL(url).pathname!=='/api/agent-top-of-mind-v1.php')return originalFetch(url,options);
    const value={ok:true,state:{contract:'vp3.top-of-mind.v1',owner_user_id:11,agent_id:7,conversation_id:43,
      working_attention_binding:'binding',observed_at:new Date().toISOString(),state:'ready',items:[],music_performance_v1:json(tomReport)}};
    const waiting=heldPoll;heldPoll=null;if(waiting)await waiting;
    return {ok:true,status:200,json:async()=>value};
  };
  vm.runInNewContext(await fs.readFile(new URL('../agent-top-of-mind-v1.js',import.meta.url),'utf8'),app.context,{filename:'agent-top-of-mind-v1.js'});
  app.window.VP3TopOfMindFeedV1.mount(host,true);await settle();check(host.innerHTML.includes('Canyon'),'Actual ToM initially renders the current Last report');
  let releasePoll;heldPoll=new Promise(resolve=>{releasePoll=resolve;});app.event('vp3:music-performance-reviewed');await settle();
  app.deny(true);first.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
  check(!host.innerHTML.includes('Canyon')&&!host.innerHTML.includes('8 qualified listens'),'The scoped event immediately removes the mounted matching Last report');
  app.deny(false);const renewed=app.message();await app.runtime.attach(renewed,base,{live:false});
  releasePoll();await settle();check(!host.innerHTML.includes('Canyon'),'Actual ToM rejects its old poll even after a newer report read reauthorizes access');
  app.event('vp3:music-performance-reviewed');await settle();check(host.innerHTML.includes('Canyon'),'A new ToM poll can show current reauthorized evidence');
  tomReport=reportFor(331,'4');app.event('vp3:music-performance-reviewed');await settle();check(host.innerHTML.includes('Other authorized workspace'),'ToM can show a separately authorized workspace');
  app.deny(true);renewed.querySelectorAll('button').find(item=>item.textContent==='Refresh report').click();await settle();
  check(host.innerHTML.includes('Other authorized workspace'),'A330 denial leaves the mounted331 Last report intact');
}
console.log(`Music performance client: ${checks} checks passed.`);
