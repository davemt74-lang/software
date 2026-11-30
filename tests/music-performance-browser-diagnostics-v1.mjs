import assert from 'node:assert/strict';
import vm from 'node:vm';
import {installPerformanceNativeObserver,completedPerformanceAttentionCycle,classifyPerformanceBrowserErrors} from './helpers/music-performance-browser-diagnostics-v1.mjs';

let checks=0;
const check=(value,label)=>{assert.ok(value,label);checks++;};
const pageUrl='http://127.0.0.1:43001/chat.php?conversation_id=14';
const readUrl='http://127.0.0.1:43001/api/_fixture-notifications.php?action=attention&agent_id=7&after_id=0&scope=profile';
const message='Fetch API cannot load '+readUrl+' due to access control checks.';
const driver=url=>{const text='Fetch API cannot load '+url+' due to access control checks.',colon=text.indexOf(':');return {name:text.slice(0,colon),message:text.substring(colon+2),stack:text+'\n    at request (http://127.0.0.1:43001/chat-notifications-drawer-v240.js:137:1)'};};
const event=(sequence,kind,extra={})=>({sequence,document_id:'original',kind,...extra});
function sample(){
  return {browser:'webkit',applications:['app'],controls:{label:'controls',message},controlWindowId:'ui',
    journals:{app:{version:1,label:'app',frame_free:true,records:[
      event(1,'init',{url:pageUrl,native_error_observer:true,native_rejection_observer:true}),
      event(2,'marker',{name:'reload-window-open',window_id:'ui',mode:'protocol-control',reload_url:pageUrl}),
      event(3,'attention-tick-start'),
      event(4,'fetch-start',{id:1,url:readUrl,method:'GET',action:'attention',bound:true,agent_matches:true}),
      event(5,'fetch-rejected',{id:1,name:'TypeError',message:'Load failed'}),
      event(6,'attention-tick-finished',{tick_id:3}),
      event(7,'marker',{name:'stop-complete',window_id:'ui'}),
      event(8,'fetch-start',{id:2,url:readUrl,method:'GET',action:'attention',bound:true,agent_matches:true}),
      event(9,'fetch-resolved',{id:2,status:200}),
      event(10,'marker',{name:'reload-window-close',window_id:'ui'})]},
      controls:{version:1,label:'controls',frame_free:true,records:[
        event(1,'init',{url:pageUrl,native_error_observer:true,native_rejection_observer:true}),
        event(2,'native-error',{name:'Error',message}),event(3,'native-unhandled-rejection',{name:'Error',message}),
        event(4,'fetch-rejected',{id:1,name:'TypeError',message:'Failed to fetch'}),
        event(5,'native-unhandled-rejection',{name:'TypeError',message:'Failed to fetch'})]}},
    windows:[{id:'ui',label:'app',mode:'protocol-control',document_id:'original',reload_url:pageUrl,request_url:pageUrl,request_observed:true,open_sequence:2,stop_sequence:7,close_sequence:10}],
    driverErrors:[{label:'app',window_id:'ui',reload_request_observed:true,url:pageUrl,error:driver(readUrl)}]};
}
let result=classifyPerformanceBrowserErrors(sample());
check(result.errors.length===0&&result.classified.length===1&&result.raw_driver_errors.length===1,'A fully proved WebKit read diagnostic is retained and classified');
const cleaned=sample();
cleaned.windows[0].reload_url=cleaned.windows[0].request_url=cleaned.driverErrors[0].url=cleaned.journals.app.records[1].reload_url='http://127.0.0.1:43001/chat.php';
check(classifyPerformanceBrowserErrors(cleaned).errors.length===0,'Current same-document URL cleanup preserves original observer identity and exact new reload target');
function rejected(label,mutate){const input=sample();mutate(input);check(classifyPerformanceBrowserErrors(input).errors.length>0,label);}
for(const [label,mutate] of [
  ['Chromium has no diagnostic exception',x=>x.browser='chromium'],
  ['Missing native journal fails',x=>delete x.journals.app],
  ['Child-frame observation blocks classification',x=>x.journals.app.frame_free=false],
  ['Missing frame-free proof blocks classification',x=>delete x.journals.app.frame_free],
  ['Journal overflow fails',x=>x.journals.app.overflow=true],
  ['Journal read failure fails',x=>x.journals.app.read_error=true],
  ['Journal write failure fails',x=>x.journals.app.write_error=true],
  ['Missing init proof fails',x=>x.journals.app.records.shift()],
  ['Missing observer flag fails',x=>x.journals.app.records[0].native_rejection_observer=false],
  ['Missing positive control fails',x=>x.journals.controls.records.pop()],
  ['A caught-only fetch control cannot prove unhandled observation',x=>x.journals.controls.records[4].message='unrelated rejection'],
  ['Real native error always fails despite network-looking text',x=>x.journals.app.records.push(event(11,'native-error',{name:'Error',message}))],
  ['Real native rejection always fails despite network-looking text',x=>x.journals.app.records.push(event(11,'native-unhandled-rejection',{name:'Error',message}))],
  ['Unknown pageerror text fails',x=>x.driverErrors[0].error.message+=' other'],
  ['Missing full native message fails',x=>x.driverErrors[0].error.stack=''],
  ['Unobserved reload request fails',x=>x.driverErrors[0].reload_request_observed=false],
  ['Wrong outgoing page URL fails',x=>x.driverErrors[0].url=pageUrl+'&other=1'],
  ['Wrong actual reload target fails',x=>x.windows[0].request_url=pageUrl+'&other=1'],
  ['Wrong journal-bound reload target fails',x=>x.journals.app.records[1].reload_url=pageUrl+'&other=1'],
  ['Unbound current request fails',x=>x.journals.app.records[3].bound=false],
  ['Foreign Agent request fails',x=>x.journals.app.records[3].agent_matches=false],
  ['Unknown scope fails',x=>x.journals.app.records[3].url=readUrl.replace('scope=profile','scope=all')],
  ['Duplicate selectors cannot use first-value authority',x=>{
    const url=readUrl+'&agent_id=99';x.journals.app.records[3].url=x.journals.app.records[7].url=url;x.driverErrors[0].error=driver(url);
  }],
  ['Duplicate action cannot classify a PHP last-value mutation',x=>{
    const url=readUrl+'&action=send';x.journals.app.records[3].url=x.journals.app.records[7].url=url;x.driverErrors[0].error=driver(url);
  }],
  ['Foreign origin fails',x=>x.journals.app.records[3].url=readUrl.replace('127.0.0.1','foreign.test')],
  ['Mutation POST is never classified',x=>Object.assign(x.journals.app.records[3],{method:'POST',action:'send',url:'http://127.0.0.1:43001/api/chat-v236.php?agent=7'})],
  ['No matching rejected fetch fails',x=>x.journals.app.records[4].kind='fetch-resolved'],
  ['A new document cannot borrow the old read',x=>x.journals.app.records[3].document_id='incoming'],
  ['After-commit driver errors have no allowed window',x=>x.driverErrors[0].window_id=null],
  ['General navigation is not an allowed window',x=>x.windows[0].mode='navigate'],
  ['Each raw diagnostic needs its own rejected read',x=>x.driverErrors.push(structuredClone(x.driverErrors[0]))],
  ['A response to a pre-Stop request is not recovery',x=>x.journals.app.records[7].sequence=6],
  ['A response after the window is not recovery',x=>x.journals.app.records[8].sequence=11],
  ['A non200 response is not recovery',x=>x.journals.app.records[8].status=403],
  ['A finished timer before rejection is not caught proof',x=>x.journals.app.records[5].sequence=4],
  ['An unrelated fulfilled timer is not caught proof',x=>x.journals.app.records[5].tick_id=999],
  ['Stop marker must be exact',x=>x.windows[0].stop_sequence=8]
])rejected(label,mutate);

