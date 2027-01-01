// Leave connections available for Chat, calls and notification delivery during
// startup and later polling bursts. Only these background reads wait for a slot.
(() => {
  'use strict';
  const cfg=window.STONEFELLOW_CHAT;
  if(!cfg?.workingAttentionBinding || !Number(cfg.mainFeedConversationId) ||
      (cfg.initialView||'chat')!=='chat' || window.VP3ChatStartupRequestsV1)return;
  const reads={
    'team-chat-v109.php':['poll'],
    'team-chat-v320.php':['poll'],
    'chat-settings-v237.php':['state'],
    'ui-permissions-v187.php':[''],
    'user-agent-system-v236.php':[''],
    'phone-cloud-v100.php':[''],
    'participant-updates-v1.php':['settings'],
    'specialist-management-v1.php':[''],
    'knowledge-scopes-v162.php':[''],
    'agent-voice-v117.php':['warm'],
    'chat-onboarding-v241.php':[''],
    'chat-notifications-brain-v240.php':['state','profile_attention_state','attention','doorbell_list'],
    'profile-calls-pa3c.php':['owner_state'],
    'profile-speech-pa4a.php':['owner_state'],
    'agent-top-of-mind-v1.php':['','work'],
    'agent-phone-shell-v1.php':['activity'],
    'chat-v236.php':['activity'],
    'cognitive-presentation-v510.php':['state'],
    'phone-workspace-v1.php':['','state'],
    'agent-chat-read-v1.php':['','state','sidebar'],
    'homeserver-status.php':[''],
    'homeserver-health-r7.php':[''],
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
    'initiative-research-status-v1.php':[''],
    'artist-recordings-v198.php':['library'],
    'agent-development-chat-v1.php':['status'],
    'coding-canvas-v1.php':['resume','list'],
    'main-feed-push-v1.php':['status'],
    'chat-email-v1.php':['specialist_status'],
    'gmail-inbox-initial-v1.php':['status']
  };
  // Only during initial navigation, hold routine presence reports behind
  // the scripts and styles on which the browser's load event depends.
  const startupOnly={
    'agent-reminders-v1.php':['claim'],
    'artist-listening.php':['bootstrap'],
    'studio-participants.php':['profiles','context'],
    'phone-location-v1.php':['camera_status'],
    'agent-activity-v94.php':['heartbeat']
  };
  const original=window.fetch;
  const owner=cfg.userId,agent=cfg.agentId,binding=cfg.workingAttentionBinding;
  const samePage=()=>window.STONEFELLOW_CHAT?.userId===owner&&window.STONEFELLOW_CHAT?.agentId===agent
    &&window.STONEFELLOW_CHAT?.workingAttentionBinding===binding;
  let ready=false,active=0,peak=0,scheduled=0,retired=false;
  let firstActivity=true,firstChatPoll=true,nextShortcut=0,openedAt=Infinity,leaving=false,ramp,resumeTimer,navigationTimer;
  const warming=()=>performance.now()<openedAt+2000;
  let joined=0,cancelled=0,timedOut=0,waitMax=0,overflow=0;
  const runningReads=new Set(),queue=new Set(),inflight=new Map(),initial=new Set(),timely=new Map();
  // Reserve one place for each named setup read. A full poll queue cannot
  // silently skip a user's Canvas settings, grants or notification setup.
  const setup=new Set([
    'chat-settings-v237.php','ui-permissions-v187.php','user-agent-system-v236.php',
    'phone-cloud-v100.php','participant-updates-v1.php','specialist-management-v1.php',
    'knowledge-scopes-v162.php','chat-onboarding-v241.php','studio-voice-profile.php',
    'coding-canvas-settings-v1.php','initiative-canvas-settings-v1.php','main-feed-push-v1.php',
    'agent-development-chat-v1.php','chat-email-v1.php','gmail-inbox-initial-v1.php'
  ]);
  const maxQueue=12,queueBudget=5000;
  // Distinguish a locally deferred read from an HTTP or transport failure.
  const deferred=message=>Object.assign(new DOMException(message,'AbortError'),{vp3QueueDeferred:true});
  // Allow only known, read-only POST actions. Never share writes, heartbeats
  // or a response with a different body, binding or request policy.
  const isStatus=({name,action})=>
    (action==='status'&&['main-feed-push-v1.php','gmail-inbox-initial-v1.php'].includes(name))||
    (name==='agent-phone-shell-v1.php'&&action==='activity')||
    (name==='player-library-v76.php'&&action==='recent_history');
  const sharedReads=new Set(['team-chat-v109.php','team-chat-v320.php','chat-notifications-brain-v240.php',
    'agent-chat-read-v1.php','phone-workspace-v1.php','cognitive-presentation-v510.php','homeserver-status.php','homeserver-health-r7.php',
    'specialist-management-v1.php','agent-discovery-v1.php','studio-participants.php','initiative-research-status-v1.php','profile-calls-pa3c.php',
    'profile-speech-pa4a.php','agent-top-of-mind-v1.php','artist-recordings-v198.php','studio-voice-profile.php']);
  let longestSource='',lastTimeout='',cooling=0;
  // Only passive polling can back off. User actions, calls, alerts, worker
  // wakes, and live DDD reads always retain their normal schedule.
  const passive=new Set(['team-chat-v109.php','team-chat-v320.php','homeserver-status.php','homeserver-health-r7.php','artist-recordings-v198.php','player-library-v76.php']);
  const backoff=new Map();
  let passiveActive=0,passiveExpired=0;
  const pauseError=()=>deferred('Slow background refresh deferred');
  function observePoll(name,failed){
    if(!passive.has(name))return;
    if(!failed){backoff.delete(name);return;}
    const misses=Math.min(4,(backoff.get(name)?.misses||0)+1);
    backoff.set(name,{misses,until:performance.now()+(misses<2?0:Math.min(30000,6000*2**(misses-2)))});
  }
  function requestKey(input,init,read){
    const method=(init?.method||'GET').toUpperCase();
    if(method!=='GET'&&(method!=='POST'||!isStatus(read)))return '';
    if(!isStatus(read)&&!sharedReads.has(read.name))return '';
    try{
      const url=new URL(input,location.href);
      if(Object.keys(init||{}).some(k=>!['method','credentials','headers','mode','cache','priority','signal','redirect','referrerPolicy','body'].includes(k)))return '';
      if(method==='GET'&&init?.body!=null)return '';
      return JSON.stringify([method,url.href,init?.body,init?.credentials,init?.mode,init?.cache,init?.priority,
        init?.redirect,init?.referrerPolicy,[...new Headers(init?.headers)]]);
    }catch{return '';}
  }
  function background(input,init){
    if(retired||init?.keepalive||init?.priority==='high'||typeof input!=='string'&&!(input instanceof URL))return false;
    try{
      const url=new URL(input,location.href);
      if(url.origin!==location.origin||!url.pathname.includes('/api/'))return false;
      const name=url.pathname.split('/').pop();
      const actions=Object.hasOwn(reads,name)?reads[name]:
        warming()&&Object.hasOwn(startupOnly,name)?startupOnly[name]:null;
      if(!actions)return false;
      const method=(init?.method||'GET').toUpperCase();
      if(method==='GET'){
        const action=url.searchParams.get('action')||'';
        return actions.includes(action)&&{name,action};
      }
      if(method!=='POST'||typeof init?.body!=='string'||init.body.length>16384)return false;
      const action=JSON.parse(init.body)?.action;
      return !!action&&actions.includes(action)&&{name,action};
    }catch{return false;}
  }
  function drain(){
    const limit=warming()?1:3;
    while(ready&&!retired&&!leaving&&!window.VP3PageLeavingV1?.()&&active<limit&&queue.size){
      // A burst of new polls must not starve work that has already waited.
      const oldest=queue.values().next().value;
      // Saved app icons are visible Chat content. Reserve the next slot
      // even when a slow host has aged the entire queue past 1.5 seconds.
      // Limit this preference so repeated list refreshes cannot starve polls.
      const now=performance.now();
      const shortcuts=now>=nextShortcut&&timely.get('coding-canvas-v1.php');
      // Give the first authorized activity heartbeat one reserved turn
      // after visible app icons. Later heartbeats cannot jump the queue.
      const activity=firstActivity&&warming()&&timely.get('agent-activity-v94.php');
      // Read saved Chat arrivals before optional setup can age the whole queue.
      // One reserved turn at startup, within the existing concurrency limit.
      const chatPoll=firstChatPoll&&timely.get('chat-v236.php');
      let job=shortcuts||activity||chatPoll||(now-oldest.at>=1500 ? oldest :
        (timely.size?timely:initial.size?initial:queue).values().next().value);
      // Two long polls must not take the last place needed for Chat status.
      // Expired, duplicate and already cooling polls do not get a second turn.
      if(job.passive&&passiveActive>=2){
        job=[...queue].find(item=>!item.passive);
        if(!job)break;
      }
      if(job.passive&&(backoff.get(job.name)?.until||0)>now){
        cooling++;job.cancel();continue;
      }
      if(!samePage()||job.signal?.aborted||performance.now()-job.at>=job.budget){job.cancel();continue;}
      if(shortcuts)nextShortcut=now+1500;
      if(job===activity||!warming())firstActivity=false;
      if(job.name==='chat-v236.php')firstChatPoll=false;
      job.start();
    }
  }
  function open(){
    if(ready||retired)return;
    clearTimeout(fallback);clearTimeout(resumeTimer);
    ready=true;openedAt=performance.now();
    ramp=setTimeout(drain,2010);
    drain();
  }
  // Starting every poll the instant messages appear can starve low-priority
  // stylesheets and leave the tab spinning. A broken asset or failed history
  // restore must never strand the settings reads.
  const fallback=setTimeout(open,2500);
  window.addEventListener('vp3:chat-context-ready',()=>{
    // Keep a slot free for the first user action or immediate navigation.
    const resume=()=>{if(!retired&&!ready)resumeTimer=setTimeout(open,500);};
    if(window.document?.readyState==='complete')resume();
    else if(window.document)window.addEventListener('load',resume,{once:true});
    else requestAnimationFrame(()=>requestAnimationFrame(open));
  },{once:true});
  // A page replacement may cancel outstanding WebKit loads before
  // pagehide. End read-only fetches while the old context can still handle
  // the cancellation. Tab visibility changes never interrupt live checks.
  function stopReads(){
    for(const control of runningReads)control.abort();
    inflight.clear();
  }
  function retire(){
    stopReads();
    retired=true;inflight.clear();clearTimeout(fallback);clearTimeout(ramp);clearTimeout(resumeTimer);clearTimeout(navigationTimer);
    for(const job of queue)job.cancel();
    if(window.fetch===schedule)window.fetch=original;
  }
  window.addEventListener('pagehide',retire,{once:true});
  // New navigation can wait for a PHP worker before pagehide fires. Stop
  // dispatching old reads while the replacement document is being fetched.
  window.addEventListener('beforeunload',()=>{
    leaving=true;stopReads();clearTimeout(navigationTimer);
    // Leaving may be cancelled, for example by the unsaved draft prompt.
    const resume=()=>{
      if(retired)return;
      if(window.VP3PageLeavingV1?.()){navigationTimer=setTimeout(resume,500);return;}
      leaving=false;drain();
    };
    navigationTimer=setTimeout(resume,2500);
  },{passive:true});
  window.addEventListener('vp3:participant-selection-changed',retire,{once:true});
  window.addEventListener('stonefellow:chat-context-changing',()=>{
    inflight.clear();backoff.clear();
    if(ready)for(const job of queue)job.cancel();
  });
  function schedule(input,init){
    const read=background(input,init);
    if(!read||!samePage()){
      if((init?.method||input?.method||'GET').toUpperCase()!=='GET')inflight.clear();
      return original.apply(this,arguments);
    }
    const {name,action}=read;
    const caller=init?.signal,key=requestKey(input,init,read),at=performance.now();
    if(caller?.aborted)return Promise.reject(caller.reason||new DOMException('Cancelled','AbortError'));
    if((backoff.get(name)?.until||0)>at){
      cooling++;
      return Promise.reject(deferred('Polling will resume after a slow response'));
    }
    const existing=key&&inflight.get(key);
    if(existing){joined++;return subscribe(existing,caller);}
    if(!isStatus(read)&&(init?.method||'GET').toUpperCase()!=='GET')inflight.clear();
    const starting=warming();
    const first=setup.delete(name);
    // Keep at most one waiting check per time-sensitive source ahead of
    // optional configuration. All still share the same active-request limit.
    const shortcutList=name==='coding-canvas-v1.php'&&action==='list';
    const statusRead=!first&&['main-feed-push-v1.php','phone-workspace-v1.php','gmail-inbox-initial-v1.php'].includes(name);
    const prompt=(shortcutList||(firstActivity&&starting&&name==='agent-activity-v94.php')||statusRead||name==='phone-workspace-v1.php'||['agent-reminders-v1.php','agent-top-of-mind-v1.php','chat-notifications-brain-v240.php',
      'profile-calls-pa3c.php','profile-speech-pa4a.php','agent-phone-shell-v1.php','chat-v236.php'].includes(name))&&!timely.has(name);
    if(!first&&!prompt&&queue.size-initial.size-timely.size>=(starting?32:maxQueue)){
      overflow++;cancelled++;
      return Promise.reject(deferred('Background queue full'));
    }
    const low=passive.has(name);
    const control=new AbortController();
    const signal=control.signal;
    const cancelCaller=()=>control.abort(caller?.reason);
    if(!key)caller?.addEventListener('abort',cancelCaller,{once:true});
    const send=()=>{
      if((init?.method||'GET').toUpperCase()==='GET'||isStatus(read))runningReads.add(control);
      // Bound the slot even if an older fetch wrapper ignores abort.
      const guard=setTimeout(()=>{
        if(!signal.aborted){
          timedOut++;lastTimeout=name;
          control.abort(new DOMException('Background read timed out','AbortError'));
          observePoll(name,true);
        }
      },low?4000:12000);
      return new Promise((resolve,reject)=>{
        const abort=()=>reject(signal.reason||new DOMException('Cancelled','AbortError'));
        if(signal.aborted){abort();return;}
        signal.addEventListener('abort',abort,{once:true});
        Promise.resolve().then(()=>{
          if(signal.aborted||retired||leaving||window.VP3PageLeavingV1?.()||!samePage())
            throw new DOMException('Background read cancelled.','AbortError');
          return original.call(this,input,{...init,signal,priority:starting&&name==='agent-activity-v94.php'?'auto':'low'});
        })
          .then(resolve,reject).finally(()=>signal.removeEventListener('abort',abort));
      })
        .finally(()=>{runningReads.delete(control);clearTimeout(guard);});
    };
    scheduled++;
    const result=new Promise((resolve,reject)=>{
      const remove=()=>{
        queue.delete(job);initial.delete(job);
        if(timely.get(name)===job)timely.delete(name);
        signal.removeEventListener('abort',job.cancel);clearTimeout(timer);
      };
      const budget=low&&!starting?2200:starting||first?12000:queueBudget;
      const job={signal,at,budget,name,passive:low,cancel(){
        if(first)setup.add(name);
        remove();cancelled++;
        if(low&&!signal.aborted)passiveExpired++;
        reject(signal?.reason||(low?pauseError():deferred('Background read cancelled.')));
      },start(){
        remove();
        const wait=Math.round(performance.now()-at);
        if(wait>waitMax){waitMax=wait;longestSource=name;}
        if(low)passiveActive++;
        const release=()=>{active--;if(low)passiveActive--};
        active++;peak=Math.max(peak,active);
        try{
          resolve(send().then(response=>{
            // Release the slot even when a fetch adapter has no status.
            try{observePoll(name,response?.status>=500||response?.status===429);}
            finally{release();drain()}
            return response;},error=>{
            if(low&&!leaving&&!retired&&(!signal.aborted||signal.reason?.name==='TimeoutError'))observePoll(name,true);
            release();
            // WebKit can cancel network activity before it dispatches pagehide.
            // Never start the rest of a poll queue inside a rejection microtask.
            if(!retired)setTimeout(drain,50);
            throw error;
          }));
        }catch(error){release();reject(error);setTimeout(drain,50);}
      }};
      // An old poll must not start minutes later with a stale context.
      const timer=setTimeout(job.cancel,budget);
      if(signal?.aborted){job.cancel();return;}
      signal?.addEventListener('abort',job.cancel,{once:true});
      queue.add(job);
      if(first)initial.add(job);
      // The Canvas UI can only render its newest list response. Promote
      // that request, keeping any older caller inside the normal limit.
      if(prompt||shortcutList)timely.set(name,job);
      drain();
    });
    if(!key)return result.finally(()=>caller?.removeEventListener('abort',cancelCaller));
    const entry={result,control,key,subscribers:0};
    inflight.set(key,entry);
    const clear=()=>{if(inflight.get(key)===entry)inflight.delete(key);};
    result.then(clear,clear);
    return subscribe(entry,caller);
  }
  function subscribe(entry,caller){
    entry.subscribers++;
    return new Promise((resolve,reject)=>{
      let done=false;
      const finish=()=>{
        done=true;entry.subscribers--;caller?.removeEventListener('abort',abort);
      };
      const abort=()=>{
        if(done)return;
        finish();reject(caller.reason||new DOMException('Cancelled','AbortError'));
        if(!entry.subscribers){
          if(inflight.get(entry.key)===entry)inflight.delete(entry.key);
          entry.control.abort();
        }
      };
      caller?.addEventListener('abort',abort,{once:true});
      entry.result.then(response=>{
        if(done)return;
        finish();
        // Give the last reader the original body. Cloning for every
        // reader leaves an unconsumed stream behind on navigation.
        try{resolve(entry.subscribers?response.clone():response);}catch(error){reject(error);}
      },error=>{if(!done){finish();reject(error);}});
    });
  }
  window.VP3ChatStartupRequestsV1=Object.freeze({snapshot:()=>({active,queued:queue.size,peak,scheduled,joined,cancelled,timedOut,waitMax,overflow,cooling,passiveExpired,longestSource,lastTimeout})});
  window.fetch=schedule;
})();
