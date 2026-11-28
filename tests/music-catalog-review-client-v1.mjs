import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';
import {randomUUID} from 'node:crypto';

// The production controller with explicit DOM and transport boundaries. The
// independent HTTP/browser suite exercises its real PHP, CSS and native pages.
class Element {
  constructor(tag,document){this.tagName=tag.toUpperCase();this.ownerDocument=document;this.children=[];this.dataset={};this.attributes={};this.events={};this.className='';this.ownText='';this.value='';this.hidden=false;this.disabled=false;}
  get parentElement(){return this.parentNode;}
  get firstElementChild(){return this.children.find(item=>item.tagName!=='#TEXT')||null;}
  get isConnected(){return this.tagName==='BODY'||Boolean(this.parentNode?.isConnected);}
  get textContent(){return this.ownText+this.children.map(item=>item.textContent).join('');}
  set textContent(value){this.replaceChildren();this.ownText=String(value);}
  append(...items){for(let item of items){if(typeof item==='string')item=this.ownerDocument.createTextNode(item);item.remove();item.parentNode=this;this.children.push(item);}}
  remove(){if(this.parentNode){this.parentNode.children=this.parentNode.children.filter(item=>item!==this);this.parentNode=null;}}
  replaceChildren(...items){this.ownText='';for(const item of [...this.children])item.remove();this.append(...items);}
  setAttribute(key,value){this.attributes[key]=String(value);if(key.startsWith('data-'))this.dataset[key.slice(5).replace(/-([a-z])/g,(_,c)=>c.toUpperCase())]=String(value);}
  removeAttribute(key){delete this.attributes[key];if(key.startsWith('data-'))delete this.dataset[key.slice(5).replace(/-([a-z])/g,(_,c)=>c.toUpperCase())];}
  getAttribute(key){if(key.startsWith('data-'))return this.dataset[key.slice(5).replace(/-([a-z])/g,(_,c)=>c.toUpperCase())]??null;return this.attributes[key]??null;}
  matches(selector){
    if(selector.includes(','))return selector.split(',').some(item=>this.matches(item.trim()));
    if(selector.endsWith(':not(:disabled)'))return !this.disabled&&this.matches(selector.slice(0,-16));
    if(selector.startsWith('#'))return this.id===selector.slice(1);
    if(selector.startsWith('.'))return this.className.split(' ').includes(selector.slice(1));
    const attribute=selector.match(/^\[([^=\]]+)(?:="([^"]*)")?\]$/);
    if(attribute){const value=attribute[1]==='name'?this.name:this.getAttribute(attribute[1]);return attribute[2]===undefined?value!==null&&value!==undefined:value===attribute[2];}
    return this.tagName===selector.toUpperCase();
  }
  all(){return [this,...this.children.flatMap(item=>item.all())];}
  querySelectorAll(selector){return this.all().filter(item=>item!==this&&item.matches(selector));}
  querySelector(selector){return this.querySelectorAll(selector)[0]||null;}
  closest(selector){return this.matches(selector)?this:this.parentNode?.closest(selector)||null;}
  addEventListener(name,callback){(this.events[name]??=[]).push(callback);}
  event(name,extra={}){for(const callback of this.events[name]||[])callback({target:this,preventDefault(){},...extra});}
  click(){if(this.disabled||this.closest('fieldset')?.disabled)return;this.event('click');}
  focus(){this.ownerDocument.activeElement=this;}
  scrollIntoView(){this.scrolled=true;}
}
const source=await readFile(new URL('../assets/js/music-catalog-review-v1.js',import.meta.url),'utf8');
const shared=await readFile(new URL('../assets/js/music-song-metadata-form-v1.js',import.meta.url),'utf8');
const protocol='vp3_music_catalog_review_v1';
const party={party_id:'11111111-1111-4111-8111-111111111111',name:'Original writer',ipi:'123456789',pro:'Original Society',role:'Composer'};
const target={party_id:'22222222-2222-4222-8222-222222222222',name:'Corrected <script>Writer</script>',ipi:'987654321',pro:'New Society'};
const row=id=>({catalog_track_id:id,recording_id:`aaaaaaaa-aaaa-4aaa-8aaa-${String(id).padStart(12,'0')}`,work_id:'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',revision:'c'.repeat(64),metadata_revision:1,work_revision:1,
  title:id===10?'Song <img src=x>':'Song '+id,state:'draft',album:{id:null,title:''},readiness:{},credits:{writers:[party],publishers:[],performers:[]},
  findings:[{code:'isrc_unknown',category:'identifiers',label:'Review ISRC',detail:'ISRC is unknown.',field:'isrc',url:`/music-library.php?workspace=1&edit=${id}`},
    {code:'unsafe',category:'identifiers',label:'Untrusted link',detail:'Literal evidence.',field:'isrc',url:'javascript:alert(1)'}],editor_url:`/music-library.php?workspace=1&edit=${id}`});