// Invoke the exact browser wait predicate with a busy forced tick followed by
// an actually completed current timer cycle. No timers or engine are simulated
// as passing; these are pure checks of the evidence condition itself.
const cycleRows=[event(3,'attention-tick-start'),event(4,'attention-tick-finished',{tick_id:3})];
const cycleContext=vm.createContext({window:{__vp3PerformanceNative:{documentId:'original',snapshot:()=>({records:cycleRows})}}});
const cycleAfter=after=>vm.runInContext('('+completedPerformanceAttentionCycle.toString()+')('+after+')',cycleContext);
check(cycleAfter(2)===false,'A correctly busy forced tick does not falsely claim a read');
cycleRows.push(event(5,'attention-tick-start'),event(6,'fetch-start',{id:1,method:'GET',action:'attention'}),event(7,'fetch-rejected',{id:1}));
check(cycleAfter(2)===false,'A still-running real timer is not fulfilled evidence');
cycleRows.push(event(8,'attention-tick-finished',{tick_id:5}));
check(JSON.stringify(cycleAfter(2))===JSON.stringify({tick_id:5,finished_sequence:8,read_ids:[1]}),'The later fulfilled native cycle supplies exact settled-read proof');
check(cycleAfter(8)===false,'A previous window cannot supply the current cycle proof');

