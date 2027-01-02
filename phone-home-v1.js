(() => {
  'use strict';

  // Shared artwork for the launcher and dock. Paths use a 24 x 24 view box.
  const paths = {
    home: 'M3 10 12 3l9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1Z',
    chat: 'M21 11.5c0 4.7-4 8.5-9 8.5a10 10 0 0 1-4.4-1L3 21l1.5-5C3.5 14.7 3 13.2 3 11.5 3 6.8 7 3 12 3s9 3.8 9 8.5ZM8 10h8m-8 4h5',
    agent: 'M2 13 6 4h12l4 9v6a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1Zm0 0h6l2 3h4l2-3h6M9 9h6',
    requests: 'M8 5H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3M9 3h6v4H9ZM8 14l3 3 5-6',
    lists: 'M4 5h.1M4 12h.1M4 19h.1M9 5h11M9 12h11M9 19h11',
    transcriptions: 'M2 11v2m4-6v10m4-14v18m4-15v12m4-9v6m4-4v2',
    location: 'M20 10c0 5.5-8 12-8 12S4 15.5 4 10a8 8 0 1 1 16 0Zm-5 0a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
    studio: 'M12 3a9 9 0 1 0 0 18c2 0 2.5-1.4 1.5-3a2 2 0 0 1 2-3H18c5 0 4-12-6-12ZM7 12h.1M9 8h.1M14 7h.1M17 10h.1',
    save: 'M4 3h12l4 4v14H4ZM8 3v6h8V3M8 21v-7h8v7',
    export: 'M12 15V3m-5 5 5-5 5 5M4 13v7h16v-7',
    files: 'M3 6a2 2 0 0 1 2-2h5l2 3h7a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2ZM3 10h18',
    add: 'M12 5v14M5 12h14',
    storage: 'M3 13 6 4h12l3 9v6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1ZM3 13h18M7 16.5h.1m3 0h.1',
    editor: 'm14 6 4 4M4 16l13-13a1.5 1.5 0 0 1 2 0l2 2a1.5 1.5 0 0 1 0 2L8 20l-5 1ZM13 21h8',
    fitness: 'M2 10v4 M5 6v12 M8 8v8 M8 12h8 M16 8v8 M19 6v12 M22 10v4 M2 12h3 M19 12h3',
    fourbag: 'M7 3h10l4 17H3L7 3Z M10 8a2 1.7 0 1 0 4 0 2 1.7 0 1 0-4 0 M9 14l4-1 1 4-4 1z',
    meal: 'M1.5 3v5a2.25 2.25 0 0 0 4.5 0V3 M3.75 3v18 M22.5 21V3c-2 1-3 6-3 10h3 M17 12a4.7 4.7 0 1 1-9.4 0 4.7 4.7 0 0 1 9.4 0 M12.3 12h.1',
    camera: 'M4 7h3l2-3h6l2 3h3a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2ZM16 13a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z',
    settings: 'M9.5 2h5l.6 2.5 2 .95 2.4-.55 2.3 4-1.8 1.8v2.6l1.8 1.8-2.3 4-2.4-.55-2 .95-.6 2.5h-5l-.6-2.5-2-.95-2.4.55-2.3-4L4 13.3v-2.6L2.2 8.9l2.3-4 2.4.55 2-.95ZM16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z',
    refresh: 'M4 10a8 8 0 0 1 14-3l2 3m0-6v6h-6M20 14A8 8 0 0 1 6 17l-2-3m0 6v-6h6',
    top: 'M5 5h14M6 14l6-6 6 6m-6-6v13',
    photo: 'M3 4h18v16H3ZM3 17l5-5 4 4 3-3 6 6M17 9a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z',
    health: 'M3 12h4l3-8 4 16 3-8h4',
    bell: 'M4 17h16l-2-4V9a6 6 0 1 0-12 0v4ZM10 21h4M12 2v1',
    info: 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0ZM12 11v6m0-10v.2',
  };
  function icon(name) {
    const ns='http://www.w3.org/2000/svg';
    const svg=document.createElementNS(ns,'svg'), path=document.createElementNS(ns,'path');
    svg.setAttribute('viewBox','0 0 24 24');
    svg.setAttribute('aria-hidden','true');
    svg.classList.add('phone-glyph');
    path.setAttribute('d',paths[name]);
    svg.append(path);
    return svg;
  }

  window.VP3PhoneHomeV1 = ({chat,open,openCamera,meals,refreshInbox,request,openApp}) => {
    const get=id=>document.getElementById('phone-'+id);
    const grid=get('home-grid'),tabs=get('tabs'),root=get('location');
    if(!grid||!tabs)return null;
    const dock=get('app-dock'),nav=dock.querySelector('nav');
    const dialog=get('app-settings'),options=get('settings-options'),status=get('settings-status');
    const arrange=get('arrange'),hint=get('home-instructions');
    const names={home:'Home',camera:'Camera',meal:'Meal Photo',fitness:'VP3 Fitness',fourbag:'Fourbag',settings:'Settings',connection:'Phone',info:'Help'};
    const buttons=new Map(), tiles=new Map();
    for(const tab of tabs.querySelectorAll('[role="tab"]')){
      const key=tab.id.slice('phone-tab-'.length);
      names[key]=tab.firstChild.textContent.trim();
      buttons.set(key,tab);
    }
    const defaultOrder=[...buttons.keys()].filter(key=>key!=='home').concat('camera','settings');
    defaultOrder.splice(defaultOrder.indexOf('requests')+1,0,'meal','fitness','fourbag');
    let mealAvailable=false;
    let storageKey='', order=defaultOrder.slice(), preferences={}, editing=false, picked=null, drag=null;
    const themes=['Lagoon','Sunset','Midnight'];
    const toggles={
      chat:'Larger messages',agent:'Compact Inbox cards',requests:'Larger request text',
      lists:'Larger list items',transcriptions:'Larger transcript titles',location:'Taller map',
      editor:'Larger media previews',camera:'Show framing grid in preview',info:'Larger help text'
    };

    function save() {
      savedOrder=order.slice();
      try {
        localStorage.setItem(storageKey,JSON.stringify({order,preferences}));
        status.textContent='';
      } catch {
        status.textContent='Storage is unavailable. Changes last until you close this page.';
        hint.textContent=status.textContent;
        hint.hidden=false;
      }
    }
    function apply() {
      root.dataset.wallpaper=themes.includes(preferences.theme)?preferences.theme:themes[0];
      for(const key of Object.keys(toggles))root.classList.toggle('phone-pref-'+key,preferences[key]===true);
      grid.classList.toggle('large-icons',preferences.large===true);
    }
    function button(label,handler){
      const el=document.createElement('button');
      el.type='button';
      el.textContent=label;
      el.addEventListener('click',handler);
      return el;
    }
    function orderApps(){
      for(const key of order)grid.append(tiles.get(key));
    }
    function syncActions(){
      for(const item of nav.querySelectorAll('[data-source]')){
        const source=get(item.dataset.source);
        item.disabled=source.disabled||source.hidden;
      }
    }
    function sync(){
      syncActions();
      for(const [key,tile] of tiles){
        const source=buttons.get(key);
        if(key==='meal')tile.hidden=!mealAvailable;
        else if(key==='fitness'||key==='fourbag')tile.hidden=!mealAvailable||!meals.visible(key);
        else tile.hidden=source?.hidden||false;
        tile.disabled=key==='camera'&&get('app-camera').disabled&&!editing;
        const badge=source?.querySelector('.phone-agent-unread');
        const count=tile.querySelector('.phone-tile-count');
        count.hidden=!badge||badge.hidden;
        count.textContent=badge?.textContent||'';
        tile.setAttribute('aria-label',names[key]+(count.hidden?'':', '+count.textContent+' new'));
        if(tile.hidden&&picked===tile)select(null);
      }
      if(dialog.open&&dialog.dataset.app==='editor'&&buttons.get('editor').hidden)dialog.close();
    }
    for(const key of defaultOrder){
      const tile=button('',()=>{
        if(!storageKey||tile.hidden||tile.disabled)return;
        if(editing){
          if(!picked||picked===tile)select(picked?null:tile);
          else swap(picked,tile);
          return;
        }
        if(key==='camera')openCamera();
        else if(key==='meal')void meals.openHome();
        else if(key==='fitness'||key==='fourbag')meals.launch(key);
        else if(key==='settings')settings('home');
        else buttons.get(key).click();
      });
      tile.dataset.app=key;
      const art=document.createElement('span'),count=document.createElement('span'),label=document.createElement('span');
      art.className='phone-tile-art';
      count.className='phone-tile-count';
      count.hidden=true;
      label.textContent=key==='transcriptions'?'Transcripts':names[key];
      art.append(icon(key),count);
      tile.append(art,label);
      tiles.set(key,tile);
    }
    meals?.onApps(sync);
    let lastApps='',savedOrder=[];
    function renderApps(apps){
      const sig=JSON.stringify(apps);
      if(sig===lastApps)return;
      lastApps=sig;
      for(const [key,tile] of tiles)if(key.startsWith('canvas-')){tile.remove();tiles.delete(key);delete names[key];}
      for(const app of apps){
        const key='canvas-'+app.item_ref;names[key]=app.title;
        const tile=button('',()=>{
          if(editing){if(picked&&picked!==tile)swap(picked,tile);else select(picked?null:tile);return;}
          if(storageKey&&tiles.get(key)===tile)void openApp(app.item_ref);
        });
        tile.dataset.app=key;
        const art=document.createElement('span'),count=document.createElement('span'),label=document.createElement('span');
        art.className='phone-tile-art';count.className='phone-tile-count';count.hidden=true;
        label.textContent=names[key];art.append(icon('editor'),count);tile.append(art,label);tiles.set(key,tile);
      }
      order=[...new Set([...savedOrder,...order,...tiles.keys()])].filter(k=>tiles.has(k));
      orderApps();sync();
    }
    const local=window.VP3PhoneLocalHomeV1?.({get,request,openApp,refreshInbox,renderApps});
    const wallpaper=file=>local?.editPhoto(file);
    const studio=window.VP3PhoneStudioV1?.({get,icon,wallpaper,tiles,names,
      rotate:blob=>local?.rotate(blob),folders:()=>files.folders()});
    const files=window.VP3PhoneFilesV1?.({get,request,icon,wallpaper,design:studio&&((file,name)=>{
      buttons.get('studio').click();
      if(root.dataset.tab==='studio')studio.fromFile(file,name);
    })});
    const observer=new MutationObserver(sync);
    observer.observe(tabs,{subtree:true,attributes:true,attributeFilter:['hidden'],childList:true,characterData:true});
    for(const key of ['app-camera','media-photo','media-record','media-choose']){
      observer.observe(get(key),{attributes:true,attributeFilter:['disabled','hidden']});
    }
    function select(tile){
      picked=tile;
      for(const item of tiles.values()){
        if(editing)item.setAttribute('aria-pressed',String(item===tile));
        else item.removeAttribute('aria-pressed');
      }
      hint.hidden=!editing;
      hint.textContent=tile?'Tap another app to swap with '+names[tile.dataset.app]+'.':'Drag an app or tap two icons to swap them.';
    }
    function edit(value){
      editing=value;
      arrange.textContent=value?'Done':'Edit';
      arrange.setAttribute('aria-pressed',String(value));
      grid.classList.toggle('editing',value);
      select(null);
      sync();
    }
    arrange.addEventListener('click',()=>edit(!editing));
    function swap(a,b){
      if(a===b||a.hidden||b.hidden)return;
      const first=order.indexOf(a.dataset.app),second=order.indexOf(b.dataset.app);
      [order[first],order[second]]=[order[second],order[first]];
      orderApps();
      select(null);
      a.focus({preventScroll:true});
      if(editing)hint.textContent=names[a.dataset.app]+' and '+names[b.dataset.app]+' swapped.';
      save();
    }
    function tileAt(x,y){
      const tile=document.elementFromPoint(x,y)?.closest('[data-app]');
      return tile&&grid.contains(tile)&&!tile.disabled?tile:null;
    }
    function cancelDrag(){
      if(!drag)return;
      drag.tile.classList.remove('moving');
      drag.tile.style.removeProperty('transform');
      drag.over?.classList.remove('drop-target');
      drag=null;
    }
    grid.addEventListener('pointerdown',e=>{
      const tile=e.target.closest('[data-app]');
      if(!tile||tile.disabled||!e.isPrimary||e.button!==0||drag)return;
      drag={tile,id:e.pointerId,x:e.clientX,y:e.clientY};
      tile.setPointerCapture(e.pointerId);
    });
    grid.addEventListener('pointermove',e=>{
      if(!drag||drag.id!==e.pointerId)return;
      const dx=e.clientX-drag.x,dy=e.clientY-drag.y;
      if(!drag.moved&&Math.hypot(dx,dy)<9)return;
      drag.moved=true;
      drag.tile.classList.add('moving');
      drag.tile.style.transform='translate('+dx+'px,'+dy+'px)';
      drag.over?.classList.remove('drop-target');
      drag.over=tileAt(e.clientX,e.clientY);
      drag.over?.classList.add('drop-target');
    });
    grid.addEventListener('pointerup',e=>{
      if(!drag||drag.id!==e.pointerId)return;
      const {tile,moved}=drag,over=tileAt(e.clientX,e.clientY);
      cancelDrag();
      if(!moved)return;
      // A pointer release can synthesize a click on the dragged app.
      const suppress=event=>{event.preventDefault();event.stopPropagation();};
      grid.addEventListener('click',suppress,{once:true,capture:true});
      setTimeout(()=>grid.removeEventListener('click',suppress,true),0);
      if(over)swap(tile,over);
    });
    for(const type of ['pointercancel','lostpointercapture'])grid.addEventListener(type,e=>{if(e.pointerId===drag?.id)cancelDrag();});
    grid.addEventListener('keydown',event=>{
      if(!editing||!['ArrowLeft','ArrowRight','ArrowUp','ArrowDown'].includes(event.key))return;
      const visible=order.map(k=>tiles.get(k)).filter(t=>!t.hidden),i=visible.indexOf(event.target);
      if(i<0)return;
      const cols=getComputedStyle(grid).gridTemplateColumns.split(' ').length;
      const offset={ArrowLeft:-1,ArrowRight:1,ArrowUp:-cols,ArrowDown:cols}[event.key];
      event.preventDefault();if(visible[i+offset])swap(event.target,visible[i+offset]);
    });
    grid.addEventListener('contextmenu',e=>e.preventDefault());
    grid.addEventListener('keydown',e=>{if(e.key==='Escape'){cancelDrag();edit(false);arrange.focus();}});

    function option(key,text){
      const label=document.createElement('label'),input=document.createElement('input');
      input.type='checkbox';
      input.checked=preferences[key]===true;
      input.addEventListener('change',()=>{
        preferences[key]=input.checked;
        apply();
        save();
        if(key==='location')window.dispatchEvent(new Event('resize'));
      });
      label.append(text,input);
      options.append(label);
    }
    function settings(key){
      if(!storageKey||dialog.open)return;
      dialog.dataset.app=key;
      get('app-settings-title').textContent=names[key]+' settings';
      options.replaceChildren();
      status.textContent='';
      if(key==='home'){
        option('chatFirst','Open Chat on launch');
        option('large','Larger app icons');
        const label=document.createElement('label'),select=document.createElement('select');
        label.append('Wallpaper',select);
        for(const theme of themes)select.add(new Option(theme,theme));
        select.value=root.dataset.wallpaper;
        select.addEventListener('change',()=>{preferences.theme=select.value;apply();save();void local?.remove();});
        options.append(label,button('Reset icon order',()=>{
          order=[...tiles.keys()];
          orderApps();edit(false);save();
          if(!status.textContent)status.textContent='Default order restored.';
        }));
        local?.settings();
      }else if(toggles[key])option(key,toggles[key]);
      if(key!=='camera'){
        const go=(text,view)=>button(text,()=>{dialog.close();void open(view);});
        if(['chat','requests','agent'].includes(key))options.append(go('Notifications','notifications'));
        options.append(go('Phone settings','connection'));
      }
      dialog.showModal();
    }
    for(const key of ['chat','camera']){
      const control=get(key+'-settings');
      control.hidden=false;
      control.append(icon('settings'));
      control.addEventListener('click',()=>settings(key));
    }
    get('camera').addEventListener('close',()=>{
      if(dialog.open&&dialog.dataset.app==='camera')dialog.close();
    });

    function action(glyph,label,handler,accessible=label){
      const item=button(label,handler);
      item.prepend(icon(glyph));
      item.setAttribute('aria-label',accessible);
      nav.append(item);
      return item;
    }
    function jump(id){
      const target=get(id);
      if(target.hidden)return;
      if(target instanceof HTMLDetailsElement)target.open=true;
      target.scrollIntoView({block:'start'});
      target.querySelector('summary')?.focus({preventScroll:true});
    }
    function show(view){
      local?.show(view);
      files?.visible(view==='files');
      studio?.visible(view);
      cancelDrag();
      edit(false);
      if(dialog.open&&dialog.dataset.app!=='camera')dialog.close();
      get('current-app').textContent=storageKey&&view!=='home'?names[view]:'Phone';
      dock.hidden=!storageKey||view==='chat'||!root.dataset.tab;
      nav.replaceChildren();
      if(dock.hidden)return;
      nav.setAttribute('aria-label',names[view]+' actions');
      const top=()=>{(view==='location'?get('location-page'):get(view)).scrollTop=0;};
      if(view==='home'){
        get('home-date').textContent=new Intl.DateTimeFormat(undefined,{weekday:'long',month:'long',day:'numeric'}).format(new Date());
        action('chat','Chat',chat.openChat);
        action('camera','Camera',openCamera).dataset.source='app-camera';
        const meal=action('meal',names.meal,()=>void meals?.openHome());
        meal.dataset.phoneMeal='';
        meal.hidden=!mealAvailable;
        action('location','Location',chat.openLocation);
      }else if(view==='connection'){
        action('home','Home',chat.openHome);
        action('health','Health',()=>open('health'));
        action('bell','Alerts',()=>open('notifications'));
        action('info','Help',chat.openInfo);
      }else{
        action('home','Home',chat.openHome);
        switch(view){
          case 'agent':
            action('top','Top',top);
            action('refresh','Refresh',refreshInbox,'Refresh Inbox');
            break;
          case 'requests':
            action('requests','Requests',()=>get('information').hidden?top():jump('information'),'Review requests');
            action('lists','Lists',chat.openLists);
            break;
          case 'lists':
            action('refresh','Refresh',chat.openLists,'Refresh Lists');
            action('requests','Requests',chat.openRequests);
            break;
          case 'transcriptions':
            action('top','Top',top);
            action('refresh','Refresh',()=>get('transcriptions').querySelector('[data-refresh]').click(),'Reload transcripts');
            break;
          case 'location':
            action('location','Map',top);
            action('requests','Check-ins',()=>jump('location-controls'));
            break;
          case 'studio':
            action('files','Designs',()=>studio?.gallery(),'My designs');
            action('save','Save',()=>studio?.save(),'Save design');
            action('export','Export',()=>studio?.exportDesign(),'Export design');
            studio?.dock();
            return;
          case 'files':
            action('add','Add',()=>files?.pick(),'Add files');
            action('files','Folder',()=>files?.folder(),'New folder');
            action('storage','Storage',()=>files?.storage());
            return;
          case 'editor':
            for(const [id,glyph,label] of [['photo','camera','Photo'],['record','transcriptions','Video'],['choose','photo','Library']]){
              const source=get('media-'+id);
              action(glyph,label,()=>source.click(),'Editor '+label.toLowerCase()).dataset.source='media-'+id;
            }
            break;
          case 'info':
            action('info','Install',()=>jump('install-panel'));
            action('bell','Alerts',()=>open('notifications'));
            break;
        }
      }
      syncActions();
      const key=view==='connection'?'home':view;
      action('settings','Settings',()=>settings(key),names[key]+' settings').setAttribute('aria-haspopup','dialog');
    }
    function bind(id,personal=false){
      const available=!!id&&personal&&typeof meals?.openHome==='function';
      if(mealAvailable!==available){
        mealAvailable=available;
        const shortcut=nav.querySelector('[data-phone-meal]');
        if(shortcut)shortcut.hidden=!available;
        sync();
      }
      // Pairing IDs survive a new GPS session. Never save content, grants or user details.
      const next=id?'vp3:home:v1:'+location.pathname+':'+id:'';
      if(next===storageKey)return;
      cancelDrag();
      if(dialog.open)dialog.close();
      storageKey=next;
      let saved;
      try{if(next)saved=JSON.parse(localStorage.getItem(next));}catch{}
      local?.bind(id||'');
      files?.bind(id||'');
      studio?.bind(id||'');
      savedOrder=Array.isArray(saved?.order)?saved.order:[];
      const known=savedOrder.filter(key=>tiles.has(key));
      order=[...new Set([...known,...defaultOrder])];
      preferences={};
      for(const key of ['chatFirst','large',...Object.keys(toggles)])preferences[key]=saved?.preferences?.[key]===true;
      if(themes.includes(saved?.preferences?.theme))preferences.theme=saved.preferences.theme;
      status.textContent='';
      orderApps();apply();edit(false);
    }
    return {bind,show,refreshApps:()=>local?.refresh?.(),launchChat:()=>preferences.chatFirst===true};
  };
})();
