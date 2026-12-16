(() => {
  'use strict';
  const make=(tag,text,cls)=>{
    const el=document.createElement(tag);
    if(text!=null)el.textContent=text;
    if(cls)el.className=cls;
    return el;
  };
  const box=(cls,...nodes)=>{const el=make('div',null,cls);el.append(...nodes);return el;};
  const row=(...nodes)=>box('st-row',...nodes);
  const hint=t=>make('p',t,'st-hint');
  const field=(label,control)=>{
    const l=make('label',label);control.setAttribute('aria-label',label);l.append(control);return l;
  };
  const input=(type,label,value)=>{
    const el=make('input');el.type=type;el.setAttribute('aria-label',label);
    if(value!=null)el.value=value;
    return el;
  };
  const select=(entries,value,label)=>{
    const el=make('select');el.setAttribute('aria-label',label);
    for(const [key,title] of entries)el.add(new Option(title,key));
    el.value=value;return el;
  };
  const size=n=>n>=1048576?(n/1048576).toFixed(2)+' MB':Math.ceil(n/1024)+' KB';
  const photoTypes='image/jpeg,image/png,image/webp,image/heic,image/avif,image/heif';
  const format=(w,h)=>w+' × '+h;
  const revoke=set=>{for(const url of set)URL.revokeObjectURL(url);set.clear();};
  const url=(blob,set)=>{const id=URL.createObjectURL(blob);set.add(id);return id;};
  const jpg=bytes=>new Blob([bytes],{type:'image/jpeg'});
  const thumb=(bytes,set)=>{const i=make('img');i.alt='';i.src=url(jpg(bytes),set);return i;};
  const copy=d=>JSON.parse(JSON.stringify(d));
  window.VP3PhoneStudioV1=({get,icon,wallpaper,tiles,names,rotate,folders})=>{
    const E=window.VP3StudioEngine,S=window.VP3StudioStore,root=get('studio');
    if(!root||!E||!S)return;
    const {clamp,fail,uuid}=E;
    const view=box('st-view'),dialog=make('dialog'),heading=make('h2'),panel=box('st-sheet'),note=make('p'),notice=make('p');
    note.setAttribute('role','status');notice.setAttribute('role','status');notice.className='st-toast';
    const galleryURLs=new Set(),sheetURLs=new Set(),iconURLs=new Set();
    let pairing='',store,active=false,epoch=0,screen=0,job=0,doc=null,assets=new Map(),current=null,saved='',before=[],after=[];
    let selected=-1,tool='Canvas',drag=null,group=null,raf=0,timer,mode='',ui;
    const item=()=>doc?.items[selected];
    const dirty=()=>doc&&JSON.stringify(doc)!==saved;
    const toast=t=>{
      clearTimeout(timer);notice.textContent=t;
      timer=setTimeout(()=>{notice.textContent='';},3600);
    };
    const error=e=>{
      if(e?.name==='AbortError')return;
      const msg=e?.name==='Error'?e.message:'This device could not complete the action. Try a smaller copy or export the project.';
      if(dialog.open)note.textContent=msg;else toast(msg);
    };
    function button(text,fn,cls='',label=text){
      const b=make('button',text,cls);b.type='button';
      if(label)b.setAttribute('aria-label',label);
      b.onclick=async()=>{
        if(!active||!pairing||b.disabled)return;
        const token=epoch;
        try{await fn();}catch(e){if(token===epoch)error(e);}
      };
      return b;
    }
    function close(){
      job++;revoke(sheetURLs);dialog.close();note.textContent='';panel.replaceChildren();
    }
    const dismiss=button('Close',close,'st-link');
    heading.id='st-heading';dialog.setAttribute('aria-labelledby',heading.id);
    dialog.append(box('st-head',heading,dismiss),note,panel);
    dialog.oncancel=e=>{e.preventDefault();close();};
    root.append(view,notice,dialog);
    function sheet(title,...nodes){
      job++;revoke(sheetURLs);note.textContent='';heading.textContent=title;
      panel.replaceChildren(...nodes);dialog.scrollTop=0;
      if(!dialog.open)dialog.showModal();
      dismiss.focus({preventScroll:true});
    }
    // Any dismissal, navigation or change of pairing invalidates pending continuations.
    async function work(title,fn){
      if(!active||!pairing)return;
      const progress=make('progress');progress.setAttribute('aria-label',title);
      sheet(title,progress,button('Cancel',close));
      const token=job;
      const check=()=>{if(token!==job||!active||!pairing)throw new DOMException('Canceled','AbortError');};
      try{await fn(check);}catch(e){
        if(token!==job)return;
        sheet('Studio',hint('Your current design is unchanged.'));error(e);
      }
    }
    function picker(label,accept,fn,cls=''){
      const el=input('file',label);el.accept=accept;el.hidden=true;
      const b=button(label,()=>el.click(),cls);
      el.onchange=()=>{
        const file=el.files[0];el.value='';
        if(file&&active&&pairing&&el.isConnected)fn(file);
      };
      return box('st-picker',b,el);
    }
    function clearBoard(){
      ++screen;close();drag=group=null;cancelAnimationFrame(raf);raf=0;
      if(ui){ui.observer?.disconnect();E.release(ui.canvas);ui=null;}
      revoke(galleryURLs);view.replaceChildren();root.scrollTop=0;notice.textContent='';
    }
    function forget(){
      for(const a of assets.values())E.release(a.preview);
      assets.clear();doc=current=null;saved='';selected=-1;before=[];after=[];
    }
    function bind(id){
      if(pairing===id)return;
      epoch++;pairing=id;active=false;mode='';clearBoard();forget();resetIcons();
      store=id?S.local(id):null;
      if(store)void loadIcons();
    }
    function visible(next){
      const on=next==='studio'&&!!pairing;
      if(on===active)return;
      active=on;
      if(!on){clearBoard();return;}
      if(doc&&mode==='editor')editor();else gallery();
    }
    function dock(){
      for(const title of ['Save design','Export design']){
        const b=get('app-dock').querySelector('[aria-label="'+title+'"]');
        if(b)b.disabled=!doc||mode!=='editor';
      }
    }
    function replace(fn){
      if(dirty()){
        sheet('Unsaved changes',hint('Save this design before opening another, or discard the current edits.'),
          button('Save first',save,'st-primary'),button('Discard changes',fn,'st-danger'),button('Keep editing',editor));
      }else return fn();
    }
    function start(next,images=new Map(),reference=null){
      forget();assets=images;doc=next;current=reference;
      saved=current?JSON.stringify(doc):'';
      selected=doc.items.findIndex(p=>p.kind==='photo');tool=selected<0?'Canvas':'Photo';editor();
    }
    function fromFile(file,name){
      replace(()=>work('Opening photo',async check=>{
        const a=await E.normalize(file);check();
        const key=uuid(),p={...E.photo(),asset:key};
        start(E.design(name.replace(/\.[^.]+$/,'').slice(0,64).replace(/[\x00-\x1f\x7f]/g,' ')||'Photo',a.width,a.height,'#ffffff',[p]),new Map([[key,a]]));
        if(a.scaled)toast('Scaled to '+format(a.width,a.height)+' for this device. The original is unchanged.');
      }));
    }
    function openProject(entry,file){
      replace(()=>work('Opening project',async check=>{
        const record=entry&&await store.load(entry.id);check();
        if(entry&&!record)fail('This project was removed. Refresh My designs.');
        const next=await S.unpack(file||new Blob([record.data]),check,!!record);check();
        start(next.doc,next.assets,entry?{id:entry.id,revision:record.revision}:null);
      }));
    }
    function removeProject(entry){
      sheet('Delete design?',hint('Remove “'+entry.name+'” from Studio on this phone. Original files and applied wallpapers stay in place.'),
        button('Delete design',()=>work('Deleting',async check=>{
          await store.remove(entry);check();
          if(current?.id===entry.id){if(dirty()){current=null;saved='';}else forget();}
          gallery();
        }),'st-danger'),button('Cancel',close));
    }
    function gallery(){
      if(!pairing||!active)return;
      clearBoard();mode='gallery';view.className='st-view st-gallery';dock();
      const token=screen,inner=box('st-inner'),list=box('st-list');
      const title=box('st-head',make('h1','Creative Studio'),button('Wallpapers',walls,'st-link','My wallpapers'));
      const newPhoto=picker('Open photo',photoTypes,f=>fromFile(f,f.name),'st-primary');
      newPhoto.querySelector('button').prepend(icon('photo'));
      const openFile=picker('Open project','.vp3art,application/octet-stream',f=>openProject(null,f));
      inner.append(title,row(newPhoto,openFile));
      if(doc)inner.append(button('Resume '+doc.name+(dirty()?' • Unsaved':''),editor,'st-resume','Resume design'));
      const grid=box('st-templates');
      for(const [key,create] of Object.entries(E.templates)){
        const b=button('',()=>replace(()=>start(create())),'st-card','Start '+key);
        const c=E.paint(E.canvas(1,1),create(),new Map(),336);
        c.setAttribute('aria-hidden','true');
        const art=box('st-sample',c);art.dataset.template=key;
        if(key==='Blank')art.append(icon('add'));
        b.append(art,make('span',key));grid.append(b);
      }
      inner.append(make('h2','Start a design'),grid,make('h2','My designs'),list,hint('Private to this phone and pairing. Export a project before clearing browser data.'));
      view.append(inner);
      store.list().then(entries=>{
        if(token!==screen)return;
        if(!entries.length)list.append(hint('Saved designs will appear here.'));
        for(const entry of entries.sort((a,b)=>b.updated-a.updated)){
          const b=button('',()=>openProject(entry),'st-entry','Open '+entry.name);
          b.append(thumb(entry.preview,galleryURLs),box('st-info',make('strong',entry.name),hint(format(entry.width,entry.height)+' · v'+entry.revision+' · '+size(entry.bytes))));
          list.append(row(b,button('Delete',()=>removeProject(entry),'st-link','Delete '+entry.name)));
        }
      }).catch(()=>{if(token===screen)list.append(hint('Local storage unavailable. You can still open a photo and export your work.'));});
    }
    function save(){
      if(!active||!doc||mode!=='editor'&&!dialog.open)return;
      const name=input('text','Design name',doc.name);name.maxLength=64;
      const commit=asCopy=>work('Saving design',async check=>{
        const next={...doc,name:name.value.trim()||'Untitled'};
        const data=await S.pack(next,assets).arrayBuffer();check();
        const c=E.paint(E.canvas(1,1),next,assets,220);
        const preview=await (await E.encode(c,'image/jpeg',.82)).arrayBuffer();E.release(c);check();
        const meta={preview,bytes:data.byteLength,name:next.name,width:doc.width,height:doc.height};
        panel.replaceChildren(hint('Writing your local copy…'));
        const ref=await store.save(asCopy?null:current,meta,data);check();
        doc.name=next.name;current=ref;saved=JSON.stringify(doc);close();
        if(mode==='editor')refresh();else gallery();
        toast('Saved on this phone · v'+ref.revision);
      });
      sheet('Save design',field('Design name',name),hint('Includes all editable layers and photos, even hidden ones. Stored on this phone only.'),
        button(current?'Update design':'Save on phone',()=>commit(false),'st-primary'));
      if(current)panel.append(button('Save a copy',()=>commit(true)));
    }
    function exportDesign(){
      if(!active||!doc||mode!=='editor')return;
      const options=select([['image/png','PNG'],['image/jpeg','JPEG'],['pdf','PDF'],['project','Editable project']], 'image/png','Format');
      const detail=hint(''),preview=E.paint(E.canvas(1,1),doc,assets,400);
      preview.className='st-export-preview';
      const report=()=>{detail.textContent=format(doc.width,doc.height)+' px · '+(options.value==='project'?'All layers and source photos, including hidden content.':'Flattened copy. Hidden layers and location tags are excluded.');};
      options.onchange=report;report();
      sheet('Export design',preview,field('Format',options),detail,button('Prepare copy',()=>{
        const type=options.value,ext=({'image/png':'png','image/jpeg':'jpg',pdf:'pdf',project:'vp3art'})[type];
        return work('Preparing copy',async check=>{
          const blob=type==='project'?S.pack(doc,assets):await E.flatten(doc,assets,type,check);check();
          const filename=(doc.name.replace(/[^\p{L}\p{N} _-]/gu,'').trim()||'Design')+'.'+ext;
          const link=make('a','Download '+filename,'st-primary');
          sheet('Your copy',preview,detail,make('strong',size(blob.size)),link,button('Change format',exportDesign));
          link.href=url(blob,sheetURLs);link.download=filename;
          if(navigator.canShare&&navigator.share){
            const data={files:[new File([blob],filename,{type:blob.type})]};
            if(navigator.canShare(data))panel.append(button('Share copy',()=>navigator.share(data)));
          }
        });
      },'st-primary'));
    }

    // Home uses independent, flattened copies. Removing a design cannot break an icon.
    const styleBlob=async(limit,check)=>E.flatten(doc,assets,'image/jpeg',check,limit);
    const slotFor=key=>'icon:'+key;
    function resetIcons(){
      revoke(iconURLs);
      for(const tile of tiles.values())tile.querySelector('.st-custom-icon')?.remove();
    }
    let iconRevision=0;
    async function loadIcons(){
      const token=epoch,revision=++iconRevision;
      try{
        const values=await store.styles();if(token!==epoch||revision!==iconRevision)return;
        resetIcons();
        for(const {slot,bytes} of values.filter(v=>v.slot.startsWith('icon:'))){
          const tile=tiles.get(slot.slice(5));if(!tile)continue;
          const img=thumb(bytes,iconURLs);img.className='st-custom-icon';img.draggable=false;
          tile.firstElementChild.prepend(img);
        }
      }catch{/* The original icons remain available without local storage. */}
    }
    function walls(){
      return work('My wallpapers',async check=>{
        const entries=(await store.styles()).filter(v=>v.slot.startsWith('wall:'));check();
        const picked=new Set();
        const cycle=button('Rotate on Home',()=>work('Setting rotation',async guard=>{
          if(picked.size<2||picked.size>6)fail('Choose two to six wallpapers.');
          await rotate([...picked]);guard();close();toast('Rotation on. Open Home to see the next wallpaper.');
        }),'st-primary');
        cycle.disabled=true;
        sheet('My wallpapers',hint(entries.length?'Select two to six to rotate each time you open Home.':'Use Home style in a design to add a wallpaper.'));
        for(const entry of entries){
          const checkBox=input('checkbox','Include wallpaper '+(panel.childElementCount));
          checkBox.onchange=()=>{if(checkBox.checked)picked.add(entry.bytes);else picked.delete(entry.bytes);cycle.disabled=picked.size<2||picked.size>6;};
          const choose=button('Use',()=>{close();wallpaper(jpg(entry.bytes));});
          const remove=button('Remove',()=>sheet('Remove wallpaper?',hint('This removes the gallery copy. Your current Home wallpaper or rotation stays in place until you change it.'),
            button('Remove copy',()=>work('Removing',async guard=>{await store.style(entry.slot,null);guard();return walls();}),'st-danger'),button('Cancel',walls)),'st-link');
          panel.append(row(thumb(entry.bytes,sheetURLs),checkBox,choose,remove));
        }
        if(entries.length>=2)panel.append(cycle);
        panel.append(button('Reset to theme',()=>work('Resetting',async guard=>{await rotate([]);guard();close();toast('Restored your Home theme.');})));
      });
    }
    function appearance(){
      const keys=[...tiles.keys()].filter(k=>!k.startsWith('canvas-')&&!tiles.get(k).hidden);
      const target=select(keys.map(k=>[k,names[k]]),keys[0],'App icon');
      const setIcon=reset=>work('Updating icon',async check=>{
        const bytes=reset?null:await (await styleBlob(180,check)).arrayBuffer();check();
        await store.style(slotFor(target.value),bytes);check();await loadIcons();check();close();toast('Updated '+names[target.value]+' on Home.');
      });
      const folderCover=()=>work('Finding folders',async check=>{
        const choices=await folders();check();
        if(!choices.length)fail('Create a folder in Files first.');
        const folder=select(choices.map((f,i)=>[i,f.name]),'0','Folder');
        sheet('Folder cover',field('Folder',folder),hint('Clearing thumbnails in Files will also clear this cover.'),
          button('Set cover',()=>work('Updating cover',async guard=>{
            const bytes=await (await styleBlob(128,guard)).arrayBuffer();guard();
            await choices[folder.value].apply(bytes);guard();close();toast('Folder cover saved.');
          }),'st-primary'));
      });
      sheet('Home style',hint('Use a flattened copy on this phone. Hidden layers stay out.'),
        button('Set wallpaper',()=>work('Preparing wallpaper',async check=>{
          const blob=await styleBlob(1920,check);check();close();wallpaper(blob);
        }),'st-primary'),
        button('Add to My wallpapers',()=>work('Saving wallpaper',async check=>{
          const bytes=await (await styleBlob(1920,check)).arrayBuffer();check();
          await store.style('wall:'+uuid(),bytes);check();return walls();
        })),button('My wallpapers',walls),field('App icon',target),
        row(button('Set icon',()=>setIcon(false)),button('Reset icon',()=>setIcon(true))),button('Folder cover',folderCover));
    }

    function checkpoint(){
      notice.textContent='';
      before.push({doc:copy(doc),selected});if(before.length>24)before.shift();
      after=[];group=null;
    }
    function collect(){
      const used=new Set([doc,...before.map(s=>s.doc),...after.map(s=>s.doc)].flatMap(S.ids));
      for(const [key,img] of assets)if(!used.has(key)){E.release(img.preview);assets.delete(key);}
    }
    function undo(from,to){
      if(!from.length)return;
      group=null;to.push({doc,selected});
      ({doc,selected}=from.pop());toolFor();refresh();
    }
    function change(fn){
      checkpoint();fn();collect();refresh();
    }
    function toolFor(){
      tool=({shape:'Art',text:'Text',photo:'Photo'})[item()?.kind]||'Canvas';
    }
    function update(control,fn){
      if(group!==control){checkpoint();group=control;}
      fn();schedule();
    }
    function checkRoom(kind){
      if(doc.items.length>=E.layers)fail('Use up to '+E.layers+' layers.');
      if(kind==='photo'&&doc.items.filter(p=>p.kind==='photo').length>=E.photos)fail('Use up to six photo layers.');
    }
    function add(p){
      checkRoom(p.kind);
      change(()=>{selected=doc.items.push(p)-1;toolFor();});
    }
    function place(file,replacePhoto){
      return work('Preparing photo',async check=>{
        if(!replacePhoto)checkRoom('photo');
        const others=doc.items.filter((_,i)=>!replacePhoto||i!==selected);
        const a=await E.normalize(file,E.pixels-S.area({items:others},assets));check();
        const key=uuid();
        checkpoint();assets.set(key,a);
        if(replacePhoto){
          const p=item();Object.assign(p,E.photo(p.x,p.y,p.w,p.h),{asset:key});
        }else{
          const ratio=(a.width/a.height)/(doc.width/doc.height),w=doc.items.length ? .74 : 1;
          selected=doc.items.push({...E.photo(.5,.5,w*Math.min(1,ratio),w*Math.min(1,1/ratio)),asset:key})-1;
          item().w=Math.max(.01,item().w);item().h=Math.max(.01,item().h);
        }
        // Cap image memory retained by old undo entries, independent of the layer cap.
        collect();
        const total=()=>[...assets.values()].reduce((n,a)=>n+a.width*a.height,0);
        while(before.length&&total()>2*E.pixels){before.shift();collect();}
        close();tool='Photo';refresh();
        if(a.scaled)toast('Working copy scaled to '+format(a.width,a.height)+'.');
      });
    }
    function locate(){
      if(!ui)return;
      const {board,stage}=ui;
      const ratio=doc.width/doc.height;
      const w=Math.min(stage.clientWidth-22,(stage.clientHeight-22)*ratio);
      board.style.width=Math.max(w,1)+'px';board.style.height=Math.max(1,w/ratio)+'px';
    }
    function paint(){
      if(!ui)return;
      const {canvas,outline,title,back,forward}=ui;
      const p=item();
      try{E.paint(canvas,doc,assets);}
      catch(e){error(e);return;}
      title.textContent=doc.name+(dirty()?' •':'');
      back.disabled=!before.length;forward.disabled=!after.length;
      outline.hidden=!p?.visible||tool==='Canvas';
      if(!outline.hidden)Object.assign(outline.style,{width:p.w*100+'%',height:p.h*100+'%',left:p.x*100+'%',top:p.y*100+'%',transform:'translate(-50%,-50%) rotate('+p.angle+'deg)'});
      locate();
    }
    function schedule(){if(!raf)raf=requestAnimationFrame(()=>{raf=0;paint();});}
    function refresh(){
      if(!ui)return;
      paint();controls();
    }
    function slider(label,obj,key,min,max,factor=1){
      const el=input('range',label,Math.round(obj[key]*factor));el.min=min;el.max=max;
      const labelNode=field(label,el),readout=make('output',el.value);
      labelNode.className='st-range';labelNode.append(readout);
      el.oninput=()=>update(el,()=>{obj[key]=Number(el.value)/factor;readout.textContent=el.value;});
      el.onchange=()=>{group=null;};
      return labelNode;
    }
    function colorControl(obj,key,label){
      const el=input('color',label,obj[key]);
      el.oninput=()=>update(el,()=>{obj[key]=el.value;});
      el.onchange=()=>{group=null;};
      const palette=new Set([doc.bg,...doc.items.filter(p=>p.kind!=='photo').map(p=>p.color)]);
      // Sample the local image before any type, shapes or framing are composited.
      const image=assets.get(doc.items.find(p=>p.asset)?.asset)?.preview;
      if(image){
        const c=E.canvas(3,1);E.context(c).drawImage(image,0,0,3,1);
        const data=E.context(c).getImageData(0,0,3,1).data;
        for(let i=0;i<12;i+=4)palette.add('#'+[...data.slice(i,i+3)].map(v=>v.toString(16).padStart(2,'0')).join(''));
        E.release(c);
      }
      const swatches=box('st-swatches',field(label,el));
      for(const color of [...palette,'#ffffff','#132737','#f6a56b','#5bc4a7'].slice(0,10)){
        const b=button('',()=>change(()=>{obj[key]=color;}),'st-swatch','Use '+color);
        b.style.backgroundColor=color;swatches.append(b);
      }
      return swatches;
    }

    function canvasControls(tray){
      const width=input('number','Width',doc.width),height=input('number','Height',doc.height);
      for(const el of [width,height]){el.min=1;el.max=E.limit;el.inputMode='numeric';}
      const resize=(w,h)=>{
        if(![w,h].every(n=>Number.isInteger(n)&&n>0&&n<=E.limit))fail('Choose whole dimensions from 1 to 4096 px.');
        change(()=>{doc.width=w;doc.height=h;});
      };
      tray.append(row(field('Width',width),field('Height',height),button('Resize',()=>resize(+width.value,+height.value),'st-primary')),
        row(button('Square',()=>resize(1080,1080)),button('Portrait',()=>resize(1080,1350)),button('Story',()=>resize(1080,1920))),
        colorControl(doc,'bg','Background'),hint('Photos fill their frame. Drag the photo to change the crop.'));
    }
    function photoControls(tray,p){
      const target=p?.kind==='photo'?p:null;
      const actions=row();
      if(target)actions.append(picker(target.asset?'Replace':'Fill slot',photoTypes,f=>place(f,true),'st-primary'));
      actions.append(picker('Add photo',photoTypes,f=>place(f,false),target?'':'st-primary'));
      tray.append(actions);
      if(!target){
        for(const [i,v] of doc.items.entries())if(v.kind==='photo')tray.append(button('Select photo '+(i+1),()=>{selected=i;refresh();}));
        return;
      }
      if(!p.asset){tray.append(hint('Fill the selected slot or tap another frame.'));return;}
      const turn=button('Rotate 90°',()=>change(()=>{
        p.turn=(p.turn+90)%360;
        if(doc.items.length===1&&p.w===1&&p.h===1)[doc.width,doc.height]=[doc.height,doc.width];
        p.panX=p.panY=50;
      }));
      actions.append(turn);
      const looks=box('st-run');
      for(const look of E.looks){
        const b=button(look,()=>change(()=>{p.look=look;}));
        b.setAttribute('aria-pressed',String(p.look===look));looks.append(b);
      }
      tray.append(looks,slider('Crop / zoom',p,'zoom',100,500),slider('Crop X',p,'panX',0,100),slider('Crop Y',p,'panY',0,100),
        slider('Brightness',p,'brightness',0,200),slider('Contrast',p,'contrast',0,200),slider('Saturation',p,'saturation',0,200),
        row(button('Crop ratio',()=>{tool='Canvas';refresh();}),button('Reset photo',()=>change(()=>{
          const a=assets.get(p.asset);
          if(doc.items.length===1){doc.width=a.width;doc.height=a.height;}
          Object.assign(p,E.photo(p.x,p.y,p.w,p.h),{asset:p.asset});
        }))));
    }
    function textControls(tray,p){
      const addText=button('Add text',()=>{
        add(E.text('Your text',.5,.5,.12,parseInt(doc.bg.slice(1,3),16)>160?'#172736':'#ffffff'));
        const t=ui.tray.querySelector('input[type=text]');t.focus();t.select();
      },'st-primary');
      if(p?.kind!=='text'){
        tray.append(addText);
        for(const [i,v] of doc.items.entries())if(v.kind==='text')tray.append(button(v.text||'Text',()=>{selected=i;refresh();}));
        return;
      }
      const value=input('text','Layer text',p.text);value.maxLength=128;value.autocomplete='off';
      value.oninput=()=>update(value,()=>{p.text=value.value;});value.onblur=()=>{group=null;};
      const font=select(Object.keys(E.fonts).map(f=>[f,f]),p.font,'Font');
      font.onchange=()=>change(()=>{p.font=font.value;});
      const bold=button('Bold',()=>change(()=>{p.bold=!p.bold;}));bold.setAttribute('aria-pressed',String(p.bold));
      tray.append(row(value,addText),row(font,bold),slider('Type size',p,'h',1,100,100),colorControl(p,'color','Text color'));
    }
    function artControls(tray,p){
      const grid=box('st-shapes');
      for(const name of E.shapes){
        const shape=name==='Frame'?E.shape(name,.5,.5,.95,.95,'#ffffff'):E.shape(name);
        const b=button('',()=>add(copy(shape)),'','Add '+name);
        const sample={...shape,w:.78,h:.78,color:'#177467'};
        b.append(E.paint(E.canvas(1,1),E.design('',64,64,'#eff5f3',[sample]),new Map(),64),make('span',name));grid.append(b);
      }
      if(p?.kind==='shape')tray.append(colorControl(p,'color','Shape color'));
      tray.append(grid);
    }
    function layerControls(tray,p){
      if(!p)tray.append(hint('Select a layer below, or add a photo, text or art.'));
      if(p){
        const move=delta=>change(()=>{
          doc.items.splice(selected,1);selected+=delta;doc.items.splice(selected,0,p);
        });
        const down=button('Back',()=>move(-1),'','Move backward'),up=button('Front',()=>move(1),'','Move forward');
        down.disabled=selected===0;up.disabled=selected===doc.items.length-1;
        const duplicate=button('Copy',()=>{checkRoom(p.kind);change(()=>{selected=doc.items.push({...p,x:clamp(p.x+.05,0,1),y:clamp(p.y+.05,0,1)})-1;});},'','Duplicate layer');
        tray.append(row(down,up,duplicate,button(p.visible?'Hide':'Show',()=>change(()=>{p.visible=!p.visible;})),
          button('Delete',()=>change(()=>{doc.items.splice(selected,1);selected=Math.min(selected,doc.items.length-1);}),'st-danger','Delete layer')));
      }
      for(let i=doc.items.length-1;i>=0;i--){
        const it=doc.items[i],label=it.kind==='text'?it.text||'Text':it.kind==='shape'?it.shape:it.asset?'Photo':'Photo slot';
        const b=button((i+1)+'   '+label+(it.visible?'':'  ·  Hidden'),()=>{selected=i;toolFor();refresh();},'st-layer');
        b.setAttribute('aria-pressed',String(selected===i));tray.append(b);
      }
    }
    function controls(){
      const {tray,toolbar}=ui,previous=tray.scrollTop;
      const restore=tray.dataset.tool===tool&&tray.dataset.index===String(selected);
      tray.replaceChildren();tray.dataset.tool=tool;tray.dataset.index=selected;
      for(const b of toolbar.children)b.setAttribute('aria-pressed',String(tool===b.textContent));
      const p=item();
      ({Photo:photoControls,Canvas:canvasControls,Text:textControls,Art:artControls,Layers:layerControls})[tool](tray,p);
      if(p&&(tool==='Layers'||({shape:'Art',photo:'Photo',text:'Text'})[p.kind]===tool)){
        tray.append(slider('Layer width',p,'w',1,100,100),slider('Layer height',p,'h',1,100,100),slider('Position X',p,'x',0,100,100),
          slider('Position Y',p,'y',0,100,100),slider('Angle',p,'angle',-180,180),slider('Opacity',p,'opacity',0,100));
      }
      tray.scrollTop=restore?previous:0;
    }
    function dragStart(e){
      if(drag||e.button!==0)return;
      const rect=ui.board.getBoundingClientRect();
      const x=(e.clientX-rect.x)/rect.width,y=(e.clientY-rect.y)/rect.height;
      const hit=p=>{
        const a=-p.angle*Math.PI/180,dx=(x-p.x)*rect.width,dy=(y-p.y)*rect.height;
        const u=Math.abs(dx*Math.cos(a)-dy*Math.sin(a)),v=Math.abs(dx*Math.sin(a)+dy*Math.cos(a));
        const w=p.w*rect.width/2,h=p.h*rect.height/2;
        if(!p.visible||u>w||v>h)return false;
        // The empty center of an outline must not swallow taps on lower layers.
        if(p.shape==='Frame')return Math.min(w-u,h-v)<Math.max(10,Math.min(w,h)*.075);
        if(p.shape==='Oval'||p.shape==='Disc')return (u/w)**2+(v/h)**2<=1;
        return true;
      };
      let index=-1;
      for(let i=doc.items.length-1;i>=0;i--)if(hit(doc.items[i])){index=i;break;}
      if(index<0){selected=-1;tool='Canvas';refresh();return;}
      const moveLayer=tool==='Layers'&&item()&&hit(item());
      if(!moveLayer){selected=index;toolFor();}
      const p=item();
      drag={id:e.pointerId,x:e.clientX,y:e.clientY,initial:{...p},rect,crop:p.kind==='photo'&&tool==='Photo',moved:false};
      ui.board.setPointerCapture(e.pointerId);refresh();
    }
    function dragMove(e){
      if(!drag||e.pointerId!==drag.id)return;
      const {initial:p,rect}=drag,dx=(e.clientX-drag.x)/rect.width,dy=(e.clientY-drag.y)/rect.height;
      if(!drag.moved){if(Math.hypot(dx,dy)<.008)return;checkpoint();drag.moved=true;}
      const it=item();
      if(drag.crop&&it.asset){
        const img=assets.get(it.asset),odd=p.turn%180!==0,w=odd?img.height:img.width,h=odd?img.width:img.height;
        const s=Math.max(rect.width*p.w/w,rect.height*p.h/h)*p.zoom/100;
        const a=-p.angle*Math.PI/180,u=dx*rect.width,v=dy*rect.height;
        it.panX=clamp(p.panX-100*(u*Math.cos(a)-v*Math.sin(a))/Math.max(1,w*s-rect.width*p.w),0,100);
        it.panY=clamp(p.panY-100*(u*Math.sin(a)+v*Math.cos(a))/Math.max(1,h*s-rect.height*p.h),0,100);
      }else{it.x=clamp(p.x+dx,0,1);it.y=clamp(p.y+dy,0,1);}
      schedule();
    }
    function dragEnd(e){
      if(!drag||e.pointerId!==drag.id)return;
      const {moved}=drag;
      drag=null;
      if(moved)refresh();
      else if(e.type==='pointerup'&&item()?.kind==='photo'&&!item().asset)ui.tray.querySelector('input[type=file]')?.click();
    }
    function editor(){
      clearBoard();mode='editor';dock();view.className='st-view st-editor';
      const title=button('',save,'st-name','Name and save design');
      const back=button('↶',()=>undo(before,after),'st-undo','Undo'),forward=button('↷',()=>undo(after,before),'st-undo','Redo');
      const top=box('st-top',title,back,forward,button('Home style',appearance,'st-link'));
      const canvas=E.canvas(1,1),outline=box('st-outline'),board=box('st-board',canvas,outline),stage=box('st-stage',board);
      canvas.setAttribute('aria-label','Design preview');canvas.setAttribute('role','img');
      const toolbar=box('st-tools'),tray=box('st-tray');tray.setAttribute('aria-label','Edit controls');
      for(const key of ['Canvas','Photo','Text','Art','Layers'])toolbar.append(button(key,()=>{tool=key;tray.scrollTop=0;refresh();}));
      ui={title,back,forward,board,canvas,outline,stage,toolbar,tray};
      board.onpointerdown=dragStart;board.onpointermove=dragMove;
      board.onpointerup=board.onpointercancel=board.onlostpointercapture=dragEnd;
      view.append(top,stage,toolbar,tray);
      if(window.ResizeObserver){ui.observer=new ResizeObserver(locate);ui.observer.observe(stage);}
      refresh();
    }
    window.addEventListener('resize',locate);
    window.addEventListener('pagehide',()=>{if(pairing){const id=pairing;bind('');bind(id);}});
    window.addEventListener('pageshow',e=>{if(e.persisted)visible(get('location').dataset.tab);});
    return {bind,visible,gallery,fromFile,save,exportDesign,dock};
  };
})();
