(() => {'use strict';
 const cfg=window.VP3_GITHUB_ADMIN_UPDATES_V1,host=document.querySelector('[data-github-admin-update]');if(!cfg||!host)return;
 // The dashboard and full tracker already own their observation loop.
 const observe=!window.VP3_DEV_PR_TRACKER_V1&&!window.VP3_DEV_PR_SUMMARY_V1;
 const tracker=new URL(cfg.tracker,location.href),github=new URL(cfg.github,location.href);if(tracker.origin!==location.origin||github.origin!==location.origin)return;
 let generation=0,timer=0,disposed=false,busy=false,controller=null,shown='',revision='',backoff=0;
 const storage='vp3-github-dismissed:'+cfg.owner_key;let dismissed='';try{dismissed=sessionStorage.getItem(storage)||'';}catch{}
 const clear=()=>{host.hidden=true;host.querySelector('[data-github-update-text]').textContent='';shown='';};
 async function api(endpoint,action,fields={}){const gen=generation,c=new AbortController();controller=c;const timeout=setTimeout(()=>c.abort(),21000);
  try{const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:c.signal,headers:{'Content-Type':'application/json'},body:JSON.stringify({action,owner_key:cfg.owner_key,csrf_token:cfg.csrf,...fields})});const data=await response.json();
   if(gen!==generation||disposed)throw new DOMException('View changed','AbortError');if(!response.ok||data.ok!==true||data.owner_key!==cfg.owner_key){if(data.retry_after)backoff=Date.now()+Math.min(86400,Number(data.retry_after))*1000;if(data.clear)clear();throw Error('GitHub updates need a fresh connection.');}return data;
  }finally{clearTimeout(timeout);if(controller===c)controller=null;}
 }
 async function update(){if(disposed||busy||document.hidden)return;busy=true;const gen=++generation;clearTimeout(timer);
  try{if(Date.now()<backoff)return;const state=(await api(github,'state')).state;if(gen!==generation)return;if(revision&&revision!==state.revision)clear();revision=state.revision;
   if(!state.connected||!state.updates){clear();return;}
   if(observe){const data=await api(tracker,'state'),config=data.config;if(config?.configured){let numbers=config.watched?.slice(0,3)||[];
     if(!numbers.length)numbers=(await api(tracker,'discover',{revision:config.revision,page:1,mine:true})).items.slice(0,3).map(r=>r.number);
     for(const number of numbers){if(gen!==generation||document.hidden)return;await api(tracker,'refresh',{revision:config.revision,number});}
   }}
   const events=(await api(github,'events',{revision})).events;if(gen!==generation)return;const latest=events[0];if(!latest||latest.id===dismissed){clear();return;}
   shown=latest.id;host.querySelector('[data-github-update-text]').textContent=latest.repository+' · PR #'+latest.number+' · '+latest.label;host.hidden=false;
  }catch(error){if(gen===generation&&error.name!=='AbortError')clear();}
  finally{if(gen===generation){busy=false;if(!disposed&&!document.hidden)timer=setTimeout(()=>void update(),Math.max(120000,backoff-Date.now()));}}
 }
 host.querySelector('[data-github-update-dismiss]').addEventListener('click',()=>{dismissed=shown;try{sessionStorage.setItem(storage,dismissed);}catch{}clear();});
 document.addEventListener('visibilitychange',()=>{generation++;busy=false;clearTimeout(timer);controller?.abort();if(!document.hidden)void update();});window.addEventListener('pagehide',()=>{disposed=true;generation++;clearTimeout(timer);controller?.abort();clear();});void update();
})();
