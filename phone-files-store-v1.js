(() => {
  'use strict';
  // No endpoint, sync client or cloud fallback. The holder explicitly chooses which files to edit locally.
  const MiB=1024*1024, chunk=MiB, maxFile=256*MiB, maxBatch=1024*MiB, previewLimit=48*1024;
  const formats={
    jpg:'image/jpeg',jpeg:'image/jpeg',gif:'image/gif',png:'image/png',webp:'image/webp',heic:'image/heic',heif:'image/heif',avif:'image/avif',
    mp3:'audio/mpeg',m4a:'audio/mp4',wav:'audio/wav',ogg:'audio/ogg',flac:'audio/flac',aac:'audio/aac',
    mp4:'video/mp4',mov:'video/quicktime',m4v:'video/mp4',webm:'video/webm',pdf:'application/pdf',
    txt:'text/plain',md:'text/markdown',csv:'text/csv',json:'application/json',log:'text/plain',vcf:'text/vcard',
    zip:'application/zip',docx:'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    xlsx:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',pptx:'application/vnd.openxmlformats-officedocument.presentationml.presentation'
  };
  const id=()=>crypto.randomUUID(),join=(p,n)=>p?p+'/'+n:n;
  const name=p=>p.split('/').pop(),parent=p=>p.slice(0,Math.max(0,p.lastIndexOf('/')));
  const extension=p=>name(p).split('.').pop().toLowerCase();
  // The Music reader owns these picks, including browser-suffixed recovery
  // downloads. Never save a file handle, path or secret in the pairing store.
  const musicName=p=>{
    let path=String(p).trim();
    for(let i=0;i<2&&path.includes('%');i++)path=path.replace(/%([0-9a-f]{2})/gi,(_,n)=>String.fromCharCode(parseInt(n,16)));
    path=path.replaceAll('\\','/');
    return /(?:^|\/)(?:private-r7|music-history-r7|gnm-owner-r7|gnm-packs-r7|worker-r7|vp3-vault|vp3-staging|vp3-owner|vp3-recovery|(?:unit|dispatch)\.private)(?:[. :/?#]|$)/i.test(path)
      ||/(?:^|\/)(?:unlock-secret|recovery-secret|test-secret|owner-receipt|vp3-receipt|owner-[a-f0-9]{32}-v[0-9]+)(?: ?\([0-9]+\)| [0-9]+)?\.txt(?:[. :/?#]|$)/i.test(path)
      ||/\.vp3[bcutmplr]?(?:[. :/?#]|$)/i.test(path)
      ||/^(?:publisher-root\.bin|root)$/i.test(name(path));
  };
  const musicType=t=>/^application\/vnd\.vp3\.(?:receipt|retry)(?:\s*;|$)/i.test(String(t).trim());
  function musicBytes(bytes,size){
    const sample=String.fromCharCode(...bytes.subarray(0,64));
    return /^(?:VP3[MBPUTLRC]|\x84(?:\x65trust|\x6erecovery-proof|\x71recovery-incident)|(?:\xef\xbb\xbf)?[ \t\r\n]*VP3R\/)/.test(sample)
      ||(size===sample.length&&/^[A-Za-z0-9_-]{43}\r?\n?$/.test(sample));
  }
  const musicPick=()=>({music:true,error:'Open private music and recovery files in Music.',chosen:false});
  const fail=msg=>{throw new Error(msg);};
  const validSegment=s=>{
    const v=String(s).normalize('NFC').trim();
    if(!v||v.length>180||/^[.]|[.]$|[\\/:*?"<>|\x00-\x1f\x7f-\x9f\u202a-\u202e\u2066-\u2069]/.test(v)
      ||/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\.|$)/i.test(v))fail('Choose a shorter name without hidden characters or path separators.');
    return v;
  };
  const clean=p=>{
    const parts=p.split('/');
    if(parts.length>32||p.length>1500)fail('Choose a shorter folder path.');
    return parts.map(validSegment).join('/');
  };
  function signature(ext,b){
    const ascii=(i,n)=>String.fromCharCode(...b.subarray(i,i+n));
    const has=(...v)=>v.every((n,i)=>b[i]===n);
    switch(ext){
      case 'jpeg':case 'jpg':return has(255,216,255);
      case 'png':return has(137,80,78,71,13,10,26,10);
      case 'gif':return /^GIF8[79]a/.test(ascii(0,6));
      case 'webp':return ascii(0,4)==='RIFF'&&ascii(8,4)==='WEBP';
      case 'wav':return ascii(0,4)==='RIFF'&&ascii(8,4)==='WAVE';
      case 'mp3':case 'aac':return ascii(0,3)==='ID3'||(b[0]===255&&(b[1]&224)===224);
      case 'flac':return ascii(0,4)==='fLaC';
      case 'ogg':return ascii(0,4)==='OggS';
      case 'webm':return has(26,69,223,163);
      case 'heic':case 'heif':case 'avif':case 'm4a':case 'm4v':case 'mov':case 'mp4':return ascii(4,4)==='ftyp';
      case 'pdf':return ascii(0,5)==='%PDF-';
      case 'docx':case 'pptx':case 'xlsx':case 'zip':return has(80,75,3,4)||has(80,75,5,6);
      default:return !b.includes(0);
    }
  }
  async function inspect(file){
    const candidate=file.webkitRelativePath||file.name;
    if(musicName(file.name)||musicName(candidate)||musicType(file.type))return musicPick();
    try{
      const path=clean(candidate),ext=extension(path);
      if(musicName(path))return musicPick();
      if(!name(path).includes('.')||!Object.hasOwn(formats,ext))fail('Unsupported file type.');
      if(!file.size)fail('Empty file.');
      if(file.size>maxFile)fail('Over the 256 MB file limit.');
      let bytes;
      try{bytes=new Uint8Array(await file.slice(0,512).arrayBuffer());}catch{fail('Cannot read this file. Check access and select it again.');}
      // Also recognize renamed VP3M packages, listener backups, licenses and updates
      // before computing a generic preview. Only Music can verify the copy.
      if(bytes.length!==Math.min(file.size,512))fail('The original changed. Select it again.');
      if(musicBytes(bytes,file.size))return musicPick();
      if(!signature(ext,bytes))fail('File contents do not match the extension.');
      const type=formats[ext],kind=type.startsWith('application/')?(ext==='json'?'text':ext==='pdf'?'pdf':'document'):type.split('/')[0];
      return {path,kind,type,size:file.size,file,chosen:true};
    }catch(err){return {path:file.name,size:file.size,error:err.message,chosen:false};}
  }
  const crcTable=Uint32Array.from({length:256},(_,n)=>{
    for(let i=0;i<8;i++)n=n&1?0xedb88320^(n>>>1):n>>>1;
    return n;
  });
  const updateCRC=(n,bytes)=>{
    for(let i=0;i<bytes.length;i++)n=(n>>>8)^crcTable[(n^bytes[i])&255];
    return n;
  };
  const bytes=sum=>[...new Uint8Array(sum)].map(n=>n.toString(16).padStart(2,'0')).join('');
  const readPart=async(file,offset)=>{
    try{
      const part=await file.slice(offset,offset+chunk).arrayBuffer();
      if(part.byteLength!==Math.min(chunk,file.size-offset))throw Error();
      return part;
    }catch{fail('The original changed or access ended. Select it again.');}
  };
  const check=signal=>{if(signal?.aborted)throw new DOMException('Canceled','AbortError');};
  // Fingerprint fixed-size chunks so a large video need not occupy memory twice.
  async function fingerprint(file,signal,advance){
    const digests=new Uint8Array(Math.ceil(file.size/chunk)*32);let crc=-1;
    for(let offset=0;offset<file.size;offset+=chunk){
      check(signal);
      const part=await readPart(file,offset);
      if(offset===0&&musicBytes(new Uint8Array(part),file.size))fail(musicPick().error);
      crc=updateCRC(crc,new Uint8Array(part));
      digests.set(new Uint8Array(await crypto.subtle.digest('SHA-256',part)),32*(offset/chunk));
      advance(part.byteLength);
    }
    return {hash:bytes(await crypto.subtle.digest('SHA-256',digests)),crc:(crc^-1)>>>0,digests};
  }
  async function miniature(file){
    if(file.size>16*MiB)return;
    const url=URL.createObjectURL(file);
    try{
      const img=new Image();img.src=url;await img.decode();
      const scale=Math.min(1,160/Math.max(img.width,img.height)),c=document.createElement('canvas');
      c.width=Math.max(1,Math.round(img.width*scale));c.height=Math.max(1,Math.round(img.height*scale));
      c.getContext('2d').drawImage(img,0,0,c.width,c.height);
      const b=await new Promise(resolve=>c.toBlob(resolve,'image/jpeg',.72));
      if(b&&b.size<=previewLimit)return await b.arrayBuffer();
    }catch{}finally{URL.revokeObjectURL(url);}
  }
  function connection(key){
    return new Promise((resolve,reject)=>{
      const r=indexedDB.open(key,1);
      r.onupgradeneeded=()=>{
        const db=r.result;
        db.createObjectStore('entries',{keyPath:'id'});
        db.createObjectStore('parts');
        db.createObjectStore('thumbs');
        db.createObjectStore('state');
      };
      let refused=false;
      r.onerror=r.onblocked=()=>{refused=true;reject(Error('Storage unavailable'));};
      r.onsuccess=()=>{if(refused)r.result.close();else resolve(r.result);};
    });
  }
  const transaction=(db,stores,mode,start)=>new Promise((resolve,reject)=>{
    const tx=db.transaction(stores,mode);let value,problem;
    tx.oncomplete=()=>resolve(value);
    tx.onabort=()=>reject(problem||tx.error||Error('Write interrupted.'));
    const abort=e=>{problem=e;try{tx.abort();}catch{}};
    try{start(s=>tx.objectStore(s),v=>{value=v;},abort);}catch(e){abort(e);}
  });
  const get=(db,s,key)=>transaction(db,[s],'readonly',(store,done)=>{
    const r=store(s).get(key);r.onsuccess=()=>done(r.result);
  });
  const range=id=>IDBKeyRange.bound([id,0],[id,Number.MAX_SAFE_INTEGER]);
  function distinct(path,used,folder=false){
    let candidate=path,i=1;
    const point=folder?-1:name(path).lastIndexOf('.');
    const suffix=point>0?name(path).slice(point):'',stem=path.slice(0,path.length-suffix.length);
    while(used.has(candidate.toLowerCase()))candidate=clean(stem.slice(0,stem.length-Math.max(0,name(stem).length+suffix.length-170))+' ('+(++i)+')'+suffix);
    return candidate;
  }
  function folder(path,project=false){
    return {id:id(),kind:'folder',path,project,created:Date.now(),size:0};
  }
  function allocate(existing,items,dest){
    const used=new Map(existing.map(r=>[r.path.toLowerCase(),r])),added=[];
    const folders=new Map([['',dest]]);
    for(const item of items){
      let src='',out=dest;
      for(const segment of item.path.split('/').slice(0,-1)){
        src=join(src,segment);
        if(folders.has(src)){out=folders.get(src);continue;}
        let path=clean(join(out,segment));
        const prior=used.get(path.toLowerCase());
        if(prior?.kind==='folder')path=prior.path;
        else{
          path=distinct(path,used,true);
          const row=folder(path);used.set(path.toLowerCase(),row);added.push(row);
        }
        out=path;folders.set(src,path);
      }
      const path=distinct(clean(join(out,name(item.path))),used);
      const row={...item,path};used.set(path.toLowerCase(),row);added.push(row);
    }
    return added;
  }
  const childOf=(item,path)=>item.path===path||item.path.startsWith(path+'/');
  const measure=entries=>entries.reduce((n,r)=>n+r.size,0);
  const capacity=async()=>{
    let free=null,persistent=null;
    try{
      const e=await navigator.storage.estimate();
      if(Number.isFinite(e.quota)&&Number.isFinite(e.usage))free=Math.max(0,e.quota-e.usage);
    }catch{}
    try{persistent=await navigator.storage.persisted();}catch{}
    return {free,persistent};
  };
  async function open(pairing){
    if(!/^[a-z0-9_-]{1,128}$/i.test(pairing))fail('Pair this phone first.');
    const key='vp3-files-v1-'+pairing,locks=navigator.locks;
    let db,dir,closed=false;
    const runs=(fn,mode='exclusive')=>locks?locks.request(key,{mode},fn):fn();
    const live=()=>{if(closed)throw new DOMException('Pairing ended','AbortError');};
    const ready=()=>{live();if(!db)fail('Storage unavailable. Use once or export a copy.');};
    const close=()=>{closed=true;db?.close();};
    const read=async()=>{
      live();
      if(!db)return {entries:[],revision:0};
      return transaction(db,['entries','state'],'readonly',(store,done)=>{
        const a=store('entries').getAll(),v=store('state').get('revision');
        v.onsuccess=()=>done({entries:a.result,revision:v.result||0});
      });
    };
    // Orphan chunks have no catalog entry. Sweep them only while holding the
    // pairing's writer lock. Browsers without locks use one atomic IDB write.
    async function sweep(){
      if(!db||!locks)return;
      const {entries}=await read(),keep=new Set(entries.map(e=>e.id));
      if(dir){
        for await(const k of dir.keys())if(!keep.has(k)&&/^[0-9a-f-]{36}$/.test(k))await dir.removeEntry(k);
      }
      await transaction(db,['parts','thumbs'],'readwrite',store=>{
        for(const table of ['parts','thumbs']){
          const cursor=store(table).openKeyCursor();
          cursor.onsuccess=()=>{
            const c=cursor.result;if(!c)return;
            if(!keep.has(table==='parts'?c.key[0]:c.key))store(table).delete(c.key);
            c.continue();
          };
        }
      });
    }
    try{
      db=await connection(key);
      db.onversionchange=()=>{db.close();db=null;};
      if(locks){
        try{dir=await (await navigator.storage.getDirectory()).getDirectoryHandle(key,{create:true});}catch{}
        await runs(sweep).catch(()=>{});
      }
    }catch{db=null;}
    const clearPreviews=()=>{ready();return transaction(db,['thumbs'],'readwrite',s=>s('thumbs').clear());};
    const commit=async(revision,put,drop=[],extra=()=>{},signal)=>{
      ready();check(signal);
      await transaction(db,['entries','parts','thumbs','state'],'readwrite',(s,_,abort)=>{
        const r=s('state').get('revision');
        r.onsuccess=()=>{
          try{
            live();check(signal);
            if((r.result||0)!==revision)fail('Files changed in another tab. Refresh and try again.');
            for(const row of drop){
              s('entries').delete(row.id);s('thumbs').delete(row.id);s('parts').delete(range(row.id));
            }
            for(const row of put)s('entries').put(row);
            extra(s);s('state').put(revision+1,'revision');
          }catch(e){abort(e);}
        };
      });
      if(dir)for(const r of drop)if(r.backend==='opfs')await dir.removeEntry(r.id).catch(()=>{});
    };
    async function change(revision,cmd){
      return runs(async()=>{
        ready();
        const {entries,revision:current}=await read();
        if(current!==revision)fail('Files changed in another tab. Refresh and try again.');
        const row=entries.find(a=>a.id===cmd.id);
        const dest=cmd.dest||'';
        if(dest&&!entries.some(a=>a.kind==='folder'&&a.path===dest))fail('Choose an existing folder.');
        if(cmd.type==='create'){
          const path=clean(join(dest,validSegment(cmd.name)));
          if(musicName(path))fail(musicPick().error);
          if(entries.some(a=>a.path.toLowerCase()===path.toLowerCase()))fail('This name is already in use.');
          return commit(current,[folder(path,!!cmd.project)]);
        }
        if(cmd.type==='clear')return commit(current,[],entries);
        if(!row)fail('Open Files again to refresh this item.');
        const group=entries.filter(a=>childOf(a,row.path));
        if(cmd.type==='delete')return commit(current,[],group);
        if(cmd.type==='cover'&&row.kind==='folder'){
          if(cmd.bytes&&(!(cmd.bytes instanceof ArrayBuffer)||cmd.bytes.byteLength>previewLimit))fail('Choose a smaller cover.');
          return commit(current,[{...row,cover:!!cmd.bytes}],[],s=>{
            if(cmd.bytes)s('thumbs').put(cmd.bytes,row.id);
            else s('thumbs').delete(row.id);
          });
        }
        if(cmd.type==='favorite')return commit(current,[{...row,favorite:!row.favorite}]);
        if(cmd.type==='recent')return commit(current,[{...row,opened:Date.now()}]);
        if(cmd.type!=='move')fail('Choose a file action.');
        const target=clean(join(dest,validSegment(cmd.name)));
        if(musicName(target)||group.some(a=>musicName(a.path)||musicType(a.type)))fail('Choose a name outside the private Music formats.');
        if(row.kind!=='folder'&&(!name(target).includes('.')||extension(target)!==extension(row.path)))fail('Keep the original file extension.');
        if(dest===row.path||dest.startsWith(row.path+'/'))fail('A folder cannot contain itself.');
        if(entries.some(a=>a.id!==row.id&&a.path.toLowerCase()===target.toLowerCase()))fail('This name is already in use.');
        return commit(current,group.map(a=>({...a,path:clean(target+a.path.slice(row.path.length))})));
      });
    }


    async function importFiles(revision,selection,dest='',{signal,progress=()=>{}}={}){
      return runs(async()=>{
        ready();check(signal);
        const snapshot=await read();
        if(snapshot.revision!==revision)fail('Files changed in another tab. Refresh and try again.');
        if(dest&&!snapshot.entries.some(r=>r.kind==='folder'&&r.path===dest))fail('Choose an existing folder.');
        if(!selection.length||selection.length>500)fail('Select 1 to 500 files.');
        const total=measure(selection);
        if(total>maxBatch||(!locks&&total>64*MiB))fail('Choose a smaller batch or use once.');
        const known=new Set(snapshot.entries.map(r=>r.hash)),copies=[],duplicates=[];
        let done=0;
        const advance=n=>{done+=n;progress(done,2*total);check(signal);live();};
        for(const item of selection){
          check(signal);
          const verified=await inspect(item.file);
          if(verified.error)fail(verified.error);
          const {file,size,type,kind}=verified;
          const {hash,crc,digests}=await fingerprint(file,signal,advance);
          if(known.has(hash)){duplicates.push(item.path);advance(size);continue;}
          known.add(hash);
          copies.push({id:id(),path:verified.path,kind,type,size,hash,crc,digests,file,created:Date.now()});
        }
        if(!copies.length)return {added:[],duplicates,renamed:0};
        const planned=allocate(snapshot.entries,copies,dest);
        if(planned.some(r=>musicName(r.path)))fail(musicPick().error);
        const renamed=planned.filter(r=>r.file&&name(r.path)!==r.file.name).length;
        // Stage chunks under random IDs. Only the final catalog transaction publishes them.
        async function stage(withPreviews){
          let pending=[],previews=[],added=[];
          if(withPreviews){
            const count=await transaction(db,['thumbs'],'readonly',(s,end)=>{
              const r=s('thumbs').count();r.onsuccess=()=>end(r.result);
            });
            if(count+copies.filter(r=>r.kind==='image').length>96)await clearPreviews();
          }
          for(const {digests,file,...row} of planned){
            if(!file){added.push(row);continue;}
            check(signal);live();
            let stream;
            if(dir&&row.size>=4*MiB){
              try{
                const handle=await dir.getFileHandle(row.id,{create:true});
                stream=await handle.createWritable();
              }catch(e){
                await dir.removeEntry(row.id).catch(()=>{});
                if(e.name==='QuotaExceededError')throw e;
              }
            }
            try{
              row.backend=stream?'opfs':'idb';
              for(let offset=0;offset<row.size;offset+=chunk){
                check(signal);live();
                const i=offset/chunk,part=await readPart(file,offset);
                const digest=new Uint8Array(await crypto.subtle.digest('SHA-256',part));
                if(!digest.every((b,j)=>b===digests[32*i+j]))fail('The original changed. Select it again.');
                if(stream)await stream.write(part);
                else if(!locks)pending.push([[row.id,i],part]);
                else await transaction(db,['parts'],'readwrite',s=>s('parts').put(part,[row.id,i]));
                advance(part.byteLength);
              }
              if(stream)await stream.close();
            }catch(e){
              if(stream)await stream.abort().catch(()=>{});
              throw e;
            }
            if(row.kind==='image'&&withPreviews&&previews.length<96){
              const data=await miniature(file.slice(0,file.size,row.type));
              if(data)previews.push([row.id,data]);
            }
            added.push(row);
          }
          await commit(revision,added,[],s=>{
            for(const [k,v] of pending)s('parts').put(v,k);
            for(const [k,v] of previews)s('thumbs').put(v,k);
          },signal);
          return {added,duplicates,renamed};
        }
        const required=measure(copies);
        let {free}=await capacity(),previews=true;
        if(free!==null&&free<required+4*MiB){
          previews=false;
          await clearPreviews();
          free=(await capacity()).free;
          if(free!==null&&free<required)fail('Not enough space. Free up storage or use once.');
        }
        while(true){
          try{return await stage(previews);}
          catch(e){
            await sweep().catch(()=>{});
            if(e.name!=='QuotaExceededError')throw e;
            if(!previews)fail('Storage is full. Free up space or use once.');
            await clearPreviews();previews=false;done=2*total-required;
          }
        }
      });
    }
    async function fileFor(row){
      ready();
      if(musicName(row.path)||musicType(row.type))fail(musicPick().error);
      let blob;
      try{
        if(row.backend==='opfs'){
          const file=await (await dir.getFileHandle(row.id)).getFile();
          blob=file.slice(0,file.size,row.type);
        }else{
          const parts=await transaction(db,['parts'],'readonly',(s,end)=>{
            const r=s('parts').getAll(range(row.id));r.onsuccess=()=>end(r.result);
          });
          blob=new Blob(parts,{type:row.type});
        }
        if(blob.size!==row.size)throw Error();
      }catch{fail('This copy is unavailable. Select the original again.');}
      // Recheck restored and pre-upgrade copies before preview, share or ZIP.
      if(musicBytes(new Uint8Array(await blob.slice(0,64).arrayBuffer()),blob.size))fail(musicPick().error);
      live();return blob;
    }
    async function thumbnail(row){
      if(musicName(row.path)||musicType(row.type))return;
      const data=await get(db,'thumbs',row.id);
      if(data)return new Blob([data],{type:'image/jpeg'});
    }
    return {read,change,importFiles,fileFor,thumbnail,clearPreviews,close,
      get available(){return !!db&&!closed;}};
  }

  // A stored ZIP keeps already compressed media intact. Include empty folders.
  async function archive(entries,readFile,signal,progress=()=>{}){
    if(!entries.length||entries.length>65534||measure(entries)>maxBatch)fail('Export a smaller folder or individual files.');
    const local=[],central=[],encoder=new TextEncoder();
    let offset=0,length=0,index=0;
    for(const r of entries){
      check(signal);
      if(musicName(r.path)||musicType(r.type))fail(musicPick().error);
      const folder=r.kind==='folder',path=encoder.encode(clean(r.path)+(folder?'/':''));
      const header=new DataView(new ArrayBuffer(30)),record=new DataView(new ArrayBuffer(46));
      const w=(d,k,n)=>d.setUint16(k,n,true),l=(d,k,n)=>d.setUint32(k,n,true);
      l(header,0,0x04034b50);w(header,4,20);w(header,6,0x0800);w(header,12,33);
      l(header,14,r.crc||0);l(header,18,r.size);l(header,22,r.size);w(header,26,path.length);
      l(record,0,0x02014b50);w(record,4,20);
      new Uint8Array(record.buffer,6,26).set(new Uint8Array(header.buffer,4));
      l(record,38,folder?16:0);l(record,42,offset);
      local.push(header,path);
      if(!folder)local.push(await readFile(r));
      central.push(record,path);
      offset+=30+path.length+r.size;length+=46+path.length;
      progress(++index,entries.length);
    }
    check(signal);
    const end=new DataView(new ArrayBuffer(22));
    end.setUint32(0,0x06054b50,true);
    end.setUint16(8,index,true);end.setUint16(10,index,true);
    end.setUint32(12,length,true);end.setUint32(16,offset,true);
    return new Blob([...local,...central,end],{type:'application/zip'});
  }
  window.VP3LocalFilesV1=Object.freeze({open,inspect,allocate,measure,capacity,name,parent,childOf,join,archive,musicName});
})();