const clone=value=>JSON.parse(JSON.stringify(value));
let checks=0;const ok=(value,message)=>{assert.ok(value,message);checks++;};const eq=(actual,expected,message)=>{assert.deepEqual(actual,expected,message);checks++;};
const tick=async()=>{for(let i=0;i<50;i++)await Promise.resolve();};
function world(storage=new Map(),server={plans:new Map(),receipts:new Map(),writes:0,previews:0},options={}){
  const document={hidden:false,readyState:'loading',activeElement:null,events:{},addEventListener(name,callback){(this.events[name]??=[]).push(callback);},
    createElement(tag){return new Element(tag,this);},createTextNode(text){const item=this.createElement('#text');item.textContent=text;return item;},
    querySelectorAll(selector){return this.body.querySelectorAll(selector);},querySelector(selector){return this.body.querySelector(selector);}};
  document.body=document.createElement('body');
  const root=document.createElement('section');root.dataset={catalogReview:'',owner:'11',workspace:'1',csrf:'fixture',endpoint:'/api/music-catalog-review-v1.php',libraryUrl:'/music-library.php',filters:JSON.stringify({query:'',issue:'all',state:'active',after:0})};document.body.append(root);
  const requests=[],events={};let deny=false,wrongOwner=false,losePreview=false,loseCommit=false,loseBeforeCommit=false,listFailure=options.failList===true,selectionFailure=false,planFailure=false,sourceMissing=false,stale=false,delay=null;
  const base=()=>({ok:true,protocol,owner_user_id:wrongOwner?22:11,workspace:{id:1,name:'Test Studio'}});
  const response=(data,status=200)=>({ok:status>=200&&status<300,status,json:async()=>clone(data)});
  const planFor=(input,index)=>{
    const selected=input.catalog_track_ids.map(id=>({...row(id),changed:true,before:party,after:{...target,role:party.role}}));
    const missing=[10,11].filter(id=>!input.catalog_track_ids.includes(id));
    return {id:index.toString(16).padStart(32,'0'),plan_hash:index.toString(16).padStart(64,'0'),expires_at:new Date(Date.now()+1800000).toISOString(),status:missing.length?'blocked':'ready',owner_user_id:11,workspace_id:1,
      change:{kind:'replace_party',group:input.change.group,source:party,target:input.change.target.kind==='new'?{...input.change.target,party_id:null}:{kind:'existing',...target}},
      selected,changed:[...input.catalog_track_ids],unchanged:[],shared_works:[{work_id:row(10).work_id,work_revision:1,title:'Shared song',
        affected:[10,11].map(id=>({...row(id),archived:false,selected:input.catalog_track_ids.includes(id)})),missing_catalog_track_ids:missing,complete:!missing.length}],
      can_commit:!missing.length,blockers:missing.length?[{code:'shared_selection_incomplete',message:'Include the other recording before changing this shared composition.',catalog_track_ids:missing,work_id:row(10).work_id}]:[]};
  };
  const fetch=async(url,options)=>{
    const input=JSON.parse(options.body);requests.push(input);
    eq(url.origin,'https://vp3.test','Requests remain on the current origin');eq(options.redirect,'error','API requests cannot follow redirects');
    if(deny)return response({ok:false,protocol,code:'forbidden',error:'Denied'},403);
    if(input.action==='list'){
      if(listFailure){listFailure=false;throw new Error('Temporary outage');}
      const data={...base(),filters:{after:input.after,state:input.state,issue:input.issue,query:input.query},items:input.after===100?[]:input.after===200?[row(12)]:[row(10),row(11)],pagination:{has_more:input.after<200,next_after:input.after<200?input.after+100:null,scanned:input.after===100?400:2,returned:input.after===100?0:2}};
      if(delay){const wait=delay;delay=null;await wait;}return response(data);
    }
    if(input.action==='parties')return response({...base(),items:[target],pagination:{has_more:false,next_after:null,returned:1}});
    if(input.action==='read'&&input.catalog_track_ids){
      if(selectionFailure){selectionFailure=false;throw new Error('Selection response lost');}
      return response({...base(),selection:{items:input.catalog_track_ids.map(id=>({...row(id),credits:sourceMissing?{writers:[],publishers:[],performers:[]}:row(id).credits})),unavailable_catalog_track_ids:[],source_options:sourceMissing?[]:[{group:'writers',...party,catalog_track_ids:input.catalog_track_ids}]}});
    }
    if(input.action==='preview'){
      let plan=server.plans.get(input.request_id);
      if(!plan){plan=planFor(input,++server.previews);server.plans.set(input.request_id,plan);}
      if(losePreview){losePreview=false;throw new Error('Preview acknowledgement lost');}
      return response({...base(),replayed:false,plan});
    }
    const plan=[...server.plans.values()].find(value=>value.id===input.preview_id&&value.plan_hash===input.plan_hash);
    if(input.action==='read'&&plan){if(planFailure){planFailure=false;throw new Error('Saved review read interrupted');}return response({...base(),plan:{...plan,status:server.receipts.has(plan.id)?'committed':stale?'stale':plan.status,can_commit:!stale&&plan.can_commit},receipt:server.receipts.get(plan.id)||null});}
    if(input.action==='commit'&&plan){
      if(loseBeforeCommit){loseBeforeCommit=false;throw new Error('Commit request interrupted');}
      if(stale)return response({ok:false,protocol,code:'conflict',error:'The song changed.',conflict:true},409);
      if(!plan.can_commit)return response({ok:false,protocol,code:'conflict',error:'Blocked.',conflict:true},409);
      let receipt=server.receipts.get(plan.id);
      if(!receipt){server.writes++;receipt={preview_id:plan.id,plan_hash:plan.plan_hash,committed_at:new Date().toISOString(),changed:plan.changed,unchanged:[],target,results:plan.selected.map(row=>({catalog_track_id:row.catalog_track_id,recording_id:row.recording_id,work_id:row.work_id,revision:'d'.repeat(64),metadata_revision:2,work_revision:2}))};server.receipts.set(plan.id,receipt);}
      if(loseCommit){loseCommit=false;throw new Error('Commit acknowledgement lost');}return response({...base(),replayed:true,receipt});
    }
    throw new Error('Unexpected request '+JSON.stringify(input));
  };
  const location={href:'https://vp3.test/music-library.php?workspace=1&review=1',origin:'https://vp3.test',reload(){}};
  const window={addEventListener(name,callback){(events[name]??=[]).push(callback);}};
  const context={window,document,location,history:{replaceState(_a,_b,url){location.href=url;}},fetch,URL,AbortController,crypto:{randomUUID},
    sessionStorage:{getItem:key=>storage.get(key)||null,setItem:(key,value)=>storage.set(key,value),removeItem:key=>storage.delete(key)},setTimeout,clearTimeout,Date,Intl,Map,Set,WeakMap,JSON,Number,Object,Array,String,Promise};
  vm.runInNewContext(source,context);const controller=window.VP3MusicCatalogReviewV1.mount(root);
  const byId=id=>root.querySelector('#'+id),byButton=label=>root.querySelectorAll('button').find(item=>item.textContent===label);
  return {root,document,window,context,requests,server,storage,controller,byId,byButton,
    choose(id){const checkbox=root.querySelector(`[data-review-select="${id}"]`);checkbox.checked=!checkbox.checked;checkbox.event('change');},
    change(id,value){const item=byId(id);item.value=value;item.event('change');},type(id,value){const item=byId(id);item.value=value;item.event('input');},
    deny(){deny=true;},wrongOwner(){wrongOwner=true;},losePreview(){losePreview=true;},loseCommit(){loseCommit=true;},loseBeforeCommit(){loseBeforeCommit=true;},failList(){listFailure=true;},failSelection(){selectionFailure=true;},failPlan(){planFailure=true;},sourceMissing(){sourceMissing=true;},stale(){stale=true;},delay(value){delay=value;},
    visibility(hidden){document.hidden=hidden;for(const callback of document.events.visibilitychange||[])callback();}};
}
async function prepare(app,all=true){await tick();app.choose(10);if(all)app.choose(11);await tick();app.change('mcrSource',JSON.stringify([party.party_id,party.role]));app.change('mcrTargetKind','new');app.type('mcrTargetName',target.name);app.type('mcrTargetIpi',target.ipi);app.type('mcrTargetPro',target.pro);}
let app=world();await tick();
ok(app.root.textContent.includes('Song <img src=x>'),'Catalog titles remain literal text');eq(app.root.querySelectorAll('img').length,0,'Catalog labels cannot create elements');
ok(!app.root.querySelectorAll('a').some(link=>String(link.href).startsWith('javascript:')),'Unsafe finding destinations are not linked');
const exact=new URL(app.root.querySelectorAll('a').find(link=>link.textContent==='Review ISRC').href);
eq(exact.searchParams.get('review_field'),'isrc','Finding carries a fixed real field token');eq(exact.searchParams.get('review_return'),'1','Finding retains its catalog-review return context');
app.choose(10);await tick();app.byButton('Next results').click();await tick();
ok(app.root.textContent.includes('No matching findings in this part'),'An empty scan page is described accurately');ok(!app.byButton('Continue catalog').disabled,'An empty scan page retains its continuation');
app.byButton('Continue catalog').click();await tick();ok(app.root.textContent.includes('Song 12'),'Stable ID continuation reaches later rows');ok(app.root.textContent.includes('1 of 50 songs selected'),'Selection survives catalog paging');
app=world();await prepare(app,false);app.byButton('Preview contributor change').click();await tick();
eq(app.server.writes,0,'Preview makes no catalog mutation');ok(app.root.textContent.includes('Outside this selection'),'Shared composition preview lists the linked song outside selection');ok(!app.byButton('Apply reviewed changes'),'Incomplete shared-work selection cannot apply');
app.byButton('Add linked songs (1)').click();await tick();ok(app.root.textContent.includes('2 of 50 songs selected'),'Linked recordings are added only through the explicit action');
app.byButton('Preview contributor change').click();await tick();ok(app.byButton('Apply reviewed changes'),'A new complete preview enables explicit apply');
const previews=app.requests.filter(item=>item.action==='preview');ok(previews[0].request_id!==previews[1].request_id,'Changed selection receives a new preview identity');
app.loseCommit();app.byButton('Apply reviewed changes').click();await tick();
eq(app.server.writes,1,'An uncertain acknowledgement may already have committed once');ok(app.byButton('Retry applying reviewed changes'),'Uncertain apply exposes its exact recovery action');ok(app.byButton('Clear selection').disabled,'Uncertain apply keeps the reviewed draft and selection frozen');
app.byButton('Retry applying reviewed changes').click();await tick();
const commits=app.requests.filter(item=>item.action==='commit');eq(commits[0],commits[1],'Commit retry sends only the same scoped preview reference and hash');eq(app.server.writes,1,'Commit retry does not duplicate effects');ok(app.root.textContent.includes('Contributor change applied'),'Confirmed result is shown');
app=world();await prepare(app);app.losePreview();app.byButton('Preview contributor change').click();await tick();
app.byButton('Retry preview').click();await tick();
const uncertainPreviews=app.requests.filter(item=>item.action==='preview');eq(uncertainPreviews[0],uncertainPreviews[1],'Uncertain preview retries its original UUID and frozen fields');eq(app.server.previews,1,'Uncertain preview recovery produces one plan');
app.stale();app.byButton('Apply reviewed changes').click();await tick();eq(app.server.writes,0,'A stale plan performs no write');eq(app.byId('mcrTargetName').value,target.name,'Stale apply preserves the entered contributor draft');ok(app.byButton('Create new preview'),'A stale plan offers an explicit new preview');
app.sourceMissing();await app.controller.refresh();eq(app.byId('mcrSource').value,JSON.stringify([party.party_id,party.role]),'Current selection reread preserves the original unavailable source choice for reconciliation');ok(app.byId('mcrSource').textContent.includes('Previously selected credit is unavailable'),'A removed source credit is clearly marked instead of silently clearing the draft');ok(app.byButton('Preview contributor change').disabled,'An unavailable source needs an explicit current choice before another preview');
app=world();await prepare(app);app.byButton('Preview contributor change').click();await tick();app.loseCommit();app.byButton('Apply reviewed changes').click();await tick();
const persisted=app.storage,server=app.server;app=world(persisted,server);await tick();
eq(app.requests.filter(item=>item.action==='commit').length,0,'Reload reads the saved result without silently applying');ok(app.root.textContent.includes('Contributor change applied'),'Reload resolves the committed lost acknowledgement');eq(server.writes,1,'Reload preserves a single intended mutation');
app=world();await prepare(app);app.failSelection();app.choose(11);await tick();ok(app.byButton('Retry selected songs'),'A selection read failure has a useful retry');app.byButton('Retry selected songs').click();await tick();ok(!app.byButton('Retry selected songs'),'Selection retry recovers current details');
app=world();await tick();app.failList();await app.controller.refresh();ok(app.byButton('Retry catalog'),'Catalog failure keeps a visible retry outside hidden results');app.byButton('Retry catalog').click();await tick();ok(app.root.textContent.includes('Song <img src=x>'),'Catalog retry recovers its rows');
app=world(new Map(),undefined,{failList:true});await tick();ok(app.byButton('Retry catalog')&&!app.byButton('Retry catalog').closest('.mcr-private'),'Initial network failure exposes a retry before private content can load');app.byButton('Retry catalog').click();await tick();ok(app.root.textContent.includes('Song <img src=x>'),'Initial catalog retry checks current authority and loads');
app=world();await prepare(app);app.byButton('Preview contributor change').click();await tick();app.failPlan();await app.controller.refresh();ok(app.byButton('Retry saved review'),'An interrupted saved-plan read retains its exact retry');app.byButton('Retry saved review').click();await tick();ok(app.byButton('Apply reviewed changes'),'Retry saved review restores the exact reviewed plan');
app=world();await prepare(app);app.byButton('Preview contributor change').click();await tick();app.loseBeforeCommit();app.byButton('Apply reviewed changes').click();await tick();
const stillPending=app.requests.find(item=>item.action==='commit'),pendingStorage=app.storage,pendingServer=app.server;
app=world(pendingStorage,pendingServer);await tick();eq(pendingServer.writes,0,'Reload never retries an unconfirmed write automatically');ok(app.byButton('Clear selection').disabled&&app.byButton('Retry applying reviewed changes'),'An unconfirmed apply remains frozen even when a plan read still reports ready');
app.byButton('Retry applying reviewed changes').click();await tick();eq(app.requests.find(item=>item.action==='commit'),stillPending,'Reload retry retains the exact original plan reference');eq(pendingServer.writes,1,'Explicit reload retry completes one intended change');
app=world();await prepare(app);app.byButton('Preview contributor change').click();await tick();
app.visibility(true);ok(!app.root.textContent.includes('Shared composition:'),'Hidden page drops the private server preview');app.visibility(false);await tick();
eq(app.requests.filter(item=>item.action==='commit').length,0,'Returning to a tab rechecks access without applying');ok(app.byButton('Apply reviewed changes'),'Exact saved preview is re-read on return');
app.deny();await app.controller.refresh();ok(!app.root.textContent.includes(target.name)&&!app.root.textContent.includes('Song <img'),'Revoked access removes current catalog and draft contents');ok(app.root.textContent.includes('Reload'),'Revoked access requests a fresh authorized page');
app=world();await prepare(app);app.wrongOwner();await app.controller.refresh();ok(!app.root.textContent.includes('Original writer'),'A mismatched account response clears private contributor facts');eq(app.storage.size,0,'Mismatched account clears its saved review draft');
app=world();await tick();let release;app.delay(new Promise(resolve=>{release=resolve;}));const delayed=app.controller.refresh();await tick();app.visibility(true);app.wrongOwner();app.visibility(false);await tick();release();await delayed;
ok(!app.root.textContent.includes('Song <img'),'A delayed pre-change response cannot repopulate withdrawn account data');

