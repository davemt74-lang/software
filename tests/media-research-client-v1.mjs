import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import {randomUUID} from 'node:crypto';

// Real shipped controller with a small DOM/transport fixture. The separate PHP
// endpoint/browser suites own SQL authority and the actual rendered journey.
class Element {
  constructor(tag) { this.tag=tag;this.children=[];this.dataset={};this.attributes={};this.listeners={};this.className='';this.ownText='';this.value='';this.hidden=false; }
  get isConnected() { return this.tag==='body'||Boolean(this.parentNode?.isConnected); }
  get textContent() { return this.ownText+this.children.map(child=>child.textContent).join(''); }
  set textContent(value) { this.ownText=String(value);this.replaceChildren(); }
  append(...children) { for(let child of children){if(typeof child==='string'){const text=new Element('#text');text.ownText=child;child=text;}child.remove();child.parentNode=this;this.children.push(child);} }
  insertBefore(child,before) { child.remove();const index=this.children.indexOf(before);assert.ok(index>=0);child.parentNode=this;this.children.splice(index,0,child); }
  remove() { if(this.parentNode){this.parentNode.children=this.parentNode.children.filter(child=>child!==this);this.parentNode=null;} }
  replaceChildren(...children) { for(const child of [...this.children])child.remove();this.append(...children); }
  setAttribute(key,value) { this.attributes[key]=String(value); }
  getAttribute(key) { return this.attributes[key]??null; }
  removeAttribute(key) { delete this.attributes[key]; }
  contains(child) { while(child){if(child===this)return true;child=child.parentNode;}return false; }
  addEventListener(event,fn) { (this.listeners[event]??=[]).push(fn); }
  emit(type,extra={}) { for(const fn of this.listeners[type]??[])fn({type,target:this,preventDefault(){},...extra}); }
  click() { if(!this.disabled)this.emit('click'); }
  focus() { document.activeElement=this; }
  scrollTo() {}
  scrollIntoView() {}
  all(predicate) { return [...(predicate(this)?[this]:[]),...this.children.flatMap(child=>child.all(predicate))]; }
  matches(selector) {
    if(selector.startsWith('.'))return this.className.split(' ').includes(selector.slice(1));
    const data=/^\[data-([a-z-]+)(?:="([^"]*)")?\]$/.exec(selector);
    if(data){const key=data[1].replace(/-([a-z])/g,(_,letter)=>letter.toUpperCase());return Object.hasOwn(this.dataset,key)&&(data[2]===undefined||this.dataset[key]===data[2]);}
    return this.tag===selector;
  }
  querySelectorAll(selector) { return this.all(child=>child!==this&&child.matches(selector)); }
  querySelector(selector) { return this.querySelectorAll(selector)[0]??null; }
}
let checks=0;
const equal=(actual,expected,label)=>{assert.deepEqual(actual&&typeof actual==='object'?JSON.parse(JSON.stringify(actual)):actual,expected,label);checks++;};
const check=(value,label)=>{assert.ok(value,label);checks++;};
const copy=value=>JSON.parse(JSON.stringify(value));
const body=new Element('body'),thread=new Element('section'),topbar=new Element('div'),player=new Element('header'),input=new Element('textarea');
thread.id='chatThread';thread.dataset.view='chat';topbar.className='chat-topbar-actions';player.className='chat-player-page-head';input.id='chatInput';
body.append(topbar,thread,input);thread.append(player);
const profile=new Element('div');profile.className='member-profile-menu';topbar.append(profile);
const document={body,createElement:tag=>new Element(tag),activeElement:null,
  getElementById:id=>body.all(node=>node.id===id)[0]??null,querySelector:selector=>body.querySelector(selector),querySelectorAll:selector=>body.querySelectorAll(selector)};
const listeners={};
const dispatch=event=>{for(const fn of listeners[event]??[])fn({type:event});};
let cid=42,participant=null,ready=true,restoring=false,busy=false,voiceBusy=false;
const openedChats=[];
const stagedQuestions=[];
const notices=[];
const scope={owner_user_id:11,agent_id:7};
const source=(kind,id,coverage='page_excerpt',url='https://example.test/'+id)=>({source:kind+'-web:'+id.repeat(64),title:'Source '+id,url,coverage});
function result(run,overrides={}) {
  return {protocol:'vp3_media_research_v1',...scope,conversation_id:42,reference:{kind:'initiative',run_id:run},result_hash:String(run%10).repeat(64),
    kind:'artist',title:'Artist '+run,focus:'Music and recent public work',body:'Artist '+run+' brief with evidence [1].\nUntrusted <script>alert(1)</script> is plain text.',
    checked_at:'2026-11-28T12:00:00Z',status:'read_complete',delivery:'private',origin:{conversation_id:57,message_id:null},
    sources:[source('artist','a'),source('artist','b','search_match'),source('artist','c','search_match','javascript:alert(1)')],
    research_canvas_v1:{},brief:null,saved:{id:null,revision:0,saved:false},capabilities:{save:true,followup:true},...overrides};
}
const entries=new Map();for(let run=1;run<=12;run++)entries.set('initiative:'+run,result(run));
entries.set('chat:90',result(9,{reference:{kind:'chat',message_id:90},title:'Topic result',kind:'topic',delivery:'chat',
  origin:{conversation_id:57,message_id:90},sources:[source('topic','d')]}));
const key=ref=>ref.kind==='initiative'?'initiative:'+ref.run_id:ref.kind==='chat'?'chat:'+ref.message_id:
  ref.kind==='reminder'?'reminder:'+ref.reminder_id:'saved:'+ref.id;
