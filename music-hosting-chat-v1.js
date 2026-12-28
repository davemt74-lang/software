(() => {
  'use strict';
  // Keep catalog activity on the approved Main Feed. Playback is user-initiated and uses the native catalog route.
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
    // Reuse the same element across import progress, catalog refreshes, searches
    // and album toggles. An upload preview never supplies a playback URL.
    const players=new Map();
    function dispose(panel) {
      const state=players.get(panel);
      if(!state)return;
      players.delete(panel);
      state.listening?.detach(true);
      state.audio.pause();
      state.audio.removeAttribute('src');
      state.audio.load();
    }
    function removeCard(panel){dispose(panel);panel.remove();}
    function makePlayer(panel) {
      const container=node('div','',panel,'vh-player');
      const now=node('div','',container,'vh-latest');
      const queue=node('div','',container,'vh-queue');
      const previous=node('button','‹',queue);
      const picker=node('select','',queue);
      const next=node('button','›',queue);
      let audio=node('audio','',container,'vh-audio'), listening=null;
      const problem=node('div','',container,'vh-playback-error');
      const message=node('span','',problem);
      const retry=node('button','Retry',problem);
      problem.hidden=true;problem.setAttribute('role','status');

      picker.setAttribute('aria-label','Playlist');
      previous.setAttribute('aria-label','Previous song');
      next.setAttribute('aria-label','Next song');
      for(const b of [previous,next,retry])b.type='button';
      let tracks=[], index=-1, currentId=0, sequence=0, receipt='';
      const attached=()=>container.isConnected&&players.has(panel);
      function failed(){
        if(!attached()||!audio.hasAttribute('src'))return;
        message.textContent='Playback unavailable. Check your connection or try another song.';
        problem.hidden=false;
      }
      function choose(i,play=false,reload=false){
        const song=tracks[i];
        if(!song)return;
        index=i;
        previous.disabled=i===0;next.disabled=i===tracks.length-1;
        picker.value=String(song.track_id);

        const identity=JSON.stringify(song);
        if(receipt!==identity){
          receipt=identity;now.replaceChildren();
          songLine(now,song,labels[song.stage]||'In VP3');
        }
        for(const button of panel.querySelectorAll('[data-vh-track]'))
          button.setAttribute('aria-current',String(button.dataset.vhTrack===picker.value));
        if(currentId!==song.track_id||reload){
          currentId=song.track_id;
          // Each track gets its own native listening session. Never bind a
          // previous song's analytics handle to a new source.
          sequence++;listening?.detach();audio.pause();problem.hidden=true;
          const old=audio;
          old.onerror=old.onplay=old.onended=null;
          audio=document.createElement('audio');
          audio.className='vh-audio';audio.preload='none';audio.controls=true;
          audio.volume=old.volume;audio.muted=old.muted;
          old.replaceWith(audio);old.removeAttribute('src');old.load();
          audio.src=new URL('artist-track-audio.php?track='+currentId,location.href).href;
          const identity=scope(), live=window.STONEFELLOW_CHAT;
          const owner=Number(identity?.owner),token=identity?.csrf_token;
          // VP3's native catalog namespace is distinct from legacy track IDs.
          listening=window.VP3MusicListeningV1?.attach(audio,{
            trackId:1000000000+currentId,listenerUserId:owner,csrf:token,endpoint:live?.playbackEndpoint,
            isCurrent:()=>Number(scope()?.owner)===owner&&scope()?.csrf_token===token,
            startContext:()=>({source:'agent_chat',source_url:location.origin+location.pathname}),
            onStart:()=>window.dispatchEvent(new Event('vp3:playback-history-changed'))
          });
          audio.onerror=failed;
          audio.onplay=()=>{problem.hidden=true;};
          audio.onended=()=>{if(attached()&&index+1<tracks.length)choose(index+1,true);};
        }
        audio.setAttribute('aria-label','Play '+song.title);
        if(!play||!attached())return;
        const attempt=++sequence;
        audio.play().catch(error=>{
          if(attempt===sequence&&error.name!=='AbortError')failed();
        });
      }
      previous.onclick=()=>choose(index-1,true);
      next.onclick=()=>choose(index+1,true);
      picker.onchange=()=>choose(picker.selectedIndex,true);
      retry.onclick=()=>choose(index,true,true);
      const state={get audio(){return audio;},get listening(){return listening;},container,
        get current(){return currentId;},
        start(id){choose(tracks.findIndex(song=>song.track_id===id),true,!!audio.error);},
        update(items){
          if(currentId&&tracks.some(t=>t.track_id===currentId)){
            // New confirmations enter the end of an active playlist.
            const pending=new Map(items.map(t=>[t.track_id,t]));
            const keep=[];
            for(const song of tracks)if(pending.has(song.track_id)){
              keep.push(pending.get(song.track_id));pending.delete(song.track_id);
            }
            items=[...keep,...pending.values()];
          }
          tracks=items;
          queue.hidden=items.length<2;
          const options=items.map((song,i)=>{
            const option=document.createElement('option');
            option.value=String(song.track_id);
            option.textContent=(i+1)+' / '+items.length+'   '+join([song.title,song.album]);
            return option;
          });
          picker.replaceChildren(...options);
          const selected=items.findIndex(song=>song.track_id===currentId);
          choose(selected<0?0:selected);
        }
      };
      players.set(panel,state);
      return state;
    }
    thread.addEventListener('play',event=>{
      const active=event.target;
      if(!active.matches?.('audio,video'))return;
      for(const {audio} of players.values())if(audio!==active&&!audio.paused)audio.pause();
      if(active.matches('.vh-audio')){
        for(const other of document.querySelectorAll('audio.chat-audio-player'))if(!other.paused)other.pause();
      }
    },true);
    document.addEventListener('visibilitychange',()=>{
      for(const {listening} of players.values()){
        if(document.hidden)listening?.flush(true);else listening?.resetClock();
      }
    });
    // Main Feed history can be replaced outside the card renderer.
    new MutationObserver(()=>{
      for(const panel of players.keys())if(!thread.contains(panel))dispose(panel);
    }).observe(thread,{childList:true,subtree:true});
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
      const section=old||document.createElement('section');
      section.className='vp3-host-card';
      const available=new Map();
      for(const song of songs)if(positive(song.track_id)&&Object.hasOwn(labels,song.stage))
        available.set(song.track_id,song);
      if(!available.size||section.dataset.workspace!==String(card.workspace_id))dispose(section);
      section.dataset.workspace=String(card.workspace_id);
      let player=players.get(section);
      for(const child of Array.from(section.children))if(child!==player?.container)child.remove();
      const header=document.createDocumentFragment();
      node('small','MEDIA & ENTERTAINMENT  /  '+card.site,header,'vh-kicker');
      const intro=node('div','',header,'vh-heading');
      node('strong','Stoneward music',intro);
      const syncing=card.preview?.phase==='syncing';
      const status=node('span',card.uploading?(syncing?'Syncing':'Uploading'):active===total&&total?'VP3 hosting active':'Catalog activity',intro);
      if(card.uploading){
        status.className='vh-live';
        const current=node('div','',header,'vh-current');
        current.setAttribute('role','status');
        songLine(current,{...card.preview,title:card.uploading},syncing?'Updating catalog':'Sending to VP3');
      }
      const counts=node('div','',header,'vh-counts');
      for(const [number,label] of [[total,'In VP3'],[linked,'Connected'],[active,'VP3 only']]){
        const item=node('div','',counts);node('strong',String(number),item);node('span',label,item);
      }
      section.prepend(header);
      if(available.size){
        player=player||makePlayer(section);
        player.update(Array.from(available.values()));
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
            for(const song of items){
              const row=node('li','',ol);
              songLine(row,song,labels[song.stage]||'Review');
              if(available.has(song.track_id)){
                const play=node('button','▶',row,'vh-pick');
                play.type='button';play.dataset.vhTrack=String(song.track_id);
                play.setAttribute('aria-label','Play '+song.title);
                play.setAttribute('aria-current',String(player.current===song.track_id));
                play.onclick=()=>player.start(song.track_id);
              }
            }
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
        const latest=player?null:node('div','',section,'vh-latest');
        const update=()=>{
          if(latest)latest.hidden=details.open||!!card.uploading;
          if(latest&&!latest.hidden&&!latest.children.length)songLine(latest,songs[0],labels[songs[0].stage]||'Review');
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
      if(!old)body.append(section);
      if(focus&&!focus.isConnected){
        const selector=focus.matches('input')?'input':focus.matches('button')?'.vh-tabs [aria-pressed=true]':
          focus.closest('.vh-group')?'[data-album="'+focus.closest('.vh-group').dataset.album+'"] summary':focus.matches('a')?'footer a':'summary';
        const next=section.querySelector(selector)||section.querySelector('summary');
        next?.focus({preventScroll:true});
        if(next?.matches('input'))next.setSelectionRange(focus.selectionStart,focus.selectionEnd);
      }
    }
    const key=v=>v&&[v.owner,v.agent,v.conversation,v.revision].join('/');
    async function refresh(force=false){
      const s=scope();
      if(binding&&(!s||key(s)!==binding)){
        thread.querySelectorAll('.vp3-host-card').forEach(removeCard);
        version='';last=0;
      }
      if(busy){queued=queued||force;return;}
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
        const live=scope();
        if([401,403].includes(res.status)&&key(live)===key(s)){
          thread.querySelectorAll('.vp3-host-card').forEach(removeCard);
          version='';fast=false;return;
        }
        const reply=await res.json();
        if(key(scope())!==key(s)||s.csrf_token!==scope()?.csrf_token)return;
        if(!res.ok||!reply.ok){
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
          if(!ids.has(n.closest('[data-chat-message-id]')?.dataset.chatMessageId))removeCard(n);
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
