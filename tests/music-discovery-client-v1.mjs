import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';

// Execute the shipped controller. HTTP/database authority and native geometry
// are exercised separately against the actual PHP/Chat/Profile fixtures.
class Node {
  constructor(tag, document) { this.tag=tag;this.document=document;this.children=[];this.dataset={};this.attributes={};this.events={};this.ownText='';this.className='';this.hidden=false;this.disabled=false; }
  get textContent(){return this.ownText+this.children.map(child=>child.textContent).join('');}
  set textContent(value){this.ownText=String(value);this.replaceChildren();}
  get isConnected(){return this.tag==='body'||Boolean(this.parentNode?.isConnected);}
  append(...items){for(const item of items){item.remove();item.parentNode=this;this.children.push(item);}}
  remove(){if(this.parentNode){this.parentNode.children=this.parentNode.children.filter(item=>item!==this);this.parentNode=null;}}
  replaceChildren(...items){for(const item of [...this.children])item.remove();this.append(...items);}
  setAttribute(key,value){this.attributes[key]=String(value);}
  getAttribute(key){return this.attributes[key]??null;}
  addEventListener(key,callback){(this.events[key]??=[]).push(callback);}
  click(){if(!this.disabled)for(const callback of this.events.click||[])callback({target:this,preventDefault(){}});}
  all(match){return [...(match(this)?[this]:[]),...this.children.flatMap(item=>item.all(match))];}
  matches(selector){
    if(selector.startsWith('.'))return this.className.split(' ').includes(selector.slice(1));
    const data=/^\[data-([a-z-]+)\]$/.exec(selector);
    if(data)return Object.hasOwn(this.dataset,data[1].replace(/-([a-z])/g,(_,char)=>char.toUpperCase()));
    return this.tag===selector;
  }
  querySelector(selector){return this.all(item=>item!==this&&item.matches(selector))[0]||null;}
  querySelectorAll(selector){return this.all(item=>item!==this&&item.matches(selector));}
  closest(selector){return this.matches(selector)?this:this.parentNode?.closest(selector)||null;}
  contains(child){return child===this||this.children.some(item=>item.contains(child));}
  focus(){this.document.activeElement=this;} scrollIntoView(){this.scrollCalls=(this.scrollCalls||0)+1;}
}
const source=await fs.readFile(new URL('../assets/js/music-discovery-v1.js',import.meta.url),'utf8');
const clone=value=>JSON.parse(JSON.stringify(value));
const chosen={kind:'result',result_id:'a'.repeat(32),revision:'b'.repeat(64),index:0};
const scope={owner_user_id:11,agent_id:7,conversation_id:43};
const artist={kind:'vp3_artist',workspace_id:330,artist_user_id:21,name:'Canyon <script>Music</script>',profile_url:'/canyon'};
const album={id:101,title:'Winter <img src=x> songs',release_date:'2026-11-01',cover_url:'/content-image.php?type=artist_album&id=101',profile_url:'/canyon?music_album=101#music-album-101'};
const recording={catalog_track_id:201,recording_id:'recording-201',source_id:'1001',title:'First <script>song</script>',album,
  duration_seconds:185,track_number:3,genre:'Ambient',cover_url:null,native_revision:'d'.repeat(64),available:true,reason:null,
  profile_url:'/canyon?music_track=201#music-track-201',track_url:'/track.php?id=1001',audio_url:'/media.php?track=1001&type=audio'};
const empty=()=>({items:[],next_after:null,has_more:false,scanned:0});
const page=items=>({items:clone(items),next_after:null,has_more:false,scanned:items.length});
const payload={...scope,result_id:chosen.result_id,revision:chosen.revision};
const originItem={source:'vp3',source_id:'1001',title:'Original selected song',available:true};
const deferred=()=>{let resolve;const promise=new Promise(done=>{resolve=done;});return {promise,resolve};};
const settle=async()=>{for(let index=0;index<6;index++)await new Promise(resolve=>setImmediate(resolve));};
let checks=0;
const check=(value,message)=>{assert.ok(value,message);checks++;};
const equal=(actual,expected,message)=>{assert.deepEqual(clone(actual),clone(expected),message);checks++;};