const requests=[],reminders=new Map(),saveReceipts=new Map();
let loss='',delay='',release=null,blocked=false,mismatch='',failStatus=0,forcedReplay=false;
let reminderWrites=0;
let nativeArtist=false,preparedVideos=false,followupTransform=null,clock=Date.now();
class ClockDate extends Date { static now(){return clock;} }
function projection(value,requestCid) { return {...copy(value),conversation_id:requestCid}; }
function response(data,status=200) { return {ok:status>=200&&status<300,status,json:async()=>copy(data)}; }
async function server(url,options) {
  const input=JSON.parse(options.body);requests.push({path:url.pathname,input:copy(input),body:options.body,options});
  const action=url.pathname.endsWith('reminder-v1.php')?'reminder':input.action;
  if(delay===action){delay='';await new Promise(resolve=>{release=resolve;});}
  if(blocked)return response({ok:false},403);
  if(failStatus){const status=failStatus;failStatus=0;return response({ok:false},status);}
  if(action==='list') {
    let values=[...entries.values()].filter(value=>!input.query||value.title.toLowerCase().includes(input.query.toLowerCase()));
    if(input.view==='saved')values=values.filter(value=>value.saved.saved);
    const offset=input.cursor?Number(input.cursor):0;
    const rows=values.slice(offset,offset+10).map(value=>projection(value,input.conversation_id));
    const library={protocol:'vp3_media_research_v1',...scope,conversation_id:input.conversation_id,items:rows,
      view:input.view,query:input.query,next_cursor:offset+10<values.length?String(offset+10):null};
    if(mismatch){library[mismatch]=999;mismatch='';}
    return response({ok:true,library});
  }
  let value=entries.get(key(input.reference));
  if(input.reference?.kind==='saved')value=[...entries.values()].find(item=>item.saved.id===input.reference.id);
  if(!value)return response({ok:false},404);
  if(action==='read') {
    const research=projection(value,input.conversation_id);
    if(mismatch){research[mismatch]=999;mismatch='';}
    return response({ok:true,research});
  }
  if(action==='followup') {
    if(input.result_hash!==value.result_hash)return response({ok:false},409);
    const mode=input.intent==='videos'&&preparedVideos?'videos':input.intent==='artist'&&nativeArtist?'artist':'draft';
    let followup={protocol:'vp3_media_research_v1',...scope,conversation_id:input.conversation_id,reference:copy(input.reference),
      result_hash:value.result_hash,kind:value.kind,title:value.title,checked_at:value.checked_at,intent:input.intent,mode,
      prompt:mode==='draft'?'Follow up on '+value.title+' using the research checked '+value.checked_at+'.\nCaptured source: https://example.test/a':null,
      artist:mode==='artist'?{workspace_id:1,artist_user_id:11,title:value.title,url:'/verified-artist'}:null,
      videos:mode==='videos'?[{video_id:'abcdefghijk',title:'Prepared <performance>',url:'https://www.youtube.com/watch?v=abcdefghijk',channel_title:'Verified channel'},
        {video_id:'lmnopqrstuv',title:'Second prepared performance',url:'https://www.youtube.com/watch?v=lmnopqrstuv',channel_title:''}]:[],
      video_expires_at:mode==='videos'?new Date(clock+60000).toISOString():null,
      reason:mode==='draft'&&input.intent==='videos'?'No eligible prepared videos are currently available. Review a Find videos in Chat question before sending.':
        mode==='draft'&&input.intent==='artist'?'This result has no verified native artist profile. Review a source-bound exploration question before sending.':'Current source-bound action.'};
    if(followupTransform)followup=followupTransform(followup);
    if(loss==='followup'){loss='';throw new Error('Lost read response.');}
    return response({ok:true,followup});
  }
  if(action==='save') {
    if(saveReceipts.has(input.request_id)||forcedReplay){forcedReplay=false;return response({ok:true,replayed:true,research:projection(value,input.conversation_id)});}
    if(input.result_hash!==value.result_hash||input.expected_revision!==value.saved.revision)return response({ok:false},409);
    value.saved={id:value.saved.id||'a'.repeat(32),revision:value.saved.revision+1,saved:input.saved};
    saveReceipts.set(input.request_id,copy(input));
    if(loss==='save'){loss='';throw new Error('Lost acknowledgement after durable save.');}
    return response({ok:true,research:projection(value,input.conversation_id)});
  }
  if(action==='reminder') {
    if(!reminders.has(input.request_id)){
      reminderWrites++;
      reminders.set(input.request_id,{ok:true,reminder_id:reminderWrites,reference:input.reference,result_hash:input.result_hash,
        start_local:input.start_local,timezone:input.timezone,status:'active',revision:1,replayed:false});
    }
    if(loss==='reminder'){loss='';throw new Error('Lost reminder acknowledgement.');}
    return response({...reminders.get(input.request_id),replayed:requests.filter(item=>item.input.request_id===input.request_id).length>1});
  }
  throw new Error('Unexpected action '+action);
}
const continuity={agentId:()=>7,conversationId:()=>cid,isReady:()=>ready,isRestoring:()=>restoring,isBusy:()=>busy,
  ensureConversation:async()=>{cid=42;return cid;},showTurnNotice:(message,options)=>notices.push({message,options}),
  showResearchCanvasView:()=>{thread.dataset.view='research';dispatch('vp3:chat-canvas-view-changed');},
  showChatView:()=>{thread.dataset.view='chat';dispatch('vp3:chat-canvas-view-changed');},
  openConversation:async(id,options)=>{openedChats.push({id,options});cid=id;dispatch('vp3:chat-context-ready');return true;},
  stageSpecialistPrompt:(prompt,expectedCid)=>{
    if(expectedCid!==cid||busy||voiceBusy||participant||!ready||restoring||input.value.trim()&&input.value!==prompt)return false;
    stagedQuestions.push(prompt);input.value=prompt;continuity.showChatView();input.focus();return true;
  }};
const cfg={endpoint:'/api/media-research-v1.php',reminderEndpoint:'/api/media-research-reminder-v1.php',ownerKey:'11',agentId:7,
  csrfToken:'fixture',workingAttentionBinding:'binding',timezone:'America/New_York'};
const window={VP3_MEDIA_RESEARCH_V1:cfg,STONEFELLOW_CHAT:{userId:11,agentId:7,workingAttentionBinding:'binding'},
  STONEFELLOW_CHAT_CONTINUITY:continuity,VP3ParticipantContinuity:{selectedContext:()=>participant},
  addEventListener:(event,fn)=>{(listeners[event]??=[]).push(fn);}};
const sandbox={window,document,location:new URL('https://research.test/chat.php'),URL,Intl,Date:ClockDate,crypto:{randomUUID},
  AbortController,setTimeout,clearTimeout,fetch:server};
