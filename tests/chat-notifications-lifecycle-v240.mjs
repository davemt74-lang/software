import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

// The optional source path permits an exact previous-revision counterexample.
// The harness executes its real timer, polling, request and presentation code.
const source=readFileSync(process.argv[2]||'chat-notifications-drawer-v240.js','utf8');
const section=(from,to)=>{
  const start=source.indexOf(from),end=source.indexOf(to,start);
  assert.ok(start>=0&&end>start,`Source section: ${from}`);
  return source.slice(start,end);
};
const declarations=section('  let state = null;','  let drawer = null;')
  +section('  let attentionCursor = 0;','  let speechQueue = Promise.resolve();');
const request=section('  function validateActivityScope(','  function updateUnread(');
const lifecycle=source.includes('  function attentionIsCurrent(')
  ?section('  function attentionIsCurrent(','  async function presentAttention('):'';
const attention=section('  async function presentAttention(','  if(cfg.orbOnly)');
const mount=section('  async function showAttentionConversation(','  function voiceButton(');
const refreshSource=section('  async function refresh(','  function openDrawer(');
const hide=source.slice(source.lastIndexOf("  window.addEventListener('pagehide', () => {"),source.indexOf('  window.STONEFELLOW_NOTIFICATION_CENTER = {'));
assert.ok(hide.includes("'pagehide'"));
let checks=0;
const equal=(actual,expected,message)=>{assert.deepEqual(actual,expected,message);checks++;};
const ok=(value,message)=>{assert.ok(value,message);checks++;};
const drain=()=>new Promise(setImmediate);
const deferred=()=>{let resolve;const promise=new Promise(done=>resolve=done);return {promise,resolve};};
const payload=(data={})=>({ok:true,agent_namespace:'agent:7',items:[],latest_id:0,notifications:{unread:0,items:[]},...data});
const response=data=>({ok:true,status:200,json:async()=>payload(data)});

