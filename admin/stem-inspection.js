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
    const task=add(box,'div','','vi-task');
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
    add(box,'p','Inspect reads the original files in this browser. '+(stems.length?'Play and inspect mix plays the entire current arrangement. ':'')+'Audio stays in VP3.','vi-note');
    let originSwitch;
    if(assets.revision){
      const label=add(box,'label','','vi-opt');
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
    const status=add(box,'p','','vi-status');status.setAttribute('role','status');
    const progress=add(box,'progress');progress.max=1;progress.hidden=true;progress.setAttribute('aria-label','Inspection progress');
    const actions=add(box,'div','','vi-actions');
    const save=button(actions,'Save report',()=>work(saveReport));
    const history=button(actions,'Saved reports',()=>work(showHistory));
    save.hidden=history.hidden=!assets.revision;
    const pins=button(actions,'Hide markers',()=>{
      displayPins=!displayPins;paintLane();pins.textContent=displayPins?'Hide markers':'Show markers';
    });
    const clear=button(actions,'Clear',()=>{reset();status.textContent='Cleared from this editor. Saved reports are unchanged.';});
    const archive=add(box,'section','','vi-archive');
    const content=add(box,'section');
    add(box,'p',assets.revision?'Saving keeps private measurements and markers in VP3. Audio stays out of the report.':'Local inspection only. Saving requires the artist owner and a project with owned sources.','vi-note');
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
    function dismiss(){
      takeOriginChoice();job?.abort();stopPreview();box.close();
    }
    box.oncancel=e=>{e.preventDefault();dismiss();};
    function updateActions(){
      run.disabled=target.disabled=!!job;
      if(originSwitch)originSwitch.disabled=!!job;
      if(play)play.disabled=!!job;
      save.disabled=!!job||!!savedId;save.textContent=savedId?'Saved':'Save report';
      save.hidden=!assets.revision||!report.length;
      pins.hidden=clear.hidden=!report.length&&!problems.length;
      pins.disabled=clear.disabled=history.disabled=!!job;
      pins.textContent=displayPins?'Hide markers':'Show markers';
      content.inert=archive.inert=!!job;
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
      stopPreview();report=[];points=[];problems=[];skipped=active=selected=page=0;observedMix=savedId='';
      archive.replaceChildren();content.replaceChildren();paintLane();updateActions();
    }
    function check(signal,start){
      signal.throwIfAborted();
      if(start!==revision)throw Error('Audio changed during inspection. Start again.');
      if(!engine.canInspect())throw Error('Finish recording before inspecting.');
    }
    function accept(sources,errors,omitted=errors.length,id=''){
      reset();report=sources;problems=errors;skipped=Number(omitted);savedId=id;displayPins=true;
      if(sources[0]?.key==='mix')observedMix=engine.mixSettings();
      const detected=sources.findIndex(s=>s.origin&&(s.origin.score>=950||assessment(s).hits.length));
      const warning=sources.findIndex(s=>s.events.some(e=>grade(e)<2));
      active=detected>=0?detected:Math.max(0,warning);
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
    async function showHistory(signal){
      if(archive.childElementCount){archive.replaceChildren();return;}
      const data=await api('list',{},signal);
      signal.throwIfAborted();
      add(archive,'h3','Private reports');
      if(!data.runs.length)add(archive,'p','No reports saved for this song.');
      for(const row of data.runs){
        const item=add(archive,'div','','vi-row');
        const stale=row.media_revision!==assets.revision||data.revision!==assets.revision;
        add(item,'span',new Date(row.created_at*1000).toLocaleString()+' · '+row.source_count+' sources · '+row.finding_count+' markers'+(Number(row.schema_version)===2?' · AI origin':'')+(stale?' · Earlier revision':''));
        button(item,'Open',()=>work(async signal=>{
          const result=await api('read',{id:row.run_id},signal);
          if(result.revision!==assets.revision||!result.sources.length||result.sources.some(s=>!rows.has(s.key)))
            throw Error('Recording changed. Reload Studio and inspect again.');
          const mixed=result.sources.find(s=>s.key==='mix');
          if(mixed&&mixed.fingerprint!==await engine.mixFingerprint())throw Error('Mix settings changed. Reopen the original mix first.');
          signal.throwIfAborted();accept(result.sources,[],result.skipped,row.run_id);
        })).disabled=stale;
        button(item,'Delete',()=>work(async signal=>{
          if(!confirm('Delete this saved inspection and its markers? The song and stems stay unchanged.'))return;
          await api('remove',{id:row.run_id},signal);signal.throwIfAborted();
          if(row.run_id===savedId)reset();
          item.remove();status.textContent='Report deleted.';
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
    function render(){
      content.replaceChildren();updateActions();paintLane();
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
          list.onchange=()=>{selectedTime=linked[Number(list.value)].time;};
        }
        button(tools,'Go to timeline',()=>work(async signal=>{
          await jump(selectedTime,signal);takeOriginChoice();box.close();
        }),'vi-primary');
      }else add(focus,'p','This passage is outside the current arrangement or muted in its clips.');
      if(source.key==='master')add(focus,'p','Saved song times use the original file clock. The arrangement may differ.','vi-note');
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
      add(content,'p','Markers follow the selected source. Quiet windows use −60 dBFS. Orange flags deserve a listen. No mix settings are changed.','vi-note');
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
