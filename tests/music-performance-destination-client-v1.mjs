import fs from 'node:fs/promises';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import {Document,Element} from './fixtures/profile-attention-pa4b.mjs';

Object.defineProperty(Element.prototype,'options',{get(){return this.querySelectorAll('option');},configurable:true});
Element.prototype.removeAttribute=function(name){delete this.attributes[name];};
const analytics=await fs.readFile(new URL('../assets/js/music-analytics-v1.js',import.meta.url),'utf8');
const totals=await fs.readFile(new URL('../assets/js/music-listening-totals-v1.js',import.meta.url),'utf8');
let checks=0;
const clone=value=>JSON.parse(JSON.stringify(value));
const equal=(actual,expected,label)=>{assert.deepEqual(actual&&typeof actual==='object'?clone(actual):actual,expected,label);checks++;};
const check=(value,label)=>{assert.ok(value,label);checks++;};
const tick=async()=>{for(let i=0;i<8;i++)await new Promise(resolve=>setImmediate(resolve));};
function helper(source,name,indent=2){
  const spaces=' '.repeat(indent),start=source.search(new RegExp('^'+spaces+'(?:async )?function '+name+'\\(','m'));
  const end=source.indexOf('\n'+spaces+'}',start);
  assert.ok(start>=0&&end>start,'Production helper '+name);
  return source.slice(start,end+indent+2)+'\n';
}
const selected={protocol:'vp3_music_analytics_v1',action:'report',workspace_id:10,period:'custom',
  start_date:'2026-11-01',end_date:'2026-11-28',timezone:'Pacific/Chatham',channel:'provider',traffic:'tests',
  recording_id:'11111111-2222-4333-8444-555555555555',album_id:987,site_id:'99999999-2222-4333-8444-555555555555',limit:20,offset:0};
function datedFixture(destination){
  const document=new Document(),requests=[];
  document.body.innerHTML='<main class="music-main"><header class="chat-topbar"></header><div id="musicAnalytics"></div><section id="musicOverview"><h2 id="musicOverviewTitle">Report</h2></section></main>';
  const query=document.querySelector.bind(document);
  document.querySelector=selector=>query(selector==='.music-main > .chat-topbar'?'.chat-topbar':selector);
  const root=document.getElementById('musicAnalytics');root.dataset.endpoint='/api/music-analytics-v1.php';root.dataset.csrf='fixture';
  for(const key of ['Period','Timezone','Channel','Traffic','Recording','Album','Site']){
    const input=document.createElement('select');input.id='musicAnalytics'+key;root.append(input);
    const option=document.createElement('option');option.value=key==='Period'?'30d':key==='Timezone'?'UTC':key==='Channel'?'all':key==='Traffic'?'audience':'';input.append(option);input.value=option.value;
  }
  for(const key of ['Start','End']){const input=document.createElement('input');input.id='musicAnalytics'+key;root.append(input);}
  for(const key of ['CustomDates','Status','Retry','Previous','Next','PeriodLabel','OverviewData','BreakdownData','CatalogData','SitesData',
    'BreakdownPending','Metrics','Coverage','Trend','Daily','Table','Readiness','Attention','Freshness']){
    const element=document.createElement('div');element.id='musicAnalytics'+key;root.append(element);
  }
  const byId=key=>document.getElementById('musicAnalytics'+key);
  const node=(tag,text)=>{const element=document.createElement(tag);if(text!==undefined)element.textContent=text;return element;};
  const ctx={document,window:{},destination,workspace:10,protocol:'vp3_music_analytics_v1',root,byId,node,rows:value=>Array.isArray(value)?value:[],
    clear:element=>element.replaceChildren(),offset:0,limit:20,destinationFocused:false,requests,
    dataSections:['OverviewData','BreakdownData','CatalogData','SitesData'],load:input=>requests.push(clone(input))};
  vm.createContext(ctx);
  vm.runInContext(['readInput','updateDates','status','showData','replaceOptions','verifiedReport','focusDestination'].map(name=>helper(analytics,name)).join(''),ctx);
  const start=analytics.lastIndexOf('  if (destination) {'),end=analytics.lastIndexOf('\n})();');
  vm.runInContext('(function(){\n'+analytics.slice(start,end)+'\n})();',ctx);
  return {document,root,requests,ctx,byId};
}
{
  const f=datedFixture({view:'dated',workspace_id:10,input:clone(selected)});
  equal(f.requests,[selected],'Initial request exactly restores every absolute report selector');
  equal(f.byId('Period').value,'custom','No relative-period reinterpretation');
  equal(f.byId('Timezone').value,'Pacific/Chatham','Less-common IANA zone survives capped browser options');
  for(const [key,value] of [['Recording',selected.recording_id],['Album','987'],['Site',selected.site_id]]){
    equal(f.byId(key).value,value,'Exact '+key+' survives an initially empty picker');
    check(f.byId(key).options.some(option=>option.value===value),'Exact '+key+' option exists');
    f.ctx.replaceOptions(f.byId(key),[{id:key==='Album'?2:'other',title:'First option'}],'All');
    equal(f.byId(key).value,value,'A capped server option list cannot silently broaden '+key);
  }
  equal(f.byId('CustomDates').hidden,false,'Absolute date controls are visible');
  equal(clone(f.ctx.readInput()),selected,'Explicit Refresh reads the same restored scope');
  f.ctx.focusDestination();
  equal(f.document.activeElement.id,'musicOverviewTitle','Destination heading receives accessible focus');
  equal(f.document.getElementById('musicOverview').style.scrollMarginTop,'196px','Focus target clears the actual sticky-header height');
}
{
  const f=datedFixture({view:'totals',workspace_id:10,input:{}});
  equal(f.requests.length,0,'Totals destination does not auto-fetch a separate dated report');
  equal(f.root.dataset.reportState,'waiting','Separate dated report offers explicit loading');
  check(f.byId('Status').textContent.includes('Refresh report'),'User gets the correct manual action');
}
for(const destination of [
  {view:'dated',workspace_id:11,input:clone(selected)},
  {view:'unknown',workspace_id:10,input:clone(selected)},
  {view:'dated',workspace_id:10,input:{...selected,period:'30d'}},
  {view:'dated',workspace_id:10,input:{...selected,limit:100}},
  {view:'dated',workspace_id:10,input:{...selected,workspace_id:11}}
]){
  const f=datedFixture(destination);
  equal(f.requests.length,0,'Invalid exact destination never fetches an ambient/default report');
  equal(f.root.dataset.reportState,'error','Invalid exact destination is a visible error');
}
{
  const f=datedFixture(null);
  equal(f.requests.length,1,'Ordinary navigation keeps its established first load');
  equal(f.requests[0].period,'30d','Ordinary navigation keeps its relative period');
}
const numeric={playback_requests:5,starts:4,qualified_plays:3,listening_ms:120000,completed_plays:2,completion_known_plays:4,
  completion_percent:50,legacy_sessions:0,legacy_listening_ms:0,emitted_bytes:0,reserved_bytes:0,media_requests:0};
