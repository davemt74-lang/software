import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import {randomUUID} from 'node:crypto';

// Run both shipped controllers. This fixture owns only DOM and transport; the
// actual PHP/SQL/HTTP/browser suites independently prove persisted authority.
class Node {
  constructor(tag) { this.tag=tag;this.children=[];this.dataset={};this.attributes={};this.events={};this.className='';this.ownText='';this.value=''; }
  get textContent() { return this.ownText+this.children.map(child=>child.textContent).join(''); }
  set textContent(text) { this.ownText=String(text);this.replaceChildren(); }
  get isConnected() { return this.tag==='body'||Boolean(this.parentNode?.isConnected); }
  append(...children) { for(const child of children){child.remove();child.parentNode=this;this.children.push(child);} }
  insertBefore(child, before) { child.remove(); const index=this.children.indexOf(before); if(index<0)throw new Error('Unknown reference node');child.parentNode=this;this.children.splice(index,0,child); }
  remove() { if(this.parentNode){this.parentNode.children=this.parentNode.children.filter(child=>child!==this);this.parentNode=null;} }
  replaceChildren(...children) { for(const child of [...this.children])child.remove();this.append(...children); }
  setAttribute(name,value) { this.attributes[name]=String(value); }
  removeAttribute(name) { delete this.attributes[name]; }
  addEventListener(type,callback,options={}) { (this.events[type]??=[]).push({callback,signal:options.signal}); }
  emit(type) { for(const item of this.events[type]??[])if(!item.signal?.aborted)item.callback({target:this,type,preventDefault(){}}); }
  click() { if(!this.disabled)this.emit('click'); }
  all(match) { return [...(match(this)?[this]:[]),...this.children.flatMap(child=>child.all(match))]; }
  matches(selector) {
    if(selector.startsWith('.'))return this.className.split(' ').includes(selector.slice(1));
    const match=/^\[data-([a-z-]+)\]$/.exec(selector);
    if(match)return Object.hasOwn(this.dataset,match[1].replace(/-([a-z])/g,(_,letter)=>letter.toUpperCase()));
    return this.tag===selector;
  }
  querySelector(selector) { return this.all(node=>node!==this&&node.matches(selector))[0]??null; }
  querySelectorAll(selector) { return this.all(node=>node!==this&&node.matches(selector)); }
}
const copy=value=>JSON.parse(JSON.stringify(value));
let checks=0;
const equal=(actual,expected,message)=>{assert.deepEqual(actual,expected,message);checks++;};
const check=(value,message)=>{assert.ok(value,message);checks++;};
const sources=new Map(),receipts=new Map(),requests=[],mutations=[];
let nextId=0,serial=0,loseAction='',delayAction='',delayRelease=null,delayWait=null,denyRead=false;
let delayResolve=null,releaseResolve=null,playlistUnavailable=false;
const id=()=> (++nextId).toString(16).padStart(32,'0');
const baseScope={owner_user_id:11,agent_id:7,conversation_id:42};
const empty=()=>({protocol:'vp3_music_chat_v1',version:1,...baseScope,intent:'session',items:[],coverage:{},
  source:'both',requested_count:0,selection_index:0,bound:true,replayed:true,
  session:{id:null,revision:0,status:'empty',current_index:0,resume_seconds:null,resume_available:false,updated_at:0}});
