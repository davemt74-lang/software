(() => {
  'use strict';
  const make=(tag,text,cls)=>{
    const el=document.createElement(tag);
    if(text!=null)el.textContent=text;
    if(cls)el.className=cls;
    return el;
  };
  const box=(cls,...children)=>{const el=make('div',null,cls);el.append(...children);return el;};
  const hint=text=>make('p',text,'pf-hint');
  const size=n=>n<1024?n+' B':n<1048576?(n/1024).toFixed(1)+' KB':n<1073741824?(n/1048576).toFixed(1)+' MB':(n/1073741824).toFixed(2)+' GB';
  const count=n=>n+' file'+(n===1?'':'s');
  const unavailable='Device storage is unavailable. Use once and export before you close the page.';
  const locations='Choose On My iPhone for a device copy. iCloud Drive or another provider may sync a copy.';
  const labels={mine:'My Files',recent:'Recent',favorite:'Favorites',project:'Projects',session:'Use once'};
  window.VP3PhoneFilesV1=({get,request,icon,wallpaper,design})=>{
    const root=get('files'),api=window.VP3LocalFilesV1;
    if(!root||!api)return;
    const {name,parent,join,childOf,measure,musicName}=api;
    // Navigate without a pairing ID, source path, transfer token or selected
    // bytes. The holder chooses their copy in the independent Music picker.
    function musicLink(text='Open in Music'){
      const a=make('a',text,'pf-download');
      a.href='/assets/vp3-player/music.php';a.rel='noreferrer noopener';
      return a;
    }
    function musicNotice(){
      return box('pf-music',
        hint('Albums and recovery items stay out of paired Files. Choose your .vp3 again in Music to play or keep it. Keep your recovery secret separate.'),
        musicLink());
    }
    const view=box('pf-view'),dialog=make('dialog'),panel=box('pf-panel'),status=hint('');
    const message=hint(''),title=make('h2');
    title.id='pf-title';dialog.setAttribute('aria-labelledby',title.id);
    for(const p of [status,message])p.setAttribute('role','status');
    let pairing='',active=false,db=null,opening=null,epoch=0,screen=0,sheet=0,work=null;
    let catalog=[],revision=0,temporary=[],path='',section='mine',query='',offset=100;
    const images=new Set(),resources=new Set();
    const url=(blob,group=resources)=>{const u=URL.createObjectURL(blob);group.add(u);return u;};
    function revoke(group){for(const u of group)URL.revokeObjectURL(u);group.clear();}
    function reset(){
      sheet++;
      work?.abort();work=null;
      panel.querySelectorAll('video,audio').forEach(n=>{n.pause();n.removeAttribute('src');n.load();});
      revoke(resources);panel.replaceChildren();message.textContent='';
    }
    function close(){reset();dialog.close();}
    function report(error){
      if(error?.name==='AbortError')return;
      if(!dialog.open&&!status.isConnected)view.replaceChildren(status);
      const target=dialog.open?message:status;
      target.textContent=error instanceof Error&&error.name==='Error'?error.message:'Could not finish. Check storage or use once.';
      if(dialog.open)dialog.scrollTop=0;
    }
    function btn(text,fn,cls=''){
      const b=make('button',text,cls);b.type='button';
      b.onclick=async()=>{
        if(b.disabled||!active||!pairing)return;
        const start=epoch;
        b.disabled=true;
        try{await fn();}catch(e){if(epoch===start)report(e);}
        finally{b.disabled=false;}
      };
      return b;
    }
    const dismiss=btn('Close',close,'pf-quiet');
    dialog.append(box('pf-row pf-head',title,dismiss),message,panel);
    dialog.oncancel=e=>{e.preventDefault();close();};
    root.append(view,dialog);
    function show(heading,...children){
      reset();title.textContent=heading;panel.append(...children);
      if(!dialog.open)dialog.showModal();
      dialog.scrollTop=0;dismiss.focus({preventScroll:true});return sheet;
    }
    function progress(title){
      const bar=make('progress'),detail=hint('Preparing…');
      bar.setAttribute('aria-label',title);
      const token=show(title,bar,detail,btn('Cancel',close));
      work=new AbortController();
      return {token,signal:work.signal,progress:(n,total)=>{
        if(token!==sheet)return;
        bar.max=total;bar.value=n;detail.textContent=Math.floor(100*n/total)+'% complete';
      }};
    }
    function bind(id){
      if(id===pairing)return;
      ++epoch;++screen;close();db?.close();db=opening=null;active=false;pairing=id;
      temporary=[];catalog=[];revision=0;path=query='';section='mine';offset=100;revoke(images);view.replaceChildren();
    }
    async function refresh(note=''){
      if(!active||!pairing)return;
      const start=epoch,run=++screen;
      if(!opening)opening=api.open(pairing);
      const opened=await opening;
      if(start!==epoch){opened.close();return;}
      db=opened;
      const state=await db.read();
      if(start!==epoch||run!==screen||!active)return;
      catalog=state.entries;revision=state.revision;
      if(path&&!current().some(r=>r.path===path&&r.kind==='folder'))path='';
      render(note);
    }
    function visible(on){
      if(active===on)return;
      active=on;
      if(!on){++screen;close();revoke(images);view.replaceChildren();return;}
      view.replaceChildren(hint('Opening local files…'));void refresh().catch(report);
    }
    window.addEventListener('pagehide',()=>{
      const id=pairing;bind('');bind(id);
    });
    window.addEventListener('pageshow',e=>{if(e.persisted&&pairing&&!root.hidden)visible(true);});
    const current=()=>section==='session'?temporary:catalog;
    function go(next,dest='',note=''){
      section=next;path=dest;query='';offset=100;root.scrollTop=0;
      if(dialog.open)close();
      if(db)render(note);
    }
    function badge(r){
      const type=r.kind==='folder'?(r.project?'project':'folder'):r.kind;
      const tile=box('pf-icon pf-'+type);
      if(type==='folder'||type==='project')tile.append(icon('files'));
      else if(type==='image')tile.append(icon('photo'));
      else tile.textContent=name(r.path).split('.').pop().slice(0,4).toUpperCase();
      return tile;
    }
    function image(blob){
      const img=make('img');img.alt='';img.src=url(blob);return img;
    }
    function rowFor(r){
      const folder=r.kind==='folder',tile=badge(r),temporaryFile=section==='session';
      const children=folder?current().filter(x=>parent(x.path)===r.path).length:0;
      const detail=folder?children+(children===1?' item':' items'):size(r.size);
      const info=box('pf-info',make('strong',name(r.path)),make('small',[r.favorite?'★':'',detail,temporaryFile?'Until reload':'Saved',parent(r.path)!==path?parent(r.path):''].filter(Boolean).join(' · ')));
      const open=btn('',()=>folder?go(temporaryFile?'session':'mine',r.path):preview(r),'pf-open');
      open.append(tile,info);open.setAttribute('aria-label','Open '+r.path);
      const more=btn('•••',()=>manage(r),'pf-more');more.setAttribute('aria-label','Options for '+r.path);
      if((r.kind==='image'||folder)&&!temporaryFile){
        void db.thumbnail(r).then(blob=>{
          if(!blob||!tile.isConnected)return;
          const img=make('img');img.alt='';img.src=url(blob,images);tile.replaceChildren(img);
        }).catch(()=>{});
      }
      return box('pf-entry',open,more);
    }
    function render(note=''){
      ++screen;revoke(images);
      const tabs=box('pf-tabs');
      tabs.setAttribute('role','group');tabs.setAttribute('aria-label','Browse');
      for(const [key,label] of Object.entries(labels)){
        if(key==='session'&&!temporary.length)continue;
        const b=btn(label,()=>go(key));b.setAttribute('aria-pressed',String(key===section));tabs.append(b);
      }
      const search=make('input');search.type='search';search.placeholder='Search files and folders';search.setAttribute('aria-label',search.placeholder);
      search.autocomplete='off';search.spellcheck=false;search.value=query;
      const list=box('pf-list'),heading=box('pf-row'),empty=box('pf-empty');
      const browse=()=>{
        revoke(images);list.replaceChildren();heading.replaceChildren();empty.replaceChildren();
        let rows=current().filter(r=>{
          if(section==='recent'&&r.kind==='folder')return false;
          if(section==='favorite'&&!r.favorite)return false;
          if(section==='project'&&!r.project)return false;
          if(query)return (!path||r.path.startsWith(path+'/'))&&name(r.path).toLowerCase().includes(query.toLowerCase());
          return (section!=='mine'&&section!=='session')||parent(r.path)===path;
        });
        rows.sort((a,b)=>section==='recent'?(b.opened||b.created)-(a.opened||a.created):
          Number(b.kind==='folder')-Number(a.kind==='folder')||a.path.localeCompare(b.path,undefined,{numeric:true}));
        if(path)heading.append(btn('‹ '+(name(parent(path))||labels[section]),()=>go(section,parent(path)),'pf-quiet'));
        else heading.append(make('h2',query?'Results':labels[section]));
        if(section==='project')heading.append(btn('New project',()=>folder(true),'pf-quiet'));
        else heading.append(make('small',rows.length===1?'1 item':rows.length+' items'));
        if(path)heading.append(make('h2',name(path),'pf-path'));
        list.append(...rows.slice(0,offset).map(rowFor));
        if(rows.length>offset)list.append(btn('Show more',()=>{offset+=100;browse();}));
        if(!rows.length){
          const copy=query?['No matches','Try another name.']:path?['Empty folder','Add a file or create a folder here.']:
            ({mine:['Bring your files here','Open a photo, document, song or video. Choose what to keep on this phone.'],
              recent:['No recent files','Saved files you add or open will appear here.'],favorite:['No favorites yet','Open the ••• menu on a saved item to mark a favorite.'],
              project:['Start a project','Group files for a project in a dedicated folder.'],session:['Session empty','Select files to use once.']})[section];
          empty.append(icon('files'),make('h2',copy[0]),hint(copy[1]));
          if(!query&&['mine','session'].includes(section))empty.append(btn('Choose files',pick,'pf-primary'));
        }
      };
      search.oninput=()=>{query=search.value.trim();offset=100;browse();};
      const head=box('pf-row',make('h1','Files'),musicLink('Music · .vp3'),btn('Export',()=>exportFolder(path),'pf-quiet'));
      head.lastChild.disabled=!db.available||!catalog.length||section==='session';
      status.textContent=note;
      view.replaceChildren(head,search,tabs,status);
      if(!db.available)view.append(hint(unavailable));
      if(section==='session')view.append(hint('Temporary · Reselect after closing or reloading this page.'));
      else if(temporary.length)view.append(btn(count(temporary.filter(x=>x.file).length)+' in Use once ›',()=>go('session'),'pf-quiet'));
      view.append(heading,list,empty);
      if(section!=='session')view.append(btn('On this phone · '+size(measure(catalog))+'  ›',storage,'pf-quiet pf-foot'));
      browse();
      const selected=tabs.querySelector('[aria-pressed=true]');
      if(selected)tabs.scrollLeft=Math.max(0,selected.offsetLeft-tabs.offsetLeft-10);
    }
    async function mutate(cmd,note){
      const start=epoch;
      try{await db.change(revision,cmd);}
      catch(e){
        if(start!==epoch)return;
        if(e.message.includes('another tab')){close();await refresh(e.message);return;}
        throw e;
      }
      if(start!==epoch)return;
      close();await refresh(note);
    }
    const dest=()=>section==='mine'?path:'';
    function folder(project=false){
      if(!db?.available){show('Folders',hint(unavailable));return;}
      const input=make('input');input.maxLength=180;input.placeholder=project?'Project name':'Folder name';
      input.setAttribute('aria-label',input.placeholder);
      const target=project?'':dest();
      show(project?'New project':'New folder',hint('In '+(target||'My Files')),input,btn('Create',async()=>{
        const start=epoch;
        await mutate({type:'create',name:input.value,dest:target,project});
        if(start===epoch&&catalog.some(r=>r.path===join(target,input.value.normalize('NFC').trim())))go(project?'project':'mine',target,'Created.');
      },'pf-primary'));
      input.focus();
    }
    function manage(r){
      const temp=section==='session',group=current().filter(x=>childOf(x,r.path));
      show(name(r.path),hint((temp?'Use once':'Saved on this phone')+' · '+size(measure(group))));
      if(!temp&&(r.kind==='folder'||!musicName(r.path))){
        panel.append(btn(r.favorite?'Remove favorite':'Add to favorites',()=>mutate({type:'favorite',id:r.id},r.favorite?'Favorite removed.':'Added to Favorites.')),
          btn('Rename or move',()=>{
            const input=make('input');input.value=name(r.path);input.maxLength=180;input.setAttribute('aria-label','Name');
            const select=make('select');select.setAttribute('aria-label','Destination');
            select.add(new Option('My Files',''));
            for(const f of catalog.filter(x=>x.kind==='folder'&&!childOf(x,r.path)))select.add(new Option(f.path,f.path));
            select.value=parent(r.path);
            show('Rename or move',input,select,btn('Save changes',()=>mutate({type:'move',id:r.id,name:input.value,dest:select.value},'Updated.'),'pf-primary'));
          }));
        if(r.kind==='folder'){
          panel.append(btn('Export folder',()=>exportFolder(r.path)));
          if(r.cover)panel.append(btn('Remove cover',()=>mutate({type:'cover',id:r.id},'Cover removed.')));
        }
      }
      const remove=temp?'Forget':'Delete copy';
      panel.append(btn(remove,()=>{
        show(remove+'?',hint('Remove '+name(r.path)+(group.length>1?' and everything inside':'')+' from VP3 Files. The original stays untouched.'),
          btn('Confirm removal',()=>{
            if(!temp)return mutate({type:'delete',id:r.id},'Removed from VP3 Files.');
            temporary=temporary.filter(x=>!childOf(x,r.path));go(temporary.length?'session':'mine',temporary.length?path:'','Forgotten.');
          },'pf-danger'));
      },'pf-danger'));
    }

    function pick(){
      const token=show('Add files',hint('Choose up to 500 files · 256 MB each. Nothing is uploaded to VP3.'));
      const source=(label,kind)=>{
        const input=make('input');input.type='file';input.multiple=true;input.hidden=true;
        input.dataset.source=kind;input.setAttribute('aria-label',label);
        if(kind==='photos')input.accept='image/*,video/*';
        if(kind==='folder')input.webkitdirectory=true;
        input.onchange=async()=>{
          if(sheet!==token||!input.files.length)return;
          const files=Array.from(input.files);input.value='';
          if(files.length>500){
            if(files.some(file=>musicName(file.name)))show('Private music',musicNotice(),hint('Choose up to 500 other files at a time.'),btn('Choose other files',pick));
            else message.textContent='Select no more than 500 files at a time.';
            return;
          }
          const step=progress('Checking files');
          try{
            const items=[];
            for(const file of files){
              if(sheet!==step.token)return;
              items.push(await api.inspect(file));step.progress(items.length,files.length);
            }
            if(sheet===step.token)review(items);
          }catch(e){if(sheet===step.token)report(e);}
        };
        panel.append(btn(label,()=>input.click()),input);
      };
      source('Photo Library','photos');source('Browse files','files');
      if('webkitdirectory' in make('input'))source('Choose folder','folder');
      panel.append(musicLink('Open .vp3 or USB album in Music'));
      panel.append(hint('If folders aren’t available, select multiple files in Browse files. Select again to refresh a folder.'),hint(locations));
      if(!db?.available)panel.append(hint(unavailable));
    }
    function review(selection,note=''){
      const items=selection.filter(item=>!item.music);
      if(!items.length){
        show('Private music',musicNotice(),btn('Choose other files',pick));
        return;
      }
      const summary=make('strong'),target=dest();
      const chosen=()=>items.filter(i=>i.chosen);
      const token=show('Review selection');
      if(items.length!==selection.length)panel.append(musicNotice());
      panel.append(summary,hint('Use once ends on reload. Keep makes an independent local copy in '+(target||'My Files')+'.'));
      message.textContent=note;
      const once=btn('Use once',()=>{
        const refs=chosen().map(r=>({...r,id:crypto.randomUUID(),temporary:true}));
        temporary.push(...api.allocate(temporary,refs,''));go('session','',count(refs.length)+' available until reload.');
      });
      const keep=btn('Keep on this phone',()=>saveItems(chosen(),target,selection),'pf-primary');
      const update=()=>{
        const list=chosen();summary.textContent=count(list.length)+' selected · '+size(measure(list));
        once.disabled=!list.length;keep.disabled=!list.length||!db?.available;
      };
      panel.append(box('pf-actions',once,keep));
      if(!db?.available)panel.append(hint(unavailable));
      let shown=0;
      for(const r of items){
        const check=make('input');check.type='checkbox';check.checked=r.chosen;check.disabled=!!r.error;
        check.onchange=()=>{r.chosen=check.checked;update();};
        const label=make('label',null,'pf-check');
        label.append(check);
        if(!r.error&&r.kind==='image'&&r.size<10*1024*1024&&shown++<8){
          const preview=image(r.file.slice(0,r.size,r.type));preview.loading='lazy';label.append(preview);
        }
        label.append(box('pf-info',make('strong',r.path),make('small',r.error||size(r.size)+' · '+r.type)));
        panel.append(label);
      }
      update();
      if(sheet===token&&items.length>6)panel.append(btn('Review choices',()=>{dialog.scrollTop=0;}));
    }
    async function saveItems(items,target,selection=null){
      const step=progress('Saving on this phone');
      try{
        const result=await db.importFiles(revision,items,target,step);
        if(step.token!==sheet)return;
        const n=result.added.filter(r=>r.kind!=='folder').length;
        if(!selection&&n)temporary=temporary.filter(t=>!items.includes(t));
        close();section='mine';query='';path=target;offset=100;
        await refresh(count(n)+' saved · '+result.duplicates.length+' duplicates skipped · '+result.renamed+' renamed.');
      }catch(e){
        if(step.token!==sheet)return;
        const note=e.name==='Error'?e.message:'Cannot save. Try use once and export a copy.';
        if(selection){
          if(note.includes('another tab'))await refresh();
          if(step.token===sheet)review(selection,note);
        }
        else show('Could not save',hint(note),btn('Back to file',()=>preview(items[0])));
      }
    }
    function exportsFor(blob,filename){
      const download=make('a','Export a copy','pf-download');
      download.download=filename;download.href=url(blob);
      const actions=box('pf-actions',download);
      try{
        const data={files:[new File([blob],filename,{type:blob.type})]};
        if(navigator.share&&navigator.canShare?.(data))actions.append(btn('Share a copy',async()=>{
          try{await navigator.share(data);}
          catch(e){if(e.name!=='AbortError')message.textContent='Sharing unavailable. Use Export a copy.';}
        }));
      }catch{}
      return box('pf-export',actions,hint(locations));
    }
    async function exportFolder(target){
      const list=catalog.filter(r=>!target||childOf(r,target));
      if(list.some(r=>r.kind!=='folder'&&musicName(r.path))){
        show('Private music',hint('This folder contains a private Music item. Export other files individually.'),musicNotice());
        return;
      }
      const step=progress('Preparing ZIP');
      try{
        const zip=await api.archive(list,db.fileFor,step.signal,step.progress);
        if(step.token===sheet)show('Export saved files',hint(size(zip.size)+' ZIP · Saved copies only.'));
        else return;
        panel.append(exportsFor(zip,(name(target)||'VP3 Files')+'.zip'));
      }catch(e){if(step.token===sheet)show('Export unavailable',hint(e.message));}
    }
    async function preview(r){
      if(musicName(r.path)){show('Private music',musicNotice());return;}
      const token=show(name(r.path),hint((r.temporary?'Use once · Until reload':'Saved on this phone')+' · '+size(r.size)));
      const file=r.temporary?r.file.slice(0,r.size,r.type):await db.fileFor(r);
      if(sheet!==token)return;
      if(r.kind==='image'){
        const img=image(file);img.alt=name(r.path);img.className='pf-art';
        img.onerror=()=>{if(sheet===token)message.textContent='Preview unavailable. Export to open this file.';};
        panel.append(img);
        if(r.type!=='image/gif'&&r.size<=40*1024*1024){
          if(design)panel.append(btn('Edit in Studio',()=>{close();design(file,name(r.path));},'pf-primary'));
          panel.append(btn('Use as wallpaper',()=>{close();wallpaper(file);}));
        }
      }else if(r.kind==='video'||r.kind==='audio'){
        const player=make(r.kind);player.controls=true;player.playsInline=true;player.preload='metadata';
        player.src=url(file);
        player.onerror=()=>{if(sheet===token)message.textContent='Playback unavailable. Export to another player.';};
        panel.append(player);
      }else if(r.kind==='text'){
        const text=await file.slice(0,65536).text();
        if(sheet!==token)return;
        panel.append(make('pre',text));if(file.size>65536)panel.append(hint('Showing the first 64 KB.'));
      }else if(r.kind==='pdf'){
        const open=make('a','Open PDF','pf-download');open.href=url(file);open.target='_blank';open.rel='noopener noreferrer';
        panel.append(open);
      }else panel.append(hint('Export to open with another app.'));
      panel.append(exportsFor(file,name(r.path)));
      if(r.temporary&&db.available)panel.append(btn('Keep on this phone',()=>saveItems([r],''),'pf-primary'));
      if(!r.temporary){
        panel.append(btn('File options',()=>manage(r)));
        const start=epoch;
        try{
          await db.change(revision,{type:'recent',id:r.id});
          if(start===epoch&&active)await refresh();
        }catch{if(start===epoch&&active)await refresh('Refresh Files to see recent changes.');}
      }
    }
    // Only this explicit confirmation path releases a size. Never send individual metadata.
    async function sharing(container,token,total){
      const action=async(record,bytes)=>{
        const payload={device_id:pairing,operation:'files_report',bytes,confirmed:true,expected_revision:record.revision};
        try{
          await request('dashboard_home',payload);
          if(token===sheet)await storage(bytes===null?'Snapshot removed.':'Snapshot shared.');
        }catch{
          if(token===sheet)await storage('Could not confirm the change. Check the snapshot below.');
        }
      };
      try{
        const {files_report:record}=await request('dashboard_home',{device_id:pairing});
        if(sheet!==token||!record)return;
        const description=record.bytes==null?'Private · No Files total shared.':'Shared '+record.bytes.toLocaleString()+' bytes · '+new Date(record.at*1000).toLocaleString();
        container.append(hint(description));
        if(db.available)container.append(btn('Share Files total',()=>{
          container.replaceChildren(hint('Send '+total.toLocaleString()+' bytes to the main account owner for Connected phones → Overview? Only this snapshot is sent. Names, contents and future changes stay private.'),
            btn('Confirm sharing',()=>action(record,total),'pf-primary'),btn('Cancel',()=>storage()));
        }));
        if(record.bytes!=null)container.append(btn('Remove shared total',()=>action(record,null)));
      }catch{if(token===sheet)container.append(hint('Connect to check or remove a previously shared total.'));}
    }
    async function storage(note=''){
      const token=show('Storage'),total=measure(catalog),details=await api.capacity();
      if(token!==sheet||!db)return;
      message.textContent=typeof note==='string'?note:'';
      const remaining=details.free==null?'Space estimate unavailable':size(details.free)+' estimated available for this site';
      const usage=box('pf-usage',make('strong',size(total)),hint(count(catalog.filter(r=>r.kind!=='folder').length)+' in VP3 Files · '+size(measure(temporary))+' temporary'),hint(remaining));
      panel.append(usage);
      if(details.free!=null&&details.free<64*1024*1024)panel.append(hint('Low space. Export copies and clear previews before importing.'));
      if(!db.available)panel.append(hint(unavailable));
      else{
        const state=details.persistent==null?'Persistence unknown':details.persistent?'Persistent storage granted':'Best-effort storage';
        panel.append(hint(state+'. Clearing site data removes saved copies. Export important files first.'));
        if(!details.persistent&&typeof navigator.storage?.persist==='function')panel.append(btn('Request persistent storage',async()=>{
          let ok=false;
          try{ok=await navigator.storage.persist();}catch{}
          if(sheet===token)await storage(ok?'Persistence granted.':'Persistence unavailable. Export important copies.');
        }));
      }
      const shared=box('pf-shared',make('h3','Account owner'));
      panel.append(shared);void sharing(shared,token,total);
      panel.append(make('h3','Manage VP3 Files'));
      if(temporary.length)panel.append(btn('Forget temporary files',()=>{temporary=[];go('mine','','Temporary files forgotten.');}));
      if(db.available){
        if(catalog.length)panel.append(btn('Export all saved files',()=>exportFolder('')));
        panel.append(btn('Clear previews',async()=>{
          await db.clearPreviews();if(sheet===token){render();await storage('Previews cleared. Saved copies are intact.');}
        }));
        if(catalog.length)panel.append(btn('Delete saved copies',()=>{
          show('Clear VP3 Files?',hint('Delete all Files copies and folders for this pairing. Originals, Home wallpaper and shared snapshots are unchanged.'),
            btn('Confirm deletion',async()=>{
              const start=epoch;
              await mutate({type:'clear'},'Saved copies deleted.');
              if(epoch===start&&!catalog.length)go('mine','','Saved copies deleted.');
            },'pf-danger'));
        },'pf-danger'));
      }
    }
    async function folders(){
      const start=epoch;
      if(!opening)opening=api.open(pairing);
      const target=await opening;
      if(start!==epoch)return [];
      db=target;
      const state=await db.read();
      return state.entries.filter(r=>r.kind==='folder').map(r=>({name:r.path,apply:bytes=>{
        if(start!==epoch)throw Error('This pairing changed.');
        return target.change(state.revision,{type:'cover',id:r.id,bytes});
      }}));
    }
    return {bind,visible,pick,folders,folder:()=>folder(false),storage};
  };
})();