// Shared-form focus stays within the fixed token map and never changes data.
app=world();await tick();vm.runInNewContext(shared,app.context);
const form=app.document.createElement('form'),details=app.document.createElement('details'),label=app.document.createElement('label'),isrc=app.document.createElement('input');
isrc.value='TEST-ISRC';isrc.setAttribute('data-identifier','isrc');label.append(isrc);details.append(label);form.append(details);app.document.body.append(form);
ok(app.window.VP3MusicMetadataFormV1.focusReview(form,'isrc'),'ISRC token reaches its actual shared editor input');ok(details.open,'Exact-field focus opens enclosing details');eq(app.document.activeElement,isrc,'Exact-field action places keyboard focus');eq(isrc.value,'TEST-ISRC','Opening a finding does not change a saved or draft field');
const writers=app.document.createElement('div');writers.setAttribute('data-party-group-container','writers');
const knownPro=app.document.createElement('input');knownPro.setAttribute('data-party-field','pro');knownPro.value='Known Society';
const missingPro=app.document.createElement('input');missingPro.setAttribute('data-party-field','pro');writers.append(knownPro,missingPro);form.append(writers);
ok(app.window.VP3MusicMetadataFormV1.focusReview(form,'writers_pro'),'A writer PRO finding targets the exact contributor fact');eq(app.document.activeElement,missingPro,'Writer PRO focus chooses the missing value within its fixed group');eq(knownPro.value,'Known Society','Exact fact focus preserves other contributor details');
ok(!app.window.VP3MusicMetadataFormV1.focusReview(form,'input,script'),'Arbitrary selector text cannot become a focus action');
const summary=app.document.createElement('div');summary.setAttribute('data-song-error-summary','');form.append(summary);
ok(!app.window.VP3MusicMetadataFormV1.focusReview(form,'isrc'),'Existing save errors retain focus priority');
console.log(`Music catalog review client: ${checks} checks passed.`);