let saved=empty();
function musicPayload(entries,{automatic=false,intent='show'}={}) {
  const payload={protocol:'vp3_music_chat_v1',version:1,...baseScope,result_id:id(),revision:'a'.repeat(64),intent,
    items:entries.map(([source,source_id])=>({source,source_id,title:source+' '+source_id,artist:'Fixture artist',available:true,item_id:id()})),coverage:{}};
  if(automatic)payload.autoplay={action_id:id(),index:0,expires_at:Math.floor(Date.now()/1000)+600};
  sources.set(payload.result_id,copy(payload));return payload;
}
function projected(conversation) { const payload=copy(saved);payload.conversation_id=conversation;return payload; }
function advance(items,index=0,receipt=null) {
  saved={...saved,items:copy(items),requested_count:items.length,selection_index:index,
    session:{...saved.session,id:saved.session.status==='active'?saved.session.id:id(),revision:saved.session.revision+1,status:'active',
      current_index:index,resume_seconds:receipt?36:null,resume_available:Boolean(receipt),updated_at:++serial}};
}
function externalEnd() {
  saved={...saved,items:[],requested_count:0,selection_index:0,session:{...saved.session,revision:saved.session.revision+1,status:'ended',
    current_index:0,resume_available:false,resume_seconds:null,updated_at:++serial}};
}
const response=(data,status=200)=>({ok:status>=200&&status<300,status,json:async()=>copy(data)});
async function server(url,options) {
  const input=JSON.parse(options.body);requests.push({path:url.pathname,input:copy(input),body:options.body});
  const scope={...baseScope,conversation_id:input.conversation_id};
  if(url.pathname==='/api/music-chat-v1.php') {
    if(input.action==='playlists')return response({ok:true,...scope,playlists:[],total:0});
    const value=sources.get(input.result_id);
    if(input.action==='result')return response({ok:true,music_chat_v1:{...value,autoplay:undefined}});
    if(input.action==='resolve') {
      const item=value?.items[input.index];if(!item)return response({ok:false,error:'Unknown item.'},404);
      return response({ok:true,...scope,item,...(item.source==='vp3'?{media_playback:{track_id:item.source_id}}:{youtube_results:{}})});
    }
    throw new Error('Unexpected Music fixture operation '+input.action);
  }
  if(input.action==='read') {
    if(denyRead)return response({ok:false,error:'Source access withdrawn.'},403);
    if(input.session_id&&input.session_id!==saved.session.id)return response({ok:false,error:'That session ended or was replaced.'},410);
    return response({ok:true,session:projected(input.conversation_id)});
  }
  if(input.action==='resolve') {
    if(input.session_id!==saved.session.id||input.revision!==saved.session.revision)return response({ok:false,error:'Session changed.'},409);
    const item=saved.items[input.index];if(!item?.available)return response({ok:false,error:'Song unavailable.'},409);
    const result=response({ok:true,...scope,item,session:projected(input.conversation_id),
      ...(item.source==='vp3'?{media_playback:{track_id:item.source_id,resume_seconds:input.resume?saved.session.resume_seconds:0}}:{youtube_results:{},resume_ms:input.resume?36000:undefined})});
    if(delayResolve)await delayResolve;
    return result;
  }
  if(receipts.has(input.request_id)) {
    equal(receipts.get(input.request_id),options.body,'A retry retains every frozen request field');
    return response({ok:true,session:projected(input.conversation_id),replayed:true,
      ...(input.action==='save_playlist'&&playlistUnavailable?{playlist:null,playlist_unavailable:true}:{})});
  }
  if(input.expected_revision!==saved.session.revision)return response({ok:false,error:'Session changed.'},409);
  if(input.action==='checkpoint') {
    const items=input.entries.map(entry=>{
      if(entry.kind==='session') {
        if(entry.session_id!==saved.session.id||entry.revision!==saved.session.revision)throw new Error('Stale canonical session fixture reference');
        return saved.items[entry.index];
      }
      return sources.get(entry.result_id)?.items[entry.index];
    });
    check(items.every(Boolean),'A checkpoint resolves only exact stored selection references');
    advance(items,input.current_index,input.receipt);
  } else if(input.action==='end')externalEnd();
  else if(input.action==='remove') {
    const items=copy(saved.items);items.splice(input.index,1);
    if(items.length)advance(items,Math.min(saved.session.current_index-(input.index<saved.session.current_index?1:0),items.length-1));
    else externalEnd();
  } else if(input.action==='save_playlist') {
    // The service suite owns the real shared playlist writer and duplicate order.
  } else throw new Error('Unexpected session fixture operation '+input.action);
  receipts.set(input.request_id,options.body);mutations.push(copy(input));
  const data={ok:true,session:projected(input.conversation_id),replayed:false,
    ...(input.action==='save_playlist'?{playlist:{playlist:{id:id(),title:input.title,revision:1,visibility:'private'}}}:{})};
  if(loseAction===input.action){loseAction='';throw new Error('Response lost after commit.');}
  if(delayAction===input.action){delayAction='';await delayWait;}
  return response(data);
}
const chatCode=await fs.readFile(new URL('../assets/js/music-chat-v1.js',import.meta.url),'utf8');
const sessionCode=await fs.readFile(new URL('../assets/js/music-session-v1.js',import.meta.url),'utf8');
async function boot() {
  const body=new Node('body'),events={},intervals=new Map(),starts=[],native=[],storage=new Map();
  let intervalId=0,conversation=42,participant=null,acknowledge=true,yt=null;
  const document={body,hidden:false,createElement:tag=>new Node(tag),querySelector:()=>null,
    querySelectorAll:selector=>body.querySelectorAll(selector),addEventListener(type,callback){(events[type]??=[]).push(callback);}};
  class Media extends Node {
    constructor(track) {super('audio');this.className='chat-audio-player';this.dataset.trackId=String(track);this.paused=true;this.readyState=4;this.receiptId=String(++serial);}
    async play() {this.paused=false;for(const callback of events.play??[])callback({target:this});this.emit('playing');}
    pause() {this.paused=true;this.emit('pause');}
  }
  const window={VP3_MUSIC_CHAT_CONFIG_V1:{endpoint:'/api/music-chat-v1.php',userId:11,agentId:7,csrf:'fixture'},
    VP3_MUSIC_SESSION_V1_CONFIG:{endpoint:'/api/music-session-v1.php',userId:11,agentId:7,csrf:'fixture'},
    STONEFELLOW_CHAT:{userId:11,agentId:7,csrf:'fixture'},VP3ParticipantContinuity:{selectedContext:()=>participant},
    addEventListener(type,callback){(events[type]??=[]).push(callback);},
    dispatchEvent(event){for(const callback of events[event.type]??[])callback(event);},
    VP3_MUSIC_PREFERENCES_V1:{attachItem(){},openSaved(){},recordSkip(){}},
    VP3MusicListeningV1:{attach(audio){return {receipt:()=>acknowledge?{kind:'n',id:audio.receiptId}:null,flush(){},stop(){}};}},
    STONEFELLOW_CHAT_CONTINUITY:{conversationId:()=>conversation,async applyMediaPlayback(action,message,options){
      if(!options.current())return false;
      const audio=new Media(action.track_id);body.append(audio);native.push(audio);starts.push({source:'vp3',id:action.track_id,resume:action.resume_seconds||0});
      options.onReady(audio);await audio.play();return true;
    }},
    VP3_CHAT_YOUTUBE_V1:{pauseForMusic(){yt?.pause();},playMusic(host,button,result,observer){
      const active={pause(){observer.onState('paused');},resume(){observer.onState('playing');},stop(){observer.onState('stopped');},
        receipt:()=>({kind:'y',id:'11111111-1111-4111-8111-111111111111'})};
      yt=active;starts.push({source:'youtube',id:result.item.source_id,resume:result.resume_ms||0});active.resume();return active;
    }}};
  const context=vm.createContext({window,document,CustomEvent,location:new URL('https://vp3.test/chat.php'),URL,HTMLMediaElement:Media,
    crypto:{randomUUID},sessionStorage:{getItem:key=>storage.get(key),setItem:(key,value)=>storage.set(key,value)},
    fetch:server,AbortController,setTimeout,clearTimeout,setInterval(fn){const key=++intervalId;intervals.set(key,fn);return key;},clearInterval:key=>intervals.delete(key),console});
  vm.runInContext(chatCode,context);vm.runInContext(sessionCode,context);
  const music=window.VP3_MUSIC_CHAT_V1,session=window.VP3_MUSIC_SESSION_V1;
  const addHost=()=>{const host=new Node('article');body.append(host);return host;};
  return {window,music,session,body,starts,native,intervals,addHost,
    attach:payload=>music.attach(addHost(),payload,{live:true}),
    open:()=>session.openSaved(addHost(),{...baseScope,conversation_id:conversation}),
    event:type=>window.dispatchEvent({type}),setConversation:value=>{conversation=value;},setParticipant:value=>{participant=value;},
    acknowledge:value=>{acknowledge=value;},tick:()=>{for(const fn of intervals.values())fn();}};
}
const settle=async()=>{for(let i=0;i<120;i++)await Promise.resolve();};
const buttons=(host,label)=>host.all(node=>node.tag==='button'&&node.textContent===label);
const click=(host,label)=>{const found=buttons(host,label).find(node=>!node.hidden);check(found,'Control exists: '+label);found.click();};