function harness({navigation=true,realRefresh=false}={}){
  const calls=[],timers=new Map(),allTimers=[],speech=[];
  const effects={render:0,refresh:0,sync:0,read:0,profileRead:0,profileCreated:0,profileDisposed:0,observe:0};
  const controls={fetch:async()=>response(),profile:async()=>{},sync:async()=>{},ensure:async()=>{controls.conversation=44;},conversation:44,agent:7};
  const window=new EventTarget();
  window.location={href:'https://site.test/chat.php'};
  window.STONEFELLOW_CHAT={userId:1,agentId:7,workingAttentionBinding:'current-binding'};
  if(navigation)window.navigation=new EventTarget();
  window.setInterval=(callback,delay)=>{
    const id=allTimers.length+1;allTimers.push({id,callback,delay});timers.set(id,callback);return id;
  };
  window.clearInterval=id=>timers.delete(id);
  window.clearTimeout=()=>{};
  const document={hidden:false,body:{dataset:{stonefellowAgentState:'idle'}},
    getElementById:id=>id==='chatThread'?{dataset:{view:'chat'}}:{value:''},querySelector:()=>({})};
  const profile=()=>{
    effects.profileCreated++;
    return {refresh:async()=>{effects.profileRead++;await controls.profile();},dispose:()=>effects.profileDisposed++};
  };
  window.VP3ProfileAttentionPa4b={create:profile};
  const context=vm.createContext({window,document,AbortController,URL,queueMicrotask,Event,
    cfg:{endpoint:'/api/notifications.php',csrf:'csrf-fixture',agentId:7},pageBinding:'current-binding',pageUserId:1,pageNamespace:'agent:7',
    activeTab:'notifications',profileAttention:profile(),mainFeedRefreshTimer:0,mainFeedObserver:null,
    busy:false,mainFeedOutcomeBusy:false,agentVoicePreference:true,youtubeHistoryOpen:()=>false,clearYoutubeHistory:()=>{},
    activityScopeError:false,activityReadError:'',clearHistoryRead:()=>{},cancelSpeech:()=>{},
    chatCanvasAvailable:()=>true,activeConversationId:()=>controls.conversation,activeAgentId:()=>controls.agent,
    continuity:()=>({isReady:()=>true,isBusy:()=>false,ensureConversation:()=>controls.ensure(),
      syncConversation:async()=>{effects.sync++;await controls.sync();}}),
    render:()=>effects.render++,refresh:async()=>effects.refresh++,syncMainFeedBrainOutcomeControls:()=>{},
    observeMainFeedBrainPriorities:()=>effects.observe++,queueSpeech:(text,allowed)=>speech.push({text,allowed}),
    fetch:async(url,options)=>{
      const parsed=new URL(url,window.location.href),body=options.body?JSON.parse(options.body):null;
      const call={action:body?.action||parsed.searchParams.get('action'),scope:parsed.searchParams.get('scope')||'',url:parsed,body,options};
      calls.push(call);if(call.action==='mark_read')effects.read++;
      return controls.fetch(call);
    }
  });
  const navigationListener=source.split('\n').find(line=>line.includes("addEventListener")&&line.includes("'navigate', observeAttentionNavigation"))||'';
  vm.runInContext(declarations+request+lifecycle+mount+attention+(realRefresh?refreshSource:'')+navigationListener+hide+`
    globalThis.api={start:startAttentionPolling,poll:pollAttention,present:presentAttention,refresh,
      get cursors(){return [attentionCursor,profileAttentionCursor,profileOrderCursor,connectionActivationCursor];},
      get busy(){return typeof attentionRun==='undefined'?attentionBusy:Boolean(attentionRun);},
      get generation(){return typeof attentionGeneration==='undefined'?0:attentionGeneration;}};`,context);
  const navigate=({navigationType='reload',sameDocument=false,downloadRequest=null,signal=true,controller=new AbortController()}={})=>{
    const event=new Event('navigate');
    Object.assign(event,{navigationType,destination:{sameDocument},downloadRequest,...(signal?{signal:controller.signal}:{})});
    window.navigation?.dispatchEvent(event);return controller;
  };
  return {api:context.api,window,document,controls,calls,timers,allTimers,effects,speech,navigate};
}

