(() => {
  'use strict';
  // Keep catalog activity on the approved Main Feed. No browser storage, push or audio requests.
  window.VP3HostingChatV1 = ({scope,thread,append}) => {
    let busy=false, last=0, version='', binding='', timer=0, fast=false, queued=false, fastUntil=0;
    const node=(tag,txt,parent,cls='')=>{
      const el=document.createElement(tag);el.className=cls;el.textContent=txt;parent.append(el);return el;
    };
    const labels={uploaded:'Uploaded',connected:'Connected',verified:'Verified',active:'VP3 only'};
    function paint(el,card) {
      const body=el.querySelector('.message-body');
      if(!body)return;
      const old=body.querySelector('.vp3-host-card');
      const expanded=old?.querySelector('details')?.open??false;
      const filter=old?.querySelector('input')?.value||'';
      const focus=!!old&&old.contains(document.activeElement);
      const songs=card.songs, total=songs.length;
      const active=songs.filter(s=>s.stage==='active').length;
      const linked=songs.filter(s=>s.stage!=='uploaded').length;
      const section=document.createElement('section');
      section.className='vp3-host-card';
      node('small','MEDIA & ENTERTAINMENT  /  '+card.site,section,'vh-kicker');
      const intro=node('div','',section,'vh-heading');
      node('strong','Stoneward music',intro);
      const status=node('span',card.uploading?'Uploading':active===total&&total?'VP3 hosting active':'Catalog activity',intro);
      if(card.uploading)status.className='vh-live';
      if(card.uploading)node('p','Sending “'+card.uploading+'” to VP3',section,'vh-current');
      const counts=node('div','',section,'vh-counts');
      for(const [number,label] of [[total,'Uploaded'],[linked,'Connected'],[active,'VP3 only']]){
        const item=node('div','',counts);node('strong',String(number),item);node('span',label,item);
      }
      if(total){
        const details=node('details','',section);details.open=expanded;
        node('summary','All songs ('+total+')',details);
        const input=node('input','',details);
        input.type='search';input.placeholder='Find a song';input.setAttribute('aria-label','Find a song');
        input.value=filter;input.hidden=total<7;
        const list=node('ol','',details);
        const show=()=>{
          const q=input.value.trim().toLocaleLowerCase();
          list.replaceChildren();
          for(const song of songs){
            if(q&&!song.title.toLocaleLowerCase().includes(q))continue;
            const row=node('li','',list);
            node('span',song.title,row);node('small',labels[song.stage]||'Review',row);
          }
          if(!list.children.length)node('li','No matching songs',list);
        };
        input.oninput=show;show();
        if(!expanded){
          const latest=node('div','',section,'vh-latest');
          node('span',songs[0].title,latest);node('small',labels[songs[0].stage]||'Review',latest);
          details.ontoggle=()=>{latest.hidden=details.open;};
        }
      }
      const footer=node('footer','',section);
      node('time',new Date(card.updated_ms).toLocaleString(),footer);
      if(Number.isSafeInteger(card.workspace_id)&&card.workspace_id>0){
        const link=node('a','Open VP3 catalog ↗',footer);
        link.href=new URL('music-library.php?workspace='+card.workspace_id,location.href);
        link.target='_blank';link.rel='noopener';
      }
      if(old)old.replaceWith(section);else body.append(section);
      if(focus)(section.querySelector('input:not([hidden])')||section.querySelector('summary'))?.focus({preventScroll:true});
    }
    const key=v=>v&&[v.owner,v.agent,v.conversation,v.revision].join('/');
    async function refresh(force=false){
      if(busy){queued=queued||force;return;}
      const s=scope();
      if(!s?.conversation||!s.owner||!s.csrf_token||document.hidden||navigator.onLine===false)return;
      if(binding!==key(s)){binding=key(s);version='';last=0;fast=false;}
      if(Date.now()>=fastUntil)fast=false;
      const elapsed=Date.now()-last;
      if(!force&&elapsed<(fast?2500:18000))return;
      busy=true;last=Date.now();clearTimeout(timer);
      const controller=new AbortController(), timeout=setTimeout(()=>controller.abort(),8000);
      try{
        const res=await fetch(new URL('api/music-hosting-activity-v1.php',location.href),{
          method:'POST',credentials:'same-origin',redirect:'error',cache:'no-store',signal:controller.signal,
          body:new URLSearchParams({...s,version:force?'':version})});
        const reply=await res.json(), live=scope();
        if(key(live)!==key(s)||s.csrf_token!==live?.csrf_token)return;
        if(!res.ok||!reply.ok){
          if(res.status===403)thread.querySelectorAll('.vp3-host-card').forEach(n=>n.remove());
          version='';fast=false;return;
        }
        if(reply.cards===null)return;
        const ids=new Set();fast=false;
        for(const card of reply.cards){
          const id=card.message_id;
          if(!Number.isSafeInteger(id)||id<1||!Array.isArray(card.songs))continue;
          const recent=Date.now()-card.updated_ms<120000;
          fast=fast||recent||!!card.uploading;
          if(fast)fastUntil=Date.now()+120000;
          const el=thread.querySelector('[data-chat-message-id="'+id+'"]')||(recent?append(id):null);
          if(!el)continue;
          ids.add(String(id));paint(el,card);
        }
        thread.querySelectorAll('.vp3-host-card').forEach(n=>{
          if(!ids.has(n.closest('[data-chat-message-id]')?.dataset.chatMessageId))n.remove();
        });
        version=reply.version;
      }catch(_){fast=false;}
      finally{
        clearTimeout(timeout);busy=false;
        const forceNext=queued;queued=false;
        timer=setTimeout(()=>void refresh(forceNext),forceNext?100:fast?3000:20000);
      }
    }
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)void refresh(true);});
    window.addEventListener('pageshow',()=>void refresh(true));
    return {refresh};
  };
})();
