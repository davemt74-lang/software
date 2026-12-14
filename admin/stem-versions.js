(()=>{
  'use strict';
  const V=window.VP3VersionEngine,E=window.VP3RevisionEngine,A=window.VP3InspectionAudio,W=window.VP3WholeMix;
  const studio=()=>window.StonefellowStemStudioV91,engine=()=>window.STONEFELLOW_STUDIO_RUNTIME_V87;
  const hash=state=>{
    const {markers,regions,loop,recording,...mix}=state;
    return A.hex(new TextEncoder().encode(JSON.stringify(mix)));
  };
  // Persist only the receipt and latest undo direction, never a command, note or sound.
  let key,api,status,serial=Promise.resolve(),queue=new Map();
  function persist(){
    try{if(queue.size)sessionStorage.setItem(key,JSON.stringify([...queue]));else sessionStorage.removeItem(key);}catch{}
  }
  function flush(){
    serial=serial.catch(()=>{}).then(async()=>{
      for(const [versionId,q] of queue){
        if(q.receipt){await api('version_apply',q.receipt);delete q.receipt;persist();}
        while(q.op){
          const op=q.op;
          await api('version_history',{versionId,op});
          if(q.op===op)delete q.op;
        }
        queue.delete(versionId);persist();
      }
    });
    return serial;
  }
  window.addEventListener('vp3:inspection-edit',({detail})=>{
    if(typeof detail?.token!=='string'||!detail.token.startsWith('version:')||!api)return;
    const id=detail.token.slice(8);
    queue.set(id,{...queue.get(id),op:detail.action});persist();
    void flush().catch(()=>status?.('History pending. Open Mix versions and retry.'));
  });
  function attach(ui){
    const {panel,root,cfg,assets,call,run,notify,add,select,button,tick,invalidate,plan,compute,
      pass,load,uuid,field,box,row,note,rows,duration,header,name,fingerprint,amountText}=ui;
    status=notify;
    if(!api){
      key='vp3.mixVersions.'+cfg.trackId+'.'+assets.revision;api=call;
      try{queue=new Map(JSON.parse(sessionStorage.getItem(key)||'[]'));}catch{}
    }
    let list,index=new Map(),record,results=[],baseline,live,verified=false,planData,clips=[],player,report,selected=0;
    const found=new Map();
    const time=ms=>E.time(ms);
    const summary=w=>time(w.from)+' – '+time(w.from+w.length);
    const moveLabel=([id,control,amount])=>name(id)+' · '+amountText(control,amount);
    const stopped=()=>!engine().isPlaying()&&!engine().inspectionClock().loop&&W.safe()&&A.canInspect();
    const stop=()=>{player?.stop();player=null;};
    function clear(){
      stop();verified=false;clips=[];planData=null;report=null;selected=0;
    }
    function start(){
      stop();panel.replaceChildren();root.scrollTop=0;
      const nav=row(panel);
      button(nav,'Back to notes',()=>run(s=>load(s)));
      button(nav,'Mix versions',()=>run(s=>open(s)));
    }
    function entry(){
      const top=add(panel,'div','','mv-entry');
      button(top,'Prepare Mix 2',()=>run(s=>open(s,true)),'vi-primary');
      button(top,queue.size?'Mix versions · History pending':'Mix versions',()=>run(s=>open(s)));
    }
    async function refresh(signal){
      await serial.catch(()=>{});
      list=await call('revision_list',{},signal);
      index=new Map(list.items.map(n=>[n.note_id,n]));
      live=await A.mixFingerprint();
      signal.throwIfAborted();
    }
    async function open(signal,compose=false){
      clear();found.clear();await refresh(signal);start();
      if(queue.size){
        const card=box(panel);
        add(card,'h3','Applied locally · History pending');
        note(card,'Retry sends the saved decision only. No mix change will run twice.');
        button(card,'Retry mix history',()=>run(async s=>{const id=queue.keys().next().value;await flush();await reopen(s,id);}));
        return;
      }
      if(compose){create();return;}
      const {versions}=await call('version_list',{},signal);
      add(panel,'h3','Saved mix versions');
      button(panel,'New mix draft',()=>create(),'vi-primary');
      if(!versions.length)note(panel,'Prepare an alternate mix from the open notes for this song.');
      for(const v of versions){
        const card=box(panel);
        const current=v.media_revision===assets.revision;
        add(card,'small',(Number(v.applied)?Number(v.undone)?'Undone':'Applied':Number(v.frozen)?'Saved mix':'Draft')+
          ' · '+new Date(v.created_at*1000).toLocaleDateString()+' · '+v.version_id.slice(0,8));
        add(card,'h3',v.title);
        if(current)button(card,'Open version',()=>run(s=>reopen(s,v.version_id)));
        else note(card,'Recording changed. Realign the notes in a new draft.');
        if(!Number(v.applied))button(card,'Remove version',()=>run(async s=>{
          if(!confirm('Remove this draft or version and its phone reviews? Saved mixer checkpoints remain.'))return;
          await call('version_remove',{versionId:v.version_id,generation:Number(v.generation)},s);await open(s);
        }));
      }
    }
    function create(copy=null){
      clear();found.clear();baseline=studio().getMixState();
      const selection=V.draft(list.items,duration(),live,assets.revision);
      if(copy){
        for(const r of selection){
          const prior=copy.selection.find(p=>p.note===r.note);
          if(!prior){r.keep=false;continue;}
          Object.assign(r,{moves:structuredClone(prior.moves),start:prior.start,end:prior.end,keep:prior.keep,
            aligned:r.aligned&&prior.aligned&&live===copy.base_hash});
        }
      }
      record={version_id:uuid(),generation:0,title:copy?(copy.title+' edit').slice(0,80):'Mix 2',selection,
        cursor_idx:0,base_hash:live,preference_hash:list.stamp};
      results=[];draw();
    }
    async function reopen(signal,id){
      clear();found.clear();await refresh(signal);
      const data=await call('version_open',{versionId:id},signal);record=data.record;results=data.results;
      const v=record;
      baseline=studio().getMixState();
      if(!data.available||v.base_hash!==live&&v.sealed?.afterHash!==live){
        start();add(panel,'h3',v.title);
        note(panel,data.available?'The current mix differs from this version. Save your work before restoring a checkpoint.':
             'A saved checkpoint changed or is missing. This comparison cannot be verified.');
        if(data.available&&v.sealed)note(panel,'Load the starting mix “Before '+v.title+' · '+id.slice(0,8)+'” from saved mixes to compare again.');
        button(panel,'Start separate draft',()=>create());
        outcomes(panel);return;
      }
      if(live!==v.base_hash){
        const before=await studio().mixRequest('load',{mix_id:v.sealed.before});
        for(const r of v.selection)if(r.keep)for(const [i,k] of r.moves)
          baseline.stems[i].automation[k]=before.mix.state.stems[i].automation[k];
        if(await hash(baseline)!==v.base_hash)throw Error('The original mix cannot be verified. Restore its named checkpoint.');
      }
      if(!v.receipt&&v.selection.some(n=>n.keep&&(!index.has(n.note)||Number(index.get(n.note).version)!==n.version))){
        start();note(panel,'An included note changed. Review the remaining open notes in a new draft.');
        button(panel,'Start separate draft',()=>create());outcomes(panel);return;
      }
      draw();
    }
    const ref=()=>({versionId:record.version_id,generation:Number(record.generation)});
    async function fresh(signal){
      if(!stopped()||await A.mixFingerprint()!==live)throw Error('The mix changed or is playing. Stop and reopen this version.');
      if(!record.receipt&&record.preference_hash!==list.stamp)throw Error('Suggestions changed. Start a separate draft.');
      await call('version_verify',ref(),signal);
      if(await A.mixFingerprint()!==live)throw Error('The current mix changed during review.');
      signal.throwIfAborted();
    }
    async function save(signal){
      if(record.sealed)return;
      if(!record.title.trim()||!record.selection.length)throw Error('Name the draft and add a note.');
      if(await A.mixFingerprint()!==record.base_hash)throw Error('This mix changed. Start a separate draft.');
      const data=await call('version_save',{...ref(),title:record.title.trim(),rows:record.selection,base:record.base_hash,
        stamp:record.preference_hash,cursor:Number(record.cursor_idx)},signal);
      record.generation=data.generation;
    }
    function draw(){
      start();
      const v=record,frozen=!!v.sealed;
      const hero=add(panel,'section','','mv-heading');
      add(hero,'small',frozen?'SAVED VERSION  /  '+v.version_id.slice(0,8):'PRIVATE DRAFT');
      if(frozen){
        add(hero,'h3',v.title);
        note(hero,'Starting checkpoint #'+v.sealed.before+' · Saved mix #'+v.sealed.after);
      }else{
        const title=field(hero,'Mix name',v.title);title.maxLength=80;
        title.oninput=()=>{v.title=title.value;};
      }
      const count=v.selection.filter(x=>x.keep).length;
      note(hero,count+' of '+v.selection.length+' notes included · '+(frozen?'Saved settings':'Original unchanged'));
      if(!v.selection.length){note(panel,'Add or reopen a song note before preparing a mix.');return;}
      if(!rows.length){note(panel,'This recording has no separate stems. Use the saved song in Master & review.');return;}
      const controls=row(hero);
      if(!frozen){
        button(controls,'Prepare suggestions',()=>run(prepare),'vi-primary');
        button(controls,'Save draft',()=>run(async s=>{await save(s);notify('Draft saved. Return through Mix versions.');}));
      }else{
        button(controls,'Revise a copy',()=>create(v));
        button(controls,'Refresh feedback',()=>run(s=>reopen(s,v.version_id)));
      }
      if(!v.receipt&&v.preference_hash!==list.stamp){
        note(hero,'Your preferences changed. Start a separate draft to use the new suggestions.');
        button(hero,'Start separate draft',()=>create());outcomes(panel);return;
      }
      const choices=add(panel,'div','','mv-notes');
      v.selection.forEach((n,i)=>drawNote(choices,n,i,frozen));
      const actions=row(panel);
      button(actions,verified?'Play changes again':'Play changes',()=>run(audition),'vi-primary');
      note(panel,'Hear Original, then '+v.title+' for each included passage. Playback uses your live routing. Only level and pan automation change.');
      if(verified)preview();
      if(frozen)outcomes(panel);
      if(v.receipt){
        const undo=Number(v.undone)===0;
        if(live===(undo?v.sealed.afterHash:v.base_hash))
          button(panel,undo?'Undo mix version':'Redo mix version',()=>run(async s=>{
            if(!engine().revisionHistory('version:'+v.version_id,undo?'undo':'redo'))
              throw Error('No longer the latest editor action. Use your named mix in saved mixes.');
            invalidate();await serial.catch(()=>{});
            if(queue.size)await open(s);else await reopen(s,v.version_id);
          }));
        if(undo&&live===v.sealed.afterHash)button(panel,'Check new master',plan,'vi-primary');
      }
    }

    function drawNote(host,n,i,frozen){
      const item=index.get(n.note),card=add(host,'details','','sm-box mv-note');
      const at=Number(item?.position_ms);
      const section=V.region(baseline.regions,at>=n.start&&at<n.end?at:n.start);
      const line=add(card,'summary',(n.keep?'':'Skipped · ')+(section?section+' · ':'')+time(n.start)+' · '+
        (item?.body||'Note removed'));
      card.open=!frozen&&i===Number(record.cursor_idx);
      line.addEventListener('click',()=>{if(!frozen)record.cursor_idx=i;});
      if(item)note(card,header(item)+' · Note v'+n.version+' · '+item.state);
      if(frozen){for(const m of n.moves)note(card,moveLabel(m));return;}
      const include=tick(card,'Include this change');include.checked=n.keep;
      const redraw=()=>{clear();record.cursor_idx=i;draw();const active=panel.querySelectorAll('.mv-note')[i];
        active.scrollIntoView({block:'nearest'});};
      include.onchange=()=>{n.keep=include.checked;redraw();};
      if(!n.keep)return;
      const pair=add(card,'div','','sm-pair');
      const start=field(pair,'Start',time(n.start)),end=field(pair,'End',time(n.end));
      const setRange=()=>{
        const range=E.span(E.parse(start.value),E.parse(end.value),duration());
        if(n.start!==range.start||n.end!==range.end){
          n.start=range.start;n.end=range.end;n.aligned=false;n.moves=[];found.delete(n.note);
        }
      };
      button(card,'Use this range',()=>{
        try{setRange();n.aligned=true;redraw();}catch(err){notify(err.message);}
      });
      start.oninput=end.oninput=()=>{
        clear();n.aligned=false;found.delete(n.note);n.moves=[];
        panel.querySelector('.mv-preview')?.remove();
        notify('Choose Use this range to confirm the new times.');
      };
      if(!n.aligned){
        note(card,'Older timeline or settings. Listen to the current arrangement and confirm the location.');
        button(card,'Listen here',()=>run(async s=>{
          const range=E.span(E.parse(start.value),E.parse(end.value),duration());
          await pass(range,[],0,0,s);
        }));
        return;
      }
      const recordAt=found.get(n.note);
      button(card,'Inspect this passage',()=>run(async s=>{await inspect(n,s);redraw();}));
      if(recordAt){
        const {options,choices}=recordAt;
        if(!choices.length)note(card,'No safe move found here. Realign or skip this note.');
        else{
          const matching=choices.findIndex(c=>JSON.stringify(c.moves)===JSON.stringify(n.moves));
          const menu=select(card,'Suggested change',[['','Choose a move'],...choices.map((c,j)=>[String(j),c.name])]);
          menu.value=matching<0?'':String(matching);
          menu.onchange=()=>{n.moves=menu.value===''?[]:structuredClone(choices[Number(menu.value)].moves);redraw();};
          if(options.some(x=>x.competing))note(card,'Overlapping midrange may mask the vocal. Listen before choosing.');
          if(n.moves.length<8){
            const more=add(card,'details');add(more,'summary','Add another move');
            const stem=select(more,'Another stem',options.map(o=>[String(o.id),o.name]));
            const control=select(more,'Another control',[['volume','Level'],['pan','Pan']]);
            button(more,'Add move',()=>{
              if(n.moves.some(m=>m[0]===Number(stem.value)&&m[1]===control.value)){notify('This lane is already included. Adjust its amount.');return;}
              n.moves.push([Number(stem.value),control.value,control.value==='volume'?-10:10]);redraw();
            });
          }
        }
      }
      n.moves.forEach((m,k)=>{
        const [id,control,amount]=m;
        const level=control==='volume',reading=recordAt?.options.find(x=>x.id===id);
        const label=add(card,'strong',moveLabel(m));
        const slider=field(card,(level?'Level':'Pan')+' · '+name(id),amount,'range');
        slider.min=level?'-60':'-50';slider.max=level?'60':'50';slider.value=amount;
        slider.setAttribute('aria-valuetext',amountText(control,amount));
        slider.oninput=()=>{
          m[2]=Number(slider.value);label.textContent=moveLabel(m);
          slider.setAttribute('aria-valuetext',amountText(control,m[2]));
          clear();panel.querySelector('.mv-preview')?.remove();
        };
        const learned=E.suggest(list.active,id,control,amount).match;
        if(learned&&learned.amount===m[2])note(card,'My Soundbase · Matching move '+learned.id.slice(0,8));
        if(reading)note(card,(reading.voice?'Vocal':reading.competing?'Possible vocal overlap':'Audible in this passage')+
          ' · '+reading.db.toFixed(1)+' dBFS RMS');
        button(card,'Remove move',()=>{n.moves.splice(k,1);redraw();});
      });
      if(!n.moves.length)note(card,'What needs to change here? Choose a move or skip this note.');
    }
    async function inspect(n,s,propose=true){
      if(!n.aligned)throw Error('Verify the passage location before preparing changes.');
      if(await A.mixFingerprint()!==live)throw Error('Reopen the current mix to continue.');
      const range=E.span(n.start,n.end,duration());
      const sample=await pass(range,[],0,0,s,true);
      const options=E.candidates(rows,baseline,sample.readings,range);
      const choices=V.suggestions(options,baseline,list.active,n);
      found.set(n.note,{options,choices});
      const suggestion=V.proposal(index.get(n.note)?.body,choices);
      if(propose&&!n.moves.length&&suggestion)n.moves=structuredClone(suggestion.moves);
      return options;
    }
    async function prepare(s){
      clear();
      const included=record.selection.filter(n=>n.keep);
      if(!included.length)throw Error('Choose a passage.');
      for(const n of included)if(n.aligned)await inspect(n,s);
      const missing=included.find(n=>!n.aligned||!n.moves.length);
      if(missing)record.cursor_idx=record.selection.indexOf(missing);
      draw();
      notify(missing?'Check the highlighted passage or skip it.':'Suggestions ready. Adjust the moves or play all changes.');
    }
    async function audition(signal){
      clear();draw();
      const compiled=V.compile(record.selection,baseline,duration());
      if(compiled.groups.length>24)throw Error('Choose up to 24 separate playback windows per mix to limit browser memory.');
      if(!record.sealed)await save(signal);
      await fresh(signal);
      const onAfter=record.base_hash!==live;
      const before=V.restore(baseline,compiled.lanes);
      const ready=[];
      for(const n of record.selection)if(n.keep&&!record.sealed){
        const options=found.get(n.note)?.options||await inspect(n,signal,false);
        if(n.moves.some(m=>!options.some(o=>o.id===m[0])))throw Error('A selected stem is unavailable at '+time(n.start)+'. Inspect it again.');
      }
      for(const group of compiled.groups){
        const pair=[];
        for(const lanes of [onAfter?before:[],compiled.lanes]){
          const rendered=await pass(group,lanes,0,0,signal);
          const bytes=E.pcm(rendered,group.length*48);
          pair.push({bytes,rms:rendered.rms,hash:await fingerprint(bytes)});
        }
        if(pair[0].hash===pair[1].hash)throw Error('No audible change at '+time(group.from)+'. Try another move.');
        ready.push(pair);
      }
      await fresh(signal);
      planData=compiled;clips=ready;verified=true;
      selected=Math.max(0,compiled.groups.findIndex(g=>g.notes.includes(record.selection[Number(record.cursor_idx)]?.note)));
      draw();panel.querySelector('.mv-preview').scrollIntoView({block:'nearest'});
      notify('Played both versions of '+clips.length+(clips.length===1?' passage.':' passages.'));
    }
    function preview(){
      const head=add(panel,'section','','sm-box mv-preview');
      add(head,'small','COMPARE  /  '+clips.length+(clips.length===1?' PASSAGE':' PASSAGES'));
      const picker=select(head,'Compare passage',planData.groups.map((g,i)=>[String(i),(i+1)+' · '+summary(g)]));
      picker.value=String(selected);
      const match=tick(head,'Match levels for replay only');
      const controls=row(head);
      let slot=0;
      const replay=async()=>{
        stop();
        const ctx=engine().getContext();
        if(ctx.state==='suspended')await ctx.resume();
        if(!verified||!head.isConnected||document.hidden)return;
        player=V.player(ctx,clips[selected],()=>{player=null;notify('Replay finished.');});
        player.switchTo(slot,match.checked);
      };
      const choices=['Original',record.title].map((text,i)=>button(controls,text,()=>{
        slot=i;choices.forEach((b,k)=>b.setAttribute('aria-pressed',String(i===k)));
        if(player)player.switchTo(i,match.checked);else void replay().catch(e=>notify(e.message));
      }));
      picker.onchange=()=>{stop();selected=Number(picker.value);};
      match.onchange=()=>player?.switchTo(slot,match.checked);
      button(controls,'Stop replay',stop);
      note(head,'Switch versions at the same beat. A matched replay never changes the saved levels.');
      const actions=row(head);
      if(!record.sealed)button(actions,'Save mix version',()=>run(seal),'vi-primary');
      button(actions,'Check whole song',()=>run(checkSong));
      if(report)showReport(head);
      if(record.sealed&&!record.receipt){
        share(head);
        const ready=tick(head,'I reviewed this combination and want to apply it.');
        const apply=button(head,'Apply mix version',()=>run(commit),'vi-primary');
        apply.disabled=true;ready.onchange=()=>{apply.disabled=!ready.checked;};
      }
    }
    async function seal(s){
      if(!verified||record.sealed)return;
      await fresh(s);
      const afterState=V.patched(baseline,planData.lanes);
      const saveMix=async (label,state)=>{
        const result=await studio().mixRequest('save',{mix_id:0,mix_name:label+' · '+record.version_id.slice(0,8),state});
        if(!Number(result?.mix_id))throw Error('Checkpoint unavailable. Your live mix is unchanged.');
        return Number(result.mix_id);
      };
      const before=await saveMix('Before '+record.title,baseline);
      const after=await saveMix(record.title,afterState);
      await fresh(s);
      const info=await call('version_seal',{...ref(),before,after,afterHash:await hash(afterState),
        windows:planData.groups.map(({from,length})=>({from,length})),auditioned:true},s);
      Object.assign(record,info);
      draw();panel.querySelector('.mv-preview').scrollIntoView({block:'nearest'});
      notify('Both versions saved. The live mix is unchanged.');
    }

    async function commit(s){
      if(!verified||record.receipt||queue.size||!record.sealed)return;
      await fresh(s);
      if(live!==record.base_hash)throw Error('Return to the starting mix before applying.');
      const versionId=record.version_id,token='version:'+versionId;
      engine().inspectionEdit(planData.lanes,0,token);
      let afterHash;
      try{
        afterHash=await A.mixFingerprint();invalidate();
        if(afterHash!==record.sealed.afterHash)throw Error('The mix did not match the saved alternative. Check the starting checkpoint.');
      }catch(err){
        engine().revisionHistory(token,'discard');
        throw err;
      }
      const receipt={...ref(),afterHash,approved:true,auditioned:true};
      queue.set(versionId,{receipt});persist();
      try{await flush();}
      catch{
        clear();start();
        add(panel,'h3','Applied locally · History pending');
        button(panel,'Retry mix history',()=>run(async signal=>{await flush();await reopen(signal,versionId);}));
        note(panel,'Only the receipt will be retried. You can also use Undo in the editor.');
        return;
      }
      await reopen(s,versionId);
      notify('Applied in one edit. No learning or export approval was granted.');
    }
    async function checkSong(s){
      await fresh(s);
      const before=record.base_hash!==live?V.restore(baseline,planData.lanes):[];
      const metrics=[];
      for(const lanes of [before,planData.lanes]){
        const data=await pass({from:0,length:duration()},lanes,0,0,s,false,
          b=>[b.getChannelData(0).slice(0,b.length),b.getChannelData(1).slice(0,b.length)]);
        const {info}=await compute({action:'version_stats',audio:data},s);
        metrics.push(info);
      }
      await fresh(s);report=metrics;draw();
      panel.querySelector('.mv-report').scrollIntoView({block:'nearest'});
      notify('Checked the entire song including the gaps between edits.');
    }
    function showReport(host){
      const box=add(host,'div','','mv-report');
      add(box,'h3','Whole song · before mastering');
      const table=add(box,'table'),head=add(table,'tr');
      for(const text of ['Measure','Original',record.title])add(head,'th',text);
      for(const [label,key] of [['Loudness · LUFS','lufs'],['Peak · dBFS','peak'],['Stereo correlation','correlation'],
        ['Side energy · %','width'],['Longest quiet · s','longestQuiet'],['Full scale','fullScale']]){
        const tr=add(table,'tr');add(tr,'th',label);
        for(const entry of report)add(tr,'td',String(entry[key]??'—'));
      }
      const [a,b]=report;
      const newEvents=b.events.filter(e=>!a.events.some(x=>x.code===e.code&&x.from<=e.to&&x.to>=e.from));
      note(box,newEvents.length?newEvents.length+' new findings. Listen before applying.':'No new detected markers in the comparison.');
      for(const event of newEvents){
        button(box,'Go to '+time(event.from)+' · '+event.code,()=>run(async()=>{await engine().seekTo(event.from/1000);notify('Playhead at '+time(event.from));}));
      }
      if(b.omitted)note(box,'Additional findings were omitted. Inspect the full song for details.');
      note(box,'These passes use the same mixer routing. Existing effects can ring past an edit. Master EQ, limiting and output gain are checked separately when you approve a WAV.');
    }
    function share(host){
      const eligible=planData.groups.map((g,i)=>({g,i})).filter(({i})=>!results.some(r=>Number(r.window_idx)===i));
      if(!eligible.length)return;
      const panel=add(host,'details');
      add(panel,'summary','Request phone review');
      if(!list.devices.length){note(panel,'Connect an approved VP3 Phone with private Agent access.');return;}
      note(panel,'One request for up to six pairs. Only checked passages are shared. Each clip expires in 24 hours or when answered.');
      const dest=select(panel,'Send to phone',[['','Choose a phone'],...list.devices.map(d=>[d.id,d.name])]);
      const picks=eligible.map(({g,i},k)=>{
        const el=tick(panel,'Passage '+(i+1)+' · '+summary(g));el.checked=k<6;return {el,i};
      });
      const agree=tick(panel,'Share the selected comparisons with this phone');
      const selected=()=>picks.filter(p=>p.el.checked).map(p=>p.i);
      const send=button(panel,'Send passages',()=>run(async s=>{
        const d=list.devices.find(d=>d.id===dest.value),ids=selected();
        if(!verified||!d||!ids.length||ids.length>6||!agree.checked)throw Error('Select up to six passages and confirm the destination.');
        await fresh(s);
        const windows=ids.map(index=>({index,a:clips[index][0].hash,b:clips[index][1].hash}));
        const {id}=await call('version_send',{...ref(),device:d.id,binding:d.binding,windows,approved:true},s);
        let committing=false;
        try{
          for(const [section,i] of ids.entries())for(const [variant,audio] of clips[i].entries()){
            for(let at=0,part=0;at<audio.bytes.byteLength;at+=1152000,part++){
              const blob=audio.bytes.slice(at,at+1152000);
              await call('put',{id,section,variant,part,digest:await A.hex(blob)},s,blob);
            }
          }
          await fresh(s);committing=true;
          const result=await call('send',{id},s);
          results=(await call('version_open',ref(),s)).results;
          draw();notify('Sent to '+d.name+' · '+(result.notice?'One notification queued.':'Open Phone → Requests.'));
        }catch(err){
          if(!committing)await call('delete',{id}).catch(()=>{});
          throw committing?Error('Refresh feedback to check delivery before retrying.'):err;
        }
      }),'vi-primary');
      const reset=()=>{agree.checked=false;send.disabled=true;
        if(selected().length>6)notify('Uncheck passages until six or fewer remain.');};
      dest.onchange=reset;for(const p of picks)p.el.onchange=reset;
      agree.onchange=()=>{send.disabled=!dest.value||!agree.checked||!selected().length||selected().length>6;};reset();
    }
    function outcomes(host){
      const id=record.version_id;
      const box=add(host,'section','','sm-box mv-results');
      add(box,'h3',record.receipt?'Mix decisions':'Phone feedback');
      const pending=new Set();
      for(const n of record.selection){
        const w=record.sealed?.windows.findIndex(g=>g.notes.includes(n.note));
        const result=results.find(r=>Number(r.window_idx)===w);
        const item=index.get(n.note);
        const card=add(box,'div','','mv-result');
        const outcome=!n.keep?'Skipped':!result?'No vote':result.winner===null?'Waiting for feedback':
          ['Original preferred','Revision preferred','No difference','Needs work','Unanswered'][result.winner];
        add(card,'strong',time(n.start)+' · '+outcome);
        note(card,(item?.body||'Note removed')+' · '+(item?.state||'Unavailable'));
        if(result&&result.phase!=='done')pending.add(result.review_id);
        if(!item||!record.receipt)continue;
        const state=item.state==='resolved'?'open':'resolved';
        if(!Number(record.undone))button(card,state==='resolved'?'Resolve note':'Reopen note',()=>run(async s=>{
          await call('revision_state',{note:n.note,state,version:Number(item.version)},s);await reopen(s,id);
        }));
        for(const e of (item.versions||[]).filter(e=>e.details.mixVersion===id)){
          const learn=Number(e.learning),single=e.details.single;
          const allow=!result||result.winner!==null&&Number(result.winner)===1;
          note(card,moveLabel([Number(e.stem_id),e.control,Number(e.amount)])+' · '+
            (Number(record.undone)?'Undone':learn===1?'Learning for this song':learn===2?'Paused':!single?'Combined choice · history only':'History only'));
          const change=(op,label)=>button(card,label,()=>run(async s=>{
            if(op==='forget'&&!confirm('Forget this preference permanently?'))return;
            await call('revision_change',{edit:e.edit_id,version:Number(e.version),op},s);await reopen(s,id);
          }));
          if(!Number(record.undone)&&single&&allow&&live===record.sealed.afterHash&&learn===0)change('learn','Learn this move');
          if(learn===1)change('pause','Pause this move');
          if(!Number(record.undone)&&learn===2&&allow)change('resume','Resume this move');
          if(learn>0)change('forget','Forget this move');
        }
      }
      for(const review of pending)button(box,'Revoke request · '+review.slice(0,8),()=>run(async s=>{
        await call('delete',{id:review},s);await reopen(s,id);
      }));
    }
    return {entry,open,stop};
  }
  window.VP3MixVersions=Object.freeze({attach});
})();
