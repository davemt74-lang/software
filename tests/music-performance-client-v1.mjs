import fs from 'node:fs/promises';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
import {Document,Element} from './fixtures/profile-attention-pa4b.mjs';

// These are DOM boundary primitives, not replacements for the production controller.
Element.prototype.append = function(...nodes) {
  for (const node of nodes) { node.remove(); node.parentElement = this; this.children.push(node); }
};
const source = await fs.readFile(new URL('../chat-music-performance-v1.js', import.meta.url), 'utf8');
const clone = value => JSON.parse(JSON.stringify(value));
let checks = 0;
const equal = (actual, expected, label) => { assert.deepEqual(actual && typeof actual === 'object' ? clone(actual) : actual, expected, label); checks++; };
const check = (value, label) => { assert.ok(value, label); checks++; };
const tick = async () => { for (let i = 0; i < 12; i++) await new Promise(resolve => setImmediate(resolve)); };
const uuid = value => /^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/.test(value);
function metrics(extra = {}) {
  return {playback_requests:5,starts:4,qualified_plays:3,listening_ms:120000,completed_plays:2,
    completion_known_plays:4,completion_percent:50,legacy_sessions:0,legacy_listening_ms:0,
    emitted_bytes:900,reserved_bytes:1000,media_requests:1,...extra};
}
function report(id = 1, view = 'dated') {
  const selectors = view === 'dated'
    ? {workspace_id:10,period:'custom',start_date:'2026-11-01',end_date:'2026-11-28',timezone:'America/New_York',
      channel:'all',traffic:'audience',recording_id:'',album_id:0,site_id:''}
    : {workspace_id:10,channel:'all',traffic:'audience'};
  const params = new URLSearchParams({workspace:'10',performance:view,mp_channel:'all',mp_traffic:'audience'});
  if (view === 'dated') {
    params.set('mp_start_date',selectors.start_date); params.set('mp_end_date',selectors.end_date); params.set('mp_timezone',selectors.timezone);
  }
  const result = {protocol:'vp3_music_performance_v1',owner_user_id:11,agent_id:7,conversation_id:42,
    origin:{conversation_id:57,message_id:100},reference:{kind:'snapshot',id:id.toString(16).padStart(32,'0')},
    result_hash:id.toString(16).padStart(64,'0'),workspace:{id:10,name:'Night & <script> Studio'},view,
    snapshot_at:'2026-11-28T12:00:00+00:00',period:view === 'dated' ? {...selectors,basis:'session_start_cohort_v1'} : null,
    selectors,summary:metrics(),coverage:{notes:['Anonymous sessions are observations, not unique people.'],ongoing_sessions:1},
    availability:{native:'available',provider:'available',legacy:'not_selected'},
    history:view === 'totals' ? {basis:'all_retained_measured_history_v1',complete_lifetime:false,
      first_measured_at:'2026-10-01T00:00:00+00:00',last_measured_at:'2026-11-28T12:00:00+00:00'} : null,
    ranking:{metric:view === 'dated' ? 'listening_ms' : 'qualified_plays',items:[],pagination:{total:25,offset:0,limit:20,has_more:true}},
    actions:[{type:'open_report',label:'Open report',url:'/music-workspace.php?'+params.toString()+(view === 'dated' ? '#musicOverview' : '#musicListeningTotals')},
      {type:'refresh',label:'Refresh',view,selectors:clone(selectors)}]};
  for (let i = 1; i <= 20; i++) result.ranking.items.push({recording_id:'11111111-2222-4333-8444-'+String(i).padStart(12,'0'),
    catalog_track_id:i,title:'Song '+i,album_id:i%2 ? 5 : null,album_title:i%2 ? 'Night album' : null,metrics:metrics()});
  return result;
}
const marker = value => Object.fromEntries(['protocol','owner_user_id','agent_id','conversation_id','reference','result_hash'].map(key => [key,clone(value[key])]));
const proof = value => ({reference:clone(value.reference),result_hash:value.result_hash,token:'a'.repeat(64),
  expires_at:new Date(Date.now()+60000).toISOString(),generation:'9007199254740993123'});