function world(options={}){
  const document={hidden:false,activeElement:null,events:{},createElement(tag){return new Node(tag,this);},
    addEventListener(key,callback){(this.events[key]??=[]).push(callback);}};
  document.body=new Node('body',document);
  const events={},requests=[],plays=[],staged=[],openedResearch=[];
  let cid=43,participant=null,composer='',handler=null,sourceCurrent=true,refreshes=0;
  const config={endpoint:'/api/music-discovery-v1.php',csrf:'fixture',userId:11,agentId:7};
  const window={VP3_MUSIC_DISCOVERY_V1_CONFIG:config,STONEFELLOW_CHAT:{userId:11,agentId:7,csrf:'fixture'},
    VP3ParticipantContinuity:{selectedContext:()=>participant},
    STONEFELLOW_CHAT_CONTINUITY:{conversationId:()=>cid,stageSpecialistPrompt(draft,expected){
      if(expected!==cid||composer&&composer!==draft)return false;composer=draft;staged.push(draft);return true;
    },applyMediaPlayback:async(action,host,bridge)=>{check(bridge.musicChat===true&&bridge.current(),'Play passes the existing current-scoped Player bridge');plays.push({action,host});return true;},showPlayerView:()=>{}},
    VP3MediaResearchV1:{openResult:async(reference,settings)=>{openedResearch.push({reference,settings});return true;}},
    addEventListener:(key,callback)=>(events[key]??=[]).push(callback)};
  const response=(value,status=200)=>({ok:status>=200&&status<300,status,json:async()=>clone(value)});
  const envelope=input=>({ok:true,protocol:'vp3_music_discovery_v1',...scope,checked_at:'2026-11-28T12:00:00Z',
    origin:{selection:clone(input.selection),source:options.item?.source||'vp3',source_id:options.item?.source_id||'1001',title:'Original selected song',
      catalog_track_id:options.item?.source==='youtube'?null:201,
      track_url:options.item?.source==='youtube'?'https://www.youtube.com/watch?v='+options.item.source_id:'/track.php?id=1001'},
    artist:clone(artist)});
  const standard=input=>{
    const base=envelope(input);
    if(input.action==='read')return {...base,view:input.view,status:'available',reason:null,album:input.view==='album'?{...clone(album),id:input.album_id||101}:null,
      albums:page([album]),recordings:page([recording]),capabilities:{play:true,ask:true,research:true}};
    if(input.action==='prompt')return {...base,draft:'Research Canyon Music from https://vp3.test/canyon. Include dates and sources.',requires_send:true,reason:null};
    if(input.action==='play')return {...base,item:clone(recording),media_playback:{...scope,type:'media_playback',operation:'play',track_id:1001,proof:'e'.repeat(64),expires_at:9999999999}};
    if(input.action==='research')return {...base,items:[],next_cursor:'next-exact-artist-page',has_more:true,scanned:10,reason:'No matching artist research in this segment. Earlier results are available.'};
    throw new Error('Unexpected action '+input.action);
  };
  const fetch=async(url,settings)=>{
    const input=JSON.parse(settings.body);requests.push({url,settings,input});
    check(url==='https://vp3.test/api/music-discovery-v1.php','All discovery requests use the exact same-origin endpoint');
    check(settings.redirect==='error'&&settings.cache==='no-store'&&settings.credentials==='same-origin','Reads do not follow redirects or use shared cache');
    equal(input.protocol,'vp3_music_discovery_v1','Every request declares its bounded protocol');
    const override=handler?await handler(input):undefined;
    return Number.isInteger(override?.status)?response(override.data,override.status):response(override??standard(input));
  };
  vm.runInNewContext(source,{window,document,fetch,location:{href:'https://vp3.test/chat.php',origin:'https://vp3.test'},URL,
    AbortController,Date,Intl,Map,Set,WeakMap,JSON,Number,Object,Array,String,Promise,Math,queueMicrotask,
    setTimeout,clearTimeout},{filename:'music-discovery-v1.js'});
  const message=document.createElement('article');message.className='message';document.body.append(message);
  const row=document.createElement('li');let selector=clone(options.selection||chosen);const item=clone(options.item||originItem);
  const control=window.VP3_MUSIC_DISCOVERY_V1.attachItem(row,{payload:clone(payload),item,selection:selector,
    current:()=>sourceCurrent,getSelection:()=>selector,onUnavailable:()=>{refreshes++;}});
  message.append(row);
  return {window,document,row,message,control,requests,plays,staged,openedResearch,standard,envelope,
    api:window.VP3_MUSIC_DISCOVERY_V1,
    find:key=>document.body.querySelector('[data-'+key+']'),
    setHandler:value=>{handler=value;},setCid:value=>{cid=value;},setParticipant:value=>{participant=value;},
    setComposer:value=>{composer=value;},composer:()=>composer,sourceCurrent:value=>{sourceCurrent=value;},
    get refreshes(){return refreshes;},get selector(){return selector;},set selector(value){selector=value;},
    emit:key=>{for(const callback of events[key]||[])callback({});},
    visibility(hidden){document.hidden=hidden;for(const callback of document.events.visibilitychange||[])callback({});}
  };
}

