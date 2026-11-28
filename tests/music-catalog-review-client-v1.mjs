import fs from 'node:fs/promises';
import vm from 'node:vm';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
import {Document,Element} from './fixtures/profile-attention-pa4b.mjs';

// Minimal DOM boundaries; the shipped controller and all its validation execute unchanged.
Element.prototype.append=function(...nodes){for(const node of nodes){node.remove();node.parentElement=this;this.children.push(node);}};
Document.prototype.createTextNode=function(value){const node=new Element(this,'text');node.textContent=value;return node;};
const source=await fs.readFile(new URL('../assets/js/music-catalog-review-v1.js',import.meta.url),'utf8');
const clone=value=>JSON.parse(JSON.stringify(value)), tick=async()=>{for(let i=0;i<14;i++)await new Promise(resolve=>setImmediate(resolve));};
let checks=0;
const ok=(value,message)=>{assert.ok(value,message);checks++;};
const eq=(actual,expected,message)=>{assert.deepEqual(actual&&typeof actual==='object'?clone(actual):actual,expected,message);checks++;};
const id=n=>'11111111-2222-4333-8444-'+String(n).padStart(12,'0'), hash=n=>String(n).padStart(64,'0');
const sourceParty={party_id:id(91),name:'Original Composer',ipi:'00123',pro:'BMI'},targetParty={party_id:id(92),name:'Corrected Composer',ipi:'00999',pro:'ASCAP'};
const defaults={state:'active',review:'all',query:'',album_id:0,work_id:'',party_id:''};
function row(n,extra={}){return {catalog_track_id:n,source_track_id:n+500,recording_id:id(n),work_id:id(80),catalog_revision:hash(n),metadata_revision:1,work_revision:1,revision_fingerprint:hash(n+100),title:'Song '+n,recording_version:'Studio',album:{id:null,title:''},archived:n===2,published:false,selectable:true,selection_blockers:[],identifiers:{isrc:{status:'unknown',value:''},iswc:{status:'unassigned',value:''}},findings:[{code:'writers_pro_not_entered',category:'credits',severity:'info',field:'writers',message:'PRO / collecting society not entered (optional).',related:[],related_total:null,actions:[]}],actions:[{type:'open_song',label:'Open song details',url:'/music-library.php?workspace=10&tab=tracks&edit='+n+(n===2?'&archived=1':'')+'#editor',target:{kind:'catalog',id:n}},{type:'repair_audio',label:'Repair listening audio',url:'/music-file-repair.php?workspace=10&kind=catalog&id='+n,target:{kind:'catalog',id:n}}],...extra};}
function fixture({saved=false}={}){
  const document=new Document(),root=document.createElement('section');root.id='musicCatalogReview';root.dataset.catalogReview='';root.dataset.owner='11';root.dataset.workspace='10';root.dataset.workspaceName='Private <script> Studio';root.dataset.csrf='fixture';root.dataset.endpoint='/api/music-catalog-review-v1.php';root.dataset.reviewUrl='/music-catalog-review.php';root.dataset.filters=JSON.stringify(defaults);root.dataset.preview='null';document.body.append(root);
  const requests=[],events=new Map(),timers=new Map(),receipts=new Map(),plans=new Map();let timer=0,sequence=0,loss=false,delay='',release=null,fail=0,mutate=null,listResponse=null,applied=0;
  const emit=(type,detail)=>{for(const fn of events.get(type)||[])fn({type,detail});};
  const window={addEventListener:(type,fn)=>{if(!events.has(type))events.set(type,[]);events.get(type).push(fn);}};
  const response=(data,status=200)=>({ok:status>=200&&status<300,status,json:async()=>clone(data)});
  const envelope=data=>({ok:true,protocol:'vp3_music_catalog_review_v1',owner_user_id:11,workspace:{id:10,name:'Private <script> Studio'},...data});
  function plan(input){
    const selected=input.selection.recording_ids,affected=[id(1),id(2)],additional=affected.filter(value=>!selected.includes(value)),p={id:String(++sequence).padStart(32,'0'),hash:hash(sequence),actor_user_id:11,workspace:{id:10,name:'Studio'},created_at:Math.floor(Date.now()/1000),expires_at:Math.floor(Date.now()/1000)+900,state:additional.length?'incomplete':'ready',selected_recording_ids:selected,affected_recording_ids:affected,additional_recording_ids:additional,records:[...new Set([...selected,...affected])].map(value=>({...row(Number(value.slice(-12))),selected:selected.includes(value),affected:affected.includes(value)})),works:[{work_id:id(80),title:'Shared work',revision:1,recording_ids:[...affected],changed_fields:['writers']}],occurrences:[{owner:{kind:'work',id:id(80)},field:'writers',position:1,role:'Composer',before:clone(sourceParty),after:clone(input.change.replacement.kind==='new'?input.change.replacement:targetParty)}],can_apply:!additional.length,blocking_reasons:additional.length?['selection_incomplete']:[],conflicts:[]};plans.set(p.id,p);return p;
  }
  const savedPlan=saved?plan({selection:{recording_ids:[id(1),id(2)]},change:{replacement:{kind:'existing',party_id:targetParty.party_id}}}):null;
  if(savedPlan)root.dataset.preview=JSON.stringify({id:savedPlan.id,hash:savedPlan.hash});
  const fetch=async(url,options)=>{
    const input=JSON.parse(options.body);requests.push({url:String(url),body:options.body,input});
    if(delay===input.action){delay='';await new Promise(resolve=>{release=resolve;});}
    if(fail){const failure=fail;fail=0;return response(failure.data||{ok:false,code:'permission_denied',error:'Access changed.',conflicts:[]},failure.status);}
    let data;
    if(input.action==='list')data=listResponse?listResponse(input):envelope({checked_at:Math.floor(Date.now()/1000),filters:input.filters,items:[row(1),row(3)],pagination:{limit:25,returned:2,has_more:false,next_cursor:null},coverage:{candidate_limit:1000,checked_candidates:2,window:{after_catalog_id:0,first_catalog_id:1,last_catalog_id:3},eligible_catalog_total:2,matching_total:2,scan_complete:true,unavailable_candidates:0,duplicate_check:'workspace'}});
    else if(input.action==='lookup'){
      const items=input.entity==='party'?[sourceParty,targetParty].filter(item=>!input.query||item.name.toLowerCase().includes(input.query.toLowerCase())):[];
      data=envelope({checked_at:Math.floor(Date.now()/1000),entity:input.entity,query:input.query,items,selected:input.selected_ids.map(value=>[sourceParty,targetParty].find(item=>item.party_id===value)),pagination:{limit:25,returned:items.length,has_more:false,next_cursor:null}});
    }else if(input.action==='preview')data=envelope({preview:plan(input),receipt:null});
    else if(input.action==='read_preview'){const current=plans.get(input.preview_id);const receipt=[...receipts.values()].find(item=>item.receipt.preview_id===input.preview_id)?.receipt;data=envelope({preview:receipt?{...current,state:'applied',can_apply:false,blocking_reasons:['preview_applied']}:current,receipt:receipt||null});}
    else if(input.action==='apply'){
      let prior=receipts.get(input.request_id);if(!prior){const p=plans.get(input.preview_id);prior={body:options.body,receipt:{request_id:input.request_id,preview_id:p.id,preview_hash:p.hash,applied_at:Math.floor(Date.now()/1000),replacement_party_id:targetParty.party_id,works:[{work_id:id(80),before_revision:1,after_revision:2}],recordings:p.affected_recording_ids.map(value=>({recording_id:value,catalog_track_id:Number(value.slice(-12)),before_revision:1,after_revision:2}))}};receipts.set(input.request_id,prior);applied++;}
      if(prior.body!==options.body)return response({ok:false,error:'Request differs.',code:'request_conflict',conflicts:[]},409);
      if(loss){loss=false;throw new TypeError('Lost response after commit');}
      data=envelope({replayed:true,receipt:prior.receipt,current:{changed_since_apply:false,items:[]}});
    }else throw new Error('Unexpected action '+input.action);
    if(mutate){const fn=mutate;mutate=null;fn(data,input);}return response(data);
  };
  const location=new URL('https://app.test/music-catalog-review.php?workspace=10');location.reload=()=>{};
  vm.runInNewContext(source,{window,document,location,URL,Intl,Date,crypto:webcrypto,AbortController,fetch,history:{replaceState:(_a,_b,url)=>{location.href=url;}},setTimeout:(fn,ms)=>{timers.set(++timer,{fn,ms});return timer;},clearTimeout:id=>timers.delete(id)});
  return {root,document,window,requests,plans,receipts,timers,location,emit,get applied(){return applied;},setLoss:()=>{loss=true;},delay:action=>{delay=action;},release:()=>release?.(),fail:(status,data)=>{fail={status,data};},mutate:fn=>{mutate=fn;},list:fn=>{listResponse=fn;},envelope,savedPlan};
}
const control=(f,name)=>f.root.querySelector('[data-'+name+']');
const named=(host,label)=>[...host.querySelectorAll('button')].find(item=>item.textContent===label);
async function click(element){ok(element,'Expected control exists');await element.click();await tick();}
async function prepare(f){
  await tick();const checkbox=control(f,'recording-select');ok(checkbox,'Current selectable row rendered');checkbox.checked=true;await checkbox.fire('change');
  const src=control(f,'credit-source-search');src.value='Original';await click(named(src.closest('.mcr-lookup'),'Search contributors'));
  const sourceChoice=src.closest('.mcr-lookup').querySelectorAll('input').find(item=>item.type==='radio');sourceChoice.checked=true;await sourceChoice.fire('change');
  const target=control(f,'credit-target-search');target.value='Corrected';await click(named(target.closest('.mcr-lookup'),'Search contributors'));
  const targetChoice=target.closest('.mcr-lookup').querySelectorAll('input').find(item=>item.type==='radio');targetChoice.checked=true;await targetChoice.fire('change');
  const field=f.root.querySelector('[data-credit-field="writers"]');field.checked=true;await field.fire('change');await tick();
}
async function ready(f){await prepare(f);await click(control(f,'credit-preview'));eq(control(f,'credit-preview-result').dataset.previewState,'incomplete','Partial shared work preview cannot apply');ok(!control(f,'credit-apply'),'Incomplete preview has no Apply action');const extra=control(f,'additional-recording');extra.checked=true;await click(named(f.root,'Add the checked recordings'));ok(!control(f,'credit-confirm'),'Selection change invalidates confirmation and old preview');await click(control(f,'credit-preview'));eq(control(f,'credit-preview-result').dataset.previewState,'ready','Explicit full selection has a fresh preview');}