function fixture(view = 'dated') {
  const document = new Document();
  document.body.innerHTML = '<section id="chatThread" data-view="chat"></section><div id="lastReport"></div>';
  const thread = document.getElementById('chatThread');
  const events = new Map(), requests = [], ledger = new Map(), receipts = new Map(), reviews = new Map();
  let cid = 42, participant = null, ready = true, restoring = false, sequence = 1;
  let fail = 0, loss = '', delay = '', release = null, change = null;
  const first = report(1,view); ledger.set(first.reference.id, first);
  const cfg = {endpoint:'/api/music-performance-v1.php',ownerKey:'11',agentId:7,csrfToken:'fixture',workingAttentionBinding:'binding'};
  const emit = (name, detail) => { for (const fn of events.get(name) || []) fn({type:name,detail}); };
  const window = {VP3_MUSIC_PERFORMANCE_V1:cfg,
    STONEFELLOW_CHAT:{userId:11,agentId:7,csrf:'fixture',workingAttentionBinding:'binding'},
    STONEFELLOW_CHAT_CONTINUITY:{agentId:()=>7,conversationId:()=>cid,isReady:()=>ready,isRestoring:()=>restoring},
    VP3ParticipantContinuity:{selectedContext:()=>participant},
    addEventListener:(name,fn)=>{if(!events.has(name))events.set(name,[]);events.get(name).push(fn);},
    dispatchEvent:event=>emit(event.type,event.detail)};
  const response = (data, status = 200) => ({ok:status>=200&&status<300,status,json:async()=>clone(data)});
  const fetch = async (url, options) => {
    const input = JSON.parse(options.body);
    requests.push({url:String(url),input,body:options.body,options});
    if (delay === input.action) { delay = ''; await new Promise(resolve => { release = resolve; }); }
    if (fail) { const status=fail; fail=0; return response({ok:false},status); }
    if (input.action === 'read') {
      const value = ledger.get(input.reference.id);
      if (!value) return response({ok:false},404);
      const data = clone(value); data.conversation_id = input.conversation_id;
      if (change) { const mutate=change;change=null;mutate(data); }
      return response({ok:true,performance:data});
    }
    if (input.action === 'report') {
      let receipt = receipts.get(input.request_id);
      if (!receipt) {
        const value = report(++sequence,input.view);
        value.selectors = clone(input.selectors);
        value.summary.qualified_plays = sequence+10;
        const review = proof(value); review.generation = '9007199254740993'+String(sequence).padStart(3,'0');
        receipt = {value,review,body:options.body}; receipts.set(input.request_id,receipt); ledger.set(value.reference.id,value);
      }
      if (receipt.body !== options.body) return response({ok:false},409);
      if (loss === 'report') { loss='';throw new TypeError('Response lost after report persisted'); }
      return response({ok:true,performance:receipt.value,replayed:true,music_performance_review_v1:receipt.review});
    }
    if (input.action === 'review') {
      const replayed = reviews.has(input.review_token+input.review_generation);
      reviews.set(input.review_token+input.review_generation,input);
      if (loss === 'review') { loss='';throw new TypeError('Acknowledgment lost after review persisted'); }
      return response({ok:true,reference:input.reference,result_hash:input.result_hash,generation:input.review_generation,
        reviewed_at:'2026-11-28T12:00:01+00:00',replayed});
    }
    throw new Error('Unexpected request');
  };
  vm.runInNewContext(source,{window,document,location:new URL('https://app.test/chat.php'),URL,Intl,Date,crypto:webcrypto,
    AbortController,setTimeout,clearTimeout,fetch,CustomEvent:class { constructor(type,init={}) { this.type=type;this.detail=init.detail; } }});
  const api = window.VP3MusicPerformanceV1;
  const message = () => {
    const element = document.createElement('article'); element.className = 'message assistant';
    element.innerHTML = '<div class="message-body"><div class="message-text">Old unverified metric answer: 99999 listeners.</div></div>';
    thread.append(element); return element;
  };
  return {api,document,thread,window,cfg,first,requests,receipts,reviews,ledger,emit,message,
    host:document.getElementById('lastReport'),setCid:value=>{cid=value;},participant:value=>{participant=value;},
    setReady:value=>{ready=value;},setRestoring:value=>{restoring=value;},
    fail:status=>{fail=status;},loss:value=>{loss=value;},delay:action=>{delay=action;},release:()=>release?.(),
    mutate:fn=>{change=fn;},request:action=>requests.filter(item=>item.input.action===action).at(-1)};
}
const card = message => message.querySelector('[data-music-performance]');
const control = (root, name) => root.querySelector('[data-performance-'+name+']');
async function click(root,name) { const element=control(root,name);check(element,'Control exists: '+name);await element.click();await tick();return element; }