vm.runInNewContext(await fs.readFile(new URL('../chat-media-research-v1.js',import.meta.url),'utf8'),sandbox);
const api=window.VP3MediaResearchV1;
const panel=thread.querySelector('[data-media-research-library]');
const reader=()=>panel.querySelector('[data-research-reader]');
const control=label=>panel.querySelectorAll('button').find(button=>button.textContent===label);
const byData=name=>panel.querySelector('[data-'+name+']');
const tick=async()=>{for(let i=0;i<8;i++)await new Promise(resolve=>setImmediate(resolve));};
const click=async label=>{const found=control(label);assert.ok(found,'Missing button '+label);found.click();await tick();return found;};
const last=action=>requests.filter(item=>item.input.action===action||action==='reminder'&&item.path.endsWith('reminder-v1.php')).at(-1);

check(api,'controller mounts with canonical config');
equal(requests.length,0,'boot performs no research or reminder action');
equal(body.querySelectorAll('[data-media-research-open]').length,2,'Chat and Player have library entry points');
check(topbar.children.at(-1)===profile,'Profile stays the final header item');
equal(topbar.querySelector('[data-media-research-open]').getAttribute('aria-label'),'Research library','Icon retains an accessible name');
check(panel.hidden,'library is initially quiet');
await api.openLibrary();
equal(thread.dataset.view,'research','library uses one Chat canvas');
equal(panel.querySelectorAll('[data-research-entry]').length,10,'bounded first page');
equal(last('list').input.conversation_id,42,'current Chat anchors request');
equal(last('list').options.headers['X-VP3-Working-Attention'],'binding','current authority accompanies request');
equal(last('list').options.cache,'no-store','research is not browser cached');
equal(last('list').options.redirect,'error','authority requests reject redirects');
await click('Next');
equal(last('list').input.cursor,'10','next uses exact opaque server cursor');
equal(panel.querySelectorAll('[data-research-entry]').length,3,'second page');
await click('Previous');equal(last('list').input.cursor,null,'previous retains page cursor');
await click('Saved');equal(last('list').input.view,'saved','saved view stays distinct');
check(panel.textContent.includes('Nothing saved yet'),'honest empty saved state');
await click('Recent');
byData('research-search').value='Topic';byData('research-search').parentNode.parentNode.emit('submit');await tick();
equal(last('list').input.query,'Topic','search query goes to server');
equal(panel.querySelectorAll('[data-research-entry]').length,1,'searched result');
await click('Clear');equal(last('list').input.query,'','clear resets search');

await api.openResult({kind:'initiative',run_id:1});
check(reader().textContent.includes('Ready · private result'),'private result is readable before delivery');
check(reader().textContent.includes('From another private Chat'),'source Chat is distinct from current request');
equal(reader().querySelectorAll('a').length,2,'unsafe source URL is discarded');
equal(reader().querySelectorAll('script').length,0,'body is plain text');
check(reader().textContent.includes('<script>alert(1)</script>'),'untrusted markup remains literal');
equal(reader().querySelectorAll('a')[0].rel,'noopener noreferrer','external source link isolation');
check(reader().textContent.includes('1 page excerpt · 1 search lead'),'coverage distinguishes read pages from search leads');
equal(reminderWrites,0,'opening and reading never schedules');
await click('Save for later');
equal(entries.get('initiative:1').saved.saved,true,'explicit bookmark saved');
equal(reminderWrites,0,'saving does not create reminder');
equal(last('save').input.result_hash,'1'.repeat(64),'save pins exact result');
equal(last('save').input.expected_revision,0,'save uses read revision');
equal(last('save').input.reference,{kind:'initiative',run_id:1},'save uses exact tagged source');
check(Boolean(control('Remove from Saved')),'saved state is rendered');
await click('Remove from Saved');equal(entries.get('initiative:1').saved.saved,false,'unsave updates bookmark only');
check(entries.has('initiative:1'),'unsave keeps original result');

loss='save';await click('Save for later');
const frozen=last('save').body;
check(panel.textContent.includes('not confirmed'),'lost save acknowledgement is honest');
check(control('Save for later').disabled,'uncertain save blocks conflicting mutation');
entries.get('initiative:1').saved.saved=false;entries.get('initiative:1').saved.revision++;
await click('Retry');
equal(last('save').body,frozen,'retry freezes complete original save request');
check(panel.textContent.includes('current saved state'),'replay reports current state after another change');
check(Boolean(control('Save for later')),'old successful save replay does not claim current saved');
equal(entries.get('initiative:1').saved.saved,false,'old retry does not re-save');

await click('Remind me');
const form=byData('research-reminder-form');
form.emit('submit');await tick();equal(reminderWrites,0,'empty timing cannot schedule');
check(panel.textContent.includes('Choose a date'),'missing timing asks for input');
byData('research-reminder-time').value='2027-01-04T16:30';byData('research-reminder-timezone').value='Not/AZone';
form.emit('submit');await tick();equal(reminderWrites,0,'invalid timezone cannot schedule');
byData('research-reminder-timezone').value='America/New_York';loss='reminder';
form.emit('submit');await tick();equal(reminderWrites,1,'explicit date/time writes once');
const reminderFrozen=last('reminder').body;
equal(last('reminder').input.start_local,'2027-01-04T16:30:00','local time remains explicit');
equal(last('reminder').input.timezone,'America/New_York','visible timezone sent exactly');
equal(last('reminder').input.owner_key,'11','reminder uses configured owner binding');
check(byData('research-reminder-time').disabled,'uncertain timing payload is frozen');
await click('Retry');equal(last('reminder').body,reminderFrozen,'reminder retry uses exact original ID/time/source');
equal(reminderWrites,1,'repeated acknowledgement adds no second reminder');
check(panel.textContent.includes('Current status: active · 2027-01-04 16:30:00'),'confirmed replay status and timing are shown');
equal(entries.get('initiative:1').saved.saved,false,'reminder does not force bookmark');

await click('Remind me');
byData('research-reminder-time').value='2027-01-05T11:30';loss='reminder';
byData('research-reminder-form').emit('submit');await tick();
const cancelled=reminders.get(last('reminder').input.request_id);cancelled.status='cancelled';cancelled.revision=2;
cancelled.start_local='2027-01-06T12:30:00';
await click('Retry');
check(panel.textContent.includes('Current status: cancelled'),'lost acknowledgement replay reports cancellation');
check(panel.textContent.includes('2027-01-06 12:30:00'),'replay shows current canonical timing after another change');
equal(reminderWrites,2,'cancelled replay does not revive or duplicate reminder');