const first=await boot();
const panel=await first.open();await settle();
equal(mutations.length,0,'Opening an empty session is read-only');
equal(first.starts.length,0,'Reading a session never starts playback');
first.acknowledge(false);
const learningStarts=[];
first.window.addEventListener('vp3:learning-play-start',event=>learningStarts.push(copy(event.detail)));
const automatic=musicPayload([['vp3','41']],{automatic:true,intent:'play'});
const originalReply=first.addHost();
originalReply.dataset.chatMessageId='95';
await first.music.attach(originalReply,automatic,{live:true});await settle();
equal(learningStarts,[],'Unacknowledged playback gives no learning signal');
equal(saved.items.length,1,'The actual selected song becomes a saved session');
equal(saved.session.resume_available,false,'An unacknowledged start does not create a position');
check(!mutations.at(-1).entries.some(entry=>'title'in entry||'source_id'in entry||'position_ms'in entry),'Checkpoint carries references, not provider metadata or an invented position');
first.acknowledge(true);first.native.at(-1).emit('vp3:music-listening-receipt');await settle();
equal(learningStarts,[{owner:11,agent:7,cid:42,reply:95,play:Number(first.native.at(-1).receiptId),action:automatic.autoplay.action_id}],
  'A confirmed start shares only the exact owner, agent, conversation, reply and action identifiers');
