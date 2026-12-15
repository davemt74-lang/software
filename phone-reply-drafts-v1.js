(() => {
  'use strict';
  const maxBytes=2097152, partBytes=196608;
  const textBytes=s=>new TextEncoder().encode(s);
  const sha=async bytes=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),v=>v.toString(16).padStart(2,'0')).join('');
  function base64(bytes){
    let s='';
    for(let n=0;n<bytes.length;n+=16384)s+=String.fromCharCode(...bytes.subarray(n,n+16384));
    return btoa(s);
  }
  const make=(tag,text)=>{const node=document.createElement(tag);if(text)node.textContent=text;return node;};
  const now=()=>Math.floor(Date.now()/1000);
  const conflict=()=>Object.assign(Error('This draft changed in another tab. Reopen Requests to review it.'),{conflict:true});
  let opening;
  function open(){
    if(!opening)opening=new Promise((resolve,reject)=>{
      const r=indexedDB.open('vp3-phone-replies-v1:'+location.pathname,1);
      r.onupgradeneeded=()=>r.result.createObjectStore('drafts',{keyPath:'key'});
      r.onsuccess=()=>{r.result.onversionchange=()=>{r.result.close();opening=null;};resolve(r.result);};
      r.onerror=r.onblocked=()=>reject(Error('Storage unavailable'));
    }).catch(e=>{opening=null;throw e;});
    return opening;
  }
  // A transaction compares the revision read by this editor before replacing
  // its draft. No session credentials, request bodies or share consent persist.
  async function access(key,operation,rev,value){
    const db=await open();
    return new Promise((resolve,reject)=>{
      const tx=db.transaction('drafts','readwrite'),store=tx.objectStore('drafts');
      let result,reason;
      tx.oncomplete=()=>resolve(result);
      tx.onerror=tx.onabort=()=>reject(reason||tx.error||Error('Storage unavailable'));
      const q=store.get(key);
      q.onsuccess=()=>{
        let row=q.result;
        if(row&&row.expires<=now()){store.delete(key);row=null;}
        if(operation==='read'){result=row;return;}
        if(operation!=='purge'&&(row?.rev||'')!==rev){reason=conflict();tx.abort();return;}
        if(!value){store.delete(key);return;}
        result={...value,key,rev:crypto.randomUUID()};
        store.put(result);
      };
    });
  }
  let activeScope=null;
  function sync(device){
    const p=device?.communication;
    const scope=device?.status==='approved'&&p?.request_permission_saved&&/^[a-f0-9]{64}$/.test(device.local_media_scope||'')
      ?[device.local_media_scope,device.id,p.profile_id,p.revision].join('/')+'/':'';
    if(scope!==activeScope||(!scope&&device?.status==='revoked')){
      activeScope=scope;
      open().then(db=>{
        if(activeScope!==scope)return;
        const cursor=db.transaction('drafts','readwrite').objectStore('drafts').openCursor();
        cursor.onsuccess=()=>{
          const c=cursor.result;if(!c)return;
          if(!scope||!c.key.startsWith(scope)||c.value.expires<=now())c.delete();
          c.continue();
        };
      }).catch(()=>{});
    }
    return scope;
  }
  async function prepare(file,photo){
    if(!file?.size||file.size>32*1024*1024)throw Error('Choose a photo up to 32 MiB or a file up to 2 MiB.');
    const image=/^image\/(jpeg|png|heic|heif)$/i.test(file.type)||/\.(?:jpe?g|png|heic|heif)$/i.test(file.name);
    if(photo&&!image)throw Error('Choose a JPEG, PNG or a phone photo your browser can open.');
    if(!image){
      if(file.size>maxBytes)throw Error('This file is over 2 MiB. Choose a smaller document.');
      if(!/^(application\/pdf|text\/plain)$/.test(file.type)&&!/\.(txt|pdf)$/i.test(file.name))throw Error('Choose a PDF or a plain text file.');
      return {bytes:await file.arrayBuffer(),type:file.type||'application/octet-stream',source:file.size};
    }
    const img=new Image(),url=URL.createObjectURL(file);
    try{
      img.src=url;
      try{await img.decode();}catch{throw Error('This browser cannot open that photo. Choose a JPEG or PNG copy.');}
      const w=img.naturalWidth,h=img.naturalHeight;
      if(!w||!h||w*h>65000000)throw Error('This photo is too large to prepare here. Choose a smaller copy.');
      if(file.size<=maxBytes&&Math.max(w,h)<=8192&&w*h<=24000000&&['image/png','image/jpeg'].includes(file.type))
        return {bytes:await file.arrayBuffer(),type:file.type,source:file.size,width:w,height:h};
      // Work on a local copy. The browser decoder applies the image orientation.
      const canvas=make('canvas'),ctx=canvas.getContext('2d');
      if(!ctx)throw Error('Photo preparation is unavailable. Choose a smaller JPEG.');
      try{
        for(let side=2560;side>=640;side=Math.floor(side*.75)){
          const scale=Math.min(1,side/Math.max(w,h));
          canvas.width=Math.max(1,Math.round(w*scale));canvas.height=Math.max(1,Math.round(h*scale));
          ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(img,0,0,canvas.width,canvas.height);
          for(const quality of [.9,.78]){
            const blob=await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',quality));
            if(blob?.size&&blob.size<=maxBytes&&blob.type==='image/jpeg')
              return {bytes:await blob.arrayBuffer(),type:blob.type,source:file.size,width:canvas.width,height:canvas.height,resized:true};
          }
        }
      }finally{canvas.width=canvas.height=1;}
      throw Error('Try a smaller photo. VP3 could not prepare a 2 MiB copy.');
    }finally{URL.revokeObjectURL(url);}
  }
  function proof(result,fields){
    const p=result?.information?.transfer;
    if(!p||p.exchange_id!==fields.exchange_id||p.digest!==fields.digest||p.version!==fields.version||
       p.total_bytes!==fields.total_bytes||p.part_bytes!==partBytes||!Number.isSafeInteger(p.offset)||p.offset<0||
       !(p.state==='complete'?p.offset===p.total_bytes:['ready','replace'].includes(p.state)&&p.offset<p.total_bytes&&p.offset%partBytes===0))
      throw Error('Unverified receipt');
    return p;
  }
  function mount({card,item,device,picker,send,request,bound,valid,projectValid}){
    const scope=sync(device);
    if(!scope)return;
    const key=scope+item.exchange_id,photo=item.kind==='photo_request';
    const current=()=>scope===activeScope&&valid()&&card.isConnected;
    const version=item.state==='completed'?item.version-1:item.version;
    const live=()=>current()&&!document.hidden&&navigator.onLine!==false;
    const status=make('small');status.className='phone-reply-status';status.setAttribute('role','status');
    const describe=(payload,digest)=>({...bound(device),exchange_id:item.exchange_id,version,total_bytes:payload.length,digest});
    if(item.state!=='accepted'){
      if(item.state!=='completed'){void access(key,'purge').catch(()=>{});return;}
      void access(key,'read').then(async row=>{
        if(!row||row.version!==version||row.kind!==item.kind||!live())return;
        const bytes=row.bytes?new Uint8Array(row.bytes):textBytes(row.text.trim());
        const fields=describe(bytes,await sha(bytes));
        if(row.bytes)fields.caption_digest=await sha(textBytes((row.caption||'').trim()));
        if(!live())return;
        try{
          const p=proof(await request('information_verify',fields),fields);
          if(p.state!=='complete')return;
          status.textContent='Submission verified. Your response arrived once.';
          await access(key,'remove',row.rev);
        }catch(e){
          if(e.status!==409)return;
          status.textContent='A different response was submitted. This draft was not sent.';
          await access(key,'remove',row.rev);
        }
        if(current())card.append(status);
      }).catch(()=>{});
      return;
    }
    const form=make('form'),discard=make('button','Discard draft'),submit=make('button',picker?'Share selected file':item.work?.task?'Submit for review':'Send response');
    const details=make('small'),preview=make('img'),progress=make('progress');
    const caption=make('textarea'),analysis=make('select'),input=picker?.input||make('textarea');
    let draft=null,revision='',ready=false,working=false,busy=false,blocked=false,seq=0,writes=Promise.resolve();
    let durable=true;
    form.className='phone-reply-editor';discard.type='button';submit.type='submit';submit.className='phone-primary';
    preview.alt='Photo to share';preview.hidden=progress.hidden=discard.hidden=true;
    progress.setAttribute('aria-label','Upload progress');
    if(picker){
      if(photo)input.accept='image/jpeg,image/png,image/heic,image/heif,.jpg,.jpeg,.png,.heic,.heif';
      const hint=picker.box.querySelector('small');
      hint.textContent=photo?'Large photos are resized on this phone. Review the copy before sharing. Original photos can contain location data.':
        'Choose JPEG, PNG, PDF or plain text. Documents must be under 2 MiB. Files are not scanned.';
      const approval=picker.check.closest('label');
      const note=make('label','Caption (optional)');
      caption.rows=2;caption.maxLength=1000;caption.placeholder='What should the recipient know?';
      note.append(caption);
      approval.before(preview,details,note);
      caption.addEventListener('input',()=>{
        if(!current()||!draft||busy||working||blocked)return;
        picker.check.checked=false;
        const tooLong=textBytes(caption.value.trim()).length>1000;
        caption.setCustomValidity(tooLong?'Shorten the caption to 1,000 bytes.':'');
        void save({...draft,caption:caption.value});
      });
      if(photo){
        const label=make('label','AI analysis');
        analysis.add(new Option('Share photo only','off'));
        analysis.add(new Option('Allow the owner to request AI analysis','on'));
        label.append(analysis);approval.before(label);
      }
      form.append(picker.box);
    }else{
      const label=make('label','Your response');input.rows=3;input.maxLength=1000;input.required=true;input.setAttribute('aria-label','Your response');
      label.append(input);form.append(label);
    }
    const buttons=make('div');buttons.className='phone-information-controls';buttons.append(submit,discard);
    form.append(progress,status,buttons);card.append(form);
    function controls(){
      const unavailable=!ready||busy||working||blocked;
      const invalid=picker?!picker.check.checked:!input.value.trim()||textBytes(input.value.trim()).length>1000;
      for(const node of [input,discard,analysis,caption,picker?.check,submit]){
        if(!node)continue;
        const lock=unavailable||(node===submit&&(!draft||invalid))||((node===picker?.check||node===caption)&&!draft);
        node.dataset.replyLocked=lock?'1':'0';node.disabled=lock;
      }
      discard.hidden=!draft;
    }
    function show(value){
      if(!picker){input.value=value?.text||'';return;}
      caption.value=value?.caption||'';caption.setCustomValidity(textBytes(caption.value.trim()).length>1000?'Shorten the caption to 1,000 bytes.':'');
      preview.hidden=true;preview.removeAttribute('src');details.textContent='';
      picker.check.checked=false;analysis.value='off';
      if(!value)return;
      const kb=n=>Math.ceil(n/1024).toLocaleString()+' KiB';
      details.textContent=(value.resized?'Prepared JPEG · '+kb(value.source)+' → ':'')+kb(value.bytes.byteLength)+
        (value.width?' · '+value.width+' × '+value.height:' · '+value.type);
      if(value.width){
        const url=URL.createObjectURL(new Blob([value.bytes],{type:value.type}));
        const release=()=>URL.revokeObjectURL(url);
        preview.onload=preview.onerror=release;preview.src=url;preview.hidden=false;
      }
    }
    function save(value){
      draft=value;
      const row=value?{...value,version,kind:item.kind,expires:item.expires_epoch}:null;
      const n=++seq;
      status.textContent='Saving on this phone…';
      writes=writes.then(async()=>{
        if(blocked||scope!==activeScope||n!==seq)return;
        try{
          if(row&&row.expires<=now())throw conflict();
          const saved=await access(key,'write',revision,row);
          revision=saved?.rev||'';durable=true;
          if(n===seq&&current())status.textContent=row?'Draft saved on this phone until this request expires.':'Draft removed.';
        }catch(e){
          durable=false;blocked=!!e.conflict;
          if(current())status.textContent=blocked?e.message:'Local storage is unavailable. Keep this page open until you send.';
        }
        if(current())controls();
      });
      controls();
      return writes;
    }
    input.addEventListener(picker?'change':'input',async()=>{
      if(!current()||busy||!ready||working||blocked)return;
      if(!picker){
        void save(input.value?{text:input.value}:null);
        if(textBytes(input.value.trim()).length>1000)details.textContent='Shorten this response to 1,000 bytes.';
        else details.textContent='';
        return;
      }
      const file=input.files?.[0];if(!file)return;
      working=true;picker.check.checked=false;analysis.value='off';controls();
      status.textContent='Preparing your file…';
      try{
        const value=await prepare(file,photo);
        value.digest=await sha(value.bytes);value.caption=caption.value;
        if(!current())return;
        progress.hidden=true;submit.textContent='Share selected file';
        show(value);await save(value);
      }catch(e){
        if(current())status.textContent=(e.message||'Choose another file.')+(draft?' Your previous draft is still selected.':'');
      }finally{input.value='';working=false;controls();}
    });
    discard.addEventListener('click',async event=>{
      if(!event.isTrusted||!current()||busy||!draft||blocked)return;
      working=true;controls();
      let partial=false;
      try{
        if(picker&&draft.attempted){
          const fields=describe(new Uint8Array(draft.bytes),draft.digest);
          const ack=await request('information_discard',{...fields,confirmed:true});
          partial=ack?.information?.transfer?.state!=='discarded';
        }
      }catch{partial=true;}
      show(null);submit.textContent=picker?'Share selected file':item.work?.task?'Submit for review':'Send response';
      progress.hidden=true;await save(null);
      if(partial&&durable)status.textContent='Local draft removed. Refresh to check the request. Unfinished uploads expire with the request.';
      working=false;controls();
    });
    if(!picker)input.after(details);
    picker?.check.addEventListener('change',controls);
    analysis.addEventListener('change',()=>{picker.check.checked=false;controls();});
    controls();
    void access(key,'read').then(async row=>{
      if(!current()||!row)return;
      revision=row.rev;
      if(row.version!==version||row.kind!==item.kind||row.expires!==item.expires_epoch||
        (picker?!(row.bytes instanceof ArrayBuffer)||!row.bytes.byteLength||row.bytes.byteLength>maxBytes:typeof row.text!=='string')){
        void save(null);return;
      }
      draft=row;show(row);status.textContent='Draft restored. Review before sending.';
      if(picker&&row.attempted&&live()){
        const fields=describe(new Uint8Array(row.bytes),row.digest);
        fields.caption_digest=await sha(textBytes((row.caption||'').trim()));
        try{
          const p=proof(await request('information_verify',fields),fields);
          if(!current())return;
          if(p.state==='complete'){
            status.textContent='Already submitted. Refresh to see the receipt.';
            blocked=true;
          }else if(p.offset>0){
            progress.hidden=false;progress.max=p.total_bytes;progress.value=p.offset;
            status.textContent='Draft restored. '+Math.floor(100*p.offset/p.total_bytes)+'% uploaded. Review to resume.';
            submit.textContent='Resume upload';
          }
        }catch{if(current())status.textContent='Draft restored. VP3 will verify progress when you resume.';}
      }
    }).catch(()=>{durable=false;status.textContent='Draft storage unavailable. Keep this page open until you send.';})
      .finally(()=>{ready=true;controls();});
    form.addEventListener('submit',async event=>{
      event.preventDefault();
      if(!event.isTrusted||!live()||!ready||busy||working||!draft||blocked||submit.disabled)return;
      if(item.work?.project&&!projectValid?.(item.work.project,input.value)){
        status.textContent=item.work.project.hint;input.focus();return;
      }
      busy=true;controls();
      const value=draft,allow=photo&&analysis.value==='on';
      try{
        await writes;if(blocked||!live())return;
        if(picker&&!value.attempted){value.attempted=true;await save(value);}
        if(blocked||!live())return;
        await send(async check=>{
          const ensure=()=>{if(!live()||!check())throw Error('Reopen this request.');};
          const bytes=picker?new Uint8Array(value.bytes):textBytes(value.text.trim());
          const digest=await sha(bytes);
          if(picker&&value.digest!==digest)throw Object.assign(Error('The saved file changed. Select the file again.'),{local:true});
          const fields=describe(bytes,digest);
          if(picker)fields.caption_digest=await sha(textBytes((value.caption||'').trim()));
          const verify=async()=>{ensure();return proof(await request('information_verify',fields),fields);};
          status.textContent='Checking for an existing submission…';
          let p=await verify();
          try{
            if(p.state!=='complete'&&!picker){
              ensure();await request('information_reply',{...bound(device),exchange_id:item.exchange_id,version,response:value.text.trim()});
              p=await verify();
            }else if(p.state!=='complete'){
              if(p.state==='replace'&&!window.confirm('Replace the unfinished upload for this request with the selected file?'))return false;
              progress.hidden=false;progress.max=bytes.length;
              while(p.state!=='complete'){
                const offset=p.offset,piece=bytes.subarray(offset,offset+partBytes);
                progress.value=offset;
                status.textContent='Uploading · '+Math.floor(100*offset/bytes.length)+'% confirmed';
                const hash=await sha(piece);ensure();
                const ack=await request('information_chunk',{...fields,offset,chunk:base64(piece),part_digest:hash,
                  replace_digest:p.previous,share_confirmed:true,allow_analysis:allow,
                  ...(offset+piece.length===bytes.length?{caption:(value.caption||'').trim()}:{})});
                p=proof(ack,fields);
                if(p.offset<=offset||p.state==='replace')throw Error('Upload stalled');
              }
            }
          }catch(e){
            // A lost final HTTP response is ambiguous. Probe, never replay on a timer.
            if(!live()||!check())throw e;
            p=await verify();
            if(p.state!=='complete'){progress.value=p.offset;throw e;}
          }
          if(p.state!=='complete')throw Error('Unconfirmed submission');
          blocked=true;
          if(revision)await access(key,'remove',revision).catch(()=>{});
          status.textContent='Submission verified.';progress.value=bytes.length;
          return true;
        });
      }catch(e){
        if(!current())return;
        if(picker){picker.check.checked=false;submit.textContent='Resume upload';}
        status.textContent=e.local?e.message:e.status===409?'This request changed. Refresh to review the recorded response.':
          e.status===403?'Sharing permission changed. Reopen Requests.':e.status===422?'Check the file format or response and try again.':
          e.status===429?'The upload limit was reached. Check available space before trying again.':
          e.status===503?'Check the connection and ask the owner to verify Database Upgrade.':
          'Submission unconfirmed. '+(durable?'Your draft is saved. ':'Keep this page open. ')+'Review and try again.';
      }finally{busy=false;controls();}
    });
  }
  window.VP3PhoneReplyDraftsV1={mount,sync};
})();