await api.openResult({kind:'chat',message_id:90});
equal(last('read').input.conversation_id,42,'cross-Chat reader retains current request authority');
await click('Open original Chat');
equal(openedChats,[{id:57,options:{messageId:90}}],'explicit original-Chat navigation uses exact source anchor');
check(panel.hidden,'leaving reader clears result');
cid=42;
await api.openResult({kind:'initiative',run_id:2});
entries.get('initiative:2').saved.revision++;
await click('Save for later');
check(panel.textContent.includes('changed'),'CAS conflict is visible');
equal(reader().textContent,'','conflicted read is removed before another write');
equal(entries.get('initiative:2').saved.saved,false,'conflict is not automatically overwritten');
await click('Refresh');
equal(last('list').input.view,'recent','deliberate refresh recovers library after stale selection');

await api.openResult({kind:'initiative',run_id:3},{resultHash:'0'.repeat(64)});
check(panel.textContent.includes('changed'),'exact report hash mismatch refuses changed result');
equal(reader().textContent,'','mismatched result body is never rendered');
await api.openResult({kind:'saved',id:'a'.repeat(32)});
check(reader().textContent.includes('Artist 1'),'saved locator resolves original source canonically');

for(const field of ['owner_user_id','agent_id','conversation_id']) {
  mismatch=field;await api.openResult({kind:'initiative',run_id:4});
  equal(reader().textContent,'','reader rejects mismatched '+field);
  check(panel.textContent.includes('no longer available'),'authority mismatch is explicit');
}
mismatch='owner_user_id';await api.openLibrary();
equal(panel.querySelectorAll('[data-research-entry]').length,0,'library rejects mismatched owner');

blocked=true;await api.openResult({kind:'initiative',run_id:5});
equal(reader().textContent,'','revoked source is redacted');
check(panel.textContent.includes('no longer available'),'revoked source state');blocked=false;
await api.openLibrary();
const firstRow=panel.querySelector('[data-research-entry]');firstRow.querySelector('button').click();await tick();
equal(panel.querySelectorAll('[data-research-entry]').length,0,'opening reader removes hidden prior library source text');
await api.openResult({kind:'initiative',run_id:5});blocked=true;await click('Save for later');
equal(reader().textContent,'','revocation during save clears source content');blocked=false;

delay='read';const pendingRead=api.openResult({kind:'initiative',run_id:6});await tick();
check(Boolean(release),'read is actually pending');
dispatch('stonefellow:chat-context-changing');cid=77;
release();await pendingRead;
equal(reader().textContent,'','delayed read after Chat change cannot rehydrate source');
check(panel.hidden,'changed Chat closes reader');
cid=42;delay='list';const pendingList=api.openLibrary();await tick();
participant={id:9};dispatch('vp3:participant-selection-changed');release();await pendingList;
equal(panel.querySelectorAll('[data-research-entry]').length,0,'delayed list after participant switch is discarded');
check(panel.hidden,'participant context clears private research');participant=null;

delay='read';const changedBinding=api.openResult({kind:'initiative',run_id:7});await tick();
window.STONEFELLOW_CHAT.workingAttentionBinding='other';release();await changedBinding;
check(panel.hidden,'changed attention binding without event still clears delayed response');
window.STONEFELLOW_CHAT.workingAttentionBinding='binding';

const message=new Element('article');message.className='message';message.dataset.chatConversationId='42';
const messageBody=new Element('div');messageBody.className='message-body';message.append(messageBody);thread.append(message);
const marker={...scope,conversation_id:42,reference:{kind:'initiative',run_id:8},result_hash:'8'.repeat(64)};
const count=requests.length;
check(api.attachMessage(message,marker),'exact source action attaches to a stored Chat row');
equal(requests.length,count,'attaching live/history action stays quiet');
equal(api.attachMessage(message,marker),false,'same message does not get duplicate actions');
message.querySelector('button').click();await tick();
check(reader().textContent.includes('Artist 8'),'Chat action opens exact scoped result');
api.close();cid=99;message.querySelector('button').click();await tick();
equal(requests.length,count+1,'old Chat action cannot open in new context');cid=42;
const otherMessage=new Element('article');otherMessage.dataset.chatConversationId='99';thread.append(otherMessage);
equal(api.attachMessage(otherMessage,marker),false,'mismatched stored message scope is rejected');
const before=requests.length;
busy=true;equal(await api.openLibrary(),false,'busy Chat does not switch library');busy=false;
participant={id:1};equal(await api.openLibrary(),false,'participant context cannot enter private library');participant=null;
ready=false;equal(await api.openLibrary(),false,'unready context cannot read research');
check(notices.at(-1).message.includes('saved artist and topic reports')&&notices.at(-1).message.includes('when Chat connects'),'A disconnected click explains the library and why it is unavailable');
equal(notices.at(-1).options,{preserveRecovery:true},'The blocked library notice must keep Chat retry controls');ready=true;
restoring=true;equal(await api.openLibrary(),false,'restoration cannot open research');restoring=false;
equal(requests.length,before,'blocked contexts issue no read/write');
await api.openResult({kind:'initiative',run_id:8});
dispatch('pagehide');equal(reader().textContent,'','pagehide redacts research');
equal(await api.openLibrary(),false,'suspended page cannot send');dispatch('pageshow');
cid=0;check(await api.openLibrary(),'fresh private Chat can initialize a valid scope');
equal(last('list').input.conversation_id,42,'initialized scope is the one read');
api.close();

const excerpt='The public release announcement names the new recording.';
const structured=result(6,{reference:{kind:'initiative',run_id:96},title:'Structured artist',focus:'overview',
  body:'Public source excerpts for Structured artist\n\n“'+excerpt+'” — Source a',sources:[source('artist','a'),source('artist','b','search_match')]});
