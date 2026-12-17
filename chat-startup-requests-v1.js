// Leave connections available for Chat, calls and notification delivery while
// the private Main Feed opens. Only these background reads wait for a slot.
(() => {
  'use strict';
  const cfg=window.STONEFELLOW_CHAT;
  if(!cfg?.workingAttentionBinding || !Number(cfg.mainFeedConversationId) ||
      (cfg.initialView||'chat')!=='chat' || window.VP3ChatStartupRequestsV1)return;
  const reads={
    'specialist-management-v1.php':[''],
    'knowledge-scopes-v162.php':[''],
    'agent-voice-v117.php':['warm'],
    'chat-onboarding-v241.php':[''],
    'chat-notifications-brain-v240.php':['state','profile_attention_state'],
    'cognitive-presentation-v510.php':['state'],
    'homeserver-status.php':[''],
    'studio-voice-profile.php':['state'],
    'agent-screen-sessions-v1.php':['list','initiative_status'],
    'tv-watching-v1.php':['status'],
    'reward-tray-v110.php':['state'],
    'agent-proactive-v93.php':['list'],
    'player-library-v76.php':['recent_history'],
    'coding-canvas-settings-v1.php':[''],
    'initiative-canvas-settings-v1.php':[''],
    'music-session-v1.php':['read'],
    'agent-task-controls-v1.php':['replacement_pending'],
    'agent-discovery-v1.php':['read'],
    'chat-email-v1.php':['specialist_status'],
    'gmail-inbox-initial-v1.php':['status']
  };
  const original=window.fetch;
  const owner=cfg.userId,agent=cfg.agentId,binding=cfg.workingAttentionBinding;
  const samePage=()=>window.STONEFELLOW_CHAT?.userId===owner&&window.STONEFELLOW_CHAT?.agentId===agent
    &&window.STONEFELLOW_CHAT?.workingAttentionBinding===binding;
  let ready=false,active=0,peak=0,scheduled=0,retired=false;
  const queue=new Set();
  function background(input,init){
    if(retired||init?.keepalive||init?.priority==='high'||typeof input!=='string'&&!(input instanceof URL))return false;
    try{
      const url=new URL(input,location.href);
      if(url.origin!==location.origin||!url.pathname.includes('/api/'))return false;
      const name=url.pathname.split('/').pop();
      if(!Object.hasOwn(reads,name))return false;
      const method=(init?.method||'GET').toUpperCase();
      if(method==='GET')return reads[name].includes(url.searchParams.get('action')||'');
      if(method!=='POST'||typeof init?.body!=='string'||init.body.length>16384)return false;
      const action=JSON.parse(init.body)?.action;
      return !!action&&reads[name].includes(action);
    }catch{return false;}
  }
  function drain(){
    while(ready&&active<3&&queue.size){
      const job=queue.values().next().value;
      if(!samePage()||job.signal?.aborted){job.cancel();continue;}
      job.start();
    }
  }
  function open(){ready=true;drain();}
  // Give history first use of the network, even if a deferred script takes
  // much longer to load. A failed restore must not strand the settings reads.
  const fallback=setTimeout(open,2500);
  window.addEventListener('vp3:chat-context-ready',()=>{
    requestAnimationFrame(()=>requestAnimationFrame(()=>{clearTimeout(fallback);open();}));
  },{once:true});
  function retire(){
    retired=true;clearTimeout(fallback);
    for(const job of queue)job.cancel();
    if(window.fetch===schedule)window.fetch=original;
  }
  window.addEventListener('pagehide',retire,{once:true});
  window.addEventListener('vp3:participant-selection-changed',retire,{once:true});
  // Keep normal traffic untouched once the opening burst has drained.
  const deadline=performance.now()+15000;
  function schedule(input,init){
    if(ready&&!queue.size&&performance.now()>deadline)retire();
    if(!background(input,init)||!samePage())return original.apply(this,arguments);
    const signal=init?.signal;
    const send=()=>original.call(this,input,{...init,priority:'low'});
    scheduled++;
    return new Promise((resolve,reject)=>{
      const remove=()=>{queue.delete(job);signal?.removeEventListener('abort',job.cancel);clearTimeout(timer);};
      const job={signal,cancel(){
        remove();
        reject(signal?.reason||new DOMException('Background read cancelled.','AbortError'));
      },start(){
        remove();active++;peak=Math.max(peak,active);
        try{resolve(send().finally(()=>{active--;drain();}));}
        catch(error){active--;reject(error);}
      }};
      // An old poll must not start minutes later with a stale context.
      const timer=setTimeout(job.cancel,10000);
      if(signal?.aborted){job.cancel();return;}
      signal?.addEventListener('abort',job.cancel,{once:true});
      queue.add(job);drain();
    });
  }
  window.VP3ChatStartupRequestsV1=Object.freeze({snapshot:()=>({active,queued:queue.size,peak,scheduled})});
  window.fetch=schedule;
})();