equal(saved.session.resume_available,true,'A later acknowledged receipt attaches to the exact current queue entry');
equal(mutations.at(-1).receipt.kind,'n','Start acknowledgement checkpoints immediately without waiting for the periodic fallback');
equal(saved.session.resume_seconds,36,'The displayed position comes from the server receipt projection');
check(mutations.at(-1).entries.every(entry=>entry.kind==='session'),'Later checkpoints use canonical session references');
const playsBeforeRead=first.starts.length;
await first.session.refresh();await settle();
equal(first.starts.length,playsBeforeRead,'Refreshing an active session does not restart audio');
await first.attach(musicPayload([['youtube','video000001']],{automatic:true,intent:'queue_append'}));await settle();
equal(saved.items.map(item=>item.source),['vp3','youtube'],'Appending persists exact mixed-source order');
equal(first.starts.length,playsBeforeRead,'Appending and persistence keep the current audio running');
await first.music.runCommand('stop');await settle();
equal(saved.session.status,'active','Stop retains the saved session');
equal(first.music.isPlaying(),false,'Stop really stops local playback');
const resumeItems=copy(saved.items);
const revisionBeforeReload=saved.session.revision;
first.event('pagehide');
const reopened=await boot();const restored=await reopened.open();await settle();
equal(reopened.starts.length,0,'A fresh page restores the full session quietly');
equal(saved.session.revision,revisionBeforeReload,'Restoring does not write another checkpoint');
equal(restored.music.payload.items.map(item=>item.source_id),resumeItems.map(item=>item.source_id),'Restore retains exact queue selection and order');
click(restored.card,'Resume session');await settle();
equal(reopened.starts.at(-1),{source:'vp3',id:'41',resume:36},'Explicit Resume uses the canonical saved position');
await reopened.music.runCommand('next');await settle();
equal(reopened.starts.at(-1).source,'youtube','The restored mixed queue advances through the existing player adapter');
equal(saved.session.current_index,1,'Advancing saves the new current entry');
restored.saveName.value='Evening <script> mix';restored.saveForm.emit('submit');await settle();
equal(mutations.at(-1).action,'save_playlist','Saving calls the shared playlist operation');
equal(mutations.at(-1).title,'Evening <script> mix','Playlist title is transmitted as data');
check(restored.status.textContent.includes('Evening <script> mix'),'Playlist response is displayed as plain text');
equal(reopened.starts.length,2,'Saving a playlist does not restart or stop the source');
loseAction='save_playlist';restored.saveName.value='Will be deleted';restored.saveForm.emit('submit');await settle();
playlistUnavailable=true;click(restored.card,'Retry saving session');await settle();
check(restored.status.textContent.includes('no longer available'),'Retry after playlist deletion shows current unavailability');
check(restored.status.textContent.includes('No replacement'),'A deleted playlist retry does not claim recreation');playlistUnavailable=false;