{
  const f=fixture();await tick();eq(f.requests.map(item=>item.input.action),['list'],'Initial load performs only a current list');ok(f.root.textContent.includes('Private <script> Studio'),'Workspace name rendered as text');ok(!f.root.querySelector('script'),'No injected markup');eq(f.root.querySelectorAll('[data-recording-select]').length,2,'Exact recording checkboxes rendered');
  const link=f.root.querySelector('a');ok(link.href.includes('edit=1#editor'),'Exact catalog editor uses catalog ID');ok(!link.href.includes('edit=501'),'Player ID is never used as catalog ID');ok(f.root.querySelectorAll('a').some(item=>item.href==='https://app.test/music-file-repair.php?workspace=10&kind=catalog&id=1'),'Canonical audio repair URL has no invented fragment');
  await ready(f);const p=f.requests.filter(item=>item.input.action==='preview');eq(p[0].input.selection.recording_ids,[id(1)],'Initial selection carries exact recording UUID');eq(p[1].input.selection.recording_ids,[id(1),id(2)],'Second preview explicitly includes archived shared sibling');eq(p[1].input.change.fields,['writers'],'Only explicitly chosen credit fields sent');ok(control(f,'credit-preview-result').textContent.includes('Archived'),'Archived impact is visible');ok(control(f,'credit-preview-result').textContent.includes('position 2'),'Canonical list position is shown');ok(control(f,'credit-preview-result').textContent.includes('Composer'),'Existing role is shown');
  ok([...f.timers.values()].some(item=>item.ms>880000&&item.ms<=900010),'Native Unix seconds become a fifteen-minute expiry timer, not an immediate timeout');
  eq(control(f,'credit-apply').disabled,true,'Apply is disabled until explicit confirmation');await click(control(f,'credit-apply'));eq(f.requests.filter(item=>item.input.action==='apply').length,0,'Disabled Apply writes nothing');
  const confirm=control(f,'credit-confirm');confirm.checked=true;await confirm.fire('change');eq(control(f,'credit-apply').disabled,false,'Deliberate confirmation enables exact Apply');f.setLoss();await click(control(f,'credit-apply'));eq(f.applied,1,'First apply committed once in lost-ack fixture');ok(control(f,'credit-retry'),'Uncertain result offers exact Retry');ok(control(f,'credit-preview').disabled,'New change blocked while apply is uncertain');const original=f.requests.filter(item=>item.input.action==='apply')[0];await click(control(f,'credit-retry'));eq(f.applied,1,'Frozen retry does not duplicate completion');eq(f.requests.filter(item=>item.input.action==='apply')[1].body,original.body,'Retry retains exact full request body');ok(control(f,'credit-receipt'),'Historical completion is rendered');eq(Object.keys(original.input).sort(),['action','csrf_token','preview_hash','preview_id','protocol','request_id','selected_recording_ids','workspace_id'].sort(),'Apply carries no replacement patch or permission override');
}
{
  const f=fixture({saved:true});await tick();eq(f.requests.map(item=>item.input.action),['list','read_preview'],'Paired destination reads a saved preview quietly');eq(control(f,'credit-confirm').checked,false,'Reload never restores confirmation');eq(f.requests.filter(item=>item.input.action==='apply').length,0,'Opening preview never applies');eq(control(f,'credit-apply').disabled,true,'Stored ready proposal still requires confirmation');
  Object.assign(f.savedPlan,{state:'expired',can_apply:false,blocking_reasons:['preview_expired']});await f.window.VP3MusicCatalogReviewV1.mount(f.root).refresh();await tick();ok(!control(f,'credit-apply'),'Server-expired preview offers no Apply');
}
{
  const f=fixture();await tick();f.list(input=>f.envelope({checked_at:Math.floor(Date.now()/1000),filters:input.filters,items:[],pagination:{limit:25,returned:0,has_more:true,next_cursor:'opaque-next-window'},coverage:{candidate_limit:1000,checked_candidates:1000,window:{after_catalog_id:0,first_catalog_id:1,last_catalog_id:1000},eligible_catalog_total:1200,matching_total:null,scan_complete:false,unavailable_candidates:0,duplicate_check:'workspace'}}));await click(named(f.root,'Search catalog'));eq(control(f,'review-next').disabled,false,'Zero-match scan still permits continuation');ok(control(f,'review-results').textContent.includes('Continue review'),'Zero-match copy does not claim full-catalog completion');await click(control(f,'review-next'));eq(f.requests.at(-1).input.cursor,'opaque-next-window','Only returned opaque cursor is submitted');eq(f.requests.at(-1).input.filters,defaults,'Paging preserves exact filters');
}
for(const mutate of [data=>{data.workspace.id=99;},data=>{data.owner_user_id=99;},data=>{data.items[0].actions[0].url='/music-library.php?workspace=99&tab=tracks&edit=1#editor';},data=>{data.items[0].actions[0].url+='%0A';},data=>{data.items[0].actions[0].url='/music-library.php?workspace=10&workspace=10&tab=tracks&edit=1#editor';},data=>{data.items[0].recording_id='not-a-recording';},data=>{data.items[0].actions[1].url+='#replace-audio';},data=>{data.checked_at=new Date().toISOString();}]){
  const f=fixture();await tick();f.mutate(mutate);await click(named(f.root,'Search catalog'));eq(f.root.querySelectorAll('[data-recording-select]').length,0,'Invalid scope/identity/destination removes actionable results');
}
{
  const f=fixture();await tick();f.delay('list');const first=named(f.root,'Search catalog');await first.click();await tick();f.root.dataset.workspace='99';f.release();await tick();eq(f.root.querySelectorAll('[data-recording-select]').length,0,'Delayed response cannot reinsert rows into a different workspace');
}
{
  const f=fixture();await ready(f);const confirm=control(f,'credit-confirm');confirm.checked=true;await confirm.fire('change');const field=f.root.querySelector('[data-credit-field="performers"]');field.checked=true;await field.fire('change');ok(!control(f,'credit-confirm'),'Changing field mask discards old confirmation');ok(!control(f,'credit-apply'),'Changing field mask discards old Apply');
}
for(const status of [401,403,404,419]){
  const f=fixture();await ready(f);f.fail(status);await click(named(f.root,'Search catalog'));ok(!f.root.textContent.includes('Original Composer'),'Authority loss clears source party facts');ok(!control(f,'credit-apply'),'Authority loss clears Apply');eq(f.root.querySelectorAll('[data-recording-select]').length,0,'Authority loss clears selection rows');
}
{
  const f=fixture();await ready(f);const confirm=control(f,'credit-confirm');confirm.checked=true;await confirm.fire('change');f.emit('pagehide');ok(!f.root.textContent.includes('Original Composer'),'Pagehide removes private preview details');ok(!control(f,'credit-apply'),'Pagehide removes ready Apply');f.emit('pageshow');await tick();ok(control(f,'credit-confirm'),'BFCache restore reauthorizes the saved preview');eq(control(f,'credit-confirm').checked,false,'BFCache restore never restores confirmation');eq(f.requests.filter(item=>item.input.action==='apply').length,0,'BFCache restore performs no apply');
}
// Every displayed affected recording must be accounted for by an exact work or
// recording occurrence; malformed closure cannot become a reviewable proposal.
for(const mutate of [
 p=>{p.works[0].recording_ids.push(id(999));},
 p=>{p.records[0].work_id=id(998);},
 p=>{p.occurrences[0].owner.id=id(997);},
 p=>{p.occurrences.push(clone(p.occurrences[0]));},
 p=>{p.occurrences[0].after.role='Different role';},
 p=>{p.records.push({...row(3),selected:false,affected:true});p.affected_recording_ids.push(id(3));p.additional_recording_ids.push(id(3));p.can_apply=false;p.state='incomplete';},
 p=>{p.works[0].changed_fields.push('publishers');},
 p=>{p.records[1].catalog_track_id=p.records[0].catalog_track_id;}
]){
 const f=fixture({saved:true});mutate(f.savedPlan);await tick();
 ok(!control(f,'credit-apply'),'Incomplete or contradictory preview associations are never applicable');
 ok(!control(f,'credit-confirm'),'A malformed preview has no confirmation control');
 ok(f.root.textContent.includes('saved preview could not be verified'),'Malformed saved preview has an explicit read failure');
}
{
 const f=fixture();await prepare(f);f.mutate(data=>{data.preview.occurrences[0].after.party_id=id(99);});await click(control(f,'credit-preview'));
 ok(!control(f,'credit-confirm'),'A fresh preview must use the contributor selected by the user');
 ok(f.root.textContent.includes('preview could not be verified'));
}
{
 const f=fixture();await ready(f);const confirm=control(f,'credit-confirm');confirm.checked=true;await confirm.fire('change');
 f.fail(409,{ok:false,code:'preview_stale',error:'The shared composition changed.',conflict:true,conflicts:[{code:'work_revision',recording_id:null,work_id:id(80),catalog_track_id:null,field:'writers',expected:1,current:2,message:'Writer credits changed after this preview.'}]});
 await click(control(f,'credit-apply'));eq(f.applied,0,'A definitive conflict never proceeds to the writer');
 const conflicts=control(f,'credit-conflicts');ok(conflicts?.textContent.includes('Writer credits changed after this preview.'));
 ok(conflicts.textContent.includes('Reviewed version: 1.')&&conflicts.textContent.includes('Current version: 2.'),'Exact field revision conflict remains visible after final rendering');
 ok(!control(f,'credit-apply'),'A conflicted preview loses Apply');ok(!control(f,'credit-retry'),'A definitive stale preview is not retried as an uncertain write');
 await click(named(f.root,'Create a new preview'));eq(control(f,'credit-preview-result').dataset.previewState,'ready');eq(control(f,'credit-confirm').checked,false,'Fresh preview requires a new explicit confirmation');
}
{
 const f=fixture();await ready(f);const kind=control(f,'credit-replacement').querySelector('select');kind.value='new';await kind.fire('change');
 for(const [name,value] of [['replacement_name','  Corrected   contributor  '],['replacement_ipi','0012345'],['replacement_pro','ASCAP']]){const field=f.root.querySelectorAll('input').find(item=>item.name===name);field.value=value;await field.fire('input');}
 await click(control(f,'credit-preview'));const request=f.requests.filter(item=>item.input.action==='preview').at(-1);
 eq(request.input.change.replacement,{kind:'new',name:'Corrected contributor',ipi:'0012345',pro:'ASCAP'},'A new contributor proposal contains normalized exact facts, without an invented identity');
 ok(control(f,'credit-preview-result').textContent.includes('created only when this reviewed change is applied.'));
 eq(control(f,'credit-confirm').checked,false);eq(f.applied,0,'Entering and previewing a new identity performs no apply');
}
{
 const f=fixture({saved:true});f.savedPlan.expires_at=Math.floor(Date.now()/1000)-1;await tick();
 eq(control(f,'credit-confirm').disabled,true,'A locally expired Unix timestamp disables confirmation even before the next server read');
 eq(control(f,'credit-apply').disabled,true);await click(control(f,'credit-apply'));eq(f.applied,0,'Expired saved proposal cannot be applied');
}
{
 const f=fixture({saved:true}),p=f.savedPlan;p.works=[];
 p.occurrences=p.affected_recording_ids.map(recording=>({owner:{kind:'recording',id:recording},field:'label',position:null,role:'',before:{party_id:sourceParty.party_id,name:'Original Label'},after:{party_id:targetParty.party_id,name:'Corrected Label'}}));
 await tick();ok(control(f,'credit-confirm'),'Canonical recording-level label occurrences render a reviewable proposal');
 const table=f.root.querySelector('.mcr-change-table');ok(table.textContent.includes('Original Label')&&table.textContent.includes('Corrected Label'));
 ok(!table.textContent.includes('Role:')&&!table.textContent.includes('IPI / CAE:'),'Label-only metadata does not imply missing role or registration fields that its canonical shape does not contain');
}
console.log('MUSIC_CATALOG_REVIEW_CLIENT=PASS ('+checks+' checks; shipped controller, controlled transport; no browser claim)');