{
  const w=world();await settle();
  equal(w.requests.length,0,'Attaching result actions does not browse, research, save, queue or play');
  check(w.find('discovery-explore')&&w.find('discovery-album'),'A native song exposes artist and exact album actions');
  w.find('discovery-explore').click();await settle();
  check(w.find('music-discovery'),'A row assembled before attachment can open the discovery panel');
  equal(w.requests[0].input.selection,chosen,'The exact original result/revision/index is carried to the service');
  check(w.find('music-discovery').textContent.includes(artist.name),'Artist text is rendered literally');
  check(!w.document.body.querySelector('script'),'Untrusted names do not create HTML');
  equal(w.plays.length,0,'Artist browse does not call Player');
  equal(w.staged.length,0,'Artist browse does not change the composer');
  w.find('discovery-view-album').click();await settle();
  equal(w.requests.at(-1).input.album_id,101,'Album browse uses the returned exact native album ID');
  check(w.find('music-discovery').textContent.includes(album.title),'The selected album is rendered');
  w.find('discovery-play').click();await settle();
  equal(w.plays.length,1,'Only explicit Play invokes Player');
  check(w.find('discovery-show-player').closest('[data-discovery-track-id]'),'The existing Player destination stays beside the selected recording');
  equal(w.requests.at(-1).input.native_revision,recording.native_revision,'Play sends the observed exact native revision');
  equal(w.requests.at(-1).input.album_id,101,'Album Play preserves its album constraint');
  check(w.plays[0].host===w.message,'The existing origin message hosts playback');
  w.find('discovery-close').click();
  check(!w.find('music-discovery'),'Back to song removes the panel');
  check(w.document.activeElement===w.find('discovery-explore'),'Back to song restores its exact origin control focus');
}
{
  const w=world();await settle();w.setComposer('My unsent existing draft');
  w.find('discovery-explore').click();await settle();w.find('discovery-ask').click();await settle();
  equal(w.composer(),'My unsent existing draft','Preparing a question preserves the existing composer draft');
  check(w.find('discovery-draft').textContent.includes('https://vp3.test/canyon'),'The proposed question retains its source for review');
  const panel=w.find('music-discovery');
  check(panel.children.indexOf(w.find('discovery-draft').parentNode)<panel.children.indexOf(panel.querySelector('.vp3-discovery-body')),'The prepared question and retry action stay above the long album/recording lists');
  equal(w.staged.length,0,'A conflicting draft is never sent or overwritten');
  w.setComposer('');w.find('discovery-use-question').click();await settle();
  equal(w.requests.filter(row=>row.input.action==='prompt').length,2,'An explicit later staging action checks current source authority again');
  equal(w.staged.length,1,'Explicit use stages the source-aware question after the prior draft is clear');
  equal(w.requests.filter(row=>!['read','prompt'].includes(row.input.action)).length,0,'Question staging never creates research, saves or messages');
}
{
  const w=world();w.setHandler(input=>{
    if(input.action!=='read')return;
    const value=w.standard(input);
    value.albums={items:[],has_more:true,next_after:input.albums_after===0?200:400,scanned:200};
    value.recordings=empty();return value;
  });
  await settle();w.find('discovery-explore').click();await settle();
  check(w.find('discovery-more-albums'),'An empty filtered album page retains continuation');
  w.find('discovery-more-albums').click();await settle();
  equal(w.requests.at(-1).input.albums_after,200,'Album cursor uses last scanned ID rather than displayed count');
  w.find('discovery-previous-albums').click();await settle();
  equal(w.requests.at(-1).input.albums_after,0,'Previous album page returns to the exact earlier cursor');
}
{
  const w=world();await settle();w.find('discovery-explore').click();await settle();w.find('discovery-research').click();await settle();
  check(w.find('discovery-more-research'),'Empty exact-artist research page retains its opaque continuation');
  const result={protocol:'vp3_media_research_v1',...scope,kind:'artist',title:'Canyon recent releases',body:'Earlier sourced findings with a release date and current source links.',
    checked_at:'2026-11-20T12:00:00Z',reference:{kind:'saved',id:'f'.repeat(32)},result_hash:'0'.repeat(64),sources:[{url:'https://artist.test/news'}],saved:{saved:true}};
  w.setHandler(input=>input.action==='research'?{...w.envelope(input),items:[result],next_cursor:null,has_more:false,scanned:1,reason:null}:undefined);
  w.find('discovery-more-research').click();await settle();
  equal(w.requests.at(-1).input.cursor,'next-exact-artist-page','Research continuation remains opaque');
  check(w.find('discovery-research-result').textContent.includes('Researched'),'Research age is visible beside its findings');
  check(w.find('discovery-research-result').textContent.includes('Saved for later'),'Saved research remains distinguishable');
  w.find('discovery-open-research').click();await settle();
  equal(w.openedResearch,[{reference:result.reference,settings:{resultHash:result.result_hash}}],'Research opens the existing canonical reader with exact result/hash');
}
{
  const w=world();await settle();w.find('discovery-explore').click();await settle();
  w.setHandler(input=>input.action==='read'?{...w.standard(input),status:'unavailable',album:null,recordings:empty(),reason:'This exact album is no longer available.'}:undefined);
  w.find('discovery-view-album').click();await settle();
  check(w.find('music-discovery').textContent.includes('This exact album is no longer available'),'Unavailable album is explicitly explained');
  check(!w.find('discovery-play'),'An unavailable exact album does not substitute another recording');
  check(w.find('discovery-back-artist'),'Unavailable album retains an explicit artist destination');
}
for(const status of [401,403,404,409,410]){
  const w=world();await settle();w.find('discovery-explore').click();await settle();
  w.setHandler(()=>({status,data:{ok:false,message:'Current selection unavailable'}}));
  w.find('discovery-refresh').click();await settle();
  check(!w.find('music-discovery').textContent.includes(album.title),'Authority/revision '+status+' removes old private discovery rows');
  check(w.find('discovery-refresh-source'),'Authority/revision '+status+' offers current original selection refresh');
  w.find('discovery-refresh-source').click();await settle();equal(w.refreshes,1,'Refresh delegates to the existing music card for '+status);
}
{
  const w=world(),gate=deferred();w.setHandler(async input=>{await gate.promise;return w.standard(input);});
  await settle();w.find('discovery-explore').click();await settle();w.setCid(44);gate.resolve();await settle();
  check(!w.find('music-discovery'),'A delayed old-Chat response withdraws the discovery panel');
  equal(w.plays.length,0,'A delayed response never plays in the new Chat');
}
{
  const w=world(),gate=deferred();w.setHandler(async input=>{await gate.promise;return w.standard(input);});
  await settle();w.find('discovery-explore').click();await settle();w.window.STONEFELLOW_CHAT.userId=12;gate.resolve();await settle();
  check(!w.find('music-discovery'),'A delayed old-account response removes all discovery details');
}
{
  const w=world(),gate=deferred();w.setHandler(async input=>{await gate.promise;return w.standard(input);});
  await settle();w.find('discovery-explore').click();await settle();
  const panel=w.find('music-discovery'),before=panel.scrollCalls;
  const composer=w.document.createElement('textarea');w.document.body.append(composer);composer.focus();
  gate.resolve();await settle();
  check(w.document.activeElement===composer,'A completed browse never steals a newer composer focus');
  equal(panel.scrollCalls,before,'A completed browse does not scroll away from a newer composer interaction');
}
{
  const w=world(),gate=deferred();w.setHandler(async input=>{await gate.promise;return w.standard(input);});
  await settle();w.find('discovery-explore').click();await settle();
  const panel=w.find('music-discovery'),before=panel.scrollCalls;
  for(const callback of w.document.events.wheel||[])callback({});
  gate.resolve();await settle();equal(panel.scrollCalls,before,'A completed browse respects a newer manual scroll');
}
{
  const w=world();await settle();w.find('discovery-explore').click();await settle();w.visibility(true);
  check(!w.find('music-discovery'),'A hidden page discards pending discovery presentation');
  equal(w.requests.length,1,'Returning requires a new explicit discovery action');
}
{
  const sessionSelection={kind:'session',session_id:'1'.repeat(32),revision:3,index:0};
  const w=world({selection:sessionSelection});await settle();w.find('discovery-explore').click();await settle();
  w.selector={...sessionSelection,revision:4,index:1};
  check(w.api.rebindItem(w.row,{payload:clone(payload),item:clone(originItem),selection:w.selector}),'Current session row can rebind an acknowledged revision/index');
  check(w.find('music-discovery').textContent.includes(album.title),'A same-song checkpoint keeps its open discovery panel while listening');
  equal(w.requests.length,1,'Acknowledged same-song rebind does not browse or play automatically');
  w.find('discovery-refresh').click();await settle();equal(w.requests.at(-1).input.selection,w.selector,'A later explicit action uses the exact rebound session selector');
  check(!w.api.rebindItem(w.row,{payload:clone(payload),item:{...originItem,source_id:'1002'},selection:w.selector}),'A different source song cannot inherit the old discovery panel');
  check(!w.find('music-discovery'),'Changed source clears the open discovery panel');
}
{
  const sessionSelection={kind:'session',session_id:'2'.repeat(32),revision:8,index:0};
  const w=world({selection:sessionSelection}),gate=deferred();
  w.setHandler(async input=>{await gate.promise;return w.standard(input);});
  await settle();w.find('discovery-explore').click();await settle();
  w.selector={...sessionSelection,revision:9};
  w.api.rebindItem(w.row,{payload:clone(payload),item:clone(originItem),selection:w.selector});
  gate.resolve();await settle();
  check(w.find('music-discovery'),'Checkpoint during a read keeps the source context open');
  check(!w.find('music-discovery').textContent.includes(album.title),'An in-flight older-selector reply cannot fill the rebound view');
  check(w.find('music-discovery').textContent.includes('Refresh discovery'),'An interrupted older-selector read offers an explicit current refresh');
  const before=w.requests.length;
  check(!w.api.rebindItem(w.row,{payload:clone(payload),item:{...originItem,available:false},selection:w.selector}),'Removed session selection cannot be rebound');
  check(!w.find('music-discovery'),'Removed selection withdraws its private discovery');
  check(!w.find('discovery-explore'),'Removed selection also removes its stale action controls');
  equal(w.requests.length,before,'Withdrawal does not produce background operations');
}
{
  const item={source:'youtube',source_id:'abcdefghijk',title:'Verified performance',available:true};
  const w=world({item});w.setHandler(input=>({...w.standard(input),artist:{kind:'youtube_channel',name:'Channel label',channel_id:null,channel_url:null,
    video_url:'https://www.youtube.com/watch?v=abcdefghijk',reason:'A verified channel identifier is unavailable.'},albums:empty(),recordings:empty(),
    reason:'A verified channel identifier is unavailable.',capabilities:{play:false,ask:true,research:false}}));
  await settle();check(!w.find('discovery-album'),'YouTube does not imply a native album');
  equal(w.find('discovery-explore').textContent,'Explore channel','YouTube and native artist identities have distinct action labels');
  w.find('discovery-explore').click();await settle();
  check(w.find('music-discovery').textContent.includes('verified channel identifier is unavailable'),'Missing channel identity remains explicit');
  const links=w.find('music-discovery').querySelectorAll('a');
  equal(links.map(link=>link.href),['https://www.youtube.com/watch?v=abcdefghijk'],'Only the exact verified video URL is offered when channel identity is absent');
  check(!w.find('discovery-research'),'No name-matched native research is offered for a channel');
}
for(const destination of ['https://www.youtube.com/watch?v=xxxxxxxxxxx','https://unrelated.test/watch?v=abcdefghijk','/track.php?id=1001']){
  const item={source:'youtube',source_id:'abcdefghijk',title:'Verified performance',available:true};
  const w=world({item});w.setHandler(input=>{const value=w.standard(input);value.artist={kind:'youtube_channel',name:'Verified channel title',channel_id:null,channel_url:null,
    video_url:'https://www.youtube.com/watch?v=abcdefghijk',reason:'No verified channel identifier.'};value.origin.track_url=destination;return value;});
  await settle();w.find('discovery-explore').click();await settle();
  check(!w.find('music-discovery').textContent.includes('Verified channel title'),'A YouTube origin cannot substitute '+destination);
}
for(const destination of [null,'https://www.youtube.com/watch?v=abcdefghijk&v=xxxxxxxxxxx','https://www.youtube.com:444/watch?v=abcdefghijk']){
  const item={source:'youtube',source_id:'abcdefghijk',title:'Verified performance',available:true};
  const w=world({item});w.setHandler(input=>{const value=w.standard(input);value.artist={kind:'youtube_channel',name:'Mutated channel title',channel_id:null,channel_url:null,
    video_url:destination,reason:'No verified channel identifier.'};value.origin.track_url=destination;return value;});
  await settle();w.find('discovery-explore').click();await settle();
  check(!w.find('music-discovery').textContent.includes('Mutated channel title'),'Matching malformed origin and artist URLs cannot replace the canonical video '+destination);
}
{
  const w=world();w.setHandler(input=>{const value=w.standard(input);value.origin.track_url='https://www.youtube.com/watch?v=abcdefghijk';return value;});
  await settle();w.find('discovery-explore').click();await settle();
  check(!w.find('music-discovery').textContent.includes(album.title),'Native discovery still rejects an external origin track URL');
}
{
  const initial={kind:'session',session_id:'3'.repeat(32),revision:10,index:0},w=world({selection:initial});
  const old=deferred(),fresh=deferred();
  w.setHandler(async input=>{await(input.selection.revision===10?old.promise:fresh.promise);return w.standard(input);});
  await settle();w.find('discovery-explore').click();await settle();
  w.selector={...initial,revision:11};w.api.rebindItem(w.row,{payload:clone(payload),item:clone(originItem),selection:w.selector});
  w.find('discovery-refresh').click();await settle();old.resolve();await settle();
  check(w.find('discovery-refresh').disabled,'An old discarded read cannot unlock a newer current request');
  equal(w.find('music-discovery').getAttribute('aria-busy'),'true','The newer read keeps truthful busy state after the older reply arrives');
  fresh.resolve();await settle();check(w.find('music-discovery').textContent.includes(album.title),'The current rebound read alone populates the view');
}
{
  const w=world();w.setHandler(input=>({...w.standard(input),artist:null,reason:'This playable song has no canonical artist profile.',albums:empty(),recordings:empty(),
    status:'unavailable',capabilities:{play:false,ask:false,research:false}}));
  await settle();w.find('discovery-explore').click();await settle();
  check(w.find('music-discovery').textContent.includes('no canonical artist profile'),'Legacy playable song explains missing canonical artist');
  check(!w.find('discovery-ask')&&!w.find('discovery-research'),'Legacy identity is not filled by a display-name guess');
  equal(w.find('music-discovery').querySelectorAll('a').map(link=>link.href),['https://vp3.test/track.php?id=1001'],'Legacy selection keeps its exact original recording destination');
}
for(const field of ['owner','origin','url']){
  const w=world();w.setHandler(input=>{
    const value=w.standard(input);
    if(field==='owner')value.owner_user_id=12;
    if(field==='origin')value.origin.selection.index=1;
    if(field==='url')value.artist.profile_url='javascript:alert(1)';
    return value;
  });
  await settle();w.find('discovery-explore').click();await settle();
  check(!w.find('music-discovery')?.textContent.includes(album.title),'Mismatched '+field+' response cannot disclose its items');
}
{
  const w=world();await settle();w.find('discovery-explore').click();await settle();w.emit('vp3:participant-selection-changed');
  check(!w.find('music-discovery')&&!w.find('discovery-explore'),'Participant context change removes scoped discovery controls and details');
}