// Two independently loaded tabs cannot auto-overwrite a newer saved session.
const other=await boot();const otherPanel=await other.open();await settle();
await reopened.attach(musicPayload([['vp3','42']],{automatic:true,intent:'queue_append'}));await settle();
const remoteItems=copy(saved.items),beforeConflict=mutations.length;
await other.attach(musicPayload([['vp3','77']],{automatic:true,intent:'play'}));await settle();
equal(mutations.length,beforeConflict,'A stale tab cannot overwrite the newer session');
equal(saved.items,remoteItems,'The newer saved mix remains intact');
check(otherPanel.status.textContent.includes('Another change'),'Conflict is visible');
click(otherPanel.card,'Refresh session');await settle();
equal(mutations.length,beforeConflict,'Refresh after a conflict never silently overwrites');
click(otherPanel.card,'Save current queue');await settle();
equal(saved.items.map(item=>item.source_id),['77'],'A deliberate replacement uses the freshly read revision');

// A lost-success retry remains the same request and cannot revive an ended mix.
loseAction='checkpoint';
await other.attach(musicPayload([['vp3','78']],{automatic:true,intent:'queue_append'}));await settle();
check(!otherPanel.retry.hidden,'An uncertain save exposes Retry');
const frozen=requests.filter(row=>row.input.action==='checkpoint').at(-1).body;
externalEnd();const endRevision=saved.session.revision,beforeReplay=mutations.length;
click(otherPanel.card,'Retry saving session');await settle();
equal(requests.filter(row=>row.input.action==='checkpoint').at(-1).body,frozen,'Lost-response retry sends exactly the frozen body');
equal(mutations.length,beforeReplay,'Retry performs no duplicate write');
equal(saved.session.status,'ended','Retry cannot resurrect an ended session');
equal(saved.session.revision,endRevision,'Retry does not overwrite the end tombstone');
check(otherPanel.status.textContent.includes('since changed'),'The current replay state is explained');

// Ending our current session prevents delayed local observations from recreating it.
await other.session.refresh();await settle();
click(otherPanel.card,'Save current queue');await settle();
click(otherPanel.card,'End session');await settle();
const endedWrites=mutations.length;
other.tick();await settle();
equal(saved.session.status,'ended','End clears only the saved session');
equal(other.music.queueSnapshot(),null,'End removes the local active queue');
equal(mutations.length,endedWrites,'Periodic receipt checks cannot resurrect an explicitly ended session');

// A saved End replay must preserve a newer player and report the current state.
const endReplay=await boot();const endPanel=await endReplay.open();await settle();
await endReplay.attach(musicPayload([['vp3','81']],{automatic:true,intent:'play'}));await settle();
loseAction='end';click(endPanel.card,'End session');await settle();
await endReplay.attach(musicPayload([['vp3','82']],{automatic:true,intent:'play'}));await settle();
advance([{source:'vp3',source_id:'82',title:'vp3 82',available:true,item_id:id()}],0,{kind:'n',id:'999'});
const beforeEndRetry=mutations.length;
click(endPanel.card,'Retry saving session');await settle();
equal(mutations.length,beforeEndRetry,'An old End retry is read-only after a new session starts');
equal(endReplay.music.isPlaying(),true,'An old End retry does not stop the newer current player');
check(endPanel.status.textContent.includes('since changed'),'An old End retry explains the current newer session');
endReplay.event('pagehide');

