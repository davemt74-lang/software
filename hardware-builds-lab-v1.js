(() => {
  'use strict';
  const el=(tag,text,cls)=>{
    const e=document.createElement(tag);
    if(text!==undefined)e.textContent=text;
    if(cls)e.className=cls;
    return e;
  };
  const action=(text,fn)=>{
    const b=el('button',text);b.type='button';b.addEventListener('click',fn);return b;
  };
  const option=(value,text)=>{const o=el('option',text);o.value=value;return o;};
  const copy=value=>JSON.parse(JSON.stringify(value));
  const money=cents=>'$'+(cents/100).toFixed(2);
  const cents=input=>input.validity.valid&&input.value!==''?Math.round(input.valueAsNumber*100):null;
  const labels={board:'Controller',power:'Supply',sensor:'Sensor',output:'Output',light:'Light',extra:'Accessory',custom:'Custom'};
  const same=(a,b)=>JSON.stringify(a)===JSON.stringify(b);
  const count=(n,label)=>n+' '+label+(n===1?'':'s');
  const runLabel=run=>count(run.events,'event')+' · '+count(run.alerts,'preview')+' · '+run.blocked+' unavailable · '+count(run.failures,'fault');
  const recordTitle=r=>'R'+r.revision+' · '+({run:'Test',save:'Design',archive:'Archived',reopen:'Reopened',restore:'Restored from R'+r.source})[r.kind];
  function mount({root,studio,trigger,panel,active,send,discuss,resumeBuilds}){
    const q=key=>root.querySelector('[data-lab="'+key+'"]');
    const tools=[...root.querySelectorAll('[data-tool]')];
    const panes=[...root.querySelectorAll('[data-pane]')];
    const on=(key,fn)=>q(key).addEventListener('click',fn);
    let catalog,projects=[],project,baseline,draft,id,history=[],more,comparison,tab='design',selected='sensor';
    let review,run,steps=[],recorded=false,busy=false,timer,seq=0,lastWrite,openedId='';
    const live=()=>active()&&!root.hidden;
    const picker=q('picker');
    picker.onclick=()=>{
      const expand=picker.getAttribute('aria-expanded')!=='true';
      picker.setAttribute('aria-expanded',String(expand));root.classList.toggle('lab-expanded',expand);
    };
    const dirty=()=>draft&&!same(draft,baseline);
    const unsaved=()=>dirty()||(steps.length&&!recorded);
    const canLeave=()=>root.hidden||(!busy&&(!unsaved()||window.confirm('Leave without saving your prototype edits or test samples?')));
    const profile=()=>catalog.profiles[draft.profile];
    const part=slot=>slot==='custom'?draft.parts[slot]:catalog.parts[draft.parts[slot]?.model];
    const notice=(text='',bad=false)=>{
      q('notice').textContent=text;q('notice').classList.toggle('lab-bad',bad);
      if(bad)panel.scrollTop=0;
    };
    const scene=window.VP3HardwareLabSceneV1.mount(root.querySelector('svg'),slot=>select(slot));
    function cancelPreview(){clearTimeout(timer);seq++;}
    async function work(job){
      if(busy||!live())return;
      busy=true;cancelPreview();q('work').inert=true;root.setAttribute('aria-busy','true');notice('Working…');
      try{await job();}
      catch(e){if(live()){notice(e.message,true);if(q('work').hidden)q('retry').hidden=false;}}
      finally{
        busy=false;q('work').inert=false;root.removeAttribute('aria-busy');
        if(live()&&draft&&!review)preview();
      }
    }
    function populateProjects(){
      q('projects').replaceChildren(option('',projects.length?'Select a project':'No saved projects'),
        ...projects.map(p=>option(p.id,(p.archived?'Archived · ':'')+p.name+' · R'+p.revision)));
      q('projects').value=project?.id||'';
      q('open').disabled=!q('projects').value;
    }
    q('projects').onchange=()=>{q('open').disabled=!q('projects').value;};
    function sync(){
      const archived=!!project?.archived;
      const blocked=!review||!!review.issues.length;
      q('version').textContent=(archived?'Archived · ':'')+(project?'R'+project.revision:'New')+(dirty()?' · Edited':'');
      q('save').textContent=project?'Save revision':'Save prototype';
      q('save').disabled=archived||!!(project&&!dirty());
      q('name').disabled=archived;
      for(const e of panes[0].querySelectorAll('input,select,textarea'))e.disabled=archived;
      q('archive').hidden=!project;
      q('archive').textContent=archived?'Reopen project':'Archive project';
      q('archive').disabled=!!dirty();
      q('older').hidden=!more;
      q('sample').disabled=blocked||steps.length>=32;
      q('scenario').disabled=blocked;
      q('clear').disabled=q('undo').disabled=!steps.length;
      q('record').disabled=!!(blocked||archived||dirty()||!project||!run||recorded);
      q('recordHint').textContent=archived?'Reopen to record a test.':!project||dirty()?'Save the design to record results.':recorded?'Recorded for R'+project.revision:'';
      q('discuss').disabled=!review;
    }
    function select(slot,focus=false){
      selected=slot;
      for(const e of q('slots').children)e.setAttribute('aria-pressed',String(e.dataset.slot===slot));
      const p=part(slot);
      if(p){
        const specs=p.ports?p.input+' mV input · '+p.rail+' mV rail · '+p.limit+' mA limit · '+p.ma+' mA idle':
          p.mah?p.mv+' mV · '+p.limit+' mA limit · '+p.mah+' mAh':p.port+' · '+p.mv+' mV · '+p.ma+' mA';
        q('inspect').replaceChildren(el('strong',p.name||labels[slot]),el('div',specs));
        if(review?.issues.some(i=>i.slot===slot))q('inspect').append(el('div','Review compatibility findings','lab-bad'));
      }else q('inspect').replaceChildren();
      scene.update({draft,selected,last:run?.timeline.at(-1)});
      if(focus){
        switchTab('design');
        q('components').querySelector('[data-part="'+slot+'"]')?.focus();
      }
    }
    function slots(){
      if(!draft.parts[selected])selected='sensor';
      const available=Object.keys(labels).filter(k=>draft.parts[k]);
      q('slots').replaceChildren(...available.map(k=>{
        const b=action(labels[k],()=>select(k));b.dataset.slot=k;return b;
      }));
      const previous=q('fault').value;
      q('fault').replaceChildren(option('','None'),...available.map(k=>option(k,labels[k])));
      if(draft.parts[previous])q('fault').value=previous;
      select(selected);
    }
    function switchTab(key){
      tab=key;
      for(const button of tools)button.setAttribute('aria-pressed',String(button.dataset.tool===key));
      for(const pane of panes)pane.hidden=pane.dataset.pane!==key;
      if(tab==='history')versions();
      if(tab==='review')advice();
    }
    for(const t of tools)t.onclick=()=>switchTab(t.dataset.tool);
    for(const b of root.querySelectorAll('[data-view]'))b.onclick=()=>{
      const open=scene.move(b.dataset.view);
      const toggle=root.querySelector('[data-view="explode"]');
      toggle.setAttribute('aria-pressed',String(open));toggle.textContent=open?'Assemble':'Explode';
    };
    function controls(){
      const box=q('components');box.replaceChildren();
      function field(parent,text,node){const l=el('label',text);l.append(node);parent.append(l);return node;}
      function input(value,fn,type='number',max='99999.99',min='0',step='.01'){
        const node=el('input');node.type=type;
        if(type==='number'){node.max=max;node.min=min;node.step=step;node.inputMode=step==='1'?'numeric':'decimal';}
        else node.maxLength=60;
        node.value=value;node.oninput=()=>{fn(node);edited();};return node;
      }
      for(const [slot,label] of Object.entries(labels)){
        const row=el('div',undefined,'lab-component'),p=draft.parts[slot];
        const selectPart=field(row,label,el('select'));selectPart.dataset.part=slot;
        if(!['board','power','sensor'].includes(slot))selectPart.append(option('','None'));
        if(slot==='custom')selectPart.append(option('custom','Custom module'));
        for(const [key,item] of Object.entries(catalog.parts)){
          if(item.slot===slot&&(!profile()[slot]||profile()[slot].includes(key)))selectPart.append(option(key,item.name));
        }
        selectPart.value=p?(p.model||'custom'):'';
        selectPart.onchange=()=>{
          const model=selectPart.value;
          if(model==='custom')draft.parts.custom={name:'My module',port:'I2C',mv:3300,ma:20,cents:500};
          else if(model)draft.parts[slot]={model,cents:catalog.parts[model].cents};
          else delete draft.parts[slot];
          if(model)selected=slot;
          const removed=steps.some(s=>s.fault&&!draft.parts[s.fault]);
          if(removed)steps=[];
          controls();edited();slots();
          if(removed)notice('Cleared samples that depended on the removed part.');
          box.querySelector('[data-part="'+slot+'"]').focus({preventScroll:true});
        };
        if(p)field(row,'Cost ($)',input((p.cents/100).toFixed(2),i=>p.cents=cents(i))).dataset.cost=slot;
        box.append(row);
        if(p&&slot==='custom'){
          const extra=el('div',undefined,'lab-pair');
          field(extra,'Module name',input(p.name,i=>p.name=i.value,'text')).dataset.custom='name';
          const port=field(extra,'Interface',el('select'));port.dataset.custom='port';
          port.append(...catalog.ports.map(k=>option(k,k)));port.value=p.port;port.onchange=()=>{p.port=port.value;edited();};
          for(const [k,unit,max,min] of [['mv','Voltage (mV)','24000','100'],['ma','Draw (mA)','10000','1']])
            field(extra,unit,input(p[k],i=>p[k]=i.valueAsNumber,'number',max,min,'1')).dataset.custom=k;
          box.append(extra);
        }
      }
    }
    function edited(){
      notice();recorded=false;review=run=null;sync();render();cancelPreview();
      timer=setTimeout(preview,200);
    }
    for(const k of ['budget','threshold','name','notes']){
      q(k).oninput=()=>{
        draft[k]=k==='budget'?cents(q(k)):k==='threshold'?q(k).valueAsNumber:q(k).value;
        edited();
      };
    }
    async function preview(){
      if(!live()||busy||!draft)return;
      const ticket=++seq;
      try{
        const result=await send('lab_preview',{draft});
        if(ticket!==seq||!live())return;
        review=result.review;run=null;
        if(!review.issues.length&&steps.length){
          const simulation=await send('lab_preview',{draft,steps});
          if(ticket!==seq||!live())return;
          run=simulation.run;
        }
        render();
      }catch(e){if(ticket===seq&&live()){render();q('checks').textContent=e.message;q('checks').classList.add('lab-bad');}}
    }
    function timeline(parent,result){
      parent.replaceChildren();
      if(!result)return;
      const list=el('ol',undefined,'lab-log');
      for(const [index,s] of result.timeline.entries()){
        const item=el('li');
        item.append(el('strong',(index+1)+' · '+s.level+'% signal · '+s.battery+'% battery'),
          el('div',[...s.messages,s.response].filter(Boolean).join(' · ')));
        if(s.preview)item.append(el('div','Preview · '+s.preview,'lab-preview'));
        list.append(item);
      }
      parent.append(list);
    }
    function advice(){
      const area=q('advice');area.replaceChildren();
      if(!review)return;
      const {parts,ports,draw,margin,module_ma,issues}=review;
      for(const item of issues){
        const finding=el('div',undefined,'lab-finding');
        finding.append(el('strong',item.message),el('p',item.fix),action('Inspect '+labels[item.slot].toLowerCase(),()=>select(item.slot,true)));
        area.append(finding);
      }
      const usage=Object.keys({...parts.board.ports,...ports}).map(k=>k+' '+(ports[k]||0)+'/'+(parts.board.ports[k]||0));
      area.append(el('h4','Modeled load'),el('p',draw+' / '+parts.power.limit+' mA supply · '+module_ma+' / '+parts.board.limit+' mA rail · '+margin+' mA supply headroom'),
        el('h4','Connections used'),el('p',usage.join(' · ')));
      const delta=draft.budget-review.cents;
      area.append(el('h4','Estimated parts cost'),el('p',money(review.cents)+' · '+money(Math.abs(delta))+(delta>=0?' remaining':' over budget')));
      if(!issues.length){
        const alt=parts.power.mah===2000?'plus':parts.power.mah===5000?'pack':null;
        if(alt&&catalog.parts[alt].limit>=draw){
          const a=catalog.parts[alt],newCost=review.cents-parts.power.cents+a.cents;
          area.append(el('p',a.name+' would give about '+(a.mah/draw).toFixed(1)+' h at '+money(newCost)+' total, compared with '+review.hours+' h now.'));
        }
      }
      for(const [title,items] of [['From the simulation',run?.advice],['Next checks',review.advice]]){
        if(!items?.length)continue;
        const list=el('ul');list.append(...items.map(t=>el('li',t)));area.append(el('h4',title),list);
      }
    }
    on('discuss',()=>{
      if(!review||!live())return;
      const lines=['Hardware Specialist, review this virtual '+profile().name+' design. Compare cost, power and reliability. Suggest the next validation test.',
        'Project “'+draft.name+'” · '+q('version').textContent+' · trigger '+draft.threshold+'%.',
        ...Object.values(review.parts).map(p=>[p.name,p.port,p.mv?p.mv+' mV':p.input+' mV input',p.ma?p.ma+' mA':p.mah+' mAh',money(p.cents)].filter(Boolean).join(' · ')),
        'Estimated '+money(review.cents)+' of '+money(draft.budget)+' · '+review.draw+' mA draw · '+review.margin+' mA headroom.',
        review.issues.length?review.issues.map(i=>i.message+' '+i.fix).join(' '):'Modeled checks passed. Estimated runtime '+review.hours+' h.',
        run?'Simulated only · '+runLabel(run)+' · '+run.advice.join(' '):'No virtual test selected.','Planning assumptions only. No real hardware measurements.'];
      try{discuss(lines.join('\n'));notice('Added to the current chat draft. Review it before sending.');}
      catch(e){notice(e.message,true);}
    });
    function render(){
      const issues=review?.issues,issueCount=issues?.length;
      const stats=q('stats');stats.replaceChildren();
      for(const [label,value] of [['Parts',review?money(review.cents):'—'],['Draw',review?review.draw+' mA':'—'],
          ['Headroom',review?review.margin+' mA':'—'],['Runtime',review?.hours!=null?'~'+review.hours+' h':'—']]){
        const cell=el('div');cell.append(el('span',label),el('strong',value));stats.append(cell);
      }
      const checks=q('checks');checks.classList.toggle('lab-bad',!!issueCount);
      checks.replaceChildren(el('strong',!review?'Checking design…':issueCount?issueCount+' compatibility finding'+(issueCount===1?'':'s'):'Modeled checks passed'));
      if(issueCount)checks.append(el('div',issues[0].message),action('Review fixes',()=>switchTab('review')));
      if(review&&review.cents>draft.budget)checks.append(el('div',money(review.cents-draft.budget)+' over budget','lab-bad'));
      q('title').textContent=profile().name;
      const last=run?.timeline.at(-1);
      q('signal').textContent=!last?'3D model':!last.available?'No reading':last.level+'% · '+(last.held?'Active':'Idle');
      q('reading').textContent=profile().signal+' (%)';
      q('rules').textContent=Number.isInteger(draft.threshold)?profile().event+' at '+draft.threshold+'% or higher. Rearms at '+(draft.threshold-5)+'% or lower.':'Set a trigger to run a test.';
      q('result').textContent=run?runLabel(run)+' · '+count(run.output,'local response'):steps.length?'Review the inputs to rerun these samples.':'Add readings one at a time or try a scenario.';
      timeline(q('timeline'),run);
      select(selected);sync();
      if(tab==='review')advice();
      if(tab==='history')versions();
    }
    async function simulate(samples){
      if(!samples.length){steps=[];recorded=false;run=null;render();return;}
      await work(async()=>{
        const result=await send('lab_preview',{draft,steps:samples});
        if(!live())return;
        steps=samples;review=result.review;run=result.run;recorded=false;
        notice();switchTab('test');render();
      });
    }
    on('sample',()=>{
      for(const key of ['level','battery']){
        if(!Number.isInteger(q(key).valueAsNumber)||!q(key).validity.valid){
          notice('Use whole percentages from 0 to 100.',true);q(key).focus();return;
        }
      }
      simulate([...steps,{level:q('level').valueAsNumber,battery:q('battery').valueAsNumber,online:q('online').value==='yes',fault:q('fault').value}]);
    });
    on('scenario',()=>{
      const t=draft.threshold;
      simulate([0,t-1,t,100,t-5,t,100,0,0].map((level,i)=>({level,battery:i>=5?15:100,online:i!==7,fault:i===6?'sensor':''})));
    });
    on('clear',()=>simulate([]));on('undo',()=>simulate(steps.slice(0,-1)));
    function compare(entry,box){
      comparison=entry.seq;box.replaceChildren();
      const changes=el('ul');
      const diff=(label,a,b)=>{if(a!==b)changes.append(el('li',label+' · '+a+' → '+b));};
      const prev=entry.draft;
      diff('Name',prev.name,draft.name);
      diff('Trigger',prev.threshold+'%',draft.threshold+'%');
      diff('Budget',money(prev.budget),money(draft.budget));
      if(prev.notes!==draft.notes)changes.append(el('li','Design notes changed'));
      const describe=p=>p?[p.name,p.port,p.mv&&p.mv+' mV',p.ma&&p.ma+' mA',money(p.cents)].filter(Boolean).join(' · '):'None';
      if(review){
        for(const [k,name] of Object.entries(labels))diff(name,describe(entry.review.parts[k]),describe(review.parts[k]));
        diff('Supply draw',entry.review.draw+' mA',review.draw+' mA');
        diff('Findings',entry.review.issues.length,review.issues.length);
        const delta=review.cents-entry.review.cents;
        box.append(el('h4','R'+entry.revision+' → '+(dirty()?'current edits':'R'+project.revision)),
          el('p',money(entry.review.cents)+' → '+money(review.cents)+' · '+(delta===0?'No cost change':money(Math.abs(delta))+(delta>0?' more':' less'))),
          changes.children.length?changes:el('p','No design changes.'));
      }
      if(entry.run){
        box.append(el('h4','Saved test'),el('p',runLabel(entry.run)));
        if(run)box.append(el('h4','Current test'),el('p',runLabel(run)));
        const samples=entry.run.timeline.map(({level,battery,online,fault})=>({level,battery,online,fault}));
        const replay=action('Replay on this design',()=>simulate(samples));
        replay.disabled=!review||!!review.issues.length||samples.some(s=>s.fault&&!draft.parts[s.fault]);
        box.append(replay);
        if(replay.disabled)box.append(el('p','Resolve design issues and include the components used by this test.'));
        const details=el('details'),log=el('div');
        timeline(log,entry.run);details.append(el('summary','View saved samples'),log);box.append(details);
      }
      if(!project.archived&&entry.revision<project.revision){
        const restore=action('Restore R'+entry.revision+' as new revision',()=>{
          if(canLeave())write('restore',{source_revision:entry.revision});
        });
        box.append(restore);
      }
    }
    function versions(){
      const area=q('versions');area.replaceChildren();
      if(!project){area.append(el('p','Save a prototype to start its history.'));return;}
      const pick=el('select'),label=el('label','Compare with current design'),box=el('div',undefined,'lab-compare');
      for(const r of history)pick.append(option(String(r.seq),recordTitle(r)+' · '+new Date(r.at*1000).toLocaleString()));
      const current=history.find(r=>r.seq===comparison)||history.find(r=>r.revision<project.revision)||history[0];
      pick.value=String(current.seq);label.append(pick);
      pick.onchange=()=>compare(history.find(r=>r.seq===Number(pick.value)),box);
      area.append(label,box);compare(current,box);
    }
    function replaceDesign(value,record=null,editedCopy=false){
      cancelPreview();project=record?.project||null;draft=copy(value);id=project?.id||crypto.randomUUID();
      baseline=editedCopy?null:copy(draft);
      history=record?.history||[];more=record?.more||false;comparison=null;
      selected='sensor';steps=[];run=null;recorded=false;review=project?.review||null;
      if(record)projects=record.projects;
      q('work').hidden=false;picker.hidden=false;
      root.classList.remove('lab-expanded');picker.setAttribute('aria-expanded','false');
      q('retry').hidden=true;q('profile').value=draft.profile;
      q('name').value=draft.name;q('notes').value=draft.notes;q('threshold').value=draft.threshold;
      q('budget').value=draft.budget===null?'':(draft.budget/100).toFixed(2);
      q('level').value=draft.threshold??'';q('battery').value=100;q('online').value='yes';
      populateProjects();controls();slots();q('fault').value='';
      root.querySelector('[data-view="reset"]').click();
      switchTab(project?.archived?'history':'design');render();notice();panel.scrollTop=0;
      if(!review&&!busy)preview();
    }
    async function openProject(target){
      const result=await send('lab_get',{id:target});
      if(live())replaceDesign(result.project.draft,result);
    }
    async function write(kind,extra={}){
      await work(async()=>{
        const payload={id,expected_revision:project?.revision||0,...extra};
        const key=kind+JSON.stringify(payload);
        if(lastWrite?.key!==key)lastWrite={key,request_id:crypto.randomUUID()};
        const result=await send('lab_'+kind,{...payload,request_id:lastWrite.request_id});
        if(!live())return;
        lastWrite=null;
        const priorSteps=steps,priorRun=run,priorTab=tab;
        const revision=payload.expected_revision+(kind==='run'?0:1);
        const moved=result.project.revision!==revision;
        if(kind==='run'&&!moved){
          project=result.project;projects=result.projects;history=result.history;more=result.more;
          comparison=history[0].seq;recorded=true;populateProjects();render();
        }else{
          replaceDesign(result.project.draft,result);
          if(kind==='save'&&!moved){
            steps=priorSteps;run=priorRun;
            switchTab(priorTab);render();
            if(steps.length&&!run)review=null;
          }else if(kind==='restore'||kind==='archive')switchTab('history');
        }
        notice(moved?'This request already succeeded. Opened the latest revision.':
          (kind==='run'?'Test recorded for ':kind==='restore'?'Restored as ':kind==='archive'?(project.archived?'Archived · ':'Reopened · '):'Saved privately · ')+'R'+project.revision+'.');
      });
    }
    on('save',()=>write('save',{draft}));
    on('record',()=>write('run',{steps}));
    on('archive',()=>{if(canLeave())write('archive',{archived:!project.archived});});
    on('copy',()=>{
      if(steps.length&&!recorded&&!window.confirm('Make a design copy without these unsaved test samples?'))return;
      const d=copy(draft);d.name=Array.from(d.name).slice(0,72).join('')+' copy';
      replaceDesign(d,null,true);
    });
    on('new',()=>{if(canLeave())replaceDesign(catalog.profiles[q('profile').value].draft);});
    on('open',()=>{if(canLeave())work(()=>openProject(q('projects').value));});
    on('older',()=>work(async()=>{
      const result=await send('lab_get',{id,before:history.at(-1).seq});
      if(!live())return;
      if(result.project.revision!==project.revision)throw new Error('Reopen the latest revision to compare these records.');
      history.push(...result.history);more=result.more;versions();sync();notice();
    }));
    async function show(target=''){
      if(!active()||!canLeave())return;
      studio.hidden=true;root.hidden=false;panel.scrollTop=0;root.querySelector('h2').focus();
      openedId=target;
      await work(async()=>{
        const result=await send('lab_list',{});
        if(!live())return;
        catalog=result.catalog;projects=result.projects;
        q('profile').replaceChildren(...Object.entries(catalog.profiles).map(([k,v])=>option(k,v.name)));
        populateProjects();
        if(target&&projects.some(p=>p.id===target))await openProject(target);
        else{
          replaceDesign(catalog.profiles.mat.draft);
          if(target)notice('Prototype unavailable. Opened a new private draft.',true);
        }
      });
    }
    trigger.onclick=()=>show();
    on('retry',()=>show(openedId));
    on('back',()=>{
      if(!canLeave())return;
      cancelPreview();root.hidden=true;studio.hidden=false;panel.scrollTop=0;resumeBuilds();trigger.focus();
    });
    const warn=e=>{if(live()&&unsaved()){e.preventDefault();e.returnValue='';}};
    window.addEventListener('beforeunload',warn);
    return {show,canLeave,dispose(){cancelPreview();scene.dispose();window.removeEventListener('beforeunload',warn);}};
  }
  window.VP3HardwareLabV1=Object.freeze({mount});
})();