{
  const f=fixture(), message=f.message();
  check(f.api,'Controller mounts with canonical config');
  equal(f.requests.length,0,'Mount does not aggregate, read, or acknowledge');
  check(f.api.attachMessage(message,marker(f.first)),'Scoped history marker attaches');
  await tick();
  equal(f.requests.map(item=>item.input.action),['read'],'History reads one exact snapshot without report/review');
  equal(f.request('read').input.reference, f.first.reference,'Read uses opaque exact reference');
  equal(f.request('read').input.result_hash,f.first.result_hash,'Read binds immutable hash');
  equal(f.request('read').options.headers['X-VP3-Working-Attention'],'binding','Current attention binding accompanies request');
  equal(message.querySelector('.message-text').textContent,'Artist workspace performance.','Unvalidated answer figures are removed');
  equal(card(message).querySelectorAll('li').length,3,'Card initially shows three ranked rows');
  equal(control(card(message),'open-report').href,new URL(f.first.actions[0].url,'https://app.test').href,'Exact canonical destination is preserved');
  check(card(message).textContent.includes('America/New_York'),'Timezone is visible');
  check(card(message).textContent.includes('Night & <script> Studio'),'Workspace name is plain DOM text');
  equal(card(message).querySelectorAll('script').length,0,'Untrusted name creates no executable element');
  await click(card(message),'more');
  equal(card(message).querySelectorAll('li').length,20,'All bounded rows can be expanded');
  equal(control(card(message),'more').getAttribute('aria-expanded'),'true','Expansion is announced');
  check(card(message).textContent.includes('first 20 of 25'),'Partial ranking coverage is explicit');
  equal(f.requests.length,1,'Expanding rows performs no extra report');
  await click(card(message),'more');
  equal(card(message).querySelectorAll('li').length,3,'Rows collapse without fetching');
  f.api.clear();
}
{
  const f=fixture(), message=f.message(), live=proof(f.first);
  f.api.attachMessage(message,marker(f.first),{live:true,review:live});await tick();
  equal(f.requests.map(item=>item.input.action),['read','review'],'Live snapshot is read and rendered before one acknowledgment');
  equal(f.request('review').input.review_generation,live.generation,'Large opaque generation stays an exact string');
  equal(f.request('review').input.review_token,live.token,'Transient proof is forwarded exactly');
  f.api.attachMessage(message,marker(f.first),{live:true,review:live});await tick();
  equal(f.requests.length,2,'Same rendered proof is not acknowledged again');
  check(!JSON.stringify(message.dataset).includes(live.token),'Proof is not placed in DOM attributes');
  f.api.clear();
}
for (const variant of ['history','expired','reference','hash','generation','token']) {
  const f=fixture(), message=f.message(), live=proof(f.first);
  if(variant==='expired')live.expires_at='2020-01-01T00:00:00Z';
  if(variant==='reference')live.reference.id='f'.repeat(32);
  if(variant==='hash')live.result_hash='f'.repeat(64);
  if(variant==='generation')live.generation=123;
  if(variant==='token')live.token='unsafe';
  f.api.attachMessage(message,marker(f.first),{live:variant!=='history',review:live});await tick();
  equal(f.requests.map(item=>item.input.action),['read'],'No acknowledgment for '+variant+' proof');
  f.api.clear();
}
{
  const f=fixture(), message=f.message();
  f.api.attachMessage(message,marker(f.first));await tick();
  f.loss('report');
  await click(card(message),'refresh');
  const original=f.request('report');
  check(uuid(original.input.request_id),'Explicit refresh uses a secure UUID');
  equal(original.input.selectors,f.first.selectors,'Refresh retains every exact selector');
  equal(f.receipts.size,1,'Lost response wrote one immutable snapshot');
  equal(f.requests.filter(item=>item.input.action==='report').length,1,'Lost report is not automatically retried');
  equal(card(message).querySelectorAll('[data-performance-metric]').length,0,'An unverified refreshed result clears old metric display');
  await click(card(message),'retry');
  equal(f.request('report').body,original.body,'Retry freezes the entire request body and UUID');
  equal(f.receipts.size,1,'Retry does not create another snapshot');
  equal(f.reviews.size,1,'Retry acknowledges the original still-valid proof');
  check(card(message).textContent.includes('12'),'Canonical refreshed figures are rendered');
  await click(card(message),'refresh');
  check(f.request('report').input.request_id!==original.input.request_id,'A deliberate new Refresh creates a new UUID');
  equal(f.receipts.size,2,'New explicit refresh creates its own snapshot');
  f.api.clear();
}
{
  const f=fixture(), message=f.message();
  f.loss('review');f.api.attachMessage(message,marker(f.first),{live:true,review:proof(f.first)});await tick();
  equal(f.reviews.size,1,'Review can persist before its response is lost');
  check(card(message).querySelector('[data-performance-metric]'),'Valid report remains visible after acknowledgment-only network failure');
  const body=f.request('review').body;
  await click(card(message),'retry');
  equal(f.request('review').body,body,'Acknowledgment retry keeps exact proof/generation');
  equal(f.reviews.size,1,'Lost acknowledgment retry is idempotent');
  equal(control(card(message),'status').textContent,'','Current acknowledged state has no false failure');
  f.api.clear();
}
for (const status of [401,403,404,419]) {
  const f=fixture(), message=f.message();
  f.api.attachMessage(message,marker(f.first));await tick();f.fail(status);
  await click(card(message),'refresh');
  equal(card(message).querySelectorAll('[data-performance-metric]').length,0,'Denial removes old metrics: '+status);
  check(message.querySelector('.message-text').textContent.includes('unavailable'),'Denial clears containing answer text: '+status);
  equal(control(card(message),'open-report'),null,'Denied snapshot has no stale report link: '+status);
  equal(control(card(message),'retry'),null,'Denied report does not offer unsafe request replay: '+status);
  f.api.clear();
}
const invalid = {
  owner:value=>{value.owner_user_id=999;},agent:value=>{value.agent_id=8;},chat:value=>{value.conversation_id=55;},
  reference:value=>{value.reference.id='f'.repeat(32);},hash:value=>{value.result_hash='f'.repeat(64);},
  count:value=>{value.summary.qualified_plays=Number.MAX_SAFE_INTEGER+1;},
  negative:value=>{value.summary.listening_ms=-1;},percent:value=>{value.summary.completion_percent=101;},
  workspace:value=>{value.workspace.id=11;},basis:value=>{value.period.basis='calendar_days';},
  period:value=>{value.period.start_date='2026-10-01';},unknownSelector:value=>{value.selectors.offset=20;},
  rows:value=>{value.ranking.items.push(clone(value.ranking.items[0]));},
  duplicate:value=>{value.ranking.items[1].recording_id=value.ranking.items[0].recording_id;},
  offset:value=>{value.ranking.pagination.offset=20;},
  urlHost:value=>{value.actions[0].url='https://evil.test'+value.actions[0].url;},
  urlDuplicate:value=>{value.actions[0].url=value.actions[0].url.replace('#','&workspace=10#');},
  urlScope:value=>{value.actions[0].url=value.actions[0].url.replace('mp_traffic=audience','mp_traffic=all');},
  refreshScope:value=>{value.actions[1].selectors.traffic='all';},
  unselectedLabel:value=>{value.selection_labels={recording:'Another song',album:null,site:null};},
  unknownLabel:value=>{value.selection_labels={recording:null,album:null,site:null,private_note:'Secret'};},
  unsafeNotes:value=>{value.coverage.notes=[{text:'untrusted object'}];}
};
for(const [name,mutate] of Object.entries(invalid)) {
  const f=fixture(),message=f.message();f.mutate(mutate);
  f.api.attachMessage(message,marker(f.first),{live:true,review:proof(f.first)});await tick();
  equal(card(message).querySelectorAll('[data-performance-metric]').length,0,'Invalid '+name+' response exposes no metrics');
  equal(f.requests.filter(item=>item.input.action==='review').length,0,'Invalid '+name+' response is not acknowledged');
  f.api.clear();
}
for(const trigger of ['chat','participant','pagehide','owner','csrf']) {
  const f=fixture(),message=f.message();f.delay('read');
  f.api.attachMessage(message,marker(f.first),{live:true,review:proof(f.first)});await tick();
  if(trigger==='chat'){f.emit('stonefellow:chat-context-changing');f.setCid(55);f.emit('vp3:chat-context-ready');}
  if(trigger==='participant'){f.participant({id:90});f.emit('vp3:participant-selection-changed');}
  if(trigger==='pagehide')f.emit('pagehide');
  if(trigger==='owner')f.window.STONEFELLOW_CHAT.userId=99;
  if(trigger==='csrf')f.cfg.csrfToken='changed';
  f.release();await tick();
  equal(message.querySelectorAll('[data-performance-metric]').length,0,'Late '+trigger+' response cannot reveal metrics');
  equal(f.requests.filter(item=>item.input.action==='review').length,0,'Late '+trigger+' response cannot acknowledge');
  check(message.querySelector('.message-text').textContent.includes('unavailable'),'Private answer is cleared on '+trigger);
  f.api.clear();
}
{
  const f=fixture(),message=f.message();
  f.api.attachMessage(message,marker(f.first),{live:true,review:proof(f.first)});await tick();
  f.emit('pagehide');
  equal(card(message),null,'Pagehide removes private report DOM');
  equal(Object.keys(message._vp3MusicPerformanceV1).sort(),
    ['agent_id','conversation_id','owner_user_id','protocol','reference','result_hash'].sort(),'Back navigation retains only an opaque scoped marker');
  equal(message._vp3MusicPerformanceReviewV1,undefined,'No live proof survives pagehide');
  f.emit('pageshow');await tick();
  check(card(message)?.querySelector('[data-performance-metric]'),'Back navigation quietly reauthorizes the snapshot');
  equal(f.requests.map(item=>item.input.action),['read','review','read'],'Back navigation never aggregates or repeats the live acknowledgment');
  f.api.clear();
}
{
  const f=fixture(),message=f.message();
  f.mutate(value=>{
    value.selectors.recording_id=value.ranking.items[0].recording_id;
    value.selectors.album_id=5;
    value.selectors.site_id='99999999-2222-4333-8444-555555555555';
    value.selection_labels={recording:'Unheard <song>',album:'A selected release',site:'Artist home'};
    value.actions[1].selectors=clone(value.selectors);
    const url=new URL(value.actions[0].url,'https://app.test');
    url.searchParams.set('mp_recording_id',value.selectors.recording_id);
    url.searchParams.set('mp_album_id','5');url.searchParams.set('mp_site_id',value.selectors.site_id);
    value.actions[0].url=url.pathname+url.search+url.hash;
    value.ranking.items=[];value.ranking.pagination={total:0,offset:0,limit:20,has_more:false};
    value.summary=metrics({playback_requests:0,starts:0,qualified_plays:0,listening_ms:0,
      completed_plays:0,completion_known_plays:0,completion_percent:null});
    value.availability.native='unavailable';
  });
  f.api.attachMessage(message,marker(f.first));await tick();
  const scope=card(message).querySelector('[data-performance-filters]');
  check(scope.textContent.includes('Unheard <song>'),'Selected zero-observation song keeps its canonical label');
  check(scope.textContent.includes('A selected release')&&scope.textContent.includes('Artist home'),'Album and artist site scope are visible');
  equal(scope.querySelectorAll('song').length,0,'Selector labels are safe text');
  check(!card(message).textContent.includes('Partial coverage'),'A selected site does not falsely count excluded native availability');
  check(card(message).textContent.includes('No matching measured listening'),'Zero selected observations remain distinct from unavailable sources');
  f.api.clear();
}
{
  const f=fixture('totals'),message=f.message();
  f.api.attachMessage(message,marker(f.first));await tick();
  check(card(message).textContent.includes('All retained measured history'),'Totals never claims complete lifetime coverage');
  equal(card(message).querySelectorAll('[data-performance-metric]').length,3,'Totals uses three useful summary metrics');
  check(!card(message).textContent.includes('America/New_York'),'Totals has no invented dated timezone');
  f.api.clear();
}
{
  const f=fixture(),message=f.message();f.mutate(value=>{value.availability.provider='unavailable';});
  f.api.attachMessage(message,marker(f.first));await tick();
  check(card(message).textContent.includes('Partial coverage'),'Unavailable selected source is visibly partial');
  f.api.clear();
}
{
  const f=fixture(),message=f.message();f.mutate(value=>{
    value.availability.native='unavailable';value.availability.provider='unavailable';
  });
  f.api.attachMessage(message,marker(f.first));await tick();
  check(card(message).textContent.includes('No measured count is being reported'),'Unavailable is not represented as a zero');
  equal(card(message).querySelector('[data-performance-metric="qualified_plays"]').querySelector('dd').textContent,'Unavailable','Unavailable count is explicit');
  f.api.clear();
}
{
  const f=fixture();
  check(f.api.attachLastReport(f.host,f.first),'Compact Last report attaches');
  equal(f.requests.length,0,'Top of Mind projection causes no snapshot/aggregate request or acknowledgment');
  check(f.host.textContent.includes('Last report'),'Last report wording does not imply user approval');
  equal(f.host.querySelectorAll('[data-performance-metric]').length,2,'Compact card uses two summary metrics');
  const initial=card(f.host);
  f.api.attachLastReport(f.host,clone(f.first));
  check(card(f.host)===initial,'Unchanged poll retains its exact interactive DOM');
  f.delay('report');await click(card(f.host),'refresh');
  f.api.attachLastReport(f.host,clone(f.first));
  check(card(f.host).getAttribute('aria-busy')==='true','Older poll cannot interrupt explicit refresh');
  f.release();await tick();
  const current=f.request('review').input;
  check(f.host.textContent.includes('12'),'New explicit report remains displayed');
  f.api.attachLastReport(f.host,clone(f.first));
  check(f.host.textContent.includes('12'),'Pre-acknowledgment poll cannot replace new report');
  const newer=report(20);newer.summary.qualified_plays=456;
  f.api.attachLastReport(f.host,newer,{afterReview:{reference:current.reference,result_hash:current.result_hash}});
  check(f.host.textContent.includes('456'),'A verified post-acknowledgment server pointer can expose a newer report from another tab');
  f.api.clearLastReport();
  equal(f.host.children.length,0,'Closing Top of Mind clears retained report DOM');
}
console.log('MUSIC_PERFORMANCE_CLIENT PASS '+checks+' checks');
