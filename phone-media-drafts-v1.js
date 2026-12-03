(() => {
  'use strict';
  const name='vp3-phone-media-drafts-v1', ttl=7*86400000, limit=5, bytes=128*1024*1024;
  const hex=v=>typeof v==='string'&&/^[a-f0-9]{32}$/.test(v);
  const scope=d=>d?.status==='approved'&&hex(d.id)&&Number.isSafeInteger(d.generation)&&d.generation>0?d.id+':'+(/^[a-f0-9]{64}$/.test(d.local_media_scope||'')?d.local_media_scope:d.generation):'';
  let connection;
  function database(){
    if(connection)return connection;
    connection=new Promise((resolve,reject)=>{
      if(!window.indexedDB){reject(Error('This browser cannot save drafts. Keep this page open or save a copy to your device.'));return;}
      const q=window.indexedDB.open(name,1);
      q.onupgradeneeded=()=>{q.result.createObjectStore('drafts',{keyPath:'key'});q.result.createObjectStore('state');};
      q.onerror=()=>reject(Error('Draft storage is unavailable. Keep this page open or save a copy to your device.'));
      q.onblocked=()=>reject(Error('Close other VP3 Phone tabs and try saving again.'));
      q.onsuccess=()=>{const db=q.result;db.onversionchange=()=>{db.close();connection=null;};resolve(db);};
    }).catch(error=>{connection=null;throw error;});return connection;
  }
  function valid(r,now){return r&&hex(r.id)&&['editor','recording'].includes(r.kind)&&typeof r.scope==='string'
    &&hex(r.deviceId)&&Number.isSafeInteger(r.generation)&&r.generation>0&&r.scope.startsWith(r.deviceId+':')&&/^[a-f0-9]{32}:(?:[1-9][0-9]*|[a-f0-9]{64})$/.test(r.scope)&&r.key===r.scope+':'+r.kind+':'+r.id&&Number.isFinite(r.created)&&r.created<=now&&r.created+ttl>now
    &&['image/jpeg','image/png','image/webp','video/mp4','video/webm','video/quicktime'].includes(r.mime)&&typeof r.filename==='string'&&Array.from(r.filename).length<=190&&typeof r.mime==='string'
    &&(!Object.hasOwn(r,'retakeRef')||r.kind==='editor'&&hex(r.retakeRef))
    &&(!Object.hasOwn(r,'assignmentRef')||r.kind==='editor'&&hex(r.assignmentRef)&&Number.isSafeInteger(r.assignmentVersion)&&r.assignmentVersion>0&&!r.retakeRef)
    &&(!Object.hasOwn(r,'assignmentVersion')||Object.hasOwn(r,'assignmentRef'))
    &&(r.blob===null||r.blob instanceof Blob&&r.blob.size>0&&r.blob.size<=32*1024*1024);}
  async function transaction(expected,action,value){
    const db=await database();return new Promise((resolve,reject)=>{
      const tx=db.transaction(['drafts','state'],'readwrite'),store=tx.objectStore('drafts'),state=tx.objectStore('state');
      let result,error;tx.oncomplete=()=>resolve(result);tx.onabort=()=>reject(error||Error('Draft could not be saved. Check available storage; keep this page open or save a copy.'));
      tx.onerror=()=>{};
      const fail=message=>{error=Error(message);tx.abort();};
      const context=state.get('scope');context.onsuccess=()=>{
        if(action==='activate'){
          if(context.result!==expected){store.clear();state.put(expected,'scope');}result=true;return;
        }
        if(context.result!==expected){fail('The phone connection changed. Reopen its current drafts.');return;}
        const all=store.getAll();all.onsuccess=()=>{
          const now=Date.now(),rows=all.result.filter(r=>{if(!valid(r,now)||r.scope!==expected){store.delete(r.key);return false;}return true;});
          if(action==='list'){result=rows.sort((a,b)=>b.created-a.created);return;}
          if(action==='remove'){store.delete(expected+':'+value.kind+':'+value.id);result=true;return;}
          const old=rows.find(r=>r.key===value.key),other=rows.filter(r=>r.key!==value.key);
          const item={...value,created:old?.created??value.created??now};
          if(!valid(item,now)){fail('This draft is invalid or expired. Save a copy to your device.');return;}
          if(item.blob&&other.filter(r=>r.blob).length>=limit||other.reduce((n,r)=>n+(r.blob?.size||0),0)+(item.blob?.size||0)>bytes){fail('Draft storage is full. Download or discard an older draft, then try again.');return;}
          if(!item.blob)for(const receipt of other.filter(r=>!r.blob).sort((a,b)=>b.created-a.created).slice(29))store.delete(receipt.key);
          try{store.put(item);result=item;}catch{fail('Draft storage is unavailable. Keep this page open or save a copy to your device.');}
        };
      };
    });
  }
  window.VP3PhoneDraftStoreV1={scope,limits:{count:limit,bytes,days:7},
    async verifyPrefix(blob,next,hashes,chunk){
      const count=Math.ceil(blob.size/chunk);
      if(!Number.isSafeInteger(next)||next<0||next>count||!Array.isArray(hashes)||hashes.length!==next||next>64||hashes.some(h=>typeof h!=='string'||!/^[a-f0-9]{64}$/.test(h)))throw Error('Upload progress could not be verified. Keep this draft and check again.');
      for(let i=0;i<next;i++){
        const digest=await crypto.subtle.digest('SHA-256',await blob.slice(i*chunk,Math.min(blob.size,(i+1)*chunk)).arrayBuffer());
        const hex=Array.from(new Uint8Array(digest),b=>b.toString(16).padStart(2,'0')).join('');
        if(hex!==hashes[i])throw Error('The saved bytes do not match the original upload. Save a copy; this draft will not be mixed with another file.');
      }
    },
    activate:s=>transaction(s,'activate'),list:s=>transaction(s,'list'),
    save:(s,r)=>transaction(s,'save',{...r,scope:s,key:s+':'+r.kind+':'+r.id}),
    remove:(s,r)=>transaction(s,'remove',r)};

  window.VP3PhoneDraftPanelV1=function({host,kind,restore,canRestore=()=>true,onDiscard=()=>{},canDiscard=()=>true}){
    if(!host)return null;
    const store=window.VP3PhoneDraftStoreV1,make=(tag,text)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;return e;};
    const details=make('details'),summary=make('summary',kind==='editor'?'Saved media on this phone':'Saved camera takes on this phone');
    const help=make('p','Completed takes stay on this phone for up to 7 days. Browser storage can be cleared. Review before resuming a submission.');
    const status=make('p'),list=make('div');status.setAttribute('role','status');details.className='phone-draft-panel';details.append(summary,help,status,list);host.append(details);host.hidden=true;
    let current='',epoch=0,enabled=false,signature='',urls=[],serial=Promise.resolve();
    function release(){for(const video of list.querySelectorAll('video')){video.pause();video.removeAttribute('src');video.load();}for(const url of urls)URL.revokeObjectURL(url);urls=[];list.replaceChildren();}
    async function refresh(){
      const op=epoch,key=current;if(!key)return;
      try{const rows=(await store.list(key)).filter(r=>r.kind===kind);if(op!==epoch)return;release();host.hidden=!rows.length;
        for(const row of rows){
          const card=make('article'),title=make('strong',row.filename),state=make('p',row.stage||'Saved on phone');
          const time=make('small','Saved '+new Date(row.created).toLocaleString());card.append(title,state,time);
          if(row.blob){
            const url=URL.createObjectURL(row.blob);urls.push(url);const download=make('a','Save copy to device');download.href=url;download.download=row.filename;card.append(download);
            const preview=make('details'),label=make('summary','Preview saved file'),media=make(row.mime.startsWith('image/')?'img':'video');media.src=url;media.style.maxWidth='100%';media.style.maxHeight='320px';
            if(row.mime.startsWith('image/'))media.alt='Saved media on this phone';else{media.controls=true;media.playsInline=true;media.preload='none';}preview.append(label,media);card.append(preview);
            const open=make('button','Review saved draft');open.type='button';open.disabled=!enabled||!canRestore(row);
            open.addEventListener('click',async()=>{if(op!==epoch||!enabled||!canRestore(row))return;open.disabled=true;
              try{await restore(row,()=>op===epoch&&current===key);if(op===epoch)status.textContent='';}
              catch(error){if(op===epoch)status.textContent=error.message||'Could not reopen this draft. Your copy is still on this phone.';}
              finally{if(op===epoch)await refresh();}});card.append(open);
          }
          const discard=make('button',row.blob?'Discard saved draft':'Remove receipt');discard.type='button';discard.disabled=!canDiscard(row);
          discard.addEventListener('click',async()=>{if(op!==epoch||!canDiscard(row))return;discard.disabled=true;
            try{await onDiscard(row);if(op!==epoch)return;await store.remove(key,row);if(op===epoch)await refresh();}catch(error){if(op===epoch){status.textContent=error.message;discard.disabled=false;}}});
          card.append(discard);list.append(card);
        }
      }catch(error){if(op===epoch){status.textContent=error.message;host.hidden=false;}}
    }
    return {bind(device,available,extra=''){
      const next=scope(device),sig=next+'/'+device?.generation+'/'+Boolean(available)+'/'+extra;if(sig===signature)return;signature=sig;enabled=!!available;
      epoch++;current=next;release();host.hidden=!next;if(!next)return;
      const op=epoch;serial=serial.catch(()=>{}).then(()=>{if(op===epoch)return store.activate(next);}).then(()=>{if(op===epoch)return refresh();}).catch(error=>{if(op===epoch){status.textContent=error.message;host.hidden=false;}});
    },async save(row){const key=current,op=epoch;await serial;const saved=await store.save(key,{...row,kind});if(op===epoch){status.textContent='';await refresh();}return saved;},
    async remove(row){const key=current,op=epoch;await serial;await store.remove(key,{...row,kind});if(op===epoch)await refresh();},
    refresh,scope:()=>current};
  };
})();