{
  const w=world();w.setHandler(input=>{
    if(input.action!=='read')return;
    const value=w.standard(input);
    value.recordings={items:[clone(recording)],has_more:true,next_after:input.tracks_after===0?310:input.tracks_after===310?141:310,scanned:25};
    return value;
  });
  await settle();w.find('discovery-album').click();await settle();
  check(w.find('music-discovery').textContent.includes('3. '+recording.title),'Album recordings retain canonical track numbers');
  check(w.find('music-discovery').textContent.includes('Ambient'),'Public genre remains visible');
  w.find('discovery-more-recordings').click();await settle();
  equal(w.requests.at(-1).input.album_id,101,'The first derived album stays pinned for subsequent pages');
  equal(w.requests.at(-1).input.tracks_after,310,'Album continuation carries its last scanned row ID');
  w.find('discovery-more-recordings').click();await settle();
  equal(w.requests.at(-1).input.tracks_after,141,'Album track order can continue to a numerically smaller ID');
  const before=w.requests.length;w.find('discovery-more-recordings').click();await settle();
  equal(w.requests.length,before,'A repeated album cursor cannot loop across reordered catalog pages');
  check(w.find('music-discovery').textContent.includes('Refresh this view'),'A looped continuation asks for a current read');
}
{
  const w=world();w.setHandler(input=>input.action==='prompt'?{...w.envelope(input),draft:'Research this exact artist from /canyon.',requires_send:true,reason:null}:undefined);
  await settle();w.find('discovery-explore').click();await settle();w.find('discovery-ask').click();await settle();
  check(w.composer().includes('Public artist source: https://vp3.test/canyon'),'The staged native question has a resolvable source from the verified current origin');
}
{
  const w=world();w.setHandler(input=>input.action==='research'?{...w.envelope(input),items:Array.from({length:20},(_,index)=>({
    protocol:'vp3_media_research_v1',...scope,kind:'artist',title:'Earlier exact artist research '+index,body:'Dated findings from the exact canonical artist.',
    checked_at:'2026-11-20T12:00:00Z',reference:{kind:'initiative',run_id:index+1},result_hash:'0'.repeat(64),sources:[],saved:{saved:false}
  })),next_cursor:null,has_more:false,scanned:20,reason:null}:undefined);
  await settle();w.find('discovery-explore').click();await settle();w.find('discovery-research').click();await settle();
  equal(w.document.body.querySelectorAll('[data-discovery-research-result]').length,20,'The full canonical20-item research page remains usable');
}

