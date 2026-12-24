const assert=require('node:assert/strict');
const vm=require('node:vm');
const code=require('node:fs').readFileSync(require('node:path').join(__dirname,'../chat.js'),'utf8');
const source=['historyPage','loadMainFeedTail','markChatCanvasSync','chatCanvasStatus','appendSavedConversationMessagesV101']
  .map(n=>code.match(new RegExp('^  (?:async )?function '+n+'\\([\\s\\S]*?^  }','m'))[0]).join('\n');
async function verify(status,withdraw=false){
  const log=[],saved=[],timers=[];
  const ctx={conversationId:41,chatRevision:1,contextReady:true,earlierHistoryRead:null,initialRestorePending:false,
    restoringConversation:0,historyParticipant:0,initiativeIdentityMatchesV1:()=>true,historySourceReads:new Set(),
    lastLoadedMessageId:4345,historyPaging:{latest_message_id:4345,after_message_id:4088,has_newer:true},
    AbortController,setTimeout:(fn,ms)=>{if(ms<9000)timers.push(fn);},clearTimeout:()=>{},
    canvasActivityStatus:null,canvasMessageStatus:null,window:{dispatchEvent:()=>{}},Event,busy:false,
    thread:{dataset:{view:'chat'},querySelector:()=>null,querySelectorAll:()=>[],scrollTop:23},
    renderHistoryPager:()=>{},renderSavedHistoryMessage:row=>row,insertHistoryMessage:(el,id)=>saved.push(id),
    pendingAssistantMessageIds:()=>[],cfg:{agentId:0},readChat:async req=>{
      if(req.action==='messages_after')return {ok:true,conversation_id:41,messages:[]};
      log.push(req.before_message_id);
      if(log.length===1)throw Object.assign(new Error('interrupted'),{status});
      return {conversation:{id:41},history_page:{version:1,limit:15,has_more:true,before_message_id:4341,
        latest_message_id:4345,after_message_id:4345},messages:[4341,4342,4343,4344,4345].map(id=>({id}))};
    }};
  vm.runInNewContext(source,ctx);
  await ctx.loadMainFeedTail(ctx.historyPaging,()=>true);
  await ctx.appendSavedConversationMessagesV101(41,1,null,[],[],()=>true,()=>true);
  assert.notEqual(ctx.chatCanvasStatus().lastSync.state,'complete');
  if(withdraw)ctx.historyPaging=null;
  for(const retry of timers)retry();
  await new Promise(resolve=>setImmediate(resolve));
  if(status===403||withdraw){assert.deepEqual(log,[4346]);assert.deepEqual(saved,[]);return;}
  assert.deepEqual(log,[4346,4346]);
  assert.deepEqual(saved,[4341,4342,4343,4344,4345]);
  assert.equal(ctx.chatCanvasStatus().lastSync.state,'complete');
  assert.equal(ctx.thread.scrollTop,23);
}
(async()=>{await verify(503);await verify(403);await verify(503,true);
  console.log('PASS missing posts recovered after failure, access loss and navigation cancel recovery');})();
