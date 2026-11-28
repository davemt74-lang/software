import fs from 'node:fs/promises';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
import {Document,Element} from './fixtures/profile-attention-pa4b.mjs';

Element.prototype.append=function(...nodes){for(const node of nodes){node.remove();node.parentElement=this;this.children.push(node);}};
const source=await fs.readFile(new URL('../chat-music-catalog-check-v1.js',import.meta.url),'utf8');
const clone=value=>JSON.parse(JSON.stringify(value)),tick=async()=>{for(let i=0;i<12;i++)await new Promise(resolve=>setImmediate(resolve));};
let checks=0;
const ok=(value,message)=>{assert.ok(value,message);checks++;},eq=(actual,expected,message)=>{assert.deepEqual(actual&&typeof actual==='object'?clone(actual):actual,expected,message);checks++;};
const id=n=>'11111111-2222-4333-8444-'+String(n).padStart(12,'0');
function check(n=1,workspace=10){
  const item={protocol:'vp3_music_catalog_check_v1',owner_user_id:11,agent_id:7,conversation_id:42,reference:{kind:'check',id:String(n).padStart(32,'0')},result_hash:String(n).padStart(64,'0'),origin:{conversation_id:57,message_id:100},workspace:{id:workspace,name:workspace===10?'Night <script> Studio':'Other authorized studio'},checked_at:'2026-11-28T12:00:00Z',revalidated_at:'2026-11-28T12:30:00Z',filters:{state:'active',review:'credits',query:'',album_id:0,work_id:'',party_id:''},coverage:{candidate_limit:1000,checked_candidates:1000,window:{after_catalog_id:0,first_catalog_id:1,last_catalog_id:1000},eligible_catalog_total:1200,matching_total:null,scan_complete:false,unavailable_candidates:0,duplicate_check:'workspace'},items:[],stale:false,stale_count:0,revalidation:{full_catalog_scan:false,duplicate_check:'not_rechecked'}};
  for(let i=1;i<=5;i++)item.items.push({catalog_track_id:i,recording_id:id(i),work_id:id(90),title:'Song '+i,album_title:null,version_label:'Studio',archived:false,published:false,state:'current',findings:[{code:'writers_pro_not_entered',category:'credits',message:'PRO / collecting society not entered (optional).',actions:[]}],actions:[{type:'open_song',label:'Open song details',url:'/music-library.php?workspace='+workspace+'&tab=tracks&edit='+i+'#editor',target:{kind:'catalog',id:i}},{type:'repair_audio',label:'Repair listening audio',url:'/music-file-repair.php?workspace='+workspace+'&kind=catalog&id='+i,target:{kind:'catalog',id:i}}]});
  item.actions={open_review:{label:'Open review',url:'/music-catalog-review.php?workspace='+workspace+'&review=credits'},refresh:{action:'check',workspace_id:workspace,filters:clone(item.filters)}};return item;
}
const marker=value=>Object.fromEntries(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash'].map(key=>[key,clone(value[key])]));
function fixture(){
  const document=new Document();document.body.innerHTML='<section id="chatThread"></section><div id="recent"></div>';
  const thread=document.getElementById('chatThread'),host=document.getElementById('recent'),events=new Map(),requests=[],receipts=new Map(),ledger=new Map();
  const first=check();ledger.set(first.reference.id,first);let cid=42,participant=null,ready=true,restoring=false,sequence=1,fail=0,loss=false,delay='',release=null,mutate=null;
  const cfg={endpoint:'/api/music-catalog-check-v1.php',ownerKey:'11',agentId:7,csrfToken:'fixture',workingAttentionBinding:'binding'};
  const emit=(type,detail)=>{for(const fn of events.get(type)||[])fn({type,detail});};
  const window={VP3_MUSIC_CATALOG_CHECK_V1:cfg,STONEFELLOW_CHAT:{userId:11,agentId:7,csrf:'fixture',workingAttentionBinding:'binding'},STONEFELLOW_CHAT_CONTINUITY:{agentId:()=>7,conversationId:()=>cid,isReady:()=>ready,isRestoring:()=>restoring},VP3ParticipantContinuity:{selectedContext:()=>participant},addEventListener:(type,fn)=>{if(!events.has(type))events.set(type,[]);events.get(type).push(fn);},dispatchEvent:event=>emit(event.type,event.detail)};
  const response=(value,status=200)=>({ok:status>=200&&status<300,status,json:async()=>clone(value)});
  const fetch=async(url,options)=>{
    const input=JSON.parse(options.body);requests.push({url:String(url),body:options.body,input,options});
    if(delay===input.action){delay='';await new Promise(resolve=>{release=resolve;});}
    if(fail){const status=fail;fail=0;return response({ok:false},status);}
    let value;
    if(input.action==='read'){value=ledger.get(input.reference.id);if(!value)return response({ok:false},404);value=clone(value);value.conversation_id=input.conversation_id;}
    else if(input.action==='check'){
      let receipt=receipts.get(input.request_id);if(!receipt){value=check(++sequence,input.workspace_id);value.filters=clone(input.filters);value.checked_at='2026-11-28T13:00:00Z';value.actions.refresh.filters=clone(input.filters);receipt={body:options.body,value};receipts.set(input.request_id,receipt);ledger.set(value.reference.id,value);}
      if(receipt.body!==options.body)return response({ok:false},409);value=clone(receipt.value);if(loss){loss=false;throw new TypeError('Lost after retained check persisted');}
    }else throw new Error('Unexpected mutation '+input.action);
    if(mutate){const fn=mutate;mutate=null;fn(value);}
    return response({ok:true,check:value,...(input.action==='check'?{replayed:true}:{})});
  };
  vm.runInNewContext(source,{window,document,location:new URL('https://app.test/chat.php'),URL,Intl,Date,crypto:webcrypto,AbortController,setTimeout,clearTimeout,fetch,CustomEvent:class{constructor(type,init={}){this.type=type;this.detail=init.detail;}}});
  const message=()=>{const item=document.createElement('article');item.className='message assistant';item.innerHTML='<div class="message-body"><div class="message-text">Old private rights details must disappear.</div></div>';thread.append(item);return item;};
  return {api:window.VP3MusicCatalogCheckV1,document,thread,host,window,cfg,first,requests,receipts,ledger,emit,message,setCid:value=>{cid=value;},participant:value=>{participant=value;},ready:value=>{ready=value;},restoring:value=>{restoring=value;},fail:status=>{fail=status;},loss:()=>{loss=true;},delay:action=>{delay=action;},release:()=>release?.(),mutate:fn=>{mutate=fn;}};
}
const card=host=>host.querySelector('[data-music-catalog-check]'),control=(host,name)=>host.querySelector('[data-catalog-check-'+name+']');
async function click(host,name){const element=control(host,name);ok(element,'Control '+name+' exists');await element.click();await tick();}
async function mount(f,value){f.ledger.set(value.reference.id,value);const message=f.message();f.api.attachMessage(message,marker(value));await tick();return message;}
{
  const f=fixture(),message=f.message();eq(f.requests.length,0,'Loading controller alone does not scan or read');ok(f.api.attachMessage(message,marker(f.first)),'Valid marker attaches');await tick();eq(f.requests.map(item=>item.input.action),['read'],'History/live attachment only reads retained rows');ok(!message.textContent.includes('Old private rights'),'Containing stale answer text removed');ok(message.textContent.includes('Night <script> Studio'),'Labels are literal text');ok(!message.querySelector('script'),'No label markup is inserted');eq(card(message).querySelectorAll('[data-catalog-check-row]').length,3,'Card initially shows three rows');await click(message,'more');eq(card(message).querySelectorAll('[data-catalog-check-row]').length,5,'Explicit expansion shows all retained rows');ok(message.textContent.includes('Duplicate checks and catalog-wide matching update only'),'Coverage explains bounded revalidation');ok(message.textContent.includes('earlier private Chat'),'Original/current Chat distinction is visible');ok(control(message,'open-review').href.includes('workspace=10&review=credits'),'Open review preserves exact filter');ok(message.querySelectorAll('a').some(item=>item.href==='https://app.test/music-file-repair.php?workspace=10&kind=catalog&id=1'),'Chat accepts the same canonical audio repair URL');
  f.loss();await click(message,'refresh');eq(f.receipts.size,1,'Explicit Refresh creates one retained check');ok(control(message,'retry'),'Uncertain check offers Retry');const first=f.requests.find(item=>item.input.action==='check');await click(message,'retry');eq(f.receipts.size,1,'Lost response retry keeps one check');eq(f.requests.filter(item=>item.input.action==='check')[1].body,first.body,'Retry keeps exact UUID and payload');ok(!control(message,'retry'),'Confirmed retry clears retry state');await click(message,'refresh');eq(f.receipts.size,2,'A later deliberate Refresh uses a new request identity');ok(f.requests.every(item=>['read','check'].includes(item.input.action)),'No acknowledgment, preview, apply or playback request exists');
}
{
  const f=fixture(),message=f.message();f.first.items[0]={catalog_track_id:1,title:'SHOULD NOT DISPLAY OLD TITLE',state:'stale',findings:[],actions:[]};f.first.stale=true;f.first.stale_count=1;
  f.api.attachMessage(message,marker(f.first));await tick();ok(message.textContent.includes('Catalog song #1'),'Changed row exposes generic exact identity');ok(!message.textContent.includes('SHOULD NOT DISPLAY'),'Changed row cannot revive old title');const row=message.querySelector('[data-catalog-check-row="1"]');eq(row.querySelectorAll('a').length,0,'Changed row has no old actions');ok(row.textContent.includes('changed since'),'Changed row asks for a fresh check');
}
for(const mutate of [value=>{value.owner_user_id=99;},value=>{value.agent_id=99;},value=>{value.conversation_id=99;},value=>{value.reference.id='bad';},value=>{value.workspace.id=99;},value=>{value.actions.open_review.url+='&workspace=10';},value=>{value.actions.open_review.url='https://evil.test/music-catalog-review.php?workspace=10&review=credits';},value=>{value.actions.refresh.filters.review='audio';},value=>{value.revalidation.full_catalog_scan=true;},value=>{value.revalidation.duplicate_check='workspace';},value=>{value.items[0].findings[0].category='duplicates';},value=>{value.items[0].actions[0].target.id=999;},value=>{value.items[0].actions[0].url='/music-library.php?workspace=99&tab=tracks&edit=1#editor';},value=>{value.items[0].state='stale';},value=>{value.items[0].actions[1].url+='#replace-audio';},value=>{value.items.push(...Array.from({length:25},()=>clone(value.items[0])));}]){
  const f=fixture(),message=f.message();f.mutate(mutate);f.api.attachMessage(message,marker(f.first));await tick();ok(!message.textContent.includes('Night <script> Studio'),'Invalid projection clears private labels');ok(!control(message,'open-review'),'Invalid projection has no navigation action');eq(f.requests.filter(item=>item.input.action==='check').length,0,'Invalid read never starts a replacement scan');
}
for(const status of [401,403,404,419]){
  const f=fixture(),message=f.message();f.api.attachMessage(message,marker(f.first));await tick();f.fail(status);await click(message,'refresh');ok(!message.textContent.includes('Night <script> Studio'),'Denied Refresh removes private workspace');ok(!control(message,'open-review'),'Denied Refresh removes source action');ok(!control(message,'retry'),'Authority loss is not an automatic retry');ok(!message.textContent.includes('Old private rights'),'Denied containing answer stays redacted');
}
for(const change of [f=>{f.setCid(99);},f=>{f.cfg.ownerKey='12';},f=>{f.cfg.csrfToken='other';},f=>{f.window.STONEFELLOW_CHAT.workingAttentionBinding='other';},f=>{f.participant({kind:'room'});},f=>{f.ready(false);},f=>{f.restoring(true);}]){
  const f=fixture(),message=f.message();f.delay('read');f.api.attachMessage(message,marker(f.first));await tick();change(f);f.release();await tick();ok(!card(message),'Delayed response cannot attach after context changes');ok(!message.textContent.includes('Night <script> Studio'),'Context race exposes no private workspace label');
}
{
  const f=fixture(),message=f.message();f.api.attachMessage(message,marker(f.first));await tick();f.emit('pagehide');ok(!card(message),'Pagehide removes private card');ok(message._vp3MusicCatalogCheckV1,'Only opaque marker remains for restoration');f.emit('pageshow');await tick();eq(f.requests.map(item=>item.input.action),['read','read'],'BFCache restore reauthorizes retained rows without scanning');ok(card(message),'Authorized card is restored');
}
{
  const f=fixture();ok(f.api.attachRecentCheck(f.host,f.first),'Current ToM projection attaches');eq(f.requests.length,0,'ToM projection renders without an extra read or scan');const original=card(f.host);f.api.attachRecentCheck(f.host,clone(f.first));ok(card(f.host)===original,'Repeated poll preserves the same card element');await click(f.host,'refresh');eq(f.receipts.size,1,'ToM Refresh explicitly scans once');const latest=[...f.receipts.values()][0].value;f.api.attachRecentCheck(f.host,f.first);ok(card(f.host).textContent.includes('1:00'),'Old poll cannot replace explicitly refreshed check');f.api.attachRecentCheck(f.host,latest,{afterRefresh:marker(latest)});eq(f.requests.filter(item=>item.input.action==='check').length,1,'Current poll requires no acknowledgment');
  f.fail(403);await click(f.host,'refresh');ok(!f.host.textContent.includes('Night <script> Studio'),'ToM denial clears private labels');f.api.attachRecentCheck(f.host,latest);ok(!f.host.textContent.includes('Night <script> Studio'),'Old same-reference poll cannot resurrect denied facts');f.api.clearRecentCheck();ok(!card(f.host),'Closing ToM removes the component');
}
for(const source of ['chat','top-of-mind']){
  const f=fixture(),first=await mount(f,f.first),second=await mount(f,check(10)),other=await mount(f,check(20,20));
  f.api.attachRecentCheck(f.host,f.first);const otherCard=card(other);
  f.delay('check');await click(second,'refresh');f.fail(403);await click(source==='chat'?first:f.host,'refresh');
  for(const host of [first,second,f.host]){
    ok(!host.textContent.includes('Night <script> Studio'),'A workspace403 removes every matching '+source+'-initiated panel');
    ok(!control(host,'open-review')&&!control(host,'refresh')&&!control(host,'retry'),'A matching panel cannot reuse old actions or pending work');
    ok(host.textContent.includes('Workspace access changed. Reopen this check'),'Revocation uses neutral workspace wording rather than blaming each saved origin');
  }
  ok(other.textContent.includes('Other authorized studio')&&card(other)===otherCard,'An unrelated workspace keeps its visible current card');
  f.api.attachRecentCheck(f.host,check(30));ok(!f.host.textContent.includes('Night <script> Studio'),'A delayed ToM projection with another reference cannot restore a denied workspace');
  f.release();await tick();ok(!second.textContent.includes('Night <script> Studio'),'A response from an aborted matching Refresh cannot restore revoked facts');
  ok(other.textContent.includes('Other authorized studio'),'A delayed matching response does not clear an unrelated workspace');
}
for(const status of [404,409]){
  const f=fixture(),first=await mount(f,f.first),second=await mount(f,check(10));f.api.attachRecentCheck(f.host,check(20));
  f.fail(status);await click(first,'refresh');ok(!first.textContent.includes('Night <script> Studio'),'A snapshot-specific error clears its requesting panel');
  ok(second.textContent.includes('Night <script> Studio')&&f.host.textContent.includes('Night <script> Studio'),'A snapshot-specific '+status+' does not revoke other saved origins in that workspace');
}
{
  const f=fixture(),first=await mount(f,f.first),late=f.message(),lateValue=check(10);f.ledger.set(lateValue.reference.id,lateValue);
  f.delay('read');f.api.attachMessage(late,marker(lateValue));await tick();f.fail(403);await click(first,'refresh');
  const renewed=await mount(f,check(20));ok(renewed.textContent.includes('Night <script> Studio'),'A new explicit current read can reauthorize restored workspace access');
  f.release();await tick();ok(!late.textContent.includes('Night <script> Studio'),'An opaque read started before revocation stays fenced even after a newer authorized read');
  ok(late.textContent.includes('Workspace access changed'),'The delayed old read leaves neutral access-change guidance');
  ok(renewed.textContent.includes('Night <script> Studio'),'The rejected old response does not erase a newer verified read');
}
console.log('MUSIC_CATALOG_CHECK_CLIENT=PASS ('+checks+' checks; shipped controller, controlled transport; no browser claim)');