// A response for an older revision cannot start after another view refreshes it.
const resolvedLate=await boot();const resolvedPanel=await resolvedLate.open();await settle();
delayResolve=new Promise(resolve=>{releaseResolve=resolve;});
click(resolvedPanel.card,'Resume session');await settle();
advance(saved.items,0,{kind:'n',id:'1000'});
await resolvedLate.session.refresh();await settle();
releaseResolve();delayResolve=null;await settle();
equal(resolvedLate.starts.length,0,'A late resolve cannot start an older session revision even when the source ID matches');
check(resolvedPanel.status.textContent.includes('could not be resumed'),'The stale resolve leaves an actionable quiet failure');
resolvedLate.event('pagehide');

// A fresh typed/voice End stops only its acknowledged local queue. Reopened
// Chat and an older session reference remain read-only beside newer playback.
const chatEnd=await boot();const chatEndPanel=await chatEnd.open();await settle();
await chatEnd.attach(musicPayload([['vp3','85']],{automatic:true,intent:'play'}));await settle();
const priorChatSession=saved.session.id;
externalEnd();const endedChat={...projected(42),action:'end',replayed:false};
await chatEnd.session.attach(chatEnd.addHost(),endedChat,{live:true});await settle();
equal(chatEnd.music.isPlaying(),false,'A fresh confirmed Chat End stops its exact acknowledged local session');
await chatEnd.attach(musicPayload([['vp3','86']],{automatic:true,intent:'play'}));await settle();
await chatEnd.session.attach(chatEnd.addHost(),endedChat,{live:false});await settle();
equal(chatEnd.music.isPlaying(),true,'Reopening an older End response does not stop newer playback');
const historical=await chatEnd.session.attach(chatEnd.addHost(),{protocol:'vp3_music_session_v1',...baseScope,
  session_id:priorChatSession,action:'read'},{live:false});await settle();
check(historical.summary.textContent.includes('ended or was replaced'),'An expired historical reference has an explicit unavailable state');
check(chatEndPanel.card.textContent.includes('vp3 86'),'An old reference error does not erase the current authorized session view');
equal(chatEnd.music.isPlaying(),true,'An old reference read does not stop the newer current player');
chatEnd.event('pagehide');

// Explicit recovery uses freshly bound session references, never stale indices.
const recover=await boot();const recoverPanel=await recover.open();await settle();
click(recoverPanel.card,'Resume session');await settle();
advance(saved.items,saved.session.current_index,{kind:'n',id:'1001'});
await recover.attach(musicPayload([['vp3','87']],{automatic:true,intent:'queue_append'}));await settle();
check(recoverPanel.status.textContent.includes('Another change'),'A restored queue detects a checkpoint conflict');
const unchangedRemoteRevision=saved.session.revision;
click(recoverPanel.card,'Save current queue');await settle();
equal(saved.items.map(item=>item.source_id),['86','87'],'Explicit recovery preserves the local queue after a same-entry revision change');
equal(recover.music.isPlaying(),true,'Saving an expanded restored queue keeps the current player running');
equal(recover.music.queueSnapshot().entries.length,2,'The restored queue remains active after its own structural checkpoint');
check(mutations.at(-1).entries[0].kind==='session'&&mutations.at(-1).entries[0].revision===unchangedRemoteRevision,
  'Recovered session entries bind the freshly acknowledged revision');
advance([saved.items[1],saved.items[0]],0,{kind:'n',id:'1002'});
await recover.attach(musicPayload([['vp3','88']],{automatic:true,intent:'queue_append'}));await settle();
const reorderedRemote=copy(saved.items),beforeUnavailableRecovery=mutations.length;
click(recoverPanel.card,'Save current queue');await settle();
equal(mutations.length,beforeUnavailableRecovery,'A structural remote edit never causes stale-index rebinding or another write');
equal(saved.items,reorderedRemote,'Remote reordered entries remain unchanged');
check(recoverPanel.status.textContent.includes('earlier queue cannot be saved'),'Unavailable conflict recovery explains how to continue');
equal(recover.music.queueSnapshot(),null,'An invalidated restored queue cannot keep retrying old selectors');
recover.event('pagehide');