const profileSource=await fs.readFile(new URL('../assets/js/profile-music-discovery-v1.js',import.meta.url),'utf8');
async function profileWorld({arrival='music-track-201',hash='#music-track-201',interrupt=false}={}){
  const events={},frames=[],historyCalls=[];
  const document={readyState:'complete',activeElement:null,events:{},createElement(tag){return new Node(tag,this);},
    addEventListener(key,callback){(this.events[key]??=[]).push(callback);}};
  const body=new Node('body',document),panel=new Node('section',document),target=new Node('article',document),tab=new Node('button',document);
  panel.dataset.profileMusic='';panel.dataset.musicArrival=arrival;panel.hidden=true;target.id='music-track-201';body.append(tab,panel);panel.append(target);
  tab.addEventListener('click',()=>{panel.hidden=false;});
  document.querySelector=selector=>selector==='[data-profile-music]'?panel:selector==='[data-profile-tab="music"]'?tab:null;
  document.getElementById=id=>id===target.id?target:null;
  const location={pathname:'/canyon',search:'?music_track=201',hash};
  const history={state:{kept:'profile-state'},replaceState(state,title,url){historyCalls.push({state,title,url});location.hash=new URL(url,'https://vp3.test').hash;}};
  const window={addEventListener:(key,callback)=>(events[key]??=[]).push(callback)};
  vm.runInNewContext(profileSource,{window,document,location,history,requestAnimationFrame:callback=>frames.push(callback),Promise,Array},
    {filename:'profile-music-discovery-v1.js'});
  if(interrupt)for(const callback of document.events.keydown||[])callback({key:'Tab'});
  await settle();while(frames.length)frames.shift()();
  return {document,panel,target,tab,location,history,historyCalls};
}
{
  const p=await profileWorld();
  check(p.document.activeElement===p.target&&!p.panel.hidden,'Exact public destination activates Music and focuses the canonical recording');
  equal(p.historyCalls,[{state:{kept:'profile-state'},title:'',url:'/canyon?music_track=201'}],'Successful exact arrival consumes only its native anchor while retaining query and history state');
  equal(p.location.hash,'','Later WebKit style updates cannot reapply the consumed exact anchor');
}
{
  const p=await profileWorld({hash:'#product-promotion-abcdef'});
  equal(p.historyCalls.length,0,'Music arrival preserves an unrelated fragment');
}
{
  const p=await profileWorld({interrupt:true});
  check(p.document.activeElement!==p.target,'Arrival does not steal focus after a user keyboard action');
  equal(p.historyCalls.length,0,'Interrupted arrival leaves native navigation untouched');
}
{
  const p=await profileWorld({arrival:'[data-secret]'});
  check(p.document.activeElement!==p.target,'An unknown arrival token never becomes an arbitrary DOM selector');
}

console.log('Music discovery client: '+checks+' checks passed.');
