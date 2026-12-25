import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const source=fs.readFileSync('chat.js','utf8');
const poll=source.slice(source.indexOf('  function conversationFeedActiveV1('),source.indexOf('  function startAgentActivityPolling()'));
const api=source.slice(source.indexOf('  async function api(payload'),source.indexOf('  function writeActivityCursor('));
const pendingIds=source.slice(source.indexOf('  function pendingAssistantMessageIds()'),source.indexOf('  function unconfirmedAssistantMessage('));
const binding=source.slice(source.indexOf('  const initiativePage ='),source.indexOf('  const thread ='));
const identity=source.slice(source.indexOf('  function initiativeIdentityMatchesV1()'),source.indexOf('  function validInitiativeReplyV1('));
assert.doesNotMatch(source,/\bliveStatus\b|chatLiveStatus/,'Removed activity status must not be referenced');
let response,requestCount=0,timer,delay,fallback;
const timers=new Set();
const requestBodies=[],syncedConversations=[],pendingMeetingReviews=[];
const context={AbortController,DOMException,Event,URLSearchParams,location:new URL('https://app.test/chat.php'),navigator:{onLine:true},document:{hidden:false,getElementById:()=>null},cfg:{endpoint:'/api/chat.php',csrf:'token',agentId:7,userId:1,workingAttentionBinding:'fixture-page-binding'},
    window:{setTimeout:(fn,ms)=>{
      if(ms===1600)fallback=fn;
      else {timer=fn;delay=ms;}
      timers.add(fn);
      return fn;
    },clearTimeout:id=>{assert.ok(timers.delete(id),'Unknown polling timer');},dispatchEvent:()=>{},addEventListener(){}},
    fetch:async(_url,options)=>{requestCount++;requestBodies.push(JSON.parse(options.body));return response(options.signal);},
    writeActivityCursor:value=>{context.activityCursor=value;},updateNotificationBadge:value=>{context.unread=value;},
    syncConversationMessagesV101:async id=>{syncedConversations.push(id);},activityRequest:null,activityWakePending:false,activityCursor:0,
    conversationId:1,chatRevision:0,lastLoadedMessageId:0,pendingConversationSync:0,busy:false,
    pendingAssistantMessages:new Map(),initiativePosts:new Map(),initiativeReplyTarget:null,initiativeReplyStates:new Set(),
    canvasActivityStatus:null,canvasFallback:null,historyParticipant:0,historyPaging:null,historyAuthority:0,earlierHistoryRead:null,
    thread:{isConnected:true,dataset:{view:'chat'},querySelectorAll:()=>pendingMeetingReviews},
    contextReady:false,initialRestorePending:true,restoringConversation:1};
