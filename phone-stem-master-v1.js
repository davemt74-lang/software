(()=>{
  'use strict';
  const endpoint=new URL('api/phone-location-v1.php?mix_review=1',location.href),letters='ABC';
  const names=['Open','Balanced','Forward'],partFrames=288000;
  const clock=s=>Math.floor(s/60)+':'+String(Math.floor(s)%60).padStart(2,'0')+'.'+String(Math.floor(s*10)%10);
  function add(p,tag,value,cls){
    const n=document.createElement(tag);if(value)n.textContent=value;if(cls)n.className=cls;p.append(n);return n;
  }
  function button(p,text,action){const b=add(p,'button',text);b.type='button';b.onclick=action;return b;}
  function wavHeader(n){
    const h=new ArrayBuffer(44),v=new DataView(h);
    for(const [k,s] of [[0,'RIFF'],[8,'WAVEfmt '],[36,'data']])for(let i=0;i<s.length;i++)v.setUint8(k+i,s.charCodeAt(i));
    for(const [i,x] of [[4,36+n],[16,16],[20,131073],[24,48000],[28,192000],[32,1048580],[40,n]])v.setUint32(i,x,true);
    return h;
  }
  window.VP3MixReviews=()=>{
    const host=document.getElementById('phone-mix-reviews');
    if(!host)return null;
    const panel=host.closest('[role=tabpanel]');
    let device,tag='',controller,selection='',refreshing=false,last=0,active=null,url='',serial=0,expiry;
    const visible=()=>device&&!panel?.hidden&&!document.hidden&&navigator.onLine!==false;
    function release(){
      if(active){active.pause();active.removeAttribute('src');active.load();active=null;}
      if(url)URL.revokeObjectURL(url);url='';
    }
    function clear(){
      controller?.abort();controller=null;serial++;release();clearTimeout(expiry);
      host.replaceChildren();host.hidden=true;selection='';refreshing=false;last=0;
    }
    async function request(action,fields,signal){
      const r=await fetch(endpoint,{method:'POST',mode:'same-origin',redirect:'error',credentials:'same-origin',cache:'no-store',signal,
        headers:{'Content-Type':'application/json','X-VP3-Phone':'1'},
        body:JSON.stringify({action,device_id:device.id,generation:device.generation,...fields})});
      if(action==='block'&&r.ok){
        const bytes=await r.arrayBuffer();
        const hash=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),x=>x.toString(16).padStart(2,'0')).join('');
        if(hash!==r.headers.get('X-VP3-Digest'))throw Error('Incomplete audio. Load this version again.');
        return bytes;
      }
      const data=await r.json().catch(()=>null);
      if(!r.ok||!data?.ok)throw Error(data?.error||'Review unavailable. Check your connection.');
      return data;
    }
    function review(original){
      const batch=original.passages,section=batch?.find(s=>!s.done);
      const row=section?{...original,...section,pair:true}:original;
      clear();selection=row.id;host.hidden=false;
      const signal=(controller=new AbortController()).signal;
      const box=add(host,'article');
      box.tabIndex=-1;box.dataset.mixReview=row.id;
      button(box,'All mix reviews',()=>{clear();void refresh();});
      const count=row.pair?2:3,labels=row.pair?['Original','Revision','No difference','Needs work']:names;
      add(box,'h2',section?'Passage '+(section.index+1)+' of '+batch.length:row.pair?'Blind revision review':'Blind mix review');
      add(box,'p',clock(row.from/48000)+' – '+clock((row.from+row.frames)/48000)+' · '+new Date(row.created*1000).toLocaleString());
      add(box,'p',section?'Compare both clips or leave this passage unanswered. Each decision is saved separately.':row.pair?'Listen to both clips, then send your preference or ask for another edit.':'Play A, B and C, then choose a favorite. Your notes and choice go privately to the artist.');
      const status=add(box,'p','Choose a version.');status.role='status';
      const actions=add(box,'section'),switcher=add(actions,'div','','phone-media-review-actions');
      const player=add(actions,'audio');player.controls=true;player.preload='metadata';player.hidden=true;
      const heard=new Set(),notes=[];let loaded=-1,busy=false;
      const text=add(actions,'textarea');text.maxLength=400;text.rows=2;text.placeholder='What did you hear?';
      text.setAttribute('aria-label','Listening note');
      const mark=button(actions,'Add note at playhead',()=>{
        const value=text.value.trim();
        if(!value||busy||loaded<0||notes.length>=12)return;
        notes.push({text:value,slot:loaded,ms:Math.round(player.currentTime*1000)});text.value='';drawNotes();update();
      });
      const list=add(actions,'div'),decide=add(actions,'div','','phone-media-review-actions');
      const choice=add(decide,'select');choice.setAttribute('aria-label','My favorite');
      choice.add(new Option('Choose a favorite',''));
      for(let i=0;i<labels.length;i++)choice.add(new Option(i<count?letters[i]:labels[i],i));
      if(section){text.hidden=true;mark.hidden=true;}
      const finish=result=>{
        const next={...original,passages:result.passages};
        if(next.passages.some(p=>!p.done)){review(next);return;}
        clearTimeout(expiry);release();actions.remove();status.textContent='Review complete. Your choices went privately to Studio.';
      };
      const submit=button(decide,section?'Save choice':'Send feedback to Studio',async()=>{
        if(busy||heard.size!==count||!choice.value||text.value.trim())return;
        busy=true;update();player.pause();
        try{
          const result=await request('vote',{id:row.id,slot:Number(choice.value),section:section?.index,notes,confirmed:true},signal);
          if(signal.aborted)return;
          if(section){finish(result);return;}
          clearTimeout(expiry);release();actions.remove();
          status.textContent='Sent to Studio. You chose '+labels[result.winner]+'. '+Array.from(result.order,(index,i)=>letters[i]+' · '+labels[index]).join('  /  ')+'.';
        }catch(e){if(!signal.aborted)status.textContent=e.message;}
        finally{busy=false;update();}
      });
      if(section)button(actions,'Leave unanswered',async()=>{
        if(busy)return;
        busy=true;update();player.pause();
        try{
          const data=await request('vote',{id:row.id,section:section.index,slot:4,confirmed:true},signal);
          if(!signal.aborted)finish(data);
        }catch(e){if(!signal.aborted)status.textContent=e.message;}
        finally{busy=false;update();}
      });
      function drawNotes(){
        list.replaceChildren();
        notes.forEach((n,i)=>{
          const line=add(list,'p',letters[n.slot]+' · '+clock(row.from/48000+n.ms/1000)+' — '+n.text+' ');
          button(line,'Remove',()=>{if(!busy){notes.splice(i,1);drawNotes();update();}});
        });
      }
      const buttons=Array.from(letters.slice(0,count),(letter,slot)=>button(switcher,'Load '+letter,async()=>{
        if(busy)return;
        busy=true;release();loaded=-1;player.hidden=true;update();
        const parts=[wavHeader(row.frames*4)];
        try{
          for(let part=0;part*partFrames<row.frames;part++){
            status.textContent='Loading '+letter+' · '+(part+1)+' of '+Math.ceil(row.frames/partFrames);
            const bytes=await request('block',{id:row.id,section:section?.index,slot,part},signal);
            signal.throwIfAborted();
            if(bytes.byteLength!==Math.min(row.frames-partFrames*part,partFrames)*4)throw Error('Incomplete version.');
            parts.push(bytes);
          }
          url=URL.createObjectURL(new Blob(parts,{type:'audio/wav'}));active=player;
          loaded=slot;player.src=url;player.hidden=false;status.textContent='Version '+letter+' · Tap Play when ready.';
        }catch(e){if(!signal.aborted)status.textContent=e.message;}
        finally{busy=false;update();}
      }));
      function update(){
        buttons.forEach((b,i)=>{b.disabled=busy;b.setAttribute('aria-pressed',String(loaded===i));b.textContent='Load '+letters[i]+(heard.has(i)?' ✓':'');});
        choice.disabled=busy||heard.size!==count;submit.disabled=choice.disabled||choice.value===''||!!text.value.trim();
        mark.disabled=busy||loaded<0||!text.value.trim()||notes.length>=12;text.disabled=busy||loaded<0||notes.length>=12;
      }
      player.onplaying=()=>{if(loaded>=0){heard.add(loaded);status.textContent='Listening to '+letters[loaded]+' · '+heard.size+' of '+count+' played.';update();}};
      player.onerror=()=>{if(player.hasAttribute('src'))status.textContent='Unable to play this version. Load it again.';};
      text.oninput=choice.onchange=update;
      expiry=setTimeout(()=>{clear();void refresh();},Math.max(0,row.expires*1000-Date.now()));
      update();box.focus();box.scrollIntoView({block:'nearest'});
    }
    async function refresh(focus=''){
      if(!visible()||(!focus&&(refreshing||selection||Date.now()-last<15000)))return;
      if(focus)clear();
      refreshing=true;const stamp=serial;last=Date.now();
      const signal=(controller=new AbortController()).signal;
      try{
        const {items}=await request('inbox',{},signal);
        if(stamp!==serial||!visible())return;
        const match=items.find(r=>r.id===focus);
        if(match){review(match);return;}
        host.replaceChildren();host.hidden=!items.length&&!focus;
        if(!host.hidden){
          add(host,'h2','Private mix reviews');
          if(focus)add(host,'p','This review has ended or is no longer shared with this phone.');
          for(const row of items){
            const card=add(host,'article');
            add(card,'p',new Date(row.created*1000).toLocaleString()+' · '+(row.passages?
              row.passages.filter(s=>s.done).length+' of '+row.passages.length+' passages reviewed':clock(row.frames/48000)+' per version'));
            button(card,row.passages?'Compare passages':row.pair?'Compare two versions':'Compare three mixes',()=>review(row));
          }
        }
      }catch(e){
        if(stamp===serial){host.replaceChildren();host.hidden=!focus;
          if(focus){add(host,'p',e.message);button(host,'Try again',()=>refresh(focus));}}
      }finally{if(stamp===serial)refreshing=false;}
    }
    function sync(){if(!visible())clear();else void refresh();}
    if(panel)new MutationObserver(sync).observe(panel,{attributes:true,attributeFilter:['hidden']});
    document.addEventListener('visibilitychange',sync);
    window.addEventListener('pagehide',clear);window.addEventListener('offline',clear);
    return {open:refresh,bind(d,enabled){
      const next=enabled&&d?.status==='approved'?d:null,key=next?next.id+'/'+next.generation:'';
      if(key!==tag){clear();tag=key;}
      device=next;if(visible())void refresh();
    }};
  };
})();
