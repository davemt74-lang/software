(() => {
  'use strict';
  const {fail,uuid,normalize,limit,pixels,layers,photos,fonts,shapes,looks,MiB}=window.VP3StudioEngine;
  const magic='VP3ART01';
  const invalid=()=>fail('Unsupported or damaged Studio project.');
  const number=(n,min,max)=>Number.isFinite(n)&&n>=min&&n<=max?n:invalid();
  const integer=(n,min,max)=>Number.isInteger(n)?number(n,min,max):invalid();
  const color=s=>typeof s==='string'&&/^#[0-9a-f]{6}$/i.test(s)?s:invalid();
  const label=(s,length)=>typeof s==='string'&&s.length<=length&&!/[\x00-\x1f\x7f]/.test(s)?s:invalid();
  const flag=v=>typeof v==='boolean'?v:invalid();
  const pick=(s,list)=>list.includes(s)?s:invalid();
  function validate(d){
    if(d?.version!==1||!Array.isArray(d.items)||d.items.length>layers)invalid();
    const doc={version:1,name:label(d.name,64),bg:color(d.bg),width:integer(d.width,1,limit),height:integer(d.height,1,limit)};
    let count=0;
    doc.items=d.items.map(p=>{
      const base={kind:pick(p.kind,['shape','text','photo']),x:number(p.x,0,1),y:number(p.y,0,1),
        w:number(p.w,.01,1),h:number(p.h,.01,1),angle:number(p.angle,-180,180),color:color(p.color),
        opacity:number(p.opacity,0,100),visible:flag(p.visible)};
      if(base.kind==='shape')return {...base,shape:pick(p.shape,shapes)};
      if(base.kind==='text')return {...base,text:label(p.text,128),font:pick(p.font,Object.keys(fonts)),bold:flag(p.bold)};
      if(++count>photos||typeof p.asset!=='string'||(p.asset!==''&&!/^[0-9a-f-]{36}$/.test(p.asset)))invalid();
      return {...base,asset:p.asset,zoom:number(p.zoom,100,500),panX:number(p.panX,0,100),panY:number(p.panY,0,100),
        turn:pick(p.turn,[0,90,180,270]),brightness:number(p.brightness,0,200),contrast:number(p.contrast,0,200),
        saturation:number(p.saturation,0,200),look:pick(p.look,looks)};
    });
    return doc;
  }
  const ids=doc=>[...new Set(doc.items.filter(p=>p.kind==='photo'&&p.asset).map(p=>p.asset))];
  const area=(doc,assets)=>ids(doc).reduce((n,id)=>n+assets.get(id).width*assets.get(id).height,0);
  function pack(doc,assets){
    const images=ids(doc).map(id=>assets.get(id).blob);
    const meta=new TextEncoder().encode(JSON.stringify({doc:validate(doc),images:images.map(b=>({type:b.type,size:b.size}))}));
    const size=new DataView(new ArrayBuffer(4));size.setUint32(0,meta.length);
    return new Blob([magic,size,meta,...images],{type:'application/octet-stream'});
  }
  async function unpack(file,check,fromStore=false){
    if(file.size>100*MiB||(await file.slice(0,8).text())!==magic||file.size<12)invalid();
    let start=12+new DataView(await file.slice(8,12).arrayBuffer()).getUint32(0);
    if(start>file.size||start>65536)invalid();
    let doc,images;
    try{
      const header=JSON.parse(await file.slice(12,start).text());
      doc=validate(header.doc);images=header.images;
    }catch{invalid();}
    const keys=ids(doc),assets=new Map();
    if(!Array.isArray(images)||keys.length!==images.length)invalid();
    let remaining=pixels;
    for(const [i,image] of images.entries()){
      check();
      const end=start+integer(image?.size,1,40*MiB);
      if(end>file.size)invalid();
      const asset=await normalize(file.slice(start,end,pick(image.type,['image/png','image/jpeg'])),remaining,fromStore);
      check();remaining-=asset.width*asset.height;
      assets.set(keys[i],asset);start=end;
    }
    if(file.size!==start)invalid();
    return {doc,assets};
  }
  // Keep the gallery light. A thumbnail, revision and project change in one transaction.
  // Every operation closes its own handle. No active pairing means no store access.
  function local(pairing){
    if(!pairing)fail('Reconnect this phone to open Studio.');
    const key='vp3-studio-v1:'+location.pathname+':'+pairing;
    function run(stores,mode,operation){
      return new Promise((resolve,reject)=>{
        const db=indexedDB.open(key,1);
        db.onupgradeneeded=()=>{for(const name of ['gallery','projects','style'])db.result.createObjectStore(name);};
        db.onblocked=db.onerror=()=>reject(Error('Local storage is unavailable. Export an editable project to keep your work.'));
        db.onsuccess=()=>{
          const conn=db.result;let result,error;
          try{
            const tx=conn.transaction(stores,mode);
            tx.oncomplete=()=>resolve(result);
            tx.onabort=()=>reject(error||Error('Storage unavailable or full. Export an editable project before leaving.'));
            operation(name=>tx.objectStore(name),value=>{result=value;},message=>{error=Error(message);tx.abort();});
          }catch(e){reject(e);}finally{conn.close();}
        };
      });
    }
    function read(store,id){
      return run([store],'readonly',(get,done)=>{
        const req=id===undefined?get(store).getAll():get(store).get(id);
        req.onsuccess=()=>done(req.result);
      });
    }
    function write(id,revision,meta,data){
      return run(['gallery','projects'],'readwrite',(get,done,abort)=>{
        const table=get('gallery'),req=table.get(id);
        req.onsuccess=()=>{
          if((req.result?.revision??0)!==revision)return abort('This design changed in another tab. Save a copy to keep both.');
          if(meta){
            table.put({...meta,id,revision:revision+1,updated:Date.now()},id);
            get('projects').put({data,revision:revision+1},id);
          }else{table.delete(id);get('projects').delete(id);}
          done({id,revision:revision+1});
        };
      });
    }
    function style(slot,bytes){
      return run(['style'],'readwrite',get=>{
        if(bytes)get('style').put({slot,bytes},slot);
        else get('style').delete(slot);
      });
    }
    return {
      list:()=>read('gallery'),load:id=>read('projects',id),styles:()=>read('style'),style,
      remove:item=>write(item.id,item.revision),
      save:(current,meta,data)=>write(current?.id||uuid(),current?.revision||0,meta,data)
    };
  }
  window.VP3StudioStore=Object.freeze({local,pack,unpack,ids,area,validate});
})();