structured.brief={version:1,subject:structured.title,focus:'overview',checked_at:structured.checked_at,
  sections:[
    {key:'news',title:'News and releases',coverage:'page_excerpt',source_ids:['artist-web:'+'a'.repeat(64)],findings:[{source:'artist-web:'+'a'.repeat(64),quote:excerpt}]},
    {key:'shows',title:'Upcoming shows',coverage:'search_match',source_ids:['artist-web:'+'b'.repeat(64)],findings:[]},
    {key:'merch',title:'Merchandise',coverage:'no_matches',source_ids:[],findings:[]},
    {key:'videos',title:'Performance videos',coverage:'unavailable',source_ids:[],findings:[]}
  ],next_steps:[
    {label:'Read the release or news details at the source.',source:'artist-web:'+'a'.repeat(64)},
    {label:'Check current dates, venue and ticket availability at the source.',source:'artist-web:'+'b'.repeat(64)}
  ],limitations:['These public sources were checked at the stated time. Dates, availability and prices can change.',
    'Search-only links are leads; their page contents were not verified.']};
entries.set('initiative:96',structured);
await api.openResult({kind:'initiative',run_id:96});
check(Boolean(byData('research-brief')),'canonical structured brief is rendered');
equal(reader().querySelectorAll('[data-research-section]').length,4,'all requested artist areas remain visible');
check(reader().querySelector('[data-research-section="news"]').textContent.includes('Page excerpt checked'),'read coverage is explicit');
equal(reader().querySelector('blockquote').querySelector('p').textContent,excerpt,'exact canonical quote is retained');
equal(reader().querySelector('blockquote').querySelector('a').href,'https://example.test/a','quote link is bound to its safe source');
check(reader().querySelector('[data-research-section="shows"]').textContent.includes('Page contents were not verified'),'search-only area does not claim reading');
check(reader().querySelector('[data-research-section="merch"]').textContent.includes('No eligible public sources'),'missing area has honest no-matches state');
check(reader().querySelector('[data-research-section="videos"]').textContent.includes('Search was unavailable'),'unavailable area stays distinct from no-matches');
equal(byData('research-next-steps').querySelectorAll('a').map(item=>item.href),['https://example.test/a','https://example.test/b'],'useful next steps only navigate exact safe sources');
equal(reader().querySelectorAll('blockquote').length,1,'legacy draft is not duplicated alongside structured quotes');
const originalBrief=copy(structured.brief);
for(const mutate of [
  brief=>{brief.sections[0].source_ids=['artist-web:'+'f'.repeat(64)];},
  brief=>{brief.next_steps[0].source='artist-web:'+'f'.repeat(64);},
  brief=>{brief.subject='Different artist';},
  brief=>{brief.checked_at='2026-11-27T12:00:00Z';},
  brief=>{brief.sections[0].findings[0].quote='A claim that was never present in the canonical draft.';},
  brief=>{brief.sections[1].findings=[{source:'artist-web:'+'b'.repeat(64),quote:excerpt}];}
]) {
  structured.brief=copy(originalBrief);mutate(structured.brief);
  await api.openResult({kind:'initiative',run_id:96});
  equal(Boolean(byData('research-brief')),false,'invalid structured scope/source/quote is not rendered');
  check(reader().textContent.includes('Public source excerpts for Structured artist'),'valid legacy body remains available after optional brief rejection');
}
structured.brief=copy(originalBrief);structured.sources[0].url='javascript:alert(1)';
await api.openResult({kind:'initiative',run_id:96});
equal(Boolean(byData('research-brief')),false,'brief cannot cite unsafe source filtered from public source list');
equal(reader().querySelectorAll('a').every(link=>link.href.startsWith('https:')),true,'no unsafe brief source or next step becomes clickable');
structured.sources[0].url='https://example.test/a';structured.brief.sections[0].findings=[];
await api.openResult({kind:'initiative',run_id:96});
check(reader().textContent.includes('No source quote is available in this brief'),'read page without retained quote is reported honestly');
api.close();

entries.set('initiative:99',result(9,{reference:{kind:'initiative',run_id:99},title:'No matching public evidence',status:'no_matches',
  sources:[],body:'No eligible public sources were found.',capabilities:{save:false,followup:false}}));
await api.openResult({kind:'initiative',run_id:99});
check(reader().textContent.includes('No eligible public sources were found.'),'no-matches is useful and honest');
equal(reader().querySelectorAll('a').length,0,'no-matches invents no citations');
equal(Boolean(control('Save for later')),false,'server capability can make read-only result');
equal(Boolean(control('Remind me')),false,'server follow-up capability is honored');
entries.set('initiative:98',result(8,{reference:{kind:'initiative',run_id:98},sources:[source('artist','a','page_excerpt','http://insecure.test')]}));
await api.openResult({kind:'initiative',run_id:98});
equal(reader().textContent,'','read-complete without safe source evidence is rejected');
api.close();

entries.set('reminder:45',result(5,{reference:{kind:'reminder',reminder_id:45},title:'Earlier reminder research',
  capabilities:{save:true,followup:false}}));
await api.openResult({kind:'reminder',reminder_id:45},{resultHash:'5'.repeat(64)});
check(reader().textContent.includes('Earlier reminder research'),'due reminder opens opaque authorized retained result');
equal(Boolean(control('Remind me')),false,'existing reminder does not offer duplicate follow-up');
await click('Save for later');
equal(last('save').input.reference,{kind:'reminder',reminder_id:45},'explicit save can reuse canonical reminder provenance');
equal(entries.get('reminder:45').saved.saved,true,'explicit reminder-result bookmark acknowledged');
api.close();