// Independent panels and a single-song Play may change the canonical index;
// the connected current row and its controls must follow that exact entry.
const shifted=await boot();const passive=await shifted.open(),playingPanel=await shifted.open();await settle();
const keptRow=playingPanel.music.rows[1];
keptRow.play.click();await settle();
equal(shifted.starts.length,1,'Selecting a session song starts it exactly once across its own checkpoint');
equal(shifted.music.isPlaying(),true,'A one-song checkpoint does not stop the selected song');
equal(saved.items.map(item=>item.source_id),['86'],'A deliberate single-song Play saves that exact selected entry');
equal(passive.music.rows.length,1,'The other session panel updates its DOM after an acknowledged structural change');
equal(playingPanel.music.rows.length,1,'The playing session panel updates its DOM independently');
check(playingPanel.music.rows[0]===keptRow&&keptRow.row.isConnected,'The current player row stays connected when its canonical index changes');
click(keptRow.row,'Add to queue');await settle();
equal(saved.items.map(item=>item.source_id),['86','86'],'Controls on a retained row use its newly acknowledged index');
equal(passive.music.rows.length,2,'A second structural checkpoint updates the passive panel again');
equal(playingPanel.music.rows.length,2,'A second structural checkpoint updates the playing panel again');
equal(shifted.starts.length,1,'Appending a repeated saved song does not restart current playback');
equal(shifted.music.queueSnapshot().entries.length,2,'The live queue retains deliberately repeated entries');
shifted.event('pagehide');

const ready=await boot();
const readyRecord=await ready.attach(musicPayload([['vp3','89'],['youtube','video000002']],{automatic:true,intent:'queue_append'}));await settle();
equal(ready.starts.length,0,'A queue without an active player remains quiet');
readyRecord.rows[1].play.click();await settle();
equal(ready.starts[0].id,'video000002','A queued row Play opens that exact row when no player is active');
equal(ready.music.queueSnapshot().entries.length,2,'Queued row Play retains the existing queue instead of replacing it');
equal(saved.session.current_index,1,'Queued row Play checkpoints the actual current queue position');
ready.event('pagehide');

// Late replies and current-source revocation must not restore stale private UI.
const stale=await boot();const stalePanel=await stale.open();await settle();
delayWait=new Promise(resolve=>{delayRelease=resolve;});delayAction='checkpoint';
await stale.attach(musicPayload([['vp3','91']],{automatic:true,intent:'play'}));await settle();
const stateBeforeChange=copy(saved);
stale.event('stonefellow:chat-context-changing');stale.setConversation(43);delayRelease();await settle();
equal(stalePanel.card.isConnected,false,'Changing Chat removes the private session view');
equal(saved.session.revision,stateBeforeChange.session.revision,'A late response does not queue another stale write');
const redaction=await boot();const redactionPanel=await redaction.open();await settle();
check(redactionPanel.card.textContent.includes('vp3 91'),'Current authorized metadata is initially visible');
denyRead=true;await redaction.session.refresh();await settle();
check(!redactionPanel.card.textContent.includes('vp3 91'),'Revoked source reads remove previously visible metadata');
equal(redaction.starts.length,0,'Revocation handling never starts audio');denyRead=false;

// Full-size sessions render normally; no 25-result cap truncates a saved mix.
const hundred=Array.from({length:100},(_,index)=>({source:'vp3',source_id:String(1000+index),title:'Long session song '+index,available:true,item_id:id()}));
advance(hundred,99,{kind:'n',id:'400'});
const large=await boot();const largePanel=await large.open();await settle();
equal(largePanel.music.rows.length,100,'All 100 saved entries are represented');
equal(large.starts.length,0,'A large restored session is quiet');
equal(largePanel.music.payload.session.current_index,99,'The last saved current entry is retained');
large.setParticipant({id:9});
const beforeParticipant=requests.length;
click(largePanel.card,'Resume session');await settle();
equal(requests.length,beforeParticipant,'Participant context cannot resume the owner’s private session');

for(const client of [reopened,other,stale,redaction,large])client.event('pagehide');
console.log('MUSIC_SESSION_CLIENT=PASS checks='+checks);
