(() => {'use strict';
  const cfg=window.VP3_GITHUB_WORKSPACE_V1,root=document.querySelector('[data-github-workspace]');if(!cfg||!root)return;
  const $=s=>root.querySelector(s),repo=$('[data-github-repository]'),cards=$('[data-github-cards]'),status=$('[data-github-status]'),events=$('[data-github-events]');
  const endpoint=new URL(cfg.endpoint,location.href);if(endpoint.origin!==location.origin)return;
  const node=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=String(text);if(cls)n.className=cls;return n;};
  const link=(text,url)=>{const a=node('a',text);try{const u=new URL(url);if(u.origin!=='https://github.com'||u.username||u.password)throw Error();a.href=u.href;a.target='_blank';a.rel='noopener noreferrer';}catch{}return a;};
  let generation=0,controller=null,timer=0,paused=false,busy=false,disposed=false,page=1,next=null,state=null,backoff=0;
  function stop(){generation++;busy=false;clearTimeout(timer);controller?.abort();}
  async function api(action,fields={}){
    const gen=generation,c=new AbortController();controller=c;const timeout=setTimeout(()=>c.abort(),21000);
    try{const r=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:c.signal,headers:{'Content-Type':'application/json'},body:JSON.stringify({action,owner_key:cfg.owner_key,csrf_token:cfg.csrf,revision:state?.revision,...fields})});const d=await r.json();
      if(gen!==generation||disposed)throw new DOMException('View changed','AbortError');if(!r.ok||d.ok!==true||d.owner_key!==cfg.owner_key){const e=Object.assign(Error(d.error||'GitHub could not be verified.'),{clear:d.clear===true,status:r.status});if(d.retry_after)backoff=Date.now()+Math.min(86400,Number(d.retry_after))*1000;throw e;}return d;
    }finally{clearTimeout(timeout);if(controller===c)controller=null;}
  }
  function render(base,record){const card=node('article',undefined,'pr-card');card.dataset.pr=String(base.number);const r=record||base;card.append(link('#'+r.number+' · '+(r.title||'Pull request'),r.url));
    if(record){const badge=node('span',r.state,'pr-badge');badge.dataset.state=r.state;card.append(badge,node('p','Head '+r.head.slice(0,12),'pr-muted'));const progress=node('progress');progress.max=Math.max(1,r.total);progress.value=r.finished;progress.setAttribute('aria-label','Checks finished');card.append(progress,node('p',r.finished+'/'+r.total+' discovered checks finished · '+r.counts.success+' passed · '+r.counts.failure+' failed'));
      const details=node('details'),summary=node('summary','Checks & workflows');details.append(summary);for(const row of [...r.checks,...r.workflows])details.append(node('p',row.name+' · '+row.state));card.append(details);
    }else card.append(node('p','Reading current head…','pr-muted'));return card;}
  async function update(){if(busy||disposed||paused||document.hidden)return;busy=true;const gen=++generation;clearTimeout(timer);
    try{
      if(Date.now()<backoff){status.textContent='GitHub updates resume after '+new Date(backoff).toLocaleTimeString()+'.';return;}
      status.textContent='Reading your GitHub connection…';const old=repo.value,newState=(await api('state')).state;if(gen!==generation)return;
      if(state&&state.revision!==newState.revision){cards.replaceChildren();events.replaceChildren();}state=newState;
      repo.replaceChildren(...state.repositories.map(r=>{const o=node('option',r.full_name);o.value=String(r.id);return o;}));if(state.repositories.some(r=>String(r.id)===old))repo.value=old;
      if(!state.connected||!repo.value){cards.replaceChildren();events.replaceChildren();status.textContent='Connect GitHub and choose repositories in Connections.';return;}
      const found=await api('list',{repository_id:Number(repo.value),page});if(gen!==generation)return;next=found.next_page;cards.replaceChildren(...found.items.map(r=>render(r)));
      for(const base of found.items){if(gen!==generation||paused||document.hidden)return;status.textContent='Reading PR #'+base.number+'…';
        try{const d=await api('pr',{repository_id:Number(repo.value),number:base.number});if(gen!==generation)return;cards.querySelector('[data-pr="'+base.number+'"]')?.replaceWith(render(base,d.record));}
        catch(e){if(e.name==='AbortError')throw e;if(e.clear)cards.replaceChildren();throw e;}
      }
      const feed=(await api('events')).events;if(gen!==generation)return;events.replaceChildren(...feed.map(e=>{const article=node('article',undefined,'github-event');article.append(link('#'+e.number+' · '+e.title,e.url),node('p',e.label+' · '+new Date(e.epoch*1000).toLocaleString()));return article;}));
      if(!feed.length)events.append(node('p','No new milestones since tracking began.'));
      status.textContent=found.items.length?'Current heads observed at '+new Date().toLocaleTimeString()+'. Updates refresh every 90 seconds.':'No open pull requests in this repository.';
    }catch(e){if(gen===generation&&e.name!=='AbortError'){if(e.clear){cards.replaceChildren();events.replaceChildren();}status.textContent=e.message;}}
    finally{if(gen===generation){busy=false;$('[data-github-prev]').disabled=page===1;$('[data-github-next]').disabled=!next;$('[data-github-page]').textContent='Page '+page;if(!paused&&!document.hidden&&!disposed)timer=setTimeout(()=>void update(),Math.max(90000,backoff-Date.now()));}}
  }
  repo.addEventListener('change',()=>{stop();cards.replaceChildren();page=1;void update();});$('[data-github-refresh]').addEventListener('click',()=>{stop();void update();});
  $('[data-github-pause]').addEventListener('click',e=>{paused=!paused;stop();e.currentTarget.textContent=paused?'Resume updates':'Pause updates';if(!paused)void update();});
  $('[data-github-prev]').addEventListener('click',()=>{if(page>1){stop();page--;void update();}});$('[data-github-next]').addEventListener('click',()=>{if(next){stop();page=next;void update();}});
  document.addEventListener('visibilitychange',()=>{stop();if(!document.hidden)void update();});window.addEventListener('pagehide',()=>{disposed=true;stop();});void update();
})();
