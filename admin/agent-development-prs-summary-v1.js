(() => {
  'use strict';
  const cfg=window.VP3_DEV_PR_SUMMARY_V1,root=document.querySelector('[data-pr-dashboard-summary]');if(!cfg||!root)return;
  const endpoint=new URL(cfg.endpoint,location.href);if(endpoint.origin!==location.origin)return;
  const status=root.querySelector('[data-pr-summary-status]'),host=root.querySelector('[data-pr-summary-rows]');
  const labels={passed:'Checks passed',failure:'Needs repair',conflict:'Merge conflict',changes_requested:'Changes requested',running:'Running',queued:'Queued',draft:'Draft',merged:'Merged',closed:'Closed',unverified:'Not verified'};
  let timer=0,disposed=false,busy=false,generation=0,controller=null,blockedUntil=0;
  const node=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=String(text);if(cls)n.className=cls;return n;};
  async function api(action,fields={}){
    const gen=generation;controller=new AbortController();const timeout=setTimeout(()=>controller.abort(),21000);
    try{const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'Content-Type':'application/json'},body:JSON.stringify({action,owner_key:cfg.owner_key,csrf_token:cfg.csrf,...fields})});const data=await response.json();
      if(gen!==generation||disposed)throw new DOMException('View changed.','AbortError');
      if(!response.ok||data.ok!==true||data.owner_key!==cfg.owner_key){if([401,403,419].includes(response.status)||data.owner_key&&data.owner_key!==cfg.owner_key){host.replaceChildren();disposed=true;}
        if(data.retry_after)blockedUntil=Date.now()+Math.min(86400,Number(data.retry_after))*1000;throw Object.assign(Error(data.error||'Current GitHub progress could not be verified.'),{clear:data.clear===true});}return data;
    }finally{clearTimeout(timeout);controller=null;}
  }
  function render(rows,records){
    host.replaceChildren(...rows.map(base=>{
      const r=records.get(base.number),row=node('article',undefined,'pr-summary-row'),title=node('a','#'+base.number+' · '+(r?.title||base.title||'Pull request'));
      const target=new URL(cfg.tracker_url,location.href);if(target.origin===location.origin)title.href=target.href;
      const copy=node('div');copy.append(title);const stale=r&&(r.stale||Date.now()/1000-(r.observed_epoch||0)>180);
      const state=stale?'stale':(r?.state||'unverified'),badge=node('span',stale?'Refresh needed':labels[state]||'Not verified','pr-badge');badge.dataset.state=state;copy.append(badge);
      const progress=node('div',undefined,'pr-progress'),fill=node('span');fill.style.width=Math.max(0,Math.min(100,Number(r?.progress)||0))+'%';progress.append(fill);
      row.append(copy,progress,node('p',r?r.finished+'/'+r.total+' checks finished · '+r.counts.success+' passed'+(r.counts.failure?' · '+r.counts.failure+' failed':'')+' · '+new Date(r.observed_at).toLocaleTimeString():'Reading current head…','pr-muted'));return row;
    }));
  }
  async function update(){
    if(disposed||document.hidden||busy)return;busy=true;const gen=++generation;clearTimeout(timer);
    try{
      if(Date.now()<blockedUntil){status.textContent='GitHub updates resume after '+new Date(blockedUntil).toLocaleTimeString()+'.';return;}
      const data=await api('state'),config=data.config;if(!config?.configured){status.textContent='Connect GitHub in Agent Development to see live PR and check progress.';host.replaceChildren();return;}
      const records=new Map((data.records||[]).map(r=>[r.number,r]));let rows,total;
      if(config.watched?.length){total=config.watched.length;rows=config.watched.slice(0,4).map(number=>records.get(number)||{number});}
      else{const found=await api('discover',{revision:config.revision,page:1,mine:true});rows=found.items.slice(0,4);total=found.items.length;}
      render(rows,records);let errors=0;
      for(const row of rows){if(gen!==generation||disposed||document.hidden)return;
        try{const fresh=await api('refresh',{revision:config.revision,number:row.number});records.set(row.number,fresh.record);}
        catch(error){errors++;if(error.clear){records.delete(row.number);row.title='Current access unavailable';}else{const old=records.get(row.number);if(old)old.stale=true;}if(disposed)return;}
        if(gen!==generation)return;render(rows,records);
      }
      status.textContent=config.repository+' · '+rows.length+(total>rows.length?' of '+total:'')+' '+(config.watched?.length?'watched':'recent open')+' PRs · '+(errors?'Some current checks need refresh.':'Last sync '+new Date().toLocaleTimeString())+(data.development?.revisions?.some(r=>['queued','building','outlining'].includes(r.status))?' · Development work is active.':'');
      if(!rows.length)status.textContent='No matching open pull requests. Open the tracker to choose watched PRs.';
    }catch(error){if(gen===generation&&error.name!=='AbortError')status.textContent=error.message;}
    finally{if(gen===generation){busy=false;if(!disposed&&!document.hidden)timer=setTimeout(()=>void update(),Math.max(120000,blockedUntil-Date.now()));}}
  }
  document.addEventListener('visibilitychange',()=>{if(document.hidden){generation++;busy=false;clearTimeout(timer);controller?.abort();}else void update();});
  window.addEventListener('pagehide',()=>{disposed=true;generation++;clearTimeout(timer);controller?.abort();});
  void update();
})();