// Follow-through uses the exact selected research and the existing guarded
// composer. Reading a report or displaying its actions never starts a turn.
const followupWrites={saved:saveReceipts.size,reminders:reminderWrites};
const initialFollowups=requests.filter(item=>item.input.action==='followup').length;
await api.openResult({kind:'initiative',run_id:8});
const staleAsk=control('Ask a follow-up');
await api.openResult({kind:'initiative',run_id:7});const beforeStale=requests.length;staleAsk.click();await tick();
equal(requests.length,beforeStale,'an action removed with its old report cannot act on a newly selected result');
await api.openResult({kind:'initiative',run_id:8});
check(Boolean(control('Ask a follow-up'))&&Boolean(control('Show videos'))&&Boolean(control('Explore artist')),'artist reader exposes useful explicit follow-through');
equal(requests.filter(item=>item.input.action==='followup').length,initialFollowups,'rendering follow-through does not request it');
input.value='Keep my existing question';
await click('Show videos');
equal(last('followup').input,{csrf_token:'fixture',agent_id:7,conversation_id:42,action:'followup',reference:{kind:'initiative',run_id:8},result_hash:'8'.repeat(64),intent:'videos'},'video follow-through pins exact result/hash/current Chat');
check(reader().textContent.includes('No eligible prepared videos'),'absent prepared videos have an honest fallback');
check(Boolean(control('Find videos in Chat')),'fallback clearly asks to find videos in Chat');
equal(stagedQuestions.length,0,'Show videos does not stage or send a new provider request');
equal(input.value,'Keep my existing question','video fallback preserves the composer');
await click('Find videos in Chat');
equal(stagedQuestions.length,0,'existing draft blocks question replacement');
check(reader().textContent.includes('Your Chat draft is kept'),'preserved draft has a clear next step');
const beforeAdd=requests.length;
input.value='';await click('Find videos in Chat');
equal(requests.length,beforeAdd+1,'Add question reauthorizes instead of using a cached prompt');
equal(last('followup').input.intent,'videos','retry retains exact intended follow-through');
equal(stagedQuestions.length,1,'explicit Add uses the existing composer staging bridge');
check(input.value.includes('Artist 8')&&input.value.includes('2026-11-28T12:00:00Z')&&input.value.includes('https://example.test/a'),'staged question retains exact dated evidence and source');
equal(thread.dataset.view,'chat','successful staging returns to the Chat composer');
check(panel.hidden&&document.activeElement===input,'staging clears the reader and focuses the existing composer');

input.value='';await api.openResult({kind:'initiative',run_id:8});
await click('Ask a follow-up');
equal(stagedQuestions.length,2,'explicit Ask can stage directly into an empty current composer');
check(panel.hidden,'successful Ask leaves no stale reader copy');
input.value='';await api.openResult({kind:'initiative',run_id:8});busy=true;
await click('Ask a follow-up');
equal(stagedQuestions.length,2,'busy Chat blocks staging without losing the proposed question');
check(Boolean(byData('research-followup-draft')),'busy Chat keeps a reviewable question');busy=false;
voiceBusy=true;await click('Add question to Chat');
equal(stagedQuestions.length,2,'active voice keeps its existing composer ownership');voiceBusy=false;
await click('Add question to Chat');equal(stagedQuestions.length,3,'question can be deliberately added after voice finishes');

input.value='';await api.openResult({kind:'initiative',run_id:8});delay='followup';
control('Ask a follow-up').click();await tick();
check(Boolean(release),'follow-up is pending before newer composer interaction');
input.value='A question typed while the request was pending';input.focus();dispatch('keydown');release();await tick();
equal(stagedQuestions.length,3,'late follow-up cannot replace newer composer text');
check(document.activeElement===input,'late follow-up does not steal the newer composer focus');
equal(input.value,'A question typed while the request was pending','newer draft survives late response');

nativeArtist=true;await click('Explore artist');
equal(byData('research-artist-link').href,'https://research.test/verified-artist','canonical native provenance yields an exact same-origin profile link');
equal(byData('research-artist-link').rel,'noopener noreferrer','profile opens without replacing the source Chat');
equal(input.value,'A question typed while the request was pending','artist browsing preserves the draft');
nativeArtist=false;await click('Explore artist');
check(reader().textContent.includes('no verified native artist profile'),'missing canonical artist is explained');
equal(Boolean(byData('research-artist-link')),false,'fallback does not guess an artist URL from its name');
check(Boolean(control('Explore in Chat')),'non-native artist offers a sourced reviewable exploration question');

preparedVideos=true;await click('Show videos');
const videoLinks=reader().querySelectorAll('[data-research-video-link]');
equal(videoLinks.map(link=>link.href),['https://www.youtube.com/watch?v=abcdefghijk','https://www.youtube.com/watch?v=lmnopqrstuv'],'prepared videos retain exact canonical watch destinations');
check(reader().textContent.includes('Prepared <performance>'),'video title is plain text');
equal(reader().querySelectorAll('iframe').length+reader().querySelectorAll('video').length,0,'Show videos does not create playback');
check(reader().textContent.includes('Prepared links available until'),'prepared availability expiry is visible');
check(reader().textContent.includes('Based on research checked'),'action preserves the research age');
const beforeExpired=requests.length;clock+=61000;let prevented=false;
videoLinks[0].emit('click',{preventDefault(){prevented=true;}});
check(prevented,'an expired prepared link does not open');
check(reader().textContent.includes('prepared video links expired'),'expiry has a truthful recovery');
equal(requests.length,beforeExpired,'expiry does not silently fetch or search');
await click('Check videos again');check(Boolean(byData('research-video-link')),'explicit refresh rechecks prepared video availability');
preparedVideos=false;

await api.openResult({kind:'chat',message_id:90});
equal(Boolean(control('Explore artist')),false,'topic research never implies an artist identity');
check(Boolean(control('Ask a follow-up'))&&Boolean(control('Show videos')),'topic research still has relevant follow-through');
await api.openResult({kind:'reminder',reminder_id:45});await click('Show videos');
equal(last('followup').input.reference,{kind:'reminder',reminder_id:45},'retained reminder follow-through keeps its opaque exact reference');
equal(Boolean(control('Remind me')),false,'source-bound questions do not change timed-reminder semantics');

