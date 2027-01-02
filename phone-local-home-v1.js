(() => {
  'use strict';
  const make=(tag,text,cls)=>{
    const n=document.createElement(tag);if(text)n.textContent=text;if(cls)n.className=cls;return n;
  };
  const button=(text,action)=>{
    const b=make('button',text);b.type='button';b.addEventListener('click',action);return b;
  };
  // Store only a downscaled re-encode (no original name, EXIF or picker handles).
  function storage(key,record){
    return new Promise((resolve,reject)=>{
      const open=indexedDB.open('vp3-phone-local-v1',1);
      open.onupgradeneeded=()=>open.result.createObjectStore('wallpapers');
      open.onblocked=open.onerror=()=>reject(Error('Local storage unavailable'));
      open.onsuccess=()=>{
        const db=open.result;db.onversionchange=()=>db.close();
        let operation;
        try{
          const tx=db.transaction('wallpapers',record===undefined?'readonly':'readwrite'),s=tx.objectStore('wallpapers');
          operation=record===undefined?s.get(key):record===null?s.delete(key):s.put(record,key);
          tx.oncomplete=()=>resolve(operation.result);tx.onabort=tx.onerror=()=>reject(Error('Could not save'));
        }catch(e){reject(e);}finally{db.close();}
      };
    });
  }
  const clamp=(n,min,max)=>Math.min(max,Math.max(min,n));
  const defaults=()=>({zoom:100,x:50,y:50,brightness:100,contrast:100,dim:24,blur:0});
  const decode=async blob=>{
    const url=URL.createObjectURL(blob);
    try{const img=new Image();img.src=url;await img.decode();return img;}finally{URL.revokeObjectURL(url);}
  };
  const prepare=async file=>{
    if(!file||file.size>40*1024*1024||!/^image\/(jpeg|png|webp|heic|heif|avif)$/i.test(file.type))throw Error('Choose a photo under 40 MB.');
    const img=await decode(file),src=make('canvas'),scale=Math.min(1,1920/Math.max(img.width,img.height));
    src.width=Math.max(1,Math.round(img.width*scale));src.height=Math.max(1,Math.round(img.height*scale));
    src.getContext('2d').drawImage(img,0,0,src.width,src.height);
    const blob=await new Promise(resolve=>src.toBlob(resolve,'image/jpeg',.88));
    if(!blob)throw Error('Try a smaller image.');
    src.width=src.height=1;
    return {blob,img:await decode(blob),prefs:defaults()};
  };
  const blurScale=(blur,width,height)=>1+4*blur/Math.max(1,Math.min(width,height));
  function paint(canvas,photo,width,height){
    canvas.hidden=!photo;
    if(!photo){canvas.width=canvas.height=1;return;}
    const {img,prefs:p}=photo;
    const ratio=Math.min(2,window.devicePixelRatio||1,1800/Math.max(width,height,1));
    const w=canvas.width=Math.max(1,Math.round(width*ratio)),h=canvas.height=Math.max(1,Math.round(height*ratio));
    const scale=Math.max(w/img.width,h/img.height)*(p.zoom/100);
    const ctx=canvas.getContext('2d'),x=(w-img.width*scale)*p.x/100,y=(h-img.height*scale)*p.y/100;
    ctx.drawImage(img,x,y,img.width*scale,img.height*scale);
    ctx.fillStyle='rgba(0,0,0,'+p.dim/100+')';ctx.fillRect(0,0,w,h);
    canvas.style.filter='brightness('+p.brightness+'%) contrast('+p.contrast+'%) blur('+p.blur+'px)';
    canvas.style.transform='scale('+blurScale(p.blur,width,height)+')';
  }
  window.VP3PhoneLocalHomeV1=({get,request,openApp,refreshInbox,renderApps})=>{
    const home=get('home'),grid=get('home-grid'),agent=get('agent'),options=get('settings-options'),dialog=get('app-settings');
    const root=get('location'),header=root.querySelector('.phone-header'),dock=get('app-dock');
    const surface=make('canvas',null,'phone-local-wall'),inbox=make('div',null,'phone-install-list');
    surface.hidden=inbox.hidden=true;surface.setAttribute('aria-hidden','true');root.prepend(surface);agent.prepend(inbox);
    let key='',id='',photo=null,draft=null,epoch=0,serial=0,loadRevision=0,state=null,last=0,timer=0,saving=false;
    const localStatus=make('p',null,'phone-local-status');localStatus.setAttribute('role','status');grid.after(localStatus);
    // Sample the cropped, dimmed wallpaper locally. The header, launcher and dock
    // can sit on very different parts of a photo. Nothing is saved or uploaded.
    const sample=make('canvas');
    sample.width=32;sample.height=64;
    function tones(){
      const zones=[header,home,dock];
      if(!photo){
        for(const zone of zones){delete zone.dataset.wallTone;zone.removeAttribute('data-wall-mixed');}
        return;
      }
      const {brightness,contrast,blur}=photo.prefs;
      const ctx=sample.getContext('2d',{willReadFrequently:true}),w=sample.width,h=sample.height;
      const scale=blurScale(blur,root.clientWidth,root.clientHeight);
      ctx.drawImage(surface,(1-scale)*w/2,(1-scale)*h/2,w*scale,h*scale);
      let pixels;
      try{pixels=ctx.getImageData(0,0,w,h).data;}
      catch{
        // Some browsers restrict pixel reads. Pair white labels with dark backing.
        for(const zone of zones){zone.dataset.wallTone='dark';zone.toggleAttribute('data-wall-mixed',true);}
        return;
      }finally{ctx.clearRect(0,0,w,h);}
      // Match the CSS brightness and contrast filters before computing relative luminance.
      const linear=n=>{
        const v=clamp((n/255*brightness/100-.5)*contrast/100+.5,0,1);
        return v<=.04045?v/12.92:((v+.055)/1.055)**2.4;
      };
      for(const zone of zones){
        const y=zone.offsetTop,ratio=h/Math.max(1,root.clientHeight);
        const top=clamp(Math.round(y*ratio),0,h-1),bottom=clamp(Math.round((y+zone.offsetHeight)*ratio),top+1,h);
        let bright=0;
        for(let i=top*w*4;i<bottom*w*4;i+=4){
          const luma=.2126*linear(pixels[i])+.7152*linear(pixels[i+1])+.0722*linear(pixels[i+2]);
          if(luma>.195)bright++;
        }
        const coverage=bright/((bottom-top)*w);
        zone.dataset.wallTone=coverage>.5?'light':'dark';
        zone.toggleAttribute('data-wall-mixed',coverage>.02&&coverage<.98);
      }
    }
    function draw(){
      home.classList.toggle('custom-photo',!!photo);
      if(home.hidden&&photo)return;
      paint(surface,photo,root.clientWidth,root.clientHeight);
      tones();
    }
    if('ResizeObserver' in window)new ResizeObserver(draw).observe(home);
    else window.addEventListener('resize',draw);
    let sequence=[],index=0,atHome=false;
    function bind(next){
      if(next===id)return;
      id=next;key='home:'+location.pathname+':'+id;epoch++;serial++;last=0;state=null;saving=false;
      clearTimeout(timer);photo=draft=null;sequence=[];index=0;atHome=false;localStatus.textContent='';inbox.hidden=true;inbox.replaceChildren();renderApps([]);draw();
      if(!id)return;
      const capture=++loadRevision,target=key;
      storage(target).then(async record=>{
        if(!record?.bytes)return;
        const blob=new Blob([record.bytes],{type:'image/jpeg'}),img=await decode(blob);
        if(capture===loadRevision&&target===key){photo={blob,prefs:record.prefs,img};sequence=record.sequence||[];draw();}
      }).catch(()=>{});
      void sync();
    }
    async function save(next,slides=[]){
      const capture=++loadRevision,target=key;
      sequence=slides;index=0;photo=next;draft=null;localStatus.textContent='';
      // WebKit ephemeral stores can reject Blob writes even when IndexedDB is available.
      try{
        const record=next?{bytes:await next.blob.arrayBuffer(),prefs:next.prefs,sequence:slides}:null;
        if(target!==key||capture!==loadRevision)return;
        await storage(target,record);
      }
      catch{
        if(target===key&&capture===loadRevision)localStatus.textContent='Storage unavailable. This change applies only until you close this page.';
      }
      if(target===key&&capture===loadRevision)draw();
    }
    async function rotate(slides){
      const active=epoch;
      if(!slides.length){await save(null);return;}
      const blob=new Blob([slides[0]],{type:'image/jpeg'}),img=await decode(blob);
      if(active===epoch)await save({blob,img,prefs:defaults()},slides);
    }
    async function advance(){
      if(sequence.length<2)return;
      const ticket=++loadRevision,active=epoch;
      index=(index+1)%sequence.length;
      const blob=new Blob([sequence[index]],{type:'image/jpeg'});
      try{
        const img=await decode(blob);
        if(active===epoch&&ticket===loadRevision){photo={blob,img,prefs:defaults()};draw();}
      }catch{if(active===epoch)localStatus.textContent='Choose another wallpaper in Studio.';}
    }
    function wallpaper(selected){
      const active=epoch;
      draft=photo?{...photo,prefs:{...photo.prefs}}:null;
      const panel=make('div',null,'phone-wallpaper-editor'),stage=make('div',null,'phone-photo-stage'),canvas=make('canvas'),icons=make('div',null,'phone-photo-icons');
      const message=make('p','Local only. This photo stays on this phone.');message.setAttribute('role','status');
      const sources=make('div',null,'phone-photo-sources'),tune=make('div'),sliders={};
      const preview=()=>{
        if(!draft)return;
        paint(canvas,draft,stage.clientWidth,stage.clientHeight);
        for(const [k,slider] of Object.entries(sliders))slider.value=draft.prefs[k];
      };
      const use=button('Use wallpaper',async()=>{
        if(!draft||active!==epoch)return;
        const next=draft;dialog.close();await save(next);
      });
      const update=()=>{stage.hidden=tune.hidden=!draft;use.disabled=!draft;if(draft)requestAnimationFrame(preview);};
      const loadPhoto=async file=>{
        const ticket=++loadRevision;
        try{
          const next=await prepare(file);
          if(ticket!==loadRevision||active!==epoch||!panel.isConnected)return;
          draft=next;message.textContent='Pinch to crop or drag to reposition. Only a scaled copy is saved.';update();
        }catch{message.textContent='Choose a smaller JPEG, PNG or a photo supported on this device.';}
      };
      for(const [title,kind] of [['Photo Library','photos'],['Files','files'],['Camera','camera']]){
        const input=make('input');input.type='file';input.hidden=true;input.setAttribute('aria-label',title);input.dataset.wallpaperSource=kind;
        if(kind!=='files')input.accept='image/*';
        if(kind==='camera')input.setAttribute('capture','environment');
        input.onchange=async()=>{
          if(!input.files.length)return;
          await loadPhoto(input.files[0]);
          input.value='';
        };
        sources.append(button(title,()=>input.click()),input);
      }
      for(const tile of [...grid.children].filter(tile=>!tile.hidden).slice(0,8)){
        const icon=make('span');icon.dataset.app=tile.dataset.app;
        const art=tile.firstElementChild.cloneNode(true);art.querySelector('.phone-tile-count')?.remove();
        icon.append(art,tile.lastElementChild.textContent);icons.append(icon);
      }
      icons.inert=true;icons.setAttribute('aria-hidden','true');stage.append(canvas,icons);
      for(const [k,label,min,max] of [['zoom','Crop / zoom',100,400],['x','Horizontal',0,100],['y','Vertical',0,100],['brightness','Brightness',35,150],['dim','Dimming',0,85],['blur','Blur',0,14],['contrast','Contrast',50,150]]){
        const l=make('label',label),slider=make('input');slider.type='range';slider.min=min;slider.max=max;
        slider.oninput=()=>{if(draft){draft.prefs[k]=Number(slider.value);preview();}};
        sliders[k]=slider;l.append(slider);tune.append(l);
      }
      const points=new Map();
      const dist=()=>{const [a,b]=points.values();return Math.hypot(a.x-b.x,a.y-b.y);};
      stage.onpointerdown=e=>{stage.setPointerCapture(e.pointerId);points.set(e.pointerId,{x:e.clientX,y:e.clientY});};
      stage.onlostpointercapture=stage.onpointerup=stage.onpointercancel=e=>points.delete(e.pointerId);
      stage.onpointermove=e=>{
        const old=points.get(e.pointerId);if(!old||!draft)return;
        const p=draft.prefs,previous=points.size===2?dist():0;
        points.set(e.pointerId,{x:e.clientX,y:e.clientY});
        if(previous)p.zoom=clamp(p.zoom*dist()/previous,100,400);
        else{
          const scale=Math.max(stage.clientWidth/draft.img.width,stage.clientHeight/draft.img.height)*p.zoom/100;
          p.x=clamp(p.x-100*(e.clientX-old.x)/Math.max(1,scale*draft.img.width-stage.clientWidth),0,100);
          p.y=clamp(p.y-100*(e.clientY-old.y)/Math.max(1,scale*draft.img.height-stage.clientHeight),0,100);
        }
        preview();
      };
      panel.append(message,sources,stage,tune,use,button('Reset adjustments',()=>{if(draft){draft.prefs=defaults();preview();}}),
        button('Remove photo',()=>{if(active===epoch){dialog.close();void save(null);}}));
      options.replaceChildren(panel);get('app-settings-title').textContent='Wallpaper';dialog.scrollTop=0;update();
      if(selected instanceof Blob){draft=null;update();void loadPhoto(selected);}
    }
    dialog.addEventListener('close',()=>{draft=null;options.querySelector('.phone-wallpaper-editor')?.remove();});
    function render(){
      const apps=state?.home_apps||[],allow=state?.allowance;
      renderApps(apps.filter(x=>x.app_state==='installed'),openApp);
      const items=[];
      for(const app of apps.filter(x=>['sent','delivered'].includes(x.app_state))){
        const item=make('article'),desc=make('p','VP3 Cloud · Open and save app state · Main account AI '+allow.mode);
        const respond=async operation=>{
          const capture=epoch;
          for(const b of item.querySelectorAll('button'))b.disabled=true;
          try{
            if(await sync({operation,item:app.item_ref,version:Number(app.app_version)})&&capture===epoch)await refreshInbox();
          }finally{for(const b of item.querySelectorAll('button'))b.disabled=false;}
        };
        item.append(make('strong',app.title+' · v'+app.app_version),desc,button('Add to Home',()=>respond('installed')),button('Decline',()=>respond('declined')));
        items.push(item);
      }
      inbox.replaceChildren(...items);inbox.hidden=!items.length;
    }
    async function sync(fields={}){
      if(!id||saving)return false;
      if(document.hidden||navigator.onLine===false){
        clearTimeout(timer);timer=setTimeout(()=>void sync(),15000);return false;
      }
      // A status refresh must never take precedence over a holder decision.
      const writing=!!fields.operation&&fields.operation!=='delivered';
      if(writing)saving=true;
      const capture=epoch,order=++serial;last=Date.now();
      try{
        const result=await request('dashboard_home',{device_id:id,...fields});
        if(capture!==epoch||order!==serial||!Array.isArray(result.home_apps))return false;
        if(JSON.stringify(state)!==JSON.stringify(result)){state=result;render();}
        if(!fields.operation&&get('location').dataset.tab==='agent'){
          const sent=state.home_apps.find(a=>a.app_state==='sent');
          if(sent)void sync({operation:'delivered',item:sent.item_ref,version:Number(sent.app_version)});
        }
        return true;
      }catch{
        if(fields.operation&&capture===epoch)get('settings-status').textContent='Check the connection and refresh before trying again.';
        return false;
      }finally{
        if(capture===epoch&&serial===order){
          saving=false;
          clearTimeout(timer);
          timer=setTimeout(()=>void sync(),get('location').dataset.tab==='agent'?5000:15000);
        }
      }
    }
    function settings(){
      options.append(button('Choose or edit wallpaper',wallpaper));
      if(sequence.length)options.append(button('Stop wallpaper rotation',()=>{void save(photo);dialog.close();}));
      const summary=make('details');summary.append(make('summary','Privacy and account AI'));
      const b=state?.allowance,stats=make('p',b?'Local tools use no tokens. Account AI · '+b.mode+' · '+(b.left??'unset')+' remaining · maximum '+(b.max??'unset')+' per job · daily reset '+new Date(b.reset*1000).toLocaleTimeString():'Account AI unavailable. You can keep working locally.');
      summary.append(stats);
      if(b?.mode==='approval'){
        for(const a of [...state.home_apps.filter(a=>a.app_state==='installed'),{title:'Email',canvas_id:'email'}]){
          summary.append(button('Ask owner · '+a.title,async()=>{
            if(await sync({operation:'ask',app:a.canvas_id}))get('settings-status').textContent='Requested. Keep your draft here while you wait.';
          }));
        }
      }
      const box=(text,on)=>{
        const label=make('label',text),i=make('input');i.type='checkbox';i.checked=!!on;label.append(i);summary.append(label);return i;
      };
      const storageBox=box('Share VP3 storage total',state?.sharing.storage),battery=box('Share battery level',state?.sharing.battery);
      if(typeof navigator.getBattery!=='function'&&!battery.checked){battery.disabled=true;battery.parentNode.prepend('Unavailable · ');}
      const report=button('Update sharing',async()=>{
        const captured=epoch;report.disabled=true;
        try{
          const power=battery.checked?await navigator.getBattery():null;
          const estimate=storageBox.checked?await navigator.storage.estimate():null;
          if(captured!==epoch)return;
          if(await sync({operation:'report',storage:estimate?.usage??null,battery:power?Math.round(power.level*100):null})){
            get('settings-status').textContent='Sharing updated. No photos, filenames or file contents sent.';
          }
        }catch{get('settings-status').textContent='Reading unavailable. Turn the option off to withdraw sharing.';}
        finally{report.disabled=false;}
      });
      summary.append(make('p','Optional snapshot of this site’s storage and battery. Uncheck and update to withdraw.'),report);options.append(summary);
    }
    function editPhoto(file){
      dialog.dataset.app='home';get('settings-status').textContent='';
      wallpaper(file);dialog.showModal();
    }
    return {bind,settings,editPhoto,rotate,refresh:()=>void sync(),remove:()=>save(null),show:view=>{
      if(view==='home'){draw();if(!atHome)void advance();}
      atHome=view==='home';
      if(id&&(view==='agent'||Date.now()-last>15000))void sync();
    }};
  };
})();
