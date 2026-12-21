(() => {
  'use strict';
  // A specialist supplies trusted destinations and renderers. Personal settings
  // can only arrange existing panels. Commands and rendered text stay local.
  const el=(tag,cls,copy)=>{
    const n=document.createElement(tag);
    if(cls)n.className='vsa-'+cls;
    if(copy!==undefined)n.textContent=copy;
    return n;
  };
  const control=(label,run,cls='button')=>{
    const b=el('button',cls,label);b.type='button';
    b.addEventListener('click',event=>{if(event.isTrusted)run(event);});
    return b;
  };
  const glyphs={
    home:'M3 10 12 3l9 7v11h-6v-7H9v7H3Z',
    chat:'M4 4h16v13H9l-5 4Z M8 9h8 M8 13h5',
    knowledge:'M12 6Q8 3 2 5v14q6-2 10 1 4-3 10-1V5Q16 3 12 6v14',
    tools:'M3 3h7v7H3Z M14 3h7v7h-7Z M3 14h7v7H3Z M14 14h7v7h-7Z',
    automations:'M14 2 4 14h7l-1 8 10-12h-7Z',
    training:'M2 9 12 4l10 5-10 5Z M6 12v5q6 5 12 0v-5 M22 9v7',
    activity:'M2 12h5l3-9 4 18 3-9h5',
    diagnostics:'M3 19h18 M5 15v-4 M10 15V5 M15 15V9 M20 15V3',
    settings:'M3 6h4m4 0h10M3 18h10m4 0h4M7 4h4v4H7ZM13 16h4v4h-4Z',
    developer:'m7 7-5 5 5 5m10-10 5 5-5 5M14 4l-4 16',
    customize:'M4 5h16v14H4Z M10 5v14m0-8h10',
    insights:'M4 20V12M12 20V4M20 20V9',
    practice:'M21 12a9 9 0 1 1-9-9m0 9 9-9m-5 0h5v5M16 12a4 4 0 1 1-4-4',
    calls:'M5 3h4l1 5-3 2q2 5 7 7l2-3 5 1v4q0 2-2 2C10 21 3 14 3 5q0-2 2-2',
    contacts:'M4 21v-2q0-5 8-5t8 5v2M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z',
    voicemail:'M10 12a4 4 0 1 0-4 4h12a4 4 0 1 0-4-4 M10 12q0 4-4 4m8-4q0 4 4 4',
    schedules:'M3 5h18v16H3ZM7 3v4m10-4v4M3 10h18m-13 5 3 3 5-5'
  };
  function icon(key){
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');
    const p=document.createElementNS(svg.namespaceURI,'path');p.setAttribute('d',glyphs[key]||glyphs.tools);
    svg.append(p);return svg;
  }
  const clone=l=>({cards:[...l.cards],compact:l.compact,pinned:l.pinned});
  const same=(a,b)=>a.compact===b.compact&&a.pinned===b.pinned&&a.cards.join('|')===b.cards.join('|');
  function interpret(value,draft,cards){
    const input=value.trim().toLowerCase().replace(/[.!?]+$/,'').replace(/\s+/g,' ').replace(/^please /,'');
    const next=clone(draft);
    if(['compact','compact view','comfortable','comfortable view'].includes(input))next.compact=input.startsWith('compact');
    else if(/^(un)?pin (the )?menu$/.test(input))next.pinned=input.startsWith('pin');
    else{
      const match=/^(?:(hide|show|add|remove) (?!.* (?:first|last)$)(.+)|(?:put|move|show|make) (.+) (first|last))$/.exec(input);
      if(!match)return null;
      const key=Object.keys(cards).find(id=>[id,cards[id].label.toLowerCase(),...(cards[id].aliases||[])].includes(match[3]||match[2]));
      if(!key)return null;
      if(match[2]&&['show','add'].includes(match[1])&&next.cards.includes(key))return next;
      next.cards=next.cards.filter(id=>id!==key);
      if(match[4]==='first')next.cards.unshift(key);
      else if(!['remove','hide'].includes(match[1]))next.cards.push(key);
      if(!next.cards.length)return null;
    }
    return next;
  }

  function mount(host,options){
    const {name,cards,sections,current,load,save,back}=options;
    let saved=options.saved,view='',busy=false,draft,operation='save',menuOpen=false;
    const root=el('div','root'),rail=el('nav','nav'),area=el('div','area'),top=el('div','top'),menu=el('div','menu');
    const heading=el('h3','heading'),main=el('div','main'),notice=el('div','status');
    heading.tabIndex=-1;notice.setAttribute('role','status');rail.setAttribute('aria-label',name+' menu');
    const toggle=control('Menu',()=>{menuOpen=!menuOpen;setMenu();},'button');
    toggle.setAttribute('aria-label',name+' menu');
    const exit=control(options.backLabel,()=>{if(!busy&&current())back();},'back');
    const edit=control('Customize',()=>show('customize'));
    edit.prepend(icon('customize'));
    const identity=el('div','identity');identity.append(el('strong','',options.agent),el('span','',options.line));
    rail.append(identity,menu,exit);top.append(toggle,heading,edit);
    area.append(top,notice,main);root.append(rail,area);host.replaceChildren(root);
    const links={home:{label:'Home'},...sections,customize:{label:'Customize'},developer:{label:'Developer'}};
    const navButtons=new Map();
    const live=()=>current()&&root.isConnected;
    function setMenu(){
      root.classList.toggle('vsa-pinned',saved.layout.pinned);
      root.classList.toggle('vsa-menu-open',menuOpen);
      toggle.setAttribute('aria-expanded',String(menuOpen));
    }
    for(const [id,item] of Object.entries(links)){
      const link=control(item.label,()=>show(id),'link');link.prepend(icon(id));link.title=item.label;
      menu.append(link);navButtons.set(id,link);
    }
    let observed=false;
    function observe(id){
      const p=saved.personal;
      if(observed||!options.personalize||!p)return;
      if(p.phase!=='trial'&&!(p.phase==='learning'&&p.eligible))return;
      observed=true;
      const initial=saved;
      // Navigation is independent of the optional first-choice signal.
      options.personalize('observe',initial,id).then(next=>{
        if(live()&&saved===initial&&!busy)saved=next;
      }).catch(()=>{});
    }
    function renderGrid(holder,layout,preview=false){
      const grid=el('div','grid');grid.classList.toggle('vsa-compact',layout.compact);
      for(const id of layout.cards){
        const card=cards[id];
        const tile=preview?el('div','card'):control('',()=>{if(live()&&!busy){observe(id);card.run(show);}},'card');
        tile.dataset.panel=id;
        const label=el('span','card-header');label.append(icon(id),el('strong','',card.label));
        if(!preview)label.append(el('span','arrow','↗'));
        tile.append(label);
        if(card.stat!==undefined)tile.append(el('strong','stat',card.stat));
        tile.append(el('span','description',card.detail));
        grid.append(tile);
      }
      holder.replaceChildren(grid);
    }
    async function decide(op){
      if(!live()||busy)return;
      busy=true;main.inert=true;root.setAttribute('aria-busy','true');notice.textContent='Updating…';
      try{
        const next=await options.personalize(op,saved);
        if(!live())return;
        if(!next.personal)throw Error('Unconfirmed');
        saved=next;busy=false;
        const copy={try:'Trial started for this agent.',keep:'Layout kept. You can undo it in Customize.',
          restore:'Original layout restored.',dismiss:'Suggestion dismissed.',file:'Review saved to Knowledge.',
          stop:'Suggestions paused. Recent choices cleared.',resume:'Suggestions enabled.'};
        show(['resume','stop'].includes(op)?'settings':'home',copy[op]||'');
      }catch{
        if(!live())return;
        notice.textContent='Change unconfirmed. Check the current setting before trying again. ';
        const retry=control('Reload latest',()=>sync(true));notice.append(retry);retry.focus();
      }finally{
        busy=false;main.inert=false;root.removeAttribute('aria-busy');
      }
    }
    function personal(){
      const p=saved.personal;
      if(!p||!options.personalize)return;
      const add=(target,label,op,primary=false)=>target.append(control(label,()=>decide(op),primary?'primary':'button'));
      if(view==='settings'){
        main.append(el('h4','','Layout suggestions'),el('p','hint','Use the first panel you choose on up to five recent visits to suggest a layout. Trial reviews use counts only.'));
        if(p.phase==='learning')add(main,'Pause suggestions','stop');
        else if(p.phase==='off')add(main,'Allow suggestions','resume');
        else main.append(control('Review suggestion',()=>show('home')));
        return;
      }
      if(view==='activity'&&p.history.length){
        main.append(el('h4','','Suggestion history'));
        for(const item of p.history){
          const label={dismiss:'Dismissed',keep:'Kept',restore:'Restored',modify:'Edited'}[item.decision];
          main.append(el('p','hint',label+' · '+new Date(item.at*1000).toLocaleDateString()+' '+item.summary));
        }
        return;
      }
      if(view!=='home'||['learning','off'].includes(p.phase))return;
      const card=el('section','trial'),actions=el('div','actions'),preview=p.phase==='preview';
      const h=el('h4'),summary=el('p','hint');
      card.append(h,summary);
      if(['offer','preview'].includes(p.phase)){
        h.textContent=preview?'Preview · Voicemail first':'Move Voicemail to the top?';
        summary.textContent='You chose Voicemail first on '+p.before[0]+' of your last five visits. '+
          (saved.layout.cards.includes('calls')?'Recent calls would sit next to it. ':'')+'Try it for seven days. Your original layout returns automatically.';
        if(preview){
          const demo=el('div','sample');renderGrid(demo,p.candidate,true);
          card.append(demo,el('p','hint','Only the order changes. We’ll count how often you choose Voicemail first.'));
        }
        add(actions,preview?'Try for a week':'Preview change',preview?'try':'preview',true);
        add(actions,'Dismiss','dismiss');
      }else{
        const ended=p.phase==='review';
        h.textContent=ended?'Keep Voicemail first?':'Trying Voicemail first';
        summary.textContent=(ended?'Your original layout is back. ':'Ends '+new Date(p.until*1000).toLocaleString()+'. ')+p.summary;
        if(ended){
          card.append(el('p','hint','Trial order · '+p.candidate.cards.map(id=>cards[id].label).join(' → ')));
          if(p.filed)card.append(el('p','hint','Saved in Knowledge · Learning exercises · Personalization reviews'));
          else if(p.filing)add(card,'Save review to Knowledge','file');
        }
        add(actions,'Keep changes','keep',true);
        actions.append(control('Modify',()=>show('customize','Edit the trial layout. Saving ends this trial.')));
        add(actions,ended?'Keep original':'Restore original','restore');
      }
      card.append(actions);main.append(card);
    }
    function show(id,message=''){
      if(!live()||busy||!Object.hasOwn(links,id))return;
      const selected=links[id];
      if(selected.run){selected.run();return;}
      options.leaveView?.(view);
      view=id;menuOpen=false;setMenu();
      for(const [key,b] of navButtons){
        if(key===id)b.setAttribute('aria-current','page');else b.removeAttribute('aria-current');
      }
      heading.textContent=id==='home'?name+' home':selected.label;edit.hidden=id==='customize';
      notice.textContent=message;main.replaceChildren();root.dataset.view=view;
      if(id==='home'){
        const dashboard=el('div','dashboard');
        options.intro(main,show);personal();
        main.append(dashboard);renderGrid(dashboard,saved.layout);
        if(!saved.writable)main.append(el('p','hint','Run Database Upgrade to save a personal layout.'));
      }else if(id==='customize'){
        draft=clone(saved.personal?.phase==='review'?saved.personal.candidate:saved.layout);operation='save';editor();
      }else if(id==='developer'){
        main.append(el('h4','',name+' layout'),el('p','hint','Panel order, display options, recent first choices and trial decisions are saved for this agent.'));
        const code=el('pre','code',JSON.stringify({format:1,revision:saved.revision,layout:saved.layout},null,2));
        main.append(code);
      }else{selected.render(main,show,saved);personal();}
      options.scrollTop();heading.focus({preventScroll:true});
    }
    async function sync(reload=false){
      if(!live()||busy)return;
      busy=true;root.setAttribute('aria-busy','true');main.inert=true;
      const restore=()=>{
        busy=false;main.inert=false;root.removeAttribute('aria-busy');
      };
      notice.textContent=reload?'Loading latest layout…':'Saving layout…';
      try{
        const next=await (reload?load():save(operation,saved.revision,clone(draft)));
        if(!live())return;
        if(!reload&&(next.revision!==saved.revision+1||!same(next.layout,draft)))throw Error('Unconfirmed save');
        saved=next;restore();
        show('home',reload?'Latest layout loaded.':'Layout saved for this agent on all your devices.');
      }catch(error){
        if(!live())return;
        restore();
        notice.textContent=error.status===409?'Your layout or line changed. Your preview is still here. ':'Save unconfirmed. Check the latest layout before trying again. ';
        const retry=control('Reload latest',()=>sync(true));
        notice.append(retry);options.scrollTop();retry.focus();
      }
    }
    function editor(){
      const wrap=el('div','editor'),controls=el('div','controls'),preview=el('div','preview'),sample=el('div','sample');
      const rows=el('div','rows'),feedback=el('p','hint'),compact=el('input'),pinned=el('input');
      feedback.setAttribute('role','status');
      const apply=()=>sync(false);
      const confirm=control('Save layout',apply,'primary');
      const cancel=control('Cancel',()=>show('home'));
      const change=(next,info='',type='save',focus='')=>{
        if(busy||!live())return;
        draft=clone(next);operation=type;
        feedback.textContent=info;
        renderGrid(sample,draft,true);
        compact.checked=draft.compact;pinned.checked=draft.pinned;
        confirm.disabled=!saved.writable||same(draft,saved.layout);
        confirm.textContent={reset:'Save defaults',undo:'Restore layout',save:'Save layout'}[type];
        rows.replaceChildren();
        const order=[...draft.cards,...Object.keys(cards).filter(id=>!draft.cards.includes(id))];
        for(const id of order){
          const index=draft.cards.indexOf(id),label=cards[id].label;
          const line=el('div','row'),check=el('input'),caption=el('label');
          check.type='checkbox';check.checked=index>=0;check.dataset.control=id;
          check.disabled=check.checked&&draft.cards.length===1;
          check.addEventListener('change',()=>{
            const list=check.checked?[...draft.cards,id]:draft.cards.filter(item=>item!==id);
            change({...draft,cards:list},label+(check.checked?' added.':' hidden.'),'save',id);
          });
          caption.append(check,el('span','',label));line.append(caption);
          if(index>=0)for(const offset of [-1,1]){
            const direction=offset<0?'up':'down',next=index+offset;
            const move=control(offset<0?'↑':'↓',()=>{
              const list=[...draft.cards];[list[index],list[next]]=[list[next],list[index]];
              change({...draft,cards:list},label+' moved '+direction+'.','save',id+direction);
            },'move');
            move.setAttribute('aria-label','Move '+label+' '+direction);move.dataset.control=id+direction;
            move.disabled=next<0||next>=draft.cards.length;
            line.append(move);
          }
          rows.append(line);
        }
        if(focus){
          const all=[...rows.querySelectorAll('[data-control]')];
          const target=all.find(x=>x.dataset.control===focus&&!x.disabled)||all.find(x=>focus.startsWith(x.dataset.control)&&!x.disabled);
          target?.focus({preventScroll:true});
        }
      };
      const instruction=el('input','instruction');instruction.type='text';instruction.maxLength=80;
      instruction.placeholder='Describe a layout change';instruction.setAttribute('aria-label','Layout request');
      const form=el('form','request'),tryIt=control('Preview',()=>form.requestSubmit());
      form.append(instruction,tryIt);
      form.addEventListener('submit',event=>{
        event.preventDefault();const next=interpret(instruction.value,draft,cards);
        if(!next){feedback.textContent='Use one panel name and one action. Keep at least one panel visible.';return;}
        change(next,'Preview updated. Save to use it on your devices.');
      });
      controls.append(el('h4','','Arrange your home'),el('p','hint',options.examples),form,feedback,rows);
      for(const [field,key,label] of [[compact,'compact','Compact panels'],[pinned,'pinned','Pin menu on desktop']]){
        const caption=el('label','option');field.type='checkbox';
        field.addEventListener('change',()=>change({...draft,[key]:field.checked}));
        caption.append(field,el('span','',label));controls.append(caption);
      }
      const actions=el('div','actions');
      if(saved.previous)actions.append(control('Undo last save',()=>change(saved.previous,'Preview of the prior layout.','undo')));
      actions.append(control('Reset to defaults',()=>change(saved.defaults,'Preview of the default layout.','reset')));
      controls.append(actions);
      const commit=el('div','actions');commit.append(confirm,cancel);
      preview.append(el('h4','','Preview'),el('p','hint',options.scopeHint),commit,sample);
      wrap.append(controls,preview);main.append(wrap);change(draft,saved.writable?'':'Saving requires Database Upgrade.');
    }
    show(options.start||'home');
    function checkExpiry(){
      if(!live())return;
      const t=saved.personal;
      if(!busy&&view==='home'&&t?.phase==='trial'&&t.until*1000<=Date.now())void sync(true);
      if(live()&&options.personalize)setTimeout(checkExpiry,60000);
    }
    if(options.personalize)setTimeout(checkExpiry,60000);
  }
  window.VP3SpecialistAppV1=Object.freeze({mount});
})();