for(const [label,mutate] of [
  ['owner',value=>{value.owner_user_id=12;}],['Agent',value=>{value.agent_id=8;}],['Chat',value=>{value.conversation_id=57;}],
  ['reference',value=>{value.reference={kind:'initiative',run_id:9};}],['hash',value=>{value.result_hash='f'.repeat(64);}],
  ['kind',value=>{value.kind='topic';}],['title',value=>{value.title='Different source';}],
  ['date',value=>{value.checked_at='2026-11-27T12:00:00Z';}],['intent',value=>{value.intent='artist';}],
  ['mode',value=>{value.mode='unknown';}],['oversized question',value=>{value.prompt='x'.repeat(8001);}],
]) {
  await api.openResult({kind:'initiative',run_id:8});followupTransform=value=>{mutate(value);return value;};
  await click('Show videos');followupTransform=null;
  equal(reader().textContent,'','mismatched '+label+' follow-through removes private source content');
  check(panel.textContent.includes('no longer available'),'mismatched '+label+' is explicit and cannot stage');
}
for(const [label,mutate] of [
  ['external artist',value=>{value.artist.url='https://other.test/verified-artist';}],
  ['script artist',value=>{value.artist.url='javascript:alert(1)';}],
  ['missing canonical artist ID',value=>{value.artist.artist_user_id=0;}],
]) {
  nativeArtist=true;await api.openResult({kind:'initiative',run_id:8});followupTransform=value=>{mutate(value);return value;};
  await click('Explore artist');followupTransform=null;nativeArtist=false;
  equal(reader().textContent,'',label+' is rejected without a clickable destination');
}
for(const [label,mutate] of [
  ['wrong video',value=>{value.videos[0].url='https://www.youtube.com/watch?v=xxxxxxxxxxx';}],
  ['external host',value=>{value.videos[0].url='https://unrelated.test/watch?v=abcdefghijk';}],
  ['duplicate identity',value=>{value.videos[1]=copy(value.videos[0]);}],
  ['expired availability',value=>{value.video_expires_at=new Date(clock-1000).toISOString();}],
  ['too many videos',value=>{value.videos=Array(7).fill(value.videos[0]);}],
  ['missing channel text',value=>{delete value.videos[0].channel_title;}],
]) {
  preparedVideos=true;await api.openResult({kind:'initiative',run_id:8});followupTransform=value=>{mutate(value);return value;};
  await click('Show videos');followupTransform=null;preparedVideos=false;
  equal(reader().textContent,'',label+' prepared response is rejected before rendering links');
}
await api.openResult({kind:'initiative',run_id:8});loss='followup';await click('Show videos');
check(reader().textContent.includes('Artist 8'),'temporary follow-through transport failure keeps the current report');
check(Boolean(control('Retry')),'temporary follow-through failure has an explicit retry');
const retryBody=last('followup').body;await click('Retry');equal(last('followup').body,retryBody,'read-only retry preserves exact result and intent');
await api.openResult({kind:'initiative',run_id:8});failStatus=409;await click('Ask a follow-up');
equal(reader().textContent,'','changed source/hash clears the report and proposal');
await api.openResult({kind:'initiative',run_id:8});delay='followup';control('Show videos').click();await tick();
dispatch('stonefellow:chat-context-changing');cid=77;release();await tick();
check(panel.hidden&&reader().textContent==='','late follow-through after Chat change stays redacted');cid=42;
await api.openResult({kind:'initiative',run_id:8});delay='followup';control('Show videos').click();await tick();
participant={id:1};dispatch('vp3:participant-selection-changed');release();await tick();
check(panel.hidden&&reader().textContent==='','late follow-through after participant change stays redacted');participant=null;
await api.openResult({kind:'initiative',run_id:8});delay='followup';control('Show videos').click();await tick();
window.STONEFELLOW_CHAT.userId=12;release();await tick();
check(panel.hidden&&reader().textContent==='','changed account without an event still rejects follow-through');window.STONEFELLOW_CHAT.userId=11;
equal({saved:saveReceipts.size,reminders:reminderWrites},followupWrites,'all reader follow-through leaves Saved and timed reminders unchanged');
equal(stagedQuestions.length,3,'failed/mismatched/browsing follow-through never stages a hidden question');
input.value='';api.close();

const shipped=await fs.readFile(new URL('../chat-media-research-v1.js',import.meta.url),'utf8');
async function deepLink(url,{change=false,wrongCurrent=false,preserved=null}={}) {
  const localBody=new Element('body'),localThread=new Element('section');localThread.id='chatThread';localThread.dataset.view='chat';localBody.append(localThread);
  const events={};let restored=false,localCid=wrongCurrent?77:42;
  const localDispatch=(name,detail={})=>{for(const fn of events[name]??[])fn({type:name,detail});};
  const localDocument={createElement:tag=>new Element(tag),getElementById:id=>localBody.all(el=>el.id===id)[0]??null,
    querySelector:selector=>localBody.querySelector(selector),querySelectorAll:selector=>localBody.querySelectorAll(selector)};
  const replacements=[];
  const localWindow={VP3_MEDIA_RESEARCH_V1:copy(cfg),STONEFELLOW_CHAT:copy(window.STONEFELLOW_CHAT),
    history:{state:null,replaceState:(_state,_title,path)=>replacements.push(path)},
    addEventListener:(name,fn)=>{(events[name]??=[]).push(fn);},
    STONEFELLOW_CHAT_CONTINUITY:{agentId:()=>7,conversationId:()=>localCid,isReady:()=>restored,isRestoring:()=>!restored,isBusy:()=>!restored,
      mediaResearchDestination:()=>preserved,consumeMediaResearchDestination:()=>{preserved=null;},
      showResearchCanvasView:()=>{localThread.dataset.view='research';localDispatch('vp3:chat-canvas-view-changed');},
      showChatView:()=>{localThread.dataset.view='chat';localDispatch('vp3:chat-canvas-view-changed');}}};
  const start=requests.length;
  vm.runInNewContext(shipped,{...sandbox,window:localWindow,document:localDocument,location:new URL(url)});
  equal(requests.length,start,'deep link waits for canonical initial restoration');
  localDispatch('stonefellow:chat-context-changing',{initialRestore:true});
  if(change){preserved=null;localDispatch('stonefellow:chat-context-changing',{initialRestore:false});}
  restored=true;localDispatch('vp3:chat-context-ready');await tick();
  const opened=requests.slice(start);
  localDispatch('vp3:chat-context-ready');await tick();
  equal(requests.length,start+opened.length,'deep link is consumed once');
  localWindow.VP3MediaResearchV1.close();
  return {opened,replacements};
}
const linked=await deepLink('https://research.test/chat.php?agent=7&conversation_id=42&media_research_run=10');
equal(linked.opened.map(item=>item.input.reference),[{kind:'initiative',run_id:10}],'report route opens exact ready/private run');
check(!linked.replacements[0].includes('media_research_run'),'consumed route cannot repeat after refresh');
equal(linked.opened.every(item=>item.input.action==='read'),true,'route only reads research');
equal((await deepLink('https://research.test/chat.php?agent=7&conversation_id=42&media_research_run=10',{change:true})).opened.length,0,'manual context change cancels bootstrap route');
equal((await deepLink('https://research.test/chat.php?agent=8&conversation_id=42&media_research_run=10')).opened.length,0,'deep link rejects different Agent');
equal((await deepLink('https://research.test/chat.php?agent=7&conversation_id=42&media_research_run=10',{wrongCurrent:true})).opened.length,0,'deep link cannot open from another Chat');
equal((await deepLink('https://research.test/chat.php?agent=7&conversation_id=42&media_research_run=1e2')).opened.length,0,'deep link rejects noncanonical run ID');
equal((await deepLink('https://research.test/chat.php?agent=7&conversation_id=42&media_research_run=10&media_research_run=11')).opened.length,0,'duplicate deep-link selectors are rejected');
const deferred=await deepLink('https://research.test/chat.php?agent=7&media_research_run=10',
  {preserved:{runId:10,conversationId:42,agentId:7}});