context.window.STONEFELLOW_CHAT=context.cfg;
// Polling shares the actual reply-state/page fence even when no proposal is
// rendered. Execute its real page fence, transport and poll without unrelated
// reply/voice UI initialization in this isolated transport VM.
vm.createContext(context);vm.runInContext(binding+identity+api+pendingIds+poll+'\nglobalThis.poll=pollAgentActivity;',context);
response=async()=>({ok:true,json:async()=>({ok:true,latest_id:8,unread_count:2,updates:[],conversation_id:1,latest_message_id:5})});
await context.poll(true);assert.equal(requestCount,0,'History restoration takes priority over background activity');
Object.assign(context,{initialRestorePending:false,restoringConversation:0});
await context.poll(true);assert.equal(context.activityCursor,8);assert.equal(context.unread,2);assert.equal(context.activityRequest,null);
assert.deepEqual(requestBodies[0],{action:'activity',after_id:0,conversation_id:0,agent_context:{user_agent_id:7},csrf_token:'token'});
assert.deepEqual(syncedConversations,[],'Startup activity must load notifications without syncing unfinished Chat history');
Object.assign(context,{contextReady:true,initialRestorePending:false,restoringConversation:0});
assert.equal(delay,15000,'Activity polling must have a finite timeout');
let finish;
response=signal=>new Promise((resolve,reject)=>{finish=resolve;signal.addEventListener('abort',()=>reject(new Error('timeout')),{once:true});});
const pending=context.poll(true);await context.poll(true);assert.equal(requestCount,2,'Concurrent polling was not coalesced');
assert.ok(timers.has(fallback)&&timers.has(timer),'Separate saved-message and optional activity deadlines');
fallback();
assert.deepEqual(syncedConversations,[1],'Saved Chat posts are fetched while the activity request is still pending');
assert.ok(context.activityRequest,'The fallback must not cancel a slower phone update');
timer();await pending;assert.equal(context.activityRequest,null,'Timeout permanently blocked polling');
assert.deepEqual(syncedConversations,[1],'An activity timeout still checks saved messages in the active scoped Chat');
response=async()=>({ok:false,json:async()=>({ok:false,error:'Access revoked'})});
await context.poll(true);assert.equal(context.activityRequest,null,'Failure permanently blocked polling');
assert.deepEqual(syncedConversations,[1],'The fallback saved-message read is bounded across repeated activity failures');
response=async()=>({ok:true,json:async()=>({ok:true,latest_id:9,updates:[]})});
await context.poll(true);assert.equal(context.activityCursor,9,'Polling did not recover');
syncedConversations.length=0;
context.lastLoadedMessageId=5;
response=async()=>({ok:true,json:async()=>({ok:true,latest_id:9,updates:[],conversation_id:1,latest_message_id:5})});
context.pendingAssistantMessages.set(4,Date.now());
await context.poll(true);
assert.deepEqual(syncedConversations,[1],'An unfinished earlier assistant message must be checked even when the latest message ID is unchanged');
context.pendingAssistantMessages.set(4,Date.now()-600001);
await context.poll(true);
assert.equal(context.pendingAssistantMessages.size,0,'Abandoned assistant placeholders must expire after the bounded retry window');
assert.deepEqual(syncedConversations,[1],'An expired placeholder must not keep unchanged history polling');
context.pendingAssistantMessages.set(4,Date.now());
response=async()=>({ok:true,json:async()=>({ok:true,latest_id:9,updates:[],conversation_id:2,latest_message_id:5})});
await context.poll(true);
assert.deepEqual(syncedConversations,[1],'A pending message cannot sync a different conversation returned by activity');
context.pendingAssistantMessages.clear();
// A tool view must keep the same saved conversation live, without weakening
// the detached-page or exact-conversation fences exercised above.
const beforeToolSync=syncedConversations.length;
response=async()=>({ok:true,json:async()=>({ok:true,latest_id:9,updates:[],conversation_id:1,latest_message_id:6})});
for(const view of ['coding','email','player','marketing']){context.thread.dataset.view=view;await context.poll(true);}
assert.deepEqual(syncedConversations.slice(beforeToolSync),[1,1,1,1],'All attached Agent tool views keep reading the same canonical conversation');
context.thread.isConnected=false;await context.poll(true);assert.equal(requestBodies.at(-1).conversation_id,0,'A detached Chat cannot claim a conversation');
context.thread.isConnected=true;context.thread.dataset.view='chat';syncedConversations.length=beforeToolSync;
// A saved review can change status without receiving a new message ID.
response=async()=>({ok:true,json:async()=>({ok:true,latest_id:9,updates:[],conversation_id:1,latest_message_id:5})});
pendingMeetingReviews.push({closest:()=>({dataset:{chatMessageId:'3'}})});
await context.poll(true);
assert.deepEqual(syncedConversations,[1,1],'A pending meeting review must refresh even when history IDs are unchanged');
pendingMeetingReviews.length=0;
await context.poll(true);
assert.deepEqual(syncedConversations,[1,1],'Resolved meeting reviews must stop forcing history refresh');
context.document.hidden=true;const count=requestCount;await context.poll();assert.equal(requestCount,count);await context.poll(true);assert.equal(requestCount,count+1);
assert.deepEqual(requestBodies.at(-1),{action:'activity',after_id:9,conversation_id:1,agent_context:{user_agent_id:7},csrf_token:'token'});
context.document.hidden=false;context.document.visibilityState='visible';
for (const [focus,claim] of [[undefined,false],[()=>false,false],[()=>true,true]]) {
  context.document.hasFocus=focus;
  const before=requestCount;
  await context.poll();
  assert.equal(requestCount,before+1,'Ordinary activity still polls regardless of focus API or focus state');
  assert.equal(requestBodies.at(-1).phone_updates===true,claim,'Only the focused owner Chat asks to claim phone announcements');
}
let retries=0;
context.historyPaging={retryTailAt:Date.now()-1};
context.loadMainFeedTail=(page,current,attempt)=>{
  assert.equal(page,context.historyPaging);
  assert.equal(current(),true);
  assert.equal(attempt,2);
  retries++;
};
context.historyParticipant=9;
await context.poll(true);
assert.equal(retries,0,'A participant may not request the private tail');
context.historyParticipant=0;
await context.poll(true);await context.poll(true);
assert.equal(retries,1,'An expired recovery deadline triggers one fresh read');
assert.equal(timers.size,0,'Polling timers leaked');