// This is deliberately the first behavioral assertion: the original runtime
// executes all four real attention reads after the outgoing navigate event.
{
  const h=harness();h.api.start();await drain();
  const timer=h.allTimers[0],before=h.calls.length,nav=h.navigate();
  await timer.callback();
  equal(h.calls.length,before,'A pending reload prevents the already scheduled attention callback from starting reads');
  equal(h.timers.size,0,'Pending navigation clears the active interval');
  const pendingGeneration=h.api.generation;
  nav.abort();await drain();
  equal(h.timers.size,1,'Stopping navigation resumes one interval in the surviving document');
  ok(h.calls.length>before,'Stopping navigation resumes actual scoped attention reads');
  equal(h.api.generation,pendingGeneration,'Resumption uses the invalidated generation, not the stale callback generation');
  const resumed=h.calls.length;await timer.callback();
  equal(h.calls.length,resumed,'An old scheduled callback remains obsolete after navigation was canceled');
  nav.abort();h.api.start();await drain();
  equal(h.timers.size,1,'Repeated cancellation/start cannot duplicate the resumed interval');
}
for(const navigationType of ['push','replace','traverse']){
  const h=harness();h.api.start();await drain();
  const generation=h.api.generation,before=h.calls.length,timer=h.allTimers[0];
  // A204/205 response or server attachment need not signal Navigation API abort,
  // and a normal link has downloadRequest=null even when the server downloads.
  const navigation=h.navigate({navigationType,downloadRequest:null});
  await timer.callback();
  ok(h.calls.length>before,`A noncommitting ${navigationType} with a live signal keeps normal attention polling`);
  equal(h.api.generation,generation,'Non-reload navigation does not latch an early suspension');
  equal(navigation.signal.aborted,false,'The noncommitting regression requires no cancellation notification');
  h.window.dispatchEvent(new Event('pagehide'));const afterHide=h.calls.length;
  await timer.callback();
  equal(h.calls.length,afterHide,'Actual pagehide still invalidates polling after ordinary navigation');
  equal(h.timers.size,0,'Actual departure clears the ordinary-navigation interval');
}
{
  const h=harness({realRefresh:true});
  await h.api.refresh(false).finally(h.api.start);await drain();
  equal(h.calls[0].action,'state','The actual startup refresh reaches its existing authenticated state request');
  equal(h.effects.render,1,'The actual startup refresh renders the validated state before attention starts');
  equal(h.timers.size,1,'The actual startup finally starts one interval without a removed-state reference');
  const before=h.calls.length;h.window.STONEFELLOW_CHAT.agentId=8;await h.api.poll();
  equal(h.calls.length,before,'The resumed polling path preserves current Agent authority checks before fetch');
}
{
  const h=harness();h.api.start();await drain();
  const first=h.navigate();first.abort();const second=h.navigate();await drain();
  equal(h.timers.size,0,'A superseding navigation owns suspension before the earlier abort microtask resumes');
  const before=h.calls.length;await h.api.poll();equal(h.calls.length,before,'Public polling also respects the current navigation');
  second.abort();await drain();equal(h.timers.size,1,'Only cancellation of the current navigation restores polling');
}
{
  const h=harness();h.api.start();await drain();const generation=h.api.generation;
  for(const options of [{sameDocument:true},{downloadRequest:''},{downloadRequest:'song.wav'},{signal:false}]){
    h.navigate(options);equal(h.api.generation,generation,'Same-document, download and unsupported-signal events do not latch suspension');
    equal(h.timers.size,1,'An ignored navigation leaves the existing interval intact');
  }
  const aborted=new AbortController();aborted.abort();h.navigate({controller:aborted});await drain();
  equal(h.timers.size,1,'An already-canceled event cannot permanently pause the current document');
}
{
  const h=harness(),oldRead=deferred(),newRead=deferred();
  h.controls.fetch=call=>call.action==='attention'?oldRead.promise:Promise.resolve(response());
  const old=h.api.poll(false,'connection_activations');await drain();
  const call=h.calls.at(-1),nav=h.navigate();
  ok(call.options.signal instanceof AbortSignal&&call.options.signal.aborted,'Navigation aborts the active attention GET');
  equal(call.options.headers['X-VP3-Working-Attention'],'current-binding','Canceled reads retain the existing current-scope request binding');
  h.controls.fetch=call=>call.action==='attention'?newRead.promise:Promise.resolve(response());
  nav.abort();await drain();ok(h.api.busy,'A resumed generation can begin its own read');
  const before=h.calls.length;
  oldRead.resolve(response({items:[{id:9,source_type:'agent_connection_activation'}],latest_id:9}));await old;await drain();
  equal(h.calls.length,before,'Late old-read completion does not start presentation or another scope');
  ok(h.api.busy,'A stale read finally cannot clear the newer read ownership');
  equal([...h.api.cursors],[0,0,0,0],'A late old read cannot advance any attention cursor');
  newRead.resolve(response());await drain();ok(!h.api.busy,'The current read releases its own ownership normally');
}
{
  const h=harness(),profile=deferred();h.controls.profile=()=>profile.promise;
  const poll=h.api.poll(false,'profile');h.navigate();profile.resolve();await poll;
  equal(h.calls.length,0,'Navigation during typed Profile refresh prevents the subsequent legacy scoped read');
}
{
  const h=harness(),ensure=deferred();h.controls.conversation=0;h.controls.ensure=()=>ensure.promise;
  const present=h.api.present({id:1,source_type:'agent_connection_activation'});h.navigate();
  h.controls.conversation=44;ensure.resolve();await present;
  equal(h.calls.length,0,'Navigation while opening the initial Chat prevents a new presentation POST');
}
{
  const h=harness(),write=deferred();
  h.controls.fetch=call=>call.action==='present_attention'?write.promise:Promise.resolve(response({items:[{id:9}],latest_id:9}));
  const poll=h.api.poll();await drain();const presentation=h.calls.find(call=>call.action==='present_attention');
  ok(presentation,'The current document still uses the canonical presentation writer');
  h.navigate();equal(presentation.options.signal,undefined,'Navigation does not abort a potentially committed presentation mutation');
  write.resolve(response({handled:true,conversation_id:44,message_id:101,message:'Ready'}));await poll;
  equal([h.effects.sync,h.effects.read,h.speech.length,h.effects.refresh],[0,0,0,0],'A late presentation receipt cannot mount, voice, acknowledge or refresh the departing canvas');
  equal([...h.api.cursors],[0,0,0,0],'A late presentation receipt retains its retryable cursor');
}
{
  const h=harness(),sync=deferred();h.controls.sync=()=>sync.promise;
  h.controls.fetch=call=>Promise.resolve(response(call.action==='attention'?{items:[{id:9}],latest_id:9}:{handled:true,conversation_id:44,message_id:101,message:'Ready'}));
  const poll=h.api.poll();await drain();equal(h.effects.sync,1,'The current canvas begins its canonical Chat sync');
  h.navigate();sync.resolve();await poll;
  equal([h.effects.read,h.speech.length,h.effects.render,h.effects.refresh],[0,0,0,0],'Navigation during canvas sync prevents read acknowledgments and late UI effects');
  equal([...h.api.cursors],[0,0,0,0],'An interrupted canvas sync does not consume the attention cursor');
}
{
  const h=harness(),read=deferred();
  h.controls.fetch=call=>call.action==='mark_read'?read.promise:Promise.resolve(response(call.action==='attention'?{items:[{id:9}],latest_id:9}:{handled:true,conversation_id:44,message_id:101,message:'Ready'}));
  const poll=h.api.poll();await drain();equal(h.effects.read,1,'Visible current attention retains its canonical read acknowledgement');
  h.navigate();read.resolve(response());await poll;
  equal([h.effects.render,h.effects.refresh],[0,0],'A late existing acknowledgement does not repaint the departing canvas');
  equal([...h.api.cursors],[0,0,0,0],'A late acknowledgement does not advance the abandoned polling chain');
  ok(h.speech.every(item=>!item.allowed()),'Queued speech cannot start after its polling generation becomes stale');
}
{
  const h=harness(),read=deferred();h.api.start();await drain();const timer=h.allTimers[0];
  h.controls.fetch=call=>call.action==='attention'?read.promise:Promise.resolve(response());
  const chain=timer.callback();await drain();const oldCount=h.calls.length,nav=h.navigate();
  h.controls.fetch=async()=>response();nav.abort();await drain();const resumedCount=h.calls.length;
  ok(resumedCount>oldCount,'The replacement generation resumes while the previous chain is still awaiting its read');
  read.resolve(response());await chain;
  equal(h.calls.length,resumedCount,'The prior interval does not continue into later scopes after cancellation resumes a newer generation');
}
for(const navigation of [true,false]){
  const h=harness({navigation});h.api.start();await drain();
  for(let cycle=1;cycle<=2;cycle++){
    h.window.dispatchEvent(new Event('pagehide'));const before=h.calls.length;
    equal(h.timers.size,0,`pagehide stops polling on return cycle ${cycle}, Navigation API=${navigation}`);
    await h.api.poll();equal(h.calls.length,before,'A hidden page cannot be revived by a public polling call');
    equal(h.effects.profileDisposed,cycle,'Every departure disposes its current scoped Profile controller');
    h.window.dispatchEvent(new Event('pageshow'));await drain();
    equal(h.timers.size,1,'A surviving cached document restores one polling interval');
    equal(h.effects.profileCreated,cycle+1,'A cached document gets a fresh, active Profile controller');
    h.window.dispatchEvent(new Event('pageshow'));equal(h.timers.size,1,'Repeated pageshow does not duplicate active polling');
  }
}
console.log(`CHAT_NOTIFICATIONS_LIFECYCLE_V240=${checks} assertions PASS`);
