(()=>{
  'use strict';
  const cfg=window.STONEFELLOW_STEM_STUDIO,assets=document.currentScript.dataset,engine=window.VP3InspectionAudio;
  if(!cfg||!engine)return;
  const runtime=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const stems=cfg.stems.filter(x=>Number(x.id)>0&&!x.isEmptyRecordingTrack)
    .map(x=>({...x,id:Number(x.id),name:x.name||'Stem '+x.id,key:'stem-'+x.id}));
  const master={key:'master',name:'Saved song',url:assets.master};
  const mix={key:'mix',name:'Current mix'};
  const rows=new Map([master,mix,...stems].map(row=>[row.key,row]));
  function time(ms){
    return Math.floor(ms/60000)+':'+String(Math.floor(ms/1000)%60).padStart(2,'0')+'.'+String(Math.floor(ms%1000)).padStart(3,'0');
  }
  const types={
    origin:['AI pattern to review','origin',v=>'Passage score '+scoreText(v)+' / 100. Listen for context. The timing is approximate.'],
    clip:['Possible clipping','warn',v=>v+' full-scale samples. Check distortion in the recording before changing gain.'],
    phase:['Mono loss','warn',v=>Math.abs(v)+' dB of signal loss in mono. Check channel polarity and stereo effects.'],
    balance:['Uneven stereo','review',v=>Math.abs(v)+' dB toward the '+(v>0?'left':'right')+'. Check whether the placement is intentional.'],
    dc:['DC offset','review',v=>v+'% peak window average. Check the recording chain for a persistent offset.'],
    gap:['Quiet passage','info',v=>v+' seconds below −60 dBFS. Listen for an intentional rest or a dropout.'],
    silence:['Quiet edge','info',v=>v+' seconds of quiet at the start or end. Check the edit boundary.'],
    silent:['Silent source','warn',()=>'All decoded samples are zero. Check the recording or export.'],
    peak:['Highest peak','info',v=>v+' dBFS. This is a reference point for checking headroom.']
  };
  const adaptive=window.VP3Adaptive;
  for(const [id,label] of Object.entries(adaptive?.labels||{}))types[id]=[label,'review'];
  const rank={origin:-1,warn:0,review:1,info:2};
  const scoreText=n=>n===null?'—':n<10?'<1':n>990?'>99':String(n/10);
  const reasons={
    short:'At least 10 seconds of audio are needed.',
    quiet:'Too little audible signal after combining channels. Check the original stereo recording.',
    sparse:'Too little continuous sound. Try a busier part or the full mix.',
    narrow:'Too little frequency detail. Try the original full mix.',
    steady:'Level is nearly constant. Steady tones or noise can mimic generation patterns.',
    unavailable:'Local model unavailable. Reload VP3 and try again. Technical measurements are still available.'
  };
  // A score measures resemblance, not authorship. A stem is outside the full-song
  // training domain, so it never receives the strongest confidence label.
  function assessment(source){
    const o=source.origin;
    if(!o)return null;
    const hits=o.sections.filter(w=>w.score>=950);
    const usable=o.sections.filter(w=>w.score!==null).length;
    const stem=source.key.startsWith('stem-');
    const repeated=!stem&&o.score>=950&&hits.length>=2&&hits.length*2>=o.sections.length;
    let label='Inconclusive';
    if(repeated)label='Consistent AI pattern';
    else if(hits.length||o.score>=950)label=stem?'Possible stem signal':'Pattern to review';
    else if(o.score!==null&&o.score<=100&&usable*2>=o.sections.length&&
      !o.sections.some(w=>w.score>100))label='No clear signal';
    return {label,hits,usable,stem,repeated};
  }
  const grade=e=>rank[types[e.code][1]];
  function add(parent,tag,text='',className=''){
    const el=document.createElement(tag);el.textContent=text;el.className=className;parent.append(el);return el;
  }
  function button(parent,text,fn,cls=''){
    const b=add(parent,'button',text,cls);b.type='button';b.onclick=fn;return b;
  }
  function select(parent,label){
    const el=add(parent,'select');el.setAttribute('aria-label',label);return el;
  }
  function named(parent,label,value){
    const box=add(parent,'div');add(box,'dt',label);add(box,'dd',value);
  }
  async function api(action,body={},signal){
    const resp=await fetch(assets.endpoint,{method:'POST',mode:'same-origin',redirect:'error',credentials:'same-origin',
      cache:'no-store',signal,headers:{'Content-Type':'application/json','X-VP3-CSRF':cfg.csrf},
      body:JSON.stringify({action,track:cfg.trackId,...body})});
    const data=await resp.json().catch(()=>null);
    if(!data?.ok||!resp.ok)throw Error(data?.error||'Could not open private reports. Check your connection.');
    return data;
  }
  function install(){
    const header=document.querySelector('.daw-canvas-actions'),ruler=document.getElementById('dawRuler');
    if(!header||!ruler||document.querySelector('.vp3-inspect'))return;
    let report=[],points=[],problems=[],skipped=0,active=0,selected=0,page=0,job=null,preview=null,revision=0;
    let displayPins=true,savedId='',observedMix='',lastLayout='';
    const trigger=button(header,'Inspect song',open,'daw-header-button vp3-inspect-open');
    trigger.dataset.localInspection='';trigger.setAttribute('aria-haspopup','dialog');header.prepend(trigger);
    const lane=document.createElement('div');lane.className='vp3-inspect-lane';lane.dataset.localInspection='';
    lane.setAttribute('role','group');lane.setAttribute('aria-label','Inspection markers');ruler.before(lane);
    const box=add(document.body,'dialog','','vp3-inspect');box.dataset.localInspection='';
    box.setAttribute('aria-label','Song inspection');box.onkeydown=e=>e.stopPropagation();
    const top=add(box,'header');add(top,'h2','Song inspection');
    const close=button(top,'Close',dismiss);
    const production=add(box,'section','','vi-production');
    production.hidden=true;
    const inspector=add(box,'div');
    const task=add(inspector,'div','','vi-task');
    const target=select(task,'Audio to inspect');
    target.add(new Option(stems.length?'Saved song + all stems':'Saved song','all'));
    if(stems.length){
      target.add(new Option('Saved song only','master'));
      target.add(new Option('All stems only','stems'));
      for(const row of stems)target.add(new Option(row.name,row.key));
    }
    const run=button(task,'Inspect',()=>work(scan),'vi-primary');
    let play;
    if(stems.length)play=button(task,'Play and inspect mix',()=>work(scanMix));
    add(inspector,'p','Inspect reads the original files in this browser. '+(stems.length?'Play and inspect mix plays the entire current arrangement. ':'')+'Audio stays in VP3.','vi-note');
    let originSwitch;
    if(assets.revision){
      const label=add(inspector,'label','','vi-opt');
      task.before(label);
      originSwitch=add(label,'input');originSwitch.type='checkbox';originSwitch.autocomplete='off';
      originSwitch.setAttribute('aria-label','Check AI origin locally');
      const copy=add(label,'span');
      add(copy,'strong','Check AI origin locally');
      add(copy,'small','Next scan only · No audio sent to Astra');
    }
    function takeOriginChoice(){
      const enabled=originSwitch?.checked===true;
      if(originSwitch)originSwitch.checked=false;
      return enabled;
    }
    const status=add(inspector,'p','','vi-status');status.setAttribute('role','status');
    const progress=add(inspector,'progress');progress.max=1;progress.hidden=true;progress.setAttribute('aria-label','Inspection progress');
    const actions=add(inspector,'div','','vi-actions');
    const notice=message=>{status.textContent=message;box.scrollTop=0;};
    const correction=assets.revision&&window.VP3Corrections?.attach({api,add,button,select,engine,time,types,notice});
    const save=button(actions,'Save report',()=>work(async signal=>{await saveReport(signal);render();}));
    let closeReport;
    const exportButton=button(actions,'Export report',()=>exportReport(savedId));
    function exportReport(id,stale=false){
      if(job||!id||!assets.revision)return;
      stopPreview();
      if(!window.VP3StudioReport){notice('Reload Studio to open report exports.');return;}
      closeReport=window.VP3StudioReport.open(id,stale,{add,button,api,engine,types,kinds,states,time,assessment,reasons,scoreText});
    }
    const history=button(actions,'Saved reports',()=>work(showHistory));
    const mastering=assets.revision&&window.VP3MasterStudio&&button(actions,'Master & review',()=>{
      if(!job){stopPreview();window.VP3MasterStudio.open();}
    },'vi-primary');
    const timeline=button(actions,'Production history',()=>work(productionHistory));
    if(assets.revision&&assets.soundbase){
      const library=add(actions,'a','My Soundbase','vi-library');
      library.href=assets.soundbase;
    }
    save.hidden=history.hidden=timeline.hidden=!assets.revision;
    const pins=button(actions,'Hide markers',()=>{
      displayPins=!displayPins;paintLane();pins.textContent=displayPins?'Hide markers':'Show markers';
    });
    const clear=button(actions,'Clear',()=>{reset();status.textContent='Cleared from this editor. Saved reports are unchanged.';});
    const archive=add(inspector,'section','','vi-archive');
    const advice=add(inspector,'section','','vi-advice');
    const dismissed=new Set();
    let expanded=false;
    const content=add(inspector,'section');
    add(inspector,'p',assets.revision?'Saving keeps private measurements and markers in VP3. Audio stays out of the report.':'Local inspection only. Saving requires the artist owner and a project with owned sources.','vi-note');
    function open(){
      if(box.open)return;
      box.showModal();
      if(!job){render();box.scrollTop=0;}
    }
    function stopPreview(){
      if(!preview)return;
      preview.player.pause();preview.player.removeAttribute('src');preview.player.load();
      URL.revokeObjectURL(preview.url);preview.player.remove();preview=null;
    }
    function leaveProduction(){
      if(production.hidden)return;
      production.hidden=true;production.replaceChildren();inspector.hidden=false;
      actions.before(status,progress);status.textContent='';
      top.querySelector('h2').textContent='Song inspection';
      box.scrollTop=0;
    }
    function dismiss(){
      closeReport?.();closeReport=null;
      leaveProduction();
      takeOriginChoice();job?.abort();stopPreview();box.close();
    }
    box.oncancel=e=>{e.preventDefault();dismiss();};
    function updateActions(){
      run.disabled=target.disabled=!!job;
      if(mastering)mastering.disabled=!!job;
      if(originSwitch)originSwitch.disabled=!!job;
      if(play)play.disabled=!!job;
      save.disabled=!!job||!!savedId;save.textContent=savedId?'Saved':'Save report';
      save.hidden=!assets.revision||!report.length;
      exportButton.hidden=!assets.revision||!savedId;exportButton.disabled=!!job;
      pins.hidden=clear.hidden=!report.length&&!problems.length;
      pins.disabled=clear.disabled=history.disabled=timeline.disabled=!!job;
      pins.textContent=displayPins?'Hide markers':'Show markers';
      production.inert=advice.inert=content.inert=archive.inert=!!job;
      close.textContent=job?'Cancel':'Close';
      if(!job)progress.hidden=true;
    }
    async function work(fn){
      if(job)return;
      const control=job=new AbortController();
      stopPreview();status.textContent='';updateActions();
      try{await fn(control.signal);}
      catch(e){
        status.textContent=control.signal.aborted?'Inspection stopped. No partial results were saved.':e.message;
        box.scrollTop=0;
      }finally{job=null;updateActions();}
    }
    function reset(){
      closeReport?.();closeReport=null;
      leaveProduction();
      stopPreview();report=[];points=[];problems=[];skipped=active=selected=page=0;observedMix=savedId='';
      archive.replaceChildren();advice.replaceChildren();dismissed.clear();expanded=false;content.replaceChildren();paintLane();updateActions();
    }
    function check(signal,start){
      signal.throwIfAborted();
      if(start!==revision)throw Error('Audio changed during inspection. Start again.');
      if(!engine.canInspect())throw Error('Finish recording before inspecting.');
    }
    function accept(sources,errors,omitted=errors.length,id='',preferred=''){
      reset();report=sources;problems=errors;skipped=Number(omitted);savedId=id;displayPins=true;
      if(sources[0]?.key==='mix')observedMix=engine.mixSettings();
      const detected=sources.findIndex(s=>s.origin&&(s.origin.score>=950||assessment(s).hits.length));
      const warning=sources.findIndex(s=>s.events.some(e=>grade(e)<2));
      const requested=sources.findIndex(s=>s.key===preferred);
      active=requested>=0?requested:detected>=0?detected:Math.max(0,warning);
      selectFirst();
      status.textContent=report.length+' source'+(report.length===1?'':'s')+' inspected'+(skipped?' · '+skipped+' unavailable':'')+(savedId?' · Saved report':'');
      render();box.scrollTop=0;
    }
    async function scan(signal){
      const origin=takeOriginChoice();
      const start=revision;check(signal,start);
      const list=target.value==='all'?[master,...stems]:target.value==='stems'?stems:[rows.get(target.value)];
      const results=[],errors=[];
      archive.replaceChildren();progress.hidden=false;progress.value=0;
      for(const [i,row] of list.entries()){
        check(signal,start);
        status.textContent=(origin?'Inspecting audio and origin · ':'Inspecting ')+(i+1)+' of '+list.length+' · '+row.name;
        try{
          results.push(await engine.source(row,assets.worker,signal,p=>{progress.value=(i+p)/list.length;},origin));
        }catch(e){
          check(signal,start);errors.push(row.name+' · '+e.message);
        }
        progress.value=(i+1)/list.length;
      }
      check(signal,start);
      accept(results,errors);
    }
    async function scanMix(signal){
      const start=revision;check(signal,start);
      const origin=takeOriginChoice();
      status.textContent='Playing from the start…';
      const source=await engine.mix(assets.worker,signal,t=>{status.textContent='Current mix · '+t;},origin);
      check(signal,start);accept([source],[]);
    }
    async function saveReport(signal){
      if(!report.length||!assets.revision)return;
      status.textContent='Saving measurements…';
      if(observedMix&&observedMix!==engine.mixSettings())throw Error('Mix changed. Inspect again.');
      const result=await api('save',{version:report[0].origin?2:1,sources:report,skipped,revision:assets.revision},signal);
      signal.throwIfAborted();savedId=result.id;
      archive.replaceChildren();status.textContent='Private report saved in VP3.';box.scrollTop=0;
    }
    async function loadedFingerprint(key,signal){
      const row=rows.get(key);
      if(!row)throw Error('Source no longer available in this project.');
      const start=revision;check(signal,start);
      const digest=key==='mix'?await engine.mixFingerprint():
        await engine.hex(await (await engine.blobFor(row,signal)).arrayBuffer());
      check(signal,start);return digest;
    }
    async function openSaved(id,signal,preferred=''){
      const result=await api('read',{id},signal);
      if(result.revision!==assets.revision||!result.sources.length||result.sources.some(s=>!rows.has(s.key)))
        throw Error('Recording changed. Reload Studio and inspect again.');
      const mixed=result.sources.find(s=>s.key==='mix');
      if(mixed&&mixed.fingerprint!==await engine.mixFingerprint())throw Error('Mix settings changed. Reopen the original mix first.');
      if(preferred&&preferred!=='mix'){
        const found=result.sources.find(s=>s.key===preferred);
        if(!found||found.fingerprint!==await loadedFingerprint(preferred,signal))
          throw Error('Loaded file differs from this report. Inspect the current source again.');
      }
      signal.throwIfAborted();accept(result.sources,[],result.skipped,id,preferred);
    }

    const kinds={
      master:'Song added to VP3',project:'Studio project created',archive:'Project archive imported',
      project_reaper:'REAPER project imported',recording:'Studio recording',take:'Archived take',
      pending:'Take awaiting confirmation',stem:'Stem added',reaper:'REAPER stem',mix:'Mix settings',
      manual:'Manual edit',agent:'Agent edit',import:'Imported edit',restore:'Restore',editor:'Editor entry',
      saved_mix:'Mix saved',credit:'Credit added',review:'Astra review',reference:'VP3 reference saved',
      removed:'VP3 reference removed',report:'Inspection saved',unknown:'Source details unavailable'
    };
    const states={completed:'Completed',preparing:'Preparing',sending:'Sending',unconfirmed:'Delivery unconfirmed',
      rejected:'Request rejected',unusable:'No usable response',not_sent:'Not sent',unknown:'Status unknown'};
    const stamp=t=>t?new Date(t*1000).toLocaleString():'Date unavailable';
    const counted=(n,one,many=one+'s')=>n==null?'Unknown '+many:n+' '+(Number(n)===1?one:many);
    const sourceName=key=>rows.get(key)?.name||'Earlier stem '+key.slice(5);
    function reportEntry(card,entry){
      const {key,snapshot:s,current}=entry;
      const mixOnly=key==='mix';
      if(!current)add(card,'p','Earlier revision · Findings cannot be placed on this timeline.','vi-caution');
      if(entry.origin){
        const score=s?.score;
        add(card,'p','Local AI origin check'+(s?' · '+(score==null?'Inconclusive':'Score '+scoreText(score)+' / 100')+
          ' · '+s.marked+' marked passage'+(s.marked===1?'':'s'):'')+(key.startsWith('stem-')?' · Limited confidence on stems':''),'vi-check');
      }
      const details=add(card,'details');
      add(details,'summary',mixOnly?'Mix settings at save':'File evidence at save');
      if(s){
        const {source,project}=s;
        add(details,'p',[kinds[source.kind],source.role,source.parent?'Take of '+sourceName(source.parent):'',
          source.added?'Added '+stamp(source.added):'',source.stems?counted(source.stems,'stem'):''].filter(Boolean).join(' · '));
        add(details,'p',['Project at save',counted(project.credits,'credit'),counted(project.edits,'editor entry','editor entries'),
          counted(project.mixes,'mix','mixes'),counted(project.reviews,'completed review')].join(' · '));
      }else add(details,'p','Earlier report · No production snapshot was recorded.');
      add(details,'p',(mixOnly?'Settings only':'Browser file')+' · SHA-256','vi-note');
      add(details,'code',entry.fingerprint);
      const controls=add(card,'div','','vi-actions');
      button(controls,current?'Export report':'Verify JSON',()=>exportReport(entry.run,!current));
      const result=add(card,'p','','vi-compare');result.setAttribute('role','status');
      if(!rows.has(key)){result.textContent='Source no longer loaded.';return;}
      button(controls,mixOnly?'Compare settings':'Compare file',()=>work(async signal=>{
        result.textContent='Comparing in this browser…';
        let digest;
        try{digest=await loadedFingerprint(key,signal);}
        catch(e){signal.throwIfAborted();result.textContent='Cannot compare. '+e.message;return;}
        const same=digest===entry.fingerprint;
        result.classList.toggle('vi-caution',!same);
        result.textContent=mixOnly?(same?'Mix settings match. Audio was not compared.':'Mix settings changed.'):
          (same?'Loaded file matches the saved fingerprint.':'Loaded file differs from the saved fingerprint.');
      }));
      if(current)button(controls,'Open findings',()=>work(signal=>openSaved(entry.run,signal,key)),'vi-primary');
    }
    function productionEntry(parent,e,filter){
      const card=add(parent,'li','','vi-entry vi-'+e.group);
      add(card,'time',stamp(e.at));
      const label=e.group==='listening'?' · Review #'+e.review:e.key?' · '+sourceName(e.key):'';
      add(card,'strong',kinds[e.kind]+label);
      if(e.kind==='report')return reportEntry(card,e);
      if(e.group==='credits')add(card,'p',[e.name,e.role].filter(Boolean).join(' · '));
      if(e.group==='sources'){
        if(e.role)add(card,'p',e.role+(e.modified>e.at?' · Last stem update '+stamp(e.modified):''));
        if(e.kind==='take'){
          if(e.parent)button(card,'View parent · '+sourceName(e.parent),()=>filter(e.parent));
          else add(card,'p','Parent stem unavailable.');
        }
      }
      if(e.group==='edits'){
        if(e.kind==='saved_mix'){
          if(e.added&&e.added!==e.at)add(card,'p','First saved '+stamp(e.added));
        }else{
          add(card,'p',[...e.keys.map(sourceName),...e.controls,e.position===null?'':'Playhead '+time(e.position)].filter(Boolean).join(' · '));
        }
      }
      if(e.group==='listening'){
        add(card,'p',[e.variant==='mix'?'Mix':'Mix '+e.variant,time(e.from)+' – '+time(e.to),
          e.current?'Same stem revision':'Earlier stem revision'].join(' · '));
        if(e.kind==='review'){
          add(card,'p',[states[e.state],e.family,e.concern?'Concern · '+e.concern:'',e.recipe?'Suggested '+e.recipe:''].filter(Boolean).join(' · '));
          if(e.current&&e.from<runtime()?.inspectionClock().duration*1000){
            button(card,'Cue in current mix',()=>work(async signal=>{
              check(signal,revision);
              if(!await runtime().focusInspection(e.from/1000,0))throw Error('This position is unavailable.');
              signal.throwIfAborted();dismiss();
            }));
          }
        }else add(card,'p',[e.applied?'Treatment · '+e.applied:'',e.preference?'Used earlier feedback':''].filter(Boolean).join(' · '));
      }
    }
    async function choices(section,signal){
      const data=await api('corrections',{},signal);
      signal.throwIfAborted();section.replaceChildren();
      add(section,'p','Latest 100 comparisons. Forgetting stops future learning and keeps this private history.');
      if(!data.choices.length)add(section,'p','No saved comparisons yet.');
      for(const entry of data.choices){
        const card=add(section,'article','','vi-choice');
        add(card,'h3',(rows.get(entry.key)?.name||'Earlier source')+' · '+types[entry.issue][0]);
        add(card,'p',new Date(entry.at*1000).toLocaleString()+' · '+time(entry.from)+' – '+time(entry.to)+' · '+entry.mode);
        const label={accept:'Accepted',adjust:'Adjusted',reject:'Kept original'}[entry.choice];
        const units=entry.issue==='balance'&&entry.source==='stem'?entry.amount+'% pan':(entry.amount/10).toFixed(1)+' dB';
        add(card,'p',label+' · '+units+' · '+correction.scopes[entry.scope]+' · '+entry.status+(entry.paused?' · Learning paused':''));
        const detail=add(card,'details');add(detail,'summary','A/B measurements');
        add(detail,'p','A · '+correction.text(entry.before));add(detail,'p','B · '+correction.text(entry.after));
        if(entry.trial){
          add(card,'p',(entry.trial.blind?'Blind':'Labeled')+' · Preferred '+entry.trial.winner);
          add(detail,'p','Standard · '+correction.text(entry.trial.standard));
          add(detail,'p','Personalized · '+correction.text(entry.trial.personal));
        }
        if(entry.wav)add(detail,'code','WAV SHA-256 · '+entry.wav);
        if(entry.scope!=='history'&&entry.status!=='forgotten')
          button(card,'Forget choice',()=>work(async signal=>{
            await api('correction_forget',{decision:entry.decision},signal);
            await choices(section,signal);
          }));
      }
    }
    async function productionHistory(signal){
      status.textContent='Reading private production history…';
      const data=await api('history',{revision:assets.revision},signal);
      signal.throwIfAborted();
      if(data.revision!==assets.revision)throw Error('Recording changed. Reload Studio.');
      const {items,gaps}=data;
      let before=data.before;
      takeOriginChoice();inspector.hidden=true;production.hidden=false;
      production.before(status,progress);status.textContent='';
      top.querySelector('h2').textContent='Production history';
      const nav=add(production,'div','','vi-row');
      button(nav,'Back to inspection',()=>{leaveProduction();timeline.focus();box.scrollTop=0;});
      add(nav,'span','Private · Artist only','vi-private');
      if(correction){
        const panel=add(production,'section');
        const show=button(nav,'Corrections and learning',()=>work(async signal=>{
          if(panel.childElementCount){panel.replaceChildren();show.setAttribute('aria-expanded','false');return;}
          await choices(panel,signal);show.setAttribute('aria-expanded','true');
        }));
        show.setAttribute('aria-expanded','false');
      }
      const summary=add(production,'dl');
      named(summary,'Stems',stems.length);
      named(summary,'Reports',new Set(items.filter(e=>e.kind==='report').map(e=>e.run)).size);
      named(summary,'Astra reviews','');
      add(production,'p','Studio records and local AI patterns cannot establish authorship or rule out AI use.','vi-note');
      const info=add(production,'details');
      add(info,'summary','What the evidence means');
      add(info,'p','Dates show when VP3 added or updated a record. Studio identifies takes and recordings from project metadata. Credits are supplied by the project. Edit entries come from your editor log.');
      add(info,'p','Compare file checks the loaded bytes against a browser fingerprint. Mix fingerprints cover settings only. A match cannot verify who created the audio.');
      add(info,'p','A local AI check never sends audio. The Astra total counts completed reviews. Cue uses your current arrangement, which may have changed since that review.');
      const missing=add(production,'p','','vi-caution');
      const older=button(production,'Load earlier records',()=>work(async signal=>{
        const next=await api('history',{revision:assets.revision,before},signal);
        signal.throwIfAborted();
        if(next.revision!==assets.revision)throw Error('Recording changed. Reload Studio.');
        before=next.before;items.push(...next.items);items.sort((a,b)=>b.at-a.at);
        gaps.push(...next.gaps);totals();paint();
        status.textContent='Earlier activity loaded. '+next.items.length+' additional record'+(next.items.length===1?'':'s')+'.';
      }));
      function totals(){
        summary.lastElementChild.querySelector('dd').textContent=items.filter(e=>e.kind==='review'&&e.state==='completed').length+(before.listening?'+':'');
        missing.hidden=!gaps.length;missing.textContent='Unavailable history · '+[...new Set(gaps)].join(', ')+'.';
        older.hidden=!Object.keys(before).length;
      }
      totals();
      const filters=add(production,'div','','vi-row');
      const group=select(filters,'History type'),source=select(filters,'History source');
      for(const [key,name] of Object.entries({'':'All activity',sources:'Song and stems',edits:'Edits and mixes',
        reports:'Inspection reports',listening:'Astra and references',credits:'Credits'}))group.add(new Option(name,key));
      source.add(new Option('All sources',''));
      const available=new Set(['master',...(stems.length?['mix']:[]),...stems.map(s=>s.key),...items.map(e=>e.key).filter(Boolean)]);
      for(const key of available)source.add(new Option(sourceName(key),key));
      const list=add(production,'ol');
      const more=button(production,'Show more',()=>paint(false));
      let limit=0;
      function filter(key){source.value=key;group.value='';paint();box.scrollTop=0;}
      function paint(reset=true){
        if(reset){limit=0;list.replaceChildren();status.textContent='';}
        const selected=items.filter(e=>(!group.value||group.value===e.group)&&
          (!source.value||e.key===source.value||e.parent===source.value||e.keys?.includes(source.value)));
        for(const entry of selected.slice(limit,limit+12))productionEntry(list,entry,filter);
        if(!selected.length)add(list,'li','No records for this selection.','vi-note');
        limit+=12;more.hidden=limit>=selected.length;
      }
      group.onchange=source.onchange=()=>paint();
      paint();box.scrollTop=0;
    }
    async function showHistory(signal){
      if(archive.childElementCount){archive.replaceChildren();return;}
      const data=await api('list',{},signal);
      signal.throwIfAborted();
      add(archive,'h3','Private reports');
      if(!data.runs.length)add(archive,'p','No reports saved for this song.');
      if(adaptive&&data.runs.length)adaptive.revisionPicker({archive,runs:data.runs,rows,api,work,add,button,select,stamp,time});
      for(const row of data.runs){
        const item=add(archive,'div','','vi-row');
        const stale=row.media_revision!==assets.revision||data.revision!==assets.revision;
        add(item,'span',[stamp(row.created_at),counted(row.source_count,'source'),counted(row.finding_count,'marker'),
          Number(row.schema_version)===2?'AI origin':'',stale?'Earlier revision':''].filter(Boolean).join(' · '));
        button(item,'Open',()=>work(signal=>openSaved(row.run_id,signal))).disabled=stale;
        button(item,stale?'Verify JSON':'Export',()=>exportReport(row.run_id,stale));
        button(item,'Delete',()=>work(async signal=>{
          if(!confirm('Delete this saved inspection and its markers? The song and stems stay unchanged.'))return;
          await api('remove',{id:row.run_id},signal);signal.throwIfAborted();
          if(row.run_id===savedId)reset();
          archive.replaceChildren();await showHistory(signal);status.textContent='Report deleted.';
        }));
      }
      box.scrollTop=0;
    }
    function events(){
      return points.map((e,index)=>({...e,index})).sort((a,b)=>grade(a)-grade(b)||a.from-b.from);
    }
    function selectFirst(){
      const row=report[active];
      // Derive interactive flags from the saved evidence without turning them
      // into technical markers or duplicating them on each round trip.
      const matches=(row?assessment(row)?.hits||[]:[]).map(w=>({code:'origin',from:w.from,to:w.to,value:w.score}));
      points=[...(row?.events||[]),...matches];
      selected=events()[0]?.index||0;page=0;
    }
    function mapped(event){
      const row=rows.get(report[active].key),r=runtime();
      const stem=row.id?r.getStem(row.id):null;
      if(row.id&&!stem)return [];
      return engine.placements(event,stem,r.inspectionClock().duration);
    }
    function choose(index){
      stopPreview();selected=index;page=Math.max(0,Math.floor(events().findIndex(e=>e.index===index)/8));render();
      content.querySelector('.vi-focus')?.scrollIntoView({block:'nearest'});
    }
    async function jump(time,signal){
      check(signal,revision);
      const row=rows.get(report[active].key);
      const ok=await runtime().focusInspection(time,row.id||0);
      signal.throwIfAborted();
      if(!ok)throw Error('Unable to cue this passage. Check your transport and loaded audio.');
    }
    function paintLane(){
      lane.replaceChildren();lastLayout=layout();
      trigger.textContent=report.length?'Inspect song · '+report.length:'Inspect song';
      if(!displayPins||!report.length)return;
      const duration=runtime().inspectionClock().duration,width=Math.max(lane.offsetWidth,1);
      const bins=new Map();
      for(const event of events()){
        for(const {time} of mapped(event)){
          const group=Math.floor(time/duration*width/26);
          if(!bins.has(group))bins.set(group,[]);
          bins.get(group).push({event,time});
        }
      }
      for(const points of bins.values()){
        const {event,time:at}=points.find(p=>p.event.index===selected)||points[0];
        const pin=button(lane,points.length>1?String(points.length):'◆',()=>{
          if(job)return;
          open();choose(event.index);
          void work(async signal=>{
            await jump(at,signal);
            status.textContent='Timeline at '+time(at*1000)+' · '+rows.get(report[active].key).name;
          });
        },'vi-pin '+types[event.code][1]);
        pin.style.left='clamp(12px,'+(at/duration*100)+'%,calc(100% - 12px))';
        pin.title=rows.get(report[active].key).name+' · '+types[event.code][0]+' · '+time(at*1000);
        pin.setAttribute('aria-label',pin.title);
        pin.setAttribute('aria-pressed',String(event.index===selected));
      }
    }
    function layout(){
      const selectedRow=rows.get(report[active]?.key),r=runtime();
      if(!selectedRow||!r)return '';
      return JSON.stringify([r.inspectionClock().duration,lane.offsetWidth,selectedRow.id?r.getStem(selectedRow.id)?.clips:null]);
    }
    async function audition(signal,event,container){
      const start=revision;check(signal,start);
      const item=report[active],row=rows.get(item.key);
      if(runtime().isPlaying())runtime().pause();
      const blob=await engine.blobFor(row,signal);
      if(await engine.hex(await blob.arrayBuffer())!==item.fingerprint){
        reset();throw Error('The audio file changed. Inspect this source again.');
      }
      check(signal,start);
      const player=add(container,'audio');
      preview={player,url:URL.createObjectURL(blob)};
      player.controls=true;player.src=preview.url;
      const cue=()=>{player.currentTime=Math.max(0,event.from/1000-1.5);};
      const end=event.code==='origin'?event.to/1000:event.from/1000+3;
      player.onloadedmetadata=cue;
      player.ontimeupdate=()=>{if(player.currentTime>=end&&!player.paused){player.pause();cue();}};
      try{await player.play();}catch{if(!signal.aborted)status.textContent='Tap Play on the source preview.';}
    }
    function renderOrigin(source){
      if(!source.origin)return;
      const o=source.origin,{label,hits,usable,stem,repeated}=assessment(source);
      const panel=add(content,'section','','vi-origin');
      panel.setAttribute('aria-label','AI origin check');
      const row=add(panel,'div','','vi-result');
      add(row,'strong',label);
      if(o.score!==null)add(row,'span','Pattern score '+scoreText(o.score)+' / 100');
      if(o.reason!=='ok')add(panel,'p',reasons[o.reason]);
      if(o.sections.length){
        add(panel,'p',hits.length+' strong '+(hits.length===1?'passage':'passages')+' · '+usable+' of '+o.sections.length+' assessed');
      }
      if(hits.length){
        const first=points.findIndex(e=>e.code==='origin');
        const next=points.findIndex((e,i)=>e.code==='origin'&&i>selected);
        button(panel,hits.length>1?'Next marked passage':'Review passage',()=>choose(next<0?first:next));
      }
      if(stem)add(panel,'p','Limited confidence on isolated stems. Compare with the original mix.');
      else if(o.score!==null)add(panel,'p',repeated?'The pattern repeats across the recording. This cannot establish authorship.':
        label==='No clear signal'?'Other generators or edits can go undetected.':'Limited confidence. Compare the passage scores and your source files.');
      if(o.score!==null&&source.duration>300000)add(panel,'p','Extended recording. Review the individual passages, especially after five minutes.');
      const details=add(panel,'details');
      add(details,'summary','How to read this check');
      add(details,'p','FP1 compares audio with patterns learned from Suno through v5 and Udio through v1.5. The score measures resemblance. It cannot tell you what percentage of a song was made with AI. A score of 95 or higher marks a passage.');
      add(details,'p','Effects, compression and stem separation can change the result. This check cannot prove authorship or identify a cloned voice. It does not send audio to Astra.');
      if(o.sections.length){
        const list=add(details,'ol');
        for(const w of o.sections){
          const li=add(list,'li');
          add(li,'span',time(w.from)+' – '+time(w.to));
          add(li,'strong',w.score===null?'Skipped':scoreText(w.score)+' / 100');
          if(w.score===null)add(li,'small',reasons[w.reason]);
        }
      }
    }
    let currentPlacement=0;
    function recommendations(){
      if(!adaptive||!correction||!report.length)return [];
      const states=window.StonefellowStemStudioV91.getMixState().stems;
      const solo=Object.values(states).some(s=>s.solo);
      const audible=key=>{
        const m=states[rows.get(key)?.id];
        return m&&!m.muted&&(!solo||m.solo)&&(m.volume>0||m.automation.volume?.some(p=>p.v>0));
      };
      const projection=(key,e)=>engine.placements(e,runtime().getStem(rows.get(key)?.id),runtime().inspectionClock().duration);
      return adaptive.plan(report,rows,projection,audible);
    }
    const recordKey=item=>[item.key,item.marker,item.strategy,item.vocal].join('/');
    function renderPlan(){
      advice.replaceChildren();
      if(!adaptive||!correction||!report.length)return;
      const all=recommendations(),options=all.filter(item=>!dismissed.has(recordKey(item)));
      const section=add(advice,'details','','vi-plan');
      section.open=expanded;
      section.ontoggle=()=>{if(section.isConnected)expanded=section.open;};
      add(section,'summary','Adaptive Production · '+(options.length?counted(options.length,'suggestion'):'No suggestions'));
      if(!options.length)add(section,'p',all.length?'All suggestions dismissed for this scan.':'No priority changes found in the sources inspected.');
      if(skipped)add(section,'p',skipped+' skipped. Review these sources before judging the full mix.');
      if(options.length)add(section,'p','Ranked by the measurements in this scan. '+(savedId?
        'Preview checks your private Soundbase choices.':'Save & preview saves this inspection in VP3 and checks your private choices.')+
        ' Nothing changes until you approve.','vi-note');
      if(dismissed.size)button(section,'Restore dismissed',()=>{dismissed.clear();renderPlan();});
      let limit=0;
      function more(){
        for(const item of options.slice(limit,limit+5)){
          const {key,marker,reason,title}=item,source=report.find(s=>s.key===key);
          const line=add(section,'article');
          add(line,'h3',title);
          add(line,'p',rows.get(key).name+' · '+time(source.events[marker].from),'vi-time');
          add(line,'p',reason);
          const tools=add(line,'div','','vi-row');
          const locate=()=>{
            active=report.indexOf(source);selectFirst();choose(marker);
            content.querySelector('.vi-focus')?.scrollIntoView({block:'center'});
          };
          const projected=rows.get(key).id?engine.placements(source.events[marker],runtime().getStem(rows.get(key).id),runtime().inspectionClock().duration):[true];
          if(!projected.length)add(line,'p','This passage is outside the current arrangement.','vi-note');
          if(!item.review&&projected.length){
            button(tools,savedId?'Preview improvement':'Save & preview',()=>{
              expanded=true;
              active=report.indexOf(source);selectFirst();selected=marker;
              currentPlacement=item.placement??0;
              void compare(true,item);
            },'vi-primary');
          }
          button(tools,'Show marker',locate);
          button(tools,'Dismiss',()=>{expanded=true;dismissed.add(recordKey(item));renderPlan();});
        }
        limit+=5;
        if(limit<options.length){
          const next=button(section,'Show more suggestions',()=>{next.remove();more();});
        }
      }
      more();
    }
    function compare(saveFirst=false,item=null){
      return work(async signal=>{
        const source=report[active],event=points[selected],marker=selected,row=rows.get(source.key);
        if(saveFirst&&!savedId){await saveReport(signal);renderPlan();}
        if(item?.vocal){
          const fresh=recommendations().find(s=>recordKey(s)===recordKey(item));
          if(!fresh)throw Error('Vocal overlap changed. Review the arrangement again.');
          currentPlacement=fresh.placement;
          if(await loadedFingerprint(item.vocal,signal)!==report.find(s=>s.key===item.vocal)?.fingerprint)
            throw Error('Vocal source changed. Inspect the current stems again.');
        }
        const result=await correction.compare({source,row,event,marker,id:savedId,placement:mapped(event)[currentPlacement],signal,
          strategy:item?.strategy||'',vocal:item?.vocal});
        if(source.key==='mix'&&observedMix!==engine.mixSettings())reset();
        else if(report.length)render();
        if(result)notice(result);
      });
    }
    window.VP3InspectionCommand=async message=>{
      const draft=window.VP3RevisionEngine?.draft(message);
      if(draft){
        if(!mastering)return 'Only the artist owner can open private revisions.';
        if(job)return 'Finish the current inspection first.';
        stopPreview();window.VP3MasterStudio.open('',draft);
        if(draft.versions)return 'Opened your private mix versions. Preview the changes before applying.';
        return draft.body?'Review the time and save your draft note in Revisions.':'Opened your private mix revisions.';
      }
      if(/\b(?:master (?:my |the |this )?(?:song|track|recording|mix)|master (?:and|&) review|finish mixing|prepare (?:three |3 )?masters?|check release readiness|send (?:me )?(?:three|3) (?:versions|mixes) to (?:my )?phone)\b/i.test(message)){
        if(!mastering)return 'Only the artist owner can prepare a private master.';
        if(job)return 'Finish the current inspection first.';
        stopPreview();window.VP3MasterStudio.open(message);
        return 'Choose the recording and build your production plan. You decide whether to share a comparison or approve a WAV.';
      }
      if(/^(?:show (?:me )?(?:my )?(?:production recommendations|mix suggestions)|what should I (?:fix|improve) in (?:this|my) mix)[?.!]?$/i.test(message)){
        if(!correction)return 'Private production suggestions are available to the artist owner.';
        if(job)return 'Finish the current inspection first.';
        expanded=true;open();renderPlan();
        const item=recommendations().find(i=>!dismissed.has(recordKey(i)));
        if(!item)return report.length?'No pending suggestions for this scan.':'Run Inspect song to rank production suggestions locally.';
        return item.title+' · '+rows.get(item.key).name+' at '+time(report.find(s=>s.key===item.key).events[item.marker].from)+'. '+item.reason;
      }
      const action=/^(explain|preview|what (?:did you learn|have you learned) about) (?:this|the|selected) (?:inspection )?marker[?.!]?$/i.exec(message)?.[1]?.toLowerCase();
      if(!action)return null;
      const source=report[active],event=points[selected];
      if(!event||!source)return 'Open Inspect song, run a scan and select a marker first.';
      if(job)return 'Finish the current inspection first.';
      const reason=types[event.code][0]+' at '+time(event.from)+'. '+types[event.code][2](event.value);
      if(!correction||!window.VP3Corrections.supported(source,event))return reason+' This finding is for review.';
      if(action==='explain')return reason+' You can compare a local correction before making an edit.';
      if(action==='preview'){
        open();void compare();
        return 'Compare A and B in Studio. Only your choice can change the mix.';
      }
      if(!savedId)return 'This is a local comparison. Save the report to use private choices.';
      const hint=await correction.proposal(savedId,source,selected);
      if(hint.suspended)return 'I returned to the standard setting after you preferred it three times in a row.';
      return hint.count?'VP3 used '+hint.count+' matching private choice'+(hint.count===1?'':'s')+' for this suggestion.':'No earlier choices matched this marker.';
    };
    function render(){
      currentPlacement=0;
      content.replaceChildren();updateActions();paintLane();renderPlan();
      if(problems.length){
        const errors=add(content,'details','','vi-problems');errors.open=!report.length;
        add(errors,'summary',problems.length+' unavailable · Review skipped sources');
        for(const reason of problems)add(errors,'p',reason);
      }
      if(!report.length)return;
      const source=report[active],row=rows.get(source.key),event=points[selected];
      const control=select(content,'Inspected source');
      for(const [i,s] of report.entries()){
        const checks=s.events.filter(e=>grade(e)<2).length;
        const subtitle=assessment(s)?.label||(checks?checks+' to review':'reference points');
        control.add(new Option(rows.get(s.key).name+(report.length>1?' · '+subtitle:''),i));
      }
      control.value=String(active);
      if(report.length===1&&source.origin){
        control.hidden=true;
        add(content,'h3',row.name);
      }
      control.onchange=()=>{stopPreview();active=Number(control.value);selectFirst();render();content.querySelector('select').focus();};
      if(source.origin&&report.length>1){
        const flagged=report.map((s,i)=>({s,i})).filter(({s})=>s.origin.score>=950||assessment(s).hits.length);
        const nav=add(content,'div','','vi-row vi-note');
        add(nav,'span','Strong patterns · '+flagged.length+' of '+report.length+' sources');
        const next=flagged.find(f=>f.i>active)||flagged[0];
        if(next&&next.i!==active)button(nav,'Next source to review',()=>{
          control.value=String(next.i);control.onchange();
        });
      }
      renderOrigin(source);
      // Passage ranges get their own row so they cannot cover a technical point.
      const hits=points.filter(p=>p.code==='origin');
      if(hits.length){
        const strip=add(content,'div','','vi-passages');
        strip.setAttribute('role','group');strip.setAttribute('aria-label','Strong AI patterns');
        for(const hit of hits){
          const b=button(strip,'',()=>choose(points.indexOf(hit)),'vi-tick origin');
          b.title=types.origin[0]+' · '+time(hit.from)+' – '+time(hit.to);
          b.setAttribute('aria-label',b.title);
          b.setAttribute('aria-pressed',String(event===hit));
          b.style.left=(100*hit.from/source.duration)+'%';
          b.style.width=(100*(hit.to-hit.from)/source.duration)+'%';
        }
      }
      const chart=add(content,'div','','vi-wave');
      chart.setAttribute('aria-label','Source overview · '+time(source.duration));
      for(const value of source.wave){
        const line=add(chart,'i');line.style.height=Math.max(2,value*.87)+'%';
      }
      for(const point of source.events){
        const flag=button(chart,'',()=>choose(points.indexOf(point)),'vi-tick '+types[point.code][1]+(point===event?' current':''));
        flag.title=types[point.code][0]+' at '+time(point.from);
        flag.setAttribute('aria-label',flag.title);
        flag.setAttribute('aria-pressed',String(point===event));
        flag.style.left='clamp(2px,'+(100*point.from/source.duration)+'%,calc(100% - 2px))';
      }
      const grid=add(content,'dl');
      const metric=(x,unit='')=>x===null?'—':x+unit;
      named(grid,'Duration',time(source.duration));
      named(grid,'Sample peak',metric(source.peak,' dBFS'));
      named(grid,'Loudness',metric(source.lufs,' LUFS'));
      named(grid,'Crest factor',metric(source.crest,' dB'));
      named(grid,'Quiet time',source.quietPct+'%');
      named(grid,'Stereo correlation',source.channels===1?'Mono':metric(source.correlation));
      const spectrum=add(content,'details','','vi-spectrum');
      add(spectrum,'summary','Frequency balance and quiet time');
      const bands=['Bass · below 120 Hz','Low mids · 120–500 Hz','Mids · 500 Hz–2 kHz','Presence · 2–6 kHz','Highs · over 6 kHz'];
      source.bands.forEach((pct,i)=>{
        const bar=add(spectrum,'label',bands[i]+' · '+pct+'%');
        const meter=add(bar,'progress');meter.max=100;meter.value=pct;
      });
      add(spectrum,'p','Longest quiet stretch · '+time(source.quietMs)+(source.rightPct===null?'':' · '+source.rightPct+'% right channel energy'));
      const focus=add(content,'article','','vi-focus '+types[event.code][1]);
      add(focus,'h3',types[event.code][0]+' · '+time(event.from)+(event.code==='origin'?' – '+time(event.to):''));
      add(focus,'p',types[event.code][2](event.value));
      const linked=mapped(event);
      const tools=add(focus,'div','','vi-row');
      if(source.key!=='mix')button(tools,'Listen here',()=>work(signal=>audition(signal,event,focus)));
      if(linked.length){
        let selectedTime=linked[0].time;
        if(linked.length>1){
          const list=select(tools,'Timeline placement');
          for(const [i,point] of linked.entries())list.add(new Option('Use '+(i+1)+' · '+time(point.time*1000),i));
          list.onchange=()=>{currentPlacement=Number(list.value);selectedTime=linked[currentPlacement].time;};
        }
        button(tools,'Go to timeline',()=>work(async signal=>{
          await jump(selectedTime,signal);takeOriginChoice();box.close();
        }),'vi-primary');
      }else add(focus,'p','This passage is outside the current arrangement or muted in its clips.');
      if(source.key==='master')add(focus,'p','Saved song times use the original file clock. The arrangement may differ.','vi-note');
      if(correction&&(source.key==='master'||linked.length)&&window.VP3Corrections.supported(source,event)){
        const controls=add(focus,'div','','vi-row');
        button(controls,'Preview correction',()=>compare(),'vi-primary');
        if(!savedId)button(controls,'Save & compare',()=>compare(true));
        add(focus,'p',savedId?'Decisions are saved to your private history. You choose whether VP3 learns.':
          'Preview stays local. Save & compare keeps the report and your decision.','vi-note');
      }else if(correction)add(focus,'p','Review only. Check the source and placement before editing.','vi-note');
      const list=events(),count=list.length;
      add(content,'h3','Markers · '+count+(source.omitted?' shown, '+source.omitted+' more':''));
      const buttons=add(content,'div','','vi-list');
      for(const point of list.slice(page*8,page*8+8)){
        const [label,style]=types[point.code];
        const b=button(buttons,'',()=>choose(point.index),style);
        b.setAttribute('aria-pressed',String(point.index===selected));
        add(b,'span',label);add(b,'span',time(point.from)+(point.to-point.from>=100?' – '+time(point.to):''));
      }
      if(count>8){
        const nav=add(content,'div','','vi-row');
        button(nav,'Previous',()=>choose(list[(page-1)*8].index)).disabled=page===0;
        add(nav,'span',(page+1)+' / '+Math.ceil(count/8));
        button(nav,'Next',()=>choose(list[(page+1)*8].index)).disabled=(page+1)*8>=count;
      }
      add(content,'p','Markers follow the selected source. Quiet windows use −60 dBFS. Orange flags deserve a listen. Only Apply changes the mix.','vi-note');
    }
    function invalidate(){
      revision++;job?.abort();reset();
      status.textContent='Audio changed. Inspect the current version again.';
    }
    for(const event of ['stonefellow:stem-media-online','stonefellow:stem-media-offline']){
      window.addEventListener(event,e=>{
        if(event.endsWith('online')&&e.detail?.build&&e.detail.build===window.StonefellowStemMediaHealthV235?.build)return;
        if(job||report.some(s=>s.key==='mix'||s.key==='stem-'+e.detail?.stemId))invalidate();
      });
    }
    const observer=new ResizeObserver(()=>{if(report.length&&layout()!==lastLayout)paintLane();});
    observer.observe(lane);
    // Clip edits can change source placements without modifying the decoded file.
    const timer=setInterval(()=>{
      if(!report.length||job||document.hidden)return;
      if(observedMix&&observedMix!==engine.mixSettings()){invalidate();return;}
      if(layout()!==lastLayout){stopPreview();render();}
    },750);
    document.addEventListener('visibilitychange',()=>{if(document.hidden){stopPreview();job?.abort();}});
    window.addEventListener('pagehide',e=>{
      dismiss();reset();
      if(!e.persisted){clearInterval(timer);observer.disconnect();}
    });
    updateActions();
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',install,{once:true});else install();
})();