for(const mode of ['script-control','original-history'])for(const action of ['activity','messages_after']){
  const input=sample(),url='http://127.0.0.1:43001/api/chat-v236.php?agent=7';
  input.journals.app.records.push(event(11,'marker',{name:'reload-window-open',window_id:'later',mode,reload_url:pageUrl}),
    event(12,'fetch-start',{id:3,url,method:'POST',action,bound:true,agent_matches:true}),event(13,'fetch-rejected',{id:3}),
    event(14,'pagehide'),event(15,'marker',{name:'reload-window-close',window_id:'later'}));
  input.windows.push({id:'later',label:'app',mode,document_id:'original',reload_url:pageUrl,request_url:pageUrl,request_observed:true,open_sequence:11,close_sequence:15});
  input.driverErrors.push({label:'app',window_id:'later',reload_request_observed:true,url:pageUrl,error:driver(url)});
  result=classifyPerformanceBrowserErrors(input);
  check(result.errors.length===0&&result.classified.length===2,mode+' permits only the separately observed '+action+' read');
  input.journals.app.records.at(-3).sequence=14.5;
  check(classifyPerformanceBrowserErrors(input).errors.length>0,'A post-pagehide rejection cannot be classified');
}

// Pure observer probes: no browser/application success is claimed here.
function observer(storage=new Map(),failWrite=false){
  const listeners={},response={status:200},failure=new Error('native failure');let fail=false,lastCall;
  const window={addEventListener:(type,fn)=>{listeners[type]=fn;},STONEFELLOW_CHAT:{agentId:7,workingAttentionBinding:'PRIVATE-BINDING'},
    fetch:function(...args){lastCall={receiver:this,args};return fail?Promise.reject(failure):Promise.resolve(response);}};
  window.top=window;
  const sessionStorage={getItem:key=>storage.get(key)||null,setItem:(key,value)=>{if(failWrite)throw new Error('storage unavailable');storage.set(key,value);}};
  const context=vm.createContext({window,location:{protocol:'http:',origin:'http://127.0.0.1:43001',href:pageUrl},performance:{timeOrigin:100},
    crypto:{randomUUID:()=>String(storage.size)+'-'+Math.random()},sessionStorage,Request,Headers,URL,ErrorEvent:class ErrorEvent{},Date,JSON,Promise});
  vm.runInContext('('+installPerformanceNativeObserver.toString()+')({key:"journal",label:"app"})',context);
  return {window,storage,response,failure,fail:()=>{fail=true;},call:()=>lastCall,state:()=>window.__vp3PerformanceNative.snapshot()};
}
const observed=observer();
const options={method:'GET',headers:{'X-VP3-Working-Attention':'PRIVATE-BINDING'}};
check(await observed.window.fetch(readUrl,options)===observed.response,'Observer returns the exact real response');
check(observed.call().receiver===observed.window&&observed.call().args[1]===options,'Observer preserves fetch receiver and options');
check(observed.state().records.some(row=>row.kind==='fetch-start'&&row.bound&&row.agent_matches),'Observer records exact current binding as a boolean');
check(!JSON.stringify(observed.state()).includes('PRIVATE-BINDING'),'Observer never persists the binding value');
await observed.window.fetch('http://127.0.0.1:43001/api/chat-v236.php?agent=7',{method:'POST',headers:options.headers,
  body:JSON.stringify({action:'activity',csrf_token:'PRIVATE-CSRF',unrelated:'PRIVATE-BODY'})});
check(!/PRIVATE-CSRF|PRIVATE-BODY/.test(JSON.stringify(observed.state())),'Only the allowed action is recorded from a request body');
observed.fail();await assert.rejects(observed.window.fetch(readUrl),error=>error===observed.failure);checks++;
check(observed.state().records.some(row=>row.kind==='fetch-rejected'),'Derived rejection is observed and rethrown');
observed.window.__vp3PerformanceNative.record('large',{text:'x'.repeat(600000)});
check(observed.state().overflow===true&&JSON.parse(observed.storage.get('journal')).overflow===true,'Byte overflow is a durable blocker');
check(observer(observed.storage).state().overflow===true,'Reload cannot erase the overflow sentinel');
check(observer(new Map([['journal','broken-json']])).state().read_error===true,'Unreadable storage is explicit');
check(observer(new Map(),true).state().write_error===true,'Unavailable journal storage is explicit');
console.log('MUSIC_PERFORMANCE_BROWSER_DIAGNOSTICS_V1=PASS ('+checks+' pure checks; no browser assertions)');