function datedData(){
  return {ok:true,protocol:selected.protocol,workspace:{id:10},period:{basis:'session_start_cohort_v1',
    start_date:selected.start_date,end_date:selected.end_date,timezone:selected.timezone},
    filters:{period:'custom',channel:'provider',traffic:'tests',recording_id:selected.recording_id,album_id:987,
      site_id:selected.site_id,limit:20,offset:0},summary:clone(numeric),availability:{native:'available',provider:'available',legacy:'unavailable'}};
}
{
  const f=datedFixture({view:'dated',workspace_id:10,input:clone(selected)});
  check(f.ctx.verifiedReport(datedData(),selected),'Exact canonical scope is accepted');
  for(const change of [
    data=>{data.workspace.id=11;},data=>{data.period.timezone='UTC';},data=>{data.period.start_date='2026-10-01';},
    data=>{data.filters.channel='all';},data=>{data.filters.traffic='all';},data=>{data.filters.recording_id='';},
    data=>{data.filters.album_id=0;},data=>{data.filters.site_id='';},data=>{data.filters.offset=20;},
    data=>{data.summary.qualified_plays=9007199254740992;},data=>{data.summary.completion_percent=NaN;}
  ]){
    const data=datedData();change(data);
    equal(f.ctx.verifiedReport(data,selected),false,'Mismatched or unbounded native result is rejected');
  }
  let finish,rendered=0;
  Object.assign(f.ctx,{AbortController,setTimeout,clearTimeout,request:null,generation:0,dirty:false,lastInput:null,report:{old:true},
    render:()=>{rendered++;},fetch:async()=>new Promise(resolve=>{finish=resolve;})});
  vm.runInContext(helper(analytics,'load'),f.ctx);
  const first=f.ctx.load(clone(selected));await tick();
  f.ctx.generation++;f.ctx.dirty=true;
  finish({ok:true,status:200,json:async()=>datedData()});await first;
  equal(rendered,0,'Filter change fences a delayed otherwise valid native response');
  f.ctx.dirty=false;
  f.byId('Metrics').textContent='Private old metrics';
  f.ctx.fetch=async()=>({ok:false,status:403,json:async()=>({ok:false,message:'Access changed.'})});
  await f.ctx.load(clone(selected));
  equal(f.byId('Metrics').textContent,'','Denied native read removes rendered old metrics');
  equal(f.ctx.report,null,'Denied native read removes old report state');
  equal(f.byId('Retry').hidden,true,'Authority denial does not suggest unsafe retry');
}
function totalsFixture(destination,platform=false){
  const document=new Document(),root=document.createElement('section'),requests=[];
  root.id='musicListeningTotals';root.dataset.endpoint='/api/music-listening-totals-v1.php';root.dataset.csrf='fixture';document.body.append(root);
  const refs={};
  for(const key of ['Channel','Traffic','Status','Data','Metrics','Sources','History','Freshness','CoverageNotes','Table','Retry','ScopeLabel']){
    refs[key]=document.createElement('div');root.append(refs[key]);
  }
  refs.Channel.value='all';refs.Traffic.value='audience';
  const ctx={document,window:{},destination,platform,workspace:10,scope:platform?'platform':'workspace',protocol:'vp3_music_listening_totals_v1',
    refs,root,load:()=>requests.push({channel:refs.Channel.value,traffic:refs.Traffic.value}),
    setStatus:message=>{refs.Status.textContent=message;},safeCount:value=>Number.isSafeInteger(value)&&value>=0};
  vm.createContext(ctx);vm.runInContext(helper(totals,'validate',4),ctx);
  const start=totals.lastIndexOf('    if (destination && !platform) {'),end=totals.lastIndexOf('\n  }\n})();');
  vm.runInContext('for(const fixtureRoot of [1]){\n'+totals.slice(start,end)+'\n}',ctx);
  return {ctx,root,refs,requests,document};
}
const totalsInput={protocol:'vp3_music_listening_totals_v1',action:'report',scope:'workspace',group:'tracks',
  workspace_id:10,channel:'provider',traffic:'tests',limit:20,offset:0};
{
  const f=totalsFixture({view:'totals',workspace_id:10,input:clone(totalsInput)});
  equal(f.requests,[{channel:'provider',traffic:'tests'}],'Totals restores its exact independent source and traffic');
  const dated=totalsFixture({view:'dated',workspace_id:10,input:clone(selected)});
  equal(dated.requests.length,0,'Dated destination does not auto-fetch independent all-time totals');
  check(dated.refs.Status.textContent.includes('Refresh totals'),'Totals offers explicit refresh for the other report');
  const ordinary=totalsFixture(null);equal(ordinary.requests.length,1,'Ordinary totals navigation still loads');
  const platform=totalsFixture({view:'dated',workspace_id:10,input:{}},true);
  equal(platform.requests.length,1,'Workspace-only destinations do not change the existing platform report');
}
for(const input of [
  {...totalsInput,timezone:'UTC'},{...totalsInput,start_date:'2026-11-01'},{...totalsInput,recording_id:selected.recording_id},
  {...totalsInput,album_id:1},{...totalsInput,site_id:selected.site_id},{...totalsInput,channel:'legacy'},
  {...totalsInput,scope:'platform'},{...totalsInput,group:'workspaces'},{...totalsInput,offset:20}
]){
  const f=totalsFixture({view:'totals',workspace_id:10,input});
  equal(f.requests.length,0,'Unsupported totals selector cannot silently widen its scope');
  equal(f.root.dataset.reportState,'error','Unsupported totals selector is a visible error');
}
{
  const f=totalsFixture(null);
  const input={...totalsInput,limit:25},data={ok:true,protocol:totalsInput.protocol,
    summary:clone(numeric),availability:{native:'not_selected',provider:'available'},
    filters:{scope:'workspace',workspace_id:10,channel:'provider',traffic:'tests'},
    channels:{provider:clone(numeric)},groups:{type:'tracks',rows:[{workspace_id:10,metrics:clone(numeric)}],total:1,offset:0,limit:25,has_more:false},
    history:{basis:'all_retained_measured_history_v1',complete_lifetime:false},snapshot_at:'2026-11-28T12:00:00Z'};
  check(f.ctx.validate(data,input),'Exact canonical totals response accepted');
  for(const mutate of [value=>{value.filters.traffic='all';},value=>{value.filters.channel='all';},value=>{value.filters.workspace_id=11;},
    value=>{value.groups.rows[0].workspace_id=11;},value=>{value.summary.starts=-1;},value=>{value.history.complete_lifetime=true;}]){
    const changed=clone(data);mutate(changed);
    assert.throws(()=>f.ctx.validate(changed,input));checks++;
  }
}
console.log('MUSIC_PERFORMANCE_DESTINATION_CLIENT PASS '+checks+' checks');
