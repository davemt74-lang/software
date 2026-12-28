const assert=require('node:assert/strict');
const vm=require('node:vm');
const code=require('node:fs').readFileSync(require('node:path').join(__dirname,'../chat.js'),'utf8');
const source=code.slice(code.indexOf('  const backgroundHistoryQueue='),code.indexOf('  let earlierHistoryRead='))+
  ['historyPage','loadMainFeedTail','markChatCanvasSync','chatCanvasStatus','appendSavedConversationMessagesV101']
  .map(n=>code.match(new RegExp('^  (?:async )?function '+n+'\\([\\s\\S]*?^  }','m'))[0]).join('\n');
async function verify(status,withdraw=false){
  const log=[],saved=[],timers=[];
  const ctx={conversationId:41,chatRevision:1,contextReady:true,earlierHistoryRead:null,initialRestorePending:false,
    restoringConversation:0,historyParticipant:0,initiativeIdentityMatchesV1:()=>true,historySourceReads:new Set(),
    lastLoadedMessageId:4345,historyPaging:{latest_message_id:4345,after_message_id:4088,has_newer:true},
    AbortController,setTimeout:(fn,ms)=>{if(ms<9000)timers.push(fn);},clearTimeout:()=>{},
    canvasActivityStatus:null,canvasMessageStatus:null,window:{dispatchEvent:()=>{},addEventListener:()=>{}},Event,busy:false,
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
async function concurrency(){
  const calls=[],timers=new Set(),reads=new Set(),release=[];
  const ctx={window:{addEventListener(){}},historySourceReads:reads,
    setTimeout:(fn,ms)=>{const token={fn,ms};timers.add(token);return token;},clearTimeout:t=>timers.delete(t),
    readChat:(payload,signal)=>new Promise((resolve,reject)=>{
      calls.push(payload);release.push(resolve);
      signal.addEventListener('abort',()=>reject(new Error('cancelled')),{once:true});
    })};
  vm.runInNewContext(source,ctx);
  const start=(name,ms=25000)=>{
    const control=new AbortController();reads.add(control);
    return ctx.backgroundHistoryRead(name,control,()=>true,ms).finally(()=>reads.delete(control));
  };
  const first=start('specialist'),second=start('brief'),third=start('finding'),tail=start('tail',9000);
  assert.deepEqual(calls,['specialist','brief']);
  assert.deepEqual([...timers].map(t=>t.ms),[25000,25000],'queued reads have no active timeout');
  release[1]('brief');await second;
  assert.deepEqual(calls,['specialist','brief','finding']);
  release[2]('finding');await third;
  assert.deepEqual(calls,['specialist','brief','finding','tail']);
  assert.deepEqual([...timers].map(t=>t.ms),[25000,9000],'slow first check does not block the second slot');
  const waiting=start('old account');
  const cancelled=Promise.allSettled([first,tail,waiting]);
  ctx.cancelHistorySourceReads();
  const outcomes=await cancelled;
  assert.deepEqual(outcomes.map(r=>r.status),['rejected','rejected','fulfilled']);
  assert.equal(outcomes[2].value,null);
  assert.equal(calls.includes('old account'),false);
  assert.equal(timers.size,0);
  const next=start('new account');
  assert.equal(calls.at(-1),'new account');
  release.at(-1)('done');assert.equal(await next,'done');
  console.log('PASS two background history reads, timeout at dispatch, old authority cancellation and slot reuse');
}
(async()=>{await concurrency();await verify(503);await verify(403);await verify(503,true);
  console.log('PASS missing posts recovered after failure, access loss and navigation cancel recovery');})();