const stem=source.slice(source.indexOf('  function stemMediaHtml(item)'),source.indexOf('  function showChatMediaError('));
vm.runInContext(stem+'\nglobalThis.stem=stemMediaHtml;',context);
context.escapeHtml=value=>String(value).replaceAll('"','&quot;');context.withStudioReturn=value=>value;
const card=context.stem({track_id:1,audio:'/stem-media-v34.php?id=2',song:'Song'});
assert.match(card,/preload="none"/);assert.doesNotMatch(card,/data-play-track=/);assert.match(card,/Full song audio is not available/);
assert.match(context.stem({track_id:1,song_audio:'/media.php?track=1&type=audio'}),/data-play-track="1"/);
for(const file of ['chat.js','chat-legacy-v108.php'])assert.doesNotMatch(fs.readFileSync(file,'utf8'),/preload="metadata"|preload = 'metadata'/,'Hidden players must not fetch metadata on initial load');

// Exercise the same error presentation used by native stem and custom song controls.
const errorUi=source.slice(source.indexOf('  function showChatMediaError('),source.indexOf('  // Media errors do not bubble.'));
context.audioFeedbackHosts=new WeakMap();
context.connectedSiteAudioStates=new WeakMap();
let node;const host={querySelector:()=>node,appendChild:value=>{node=value;}};
context.document.createElement=()=>({dataset:{},style:{},isConnected:true,setAttribute:()=>{}});
context.URL=URL;context.location={href:'https://app.test/chat.php',origin:'https://app.test'};
vm.runInContext(errorUi+'\nglobalThis.showError=showChatMediaError;',context);
const audio={closest:()=>host,getAttribute:()=>'',dataset:{}};context.showError(audio,true);assert.match(node.textContent,/Audio is unavailable/);assert.equal(node.hidden,false);
const first=node;context.showError(audio,true);assert.equal(node,first,'Repeated errors duplicated status');context.showError(audio,false);assert.equal(node.hidden,true);
const hiddenAudio={closest:()=>null,parentElement:null,getAttribute:()=>'',dataset:{}};context.audioFeedbackHosts.set(hiddenAudio,host);context.showError(hiddenAudio,true);assert.equal(node.hidden,false,'Full-song failure stayed inside a hidden player');
// A successful retry must stay successful even if the old debug HEAD finishes late.
context.setTimeout=()=>1;context.clearTimeout=()=>{};let debugFinish;
context.fetch=(_url,options)=>{assert.equal(options.method,'HEAD');assert.equal(options.redirect,'manual');return new Promise(resolve=>{debugFinish=resolve;});};
const failedAudio={closest:()=>host,currentSrc:'https://app.test/media.php?track=9&type=audio',dataset:{trackId:'9'},error:{code:4}};
context.showError(failedAudio,true);assert.match(node.textContent,/track #9/);context.showError(failedAudio,false);
debugFinish({status:404,type:'basic',headers:{get:name=>name==='X-Stonefellow-Media-Status'?'audio_path_empty':null}});
await Promise.resolve();await Promise.resolve();assert.equal(node.hidden,true);assert.equal(node.textContent,'','Late diagnostic replaced successful playback');
console.log('CHAT_LOAD_RUNTIME=PASS missing-status timeout retry lazy-audio error-feedback');
