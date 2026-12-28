(() => {
  'use strict';
  // Keep catalog activity on the approved Main Feed. No browser storage, push or audio requests.
  window.VP3HostingChatV1 = ({scope,thread,append}) => {
    let busy=false, last=0, version='', binding='', timer=0, fast=false, queued=false, fastUntil=0;
    const node=(tag,txt,parent,cls='')=>{
      const el=document.createElement(tag);el.className=cls;el.textContent=txt;parent.append(el);return el;
    };
    const labels={uploaded:'Uploaded',connected:'Connected',verified:'Verified',active:'VP3 only'};
    const positive=n=>Number.isSafeInteger(n)&&n>0;
    const join=items=>items.filter(Boolean).join(' · ');
    const duration=seconds=>positive(seconds)?Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0'):'';
    function artwork(parent,item,albumOnly=false) {
      const direct=!albumOnly&&positive(item.song_photo)&&positive(item.track_id);
      const album=positive(item.album_photo)&&positive(item.album_id);
      const wrap=node('span','♫',parent,'vh-art');
      wrap.setAttribute('aria-hidden','true');
      let url='';
      if(direct||album&&(albumOnly||!item.thumbnail)) {
        // Resolve through the native, access-checked VP3 renderer, never a publisher-supplied URL.
        const query=direct?'type=track&id='+item.track_id+'&v='+item.song_photo:'type=album&id='+item.album_id+'&v='+item.album_photo;
        url=new URL('artist-music-image.php?'+query,location.href).href;
      } else if(typeof item.thumbnail==='string'&&item.thumbnail.length<=13400&&/^data:image\/(?:jpeg|png|webp);base64,[A-Za-z0-9+/]+=*$/.test(item.thumbnail)){
        url=item.thumbnail;
      }
      if(!url)return;
      const img=node('img','',wrap);
      img.alt='';img.width=img.height=60;img.loading='lazy';img.decoding='async';
      img.onerror=()=>img.remove();
      img.src=url;
      if(album&&!albumOnly&&(direct||item.thumbnail))artwork(wrap,item,true);
    }
    function songLine(parent,song,status) {
      const line=node('div','',parent,'vh-record');
      artwork(line,song);
      const text=node('div','',line,'vh-text');
      node('strong',song.title,text);
      const info=join([song.artist,song.album,positive(song.track_number)?'Track '+song.track_number:'',duration(song.duration_seconds)]);
      if(info)node('span',info,text);
      const src={song:'Song artwork',album:'Album cover',none:'No cover'}[song.artwork];
      const detail=join([song.genre,song.isrc,src,song.latest==='synced'?'Catalog synced':song.latest==='linked'?'Matched in VP3':'']);
      if(detail)node('span',detail,text,'vh-source');
      if(status)node('small',status,line,'vh-state');
    }
    function paint(el,card) {
      const body=el.querySelector('.message-body');
      if(!body)return;
      const old=body.querySelector('.vp3-host-card');
      const expanded=old?.querySelector('details')?.open??false;
      const filter=old?.querySelector('input')?.value||'';
      const focus=old?.contains(document.activeElement)?document.activeElement:null;
      const opened=new Set(Array.from(old?.querySelectorAll('[data-album][open]')||[],n=>n.dataset.album));
      const songs=card.songs, total=songs.length;
      const groups=new Map();
      for(const s of songs){
        if(!positive(s.album_id)||!s.album)continue;
        if(!groups.has(s.album_id))groups.set(s.album_id,[]);
        groups.get(s.album_id).push(s);
      }
      let albums=!!groups.size&&old?.dataset.view==='albums';
      const active=songs.filter(s=>s.stage==='active').length;
      const linked=songs.filter(s=>s.stage!=='uploaded').length;
      const section=document.createElement('section');
      section.className='vp3-host-card';
      node('small','MEDIA & ENTERTAINMENT  /  '+card.site,section,'vh-kicker');
      const intro=node('div','',section,'vh-heading');
      node('strong','Stoneward music',intro);
      const syncing=card.preview?.phase==='syncing';
      const status=node('span',card.uploading?(syncing?'Syncing':'Uploading'):active===total&&total?'VP3 hosting active':'Catalog activity',intro);
      if(card.uploading){
        status.className='vh-live';
        const current=node('div','',section,'vh-current');
        current.setAttribute('role','status');
        songLine(current,{...card.preview,title:card.uploading},syncing?'Updating catalog':'Sending to VP3');
      }
      const counts=node('div','',section,'vh-counts');
      for(const [number,label] of [[total,'In VP3'],[linked,'Connected'],[active,'VP3 only']]){
        const item=node('div','',counts);node('strong',String(number),item);node('span',label,item);
      }
      if(total){
        const details=node('details','',section);details.open=expanded;
        const toggle=node('summary','Explore catalog',details);
        const tabs=node('div','',details,'vh-tabs');
        tabs.setAttribute('role','group');tabs.setAttribute('aria-label','Catalog view');
        const songButton=node('button','Songs ('+total+')',tabs);
        const albumButton=node('button','Albums ('+groups.size+')',tabs);
        for(const b of [songButton,albumButton])b.type='button';
        albumButton.disabled=!groups.size;
        const input=node('input','',details);
        input.type='search';input.placeholder='Search songs, artists, albums or ISRC';input.setAttribute('aria-label',input.placeholder);
        input.value=filter;input.hidden=total<7&&!filter;
        const list=node('div','',details,'vh-list');
        const show=()=>{
          songButton.setAttribute('aria-pressed',String(!albums));
          albumButton.setAttribute('aria-pressed',String(albums));
          section.dataset.view=albums?'albums':'songs';
          const q=input.value.trim().toLocaleLowerCase();
          const match=s=>!q||join([s.title,s.album,s.artist,s.isrc,s.genre]).toLocaleLowerCase().includes(q);
          const rows=(items,parent)=>{
            if(!items.length)return;
            const ol=node('ol','',parent);
            for(const song of items)songLine(node('li','',ol),song,labels[song.stage]||'Review');
          };
          list.replaceChildren();
          if(!details.open)return;
          if(!albums)rows(songs.filter(match),list);
          else for(const [id,tracks] of groups){
            const matched=tracks.filter(match);
            if(!matched.length)continue;
            const album=tracks[0], key=String(id);
            const group=node('details','',list,'vh-group');group.dataset.album=key;
            const heading=node('summary','',group);
            artwork(heading,album,true);
            const text=node('div','',heading,'vh-text');
            node('strong',album.album,text);
            node('span',join([album.release_date,tracks.length+(tracks.length===1?' song':' songs'),album.album_photo?'':'No album cover']),text);
            group.open=opened.has(key)||!!q;
            const render=()=>{
              if(group.open&&!group.querySelector('ol'))rows(matched.sort((a,b)=>((a.track_number||1e9)-(b.track_number||1e9))||a.title.localeCompare(b.title)),group);
            };
            render();
            group.ontoggle=()=>{if(group.open)opened.add(key);else opened.delete(key);render();};
          }
          if(!list.children.length)node('p','No matching '+(albums?'albums':'songs'),list);
        };
        songButton.onclick=()=>{albums=false;show();};
        albumButton.onclick=()=>{albums=true;show();};
        input.oninput=show;
        const latest=node('div','',section,'vh-latest');
        const update=()=>{
          latest.hidden=details.open||!!card.uploading;
          if(!latest.hidden&&!latest.children.length)songLine(latest,songs[0],labels[songs[0].stage]||'Review');
          toggle.textContent=details.open?'Close catalog':join([total+(total===1?' song':' songs'),groups.size?groups.size+(groups.size===1?' album':' albums'):'']);
          show();
        };
        update();toggle.onclick=event=>{event.preventDefault();details.open=!details.open;update();};
      }
      const footer=node('footer','',section);
      node('time',new Date(card.updated_ms).toLocaleString(),footer);
      if(positive(card.workspace_id)){
        const link=node('a','Open VP3 catalog ↗',footer);
        link.href=new URL('music-library.php?workspace='+card.workspace_id,location.href);
        link.target='_blank';link.rel='noopener';
      }
      if(old)old.replaceWith(section);else body.append(section);
      if(focus){
        const selector=focus.matches('input')?'input':focus.matches('button')?'.vh-tabs [aria-pressed=true]':
          focus.closest('.vh-group')?'[data-album="'+focus.closest('.vh-group').dataset.album+'"] summary':focus.matches('a')?'footer a':'summary';
        const next=section.querySelector(selector)||section.querySelector('summary');
        next?.focus({preventScroll:true});
        if(next?.matches('input'))next.setSelectionRange(focus.selectionStart,focus.selectionEnd);
      }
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