equal(deferred.opened.map(item=>item.input.reference),[{kind:'initiative',run_id:10}],'deferred module consumes canonical destination after Chat strips URL conversation');

// Execute the production desktop rail too: a ready private result must be
// reachable before Chat delivery, while keeping the existing expiry/scope gates.
{
  let railDocument,now=Date.now(),sequence=0,participant=null,opened=0;
  class RailElement extends Element {
    get nextSibling() { return this.parentNode?.children[this.parentNode.children.indexOf(this)+1]??null; }
    insertBefore(child,before) {
      if(!before)return this.append(child);
      child.remove();child.parentNode=this;this.children.splice(this.children.indexOf(before),0,child);
    }
    contains(child) { while(child){if(child===this)return true;child=child.parentNode;}return false; }
    toggleAttribute(key,on) { if(on)this.setAttribute(key,'');else this.removeAttribute(key); }
    querySelector(selector) {
      if(selector.startsWith(':scope > #'))return this.children.find(child=>child.id===selector.slice(':scope > #'.length))??null;
      return super.querySelector(selector);
    }
    focus() { railDocument.activeElement=this; }
  }
  const railBody=new RailElement('body'),desktopRail=new RailElement('aside'),settings=new RailElement('div'),composer=new RailElement('textarea');
  desktopRail.id='sfOnlineRailV109';settings.id='sfChatSettingsRailSlotV132';composer.id='chatInput';
  desktopRail.append(settings);railBody.append(desktopRail,composer);
  railDocument={body:railBody,activeElement:null,createElement:tag=>new RailElement(tag),createElementNS:(_ns,tag)=>new RailElement(tag),
    getElementById:id=>railBody.all(child=>child.id===id)[0]??null,querySelector:selector=>railBody.querySelector(selector),addEventListener(){}};
  const railEvents={},railTimers=new Map();
  const railWindow={matchMedia:()=>({matches:false,addEventListener(){}}),
    addEventListener:(type,fn)=>{(railEvents[type]??=[]).push(fn);},
    dispatchEvent:event=>{for(const fn of railEvents[event.type]??[])fn(event);},
    VP3ParticipantContinuity:{selectedContext:()=>participant}};
  vm.runInNewContext(await fs.readFile(new URL('../chat-specialist-rail-v1.js',import.meta.url),'utf8'),{
    window:railWindow,document:railDocument,Event,Date:class extends Date{static now(){return now;}},
    MutationObserver:class{observe(){}disconnect(){}},
    setTimeout:(fn,delay)=>{const id=++sequence;railTimers.set(id,{fn,delay});return id;},clearTimeout:id=>railTimers.delete(id)
  });
  const rail=railWindow.VP3ChatSpecialists,key='research:27';
  const resultOptions=()=>({type:'research',state:'ready',label:'Research Specialist',title:'Private ready result',
    status:'Research is ready to open',desktop:true,desktopResult:true,expiresAt:now+10000,
    viewLabel:'Open result',onView:()=>{opened++;}});
  const button=()=>railBody.querySelector('[data-chat-specialist="research:27"]');
  rail.update(key,resultOptions());
  check(button()?.isConnected&&!button().hidden,'ready private research has a visible desktop result control');
  check(desktopRail.children.at(-1)===settings,'result rail keeps the existing settings slot after it');
  equal(opened,0,'ready result never opens automatically');
  equal(rail.snapshot().length,0,'ready result does not claim a running specialist');
  equal(rail.snapshot({includeResults:true})[0]?.state,'ready','ready result remains available to result-aware surfaces');
  equal(rail.view(key),true,'ready result accepts an explicit Open result');
  equal(opened,1,'explicit result action invokes its exact handler once');
  rail.remove(key);
  for(const invalid of [{desktopResult:false},{onView:null},{expiresAt:0},{expiresAt:now},{desktop:false},{state:'failed'}]){
    rail.update(key,{...resultOptions(),...invalid});
    equal(Boolean(button()?.isConnected&&!button().hidden),false,'desktop result retains explicit handler, freshness and eligible-state gates');
    rail.remove(key);
  }
  rail.update(key,{...resultOptions(),state:'completed'});
  check(button()?.isConnected&&!button().hidden,'completed results retain their existing desktop control');
  rail.remove(key);
  rail.update(key,resultOptions());now+=10001;
  equal(rail.view(key),false,'expired result cannot invoke its handler');
  equal(opened,1,'expiry does not open a result');
  for(const timer of [...railTimers.values()])timer.fn();
  equal(rail.snapshot({includeResults:true}).length,0,'expiry removes the result from every rail projection');
  equal(button(),null,'expired result is removed from the DOM');
  rail.update(key,resultOptions());participant={participant_id:9};
  railWindow.dispatchEvent(new Event('vp3:participant-selection-changed'));
  equal(button(),null,'participant selection removes the private result control');
  rail.update(key,resultOptions());
  equal(rail.snapshot({includeResults:true}).length,0,'late private update is rejected in participant context');
  participant=null;rail.update(key,resultOptions());
  railWindow.dispatchEvent(new Event('pagehide'));rail.update(key,resultOptions());
  equal(button(),null,'page cleanup rejects a late result until a new page context is active');
}
console.log('MEDIA_RESEARCH_CLIENT_V1=PASS ('+checks+' checks)');
